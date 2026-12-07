<?php

namespace App\Models;

use App\Enums\StoreLevel;
use App\Models\Concerns\BelongsToOrganization;
use App\Support\DefaultHierarchy;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A place that keeps a Stock Card: an outlet (an SDP by default), or the
 * store of a unit in the organization's hierarchy (is_store). Each belongs
 * to a unit (org_unit_id) at any level. On the default hierarchy an SDP is
 * in an LGA, and there is one store per LGA, state and the nation
 * (store_level lga / state / national); state stores carry state_id instead
 * of lga_id, the national store neither. A facility saved with only its LGA
 * or state is placed on that default unit.
 */
class Facility extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id', 'lga_id', 'state_id', 'org_unit_id', 'name', 'type', 'store_level', 'is_store', 'store_key', 'address', 'latitude', 'longitude', 'phone', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'is_active' => 'boolean',
            'store_level' => StoreLevel::class,
            'is_store' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // creating / updating rather than saving: BelongsToOrganization fills organization_id on creating, first.
        $place = function (Facility $facility) {
            if ($facility->store_level !== null) {
                $facility->is_store = true;
            }
            if ($facility->org_unit_id === null && $facility->organization_id !== null && ($key = $facility->defaultGeoKey())) {
                $facility->org_unit_id = DefaultHierarchy::unitFor($facility->organization_id, $key);
            }
        };
        static::creating($place);
        static::updating($place);
    }

    /** Where the default hierarchy puts it: the national, a state's or an LGA's unit. */
    private function defaultGeoKey(): ?string
    {
        return match (true) {
            $this->store_level === StoreLevel::National => 'national',
            $this->store_level === StoreLevel::State => $this->state_id ? "state:{$this->state_id}" : null,
            $this->lga_id !== null => "lga:{$this->lga_id}",
            default => null,
        };
    }

    public function orgUnit(): BelongsTo
    {
        return $this->belongsTo(OrgUnit::class);
    }

    public function lga(): BelongsTo
    {
        return $this->belongsTo(Lga::class);
    }

    /** Only set on state stores; use stateId() for any facility's state. */
    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }

    public function stockTransactions(): HasMany
    {
        return $this->hasMany(StockTransaction::class);
    }

    public function stockBalances(): HasMany
    {
        return $this->hasMany(StockBalance::class);
    }

    public function isStore(): bool
    {
        return (bool) $this->is_store;
    }

    /** The state this facility sits in; null only for the national store. */
    public function stateId(): ?int
    {
        return $this->state_id ?? $this->lga?->state_id;
    }

    /** Outlets (SDPs) only — what the rollups count. Stores keep their own Stock Card outside them. */
    public function scopeServicePoints(Builder $query): Builder
    {
        return $query->where('facilities.is_store', false);
    }

    /**
     * For the scheduled passes: every SDP, plus the stores that have started
     * a Stock Card — most of the ~800 stores may never record anything.
     */
    public function scopeWithLedger(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('facilities.is_store', false)
            ->orWhereExists(fn ($e) => $e->from('stock_transactions')->whereColumn('stock_transactions.facility_id', 'facilities.id')));
    }

    /** The stores below belong to $organizationId, else to the current Tenant. */
    public static function nationalStore(?int $organizationId = null): self
    {
        return self::store($organizationId, 'national', [
            'name' => 'National Store', 'type' => 'warehouse', 'store_level' => StoreLevel::National,
        ]);
    }

    public static function storeForState(State $state, ?int $organizationId = null): self
    {
        return self::store($organizationId, "state:{$state->id}", [
            'state_id' => $state->id, 'name' => "{$state->name} State Store", 'type' => 'warehouse', 'store_level' => StoreLevel::State,
        ]);
    }

    public static function storeForLga(Lga $lga, ?int $organizationId = null): self
    {
        return self::store($organizationId, "lga:{$lga->id}", [
            'lga_id' => $lga->id, 'name' => "{$lga->name} LGA Store", 'type' => 'warehouse', 'store_level' => StoreLevel::Lga,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private static function store(?int $organizationId, string $key, array $attributes): self
    {
        $organizationId ??= Tenant::id() ?? throw new LogicException('Say which organization the store belongs to.');

        return self::withoutGlobalScope(self::ORGANIZATION_SCOPE)
            ->firstOrCreate(['organization_id' => $organizationId, 'store_key' => $key], [...$attributes, 'is_store' => true]);
    }

    /**
     * Create any missing default-hierarchy units and stores of an organization
     * in bulk (a new organization, a newly loaded hierarchy), and place every
     * facility and account on its unit. Idempotent.
     */
    public static function ensureStores(int $organizationId): void
    {
        DefaultHierarchy::ensureTemplate($organizationId);
        self::nationalStore($organizationId);
        $now = now();
        $stores = fn (StoreLevel $level) => self::withoutGlobalScope(self::ORGANIZATION_SCOPE)
            ->where('organization_id', $organizationId)->where('store_level', $level);

        DB::table('facilities')->insertOrIgnore(DB::table('states')
            ->whereNotIn('id', $stores(StoreLevel::State)->select('state_id'))
            ->get(['id', 'name'])
            ->map(fn ($state) => [
                'organization_id' => $organizationId, 'state_id' => $state->id, 'name' => "{$state->name} State Store", 'type' => 'warehouse',
                'store_level' => StoreLevel::State->value, 'is_store' => true, 'store_key' => "state:{$state->id}",
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ])->all());

        DB::table('lgas')
            ->whereNotIn('id', $stores(StoreLevel::Lga)->select('lga_id'))
            ->get(['id', 'name'])
            ->chunk(500)
            ->each(fn ($chunk) => DB::table('facilities')->insertOrIgnore($chunk->map(fn ($lga) => [
                'organization_id' => $organizationId, 'lga_id' => $lga->id, 'name' => "{$lga->name} LGA Store", 'type' => 'warehouse',
                'store_level' => StoreLevel::Lga->value, 'is_store' => true, 'store_key' => "lga:{$lga->id}",
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ])->all()));

        DefaultHierarchy::install($organizationId);
    }
}
