import { useCallback } from 'react';
import { Alert, Platform } from 'react-native';

import { useUser } from './session';
import type { Feature, User } from './types';

// What the organization's plan includes (docs/ROLES_AND_PERMISSIONS.md, "Plans"):
// everything on a trial or paid plan, nothing once it has expired (read-only).
// UX only: the API answers 402 whatever the app shows; a queued entry that
// meets subscription_expired stays queued until the plan is paid for.

export const FEATURE_LABEL: Record<Feature, string> = {
  supply_chain: 'Dispatches and reorder requests',
  delivery_scanning: 'Delivery note scanning',
  push_notifications: 'Push notifications',
  bulk_imports: 'Bulk CSV imports',
};

export function hasFeature(user: User, feature: Feature): boolean {
  return user.organization?.features.includes(feature) ?? false;
}

export function useFeature(feature: Feature): boolean {
  return hasFeature(useUser(), feature);
}

/** The trial or paid plan has ended: read-only until an admin pays. */
export function isReadOnly(user: User): boolean {
  return user.organization?.plan === 'expired';
}

export function upgradeMessage(feature: Feature, isAdmin = false): string {
  const label = FEATURE_LABEL[feature];
  const ask = isAdmin
    ? 'choose a plan on the Billing page of the web dashboard.'
    : 'ask your organization’s admin to subscribe.';
  return `${label} need${label.endsWith('s') ? '' : 's'} an active plan. Your organization’s trial or plan has ended, so it’s read-only for now — nothing is lost. To carry on, ${ask}`;
}

function explain(feature: Feature, isAdmin: boolean) {
  if (Platform.OS === 'web') window.alert(upgradeMessage(feature, isAdmin));
  else Alert.alert('Plan ended', upgradeMessage(feature, isAdmin));
}

/** Wraps an action the plan may not include: runs it, or explains why not. */
export function usePaidAction(feature: Feature) {
  const user = useUser();
  const allowed = hasFeature(user, feature);
  const isAdmin = user.role === 'admin';
  return useCallback(
    (action: () => void) => () => (allowed ? action() : explain(feature, isAdmin)),
    [allowed, feature, isAdmin],
  );
}
