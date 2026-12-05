import {
  AlertCircle,
  ArrowLeft,
  Ban,
  Banknote,
  CheckCircle2,
  Minus,
  Plus,
  Receipt as ReceiptIcon,
  Search,
  ShoppingCart,
  Tag,
  Trash2,
  TrendingUp,
} from 'lucide-react'
import { useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { Field } from '../../components/form/Field'
import { ErrorState, Loading } from '../../components/layout/PageState'
import { LockedAction } from '../../components/plan/Paid'
import { ReceiptView } from '../../components/pos/Receipt'
import { formatSoldAt, printReceipt } from '../../lib/receipt'
import { KpiTile } from '../../components/ui/KpiTile'
import { Modal } from '../../components/ui/Modal'
import { fieldErrors } from '../../lib/api-client'
import { canRecordAt } from '../../lib/auth'
import { formatNaira, formatQty, quantityWithUnit, todayInLagos } from '../../lib/format'
import { isReadOnly } from '../../lib/plan'
import {
  PAYMENT_METHODS,
  paymentLabel,
  useCreateSale,
  useSaleItems,
  useSales,
  useSalesSummary,
  useSetPrice,
  useVoidSale,
  type SaleFilters,
} from '../../lib/pos-queries'
import { useFacility } from '../../lib/queries'
import type { PaymentMethod, Sale, SaleItemOption, UnitOfMeasure, User } from '../../lib/types'

type Tab = 'till' | 'sales' | 'prices'

/**
 * Point of sale at an SDP (docs/API_CONTRACT.md, "Point of sale"): the till,
 * the day's sales and takings, and this facility's own prices. Each sale is
 * issued off the Stock Card by the API at the API's prices; the till's sums
 * are only what it shows before the API answers.
 */
export function PosPage({ facilityId, user }: { facilityId: number; user: User }) {
  const facility = useFacility(facilityId)
  const canSell = canRecordAt(user, facilityId)
  const [tab, setTab] = useState<Tab>(canSell ? 'till' : 'sales')

  if (facility.isError) return <ErrorState error={facility.error} />
  if (facility.isPending) return <Loading />
  const f = facility.data
  if (f.store_level)
    return <div className="page-state">Stores don’t sell — the point of sale is for facilities (SDPs).</div>

  const tabs: { value: Tab; label: string }[] = [
    ...(canSell ? [{ value: 'till' as const, label: 'Till' }] : []),
    { value: 'sales', label: 'Sales' },
    ...(canSell ? [{ value: 'prices' as const, label: 'Prices' }] : []),
  ]

  return (
    <div className="stack">
      <header className="page-head">
        <div>
          <Link to={user.facility_id === facilityId ? '/sdp' : `/facilities/${facilityId}`} className="back-link">
            <ArrowLeft size={15} /> {f.name}
          </Link>
          <p className="eyebrow">Sales</p>
          <h1>Point of sale</h1>
          <p className="muted">Each sale is issued off this facility’s Stock Card at its selling prices.</p>
        </div>
        <div className="segmented" role="group" aria-label="Point of sale">
          {tabs.map((t) => (
            <button key={t.value} type="button" aria-pressed={tab === t.value} onClick={() => setTab(t.value)}>
              {t.label}
            </button>
          ))}
        </div>
      </header>

      {tab === 'till' && <Till facilityId={facilityId} facilityName={f.name} user={user} />}
      {tab === 'sales' && <SalesTab facilityId={facilityId} facilityName={f.name} user={user} canVoid={canSell} />}
      {tab === 'prices' && <PricesTab facilityId={facilityId} readOnly={isReadOnly(user)} />}
    </div>
  )
}

interface CartLine {
  option: SaleItemOption
  quantity: number
}

function Till({ facilityId, facilityName, user }: { facilityId: number; facilityName: string; user: User }) {
  const items = useSaleItems(facilityId)
  const sell = useCreateSale(facilityId)
  const [query, setQuery] = useState('')
  const [cart, setCart] = useState<CartLine[]>([])
  const [method, setMethod] = useState<PaymentMethod>('cash')
  const [discount, setDiscount] = useState('')
  const [tendered, setTendered] = useState('')
  const [reference, setReference] = useState('')
  const [customer, setCustomer] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [done, setDone] = useState<Sale | null>(null)
  const readOnly = isReadOnly(user)

  const shown = useMemo(() => {
    const q = query.trim().toLowerCase()
    const all = items.data ?? []
    return q
      ? all.filter((o) => `${o.product.name} ${o.product.sku} ${o.product.category}`.toLowerCase().includes(q))
      : all
  }, [items.data, query])

  // Display only: the API prices the sale and answers with the real totals.
  const subtotal = cart.reduce((sum, l) => sum + l.quantity * (l.option.price ?? 0), 0)
  const off = Math.min(Number(discount) || 0, subtotal)
  const total = subtotal - off
  const cash = Number(tendered) || 0
  const change = method === 'cash' && tendered !== '' ? cash - total : 0

  const inCart = (id: number) => cart.find((l) => l.option.product.id === id)?.quantity ?? 0

  function add(option: SaleItemOption) {
    setCart((c) => {
      const line = c.find((l) => l.option.product.id === option.product.id)
      if (line) {
        return c.map((l) => (l === line ? { ...l, quantity: Math.min(l.quantity + 1, option.quantity_available) } : l))
      }
      return [...c, { option, quantity: 1 }]
    })
  }

  function setQty(id: number, quantity: number) {
    setCart((c) =>
      c
        .map((l) =>
          l.option.product.id === id
            ? { ...l, quantity: Math.max(0, Math.min(quantity, l.option.quantity_available)) }
            : l,
        )
        .filter((l) => l.quantity > 0),
    )
  }

  function reset() {
    setCart([])
    setDiscount('')
    setTendered('')
    setReference('')
    setCustomer('')
    setMethod('cash')
    setErrors({})
  }

  function checkout() {
    const found: Record<string, string> = {}
    if (method === 'cash' && tendered !== '' && cash < total) found.amount_tendered = 'Less than the total.'
    setErrors(found)
    if (Object.keys(found).length) return

    sell.mutate(
      {
        payment_method: method,
        items: cart.map((l) => ({ product_id: l.option.product.id, quantity: l.quantity })),
        discount: off || null,
        amount_tendered: method === 'cash' && tendered !== '' ? cash : null,
        payment_reference: method !== 'cash' ? reference.trim() || null : null,
        customer_name: customer.trim() || null,
      },
      {
        onSuccess: (sale) => {
          setDone(sale)
          reset()
        },
        onError: (err) => setErrors(fieldErrors(err)),
      },
    )
  }

  const lineErrors = Object.entries(errors).filter(([k]) => k.startsWith('items.'))

  return (
    <div className="pos-layout">
      <section className="card card-flush pos-catalog">
        <div className="card-head pos-catalog-head">
          <label className="search">
            <Search size={16} />
            <input
              type="search"
              placeholder="Search name, code or category…"
              aria-label="Search products"
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              autoFocus
            />
          </label>
          <span className="muted small">{items.data ? `${formatQty(shown.length)} products` : ''}</span>
        </div>
        {items.isError ? (
          <ErrorState error={items.error} />
        ) : items.isPending ? (
          <Loading />
        ) : shown.length === 0 ? (
          <div className="page-state">No products match.</div>
        ) : (
          <div className="pos-products">
            {shown.map((o) => {
              const left = o.quantity_available - inCart(o.product.id)
              const why =
                o.price === null
                  ? 'No price set'
                  : o.quantity_available === 0
                    ? 'Out of stock'
                    : left <= 0
                      ? 'All in cart'
                      : null
              return (
                <button
                  key={o.product.id}
                  type="button"
                  className="pos-product"
                  disabled={why !== null || readOnly}
                  onClick={() => add(o)}
                  title={why ?? `Add ${o.product.name}`}
                >
                  <span className="pos-product-name">{o.product.name}</span>
                  <span className="muted small">
                    {o.product.sku} ·{' '}
                    {why ?? `${quantityWithUnit(left, o.product.unit_of_measure as UnitOfMeasure)} left`}
                  </span>
                  <strong className="pos-product-price">{o.price === null ? '—' : formatNaira(o.price)}</strong>
                </button>
              )
            })}
          </div>
        )}
      </section>

      <section className="card pos-cart" aria-label="Sale">
        <div className="card-head">
          <h2>
            <ShoppingCart size={18} /> Sale
          </h2>
          {cart.length > 0 && (
            <button type="button" className="btn btn-ghost btn-sm" onClick={reset}>
              Clear
            </button>
          )}
        </div>

        {cart.length === 0 ? (
          <p className="muted small pos-empty">Pick products on the left to start a sale.</p>
        ) : (
          <ul className="pos-lines">
            {cart.map((l) => (
              <li key={l.option.product.id}>
                <div className="pos-line-name">
                  <span>{l.option.product.name}</span>
                  <span className="muted small">{formatNaira(l.option.price ?? 0)} each</span>
                </div>
                <div className="pos-qty">
                  <button
                    type="button"
                    className="btn btn-icon"
                    aria-label="One fewer"
                    onClick={() => setQty(l.option.product.id, l.quantity - 1)}
                  >
                    <Minus size={14} />
                  </button>
                  <input
                    inputMode="numeric"
                    aria-label={`Quantity of ${l.option.product.name}`}
                    value={l.quantity}
                    onChange={(e) => setQty(l.option.product.id, Number(e.target.value.replace(/\D/g, '')) || 0)}
                  />
                  <button
                    type="button"
                    className="btn btn-icon"
                    aria-label="One more"
                    disabled={l.quantity >= l.option.quantity_available}
                    onClick={() => setQty(l.option.product.id, l.quantity + 1)}
                  >
                    <Plus size={14} />
                  </button>
                </div>
                <strong className="num">{formatNaira(l.quantity * (l.option.price ?? 0))}</strong>
                <button
                  type="button"
                  className="btn btn-icon"
                  aria-label={`Remove ${l.option.product.name}`}
                  onClick={() => setQty(l.option.product.id, 0)}
                >
                  <Trash2 size={15} />
                </button>
              </li>
            ))}
          </ul>
        )}

        <div className="pos-totals">
          <div>
            <span>Subtotal</span>
            <span>{formatNaira(subtotal)}</span>
          </div>
          <div>
            <label htmlFor="pos-discount">Discount (₦)</label>
            <input
              id="pos-discount"
              inputMode="numeric"
              value={discount}
              onChange={(e) => setDiscount(e.target.value.replace(/\D/g, ''))}
              placeholder="0"
            />
          </div>
          {errors.discount && <p className="form-error small">{errors.discount}</p>}
          <div className="pos-total">
            <span>Total</span>
            <span>{formatNaira(total)}</span>
          </div>
        </div>

        <div className="segmented pos-methods" role="group" aria-label="Payment method">
          {PAYMENT_METHODS.map((m) => (
            <button key={m.value} type="button" aria-pressed={method === m.value} onClick={() => setMethod(m.value)}>
              {m.label}
            </button>
          ))}
        </div>

        <div className="field-row">
          {method === 'cash' ? (
            <Field
              label="Cash received (₦)"
              error={errors.amount_tendered}
              hint={tendered !== '' && change >= 0 ? `Change: ${formatNaira(change)}` : 'Optional'}
            >
              <input
                inputMode="numeric"
                value={tendered}
                onChange={(e) => setTendered(e.target.value.replace(/\D/g, ''))}
              />
            </Field>
          ) : (
            <Field label="Reference" hint="Terminal slip or transfer reference" error={errors.payment_reference}>
              <input value={reference} onChange={(e) => setReference(e.target.value)} autoComplete="off" />
            </Field>
          )}
          <Field label="Customer" hint="Optional" error={errors.customer_name}>
            <input value={customer} onChange={(e) => setCustomer(e.target.value)} autoComplete="off" />
          </Field>
        </div>

        {(lineErrors.length > 0 || errors.form || errors.sold_at) && (
          <div className="form-error" role="alert">
            <AlertCircle size={16} />
            <span>{[...lineErrors.map(([, v]) => v), errors.form, errors.sold_at].filter(Boolean).join(' ')}</span>
          </div>
        )}

        {readOnly ? (
          <LockedAction label="Complete sale" icon={<CheckCircle2 size={18} />} className="btn btn-primary btn-block" />
        ) : (
          <button
            type="button"
            className="btn btn-primary btn-block"
            disabled={cart.length === 0 || sell.isPending}
            onClick={checkout}
          >
            <CheckCircle2 size={18} /> {sell.isPending ? 'Recording…' : `Complete sale · ${formatNaira(total)}`}
          </button>
        )}
      </section>

      <Modal open={done !== null} onClose={() => setDone(null)} title="Sale recorded" icon={<ReceiptIcon size={20} />}>
        {done && (
          <div className="stack" style={{ gap: '1rem' }}>
            <ReceiptView sale={done} onPrint={() => printReceipt(done, facilityName, user.organization?.name)} />
            <div className="head-actions" style={{ justifyContent: 'flex-end' }}>
              <button type="button" className="btn btn-primary" onClick={() => setDone(null)}>
                New sale
              </button>
            </div>
          </div>
        )}
      </Modal>
    </div>
  )
}

function SalesTab({
  facilityId,
  facilityName,
  user,
  canVoid,
}: {
  facilityId: number
  facilityName: string
  user: User
  canVoid: boolean
}) {
  const today = todayInLagos()
  const [filters, setFilters] = useState<SaleFilters>({ date_from: today, date_to: today, page: 1, per_page: 25 })
  const summary = useSalesSummary(facilityId, filters.date_from ?? today, filters.date_to ?? today)
  const sales = useSales(facilityId, filters)
  const voidSale = useVoidSale(facilityId)
  const [open, setOpen] = useState<Sale | null>(null)
  const [voiding, setVoiding] = useState(false)
  const [reason, setReason] = useState('')
  const s = summary.data
  const set = (patch: Partial<SaleFilters>) => setFilters((f) => ({ ...f, page: 1, ...patch }))
  const pagination = sales.data?.meta.pagination

  function close() {
    setOpen(null)
    setVoiding(false)
    setReason('')
    voidSale.reset()
  }

  return (
    <>
      <div className="card-head" style={{ marginBottom: 0 }}>
        <div className="field-row" style={{ alignItems: 'end' }}>
          <Field label="From">
            <input
              type="date"
              value={filters.date_from ?? ''}
              max={filters.date_to}
              onChange={(e) => set({ date_from: e.target.value || undefined })}
            />
          </Field>
          <Field label="To">
            <input
              type="date"
              value={filters.date_to ?? ''}
              min={filters.date_from}
              max={today}
              onChange={(e) => set({ date_to: e.target.value || undefined })}
            />
          </Field>
        </div>
      </div>

      <div className="kpi-grid">
        <KpiTile
          label="Takings"
          value={s ? formatNaira(s.total) : '—'}
          sub={s && s.discounts > 0 ? `after ${formatNaira(s.discounts)} discounts` : undefined}
          icon={Banknote}
          tone="primary"
        />
        <KpiTile
          label="Sales"
          value={s ? formatQty(s.sales) : '—'}
          sub={s ? `${formatQty(s.items_sold)} items` : undefined}
          icon={ReceiptIcon}
        />
        <KpiTile
          label="By method"
          value={s ? formatNaira(s.by_method.cash) : '—'}
          sub={
            s
              ? `cash · card ${formatNaira(s.by_method.card)} · transfer ${formatNaira(s.by_method.transfer)}`
              : undefined
          }
          icon={TrendingUp}
        />
        <KpiTile
          label="Voided"
          value={s ? formatQty(s.voided) : '—'}
          icon={Ban}
          tone={s && s.voided > 0 ? 'warning' : 'default'}
        />
      </div>

      {s && s.top_products.length > 0 && (
        <section className="card">
          <div className="card-head">
            <div>
              <h2>Best sellers</h2>
              <p>By takings in this period</p>
            </div>
          </div>
          <div className="table-wrap">
            <table className="table">
              <thead>
                <tr>
                  <th>Product</th>
                  <th className="num">Sold</th>
                  <th className="num">Takings</th>
                </tr>
              </thead>
              <tbody>
                {s.top_products.map((p) => (
                  <tr key={p.product_id}>
                    <td>{p.name}</td>
                    <td className="num">{formatQty(p.quantity)}</td>
                    <td className="num">{formatNaira(p.total)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </section>
      )}

      <section className="card card-flush">
        <div className="card-head">
          <div>
            <h2>Sales</h2>
            <p>Newest first</p>
          </div>
          <div className="segmented" role="group" aria-label="Status">
            {(
              [
                [undefined, 'All'],
                ['completed', 'Completed'],
                ['voided', 'Voided'],
              ] as const
            ).map(([value, label]) => (
              <button
                key={label}
                type="button"
                aria-pressed={filters.status === value}
                onClick={() => set({ status: value })}
              >
                {label}
              </button>
            ))}
          </div>
        </div>
        {sales.isError ? (
          <ErrorState error={sales.error} />
        ) : sales.isPending ? (
          <Loading />
        ) : sales.data.data.length === 0 ? (
          <div className="page-state" style={{ padding: '2.5rem 1rem' }}>
            <ReceiptIcon size={28} aria-hidden /> No sales in this period.
          </div>
        ) : (
          <div className={`table-wrap${sales.isFetching ? ' is-fetching' : ''}`}>
            <table className="table table-click">
              <thead>
                <tr>
                  <th>Time</th>
                  <th>Sale</th>
                  <th className="hide-sm">Items</th>
                  <th>Paid by</th>
                  <th className="num">Total</th>
                </tr>
              </thead>
              <tbody>
                {sales.data.data.map((sale) => (
                  <tr
                    key={sale.id}
                    onClick={() => setOpen(sale)}
                    className={sale.status === 'voided' ? 'row-muted' : undefined}
                  >
                    <td className="nowrap">{formatSoldAt(sale.sold_at)}</td>
                    <td>
                      <div className="cell-title mono">{sale.sale_no}</div>
                      <div className="muted small">
                        {sale.customer_name ?? ''}
                        {sale.status === 'voided' && <span className="badge badge-critical">Voided</span>}
                      </div>
                    </td>
                    <td className="hide-sm small">
                      {sale.items.map((l) => `${l.quantity} × ${l.product.name}`).join(', ')}
                    </td>
                    <td>{paymentLabel(sale.payment_method)}</td>
                    <td className="num nowrap">{formatNaira(sale.total)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {pagination && pagination.last_page > 1 && (
          <nav className="pager" aria-label="Pages" style={{ padding: '0 1.25rem 1.1rem' }}>
            <button
              type="button"
              className="btn btn-ghost"
              disabled={filters.page <= 1}
              onClick={() => setFilters((f) => ({ ...f, page: f.page - 1 }))}
            >
              ← Newer
            </button>
            <span className="muted">
              Page {pagination.current_page} of {formatQty(pagination.last_page)} · {formatQty(pagination.total)} sales
            </span>
            <button
              type="button"
              className="btn btn-ghost"
              disabled={filters.page >= pagination.last_page}
              onClick={() => setFilters((f) => ({ ...f, page: f.page + 1 }))}
            >
              Older →
            </button>
          </nav>
        )}
      </section>

      <Modal open={open !== null} onClose={close} title={open?.sale_no ?? ''} icon={<ReceiptIcon size={20} />}>
        {open && (
          <div className="stack" style={{ gap: '1rem' }}>
            <ReceiptView sale={open} onPrint={() => printReceipt(open, facilityName, user.organization?.name)} />
            {canVoid &&
              open.status === 'completed' &&
              !isReadOnly(user) &&
              (voiding ? (
                <form
                  className="stack"
                  style={{ gap: '0.75rem' }}
                  onSubmit={(e) => {
                    e.preventDefault()
                    voidSale.mutate({ id: open.id, reason: reason.trim() }, { onSuccess: (sale) => setOpen(sale) })
                  }}
                >
                  <Field
                    label="Why is it being voided?"
                    hint="Shown on the Stock Card row that puts the stock back"
                    error={voidSale.error ? (fieldErrors(voidSale.error).reason ?? voidSale.error.message) : undefined}
                  >
                    <input value={reason} onChange={(e) => setReason(e.target.value)} autoFocus maxLength={500} />
                  </Field>
                  <div className="head-actions" style={{ justifyContent: 'flex-end' }}>
                    <button type="button" className="btn btn-ghost" onClick={() => setVoiding(false)}>
                      Keep it
                    </button>
                    <button type="submit" className="btn btn-danger" disabled={!reason.trim() || voidSale.isPending}>
                      <Ban size={16} /> Void sale
                    </button>
                  </div>
                </form>
              ) : (
                <div className="head-actions" style={{ justifyContent: 'flex-end' }}>
                  <button type="button" className="btn btn-ghost" onClick={() => setVoiding(true)}>
                    <Ban size={16} /> Void this sale
                  </button>
                </div>
              ))}
          </div>
        )}
      </Modal>
    </>
  )
}

/** A copy of a record without one key. */
function without<T>(record: Record<number, T>, key: number): Record<number, T> {
  const copy = { ...record }
  delete copy[key]
  return copy
}

function PricesTab({ facilityId, readOnly }: { facilityId: number; readOnly: boolean }) {
  const items = useSaleItems(facilityId)
  const setPrice = useSetPrice(facilityId)
  const [query, setQuery] = useState('')
  const [draft, setDraft] = useState<Record<number, string>>({})
  const [errors, setErrors] = useState<Record<number, string>>({})

  const shown = (items.data ?? []).filter((o) =>
    `${o.product.name} ${o.product.sku}`.toLowerCase().includes(query.trim().toLowerCase()),
  )

  function save(o: SaleItemOption, value: string | null) {
    const price = value === null ? null : Number(value)
    if (price !== null && !(price >= 0)) return
    setPrice.mutate(
      { productId: o.product.id, price },
      {
        onSuccess: () => {
          setDraft((d) => without(d, o.product.id))
          setErrors((e) => without(e, o.product.id))
        },
        onError: (err) => setErrors((e) => ({ ...e, [o.product.id]: fieldErrors(err).price ?? err.message })),
      },
    )
  }

  return (
    <section className="card card-flush">
      <div className="card-head">
        <div>
          <h2>
            <Tag size={18} /> Selling prices here
          </h2>
          <p>Each product sells at the catalog price unless you set this facility’s own. Prices are whole naira.</p>
        </div>
        <label className="search">
          <Search size={16} />
          <input
            type="search"
            placeholder="Search…"
            aria-label="Search products"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
          />
        </label>
      </div>
      {items.isError ? (
        <ErrorState error={items.error} />
      ) : items.isPending ? (
        <Loading />
      ) : (
        <div className="table-wrap">
          <table className="table">
            <thead>
              <tr>
                <th>Product</th>
                <th className="num">Catalog price</th>
                <th>Price here</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {shown.map((o) => {
                const own = o.price_source === 'facility' ? String(o.price) : ''
                const value = draft[o.product.id] ?? own
                const changed = value !== own
                return (
                  <tr key={o.product.id}>
                    <td>
                      <div className="cell-title">{o.product.name}</div>
                      <div className="muted small">{o.product.sku}</div>
                    </td>
                    <td className="num">
                      {o.catalog_price === null ? <span className="muted">Not set</span> : formatNaira(o.catalog_price)}
                    </td>
                    <td>
                      <input
                        className="input-sm"
                        inputMode="numeric"
                        placeholder={o.catalog_price === null ? 'Not for sale' : 'Catalog price'}
                        aria-label={`Price of ${o.product.name} here`}
                        value={value}
                        disabled={readOnly}
                        onChange={(e) => setDraft((d) => ({ ...d, [o.product.id]: e.target.value.replace(/\D/g, '') }))}
                      />
                      {errors[o.product.id] && <div className="form-error small">{errors[o.product.id]}</div>}
                    </td>
                    <td className="num nowrap">
                      {changed && (
                        <button
                          type="button"
                          className="btn btn-primary btn-sm"
                          disabled={setPrice.isPending}
                          onClick={() => save(o, value === '' ? null : value)}
                        >
                          Save
                        </button>
                      )}
                      {!changed && o.price_source === 'facility' && !readOnly && (
                        <button
                          type="button"
                          className="btn btn-ghost btn-sm"
                          disabled={setPrice.isPending}
                          onClick={() => save(o, null)}
                        >
                          Use catalog
                        </button>
                      )}
                    </td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      )}
    </section>
  )
}
