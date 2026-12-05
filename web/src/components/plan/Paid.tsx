import { CreditCard, Lock, Sparkles } from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { isReadOnly } from '../../lib/plan'
import { usePlatform } from '../../lib/owner-queries'
import { useUser } from '../../lib/user-context'
import { Modal } from '../ui/Modal'

/** Says why it's locked and how to fix it: admins pay on the Billing page, everyone else asks them. */
function UpgradeNote() {
  const owner = usePlatform().data?.name ?? 'the platform owner'
  const user = useUser()
  const isAdmin = user.role === 'admin'

  return (
    <div className="upgrade-note">
      {isReadOnly(user) ? (
        <p>
          Your organization’s trial or plan has ended, so it’s <strong>read-only</strong> for now. Stock Cards,
          dashboards, alerts and reports can still be viewed.
        </p>
      ) : (
        <p>
          Your organization is on the <strong>{user.organization?.tier?.name ?? 'paid'}</strong> plan. A bigger plan
          allows more facilities and accounts.
        </p>
      )}
      <p className="muted">
        {isAdmin
          ? 'You can compare plans and pay online on the Billing page.'
          : `Ask your organization’s admin to subscribe on the Billing page, or to contact ${owner}.`}{' '}
        Nothing you have recorded is lost either way.
      </p>
    </div>
  )
}

/**
 * Stands in for an action the plan doesn't allow right now (it has ended,
 * or a tier limit is reached): the same button with a lock, opening a short
 * explanation instead.
 */
export function LockedAction({
  label,
  icon,
  className = 'btn btn-ghost',
  reason,
}: {
  label: string
  icon?: React.ReactNode
  className?: string
  /** Why it's locked right now, when that's more than the plan having ended (e.g. a tier limit reached). */
  reason?: string
}) {
  const [open, setOpen] = useState(false)
  const user = useUser()
  const isAdmin = user.role === 'admin'
  const hint = isReadOnly(user) ? 'Your plan has ended' : 'Your plan’s limit'

  return (
    <>
      <button type="button" className={`${className} btn-locked`} onClick={() => setOpen(true)} title={hint}>
        {icon} {label} <Lock size={13} aria-label={hint} />
      </button>
      <Modal
        open={open}
        onClose={() => setOpen(false)}
        title={label}
        description={isReadOnly(user) ? 'Plan ended' : 'Plan limit'}
        icon={<Sparkles size={20} />}
      >
        {reason && <p style={{ margin: '0 0 0.9rem' }}>{reason}</p>}
        <UpgradeNote />
        <div className="head-actions" style={{ justifyContent: 'flex-end', marginTop: '1rem' }}>
          {isAdmin ? (
            <>
              <button type="button" className="btn btn-ghost" onClick={() => setOpen(false)}>
                Not now
              </button>
              <Link to="/billing" className="btn btn-primary" onClick={() => setOpen(false)}>
                <CreditCard size={16} /> See plans
              </Link>
            </>
          ) : (
            <button type="button" className="btn btn-primary" onClick={() => setOpen(false)}>
              OK
            </button>
          )}
        </div>
      </Modal>
    </>
  )
}
