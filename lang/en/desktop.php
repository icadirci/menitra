<?php

declare(strict_types=1);

// Menitra Desktop API (docs/architecture/desktop-api.md).
return [
    'roles' => [
        'pos' => 'Till',
        'waiter' => 'Waiter computer',
        'kitchen' => 'Kitchen display',
    ],
    'stations' => [
        'hot' => 'Hot kitchen',
        'cold' => 'Cold kitchen',
        'grill' => 'Grill',
        'bar' => 'Bar',
    ],
    'staff_roles' => [
        'manager' => 'Manager',
        'cashier' => 'Cashier',
        'waiter' => 'Waiter',
        'kitchen' => 'Kitchen',
    ],
    'errors' => [
        'unauthenticated' => 'This device is no longer connected. Create a new pairing code in the menitra.com panel.',
        'invalid_code' => 'The code is invalid or has expired. Create a new one in the menitra.com panel.',
        'tenant_unavailable' => 'The business account is not available right now.',
        'location_unavailable' => 'The branch this device belongs to no longer exists.',
        'feature_unavailable' => 'Desktop POS is not included in your subscription.',
        'name' => 'The name must be 1–:max characters.',
        'vat_rate' => 'The VAT rate must be one of: :rates.',
        'pin' => 'The PIN must be 4 digits.',
        'table_unknown' => 'The table was not found at this branch.',
        'area_unknown' => 'The area was not found at this branch.',
        'area_name_taken' => 'An area named “:name” already exists.',
        'menu_not_attached' => 'This menu is not attached to the branch.',
    ],
];
