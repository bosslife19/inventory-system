import { Banknote, PackageOpen, Receipt, ShoppingBag, TrendingUp } from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Bar, CartesianGrid, ComposedChart, Line, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { AXIS_TICK } from '../../lib/chart-theme'
import { formatDate, formatNaira, formatQty, todayInLagos } from '../../lib/format'
import { paymentLabel, useSalesDashboard, type SalesScope } from '../../lib/pos-queries'
import type { PaymentMethod, SalesDashboardData } from '../../lib/types'
import { ChartTooltip } from '../charts/ChartTooltip'
import { ErrorState } from '../layout/PageState'
import { KpiTile } from '../ui/KpiTile'

type Period = 'today' | '7d' | '30d' | '90d'

const PERIODS: { value: Period; label: string; days: number }[] = [
  { value: 'today', label: 'Today', days: 1 },
  { value: '7d', label: '7 days', days: 7 },
  { value: '30d', label: '30 days', days: 30 },
  { value: '90d', label: '90 days', days: 90 },
]

const SERIES = [
  { key: 'revenue', label: 'Takings', color: 'var(--chart-1)' },
  { key: 'profit', label: 'Profit', color: 'var(--chart-2)' },
] as const

const shortDay = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', timeZone: 'UTC' })

/** YYYY-MM-DD, n days before a YYYY-MM-DD (calendar arithmetic in UTC, no time-zone drift). */
function daysBefore(date: string, n: number) {
  const d = new Date(`${date}T00:00:00Z`)
  d.setUTCDate(d.getUTCDate() - n)
  return d.toISOString().slice(0, 10)
}

/** "+12% on the previous 30 days", or null when there's nothing to compare with. */
function change(now: number, before: number, days: number) {
  if (before === 0) return null
  const pct = Math.round(((now - before) / Math.abs(before)) * 100)
  return `${pct > 0 ? '+' : ''}${pct}% on the previous ${days === 1 ? 'day' : `${days} days`}`
}

const percent = (x: number | null) => (x === null ? '—' : `${Math.round(x * 100)}%`)

interface Props {
  scope: SalesScope
  /** Where a product row's facility link and the till live; areas link facilities instead. */
  posHref?: string
}

/**
 * The point of sale on a dashboard: takings and profit with the change on the
 * previous period, a daily chart, the fastest-selling and most profitable
 * products, how customers pay, and — across an area — the facilities taking
 * most, or at a facility, priced stock that isn't selling. Display only:
 * every figure comes from the API.
 */
export function SalesDashboard({ scope, posHref }: Props) {
  const [period, setPeriod] = useState<Period>('30d')
  const days = PERIODS.find((p) => p.value === period)!.days
  const to = todayInLagos()
  const from = daysBefore(to, days - 1)
  const query = useSalesDashboard(scope, from, to)
  const area = scope.kind !== 'facility'

  return (
    <section className="card sales-dash">
      <div className="card-head">
        <div>
          <h2>
            <ShoppingBag size={18} /> Sales &amp; profit
          </h2>
          <p>
            Point-of-sale takings{area ? ' across every facility in this area' : ''} ·{' '}
            {days === 1 ? 'today' : `${formatDate(from)} – ${formatDate(to)}`}
            {query.isFetching && !query.isPending ? ' · updating…' : ''}
          </p>
        </div>
        <div className="sales-dash-actions">
          <div className="segmented" role="group" aria-label="Period">
            {PERIODS.map((p) => (
              <button key={p.value} type="button" aria-pressed={period === p.value} onClick={() => setPeriod(p.value)}>
                {p.label}
              </button>
            ))}
          </div>
          {posHref && (
            <Link to={posHref} className="btn btn-primary btn-sm">
              Open the till
            </Link>
          )}
        </div>
      </div>

      {query.isError ? (
        <ErrorState error={query.error} />
      ) : query.isPending ? (
        <div className="chart-box chart-empty">Loading…</div>
      ) : (
        <SalesBody d={query.data} area={area} />
      )}
    </section>
  )
}

