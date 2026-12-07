import { Navigate, Route, Routes, useParams } from 'react-router-dom'
import { RequireAuth } from './components/auth/RequireAuth'
import { AppShell } from './components/layout/AppShell'
import { OwnerShell } from './components/layout/OwnerShell'
import { can, homePath } from './lib/auth'
import { useUser } from './lib/user-context'
import { AccountPage } from './routes/account/AccountPage'
import { ActivityPage } from './routes/activity/ActivityPage'
import { FacilitiesPage } from './routes/admin/FacilitiesPage'
import { HierarchyPage } from './routes/admin/HierarchyPage'
import { ProductsPage } from './routes/admin/ProductsPage'
import { UsersPage } from './routes/admin/UsersPage'
import { AlertsPage } from './routes/alerts/AlertsPage'
import { BillingPage } from './routes/billing/BillingPage'
import { DeliveryNotesPage } from './routes/delivery-notes/DeliveryNotesPage'
import { FederalPage } from './routes/federal/FederalPage'
import { LgaPage } from './routes/lga/LgaPage'
import { LoginPage } from './routes/login/LoginPage'
import { EmailVerifiedPage } from './routes/login/EmailVerifiedPage'
import { ForgotPasswordPage, ResetPasswordPage } from './routes/login/PasswordResetPages'
import { SignupPage } from './routes/login/SignupPage'
import { OrganizationPage } from './routes/owner/OrganizationPage'
import { OrganizationsPage } from './routes/owner/OrganizationsPage'
import { PlansPage } from './routes/owner/PlansPage'
import { PlatformPage } from './routes/owner/PlatformPage'
import { SupportPage } from './routes/owner/SupportPage'
import { PosPage } from './routes/pos/PosPage'
import { ReportsPage } from './routes/reports/ReportsPage'
import { FacilityPage } from './routes/sdp/FacilityPage'
import { StatePage } from './routes/state/StatePage'
import { StockLevelsPage } from './routes/sdp/StockLevelsPage'
import { UnitPage } from './routes/unit/UnitPage'

// One dashboard shell, role-driven routing (web/CLAUDE.md rule 1). Access is
// enforced by the API; these routes only decide what to show.

type Level = 'sdp' | 'lga' | 'state' | 'federal'

/** Own-node landing page for each role; anyone else is sent to their own home. */
function Home({ level }: { level?: Level }) {
  const user = useUser()
  if (!level || homePath(user) !== `/${level}`) return <Navigate to={homePath(user)} replace />

  switch (level) {
    case 'sdp':
      return <FacilityPage facilityId={user.facility_id!} user={user} />
    case 'lga':
      return <LgaPage lgaId={user.lga_id!} user={user} />
    case 'state':
      return <StatePage stateId={user.state_id!} user={user} />
    case 'federal':
      return <FederalPage user={user} />
  }
}

/** Drill-down pages by id (e.g. an LGA officer opening one of their facilities). */
function ById({ page }: { page: 'facility' | 'lga' | 'state' }) {
  const user = useUser()
  const id = Number(useParams().id)

  switch (page) {
    case 'facility':
      return <FacilityPage key={id} facilityId={id} user={user} />
    case 'lga':
      return <LgaPage key={id} lgaId={id} user={user} />
    case 'state':
      return <StatePage key={id} stateId={id} user={user} />
  }
}

/** A unit of the organization's own hierarchy. */
function Unit() {
  const id = Number(useParams().id)
  return <UnitPage key={id} unitId={id} user={useUser()} />
}

/** Delivery notes: own facility for facility staff, or a facility's from a drill-down. */
function Deliveries() {
  const user = useUser()
  const id = useParams().id
  const facilityId = id ? Number(id) : user.facility_id
  if (facilityId == null) return <Navigate to={homePath(user)} replace />
  return <DeliveryNotesPage key={facilityId} facilityId={facilityId} user={user} />
}

/** Administration screens, each for whoever's role has the matching operation. */
function Admin({ page }: { page: 'users' | 'facilities' | 'hierarchy' }) {
  const user = useUser()
  const needs = { users: 'manage_users', facilities: 'manage_facilities', hierarchy: 'manage_hierarchy' } as const
  if (!can(user, needs[page])) return <Navigate to={homePath(user)} replace />

  switch (page) {
    case 'users':
      return <UsersPage me={user} />
    case 'facilities':
      return <FacilitiesPage />
    case 'hierarchy':
      return <HierarchyPage />
  }
}

