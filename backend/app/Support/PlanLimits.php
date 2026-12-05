<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Exceptions\PlanLimitReached;
use App\Models\Facility;
use App\Models\Organization;
use App\Models\User;

/**
 * How many accounts and facilities a plan allows (docs/ROLES_AND_PERMISSIONS.md,
 * "Plans"). A paid tier: up to its max_accounts active accounts (every role
 * together) and max_facilities open SDPs, answered with 402
 * plan_limit_reached. A trial, or a paid plan without a tier, has no limits;
 * an expired plan can't add anything anyway (EnsureSubscriptionActive).
 * Stores never count.
 *
 * Only adding goes through here: an organization already past a limit (say,
 * after a trial or a bigger plan) keeps what it has, and deactivating or
 * closing one frees the slot. The platform owner's console isn't limited.
 */
final class PlanLimits
{
    /**
     * What the limits already use, so clients can warn before a form is
     * filled in; null when the plan has no limits.
     *
     * @return array{max_accounts: int|null, accounts_in_use: int, max_facilities: int|null, facilities_in_use: int}|null
     */
    public static function usage(Organization $organization): ?array
    {
        $tier = $organization->effectiveTier();
        if ($tier === null || ($tier->max_accounts === null && $tier->max_facilities === null)) {
            return null;
        }

        return [
            'max_accounts' => $tier->max_accounts,
            'accounts_in_use' => self::activeAccounts($organization)->count(),
            'max_facilities' => $tier->max_facilities,
            'facilities_in_use' => self::openFacilities($organization)->count(),
        ];
    }

    /** Before creating, reactivating or changing the role of an account; $user is the account being changed, if any. */
    public static function ensureAccountAllowed(Organization $organization, UserRole $role, ?User $user = null): void
    {
        $max = $organization->effectiveTier()?->max_accounts;
        // An active account changing role takes no new place.
        if ($max === null || ($user && $user->is_active)) {
            return;
        }

        if (self::activeAccounts($organization)->when($user, fn ($q) => $q->whereKeyNot($user->id))->count() >= $max) {
            throw new PlanLimitReached('accounts', $max,
                "Your {$organization->effectiveTier()->name} plan allows {$max} active accounts, and they’re all in use. Deactivate one first, or move to a bigger plan.");
        }
    }

    /** Before adding or reopening a facility; $facility is the one being reopened, if any. */
    public static function ensureFacilityAllowed(Organization $organization, ?Facility $facility = null): void
    {
        $max = $organization->effectiveTier()?->max_facilities;
        if ($max === null || self::openFacilities($organization)->when($facility, fn ($q) => $q->whereKeyNot($facility->id))->count() < $max) {
            return;
        }

        throw new PlanLimitReached('facilities', $max,
            "Your {$organization->effectiveTier()->name} plan allows {$max} open facilities, and they’re all in use. Close one first, or move to a bigger plan.");
    }

    private static function activeAccounts(Organization $organization)
    {
        return User::query()->where('organization_id', $organization->id)->where('is_active', true);
    }

    private static function openFacilities(Organization $organization)
    {
        return Facility::query()->where('organization_id', $organization->id)->servicePoints()->where('is_active', true);
    }
}
