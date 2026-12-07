import {
  AlertCircle,
  ChevronRight,
  GitBranch,
  Layers,
  LayoutDashboard,
  Pencil,
  Plus,
  Save,
  Search,
  ShieldCheck,
  Trash2,
} from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Field } from '../../components/form/Field'
import { UnitPicker } from '../../components/hierarchy/Pickers'
import { ErrorState, Loading } from '../../components/layout/PageState'
import { Modal } from '../../components/ui/Modal'
import { useLgas } from '../../lib/admin-queries'
import { fieldErrors } from '../../lib/api-client'
import { formatQty } from '../../lib/format'
import {
  useHierarchy,
  useRemoveLevel,
  useSaveLevel,
  useSaveOutletLabel,
  useSaveRole,
  useSaveUnit,
  useUnits,
} from '../../lib/hierarchy-queries'
import { useStates } from '../../lib/queries'
import type { Hierarchy, OrgLevel, OrgUnit, Permission, Role, RoleScope } from '../../lib/types'

type Tab = 'levels' | 'units' | 'roles'

/**
 * The organization's own hierarchy (docs/ROLES_AND_PERMISSIONS.md): its
 * levels, the units at each, and its roles with what each may do. Every
 * organization starts on the default Federal → State → LGA one; this is
 * where its admin reshapes it. The API re-checks everything.
 */
export function HierarchyPage() {
  const hierarchy = useHierarchy()
  const [tab, setTab] = useState<Tab>('levels')

  return (
    <div className="stack">
      <header className="page-head">
        <div>
          <p className="eyebrow">Administration</p>
          <h1>Hierarchy & roles</h1>
          <p className="muted">How your organization is structured, and what each role may do where.</p>
        </div>
        <div className="segmented" role="group" aria-label="Section">
          {(
            [
              ['levels', 'Levels'],
              ['units', 'Units'],
              ['roles', 'Roles'],
            ] as const
          ).map(([value, label]) => (
            <button key={value} type="button" aria-pressed={tab === value} onClick={() => setTab(value)}>
              {label}
            </button>
          ))}
        </div>
      </header>

      {hierarchy.isError ? (
        <ErrorState error={hierarchy.error} />
      ) : hierarchy.isPending ? (
        <Loading />
      ) : tab === 'levels' ? (
        <LevelsTab h={hierarchy.data} />
      ) : tab === 'units' ? (
        <UnitsTab h={hierarchy.data} />
      ) : (
        <RolesTab h={hierarchy.data} />
      )}
    </div>
  )
}

// ---------------------------------------------------------------- levels

function LevelsTab({ h }: { h: Hierarchy }) {
  const [editing, setEditing] = useState<OrgLevel | 'new' | null>(null)
  const remove = useRemoveLevel()
  const levels = [...h.levels].sort((a, b) => a.depth - b.depth)

  return (
    <>
      <OutletLabelCard current={h.outlet_label} />

      <section className="card">
        <div className="card-head">
          <div>
            <h2>
              <Layers size={18} /> Levels
            </h2>
            <p>Top to bottom. {h.outlet_label}s (facilities) can sit on a unit at any level.</p>
          </div>
          <button type="button" className="btn btn-primary" onClick={() => setEditing('new')}>
            <Plus size={18} /> Add level
          </button>
        </div>
        <ol className="level-ladder">
          {levels.map((l) => (
            <li key={l.id}>
              <span className="level-depth">{l.depth + 1}</span>
              <div style={{ flex: 1 }}>
                <strong>{l.name}</strong> {l.key && <span className="badge badge-neutral badge-plain">Default</span>}
                <div className="muted small">
                  {formatQty(l.unit_count)} unit{l.unit_count === 1 ? '' : 's'} ·{' '}
                  {l.has_store
                    ? l.store_supplies_subtree
                      ? 'stores supply everything below'
                      : 'stores supply the level below'
                    : 'no stores'}
                </div>
              </div>
              <button
                type="button"
                className="btn btn-icon"
                aria-label={`Edit ${l.name}`}
                title="Edit"
                onClick={() => setEditing(l)}
              >
                <Pencil size={16} />
              </button>
              {!l.key && l.unit_count === 0 && (
                <button
                  type="button"
                  className="btn btn-icon"
                  aria-label={`Remove ${l.name}`}
                  title="Remove"
                  disabled={remove.isPending}
                  onClick={() => window.confirm(`Remove the ${l.name} level?`) && remove.mutate(l.id)}
                >
                  <Trash2 size={16} />
                </button>
              )}
            </li>
          ))}
        </ol>
        {remove.isError && (
          <p className="form-error" role="alert" style={{ marginTop: '0.75rem' }}>
            <AlertCircle size={16} /> {remove.error.message}
          </p>
        )}
        <p className="muted small" style={{ margin: '0.9rem 0 0' }}>
          Adding a level between two others doesn’t move any units: add the new units, then move the ones below under
          them on the Units tab. The default levels can be renamed but stay.
        </p>
      </section>

      <Modal
        open={editing !== null}
        onClose={() => setEditing(null)}
        title={editing === 'new' ? 'Add a level' : editing ? `Edit ${editing.name}` : ''}
        icon={<Layers size={20} />}
      >
        {editing !== null && (
          <LevelForm level={editing === 'new' ? undefined : editing} levels={levels} onDone={() => setEditing(null)} />
        )}
      </Modal>
    </>
  )
}

