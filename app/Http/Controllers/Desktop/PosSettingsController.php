<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Desktop\Concerns\DesktopContext;
use App\Http\Requests\Desktop\PosSettingsRequest;
use App\Services\Pos\LocationPosSettingsService;
use Illuminate\Http\Response;

/**
 * PATCH /api/desktop/v1/pos-settings (manager staff session): receipt
 * details and service charge of the device's branch.
 */
class PosSettingsController extends Controller
{
    use DesktopContext;

    public function __invoke(PosSettingsRequest $request, LocationPosSettingsService $settings): Response
    {
        $settings->save($this->location($request), $request->validated());

        return response()->noContent();
    }
}
