import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ApiError, api, unwrap } from './api-client'
import type { NewSale, PaymentMethod, SaleStatus } from './types'

// Point of sale (docs/API_CONTRACT.md, "Point of sale"). Prices and stock come
// from the API; the till only adds up what it shows (display, never saved).

export const PAYMENT_METHODS: { value: PaymentMethod; label: string }[] = [
  { value: 'cash', label: 'Cash' },
  { value: 'card', label: 'Card (POS)' },
  { value: 'transfer', label: 'Transfer' },
]

export const paymentLabel = (m: PaymentMethod) => PAYMENT_METHODS.find((p) => p.value === m)?.label ?? m

/** What the till can sell here: every active product with its price and unexpired stock. */
export function useSaleItems(facilityId: number) {
  return useQuery({
    queryKey: ['sale-items', facilityId],
    queryFn: async () =>
      (await unwrap(api.GET('/facilities/{facility}/sale-items', { params: { path: { facility: facilityId } } }))).data,
  })
}

export interface SaleFilters {
  date_from?: string
  date_to?: string
  status?: SaleStatus
  q?: string
  page: number
  per_page: number
}

export function useSales(facilityId: number, filters: SaleFilters) {
  return useQuery({
    queryKey: ['sales', facilityId, filters],
    queryFn: () =>
      unwrap(api.GET('/facilities/{facility}/sales', { params: { path: { facility: facilityId }, query: filters } })),
    placeholderData: keepPreviousData,
  })
}

export function useSalesSummary(facilityId: number, from: string, to: string) {
  return useQuery({
    queryKey: ['sales-summary', facilityId, from, to],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/facilities/{facility}/sales-summary', {
            params: { path: { facility: facilityId }, query: { date_from: from, date_to: to } },
          }),
        )
      ).data,
  })
}

/** A sale moves stock: refresh the till, the sales and everything the Stock Card feeds. */
function invalidateAfterSale(queryClient: ReturnType<typeof useQueryClient>, facilityId: number) {
  for (const key of [
    ['sale-items', facilityId],
    ['sales', facilityId],
    ['sales-summary', facilityId],
    ['sales-dashboard'],
    ['stock-balances', facilityId],
    ['stock-transactions', facilityId],
    ['lga-summary'],
    ['state-summary'],
    ['federal-summary'],
    ['stock-activity'],
    ['alerts'],
    ['reorder-suggestions', facilityId],
  ]) {
    queryClient.invalidateQueries({ queryKey: key })
  }
}

export function useCreateSale(facilityId: number) {
  const queryClient = useQueryClient()
  return useMutation({
    mutationFn: async (body: NewSale) =>
      (await unwrap(api.POST('/facilities/{facility}/sales', { params: { path: { facility: facilityId } }, body })))
        .data,
    onSuccess: () => invalidateAfterSale(queryClient, facilityId),
  })
}

export function useVoidSale(facilityId: number) {
  const queryClient = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, reason }: { id: number; reason: string }) =>
      (await unwrap(api.POST('/sales/{sale}/void', { params: { path: { sale: id } }, body: { reason } }))).data,
    onSuccess: () => invalidateAfterSale(queryClient, facilityId),
  })
}

/** Set (a number) or clear (null) this facility's own price for a product. */
export function useSetPrice(facilityId: number) {
  const queryClient = useQueryClient()
  return useMutation({
    mutationFn: async ({ productId, price }: { productId: number; price: number | null }) => {
      const params = { path: { facility: facilityId, product: productId } }
      if (price === null) {
        const { response, error } = await api.DELETE('/facilities/{facility}/product-prices/{product}', { params })
        if (!response.ok) throw new ApiError(response.status, error)
        return
      }
      await unwrap(api.PUT('/facilities/{facility}/product-prices/{product}', { params, body: { price } }))
    },
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['sale-items', facilityId] }),
  })
}

/** Whose sales a dashboard shows: one facility, or the SDPs the user can see in an area. */
export type SalesScope =
  | { kind: 'facility'; id: number }
  | { kind: 'lga'; id: number }
  | { kind: 'state'; id: number }
  | { kind: 'unit'; id: number }
  | { kind: 'federal' }

/** Takings, profit and best sellers over a period (docs/API_CONTRACT.md, "Sales dashboard"). */
export function useSalesDashboard(scope: SalesScope, from: string, to: string) {
  const query = { date_from: from, date_to: to }
  return useQuery({
    queryKey: ['sales-dashboard', scope, from, to],
    queryFn: async () => {
      switch (scope.kind) {
        case 'facility':
          return (
            await unwrap(
              api.GET('/facilities/{facility}/sales-dashboard', { params: { path: { facility: scope.id }, query } }),
            )
          ).data
        case 'lga':
          return (await unwrap(api.GET('/lgas/{lga}/sales-dashboard', { params: { path: { lga: scope.id }, query } })))
            .data
        case 'state':
          return (
            await unwrap(api.GET('/states/{state}/sales-dashboard', { params: { path: { state: scope.id }, query } }))
          ).data
        case 'unit':
          return (
            await unwrap(
              api.GET('/units/{orgUnit}/sales-dashboard', { params: { path: { orgUnit: scope.id }, query } }),
            )
          ).data
        default:
          return (await unwrap(api.GET('/federal/sales-dashboard', { params: { query } }))).data
      }
    },
    placeholderData: keepPreviousData,
    refetchInterval: 60_000,
  })
}
