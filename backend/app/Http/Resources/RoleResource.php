<?php

namespace App\Http\Resources;

use App\Enums\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the organization's roles: where its holders work and what they may do.
 *
 * @mixin Role
 */
class RoleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            /**
             * Set on the default hierarchy's roles.
             *
             * @var 'admin'|'federal_officer'|'state_officer'|'lga_officer'|'sdp_staff'|null
             */
            'key' => $this->key,
            'scope' => $this->scope,
            /** Unit-scoped roles: the level their units are at. */
            'org_level_id' => $this->org_level_id,
            /**
             * The operations it may perform (every one for the admin role).
             *
             * @var list<string>
             */
            'permissions' => $this->isAdmin() ? Permission::values() : array_values($this->permissions ?? []),
            /**
             * The roles its holders may give and manage, in their area (every one for the admin role).
             *
             * @var list<int>
             */
            'manageable_role_ids' => $this->manageableRoles()->modelKeys(),
            'is_active' => $this->is_active,
            /** A default-hierarchy role: its scope and level stay (the admin role's permissions too). */
            'is_system' => $this->isSystem(),
            /**
             * Active accounts with it.
             *
             * @var int
             */
            'user_count' => User::where('role_id', $this->id)->where('is_active', true)->count(),
        ];
    }
}
