# Desktop API (Menitra Desktop)

Requested 2026-12-03. Menitra Desktop (`menitra-desktop`, Electron) is the point-of-sale app used by a branch's staff: floor plan, orders (adisyon), kitchen display, payments and reports. This document describes the API it talks to. The phase plan is in [../desktop-plan.md](../desktop-plan.md).

## Contents

- [Principles](#principles)
- [Device pairing and authentication](#device-pairing-and-authentication)
- [Routing and transport](#routing-and-transport)
- [Restaurant app add-on](#restaurant-app-add-on)
- [Endpoints](#endpoints)
- [Errors](#errors)
- [Catalog](#catalog)
- [Staff sessions](#staff-sessions)
- [Management writes](#management-writes)
- [Data model](#data-model)
- [Sales](#sales)
- [Tests](#tests)

## Principles

- **Offline first.** The desktop keeps a local copy of the branch's catalog (menu, tables, staff, settings) and keeps selling without a connection. Sales operations queue on the device and are uploaded idempotently; management writes (menu, tables, staff) need a connection so the server validates them and enforces plan limits.
- **The device is the principal.** A paired device belongs to exactly one tenant and one branch (`location_id`). Every request is authenticated by the device token; the tenant comes from the stored device row, never from the request. Staff (`pos_staff`, phase D2) act *on* a device; they are not web users and never reach `/app`.
- **Same services as the panel.** API controllers are thin and call the services `/app` uses (`LocationTableService`, `MenuContentService`, `StockService`, …). There is no desktop-specific business rule for shared data.
- **No new dependencies.** Token auth is built in-house (hash lookup), not Sanctum/Passport. Live updates use polling, not WebSockets.

## Device pairing and authentication

```
/app → Branches → Desktop devices → "Pair a device" (branch, role, name)
   └─ DesktopPairingService::createCode()  → 8-char code shown once (XXXX-XXXX), valid 10 min, single use

Desktop → POST /api/desktop/v1/pair {code}
   └─ DesktopPairingCodeResolver (scope bypass: the code identifies the tenant)
   └─ DesktopPairingService::pair()  → desktop_devices row + device token (shown once)

Desktop → Authorization: Bearer mdt_…  → AuthenticateDesktopDevice
   └─ DesktopDeviceResolver (scope bypass: the token identifies the tenant)
   └─ TenantContext::set(tenant) → branch loaded through the tenant scope
```

- **Pairing code:** 8 random Crockford base32 characters (40 bits), displayed as `XXXX-XXXX`, normalised like QR codes (case-insensitive, `I`/`L` → `1`, `O` → `0`, `U` → `V`, dashes and spaces ignored). Stored only as SHA-256 (`code_hash`, unique). Valid `desktop.pairing_code_ttl` minutes (10), single use (`used_at`). Creating a new code for the same branch doesn't revoke older open codes; they expire.
- **Who pairs:** owners for every branch, managers for their assigned branches (`LocationPolicy::manageDesktopDevices`, the same rule as `update`). Branch staff can't. Checked in the page's `canAccess()`, in the action and again in the service (the branch is re-resolved through the tenant scope).
- **Add-on and limits:** creating a code and redeeming it both go through `FeatureGate::ensureCanPairDevice()` (see [Restaurant app add-on](#restaurant-app-add-on)), so a change between the two is caught. An open code reserves its device's place; at redemption only paired devices count.
- **Device token:** `mdt_` + 48 random characters (≥ 32 bytes of entropy), returned once by `/pair`, stored only as SHA-256 (`token_hash`, unique). On the desktop it lives in the main process, encrypted with the OS keychain (Electron `safeStorage`); the renderer never sees it.
- **Unusable codes** (unknown, used, expired, tenant suspended or deleted, branch deleted) all return the same `422 invalid_code`, so a probe learns nothing about the tenant.
- **Revocation:** from `/app` (owner, branch manager) or by the device itself (`DELETE /session`). A revoked token gets `401` immediately. Revocation is a timestamp (`revoked_at`); rows are kept for the audit trail.
- **Suspended tenant / deleted branch:** `403 tenant_unavailable` / `403 location_unavailable`; the context is never set for a suspended tenant.
- **`last_seen_at`** is updated at most once per minute with a conditional query (no model events). `app_version` comes from the `X-Menitra-Desktop` header (validated `^\d+\.\d+\.\d+$`).

## Routing and transport

- `routes/desktop.php`, registered in `bootstrap/app.php` **without the `web` group** (no session, cookies or CSRF; the token is a header, so CSRF does not apply). Central domain only, prefix `/api/desktop/v1`, names `desktop.*`.
- Every response is JSON (`ForceJsonResponse` sets `Accept: application/json`), `Cache-Control: no-store`.
- Throttling: `throttle:desktop-pair` (10/min per IP) on `/pair`; `throttle:desktop` (300/min per device) on authenticated routes.
- The `Authorization` header is not in Sentry's header allow-list (`config/sentry.php`), and no secret is ever in a URL path.
- Versioning: breaking changes get `/v2`; the desktop sends its version and the server may answer `426 upgrade_required` (phase D8).

## Restaurant app add-on

**Since 2026-12-07** the desktop and mobile apps come with the restaurant app add-on of the subscription ([subscriptions.md § Restaurant app add-on](subscriptions.md#restaurant-app-add-on)); the former `desktop_pos` plan feature (Profesyonel + Çoklu Şube) was removed with its `plan_limits` rows.

- **API access** (`AuthenticateDesktopDevice`): the live subscription (trialing, active, past due, grace) has the add-on, else `403 feature_unavailable`; the device is not suspended, else `403 device_suspended`. Routes marked `desktop.device:any-plan` (session info, unpairing, uploading sales operations and the feed) skip both checks, so a lapsed subscription or a suspended device never loses sales data.
- **Pairing** (`FeatureGate::ensureCanPairDevice()`): the add-on outside grace; during the trial any number of devices in any branch; afterwards only in covered branches (`subscription_restaurant_app_locations`) and per role at most included-per-branch × branches + extras (in-service devices + open codes). In `/app` a refusal is a form message (`desktop.pairing_refused.*`); `/pair` answers `403 feature_unavailable` or `403 device_limit` with `role` and `limit`.
- **Suspension** (`DeviceAllowanceService`, after every subscription change and covered-branch choice): devices outside the covered branches and over a role's limit get `suspended_at`; devices already in service are kept first, then the most recently seen. Devices that fit again (more devices, another branch choice, back in the trial) are resumed. The owner (or a branch manager) swaps on the devices page ("resume" suspends a device of the same role instead). The checkout page lists the devices a payment would suspend before paying.

## Endpoints

| Method | Path | Auth | Phase | Purpose |
|---|---|---|---|---|
| POST | `/api/desktop/v1/pair` | pairing code | D1 | Redeem a code → device token |
| GET | `/api/desktop/v1/session` | device | D1 | Device, tenant, branch, plan state, server time |
| DELETE | `/api/desktop/v1/session` | device | D1 | Device unpairs itself (revokes its token) |
| GET | `/api/desktop/v1/catalog` | device | D3 | Branch catalog snapshot, `ETag` |
| POST | `/api/desktop/v1/staff-sessions` | device | D4 | Staff PIN → staff token |
| DELETE | `/api/desktop/v1/staff-sessions` | device (+ `X-Staff-Token`) | D4 | Staff sign-out |
| POST, PATCH, DELETE | `/areas`, `/areas/{id}` | till + manager | D4 | Dining areas |
| POST, PATCH, DELETE, PUT | `/tables`, `/tables/{id}`, `/tables/layout` | till + manager | D4 | Tables and floor plan |
| POST, PATCH, DELETE, PUT | `/categories`, `/categories/{id}`, `/categories/order` | till + manager | D4 | Categories |
| POST, PUT, DELETE | `/items`, `/items/{public_id}`, `/items/{public_id}/sold-out` | till + manager | D4 | Items, variants, sold-out |
| POST, PATCH, DELETE, PUT | `/staff`, `/staff/{public_id}`, `/staff/{public_id}/pin` | till + manager | D4 | Staff of the branch |
| PATCH | `/pos-settings` | till + manager | D4 | Receipt details, service charge |
| POST | `/api/desktop/v1/operations` | device (any plan) | D5 | Upload sales operations (idempotent) |
| PUT, DELETE | `/api/desktop/v1/push-token` | device (not kitchen) | N3 | The phone's FCM token: [notifications.md](notifications.md#delivery) |
| GET | `/api/desktop/v1/notifications?after=` | device (not kitchen) | N2 | Staff notifications (waiter calls, bill requests): [notifications.md](notifications.md#delivery) |
| GET | `/api/desktop/v1/feed?after=` | device (any plan) | D6 | Checks changed since a sequence number |

### `POST /pair`

Request `{"code": "ABCD-EFGH"}`, header `X-Menitra-Desktop: 0.1.0`. Response `201`:

```json
{
  "token": "mdt_…",
  "device": {"id": "01J…", "name": "Kasa 1", "role": "pos"},
  "tenant": {"name": "Deniz Kafe", "slug": "deniz-kafe", "currency": "TRY", "locale": "tr"},
  "location": {"id": 12, "name": "Merkez", "timezone": "Europe/Istanbul"}
}
```

### `GET /session`

Same `device`, `tenant`, `location` objects plus `"server_time": "2026-12-03T10:00:00Z"` and:

```json
"restaurant_app": {
  "active": true,
  "unlimited": false,
  "device_suspended": false,
  "limits": {"pos": 2, "waiter": 3, "kitchen": 1},
  "usage": {"pos": 1, "waiter": 3, "kitchen": 0}
},
"plan": {"desktop_pos": true}
```

`limits` are `null` during the trial (unlimited); `usage` counts devices in service. `plan.desktop_pos` is kept for older app versions and equals `restaurant_app.active`.

## Errors

JSON `{"error": "<code>", "message": "<translated>"}` (validation errors keep Laravel's `{"message", "errors"}` shape with status 422).

| Status | `error` | When |
|---|---|---|
| 401 | `unauthenticated` | Missing, unknown or revoked token |
| 403 | `tenant_unavailable` | Tenant suspended or deleted |
| 403 | `location_unavailable` | Branch deleted (an inactive branch — menu hidden from guests — keeps working at the till) |
| 403 | `feature_unavailable` | No restaurant app add-on in the live subscription (or it ended); at `/pair` also grace or an uncovered branch |
| 403 | `device_limit` | `/pair`: the role's device limit is reached; extra fields `role` (`pos`/`waiter`/`kitchen`) and `limit` |
| 403 | `device_suspended` | The device is over the add-on's limits or outside its branches (`any-plan` routes still work) |
| 422 | `invalid_code` | Unusable pairing code |
| 422 | `invalid_pin` | Wrong PIN, or unknown / inactive / other branch's staff (same answer) |
| 429 | `pin_locked` | 5 wrong PINs for this staff member: locked for 2 minutes |
| 401 | `staff_unauthenticated` | Management write without a usable staff session of this device |
| 403 | `staff_forbidden` | Signed-in staff member is not a manager |
| 403 | `device_forbidden` | Management write from a `waiter` or `kitchen` device |
| 404 | `not_found` | Record not at this branch (or of another tenant) |
| 403 | `menu_shared` | A branch-only manager changing a menu other branches use too |
| 422 | `pos_menu_missing` | New category, but no POS menu chosen on the web |
| 422 | `staff_self` | A manager deleting, deactivating or demoting themselves |
| 422 | `plan_limit` | A plan limit (e.g. `max_tables`) |
| 429 | — | Throttled |

## Catalog

`GET /catalog` (phase D3, needs the restaurant app add-on) returns the device's branch in one JSON document, built by `DesktopCatalog` through the tenant scope in a fixed number of queries. Names are in the tenant's default language, money in kuruş, VAT in percent.

```json
{
  "business": {"name": "Deniz Kafe", "currency": "TRY", "locale": "tr"},
  "location": {"id": 12, "name": "Merkez", "address": "…", "phone": "…", "timezone": "Europe/Istanbul"},
  "pos": {"tax_office": "Kadıköy", "tax_number": "…", "receipt_footer": "…", "service_charge_percent": 0,
          "can_add_categories": true, "vat_rates": [1, 10, 20], "default_vat_rate": 10},
  "areas": [{"id": 3, "name": "Salon", "sort_order": 0}],
  "tables": [{"id": 41, "area_id": 3, "name": "1", "capacity": 4, "x": 40, "y": 60, "width": 120, "sort_order": 0}],
  "staff": [{"id": "01J…", "name": "Ayşe", "role": "manager",
             "pin": {"algorithm": "pbkdf2-sha256", "hash": "<64 hex>", "salt": "<32 hex>", "iterations": 100000}}],
  "menus": [{"id": 5, "name": "Akşam", "active": true}],
  "categories": [{"id": 9, "menu_id": 5, "name": "Izgaralar", "station": "grill", "vat_rate": 10, "visible": true, "sort_order": 0}],
  "items": [{"id": "01J…", "category_id": 9, "name": "Adana", "price": 45000, "vat_rate": 10, "vat_rate_override": null,
             "visible": true, "available": true, "sold_out": false, "sold_out_until": null, "sort_order": 0,
             "variants": [{"id": "01J…", "name": "Porsiyon", "price": 45000, "default": true, "available": true}]}]
}
```

- **Menus:** every menu attached to the branch (`active` is the pivot flag); hidden categories and items are included with `visible: false`, since the till may still sell them. Items of other branches' menus never appear.
- **VAT:** categories carry a rate (default 10); an item may override it (`vat_rate_override`, null = category). `vat_rate` on the item is the effective rate. Allowed rates: `config/desktop.php` `vat_rates` (Turkish KDV 1 / 10 / 20; decided 2026-12-04, editable per category and item by the business).
- **Staff:** active `pos_staff` of this branch plus those working at every branch. The PIN is PBKDF2-SHA256: password = the 4 digits, salt = the 32-character hex string taken as UTF-8 bytes, 32-byte output as hex. Devices verify offline with WebCrypto.
- **`can_add_categories`:** true only when the branch's POS settings name a menu for categories created on the desktop (`pos_menu_id`, chosen in `/app`, decided 2026-12-04).
- **Caching:** none on the server. `ETag` is the quoted SHA-256 of the response body; a matching `If-None-Match` answers `304` with no body. Devices poll every 30–60 seconds. The payload holds no timestamps of its own, so the ETag changes only when the data does.

## Staff sessions

Phase D4. `POST /staff-sessions` with `{"staff_id": "<public id>", "pin": "1234"}` on an authenticated device answers `201 {"token": "mst_…", "expires_at": "…", "staff": {"id", "name", "role"}}`. The staff member must be active and work at the device's branch (or at every branch). Wrong PINs are counted per staff member (5, then a 2-minute lock, `config/desktop.php`); unknown, inactive and other branches' staff get the same `invalid_pin`. The token is stored only as a SHA-256 hash in `pos_staff_sessions`, is bound to the device and lasts 8 hours. Any role can sign in (sessions also route notifications to the device, [notifications.md](notifications.md#who-is-on-which-device)); management writes still need a manager. A new sign-in ends the device's other open sessions. It ends on `DELETE /staff-sessions`, on a PIN change, on deactivation, and with its device (a revoked device fails authentication first). The desktop keeps it in memory only.

## Management writes

Phase D4. Header `X-Staff-Token` next to the device token; `AuthenticatePosStaff` requires a till (`pos`) device and a manager. Every write goes through the same services as `/app` (`LocationAreaService`, `LocationTableService` with QR codes and `max_tables`, `MenuContentService`, `StockService`, `PosStaffService`, `LocationPosSettingsService`); records are looked up through the tenant scope **and** the device's branch, anything else is `404 not_found`. Creates answer `201 {"id": …}`, updates `200 {"id": …}`, deletes and bulk updates `204`. The desktop then re-reads the catalog.

- **Fields** (desktop names): tables `name`, `area_id`, `capacity`, `x`, `y`, `width`; layout `{"tables": [{"id", "x", "y", "width"?, "area_id"?}]}`; categories `name`, `station`, `vat_rate`, `visible`; order `{"ids": [...]}`; items (whole item, `PUT`) `category_id`, `name`, `price` (kuruş or null), `vat_rate` (null = category), `visible`, `variants: [{"id"?, "name", "price", "default"}]`; sold-out `{"sold_out": bool}`; staff `name`, `role`, `active`, `pin` (create only; `PUT /staff/{id}/pin` afterwards); POS settings `tax_office`, `tax_number`, `receipt_footer`, `service_charge_percent`.
- **Menus** (`DesktopMenuWriter`, mirrors `MenuPolicy` for web managers): the menu must be attached to the branch; a manager who works only at this branch can't change a menu other branches also use (`menu_shared`); staff working at every branch can. New categories go to the POS menu chosen on the web. Names are written in the tenant's default language; the other fields of that translation (description) and other languages are kept. Variants: listed ones are updated (matched by id) or created, available ones missing from the list are deleted, unavailable ones (never sent to devices) stay.
- **Staff:** only staff of this branch; "every branch" staff are owner-only on the web. New staff work at this branch. A manager can't delete, deactivate or demote themselves.
- **Not from the desktop:** the POS menu choice, business name, branch name, address and phone (web only).
- **Tables with sales:** deleting a table is allowed until sales data exists (D5 adds the check).

## Data model

| Table | Columns | Constraints |
|---|---|---|
| `desktop_pairing_codes` 🔒 | `location_id`, `role` (`DesktopDeviceRole`), `name` (≤ 64), `code_hash` (SHA-256 hex), `created_by_membership_id` nullable, `expires_at`, `used_at` nullable, `desktop_device_id` nullable | unique `code_hash`; unique (`tenant_id`, `id`); composite FKs to `locations` (cascade) and `tenant_user` (`ON DELETE SET NULL (created_by_membership_id)`) |
| `desktop_devices` 🔒 | `public_id` ulid, `location_id`, `name` (≤ 64), `role` (`DesktopDeviceRole`), `token_hash` (SHA-256 hex), `paired_by_membership_id` nullable, `app_version` nullable, `last_seen_at` nullable, `revoked_at` nullable, `suspended_at` nullable (over the paid restaurant app limit; kept, refused except `any-plan` routes) | unique `token_hash`; unique `public_id`; unique (`tenant_id`, `id`); composite FK to `locations` (cascade) and `tenant_user` (set null) |

`DesktopDeviceRole`: `pos` (cash desk: everything), `waiter` (tables and orders), `kitchen` (kitchen display only). The role is chosen when the code is created and can be changed only by re-pairing; from D4 the server refuses management writes from non-`pos` devices.

POS master data (phase D2, migration `2026_12_04_100000_create_pos_master_data`):

| Table | Columns | Constraints |
|---|---|---|
| `location_areas` 🔒 | `location_id`, `name` (≤ 64), `sort_order` | unique (`tenant_id`, `location_id`, `name`), (`tenant_id`, `location_id`, `id`), (`tenant_id`, `id`); composite FK to `locations` (cascade) |
| `location_tables` (added) | `location_area_id` nullable, `capacity` (1–99, default 4), `pos_x`, `pos_y` (0–10000), `pos_width` (40–1000) | FK (`tenant_id`, `location_id`, `location_area_id`) → `location_areas` (same branch), `ON DELETE SET NULL (location_area_id)` |
| `menu_categories` (added) | `kitchen_station` (`KitchenStation`: hot, cold, grill, bar; default hot), `vat_rate` (default 10) | checks |
| `menu_items` (added) | `vat_rate` nullable (null = category) | check 0–100 |
| `pos_staff` 🔒 | `public_id` ulid, `location_id` nullable (null = every branch), `name` (≤ 64), `role` (`PosStaffRole`: manager, cashier, waiter, kitchen), `pin_hash` char(64), `pin_salt` char(32), `pin_iterations`, `is_active`, `sort_order` | composite FK to `locations` (cascade); PIN fields hidden from serialization |
| `location_pos_settings` 🔒 | `location_id` (unique per tenant), `pos_menu_id` nullable, `tax_office`, `tax_number` (encrypted, hidden), `receipt_footer` (≤ 200), `service_charge_percent` (0–25), `check_number_reset_hour` (0–23, default 5) | FK (`tenant_id`, `pos_menu_id`) → `menus`, `ON DELETE SET NULL (pos_menu_id)`; the menu must be attached to the branch (`LocationPosSettingsService`) |

`pos_staff_sessions` 🔒 (phase D4): `desktop_device_id`, `pos_staff_id`, `token_hash` (SHA-256 hex, unique), `expires_at`, `revoked_at` nullable; composite FKs to `desktop_devices` and `pos_staff` (cascade).

Written only through `LocationAreaService`, `LocationTableService`, `MenuContentService`, `PosStaffService` and `LocationPosSettingsService`; `/app` pages: branch edit (areas, tables, POS settings action), category and item forms (station, VAT), "POS personeli" (`ManagePosStaff`, `PosStaffPolicy`: owners everyone, managers only staff of their own branches; "every branch" staff are owner-only).

## Sales

Phases D5–D6 (built 2026-12-06, requested after "an order from the phone never reached the kitchen screen"). Waiter phones, tills and kitchen displays of a branch share checks through the server; each device keeps working offline and uploads later.

- **Operation log.** Devices upload what happened, in order: `POST /operations` `{"operations": [{"id": ULID, "type", "at": ISO, "staff_id": public id|null, "payload": {...}}]}` (at most 200) → `{"results": [{"id", "status": "applied"|"rejected", "error"}], "last_seq"}`. `PosOperationService` locks the branch's `pos_location_sync` row for the whole upload, so uploads of a branch apply one after another and sequence numbers commit in order. Each operation runs in a savepoint: a rejected one changes nothing, is logged with its error code and the rest of the batch goes on. An id already stored answers its first result (idempotent). Both routes are `any-plan`: sales data is never lost to a lapsed subscription.
- **Types** (payload keys; money in kuruş; ids are the client's ULIDs): `check.open` (`check_id`, `kind` dine/take/delivery, `table_id` — required for dine —, `local_no`, `guests`, `service_percent`, `discount_percent`, `customer`, `phone`, `note`, `waiter_id`), `check.update` (any of `guests`, `waiter_id`, `service_percent`, `discount_percent`, `customer`, `phone`, `note`, `kind`), `check.move` (`table_id`), `check.merge` (`into_check_id`, `from_check_id`: lines, payments, voids and tickets move; the other check is cancelled with reason `merged`), `check.cancel` (`reason`; refused with payments), `check.close`, `line.add` (`line_id`, `item_id`, `variant_id`, `name`, `option`, `unit_price`, `qty`, `vat_rate`, `note`, `station`), `line.update` (`qty` not below what was sent, `note` only before sending), `line.remove` (unsent lines only), `line.void` (`qty`, `reason`), `payment.add` (`payment_id`, `method` cash/card/meal, `amount`, `tendered`), `payment.remove`, `kitchen.send` (`ticket_id`, `items: [{line_id, qty}]`, `note`), `ticket.status` (`ticket_id`, `status` new/prep/ready/done; the kitchen may step back), `ticket.served` (= done, from the waiter). A `kitchen` device may only send `ticket.*`.
- **Errors:** `invalid`, `check_exists`, `check_unknown`, `check_closed`, `check_has_payments`, `table_unknown`, `line_exists`, `line_unknown`, `line_sent`, `line_qty`, `payment_exists`, `payment_unknown`, `ticket_exists`, `ticket_unknown`, `device_forbidden`, `server_error`. Devices drop answered operations and read the server's state again.
- **Lenient on purpose:** prices, names and VAT are taken from the device and stored as sold (the catalog may have changed since); unknown staff ids (deleted staff, the sample restaurant) are stored as nobody; two checks may be open on one table (devices show the oldest; merge fixes it). Client times further than 5 minutes ahead become the server time.
- **Feed.** `GET /feed?after={seq}` → `{"last_seq", "more", "checks": [...]}`: every check of the branch whose `seq` is above `after`, each in full (lines, payments, voids, kitchen tickets with items; the customer phone decrypted for the branch's devices), at most 100 per answer (`more`). Without `after`: open checks and those closed in the last 12 hours. The branch sequence is read before the checks and only checks up to it are sent, so continuing from `last_seq` never skips a change. Devices replace their copy of each check, except checks with operations still waiting on that device. Polling: kitchen displays every 2 s, other devices every 5 s, and right after their own operations.
- **Check numbers** come from the branch counter (`pos_location_sync.next_check_number`) and **start again at 1 every business day** (user decision 2026-12-07). The day changes at the branch's reset hour (`location_pos_settings.check_number_reset_hour`, 0–23, default 05:00, in the branch's time zone; chosen in `/app` → Şubeler → Kasa ayarları), not at midnight, because places open late keep counting past 00:00. `LocationPosSettingsService::numberDay()`; the day is taken when the server receives `check.open` (a check uploaded late gets a number of the current day). A check is identified by `number_day` + `number`; the feed sends both. Devices show their temporary number until the feed brings the server's.
- **Order ready** (notifications N6): `ticket.status` → ready creates an `order_ready` notification for the check's waiter (else every waiter of the branch) in the upload's transaction; while the ticket stays ready on an open check, a reminder follows every 3 minutes, at most 3 times (sent from the feed requests, which the kitchen display makes every 2 s; a conditional update lets only one poll send each). A waiter call also goes to the waiter of the table's open check.
- **Retention:** kept indefinitely (decided 2026-12-04). The customer phone is stored only encrypted on the check; the operation log keeps `***` in its place.

| Table | Notes |
|---|---|
| `pos_location_sync` 🔒 | one row per branch: `seq`, `next_check_number`, `number_day`; locked per upload |
| `pos_checks` 🔒 | `public_id` (client ULID, unique per tenant), `number` + `number_day` (unique per branch and day), `kind`, `location_table_id` (composite FK, set null), `status`, `guests`, `waiter_pos_staff_id`, `customer_name`, `customer_phone` (encrypted, hidden), `note`, `discount_percent`, `service_percent`, `total` (kuruş, recomputed), `opened_at`, `closed_at`, opened/closed by, `cancel_reason`, `seq` |
| `pos_check_lines`, `pos_check_voids`, `pos_payments` 🔒 | children of the check (composite FKs); catalog ids kept as text so a deleted item never changes a sale |
| `pos_kitchen_tickets` 🔒 + `pos_kitchen_ticket_items` | `status` new/prep/ready/done, `sent_at`, `ready_at`, `done_at`, `reminders_sent`, `reminded_at` |
| `pos_operations` 🔒 | the log: `public_id`, device, staff, `type`, `payload` (jsonb), `occurred_at`, `status`, `error`, `seq` |

## Tests

`tests/Feature/Desktop/`:

- Pairing: owner/manager create codes, branch staff can't, a manager can't for an unassigned branch, a subscription without the restaurant app add-on can't; a code works once, expires, unknown/used/expired/suspended codes give the same error; the token is stored only as a hash.
- Auth: missing/unknown/revoked token → 401; suspended tenant → 403 and no context; deleted branch → 403; lost feature → 403 except `any-plan` routes; a device only ever sees its own tenant; no session cookie is set; routes don't exist on tenant subdomains.
- Page: access by role, pairing action shows the code, revoke action.
- Master data (`PosMasterDataTest`): VAT and station validation, areas and layout (same-branch only), PIN hashing and confirmation, POS settings menu must be attached, staff page by role, cross-tenant refusals.
- Staff sessions (`StaffSessionTest`): hashed token, lock after wrong PINs, same answer for unknown/inactive/other-branch staff, manager + till device required, token bound to its device, sign-out / PIN change / deactivation / expiry / device revoke end it, every-branch staff.
- Management writes (`DesktopManagementTest`): areas and tables of the branch (QR code, layout), other branches' records 404, `max_tables` as `plan_limit`, new categories to the POS menu, items with variants keeping the description, sold-out per branch, shared menus, other tenants never reached, staff rules incl. self-protection, POS settings without the POS menu.
- Sales (`SalesSyncTest`): an order from a phone reaches the kitchen feed, idempotent uploads, rejected operations change nothing, kitchen-only ticket changes, order ready to the check's waiter and three reminders, waiter calls to the table's waiter, encrypted phone (also not in the log), other tenants never reached, any plan, move/merge, payment removal and kind changes.
- Catalog (`DesktopCatalogTest`): content, VAT and stations, floor plan, staff and settings, 304/ETag, tenant isolation, plan feature, query budget.
