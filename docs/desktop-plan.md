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
| D2 | POS ana veri şeması: alanlar, masa yerleşimi, KDV, mutfak istasyonu, `pos_staff`, şube POS ayarları | M | ⬜ |
| D3 | Katalog uç noktası (tek anlık görüntü + ETag) | M | ⬜ |
| D4 | Personel PIN oturumu + yönetim yazma uç noktaları (menü, masa, alan, personel, işletme) | L | ⬜ |
| D5 | Satış verisi şeması + işlem yükleme uç noktası | L | ⬜ |
| D6 | Canlı akış (`feed`), çoklu cihaz | M | ⬜ |
| D7 | `/app` sayfaları: POS personeli, alanlar ve masa düzeni alanları, KDV/istasyon, satış raporları, POS ayarları | L | ⬜ |
| D8 | Sağlamlaştırma: saklama süresi, admin görünümü, yük ve güvenlik testleri, `isAvailable()` açılışı | M | ⬜ |

### Masaüstü (menitra-desktop) — ayrıntılar `menitra-desktop/CLAUDE.md`

| Faz | Konu | Bağımlı | Durum |
|---|---|---|---|
| M0 | CLAUDE.md, mimari notları | — | ✅ 2026-12-03 |
| M1 | API istemcisi (ana süreç, şifreli token), eşleştirme ekranı | D1 | 🟡 kod 2026-12-03 (typecheck) |
| M2 | Katalog eşitleme, sunucu kimlikleri, kuruş, çevrimdışı önbellek | D3 | ⬜ |
| M3 | PIN doğrulama (PBKDF2), personel oturumu | D2, D4 | ⬜ |
| M4 | Yönetim düzenlemeleri API'ye | D4 | ⬜ |
| M5 | Satış işlem kuyruğu (outbox) | D5 | ⬜ |
| M6 | Çoklu cihaz canlı akış | D6 | ⬜ |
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

## Faz D2: POS ana veri şeması (M)

- `location_areas` 🔒 (`location_id`, `name` ≤ 64, `sort_order`), unique (`tenant_id`, `location_id`, `name`).
- `location_tables` eklemeleri: `location_area_id` nullable (composite FK, `ON DELETE SET NULL (location_area_id)`), `capacity` smallint default 4, `pos_x`, `pos_y`, `pos_width` smallint nullable (masa düzeni). Masa oluşturma yine `LocationTableService` (QR kodu + `max_tables`).
- `menu_categories.kitchen_station` (`KitchenStation` enum: `hot`, `cold`, `grill`, `bar`; default `hot`).
- `menu_items.vat_rate` smallint default 10, check `IN (0, 1, 10, 20)`.
- `pos_staff` 🔒 (`public_id` ulid, `location_id` nullable = tüm şubeler, `name`, `role` (`PosStaffRole`: `manager`, `cashier`, `waiter`, `kitchen`), `pin_hash`, `pin_salt`, `is_active`, `sort_order`). PIN: PBKDF2-SHA256, 120 000 tur, staff başına salt (masaüstü WebCrypto ile çevrimdışı doğrular). Aynı şubede aynı PIN yasak.
- `location_pos_settings` 🔒 (`location_id` unique, `tax_office`, `tax_number` (encrypted), `receipt_footer`, `service_charge_percent` 0–20, `check_number_next`).
- Önbellek: bu tablolardaki değişiklikler katalog sürümünü artırır (D3).
- **Sorulacak:** varsayılan KDV oranı (yemek %10, alkollü içecek %20); kategori bazlı varsayılan mı istenir?

## Faz D3: Katalog uç noktası (M)

- `GET /api/desktop/v1/catalog` → cihazın şubesi için tek JSON: işletme (ad, para birimi), şube (ad, adres, telefon, saat dilimi, POS ayarları), alanlar, masalar, personel (PIN hash + salt; yalnızca aktifler), şubeye bağlı **aktif** menülerin kategorileri (yayında olmayanlar dahil, POS için), ürünler (varsayılan dildeki ad, fiyat, KDV, istasyon, varyantlar, `is_available`), şubedeki tükendi durumları.
- `ETag` = katalog sürümü (tenant içerik sürümü + şube sürümü + POS sürümü). `If-None-Match` → 304. Masaüstü 30–60 sn'de bir sorar.
- Ürünler `public_id` ile, masalar/kategoriler tenant kapsamlı sayısal id ile (yalnızca kimliği doğrulanmış cihaza; her istek tenant scope'tan geçer).
- Testler: başka tenant/şube verisi asla gelmez, gizli/silinmiş içerik, 304, sorgu bütçesi.

## Faz D4: Personel oturumu ve yönetim yazmaları (L)

- `POST /staff-sessions` (staff `public_id` + PIN) → 8 saatlik personel token'ı (hash'li, cihaza bağlı). Yanlış PIN: personel başına 5 deneme / 2 dk kilit.
- Yönetim uç noktaları `X-Staff-Token` ister ve rol `manager` olmalı; cihaz rolü `pos` olmalı:
  - alanlar: CRUD; masalar: oluştur (yeniden `LocationTableService`), yeniden adlandır, kapasite, düzen (toplu `PUT /tables/layout`), sil (yalnızca boş masa).
  - kategoriler/ürünler/varyantlar: `MenuContentService` / `TranslationWriter` üzerinden (varsayılan dil yazılır, diğer diller dokunulmaz); fiyat; tükendi `StockService`.
  - personel: `pos_staff` CRUD, PIN değişimi.
  - şube POS ayarları.
- Her yazma, `/app`'teki aynı servisleri ve plan limitlerini kullanır; masaüstüne özel iş kuralı yok.
- **Sorulacak:** masaüstünden yeni menü/kategori oluşturulduğunda hangi menüye eklenir? Öneri: şubenin ilk aktif menüsü; birden fazlaysa masaüstünde seçim.

## Faz D5: Satış verisi ve işlem yükleme (L)

- Tablolar 🔒: `pos_checks` (`public_id` istemci ULID'i, `location_id`, `number`, `kind` dine/take/delivery, `location_table_id` nullable, `status`, misafir sayısı, müşteri adı/telefon (şifreli), not, indirim %, servis %, açılış/kapanış, açan/kapatan personel, iptal nedeni), `pos_check_lines`, `pos_check_voids`, `pos_payments` (yöntem cash/card/meal_card, tutar kuruş, verilen nakit), `pos_kitchen_tickets` + `pos_kitchen_ticket_items`, `pos_operations` (işlem günlüğü: `public_id`, cihaz, personel, tür, payload jsonb, `seq` bigserial, uygulandı/reddedildi).
- `POST /api/desktop/v1/operations` (en çok 200 işlem): her işlem idempotent (`public_id` daha önce varsa önceki sonuç döner). Sunucu fiyatı/KDV'yi istemciden alır ama kaydeder; kalem tutarları kuruş, toplamlar sunucuda yeniden hesaplanır ve farklıysa uyarı olarak işaretlenir.
- Adisyon numarası: şube başına sayaç, sunucu atar; çevrimdışı açılan adisyon geçici numara gösterir, ilk senkronda kalıcı numara gelir.
- Plan özelliği kaybedilse bile **yükleme kabul edilir** (satış verisi asla kaybolmaz); yalnızca yeni cihaz eşleştirme ve katalog düzenleme kapanır.
- **Sorulacak:** satış kayıtlarının saklama süresi (VUK: 5 yıl önerilir), müşteri telefonu tutulsun mu (KVKK)?

## Faz D6: Canlı akış (M)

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
