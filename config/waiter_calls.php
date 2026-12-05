<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Waiter calls from table QR menus
|--------------------------------------------------------------------------
|
| docs/architecture/notifications.md. The table token is added to the QR
| redirect's URL fragment and proves a recent scan of a table code.
|
*/

return [
    // Lifetime of a table token in seconds (a visit; the guest scans again after).
    'token_ttl' => (int) env('WAITER_CALL_TOKEN_TTL', 4 * 60 * 60),

    // A repeated call for the same table and reason inside this window is
    // answered as sent but not recorded again.
    'repeat_window' => 60,

    // Calls per minute per IP address (throttle:waiter-call).
    'rate_limit' => 10,

    // History is pruned after this many days.
    'retention_days' => 90,
];
