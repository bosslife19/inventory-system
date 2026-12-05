import { router } from 'expo-router';
import { Minus, Plus, Receipt, Search, ShoppingCart, Trash2 } from 'lucide-react-native';
import { useMemo, useState } from 'react';
import { Pressable, StyleSheet, View } from 'react-native';

import { Sheet, SheetSection } from '@/components/sheet';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Segmented } from '@/components/ui/chip';
import { Loading } from '@/components/ui/misc';
import { Text } from '@/components/ui/text';
import { TextField } from '@/components/ui/text-field';
import { useToast } from '@/components/ui/toast';
import { Radius, Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { formatNaira, formatQty } from '@/lib/format';
import { enqueue, useOutbox } from '@/lib/offlineQueue';
import { isReadOnly } from '@/lib/plan';
import { useSaleItems } from '@/lib/queries';
import { useFacilityId, useUser } from '@/lib/session';
import { requestSync, useSyncState } from '@/lib/sync';
import type { PaymentMethod, SaleItemOption } from '@/lib/types';

const METHODS: { value: PaymentMethod; label: string }[] = [
  { value: 'cash', label: 'Cash' },
  { value: 'card', label: 'Card' },
  { value: 'transfer', label: 'Transfer' },
];

const digits = (s: string) => s.replace(/\D/g, '');

/**
 * The till (docs/API_CONTRACT.md, "Point of sale"): pick products, take
 * payment, done. The sale goes to the outbox first, so it works offline; the
 * server prices it and issues it off the Stock Card when it synces. The sums
 * here are only what the till shows meanwhile.
 */
export default function PointOfSale() {
  const c = useTheme();
  const toast = useToast();
  const user = useUser();
  const facilityId = useFacilityId();
  const { online } = useSyncState();
  const items = useSaleItems(facilityId);
  const outbox = useOutbox();
  const [search, setSearch] = useState('');
  const [cart, setCart] = useState<{ option: SaleItemOption; quantity: number }[]>([]);
  const [method, setMethod] = useState<PaymentMethod>('cash');
  const [discount, setDiscount] = useState('');
  const [tendered, setTendered] = useState('');
  const [reference, setReference] = useState('');
  const [customer, setCustomer] = useState('');
  const [errors, setErrors] = useState<Record<string, string>>({});

  // Sales still waiting to sync have already left the shelf.
  const queued = useMemo(() => {
    const m = new Map<number, number>();
    for (const i of outbox) {
      if (i.kind !== 'sale' || i.facilityId !== facilityId || i.status === 'failed') continue;
      for (const l of i.body.items) m.set(l.product_id, (m.get(l.product_id) ?? 0) + l.quantity);
    }
    return m;
  }, [outbox, facilityId]);

  if (items.isPending) return <Loading />;

  const available = (o: SaleItemOption) => Math.max(0, o.quantity_available - (queued.get(o.product.id) ?? 0));
  const inCart = (id: number) => cart.find((l) => l.option.product.id === id)?.quantity ?? 0;
  const q = search.trim().toLowerCase();
  const sellable = (items.data ?? []).filter((o) => o.price !== null && available(o) > 0);
  const matches = (q ? sellable.filter((o) => `${o.product.name} ${o.product.sku}`.toLowerCase().includes(q)) : sellable).slice(0, 30);

  const subtotal = cart.reduce((sum, l) => sum + l.quantity * (l.option.price ?? 0), 0);
  const off = Math.min(Number(discount) || 0, subtotal);
  const total = subtotal - off;
  const cash = Number(tendered) || 0;

  function setQty(option: SaleItemOption, quantity: number) {
    const max = available(option);
    setCart((current) => {
      const rest = current.filter((l) => l.option.product.id !== option.product.id);
      const next = Math.max(0, Math.min(quantity, max));
      if (next === 0) return rest;
      const existing = current.find((l) => l.option.product.id === option.product.id);
      return existing ? current.map((l) => (l === existing ? { ...l, quantity: next } : l)) : [...current, { option, quantity: next }];
    });
  }

  function save() {
    const e: Record<string, string> = {};
    if (cart.length === 0) e.cart = 'Add at least one product.';
    if (method === 'cash' && tendered !== '' && cash < total) e.tendered = `Less than the total (${formatNaira(total)}).`;
    setErrors(e);
    if (Object.keys(e).length) return;

    enqueue({
      kind: 'sale',
      facilityId,
      total,
      body: {
        sold_at: new Date().toISOString(),
        payment_method: method,
        items: cart.map((l) => ({ product_id: l.option.product.id, quantity: l.quantity })),
        discount: off || null,
        amount_tendered: method === 'cash' && tendered !== '' ? cash : null,
        payment_reference: method !== 'cash' ? reference.trim() || null : null,
        customer_name: customer.trim() || null,
      },
    });
    requestSync();
    const change = method === 'cash' && tendered !== '' ? cash - total : 0;
    toast({
      kind: online ? 'success' : 'queued',
      title: `Sale of ${formatNaira(total)} saved${change > 0 ? ` · change ${formatNaira(change)}` : ''}`,
      body: online ? 'It comes off your Stock Card now.' : 'You’re offline — it will send automatically.',
    });
    router.back();
  }

  if (isReadOnly(user)) {
    return (
      <Sheet eyebrow="Point of sale" title="New sale" footer={<Button label="Close" variant="ghost" block onPress={() => router.back()} />}>
        <Text tone="muted">
          Your organization’s plan has ended, so it’s read-only for now. Sales can be recorded again once an admin pays for a plan on the web.
        </Text>
      </Sheet>
    );
  }

  return (
    <Sheet
      eyebrow="Point of sale"
      title="New sale"
      footer={
        <>
          {!online && <Badge label="Offline — sends when you’re back online" tone="warning" />}
          <Button label={cart.length ? `Complete sale · ${formatNaira(total)}` : 'Complete sale'} icon={Receipt} size="lg" block disabled={!cart.length} onPress={save} />
        </>
      }>
      <SheetSection label="Products">
        <TextField icon={Search} value={search} onChangeText={setSearch} placeholder="Search name or code…" />
        {items.isError && !items.data && (
          <Text variant="small" tone="critical">
            Connect once to load this facility’s prices and stock.
          </Text>
        )}
        {matches.map((o) => {
          const n = inCart(o.product.id);
          const left = available(o) - n;
          return (
            <Card key={o.product.id} style={styles.row} onPress={left > 0 ? () => setQty(o, n + 1) : undefined}>
              <View style={{ flex: 1 }}>
                <Text variant="label" numberOfLines={2}>
                  {o.product.name}
                </Text>
                <Text variant="caption" tone="muted">
                  {formatNaira(o.price ?? 0)} · {formatQty(left)} left
                </Text>
              </View>
              {n > 0 ? <Badge label={`${n} in sale`} tone="ok" /> : <Plus size={20} color={c.primary} />}
            </Card>
          );
        })}
        {items.data && sellable.length === 0 && (
          <Text variant="small" tone="muted">
            Nothing to sell yet: products need a selling price (set on the web) and stock on hand.
          </Text>
        )}
      </SheetSection>

      <SheetSection label="Sale">
        {cart.length === 0 ? (
          <View style={styles.empty}>
            <ShoppingCart size={20} color={c.muted} />
            <Text variant="small" tone="muted">
              Tap products above to add them.
            </Text>
          </View>
        ) : (
          cart.map((l) => (
            <View key={l.option.product.id} style={[styles.line, { borderColor: c.border }]}>
              <View style={{ flex: 1 }}>
                <Text variant="label" numberOfLines={1}>
                  {l.option.product.name}
                </Text>
                <Text variant="caption" tone="muted">
                  {formatQty(l.quantity)} × {formatNaira(l.option.price ?? 0)} = {formatNaira(l.quantity * (l.option.price ?? 0))}
                </Text>
              </View>
              <Pressable accessibilityLabel="One fewer" hitSlop={8} onPress={() => setQty(l.option, l.quantity - 1)} style={[styles.step, { backgroundColor: c.surface2 }]}>
                {l.quantity === 1 ? <Trash2 size={16} color={c.critical} /> : <Minus size={16} color={c.text} />}
              </Pressable>
              <Text variant="label" style={{ minWidth: 24, textAlign: 'center' }}>
                {l.quantity}
              </Text>
              <Pressable accessibilityLabel="One more" hitSlop={8} onPress={() => setQty(l.option, l.quantity + 1)} style={[styles.step, { backgroundColor: c.surface2 }]}>
                <Plus size={16} color={c.text} />
              </Pressable>
            </View>
          ))
        )}
        {errors.cart && (
          <Text variant="caption" tone="critical">
            {errors.cart}
          </Text>
        )}
        <View style={[styles.totals, { backgroundColor: c.surface2 }]}>
          <View style={styles.totalRow}>
            <Text tone="muted">Subtotal</Text>
            <Text>{formatNaira(subtotal)}</Text>
          </View>
          {off > 0 && (
            <View style={styles.totalRow}>
              <Text tone="muted">Discount</Text>
              <Text>−{formatNaira(off)}</Text>
            </View>
          )}
          <View style={styles.totalRow}>
            <Text variant="heading">Total</Text>
            <Text variant="heading">{formatNaira(total)}</Text>
          </View>
        </View>
      </SheetSection>

      <SheetSection label="Payment">
        <Segmented options={METHODS} value={method} onChange={setMethod} />
        {method === 'cash' ? (
          <TextField
            label="Cash received (optional)"
            value={tendered}
            onChangeText={(v) => setTendered(digits(v))}
            keyboardType="number-pad"
            error={errors.tendered}
            hint={tendered !== '' && cash >= total ? `Change: ${formatNaira(cash - total)}` : undefined}
          />
        ) : (
          <TextField label="Reference (optional)" value={reference} onChangeText={setReference} placeholder="Terminal slip or transfer ref" />
        )}
        <TextField label="Discount, ₦ (optional)" value={discount} onChangeText={(v) => setDiscount(digits(v))} keyboardType="number-pad" />
        <TextField label="Customer (optional)" value={customer} onChangeText={setCustomer} />
      </SheetSection>
    </Sheet>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center', gap: Spacing.three },
  empty: { flexDirection: 'row', alignItems: 'center', gap: Spacing.two, paddingVertical: Spacing.three },
  line: { flexDirection: 'row', alignItems: 'center', gap: Spacing.two, paddingBottom: Spacing.two, borderBottomWidth: StyleSheet.hairlineWidth },
  step: { width: 34, height: 34, borderRadius: 17, alignItems: 'center', justifyContent: 'center' },
  totals: { gap: Spacing.one, padding: Spacing.three, borderRadius: Radius.md },
  totalRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' },
});
