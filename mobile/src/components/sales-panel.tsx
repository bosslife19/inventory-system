import { Banknote, PackageOpen, Receipt, ShoppingBag, TrendingUp } from 'lucide-react-native';
import { useState } from 'react';
import { Pressable, StyleSheet, View } from 'react-native';

import { Card } from '@/components/ui/card';
import { Segmented } from '@/components/ui/chip';
import { KpiTile } from '@/components/ui/kpi-tile';
import { IconChip, SectionHeader } from '@/components/ui/misc';
import { Text } from '@/components/ui/text';
import { Radius, Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { isNetworkError } from '@/lib/api';
import { formatNaira, formatQty, formatShortDate, todayInLagos } from '@/lib/format';
import { useSalesDashboard, type SalesScope } from '@/lib/queries';
import type { SalesDashboardData } from '@/lib/types';

type Period = 'today' | '7d' | '30d' | '90d';

const PERIODS: { value: Period; label: string; days: number }[] = [
  { value: 'today', label: 'Today', days: 1 },
  { value: '7d', label: '7 days', days: 7 },
  { value: '30d', label: '30 days', days: 30 },
  { value: '90d', label: '90 days', days: 90 },
];

const percent = (x: number | null) => (x === null ? '—' : `${Math.round(x * 100)}%`);

/** "+12% on the previous 30 days", or null when there's nothing to compare with. */
function change(now: number, before: number, days: number) {
  if (before === 0) return null;
  const pct = Math.round(((now - before) / Math.abs(before)) * 100);
  return `${pct > 0 ? '+' : ''}${pct}% vs previous ${days === 1 ? 'day' : `${days} days`}`;
}

interface Props {
  scope: SalesScope;
  /** Areas: open a facility from the ranking. */
  onOpenFacility?: (id: number) => void;
}

/**
 * The point of sale on a dashboard, like the web's SalesDashboard: takings
 * and profit with the change on the previous period, takings per day, the
 * fastest-selling products and — across an area — the facilities taking
 * most, or at a facility, priced stock that isn't selling. Display only.
 */
export function SalesPanel({ scope, onOpenFacility }: Props) {
  const [period, setPeriod] = useState<Period>('30d');
  const days = PERIODS.find((p) => p.value === period)!.days;
  const to = todayInLagos();
  const from = todayInLagos(-(days - 1));
  const query = useSalesDashboard(scope, from, to);
  const area = scope.kind !== 'facility';

  return (
    <View style={{ gap: Spacing.three }}>
      <SectionHeader title="Sales & profit" />
      <Segmented value={period} onChange={setPeriod} options={PERIODS.map((p) => ({ value: p.value, label: p.label }))} />
      {query.data ? (
        <Body d={query.data} area={area} onOpenFacility={onOpenFacility} />
      ) : (
        <Card>
          <Text variant="small" tone="muted">
            {query.isPending ? 'Loading…' : isNetworkError(query.error) ? 'Sales load when you’re back online.' : (query.error?.message ?? '')}
          </Text>
        </Card>
      )}
    </View>
  );
}

function Body({ d, area, onOpenFacility }: { d: SalesDashboardData; area: boolean; onOpenFacility?: (id: number) => void }) {
  const t = d.totals;
  const p = d.previous;

  if (t.sales === 0 && p.sales === 0) {
    return (
      <Card style={styles.row}>
        <IconChip icon={ShoppingBag} tone="ok" size={38} />
        <Text variant="small" tone="muted" style={{ flex: 1 }}>
          No sales {d.days === 1 ? 'today' : 'in this period'}
          {area ? ' at any facility here' : ''}. Sales rung up at the till show here with their profit.
        </Text>
      </Card>
    );
  }

  return (
    <>
      <View style={styles.kpiRow}>
        <KpiTile tone="primary" icon={Banknote} label="Takings" value={formatNaira(t.revenue)} sub={change(t.revenue, p.revenue, d.days) ?? `${formatNaira(t.discounts)} discounts`} />
        <KpiTile
          tone="ink"
          icon={TrendingUp}
          label="Profit"
          value={t.margin === null ? '—' : formatNaira(t.profit)}
          sub={t.margin === null ? 'Enter unit costs on receipts' : `${percent(t.margin)} margin`}
        />
      </View>
      <View style={styles.kpiRow}>
        <KpiTile icon={Receipt} label="Sales" value={formatQty(t.sales)} sub={change(t.sales, p.sales, d.days) ?? (t.voided ? `${t.voided} voided` : 'Completed')} />
        <KpiTile icon={PackageOpen} label="Items sold" value={formatQty(t.items_sold)} sub={`Avg sale ${formatNaira(t.average_sale)}`} />
      </View>

      {t.cost_coverage !== null && t.cost_coverage > 0 && t.cost_coverage < 1 && (
        <Text variant="caption" tone="muted">
          Profit covers {percent(t.cost_coverage)} of takings — the rest was sold without a known cost. Enter unit costs on receipts and it fills in
          overnight.
        </Text>
      )}

      {d.days > 1 && (
        <Card>
          <Text variant="label">Takings per day</Text>
          <DailyBars daily={d.daily} />
        </Card>
      )}

      <Card style={{ gap: Spacing.two }}>
        <Text variant="label">Fastest-selling</Text>
        {d.top_products.length === 0 && (
          <Text variant="small" tone="muted">
            Nothing sold in this period.
          </Text>
        )}
        {d.top_products.slice(0, 5).map((r, i) => {
          const perDay = r.quantity / d.days;
          const daysLeft = r.on_hand !== null && perDay > 0 ? Math.floor(r.on_hand / perDay) : null;
          return (
            <View key={r.product_id} style={styles.listRow}>
              <Text variant="caption" tone="muted" style={{ width: 16 }}>
                {i + 1}
              </Text>
              <View style={{ flex: 1 }}>
                <Text variant="small" weight="semibold" numberOfLines={1}>
                  {r.name}
                </Text>
                <Text variant="caption" tone={daysLeft !== null && daysLeft < 7 ? 'critical' : 'muted'}>
                  {formatQty(r.quantity)} {r.unit_of_measure} sold
                  {daysLeft !== null ? ` · ~${daysLeft} day${daysLeft === 1 ? '' : 's'} of stock left` : ''}
                </Text>
              </View>
              <View style={{ alignItems: 'flex-end' }}>
                <Text variant="small" weight="semibold">
                  {formatNaira(r.revenue)}
                </Text>
                {r.profit !== null && (
                  <Text variant="caption" tone="muted">
                    {formatNaira(r.profit)} profit
                  </Text>
                )}
              </View>
            </View>
          );
        })}
      </Card>

      {area && d.top_facilities.length > 0 && (
        <Card style={{ gap: Spacing.two }}>
          <Text variant="label">Facilities taking most</Text>
          {d.top_facilities.slice(0, 5).map((f, i) => (
            <Pressable key={f.facility_id} onPress={onOpenFacility ? () => onOpenFacility(f.facility_id) : undefined} style={styles.listRow}>
              <Text variant="caption" tone="muted" style={{ width: 16 }}>
                {i + 1}
              </Text>
              <View style={{ flex: 1 }}>
                <Text variant="small" weight="semibold" numberOfLines={1}>
                  {f.name}
                </Text>
                <Text variant="caption" tone="muted">
                  {formatQty(f.sales)} sale{f.sales === 1 ? '' : 's'}
                  {f.profit !== null ? ` · ${formatNaira(f.profit)} profit` : ''}
                </Text>
              </View>
              <Text variant="small" weight="semibold">
                {formatNaira(f.revenue)}
              </Text>
            </Pressable>
          ))}
        </Card>
      )}

      {!area && d.slow_movers.length > 0 && (
        <Card style={{ gap: Spacing.two }}>
          <Text variant="label">In stock, not selling</Text>
          {d.slow_movers.slice(0, 5).map((s) => (
            <View key={s.product_id} style={styles.listRow}>
              <Text variant="small" style={{ flex: 1 }} numberOfLines={1}>
                {s.name}
              </Text>
              <Text variant="caption" tone="muted">
                {formatQty(s.on_hand)} {s.unit_of_measure}, none sold
              </Text>
            </View>
          ))}
        </Card>
      )}
    </>
  );
}

/** Takings per day (per week beyond a month), drawn with plain views like ActivityBars. */
function DailyBars({ daily }: { daily: SalesDashboardData['daily'] }) {
  const c = useTheme();
  const buckets =
    daily.length > 31
      ? Array.from({ length: Math.ceil(daily.length / 7) }, (_, i) => {
          const week = daily.slice(i * 7, i * 7 + 7);
          return { date: week[0].date, revenue: week.reduce((s, x) => s + x.revenue, 0) };
        })
      : daily;
  const shown = buckets.slice(-14);
  const max = Math.max(1, ...shown.map((b) => b.revenue));

  return (
    <View style={[styles.bars, { marginTop: Spacing.three }]}>
      {shown.map((b) => (
        <View key={b.date} style={styles.barCol} accessibilityLabel={`${formatShortDate(b.date)}: ${formatNaira(b.revenue)}`}>
          <View style={[styles.barTrack, { height: 88 }]}>
            <View style={{ height: `${(b.revenue / max) * 100}%`, width: '100%', borderRadius: 4, backgroundColor: c.chart1 }} />
          </View>
          <Text variant="caption" tone="muted" style={{ fontSize: 9 }} numberOfLines={1}>
            {formatShortDate(b.date).split(' ')[0]}
          </Text>
        </View>
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  kpiRow: {
    flexDirection: 'row',
    gap: Spacing.three,
  },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.three,
  },
  listRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.two,
    paddingVertical: Spacing.one,
  },
  bars: {
    flexDirection: 'row',
    alignItems: 'flex-end',
    gap: 3,
  },
  barCol: {
    flex: 1,
    alignItems: 'center',
    gap: 4,
  },
  barTrack: {
    width: '100%',
    justifyContent: 'flex-end',
    borderRadius: Radius.sm,
  },
});
