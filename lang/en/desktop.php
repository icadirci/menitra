<?php

declare(strict_types=1);

// Menitra Desktop API (docs/architecture/desktop-api.md).
return [
    // Push notifications to phones (SendStaffPush); title = table name.
    'push' => [
        'waiter_call' => 'Calling a waiter',
        'bill_request' => 'Asking for the bill',
        'order_ready' => 'Order is ready',
        'no_table' => 'Table',
    ],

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
    // FeatureGate::ensureCanPairDevice() refusals, shown in /app.
    'pairing_refused' => [
        'app_required' => 'Add the restaurant app to your subscription to pair devices.',
        'app_inactive' => 'Your subscription is in its grace period: pay to pair new devices.',
        'location_not_covered' => 'The restaurant app does not cover this branch. Choose its branches on the subscription page.',
        'device_limit' => 'The device limit for :role is reached (:limit). Add devices on the subscription page or disconnect another device.',
    ],

    'errors' => [
        'unauthenticated' => 'This device is no longer connected. Create a new pairing code in the menitra.com panel.',
        'invalid_code' => 'The code is invalid or has expired. Create a new one in the menitra.com panel.',
        'tenant_unavailable' => 'The business account is not available right now.',
        'location_unavailable' => 'The branch this device belongs to no longer exists.',
        'feature_unavailable' => 'The restaurant app is not part of your subscription, or your subscription has ended. Add or renew it on the subscription page.',
        'device_limit' => 'The device limit for :role is reached (:limit). Add devices on the subscription page or disconnect another device.',
        'device_suspended' => 'This device is suspended because it is over your restaurant app device limit. Its sales are still uploaded; resume it on the Desktop devices page at menitra.com.',
        'name' => 'The name must be 1–:max characters.',
        'vat_rate' => 'The VAT rate must be one of: :rates.',
        'pin' => 'The PIN must be 4 digits.',
        'table_unknown' => 'The table was not found at this branch.',
        'area_unknown' => 'The area was not found at this branch.',
        'area_name_taken' => 'An area named “:name” already exists.',
        'menu_not_attached' => 'This menu is not attached to the branch.',
        'invalid_pin' => 'Wrong PIN.',
        'pin_locked' => 'Too many wrong PINs. Try again in :seconds seconds.',
        'staff_unauthenticated' => 'A manager sign-in is required. Lock the app and sign in again with your PIN.',
        'staff_forbidden' => 'This needs a manager.',
        'device_forbidden' => 'This can only be done on a till device.',
        'not_found' => 'Not found at this branch.',
        'menu_shared' => 'This menu is used by other branches too; change it on menitra.com.',
        'pos_menu_missing' => 'Choose a menu for new categories in the branch POS settings on menitra.com.',
        'staff_self' => 'You can\'t delete or deactivate yourself or change your own role.',
    ],
];
