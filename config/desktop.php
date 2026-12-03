<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Menitra Desktop API
|--------------------------------------------------------------------------
|
| See docs/architecture/desktop-api.md.
|
*/

return [

    // Minutes a pairing code created in /app stays valid (single use).
    'pairing_code_ttl' => (int) env('DESKTOP_PAIRING_CODE_TTL', 10),

    // Requests per minute: /pair per IP, authenticated routes per device.
    'pair_rate_limit' => (int) env('DESKTOP_PAIR_RATE_LIMIT', 10),
    'rate_limit' => (int) env('DESKTOP_RATE_LIMIT', 300),

    // VAT (KDV) rates a category or item may have, in percent, and the
    // default for new categories (Turkey: food and soft drinks 10, alcohol 20).
    'vat_rates' => [1, 10, 20],
    'default_vat_rate' => 10,

];
