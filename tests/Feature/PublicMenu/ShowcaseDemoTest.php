<?php

declare(strict_types=1);

namespace Tests\Feature\PublicMenu;

use App\Enums\MenuFontPair;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * "Try the look" on the theme showcase menus (ShowcaseDemo): allow-listed
 * `demo[...]` query parameters change the page view only, on showcase
 * businesses only, and nothing is stored.
 */
class ShowcaseDemoTest extends TestCase
{
    use BuildsMenus, RefreshDatabase;

    private const string PATH = 'http://localhost/m/konak/moda/menu';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->subscribedTenant('konak');
        $moda = $this->location($this->tenant, 'moda', true);
        $this->location($this->tenant, 'cihangir');
        $menu = $this->menu($this->tenant, 'menu', [$moda]);
        $this->item($this->category($menu, 'Kahveler'), 'Türk Kahvesi', 15000);
        $this->item($this->category($menu, 'Tatlılar'), 'Baklava', 22000);

        config(['marketing.showcase' => ['classic' => 'konak']]);
        // The ETag carries the current minute.
        $this->freezeTime();
    }

    public function test_a_showcase_menu_offers_the_panel_and_keeps_the_saved_look_by_default(): void
    {
        $this->get(self::PATH)
            ->assertOk()
            ->assertSee('id="menu-demo-panel"', false)
            ->assertSee('name="demo[category_layout]" value="list"', false)
            ->assertDontSee('data-tile="', false)
            ->assertDontSee(__('menu.demo.reset'));
    }

    public function test_a_visitor_can_switch_to_category_tiles_and_back(): void
    {
        $this->get(self::PATH.'?demo[category_layout]=tiles')
            ->assertOk()
            ->assertSee('data-tile="', false)
            ->assertSee(__('menu.demo.reset'));

        $this->get(self::PATH.'?demo[category_layout]=list')->assertOk()->assertDontSee('data-tile="', false);
    }

    public function test_theme_options_and_the_font_pair_are_applied(): void
    {
        $response = $this->get(self::PATH.'?demo[image_shape]=rounded&demo[font_pair]=system&demo[cart]=1')->assertOk();

        $response->assertSee('k-page--rounded', false)
            ->assertSee('data-cart=', false)
            ->assertSee('--menu-font-heading:'.MenuFontPair::System->heading());
    }

    public function test_values_outside_the_allow_list_are_ignored(): void
    {
        $default = $this->get(self::PATH)->assertOk();

        $response = $this->get(self::PATH.'?demo[category_layout]=evil&demo[font_pair]=comic&demo[colors][bg]=%23000000&demo[cart]=yes&demo[nope]=1&demo[image_shape][]=rounded')
            ->assertOk()
            ->assertDontSee('evil')
            ->assertDontSee('comic')
            ->assertDontSee('data-tile="', false)
            ->assertDontSee('data-cart=', false);

        $this->assertSame($default->headers->get('ETag'), $response->headers->get('ETag'));
        $this->assertStringNotContainsString('--menu-bg:#000000', (string) $response->getContent());

        $this->get(self::PATH.'?demo=tiles')->assertOk()->assertDontSee('data-tile="', false);
    }

    public function test_other_tenants_ignore_the_parameters_and_get_no_panel(): void
    {
        config(['marketing.showcase' => ['classic' => 'noon']]);

        $this->get(self::PATH.'?demo[category_layout]=tiles')
            ->assertOk()
            ->assertDontSee('menu-demo', false)
            ->assertDontSee('data-tile="', false);
    }

    public function test_a_demo_variant_has_its_own_etag_and_nothing_is_stored(): void
    {
        $settings = DB::table('theme_settings')->get()->all();

        $list = $this->get(self::PATH)->headers->get('ETag');
        $tiles = $this->get(self::PATH.'?demo[category_layout]=tiles')->headers->get('ETag');

        $this->assertNotSame($list, $tiles);
        $this->assertEquals($settings, DB::table('theme_settings')->get()->all());
    }

    public function test_the_chosen_language_is_kept_and_the_location_index_offers_the_panel_too(): void
    {
        $this->inTenant($this->tenant, fn () => $this->tenant->locales()->create(['locale' => 'en', 'sort_order' => 1]));

        $this->get(self::PATH.'?lang=en&demo[category_layout]=tiles')
            ->assertOk()
            ->assertSee('<input type="hidden" name="lang" value="en">', false);

        $this->get('http://localhost/m/konak')->assertOk()->assertSee('id="menu-demo-panel"', false);
    }

    public function test_internal_links_keep_the_chosen_look(): void
    {
        $this->inTenant($this->tenant, fn () => $this->tenant->locales()->create(['locale' => 'en', 'sort_order' => 1]));
        $suffix = '&amp;demo%5Bcategory_layout%5D=tiles';

        $this->get('http://localhost/m/konak?demo[category_layout]=tiles')
            ->assertOk()
            ->assertSee('/m/konak/moda?lang=tr'.$suffix.'"', false)
            ->assertSee('?lang=en'.$suffix.'"', false);

        $this->get(self::PATH.'?demo[category_layout]=tiles')
            ->assertOk()
            ->assertSee('?lang=tr'.$suffix.'"', false)
            ->assertSee('?lang=en'.$suffix.'"', false);

        $this->get(self::PATH)->assertOk()->assertDontSee('demo%5B', false);
    }
}
