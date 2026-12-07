# Roles & Permissions

Every organization starts on the **default hierarchy** below — Federal → State → LGA, with facilities (SDPs) in
the LGAs and a store for every LGA, state and the nation — and the five default roles in the table. Its admin
may reshape both (Hierarchy and roles, below); until they do, everything here holds exactly.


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

## Hierarchy and roles an organization defines

An organization's admin (anyone with `manage_hierarchy`) may change its **levels** (rename them, add one —
e.g. Headquarters → Region → State → Branch — or remove an empty one), its **units** (the places at each
level, each optionally tied to a real state or LGA; units move with everything below them), and its
**roles**. Outlets (facilities) and stores belong to a unit at **any** level; each unit at a level with
stores gets one. What the organization calls its outlets (`outlet_label`, "SDP" by default) is its own too.

A **role** has a scope and a set of operations:

- **scope**: `organization` (everywhere — the admin), `unit` (one unit, at the role's level, and everything
  below it; they keep that unit's store) or `facility` (one outlet, which they keep).
- **operations** — the admin ticks which ones each role has:

| Operation | What it allows | Default roles with it |
|---|---|---|
| `record_stock` | Stock Card entries at the facility / store they keep | all |
| `capture_deliveries` | Capture delivery notes (scan / form) | all |
| `confirm_deliveries` | Confirm or reject deliveries sent to them | all |
| `dispatch` | Issue stock from their store down the hierarchy | officers, admin |
| `request_reorders` | Ask a store above for stock (and cancel) | all |
| `fulfil_reorders` | Fulfil or decline requests made of their store | officers, admin |
| `sell`, `void_sales`, `set_prices` | Point of sale at their outlet | facility staff, admin |
| `set_levels` | Own min / EOP / max and starting AMCs | all |
| `add_products` | Add products (and change the ones they added) | all |
| `manage_catalog` | Change any product | admin |
| `manage_facilities` | Add, change and close outlets | admin |
| `manage_hierarchy` | Levels, units, roles | admin |
| `manage_users` | Accounts with the roles their role may manage, in their area | officers, admin |
| `manage_alerts` | Acknowledge / resolve alerts in their area | all |
| `view_reports`, `view_audit_log` | Reports and the activity log for their area | all |
| `import_data` | CSV imports | all |
| `manage_billing` | Plan and payments | admin |

- **manageable roles**: the roles its holders may give and manage, in their own area (the admin every role).

Where things flow on any hierarchy: a store **dispatches** to the stores of the units directly below its own and
to the outlets on its own unit — and to every outlet below it when its level's `store_supplies_subtree` is on
(default: on for State and LGA, off for Federal, which is exactly the table above). An outlet **asks** its own
unit's store first, then each store above; a store asks the stores above it. Alerts go to whoever keeps the
facility's Stock Card; daily digests to every unit-scoped and organization-wide account, for their area.

The default roles' scope and level stay fixed (they define the default hierarchy), but their operations and
manageable roles can be changed; the admin role always keeps every operation.