function SalesBody({ d, area }: { d: SalesDashboardData; area: boolean }) {
  const t = d.totals
  const p = d.previous
  const partialCost = t.cost_coverage !== null && t.cost_coverage > 0 && t.cost_coverage < 1

  if (t.sales === 0 && p.sales === 0) {
    return (
      <div className="chart-empty sales-empty">
        No sales {d.days === 1 ? 'today' : 'in this period'}
        {area ? ' at any facility here' : ''}. Sales rung up at the till show here with their profit.
      </div>
    )
  }

  return (
    <div className="stack" style={{ gap: '1.25rem' }}>
      <div className="kpi-grid">
        <KpiTile
          tone="primary"
          icon={Banknote}
          label="Takings"
          value={formatNaira(t.revenue)}
          sub={change(t.revenue, p.revenue, d.days) ?? `${formatNaira(t.discounts)} in discounts`}
        />
        <KpiTile
          tone="dark"
          icon={TrendingUp}
          label="Profit"
          value={t.cost_coverage === null || t.margin === null ? '—' : formatNaira(t.profit)}
          sub={
            t.margin === null
              ? 'Enter unit costs on receipts to see profit'
              : [`${percent(t.margin)} margin`, change(t.profit, p.profit, d.days)].filter(Boolean).join(' · ')
          }
        />
        <KpiTile
          icon={Receipt}
          label="Sales"
          value={formatQty(t.sales)}
          sub={
            [change(t.sales, p.sales, d.days), t.voided ? `${t.voided} voided` : null].filter(Boolean).join(' · ') ||
            'Completed sales'
          }
        />
        <KpiTile
          icon={PackageOpen}
          label="Items sold"
          value={formatQty(t.items_sold)}
          sub={`Average sale ${formatNaira(t.average_sale)}`}
        />
      </div>

      {partialCost && (
        <p className="callout">
          Profit covers {percent(t.cost_coverage)} of takings — the rest was sold without a known cost. Enter the unit
          cost on receipts (or a cost price on the product) and it fills in overnight.
        </p>
      )}

      <div className="grid-chart">
        <div>
          <h3 className="sales-sub">Takings and profit per day</h3>
          <DailyChart daily={d.daily} />
        </div>
        <div>
          <h3 className="sales-sub">How customers paid</h3>
          <MethodBars byMethod={d.by_method} />
          {d.by_category.length > 0 && (
            <>
              <h3 className="sales-sub" style={{ marginTop: '1.25rem' }}>
                Takings by category
              </h3>
              <ShareBars
                rows={d.by_category.slice(0, 6).map((c) => ({ key: c.category, label: c.category, value: c.revenue }))}
              />
            </>
          )}
        </div>
      </div>

      <div className="grid-2">
        <div>
          <h3 className="sales-sub">Fastest-selling products</h3>
          <TopProducts rows={d.top_products} days={d.days} facility={!area} />
        </div>
        <div>
          {area ? (
            <>
              <h3 className="sales-sub">Facilities taking most</h3>
              <TopFacilities rows={d.top_facilities} />
            </>
          ) : (
            <>
              <h3 className="sales-sub">Most profitable</h3>
              <MostProfitable rows={d.most_profitable} />
              {d.slow_movers.length > 0 && (
                <>
                  <h3 className="sales-sub" style={{ marginTop: '1.25rem' }}>
                    In stock, not selling
                  </h3>
                  <ul className="sales-list">
                    {d.slow_movers.map((s) => (
                      <li key={s.product_id}>
                        <span>{s.name}</span>
                        <span className="muted">
                          {formatQty(s.on_hand)} {s.unit_of_measure} on hand, none sold
                        </span>
                      </li>
                    ))}
                  </ul>
                </>
              )}
            </>
          )}
        </div>
      </div>

      {area && d.most_profitable.length > 0 && (
        <div>
          <h3 className="sales-sub">Most profitable products</h3>
          <MostProfitable rows={d.most_profitable} />
        </div>
      )}
    </div>
  )
}

function DailyChart({ daily }: { daily: SalesDashboardData['daily'] }) {
  return (
    <>
      <ul className="chart-legend" style={{ marginBottom: '0.75rem' }}>
        {SERIES.map((s) => (
          <li key={s.key}>
            <span className="swatch" style={{ background: s.color }} aria-hidden />
            {s.label}
          </li>
        ))}
      </ul>
      <div className="chart-box">
        <ResponsiveContainer>
          <ComposedChart data={daily} margin={{ top: 8, right: 4, bottom: 0, left: 6 }} barCategoryGap="22%">
            <CartesianGrid vertical={false} stroke="var(--chart-grid)" />
            <XAxis
              dataKey="date"
              tickFormatter={(d: string) => shortDay.format(new Date(`${d}T00:00:00Z`))}
              tick={AXIS_TICK}
              tickLine={false}
              axisLine={{ stroke: 'var(--chart-grid)' }}
              interval="preserveStartEnd"
              minTickGap={16}
            />
            <YAxis
              tick={AXIS_TICK}
              tickLine={false}
              axisLine={false}
              width={56}
              tickFormatter={(n: number) => (Math.abs(n) >= 1000 ? `₦${Math.round(n / 1000)}k` : `₦${n}`)}
            />
            <Tooltip
              cursor={{ fill: 'var(--primary-soft)', opacity: 0.6 }}
              content={({ active, payload }) => {
                const row = payload?.[0]?.payload as SalesDashboardData['daily'][number] | undefined
                if (!active || !row) return null
                return (
                  <ChartTooltip
                    title={`${formatDate(row.date)} · ${row.sales} sale${row.sales === 1 ? '' : 's'}`}
                    rows={SERIES.map((s) => ({ label: s.label, value: formatNaira(row[s.key]), color: s.color }))}
                  />
                )
              }}
            />
            <Bar
              dataKey="revenue"
              name="Takings"
              fill="var(--chart-1)"
              radius={[4, 4, 0, 0]}
              maxBarSize={36}
              isAnimationActive={false}
            />
            <Line
              dataKey="profit"
              name="Profit"
              stroke="var(--chart-2)"
              strokeWidth={2}
              dot={daily.length <= 31}
              isAnimationActive={false}
            />
          </ComposedChart>
        </ResponsiveContainer>
      </div>
    </>
  )
}

