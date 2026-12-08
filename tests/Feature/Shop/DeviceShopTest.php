<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Enums\SetupDeviceRole;
use App\Enums\ShopOrderStatus;
use App\Enums\ShopProductKind;
use App\Enums\ShopStockStatus;
use App\Exceptions\CheckoutNotAllowedException;
use App\Filament\Admin\Resources\ShopProducts\Pages\CreateShopProduct;
use App\Filament\App\Pages\Shop;
use App\Filament\App\Pages\ShopCheckout;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\QrCode;
use App\Models\ShopCartItem;
use App\Models\ShopOrder;
use App\Models\ShopProduct;
use App\Models\ShopSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shop\ShopCart;
use App\Services\Shop\ShopCatalog;
use App\Services\Shop\ShopCheckoutService;
use App\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\BuildsBilling;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * Devices in the shop and on-site installation (docs/architecture/
 * setup-wizard.md § S2): product kinds and stock states, the wizard's
 * recommendations, registration with the wizard's cart and the
 * installation fee priced from the delivery province.
 */
class DeviceShopTest extends TestCase
{
    use BuildsBilling, BuildsMenus, RefreshDatabase;

    private const array ADDRESS = [
        'recipient' => 'Ayşe Yaman',
        'phone' => '0535 000 00 00',
        'address' => 'Moda Cad. No: 12 Kat: 1',
        'district' => 'Kadıköy',
        'city' => 'İstanbul',
        'postal_code' => '34710',
    ];

    private Tenant $tenant;

    private User $owner;

    private QrCode $code;

    private ShopProduct $stand;

