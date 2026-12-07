<?php

namespace App\Models;

use App\Enums\Permission;
use App\Enums\RoleScope;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A role in one organization: what its holders may do (permissions) and
 * where (scope: the organization, a unit at org_level_id and everything below
 * it, or one facility). The default template's five roles carry a key
 * (admin, federal_officer, state_officer, lga_officer, sdp_staff); the admin
 * role always has every permission and manages every role.
 */
class Role extends Model
{
    use BelongsToOrganization;

    public const ADMIN = 'admin';

    protected $fillable = ['organization_id', 'name', 'key', 'scope', 'org_level_id', 'permissions', 'manageable_role_ids', 'is_active'];

    protected $attributes = [
        'is_active' => true,
        'permissions' => '[]',
        'manageable_role_ids' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'scope' => RoleScope::class,
            'permissions' => 'array',
            'manageable_role_ids' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(OrgLevel::class, 'org_level_id')->withoutGlobalScope(OrgLevel::ORGANIZATION_SCOPE);
    }

    public function isAdmin(): bool
    {
        return $this->key === self::ADMIN;
    }

    public function isSystem(): bool
    {
        return $this->key !== null;
    }

    public function allows(Permission $permission): bool
    {
        return $this->isAdmin() || in_array($permission->value, $this->permissions ?? [], true);
    }

    /** The roles its holders may give and manage: every role for the admin. */
    public function manageableRoles(): Collection
    {
        $query = self::withoutGlobalScope(self::ORGANIZATION_SCOPE)->where('organization_id', $this->organization_id);

        return $this->isAdmin()
            ? $query->orderBy('id')->get()
            : ($this->allows(Permission::ManageUsers) ? $query->whereKey($this->manageable_role_ids ?? [])->orderBy('id')->get() : new Collection);
    }
}
