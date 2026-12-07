<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveFacilityRequest;
use App\Http\Resources\FacilityResource;
use App\Models\Facility;
use App\Models\Lga;
use App\Services\CatalogService;
use App\Support\AuditLog;
use App\Support\HierarchyScope;
use App\Support\PlanLimits;
use App\Models\OrgUnit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class FacilityController extends Controller
{
    /** SDPs in an LGA (the LGA's store is not listed). */
    public function index(Lga $lga, HierarchyScope $scope): AnonymousResourceCollection
    {
        Gate::authorize('view', $lga);

        return FacilityResource::collection(
            $scope->scopeFacilities($lga->facilities()->servicePoints()->getQuery())->with('lga.state')->orderBy('name')->get()
        );
    }

    /**
     * Outlets (and, with stores=1, stores) in the caller's area, by name:
     * on one unit (org_unit_id), anywhere below one (within_unit_id), or
     * matching q. At most 100.
     */
    public function search(Request $request, HierarchyScope $scope): AnonymousResourceCollection
    {
        $this->queryBooleans($request, 'stores', 'include_inactive');
        $filters = $request->validate([
            /** Name contains. */
            'q' => ['nullable', 'string', 'max:100'],
            /** On this unit itself. */
            'org_unit_id' => ['nullable', 'integer'],
            /** On this unit or anywhere below it. */
            'within_unit_id' => ['nullable', 'integer'],
            /** Include stores too. */
            'stores' => ['nullable', 'boolean'],
            'include_inactive' => ['nullable', 'boolean'],
        ]);
        $within = ! empty($filters['within_unit_id']) ? OrgUnit::find($filters['within_unit_id']) : null;

        return FacilityResource::collection(
            $scope->scopeFacilities(Facility::query())
                ->when(! $request->boolean('stores'), fn ($q) => $q->servicePoints())
                ->when(! $request->boolean('include_inactive'), fn ($q) => $q->where('is_active', true))
                ->when($filters['q'] ?? null, fn ($q, $term) => $q->where('name', 'like', "%{$term}%"))
                ->when($filters['org_unit_id'] ?? null, fn ($q, $id) => $q->where('org_unit_id', $id))
                ->when(! empty($filters['within_unit_id']), fn ($q) => $within
                    ? $q->whereIn('org_unit_id', OrgUnit::query()->subtreeOf($within)->select('id'))
                    : $q->whereRaw('1 = 0'))
                ->with(['lga.state', 'state', 'orgUnit.level'])->orderBy('name')->limit(100)->get()
        );
    }

    public function show(Facility $facility): FacilityResource
    {
        Gate::authorize('view', $facility);

        return FacilityResource::make($facility);
    }

    /** Add a facility (SDP) to an LGA (admin). The free plan has one open facility (402). */
    public function store(SaveFacilityRequest $request, CatalogService $catalog): FacilityResource
    {
        if ($request->boolean('is_active', true)) {
            PlanLimits::ensureFacilityAllowed($request->user()->organization);
        }

        return FacilityResource::make($catalog->addFacility([...$request->validated(), 'is_active' => $request->boolean('is_active', true)]));
    }

    /** Change a facility's details, or close it with is_active=false (admin). Never deleted. */
    public function update(SaveFacilityRequest $request, Facility $facility): FacilityResource
    {
        if ($request->has('is_active') && $request->boolean('is_active') && ! $facility->is_active) {
            PlanLimits::ensureFacilityAllowed($request->user()->organization, $facility);
        }

        DB::transaction(function () use ($request, $facility) {
            $facility->update($request->validated());
            if ($changes = AuditLog::diff($facility)) {
                $action = isset($changes['is_active']) ? ($facility->is_active ? 'facility.reopened' : 'facility.closed') : 'facility.updated';
                $verb = ['facility.reopened' => 'reopened', 'facility.closed' => 'closed', 'facility.updated' => 'details changed'][$action];
                AuditLog::record($action, "Facility {$facility->name} {$verb}", $facility, $facility, $changes);
            }
        });

        return FacilityResource::make($facility);
    }
}