function OutletLabelCard({ current }: { current: string }) {
  const save = useSaveOutletLabel()
  const [value, setValue] = useState(current)

  return (
    <section className="card">
      <form
        className="field-row"
        style={{ alignItems: 'end' }}
        onSubmit={(e) => {
          e.preventDefault()
          if (value.trim()) save.mutate(value.trim())
        }}
      >
        <Field
          label="What your facilities are called"
          hint="E.g. SDP, Branch, Pharmacy, Clinic"
          error={save.error?.message}
        >
          <input value={value} onChange={(e) => setValue(e.target.value)} maxLength={50} />
        </Field>
        <div>
          <button type="submit" className="btn btn-ghost" disabled={save.isPending || value.trim() === current}>
            <Save size={16} /> Save
          </button>
        </div>
      </form>
    </section>
  )
}

function LevelForm({ level, levels, onDone }: { level?: OrgLevel; levels: OrgLevel[]; onDone: () => void }) {
  const save = useSaveLevel()
  const [name, setName] = useState(level?.name ?? '')
  const [depth, setDepth] = useState<number>(levels.length)
  const [hasStore, setHasStore] = useState(level?.has_store ?? true)
  const [subtree, setSubtree] = useState(level?.store_supplies_subtree ?? false)
  const [errors, setErrors] = useState<Record<string, string>>({})

  function submit(e: React.FormEvent) {
    e.preventDefault()
    if (!name.trim()) return setErrors({ name: 'Name the level.' })
    const body = {
      name: name.trim(),
      has_store: hasStore,
      store_supplies_subtree: subtree,
      ...(level ? {} : { depth }),
    }
    save.mutate({ id: level?.id, body }, { onSuccess: onDone, onError: (err) => setErrors(fieldErrors(err)) })
  }

  return (
    <form onSubmit={submit} noValidate className="stack" style={{ gap: '0.9rem' }}>
      <Field label="Name" hint="E.g. Region, Zone, Branch" error={errors.name}>
        <input value={name} onChange={(e) => setName(e.target.value)} autoFocus />
      </Field>
      {!level && (
        <Field label="Where" error={errors.depth}>
          <select value={depth} onChange={(e) => setDepth(Number(e.target.value))}>
            {levels.map((l) => (
              <option key={l.id} value={l.depth}>
                Above {l.name}
              </option>
            ))}
            <option value={levels.length}>At the bottom</option>
          </select>
        </Field>
      )}
      <div className="checks">
        <label className="check">
          <input type="checkbox" checked={hasStore} onChange={(e) => setHasStore(e.target.checked)} />
          <span>
            Each unit has a store
            <small>Its officers keep the store’s Stock Card and dispatch from it.</small>
          </span>
        </label>
        <label className="check">
          <input
            type="checkbox"
            checked={subtree}
            disabled={!hasStore}
            onChange={(e) => setSubtree(e.target.checked)}
          />
          <span>
            Its stores supply facilities anywhere below
            <small>Otherwise only the stores of the units directly below, and facilities on the unit itself.</small>
          </span>
        </label>
      </div>
      {errors.form && (
        <p className="form-error" role="alert">
          <AlertCircle size={16} /> {errors.form}
        </p>
      )}
      <FormButtons pending={save.isPending} onCancel={onDone} label={level ? 'Save level' : 'Add level'} />
    </form>
  )
}

