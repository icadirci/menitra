<?php

declare(strict_types=1);

namespace Tests\Feature\Marketing;

use App\Enums\BillingInterval;
use App\Filament\Admin\Pages\ManageRestaurantApp;
use App\Models\Plan;
use App\Models\RestaurantAppSetting;
use App\Models\User;
use App\Services\Marketing\MarketingContent;
use App\Support\Money;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The restaurant app add-on (kasa, garson, mutfak): its prices are managed in
 * /admin (RestaurantAppSetting, super admins only) and are display-only on the
 * marketing pages; billing for it is a later phase.
 */
class RestaurantAppOfferTest extends TestCase
{
    use RefreshDatabase;

    private function plan(string $code, int $monthly, array $attributes = []): Plan
    {
        $plan = Plan::factory()->create(['code' => $code, ...$attributes]);
        $plan->translations()->updateOrCreate(['locale' => 'tr'], ['name' => "TR {$code}"]);
        $plan->translations()->create(['locale' => 'en', 'name' => "EN {$code}"]);
        $plan->prices()->create(['interval' => BillingInterval::Monthly, 'amount' => $monthly]);

        return $plan;
    }

    private function format(int $minor): string
    {
        return Money::fromMinor($minor)->format(omitZeroFraction: true);
    }

    public function test_launch_defaults_are_used_without_a_stored_row(): void
    {
        $offer = app(MarketingContent::class)->restaurantApp();

        $this->assertNotNull($offer);
        $this->assertSame(99_900, $offer->monthly->minor);
        $this->assertSame(24_900, $offer->extraPos->minor);
        $this->assertSame(6_900, $offer->extraWaiter->minor);
        $this->assertSame(14_900, $offer->extraKitchen->minor);
        $this->assertSame([1, 3, 1], [$offer->includedPos, $offer->includedWaiters, $offer->includedKitchen]);
        $this->assertSame(8 * 99_900, $offer->yearly()->minor);
        $this->assertTrue($offer->earlyAccess);
        $this->assertNull(RestaurantAppSetting::query()->find(RestaurantAppSetting::SINGLETON_ID), 'Reading never creates the row.');
    }

    public function test_pricing_page_shows_the_add_on_and_the_calculator(): void
    {
        $this->plan('starter', 29_900, ['sort_order' => 1]);
        $this->plan('pro', 49_900, ['sort_order' => 2, 'is_featured' => true]);

        $this->get('/fiyatlar')
            ->assertOk()
            ->assertSee(__('marketing.app_offer.with_app', [], 'tr'))
            ->assertSee(__('marketing.app_offer.promo_lead', ['price' => $this->format(99_900), 'pos' => 1, 'waiters' => 3, 'kitchen' => 1], 'tr'))
            ->assertSee(__('marketing.app_offer.calc_title', [], 'tr'))
            ->assertSee(__('marketing.app_offer.extra_pos_help', ['price' => $this->format(24_900)], 'tr'))
            ->assertSee(__('marketing.app_offer.early_note', [], 'tr'))
            ->assertSee('id="hesapla"', escape: false)
            ->assertSee('href="'.url('/iletisim').'?subject=demo"', escape: false);

        $this->get('/en/pricing')->assertOk()->assertSee(__('marketing.app_offer.calc_title', [], 'en'));
    }

    public function test_prices_from_admin_reach_the_pages_and_early_access_can_be_switched_off(): void
    {
        $this->plan('starter', 29_900);
        RestaurantAppSetting::current()->fill(['monthly_amount' => 120_000, 'additional_branch_amount' => 90_000, 'extra_pos_amount' => 30_000, 'is_early_access' => false])->save();

        $this->get('/fiyatlar')
            ->assertSee(__('marketing.app_offer.branches_help_discount', ['price' => $this->format(120_000), 'additional' => $this->format(90_000)], 'tr'))
            ->assertSee(__('marketing.app_offer.extra_pos_help', ['price' => $this->format(30_000)], 'tr'))
            ->assertDontSee(__('marketing.app_offer.early_note', [], 'tr'));

        // Products comparison: cheapest plan + one branch of the app.
        $this->get('/urunler')->assertSee($this->format(29_900 + 120_000), escape: false);

        // Without a discount the help names a single per-branch price.
        RestaurantAppSetting::current()->fill(['additional_branch_amount' => 120_000])->save();
        $this->app->forgetInstance(MarketingContent::class);
        $this->get('/fiyatlar')->assertSee(__('marketing.app_offer.branches_help', ['price' => $this->format(120_000)], 'tr'));
    }

    public function test_a_hidden_add_on_disappears_from_every_page(): void
    {
        $this->plan('starter', 29_900);
        RestaurantAppSetting::current()->fill(['is_public' => false])->save();

        $this->assertNull(app(MarketingContent::class)->restaurantApp());

        $this->get('/fiyatlar')
            ->assertOk()
            ->assertDontSee(__('marketing.app_offer.calc_title', [], 'tr'))
            ->assertDontSee(__('marketing.app_offer.with_app', [], 'tr'))
            ->assertSee('x-data="{ yearly: false, app: false }"', escape: false);

        $this->get('/')->assertOk()->assertDontSee(__('marketing.home.pricing.addon_title', [], 'tr'));
        $this->get('/urunler')->assertOk()->assertDontSee(__('marketing.products.compare.price_row', [], 'tr'));
    }

    public function test_only_super_admins_manage_the_add_on(): void
    {
        $staff = User::factory()->platformStaff()->create();
        $this->actingAs($staff)->get('/admin/restaurant-app')->assertForbidden();

        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->get('/admin/restaurant-app')->assertOk();
        Filament::setCurrentPanel('admin');

        Livewire::test(ManageRestaurantApp::class)
            ->fillForm(['monthly_amount' => '0', 'yearly_months' => 13])
            ->call('save')
            ->assertHasFormErrors(['monthly_amount', 'yearly_months']);

        Livewire::test(ManageRestaurantApp::class)
            ->fillForm([
                'is_public' => true,
                'is_early_access' => false,
                'monthly_amount' => '1099,00',
                'extra_pos_amount' => '199',
                'extra_waiter_amount' => '59',
                'extra_kitchen_amount' => '129',
                'yearly_months' => 10,
                'included_pos_devices' => 1,
                'included_waiter_devices' => 5,
                'included_kitchen_displays' => 2,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = RestaurantAppSetting::current();
        $this->assertSame(109_900, $settings->monthly_amount);
        $this->assertSame(19_900, $settings->extra_pos_amount);
        $this->assertSame(10, $settings->yearly_months);
        $this->assertSame(5, $settings->included_waiter_devices);
        $this->assertFalse($settings->is_early_access);
    }
}
