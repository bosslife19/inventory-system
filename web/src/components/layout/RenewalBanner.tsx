import { CalendarClock, Lock } from 'lucide-react'
import { Link } from 'react-router-dom'
import { formatDate } from '../../lib/format'
import type { Membership } from '../../lib/types'
import { useUser } from '../../lib/user-context'

/**
 * The plan's state when it needs attention: read-only once the trial or paid
 * plan has ended, the trial's days left throughout it, and from two weeks
 * before a paid plan ends. Admins get a link to the Billing page.
 */
export function RenewalBanner({ organization: o }: { organization: Membership }) {
  const isAdmin = useUser().role === 'admin'
  const when = (days: number) => (days === 1 ? 'today' : `in ${days} days`)

  if (o.plan === 'expired') {
    return (
      <div className="renewal-banner renewal-banner-expired" role="status">
        <Lock size={18} aria-hidden />
        <span>
          {o.name}’s trial or plan has ended, so it’s read-only: you can view everything, but nothing new can be
          recorded until it’s paid for. Nothing has been deleted.{' '}
          {isAdmin ? (
            <Link to="/billing" className="renewal-link">
              Choose a plan
            </Link>
          ) : (
            'Ask your organization’s admin to subscribe.'
          )}
        </span>
      </div>
    )
  }

  if (!o.renewal_due || o.days_left === null) return null
  const lastDay = o.plan === 'trial' ? o.trial_ends_at : o.paid_until

  return (
    <div className="renewal-banner" role="status">
      <CalendarClock size={18} aria-hidden />
      <span>
        {o.plan === 'trial'
          ? `${o.name}’s free trial ends ${when(o.days_left)}${lastDay ? ` (${formatDate(lastDay)})` : ''}. After that it’s read-only until a plan is paid for — nothing is lost.`
          : `${o.name}’s plan ends ${when(o.days_left)}${lastDay ? ` (${formatDate(lastDay)})` : ''}. After that it’s read-only until it’s renewed — nothing is lost.`}{' '}
        {isAdmin && (
          <Link to="/billing" className="renewal-link">
            {o.plan === 'trial' ? 'Subscribe' : 'Renew now'}
          </Link>
        )}
      </span>
    </div>
  )
}
