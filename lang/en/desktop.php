<?php

declare(strict_types=1);

// Menitra Desktop API (docs/architecture/desktop-api.md).
return [
    'roles' => [
        'pos' => 'Till',
        'waiter' => 'Waiter computer',
        'kitchen' => 'Kitchen display',
    ],
    'errors' => [
        'unauthenticated' => 'This device is no longer connected. Create a new pairing code in the menitra.com panel.',
        'invalid_code' => 'The code is invalid or has expired. Create a new one in the menitra.com panel.',
        'tenant_unavailable' => 'The business account is not available right now.',
        'location_unavailable' => 'The branch this device belongs to no longer exists.',
        'feature_unavailable' => 'Desktop POS is not included in your subscription.',
        'name' => 'The device name must be 1–:max characters.',
    ],
];