/** The shared catalog: every level may add products. */
function Products() {
  return <ProductsPage me={useUser()} />
}

/** A facility's own min / EOP / max: your own facility or store, or one you drilled into. */
function Levels() {
  const user = useUser()
  const id = useParams().id
  const facilityId = id ? Number(id) : (user.facility_id ?? user.store?.id ?? null)
  if (facilityId == null) return <Navigate to="/products" replace />
  return <StockLevelsPage key={facilityId} facilityId={facilityId} user={user} />
}

/** Point of sale: your own facility for facility staff, or a facility you drilled into. */
function Pos() {
  const user = useUser()
  const id = useParams().id
  const facilityId = id ? Number(id) : user.facility_id
  if (facilityId == null) return <Navigate to={homePath(user)} replace />
  return <PosPage key={facilityId} facilityId={facilityId} user={user} />
}

/** Paying for the organization's plan (admins only; Paystack, web only). */
function Billing() {
  const user = useUser()
  if (!can(user, 'manage_billing') || !user.organization) return <Navigate to={homePath(user)} replace />
  return <BillingPage user={user} />
}

function Reports() {
  return <ReportsPage user={useUser()} />
}

function Account() {
  return <AccountPage user={useUser()} />
}

/** The owner's console: organizations, support chats, plan tiers and the platform's branding, for the platform owner only. */
function Owner({ page }: { page: 'organizations' | 'organization' | 'plans' | 'platform' | 'support' }) {
  const user = useUser()
  const id = Number(useParams().id)
  if (user.role !== 'owner') return <Navigate to={homePath(user)} replace />

  switch (page) {
    case 'organizations':
      return <OrganizationsPage />
    case 'organization':
      return <OrganizationPage key={id} id={id} />
    case 'plans':
      return <PlansPage />
    case 'platform':
      return <PlatformPage />
    case 'support':
      return <SupportPage />
  }
}

function Shell() {
  const user = useUser()
  return user.role === 'owner' ? <OwnerShell user={user} /> : <AppShell user={user} />
}

export default function App() {
  return (
    <Routes>
      <Route path="/login" element={<LoginPage />} />
      <Route path="/signup" element={<SignupPage />} />
      <Route path="/email-verified" element={<EmailVerifiedPage />} />
      <Route path="/forgot-password" element={<ForgotPasswordPage />} />
      <Route path="/reset-password" element={<ResetPasswordPage />} />
      <Route
        element={
          <RequireAuth>
            <Shell />
          </RequireAuth>
        }
      >
        <Route index element={<Home />} />
        <Route path="/sdp" element={<Home level="sdp" />} />
        <Route path="/lga" element={<Home level="lga" />} />
        <Route path="/state" element={<Home level="state" />} />
        <Route path="/federal" element={<Home level="federal" />} />
        <Route path="/alerts" element={<AlertsPage />} />
        <Route path="/account" element={<Account />} />
        <Route path="/reports" element={<Reports />} />
        <Route path="/activity" element={<ActivityPage />} />
        <Route path="/admin/users" element={<Admin page="users" />} />
        <Route path="/products" element={<Products />} />
        <Route path="/admin/products" element={<Navigate to="/products" replace />} />
        <Route path="/levels" element={<Levels />} />
        <Route path="/facilities/:id/levels" element={<Levels />} />
        <Route path="/admin/facilities" element={<Admin page="facilities" />} />
        <Route path="/admin/hierarchy" element={<Admin page="hierarchy" />} />
        <Route path="/billing" element={<Billing />} />
        <Route path="/delivery-notes" element={<Deliveries />} />
        <Route path="/facilities/:id/delivery-notes" element={<Deliveries />} />
        <Route path="/pos" element={<Pos />} />
        <Route path="/facilities/:id/pos" element={<Pos />} />
        <Route path="/facilities/:id" element={<ById page="facility" />} />
        <Route path="/lgas/:id" element={<ById page="lga" />} />
        <Route path="/states/:id" element={<ById page="state" />} />
        <Route path="/units/:id" element={<Unit />} />
        <Route path="/owner" element={<Owner page="organizations" />} />
        <Route path="/owner/organizations/:id" element={<Owner page="organization" />} />
        <Route path="/owner/plans" element={<Owner page="plans" />} />
        <Route path="/owner/platform" element={<Owner page="platform" />} />
        <Route path="/owner/support" element={<Owner page="support" />} />
        <Route path="*" element={<div className="page-state">Page not found.</div>} />
      </Route>
    </Routes>
  )
}
