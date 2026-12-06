<?php

declare(strict_types=1);

namespace App\Services\Pos;

use RuntimeException;

/**
 * A sales operation the server can't apply (unknown check, closed check,
 * invalid payload, …). Recorded as rejected with the code; the device drops
 * it and the feed brings the server's state back.
 */
final class PosOperationRejected extends RuntimeException
{
    public function __construct(public readonly string $code_)
    {
        parent::__construct($code_);
    }
}
