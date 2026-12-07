<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\AreaStockSummaryResource;
use App\Http\Resources\FacilityStockSummaryResource;
use App\Http\Resources\ProductRollupResource;
use App\Models\Facility;
use App\Models\Lga;
use App\Models\OrgUnit;
use App\Models\State;
use App\Services\RollupService;
use App\Services\StockStatusService;
use App\Support\HierarchyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * State and Federal rollups: the LGA summary's shape one level up, with
 * LGAs / States as children. Aggregated from facility_product_status.
 * SDPs only: the stores' own Stock Cards are not part of the rollup.
 */
class RollupSummaryController extends Controller
{
    /** State rollup: how many facilities carry each flag, per-product totals, and the LGAs worst first. */
    public function state(State $state, HierarchyScope $scope, RollupService $rollups): JsonResponse
    {
        Gate::authorize('view', $state);

        $facilities = $scope->scopeFacilities(Facility::query()->servicePoints())
            ->whereIn('facilities.lga_id', Lga::select('id')->where('state_id', $state->id));
        $lgas = $scope->scopeLgas($state->lgas()->getQuery())->orderBy('name')->get();
        $summary = $rollups->summarize($facilities, $lgas, 'lga_id');

        return response()->json([
            'data' => [
                'node' => [
                    'level' => 'state',
                    'id' => $state->id,
                    'name' => $state->name,
                    'parent' => ['level' => 'country', 'id' => null, 'name' => 'Nigeria'],
                    /** The state's own store (its Stock Card is not part of this rollup). */
                    'store' => $this->storeRef(Facility::storeForState($state)),
                ],
                /** @var int */
                'child_count' => $lgas->count(),
                'facility_count' => $summary['facility_count'],
                /** Number of facilities with at least one product carrying each flag. */
                'facility_counts' => $summary['facility_counts'],
                /** Facilities by their most serious issue, each counted once. */
                'facility_status' => $summary['facility_status']->toArray(),
                'products' => ProductRollupResource::collection($summary['products']),
                /** Child LGAs, worst first. */
                'children' => AreaStockSummaryResource::collection($summary['children']),
            ],
        ]);
    }

    /** National rollup: every state, worst first. */
    public function federal(HierarchyScope $scope, RollupService $rollups): JsonResponse
    {
        Gate::authorize('viewNational', State::class);

        $states = $scope->scopeStates(State::query())->orderBy('name')->get();
        $summary = $rollups->summarize($scope->scopeFacilities(Facility::query()->servicePoints()), $states, 'state_id');

        return response()->json([
            'data' => [
                'node' => [
                    'level' => 'country', 'id' => null, 'name' => 'Nigeria', 'parent' => null,
                    /** The national store (its Stock Card is not part of this rollup). */
                    'store' => $this->storeRef(Facility::nationalStore()),
                ],
                /** @var int */
                'child_count' => $states->count(),
                'facility_count' => $summary['facility_count'],
                /** Number of facilities with at least one product carrying each flag. */
                'facility_counts' => $summary['facility_counts'],
                /** Facilities by their most serious issue, each counted once. */
                'facility_status' => $summary['facility_status']->toArray(),
                'products' => ProductRollupResource::collection($summary['products']),
                /** Child states, worst first. */
                'children' => AreaStockSummaryResource::collection($summary['children']),
            ],
        ]);
    }

    /**
     * Any unit's rollup, for an organization's own hierarchy (the default one
     * too): the same shape as the State / Federal ones, with the units
     * directly below as children, plus the outlets on the unit itself.
     * Outlets anywhere below count; stores never do.
     */
    public function unit(OrgUnit $orgUnit, HierarchyScope $scope, RollupService $rollups, StockStatusService $status): JsonResponse
    {
        abort_unless($scope->isNational() || ($scope->unit()?->contains($orgUnit) ?? false), 403, 'That unit is outside your area.');

        $orgUnit->loadMissing(['level', 'parent']);
        $subtree = OrgUnit::query()->subtreeOf($orgUnit)->pluck('path', 'id');
        $children = $orgUnit->children()->with('level')->where('is_active', true)->orderBy('name')->get();
        $depth = substr_count($orgUnit->path, '/');

        $facilities = $scope->scopeFacilities(Facility::query()->servicePoints())->whereIn('facilities.org_unit_id', $subtree->keys());
        // A facility's child unit is the next id along its unit's path.
        $childOf = function (object $row) use ($subtree, $depth): ?int {
            $parts = explode('/', trim($subtree[$row->org_unit_id] ?? '', '/'));

            return isset($parts[$depth - 1]) ? (int) $parts[$depth - 1] : null;
        };
        $summary = $rollups->summarize($facilities, $children, $childOf);

        $outlets = $scope->scopeFacilities(Facility::query()->servicePoints())->where('facilities.org_unit_id', $orgUnit->id)->get();
        $store = $orgUnit->store();

        return response()->json([
            'data' => [
                'node' => [
                    'level' => 'unit',
                    'id' => $orgUnit->id,
                    'name' => $orgUnit->name,
                    /** Its level's name ("Region", "LGA"). */
                    'level_name' => $orgUnit->level->name,
                    /** @var array{level: 'unit', id: int, name: string}|null */
                    'parent' => $orgUnit->parent ? ['level' => 'unit', 'id' => $orgUnit->parent->id, 'name' => $orgUnit->parent->name] : null,
                    /**
                     * The unit's own store (its Stock Card is not part of this rollup).
                     *
                     * @var array{id: int, name: string}|null
                     */
                    'store' => $store ? $this->storeRef($store) : null,
                ],
                /** @var int */
                'child_count' => $children->count(),
                'facility_count' => $summary['facility_count'],
                /** Number of facilities with at least one product carrying each flag. */
                'facility_counts' => $summary['facility_counts'],
                /** Facilities by their most serious issue, each counted once. */
                'facility_status' => $summary['facility_status']->toArray(),
                'products' => ProductRollupResource::collection($summary['products']),
                /** Child units, worst first. */
                'children' => AreaStockSummaryResource::collection($summary['children']),
                /** Outlets on this unit itself (not below it), worst first. */
                'outlets' => FacilityStockSummaryResource::collection($status->rollup($status->forFacilities($outlets))['facilities']),
            ],
        ]);
    }

    /** @return array{id: int, name: string} */
    private function storeRef(Facility $store): array
    {
        return ['id' => $store->id, 'name' => $store->name];
    }
}
