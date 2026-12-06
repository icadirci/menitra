<?php

declare(strict_types=1);

// "Restaurant & Café App" add-on: /admin pricing page.
return [

    'admin' => [
        'title' => 'Restaurant app price',
        'subheading' => 'Add-on price of the till, waiter and kitchen apps. Shown on the website only for now; not yet added to subscriptions.',
        'visibility' => 'Visibility',
        'is_public' => 'Show on the website',
        'is_public_help' => 'When off, the pricing and home pages don’t show the restaurant app price.',
        'is_early_access' => 'Early access',
        'is_early_access_help' => 'When on, the website shows an “Early access” badge and links to a demo request instead of downloads.',
        'prices' => 'Prices',
        'prices_help' => 'Per branch, monthly, VAT included. Yearly price = monthly price × the number of months below.',
        'monthly_amount' => 'Monthly price per branch',
        'monthly_amount_positive' => 'The monthly price must be greater than zero.',
        'yearly_months' => 'Months paid on yearly billing',
        'yearly_months_help' => '8 = a yearly payment covers 12 months for the price of 8 (same as the QR menu plans).',
        'extra_pos_amount' => 'Extra till (monthly)',
        'extra_waiter_amount' => 'Extra waiter device (monthly)',
        'extra_kitchen_amount' => 'Extra kitchen / bar display (monthly)',
        'included' => 'Devices included per branch',
        'included_pos_devices' => 'Till',
        'included_waiter_devices' => 'Waiter devices',
        'included_kitchen_displays' => 'Kitchen / bar displays',
    ],

];
