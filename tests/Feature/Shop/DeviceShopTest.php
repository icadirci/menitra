<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Enums\AdminAuditAction;
use App\Enums\DesktopDeviceRole;
use App\Enums\SetupDeviceRole;
use App\Enums\ShopOrderStatus;
use App\Enums\ShopProductKind;
use App\Enums\ShopStockStatus;
use App\Exceptions\CheckoutNotAllowedException;
use App\Filament\Admin\Resources\ShopProducts\Pages\CreateShopProduct;
use App\Filament\App\Pages\Shop;
use App\Filament\App\Pages\ShopCheckout;
use App\Models\AdminAuditEvent;
use App\Models\DesktopPairingCode;
use App\Models\Location;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\QrCode;
use App\Models\ShopCartItem;
use App\Models\ShopOrder;
use App\Models\ShopProduct;
use App\Models\ShopSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Admin\ShopOrderAdminService as AdminShopOrders;
use App\Services\Shop\ShopCart;
use App\Services\Shop\ShopCatalog;
use App\Services\Shop\ShopCheckoutService;
use App\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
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
        $this->tenant = $this->subscribedTenant('konak', ['desktop_pos' => 1]);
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

    public function test_sets_are_single_devices_bundled_without_nesting(): void
    {
        $printer = $this->product('Fiş yazıcısı', ['kind' => ShopProductKind::Device, 'setup_role' => SetupDeviceRole::ReceiptPrinter, 'price_amount' => 320_000]);
        $set = $this->product('Kasa Seti', ['kind' => ShopProductKind::Device, 'price_amount' => 1_650_000]);
        $set->syncComponents([$this->till->getKey() => 1, $printer->getKey() => '2', 999 => 0]);
        $set->load('components.translations');

        $this->assertTrue($set->isBundle());
        $this->assertSame(['pos_pc' => 1, 'receipt_printer' => 2], $set->coveredRoles());
        $this->assertSame('1 × Dokunmatik POS, 2 × Fiş yazıcısı', $set->contentsText());

        $this->fresh();
        $catalog = app(ShopCatalog::class);
        $this->assertSame([$set->getKey()], $catalog->bundles()->modelKeys());
        $this->assertSame($this->till->getKey(), $catalog->recommended(SetupDeviceRole::PosPc)?->getKey(), 'A set is never the single recommendation.');

        foreach ([[$this->stand, [$this->till->getKey() => 1]], [$set, [$set->getKey() => 1]], [$this->till, [$set->getKey() => 1]], [$this->till, [$this->stand->getKey() => 1]]] as [$owner, $components]) {
            try {
                $owner->syncComponents($components);
                $this->fail('Invalid set components were accepted.');
            } catch (\InvalidArgumentException) {
                // Stands can't be sets, sets can't contain themselves, other sets or stands.
            }
        }
    }

    public function test_an_ordered_set_keeps_its_contents_and_heavy_items_add_shipping_per_unit(): void
    {
        $set = $this->product('Kasa Seti', ['kind' => ShopProductKind::Device, 'price_amount' => 1_650_000, 'shipping_amount' => 15_000]);
        $set->syncComponents([$this->till->getKey() => 1]);
        $this->fresh();

        $this->addDevice(2, $set);
        $quote = $this->inTenant($this->tenant, fn () => app(ShopCart::class)->quote());
        $this->assertSame(2 * 15_000, $quote->shipping->minor, 'Above the free threshold only the per-unit extra remains.');

        $this->inTenant($this->tenant, fn () => app(ShopCart::class)->add($this->tenant, $this->owner, $this->stand, 1, [$this->code->getKey()]));
        $this->pay();

        $order = $this->inTenant($this->tenant, fn (): ShopOrder => ShopOrder::query()->with('items')->sole());
        $line = $order->items->firstWhere('shop_product_id', $set->getKey());
        $this->assertSame('1 × Dokunmatik POS', $line->contents);
        $this->assertStringContainsString('2 × Kasa Seti (1 × Dokunmatik POS)', $line->summary());
        $this->assertSame(30_000, $order->shipping_amount);
    }

    public function test_super_admins_build_sets_in_the_product_form(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());
        Filament::setCurrentPanel('admin');

        Livewire::test(CreateShopProduct::class)
            ->fillForm([
                'kind' => ShopProductKind::Device->value,
                'stock_status' => ShopStockStatus::OnOrder->value,
                'price_amount' => '16500',
                'shipping_amount' => '150',
                'max_per_order' => 5,
                'is_active' => true,
                'components' => [['component_id' => $this->till->getKey(), 'quantity' => 1]],
                'translations' => ['tr' => ['name' => 'Kasa Seti']],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $set = ShopProduct::query()->latest('id')->firstOrFail();
        $this->assertSame([$this->till->getKey()], $set->components->modelKeys());
        $this->assertSame(15_000, $set->shipping_amount);

        Livewire::test(CreateShopProduct::class)
            ->fillForm([
                'kind' => ShopProductKind::Device->value,
                'price_amount' => '100',
                'max_per_order' => 5,
                'components' => [['component_id' => $this->stand->getKey(), 'quantity' => 1]],
                'translations' => ['tr' => ['name' => 'Bozuk set']],
            ])
            ->call('create')
            ->assertHasFormErrors();
    }

    public function test_super_admins_pair_an_order_device_with_the_business_before_shipping(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $service = app(AdminShopOrders::class);
        $branch = $this->inTenant($this->tenant, fn () => Location::query()->firstOrFail());
        $foreignBranch = $this->location($this->subscribedTenant('baska', ['desktop_pos' => 1]), 'merkez', true);

        $this->addDevice();
        $this->pay();
        $order = $this->inTenant($this->tenant, fn (): ShopOrder => ShopOrder::query()->sole());

        $this->assertTrue($service->canPairDevices($order));
        $this->assertSame([$branch->getKey()], array_keys($service->locations($order)), 'Only the order\'s own branches are offered.');

        $code = $service->pairDevice($admin, $order, $branch->getKey(), DesktopDeviceRole::Pos, 'Kasa 1');
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/', $code);

        $pairing = $this->inTenant($this->tenant, fn (): DesktopPairingCode => DesktopPairingCode::query()->sole());
        $this->assertSame([$branch->getKey(), DesktopDeviceRole::Pos, null], [$pairing->location_id, $pairing->role, $pairing->created_by_membership_id]);
        $this->assertFalse(app(TenantContext::class)->check(), 'The context is restored.');

        $audit = AdminAuditEvent::query()->where('action', AdminAuditAction::ShopOrderDevicePaired)->sole();
        $this->assertSame($this->tenant->getKey(), $audit->tenant_id);
        $this->assertStringNotContainsString(str_replace('-', '', $code), json_encode($audit->meta));

        // Another business' branch is not found through the order's tenant scope.
        try {
            $service->pairDevice($admin, $order, $foreignBranch->getKey(), DesktopDeviceRole::Pos, 'Kasa 2');
            $this->fail('A foreign branch was accepted.');
        } catch (ValidationException) {
            $this->assertSame(1, DesktopPairingCode::withoutTenantScope()->count());
        }

        // Platform staff can't, and shipped orders are done.
        try {
            $service->pairDevice(User::factory()->platformStaff()->create(), $order, $branch->getKey(), DesktopDeviceRole::Pos, 'Kasa 3');
            $this->fail('Platform staff paired a device.');
        } catch (AuthorizationException) {
        }

        $service->ship($admin, $order, 'Yurtiçi', '123', null);
        $this->assertFalse($service->canPairDevices($order->fresh()));
    }

    public function test_orders_without_devices_or_the_add_on_cannot_be_paired(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $service = app(AdminShopOrders::class);

        $this->inTenant($this->tenant, fn () => app(ShopCart::class)->add($this->tenant, $this->owner, $this->stand, 1, [$this->code->getKey()]));
        $this->pay();
        $standOrder = $this->inTenant($this->tenant, fn (): ShopOrder => ShopOrder::query()->sole());
        $this->assertFalse($service->canPairDevices($standOrder));

        // A business without the restaurant app add-on: the add-on gate refuses as in /app.
        $this->tenant = $this->subscribedTenant('sade');
        $this->owner = $this->ownerOf($this->tenant);
        $this->billingProfile($this->tenant);
        $branch = $this->location($this->tenant, 'merkez', true);
        $this->addDevice();
        $this->pay();
        $order = $this->inTenant($this->tenant, fn (): ShopOrder => ShopOrder::query()->sole());

        $this->expectException(ValidationException::class);
        $service->pairDevice($admin, $order, $branch->getKey(), DesktopDeviceRole::Pos, 'Kasa 1');
    }

    public function test_the_wizard_shows_product_details_and_sends_signed_in_users_to_the_right_place(): void
    {
        $this->pricedPlan('pro');
        $this->till->translations()->where('locale', 'tr')->update(['description' => "**Hızlı** kasa\n\n<script>alert(1)</script>"]);
        $this->fresh();

        // Details: one server-rendered dialog per recommended product, Markdown rendered, raw HTML stripped.
        $page = $this->get('/kurulum')->assertOk()
            ->assertSee('id="setup-product-'.$this->till->public_id.'"', false)
            ->assertSee('id="setup-product-'.$this->stand->public_id.'"', false)
            ->assertSee('<strong>Hızlı</strong>', false)
            ->assertDontSee('<script>alert(1)', false)
            ->assertSee('x-bind:href="registerUrl()"', false);
        $this->assertNull($page->viewData('account'));
        $this->assertNull($page->viewData('wizard')['urls']['shop']);

        // An owner adds the devices to their own shop cart instead of registering again.
        $this->fresh();
        $page = $this->actingAs($this->owner)->get('/kurulum')->assertOk()
            ->assertSee('x-bind:href="shopUrl()"', false)
            ->assertDontSee('x-bind:href="registerUrl()"', false);
        $this->assertSame('owner', $page->viewData('account'));
        $this->assertSame(Shop::getUrl(panel: 'app', tenant: $this->tenant), $page->viewData('wizard')['urls']['shop']);

        // A platform user has no business: no registration link, a note instead, and guest pages lead to /admin.
        $admin = User::factory()->superAdmin()->create();
        $this->fresh();
        $page = $this->actingAs($admin)->get('/kurulum')->assertOk()
            ->assertSee(__('marketing.setup.result.signed_in'))
            ->assertDontSee('x-bind:href="registerUrl()"', false)
            ->assertDontSee('x-bind:href="shopUrl()"', false);
        $this->assertSame('other', $page->viewData('account'));
        $this->get('/register')->assertRedirect('/admin');
        $this->actingAs($this->owner)->get('/register')->assertRedirect('/app');
    }

    public function test_the_panel_shop_adds_the_wizard_cart_only_after_confirmation(): void
    {
        $this->actingAs($this->owner);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->tenant);
        app(TenantContext::class)->set($this->tenant);

        $page = Livewire::withQueryParams(['cart' => [$this->till->public_id => '2', $this->stand->public_id => '3', 'bogus' => '1']])
            ->test(Shop::class)
            ->assertSet('wizardCart', [$this->till->public_id => 2, $this->stand->public_id => 3])
            ->assertSee(__('shop.wizard.heading'));
        $this->assertSame(0, ShopCartItem::query()->count(), 'Opening the link adds nothing.');

        // Livewire state is client-controlled: validated again and capped.
        $page->set('wizardCart', [$this->till->public_id => 999, 'bogus' => 5])
            ->call('addWizardCart')
            ->assertRedirect(ShopCheckout::getUrl());

        $lines = ShopCartItem::query()->get();
        $this->assertSame([[$this->till->getKey(), 10]], $lines->map(fn (ShopCartItem $line): array => [$line->shop_product_id, $line->quantity])->all());

        Livewire::withQueryParams(['cart' => [$this->stand->public_id => '1']])->test(Shop::class)
            ->call('dismissWizardCart')
            ->assertSet('wizardCart', [])
            ->assertDontSee(__('shop.wizard.heading'));
        $this->assertSame(1, ShopCartItem::query()->count());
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
