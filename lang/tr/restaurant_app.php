<?php

declare(strict_types=1);

// "Restoran & Kafe Uygulaması" add-on: /admin pricing page.
return [

    'admin' => [
        'title' => 'Restoran uygulaması fiyatı',
        'subheading' => 'Kasa, garson ve mutfak uygulamalarının ek paket fiyatı. Yeni satın almalarda kullanılır; devam eden dönemler satın alındıkları fiyatla sürer.',
        'visibility' => 'Görünürlük',
        'is_public' => 'Web sitesinde göster',
        'is_public_help' => 'Kapalıyken fiyat sayfası ve ana sayfa restoran uygulamasının fiyatını göstermez.',
        'is_early_access' => 'Erken erişim',
        'is_early_access_help' => 'Açıkken sitede “Erken erişim” rozeti görünür ve indirme yerine demo talebine yönlendirilir.',
        'prices' => 'Fiyatlar',
        'prices_help' => 'Aylık, KDV dahil. Yıllık fiyat = aylık fiyat × aşağıdaki ay sayısı.',
        'monthly_amount' => 'İlk şube aylık fiyatı',
        'monthly_amount_positive' => 'Aylık fiyat sıfırdan büyük olmalı.',
        'additional_branch_amount' => 'İkinci ve sonraki her şube (aylık)',
        'additional_branch_amount_help' => 'Çok şubeli alımda şube başına indirimli fiyat. İlk şubeyle aynı girilirse indirim olmaz.',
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

    'register' => [
        'title' => 'Restoran uygulaması',
        'add' => 'Kasa, garson ve mutfak uygulamasını ekle',
        'add_help' => 'Şube başına :pos kasa, :waiters garson cihazı ve :kitchen mutfak ekranı dahil.',
        'branches' => 'Uygulamanın kullanılacağı şube sayısı',
        'extra_pos' => 'Ek kasa',
        'extra_waiter' => 'Ek garson cihazı',
        'extra_kitchen' => 'Ek mutfak / bar ekranı',
        'single_branch' => 'Seçtiğin paket tek şube içindir; daha fazla şube için Çoklu Şube paketine geçebilirsin.',
        'monthly' => 'Uygulama, aylık (KDV dahil)',
        'trial_note' => 'Deneme süresince istediğin kadar cihaz bağlayabilirsin. Ödeme yaparken seçimini değiştirebilirsin; seçtiğinden fazla cihaz varsa hangilerinin askıya alınacağını ödemeden önce gösteririz.',
    ],

    'errors' => [
        'quantity' => 'Adet :min ile :max arasında olmalı.',
        'branches_over_plan' => 'Paketiniz en fazla :max şube içeriyor.',
    ],

];
