<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A place in an organization's hierarchy: the nation, a state, an LGA by
 * default; a region or a branch for another. It may be tagged with a real
 * state or LGA. `path` lists its ancestors and itself ("/1/5/40/") so a
 * subtree is one LIKE query. Facilities and stores belong to a unit at any
 * level; people with a unit-scoped role see it and everything below it.
 */
class OrgUnit extends Model
{
    use BelongsToOrganization;

    protected $fillable = ['organization_id', 'org_level_id', 'parent_id', 'name', 'state_id', 'lga_id', 'geo_key', 'path', 'is_active'];

    protected $attributes = [
        'is_active' => true,
        'path' => '/',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function level(): BelongsTo
    {
        // Always its own organization's, whichever Tenant is set.
        return $this->belongsTo(OrgLevel::class, 'org_level_id')->withoutGlobalScope(OrgLevel::ORGANIZATION_SCOPE);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id')->withoutGlobalScope(self::ORGANIZATION_SCOPE);
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }

    public function lga(): BelongsTo
    {
        return $this->belongsTo(Lga::class);
    }

    public function facilities(): HasMany
    {
        return $this->hasMany(Facility::class);
    }

    /** The unit's store, when it has one. */
    public function store(): ?Facility
    {
        return Facility::withoutGlobalScope(Facility::ORGANIZATION_SCOPE)
            ->where('org_unit_id', $this->id)->where('is_store', true)->first();
    }

    /** This unit and everything below it. */
    public function scopeSubtreeOf(Builder $query, self $unit): Builder
    {
        return $query->where('organization_id', $unit->organization_id)->where('path', 'like', $unit->path.'%');
    }

    public function contains(self $other): bool
    {
        return $other->organization_id === $this->organization_id && str_starts_with($other->path, $this->path);
    }

    public function isRoot(): bool
    {
        return $this->parent_id === null;
    }

    /** Ancestor ids, nearest first (itself not included). */
    public function ancestorIds(): array
    {
        $ids = array_map('intval', array_filter(explode('/', $this->path)));
        array_pop($ids);

        return array_reverse($ids);
    }

    /** "Kaduna North LGA", "North-West Region". */
    public function label(): string
    {
        $level = $this->level?->name;

        return $level && ! str_ends_with(mb_strtolower($this->name), mb_strtolower($level)) ? "{$this->name} {$level}" : $this->name;
    }
}
