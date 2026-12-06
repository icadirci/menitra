# Masaüstü (Menitra Desktop) entegrasyon planı

Hazırlanma: 2026-12-03. Masaüstü uygulaması (`../menitra-desktop`, Electron + React) ekranları hazır ve şu an tamamen yerel çalışıyor. Bu plan, menitra.com'un (restano) masaüstünün ihtiyaç duyduğu **API uç noktalarını ve `/app` sayfalarını** geliştirmesini, ardından masaüstünün bunları kullanmasını adım adım tarif eder. Teknik ayrıntılar: [architecture/desktop-api.md](architecture/desktop-api.md). Masaüstü tarafının kendi fazları ve kuralları: `menitra-desktop/CLAUDE.md`.

Oturum kuralları (launch-plan ile aynı):
- Her faz ayrı bir oturumda uygulanır: "`docs/desktop-plan.md` dosyasındaki **Faz D*n***'yi uygula."
- Sadece o fazın bölümünü, `architecture/desktop-api.md`'yi ve fazda adı geçen dosyaları oku.
- CLAUDE.md iş akışı geçerli: testleri Docker'da çalıştır, değişen dosyaları özetle, commit atma.
- Faz bitince durum tablosunu güncelle; yeni öğrendiklerini fazın altına kısa not olarak ekle.
- "Sorulacak" işaretli konularda kod yazmadan önce kullanıcıya sor.

## Kullanıcının verdiği kararlar (2026-12-03)

- **Çevrimdışı öncelikli.** Menü, masa, personel ve işletme bilgileri menitra.com'dan iner ve cihazda önbelleğe alınır. Adisyon, ödeme ve mutfak fişleri cihazda anında oluşur; internet varken sunucuya gönderilir. Kasa, garson ve mutfak cihazları siparişleri sunucu üzerinden paylaşır.
- **Plan:** yeni boolean plan özelliği `desktop_pos`: **Profesyonel + Çoklu Şube** açık, Başlangıç kapalı.
- **Personel:** masaüstü personeli (yönetici, kasiyer, garson, mutfak) web ekibinden **ayrı** bir `pos_staff` kaydıdır: ad, rol, PIN (hash), şube. E-posta istemez, `max_members`'a sayılmaz. Hem masaüstünden hem `/app`'ten yönetilir.
- **Menü iki yönlü:** yönetici PIN'i ile masaüstünden kategori, ürün, fiyat, varyant ve tükendi bilgisi düzenlenir ve menitra.com'a yazılır (QR menü de güncellenir). Web'deki değişiklikler masaüstüne iner.

## Kullanıcının verdiği kararlar (2026-12-04)

- **KDV:** Türkiye'deki standart oranlar (%1, %10, %20; varsayılan %10). İşletme kendisi değiştirebilir: kategori başına oran, ürün başına isteğe bağlı farklı oran (boş = kategorinin oranı). İzin verilen liste `config/desktop.php` `vat_rates`.
- **Masaüstünden eklenen kategori/ürünün menüsü:** menitra.com'da seçilir. Şube düzenleme sayfasındaki "POS ayarları" (`location_pos_settings.pos_menu_id`, şubeye bağlı bir menü olmalı). Seçilmemişse masaüstü yeni kategori ekleyemez (katalogda `pos.can_add_categories = false`); mevcut kategorilere ürün eklemek her zaman mümkün.
- **Saklama ve KVKK:** satış kayıtları ilk etapta **süresiz** tutulur; müşteri telefonu tutulabilir (şifreli sütun). Süre politikası D8'de yeniden değerlendirilir.

## Teknik kararlar (2026-12-03, bu planla birlikte)

- **Kimlik doğrulama paketsiz:** Sanctum/Passport kurulmaz (yeni bağımlılık onayı gerekirdi). `/app`'te tek kullanımlık, 10 dakika geçerli **eşleştirme kodu** üretilir; masaüstü kodu girer ve bir **cihaz token'ı** alır. Token yalnızca SHA-256 hash olarak saklanır, `Authorization: Bearer` ile gönderilir. Cihaz `/app`'ten iptal edilebilir.
- **API yolu:** `https://menitra.com/api/desktop/v1/...`, yalnızca merkezi alan adı, `web` grubu yok (oturum, çerez, CSRF yok), JSON, cihaz başına hız sınırı.
- **Yönetim yazmaları çevrimiçi:** menü, masa, personel ve işletme değişiklikleri bağlantı gerektirir (sunucu doğrular, plan limitleri uygulanır). Satış işlemleri (adisyon, kalem, ödeme, mutfak) çevrimdışı çalışır ve kuyruktan gönderilir.
- **Satış senkronu işlem günlüğüyle:** cihaz her satış işlemini (`check.open`, `line.add`, `payment.add`, …) istemci ULID'iyle gönderir. Sunucu sırayla ve **idempotent** uygular, çakışanları reddeder. Diğer cihazlar artan sıra numarasıyla (`feed?after=`) değişiklikleri çeker. WebSocket yok (Reverb yeni bağımlılık olurdu): 2–5 sn polling.
- **Para:** API'de her tutar kuruş (int). Masaüstü de M2'de kuruşa geçer.

