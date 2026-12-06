<?php

declare(strict_types=1);

// "Restoran & Kafe Uygulaması" add-on: /admin pricing page.
return [

    'admin' => [
        'title' => 'Restoran uygulaması fiyatı',
        'subheading' => 'Kasa, garson ve mutfak uygulamalarının ek paket fiyatı. Şimdilik yalnızca web sitesinde gösterilir; aboneliklere henüz eklenmez.',
        'visibility' => 'Görünürlük',
        'is_public' => 'Web sitesinde göster',
        'is_public_help' => 'Kapalıyken fiyat sayfası ve ana sayfa restoran uygulamasının fiyatını göstermez.',
        'is_early_access' => 'Erken erişim',
        'is_early_access_help' => 'Açıkken sitede “Erken erişim” rozeti görünür ve indirme yerine demo talebine yönlendirilir.',
        'prices' => 'Fiyatlar',
        'prices_help' => 'Şube başına, aylık, KDV dahil. Yıllık fiyat = aylık fiyat × aşağıdaki ay sayısı.',
        'monthly_amount' => 'Şube başına aylık fiyat',
        'monthly_amount_positive' => 'Aylık fiyat sıfırdan büyük olmalı.',
        'yearly_months' => 'Yıllık ödemede ödenen ay sayısı',
        'yearly_months_help' => '8 = yıllık ödeyen 12 ay için 8 ay öder (QR menü paketleriyle aynı).',
        'extra_pos_amount' => 'Ek kasa (aylık)',
        'extra_waiter_amount' => 'Ek garson cihazı (aylık)',
        'extra_kitchen_amount' => 'Ek mutfak / bar ekranı (aylık)',
        'included' => 'Şube başına dahil cihazlar',
        'included_pos_devices' => 'Kasa',
        'included_waiter_devices' => 'Garson cihazı',
        'included_kitchen_displays' => 'Mutfak / bar ekranı',
    ],

];
