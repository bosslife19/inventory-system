import type { Feature, User } from './types'

// What the organization's plan includes (docs/ROLES_AND_PERMISSIONS.md, "Plans"):
// everything on a trial or paid plan, nothing once expired (read-only).
// UX only: the API answers 402 whatever the screen shows.

export const FEATURE_LABEL: Record<Feature, string> = {
  supply_chain: 'Dispatches and reorder requests',
  delivery_scanning: 'Delivery note capture',
  push_notifications: 'Push notifications',
  bulk_imports: 'Bulk CSV imports',
}

export function hasFeature(user: User, feature: Feature): boolean {
  return user.organization?.features.includes(feature) ?? false
}

/** Paid tier: every active account it allows is in use (any role). */
export function accountsFull(user: User): boolean {
  const l = user.organization?.limits
  return l?.max_accounts != null && l.accounts_in_use >= l.max_accounts
}

/** Paid tier: every open facility it allows is in use. */
export function facilitiesFull(user: User): boolean {
  const l = user.organization?.limits
  return l?.max_facilities != null && l.facilities_in_use >= l.max_facilities
}

/** The trial or paid plan has ended: read-only until an admin pays (the API answers 402 subscription_expired). */
export function isReadOnly(user: User): boolean {
  return user.organization?.plan === 'expired'
}

export function isOwner(user: User): boolean {
  return user.role === 'owner'
}
