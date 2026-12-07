import { AlertCircle, Save, UserPlus } from 'lucide-react'
import { useState } from 'react'
import { useCreateUser, useLgaFacilities, useLgas, useUpdateUser } from '../../lib/admin-queries'
import { fieldErrors } from '../../lib/api-client'
import { onCustomHierarchy, rolesManagedBy } from '../../lib/auth'
import { useHierarchy } from '../../lib/hierarchy-queries'
import { accountsFull } from '../../lib/plan'
import { useStates } from '../../lib/queries'
import type { User, UserRole } from '../../lib/types'
import { Field } from '../form/Field'
import { FacilityPicker, UnitPicker } from '../hierarchy/Pickers'

interface Props {
  me: User
  /** The account being edited; absent to create one. */
  user?: User
  onCreated: (user: User, temporaryPassword: string) => void
  onSaved: (user: User) => void
  onCancel: () => void
}

const toId = (v: string) => (v ? Number(v) : null)

/**
 * Create or edit an account. The roles offered are the organization's roles
 * the signed-in user may give; where it works follows the role: a default
 * role on the default hierarchy is placed by state / LGA / facility as
 * before, anything else by unit (at the role's level) or facility. The API
 * re-checks everything.
 */
export function UserForm({ me, user, onCreated, onSaved, onCancel }: Props) {
  const hierarchy = useHierarchy()
  const roles = rolesManagedBy(me, hierarchy.data?.roles ?? [])
  const custom = onCustomHierarchy(me)
  const limits = me.organization?.limits
  // Paid tier: creating, or bringing back a deactivated account, needs a free place.
  const noPlace = accountsFull(me) && !(user && user.is_active)
  const states = useStates()
  const create = useCreateUser()
  const update = useUpdateUser()

  // Officers are fixed to their own area; admins and federal officers pick.
  const ownState = me.role === 'state_officer' ? me.state_id : null
  const ownLga = me.role === 'lga_officer' ? me.lga_id : null

  const [name, setName] = useState(user?.name ?? '')
  const [email, setEmail] = useState(user?.email ?? '')
  const [roleId, setRoleId] = useState<number | null>(user?.role_id ?? null)
  const chosen = roles.find((r) => r.id === roleId) ?? (roleId === null ? roles[0] : undefined)
  // Default roles on the default hierarchy keep the state / LGA / facility pickers (and the API's role key).
  const legacy = !custom && chosen?.key != null && chosen.key !== 'admin'
  const role = (legacy ? chosen!.key : chosen?.key ?? 'officer') as UserRole
  const [unitId, setUnitId] = useState<number | null>(user?.org_unit?.id ?? null)
  // Edits know only the node's names (node.path), so the pickers start from those.
  const [stateId, setStateId] = useState<number | null>(ownState ?? user?.state_id ?? null)
  const [stateName] = useState(user && user.role !== 'state_officer' ? user.node.path[0] : null)
  const [lgaId, setLgaId] = useState<number | null>(ownLga ?? user?.lga_id ?? null)
  const [lgaName] = useState(user?.role === 'sdp_staff' ? user.node.path[1] : null)
  const [facilityId, setFacilityId] = useState<number | null>(user?.facility_id ?? null)
  const [errors, setErrors] = useState<Record<string, string>>({})

  // Resolve the edited account's state / LGA by name once the lists arrive.
  const resolvedState = stateId ?? states.data?.find((s) => s.name === stateName)?.id ?? null
  const lgas = useLgas(ownLga ? null : resolvedState)
  const resolvedLga = lgaId ?? lgas.data?.find((l) => l.name === lgaName)?.id ?? null
  const facilities = useLgaFacilities(role === 'sdp_staff' ? resolvedLga : null)

  const needsState = legacy && (role === 'state_officer' || ((role === 'lga_officer' || role === 'sdp_staff') && !ownState && !ownLga))
  const needsLga = legacy && (role === 'lga_officer' || role === 'sdp_staff') && !ownLga
  const needsUnit = !legacy && chosen?.scope === 'unit'
  const needsFacility = legacy ? role === 'sdp_staff' : chosen?.scope === 'facility'
  const pending = create.isPending || update.isPending

  function body() {
    const base = { name: name.trim(), email: email.trim() }
    if (legacy) {
      return {
        ...base,
        role,
        state_id: role === 'state_officer' ? resolvedState : null,
        lga_id: role === 'lga_officer' ? resolvedLga : null,
        facility_id: role === 'sdp_staff' ? facilityId : null,
      }
    }
    return {
      ...base,
      role_id: chosen?.id,
      org_unit_id: needsUnit ? unitId : null,
      facility_id: needsFacility ? facilityId : null,
    }
  }

  function submit(e: React.FormEvent) {
    e.preventDefault()
    const b = body()
    const found: Record<string, string> = {}
    if (!b.name) found.name = 'Enter their name.'
    if (!/^\S+@\S+\.\S+$/.test(b.email)) found.email = 'Enter a valid email address.'
    if (!chosen) found.role = 'Choose a role.'
    if (legacy && role === 'state_officer' && !resolvedState) found.state_id = 'Choose the state.'
    if (legacy && role === 'lga_officer' && !resolvedLga) found.lga_id = 'Choose the LGA.'
    if (needsUnit && !unitId) found.org_unit_id = `Choose where this ${chosen?.name.toLowerCase()} works.`
    if (needsFacility && !facilityId) found.facility_id = 'Choose the facility.'
    setErrors(found)
    if (Object.keys(found).length) return

    const onError = (err: Error) => setErrors(fieldErrors(err))
    if (user) {
      update.mutate({ id: user.id, body: b }, { onSuccess: onSaved, onError })
    } else {
      create.mutate(b, { onSuccess: (res) => onCreated(res.data, res.temporary_password), onError })
    }
  }

  const general = Object.entries(errors).filter(
    ([k]) => !['name', 'email', 'role', 'role_id', 'state_id', 'lga_id', 'org_unit_id', 'facility_id'].includes(k),
  )

  return (
    <form onSubmit={submit} noValidate className="stack" style={{ gap: '0.9rem' }}>
      <div className="field-row">
        <Field label="Full name" error={errors.name}>
          <input value={name} onChange={(e) => setName(e.target.value)} autoComplete="off" />
        </Field>
        <Field label="Email" hint="They sign in with this" error={errors.email}>
          <input type="email" value={email} onChange={(e) => setEmail(e.target.value)} autoComplete="off" />
        </Field>
      </div>

      <div className="field-row">
        <Field label="Role" error={errors.role ?? errors.role_id}>
          <select
            value={chosen?.id ?? ''}
            disabled={roles.length <= 1}
            onChange={(e) => {
              setRoleId(Number(e.target.value))
              setFacilityId(null)
              setUnitId(null)
            }}
          >
            {hierarchy.isPending && <option value="">Loading…</option>}
            {roles.map((r) => (
              <option key={r.id} value={r.id}>
                {r.name}
              </option>
            ))}
          </select>
        </Field>

        {needsUnit && (
          <Field label={hierarchy.data?.levels.find((l) => l.id === chosen?.org_level_id)?.name ?? 'Unit'} error={errors.org_unit_id}>
            <UnitPicker levelId={chosen?.org_level_id ?? null} value={unitId} onChange={setUnitId} />
          </Field>
        )}

        {!legacy && needsFacility && (
          <Field label={me.organization?.outlet_label ?? 'Facility'} error={errors.facility_id}>
            <FacilityPicker value={facilityId} onChange={setFacilityId} currentName={user?.node.level === 'facility' ? user.node.name : undefined} />
          </Field>
        )}

        {needsState && (
          <Field label="State" error={errors.state_id}>
            <select
              value={resolvedState ?? ''}
              onChange={(e) => {
                setStateId(toId(e.target.value))
                setLgaId(null)
                setFacilityId(null)
              }}
            >
              <option value="">Select…</option>
              {states.data?.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name}
                </option>
              ))}
            </select>
          </Field>
        )}

        {needsLga && (
          <Field label="LGA" error={errors.lga_id}>
            <select
              value={resolvedLga ?? ''}
              disabled={!resolvedState}
              onChange={(e) => {
                setLgaId(toId(e.target.value))
                setFacilityId(null)
              }}
            >
              <option value="">{resolvedState ? 'Select…' : 'Choose a state first'}</option>
              {lgas.data?.map((l) => (
                <option key={l.id} value={l.id}>
                  {l.name}
                </option>
              ))}
            </select>
          </Field>
        )}

        {legacy && role === 'sdp_staff' && (
          <Field label="Facility" error={errors.facility_id}>
            <select value={facilityId ?? ''} disabled={!resolvedLga} onChange={(e) => setFacilityId(toId(e.target.value))}>
              <option value="">{resolvedLga ? 'Select…' : 'Choose an LGA first'}</option>
              {facilities.data?.map((f) => (
                <option key={f.id} value={f.id} disabled={!f.is_active}>
                  {f.name}
                  {f.is_active ? '' : ' (closed)'}
                </option>
              ))}
            </select>
          </Field>
        )}
      </div>

      {noPlace && !user ? (
        <p className="form-error" role="alert">
          <AlertCircle size={16} /> Your plan’s {limits?.max_accounts} active accounts are all in use. Deactivate one first, or move to a
          bigger plan.
        </p>
      ) : (
        limits?.max_accounts != null &&
        !user && (
          <p className="muted small" style={{ margin: 0 }}>
            Your plan: {limits.accounts_in_use} of {limits.max_accounts} active accounts in use.
          </p>
        )
      )}

      {general.length > 0 && (
        <p className="form-error" role="alert">
          <AlertCircle size={16} /> {general.map(([, v]) => v).join(' ')}
        </p>
      )}

      {!user && (
        <p className="muted small" style={{ margin: 0 }}>
          A temporary password is generated and shown once. They choose their own the first time they sign in.
        </p>
      )}

      <div className="head-actions" style={{ justifyContent: 'flex-end' }}>
        <button type="button" className="btn btn-ghost" onClick={onCancel}>
          Cancel
        </button>
        <button type="submit" className="btn btn-primary" disabled={pending || (noPlace && !user)}>
          {user ? <Save size={16} /> : <UserPlus size={16} />} {pending ? 'Saving…' : user ? 'Save changes' : 'Create account'}
        </button>
      </div>
    </form>
  )
}
