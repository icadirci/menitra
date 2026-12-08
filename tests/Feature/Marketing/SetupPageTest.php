<?php

declare(strict_types=1);

namespace Tests\Feature\Marketing;

use App\Enums\BillingInterval;
use App\Enums\ContactSubject;
use App\Filament\Admin\Pages\ManageShopSettings;
use App\Http\Controllers\Marketing\ContactController;
use App\Models\Plan;
use App\Models\RestaurantAppSetting;
use App\Models\ShopSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Setup wizard page (docs/architecture/setup-wizard.md), its on-site
 * installation settings and the prefilled quote on the contact page.
 */
class SetupPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, int|null>  $limits
     */
    private function plan(string $code, int $monthly, array $limits = []): Plan
    {
        $plan = Plan::factory()->withLimits($limits)->create(['code' => $code]);
        $plan->translations()->updateOrCreate(['locale' => 'tr'], ['name' => "TR {$code}"]);
        $plan->translations()->create(['locale' => 'en', 'name' => "EN {$code}"]);
        $plan->prices()->create(['interval' => BillingInterval::Monthly, 'amount' => $monthly]);

        return $plan;
    }

    /**
     * The wizard's Alpine config as rendered into the page. Scoped services
     * (MarketingContent, ShopCatalog) memoise per request; a test makes
     * several requests, so they are forgotten first.
     *
     * @return array<string, mixed>|null
     */
    private function wizard(string $path = '/kurulum'): ?array
    {
        $this->app->forgetScopedInstances();

        return $this->get($path)->assertOk()->viewData('wizard');
    }

    public function test_the_page_renders_in_turkish_at_kurulum_and_english_at_en_setup(): void
    {
        $this->plan('starter', 29_900, ['max_locations' => 1, 'max_tables' => 0]);

        $this->get('/kurulum')
            ->assertOk()
            ->assertSee('<html lang="tr">', escape: false)
            ->assertSee(__('marketing.setup.title', [], 'tr'))
            ->assertSee(__('marketing.setup.no_limit', [], 'tr'))
            ->assertSee(__('marketing.setup.devices.fiscal_pos.need', [], 'tr'))
            ->assertSee('x-data="setupWizard(', escape: false);

        $this->get('/en/setup')
            ->assertOk()
            ->assertSee('<html lang="en">', escape: false)
            ->assertSee(__('marketing.setup.title', [], 'en'))
            ->assertDontSee(__('marketing.setup.title', [], 'tr'));
    }

    public function test_it_is_listed_in_the_sitemap_nav_and_footer(): void
    {
        $this->get('/sitemap.xml')->assertOk()->assertSee(url('/kurulum'))->assertSee(url('/en/setup'));
        $this->get('/')->assertOk()->assertSee('href="'.url('/kurulum').'"', escape: false);
    }

    public function test_the_wizard_gets_plan_limits_and_add_on_rates_but_no_plans_means_no_wizard(): void
    {
        $this->assertNull($this->wizard(), 'Without public plans only the compatibility sections render.');

        $this->plan('starter', 29_900, ['max_locations' => 1, 'max_tables' => 0]);
        $this->plan('pro', 49_900, ['max_locations' => 1, 'max_tables' => 30]);
        $this->plan('multi', 69_900, ['max_locations' => null, 'max_tables' => null]);

        $wizard = $this->wizard();
        $plans = collect($wizard['plans'])->keyBy('code');
        $this->assertSame([0, 30, null], [$plans['starter']['maxTables'], $plans['pro']['maxTables'], $plans['multi']['maxTables']]);
        $this->assertNull($plans['multi']['maxLocations']);
        $this->assertSame(RestaurantAppSetting::current()->included_waiter_devices, $wizard['app']['includedWaiters']);
        $this->assertSame(['register', 'contact'], array_keys($wizard['urls']));
        $this->assertSame(__('marketing.setup.devices.pos_pc.title', [], 'tr'), $wizard['text']['devices']['pos_pc']);

        RestaurantAppSetting::current()->forceFill(['is_public' => false])->save();
        $this->assertNull($this->wizard()['app'], 'A hidden add-on leaves only the QR menu mode.');
    }

    public function test_on_site_installation_follows_the_shop_settings(): void
    {
        $this->plan('starter', 29_900);

        $this->assertSame(['home' => 'Şanlıurfa', 'homeAmount' => 0, 'amount' => 1_000_000], $this->wizard()['onsite']);
        $this->get('/kurulum')->assertSee('Şanlıurfa içinde yerinde kurulum ücretsiz.');

        $settings = ShopSetting::current();
        $settings->fill(['onsite_setup_home_province' => 'Gaziantep', 'onsite_setup_home_amount' => 50_000, 'onsite_setup_amount' => 1_250_000])->save();
        $this->assertSame(['home' => 'Gaziantep', 'homeAmount' => 50_000, 'amount' => 1_250_000], $this->wizard()['onsite']);

        $settings->fill(['onsite_setup_enabled' => false])->save();
        $this->assertNull($this->wizard()['onsite']);
        $this->app->forgetScopedInstances();
        $this->get('/kurulum')->assertDontSee('içinde yerinde kurulum')->assertDontSee(__('marketing.setup.onsite.visit_help', [], 'tr'));
    }

    public function test_the_on_site_fee_depends_on_the_province(): void
    {
        $settings = ShopSetting::current();

        $this->assertSame(0, $settings->onsiteSetupFee('Şanlıurfa')?->minor);
        $this->assertSame(1_000_000, $settings->onsiteSetupFee('İstanbul')?->minor);
        $this->assertNull($settings->onsiteSetupFee('Atlantis'));

        $settings->onsite_setup_enabled = false;
        $this->assertNull($settings->onsiteSetupFee('İstanbul'));
    }

    public function test_super_admins_edit_the_on_site_installation_settings(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());
        Filament::setCurrentPanel('admin');

        Livewire::test(ManageShopSettings::class)
            ->fillForm(['onsite_setup_home_province' => 'Atlantis'])
            ->call('save')
            ->assertHasFormErrors(['onsite_setup_home_province']);

        Livewire::test(ManageShopSettings::class)
            ->fillForm([
                'shipping_amount' => '50',
                'onsite_setup_enabled' => true,
                'onsite_setup_home_province' => 'Mardin',
                'onsite_setup_home_amount' => '0',
                'onsite_setup_amount' => '12500',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = ShopSetting::current();
        $this->assertSame(['Mardin', 0, 1_250_000], [$settings->onsite_setup_home_province, $settings->onsite_setup_home_amount, $settings->onsite_setup_amount]);
    }

    public function test_the_contact_page_prefills_the_quote_escaped_and_capped(): void
    {
        $this->get('/iletisim?subject=devices&message='.urlencode("Teklif\n<script>alert(1)</script>"))
            ->assertOk()
            ->assertSee('value="'.ContactSubject::Devices->value.'" selected', escape: false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', escape: false)
            ->assertDontSee('<script>alert(1)</script>', escape: false);

        $long = str_repeat('a', ContactController::PREFILL_MAX + 100);
        $this->assertSame(ContactController::PREFILL_MAX, mb_strlen($this->get('/iletisim?message='.$long)->viewData('prefilledMessage')));
        $this->assertSame('', $this->get('/iletisim?message[]=x')->viewData('prefilledMessage'));
    }
}
