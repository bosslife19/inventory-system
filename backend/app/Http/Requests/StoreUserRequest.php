<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Models\Role;
use App\Models\User;
use App\Support\HierarchyScope;
use App\Support\Tenant;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * POST /users. The role is given either as one of the organization's roles
 * (role_id, with org_unit_id or facility_id as its scope needs), or — on
 * the default hierarchy — as a role key with its facility / LGA / state.
 */
class StoreUserRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::forUser($this->user())->inspect('create', User::class);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => strtolower(trim($this->input('email')))]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            /** A default-hierarchy role key; or give role_id instead. */
            'role' => ['required_without:role_id', 'nullable', Rule::enum(UserRole::class)],
            /** One of the organization's roles (GET /hierarchy); or give role instead. */
            'role_id' => ['required_without:role', 'nullable', 'integer', Rule::exists('roles', 'id')->where('organization_id', Tenant::id())],
            /** Unit-scoped roles (role_id): the unit they work in, at the role's level. */
            'org_unit_id' => ['nullable', 'integer'],
            /** Facility staff: the facility (outlet) they work at. */
            'facility_id' => ['nullable', 'integer'],
            /** Required for lga_officer. */
            'lga_id' => ['nullable', 'integer'],
            /** Required for state_officer. */
            'state_id' => ['nullable', 'integer'],
            /** Leave out to have one generated. Either way it must be changed at first sign-in. */
            'temporary_password' => ['nullable', 'string', 'min:8', 'max:100'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->hasAny(['role', 'role_id'])) {
                    return;
                }
                $scope = HierarchyScope::for($this->user());

                if ($role = $this->roleModel()) {
                    if ($error = $scope->roleAssignmentError($role, $this->integer('org_unit_id') ?: null, $this->integer('facility_id') ?: null)) {
                        $validator->errors()->add(...$error);
                    }

                    return;
                }

                $role = UserRole::from((string) $this->input('role'));
                $column = $role->nodeColumn();
                $error = $scope->assignmentError($role, $column ? $this->integer($column) ?: null : null);
                if ($error) {
                    $validator->errors()->add(in_array($role, $scope->manageableRoles(), true) ? ($column ?? 'role') : 'role', $error);
                }
            },
        ];
    }

    /** The organization's role, when given by role_id. */
    public function roleModel(): ?Role
    {
        return $this->filled('role_id') ? Role::find($this->integer('role_id')) : null;
    }
}
