<?php

namespace App\Http\Requests;

use App\Enums\Permission;
use App\Enums\RoleScope;
use App\Models\Role;
use App\Support\HierarchyScope;
use App\Support\Tenant;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /roles and PUT /roles/{role} (manage_hierarchy). On update every field is optional. */
class SaveRoleRequest extends FormRequest
{
    public function authorize(): Response
    {
        return HierarchyScope::for($this->user())->can(Permission::ManageHierarchy)
            ? Response::allow()
            : Response::deny('Only your organization’s admins change its hierarchy and roles.');
    }

    public function rules(): array
    {
        $role = $this->role();
        $required = $role ? 'sometimes' : 'required';
        $scope = $this->input('scope', $role?->scope?->value);

        return [
            'name' => [$required, 'string', 'max:100', Rule::unique('roles', 'name')->where('organization_id', Tenant::id())->ignore($role)],
            /** organization (everywhere), unit (a unit at org_level_id and below), or facility (one outlet). */
            'scope' => [$required, Rule::enum(RoleScope::class)],
            /** Unit-scoped roles: the level their units are at. */
            'org_level_id' => [$scope === RoleScope::Unit->value && ! $role ? 'required' : 'nullable', 'integer', Rule::exists('org_levels', 'id')->where('organization_id', Tenant::id())],
            /**
             * Operations from GET /hierarchy's permissions.
             *
             * @var list<string>
             */
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', Rule::in(Permission::values())],
            /**
             * Roles its holders may give and manage (needs manage_users).
             *
             * @var list<int>
             */
            'manageable_role_ids' => ['sometimes', 'array'],
            'manageable_role_ids.*' => ['integer', Rule::exists('roles', 'id')->where('organization_id', Tenant::id())],
            /** false withdraws it (not while active accounts have it). */
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function role(): ?Role
    {
        return $this->route('role');
    }
}
