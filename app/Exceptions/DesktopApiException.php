<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * An expected refusal of the desktop API, rendered as
 * {"error": "<code>", "message": "<translated>"} (docs/architecture/desktop-api.md § Errors).
 * Not reported (an HttpException): these are normal client states (revoked
 * device, lapsed plan).
 */
class DesktopApiException extends HttpException
{
    public function __construct(int $status, public readonly string $errorCode)
    {
        parent::__construct($status, __("desktop.errors.{$errorCode}"));
    }

    public static function unauthenticated(): self
    {
        return new self(401, 'unauthenticated');
    }

    public static function invalidCode(): self
    {
        return new self(422, 'invalid_code');
    }

    public static function tenantUnavailable(): self
    {
        return new self(403, 'tenant_unavailable');
    }

    public static function locationUnavailable(): self
    {
        return new self(403, 'location_unavailable');
    }

    public static function featureUnavailable(): self
    {
        return new self(403, 'feature_unavailable');
    }

    public function render(): JsonResponse
    {
        return response()
            ->json(['error' => $this->errorCode, 'message' => $this->getMessage()], $this->getStatusCode())
            ->header('Cache-Control', 'no-store');
    }
}
