<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Enums\RoleScope;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrgLevelResource;
use App\Http\Resources\OrgUnitResource;
use App\Http\Resources\RoleResource;
use App\Models\OrgLevel;
use App\Models\OrgUnit;
use App\Models\Role;
use App\Services\HierarchyService;
use App\Support\HierarchyScope;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * The organization's own hierarchy (docs/API_CONTRACT.md, "Hierarchy and
 * roles"): its levels, units and roles. Everyone in the organization can
 * read the levels and roles, and the units in their area; changing any of
 * it takes manage_hierarchy (the admin by default).
 */
class HierarchyController extends Controller
{
    public function __construct(private readonly HierarchyService $hierarchy) {}

    /** Levels (top down), roles, what the organization calls its outlets, and the operations a role can be given. */
    public function show(Request $request): JsonResponse
    {
        $organization = $request->user()->organization;

        return response()->json([
            'data' => [
                /** What its facilities are called ("SDP", "Branch", "Pharmacy"). */
                'outlet_label' => $organization->outlet_label,
                'levels' => OrgLevelResource::collection(OrgLevel::query()->withCount('units')->orderBy('depth')->get()),
                // The default roles first, then the organization's own, oldest first.
                'roles' => RoleResource::collection(Role::query()->orderBy('id')->get()->sortBy(fn (Role $r) => $r->key === null ? 1 : 0)->values()),
                /** @var list<array{value: string, label: string}> */
                'permissions' => array_map(fn (Permission $p) => ['value' => $p->value, 'label' => $p->label()], Permission::cases()),
            ],
        ]);
    }

    /** What the organization calls its facilities. */
    public function update(Request $request, HierarchyScope $scope): JsonResponse
    {
        $this->ensureManager($scope);
        $data = $request->validate(['outlet_label' => ['required', 'string', 'max:50']]);
        $request->user()->organization->update($data);

        return $this->show($request);
    }

    // ---------------------------------------------------------------- levels

