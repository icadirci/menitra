<?php

declare(strict_types=1);

// Menitra Desktop API (docs/architecture/desktop-api.md).
return [
    // Push notifications to phones (SendStaffPush); title = table name.
    'push' => [
        'waiter_call' => 'Garson çağırıyor',
        'bill_request' => 'Hesap istiyor',
        'order_ready' => 'Siparişi hazır',
        'no_table' => 'Masa',
    ],

    'roles' => [
        'pos' => 'Kasa',
        'waiter' => 'Garson bilgisayarı',
        'kitchen' => 'Mutfak ekranı',
    ],
    'stations' => [
        'hot' => 'Sıcak mutfak',
        'cold' => 'Soğuk mutfak',
        'grill' => 'Izgara',
        'bar' => 'Bar',
    ],
    'staff_roles' => [
        'manager' => 'Yönetici',
        'cashier' => 'Kasiyer',
        'waiter' => 'Garson',
        'kitchen' => 'Mutfak',
    ],
    // FeatureGate::ensureCanPairDevice() refusals, shown in /app.
    'pairing_refused' => [
        'app_required' => 'Cihaz eşleştirmek için restoran uygulamasını aboneliğinize ekleyin.',
        'app_inactive' => 'Aboneliğiniz ek sürede: yeni cihaz eşleştirmek için ödeme yapın.',
        'location_not_covered' => 'Restoran uygulaması bu şubeyi kapsamıyor. Şubeleri abonelik sayfasından seçebilirsiniz.',
        'device_limit' => ':role için cihaz sınırına ulaşıldı (:limit). Abonelik sayfasından cihaz ekleyin veya başka bir cihazın bağlantısını kesin.',
    ],

    'errors' => [
        'unauthenticated' => 'Bu cihazın bağlantısı geçersiz. menitra.com panelinden yeni bir eşleştirme kodu alın.',
        'invalid_code' => 'Kod geçersiz veya süresi dolmuş. menitra.com panelinden yeni bir kod oluşturun.',
        'tenant_unavailable' => 'İşletme hesabı şu an kullanılamıyor.',
        'location_unavailable' => 'Bu cihazın bağlı olduğu şube artık yok.',
        'feature_unavailable' => 'Restoran uygulaması aboneliğinizde yok veya aboneliğiniz sona erdi. Abonelik sayfasından ekleyebilir veya yenileyebilirsiniz.',
        'device_limit' => ':role için cihaz sınırına ulaşıldı (:limit). Abonelik sayfasından cihaz ekleyin veya başka bir cihazın bağlantısını kesin.',
        'device_suspended' => 'Bu cihaz restoran uygulamanızın cihaz sınırını aştığı için askıya alındı. Satışlarınız yine de gönderilir; menitra.com panelinde Masaüstü cihazlar sayfasından etkinleştirebilirsiniz.',
        'name' => 'Ad 1–:max karakter olmalı.',
        'vat_rate' => 'KDV oranı şunlardan biri olmalı: :rates.',
        'pin' => 'PIN 4 rakamdan oluşmalı.',
        'table_unknown' => 'Masa bu şubede bulunamadı.',
        'area_unknown' => 'Alan bu şubede bulunamadı.',
        'area_name_taken' => '“:name” adlı bir alan zaten var.',
        'menu_not_attached' => 'Bu menü şubeye bağlı değil.',
        'invalid_pin' => 'PIN hatalı.',
        'pin_locked' => 'Çok fazla hatalı PIN denemesi. :seconds saniye sonra tekrar deneyin.',
        'staff_unauthenticated' => 'Yönetici girişi gerekli. Kilitleyip PIN ile tekrar giriş yapın.',
        'staff_forbidden' => 'Bu işlem için yönetici yetkisi gerekli.',
        'device_forbidden' => 'Bu işlem yalnızca kasa cihazından yapılabilir.',
        'not_found' => 'Kayıt bu şubede bulunamadı.',
        'menu_shared' => 'Bu menü başka şubelerde de kullanılıyor; değişikliği menitra.com panelinden yapın.',
        'pos_menu_missing' => 'Yeni kategoriler için menitra.com’da şubenin POS ayarlarından bir menü seçin.',
        'staff_self' => 'Kendi kaydınızı silemez, pasif yapamaz veya rolünüzü değiştiremezsiniz.',
    ],
];
