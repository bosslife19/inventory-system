<?php

namespace App\Http\Resources;

use App\Models\Facility;
use App\Models\OrgUnit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A unit in the organization's hierarchy (a state, a region, a branch…).
 *
 * @mixin OrgUnit
 */
class OrgUnitResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $this->loadMissing(['level', 'state', 'lga']);
        $store = $this->store();

        return [
            'id' => $this->id,
            'name' => $this->name,
            /** @var array{id: int, name: string, depth: int} */
            'level' => ['id' => $this->level->id, 'name' => $this->level->name, 'depth' => $this->level->depth],
            'parent_id' => $this->parent_id,
            /**
             * The real state it's tied to, if any.
             *
             * @var array{id: int, name: string}|null
             */
            'state' => $this->state ? ['id' => $this->state->id, 'name' => $this->state->name] : null,
            /**
             * The real LGA it's tied to, if any.
             *
             * @var array{id: int, name: string}|null
             */
            'lga' => $this->lga ? ['id' => $this->lga->id, 'name' => $this->lga->name] : null,
            'is_active' => $this->is_active,
            /**
             * Its store, when its level has stores.
             *
             * @var array{id: int, name: string}|null
             */
            'store' => $store ? ['id' => $store->id, 'name' => $store->name] : null,
            /** @var int */
            'child_count' => $this->whenCounted('children', fn () => (int) $this->children_count, fn () => $this->children()->count()),
            /**
             * Outlets (not stores) on this unit itself.
             *
             * @var int
             */
            'facility_count' => Facility::withoutGlobalScope(Facility::ORGANIZATION_SCOPE)->where('org_unit_id', $this->id)->where('is_store', false)->count(),
        ];
    }
}