## Durum

### Backend (restano)

| Faz | Konu | Boyut | Durum |
|---|---|---|---|
| D0 | Kapsam, plan ve mimari dokümanı | S | ✅ 2026-12-03 |
| D1 | Cihaz eşleştirme, cihaz token'ı, `desktop_pos` özelliği, `/app` "Masaüstü cihazlar" sayfası | M | 🟡 kod 2026-12-03 (testler yazıldı, **çalıştırılmadı**: Docker kapalıydı) |
| D2 | POS ana veri şeması: alanlar, masa yerleşimi, KDV, mutfak istasyonu, `pos_staff`, şube POS ayarları | M | 🟡 kod 2026-12-04 (testler yazıldı, **çalıştırılmadı**: Docker kapalıydı) |
| D3 | Katalog uç noktası (tek anlık görüntü + ETag) | M | 🟡 kod 2026-12-04 (testler yazıldı, **çalıştırılmadı**) |
| D4 | Personel PIN oturumu + yönetim yazma uç noktaları (menü, masa, alan, personel, işletme) | L | 🟡 kod 2026-12-05 (testler yazıldı, **çalıştırılmadı**) |
| D5 | Satış verisi şeması + işlem yükleme uç noktası | L | ✅ 2026-12-06 (testler geçti) |
| D6 | Canlı akış (`feed`), çoklu cihaz | M | ✅ 2026-12-06 (testler geçti) |
| D7 | `/app` sayfaları: satış raporları, adisyon geçmişi (POS personeli, alanlar, KDV/istasyon, POS ayarları D2'de yapıldı) | L | ⬜ |
| D8 | Sağlamlaştırma: saklama süresi, admin görünümü, yük ve güvenlik testleri, `isAvailable()` açılışı | M | ⬜ |

### Masaüstü (menitra-desktop) — ayrıntılar `menitra-desktop/CLAUDE.md`

| Faz | Konu | Bağımlı | Durum |
|---|---|---|---|
| M0 | CLAUDE.md, mimari notları | — | ✅ 2026-12-03 |
| M1 | API istemcisi (ana süreç, şifreli token), eşleştirme ekranı | D1 | 🟡 kod 2026-12-03 (typecheck) |
| M2 | Katalog eşitleme, sunucu kimlikleri, kuruş, çevrimdışı önbellek, çevrimdışı PIN doğrulama | D3 | 🟡 kod 2026-12-04 (typecheck + build) |
| M3 | Personel oturumu (yönetim yazmaları için token; PIN doğrulama M2'de yapıldı) | D4 | 🟡 kod 2026-12-05 (typecheck + build) |
| M4 | Yönetim düzenlemeleri API'ye | D4 | 🟡 kod 2026-12-05 (typecheck + build) |
| M5 | Satış işlem kuyruğu (outbox) | D5 | 🟡 kod 2026-12-06 (typecheck + build) |
| M6 | Çoklu cihaz canlı akış | D6 | 🟡 kod 2026-12-06 (typecheck + build) |
| M7 | Paketleme: sunucu adresi, otomatik güncelleme, kod imzalama, hata raporlama | — | ⬜ |

Önerilen sıra: D0 → D1 → M0 → M1 → D2 → D3 → M2 → D4 → M3 → M4 → D5 → M5 → D6 → M6 → D7 → D8 → M7.

---

## Faz D0: Kapsam ve dokümanlar (S) ✅

- `CLAUDE.md` §1 kapsamına "Masaüstü POS" eklendi; online sipariş/menüden ödeme kapsam dışı kalmaya devam ediyor (masaüstü personel tarafından kullanılır, misafir ödeme yapmaz).
- [architecture/desktop-api.md](architecture/desktop-api.md) yazıldı.
- `tenancy.md` § Allowed scope bypasses'a iki çözümleyici eklendi.

## Faz D1: Cihaz eşleştirme ve API kimlik doğrulama (M)

**Yapıldı (2026-12-03):**
- Migration `2026_12_03_100000_create_desktop_devices_tables`: `desktop_pairing_codes`, `desktop_devices`, mevcut planlara `desktop_pos` (pro, multi-branch = 1; diğerleri 0).
- `PlanFeature::DesktopPos` (boolean, `isAvailable()` **false**: masaüstü yayına çıkana kadar fiyat sayfasında görünmez; D8'de açılır). `PlanSeeder` güncellendi.
- `DesktopDeviceRole` enum (`pos`, `waiter`, `kitchen`).
- Modeller `DesktopPairingCode`, `DesktopDevice`.
- `DesktopPairingService` (kod üretme, eşleştirme), `DesktopDeviceService` (iptal), çözümleyiciler `DesktopPairingCodeResolver`, `DesktopDeviceResolver` (belgelenmiş kapsam atlatmaları).
- Middleware `AuthenticateDesktopDevice`, `routes/desktop.php`, hız sınırları `desktop-pair`, `desktop`.
- Uç noktalar: `POST /api/desktop/v1/pair`, `GET /api/desktop/v1/session`, `DELETE /api/desktop/v1/session`.
- `/app` → Şubeler → **Masaüstü cihazlar** (`ManageDesktopDevices`): eşleştirme kodu üret, cihazları listele, iptal et. Sahip ve şubenin yöneticisi.
- Testler: `tests/Feature/Desktop/DesktopPairingTest.php`, `DesktopApiAuthTest.php`, `DesktopDevicesPageTest.php`.

**Açık:** testler Docker kapalı olduğu için çalıştırılmadı. Sonraki oturumda önce:
```bash
docker exec -u www-data -e HOME=/tmp restano-php-fpm-1 php artisan migrate
docker exec -u www-data -e HOME=/tmp restano-php-fpm-1 php artisan test --filter=Desktop
docker exec -u www-data -e HOME=/tmp restano-php-fpm-1 php artisan test --filter='PlanSeeder|PlanAdmin|TenantScopeBypass|FeatureGate'
docker exec restano-php-fpm-1 vendor/bin/pint
```

## Faz D2: POS ana veri şeması (M) 🟡

Uygulandı (2026-12-04, migration `2026_12_04_100000_create_pos_master_data`, yalnızca ekleme):

- `location_areas` 🔒 (`location_id`, `name` ≤ 64, `sort_order`), unique (`tenant_id`, `location_id`, `name`) ve (`tenant_id`, `location_id`, `id`). Servis: `LocationAreaService`. `/app`: şube düzenleme → "Alanlar" ilişki yöneticisi.
- `location_tables` eklemeleri: `location_area_id` (composite FK `(tenant_id, location_id, location_area_id)` → aynı şubenin alanı, `ON DELETE SET NULL (location_area_id)`), `capacity` 1–99 (default 4), `pos_x`/`pos_y` 0–10000, `pos_width` 40–1000. `LocationTableService::create/update` alan ve kapasiteyi, `updateLayout()` toplu konumu yazar. Masa oluşturma yine QR kodu + `max_tables`.
- `menu_categories.kitchen_station` (`KitchenStation`: `hot`, `cold`, `grill`, `bar`; default `hot`) ve `menu_categories.vat_rate` (default 10). `menu_items.vat_rate` nullable (boş = kategorinin oranı). Doğrulama `VatRate` (izin verilen liste `config/desktop.php`). `MenuContentService` yazar; `/app` kategori ve ürün formlarında seçilir.
- `pos_staff` 🔒 (`public_id` ulid, `location_id` nullable = tüm şubeler, `name` ≤ 64, `role` (`PosStaffRole`: `manager`, `cashier`, `waiter`, `kitchen`), `pin_hash` char(64), `pin_salt` char(32), `pin_iterations`, `is_active`, `sort_order`). PIN 4 hane; `PosPin`: PBKDF2-SHA256, 100 000 tur, 16 bayt rastgele salt (hex, UTF-8 bayt olarak kullanılır), 32 bayt çıktı (hex). Servis `PosStaffService`, politika `PosStaffPolicy` (sahip herkesi; yönetici yalnızca kendi şubelerinin personelini; "tüm şubeler" personeli yalnızca sahip). `/app`: "POS personeli" sayfası (`ManagePosStaff`, PIN iki kez girilir, bir daha gösterilmez).
- `location_pos_settings` 🔒 (`location_id` unique, `pos_menu_id` (composite FK → `menus`, set null), `tax_office`, `tax_number` (encrypted, hidden), `receipt_footer` ≤ 200, `service_charge_percent` 0–25). Servis `LocationPosSettingsService` (menü şubeye bağlı olmalı). `/app`: şube düzenleme başlığında "POS ayarları" eylemi.
- Plandan sapmalar: aynı şubede aynı PIN yasağı uygulanmadı (hash'ler tuzlu olduğundan kontrol tüm personeli denemeyi gerektirir; masaüstünde personel önce seçilir, sonra PIN girilir). Adisyon sayacı (`check_number_next`) D5'e kaldı. Önbellek sürümü yerine katalog ETag'i yükün hash'i (D3).
- Testler: `tests/Feature/Desktop/PosMasterDataTest.php`.

## Faz D3: Katalog uç noktası (M) 🟡

Uygulandı (2026-12-04):

- `GET /api/desktop/v1/catalog` (`CatalogController` → `DesktopCatalog::build()`), `desktop_pos` gerekir. İçerik: `business`, `location`, `pos` (vergi bilgisi, fiş altı, servis %, `can_add_categories`, `vat_rates`, `default_vat_rate`), `areas`, `tables`, `staff` (yalnızca aktif; bu şube + tüm şubeler; PIN hash/salt/tur), `menus` (şubeye bağlı tümü, `active` bayrağı), `categories` (gizliler dahil, `visible` bayrağı), `items` (`public_id`, fiyat kuruş, etkin `vat_rate` + `vat_rate_override`, `visible`, `available`, şubedeki `sold_out`/`sold_out_until`, varyantlar). Adlar tenant'ın varsayılan dilinde.
- `ETag` = JSON yükünün SHA-256'sı (önbellek yok; değişmeyen katalog sorgu maliyeti öder ama veri aktarmaz). `If-None-Match` eşleşirse 304. Sorgu sayısı ürün sayısından bağımsız.
- Testler: `tests/Feature/Desktop/DesktopCatalogTest.php` (içerik, KDV/istasyon, masa/personel/ayarlar, 304, tenant izolasyonu, plan özelliği, sorgu bütçesi).

## Faz D4: Personel oturumu ve yönetim yazmaları (L) 🟡

Uygulandı (2026-12-05, migration `2026_12_05_100000_create_pos_staff_sessions_table`):

- `POST /staff-sessions` (staff `public_id` + PIN) → 8 saatlik `mst_` token'ı (`pos_staff_sessions`, yalnızca SHA-256 hash, cihaza bağlı). `PosStaffSessionService`: yanlış PIN personel başına 5 deneme / 2 dk kilit; bilinmeyen, pasif veya başka şubenin personeli aynı `invalid_pin` cevabını alır. Oturum çıkışta, PIN değişince, personel pasif olunca, süresi dolunca ve cihaz iptal edilince biter. `DELETE /staff-sessions` çıkış.
- `AuthenticatePosStaff`: `X-Staff-Token`, cihaz rolü `pos`, personel rolü `manager`.
- Uç noktalar (ayrıntı `architecture/desktop-api.md` § Management writes): alanlar, masalar (+ `PUT /tables/layout`), kategoriler (+ `PUT /categories/order`), ürünler (tüm ürün `PUT`, varyantlar dahil) ve tükendi, personel (+ PIN), POS ayarları. Hepsi `/app`'in servisleriyle; kayıtlar tenant kapsamı + cihazın şubesiyle aranır.
- Menü kuralı (`DesktopMenuWriter`, web yöneticisinin `MenuPolicy` kuralının karşılığı): menü şubeye bağlı olmalı; yalnızca bu şubede çalışan yönetici başka şubelerin de kullandığı menüyü değiştiremez (`menu_shared`), "tüm şubeler" personeli değiştirebilir. Yeni kategori POS menüsüne (`pos_menu_missing`). Ad varsayılan dilde yazılır, açıklama ve diğer diller korunur.
- Masaüstünden yapılamayanlar: POS menüsü seçimi, işletme/şube adı, adres, telefon (web). "Tüm şubeler" personeli yalnızca sahip tarafından webden.
- Plan limiti (`PlanLimitExceededException`) masaüstü API'sinde `422 plan_limit` JSON'u.
- Plandan sapma: "yalnızca boş masa silinir" kuralı satış verisi olmadığı için D5'e kaldı.
- Testler: `tests/Feature/Desktop/StaffSessionTest.php`, `DesktopManagementTest.php` (ortak yardımcı `Concerns/PairsDesktopDevices`).

## Faz D5: Satış verisi ve işlem yükleme (L)

- Tablolar 🔒: `pos_checks` (`public_id` istemci ULID'i, `location_id`, `number`, `kind` dine/take/delivery, `location_table_id` nullable, `status`, misafir sayısı, müşteri adı/telefon (şifreli), not, indirim %, servis %, açılış/kapanış, açan/kapatan personel, iptal nedeni), `pos_check_lines`, `pos_check_voids`, `pos_payments` (yöntem cash/card/meal_card, tutar kuruş, verilen nakit), `pos_kitchen_tickets` + `pos_kitchen_ticket_items`, `pos_operations` (işlem günlüğü: `public_id`, cihaz, personel, tür, payload jsonb, `seq` bigserial, uygulandı/reddedildi).
- `POST /api/desktop/v1/operations` (en çok 200 işlem): her işlem idempotent (`public_id` daha önce varsa önceki sonuç döner). Sunucu fiyatı/KDV'yi istemciden alır ama kaydeder; kalem tutarları kuruş, toplamlar sunucuda yeniden hesaplanır ve farklıysa uyarı olarak işaretlenir.
- Adisyon numarası: şube başına sayaç, sunucu atar; çevrimdışı açılan adisyon geçici numara gösterir, ilk senkronda kalıcı numara gelir.
- Plan özelliği kaybedilse bile **yükleme kabul edilir** (satış verisi asla kaybolmaz); yalnızca yeni cihaz eşleştirme ve katalog düzenleme kapanır.
- Saklama: süresiz (kullanıcı kararı 2026-12-04); müşteri telefonu `encrypted` cast ile, `/admin`'de ve loglarda gösterilmez.

Notlar (D5, 2026-12-06): Kullanıcının bildirdiği sorun üzerine yapıldı ("mobilden eklenen sipariş masaüstüne ve mutfak ekranına düşmüyor"). Migration `2026_12_06_100000_create_pos_sales_tables`; `PosOperationService` (şube satırı kilidi, işlem başına savepoint, idempotent), `POST /operations` (`any-plan`). Ayrıntılar ve işlem türleri: [architecture/desktop-api.md § Sales](architecture/desktop-api.md#sales). Plandan sapmalar: KDV/fiyat uyarısı yok (cihazın değeri satış olarak saklanır); adisyon numarası şube başına sayaç; **2026-12-07'den itibaren her gün 1'den başlar** (kullanıcı kararı): gün, şubenin `/app` → Kasa ayarlarında seçtiği saatte değişir (varsayılan 05:00, gece açık işletmeler için), migration `2026_12_07_100000_add_daily_check_numbers`; `payment.remove` ve `check.update.kind` masaüstünün mevcut ekranları için eklendi. Testler: `tests/Feature/Desktop/SalesSyncTest.php` (12, geçti).

## Faz D6: Canlı akış (M)

Notlar (2026-12-06): `GET /feed?after=` değişen adisyonları tam haliyle gönderir (işlem listesi değil); cihaz kendi bekleyen işlemi olan adisyonları atlar. `after` yoksa açık + son 12 saatte kapanan adisyonlar. Her feed isteği "hazır bekleyen" hatırlatmalarını da gönderir (N6).


- `GET /api/desktop/v1/feed?after={seq}` → şubenin `seq`'ten sonraki uygulanmış işlemleri ve etkilenen adisyon/fiş durumları (en çok 500). Mutfak 2 sn, diğerleri 5 sn sorar.
- Masa durumu, mutfak fişi durumu tüm cihazlarda tutarlı.

## Faz D7: `/app` sayfaları (L)

- **POS personeli** (şube seçmeli liste, PIN sıfırlama — PIN bir kez gösterilir).
- **Şube → Alanlar** ve masa formuna alan/kapasite.
- Kategori formuna mutfak istasyonu, ürün formuna KDV oranı.
- **Satış raporları**: gün/hafta/ay ciro, ödeme yöntemleri, en çok satanlar, iptaller (yalnızca sahip ve şube yöneticisi).
- **Şube POS ayarları**: vergi dairesi/no, fiş alt yazısı, servis bedeli.

## Faz D8: Sağlamlaştırma (M)

- `PlanFeature::DesktopPos::isAvailable()` = true, fiyat sayfası ve özellikler sayfası.
- `/admin` tenant detayında cihaz sayısı (salt okunur).
- Hız sınırı, büyük yük, saat dilimi testleri; Sentry gizlilik testi (Authorization başlığı asla gitmez).
- Masaüstü indirme sayfası (`/indir`), sürüm bilgisi uç noktası.
