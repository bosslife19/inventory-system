<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SalesPeriodRequest;
use App\Models\Facility;
use App\Models\Lga;
use App\Models\OrgUnit;
use App\Models\Sale;
use App\Models\State;
use App\Services\SalesAnalytics;
use App\Support\HierarchyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Point-of-sale takings, profit and best sellers for a dashboard: one
 * facility, or the facilities the caller can see in an LGA, state, unit or
 * the nation (docs/API_CONTRACT.md, "Sales dashboard").
 */
class SalesDashboardController extends Controller
{
    public function facility(SalesPeriodRequest $request, Facility $facility, SalesAnalytics $analytics): JsonResponse
    {
        Gate::authorize('viewAny', [Sale::class, $facility]);
        [$from, $to] = $request->period();

        return response()->json(['data' => $analytics->dashboard([$facility->id], $from, $to, $facility)]);
    }

    public function lga(SalesPeriodRequest $request, Lga $lga, HierarchyScope $scope, SalesAnalytics $analytics): JsonResponse
    {
        Gate::authorize('view', $lga);
        [$from, $to] = $request->period();
        $facilityIds = $scope->scopeFacilities($lga->facilities()->servicePoints()->getQuery())->select('facilities.id');

        return response()->json(['data' => $analytics->dashboard($facilityIds, $from, $to)]);
    }

    public function state(SalesPeriodRequest $request, State $state, HierarchyScope $scope, SalesAnalytics $analytics): JsonResponse
    {
        Gate::authorize('view', $state);
        [$from, $to] = $request->period();
        $facilityIds = $scope->scopeFacilities(Facility::query()->servicePoints())
            ->whereIn('facilities.lga_id', Lga::select('id')->where('state_id', $state->id))
            ->select('facilities.id');

        return response()->json(['data' => $analytics->dashboard($facilityIds, $from, $to)]);
    }

    public function federal(SalesPeriodRequest $request, HierarchyScope $scope, SalesAnalytics $analytics): JsonResponse
    {
        Gate::authorize('viewNational', State::class);
        [$from, $to] = $request->period();

        return response()->json([
            'data' => $analytics->dashboard($scope->scopeFacilities(Facility::query()->servicePoints())->select('facilities.id'), $from, $to),
        ]);
    }

    public function unit(SalesPeriodRequest $request, OrgUnit $orgUnit, HierarchyScope $scope, SalesAnalytics $analytics): JsonResponse
    {
        abort_unless($scope->isNational() || ($scope->unit()?->contains($orgUnit) ?? false), 403, 'That unit is outside your area.');
        [$from, $to] = $request->period();
        $facilityIds = $scope->scopeFacilities(Facility::query()->servicePoints())
            ->whereIn('facilities.org_unit_id', OrgUnit::query()->subtreeOf($orgUnit)->select('id'))
            ->select('facilities.id');

        return response()->json(['data' => $analytics->dashboard($facilityIds, $from, $to)]);
    }
}
