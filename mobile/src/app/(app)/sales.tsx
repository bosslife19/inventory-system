import { router } from 'expo-router';
import { Ban, CloudOff, Plus, Receipt } from 'lucide-react-native';
import { useState } from 'react';
import { FlatList, RefreshControl, StyleSheet, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { PageHeader } from '@/components/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { KpiTile } from '@/components/ui/kpi-tile';
import { EmptyState, Loading } from '@/components/ui/misc';
import { Text } from '@/components/ui/text';
import { TextField } from '@/components/ui/text-field';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { isNetworkError } from '@/lib/api';
import { formatNaira, formatQty, todayInLagos } from '@/lib/format';
import { describe, useOutbox } from '@/lib/offlineQueue';
import { isReadOnly } from '@/lib/plan';
import { useSalesForDay, useSalesSummary, useVoidSale } from '@/lib/queries';
import { useFacilityId, useUser } from '@/lib/session';
import type { Sale } from '@/lib/types';

const METHOD: Record<Sale['payment_method'], string> = { cash: 'Cash', card: 'Card', transfer: 'Transfer' };

const time = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Lagos' });

/**
 * Today's sales at this facility and their takings (online), with sales
 * still waiting in the outbox on top. A sale can be voided here, which puts
 * its stock back on the Stock Card; that needs a connection.
 */
export default function Sales() {
  const c = useTheme();
  const insets = useSafeAreaInsets();
  const user = useUser();
  const facilityId = useFacilityId();
  const today = todayInLagos();
  const sales = useSalesForDay(facilityId, today);
  const summary = useSalesSummary(facilityId, today);
  const voidSale = useVoidSale();
  const queued = useOutbox().filter((i) => i.kind === 'sale' && i.facilityId === facilityId);
  const s = summary.data;

  return (
    <View style={{ flex: 1, backgroundColor: c.bg }}>
      <FlatList
        data={sales.data?.data ?? []}
        keyExtractor={(sale) => String(sale.id)}
        contentContainerStyle={{ paddingBottom: insets.bottom + Spacing.eight }}
        refreshControl={
          <RefreshControl
            refreshing={sales.isRefetching}
            onRefresh={() => {
              void sales.refetch();
              void summary.refetch();
            }}
            tintColor={c.primary}
          />
        }
        ListHeaderComponent={
          <View style={{ gap: Spacing.four, marginBottom: Spacing.four }}>
            <PageHeader back eyebrow="Point of sale" title="Today’s sales" subtitle="Each sale comes off your Stock Card." />
            <View style={[styles.pad, { gap: Spacing.three }]}>
              {!isReadOnly(user) && <Button label="New sale" icon={Plus} block onPress={() => router.push('/pos')} />}
              <View style={styles.kpis}>
                <KpiTile tone="primary" icon={Receipt} label="Takings" value={s ? formatNaira(s.total) : '—'} sub={s ? `${formatQty(s.sales)} sales` : undefined} />
                <KpiTile
                  icon={Receipt}
                  label="Cash"
                  value={s ? formatNaira(s.by_method.cash) : '—'}
                  sub={s ? `Card ${formatNaira(s.by_method.card)} · Transfer ${formatNaira(s.by_method.transfer)}` : undefined}
                />
              </View>
              {queued.map((i) => (
                <Card key={i.id} style={{ borderColor: c.warning }}>
                  <Text variant="label">
                    {describe(i).title} · {describe(i).figure}
                  </Text>
                  <Text variant="caption" tone="warning">
                    {i.status === 'failed' ? `Not accepted — ${i.error ?? 'see Account'}` : 'Waiting to send'} · {describe(i).detail}
                  </Text>
                </Card>
              ))}
            </View>
          </View>
        }
        ItemSeparatorComponent={() => <View style={{ height: Spacing.three }} />}
        renderItem={({ item }) => (
          <View style={styles.pad}>
            <SaleCard
              sale={item}
              canVoid={!isReadOnly(user)}
              onVoid={(reason) => voidSale.mutate({ id: item.id, reason })}
              voiding={voidSale.isPending && voidSale.variables?.id === item.id}
              error={voidSale.isError && voidSale.variables?.id === item.id ? voidSale.error.message : undefined}
            />
          </View>
        )}
        ListEmptyComponent={
          sales.isPending ? (
            <Loading />
          ) : sales.isError && isNetworkError(sales.error) ? (
            <EmptyState icon={CloudOff} title="You're offline" body="Today's sales will load when you're back online." />
          ) : (
            <EmptyState icon={Receipt} title="No sales yet today" body="Sales you ring up show here." />
          )
        }
      />
    </View>
  );
}

function SaleCard({
  sale,
  canVoid,
  onVoid,
  voiding,
  error,
}: {
  sale: Sale;
  canVoid: boolean;
  onVoid: (reason: string) => void;
  voiding: boolean;
  error?: string;
}) {
  const [open, setOpen] = useState(false);
  const [reason, setReason] = useState('');
  const voided = sale.status === 'voided';

  return (
    <Card style={{ gap: Spacing.two, opacity: voided ? 0.7 : 1 }}>
      <View style={styles.row}>
        <View style={{ flex: 1 }}>
          <Text variant="label">
            {sale.sale_no} · {time.format(new Date(sale.sold_at))}
          </Text>
          <Text variant="caption" tone="muted" numberOfLines={2}>
            {sale.items.map((l) => `${l.quantity} × ${l.product.name}`).join(', ')}
          </Text>
        </View>
        <View style={{ alignItems: 'flex-end', gap: 4 }}>
          <Text variant="heading">{formatNaira(sale.total)}</Text>
          {voided ? <Badge label="Voided" tone="critical" /> : <Badge label={METHOD[sale.payment_method]} tone="ok" />}
        </View>
      </View>
      {voided && sale.void_reason && (
        <Text variant="caption" tone="muted">
          Voided: {sale.void_reason}
        </Text>
      )}
      {canVoid && !voided && !open && <Button label="Void sale" icon={Ban} variant="ghost" size="sm" onPress={() => setOpen(true)} />}
      {open && !voided && (
        <View style={{ gap: Spacing.two }}>
          <TextField label="Why is it being voided?" value={reason} onChangeText={setReason} autoFocus />
          <View style={styles.row}>
            <Button label="Keep it" variant="ghost" size="sm" onPress={() => setOpen(false)} style={{ flex: 1 }} />
            <Button label="Void" icon={Ban} size="sm" disabled={!reason.trim()} loading={voiding} onPress={() => onVoid(reason.trim())} style={{ flex: 1 }} />
          </View>
        </View>
      )}
      {error && (
        <Text variant="caption" tone="critical">
          {error}
        </Text>
      )}
    </Card>
  );
}

const styles = StyleSheet.create({
  pad: { paddingHorizontal: Spacing.five },
  row: { flexDirection: 'row', alignItems: 'center', gap: Spacing.three },
  kpis: { flexDirection: 'row', gap: Spacing.three },
});
