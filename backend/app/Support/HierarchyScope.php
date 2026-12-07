<?php

namespace App\Support;

use App\Enums\Permission;
use App\Enums\RoleScope;
use App\Enums\UserRole;
use App\Models\AuditEvent;
use App\Models\Facility;
use App\Models\Lga;
use App\Models\OrgUnit;
use App\Models\Role;
use App\Models\State;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What part of the hierarchy a user can see, and what they may do there
 * (docs/ROLES_AND_PERMISSIONS.md). Their role says where they work — the
 * whole organization, one unit and everything below it, or one facility —
 * and which operations they may perform. Never above or sideways, and only
 * in their own organization.
 *
 * Used by the ScopeToHierarchy middleware (to filter lists) and by every
 * policy (to authorize single records), so there is exactly one definition.
 * It filters by organization itself rather than leaning on Tenant, because
 * the scheduled commands use it with none set. The platform owner sees no
 * organization's data at all.
 */
final class HierarchyScope
{
    private ?Role $role = null;

    private ?OrgUnit $unit = null;

    private bool $loaded = false;

    public function __construct(public readonly User $user) {}

    public static function for(User $user): self
    {
        return new self($user);
    }

    // ---------------------------------------------------------------- role and place

    /** The user's role in their organization; null for the platform owner. */
    public function role(): ?Role
    {
        $this->load();

        return $this->role;
    }

