<?php

namespace App\Http\Resources;

use App\Models\OrgLevel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One tier of the organization's hierarchy, top (depth 0) down.
 *
 * @mixin OrgLevel
 */
class OrgLevelResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            /** 0 = the top. */
            'depth' => $this->depth,
            /**
             * Set on the default hierarchy's levels (tied to Nigeria's states and LGAs).
             *
             * @var 'national'|'state'|'lga'|null
             */
            'key' => $this->key,
            /** Each unit at this level gets a store. */
            'has_store' => $this->has_store,
            /** Its stores dispatch to outlets anywhere below, not only those on the unit itself. */
            'store_supplies_subtree' => $this->store_supplies_subtree,
            /** @var int */
            'unit_count' => $this->whenCounted('units', fn () => (int) $this->units_count, fn () => $this->units()->count()),
        ];
    }
}
