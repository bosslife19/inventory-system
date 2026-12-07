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
 * PUT /users/{user} — any subset of the fields; role and place are checked
 * together. An account on one of the organization's own roles (or one given
 * role_id) is checked by role_id with org_unit_id / facility_id; a
 * default-hierarchy one by role key with its facility / LGA / state.
 */
class UpdateUserRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::forUser($this->user())->inspect('update', $this->target());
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
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->target())],
            'role' => ['sometimes', 'required', Rule::enum(UserRole::class)],
            'role_id' => ['sometimes', 'required', 'integer', Rule::exists('roles', 'id')->where('organization_id', Tenant::id())],
            'org_unit_id' => ['nullable', 'integer'],
            'facility_id' => ['nullable', 'integer'],
            'lga_id' => ['nullable', 'integer'],
            'state_id' => ['nullable', 'integer'],
            /** false deactivates the account and signs it out everywhere; true reactivates it. */
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $touchesAnchor = $this->hasAny(['role', 'role_id', 'org_unit_id', 'facility_id', 'lga_id', 'state_id']);
                if (! $touchesAnchor || $validator->errors()->hasAny(['role', 'role_id'])) {
                    return;
                }
                $target = $this->target();
                $scope = HierarchyScope::for($this->user());

                if ($role = $this->roleModel()) {
                    $unit = $this->has('org_unit_id') ? ($this->integer('org_unit_id') ?: null) : $target->org_unit_id;
                    $facility = $this->has('facility_id') ? ($this->integer('facility_id') ?: null) : $target->facility_id;
                    if ($error = $scope->roleAssignmentError($role, $unit, $facility)) {
                        $validator->errors()->add(...$error);
                    }

                    return;
                }

                $role = $this->has('role') ? UserRole::from($this->input('role')) : $target->role;
                $column = $role->nodeColumn();
                $node = $column ? ($this->has($column) ? $this->integer($column) : $target->{$column}) : null;
                $error = $scope->assignmentError($role, $node ?: null);
                if ($error) {
                    $validator->errors()->add(in_array($role, $scope->manageableRoles(), true) ? ($column ?? 'role') : 'role', $error);
                }
            },
        ];
    }

    /** The organization's role being given (role_id), or kept by an account already on one of its own roles. */
    public function roleModel(): ?Role
    {
        if ($this->filled('role_id')) {
            return Role::find($this->integer('role_id'));
        }

        $target = $this->target();

        return ! $this->has('role') && ! $target->role->isSystem() ? $target->roleModel : null;
    }

    public function target(): User
    {
        return $this->route('user');
    }
}
