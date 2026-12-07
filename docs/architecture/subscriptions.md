# Subscriptions and Pricing

> Status: **Approved — v0.5** (2026-11-18: **payments** — manual period payments through iyzico Checkout Form, see [Payments](#payments)). v0.4 (2026-11-15): Phase 3 lifecycle — transitions, hourly command, grace anchored to the missed boundary, `/register?plan=`. v0.3: `max_qr_codes`, `FeatureGate` semantics for missing subscriptions, placeholder limits. v0.2: Provider-agnostic foundation.

## Contents

- [Scope](#scope)
- [Data model](#data-model)
- [Lifecycle](#lifecycle)
- [Public menu access](#public-menu-access)
- [Scheduled processing](#scheduled-processing)
- [Plan features and limits](#plan-features-and-limits)
- [Payments](#payments)
  - [Payment methods and bank transfers](#payment-methods-and-bank-transfers)
- [Pricing page](#pricing-page)
- [Restaurant app add-on](#restaurant-app-add-on)
- [Data retention](#data-retention)
- [Configuration](#configuration)
- [Tests](#tests)

## Scope

| Supported now | Later |
|---|---|
| Monthly and annual prices (TRY) | Automatic recurring charges (iyzico Subscription API or stored cards) |
| Free trials, optional "pay now" at registration | e-Arşiv invoice integration (receipts only now) |
| Manual period payments through iyzico Checkout Form (3-D Secure) | Downgrades during a paid period (only at renewal, after the period) |
| Payment records, receipts, reminder mails; immediate prorated upgrades | Refunds from the app (iyzico merchant panel now) |
| Cancellation at period end | Coupons |
| Expiration and grace periods | Per-plan grace overrides |
| Plan-based feature restrictions | |

## Data model

Tables are defined in [database.md](database.md#subscriptions).

- `plans` + `plan_translations`: a plan's identity and its tr/en name and description.
- `plan_prices`: one row per plan, interval and currency. Amounts are in kuruş; the default currency is `TRY`.
- Per-branch pricing (optional, 2026-11-16): `plans.included_locations` (branches covered by the base price) and `plan_prices.extra_location_amount` (kuruş per further branch, per interval). Both null = no per-branch charge. Display only for now: the charge for a tenant's extra branches is computed by the payment work (iyzico), from the tenant's active locations.
- `plan_limits`: one row per plan and `PlanFeature`.
- `subscriptions`: a tenant's subscription history. **At most one live subscription per tenant**, enforced by a partial unique index on `tenant_id` where `ended_at IS NULL`.
- `subscription_events`: an append-only audit trail of every transition.

**Implemented so far (2026-11-15):** `plans`, `plan_translations`, `plan_limits`, `subscriptions` (without `plan_price_id`), `subscription_events`, `SubscriptionService::startTrial()` used by registration, and `FeatureGate` (Phase B1). `PlanSeeder` idempotently seeds a placeholder `starter` plan (`config('subscriptions.default_plan')`) with **development placeholder limits** — they are not a pricing decision. **Added 2026-11-15:** `plan_prices` (monthly/yearly in kuruş), `plans.is_featured`, `subscriptions.plan_price_id` (nullable, unused until checkout exists), and the `/admin` Plan resource (super admins) saving through `PlanService` (code immutable, every `PlanFeature` gets a limit row, cleared prices are deactivated, one featured plan). **Phase 3 (2026-11-15):** every lifecycle transition in `SubscriptionService` (`processDue`, `cancel`, `revertCancel`, `activate`, `renew`, `markPastDue`, `resubscribe`), the hourly `subscriptions:process-lifecycle` command with the tenant-scoped `ProcessTenantSubscriptionLifecycle` job, the `PaymentGateway` contract (interface only), plan selection at registration (`/register?plan={code}`), and the `/app` dashboard widget and subscription page showing grace and expired subscriptions.

**Plans (decided 2026-11-16, seeded by `PlanSeeder`, replacing the placeholder above):** every plan has the same limits (1 branch, 5 menus, 150 items, 2 languages, 5 QR codes, 3 members) except where noted; yearly = 8 × monthly.

| Code | Name | Monthly | Yearly | Differences |
|---|---|---|---|---|
| `starter` (registration default) | Başlangıç / Starter | ₺299 | ₺2.392 | No `premium_themes`: only the basic themes `classic` and `minimal` |
| `pro` (featured) | Profesyonel / Professional | ₺499 | ₺3.992 | All themes |
| `multi-branch` | Çoklu Şube / Multi-Branch | ₺699 | ₺5.592 | All themes; unlimited branches, 2 included, each further branch +₺200/month (+₺1.600/year); 10 menus, 500 items, 3 languages, 50 QR codes, 15 members |

**New tenants:** registration always creates a `trialing` subscription for the default plan in the same transaction (`SubscriptionService::startTrial()`, with a `trial_started` event), so a new tenant's plan limits apply immediately. Registration fails as a whole if the default plan is missing.

## Lifecycle

```
 register ─▶ trialing ──(payment succeeds)──────▶ active ◀──(renewed)── past_due
               │                                   │  │                    ▲
               │ trial_ends_at passed, unpaid      │  │ renewal failed     │
               ▼                                   │  └────────────────────┘
             grace ◀──(period ended, not renewed ──┘       │ still unpaid at period end
               │       or cancel_at_period_end)            ▼
               │                                         grace
               │ grace_ends_at passed
               ▼
            expired ──(new subscription / payment)──▶ active (new subscription row)
```

| Status | Meaning | Public menu |
|---|---|---|
| `trialing` | Free trial until `trial_ends_at` | Online |
| `active` | Paid until `current_period_ends_at` | Online |
| `past_due` | Renewal payment failed, period not yet over | Online |
| `grace` | Trial or period ended without payment; online until `grace_ends_at` | Online, plus a warning on `/account` and the `/app` dashboard (owners) |
| `expired` | Grace passed; `ended_at` set | **Offline: unavailable page** |

Rules:

- **All transitions go through `SubscriptionService`.** Each one runs in a transaction and writes a `subscription_events` row.
- **Cancellation** sets `cancel_at_period_end = true` and `canceled_at`. The subscription stays `active` until the period ends, then moves to `grace`. A cancellation can be reverted before the period ends (`cancel_reverted`).
- Entering `grace` sets `grace_ends_at = boundary + grace_days`, where the boundary is the missed `trial_ends_at` or `current_period_ends_at` (decision 2026-11-15). When the job runs on time this equals `now + grace_days`; a late run (scheduler outage, a suspended tenant reactivated later) never extends access, and `access_until` doesn't change when the status moves to `grace`.
- Expiry sets `ended_at` to the time the transition is applied; access already ended at `grace_ends_at` (`access_until`).
- Re-subscribing after `expired` creates a **new** subscription row and keeps the history.
- Every transition clears the tenant's resolution cache entries, because they hold `access_until` (see [caching.md](caching.md)): saving the `Subscription` model triggers `MenuCacheObserver`, which clears them after commit. `FeatureGate::flush()` also runs after commit, so the same request or job sees the new limits.

### Transitions (`SubscriptionService`)

Each method runs in a transaction on the subscription row re-read `FOR UPDATE` through the tenant scope (so only the tenant in `TenantContext` is reachable) and checks its precondition on the locked row. **When the transition is already applied or not due, nothing is written and no event is logged** (idempotent). A transition that isn't allowed from the current state throws `InvalidSubscriptionTransitionException`.

| Method | From → to | Condition | Event (`meta`) |
|---|---|---|---|
| `processDue()` | `trialing` → `grace` | `now ≥ trial_ends_at` | `grace_started` (`reason: trial_ended`, `boundary`, `grace_ends_at`) |
| | `active` / `past_due` → `grace` | `now ≥ current_period_ends_at` | `grace_started` (`reason: period_ended`, `canceled` or `payment_failed`) |
| | `grace` → `expired` | `now ≥ grace_ends_at`; sets `ended_at` | `expired` |
| `cancel()` | `active` / `past_due` (unchanged) | period running; sets `cancel_at_period_end`, `canceled_at` | `cancel_requested` |
| `revertCancel()` | `active` / `past_due` (unchanged) | cancelled, period running; clears both | `cancel_reverted` |
| `activate()` | `trialing` / `grace` / `past_due` → `active` | first payment; sets the period, clears grace and cancellation; same period again = no-op | `activated` |
| `renew()` | `active` / `past_due` / `grace` (after a paid period) → `active` | new period end later than the current one; otherwise no-op | `renewed` |
| `markPastDue()` | `active` → `past_due` | renewal failed | `payment_failed` |
| `resubscribe()` | no live subscription → **new row** `active` | the same call again returns the existing row; any other live subscription is refused (and the partial unique index backs it up) | `reactivated` (`previous_subscription_id`) |
| `startComplimentary()` | no live subscription → **new row** `active` | free, platform-granted period (no price, no provider) ending at the given date; same call again returns the existing row, any other live subscription is refused. Used only by `ShowcaseSeeder` (period until 2099-12-31), not a payment flow. `Subscription::isComplimentary()` (active, non-public plan, no price, no provider) counts as **no paid period**: checkout offers every plan at full price for the chosen interval (no renewal, no prorated upgrade) and the payment goes through `changePlan()` + `activate()` with a period starting at payment time | `complimentary_started` (`plan`, `reason`, `period_ends_at`) |

`processDue()` applies transitions in a loop, so a subscription that missed several (e.g. trial and grace both over) gets `grace_started` and `expired` in one run. `activate`, `renew` (optionally with the paid `PlanPrice`), `changePlan` and `resubscribe` are called by `PaymentProcessor` (see [Payments](#payments)). `changePlan()` switches the plan only while no paid period runs (`trialing`, `grace`, `past_due`; event `plan_changed`); `markPastDue` stays unused because nothing is charged automatically.

## Public menu access

```
access_until = match (status) {
    trialing  => trial_ends_at + grace_days,
    active,
    past_due  => current_period_ends_at + grace_days,
    grace     => grace_ends_at,
    expired   => null (no access),
}
menu is online  ⇔  tenant.status = active  AND  access_until ≠ null  AND  now ≤ access_until
```

- `access_until` is implemented by `Subscription::accessUntil()` (also shown on the read-only subscription page in `/app`). It is computed when the tenant is resolved and stored in the cached `ResolvedTenant`. Requests compare it to the current time with **no query**, so expiry takes effect on time even before the scheduled job runs.
- After access ends, the public menu renders the professional unavailable page (503, `no-store`, `noindex`); see [menu-system.md](menu-system.md#access-rules-and-the-unavailable-page). QR redirects lead to the same page.
- The tenant can still log in and see `/account` with the reactivation path. *Implemented 2026-11-15 (see [overview.md § Authentication](overview.md#authentication)):* owners see plan, status, the next key date, `access_until` and whether the menu is online; a prominent warning during `grace`; and whenever the menu is offline (expired, no subscription, or `access_until` already passed before the lifecycle job ran) "menu closed, your data is kept" with the reactivation path — the contact page and the site settings' support details, and (since 2026-11-18) a "pay now" link to the checkout page in `/app`. Managers and branch staff see only whether the menu is online. The `/app` dashboard (`SubscriptionStatusWidget`) and the subscription page show the same information to owners. Subscription management in `/admin` remains out of scope.
- The online rule exists once, in `App\Support\Menu\MenuAvailability::isOnline()`; `ResolvedTenant::isOnline()` (public menu, QR) and `BusinessDashboard::isMenuOnline()` (dashboard, `/account`) both delegate to it.

## Scheduled processing

`subscriptions:process-lifecycle` (`ProcessSubscriptionLifecycle`) runs **hourly** from `routes/console.php`:

1. It is `TenantAgnostic` (`App\Tenancy\TenantAgnostic`). Its only scope bypass finds the tenants of live subscriptions with pending transitions:
   - trial ended
   - period ended
   - grace ended
   - a scheduled decrease or removal of the restaurant app add-on is due (`subscription_restaurant_apps.pending_effective_at`)
   Deleted and suspended tenants are skipped: their menu is offline anyway, and because grace is anchored to the missed boundary they catch up correctly once reactivated.
2. It dispatches one `ProcessTenantSubscriptionLifecycle` job per tenant with that tenant set in `TenantContext`. The job has **no tenant id parameter**: `TenantQueueListener` carries the context in the payload, so a tenant deleted or suspended after dispatch fails the job before `handle()` runs, and a job without a context fails closed. Every dispatch is wrapped individually: with the `sync` driver a failing tenant is reported and the others continue (the command then exits non-zero); with a worker, failures land in `failed_jobs` per tenant.
3. Each job calls `SubscriptionService::processDue()` for the tenant's live subscription. Transitions are **idempotent**: re-running is safe and never double-logs.
4. Scheduled `->hourly()->withoutOverlapping()->onOneServer()`. Expiry doesn't depend on the job: requests compare `access_until` with the clock.

## Plan features and limits

`App\Enums\PlanFeature`:

| Feature | Type | Meaning |
|---|---|---|
| `max_locations` | count | Number of branches |
| `max_menus` | count | Number of menus |
| `max_items` | count | Number of items across all menus |
| `max_languages` | count | Enabled tenant locales |
| `max_qr_codes` | count | Number of branch QR codes (table codes don't count) |
| `max_tables` | count | Number of tables across all branches; every table comes with its own QR code (added 2026-11-18: Başlangıç 0, Profesyonel 30, Çoklu Şube unlimited) |
| `max_members` | count | Active team members (owner included) plus pending invitations; checked when inviting and when reactivating a member (launch plan Faz 7) |
| `premium_themes` | boolean | Access to themes that require it |
| `custom_domain` | boolean | Custom domains (later phase; `PlanFeature::isAvailable()` false: always stored as 0, never advertised) |
| `remove_branding` | boolean | Hide the "Powered by Menitra" footer |
| `qr_analytics` | boolean | Scan analytics (later phase; `PlanFeature::isAvailable()` false: always stored as 0, never advertised) |
| `waiter_call` | boolean | Guests at a table QR code can call a waiter or ask for the bill (added 2026-11-18: Profesyonel and Çoklu Şube; seeded and migrated as 1, but `isAvailable()` stays false — not advertised, not editable in `/admin`, and a plan saved through `PlanService` stores 0 — until the guest flow ships). The tenant switch `tenants.waiter_calls_enabled` is separate: calls are offered only while both are on (`WaiterCallService::isActive()`) |

- In `plan_limits.limit_value`, `null` means unlimited. Boolean features use `0` or `1`. A missing row means the feature isn't included.
- **Which plan applies:** the plan of the tenant's live subscription (`ended_at IS NULL`) while its status is `trialing`, `active`, `past_due` or `grace`. With no live subscription, or an `expired` one, every count feature allows nothing new and every boolean feature is off.
- **The gate only controls creation and feature access.** It never blocks viewing, editing or deleting existing records, and nothing ever locks or changes tenants in bulk because they lack a subscription.
- `App\Services\Subscription\FeatureGate` (scoped singleton, memoised per request/job) is the only place limits are evaluated:
  - `limit(Tenant $tenant, PlanFeature $feature): ?int` — `null` = unlimited; `0` when not included
  - `allows(Tenant $tenant, PlanFeature $feature, ?int $currentCount = null): bool` — boolean features: enabled; count features: `$currentCount < limit` (`$currentCount` defaults to `usage()`)
  - `usage(Tenant $tenant, PlanFeature $feature): int` — current count, implemented per feature as its table exists (soft-deleted rows don't count; restoring a row is a creation and is checked)
  - `ensureCanCreate(Tenant $tenant, PlanFeature $feature): void` — throws `PlanLimitExceededException` (translated message)
- The tenant must be the one in `TenantContext` (otherwise `CrossTenantWriteException`); no scope bypass is involved.
- **Enforcement lives in backend services** (`TenantLocaleService::enable()`, `LocationService::create()` / `restore()`, `MenuService::create()` / `restore()`, `MenuContentService::saveItem()`, `QrCodeService::create()`). Disabled buttons in the panel only inform the user.
- **A downgrade never deletes content.** Content over a limit stays stored:
  - premium themes fall back to `classic`
  - branding reappears
  - extra locales are still stored, but menus are served only in locales within the limit (the default first)
  - creating new resources beyond limits is blocked by the services; the `/app` dashboard shows usage against limits (`PlanUsageWidget`, information only)

## Payments

> Decided 2026-11-18: iyzico, **manual period payments** (the owner pays each period; nothing is charged automatically), official SDK `iyzico/iyzipay-php`, trial kept with an optional "pay now" at registration, receipts instead of invoices.

### Flow

```
/app/{slug}/subscription ──"Pay / extend"─▶ Checkout page (plan, period, years, amount, billing details, terms)
        │ CheckoutService::start()
        │   eligibility + plan check, billing profile required, ≤ 10 checkouts/hour
        │   BillingCalculator: plan price + extra branches × extra_location_amount
        │   payments row (pending, encrypted billing snapshot) → PaymentGateway::initializeCheckout()
        ▼
iyzico hosted payment page (3-D Secure, single payment, no installments)
        │ browser POST token ──▶ /billing/iyzico/callback ──┐
        │ webhook (X-IYZ-SIGNATURE-V3) ──▶ ProcessPayment job ─┤──▶ PaymentProcessor::complete()
        │ every 10 min: billing:reconcile-payments ───────────┘     retrieveCheckout(token) from the API
        ▼                                                           verify reference, basket, amount, signature
303 ▶ /app/{slug}/subscription?payment={public_id}                 → SubscriptionService transition (locked, once)
```

- **Nothing the browser or webhook sends is trusted.** The token only finds the payment (`PaymentTokenResolver`, documented scope bypass); the result always comes from iyzico's retrieve API, whose HMAC response signature is verified (`paymentStatus:paymentId:currency:basketId:conversationId:paidPrice:price:token`). The retrieve request carries the payment's `public_id` as `conversationId`, because iyzico's retrieve API echoes the request's `conversationId` instead of returning the one sent at initialize; `basketId` (set at initialize and returned from the stored payment) is the binding field. `conversationId` and `basketId` must equal the payment's `public_id` and `paidPrice` must equal the stored amount, otherwise the payment is marked `failed` (`verification_failed`), nothing is applied and a critical log line asks for a manual review/refund.
- `fraudStatus` 1 = success; 0 (review) stays pending until the webhook / reconciliation; -1 = failed.
- **Exactly once:** `PaymentProcessor` locks the payment row; a `succeeded` payment is never applied again, so the callback, the webhook job and the reconciliation job may race safely. A provider error leaves the payment `pending`.
- **Which transition** is decided from the live subscription when the money arrives:

| Live subscription | Transition | Period |
|---|---|---|
| none (expired) | `resubscribe()` (new row) | now → + interval × periods |
| `trialing` | [`changePlan()`] + `activate()` | trial end (or now) → + interval × periods: trial days are kept |
| `grace` / `past_due` | [`changePlan()`] + `activate()` | now → + interval × periods |
| `active` | `renew()` = extension (same plan; a different plan is logged and extends the active plan) | current period end → + interval × periods |
| `active`, upgrade payment | `upgrade()`: new plan and price at once (event `plan_changed`, `mode: upgrade`) | unchanged; if the period ended meanwhile the plan still changes (`changePlan()`) and the next period is due |

- **Who and when** (`CheckoutService::eligibility()`): owners only (`TenantPolicy::manageSettings`, also in the service). Without a running paid period (none, trialing, grace, past due) any selectable plan, monthly or yearly. While `active`: **an extension of the current plan at any time** (decided 2026-11-20; the renewal window was removed), added to the current period end so no day is lost (it may switch monthly ↔ yearly), and **at any time an upgrade** to a selectable plan priced higher in the period's interval. Downgrades during a paid period are not offered.
- **Multi-year payments** (decided 2026-11-20): a yearly payment covers 1 to `billing.max_years_per_payment` (5) years (`payments.period_count`; monthly and upgrades always 1). The amount is the one-period quote × periods (extra branches included, at the branch count when paying); the price is locked for the prepaid time. A paid period may reach at most `billing.max_prepaid_years` (5) years plus one month (slack for the running trial or month) beyond today: `CheckoutService::maxPeriods()` gives how many periods fit (0 = that interval can't be paid now); with not even one month left the extension is refused (`prepaid_limit`, `opensAt` = when it fits again) while an upgrade stays possible. The checkout page shows a years selector for yearly billing; receipts and the payment history show "3 years" (`Payment::periodLabel()`).
- **Upgrades** (decided 2026-11-18: the higher plan is active at once, the owner never waits; 2026-11-20: over all the remaining prepaid time). `BillingCalculator::upgradeQuote()` prices at the rate of one period ("unit" = the current segment's length ÷ the periods its payment covered, 1 without a payment): `charge = new plan's one-period quote (branches included) × remaining / unit`, `credit = value of one period on the current plan × remaining / unit`, `total = max(charge − credit, ₺1)`, where `remaining` runs from now to the period end (stacked extensions and multi-year periods included). The value is what was actually paid per period for the segment on this plan (the period payment ÷ `period_count`, branches included), else the plan's list price (after an earlier upgrade or for a period not paid in the app). The payment is created with `kind = upgrade`, `base_amount = charge`, `credit_amount`, `prorated_days` and the period's own dates and interval; one basket item. On success `SubscriptionService::upgrade()` switches plan and price, keeps the period, and `FeatureGate` / the menu caches follow at once. **More of the add-on** (2026-12-07) is an upgrade too, on the same plan or with a plan upgrade: every quantity at least the current one and one more (or a new add-on); `charge` is then the one-period quote of the new plan **and** add-on, `credit` what was paid per period while the plan and add-on are still what that payment bought, else the plan's list price plus the add-on at its stored rates (so a second upgrade never credits less than the first already bought). It is allowed even when the period can't be extended (`prepaid_limit`). A plan upgrade keeps the current add-on. A smaller add-on is refused at checkout (`restaurant_app_decrease`): decreases are scheduled for the period end.
- **Amount:** `BillingCalculator` is the only place it is computed: the plan price for the interval plus `max(0, branches − included_locations) × extra_location_amount` (branches counted like `max_locations`), plus the restaurant app add-on when one is bought (see [Restaurant app add-on](#restaurant-app-add-on): first branch + further branches at the discounted rate + extra devices, yearly = `yearly_months` × monthly, at the **current** rates). Sent to iyzico as basket items (plan, extra branches, add-on branches, add-on extra devices), KDV-inclusive. The checkout receives only quantities (`RestaurantAppSelection`, 0–50, branches ≤ the plan's `max_locations`); the payment stores what it bought with the rates and the add-on's share in `payment_restaurant_apps`, and `PaymentProcessor` applies exactly that (card and bank transfer alike).
- **Callback route** (`routes/billing.php`) runs **without the `web` group**: iyzico's return is a cross-site POST without the session cookie, and a new session would overwrite the customer's cookie. No CSRF, `throttle:billing` (60/min/IP), central domain only. It redirects with 303 to the subscription page, which reports the payment's outcome through the tenant scope.
- **Webhook:** `POST /billing/iyzico/webhook`, signature `HMAC-SHA256(secretKey, secretKey + iyziEventType + iyziPaymentId + token + paymentConversationId + status)` (hex), only `CHECKOUT_FORM_AUTH`. Invalid → 403; unknown or mismatched → 200 and ignored; valid → `ProcessPayment` job (tenant from the context, retried with backoff).
- **Reconciliation:** `billing:reconcile-payments` (every 10 minutes, `TenantAgnostic`, active tenants only) settles pending checkouts older than 5 minutes; pending ones older than `billing.pending_expires_minutes` (120) become `expired`.
- **Reminders:** `billing:send-reminders` (daily 09:00 Europe/Istanbul) mails the owner 7 and 1 days (`billing.reminder_days`) before the trial or period ends (only the closest threshold) and once when grace starts; at most once per subscription, type, boundary and threshold (`billing_reminders`). Cancelled subscriptions get no reminder.
- **Checkout page** (`/app/{slug}/subscription/checkout`, Filament native components): billing period toggle (yearly preselected, "yearly · %X off", "pay 8 months instead of 12"), number of years for yearly billing, plan cards (price per period, per-month equivalent, saving amount and %, current / most popular / upgrade badges, highlights from `plan_limits` via `MarketingContent::pricingPlan()`, branch pricing, the prorated amount of an upgrade), the restaurant app add-on (see [Restaurant app add-on](#restaurant-app-add-on)), billing details (tax id masked) and an order summary (base, extra branches, add-on branches and extra devices, or upgrade charge and credit, total, yearly saving, "switch to yearly" hint, period covered, terms, pay button with the amount, trust notes). Everything shown is recomputed by the services when the checkout starts.
- **Receipts:** on success `receipt_number` `RST-{year}-{id:06}`, a queued `PaymentReceiptMail` to the billing email (business default locale) and a printable receipt page in `/app` (`subscription/receipt?payment=`). A receipt is not an invoice: the e-Arşiv invoice is issued outside the app from the billing details.
- **Billing details** (`tenant_billing_profiles`, `BillingProfileService`, owner-only): individual (TCKN, checksum) or corporate (VKN, checksum, tax office), billing email, optional mobile (E.164), address. `tax_id` is encrypted; each payment stores an encrypted snapshot. They are sent to iyzico as buyer and billing address; the billing email is the buyer email (the account email only if none is set). An initialize error with an iyzico error code (request refused, e.g. a field iyzico doesn't accept) tells the owner to check the billing details (`gateway_rejected`) and its message is logged; no answer at all is `gateway_unavailable` (try again later).
- **Registration:** the form offers "try free for N days" (default) or "pay now" (`start=pay`). Both start the trial; "pay now" redirects (`RegisteredResponse`) to the checkout page, which first passes the email verification (intended URL).
- **`/admin`:** a tenant's payments are listed read-only (`PaymentsRelationManager`, `TenantInspector`; no billing details). Refunds are made in the iyzico merchant panel.
- **Adapter:** `App\Contracts\PaymentGateway` (`initializeCheckout`, `retrieveCheckout`, `parseWebhook`), implemented by `IyzicoGateway`, the only class that uses the SDK. The SDK's curl wrapper has no timeouts; `IyzicoCurl` adds 10 s connect / 30 s total and keeps TLS verification. Only masked card data (association, family, last four) leaves the adapter.

- **Shop orders** (2026-11-25) use the same payments table, callback, webhook and reconciliation; such a payment has `shop_order_id` and no plan, never touches a subscription and is not in the subscription page's history. See [shop.md](shop.md).

### Payment methods and bank transfers

> Decided 2026-11-26: card payments (iyzico) and bank transfers (havale/EFT) are switched on and off in `/admin`; a bank transfer is confirmed manually by a super admin. Requested because iyzico can't be activated until the company is set up.

- **Settings** (`payment_settings`, single row id = 1, platform data; `PaymentSetting`, `/admin/payment-settings`, `ManagePaymentSettings`, super admins only via `PaymentSettingPolicy`, checked in `canAccess()` and in `save()`): `card_enabled` (default on), `bank_transfer_enabled` (default off), account holder, bank name, IBAN (`App\Rules\Iban`: `TR` + 24 digits, mod-97, stored without spaces), notification email (fallback: site contact email) and translatable instructions (`payment_setting_translations.bank_transfer_instructions`, plain text, placeholders `{reference}`, `{amount}`, `{business}`). A transfer is offered only when it is switched on **and** holder + IBAN are set (`PaymentSetting::isEnabled()`).
- **Enforcement:** `PaymentMethods::ensureEnabled()` in `CheckoutService::start()` and `ShopCheckoutService::start()` (`method_unavailable`); the checkout pages show a method toggle only when both are on, and no pay button when none is. Callback, webhook and reconciliation keep working for card payments already started.
- **Starting a transfer:** the same eligibility, amount and billing snapshot as a card payment; the payment row gets `provider = bank_transfer`, a random `transfer_reference` (`MN` + 8 unambiguous characters, unique) and no `provider_token` (CHECK `payments_bank_transfer`), the gateway is never called and the owner is sent to `/app/{slug}/payments/bank-transfer?payment={public_id}` (`BankTransferPayment`, owner-only, read through the tenant scope; other payments 404). The page shows amount, reference, the account (IBAN copyable) and the instructions (escaped, line breaks kept).
- **One open transfer per purpose:** while a tenant has a pending transfer for its subscription (or for a shop order), no other checkout for that purpose starts, card or transfer (`transfer_open`), so nothing is paid twice. The pages link to the open transfer.
- **Owner actions** (`BankTransferService`, owner-only, in the payment's tenant context): "I have paid" sets `transfer_notified_at` (once) and queues `BankTransferNotifiedMail` to the platform team (reference, business name, amount; no billing data); "cancel" is possible only before reporting (`failed`, `failure_code = cancelled`).
- **Admin decision** (`/admin/bank-transfers`, `BankTransferResource`, list only; badge = reported and undecided): `PaymentAdminService` lists bank transfers across tenants (documented admin bypass, read-only) and, for a decision, authorizes `PaymentPolicy::review` (super admins; platform staff only read), sets `TenantContext` to the payment's tenant, calls `PaymentProcessor` and writes `payment.bank_transfer_approved` / `payment.bank_transfer_rejected` to `admin_audit_events`.
  - **Approve** → `PaymentProcessor::approveBankTransfer()`: locked, only an open transfer, applied exactly like a verified card payment (same transition table, receipt number and mail; shop orders become paid). The transition is chosen when the money is confirmed: a trial's days are kept, a renewal is added to the current period end; if the trial ended meanwhile, the period starts at approval.
  - **Reject** (reason required, shown to the owner) → `closeBankTransfer()`: `failed`, `failure_code = transfer_rejected`; a shop order becomes `payment_failed`.
- **Never expires automatically:** reconciliation only looks at payments with a provider token; an open transfer stays pending until reported, approved, rejected or cancelled.
- Receipts show "Bank transfer" as the method and the transfer reference; the subscription's `provider` is `bank_transfer` and `provider_reference` the transfer reference.

### Production checklist (iyzico)

1. Approved iyzico merchant account; production keys in `.env` (`IYZICO_API_KEY`, `IYZICO_SECRET_KEY`, `IYZICO_BASE_URL=https://api.iyzipay.com`); sandbox keys from sandbox-merchant.iyzipay.com for staging.
2. HTTPS central domain; in the merchant panel (Settings → Merchant Notifications) the webhook URL `https://menitra.com/billing/iyzico/webhook`, and ask iyzico (entegrasyon@iyzico.com) to enable **X-IYZ-SIGNATURE-V3**, otherwise every webhook is refused and payments are settled by the callback and the reconciliation only.
3. The queue worker and scheduler must run (`ProcessPayment`, reconciliation, reminders, mails).
4. Behind a proxy/load balancer configure `trustProxies`, so the buyer IP sent to iyzico is the customer's.
5. Legal: distance-sales pre-information and contract texts reviewed (the checkout links the terms page); KVKK: add iyzico to the processor list (Faz 10).
6. Test in sandbox with iyzico's test cards (success, decline, 3-D Secure) before switching keys.

### Configuration

`config/billing.php`: `gateway` (`iyzico`, the card adapter; whether card payments are offered is `payment_settings.card_enabled`), `max_years_per_payment` (5), `max_prepaid_years` (5), `pending_expires_minutes` (120), `reconcile_after_minutes` (5), `reminder_days` ([7, 1]). Credentials: `config/services.php` → `iyzico`.

## Pricing page

- Routes: `/fiyatlar` (tr) and `/en/pricing` (en), route `marketing.{locale}.pricing`, `PricingController` → `MarketingContent` → `marketing/pricing.blade.php`. Central domain only; both paths are reserved tenant slugs.
- Active, public plans with an active monthly price are read through `MarketingContent::plans()` (DTO `PricingPlan`: localised name/description, monthly and yearly `Money`, yearly-per-month and saving % computed from stored prices, and the plan's `plan_limits` as `feature => limit_value`). Only these allow-listed fields reach the views. Caching as `qrmenu:plans:{locale}` is deferred until `MenuCacheKeys` exists (Phase 6); the queries are eager-loaded (`translations`, `prices`, `limits`) and small.
- Monthly/annual toggle (Alpine, `x-data="{ yearly: false }"`, an ARIA radiogroup). Without JS the monthly prices are shown. The toggle appears only when at least one plan has a yearly price; a plan without one keeps its monthly price with a "monthly only" note. The yearly view shows the yearly total, the per-month equivalent (`intdiv(yearly, 12)`) and the plan's saving.
- **The annual saving is computed from stored prices, never hard-coded:** `floor((12 × monthly − yearly) × 100 / (12 × monthly))`, shown only when positive. The toggle badge (`MarketingContent::yearlySaving()`) shows the largest saving — "save X%" when every yearly-priced plan saves the same, otherwise "save up to X%".
- Per-branch pricing: a plan with `extra_location_amount` shows "N branches included · each additional branch +₺X" under the price of each billing period.
- Plan card bullet points (`PricingPlan::highlights()`) also state the number of menu themes ("2 basic menu themes" without `premium_themes`, "All menu themes (5)" with it). Bullet points and the comparison table (`MarketingContent::comparison()`) are built only from `plan_limits`, in `PlanFeature` order: count features show the number or "unlimited" (`null`), boolean features a check or a dash; a missing row or `0` is "not included". A feature appears in the table only when at least one listed plan includes it, so features nobody offers are never advertised. Features that aren't built yet (`PlanFeature::isAvailable()` false: `custom_domain`, `qr_analytics`) are never "included" on the page whatever their row says; `PlanService` stores them as 0 and the admin plan form shows them disabled. Count features and boolean features are two row groups. These are display values; enforcement stays in `FeatureGate`.
- Billing FAQ: published `Faq` entries with placement `pricing` (`MarketingContent::faqs(FaqPlacement::Pricing)`); the section is hidden when there are none. Home page FAQs (placement `home`) are not shown here.
- Amounts are formatted with `NumberFormatter` (`Money::format()`, `tr_TR`), e.g. `₺1.299` (whole amounts without fraction). The English page uses the `en` locale with TRY. Limit numbers use the page locale (`1.000` / `1,000`).
- **Decided 2026-11-16:** prices are entered and shown **KDV-inclusive**; the pricing page and the home pricing preview say so under the plan cards (`marketing.pricing.vat_note`). Display only; storage unaffected.
- CTA: each plan card links to `/register?plan={code}` and shows the plan's own trial length (`Plan::trialDays()`: `plans.trial_days`, else `subscriptions.trial_days`). The page lead and the empty state link to `/register` with `subscriptions.trial_days`.
- Restaurant app (while it is public): a product toggle "QR menu only / QR menu + restaurant app" (`x-data="{ yearly: false, app: false }"`, ARIA radiogroup) adds the app's per-branch price and what it includes to every card, followed by a promo band and a calculator (`marketing/partials/app-calculator.blade.php`) — see [Restaurant app add-on](#restaurant-app-add-on).

## Restaurant app add-on

**Decided and built 2026-12-07.** The restaurant management apps (Menitra Desktop till and kitchen display, waiter app for iOS/Android) are sold as an add-on to any QR plan (Başlangıç, Profesyonel, Çoklu Şube), priced **per branch**, KDV-inclusive like the plans:

| | Launch price |
|---|---|
| Restaurant app, per branch | ₺999 / month — includes 1 till, 3 waiter devices, 1 kitchen/bar display |
| Extra till | ₺249 / month |
| Extra waiter device | ₺69 / month |
| Extra kitchen/bar display | ₺149 / month |
| Yearly | 8 × monthly (same rule as the plans) |

- **Why these prices (research 2026-12-07, monthly, excl. KDV):** Adisyo Lite ₺1.250 / Standard ₺1.850 / Pro ₺2.580 (kitchen display from Standard, QR menu extra), Simpra ≈ ₺1.550, Kitchrest ₺1.000 per branch, 360Sipariş from ₺999, MexPos and OxyMenu ≈ ₺750, Menulux ₺665–1.500; SambaPOS and robotPOS sell licences. As a new entrant Menitra sits below the middle of the market: ₺999 incl. KDV ≈ ₺833 excl. KDV with a kitchen display and three waiter devices included, and the QR menu plan (from ₺299) on top still lands below Adisyo Standard.
- **Storage:** `restaurant_app_settings` (single row `id = 1`, CHECK constraints: monthly > 0, additional branch and extras ≥ 0, `yearly_months` 1–12; `monthly_amount` is the first branch, `additional_branch_amount` each further branch — volume discount decided 2026-12-07, launch ₺749), model `RestaurantAppSetting` (`current()` never writes; launch defaults as attribute defaults). Amounts in kuruş, TRY.
- **Admin:** `/admin/restaurant-app` (`ManageRestaurantApp`, group Subscriptions): visibility (`is_public`), "early access" badge (`is_early_access`), prices (`MoneyInput`), included device counts. Super admins only (`RestaurantAppSettingPolicy::update`, checked in `canAccess()` and again in `save()`). The tenant page (`TenantResource`) shows a business's add-on read-only (branches, extras, device limits, monthly amount at the rates bought, covered branches, a scheduled change) through `TenantInspector`; approving a bank transfer applies the add-on stored with the payment, like a card payment. The early-access badge (`is_early_access`) only changes the marketing texts; billing doesn't depend on it.
- **Marketing:** `MarketingContent::restaurantApp()` returns the allow-listed `RestaurantAppOffer` DTO, or `null` while `is_public` is off (then every add-on block disappears from home, products, pricing and the footer). The pricing calculator gets its input from `PricingController` (`calculator`: per plan monthly/yearly, `max_locations`, included branches and extra-branch prices; the add-on rates) and computes in kuruş in the browser: plan + extra branches (plans with per-branch pricing) + branches × app + extra devices; yearly = plan's yearly price + `yearly_months` × monthly add-on amounts. A plan whose `max_locations` is lower than the chosen branch count shows a warning. Nothing is submitted: "start" links to `/register?plan={code}&app=1&branches=…&pos=…&waiter=…&kitchen=…` (quantities only; the server prices them again), "talk to us" to `/iletisim?subject=demo`. With the product toggle on, the plan cards link to `/register?plan={code}&app=1`. The add-on is priced as first branch + each further branch at `additional_branch_amount`.
- **Management in `/app`** (2026-12-07, owner-only: `TenantPolicy::manageSettings` in the pages' `canAccess()`, in every action and again in `RestaurantAppService`):
  - **Checkout page:** an add-on section (on/off, branches, extra tills, waiter devices, kitchen displays; quantities only) preselected with the subscription's add-on. Without a paid period the choice is bought as shown (off = none). During a paid period the fields can only grow (minimum = current); more is a prorated upgrade (also when the period can't be extended, then the current plan is offered for it), the same as now keeps the add-on (an extension is priced with a scheduled decrease). The summary lists the add-on's branches and extra devices.
  - **Subscription page** (section "Restoran uygulaması"): branches, device limits per role (included × branches + extras; "unlimited in the trial · N after payment" during the trial), covered branches, a scheduled change. Actions: during the trial "add / change choice" (`RestaurantAppService::choose()`, current rates, nothing to pay; only while `trialing`, so a grace or complimentary period can't take it for free); during a paid period "add branches or devices" (checkout), "decrease or remove" (`scheduleDecrease()` → `SubscriptionService::scheduleRestaurantAppChange()`, from the period end, no refunds) and "withdraw the scheduled change"; always "choose branches" (`chooseLocations()` → `SubscriptionService::setRestaurantAppLocations()`: 1 to `branches` of the tenant's own branches, read through the tenant scope).
  - **Applying a scheduled change:** `SubscriptionService::processDue()` applies a due pending change first (`pending_effective_at` ≤ now; removal deletes the row, a decrease keeps the rates it was bought at and trims the covered branches), event `restaurant_app_changed` with `reason: scheduled`; the hourly lifecycle command also picks these tenants up.
  - **Receipts and history:** the receipt lists the add-on (summary and its share; an upgrade's charge line notes that it includes the add-on), the payment history marks payments with "+ Restoran uygulaması".
- **Device limits** (2026-12-07; details in [desktop-api.md § Restaurant app add-on](desktop-api.md#restaurant-app-add-on)): the add-on replaces the `desktop_pos` plan feature (removed with its `plan_limits` rows, migration `2026_12_07_140000`). `FeatureGate` answers `restaurantApp()`, `canPairDevices()` (not in grace), `devicesUnlimited()` (trial), `deviceLimit(role)` (included per branch × branches + extras) and `deviceUsage(role)` (devices in service + open codes); `ensureCanPairDevice()` is called by `DesktopPairingService` when a code is created and redeemed. During the trial devices are unlimited in every branch; afterwards devices outside the covered branches or over a role's limit are suspended by `DeviceAllowanceService` after every subscription change (kept first: devices already in service, then the most recently seen), and resumed when they fit again. Grace keeps existing devices working without new pairing; after expiry only `any-plan` routes answer. The checkout page lists the devices a payment would suspend; the owner swaps on the devices page. The showcase businesses get a complimentary add-on for every branch (`ShowcaseSeeder`).

## Plan selection at registration

- `GET /register?plan={code}` preselects a plan only when it is **active and public** (`Plan::selectable()`); the form then carries it as a hidden `plan` field and names it with its trial length. Any other code is ignored.
- `CreateNewUser` accepts `plan` only as a nullable string; `TenantRegistrationService::planFor()` resolves it again on the server and falls back to the default plan (`subscriptions.default_plan`) for an inactive, hidden or unknown code. The trial then lasts the chosen plan's `trialDays()`.
- The plan code is a public identifier, never authorization; registration still grants no platform role and accepts no tenant id or role.
- **Restaurant app add-on** (2026-12-07): `?app=1&branches=…&pos=…&waiter=…&kitchen=…` (from the pricing calculator) preselects the add-on in the form's product step (`auth/partials/register-restaurant-app`, while the add-on is public). URL values are visitor input: anything invalid drops the add-on (`RestaurantAppSelection::fromQuery()`), branches are capped at the plan's `max_locations`. The form submits only quantities (`restaurant_app[enabled|branches|pos|waiter|kitchen]`, validated 0–50 only when enabled); `TenantRegistrationService::restaurantAppFor()` drops the choice while the add-on is hidden and caps the branches again, and `SubscriptionService::setRestaurantApp()` stores it with the trial in the same transaction at the current rates (event `restaurant_app_changed`, `reason: registration`). During the trial devices are not limited; the choice is what checkout offers first.

## Data retention

- **Expiration never deletes data.** Menus, locations, QR codes and settings remain intact and come back online on reactivation.
- Automatic purging is forbidden until an explicit retention policy is approved and documented here.

## Configuration

`config/subscriptions.php`:

| Key | Default | Meaning |
|---|---|---|
| `default_plan` | (seeded plan code) | Plan used for registration trials |
| `trial_days` | 14 | Fallback when the plan doesn't define one |
| `grace_days` | 7 | Grace period length |
| `currency` | `TRY` | Default currency |

The 14-day trial and 7-day grace defaults are working values pending confirmation.

## Tests

- Registration starts a `trialing` subscription with a `trial_started` event.
- Trial end → `grace` → `expired` at the correct times, with the menu online during grace and offline after.
- Cancellation keeps the subscription active until the period ends, then moves it to grace; revert works.
- Re-subscribing after expiry creates a new row; the partial unique index prevents two live subscriptions. *(SubscriptionLifecycleTest)*
- `access_until` is correct for each status; expiry takes effect while the cache is warm.
- The lifecycle command is idempotent and isolates per-tenant failures (worker and `sync`); a tenant's job never touches another tenant; deleted/suspended tenants are skipped, and a job whose tenant was suspended after dispatch fails without running. *(ProcessSubscriptionLifecycleTest)*
- Grace is anchored to the missed boundary; a late run never extends access; transitions clear the resolution cache after commit (not on rollback); `FeatureGate` follows transitions within the same request; expiry deletes no data.
- `/register?plan=`: an active public plan is used with its own trial days; inactive, hidden or unknown codes fall back to the default plan; pricing CTAs carry the plan code. *(RegistrationTest, PricingPageTest)*
- The dashboard widget and subscription page show grace (with its end date), cancellation and expired subscriptions (ended date, menu offline, data kept). *(DashboardTest, SubscriptionPageTest)*
- Payments *(tests/Feature/Billing)*: server-computed amounts incl. extra branches; eligibility (renewal window, plan change only without a paid period, hidden plans, owners only, tenant in context, attempt limit); provider error keeps a failed payment; callback applies trial → active from the trial end, active → renewed from the period end, grace + plan change, expired → new row; never twice; declined, wrong amount, wrong reference and pending/stale results change nothing; unknown tokens reveal nothing; no session cookie on the callback; webhook signature (valid, invalid, missing, mismatched) and its status never trusted; reconciliation and suspended tenants; reminders once per threshold, closest only, grace once, escaped names; billing profile validation (TCKN/VKN checksums), encryption and owner-only; receipt page and other tenants' payments (404); "pay now" at registration.
- Bank transfers *(BankTransferTest)*: IBAN rule; settings super-admin only and validated; a disabled method (or a transfer without an account) is refused on the server; a transfer never calls the provider and blocks a second payment for the same purpose; the page shows the account and filled-in instructions; "I have paid" mails the team without billing data; reported transfers can't be cancelled; owner-only and tenant-isolated (404); approval applies the payment once (trial days kept, receipt, audited, no context left behind); rejection changes nothing and shows the reason; staff only read; reconciliation leaves transfers alone; a shop order paid by transfer becomes paid on approval.
- `FeatureGate` handles unlimited, count limits, boolean features and missing rows; trialing / active / past_due / grace apply the plan, expired or no subscription allows no creation; a downgrade falls back to `classic` without deleting settings.
