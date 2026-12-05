<?php

namespace App\Enums;

/**
 * An organization's plan (docs/ROLES_AND_PERMISSIONS.md, "Plans"). It's set
 * to trial or paid; expired is never stored — it's what either becomes past
 * its last day: read-only until someone pays (EnsureSubscriptionActive).
 */
enum Plan: string
{
    /** The first 30 days of a new organization: everything, no limits. */
    case Trial = 'trial';
    case Paid = 'paid';
    case Expired = 'expired';

    /** How long a new organization's trial runs, today included. */
    public const TRIAL_DAYS = 30;

    /** @return list<Feature> */
    public function features(): array
    {
        return match ($this) {
            self::Trial, self::Paid => Feature::cases(),
            self::Expired => [],
        };
    }
}
