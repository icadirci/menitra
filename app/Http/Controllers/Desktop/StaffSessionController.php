<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Desktop\Concerns\DesktopContext;
use App\Http\Middleware\AuthenticatePosStaff;
use App\Http\Requests\Desktop\StartStaffSessionRequest;
use App\Services\Pos\PosStaffSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * POST /api/desktop/v1/staff-sessions (PIN → staff token) and
 * DELETE /staff-sessions (sign-out with X-Staff-Token).
 */
class StaffSessionController extends Controller
{
    use DesktopContext;

    public function store(StartStaffSessionRequest $request, PosStaffSessionService $sessions): JsonResponse
    {
        [$session, $token] = $sessions->start($this->device($request), $request->validated('staff_id'), $request->validated('pin'));

        return response()->json([
            'token' => $token,
            'expires_at' => $session->expires_at->utc()->toIso8601ZuluString(),
            'staff' => ['id' => $session->staff->public_id, 'name' => $session->staff->name, 'role' => $session->staff->role->value],
        ], 201);
    }

    public function destroy(Request $request, PosStaffSessionService $sessions): Response
    {
        $session = $sessions->resolve($this->device($request), (string) $request->header(AuthenticatePosStaff::HEADER, ''));

        if ($session !== null) {
            $sessions->end($session);
        }

        return response()->noContent();
    }
}
