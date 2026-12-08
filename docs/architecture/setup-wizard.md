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
| **S2** | Devices as shop products (`kind`, `setup_role`, stock state, per-product shipping), bought from the wizard and from `/app`; on-site installation as a shop line (province from the delivery address) | planned |
| **S3** | `/register?setup=…` carries plan, add-on and device cart in one step; bundles (till set, kitchen set); devices shipped already paired | planned |

## S1: the page

Blade + Alpine only (`marketing/setup.blade.php`, logic in `resources/js/lib/setup-wizard.js`, registered as `Alpine.data('setupWizard')`). Everything runs in the browser; nothing is stored and nothing is submitted except the links it builds.

**Questions:** service mode (QR menu only — guests pay at the counter — or till and orders; the second only while the restaurant app add-on is public), branches, tables per branch, waiters per branch (shift), how orders reach the kitchen (screen, printer, both, no kitchen), which devices the business already has, and on-site installation (province).

**Result:**

1. **Package.** The cheapest public plan whose `max_locations` fits the branches and whose `max_tables` fits branches × tables (till tables are `location_tables`, so the limit applies to the restaurant app as well); with the add-on: branches and the extra waiter devices above the included ones (one till and one kitchen display per branch are included). Monthly amount, display only; the server prices everything again at registration.
2. **Devices by role** (the keys are the S2 `setup_role` values): `pos_pc`, `receipt_printer`, `kitchen_display`, `kitchen_printer`, `waiter_phone`, `qr_stand`, plus `fiscal_pos` (separately required, never sold or integrated). Each shows the quantity, the requirement, and either "you have it — check these requirements" or "supply it from us / any compatible brand".
3. **On-site installation** fee for the chosen province (from `ShopSetting`), or nothing when switched off.

**Links:** "start with this package" → `/register?plan=…&app=1&branches=…&pos=…&waiter=…&kitchen=…` (the existing pricing calculator hint, validated by `RestaurantAppSelection::fromQuery()`); "get a device and installation quote" → `/iletisim?subject=devices&message=…` (the summary, prefilled into the message field; visitor input, length-capped and rendered escaped, sent only when the visitor submits the form); "QR stands" → the stands page while the shop is open.

**Requirements shown** (must match what the apps really support): till and kitchen display — Windows 10/11 computer or touch POS terminal, the kitchen display in the till app's kitchen mode on its own computer; printers — 80 mm thermal printers installed in Windows (USB or network); waiter — the staff's own iOS or Android phones; internet — the apps keep working offline and sync later.

## Settings

`shop_settings` (single row, super admins, `ManageShopSettings`):

| Column | Default | Meaning |
|---|---|---|
| `onsite_setup_enabled` | true | Offer on-site installation in the wizard (and from S2 in the shop) |
| `onsite_setup_home_province` | `Şanlıurfa` | One of `TurkishProvinces::ALL` |
| `onsite_setup_home_amount` | 0 | Fee in the home province (kuruş, KDV included; 0 = free) |
| `onsite_setup_amount` | 1 000 000 | Fee in every other province (₺10.000) |

`ShopSetting::onsiteSetupFee(string $province): ?Money` gives the fee, null when switched off or the province is unknown.

Tests: `tests/Feature/Marketing/SetupPageTest.php`.
