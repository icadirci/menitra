# Setup Wizard ("Kafeni dijitale taşı")

> Requested 2026-12-08: businesses that are opening, or moving to digital, get one page that tells them which plan, add-on and devices they need, what works with Menitra, and lets them buy the recommended devices and an on-site installation from us.

## Decisions (2026-12-08)

- **No brand or model restriction.** Any device that meets the requirements works; the page says so explicitly. Buying the devices we recommend is only an advantage (tested, apps installed, a fair price — the goal is selling the apps, not margin — and one point of contact), never a requirement.
- **Devices are managed in `/admin`** (phase 2) as shop products with their stock state. Usually no stock is held but devices can always be supplied, so a product can be orderable while out of stock ("supplied on order", with a lead time).
- **On-site installation** is offered: free in the home province (Şanlıurfa), a fixed extra fee elsewhere (₺10.000). Province, both amounts and the switch are editable in `/admin` (shop settings, super admins).
- **Fiscal POS (yazarkasa POS / ÖKC)** is listed as separately required. Menitra receipts are information slips without fiscal value and there is no ÖKC integration yet; the wizard must never present one as integrated. When an integration ships, this section and the wizard change together.
- **Invoices** are issued manually once the company exists; no e-Arşiv integration (as for stands).

## Phases

| Phase | Content | State |
|---|---|---|
| **S1** | Public wizard page `/kurulum` ↔ `/en/setup`, compatibility requirements, on-site installation settings in `/admin`, "get a quote" prefilled into the contact form | built 2026-12-08 |
| **S2** | Devices as shop products (`kind`, `setup_role`, stock state), recommended with prices by the wizard, carried to registration (`?cart[…]`) and bought in `/app`; on-site installation as an order line priced from the delivery province | built 2026-12-08 |
| **S3** | Bundles (till set, kitchen set), per-product shipping, devices shipped already paired | built 2026-12-08 |

## S1: the page

Blade + Alpine only (`marketing/setup.blade.php`, logic in `resources/js/lib/setup-wizard.js`, registered as `Alpine.data('setupWizard')`). Everything runs in the browser; nothing is stored and nothing is submitted except the links it builds.

**Questions:** service mode (QR menu only — guests pay at the counter — or till and orders; the second only while the restaurant app add-on is public), branches, tables per branch, waiters per branch (shift), how orders reach the kitchen (screen, printer, both, no kitchen), which devices the business already has, and on-site installation (province).

**Result:**

1. **Package.** The cheapest public plan whose `max_locations` fits the branches and whose `max_tables` fits branches × tables (till tables are `location_tables`, so the limit applies to the restaurant app as well); with the add-on: branches and the extra waiter devices above the included ones (one till and one kitchen display per branch are included). Monthly amount, display only; the server prices everything again at registration.
2. **Devices by role** (the keys are the S2 `setup_role` values): `pos_pc`, `receipt_printer`, `kitchen_display`, `kitchen_printer`, `waiter_phone`, `qr_stand`, plus `fiscal_pos` (separately required, never sold or integrated). Each shows the quantity, the requirement, and either "you have it — check these requirements" or "supply it from us / any compatible brand".
3. **On-site installation** fee for the chosen province (from `ShopSetting`), or nothing when switched off.

**Links:** "start with this package" → `/register?plan=…&app=1&branches=…&pos=…&waiter=…&kitchen=…` (the existing pricing calculator hint, validated by `RestaurantAppSelection::fromQuery()`); "get a device and installation quote" → `/iletisim?subject=devices&message=…` (the summary, prefilled into the message field; visitor input, length-capped and rendered escaped, sent only when the visitor submits the form); "QR stands" → the stands page while the shop is open.

**Requirements shown** (must match what the apps really support): till and kitchen display — Windows 10/11 computer or touch POS terminal, the kitchen display in the till app's kitchen mode on its own computer; printers — 80 mm thermal printers installed in Windows (USB or network); waiter — the staff's own iOS or Android phones; internet — the apps keep working offline and sync later.

## S2: devices in the shop

**Products** (`shop_products`, `/admin`, super admins):

| Column | Meaning |
|---|---|
| `kind` | `ShopProductKind`: `qr_stand` (default, existing products) or `device`. Devices are never personalised (`is_personalized` forced false, CHECK) |
| `setup_role` | `SetupDeviceRole` (`pos_pc`, `receipt_printer`, `kitchen_display`, `kitchen_printer`, `waiter_phone`), devices only (CHECK). The wizard recommends the first device on sale per role (sort order) that can be ordered (`ShopCatalog::recommended()`); without a role a device is sold only in the shop |
| `stock_status` | `ShopStockStatus`: `in_stock` (stock taken on payment when `stock_quantity` is set), `on_order` (no stock held, always orderable up to `max_per_order`, "supplied on order · N business days" from `supply_days`; the stock count is ignored and never taken), `out_of_stock` (not orderable) |

**Where they appear:** `/app` shop grouped by kind (devices first) with the availability text; the marketing stands page and the registration stand list show QR stands only (`ShopCatalog::stands()`).

