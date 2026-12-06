# Personel bildirimleri planı (garson çağrısı, sipariş hazır)

Hazırlanma: 2026-12-05. Misafir garson çağırdığında veya hesap istediğinde, ya da mutfakta sipariş hazır olduğunda personele masaüstü, mobil ve web'de bildirim gider. Teknik ayrıntılar: [architecture/notifications.md](architecture/notifications.md). Misafir tarafı: [architecture/menu-system.md § Waiter calls](architecture/menu-system.md#waiter-calls).

Oturum kuralları `desktop-plan.md` ile aynı: her faz ayrı oturumda ("`docs/notifications-plan.md` dosyasındaki **Faz N*n***'yi uygula"), testler Docker'da, commit yok, faz bitince durum tablosu güncellenir.

## Kullanıcının verdiği kararlar (2026-12-05)

- **Polling** kullanılır, WebSocket/Reverb yok.
- **Telefona push bildirimi Firebase (FCM) ile.** Garson telefonu sürekli elinde tutmaz. Mobilde `firebase_core` + `firebase_messaging` paketleri onaylandı. Sunucuda Composer paketi yok, FCM HTTP v1'e Laravel `Http` ile gönderilir.
- **Garson çağrısı:** masayla ilgilenen bir garson varsa **sadece ona** gider, yoksa şubedeki tüm garsonlara. Çağrı **yöneticilere de** gider (ek kontrol katmanı).
- **"Üzerime al" adımı yok.** Bildirimler bir süre sonra kendiliğinden düşer.

## Netleştirilen yorumlar (itiraz edilmezse geçerli)