    private ShopProduct $till;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->fakeGateway();
        $this->tenant = $this->subscribedTenant('konak');
        $this->owner = $this->ownerOf($this->tenant);
        $this->code = $this->inTenant($this->tenant, fn (): QrCode => QrCode::query()->create(['location_id' => $this->location($this->tenant, 'moda', true)->getKey(), 'label' => 'Moda']));
        $this->billingProfile($this->tenant);
        ShopSetting::current()->fill(['is_enabled' => true, 'shipping_amount' => 5000, 'free_shipping_from' => 2_000_000])->save();
        $this->stand = $this->product('Ahşap stand', ['price_amount' => 12000]);
        $this->till = $this->product('Dokunmatik POS', ['kind' => ShopProductKind::Device, 'setup_role' => SetupDeviceRole::PosPc, 'price_amount' => 1_450_000, 'max_per_order' => 10]);
    }

    private function product(string $name, array $attributes = []): ShopProduct
    {
        $product = ShopProduct::query()->create([...['is_active' => true, 'max_per_order' => 50], ...$attributes]);
        $product->translations()->create(['locale' => 'tr', 'name' => $name]);
        $this->fresh();

        return $product->fresh();
    }

    /** Scoped services memoise per request; tests change data between calls. */
    private function fresh(): void
    {
        $this->app->forgetScopedInstances();
        $this->app->forgetInstance(ShopCatalog::class);
    }

    private function addDevice(int $quantity = 1, ?ShopProduct $product = null): void
    {
        $this->inTenant($this->tenant, fn () => app(ShopCart::class)->add($this->tenant, $this->owner, $product ?? $this->till, $quantity));
    }

    private function inPanel(string $component): Testable
    {
        $this->actingAs($this->owner);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->tenant);
        app(TenantContext::class)->set($this->tenant);

        return Livewire::test($component);
    }

    public function test_devices_are_never_personalised_and_only_devices_fill_a_wizard_slot(): void
    {
        $device = $this->product('Yazıcı', ['kind' => ShopProductKind::Device, 'setup_role' => SetupDeviceRole::ReceiptPrinter, 'is_personalized' => true, 'price_amount' => 300_000]);
        $this->assertFalse($device->is_personalized);

        $this->stand->update(['setup_role' => SetupDeviceRole::PosPc]);
        $this->assertNull($this->stand->fresh()->setup_role);

        $this->expectException(QueryException::class);
        DB::table('shop_products')->where('id', $this->stand->getKey())->update(['setup_role' => 'pos_pc']);
    }

    public function test_stock_states_decide_availability_and_stock_taking(): void
    {
        $this->till->update(['stock_status' => ShopStockStatus::OnOrder, 'stock_quantity' => 0, 'supply_days' => 5]);
        $this->assertSame(10, $this->till->fresh()->availableQuantity(), 'On order ignores the stock count.');
        $this->assertSame(__('shop.on_order_days', ['days' => 5]), $this->till->fresh()->availabilityText());

        $this->till->update(['stock_status' => ShopStockStatus::OutOfStock]);
        $this->assertSame(0, $this->till->fresh()->availableQuantity());
        $this->assertSame(__('shop.sold_out'), $this->till->fresh()->availabilityText());

        $this->till->update(['stock_status' => ShopStockStatus::InStock, 'stock_quantity' => 3]);
        $this->assertSame(3, $this->till->fresh()->availableQuantity());
        $this->assertNull($this->till->fresh()->availabilityText());

        // Paying takes stock only from counted products in stock.
        $onOrder = $this->product('Mutfak ekranı', ['kind' => ShopProductKind::Device, 'price_amount' => 900_000, 'stock_status' => ShopStockStatus::OnOrder, 'stock_quantity' => 7]);
        $this->addDevice(2);
        $this->addDevice(1, $onOrder);
        $this->pay();

        $this->assertSame(1, $this->till->fresh()->stock_quantity);
        $this->assertSame(7, $onOrder->fresh()->stock_quantity);
    }

    public function test_the_catalog_splits_kinds_and_recommends_the_first_available_device_per_role(): void
    {
        $second = $this->product('Yedek POS', ['kind' => ShopProductKind::Device, 'setup_role' => SetupDeviceRole::PosPc, 'price_amount' => 900_000, 'sort_order' => 5]);
        $catalog = app(ShopCatalog::class);

        $this->assertSame([$this->stand->getKey()], $catalog->stands()->modelKeys());
        $this->assertSame([$this->till->getKey(), $second->getKey()], $catalog->devices()->modelKeys());
        $this->assertSame($this->till->getKey(), $catalog->recommended(SetupDeviceRole::PosPc)?->getKey());
        $this->assertNull($catalog->recommended(SetupDeviceRole::KitchenDisplay));

        $this->till->update(['stock_status' => ShopStockStatus::OutOfStock]);
        $this->fresh();
        $this->assertSame($second->getKey(), app(ShopCatalog::class)->recommended(SetupDeviceRole::PosPc)?->getKey(), 'A sold-out device is not recommended.');

        $this->get('/qr-stand')->assertOk()->assertSee('Ahşap stand')->assertDontSee('Dokunmatik POS');
    }

    public function test_installation_is_priced_from_the_delivery_province_and_needs_a_device(): void
    {
        $quote = fn (?string $province) => $this->inTenant($this->tenant, fn () => app(ShopCart::class)->quote($province));

        $this->inTenant($this->tenant, fn () => app(ShopCart::class)->add($this->tenant, $this->owner, $this->stand, 2, [$this->code->getKey()]));
        $this->assertNull($quote('İstanbul')->installation, 'Stands alone are not installed.');

        $this->addDevice();
        $this->assertSame(1_000_000, $quote('İstanbul')->installation?->minor);
        $this->assertSame(24000 + 1_450_000 + 5000 + 1_000_000, $quote('İstanbul')->total->minor, 'The free shipping threshold looks at the products only.');
        $this->assertSame(0, $quote('Şanlıurfa')->installation?->minor);
        $this->assertNull($quote(null)->installation);

        ShopSetting::current()->fill(['onsite_setup_enabled' => false])->save();
        $this->fresh();
        $this->assertNull($quote('İstanbul')->installation);
    }

    public function test_checkout_stores_the_installation_and_sends_it_to_the_provider(): void
    {
        $this->addDevice();
        $expected = $this->inTenant($this->tenant, fn () => app(ShopCart::class)->quote('İstanbul')->total->minor);
        $this->inTenant($this->tenant, fn () => app(ShopCheckoutService::class)->start($this->tenant, $this->owner, self::ADDRESS, null, $expected, '85.34.78.112', 'tr', installation: true));

        $order = $this->inTenant($this->tenant, fn (): ShopOrder => ShopOrder::query()->sole());
        $this->assertSame([1_000_000, 'İstanbul', 1_450_000 + 5000 + 1_000_000], [$order->installation_amount, $order->installation_province, $order->total_amount]);

        $request = $this->gateway->started[0];
        $this->assertSame($order->total_amount, array_sum(array_map(fn ($line): int => $line->amount->minor, $request->lines)));
        $installation = collect($request->lines)->firstWhere('id', 'installation');
        $this->assertFalse($installation->physical);

        // Without a device the option is refused, not silently dropped.
        $this->inTenant($this->tenant, fn () => ShopCartItem::query()->delete());
        $this->inTenant($this->tenant, fn () => app(ShopCart::class)->add($this->tenant, $this->owner, $this->stand, 1, [$this->code->getKey()]));
        $this->expectException(CheckoutNotAllowedException::class);
        $this->inTenant($this->tenant, fn () => app(ShopCheckoutService::class)->start($this->tenant, $this->owner, self::ADDRESS, null, 17000, '85.34.78.112', 'tr', installation: true));
    }

    public function test_the_checkout_total_with_installation_must_match_what_the_owner_saw(): void
    {
        $this->addDevice();
        $withoutInstallation = $this->inTenant($this->tenant, fn () => app(ShopCart::class)->quote()->total->minor);

        $this->expectException(CheckoutNotAllowedException::class);
        $this->inTenant($this->tenant, fn () => app(ShopCheckoutService::class)->start($this->tenant, $this->owner, self::ADDRESS, null, $withoutInstallation, '85.34.78.112', 'tr', installation: true));
    }

    public function test_the_panel_groups_products_and_adds_installation_at_checkout(): void
    {
        $this->inPanel(Shop::class)
            ->assertSee(__('shop.kinds.device'))
            ->assertSee(__('shop.kinds.qr_stand'))
            ->callAction('addToCart', ['quantity' => 2], ['product' => $this->till->public_id])
            ->assertHasNoActionErrors();

        $this->inPanel(ShopCheckout::class)
            ->assertSee(__('shop.checkout.installation_option'))
            ->fillForm([...self::ADDRESS, 'city' => 'Gaziantep', 'installation' => true, 'terms' => true])
            ->assertSee(__('shop.checkout.installation', ['province' => 'Gaziantep']))
            ->call('pay')
            ->assertRedirect('https://sandbox-cpp.iyzipay.com/?token=fake');

        $order = $this->inTenant($this->tenant, fn (): ShopOrder => ShopOrder::query()->sole());
        $this->assertSame(ShopOrderStatus::AwaitingPayment, $order->status);
        $this->assertSame([1_000_000, 'Gaziantep'], [$order->installation_amount, $order->installation_province]);
        $this->assertSame(2 * 1_450_000 + 1_000_000, $order->total_amount);
    }

    public function test_super_admins_create_device_products(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());
        Filament::setCurrentPanel('admin');

        Livewire::test(CreateShopProduct::class)
            ->fillForm([
                'kind' => ShopProductKind::Device->value,
                'setup_role' => SetupDeviceRole::KitchenDisplay->value,
                'stock_status' => ShopStockStatus::OnOrder->value,
                'supply_days' => 7,
                'price_amount' => '9800',
                'max_per_order' => 5,
                'is_active' => true,
                'translations' => ['tr' => ['name' => 'Mutfak ekranı seti']],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = ShopProduct::query()->latest('id')->firstOrFail();
        $this->assertSame([ShopProductKind::Device, SetupDeviceRole::KitchenDisplay, ShopStockStatus::OnOrder, 7, false, 980_000], [
            $product->kind, $product->setup_role, $product->stock_status, $product->supply_days, $product->is_personalized, $product->price_amount,
        ]);
    }

    public function test_the_wizard_recommends_products_and_registration_takes_its_cart(): void
    {
        Notification::fake();
        Plan::factory()->create(['code' => config('subscriptions.default_plan')]);
        $this->pricedPlan('pro');

        $wizard = $this->get('/kurulum')->assertOk()->viewData('wizard');
        $this->assertSame($this->till->public_id, $wizard['products']['pos_pc']['id']);
        $this->assertSame(1_450_000, $wizard['products']['pos_pc']['price']);
        $this->assertSame($this->stand->public_id, $wizard['products']['qr_stand']['id']);
        $this->assertArrayNotHasKey('kitchen_display', $wizard['products']);

        // ?cart[...] is visitor input: unknown products and bad quantities are dropped, others capped.
        $this->fresh();
        $this->get('/register?'.http_build_query(['cart' => [$this->till->public_id => '99', $this->stand->public_id => '4', 'bogus' => '2', 'x' => ['1']]]))
            ->assertOk()
            ->assertSee(__('shop.register.devices_title'))
            ->assertSee('name="stands['.$this->till->public_id.']"', false)
            ->assertViewHas('cartSelection', [$this->till->public_id => 10, $this->stand->public_id => 4]);

        $this->fresh();
        $this->post('/register', [
            'name' => 'Can', 'email' => 'can@example.com', 'password' => 'a-Strong-passw0rd', 'password_confirmation' => 'a-Strong-passw0rd',
            'business_name' => 'Can Kafe', 'slug' => 'can-kafe', 'terms' => '1',
            'stands' => [$this->till->public_id => '2', $this->stand->public_id => '4'],
        ])->assertRedirect('http://localhost/app/can-kafe/shop/checkout');

        $tenant = Tenant::query()->where('slug', 'can-kafe')->sole();
        $this->inTenant($tenant, function (): void {
            $lines = ShopCartItem::query()->get()->keyBy('shop_product_id');
            $this->assertSame(2, $lines[$this->till->getKey()]->quantity);
            $this->assertNull($lines[$this->till->getKey()]->qr_code_id, 'Devices are not printed with a code.');
            $this->assertNotNull($lines[$this->stand->getKey()]->qr_code_id);
        });
    }

    private function pay(): void
    {
        $payment = $this->inTenant($this->tenant, function (): Payment {
            app(ShopCheckoutService::class)->start($this->tenant, $this->owner, self::ADDRESS, null, app(ShopCart::class)->quote()->total->minor, '85.34.78.112', 'tr');

            return Payment::query()->latest('id')->firstOrFail();
        });
        $this->gateway->paid($payment->provider_token, $payment->public_id, $payment->amount, 'pay-'.$payment->getKey());
        $this->post('/billing/iyzico/callback', ['token' => $payment->provider_token])->assertStatus(303);
    }
}
