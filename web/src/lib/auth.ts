import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, unwrap } from './api-client'
import { useAuthStore } from './auth-store'
import type { Permission, Role, User, UserRole } from './types'

export function useMe() {
  const token = useAuthStore((s) => s.token)

  return useQuery({
    queryKey: ['me', token],
    queryFn: async () => (await unwrap(api.GET('/auth/me'))).data,
    enabled: token !== null,
    staleTime: 5 * 60_000,
    retry: false,
  })
}

export function useLogin() {
  const queryClient = useQueryClient()
  const setToken = useAuthStore((s) => s.setToken)

  return useMutation({
    mutationFn: async (credentials: { email: string; password: string }) =>
      (await unwrap(api.POST('/auth/login', { body: { ...credentials, device_name: 'web' } }))).data,
    onSuccess: ({ token, user }) => {
      queryClient.setQueryData(['me', token], user)
      setToken(token)
    },
  })
}

export interface SignUp {
  organization_name: string
  name: string
  email: string
  phone: string
  password: string
  password_confirmation: string
}

/** Self sign-up: a new organization on a 30-day trial, with you as its admin, signed in straight away. */
export function useRegister() {
  const queryClient = useQueryClient()
  const setToken = useAuthStore((s) => s.setToken)

  return useMutation({
    mutationFn: async ({ phone, ...details }: SignUp) =>
      (await unwrap(api.POST('/auth/register', { body: { ...details, phone: phone || null, device_name: 'web' } })))
        .data,
    onSuccess: ({ token, user }) => {
      queryClient.setQueryData(['me', token], user)
      setToken(token)
    },
  })
}

/** After signing up: send the email-confirmation link again. */
export function useResendVerification() {
  return useMutation({
    mutationFn: async () => unwrap(api.POST('/auth/email/resend')),
  })
}

export function useLogout() {
  const queryClient = useQueryClient()
  const clear = useAuthStore((s) => s.clear)

  return useMutation({
    mutationFn: async () => {
      await api.POST('/auth/logout')
    },
    onSettled: () => {
      clear('signed_out')
      queryClient.clear()
    },
  })
}

/** May the user's role perform this operation (somewhere in their area)? UX only — the API re-checks. */
export function can(user: User, permission: Permission): boolean {
  return user.permissions.includes(permission)
}

/** The organization follows its own unit tree rather than Federal → State → LGA. */
export function onCustomHierarchy(user: User): boolean {
  return user.organization?.custom_hierarchy ?? false
}

/**
 * Role-driven landing route (web/CLAUDE.md rule 1): facility roles their
 * facility; on a custom hierarchy (or one of the organization's own roles)
 * their unit, or the top unit for organization-wide roles; otherwise the
 * default LGA / State / Federal dashboards.
 */
export function homePath(user: User): string {
  if (user.role === 'owner') return '/owner'
  if (user.scope === 'facility' && user.facility_id) return '/sdp'
  if (onCustomHierarchy(user) || user.role === 'officer') {
    const unitId = user.org_unit?.id ?? user.organization?.root_unit_id
    if (unitId) return `/units/${unitId}`
  }
  switch (user.role) {
    case 'sdp_staff':
      return '/sdp'
    case 'lga_officer':
      return '/lga'
    case 'state_officer':
      return '/state'
    default:
      return '/federal'
  }
}

/** Roles whose accounts this user creates and manages — mirrors HierarchyScope::manageableRoles(). UX only. */
export function manageableRoles(user: User): UserRole[] {
  switch (user.role) {
    case 'admin':
      return ['sdp_staff', 'lga_officer', 'state_officer', 'federal_officer', 'admin']
    case 'federal_officer':
      return ['state_officer']
    case 'state_officer':
      return ['lga_officer']
    case 'lga_officer':
      return ['sdp_staff']
    default:
      return []
  }
}

/**
 * Staff record at their own facility, officers at their own store, admins
 * anywhere. UX only — the backend's StockTransactionPolicy is the real gate.
 */
export function canRecordAt(user: User, facilityId: number): boolean {
  return (
    can(user, 'record_stock') &&
    (user.scope === 'organization' || (user.scope === 'facility' && user.facility_id === facilityId) || user.store?.id === facilityId)
  )
}

/** The organization's roles this user may give: every active one for the admin, else their role's list. */
export function rolesManagedBy(me: User, all: Role[]): Role[] {
  const mine = all.find((r) => r.id === me.role_id)
  if (!mine) return []
  return all.filter((r) => r.is_active && (mine.key === 'admin' || mine.manageable_role_ids.includes(r.id)))
}
