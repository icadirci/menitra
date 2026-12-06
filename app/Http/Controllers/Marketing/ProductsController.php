<?php

declare(strict_types=1);

namespace App\Http\Controllers\Marketing;

use App\Http\Controllers\Controller;
use App\Services\Marketing\MarketingContent;
use App\Support\Money;
use Illuminate\Contracts\View\View;

/**
 * Products page (/urunler ↔ /en/products): QR menu, till, waiter app,
 * kitchen display and panel. Prices from /admin (plans, restaurant app).
 */
class ProductsController extends Controller
{
    public function __invoke(MarketingContent $content): View
    {
        $cheapest = $content->plans()->sortBy(fn ($plan) => $plan->monthly->minor)->first();
        $app = $content->restaurantApp();

        return view('marketing.products', [
            'cheapestPlan' => $cheapest,
            'restaurantApp' => $app,
            // Cheapest plan + the restaurant app for one branch ("from" price of the full package).
            'withAppFrom' => $cheapest && $app && $cheapest->monthly->currency === $app->monthly->currency
                ? Money::fromMinor($cheapest->monthly->minor + $app->monthly->minor, $app->monthly->currency)
                : null,
        ]);
    }
}
