<?php

namespace App\Models;

use App\Enums\Feature;
use App\Enums\Plan;
use App\Enums\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A partner using the system: its own facilities, stores, catalog and
 * accounts, kept apart from every other organization's. The platform owner
 * creates it (or it signs itself up), uploads its logo and sets its plan;
 * its admins pay for a plan tier monthly or annually through Paystack
 * (BillingService). A trial runs to trial_ends_at with no limits; the paid
 * plan runs to paid_until (null: no end date), within its tier's limits (no
 * tier: none). Past its last day it's expired: read-only until it pays.
 */
class Organization extends Model
{
    /** Members see "your plan ends in N days" from this many days out (a trial's days always show). */
    public const RENEWAL_WARNING_DAYS = 14;

    protected $fillable = [
        'name', 'logo_path', 'contact_name', 'contact_email', 'contact_phone', 'address', 'plan', 'plan_tier_id', 'trial_ends_at', 'paid_until', 'is_active', 'notes',
    ];

    protected $attributes = [
        'plan' => 'trial',
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'plan' => Plan::class,
            'trial_ends_at' => 'immutable_date',
            'paid_until' => 'immutable_date',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // A trial set without an end runs the usual 30 days from today.
        static::saving(function (Organization $organization) {
            if ($organization->plan === Plan::Trial && $organization->trial_ends_at === null) {
                $organization->trial_ends_at = self::today()->addDays(Plan::TRIAL_DAYS - 1);
            }
        });
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function admins(): HasMany
    {
        return $this->users()->where('role', UserRole::Admin);
    }

    public function facilities(): HasMany
    {
        return $this->hasMany(Facility::class);
    }

    /** The paid tier as set; see effectiveTier() for what applies today. */
    public function tier(): BelongsTo
    {
        return $this->belongsTo(PlanTier::class, 'plan_tier_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** The tier whose limits apply today: only on the paid plan with one (a trial, or a paid plan without a tier, has no limits). */
    public function effectiveTier(): ?PlanTier
    {
        return $this->effectivePlan() === Plan::Paid ? $this->tier : null;
    }

    /** The plan in force today: a trial or paid plan past its last day has expired. Nothing is deleted either way. */
    public function effectivePlan(): Plan
    {
        $today = self::today()->toDateString();

        return match ($this->plan) {
            Plan::Paid => $this->paid_until === null || $this->paid_until->toDateString() >= $today ? Plan::Paid : Plan::Expired,
            Plan::Trial => $this->trial_ends_at !== null && $this->trial_ends_at->toDateString() >= $today ? Plan::Trial : Plan::Expired,
            default => Plan::Expired,
        };
    }

    /** Last day of the plan as set: the trial's, or the paid plan's (null: no end date). */
    public function lastDay(): ?CarbonImmutable
    {
        return $this->plan === Plan::Trial ? $this->trial_ends_at : $this->paid_until;
    }

    public function isReadOnly(): bool
    {
        return $this->effectivePlan() === Plan::Expired;
    }

    /** @return list<Feature> */
    public function features(): array
    {
        return $this->effectivePlan()->features();
    }

    public function hasFeature(Feature $feature): bool
    {
        return in_array($feature, $this->features(), true);
    }

    /** Days left on a trial, or a paid plan with an end date, counting today; null when there's no end date or it has expired. */
    public function daysLeft(): ?int
    {
        if ($this->effectivePlan() === Plan::Expired || $this->lastDay() === null) {
            return null;
        }

        $lastDay = CarbonImmutable::parse($this->lastDay()->toDateString(), config('app.business_timezone'));

        return (int) self::today()->diffInDays($lastDay) + 1;
    }

    /** Its levels are no longer exactly the default Federal → State → LGA (clients then follow the unit tree). */
    public function hasCustomHierarchy(): bool
    {
        $levels = OrgLevel::withoutGlobalScope(OrgLevel::ORGANIZATION_SCOPE)->where('organization_id', $this->id)->orderBy('depth')->pluck('key');

        return $levels->all() !== [OrgLevel::NATIONAL, OrgLevel::STATE, OrgLevel::LGA];
    }

    /** The top unit (the nation on the default hierarchy). */
    public function rootUnit(): ?OrgUnit
    {
        return OrgUnit::withoutGlobalScope(OrgUnit::ORGANIZATION_SCOPE)->where('organization_id', $this->id)
            ->whereNull('parent_id')->where('is_active', true)->orderBy('id')->first();
    }

    public function logoUrl(): ?string
    {
        // The file name changes with each upload, so the URL can be cached forever.
        return $this->logo_path ? url("/api/v1/organizations/{$this->id}/logo/".basename($this->logo_path)) : null;
    }

    /** Plans run by the business day (Lagos), not by UTC. */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.business_timezone'))->startOfDay();
    }
}
