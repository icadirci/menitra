# Architecture Overview

> Status: **Approved — v0.4** (2026-11-15: business panel Phase B, manager content rule, `FeatureGate` in B1). v0.3: Filament panels, roles. v0.2: 2026-11-14. Changes to architectural decisions must update this folder in the same change.

## Contents

- [Product scope](#product-scope)
- [Technology stack](#technology-stack)
- [System context](#system-context)
- [Application layering](#application-layering)
- [Request flows](#request-flows)
- [Authentication](#authentication)
- [Admin and business panels](#admin-and-business-panels)
- [Public marketing website](#public-marketing-website)
- [Directory structure](#directory-structure)
- [Testing strategy](#testing-strategy)
- [Implementation roadmap](#implementation-roadmap)
- [Design reference](#design-reference)
- [Open decisions](#open-decisions)

Related documents: [tenancy](tenancy.md) · [database](database.md) · [menu system](menu-system.md) · [themes](themes.md) · [caching](caching.md) · [subscriptions](subscriptions.md)

## Product scope

A multi-tenant SaaS platform for cafes, restaurants, bakeries and other hospitality businesses to publish digital menus reached through QR codes. The primary market is Turkey: the default currency is TRY and the initial languages are Turkish (`tr`) and English (`en`).

| In scope (current) | Out of scope (later, architecture must allow it) |
|---|---|
| Public marketing website, pricing page, contact page; `/admin` resources for its content: plans and prices, FAQ, testimonials, site settings (contact details) | Subscription management in `/admin` (manual activation, renewal) — part of the payment work |
| Registration, forgot password, email verification, minimal `/account` page | Payment gateway integration (iyzico, last step) |
| Filament panel infrastructure: `/admin`, `/app/{tenant-slug}`, login, initial dashboards, roles | Owner transfer, manager-initiated invitations |
| Business management modules in `/app` ([Phase B](#business-panel-phase-b)) | Proxy / HTTPS termination (`trustProxies`, SSL, HSTS) — separate infrastructure work |
| **Launch (2026-11-16, [launch plan](../launch-plan.md)):** team management in `/app` (invitations, roles, branch assignment, `max_members`); platform management in `/admin` (tenants, users, audit log, limited impersonation); MFA (mandatory in `/admin`); production infrastructure, mail, backups, monitoring | |
| Public QR menu pages, stable QR redirects; **table QR codes and waiter calls** (requested 2026-11-18, Profesyonel and Çoklu Şube; in progress — tables done, see [menu-system.md § Tables](menu-system.md#tables)) | Online ordering, payment from the menu, reservations |
| Five menu themes | Custom domains, QR scan analytics |

## Technology stack

| Layer | Choice |
|---|---|
| Language / framework | PHP 8.4+, Laravel 12 |
| Database | PostgreSQL |
| Cache / queue / session | Redis (separate logical DBs: cache `1`, queue `2`, session `3`) |
| Authentication | Filament login for both panels; Laravel Fortify (headless) with custom Blade views for registration, password reset, email verification. One `web` guard and session |
| Admin / business UI | Filament 5 panels (`admin`, `app`) using Filament's native design system |
| Frontend | Blade (SSR), Tailwind CSS 4, Alpine.js, Vite |
| Tests | PHPUnit on a PostgreSQL test database |
| Monitoring | Sentry (`sentry/sentry-laravel`, approved 2026-11-16): errors only, no personal data (`config/sentry.php`); `ops:health-check` every 15 minutes (failed jobs, disk, backups) mails the platform team; external uptime check on `/up` (README § Monitoring) |
| Local environment | Docker Compose (`php-fpm` PHP 8.5, nginx, PostgreSQL 15, Redis) — see CLAUDE.md §9 |

Not used: React, Vue, Next, Nuxt, Inertia, Bootstrap, jQuery, Laravel starter kits, tenancy packages, translation packages, roles/permissions packages, Filament plugins. **Livewire** is present only as a Filament dependency and is used only inside the panels; the marketing site, auth pages and QR menus never use it. Any new dependency requires approval.

## System context

```
                    ┌──────────────────────────────────────────────────────┐
 menitra.com ──────▶│ Central context                                       │
                    │  • Marketing + pricing (tr at /, en at /en)            │
                    │  • Fortify auth, /account (tenant from user membership)│
                    │  • /admin  platform panel (platform_role)              │
                    │  • /app/{tenant-slug}  business panel (membership)     │
                    │  • /q/{code}  stable QR redirect                       │
                    │  • /m/{slug}/…  path-based public menus                │
                    ├──────────────────────────────────────────────────────┤
 {slug}.menitra.com▶│ Tenant public menu context                            │
                    │  ResolveTenantFromRequest → TenantContext              │
                    │  → PublicMenuService (Redis) → theme view              │
 custom domain ────▶│  (later phase — resolver slot reserved)                │
                    └──────────────────────────────────────────────────────┘
                          │                 │                   │
                      PostgreSQL          Redis          Storage (local / S3)
                   (shared schema,   (cache, queue,     (tenants/{public_id}/…)
                    tenant_id)         session)
```

The application is a **modular monolith**: one Laravel application, organised by feature, rendered on the server.

## Application layering

| Layer | Responsibility |
|---|---|
| Routes / middleware | Tenant resolution, locale resolution, auth, rate limiting |
| Controllers | HTTP only: call a service, return a response. Kept thin |
| Form Requests | Validation and input authorization |
| Services | Business logic (`TenantRegistrationService`, `PublicMenuService`, `SubscriptionService`, `FeatureGate`, `QrCodeResolver`, …) |
| Models | Entities, relationships, scopes, casts. No complex business logic |
| DTOs (`App\Support\Menu\Data`) | Read-only data contracts for rendering (`MenuSnapshot`) |
| Policies / Gates | Authorization, shared by panels and controllers |
| Filament panels | Presentation for `/admin` and `/app`; call services and policies |
| Observers / events / listeners | Cache invalidation, decoupled side effects |
| Jobs | Async work, always tenant-aware |
| Enums | Fixed value sets |

There are no repositories, no CQRS and no DDD layering. Do not create a service for trivial operations.

## Request flows

**Public menu**
```
GET {slug}.menitra.com/{location}/{menu}?lang=en
  → ResolveTenantFromRequest → ResolveMenuLocale → MenuController (thin)
  → PublicMenuService: access check → cached MenuSnapshot + LiveMenuState
  → ThemeRenderer → themes/{key}/menu.blade.php
```

**QR scan**
```
GET menitra.com/q/{code} → QrCodeResolver (cached) → 302 to MenuUrlGenerator URL
                         → QrCodeScanned event (analytics hook; RecordQrCodeScan sets last_scanned_at)
```

**Registration**
```
POST /register → Fortify CreateNewUser → TenantRegistrationService (one transaction)
              → TenantRegistered (after commit) → SendWelcomeMail → queued WelcomeMail (tr/en)
```

Details: [tenancy.md](tenancy.md), [menu-system.md](menu-system.md).

## Authentication

- **Login is Filament's:** `/admin/login` and `/app/login`, both on the `web` guard and the same session. Fortify's own routes are ignored (`Fortify::ignoreRoutes()`); `routes/auth.php` declares only registration, password reset and email verification (Fortify controllers, standard route names, central domain). `GET /login` (named `login`) redirects to `/app/login`, so Laravel's auth redirects and the password-reset response land there. There is no `POST /login` or Fortify logout.
- Fortify features enabled: `registration`, `resetPasswords`, `emailVerification` (a verified email is required for `/app` and `/account`, not for `/admin`). Their views are Blade templates in `resources/views/auth/` (tr/en). After registration, users go to `/app/{tenant-slug}`.
- Panel registration (`->registration()`) and Filament password reset are disabled; registration and reset go through Fortify.
- `App\Actions\Fortify\CreateNewUser` validates only the listed fields and delegates to `TenantRegistrationService::register()`. That method runs **one database transaction** that creates (implemented):
  1. User (never a platform role)
  2. Tenant (with a `tenant_translations` row for its name; slug validated, unique, checked against the reserved list; derived from the business name when left empty)
  3. Owner membership (`tenant_user`, role `owner`)
  4. Default location (`is_default = true`, slug `config('tenancy.default_location_slug')`)
  5. Default menu (type `all_day`, unpublished), attached to the location via `location_menu`
  6. Trial subscription for the selected plan (`?plan=`, only when active and public) or else the default plan, plus a `trial_started` `subscription_events` entry. Every new tenant therefore starts with a live `trialing` subscription, so the plan limits apply from the first request (see [subscriptions.md § Plan features and limits](subscriptions.md#plan-features-and-limits))
  7. A `tenant_locales` row for the registration locale (= `tenants.default_locale`)
  8. The default QR code of the default location and the `theme_settings` row of `classic` with its defaults (B9)

  Plan selection: `/register?plan={code}` (see [subscriptions.md § Plan selection at registration](subscriptions.md#plan-selection-at-registration)).
- After commit, `TenantRegistered` is fired (`ShouldDispatchAfterCommit`; never after a rollback, also not when an outer transaction rolls back). *Implemented 2026-11-15 (autorun):* the listener `SendWelcomeMail` builds a plain `WelcomeMessage` (name, business name, `/app/{slug}` URL, trial end date) and queues `WelcomeMail` (HTML + plain text, `lang/{tr,en}/registration.php` `welcome_mail`) in the registration locale. It is a platform mail: the event fires after the registration has restored the empty tenant context, and the queued mail carries no model and no tenant id. It links to the panel, not to the public menu (the default menu starts unpublished). The verification email is still sent separately (`WelcomeMailTest`).
- Registration fields: name, email, password, business name, slug (auto-suggested, editable).
- Rate limits: Filament login (5/min), registration (`registration`: 5/min per IP), password reset (`password-reset`: 5/min per email+IP, 20/min per IP), verification links and resends (6/min). The session is regenerated on login.
- `User` implements `MustVerifyEmail`, so registration sends a verification email. **The business panel requires a verified email** (`EnsureEmailIsVerified` in the `app` panel's auth middleware, Livewire-persistent); unverified users are redirected to `/email/verify`. The admin panel doesn't require it. A central `POST /logout` (Fortify controller) lets an unverified user leave the verification page. Verification and password reset mails are queued (`App\Notifications\Auth\VerifyEmailNotification`, `ResetPasswordNotification`, overridden in `User::sendEmailVerificationNotification()` / `sendPasswordResetNotification()`), Menitra-branded (`mail/auth-action` HTML + text, `lang/{tr,en}/auth.php` `mail`) and keep the locale of the request that triggered them. Every mailable and notification in the app is queued (`AccountMailTest`).
- The session cookie is bound to the central domain only (see [tenancy.md](tenancy.md#security-controls)).
- `/account` is minimal and read-only: plan, trial/grace status, public menu link and QR link. **It is not a dashboard.** Implemented 2026-11-15:
  - Route `account` (`AccountController`) in `routes/auth.php`: central domain only, `auth` + `verified` (unverified users go to `/email/verify`), Blade on `layouts/account` with `app.css` + `app.js` only (no Livewire/Filament), `Cache-Control: no-store, private`, `noindex` (meta and `X-Robots-Tag`). Copy in `lang/{tr,en}/account.php`.
  - **Tenant:** `ResolveAccountTenant` picks the user's first active membership (active tenants first, then the oldest membership) and sets `TenantContext` only after `membershipFor()` grants access. Nothing from the request (no parameter, no `?tenant=`) is used; a tenant selector is a later phase. Only memberships of suspended tenants → 403 page with `tenancy.suspended` and the contact link, no context, no data. No membership: platform users → `/admin`, everyone else → 403 "no business linked" page.
  - **Content** (`AccountOverview` → `AccountSummary` DTO; subscription and online state from `BusinessDashboard`, so the online rule is `MenuAvailability`, the same as the public menu): business name, `/app/{slug}` link, menu online or not. Owners (`TenantPolicy::manageSettings`) also see plan, status (`trialing` / `active` / `past_due` / `grace` / `expired` / none), the next key date (trial / period / grace end, days left), `accessUntil()`, `ended_at`, past-due and cancel-at-period-end notes, a prominent grace warning, and — whenever the menu is offline (expired, no subscription, access already ended) — "menu closed, your data is kept" with the reactivation path: the contact page and the site settings' support details (no payment button). Owners get the tenant's public URL and the **default branch**; managers and branch staff get only the online state (no subscription details; "contact your owner" when offline) and **their assigned branches** (`accessibleLocations()`).
  - **Links:** public URLs only from `MenuUrlGenerator`; per branch the default QR code (`Location::defaultQrCode()`) with its stable `/q/{code}` URL, an SVG preview and downloads at `GET /account/qr/{code}.{svg|png}` (`account.qr`, `AccountQrCodeController`): looked up through the tenant scope (another tenant's code → 404), `QrCodePolicy::view`, attachment, `no-store`.
  - The marketing nav shows "My account" instead of "Log in" to signed-in users. No link from the panel (it would show the first membership, not the panel's tenant) or from the verification page (unverified users can't open `/account`). Marketing pages stay out of shared caches while the nav depends on the session (`PreventSharedCaching`, Phase 8).

## Admin and business panels

Two independent Filament 5 panels, registered only on the central domain (`config('tenancy.central_domain')`):

| | Platform administration | Business management |
|---|---|---|
| Panel ID / provider | `admin` / `App\Providers\Filament\AdminPanelProvider` | `app` / `App\Providers\Filament\AppPanelProvider` |
| URL | `/admin` | `/app/{tenant-slug}` (Filament tenancy, tenant switcher) |
| Login | `/admin/login` | `/app/login` |
| Who | Users with `platform_role` (`super_admin`, `platform_staff`) | Users with an active membership in an active tenant (`owner`, `manager`, `branch_staff`) |
| Code | `app/Filament/Admin/{Pages,Resources,Widgets}` | `app/Filament/App/{Pages,Resources,Widgets}` |
| Look | Filament defaults; Menitra logo, Forest primary, Stone gray | Filament defaults; Menitra logo, Forest primary, Stone gray |
| Resources | Plans (`PlanPolicy`: super admins only; saved by `PlanService`; never deleted), FAQ and testimonials (`FaqPolicy`, `TestimonialPolicy`: any platform role); page **Site settings** (`/admin/site-settings`, `ManageSiteSettings`, `SiteSettingPolicy`: super admins only); page **Restaurant app** (`/admin/restaurant-app`, `ManageRestaurantApp`, `RestaurantAppSettingPolicy`: super admins only; add-on prices and visibility on the marketing site). Tenants, users, audit log and impersonation ([Platform management](#platform-management-launch)) | Phase B modules; team management ([Team management](#team-management-launch)) |
| Two-factor | Mandatory (Filament MFA: TOTP + recovery codes): without it a platform user only reaches `/admin/multi-factor-authentication/set-up` | Optional |
| Profile | `/admin/profile` and `/app/profile` (`App\Filament\Shared\Auth\EditProfile`): two-factor management only (set up, new recovery codes, disable); name, email and password are not editable there | |

Both panels use the same MFA providers (`App\Filament\Shared\Auth\MultiFactor`). They must stay identical: the panels share the session and Filament's login challenges only for the providers of the panel being logged into, so a weaker `/app` login would open `/admin` without the second factor. A user who lost both the authenticator and the recovery codes is reset with `php artisan platform:reset-two-factor {email}` (after verifying their identity out of band).

Authorization layers:

1. **Panel:** `User::canAccessPanel()` — `admin` needs `platform_role`; `app` needs an active membership. Access to both panels requires both grants.
2. **Tenant (app):** `User::canAccessTenant()` + `ResolveTenantFromMembership`, see [tenancy.md](tenancy.md#business-panel-tenancy-apptenant-slug).
3. **Branch (app):** `TenantMembership::canAccessLocation()` / `accessibleLocations()`; owners reach every location of the tenant, managers and branch staff only their `location_user` assignments.
4. **Action:** policies (e.g. `LocationPolicy`, `TenantPolicy`; in `/admin` `PlanPolicy`, `FaqPolicy`, `TestimonialPolicy`, which check only the platform role) combine role and branch access. Every page and resource also checks `canAccess()` / policies; hiding navigation is never authorization.
5. **Plan:** `FeatureGate`, evaluated inside the backend service that creates the resource (never only in the UI). See [subscriptions.md](subscriptions.md#plan-features-and-limits).

Business action matrix (each row is implemented with its module in Phase B):

| Action | owner | manager | branch_staff |
|---|---|---|---|
| Dashboard | all branches; onboarding checklist, subscription, plan usage, menu status, branches | assigned branches: menu status (menus on those branches), branches | assigned branches: branches (links, sold-out count, QR downloads) |
| View locations | all | assigned | assigned |
| Update location (details, hours, special hours) | all | assigned | — |
| Create / delete / restore locations | yes | — | — |
| Attach / detach menus to locations, menu order and serving hours per location | yes | — | — |
| Menu content (menus, categories, items, variants, allergens, labels) | yes | only menus attached to ≥ 1 location where **every** attached location is assigned to the manager | — (read-only views) |
| Create menus | yes | — | — |
| Extra groups | yes | — | — |
| Sold-out state per location | all | assigned | assigned |
| QR codes: view and download (SVG/PNG) | all | assigned locations | assigned locations |
| QR codes: create, edit (label, target menu, branch), activate / deactivate | yes | assigned locations (old and new branch) | — |
| QR codes: delete (breaks printed codes; deactivation is the reversible alternative) | yes | — | — |
| Tenant settings: profile, languages, theme, subscription | yes | — | — |
| Team: invitations, roles, branch assignment, deactivate / remove members (launch, [Team management](#team-management-launch)) | yes | — | — |
| Permanent deletion | — | — | — |

The manager content rule exists because menus are shared: editing a menu also changes it at every location it is attached to, so a manager may only edit menus that are fully inside their branches. Because only owners can attach menus to locations, a manager can't widen that scope.

Livewire's update, upload and preview endpoints are restricted to the central domain and to panel users; see [tenancy.md](tenancy.md#livewire-endpoints). Members of a suspended business get an explicit 403 in `/app` and keep their data.

Platform roles: `super_admin` holds every platform permission; `platform_staff` gets limited platform permissions defined per resource. Platform roles grant nothing in `/app`; there is no global `Gate::before`. Platform roles are assigned with `php artisan platform:assign-role {email} {role}`; once the user management resource exists, super admins can also assign them there.

### Team management (launch)

Launch plan Faz 7 ([docs/launch-plan.md](../launch-plan.md)). Owner-only, enforced by policy in `canAccess()` and every action. **Done 2026-11-16.**

- **Tables:** `tenant_invitations` (`tenant_id`, `email`, `role`, `token_hash` — the raw token is never stored —, `invited_by_membership_id` composite FK, `expires_at`, `accepted_at`, `revoked_at`, `UNIQUE (tenant_id, id)`, one open invitation per tenant and email) and `tenant_invitation_location` (composite FKs to the invitation and the location).
- **Services:** `TeamInvitationService` (invite, resend, revoke, accept; `FeatureGate::ensureCanCreate()` for `max_members` when inviting) and `TeamService` (change role, assign branches, deactivate, remove). Transactions; `role` and membership state are never mass-assignable.
- **Panel:** `TeamMemberResource` (`/app/{tenant}/team`, `TenantMembershipPolicy`) lists the tenant's members (query constrained to `TenantContext`, memberships aren't scoped) with modal actions: role and branches, deactivate / activate, remove. `TeamInvitationResource` (`/app/{tenant}/team-invitations`, `TenantInvitationPolicy`) lists open invitations (pending and expired) with resend and revoke. Both pages carry the invite action and the `max_members` usage. The owner's own row has no actions.
- **Acceptance:** `GET/POST /invitations/{token}` on the central domain (Blade, `throttle:invitations`, `no-store`, `noindex`, no referrer), in the invitation's locale (`tenant_invitations.locale`, the inviter's panel locale). `InvitationTokenResolver` (documented scope bypass) looks up the SHA-256 hash; any unusable token (unknown, used, revoked, expired, suspended tenant) gets one generic 404 page. Modes, decided from server state only: signed in with the invited email → one click; signed in with another email → explicit error, no membership; signed out with an existing account → confirms with its current password, no session is started, then signs in at `/app/login` (MFA applies there; decided 2026-11-16 because the Filament login refuses accounts without an active membership, e.g. a removed member who is invited again); new account → name + password (Fortify rules), email counts as verified, signed in like after registration. Role, tenant and branches come only from the invitation. Public registration (`TenantRegistrationService`) is unchanged.
- **Invitations:** 32-byte random token (URL-safe base64), only its hash stored, valid 7 days (`config('tenancy.team.invitation_days')`), single use (re-checked under a row lock on accept). Inviting an address with a pending invitation is refused (resend instead); an expired open one is revoked and replaced. Resend issues a new token and expiry (previous link dies; 60 s cooldown). The mail (`TeamInvitationMail`) is queued after commit.
- **Rules:** exactly one owner; the owner can't remove or demote themselves; `manager` / `branch_staff` need ≥ 1 branch; deactivation cuts access immediately; removal deletes the membership and its branch assignments (the account stays); usage = active memberships (owner included) + pending invitations, and reactivating a member counts as creating one. Not in the first version: owner transfer, managers inviting staff.

### Platform management (launch)

Launch plan Faz 8 (built 2026-11-16), navigation group "Platform management". Every resource has a policy; no global `Gate::before`.

| Ability | `super_admin` | `platform_staff` |
|---|---|---|
| List / view tenants, users, audit log | ✓ | ✓ |
| Resend verification email (unverified, active users) | ✓ | ✓ |
| Suspend / unsuspend, change slug, soft delete, restore tenants | ✓ | — |
| Create platform users, change `platform_role` (not own), deactivate / reactivate users (not self) | ✓ | — |
| Impersonate (users without a platform role, active, not self) | ✓ | — |
| Hard delete tenants or users, edit subscriptions, edit audit rows | — | — |

- **`admin_audit_events`** (`AdminAuditEvent`, written only by `AdminAudit`): `actor_user_id`, `action` (`AdminAuditAction`), `subject_type` (`tenant` / `user`) + `subject_id`, nullable `tenant_id`, `meta` (jsonb: slugs, roles, reasons; never secrets), `ip`, `created_at`. Append-only (model refuses update/delete, a DB trigger refuses `UPDATE`/`DELETE`); read-only list at `/admin/audit-log`.
- **Tenants** (`TenantResource`, `/admin/tenants`): list (name/slug, owner email, status incl. deleted, plan, live subscription status, created; filters status, subscription status, trashed; plain read-only subqueries), detail (general, live subscription, read-only relation managers for members, branches and `subscription_events` through `TenantInspector`). Actions in `TenantAdminService` (authorize + transaction + audit): suspend (optional reason in the audit only) / unsuspend, slug change (`TenantSlugService`), soft delete / restore. Memberless (showcase) tenants are listed without an owner.
- **Slug change** (decided 2026-11-16): the old slug goes into `tenant_slug_redirects`; public menu URLs with it (path and subdomain forms, same page and query string) answer **301** to the current slug (`Cache-Control: public, max-age=3600`, because a slug can be given back) and no other tenant can take it (registration and `TenantSlugService` check the table). A chain A→B→C redirects A straight to C; changing back to an own former slug removes that row. `/app/{slug}` changes without redirect; QR codes are unaffected. Showcase slugs in `config/marketing.php` must be updated by hand.
- **Users** (`UserResource`, `/admin/users`): list (role, active memberships, verified, MFA, active/deactivated), detail with memberships (deleted tenants included). Actions in `UserAdminService`: create platform user (random password + queued password reset link; MFA at first `/admin` sign-in), change platform role, resend verification (1/min/user), deactivate / reactivate. **Deactivation** (`users.deactivated_at`): `canAccessPanel()` is false, `LogoutDeactivatedUsers` signs an open session out on the next request (or ends an impersonation of that user), and accepting an invitation with the password is refused. Memberships are kept; users are never deleted.
- **Impersonation** (`App\Services\Admin\Impersonation`): started from the user page; state `{impersonator_id, user_id, started_at}` in the server-side session only; `Auth::login()` + session regenerate on start and on leave. `EnforceImpersonation` (web group and both panels, before authentication) drops stale state, restores the admin after 60 minutes, refuses `/admin` and invitation acceptance. Password reset routes are guest-only; MFA is blocked by `EditProfile` (`canAccess()` + `mount()`) and in `User::saveAppAuthentication*()`. `/app` shows a band (render hook `BODY_START`) with `POST /impersonation/leave`, which restores the admin (or signs out if the impersonator is no longer an active super admin). A logout during impersonation is audited as an end (`EndImpersonationOnLogout`). The impersonated user goes through the normal membership checks.
- Cross-tenant reads in these resources use the admin scope bypass area ([tenancy.md § Allowed scope bypasses](tenancy.md#allowed-scope-bypasses)).

### Business panel (Phase B)

Navigation groups of the `app` panel (Filament hides empty groups, so each group appears with its first page):

```
Dashboard
Menu management   Menus (categories as a relation manager) · Items · Extra groups
Locations         Locations (hours, special days, attached menus) · Stock status · QR codes
Business          Business profile · Languages · Theme & appearance · Subscription (read-only)
```

- No global "current branch" selector: branch-bound pages filter by location, with options taken only from `accessibleLocations()`; a submitted `location_id` is re-checked on the server.
- Shared panel building blocks live in `app/Filament/App/Forms/`:
  - `TranslatableFields` — one tab per enabled tenant locale (default locale first and required), state path `translations.{locale}.{field}`; saved by services through `App\Services\Translations\TranslationWriter`, never with `->relationship()`.
  - `MoneyInput` — TL in the form, kuruş (`App\Support\Money`) in the database; no floats.
  - `TenantImageUpload` — `media` disk, tenant-prefixed UUID paths, JPEG/PNG/WebP only (see [tenancy.md § File storage](tenancy.md#file-storage)).
- Pages and resources are presentation: they call services (which enforce `FeatureGate`) and policies.

| Step | Scope |
|---|---|
| B0 | Scope and architecture documents |
| B1 | Panel foundation: navigation groups, `Money`, `TranslatableFields` + `TranslationWriter`, `media` disk + `HasTenantMedia`, `tenant_locales` + `TenantLocaleService`, `plan_limits` + `FeatureGate`, `TenantPolicy`, Languages page |
| B2 | Business profile, subscription page (read-only). **Done 2026-11-15:** `EditBusinessProfile` (name/tagline/description per enabled locale, logo + cover; slug and currency read-only — a slug change is a support task for now) and `ViewSubscription` (plan, status, dates, `Subscription::accessUntil()`, limits with usage from `FeatureGate`), both owner-only |
| B3 | Locations: resource, opening hours, special hours. **Done 2026-11-15:** `LocationResource` (list/create/view/edit; query limited to `accessibleLocations()`, so another branch is a 404), weekly hours as a repeater on the form, special days as a relation manager. Writes go through `LocationService` (plan limit on create and restore, translations, default-branch rules: exactly one default, which can't be deactivated or deleted; switching it is owner-only via `LocationPolicy::setDefault`) and `LocationHoursService` (server-side time, overlap and closed-day rules). Panel glue `App\Filament\App\Support\ServiceCall` maps service validation errors onto form fields and plan limits onto notifications. The location theme override came with B9 |
| B4 | Menus, location attachment (`LocationMenu` pivot model), categories. **Done 2026-11-16:** `MenuResource` (list limited by `Menu::scopeEditableBy()`, the manager content rule), `CategoriesRelationManager`, `LocationsRelationManager` (owner-only, with serving hours); `MenuService` (plan limit on create/restore), `MenuPolicy` |
| B5 | Items, allergens, dietary labels. **Done 2026-11-16:** `MenuItemResource`, `MenuContentService` (`max_items` on create), `MenuItemPolicy` (follows the item's menu; the submitted category is re-authorized) |
| B6 | Variants, extra groups. **Done 2026-11-16:** `VariantsRelationManager` (one default per item), `ExtraGroupResource` + `ExtrasRelationManager` (owner-only, `ExtraGroupService`) |
| B7 | Branch operations: stock status (`location_item_states`), menu serving hours. **Done 2026-11-16:** `ManageStock` page for every role on its accessible branches (`LocationPolicy::manageStock`, `StockService`: for today / until a time / indefinitely); serving hours on the menu ↔ location attachment |
| B8 | QR codes (`chillerlan/php-qrcode`, SVG + PNG). **Done 2026-11-15:** `QrCodeResource` (list/create/edit; query limited to codes of `accessibleLocations()`, so another branch's code is a 404). Target branch from `accessibleLocations()`, optional deep-linked menu only among menus attached to that branch; the submitted branch is re-checked (`QrCodePolicy::manageAt`, also when a code is moved) and `QrCodeService` enforces `max_qr_codes` on create, the branch (current tenant, not deleted) and the menu attachment. The `code` never changes. `QrCodeImage` renders SVG and PNG on demand from the stable `/q/{code}` URL (nothing is stored); download actions for every role on its branches, SVG preview on the edit page. Deactivation takes effect at once (the `qrmenu:qr:{code}` entry is forgotten by `MenuCacheObserver`); delete is owner-only |
| B9 | Theme & appearance (`theme_settings`). **Done 2026-11-15:** `theme_settings` (one jsonb row per tenant and theme: colours, `MenuFontPair`, layout options) and `ManageTheme` (owner-only): theme choice plus the selected theme's settings, validated on the server by `MenuTheme::validator()` incl. WCAG AA contrast (`ColorContrast`); switching back restores a theme's settings. `ThemeService` allows only built themes (all five since Phase 7; an unbuilt theme is shown as "coming soon") and gates newly choosing a premium theme with `FeatureGate` (`premium_themes`); keeping the current theme is never blocked and settings are never deleted. Branch override on the location form, owner-only (`LocationPolicy::setTheme`). Settings travel in `ResolvedTenant` (warm requests stay query-free); writes bump the tenant version and clear resolution entries. Registration writes the default `classic` row |
| B10 | Dashboard widgets and onboarding checklist. **Done 2026-11-15:** widgets in `app/Filament/App/Widgets/` (Filament components only; the existing `Dashboard` page and `AccountWidget` are unchanged). Owner-only (`TenantPolicy::manageSettings`): `OnboardingChecklistWidget` (profile + logo, at least one item, a published menu actively attached to an active branch, opening hours of the default branch, theme chosen — a non-`classic` theme or a `theme_settings` row saved after registration —, a QR code scanned at least once), `SubscriptionStatusWidget` (plan, status, trial / grace / period end, `accessUntil()`, menu online or not — the same rule as the public menu) and `PlanUsageWidget` (`FeatureGate` usage / limit). Owner and manager: `MenuStatusWidget` (published / draft, active branches, item count; managers see menus attached to their branches, the edit link only where the manager content rule allows it). Every role: `BranchOverviewWidget` (rows from `accessibleLocations()`: public link from `MenuUrlGenerator`, items sold out right now with a link to the stock page filtered to that branch, the default QR code — `Location::defaultQrCode()`, the oldest active code — with SVG/PNG downloads). Checklist and online state come from `BusinessDashboard` (scoped, one query for all checklist steps); nothing about the checklist is stored and the widget disappears once every step is done. Nothing is cached: queries are constant per widget (tested against the number of branches and menus), the data is time-dependent and member-specific. `RecordQrCodeScan` (listener of `QrCodeScanned`) keeps `qr_codes.last_scanned_at`, written at most once an hour per code. Suspended tenants keep the explicit 403; without a live subscription the widgets say so (no subscription, menu offline, nothing new can be created) |
| later | Menu duplication, bulk price updates (team management moved to the [launch plan](../launch-plan.md), Faz 7) |

## Public marketing website

- Central domain only. Marketing routes are not registered on tenant subdomains.
- `layouts/marketing.blade.php` with header, footer and mobile navigation (Alpine).
- Pages:
  - Home (v2, 2026-12-07: QR menu + restaurant app): hero, the two products, sync (panel ↔ devices, offline sales), till and waiter rows, pricing preview with the restaurant app add-on, testimonials and FAQs from `/admin`. Copy in `marketing.home`
  - Products (`/urunler` · `/en/products`, `ProductsController`; replaced the features page on 2026-12-07 — `/ozellikler` and `/en/features` answer 301 to it): sections QR menu, till (Menitra Desktop), waiter app (mobile), kitchen display, panel, hardware, downloads, and a QR-only vs QR + app comparison with the "from" price (cheapest plan + one branch of the app). Copy in `marketing.products`; it claims only what restano, menitra-desktop and menitra_mobile provide — design mock-up claims without a counterpart (guests ordering from the QR menu, fiscal registers/ÖKC and cash drawers, local-network mode, SMS invitations, custom domains, invented customer numbers) are left out and guarded by `ProductsPageTest`. The restaurant app is shown with an "early access" badge while `restaurant_app_settings.is_early_access` is on; demo buttons go to `/iletisim?subject=demo` (preselects `ContactSubject::Demo`)
  - Setup wizard (`/kurulum` · `/en/setup`, `SetupController`, 2026-12-08): which plan, add-on and devices a business needs, device requirements (no brand restriction), on-site installation fee, quote prefilled into the contact form — see [setup-wizard.md](setup-wizard.md). Nav, footer (incl. "hardware compatibility" → `#uyumluluk`) and the products page's hardware section link here
  - Pricing (`/fiyatlar` · `/en/pricing`, `PricingController`): plans, prices and limits from `/admin` through `MarketingContent`; monthly/yearly toggle (Alpine), comparison table from `PlanFeature` limits, FAQs with placement `pricing`, and the restaurant app add-on (product toggle, promo, calculator) — see [subscriptions.md § Pricing page](subscriptions.md#pricing-page) and [§ Restaurant app add-on](subscriptions.md#restaurant-app-add-on). Nav, footer and the home page link here
  - Themes showcase (`/temalar` · `/en/themes`, `ThemeShowcaseController` → `ThemeShowcase`): every built theme with its default palette, description and — while its demo business resolves and is online — the business name and a link to its live public menu (`MenuUrlGenerator::tenant()`, `?lang=` of the page). Theme → demo slug mapping in `config/marketing.php` (`showcase`); demo businesses come from `ShowcaseSeeder` (`kahve-konagi` for `classic`, `noon`, `maison-ardoise`, `kiln-coffee`, `petal-bakehouse`): no members, a complimentary subscription on the non-public `demo` plan, idempotent and run in production too (launch plan Faz 6). Sample photos for their categories and items come from `ShowcaseImageSeeder` (CC0 / public-domain files in `database/seeders/showcase-images/`, sources in `CREDITS.md`): matched by Turkish name, only where no image is set, stored through `MediaCleaner::store()` in each business's own media directory; run separately (also in production) so tests seeding the showcase don't write images. Resolution goes through `ResolvedTenantFactory::bySlug()` (the cached public resolver, `qrmenu:slug:*`), so no menu data is written in the page and nothing beyond what the public menu shows is exposed. Without demo data the page still renders ("demo not available"). *Done 2026-11-15 (autorun).*
  - Contact (`/iletisim` · `/en/contact`, `ContactController`): design `Contact.dc.html`. `ContactRequest` (Form Request) validates name, email, subject (`ContactSubject` enum) and message; `ContactMessageSender` queues `ContactMessageMail` (Redis queue → `queue` worker → Mailpit in development) to the site settings contact email, falling back to `mail.from.address` while none is set. The mail is a platform job (no tenant context), written in the platform default locale, Reply-To the visitor, visitor text escaped (no Markdown). Messages are not stored. Spam protection: `throttle:contact` (per IP 3/minute and 10/hour; over the limit the visitor is sent back to the form with an error) and a honeypot field (`ContactRequest::HONEYPOT`) — a filled honeypot gets the normal success redirect but nothing is sent. Post/Redirect/Get with a one-shot `contact_sent` flash for the success state. The channel card (email, phone/WhatsApp, support hours, office) and the footer's contact details and social links come from the **site settings** (`site_settings`, edited in `/admin` by super admins) through `MarketingContent::contactDetails()` (allow-listed `ContactDetails` DTO, memoized per request; the footer receives it from a view composer); empty fields are hidden. Nav, footer ("Company" column), the home FAQ lead ("Talk to us") and the home CTA ("Talk to sales") link here
  - Blog (`/blog` · `/en/blog`, `BlogController`, 2026-12-08): list, category pages, posts with inline and side CTAs, signed previews, CTA click counter — see [blog.md](blog.md). Footer ("Menitra" column) links here
  - Privacy (`/gizlilik` · `/en/privacy`) and Terms (`/kullanim-kosullari` · `/en/terms`): `Route::view` → `marketing.legal` with text from `lang/{locale}/legal.php`. **Decision (autorun, 2026-11-15):** the texts are generic KVKK-oriented drafts with bracketed placeholders (company name, address, providers, retention, liability, courts); **legal review is required** before launch. While `config('marketing.legal_review_pending')` (env `MARKETING_LEGAL_REVIEW_PENDING`, default true) is on, both pages show a visible "draft" notice. Footer bottom bar links both pages. Registration and new accounts from team invitations require a terms checkbox (`<x-ui.terms-consent>`, launch plan Faz 10); acceptance is stored in `users.terms_accepted_at` / `terms_version` (`config('marketing.terms_version')`). The privacy notice is linked next to it as information (KVKK aydınlatma), not as a consent box
- Locales: Turkish at `/`, English at `/en/…` (the interface locales, `config('locales.interface')`; menu-only locales such as Arabic get no marketing routes), set by the `SetMarketingLocale` middleware. Route names are `marketing.{locale}.{page}` with a locale-independent page name; page paths are localised in `routes/web.php` (`$marketingPaths`, e.g. `urunler` ↔ `products`, `fiyatlar` ↔ `pricing`), so links, canonical and hreflang always go through `MarketingUrl::to($page)`. Every localised page path is also listed in `tenancy.reserved_slugs` (enforced by `ProductsPageTest`). The nav marks the current page with `aria-current="page"`; "Menu examples" links to the themes showcase, FAQ to the home page anchor. All strings come from `lang/{locale}/marketing.php`. App locale `tr`, fallback `en`; Laravel's own strings are translated in `lang/tr/{validation,passwords,pagination,auth}.php` and `lang/tr.json`.
- SEO: per-page meta and Open Graph tags (`layouts/marketing`), canonical URLs, hreflang between tr and en plus `x-default`, and `GET /sitemap.xml` (`SitemapController`, central domain only): every page of `MarketingUrl::PAGES` in every locale with `xhtml:link` alternates, plus live blog posts and categories in the languages they exist in (`SitemapTest` also checks that every `marketing.*` GET route is in `PAGES`). Tenant menus are not listed. `public/robots.txt` is static and has no `Sitemap:` line (the absolute URL depends on the environment).
- Assets: `app.css` and `app.js`, which are never loaded on menu pages.

## Directory structure

```
app/
  Actions/Fortify/           CreateNewUser, ResetUserPassword, UpdateUserPassword
  Console/Commands/          ProcessSubscriptionLifecycle
  Contracts/                 PaymentGateway
  Enums/                     PlatformRole, TenantRole, TenantStatus, MenuType, MenuTheme, MenuFontPair, Allergen, DietaryLabel,
                             ExtraSelectionType, SubscriptionStatus, SubscriptionEventType,
                             BillingInterval, PlanFeature
  Events/                    TenantRegistered, QrCodeScanned
  Listeners/                 RecordQrCodeScan, SendWelcomeMail
  Mail/                      ContactMessageMail, WelcomeMail
  Notifications/Auth/        VerifyEmailNotification, ResetPasswordNotification
  Exceptions/                TenantNotResolvedException, MenuUnavailableException
  Filament/
    Admin/                   Pages/ (Dashboard, ManageSiteSettings, ManageRestaurantApp), Resources/ (Plans, Faqs, Testimonials)
    App/                     Pages/ (Dashboard, ManageLocales, EditBusinessProfile, ManageTheme, ViewSubscription, …),
                             Resources/ (Locations, Menus, MenuItems, ExtraGroups),
                             Widgets/ (OnboardingChecklist, SubscriptionStatus, PlanUsage, MenuStatus, BranchOverview),
                             Support/ (ServiceCall, PanelContext), Pages/ManageStock,
                             Forms/ (TranslatableFields, MoneyInput, TenantImageUpload)
  Http/
    Controllers/
      Marketing/             HomeController, PricingController, ThemeShowcaseController,
                             ContactController, SitemapController (legal pages: Route::view)
      Account/               AccountController, AccountQrCodeController
      PublicMenu/            LocationIndexController, LocationController, MenuController,
                             QrRedirectController
    Middleware/              ResolveTenantFromRequest, ResolveTenantFromMembership,
                             ResolveMenuLocale, SetMarketingLocale, ResolveAccountTenant,
                             SecurityHeaders, PreventSharedCaching
    Requests/
  Models/
    Concerns/                BelongsToTenant, HasTranslations, HasTenantMedia
    Translations/            TenantTranslation, LocationTranslation, MenuTranslation, …
    Tenant, TenantDomain, TenantLocale, TenantMembership, User, Location, LocationOpeningHour,
    LocationSpecialHour, LocationItemState, Menu, LocationMenu, LocationMenuHour,
    MenuCategory, MenuItem, MenuItemVariant, ExtraGroup, Extra, MenuItemAllergen,
    MenuItemDietaryLabel, QrCode, ThemeSetting, Plan, PlanPrice, PlanLimit,
    Subscription, SubscriptionEvent
  Observers/                 MenuContentObserver, LocationStateObserver, TenantObserver
  Policies/                  LocationPolicy, TenantPolicy, MenuPolicy, QrCodePolicy, …
  Providers/                 AppServiceProvider, FortifyServiceProvider, TenancyServiceProvider,
                             Filament/AdminPanelProvider, Filament/AppPanelProvider
  Services/
    Tenancy/                 TenantRegistrationService, TenantLocaleService, SlugService
    Subscription/            SubscriptionService, FeatureGate
    Translations/            TranslationWriter
    Media/                   MediaCleaner, ImageNormalizer (gd re-encoding)
    Menu/                    PublicMenuService, MenuSnapshotBuilder, MenuCache, MenuCacheKeys,
                             LiveMenuState, MenuUrlGenerator, ThemeRenderer, QrCodeResolver
    QrCodes/                 QrCodeService (panel writes), QrCodeImage (SVG/PNG)
    Themes/                  ThemeService (theme choice, theme_settings, branch override)
    Account/                 AccountOverview (/account read model) + AccountSummary DTOs
  Support/
    Menu/Data/               MenuSnapshot, TenantBrand, LocationInfo, MenuData, CategoryData,
                             ItemData, VariantData, ExtraGroupData, ExtraData, ThemeSettings
    Menu/MenuAvailability.php  the single "menu is online" rule
    Media/                   TenantMediaPath
    Money.php, ColorContrast.php
  Tenancy/
    TenantContext.php, ResolvedTenant.php, TenantResolverPipeline.php
    Resolvers/               TenantResolver (interface), SubdomainTenantResolver,
                             PathTenantResolver, (DomainTenantResolver — later)
    Queue/                   TenantQueueListener, TenantAgnostic (interface)
config/                      tenancy.php, locales.php, subscriptions.php, fortify.php, marketing.php
lang/{tr,en}/                auth.php, marketing.php, menu.php, validation.php
resources/
  css/                       app.css (public site), menu-base.css (menus, Tailwind source(none)),
                             themes/{classic,minimal,bistro,cafe,grid}.css (@reference menu-base)
  js/                        app.js (marketing + auth + Alpine), menu.js (Alpine only),
                             lib/alpine.js (single guarded Alpine starter)
  views/
    layouts/                 marketing, auth, menu
    components/{ui,marketing,menu}/
    marketing/  auth/  account/
    menu/                    location-index, unavailable
    themes/{key}/            menu.blade.php, location.blade.php, components/
routes/                      web.php (central), auth.php (Fortify: register, reset, verify), menu.php (subdomain + /m groups), console.php
database/seeders/            PlanSeeder, ShowcaseSeeder (theme showcase businesses, also in production), ShowcaseImageSeeder (their sample photos, showcase-images/), DemoSeeder (local: platform users, demo teams, suspended tenant), MarketingFaqSeeder, DatabaseSeeder; Concerns/SeedsMenuContent
docs/architecture/           this folder
tests/
  Feature/                   Auth/, Registration/, Tenancy/, PublicMenu/, QrCode/,
                             Subscription/, Cache/, Marketing/
  Unit/                      Enums/, Services/, Support/
  Architecture/              ThemeIndependenceTest, CacheKeyTest
```

**Panels:** management UIs are Filament resources inside the two panels, reusing the existing services, policies and `FeatureGate`. `admin`, `app` and `dashboard` are on the reserved slug list.

## Testing strategy

- PHPUnit with `RefreshDatabase` on a **PostgreSQL** test database. Composite foreign keys, partial unique indexes and `jsonb` must behave as in production.
- The cache uses the `array` store by default. An optional group runs against real Redis.
- Factories build complete tenant graphs (`Tenant::factory()->withLocation()->withMenu()…`).

| Suite | Must cover |
|---|---|
| Tenancy | Tenant A cannot read, bind, update or cache-hit tenant B data; the scope throws without context; queued jobs run under the dispatching tenant only; DB rejects cross-tenant composite FK inserts |
| Registration | One transaction creates every entity or none; slug format, uniqueness and reserved list |
| Auth | Login, logout, rate limits, password reset, email verification |
| Public menu | Subdomain and path resolution; unpublished, hidden, inactive and expired cases; sold-out per location; allow-listed output; locale fallback |
| QR | Redirect follows slug changes; inactive codes; menu detached → location fallback |
| Cache | Warm hit makes zero queries; content edit bumps the tenant version; sold-out bumps the location version only; tenant isolation of keys |
| Subscriptions | Lifecycle transitions, grace period, access-until computation, feature limits |
| Themes | All five render the same fake snapshot with zero queries; architecture test forbids models and services in theme views |
| Authorization | Panel access by platform role / membership; tenant access via `/app/{slug}` (404 for non-members); branch access by assignment; policy matrix by role |

## Implementation roadmap

Each phase ends with tests run, a summary of changed files, and a review pause. The phases below are complete; the road to production (infrastructure, mail, backups, monitoring, MFA, team management, platform management, legal) is tracked in [docs/launch-plan.md](../launch-plan.md).

| Phase | Scope | Exit criteria |
|---|---|---|
| 0. Environment | Docker Compose (PHP 8.5 + `intl`, `bcmath`, PostgreSQL, Redis); `composer.json` php `^8.4`; `.env.example` → `pgsql` + `redis` (separate DBs); PostgreSQL test DB (`restano_test`). `laravel/fortify` moves to Phase 4, `alpinejs` to Phase 5 | `docker exec restano-php-fpm-1 php artisan test` green on PostgreSQL |
| P. Panels | Filament 5 install; `admin` and `app` panels with login and dashboards on the central domain; `PlatformRole` + `users.platform_role`; `TenantContext`, `BelongsToTenant`; tenants, translations, memberships, locations, `location_user`; `ResolveTenantFromMembership`; branch authorization | Panel, isolation and authorization tests pass |
| B. Business panel | `/app` modules, steps B0–B10 ([Business panel](#business-panel-phase-b)). Pulls forward from Phases 1–3: `tenant_locales`, the menu content migrations as each step needs them, `plan_limits` + `FeatureGate` | Per step: authorization matrix, isolation and limit tests pass |
| 1. Tenancy core | Remainder after Phases P and B: resolver pipeline, public middleware (queue propagation done 2026-11-15; `tenant_locales` moved to B1) | Isolation, scope and queue tests pass |
| 2. Database foundation | Migrations not already created by Phase B, with composite FKs, enums, models, factories | DB rejects cross-tenant inserts; relationship tests pass |
| 3. Subscriptions | Remainder: plan prices, lifecycle command (`plan_limits`, `FeatureGate` and `PlanSeeder` limits moved to B1). **Done 2026-11-15:** all `SubscriptionService` transitions (grace anchored to the missed boundary, idempotent, cache-clearing), hourly `subscriptions:process-lifecycle` (`TenantAgnostic`, one tenant-scoped job per tenant), `PaymentGateway` contract (no implementation), `/register?plan={code}` with pricing CTAs, dashboard/subscription page for grace and expired. `/account` followed in Phase 4; subscription management in `/admin` remains out of scope | Lifecycle and grace tests pass |
| 4. Authentication | Fortify (registration, password reset, email verification), Blade auth views (tr/en), `TenantRegistrationService`, `/account`; `GET /login` → `/app/login`. **Done 2026-11-15:** registration, password reset, email verification and the read-only `/account` page ([Authentication](#authentication)); the shared online rule moved to `MenuAvailability` (public menu, dashboard, `/account`). `TenantRegistered` + queued welcome mail **done 2026-11-15 (autorun)** | Registration atomicity and auth tests pass |
| 5. Marketing site | `components/ui` design system, marketing layout and pages, pricing from DB, tr/en, SEO. **Status (2026-11-15):** design system, auth pages, marketing layout, home page (`/` tr, `/en` en; routes `marketing.{locale}.{page}`; content from `MarketingContent`) features page (`/ozellikler`, `/en/features`; replaced by the products page `/urunler`, `/en/products` on 2026-12-07) pricing page (`/fiyatlar`, `/en/pricing`) and contact page (`/iletisim`, `/en/contact`, with `/admin` site settings) done. **Done 2026-11-15 (autorun):** themes showcase (`/temalar`), privacy and terms drafts (`/gizlilik`, `/kullanim-kosullari`; legal review pending), `sitemap.xml`; every localised path is in `tenancy.reserved_slugs`. Design source: `docs/design/source/` (see [Design reference](#design-reference)) | Pages render in both locales |
| 6. Public menu infrastructure | Snapshot builder, cache versions, `PublicMenuService`, routes, `/q/{code}`, unavailable page, `DemoTenantSeeder`, reference theme `classic`. **Done 2026-11-16:** pulled forward the resolver pipeline (Phase 1) and the `qr_codes` table (B8); demo data is `DemoSeeder` (platform users, `kahve-konagi`, suspended `eski-firin`, non-public `demo` plan); `classic` follows `MenuKonak` / `DetailKonak` with self-hosted Young Serif + Figtree | Access, visibility, cache, query-count and QR tests pass |
| 7. Themes | `minimal`, `bistro`, `cafe`, `grid`; theme showcase. **Done 2026-11-15 (autorun):** four themes (views, stylesheets, defaults, font pairs `inter`/`figtree`, shared `item-details`/`item-status`/`open-state`/`contact-actions` components) — see [themes.md § Theme registry](themes.md#theme-registry); all five selectable in the panel; architecture and zero-query tests cover all five. Showcase: Phase 5 | Theme architecture and zero-query tests pass for all five |
| 8. Hardening | CSP and security headers, HTTP caching/ETag, image upload pipeline, rate limits, performance pass. **Done 2026-11-15 (autorun):** `SecurityHeaders` (public and panel CSP profiles, see [tenancy.md § Security headers](tenancy.md#security-headers)); `PreventSharedCaching` on marketing pages (menu ETag/304 was already in place since Phase 6); gd re-encoding of uploads (`ImageNormalizer`, [tenancy.md § File storage](tenancy.md#file-storage)); `throttle:menu` on public menus and a throttle check for every unauthenticated POST route; query budget tests ([caching.md § HTTP caching](caching.md#http-caching)). Not done: CSP nonces for the panels, WebP conversion / thumbnails, S3 media (needs `league/flysystem-aws-s3-v3`) | Security checklist and performance budget met |

**Environment status** (2026-11-15): Node 24 LTS runs in the on-demand `node` Compose service; Postgres data is on the named volume `restano_postgres-data`; `queue` (Redis worker), `scheduler` and `mailpit` services run with Compose; Alpine.js is installed (public site and menus only).

## Design reference

The approved visual design (2026-11-15) is kept as source files in `docs/design/source/` (`*.dc.html` artboards from the design canvas: marketing pages, auth pages, five menu identities with product detail views, the three premium menus `Premium{Kori,Lodos,Lumen}` added 2026-11-19, and `DesignSystem.dc.html`). They are reference material, not code: views are rebuilt in Blade + Tailwind and never load these files.

- **Brand:** the product name stays **Menitra**; the design's "Masa" name is not used. Its visual language (Forest `#1F4D3B`, Saffron `#E7A33E`, Paper/Ink neutrals, Bricolage Grotesque + Inter, radii 6/12/14/20/28) is implemented as tokens in `resources/css/app.css` and components in `resources/views/components/ui/`.
- **Fonts** are self-hosted from `resources/fonts/` (OFL, latin + latin-ext); no third-party font CDN on public pages. Menu theme fonts follow the same rule when the themes are built.
- **Panels** keep Filament's native design system; only the panel colours (`primary` Forest, `gray` Stone), the brand logo (`resources/views/filament/brand-logo.blade.php`) and the favicon are set in the panel providers. No custom Filament theme.
- **Menu themes** map onto the existing `MenuTheme` keys ([themes.md § Theme registry](themes.md#theme-registry)).
- Design elements without a backend counterpart (social sign-up, terms checkbox, password strength meter) are not implemented until requested.

## Open decisions

Working defaults apply until each item is confirmed.

| Decision | Working default |
|---|---|
| Plan names, TRY prices, limits | Placeholder seeds; the `starter` limits in `PlanSeeder` are development placeholders, not a pricing decision |
| Pricing shown KDV-inclusive or "+KDV" | **Decided 2026-11-16:** KDV-inclusive, stated under the plan cards; storage unaffected |
| Trial / grace length | 14 days / 7 days |
| QR image generation library | **Decided 2026-11-15:** `chillerlan/php-qrcode` (already installed with Filament) directly, SVG + PNG; no other QR package. Images are rendered on demand by `QrCodeImage` and not stored: they encode only the stable `/q/{code}` URL, so they never change |
| Production media storage | `media` disk is S3-ready; `league/flysystem-aws-s3-v3` is not installed and needs approval when production storage is set up |
| Per-location price overrides | Deferred (`location_item_states` can take `price_override` later) |
| Marketing locales | `tr` at `/`, `en` at `/en` |