    /** The unit a unit-scoped role works in. */
    public function unit(): ?OrgUnit
    {
        $this->load();

        return $this->unit;
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }
        $this->loaded = true;
        if ($this->user->role_id) {
            $this->role = Role::withoutGlobalScope(Role::ORGANIZATION_SCOPE)->find($this->user->role_id);
        }
        if ($this->user->org_unit_id && $this->role?->is_active && $this->role->scope === RoleScope::Unit) {
            $this->unit = OrgUnit::withoutGlobalScope(OrgUnit::ORGANIZATION_SCOPE)->find($this->user->org_unit_id);
        }
    }

    private function scopeKind(): ?RoleScope
    {
        $role = $this->role();

        return $role?->is_active ? $role->scope : null;
    }

    /** May the user perform this operation (somewhere in their scope)? */
    public function can(Permission $permission): bool
    {
        return $this->scopeKind() !== null && $this->role()->allows($permission);
    }

    /** Organization-wide, or at the top unit: sees every facility in the organization. */
    public function isNational(): bool
    {
        return match ($this->scopeKind()) {
            RoleScope::Organization => true,
            RoleScope::Unit => $this->unit()?->isRoot() ?? false,
            default => false,
        };
    }

    private function organizationId(): ?int
    {
        return $this->user->organization_id;
    }

    /** In the user's organization (the owner is in none). */
    private function ownsFacility(Facility $facility): bool
    {
        return $this->organizationId() !== null && $facility->organization_id === $this->organizationId();
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    private function inOrganization(Builder $query): Builder
    {
        return $this->organizationId() === null
            ? $query->whereRaw('1 = 0')
            : $query->where($query->qualifyColumn('organization_id'), $this->organizationId());
    }

    /** Ids of the user's unit and everything below it, as a subquery. */
    private function subtreeUnitIds(): \Illuminate\Database\Eloquent\Builder
    {
        return OrgUnit::withoutGlobalScope(OrgUnit::ORGANIZATION_SCOPE)->subtreeOf($this->unit())->select('id');
    }

    /** Units in the user's subtree, for questions like "which states does it cover?". */
    private function subtreeUnits(): Builder
    {
        return OrgUnit::withoutGlobalScope(OrgUnit::ORGANIZATION_SCOPE)->subtreeOf($this->unit());
    }

    private function unitInSubtree(?int $unitId): bool
    {
        if ($unitId === null || $this->unit() === null) {
            return false;
        }
        $other = OrgUnit::withoutGlobalScope(OrgUnit::ORGANIZATION_SCOPE)->find($unitId);

        return $other !== null && $this->unit()->contains($other);
    }

    // ---------------------------------------------------------------- seeing

    public function canViewState(State $state): bool
    {
        return $this->isNational()
            || ($this->scopeKind() === RoleScope::Unit && $this->unit() !== null
                && $this->subtreeUnits()->where('state_id', $state->id)->whereNull('lga_id')->exists());
    }

    public function canViewLga(Lga $lga): bool
    {
        return $this->isNational()
            || ($this->scopeKind() === RoleScope::Unit && $this->unit() !== null
                && $this->subtreeUnits()->where('lga_id', $lga->id)->exists());
    }

    /** Outlets and stores alike: anything on the user's unit or below it, their own facility, or everything. */
    public function canViewFacility(Facility $facility): bool
    {
        if (! $this->ownsFacility($facility)) {
            return false;
        }

        return match ($this->scopeKind()) {
            RoleScope::Organization => true,
            RoleScope::Unit => $this->isNational() || $this->unitInSubtree($facility->org_unit_id),
            RoleScope::Facility => $this->user->facility_id === $facility->id,
            null => false,
        };
    }

    /**
     * The store a unit-scoped officer keeps the Stock Card of: their unit's.
     * Null for facility staff and organization-wide roles (admins may record
     * anywhere, but have no store of their own).
     */
    public function ownStore(): ?Facility
    {
        if ($this->scopeKind() !== RoleScope::Unit || $this->unit() === null) {
            return null;
        }

        return Facility::withoutGlobalScope(Facility::ORGANIZATION_SCOPE)
            ->where('org_unit_id', $this->unit()->id)->where('is_store', true)->orderBy('id')->first();
    }

    /** Keeps this facility's Stock Card: facility staff at their facility, officers at their unit's store, organization-wide roles anywhere. */
    public function canOperate(Facility $facility): bool
    {
        if (! $this->ownsFacility($facility)) {
            return false;
        }

        return match ($this->scopeKind()) {
            RoleScope::Organization => true,
            RoleScope::Facility => $this->user->facility_id === $facility->id,
            RoleScope::Unit => $facility->isStore() && $this->unit() !== null && $facility->org_unit_id === $this->unit()->id,
            null => false,
        };
    }

    /** canOperate() and the role has the operation. */
    public function canDo(Permission $permission, Facility $facility): bool
    {
        return $this->can($permission) && $this->canOperate($facility);
    }

    // ---------------------------------------------------------------- list filters

    /** @param Builder<State> $query */
    public function scopeStates(Builder $query): Builder
    {
        return match (true) {
            $this->isNational() => $query,
            $this->scopeKind() === RoleScope::Unit && $this->unit() !== null => $query->whereIn('id', $this->subtreeUnits()->whereNull('lga_id')->whereNotNull('state_id')->select('state_id')),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /** @param Builder<Lga> $query */
    public function scopeLgas(Builder $query): Builder
    {
        return match (true) {
            $this->isNational() => $query,
            $this->scopeKind() === RoleScope::Unit && $this->unit() !== null => $query->whereIn('id', $this->subtreeUnits()->whereNotNull('lga_id')->select('lga_id')),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /** @param Builder<Facility> $query */
    public function scopeFacilities(Builder $query): Builder
    {
        $query = $this->inOrganization($query);
        if ($this->user->role === UserRole::Owner || $this->isNational()) {
            return $query;
        }

        return match ($this->scopeKind()) {
            RoleScope::Unit => $this->unit() ? $query->whereIn('facilities.org_unit_id', $this->subtreeUnitIds()) : $query->whereRaw('1 = 0'),
            RoleScope::Facility => $query->whereKey($this->user->facility_id),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * The audit log entries this user may read: their own part of the
     * hierarchy and below, by where each event happened. Entries with no
     * place (the product catalog, organization-wide accounts) are for the
     * top of the organization.
     *
     * @param  Builder<AuditEvent>  $query
     */
    public function scopeAuditEvents(Builder $query): Builder
    {
        $query = $this->inOrganization($query);
        if ($this->user->role === UserRole::Owner || $this->isNational()) {
            return $query;
        }

        return match ($this->scopeKind()) {
            RoleScope::Unit => $this->unit() ? $query->whereIn('org_unit_id', $this->subtreeUnitIds()) : $query->whereRaw('1 = 0'),
            RoleScope::Facility => $query->where('facility_id', $this->user->facility_id),
            default => $query->whereRaw('1 = 0'),
        };
    }

    // ---------------------------------------------------------------- account management
    // Each role lists the roles its holders may create and manage (the admin
    // every one), in their own part of the hierarchy. By default each officer
    // manages the level below (docs/ROLES_AND_PERMISSIONS.md).

    /** @return Collection<int, Role> */
    public function manageableRoleModels(): Collection
    {
        return $this->scopeKind() === null ? new Collection : $this->role()->manageableRoles();
    }

    /** @return list<UserRole> the default template's roles among them */
    public function manageableRoles(): array
    {
        return $this->manageableRoleModels()
            ->filter(fn (Role $role) => $role->key !== null)
            ->map(fn (Role $role) => UserRole::from($role->key))
            ->values()->all();
    }

    public function canManageUsers(): bool
    {
        return $this->manageableRoleModels()->isNotEmpty();
    }

    /** Accounts this user may see and change: the roles they manage, in their area. Never their own: that's /auth/password. */
    public function scopeManagedUsers(Builder $query): Builder
    {
        $this->inOrganization($query)->whereKeyNot($this->user->id)
            ->whereIn('role_id', $this->manageableRoleModels()->modelKeys());

        if ($this->isNational() || $this->scopeKind() !== RoleScope::Unit) {
            return $this->scopeKind() === RoleScope::Facility ? $query->whereRaw('1 = 0') : $query;
        }

        return $query->where(fn (Builder $q) => $q
            ->whereIn('org_unit_id', $this->subtreeUnitIds())
            ->orWhereIn('facility_id', Facility::withoutGlobalScope(Facility::ORGANIZATION_SCOPE)->select('id')->whereIn('org_unit_id', $this->subtreeUnitIds())));
    }

    public function canManageUser(User $target): bool
    {
        return $this->scopeManagedUsers(User::query())->whereKey($target->id)->exists();
    }

    /**
     * May this user give an account $role anchored at $nodeId (facility id
     * for sdp_staff, LGA id, state id; null for federal / admin)? Null when
     * allowed, else the reason. The node must exist and sit in the caller's area.
     */
    public function assignmentError(UserRole $role, ?int $nodeId): ?string
    {
        if (! in_array($role, $this->manageableRoles(), true)) {
            return 'You can’t create or manage '.str_replace('_', ' ', $role->value).' accounts.';
        }

        $model = $this->manageableRoleModels()->firstWhere('key', $role->value);

        return match ($role) {
            UserRole::SdpStaff => match (true) {
                ($facility = $nodeId ? Facility::find($nodeId) : null) === null || ! $this->ownsFacility($facility) => 'Choose the facility this account works at.',
                $facility->isStore() => 'Stores are kept by LGA, State and Federal officers; choose a facility (SDP).',
                ! $this->isNational() && ! $this->canViewFacility($facility) => 'That facility is outside your LGA.',
                default => null,
            },
            UserRole::LgaOfficer => match (true) {
                ($lga = $nodeId ? Lga::find($nodeId) : null) === null => 'Choose the LGA this account covers.',
                ! $this->canViewLga($lga) => 'That LGA is outside your state.',
                default => null,
            },
            UserRole::StateOfficer => match (true) {
                ($state = $nodeId ? State::find($nodeId) : null) === null => 'Choose the state this account covers.',
                ! $this->canViewState($state) => 'That state is outside your area.',
                default => null,
            },
            UserRole::FederalOfficer, UserRole::Admin => $model ? null : 'You can’t create or manage '.str_replace('_', ' ', $role->value).' accounts.',
            UserRole::Owner, UserRole::Officer, UserRole::Staff => 'Choose one of your organization’s roles.',
        };
    }

    /**
     * May this user give an account the organization's $role, working at
     * $unitId (unit-scoped roles, at the role's level) or $facilityId
     * (facility-scoped roles, an outlet)? Null when allowed, else
     * [field, reason].
     *
     * @return array{string, string}|null
     */
    public function roleAssignmentError(Role $role, ?int $unitId, ?int $facilityId): ?array
    {
        if (! $this->manageableRoleModels()->contains('id', $role->id) || ! $role->is_active) {
            return ['role_id', "You can’t give accounts the {$role->name} role."];
        }

        return match ($role->scope) {
            RoleScope::Organization => null,
            RoleScope::Unit => match (true) {
                ($unit = $unitId ? OrgUnit::find($unitId) : null) === null => ['org_unit_id', "Choose where this {$role->name} works."],
                $role->org_level_id !== null && $unit->org_level_id !== $role->org_level_id => ['org_unit_id', "A {$role->name} works at the {$role->level?->name} level."],
                ! $this->isNational() && ! ($this->scopeKind() === RoleScope::Unit && $this->unit()?->contains($unit)) => ['org_unit_id', 'That unit is outside your area.'],
                default => null,
            },
            RoleScope::Facility => match (true) {
                ($facility = $facilityId ? Facility::find($facilityId) : null) === null => ['facility_id', 'Choose the facility this account works at.'],
                $facility->isStore() => ['facility_id', 'Stores are kept by the officers of their unit; choose a facility.'],
                ! $this->canViewFacility($facility) => ['facility_id', 'That facility is outside your area.'],
                default => null,
            },
        };
    }
}
