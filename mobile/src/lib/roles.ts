import type { Permission, Role, User } from './types';

// UX only — mirrors HierarchyScope on the backend, which is the real gate
// (root CLAUDE.md rule 3). Same rules as web/src/lib/auth.ts.

/** May the user's role perform this operation (somewhere in their area)? */
export function can(user: User, permission: Permission): boolean {
  return user.permissions.includes(permission);
}

/** The organization follows its own unit tree rather than Federal → State → LGA. */
export function onCustomHierarchy(user: User): boolean {
  return user.organization?.custom_hierarchy ?? false;
}

/** Officers, admins and anyone on a unit or organization-wide role: they get the area dashboard, not a single facility's app. */
export function isAreaUser(user: User): boolean {
  return user.scope !== 'facility' && user.facility_id == null;
}

/** The unit an area user's Overview opens on a custom hierarchy (or one of the organization's own roles); null for the default dashboards. */
export function homeUnitId(user: User): number | null {
  if (!onCustomHierarchy(user) && user.role !== 'officer') return null;
  return user.org_unit?.id ?? user.organization?.root_unit_id ?? null;
}

/** The organization's roles this user may give: every active one for the admin, else their role's list. */
export function rolesManagedBy(me: User, all: Role[]): Role[] {
  const mine = all.find((r) => r.id === me.role_id);
  if (!mine) return [];
  return all.filter((r) => r.is_active && (mine.key === 'admin' || mine.manageable_role_ids.includes(r.id)));
}

/** Staff record at their own facility, officers at their own store — when their role records stock. (Admins record from the web.) */
export function canRecordAt(user: User, facilityId: number): boolean {
  return can(user, 'record_stock') && (user.facility_id === facilityId || user.store?.id === facilityId);
}