function MethodBars({ byMethod }: { byMethod: SalesDashboardData['by_method'] }) {
  const rows = (Object.keys(byMethod) as PaymentMethod[]).map((m) => ({
    key: m,
    label: paymentLabel(m),
    value: byMethod[m],
  }))
  return <ShareBars rows={rows} />
}

/** Labelled horizontal bars with the amount and share written out — no colour-only meaning. */
function ShareBars({ rows }: { rows: { key: string; label: string; value: number }[] }) {
  const total = rows.reduce((s, r) => s + r.value, 0)
  return (
    <ul className="share-bars">
      {rows.map((r) => {
        const share = total ? r.value / total : 0
        return (
          <li key={r.key}>
            <div className="share-bars-head">
              <span>{r.label}</span>
              <span>
                <strong>{formatNaira(r.value)}</strong> <span className="muted">{Math.round(share * 100)}%</span>
              </span>
            </div>
            <div className="share-bars-track" aria-hidden>
              <span style={{ width: `${share * 100}%` }} />
            </div>
          </li>
        )
      })}
    </ul>
  )
}

function TopProducts({
  rows,
  days,
  facility,
}: {
  rows: SalesDashboardData['top_products']
  days: number
  facility: boolean
}) {
  if (rows.length === 0) return <p className="muted">Nothing sold in this period.</p>
  return (
    <div className="table-wrap">
      <table className="table">
        <thead>
          <tr>
            <th>#</th>
            <th>Product</th>
            <th className="num">Sold</th>
            <th className="num">Per day</th>
            <th className="num">Takings</th>
            <th className="num">Profit</th>
            {facility && <th className="num">Stock left</th>}
          </tr>
        </thead>
        <tbody>
          {rows.map((r, i) => {
            const perDay = r.quantity / days
            const daysLeft = r.on_hand !== null && perDay > 0 ? Math.floor(r.on_hand / perDay) : null
            return (
              <tr key={r.product_id}>
                <td className="muted">{i + 1}</td>
                <td>
                  <strong>{r.name}</strong>
                  <div className="muted" style={{ fontSize: '0.78rem' }}>
                    {r.sku}
                  </div>
                </td>
                <td className="num">
                  {formatQty(r.quantity)} <span className="muted">{r.unit_of_measure}</span>
                </td>
                <td className="num">{perDay >= 10 ? formatQty(Math.round(perDay)) : perDay.toFixed(1)}</td>
                <td className="num">{formatNaira(r.revenue)}</td>
                <td className="num">{r.profit === null ? <span className="muted">—</span> : formatNaira(r.profit)}</td>
                {facility && (
                  <td className="num">
                    {formatQty(r.on_hand ?? 0)}
                    {daysLeft !== null && (
                      <div className={daysLeft < 7 ? 'text-critical' : 'muted'} style={{ fontSize: '0.78rem' }}>
                        ~{daysLeft} day{daysLeft === 1 ? '' : 's'}
                      </div>
                    )}
                  </td>
                )}
              </tr>
            )
          })}
        </tbody>
      </table>
    </div>
  )
}

function MostProfitable({ rows }: { rows: SalesDashboardData['most_profitable'] }) {
  if (rows.length === 0) return <p className="muted">No profit to show yet: nothing sold here has a known cost.</p>
  return (
    <ul className="sales-list">
      {rows.map((r) => (
        <li key={r.product_id}>
          <span>
            <strong>{r.name}</strong>{' '}
            <span className="muted">
              · {formatQty(r.quantity)} {r.unit_of_measure}
            </span>
          </span>
          <span>
            <strong>{formatNaira(r.profit ?? 0)}</strong>{' '}
            <span className="muted">{r.revenue ? `${Math.round(((r.profit ?? 0) / r.revenue) * 100)}%` : ''}</span>
          </span>
        </li>
      ))}
    </ul>
  )
}

function TopFacilities({ rows }: { rows: SalesDashboardData['top_facilities'] }) {
  if (rows.length === 0) return <p className="muted">No facility here has sold anything in this period.</p>
  return (
    <div className="table-wrap">
      <table className="table">
        <thead>
          <tr>
            <th>#</th>
            <th>Facility</th>
            <th className="num">Sales</th>
            <th className="num">Takings</th>
            <th className="num">Profit</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((f, i) => (
            <tr key={f.facility_id}>
              <td className="muted">{i + 1}</td>
              <td>
                <Link to={`/facilities/${f.facility_id}`}>{f.name}</Link>
              </td>
              <td className="num">{formatQty(f.sales)}</td>
              <td className="num">{formatNaira(f.revenue)}</td>
              <td className="num">{f.profit === null ? <span className="muted">—</span> : formatNaira(f.profit)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}
