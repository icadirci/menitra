<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * The table token is invalid or expired, or its table code is gone: the
 * guest has to scan the table's QR code again.
 */
final class InvalidTableTokenException extends RuntimeException {}
