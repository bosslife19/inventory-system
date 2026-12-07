import { Search } from 'lucide-react'
import { useState } from 'react'
import { useFacilitySearch, useUnit, useUnits } from '../../lib/hierarchy-queries'

interface PickerProps {
  value: number | null
  onChange: (id: number | null) => void
  disabled?: boolean
  /** Shown as the empty option. */
  placeholder?: string
}

/** Narrows long lists; only shown once there is something to narrow. */
function SearchBox({ value, onChange, label }: { value: string; onChange: (v: string) => void; label: string }) {
  return (
    <label className="search picker-search">
      <Search size={15} />
      <input
        type="search"
        value={value}
        onChange={(e) => onChange(e.target.value)}
        placeholder={`Search ${label}…`}
        aria-label={`Search ${label}`}
      />
    </label>
  )
}

/**
 * Choose a unit in the user's area, optionally at one level (a role's
 * level). Lists every unit at the level, narrowed by name as you type.
 */
export function UnitPicker({
  levelId,
  value,
  onChange,
  disabled,
  placeholder = 'Select…',
}: PickerProps & { levelId?: number | null }) {
  const [q, setQ] = useState('')
  const units = useUnits({ org_level_id: levelId ?? undefined, q: q.trim() || undefined }, levelId !== null)
  const current = useUnit(value)
  const options = units.data ?? []
  const missing = value !== null && current.data && !options.some((u) => u.id === value)

  return (
    <div className="picker">
      {(options.length > 12 || q) && <SearchBox value={q} onChange={setQ} label="units" />}
      <select
        value={value ?? ''}
        disabled={disabled || levelId === null}
        onChange={(e) => onChange(e.target.value ? Number(e.target.value) : null)}
      >
        <option value="">
          {levelId === null ? 'Choose a role first' : units.isPending ? 'Loading…' : placeholder}
        </option>
        {missing && current.data && <option value={current.data.data.id}>{current.data.data.name}</option>}
        {options.map((u) => (
          <option key={u.id} value={u.id}>
            {u.name}
            {u.state && !u.name.includes(u.state.name) ? ` · ${u.state.name}` : ''}
          </option>
        ))}
      </select>
    </div>
  )
}

/** Choose an outlet (not a store) in the user's area, narrowed by name as you type. */
export function FacilityPicker({
  value,
  onChange,
  disabled,
  placeholder = 'Select…',
  currentName,
}: PickerProps & { currentName?: string }) {
  const [q, setQ] = useState('')
  const facilities = useFacilitySearch({ q: q.trim() || undefined })
  const options = facilities.data ?? []
  const missing = value !== null && !options.some((f) => f.id === value)

  return (
    <div className="picker">
      {(options.length > 12 || q) && <SearchBox value={q} onChange={setQ} label="facilities" />}
      <select
        value={value ?? ''}
        disabled={disabled}
        onChange={(e) => onChange(e.target.value ? Number(e.target.value) : null)}
      >
        <option value="">{facilities.isPending ? 'Loading…' : placeholder}</option>
        {missing && <option value={value}>{currentName ?? 'Current facility'}</option>}
        {options.map((f) => (
          <option key={f.id} value={f.id}>
            {f.name}
            {f.org_unit ? ` · ${f.org_unit.name}` : f.lga ? ` · ${f.lga.name}` : ''}
          </option>
        ))}
      </select>
    </div>
  )
}
