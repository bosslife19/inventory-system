<?php

namespace App\Http\Resources;

use App\Enums\Feature;
use App\Enums\Plan;
use App\Models\Organization;
use App\Support\PlanLimits;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in member's organization, as GET /auth/me returns it: what the
 * clients need to show its logo and lock what the plan doesn't include.
 *
 * @mixin Organization
 */
class MembershipResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $daysLeft = $this->daysLeft();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'logo_url' => $this->logoUrl(),
            /** The plan in force today; expired = read-only (402 subscription_expired) until an admin pays. */
            'plan' => $this->effectivePlan(),
            /**
             * The paid tier in force today (its limits); null on a trial, once expired, or on a paid plan without limits.
             *
             * @var array{id: int, name: string, max_facilities: int|null, max_accounts: int|null}|null
             */
            'tier' => ($tier = $this->effectiveTier()) ? [
                'id' => $tier->id, 'name' => $tier->name, 'max_facilities' => $tier->max_facilities, 'max_accounts' => $tier->max_accounts,
            ] : null,
            /** Last day of the trial (Y-m-d), while it runs. */
            'trial_ends_at' => $daysLeft !== null && $this->effectivePlan() === Plan::Trial ? $this->trial_ends_at?->toDateString() : null,
            /** Last day of the paid plan (Y-m-d); null = no end date, on a trial, or once expired. */
            'paid_until' => $daysLeft !== null && $this->effectivePlan() === Plan::Paid ? $this->paid_until?->toDateString() : null,
            /** Days left on the trial or paid plan, today included; null when it has no end date or has expired. */
            'days_left' => $daysLeft,
            /**
             * True from RENEWAL_WARNING_DAYS out on the paid plan, and throughout a trial: clients show a "renew" / "subscribe" notice.
             *
             * @var bool
             */
            'renewal_due' => $daysLeft !== null && ($this->effectivePlan() === Plan::Trial || $daysLeft <= Organization::RENEWAL_WARNING_DAYS),
            /**
             * What the plan includes (everything on a trial or paid plan, nothing once expired); anything absent answers 402 feature_unavailable.
             *
             * @var list<'bulk_imports'|'delivery_scanning'|'push_notifications'|'supply_chain'>
             */
            'features' => array_map(fn (Feature $f) => $f->value, $this->features()),
            /**
             * The paid tier's limits and what already uses them: max_accounts
             * (every role together) and max_facilities, null where it has none.
             * Null when the plan has no limits at all (a trial included). For
             * warnings only; the API re-checks (402 plan_limit_reached).
             *
             * @var array{max_accounts: int|null, accounts_in_use: int, max_facilities: int|null, facilities_in_use: int}|null
             */
            'limits' => PlanLimits::usage($this->resource),
            /** What it calls its facilities ("SDP" by default). */
            'outlet_label' => $this->outlet_label,
            /** Its levels differ from the default Federal → State → LGA: clients show the unit tree (/units/{id}) instead of the state / LGA pages. */
            'custom_hierarchy' => $this->hasCustomHierarchy(),
            /** The top unit, where organization-wide accounts start on a custom hierarchy. */
            'root_unit_id' => $this->rootUnit()?->id,
        ];
    }
}
