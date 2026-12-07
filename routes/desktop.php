<?php

declare(strict_types=1);

use App\Http\Controllers\Desktop\AreaController;
use App\Http\Controllers\Desktop\CatalogController;
use App\Http\Controllers\Desktop\CategoryController;
use App\Http\Controllers\Desktop\FeedController;
use App\Http\Controllers\Desktop\ItemController;
use App\Http\Controllers\Desktop\NotificationController;
use App\Http\Controllers\Desktop\OperationController;
use App\Http\Controllers\Desktop\PairDeviceController;
use App\Http\Controllers\Desktop\PosSettingsController;
use App\Http\Controllers\Desktop\PushTokenController;
use App\Http\Controllers\Desktop\SessionController;
use App\Http\Controllers\Desktop\StaffController;
use App\Http\Controllers\Desktop\StaffSessionController;
use App\Http\Controllers\Desktop\TableController;
use App\Http\Middleware\AuthenticateDesktopDevice;
use App\Http\Middleware\AuthenticatePosStaff;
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

            // Sales (D5/D6): never refused for plan reasons, so sales data is never lost.
            Route::post('operations', OperationController::class)->name('operations');
            Route::get('feed', FeedController::class)->name('feed');
        });

        // Routes below need the restaurant app add-on and a device that isn't suspended.
        Route::middleware(['throttle:desktop', AuthenticateDesktopDevice::class])->group(function (): void {
            Route::get('catalog', CatalogController::class)->name('catalog');
            Route::get('notifications', NotificationController::class)->name('notifications');
            Route::put('push-token', [PushTokenController::class, 'update'])->name('push-token.update');
            Route::delete('push-token', [PushTokenController::class, 'destroy'])->name('push-token.destroy');

            Route::post('staff-sessions', [StaffSessionController::class, 'store'])->name('staff-sessions.store');
            Route::delete('staff-sessions', [StaffSessionController::class, 'destroy'])->name('staff-sessions.destroy');

            // Management writes: a till device and a manager's staff session.
            Route::middleware(AuthenticatePosStaff::class)->group(function (): void {
                Route::post('areas', [AreaController::class, 'store'])->name('areas.store');
                Route::patch('areas/{area}', [AreaController::class, 'update'])->whereNumber('area')->name('areas.update');
                Route::delete('areas/{area}', [AreaController::class, 'destroy'])->whereNumber('area')->name('areas.destroy');

                Route::post('tables', [TableController::class, 'store'])->name('tables.store');
                Route::put('tables/layout', [TableController::class, 'layout'])->name('tables.layout');
                Route::patch('tables/{table}', [TableController::class, 'update'])->whereNumber('table')->name('tables.update');
                Route::delete('tables/{table}', [TableController::class, 'destroy'])->whereNumber('table')->name('tables.destroy');

                Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
                Route::put('categories/order', [CategoryController::class, 'order'])->name('categories.order');
                Route::patch('categories/{category}', [CategoryController::class, 'update'])->whereNumber('category')->name('categories.update');
                Route::delete('categories/{category}', [CategoryController::class, 'destroy'])->whereNumber('category')->name('categories.destroy');

                Route::post('items', [ItemController::class, 'store'])->name('items.store');
                Route::put('items/{item}', [ItemController::class, 'update'])->whereAlphaNumeric('item')->name('items.update');
                Route::put('items/{item}/sold-out', [ItemController::class, 'soldOut'])->whereAlphaNumeric('item')->name('items.sold-out');
                Route::delete('items/{item}', [ItemController::class, 'destroy'])->whereAlphaNumeric('item')->name('items.destroy');

                Route::post('staff', [StaffController::class, 'store'])->name('staff.store');
                Route::patch('staff/{staff}', [StaffController::class, 'update'])->whereAlphaNumeric('staff')->name('staff.update');
                Route::put('staff/{staff}/pin', [StaffController::class, 'pin'])->whereAlphaNumeric('staff')->name('staff.pin');
                Route::delete('staff/{staff}', [StaffController::class, 'destroy'])->whereAlphaNumeric('staff')->name('staff.destroy');

                Route::patch('pos-settings', PosSettingsController::class)->name('pos-settings');
            });
        });
    });
