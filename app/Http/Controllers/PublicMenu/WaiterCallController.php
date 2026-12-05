<?php

declare(strict_types=1);

namespace App\Http\Controllers\PublicMenu;

use App\Exceptions\InvalidTableTokenException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveTenantFromRequest;
use App\Http\Requests\PublicMenu\WaiterCallRequest;
use App\Services\WaiterCalls\GuestWaiterCallService;
use Illuminate\Http\JsonResponse;

/**
 * POST /waiter-calls on a public menu host (docs/architecture/notifications.md):
 * "call a waiter" / "ask for the bill" from a table QR menu. Stateless (no
 * session, cookies or CSRF, like the menu pages); the signed table token is
 * the proof of a recent scan.
 */
class WaiterCallController extends Controller
{
    public function __invoke(WaiterCallRequest $request, GuestWaiterCallService $calls): JsonResponse
    {
        try {
            $calls->call(ResolveTenantFromRequest::tenant($request), (string) $request->validated('token'), $request->reason());
        } catch (InvalidTableTokenException) {
            return $this->json(['error' => 'table_token_invalid'], 422);
        }

        return $this->json(['status' => 'sent'], 202);
    }

    /**
     * @param  array<string, string>  $body
     */
    private function json(array $body, int $status): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store');
    }
}
