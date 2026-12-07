<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One tier of an organization's hierarchy, top (depth 0) down: Federal,
 * State, LGA by default; Headquarters, Region, State, Branch for another.
 * The default template's levels carry a key (national, state, lga) tying
 * them to Nigeria's states and LGAs.
 */
class OrgLevel extends Model
{
    use BelongsToOrganization;

    public const NATIONAL = 'national';

    public const STATE = 'state';

    public const LGA = 'lga';

    protected $fillable = ['organization_id', 'name', 'depth', 'key', 'has_store', 'store_supplies_subtree'];

    protected $attributes = [
        'has_store' => true,
        'store_supplies_subtree' => false,
    ];

    protected function casts(): array
    {
        return [
            'depth' => 'integer',
            /** Each unit at this level gets a store. */
            'has_store' => 'boolean',
            /** Its stores may dispatch to outlets anywhere below, not only those attached to the unit itself. */
            'store_supplies_subtree' => 'boolean',
        ];
    }

    public function units(): HasMany
    {
        return $this->hasMany(OrgUnit::class);
    }
}
