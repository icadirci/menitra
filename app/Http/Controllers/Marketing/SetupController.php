<?php

declare(strict_types=1);

namespace App\Http\Controllers\Marketing;

use App\Enums\SetupDeviceRole;
use App\Http\Controllers\Controller;
use App\Models\ShopProduct;
use App\Services\Marketing\MarketingContent;
use App\Services\Marketing\PricingPlan;
use App\Services\Shop\ShopCatalog;
use App\Support\MarketingUrl;
use App\Support\TurkishProvinces;
use Illuminate\Contracts\View\View;

/**
 * Setup wizard ("Kafeni dijitale taşı", docs/architecture/setup-wizard.md):
 * which plan, add-on and devices a business needs. Display only: the wizard
 * runs in the browser and builds links (registration hint, prefilled quote);
 * amounts are in minor units and priced again on the server at registration.
 */
class SetupController extends Controller
{
    public function __invoke(MarketingContent $content, ShopCatalog $shop): View
    {
        $plans = $content->plans();
        $app = $content->restaurantApp();
        $settings = $shop->settings();
        $onsite = $settings->onsite_setup_enabled ? [
            'home' => $settings->onsite_setup_home_province,
            'homeAmount' => $settings->onsite_setup_home_amount,
            'amount' => $settings->onsite_setup_amount,
        ] : null;

        return view('marketing.setup', [
            'restaurantApp' => $app,
            'onsite' => $onsite,
            'shopOpen' => $shop->isOpen(),
            'wizard' => $plans->isEmpty() ? null : [
                'plans' => $plans->map(fn (PricingPlan $plan): array => $plan->toCalculator())->values()->all(),
                'app' => $app ? [
                    'rates' => $app->calculatorAmounts(),
                    'includedWaiters' => $app->includedWaiters,
                ] : null,
                'currency' => $plans->first()->monthly->currency,
                'locale' => str_replace('_', '-', app()->getLocale()),
                'onsite' => $onsite,
                'provinces' => TurkishProvinces::ALL,
                // What we can supply per wizard role (first device on sale per role, first QR stand).
                'products' => $this->products($shop),
                // Sets the wizard prefers when every role they cover is needed (display order).
                'bundles' => $shop->bundles()->map(fn (ShopProduct $bundle): array => [
                    ...$this->product($bundle),
                    'roles' => $bundle->coveredRoles(),
                    'contents' => $bundle->contentsText(),
                ])->values()->all(),
                'urls' => [
                    'register' => route('register'),
                    'contact' => MarketingUrl::to('contact'),
                ],
                'text' => [
                    ...__('marketing.setup.js'),
                    'devices' => array_map(fn (array $device): string => $device['title'], __('marketing.setup.devices')),
                ],
            ],
        ]);
    }

    /**
     * @return array<string, array{id: string, name: string, price: int, max: int, image: ?string, availability: ?string}>
     */
    private function products(ShopCatalog $shop): array
    {
        $products = [];

        foreach (SetupDeviceRole::cases() as $role) {
            if ($product = $shop->recommended($role)) {
                $products[$role->value] = $this->product($product);
            }
        }

        $stand = $shop->stands()->first(fn (ShopProduct $product): bool => $product->availableQuantity() > 0);

        if ($stand !== null) {
            $products['qr_stand'] = $this->product($stand);
        }

        return $products;
    }

    /**
     * @return array{id: string, name: string, price: int, max: int, image: ?string, availability: ?string}
     */
    private function product(ShopProduct $product): array
    {
        return [
            'id' => $product->public_id,
            'name' => (string) $product->translate()?->name,
            'price' => $product->price_amount,
            'max' => $product->availableQuantity(),
            'image' => $product->imageUrl(),
            'availability' => $product->availabilityText(),
        ];
    }
}
