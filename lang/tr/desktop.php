<?php

declare(strict_types=1);

// Menitra Desktop API (docs/architecture/desktop-api.md).
return [
    'roles' => [
        'pos' => 'Kasa',
        'waiter' => 'Garson bilgisayarı',
        'kitchen' => 'Mutfak ekranı',
    ],
    'errors' => [
        'unauthenticated' => 'Bu cihazın bağlantısı geçersiz. menitra.com panelinden yeni bir eşleştirme kodu alın.',
        'invalid_code' => 'Kod geçersiz veya süresi dolmuş. menitra.com panelinden yeni bir kod oluşturun.',
        'tenant_unavailable' => 'İşletme hesabı şu an kullanılamıyor.',
        'location_unavailable' => 'Bu cihazın bağlı olduğu şube artık yok.',
        'feature_unavailable' => 'Masaüstü kasa (POS) aboneliğinizde yok.',
        'name' => 'Cihaz adı 1–:max karakter olmalı.',
    ],
];
