<?php

declare(strict_types=1);

// "Restaurant & Café App" add-on: /admin pricing page.
return [

    'admin' => [
        'title' => 'Restaurant app price',
        'subheading' => 'Add-on price of the till, waiter and kitchen apps. Used for new purchases; running periods keep the price they were bought at.',
        'visibility' => 'Visibility',
        'is_public' => 'Show on the website',
        'is_public_help' => 'When off, the pricing and home pages don’t show the restaurant app price.',
        'is_early_access' => 'Early access',
        'is_early_access_help' => 'When on, the website shows an “Early access” badge and links to a demo request instead of downloads.',
        'prices' => 'Prices',
        'prices_help' => 'Monthly, VAT included. Yearly price = monthly price × the number of months below.',
        'monthly_amount' => 'First branch, monthly',
        'monthly_amount_positive' => 'The monthly price must be greater than zero.',
        'additional_branch_amount' => 'Each further branch (monthly)',
        'additional_branch_amount_help' => 'Discounted price per branch for multi-branch purchases. Equal to the first branch means no discount.',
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

    'errors' => [
        'quantity' => 'The quantity must be between :min and :max.',
        'branches_over_plan' => 'Your plan includes at most :max branches.',
    ],

];
