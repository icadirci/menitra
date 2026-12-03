# Desktop API (Menitra Desktop)

Requested 2026-12-03. Menitra Desktop (`menitra-desktop`, Electron) is the point-of-sale app used by a branch's staff: floor plan, orders (adisyon), kitchen display, payments and reports. This document describes the API it talks to. The phase plan is in [../desktop-plan.md](../desktop-plan.md).

## Contents

- [Principles](#principles)
- [Device pairing and authentication](#device-pairing-and-authentication)
- [Routing and transport](#routing-and-transport)
- [Plan feature](#plan-feature)
- [Endpoints](#endpoints)
- [Errors](#errors)
- [Data model](#data-model)
- [Planned: catalog, staff, sales](#planned-catalog-staff-sales)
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
- **Plan:** creating a code and redeeming it both require `desktop_pos` (`FeatureGate::ensureCanCreate()`), so a downgrade between the two is caught.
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

## Plan feature

`PlanFeature::DesktopPos` (`desktop_pos`, boolean): Profesyonel and Çoklu Şube on, Başlangıç off (decided 2026-12-03). `isAvailable()` stays **false** until the desktop app is released (phase D8): not advertised, not editable in `/admin`, but seeded and enforced. `AuthenticateDesktopDevice` refuses requests with `403 feature_unavailable` when the live plan lacks it, except routes marked `desktop.device:any-plan` (session info, unpairing and, from D5, uploading sales operations), so a lapsed plan never loses sales data.

## Endpoints

| Method | Path | Auth | Phase | Purpose |
|---|---|---|---|---|
| POST | `/api/desktop/v1/pair` | pairing code | D1 | Redeem a code → device token |
| GET | `/api/desktop/v1/session` | device | D1 | Device, tenant, branch, plan state, server time |
| DELETE | `/api/desktop/v1/session` | device | D1 | Device unpairs itself (revokes its token) |
| GET | `/api/desktop/v1/catalog` | device | D3 | Branch catalog snapshot, `ETag` |
| POST | `/api/desktop/v1/staff-sessions` | device | D4 | Staff PIN → staff token |
| … | areas, tables, categories, items, staff, settings | device + manager staff | D4 | Management writes |
| POST | `/api/desktop/v1/operations` | device | D5 | Upload sales operations (idempotent) |
| GET | `/api/desktop/v1/feed?after=` | device | D6 | Applied operations since a sequence number |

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

Same `device`, `tenant`, `location` objects plus `"plan": {"desktop_pos": true}` and `"server_time": "2026-12-03T10:00:00Z"`.

## Errors

JSON `{"error": "<code>", "message": "<translated>"}` (validation errors keep Laravel's `{"message", "errors"}` shape with status 422).

| Status | `error` | When |
|---|---|---|
| 401 | `unauthenticated` | Missing, unknown or revoked token |
| 403 | `tenant_unavailable` | Tenant suspended or deleted |
| 403 | `location_unavailable` | Branch deleted (an inactive branch — menu hidden from guests — keeps working at the till) |
| 403 | `feature_unavailable` | Live plan lacks `desktop_pos` |
| 422 | `invalid_code` | Unusable pairing code |
| 429 | — | Throttled |

## Data model

| Table | Columns | Constraints |
|---|---|---|
| `desktop_pairing_codes` 🔒 | `location_id`, `role` (`DesktopDeviceRole`), `name` (≤ 64), `code_hash` (SHA-256 hex), `created_by_membership_id` nullable, `expires_at`, `used_at` nullable, `desktop_device_id` nullable | unique `code_hash`; unique (`tenant_id`, `id`); composite FKs to `locations` (cascade) and `tenant_user` (`ON DELETE SET NULL (created_by_membership_id)`) |
| `desktop_devices` 🔒 | `public_id` ulid, `location_id`, `name` (≤ 64), `role` (`DesktopDeviceRole`), `token_hash` (SHA-256 hex), `paired_by_membership_id` nullable, `app_version` nullable, `last_seen_at` nullable, `revoked_at` nullable | unique `token_hash`; unique `public_id`; unique (`tenant_id`, `id`); composite FK to `locations` (cascade) and `tenant_user` (set null) |

`DesktopDeviceRole`: `pos` (cash desk: everything), `waiter` (tables and orders), `kitchen` (kitchen display only). The role is chosen when the code is created and can be changed only by re-pairing; from D4 the server refuses management writes from non-`pos` devices.

## Planned: catalog, staff, sales

Phases D2–D6 in [../desktop-plan.md](../desktop-plan.md). Fixed so far:

- Money in kuruş everywhere in the API.
- Sales are an **operation log** (`pos_operations`, client ULIDs, server sequence `seq`), applied in order and idempotently; derived state lives in `pos_checks`, `pos_check_lines`, `pos_payments`, `pos_kitchen_tickets`. Other devices pull `feed?after={seq}`.
- Staff PINs are PBKDF2-SHA256 hashes with a per-staff salt, sent to paired devices so they can verify offline; a 4-digit PIN is weak by nature, so the hash never leaves authenticated devices and management writes additionally need a server-issued staff token.
- Sales records are never deleted automatically.

## Tests

`tests/Feature/Desktop/`:

- Pairing: owner/manager create codes, branch staff can't, a manager can't for an unassigned branch, plan without `desktop_pos` can't; a code works once, expires, unknown/used/expired/suspended codes give the same error; the token is stored only as a hash.
- Auth: missing/unknown/revoked token → 401; suspended tenant → 403 and no context; deleted branch → 403; lost feature → 403 except `any-plan` routes; a device only ever sees its own tenant; no session cookie is set; routes don't exist on tenant subdomains.
- Page: access by role, pairing action shows the code, revoke action.
