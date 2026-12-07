<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\DesktopDeviceRole;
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
    /**
     * @param  array<string, mixed>  $replace
     * @param  array<string, mixed>  $details  extra JSON fields (device_limit: role, limit)
     */
    public function __construct(int $status, public readonly string $errorCode, array $replace = [], public readonly array $details = [])
    {
        parent::__construct($status, __("desktop.errors.{$errorCode}", $replace));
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

    /**
     * Pairing: the role's device limit of the restaurant app add-on is reached.
     */
    public static function deviceLimit(DesktopDeviceRole $role, int $limit): self
    {
        return new self(403, 'device_limit', ['role' => $role->label(), 'limit' => $limit], ['role' => $role->value, 'limit' => $limit]);
    }

    /**
     * The device is paired but over the add-on's limits (or outside its branches).
     */
    public static function deviceSuspended(): self
    {
        return new self(403, 'device_suspended');
    }

    public static function invalidPin(): self
    {
        return new self(422, 'invalid_pin');
    }

    public static function pinLocked(int $seconds): self
    {
        return new self(429, 'pin_locked', ['seconds' => $seconds]);
    }

    public static function staffUnauthenticated(): self
    {
        return new self(401, 'staff_unauthenticated');
    }

    public static function staffForbidden(): self
    {
        return new self(403, 'staff_forbidden');
    }

    public static function deviceForbidden(): self
    {
        return new self(403, 'device_forbidden');
    }

    public static function notFound(): self
    {
        return new self(404, 'not_found');
    }

    public static function menuShared(): self
    {
        return new self(403, 'menu_shared');
    }

    public static function posMenuMissing(): self
    {
        return new self(422, 'pos_menu_missing');
    }

    public static function staffSelf(): self
    {
        return new self(422, 'staff_self');
    }

    public function render(): JsonResponse
    {
        return response()
            ->json(['error' => $this->errorCode, 'message' => $this->getMessage(), ...$this->details], $this->getStatusCode())
            ->header('Cache-Control', 'no-store');
    }
}