// ---------------------------------------------------------------- units

function UnitsTab({ h }: { h: Hierarchy }) {
  const [trail, setTrail] = useState<OrgUnit[]>([])
  const [query, setQuery] = useState('')
  const [editing, setEditing] = useState<OrgUnit | 'new' | null>(null)
  const parent = trail.at(-1)
  const q = query.trim()
  const units = useUnits({ parent_id: q ? undefined : parent?.id, q: q || undefined, include_inactive: true })
  const levelById = new Map(h.levels.map((l) => [l.id, l]))

  return (
    <>
      <section className="card card-flush">
        <div className="card-head" style={{ padding: '1rem 1.25rem 0' }}>
          <div className="tree-crumbs" aria-label="Where you are">
            <GitBranch size={16} />
            <button type="button" onClick={() => setTrail([])}>
              Top
            </button>
            {trail.map((u, i) => (
              <span key={u.id} style={{ display: 'contents' }}>
                <ChevronRight size={14} className="muted" />
                <button type="button" onClick={() => setTrail(trail.slice(0, i + 1))}>
                  {u.name}
                </button>
              </span>
            ))}
          </div>
          <div className="head-actions">
            <label className="search">
              <Search size={16} />
              <input
                type="search"
                placeholder="Find a unit…"
                aria-label="Find a unit"
                value={query}
                onChange={(e) => setQuery(e.target.value)}
              />
            </label>
            <button type="button" className="btn btn-primary" onClick={() => setEditing('new')}>
              <Plus size={18} /> Add unit
            </button>
          </div>
        </div>

        {units.isError ? (
          <ErrorState error={units.error} />
        ) : units.isPending ? (
          <Loading />
        ) : units.data.length === 0 ? (
          <div className="page-state" style={{ padding: '2.5rem 1rem' }}>
            {q ? 'No units match.' : parent ? `Nothing below ${parent.name} yet.` : 'No units yet. Add the top one.'}
          </div>
        ) : (
          <div className="table-wrap">
            <table className="table">
              <thead>
                <tr>
                  <th>Unit</th>
                  <th>Level</th>
                  <th className="num hide-sm">Below</th>
                  <th className="num hide-sm">{h.outlet_label}s</th>
                  <th className="hide-sm">Store</th>
                  <th />
                </tr>
              </thead>
              <tbody>
                {units.data.map((u) => (
                  <tr key={u.id} className={u.is_active ? undefined : 'row-muted'}>
                    <td>
                      {u.child_count > 0 ? (
                        <button
                          type="button"
                          className="link-button cell-title"
                          onClick={() => {
                            setQuery('')
                            setTrail([...trail, u])
                          }}
                        >
                          {u.name} <ChevronRight size={14} />
                        </button>
                      ) : (
                        <span className="cell-title">{u.name}</span>
                      )}
                      <div className="muted small">
                        {[u.lga?.name && `${u.lga.name} LGA`, u.state && !u.lga && `${u.state.name} State`]
                          .filter(Boolean)
                          .join(' · ')}
                        {!u.is_active && <span className="badge badge-neutral">Closed</span>}
                      </div>
                    </td>
                    <td>{u.level.name}</td>
                    <td className="num hide-sm">{formatQty(u.child_count)}</td>
                    <td className="num hide-sm">{formatQty(u.facility_count)}</td>
                    <td className="hide-sm small">
                      {u.store ? <Link to={`/facilities/${u.store.id}`}>{u.store.name}</Link> : '—'}
                    </td>
                    <td className="num nowrap">
                      <Link
                        to={`/units/${u.id}`}
                        className="btn btn-icon"
                        aria-label={`${u.name} dashboard`}
                        title="Dashboard"
                      >
                        <LayoutDashboard size={16} />
                      </Link>
                      <button
                        type="button"
                        className="btn btn-icon"
                        aria-label={`Edit ${u.name}`}
                        title="Edit"
                        onClick={() => setEditing(u)}
                      >
                        <Pencil size={16} />
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      <Modal
        open={editing !== null}
        onClose={() => setEditing(null)}
        title={
          editing === 'new'
            ? `Add a unit${parent ? ` under ${parent.name}` : ''}`
            : editing
              ? `Edit ${editing.name}`
              : ''
        }
        icon={<GitBranch size={20} />}
      >
        {editing !== null && (
          <UnitForm
            unit={editing === 'new' ? undefined : editing}
            parent={parent}
            h={h}
            levelById={levelById}
            onDone={() => setEditing(null)}
          />
        )}
      </Modal>
    </>
  )
}

function UnitForm({
  unit,
  parent,
  h,
  levelById,
  onDone,
}: {
  unit?: OrgUnit
  parent?: OrgUnit
  h: Hierarchy
  levelById: Map<number, OrgLevel>
  onDone: () => void
}) {
  const save = useSaveUnit()
  const states = useStates()
  const levels = [...h.levels].sort((a, b) => a.depth - b.depth)
  const parentDepth = parent ? (levelById.get(parent.level.id)?.depth ?? -1) : -1
  // A new unit sits under a higher level; at the top, it's a top-level unit.
  const allowed = unit ? [] : parent ? levels.filter((l) => l.depth > parentDepth) : levels.slice(0, 1)
  const [name, setName] = useState(unit?.name ?? '')
  const [levelId, setLevelId] = useState<number | null>(unit?.level.id ?? allowed[0]?.id ?? null)
  const [stateId, setStateId] = useState<number | null>(unit?.state?.id ?? null)
  const [lgaId, setLgaId] = useState<number | null>(unit?.lga?.id ?? null)
  const lgas = useLgas(stateId)
  const unitDepth = unit ? (levelById.get(unit.level.id)?.depth ?? 0) : 0
  const higher = levels.filter((l) => l.depth < unitDepth)
  const [moveLevel, setMoveLevel] = useState<number | null>(null)
  const [moveTo, setMoveTo] = useState<number | null>(null)
  const [active, setActive] = useState(unit?.is_active ?? true)
  const [errors, setErrors] = useState<Record<string, string>>({})

  function submit(e: React.FormEvent) {
    e.preventDefault()
    if (!name.trim()) return setErrors({ name: 'Name the unit.' })
    const links = { state_id: stateId, lga_id: lgaId }
    const body = unit
      ? { name: name.trim(), ...links, is_active: active, ...(moveTo ? { parent_id: moveTo } : {}) }
      : { name: name.trim(), org_level_id: levelId ?? undefined, parent_id: parent?.id ?? null, ...links }
    save.mutate({ id: unit?.id, body }, { onSuccess: onDone, onError: (err) => setErrors(fieldErrors(err)) })
  }

  return (
    <form onSubmit={submit} noValidate className="stack" style={{ gap: '0.9rem' }}>
      <div className="field-row">
        <Field label="Name" error={errors.name}>
          <input value={name} onChange={(e) => setName(e.target.value)} autoFocus />
        </Field>
        {!unit && (
          <Field label="Level" error={errors.org_level_id ?? errors.parent_id}>
            <select value={levelId ?? ''} onChange={(e) => setLevelId(Number(e.target.value))}>
              {allowed.map((l) => (
                <option key={l.id} value={l.id}>
                  {l.name}
                </option>
              ))}
            </select>
          </Field>
        )}
      </div>

      <div className="field-row">
        <Field label="Real state (optional)" hint="For addresses and reports" error={errors.state_id}>
          <select
            value={stateId ?? ''}
            onChange={(e) => {
              setStateId(e.target.value ? Number(e.target.value) : null)
              setLgaId(null)
            }}
          >
            <option value="">None</option>
            {states.data?.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </select>
        </Field>
        <Field label="Real LGA (optional)" error={errors.lga_id}>
          <select
            value={lgaId ?? ''}
            disabled={!stateId}
            onChange={(e) => setLgaId(e.target.value ? Number(e.target.value) : null)}
          >
            <option value="">None</option>
            {lgas.data?.map((l) => (
              <option key={l.id} value={l.id}>
                {l.name}
              </option>
            ))}
          </select>
        </Field>
      </div>

      {unit && higher.length > 0 && (
        <fieldset className="fieldset">
          <legend>Move it (with everything below it)</legend>
          <div className="field-row">
            <Field label="Under a unit at level">
              <select
                value={moveLevel ?? ''}
                onChange={(e) => {
                  setMoveLevel(e.target.value ? Number(e.target.value) : null)
                  setMoveTo(null)
                }}
              >
                <option value="">Don’t move</option>
                {higher.map((l) => (
                  <option key={l.id} value={l.id}>
                    {l.name}
                  </option>
                ))}
              </select>
            </Field>
            {moveLevel && (
              <Field label="New parent" error={errors.parent_id}>
                <UnitPicker levelId={moveLevel} value={moveTo} onChange={setMoveTo} />
              </Field>
            )}
          </div>
        </fieldset>
      )}

      {unit && (
        <label className="check">
          <input type="checkbox" checked={active} onChange={(e) => setActive(e.target.checked)} />
          <span>
            Open
            <small>Close it once nothing below it, no facility on it and no account in it is still active.</small>
          </span>
        </label>
      )}
      {(errors.is_active || errors.form) && (
        <p className="form-error" role="alert">
          <AlertCircle size={16} /> {errors.is_active ?? errors.form}
        </p>
      )}
      <FormButtons pending={save.isPending} onCancel={onDone} label={unit ? 'Save unit' : 'Add unit'} />
    </form>
  )
}

// ---------------------------------------------------------------- roles

const SCOPE_LABEL: Record<RoleScope, string> = {
  organization: 'The whole organization',
  unit: 'One unit and everything below it',
  facility: 'One facility',
}

function RolesTab({ h }: { h: Hierarchy }) {
  const [editing, setEditing] = useState<Role | 'new' | null>(null)
  const levelName = (id: number | null) => h.levels.find((l) => l.id === id)?.name

  return (
    <>
      <section className="card card-flush">
        <div className="card-head" style={{ padding: '1rem 1.25rem 0' }}>
          <div>
            <h2>
              <ShieldCheck size={18} /> Roles
            </h2>
            <p>Where each role works and what it may do.</p>
          </div>
          <button type="button" className="btn btn-primary" onClick={() => setEditing('new')}>
            <Plus size={18} /> Add role
          </button>
        </div>
        <div className="table-wrap">
          <table className="table">
            <thead>
              <tr>
                <th>Role</th>
                <th>Works in</th>
                <th className="num hide-sm">Operations</th>
                <th className="num hide-sm">Accounts</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {h.roles.map((r) => (
                <tr key={r.id} className={r.is_active ? undefined : 'row-muted'}>
                  <td>
                    <div className="cell-title">{r.name}</div>
                    <div className="muted small">
                      {r.is_system ? 'Default role' : 'Your role'}
                      {!r.is_active && ' · withdrawn'}
                    </div>
                  </td>
                  <td className="small">
                    {r.scope === 'unit' ? `A ${levelName(r.org_level_id) ?? 'unit'} and below` : SCOPE_LABEL[r.scope]}
                  </td>
                  <td className="num hide-sm">
                    {r.permissions.length} of {h.permissions.length}
                  </td>
                  <td className="num hide-sm">{formatQty(r.user_count)}</td>
                  <td className="num">
                    <button
                      type="button"
                      className="btn btn-icon"
                      aria-label={`Edit ${r.name}`}
                      title="Edit"
                      onClick={() => setEditing(r)}
                    >
                      <Pencil size={16} />
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>

      <Modal
        open={editing !== null}
        onClose={() => setEditing(null)}
        title={editing === 'new' ? 'Add a role' : editing ? `Edit ${editing.name}` : ''}
        icon={<ShieldCheck size={20} />}
        size="lg"
      >
        {editing !== null && (
          <RoleForm role={editing === 'new' ? undefined : editing} h={h} onDone={() => setEditing(null)} />
        )}
      </Modal>
    </>
  )
}

function RoleForm({ role, h, onDone }: { role?: Role; h: Hierarchy; onDone: () => void }) {
  const save = useSaveRole()
  const isAdmin = role?.key === 'admin'
  const fixed = role?.is_system ?? false
  const [name, setName] = useState(role?.name ?? '')
  const [scope, setScope] = useState<RoleScope>(role?.scope ?? 'unit')
  const [levelId, setLevelId] = useState<number | null>(role?.org_level_id ?? h.levels[0]?.id ?? null)
  const [permissions, setPermissions] = useState<string[]>(role?.permissions ?? ['record_stock', 'view_reports'])
  const [manages, setManages] = useState<number[]>(role?.manageable_role_ids ?? [])
  const [active, setActive] = useState(role?.is_active ?? true)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const toggle = <T,>(list: T[], item: T) => (list.includes(item) ? list.filter((x) => x !== item) : [...list, item])

  function submit(e: React.FormEvent) {
    e.preventDefault()
    if (!name.trim()) return setErrors({ name: 'Name the role.' })
    const body = isAdmin
      ? { name: name.trim() }
      : {
          name: name.trim(),
          ...(fixed ? {} : { scope, org_level_id: scope === 'unit' ? levelId : null }),
          permissions: permissions as Permission[],
          manageable_role_ids: permissions.includes('manage_users') ? manages : [],
          is_active: active,
        }
    save.mutate({ id: role?.id, body }, { onSuccess: onDone, onError: (err) => setErrors(fieldErrors(err)) })
  }

  return (
    <form onSubmit={submit} noValidate className="stack" style={{ gap: '0.9rem' }}>
      <div className="field-row">
        <Field label="Name" hint="E.g. Regional manager, Pharmacist, Cashier" error={errors.name}>
          <input value={name} onChange={(e) => setName(e.target.value)} autoFocus />
        </Field>
        <Field label="Works in" hint={fixed ? 'Fixed for the default roles' : undefined} error={errors.scope}>
          <select value={scope} disabled={fixed} onChange={(e) => setScope(e.target.value as RoleScope)}>
            {(Object.keys(SCOPE_LABEL) as RoleScope[]).map((s) => (
              <option key={s} value={s}>
                {SCOPE_LABEL[s]}
              </option>
            ))}
          </select>
        </Field>
        {scope === 'unit' && (
          <Field label="At level" error={errors.org_level_id}>
            <select value={levelId ?? ''} disabled={fixed} onChange={(e) => setLevelId(Number(e.target.value))}>
              {[...h.levels]
                .sort((a, b) => a.depth - b.depth)
                .map((l) => (
                  <option key={l.id} value={l.id}>
                    {l.name}
                  </option>
                ))}
            </select>
          </Field>
        )}
      </div>

      <fieldset className="fieldset">
        <legend>What it may do</legend>
        {isAdmin && <p className="muted small">The admin role always has every operation.</p>}
        <div className="perm-grid">
          {h.permissions.map((p) => (
            <label key={p.value} className="check">
              <input
                type="checkbox"
                checked={isAdmin || permissions.includes(p.value)}
                disabled={isAdmin}
                onChange={() => setPermissions(toggle(permissions, p.value))}
              />
              <span>{p.label}</span>
            </label>
          ))}
        </div>
      </fieldset>

      {!isAdmin && permissions.includes('manage_users') && (
        <fieldset className="fieldset">
          <legend>Accounts it may create and manage (in its area)</legend>
          <div className="perm-grid">
            {h.roles
              .filter((r) => r.id !== role?.id && r.key !== 'admin')
              .map((r) => (
                <label key={r.id} className="check">
                  <input
                    type="checkbox"
                    checked={manages.includes(r.id)}
                    onChange={() => setManages(toggle(manages, r.id))}
                  />
                  <span>{r.name}</span>
                </label>
              ))}
          </div>
        </fieldset>
      )}

      {role && !isAdmin && (
        <label className="check">
          <input type="checkbox" checked={active} onChange={(e) => setActive(e.target.checked)} />
          <span>
            In use
            <small>Untick to withdraw it, once no active account has it.</small>
          </span>
        </label>
      )}
      {(errors.is_active || errors.role || errors.form) && (
        <p className="form-error" role="alert">
          <AlertCircle size={16} /> {errors.is_active ?? errors.role ?? errors.form}
        </p>
      )}
      <FormButtons pending={save.isPending} onCancel={onDone} label={role ? 'Save role' : 'Add role'} />
    </form>
  )
}

function FormButtons({ pending, onCancel, label }: { pending: boolean; onCancel: () => void; label: string }) {
  return (
    <div className="head-actions" style={{ justifyContent: 'flex-end' }}>
      <button type="button" className="btn btn-ghost" onClick={onCancel}>
        Cancel
      </button>
      <button type="submit" className="btn btn-primary" disabled={pending}>
        <Save size={16} /> {pending ? 'Saving…' : label}
      </button>
    </div>
  )
}
