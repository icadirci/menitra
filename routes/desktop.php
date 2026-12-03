<?php

declare(strict_types=1);

use App\Http\Controllers\Desktop\CatalogController;
use App\Http\Controllers\Desktop\PairDeviceController;
use App\Http\Controllers\Desktop\SessionController;
use App\Http\Middleware\AuthenticateDesktopDevice;
use App\Http\Middleware\ForceJsonResponse;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Menitra Desktop API (central domain only)
|--------------------------------------------------------------------------
|
| docs/architecture/desktop-api.md. Registered without the `web` group
| (bootstrap/app.php): no session, cookies or CSRF. Devices authenticate
| with a bearer token (AuthenticateDesktopDevice), which also sets
| TenantContext. JSON only, never cached.
|
*/

Route::domain(config('tenancy.central_domain'))
    ->prefix('api/desktop/v1')
    ->name('desktop.')
    ->middleware(ForceJsonResponse::class)
    ->group(function (): void {
        Route::post('pair', PairDeviceController::class)->middleware('throttle:desktop-pair')->name('pair');

        Route::middleware(['throttle:desktop', AuthenticateDesktopDevice::class.':'.AuthenticateDesktopDevice::ANY_PLAN])->group(function (): void {
            Route::get('session', [SessionController::class, 'show'])->name('session.show');
            Route::delete('session', [SessionController::class, 'destroy'])->name('session.destroy');
        });

        // Routes below need desktop_pos in the live plan.
        Route::middleware(['throttle:desktop', AuthenticateDesktopDevice::class])->group(function (): void {
            Route::get('catalog', CatalogController::class)->name('catalog');
        });
    });
