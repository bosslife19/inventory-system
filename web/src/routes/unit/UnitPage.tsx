import { ArrowLeft, Building2 } from 'lucide-react'
import { Link } from 'react-router-dom'
import { ErrorState, Loading } from '../../components/layout/PageState'
import { DrillDownTable } from '../../components/rollup/DrillDownTable'
import { RollupDashboard } from '../../components/rollup/RollupDashboard'
import { StorePanel } from '../../components/rollup/StorePanel'
import { useUnit, useUnitActivity, useUnitSummary } from '../../lib/hierarchy-queries'
import type { RollupSummary, User } from '../../lib/types'

/**
 * Any unit of the organization's own hierarchy (a region, a state, a branch…):
 * the same rollup dashboard as the State and Federal pages, with the units
 * directly below as children, the unit's store, and the outlets on the unit
 * itself. Outlets anywhere below count; stores don't.
 */
export function UnitPage({ unitId, user }: { unitId: number; user: User }) {
  const summary = useUnitSummary(unitId)
  const activity = useUnitActivity(unitId)
  const unit = useUnit(unitId)
  const outletLabel = user.organization?.outlet_label ?? 'Facility'

  if (summary.isPending) return <Loading />
  if (summary.isError) return <ErrorState error={summary.error} />

  const s = summary.data
  const ancestors = unit.data?.ancestors ?? []
  // Back up the tree only as far as the user's own area reaches.
  const ownUnit = user.org_unit?.id
  const canGoUp = s.node.parent !== null && ownUnit !== unitId
  const path = ancestors.map((a) => a.name).join(' › ')
  const childLevel = s.children[0] && 'level_name' in s.children[0] ? s.children[0].level_name : null

  return (
    <div className="stack">
      <RollupDashboard
        back={
          canGoUp &&
          s.node.parent && (
            <Link to={`/units/${s.node.parent.id}`} className="back-link">
              <ArrowLeft size={15} /> {s.node.parent.name}
            </Link>
          )
        }
        eyebrow={`${s.node.level_name} overview`}
        title={s.node.name}
        subtitle={`${path ? `${path} · ` : ''}refreshes every minute${summary.isFetching ? ' · updating…' : ''}`}
        store={s.node.store && <StorePanel store={s.node.store} user={user} />}
        sales={{ kind: 'unit', id: unitId }}
        summary={s as unknown as RollupSummary}
        activity={activity}
        childNoun={childLevel ? `${childLevel} units` : 'Units below'}
        childSingular={childLevel ?? 'Unit'}
        hrefFor={(row) => (row.level === 'facility' ? `/facilities/${row.id}` : `/units/${row.id}`)}
      />

      {s.outlets.length > 0 && (
        <section className="card card-flush">
          <div className="card-head">
            <div>
              <h2>
                <Building2 size={18} /> {outletLabel}s on {s.node.name}
              </h2>
              <p>Directly on this unit, worst first</p>
            </div>
          </div>
          <DrillDownTable rows={s.outlets} childNoun={outletLabel} hrefFor={(row) => `/facilities/${row.id}`} />
        </section>
      )}
    </div>
  )
}
