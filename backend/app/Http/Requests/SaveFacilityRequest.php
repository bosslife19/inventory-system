<?php

namespace App\Http\Requests;

use App\Enums\Permission;
use App\Support\HierarchyScope;
use App\Models\Facility;
use App\Support\Tenant;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /facilities and PUT /facilities/{facility} (admin). SDPs only — the
 * LGA / State / National stores are created with their node and aren't
 * edited here. A facility stays in its LGA: its Stock Card history and
 * rollups belong there, so moving one means a new facility.
 */
class SaveFacilityRequest extends FormRequest
{
    public const TYPES = ['health_center', 'hospital', 'pharmacy', 'warehouse', 'other'];

    public function authorize(): Response
    {
        if (! HierarchyScope::for($this->user())->can(Permission::ManageFacilities)) {
            return Response::deny('Only admins manage facilities.');
        }

        return $this->facility()?->isStore()
            ? Response::deny('Stores are created with their LGA, state or the nation and can’t be edited here.')
            : Response::allow();
    }

    public function rules(): array
    {
        $facility = $this->facility();
        $required = $facility ? 'sometimes' : 'required';
        $lgaId = $facility?->lga_id ?? ($this->integer('lga_id') ?: null);
        $unitId = $facility?->org_unit_id ?? ($this->integer('org_unit_id') ?: null);
        // Unique among the facilities of its LGA, or of its unit when it has no LGA.
        $unique = Rule::unique('facilities', 'name')->where('organization_id', Tenant::id())->ignore($facility);
        $unique = $lgaId ? $unique->where('lga_id', $lgaId) : $unique->where('org_unit_id', $unitId);

        return [
            /** Create only: the LGA it sits in (default hierarchy); or give org_unit_id. */
            'lga_id' => $facility ? ['prohibited'] : ['required_without:org_unit_id', 'nullable', 'integer', Rule::exists('lgas', 'id')],
            /** The unit it belongs to, at any level; defaults to its LGA's unit. Can be changed later (moving it within the hierarchy). */
            'org_unit_id' => [$facility ? 'sometimes' : 'required_without:lga_id', 'nullable', 'integer', Rule::exists('org_units', 'id')->where('organization_id', Tenant::id())->where('is_active', true)],
            'name' => [$required, 'string', 'max:255', $unique],
            'type' => [$required, Rule::in(self::TYPES)],
            'address' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'phone' => ['nullable', 'string', 'max:30'],
            /** false closes it: no new Stock Card entries, history kept. */
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.unique' => 'There is already a facility with this name in that LGA.',
            'lga_id.prohibited' => 'A facility can’t move to another LGA.',
        ];
    }

    public function facility(): ?Facility
    {
        return $this->route('facility');
    }
}
