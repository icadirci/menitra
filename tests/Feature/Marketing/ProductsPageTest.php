<?php

declare(strict_types=1);

namespace Tests\Feature\Marketing;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets;
use Tests\TestCase;

/**
 * Products page (/urunler ↔ /en/products): QR menu, till, waiter app, kitchen
 * display and panel. It replaced the features page (/ozellikler ↔ /en/features).
 */
class ProductsPageTest extends TestCase
{
    public function test_products_page_renders_in_turkish_at_urunler_and_english_at_en_products(): void
    {
        $this->get('/urunler')
            ->assertOk()
            ->assertSee('<html lang="tr">', escape: false)
            ->assertSee(__('marketing.products.title', [], 'tr'))
            ->assertSee(__('marketing.products.sections.kasa.title', [], 'tr'))
            ->assertSee(__('marketing.products.sections.mutfak.title', [], 'tr'))
            ->assertSee('<title>'.e(__('marketing.meta.products_title', [], 'tr')), escape: false);

        $this->get('/en/products')
            ->assertOk()
            ->assertSee('<html lang="en">', escape: false)
            ->assertSee(__('marketing.products.title', [], 'en'))
            ->assertDontSee(__('marketing.products.title', [], 'tr'));
    }

    public function test_every_product_section_has_its_anchor(): void
    {
        $content = $this->get('/urunler')->getContent();

        foreach (['qr', 'kasa', 'garson', 'mutfak', 'panel', 'donanim', 'karsilastir'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $content, "Section #{$id} is missing.");
        }
    }

    public function test_the_former_features_paths_redirect_permanently(): void
    {
        $this->get('/ozellikler')->assertStatus(301)->assertRedirect('/urunler');
        $this->get('/en/features')->assertStatus(301)->assertRedirect('/en/products');
    }

    public function test_canonical_and_hreflang_point_at_the_localised_paths(): void
    {
        $tr = url('/urunler');
        $en = url('/en/products');

        foreach (['/urunler' => $tr, '/en/products' => $en] as $path => $canonical) {
            $this->get($path)
                ->assertSee('<link rel="canonical" href="'.$canonical.'">', escape: false)
                ->assertSee('<link rel="alternate" hreflang="tr" href="'.$tr.'">', escape: false)
                ->assertSee('<link rel="alternate" hreflang="en" href="'.$en.'">', escape: false)
                ->assertSee('<link rel="alternate" hreflang="x-default" href="'.$tr.'">', escape: false);
        }
    }

    public function test_paths_are_not_mixed_between_locales(): void
    {
        $this->get('/products')->assertNotFound();
        $this->get('/en/urunler')->assertNotFound();
    }

    public function test_every_localised_marketing_path_is_a_reserved_tenant_slug(): void
    {
        $reserved = config('tenancy.reserved_slugs');
        $locales = config('locales.interface');

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();
            $isMarketing = str_starts_with($name, 'marketing.')
                || in_array(trim($route->uri(), '/'), ['ozellikler', 'en/features'], true); // unnamed redirects

            if (! $isMarketing) {
                continue;
            }

            $segment = collect(explode('/', $route->uri()))
                ->reject(fn (string $part) => $part === '' || in_array($part, $locales, true))
                ->first();

            if ($segment !== null) {
                $this->assertContains($segment, $reserved, "Marketing path “{$segment}” ({$route->uri()}) must be in tenancy.reserved_slugs.");
            }
        }
    }

    public function test_products_page_is_central_domain_only(): void
    {
        $tenantHost = 'http://yaman.'.config('tenancy.central_domain');

        $this->get($tenantHost.'/urunler')->assertNotFound();
        $this->get($tenantHost.'/en/products')->assertNotFound();
    }

    public function test_nav_and_footer_link_to_the_product_sections_in_the_current_locale(): void
    {
        $tr = $this->get('/')->getContent();
        $en = $this->get('/en')->getContent();

        foreach (['qr', 'kasa', 'garson', 'mutfak', 'panel'] as $fragment) {
            $this->assertStringContainsString('href="'.url('/urunler').'#'.$fragment.'"', $tr, "#{$fragment}");
            $this->assertStringContainsString('href="'.url('/en/products').'#'.$fragment.'"', $en, "#{$fragment}");
        }

        // Hardware compatibility moved to the setup wizard page (2026-12-08).
        $this->assertStringContainsString('href="'.url('/kurulum').'#uyumluluk"', $tr);
        $this->assertStringContainsString('href="'.url('/en/setup').'#uyumluluk"', $en);
    }

    public function test_language_switcher_links_to_the_products_page_in_the_other_locale(): void
    {
        $this->get('/urunler')->assertSee('href="'.url('/en/products').'"', escape: false);
        $this->get('/en/products')->assertSee('href="'.url('/urunler').'"', escape: false);
    }

    public function test_page_uses_the_marketing_bundle_without_livewire(): void
    {
        // Livewire keeps this flag in a static; a panel test earlier in the same
        // PHPUnit process would otherwise leak it (each FPM request starts clean).
        SupportAutoInjectedAssets::$hasRenderedAComponentThisRequest = false;

        $this->get('/urunler')
            ->assertOk()
            ->assertDontSee('livewire', escape: false)
            ->assertDontSee('menu-base', escape: false);
    }

    public function test_marketing_copy_has_the_same_keys_in_every_locale(): void
    {
        $locales = config('locales.interface');

        foreach (['products', 'home', 'app_offer', 'nav', 'footer', 'meta'] as $section) {
            $reference = array_keys(Arr::dot(__("marketing.{$section}", [], $locales[0])));

            foreach ($locales as $locale) {
                $copy = __("marketing.{$section}", [], $locale);
                $this->assertIsArray($copy, "lang/{$locale}/marketing.php must define {$section}.");
                $this->assertSame($reference, array_keys(Arr::dot($copy)), "{$section} keys differ in {$locale}.");
            }
        }
    }

    /**
     * The design mock-up advertised things the product doesn't do: guests
     * ordering from the QR menu, fiscal cash registers (ÖKC) and cash drawers,
     * local-network mode, SMS invitations, custom domains and invented customer
     * numbers. They must not reach the home or products page.
     */
    public function test_pages_do_not_advertise_unsupported_features(): void
    {
        $unsupported = [
            'tr' => ['QR ile sipariş', 'QR’dan sipariş', 'ÖKC', 'yazar kasa', 'para çekmecesi', 'yerel ağ', 'SMS', 'alan adı', '1.200+'],
            'en' => ['order from the QR', 'order from their phone', 'fiscal', 'cash drawer', 'local network', 'SMS', 'custom domain', '1,200+'],
        ];

        foreach (['tr' => ['/', '/urunler'], 'en' => ['/en', '/en/products']] as $locale => $paths) {
            foreach ($paths as $path) {
                $content = mb_strtolower(strip_tags($this->get($path)->getContent()));

                foreach ($unsupported[$locale] as $phrase) {
                    $this->assertStringNotContainsString(mb_strtolower($phrase), $content, "{$path} mentions “{$phrase}”.");
                }
            }
        }
    }
}
