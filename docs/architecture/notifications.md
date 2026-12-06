# Staff notifications

Requested 2026-12-05. Tells staff, without them watching a screen, that a guest called a waiter or asked for the bill, and that an order is ready in the kitchen. Phases in [../notifications-plan.md](../notifications-plan.md). Guest side of waiter calls: [menu-system.md § Waiter calls](menu-system.md#waiter-calls). Devices and staff sessions: [desktop-api.md](desktop-api.md).

## Decisions (user, 2026-12-05)

- **Polling, no WebSockets.** Desktop, mobile (foreground) and `/app` poll every few seconds. No Reverb.
- **Push to phones through Firebase Cloud Messaging** (Android and iOS), because the waiter does not hold the phone all the time. Approved: Flutter packages `firebase_core` and `firebase_messaging`. The server sends through the FCM HTTP v1 API with Laravel's `Http` client and an in-house RS256 JWT (`openssl_sign`), **no Composer package**.
- **Waiter call recipients:** if a waiter is looking after the table, **only that waiter**; otherwise every waiter of the branch. **Managers always get waiter calls too** (extra control layer).
- **No claim/acknowledge step.** Someone in the room will see it; notifications simply expire.

## Events and recipients

| Type | Created when | Waiters | Managers |
|---|---|---|---|
| `waiter_call` | A guest taps "Garson çağır" on a table QR menu | The table's waiter, else all waiters of the branch | Yes |
| `bill_request` | A guest taps "Hesap" | Same as `waiter_call` | Yes |
| `order_ready` | The kitchen marks a ticket ready (sales operation, phase D5) | The check's waiter, else all waiters of the branch | No |

- **The table's waiter** is the `pos_staff` member who currently owns the open check of that table (`pos_checks.waiter_pos_staff_id`, set on `check.open` and changed by "take over"; phase D5). Until D5 exists the server knows no checks, so every call goes to all waiters of the branch.
- **Waiters** are active `pos_staff` with role `waiter` working at the branch (or at every branch). Cashiers get them too only when they are the check's waiter.
- **Managers** are (a) `pos_staff` with role `manager` at the branch, on their devices, and (b) web members of the tenant who reach the branch in `/app`: the owner and `manager` members assigned to it. `branch_staff` web members see the calls screen but get no pop-up.
- **Fallback:** if the chosen waiter has no live staff session on any device (see below), the notification goes to all waiters of the branch, so a call is never lost.

## Who is on which device

A notification is addressed to staff, delivered to devices. A device receives a staff member's notifications while that staff member has a **live staff session on it** (`pos_staff_sessions`: not revoked, not expired, 8 hours). Desktop and mobile therefore open a staff session (`POST /staff-sessions`) on every PIN sign-in while online, not only for management writes, and close it on sign-out. The local PIN lock after 5 minutes in the background does **not** end the session: the phone in the pocket keeps receiving pushes. **One person per device:** a new sign-in ends the device's other open sessions (`PosStaffSessionService::start`), so a phone handed to the next waiter stops getting the previous one's calls.

Broadcast notifications (all waiters of the branch) go to every `waiter` and `pos` device of the branch that has a live session of a waiter, plus managers as above. `kitchen` devices never receive notifications.

## Guest side (phase N1, built 2026-12-05)

- **Table token** (`TableToken`): `{code}.{expires}.{signature}`, HMAC-SHA256 (first 128 bits, base64url) with a key derived from `APP_KEY`, valid 4 hours (`config/waiter_calls.php`). Stateless, nothing stored. `QrCodeResolver` appends `#t={token}` to the redirect of a **table code** only while `WaiterCallService::isActive()` (switch on and `waiter_call` in the live plan; checked by `GuestWaiterCallService::tokenFor()` in the tenant's context). The fragment never reaches the server, so menu pages stay identical for every guest and publicly cacheable.
- **Button** (`components/menu/waiter-call`, in `layouts/menu`, so every theme and both page kinds): `menu.js` `waiterCall` moves the token from the fragment to `localStorage` (`menitra:table:{tenant root}`, until it expires) and removes it from the address bar; without a valid token the button never shows. A panel offers "Garson çağır" and "Hesabı iste".
- **Endpoint:** `POST /waiter-calls` relative to the business root: `menitra.com/m/{slug}/waiter-calls` (`menu.path.waiter-calls`) or `{slug}.menitra.com/waiter-calls` (`menu.subdomain.waiter-calls`); `menu.js` derives it from the page path. Like the menu pages: no `web` group, no session, cookies or CSRF; always JSON (`bootstrap/app.php`), `no-store`. Body `{"token", "reason": "waiter"|"bill"}` → `202 {"status": "sent"}`; `422 {"error": "table_token_invalid"}` for an invalid or expired token, a deactivated code or an inactive branch (the guest scans again); `404` while calls aren't offered or the tenant is offline; `429` over the IP limit.
- **Isolation:** the tenant comes from the URL; the code in the token is looked up through the tenant scope, so a token used on another business's URL finds nothing (`422`). The table and branch come from the stored code, never from the request.

## Data model

| Table | Columns | Notes |
|---|---|---|
| `waiter_calls` 🔒 | `location_id`, `location_table_id`, `reason` (`WaiterCallReason`: waiter, bill), `created_at` | History for the `/app` calls screen; pruned after 90 days. |
| `staff_notifications` 🔒 | `location_id`, `type` (`StaffNotificationType`), `location_table_id` nullable, `pos_staff_id` nullable (null = all waiters of the branch), `notify_managers` bool, `expires_at`, `created_at` | The `id` is the sequence devices poll after. Index (`tenant_id`, `location_id`, `id`); composite FKs to the branch, the table (same branch) and the staff member (cascade). `pos_check_id` / `pos_kitchen_ticket_id` come with N6. Display data (table name) is joined when read, never copied. Pruned after 2 days. |
| `desktop_devices` (added) | `push_token` nullable (≤ 4096, **globally unique**, hidden), `push_platform` nullable (android, ios), `push_token_updated_at` | Set by the device (`PUT /push-token`); cleared by `DELETE /push-token`, on unpairing and revocation, and when FCM answers 404 / `UNREGISTERED` / `SENDER_ID_MISMATCH`. Registering a token takes it away from any other device row first, also of another business (a reinstalled phone paired again), so pushes never reach the wrong business. |

All rows are written only by `StaffNotificationService` (`notifyWaiterCall()`, in `GuestWaiterCallService`'s transaction with the `waiter_calls` row) and by the sales operation that marks a kitchen ticket ready (D5). It runs in the caller's transaction and dispatches the push job **after commit**.

## Delivery

1. **Polling (desktop, mobile in the foreground):** `GET /api/desktop/v1/notifications?after={seq}` with the device token only (who is signed in on the device comes from its live staff sessions). Answers `{"last_seq", "notifications": [{"id", "type", "table": {"id", "name"}|null, "staff_id" (public id or null = everybody), "managers", "created_at", "expires_at"}]}`: at most 50 unexpired notifications of the device's branch with `id > after` that are meant for this device. The first call without `after` returns only `last_seq` (no backlog after a restart). Ids come from a sequence, so rows of the last 10 seconds are always sent again (a late commit can add a smaller id); devices drop ids they already have. `kitchen` devices get `403 device_forbidden`. Interval: 3 seconds on desktop, 5 seconds on mobile in the foreground. Not an `any-plan` route: it follows `desktop_pos` like the rest.
2. **Push (phones, phase N3):** `PUT /api/desktop/v1/push-token` `{"token", "platform": "android"|"ios"}` → `204` registers the device's FCM token; `DELETE` → `204` removes it; `kitchen` devices get `403 device_forbidden`. `StaffNotificationService` dispatches `SendStaffPush` after commit (queued, tenant context per [tenancy.md](tenancy.md), not retried). It sends one FCM message to each `waiter`/`pos` device of the branch with a token (for a named waiter: only devices where that waiter, or with `notify_managers` a manager, has a live session; `pushTargets()`): `notification` (title = table name, body "Garson çağırıyor" / "Hesap istiyor" / "Siparişi hazır" in the tenant's default language) plus `data` (`type`, `seq`); Android channel `staff_calls`, high priority, TTL until expiry; iOS `apns-priority: 10`, `sound: default`, `apns-expiration`. `FcmClient` (no SDK): service account JWT (RS256, `openssl_sign`) → OAuth access token cached 50 minutes (`fcm:access-token`) → `POST https://fcm.googleapis.com/v1/projects/{id}/messages:send`. Credentials: `FIREBASE_PROJECT_ID`, `FIREBASE_CREDENTIALS` (path to the service account JSON, outside the repository); without them push is skipped (logged once a day) and devices still poll. An expired notification is never pushed. Failures are logged with status codes only, never tokens.
3. **Desktop (phase N4, built 2026-12-06):** Menitra Desktop polls in the **main process** (`src/main/notifications.ts`, keeps running while minimized) every 3 seconds, backing off up to 30 seconds after failures; kitchen displays and unpaired installs don't poll. Each new notification shows a silent Electron `Notification` (title = table name, click focuses the window), flashes the taskbar button while the window isn't focused, and counts as a badge (Windows: a red overlay dot on the taskbar button; macOS/Linux: `app.setBadgeCount`). The renderer gets the open list over IPC (`notify:update`; the token and URLs never reach it): a two-tone sound (WebAudio, the same on every system), a toast and a bell in the top bar listing open calls. Without a claim step a call stays in the list until it expires; "Tamam" removes it on that computer only. Every PIN sign-in opens a staff session while online (all roles, not only managers); the lock closes it. No FCM on desktop.
4. **Mobile (phase N5, built 2026-12-06):** Menitra Mobil polls every 5 seconds in the foreground (and right after a push, a sign-in or a resume); new calls become notices of kind `call` on the Bildirimler screen (filter "Çağrılar", "Masaya git" when the table has an open check) with a double vibration, the system alert sound and a snackbar. Firebase is configured from `--dart-define` values (no `google-services.json` / `GoogleService-Info.plist` in the repository); without them push stays off and polling still works. The token is sent with `PUT /push-token` after pairing, on start, on resume when it changed and on `onTokenRefresh`. Android: channel `staff_calls` (high importance, created natively in `MainActivity.kt`, also the default channel), `POST_NOTIFICATIONS` asked on Android 13+. iOS: `aps-environment` entitlement, `remote-notification` background mode, deployment target 15.0 (Firebase); the APNs key is uploaded to the Firebase project. Tapping a push opens the Bildirim tab. The app uses `getToken` (registration token, what `FcmClient` sends to), not firebase_messaging 17's `register()` (installation ids), until the server is tested with those.
4. **`/app` (web):** the "Garson çağrıları" page (`WaiterCalls`, every member, calls of their own branches, `->poll('5s')`). On every `/app` page a render hook adds `WaiterCallAlerts` (Livewire) for owners and managers while calls are active: it polls every 5 seconds (keep-alive, also in a background tab) for `waiter_calls` of the member's branches newer than the last one it saw (`#[Locked]`), shows a Filament notification and asks the page script for a WebAudio tone (unlocked by the first click on the page) and a browser `Notification` while the tab is hidden; the page's "Tarayıcı bildirimlerini aç" button asks for that permission. No `notifications` table: nothing is stored per user.

The device marks notifications read **locally**; nothing is sent back.

## Rules

- Throttle and dedupe guest calls: 10 calls per minute per IP (`throttle:waiter-call`); a repeat for the same table and reason inside 60 seconds is answered as sent but neither recorded nor notified again (`MenuCacheKeys::waiterCallRepeat`).
- `expires_at` = 15 minutes for calls, 30 minutes for `order_ready`; expired rows are never delivered or pushed.
- Push payloads carry the table name and the type only: no guest data, no amounts, no staff names.
- Never log push tokens or the service account; Sentry scrubbing covers `push_token`.
- Plan: calls need `waiter_call` (`WaiterCallService::isActive()`); device delivery needs `desktop_pos`. A tenant without `desktop_pos` still sees calls in `/app`.
