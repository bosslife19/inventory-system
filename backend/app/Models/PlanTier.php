<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A paid plan tier: a monthly and an annual price, and how many open facilities (SDPs) and
 * active accounts it allows (null = no limit). Every tier unlocks the same
 * paid features. The platform owner edits tiers; they're never deleted,
 * only withdrawn (is_active = false), since payments point at them.
 */
class PlanTier extends Model
{
    protected $fillable = ['name', 'description', 'monthly_price', 'annual_price', 'max_facilities', 'max_accounts', 'is_active', 'sort_order'];

    protected $attributes = [
        'is_active' => true,
        'sort_order' => 0,
    ];

    protected function casts(): array
    {
        return [
            'monthly_price' => 'integer',
            'annual_price' => 'integer',
            'max_facilities' => 'integer',
            'max_accounts' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function scopeOffered(Builder $query): void
    {
        $query->where('is_active', true)->orderBy('sort_order')->orderBy('monthly_price');
    }

    /** Whole naira for one billing cycle (monthly or annual). */
    public function price(string $cycle): int
    {
        return $cycle === Payment::ANNUAL ? $this->annual_price : $this->monthly_price;
    }

    /** Price for one billing cycle, in kobo (what Paystack charges in). */
    public function priceKobo(string $cycle): int
    {
        return $this->price($cycle) * 100;
    }

    /** Naira a day on this tier, for carrying days over to another (the monthly price over 30 days). */
    public function dailyPrice(): float
    {
        return $this->monthly_price / 30;
    }
}
