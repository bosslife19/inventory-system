<?php

namespace App\Http\Resources;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\OrgUnit;
use App\Models\User;
use App\Support\HierarchyScope;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $this->loadMissing(['facility.lga.state', 'lga.state', 'state', 'organization', 'roleModel', 'orgUnit.level']);
        $scope = HierarchyScope::for($this->resource);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            /** A default-hierarchy role key, or officer / staff for one of the organization's own roles (see role_id). */
            'role' => $this->role,
            /** The organization's role; null for the platform owner. */
            'role_id' => $this->role_id,
            /** Its name, e.g. "LGA officer", "Regional manager". */
            'role_name' => $this->roleModel?->name,
            /**
             * Where the role works: the whole organization, a unit and everything below it, or one facility.
             *
             * @var 'organization'|'unit'|'facility'|null
             */
            'scope' => $this->roleModel?->scope?->value,
            /**
             * The operations the role may perform (docs/ROLES_AND_PERMISSIONS.md); empty for the owner.
             *
             * @var list<string>
             */
            'permissions' => $scope->role()?->isAdmin() ? Permission::values() : array_values($scope->role()?->permissions ?? []),
            /**
             * The unit a unit-scoped role works in, with its level and the names above it.
             *
             * @var array{id: int, name: string, level: array{id: int, name: string}, path: list<string>}|null
             */
            'org_unit' => $this->orgUnit ? [
                'id' => $this->orgUnit->id,
                'name' => $this->orgUnit->name,
                'level' => ['id' => $this->orgUnit->level->id, 'name' => $this->orgUnit->level->name],
                'path' => self::unitPath($this->orgUnit),
            ] : null,
            'facility_id' => $this->facility_id,
            'lga_id' => $this->lga_id,
            'state_id' => $this->state_id,
            /**
             * The hierarchy node this account is anchored at; drives which dashboard the client opens.
             *
             * @var array{level: 'facility'|'lga'|'state'|'national'|'unit', id: int|null, name: string, path: list<string>}
             */
            'node' => $this->node(),
            /**
             * The store whose Stock Card an LGA / State / Federal officer keeps; null for SDP staff and admins.
             *
             * @var array{id: int, name: string}|null
             */
            'store' => $this->store($scope),
            /** Deactivated accounts can't sign in. */
            'is_active' => $this->is_active,
            /** Still on a temporary password: clients send the user to change it before anything else. */
            'must_change_password' => $this->must_change_password,
            /**
             * False only for someone who signed up and hasn't confirmed their email yet: clients show a
             * "check your inbox" screen, and the API answers 403 email_verification_required until they do.
             */
            'email_verified' => ! $this->needsEmailVerification(),
            /** Their organization, its logo and what its plan unlocks; null for the platform owner. */
            'organization' => $this->organization ? MembershipResource::make($this->organization) : null,
        ];
    }

    /** @return array{level: 'facility'|'lga'|'state'|'national'|'unit', id: int|null, name: string, path: list<string>} */
    private function node(): array
    {
        return match ($this->role) {
            UserRole::SdpStaff, UserRole::Staff => [
                'level' => 'facility',
                'id' => $this->facility_id,
                'name' => $this->facility?->name ?? '',
                'path' => [...($this->facility?->lga
                    ? [$this->facility->lga->state->name, $this->facility->lga->name]
                    : ($this->facility?->orgUnit ? self::unitPath($this->facility->orgUnit) : [])), $this->facility?->name ?? ''],
            ],
            UserRole::Officer => $this->orgUnit ? [
                'level' => 'unit',
                'id' => $this->org_unit_id,
                'name' => $this->orgUnit->name,
                'path' => self::unitPath($this->orgUnit),
            ] : ['level' => 'national', 'id' => null, 'name' => $this->organization?->name ?? 'Nigeria', 'path' => [$this->organization?->name ?? 'Nigeria']],
            UserRole::LgaOfficer => [
                'level' => 'lga',
                'id' => $this->lga_id,
                'name' => $this->lga->name,
                'path' => [$this->lga->state->name, $this->lga->name],
            ],
            UserRole::StateOfficer => [
                'level' => 'state',
                'id' => $this->state_id,
                'name' => $this->state->name,
                'path' => [$this->state->name],
            ],
            default => ['level' => 'national', 'id' => null, 'name' => 'Nigeria', 'path' => ['Nigeria']],
        };
    }

    /**
     * Names from the top unit down to this one ("Nigeria", "Kaduna", "Kaduna North").
     *
     * @return list<string>
     */
    private static function unitPath(OrgUnit $unit): array
    {
        $names = OrgUnit::withoutGlobalScope(OrgUnit::ORGANIZATION_SCOPE)->whereKey($unit->ancestorIds())->pluck('name', 'id');

        return [...array_map(fn (int $id) => $names[$id] ?? '', array_reverse($unit->ancestorIds())), $unit->name];
    }

    /** @return array{id: int, name: string}|null */
    private function store(HierarchyScope $scope): ?array
    {
        $store = $scope->ownStore();

        return $store ? ['id' => $store->id, 'name' => $store->name] : null;
    }
}