- "Yönetici": şubenin `manager` rolündeki POS personeli (cihazlarında) **ve** web'de şubeye erişen sahip ile `manager` üyeler (`/app`'te bildirim).
- "Masayla ilgilenen garson": masanın açık adisyonunun garsonu (D5'ten sonra). D5 bitene kadar sunucu adisyonları bilmediği için çağrılar şubedeki tüm garsonlara gider.
- Hedef garsonun hiçbir cihazda açık oturumu yoksa çağrı şubedeki tüm garsonlara gider (çağrı kaybolmasın).
- Hesap isteği (`bill_request`) garson çağrısıyla aynı kurala uyar. "Sipariş hazır" yöneticilere gitmez.

## Durum

| Faz | Konu | Bağımlı | Durum |
|---|---|---|---|
| N1 | Misafir tarafı: imzalı masa token'ı, çağrı uç noktası, menüde "Garson çağır" / "Hesap" butonları, `waiter_calls` | — | ✅ 2026-12-05 |
| N2 | `staff_notifications`, `StaffNotificationService`, `GET /notifications`, `/app` çağrılar ekranı + yöneticilere açılır bildirim + ses, 90/2 gün temizlik | N1 | ✅ 2026-12-05 |
| N3 | FCM gönderimi: `PUT/DELETE /push-token`, `SendStaffPush` işi, `config/services.php` firebase, token temizliği | N2 | ✅ 2026-12-05 (Firebase'e karşı gerçek gönderim denenmedi) |
| N4 | Masaüstü: ana süreçte 3 sn polling, işletim sistemi bildirimi, ses, `flashFrame`, görev çubuğu rozeti; PIN girişinde personel oturumu | N2 | 🟡 2026-12-06 kod + typecheck + build; canlı sunucuya karşı denenmedi |
| N5 | Mobil: ön planda 5 sn polling + Bildirimler ekranı, FCM kaydı, Android kanalı, iOS APNs; PIN girişinde personel oturumu | N3 | 🟡 2026-12-06 kod + testler + Android debug derlemesi; gerçek Firebase ve cihazda denenmedi |
| N6 | "Sipariş hazır" ve masanın garsonuna hedefleme (`pos_checks.waiter_pos_staff_id`) | D5 | ✅ 2026-12-06 sunucu (testler geçti); masaüstü/mobil kod |

Önerilen sıra: N1 → N2 → N3 → N4 → N5, N6 D5'ten sonra. `PlanFeature::WaiterCall::isAvailable()` N2 bitince açılır.

## Faz N1: Misafir tarafı

- `/q/{code}` masa koduysa yönlendirme URL fragment'ına kısa ömürlü (ör. 4 saat), imzalı bir masa token'ı ekler (`#t=...`). Fragment sunucuya gitmez, önbelleği bozmaz.
- `POST /m/{slug}/waiter-calls` (veya alt alan karşılığı): `{token, reason}`; durumsuz, oturum yok, IP + masa başına throttle; token imzası, süresi ve masanın şubesi doğrulanır; `WaiterCallService::isActive()` değilse 404.
- Temalar: `menu.js` (Alpine) token fragment'ta varsa butonları gösterir; menü HTML'i önbellekte aynı kalır.
- `waiter_calls` tablosu, aynı masa+neden için 60 sn tekrar engeli.

Notlar (2026-12-05):
- Uç nokta her iki URL biçiminde de işletmenin köküne göre: `/m/{slug}/waiter-calls` ve `{slug}.menitra.com/waiter-calls`. Yol `menu.js` tarafından sayfa adresinden çıkarılır.
- Buton tek bileşen (`components/menu/waiter-call`) olarak `layouts/menu`'de. Sekiz temada hem şube hem menü sayfasında görünür, temalara dokunulmadı.
- Tekrar engeli: aynı masa ve neden için 60 sn içinde gelen çağrı "gönderildi" yanıtı alır ama kaydedilmez. IP başına dakikada 10 çağrı.
- `PlanFeature::WaiterCall::isAvailable()` hâlâ `false`. Çağrıları gören ekran olmadığı için N2'de açılacak.
- Testler: `tests/Feature/PublicMenu/WaiterCallTest.php` (11 test, geçti). Paketin geri kalanında bu değişiklikten bağımsız, önceden var olan hatalar var: `DesktopApiAuthTest::session()` erişim düzeyi tüm paketi durduruyor; ayrıca `CreatePlatformUserCommandTest`, `BillingSenderTest`, `ShowcaseImageSeederTest`, `ShowcaseDemoTest`, `DefaultAvatarTest` başarısız.

## Faz N2: Bildirim akışı ve web

- `staff_notifications` + `StaffNotificationType` enum; `StaffNotificationService::notify()` alıcıları mimari dokümandaki kurala göre çözer, commit sonrası push işini kuyruğa atar.
- `GET /api/desktop/v1/notifications?after=` (cihaz token'ı + varsa `X-Staff-Token`); `kitchen` cihazlar 403.
- `/app` "Çağrılar" sayfası (şubeye göre kapsamlı, `->poll('5s')`); sahip ve şube yöneticisine Filament database notification (`notifications` tablosu, `databaseNotificationsPolling('5s')`); render hook ile ses + tarayıcı bildirimi (kullanıcı bir kez "Bildirimleri aç"a basar).
- Zamanlanmış temizlik: `waiter_calls` 90 gün, `staff_notifications` 2 gün.

Notlar (N2, 2026-12-05):
- `/app`'te Filament'in veritabanı bildirimleri yerine her sayfada çalışan `WaiterCallAlerts` bileşeni kullanıldı. Ek bir `notifications` tablosu yok, kullanıcıya özel bir şey saklanmıyor. Sahip ve yönetici her yeni çağrıda bildirim kutusu ve ses alır; sekme arka plandayken tarayıcı bildirimi gelir ("Tarayıcı bildirimlerini aç" butonu).
- Cihaz uç noktası `X-Staff-Token` istemez. Kimin oturum açtığı cihazın açık personel oturumlarından okunur. Son 10 saniyenin kayıtları geç commit'ler için tekrar gönderilir, cihaz bildiği id'leri atar.
- Masanın garsonu henüz bilinmiyor (D5 yok), bu yüzden tüm çağrılar şubenin tüm garsonlarına gidiyor. Hedefli gönderim kodu ve testleri hazır.
- `notifications:prune` her gece 04:30'da çalışır (90 gün çağrı, 2 gün bildirim).
- `PlanFeature::WaiterCall::isAvailable()` artık `true`: fiyat sayfasında ve `/admin`'de görünür.
- Testler: `tests/Feature/Notifications/StaffNotificationsTest.php` (7), `tests/Feature/Panels/WaiterCallsPageTest.php` (6), geçti.

## Faz N3: FCM

- `desktop_devices.push_token`, `push_platform`, `push_token_updated_at`; eşleşme kaldırılınca ve iptalde silinir.
- Servis hesabı JSON'u `.env`'deki yoldan okunur (repoya girmez); RS256 JWT `openssl_sign`, erişim token'ı Redis'te 50 dk; `UNREGISTERED` yanıtında token silinir. Kimlik bilgisi yoksa push atlanır, polling çalışmaya devam eder.
- Testler `Http::fake()` ile; push gövdesinde yalnızca masa adı ve tür.
- **Kullanıcıdan gerekenler:** Firebase projesi, servis hesabı anahtarı, Android `google-services.json`, iOS için APNs anahtarı (Apple Developer hesabı).

Notlar (N3, 2026-12-05):
- Gönderim gerçek Firebase'e karşı denenmedi. Testler sahte Google yanıtlarıyla çalışıyor ve JWT imzası açık anahtarla doğrulanıyor. Gerçek deneme için `.env`'e `FIREBASE_PROJECT_ID` ve `FIREBASE_CREDENTIALS` (servis hesabı JSON yolu, repo dışında) eklenir, kuyruk yeniden başlatılır (`docker compose restart queue`).
- Bir push token'ı tüm sistemde tek bir cihaza ait. Telefon yeniden kurulup başka işletmeye eşlenirse token eski kayıttan silinir.
- Token yalnızca kesin yanıtlarda silinir (404/`UNREGISTERED`/`SENDER_ID_MISMATCH`). `INVALID_ARGUMENT` bozuk mesajda da döndüğü için token'a dokunulmaz.
- İş yeniden denenmez: bildirim kısa ömürlü ve cihazlar ayrıca sorguluyor.
- Testler: `tests/Feature/Notifications/StaffPushTest.php` (9), geçti.

## Faz N4: Masaüstü

Notlar (2026-12-06):
- Sorgulama ana süreçte (`menitra-desktop/src/main/notifications.ts`): 3 sn, hata sonrası 30 sn'ye kadar bekleme. Mutfak ekranı ve eşleşmemiş kurulum sorgulamaz. İlk istek `after` olmadan: uygulama açılınca eski çağrılar gösterilmez.
- Yeni bildirim: sessiz sistem bildirimi (tıklayınca pencere öne gelir), pencere odakta değilse görev çubuğu yanıp söner, açık çağrı sayısı rozet olur (Windows'ta görev çubuğunda kırmızı nokta). Sesi renderer çalar (her sistemde aynı iki tonlu ses), ayrıca bildirim balonu ve üst çubukta zil listesi.
- "Üzerine alma" yok: çağrı süresi dolana kadar listede kalır, "Tamam" yalnızca o bilgisayarda kapatır.
- PIN girişinde artık her rol menitra.com'da personel oturumu açar (önceden yalnızca yönetici). Kilitlemek oturumu kapatır. Çevrimdışıyken oturum açılamaz; o zaman çağrı şubenin tüm garsonlarına gider (sunucudaki geri dönüş).
- "Tepsi rozeti" yerine görev çubuğu rozeti: uygulamanın tepsi simgesi yok, eklemek ayrı bir iş.

## Faz N5: Mobil

Notlar (2026-12-06):
- Ön planda 5 sn'de bir sorgulama; push gelince, PIN girişinden ve uygulamaya dönünce hemen. Yeni çağrı Bildirimler ekranına "Çağrılar" türünde düşer, telefon iki kez titrer, sistem uyarı sesi ve alt bilgi çıkar.
- Firebase ayarları derleme anında `--dart-define` ile verilir (`FIREBASE_PROJECT_ID`, `FIREBASE_SENDER_ID`, `FIREBASE_API_KEY`, `FIREBASE_ANDROID_APP_ID`, `FIREBASE_IOS_APP_ID`); repoya Firebase dosyası girmez. Değerler yoksa push kapalıdır, sorgulama çalışır.
- Android: `staff_calls` kanalı yerel kodla (`MainActivity.kt`, ek paket yok). iOS: push yetkisi (entitlements), arka plan modu, minimum iOS 15 (Firebase şartı). APNs anahtarı Firebase konsoluna yüklenmeli.
- Her rol PIN girişinde sunucuda oturum açar. 5 dk arka plandan sonra gelen PIN ekranı oturumu kapatmaz (cepteki telefon push almaya devam eder); "Kilitle / kişi değiştir" kapatır.
- Sunucu: bir cihazda yeni oturum açılınca o cihazın diğer oturumları kapanır (telefonu devralan garsona öncekinin çağrıları gitmez). Test: `StaffSessionTest`.
- firebase_messaging 17'de `getToken` kullanımdan kalkmış görünüyor; yerine gelen `register()` kayıt token'ı değil kurulum kimliği veriyor. Sunucu kayıt token'ıyla gönderdiği için şimdilik `getToken` kullanılıyor.

## Faz N6

Masaüstü ve mobil ayrıntıları kendi CLAUDE.md dosyalarındaki faz tablolarına işlenir. N6, D5'in `pos_checks` ve mutfak fişi "hazır" işlemine bağlıdır.

Notlar (N6, 2026-12-06):
- Mutfak fişi "Hazır" yapılınca adisyonun garsonuna `order_ready` gider (garsonun oturumu yoksa şubedeki tüm garsonlara); yöneticilere gitmez. Bildirim yanıtında `ticket: {id, check_id}` var.
- **Hatırlatma (kullanıcı kararı 2026-12-06):** fiş hazır kaldıkça ve adisyon açıkken 3 dakikada bir, en çok 3 kez yeniden gönderilir. Zamanlanmış iş yerine feed isteklerinde yapılır (mutfak ekranı 2 sn'de bir sorar; koşullu güncelleme ile her hatırlatma bir kez).
- Garson çağrısı artık masanın açık adisyonunun garsonuna gider.
- Teslim: mutfak ekranında "Teslim edildi" ya da garson telefonunda "Teslim ettim" (`ticket.served`).