**Wizard → registration:** the result shows the recommended product, unit price and line total for every needed role the business doesn't own, each with a "buy from us" switch (default on), plus the one-off devices total. "Start free" adds `cart[public_id]=quantity` to the registration link. `ShopCatalog::selectionFromQuery()` keeps only products on sale with whole quantities, capped at what one order may contain; the registration form lists the picked devices (and prefills the stand quantity) as `stands[public_id]` inputs, which `ShopCart::seed()` already handles for any product (devices without a code, stands with the first QR code). Payment, delivery address and installation stay in `/app` after email verification.

**On-site installation:** offered at checkout (`ShopCheckout`, "I want on-site installation") when the cart holds a device and installation is switched on. `ShopCart::quote($province)` adds `ShopSetting::onsiteSetupFee()` for the delivery province; the summary and the total update live and `ShopCheckoutService::start(installation: true)` prices it again from the submitted address (refused with `shop_installation_unavailable` otherwise). Stored as `shop_orders.installation_amount` + `installation_province` (total CHECK includes it; the province is kept even when the fee is 0), sent to iyzico as a non-physical basket line, and shown in the order details, the receipt, the customer mail and `/admin` (badge, so fulfilment schedules the visit). The free-shipping threshold looks at the products only.

## S3: sets, shipping per product, pre-paired devices

**Sets** are device products with components (`shop_product_components`: `bundle_id`, `component_id`, `quantity` 1–100, at most `ShopProduct::MAX_COMPONENTS` = 10 lines, CHECK no self-reference). Components are other single devices only: no stands, no nested sets, written only through `ShopProduct::syncComponents()` (the `/admin` product form's repeater). A set has its own price, stock state and shipping; ordering it never touches its components' stock. `coveredRoles()` sums the components' `setup_role`s; `contentsText()` ("1 × Dokunmatik POS, 1 × Fiş yazıcısı") is snapshotted into `shop_order_items.contents` at checkout and shown in the cart, the panel shop, the order lines and the receipt.

**Wizard:** `ShopCatalog::bundles()` (sets on sale with at least one covered role) go to the page config. The purchase plan is greedy: a set is taken when every role it covers is still needed in at least its quantities (as many sets as fit, capped at its `max_per_order`), the remaining quantities are filled with the single recommended products (`recommended()` never returns a set). Each role row shows which set covers it; the summary lists the products to buy (image, contents, availability, line totals) and the "start free" link carries them as `cart[…]`.

**Shipping per product:** `shop_products.shipping_amount` (nullable, kuruş) is added per unit on top of the flat shipping (`ShopCart::quote()`: `shippingFor(subtotal)` + Σ per-unit × quantity), also above the free-shipping threshold — for heavy devices like a POS terminal.

**Pre-paired devices:** on a `paid` or `preparing` order that contains a device, a super admin creates a pairing code for the business in `/admin` (order → "Pair a device": branch of the order's tenant, role, name). `ShopOrderAdminService::pairDevice()` authorizes `ShopOrderPolicy::manage`, runs in the order's tenant context, finds the branch through the tenant scope and calls `DesktopPairingService::createCode()` without a membership, so the restaurant app add-on rules (`FeatureGate::ensureCanPairDevice()`) apply exactly as in `/app`. The code (10-minute TTL) is shown once in a persistent notification for entering on the device on the bench before shipping; the audit event `shop_order.device_paired` records order, branch and role, never the code.

**Product details:** every product the wizard can recommend (per role, the QR stand and the sets) has a server-rendered `<dialog>` on the page (gallery, price, availability, set contents, `descriptionHtml()`), opened from the role rows and the "what you buy from us" list.

**Signed-in visitors** can't register again (`/register` is guest-only), so the result's main button depends on the account: guests get the registration link; the owner of an active business gets "add the devices to my shop cart" → `/app/{tenant}/shop?cart[…]`, where the shop page lists the picked products and adds them only when the owner confirms (`Shop::addWizardCart()`, Livewire action, validated again by `ShopCatalog::selectionFromQuery()` and `ShopCart`); anyone else (staff, platform users) sees a note to sign out first. Guest-only routes send platform users without a business to `/admin` instead of a 403 in `/app`.

## Settings

`shop_settings` (single row, super admins, `ManageShopSettings`):

| Column | Default | Meaning |
|---|---|---|
| `onsite_setup_enabled` | true | Offer on-site installation in the wizard (and from S2 in the shop) |
| `onsite_setup_home_province` | `Şanlıurfa` | One of `TurkishProvinces::ALL` |
| `onsite_setup_home_amount` | 0 | Fee in the home province (kuruş, KDV included; 0 = free) |
| `onsite_setup_amount` | 1 000 000 | Fee in every other province (₺10.000) |

`ShopSetting::onsiteSetupFee(string $province): ?Money` gives the fee, null when switched off or the province is unknown.

Tests: `tests/Feature/Marketing/SetupPageTest.php`, `tests/Feature/Shop/DeviceShopTest.php`.