    /** Add a level; `depth` slots it in above the level now at that depth (default: at the bottom). */
    public function storeLevel(Request $request, HierarchyScope $scope): OrgLevelResource
    {
        $this->ensureManager($scope);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('org_levels', 'name')->where('organization_id', Tenant::id())],
            'depth' => ['nullable', 'integer', 'min:0', 'max:20'],
            'has_store' => ['sometimes', 'boolean'],
            'store_supplies_subtree' => ['sometimes', 'boolean'],
        ]);

        return OrgLevelResource::make($this->hierarchy->addLevel($request->user()->organization, $data, $request->user()));
    }

    public function updateLevel(Request $request, OrgLevel $orgLevel, HierarchyScope $scope): OrgLevelResource
    {
        $this->ensureManager($scope);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('org_levels', 'name')->where('organization_id', Tenant::id())->ignore($orgLevel)],
            'has_store' => ['sometimes', 'boolean'],
            'store_supplies_subtree' => ['sometimes', 'boolean'],
        ]);

        return OrgLevelResource::make($this->hierarchy->updateLevel($orgLevel, $data, $request->user()));
    }

    /** Only an empty level that isn't part of the default hierarchy. */
    public function destroyLevel(Request $request, OrgLevel $orgLevel, HierarchyScope $scope): Response
    {
        $this->ensureManager($scope);
        $this->hierarchy->removeLevel($orgLevel, $request->user());

        return response()->noContent();
    }

    // ---------------------------------------------------------------- units

    /**
     * Units in the caller's area, by name: the children of parent_id, or with
     * no parent_id the top of the caller's area (the top units, or their own).
     */
    public function units(Request $request, HierarchyScope $scope): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'parent_id' => ['nullable', 'integer'],
            'org_level_id' => ['nullable', 'integer'],
            /** Name contains (searches the whole area, ignoring parent_id). */
            'q' => ['nullable', 'string', 'max:100'],
            'include_inactive' => ['nullable', 'boolean'],
        ]);

        $query = $this->visibleUnits($scope)
            ->withCount('children')
            ->when(! $request->boolean('include_inactive'), fn ($q) => $q->where('is_active', true))
            ->when($filters['org_level_id'] ?? null, fn ($q, $id) => $q->where('org_level_id', $id))
            ->orderBy('name');

        if (! empty($filters['q'])) {
            $query->where('name', 'like', "%{$filters['q']}%")->limit(50);
        } elseif (! empty($filters['parent_id'])) {
            $query->where('parent_id', $filters['parent_id']);
        } elseif (! isset($filters['org_level_id'])) {
            $scope->isNational() ? $query->whereNull('parent_id') : $query->whereKey($scope->unit()?->id);
        }

        return OrgUnitResource::collection($query->get());
    }

    /** One unit, with the units above it (a breadcrumb). */
    public function showUnit(OrgUnit $orgUnit, HierarchyScope $scope): JsonResponse
    {
        abort_unless($this->canSee($scope, $orgUnit), 403, 'That unit is outside your area.');
        $ancestors = OrgUnit::query()->whereKey($orgUnit->ancestorIds())->with('level')->get()
            ->sortBy(fn (OrgUnit $u) => strlen($u->path))->values();

        return response()->json([
            'data' => OrgUnitResource::make($orgUnit->loadCount('children')),
            /** @var list<array{id: int, name: string, level: string}> */
            'ancestors' => $ancestors->map(fn (OrgUnit $u) => ['id' => $u->id, 'name' => $u->name, 'level' => $u->level->name])->all(),
        ]);
    }

    /** Add a unit under parent_id (only the top level's units have none). Gets a store when its level has stores. */
    public function storeUnit(Request $request, HierarchyScope $scope): OrgUnitResource
    {
        $this->ensureManager($scope);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'org_level_id' => ['required', 'integer', Rule::exists('org_levels', 'id')->where('organization_id', Tenant::id())],
            'parent_id' => ['nullable', 'integer', Rule::exists('org_units', 'id')->where('organization_id', Tenant::id())],
            /** Optional link to a real state. */
            'state_id' => ['nullable', 'integer', Rule::exists('states', 'id')],
            /** Optional link to a real LGA. */
            'lga_id' => ['nullable', 'integer', Rule::exists('lgas', 'id')],
        ]);

        return OrgUnitResource::make($this->hierarchy->addUnit($request->user()->organization, $data, $request->user())->loadCount('children'));
    }

    /** Rename, move under another parent (its whole subtree moves with it), relink, or close (is_active=false, once nothing active depends on it). */
    public function updateUnit(Request $request, OrgUnit $orgUnit, HierarchyScope $scope): OrgUnitResource
    {
        $this->ensureManager($scope);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'parent_id' => ['sometimes', 'nullable', 'integer', Rule::exists('org_units', 'id')->where('organization_id', Tenant::id())],
            'state_id' => ['sometimes', 'nullable', 'integer', Rule::exists('states', 'id')],
            'lga_id' => ['sometimes', 'nullable', 'integer', Rule::exists('lgas', 'id')],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return OrgUnitResource::make($this->hierarchy->updateUnit($orgUnit, $data, $request->user())->loadCount('children'));
    }

    // ---------------------------------------------------------------- roles

    public function storeRole(Request $request, HierarchyScope $scope): RoleResource
    {
        $this->ensureManager($scope);

        return RoleResource::make($this->hierarchy->addRole($request->user()->organization, $this->roleRules($request, null), $request->user()));
    }

    public function updateRole(Request $request, Role $role, HierarchyScope $scope): RoleResource
    {
        $this->ensureManager($scope);

        return RoleResource::make($this->hierarchy->updateRole($role, $this->roleRules($request, $role), $request->user()));
    }

    /** @return array<string, mixed> */
    private function roleRules(Request $request, ?Role $role): array
    {
        $required = $role ? 'sometimes' : 'required';
        $scope = $request->input('scope', $role?->scope?->value);

        return $request->validate([
            'name' => [$required, 'string', 'max:100', Rule::unique('roles', 'name')->where('organization_id', Tenant::id())->ignore($role)],
            /** organization (everywhere), unit (a unit at org_level_id and below), or facility (one outlet). */
            'scope' => [$required, Rule::enum(RoleScope::class)],
            'org_level_id' => [$scope === RoleScope::Unit->value && ! $role ? 'required' : 'nullable', 'integer', Rule::exists('org_levels', 'id')->where('organization_id', Tenant::id())],
            /** Operations from GET /hierarchy's permissions. */
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', Rule::in(Permission::values())],
            /** Roles its holders may give and manage (needs manage_users). */
            'manageable_role_ids' => ['sometimes', 'array'],
            'manageable_role_ids.*' => ['integer', Rule::exists('roles', 'id')->where('organization_id', Tenant::id())],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    // ---------------------------------------------------------------- helpers

    private function ensureManager(HierarchyScope $scope): void
    {
        abort_unless($scope->can(Permission::ManageHierarchy), 403, 'Only your organization’s admins change its hierarchy and roles.');
    }

    private function visibleUnits(HierarchyScope $scope)
    {
        return match (true) {
            $scope->isNational() => OrgUnit::query(),
            $scope->unit() !== null => OrgUnit::query()->subtreeOf($scope->unit()),
            default => OrgUnit::query()->whereRaw('1 = 0'),
        };
    }

    private function canSee(HierarchyScope $scope, OrgUnit $unit): bool
    {
        return $scope->isNational() || ($scope->unit()?->contains($unit) ?? false);
    }
}
