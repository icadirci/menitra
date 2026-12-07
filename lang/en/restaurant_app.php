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

    'register' => [
        'title' => 'Restaurant app',
        'add' => 'Add the till, waiter and kitchen apps',
        'add_help' => ':pos till, :waiters waiter devices and :kitchen kitchen display included per branch.',
        'branches' => 'Branches using the app',
        'extra_pos' => 'Extra till',
        'extra_waiter' => 'Extra waiter device',
        'extra_kitchen' => 'Extra kitchen / bar display',
        'single_branch' => 'The selected plan covers one branch; switch to Multi-Branch for more.',
        'monthly' => 'App, monthly (VAT included)',
        'trial_note' => 'During the trial you can pair as many devices as you like. You can change your choice when you pay; if more devices are paired than you choose, we show which ones will be suspended before you pay.',
    ],

    'checkout' => [
        'section' => 'Restaurant app',
        'section_help' => 'Add the till, waiter and kitchen apps to this payment. The amount depends on the branches and devices.',
        'section_help_active' => 'Adding branches or devices is charged now for the remaining days of the current period.',
        'decrease_note' => 'Decreases and removal are made on the subscription page and apply at the period end; there are no refunds.',
        'devices_note' => 'If more devices are paired than you choose, the excess is suspended once the payment is confirmed; you pick which keep working on the Desktop devices page.',
        'summary_app' => 'Restaurant app (:count branches)',
        'summary_devices' => 'Extra devices',
        'suspend_title' => 'Some devices will be suspended',
        'suspend_some' => 'Your choice covers fewer devices than are paired. Once the payment is confirmed these devices are suspended: :devices. Suspended devices keep uploading their sales; you can change which ones work on the Desktop devices page or add devices.',
        'suspend_all' => '{1} Without the restaurant app your paired device stops working.|[2,*] Without the restaurant app your :count paired devices stop working.',
        'upgrade_title' => 'Restaurant app addition',
    ],

    'subscription' => [
        'title' => 'Restaurant app',
        'none' => 'The till, waiter and kitchen apps are not part of your subscription.',
        'trial_unlimited' => 'During the trial you can pair as many devices as you like. The limits below apply once you pay.',
        'unlimited_in_trial' => 'Unlimited in the trial · :count after payment',
        'choose_help' => 'During the trial you can change your choice at any time; the amount is calculated when you pay.',
        'decrease_help' => 'The change applies at the end of the current period. Until then you keep your current branches and devices; there are no refunds.',
        'pending_change' => 'From :date it continues as :summary.',
        'pending_removal' => 'The restaurant app will be removed from your subscription on :date.',
        'locations_help' => '{1} The app can be used in one branch.|[2,*] You can choose up to :count branches.',
        'fields' => [
            'branches' => 'Branches',
            'pos' => 'Tills',
            'waiter' => 'Waiter devices',
            'kitchen' => 'Kitchen / bar displays',
            'locations' => 'Branches using the app',
            'locations_free' => ':count branch slot(s) not used yet.',
            'remove' => 'Remove the app completely at the period end',
        ],
        'summary' => [
            'branches' => '{1} :count branch|[2,*] :count branches',
            'extra_pos' => '+:count till',
            'extra_waiter' => '+:count waiter device',
            'extra_kitchen' => '+:count kitchen display',
        ],
        'actions' => [
            'add' => 'Add the app',
            'change' => 'Change choice',
            'increase' => 'Add branches or devices',
            'decrease' => 'Decrease or remove',
            'withdraw' => 'Withdraw the scheduled change',
            'locations' => 'Choose branches',
        ],
        'notifications' => [
            'saved' => 'Restaurant app updated.',
            'scheduled' => 'The change will apply at the period end.',
            'withdrawn' => 'The scheduled change was withdrawn.',
        ],
    ],

    'receipt' => [
        'included' => 'restaurant app included (:summary)',
    ],

    'errors' => [
        'quantity' => 'The quantity must be between :min and :max.',
        'branches_over_plan' => 'Your plan includes at most :max branches.',
        'not_in_trial' => 'The choice can only be changed directly during the trial; adding is done on the payment page.',
        'not_offered' => 'The restaurant app can not be added at the moment.',
        'no_paid_period' => 'A decrease can only be scheduled during a running paid period.',
        'increase_is_payment' => 'Adding branches or devices is done on the payment page.',
        'no_add_on' => 'Your subscription has no restaurant app.',
        'locations_invalid' => 'Choose valid branches.',
        'locations_over' => 'You can choose at most :max branches.',
    ],

];
