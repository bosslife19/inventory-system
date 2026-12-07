import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ApiError, api, unwrap } from './api-client'
import type { NewRole, StockActivity } from './types'

// The organization's own hierarchy (docs/API_CONTRACT.md, "Hierarchy and roles"):
// levels, units, roles. Reading is open to everyone in the organization;
// changing it needs manage_hierarchy, which the API checks.

export function useHierarchy() {
  return useQuery({
    queryKey: ['hierarchy'],
    queryFn: async () => (await unwrap(api.GET('/hierarchy'))).data,
    staleTime: 5 * 60_000,
  })
}

export interface UnitFilters {
  parent_id?: number
  org_level_id?: number
  q?: string
  include_inactive?: boolean
}

/** Units in the caller's area: a unit's children, a level's units, a name search, or (no filters) the top of their area. */
export function useUnits(filters: UnitFilters, enabled = true) {
  return useQuery({
    queryKey: ['units', filters],
    queryFn: async () => (await unwrap(api.GET('/units', { params: { query: filters } }))).data,
    enabled,
    placeholderData: keepPreviousData,
  })
}

export function useUnit(id: number | null) {
  return useQuery({
    queryKey: ['unit', id],
    queryFn: () => unwrap(api.GET('/units/{orgUnit}', { params: { path: { orgUnit: id! } } })),
    enabled: id !== null,
  })
}

export function useUnitSummary(id: number) {
  return useQuery({
    queryKey: ['unit-summary', id],
    queryFn: async () =>
      (await unwrap(api.GET('/units/{orgUnit}/stock-summary', { params: { path: { orgUnit: id } } }))).data,
    refetchInterval: 60_000,
  })
}

export function useUnitActivity(id: number) {
  return useQuery({
    queryKey: ['stock-activity', 'unit', id],
    queryFn: async () =>
      (await unwrap(api.GET('/units/{orgUnit}/stock-activity', { params: { path: { orgUnit: id } } })))
        .data as unknown as StockActivity,
  })
}

export interface FacilitySearch {
  q?: string
  org_unit_id?: number
  within_unit_id?: number
  stores?: boolean
  include_inactive?: boolean
}

/** Facilities in the caller's area (outlets; stores too with stores=true). */
export function useFacilitySearch(filters: FacilitySearch, enabled = true) {
  return useQuery({
    queryKey: ['facility-search', filters],
    queryFn: async () => (await unwrap(api.GET('/facilities', { params: { query: filters } }))).data,
    enabled,
    placeholderData: keepPreviousData,
  })
}

/** Everything that shows the hierarchy changes with it (and /auth/me carries custom_hierarchy and the user's role). */
function useInvalidateHierarchy() {
  const queryClient = useQueryClient()
  return () => {
    for (const key of [['hierarchy'], ['units'], ['unit'], ['unit-summary'], ['facility-search'], ['me'], ['users']]) {
      queryClient.invalidateQueries({ queryKey: key })
    }
  }
}

export function useSaveOutletLabel() {
  const invalidate = useInvalidateHierarchy()
  return useMutation({
    mutationFn: async (outlet_label: string) => (await unwrap(api.PUT('/hierarchy', { body: { outlet_label } }))).data,
    onSuccess: invalidate,
  })
}

export interface LevelBody {
  name?: string
  depth?: number | null
  has_store?: boolean
  store_supplies_subtree?: boolean
}

export function useSaveLevel() {
  const invalidate = useInvalidateHierarchy()
  return useMutation({
    mutationFn: async ({ id, body }: { id?: number; body: LevelBody }) =>
      id
        ? (await unwrap(api.PUT('/levels/{orgLevel}', { params: { path: { orgLevel: id } }, body }))).data
        : (await unwrap(api.POST('/levels', { body: body as Required<Pick<LevelBody, 'name'>> & LevelBody }))).data,
    onSuccess: invalidate,
  })
}

export function useRemoveLevel() {
  const invalidate = useInvalidateHierarchy()
  return useMutation({
    mutationFn: async (id: number) => {
      const { response, error } = await api.DELETE('/levels/{orgLevel}', { params: { path: { orgLevel: id } } })
      if (!response.ok) throw new ApiError(response.status, error)
    },
    onSuccess: invalidate,
  })
}

export interface UnitBody {
  name?: string
  org_level_id?: number
  parent_id?: number | null
  state_id?: number | null
  lga_id?: number | null
  is_active?: boolean
}

export function useSaveUnit() {
  const invalidate = useInvalidateHierarchy()
  return useMutation({
    mutationFn: async ({ id, body }: { id?: number; body: UnitBody }) =>
      id
        ? (await unwrap(api.PUT('/units/{orgUnit}', { params: { path: { orgUnit: id } }, body }))).data
        : (await unwrap(api.POST('/units', { body: body as { name: string; org_level_id: number } & UnitBody }))).data,
    onSuccess: invalidate,
  })
}

export function useSaveRole() {
  const invalidate = useInvalidateHierarchy()
  return useMutation({
    mutationFn: async ({ id, body }: { id?: number; body: Partial<NewRole> }) =>
      id
        ? (await unwrap(api.PUT('/roles/{role}', { params: { path: { role: id } }, body: body as NewRole }))).data
        : (await unwrap(api.POST('/roles', { body: body as NewRole }))).data,
    onSuccess: invalidate,
  })
}
