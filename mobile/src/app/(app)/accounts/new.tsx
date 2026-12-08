import { router } from 'expo-router';
import { Check, ChevronDown, Search, Share2, UserPlus } from 'lucide-react-native';
import { useState } from 'react';
import { Pressable, Share, StyleSheet, View } from 'react-native';

import { Sheet, SheetSection } from '@/components/sheet';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Chip } from '@/components/ui/chip';
import { Text } from '@/components/ui/text';
import { TextField } from '@/components/ui/text-field';
import { Radius, Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { ApiError, isNetworkError } from '@/lib/api';
import { roleLabel } from '@/lib/format';
import { useCreateUser, useFacilitySearch, useHierarchy, useLgaFacilities, useLgas, useStates, useUnits } from '@/lib/queries';
import { onCustomHierarchy, rolesManagedBy } from '@/lib/roles';
import { useUser } from '@/lib/session';
import type { User, UserRole } from '@/lib/types';

/**
 * Add an account. The roles offered are the organization's roles the
 * signed-in user may give; where it works follows the role: a default role on
 * the default hierarchy is placed by state / LGA / facility, anything else by
 * unit (at the role's level) or facility. The API re-checks everything,
 * including the plan's account limits. Needs a connection: the temporary
 * password comes back from the server.
 */
export default function NewAccount() {
  const me = useUser();
  const hierarchy = useHierarchy();
  const roles = rolesManagedBy(me, hierarchy.data?.roles ?? []);
  const custom = onCustomHierarchy(me);
  const create = useCreateUser();

  // Officers are fixed to their own area; admins and federal officers pick.
  const ownState = me.role === 'state_officer' ? me.state_id : null;
  const ownLga = me.role === 'lga_officer' ? me.lga_id : null;

  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [roleId, setRoleId] = useState<number | null>(null);
  const chosen = roles.find((r) => r.id === roleId) ?? (roleId === null ? roles[0] : undefined);
  // Default roles on the default hierarchy keep the state / LGA / facility pickers (and the API's role key).
  const legacy = !custom && chosen?.key != null && chosen.key !== 'admin';
  const role = (legacy ? chosen!.key : (chosen?.key ?? 'officer')) as UserRole;
  const [unitId, setUnitId] = useState<number | null>(null);
  const [facilityQ, setFacilityQ] = useState('');
  const [stateId, setStateId] = useState<number | null>(ownState);
  const [lgaId, setLgaId] = useState<number | null>(ownLga);
  const [facilityId, setFacilityId] = useState<number | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [created, setCreated] = useState<{ user: User; password: string } | null>(null);

  const needsState = legacy && (role === 'state_officer' || ((role === 'lga_officer' || role === 'sdp_staff') && !ownState && !ownLga));
  const needsLga = legacy && (role === 'lga_officer' || role === 'sdp_staff') && !ownLga;
  const needsUnit = !legacy && chosen?.scope === 'unit';
  const needsFacility = legacy ? role === 'sdp_staff' : chosen?.scope === 'facility';
  const states = useStates();
  const lgas = useLgas(needsLga ? stateId : null);
  const facilities = useLgaFacilities(legacy && role === 'sdp_staff' ? lgaId : null);
  const units = useUnits({ org_level_id: chosen?.org_level_id ?? undefined }, needsUnit && chosen?.org_level_id != null);
  const outlets = useFacilitySearch(facilityQ.trim(), !legacy && needsFacility);
  const unitLevel = hierarchy.data?.levels.find((l) => l.id === chosen?.org_level_id)?.name ?? 'Unit';
  const outletLabel = me.organization?.outlet_label ?? 'Facility';

  if (created) return <Created user={created.user} password={created.password} />;

  function submit() {
    const base = { name: name.trim(), email: email.trim() };
    const body = legacy
      ? {
          ...base,
          role,
          state_id: role === 'state_officer' ? stateId : null,
          lga_id: role === 'lga_officer' ? lgaId : null,
          facility_id: role === 'sdp_staff' ? facilityId : null,
        }
      : { ...base, role_id: chosen?.id, org_unit_id: needsUnit ? unitId : null, facility_id: needsFacility ? facilityId : null };
    const found: Record<string, string> = {};
    if (!base.name) found.name = 'Enter their name.';
    if (!/^\S+@\S+\.\S+$/.test(base.email)) found.email = 'Enter a valid email address.';
    if (!chosen) found.role = 'Choose a role.';
    if (legacy && role === 'state_officer' && !stateId) found.state_id = 'Choose the state.';
    if (legacy && role === 'lga_officer' && !lgaId) found.lga_id = 'Choose the LGA.';
    if (needsUnit && !unitId) found.org_unit_id = `Choose where this ${chosen?.name.toLowerCase()} works.`;
    if (needsFacility && !facilityId) found.facility_id = `Choose the ${outletLabel.toLowerCase()}.`;
    setErrors(found);
    if (Object.keys(found).length) return;

    create.mutate(body, {
      onSuccess: (res) => setCreated({ user: res.data, password: res.temporary_password }),
      onError: (err) => {
        if (isNetworkError(err)) return setErrors({ general: 'You’re offline. Adding an account needs a connection.' });
        const fields = err instanceof ApiError ? Object.fromEntries(Object.entries(err.errors).map(([k, v]) => [k, v[0]])) : {};
        // 402 (plan limit) and 403 come with a message only.
        setErrors(Object.keys(fields).length ? fields : { general: err.message });
      },
    });
  }

  const shownErrors = Object.entries(errors).filter(
    ([k]) => !['name', 'email', 'role', 'role_id', 'state_id', 'lga_id', 'org_unit_id', 'facility_id'].includes(k),
  );

  return (
    <Sheet
      eyebrow="Accounts"
      title="Add an account"
      footer={<Button label="Add account" icon={UserPlus} size="lg" block loading={create.isPending} onPress={submit} />}>
      <SheetSection>
        <TextField label="Full name" value={name} onChangeText={setName} error={errors.name} autoComplete="off" />
        <TextField
          label="Email"
          hint="They sign in with this; their sign-in details are emailed to them"
          value={email}
          onChangeText={setEmail}
          error={errors.email}
          keyboardType="email-address"
          autoCapitalize="none"
          autoCorrect={false}
        />
      </SheetSection>

      {(roles.length > 1 || hierarchy.isPending || errors.role || errors.role_id) && (
        <SheetSection label="Role">
          {hierarchy.isPending && (
            <Text variant="small" tone="muted">
              Loading…
            </Text>
          )}
          <View style={styles.chips}>
            {roles.map((r) => (
              <Chip
                key={r.id}
                label={r.name}
                selected={r.id === chosen?.id}
                onPress={() => {
                  setRoleId(r.id);
                  setFacilityId(null);
                  setUnitId(null);
                }}
              />
            ))}
          </View>
          {(errors.role ?? errors.role_id) && (
            <Text variant="caption" tone="critical">
              {errors.role ?? errors.role_id}
            </Text>
          )}
        </SheetSection>
      )}

      {needsUnit && (
        <SheetSection label={unitLevel}>
          <Picker
            placeholder={`Choose the ${unitLevel.toLowerCase()}`}
            value={unitId}
            options={units.data?.map((u) => ({ id: u.id, name: u.state && !u.name.includes(u.state.name) ? `${u.name} · ${u.state.name}` : u.name })) ?? []}
            loading={units.isFetching}
            error={errors.org_unit_id}
            onChange={setUnitId}
          />
        </SheetSection>
      )}

      {!legacy && needsFacility && (
        <SheetSection label={outletLabel}>
          <Picker
            placeholder={`Choose the ${outletLabel.toLowerCase()}`}
            value={facilityId}
            options={outlets.data?.map((f) => ({ id: f.id, name: f.org_unit ? `${f.name} · ${f.org_unit.name}` : f.lga ? `${f.name} · ${f.lga.name}` : f.name })) ?? []}
            loading={outlets.isFetching}
            error={errors.facility_id}
            onChange={setFacilityId}
            onQuery={setFacilityQ}
          />
        </SheetSection>
      )}

      {needsState && (
        <SheetSection label="State">
          <Picker
            placeholder="Choose the state"
            value={stateId}
            options={states.data?.map((s) => ({ id: s.id, name: s.name })) ?? []}
            loading={states.isPending}
            error={errors.state_id}
            onChange={(id) => {
              setStateId(id);
              setLgaId(null);
              setFacilityId(null);
            }}
          />
        </SheetSection>
      )}

      {needsLga && (
        <SheetSection label="LGA">
          <Picker
            placeholder={stateId ? 'Choose the LGA' : 'Choose a state first'}
            value={lgaId}
            disabled={!stateId}
            options={lgas.data?.map((l) => ({ id: l.id, name: l.name })) ?? []}
            loading={lgas.isFetching}
            error={errors.lga_id}
            onChange={(id) => {
              setLgaId(id);
              setFacilityId(null);
            }}
          />
        </SheetSection>
      )}

      {legacy && role === 'sdp_staff' && (
        <SheetSection label="Facility">
          <Picker
            placeholder={lgaId ? 'Choose the facility' : 'Choose an LGA first'}
            value={facilityId}
            disabled={!lgaId}
            options={facilities.data?.filter((f) => f.is_active).map((f) => ({ id: f.id, name: f.name })) ?? []}
            loading={facilities.isFetching}
            error={errors.facility_id}
            onChange={setFacilityId}
          />
        </SheetSection>
      )}

      {shownErrors.map(([k, message]) => (
        <Text key={k} variant="small" tone="critical">
          {message}
        </Text>
      ))}
    </Sheet>
  );
}

interface PickerProps {
  placeholder: string;
  value: number | null;
  options: { id: number; name: string }[];
  onChange: (id: number) => void;
  loading?: boolean;
  disabled?: boolean;
  error?: string;
  /** Searches the server as you type (lists capped there); options still narrow locally. */
  onQuery?: (q: string) => void;
}

/** A tap-to-open, searchable list (states and LGAs run to dozens). */
function Picker({ placeholder, value, options, onChange, loading, disabled, error, onQuery }: PickerProps) {
  const c = useTheme();
  const [open, setOpen] = useState(false);
  const [q, setQ] = useState('');
  // Keep the chosen option's name while a server search no longer returns it.
  const [picked, setPicked] = useState<{ id: number; name: string } | null>(null);
  const selected = options.find((o) => o.id === value) ?? (picked?.id === value ? picked : undefined);
  const query = (v: string) => {
    setQ(v);
    onQuery?.(v);
  };
  const shown = options.filter((o) => o.name.toLowerCase().includes(q.trim().toLowerCase()));

  return (
    <View style={{ gap: Spacing.two }}>
      <Pressable
        accessibilityRole="button"
        disabled={disabled}
        onPress={() => setOpen(!open)}
        style={[styles.field, { backgroundColor: c.surface, borderColor: error ? c.critical : c.borderStrong, opacity: disabled ? 0.5 : 1 }]}>
        <Text variant="body" tone={selected ? 'default' : 'muted'} style={{ flex: 1 }}>
          {selected?.name ?? (loading && !disabled ? 'Loading…' : placeholder)}
        </Text>
        <ChevronDown size={18} color={c.muted} />
      </Pressable>
      {error && (
        <Text variant="caption" tone="critical">
          {error}
        </Text>
      )}
      {open && !disabled && (
        <Card padded={false} style={{ overflow: 'hidden' }}>
          {(options.length > 8 || q !== '') && (
            <View style={{ padding: Spacing.three }}>
              <TextField icon={Search} placeholder="Search…" value={q} onChangeText={query} autoCorrect={false} />
            </View>
          )}
          {shown.slice(0, 50).map((o) => (
            <Pressable
              key={o.id}
              onPress={() => {
                onChange(o.id);
                setPicked(o);
                setOpen(false);
                query('');
              }}
              style={({ pressed }) => [styles.option, { borderColor: c.border, backgroundColor: pressed ? c.surface2 : 'transparent' }]}>
              <Text variant="body" style={{ flex: 1 }}>
                {o.name}
              </Text>
              {o.id === value && <Check size={18} color={c.primary} />}
            </Pressable>
          ))}
          {shown.length === 0 && (
            <Text variant="small" tone="muted" style={{ padding: Spacing.four }}>
              {loading ? 'Loading…' : 'Nothing to choose.'}
            </Text>
          )}
        </Card>
      )}
    </View>
  );
}

/** The new account's temporary password, shown once. */
function Created({ user, password }: { user: User; password: string }) {
  const c = useTheme();
  return (
    <Sheet eyebrow="Accounts" title="Account added" footer={<Button label="Done" size="lg" block onPress={() => router.back()} />}>
      <SheetSection>
        <Text variant="body">
          {user.name} ({roleLabel(user)}, {user.node.path.join(' › ')}) can now sign in as {user.email}.
        </Text>
        <View style={[styles.password, { backgroundColor: c.primarySoft }]}>
          <Text variant="caption" tone="secondary">
            Temporary password — shown only now. It’s also emailed to them; they choose their own at first sign-in.
          </Text>
          <Text variant="mono" weight="semibold" selectable style={{ fontSize: 22, lineHeight: 28, color: c.text }}>
            {password}
          </Text>
          <Button
            label="Share"
            icon={Share2}
            variant="ghost"
            size="sm"
            onPress={() => void Share.share({ message: `Sign in as ${user.email} with the temporary password ${password}` })}
          />
        </View>
      </SheetSection>
    </Sheet>
  );
}

const styles = StyleSheet.create({
  chips: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.two,
  },
  field: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.two,
    minHeight: 50,
    paddingHorizontal: Spacing.four,
    borderRadius: Radius.md,
    borderWidth: 1,
  },
  option: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingHorizontal: Spacing.four,
    paddingVertical: Spacing.three,
    borderTopWidth: StyleSheet.hairlineWidth,
  },
  password: {
    gap: Spacing.two,
    padding: Spacing.three,
    borderRadius: Radius.md,
  },
});
