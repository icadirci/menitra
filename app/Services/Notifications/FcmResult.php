<?php

declare(strict_types=1);

namespace App\Services\Notifications;

/**
 * Outcome of one FCM send (FcmClient::send()).
 */
enum FcmResult
{
    case Sent;

    /** The token is no longer valid (app removed, token rotated): forget it. */
    case InvalidToken;

    /** Anything else (FCM unavailable, quota, configuration): logged, not retried. */
    case Failed;
}
