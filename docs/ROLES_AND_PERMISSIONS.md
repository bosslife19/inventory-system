# Roles & Permissions

| Capability | sdp_staff | lga_officer | state_officer | federal_officer | admin |
|---|---|---|---|---|---|
| Record stock transaction (own facility) | ✅ | ❌ | ❌ | ❌ | ✅ |
| Record stock transaction (own store) | — | ✅ (LGA store) | ✅ (state store) | ✅ (national store) | ✅ (any) |
| Dispatch from own store to the level below | ❌ | ✅ (to SDPs in LGA) | ✅ (to LGA stores + SDPs in state) | ✅ (to state stores) | ✅ |
| View a store's stock/history | ❌ | ✅ (own LGA store) | ✅ (own + LGA stores in state) | ✅ (any) | ✅ |
| View own facility stock/history | ✅ | ✅ (any facility in LGA) | ✅ (any facility in state) | ✅ (any facility) | ✅ |
| View LGA rollup | ❌ | ✅ (own LGA) | ✅ (any LGA in state) | ✅ | ✅ |
| View State rollup | ❌ | ❌ | ✅ (own state) | ✅ | ✅ |
| View Federal rollup | ❌ | ❌ | ❌ | ✅ | ✅ |
| Scan / submit delivery note | ✅ | ✅ (own store) | ✅ (own store) | ✅ (own store) | ✅ |
| Confirm / reject delivery note | ✅ (own facility) | ✅ (own store) | ✅ (own store) | ✅ (own store) | ✅ |
| View delivery notes | ✅ (own facility) | ✅ (any facility in LGA) | ✅ (any facility in state) | ✅ (any facility) | ✅ |
| View / acknowledge / resolve alerts | ✅ (own facility) | ✅ (any facility in LGA) | ✅ (any facility in state) | ✅ (any facility) | ✅ |
| Receive push alerts | ✅ (own facility, per alert) | ✅ (own store per alert + daily LGA digest) | ✅ (own store per alert + daily state digest) | ✅ (national store per alert + daily national digest) | ✅ (daily national digest) |
| Add products to the catalog | ✅ | ✅ | ✅ | ✅ | ✅ |
| Edit / retire a product | ✅ (ones they added) | ✅ (ones they added) | ✅ (ones they added) | ✅ (ones they added) | ✅ (any) |
| Sell at the point of sale, void a sale, set own selling prices | ✅ (own facility) | ❌ (stores don't sell) | ❌ | ❌ | ✅ (any SDP) |
| View a facility's sales and takings | ✅ (own facility) | ✅ (SDPs in LGA) | ✅ (SDPs in state) | ✅ (any) | ✅ |
| Request a reorder from a store above | ✅ (own facility → LGA / state / national store) | ✅ (LGA store → state / national store) | ✅ (state store → national store) | ❌ (nothing above) | ✅ |
| Fulfil / decline reorder requests | ❌ | ✅ (asked of their LGA store) | ✅ (asked of their state store) | ✅ (asked of the national store) | ✅ |
| Set own min / EOP / max per product | ✅ (own facility) | ✅ (LGA store) | ✅ (state store) | ✅ (national store) | ✅ (any facility) |
| Manage facilities (SDPs; states/LGAs come from the seed, stores are automatic) | ❌ | ❌ | ❌ | ❌ | ✅ |
| Manage users | ❌ | ✅ (staff of SDPs in own LGA) | ✅ (LGA officers in own state) | ✅ (state officers) | ✅ (everyone) |
| Change own password | ✅ | ✅ | ✅ | ✅ | ✅ |
| Audit log (who did what) | ✅ (own facility) | ✅ (own LGA) | ✅ (own state) | ✅ (everything) | ✅ |
| Reports & CSV export | ✅ (own facility) | ✅ (own LGA, its store, its SDPs) | ✅ (own state and below) | ✅ (national and below) | ✅ |

Bulk CSV imports (products, facilities, accounts, own min / EOP / max and starting AMCs, Stock Card
entries) follow the matching row above exactly: each imported row is authorized and validated as the
single-item form would be, so an import never grants more than the form does.

Each LGA, state and the nation has one **store** (a facility with
`store_level` set) — the officers of that node keep its Stock Card, just as
SDP staff keep theirs. Everything else officers see stays read-only.

Accounts, products and facilities are deactivated, never deleted, so the
Stock Card history that references them stays intact. New accounts and
reset passwords are temporary and must be changed at the next sign-in.

Everything is additionally scoped by hierarchy: an `lga_officer` for LGA
X can never see facility data outside LGA X, even read-only, regardless
of the endpoint.

Enforce this with Laravel Policies per model (`FacilityPolicy`,
`StockTransactionPolicy`, ...) plus the `ScopeToHierarchy` middleware
described in `API_CONTRACT.md` — don't rely on frontend route guards
alone, they're a UX nicety, not the security boundary.

## Organizations, the platform owner and plans

Every account above belongs to one **organization** (a partner), and the
whole table applies *within* it: "everything" for a federal officer or an
admin means everything in their own organization. Organizations never see
each other's facilities, stores, catalog, accounts, alerts or audit log —
enforced server-side (`HierarchyScope` filters by organization, and the
`BelongsToOrganization` model scope plus the `Tenant` set per request turn
any other organization's id into a 404).

The **platform owner** (role `owner`, made with `php artisan owner:create
{email} {name}`) belongs to no organization and sees none of their data.
From the owner console they:

- set up an organization (details, logo, plan) and its first admin, on a
  temporary password they hand over; the admins then create everyone else;
- set the plan tiers (monthly and annual prices, facility and account limits);
- record a payment made outside Paystack by setting the plan, tier and its
  last day (`paid_until`), or extend a trial (`trial_ends_at`);
- suspend an organization (its members are signed out and can't sign in);
- reset an admin's password, or deactivate / reactivate an admin;
- set the platform's own name, tagline and logo, shown on the sign-in
  screens and beside each organization's logo.

Organization admins can't create owner accounts.

**Account emails.** Whoever creates an account (an admin, an officer, the
owner, a CSV import), the new account is emailed its temporary password
and how to sign in; the person creating it also sees the password once.
People who sign up themselves must confirm their email address (a link
emailed to them) before they can do anything else.

**Plans.** There is no free plan. A new organization (self sign-up or set
up by the owner) gets a **30-day trial** with everything and no limits.
After that it pays for a **tier** the owner sets (seeded: Starter,
Standard, Enterprise), **monthly or annually** — each tier has its own
monthly and annual price — with a cap on **open facilities (SDPs)** and on
**active accounts, every role together** (null = no limit). Stores don't
count. Past a cap, adding answers 402 `plan_limit_reached`; deactivating an
account or closing a facility frees its place, and an organization already
past a cap (say, after its trial) keeps what it has but can't add more. A
paid plan set by the owner without a tier has no limits; the owner console
isn't limited. Organization **admins** (only) pay on the web Billing page
through Paystack; there's no automatic renewal. Paying during the trial
starts the paid days the day after the trial ends.

A trial or paid plan past its last day **expires**: the organization is
**read-only** — everyone can still sign in and see every Stock Card,
dashboard, report and alert, but every change answers 402
`subscription_expired`, except paying (billing), support chat, marking
notifications read and registering a phone. Pushes stop too. Nothing is
deleted, and everything works again as soon as an admin pays. Members see
the trial's days left throughout it, and a renewal notice from 14 days
before a paid plan ends.

What a trial or paid plan includes (`organization.features`; all of them,
empty once expired):

| Feature | What it covers |
|---|---|
| `supply_chain` | Stores dispatching down the chain; asking for and fulfilling reorder requests |
| `delivery_scanning` | Capturing delivery notes (the mobile scan) |
| `push_notifications` | Pushes to phones (alerts, daily digests, reorder requests) |
| `bulk_imports` | CSV imports |

Anyone can sign up (`POST /auth/register`, web `/signup` or the app's sign-up screen): that creates a
new organization on a 30-day trial with them as its admin. Its admin
subscribes on the Billing page (or the owner records a payment made another
way in the owner console, or extends the trial).
