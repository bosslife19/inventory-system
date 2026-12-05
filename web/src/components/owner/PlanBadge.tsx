import { formatDate } from '../../lib/format'
import type { Organization } from '../../lib/types'

/** Plan in force today, with when it ends; suspended trumps it. */
export function PlanBadge({ organization: o }: { organization: Organization }) {
  if (!o.is_active) return <span className="badge badge-critical">Suspended</span>
  const due = o.days_left !== null && o.days_left <= 14

  if (o.effective_plan === 'expired') {
    const ended = o.plan === 'trial' ? o.trial_ends_at : o.paid_until
    return (
      <span
        className="badge badge-neutral"
        title={ended ? `Ended ${formatDate(ended)}; read-only until paid` : undefined}
      >
        {o.plan === 'trial' ? 'Trial ended' : `${o.plan_tier?.name ?? 'Paid'} · lapsed`}
      </span>
    )
  }
  if (o.effective_plan === 'trial') {
    return (
      <span className={`badge ${due ? 'badge-warning' : 'badge-notice'}`}>
        Trial{o.trial_ends_at ? ` · to ${formatDate(o.trial_ends_at)}` : ''}
      </span>
    )
  }

  return (
    <span className={`badge ${due ? 'badge-warning' : 'badge-ok'}`}>
      {o.plan_tier?.name ?? 'Paid'}
      {o.paid_until ? ` · to ${formatDate(o.paid_until)}` : ''}
    </span>
  )
}
