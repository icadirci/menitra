<?php

declare(strict_types=1);

namespace App\Http\Controllers\Marketing;

use App\Enums\SetupDeviceRole;
use App\Enums\TenantRole;
use App\Filament\App\Pages\Shop;
use App\Http\Controllers\Controller;
use App\Models\ShopProduct;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\Marketing\MarketingContent;
use App\Services\Marketing\PricingPlan;
use App\Services\Shop\ShopCatalog;
use App\Support\MarketingUrl;
use App\Support\TurkishProvinces;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Setup wizard ("Kafeni dijitale taşı", docs/architecture/setup-wizard.md):
 * which plan, add-on and devices a business needs. Display only: the wizard
 * runs in the browser and builds links (registration hint, prefilled quote);
 * amounts are in minor units and priced again on the server at registration.
 */
class SetupController extends Controller
{
    public function __invoke(Request $request, MarketingContent $content, ShopCatalog $shop): View
    {
        $user = $request->user();
        $shopUrl = $user instanceof User && $shop->isOpen() ? $this->ownerShopUrl($user) : null;
        $recommended = $this->recommendedProducts($shop);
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
            // Signed-in visitors can't register again: owners go to their shop, others are told so.
            'account' => $user === null ? null : ($shopUrl !== null ? 'owner' : 'other'),
            // One details dialog per product the wizard can recommend (server-rendered).
            'detailProducts' => collect($recommended)->merge($shop->bundles())->unique('id')->values(),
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
                'products' => array_map($this->product(...), $recommended),
                // Sets the wizard prefers when every role they cover is needed (display order).
                'bundles' => $shop->bundles()->map(fn (ShopProduct $bundle): array => [
                    ...$this->product($bundle),
                    'roles' => $bundle->coveredRoles(),
                    'contents' => $bundle->contentsText(),
                ])->values()->all(),
                'urls' => [
                    'register' => route('register'),
                    'contact' => MarketingUrl::to('contact'),
                    'shop' => $shopUrl,
                ],
                'text' => [
                    ...__('marketing.setup.js'),
                    'devices' => array_map(fn (array $device): string => $device['title'], __('marketing.setup.devices')),
                ],
            ],
        ]);
    }

    /**
     * What we can supply per wizard role: the first device on sale per role, the first QR stand.
     *
     * @return array<string, ShopProduct>
     */
    private function recommendedProducts(ShopCatalog $shop): array
    {
        $products = [];

        foreach (SetupDeviceRole::cases() as $role) {
            if ($product = $shop->recommended($role)) {
                $products[$role->value] = $product;
            }
        }

        $stand = $shop->stands()->first(fn (ShopProduct $product): bool => $product->availableQuantity() > 0);

        if ($stand !== null) {
            $products['qr_stand'] = $stand;
        }

        return $products;
    }

    /**
     * The shop of the first active business the user owns, or null (staff,
     * platform users). Shop::canAccess() checks the owner again there.
     */
    private function ownerShopUrl(User $user): ?string
    {
        $membership = $user->memberships()->active()->where('role', TenantRole::Owner)->with('tenant')->orderBy('id')->get()
            ->first(fn (TenantMembership $membership): bool => $membership->tenant?->isActive() === true);

        return $membership === null ? null : Shop::getUrl(panel: 'app', tenant: $membership->tenant);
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
