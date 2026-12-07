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

    'checkout' => [
        'section' => 'Restoran uygulaması',
        'section_help' => 'Kasa, garson ve mutfak uygulamasını bu ödemeye ekleyin. Tutar şube ve cihaz sayısına göre hesaplanır.',
        'section_help_active' => 'Şube veya cihaz eklemek, mevcut dönemin kalan günleri için hemen ücretlendirilir.',
        'decrease_note' => 'Azaltma ve kaldırma abonelik sayfasından yapılır ve dönem sonunda uygulanır; ücret iadesi yapılmaz.',
        'devices_note' => 'Seçtiğinizden fazla cihaz bağlıysa fazlası ödeme onaylandığında askıya alınır; hangilerinin çalışmaya devam edeceğini Masaüstü cihazlar sayfasından seçebilirsiniz.',
        'summary_app' => 'Restoran uygulaması (:count şube)',
        'summary_devices' => 'Ek cihazlar',
        'suspend_title' => 'Bazı cihazlar askıya alınacak',
        'suspend_some' => 'Seçiminiz bağlı cihazlarınızdan azını kapsıyor. Ödeme onaylandığında şu cihazlar askıya alınır: :devices. Askıdaki cihazlar satışlarını göndermeye devam eder; Masaüstü cihazlar sayfasından hangilerinin çalışacağını değiştirebilir veya cihaz ekleyebilirsiniz.',
        'suspend_all' => '{1} Restoran uygulaması olmadan bağlı cihazınız çalışmaz.|[2,*] Restoran uygulaması olmadan bağlı :count cihazınız çalışmaz.',
        'upgrade_title' => 'Restoran uygulaması eklemesi',
    ],

    'subscription' => [
        'title' => 'Restoran uygulaması',
        'none' => 'Kasa, garson ve mutfak uygulaması aboneliğinize ekli değil.',
        'trial_unlimited' => 'Deneme süresince istediğiniz kadar cihaz bağlayabilirsiniz. Aşağıdaki sınırlar ödemeden sonra geçerli olur.',
        'unlimited_in_trial' => 'Denemede sınırsız · ödemeden sonra :count',
        'choose_help' => 'Deneme süresinde seçiminizi istediğiniz zaman değiştirebilirsiniz; ücret ödeme sırasında hesaplanır.',
        'decrease_help' => 'Değişiklik mevcut dönemin sonunda uygulanır. O zamana kadar mevcut şube ve cihazlarınızı kullanmaya devam edersiniz; ücret iadesi yapılmaz.',
        'pending_change' => ':date tarihinden itibaren :summary olarak devam edecek.',
        'pending_removal' => 'Restoran uygulaması :date tarihinde aboneliğinizden kaldırılacak.',
        'locations_help' => '{1} Uygulama tek şubede kullanılabilir.|[2,*] En fazla :count şube seçebilirsiniz.',
        'fields' => [
            'branches' => 'Şube',
            'pos' => 'Kasa',
            'waiter' => 'Garson cihazı',
            'kitchen' => 'Mutfak / bar ekranı',
            'locations' => 'Uygulamayı kullanan şubeler',
            'locations_free' => ':count şube hakkınız henüz kullanılmıyor.',
            'remove' => 'Dönem sonunda uygulamayı tamamen kaldır',
        ],
        'summary' => [
            'branches' => '{1} :count şube|[2,*] :count şube',
            'extra_pos' => '+:count kasa',
            'extra_waiter' => '+:count garson cihazı',
            'extra_kitchen' => '+:count mutfak ekranı',
        ],
        'actions' => [
            'add' => 'Uygulamayı ekle',
            'change' => 'Seçimi değiştir',
            'increase' => 'Şube veya cihaz ekle',
            'decrease' => 'Azalt veya kaldır',
            'withdraw' => 'Planlanan değişikliği geri al',
            'locations' => 'Şubeleri seç',
        ],
        'notifications' => [
            'saved' => 'Restoran uygulaması güncellendi.',
            'scheduled' => 'Değişiklik dönem sonunda uygulanacak.',
            'withdrawn' => 'Planlanan değişiklik geri alındı.',
        ],
    ],

    'receipt' => [
        'included' => 'restoran uygulaması dahil (:summary)',
    ],

    'errors' => [
        'quantity' => 'Adet :min ile :max arasında olmalı.',
        'branches_over_plan' => 'Paketiniz en fazla :max şube içeriyor.',
        'not_in_trial' => 'Seçim yalnızca deneme süresinde doğrudan değiştirilebilir; ekleme ödeme sayfasından yapılır.',
        'not_offered' => 'Restoran uygulaması şu anda eklenemiyor.',
        'no_paid_period' => 'Azaltma yalnızca devam eden ücretli bir dönemde planlanabilir.',
        'increase_is_payment' => 'Şube veya cihaz eklemek ödeme sayfasından yapılır.',
        'no_add_on' => 'Aboneliğinizde restoran uygulaması yok.',
        'locations_invalid' => 'Geçerli şubeler seçin.',
        'locations_over' => 'En fazla :max şube seçebilirsiniz.',
    ],

];
