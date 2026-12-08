<?php

declare(strict_types=1);

namespace Tests\Feature\Marketing;

use App\Enums\BlogCtaPlacement;
use App\Enums\BlogCtaStyle;
use App\Enums\BlogCtaTarget;
use App\Models\BlogCategory;
use App\Models\BlogCta;
use App\Models\BlogPost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Public blog (docs/architecture/blog.md): visibility, language versions,
 * CTAs and their click counter, preview, SEO and sitemap.
 */
class BlogPageTest extends TestCase
{
    use RefreshDatabase;

    private function livePost(array $translations = [], array $attributes = []): BlogPost
    {
        return BlogPost::factory()->withTranslations($translations ?: [
            'tr' => ['slug' => 'qr-menu-rehberi', 'title' => 'QR menü rehberi', 'excerpt' => 'Kısa özet.'],
        ])->create($attributes);
    }

    private function cta(array $attributes = [], ?array $translations = null): BlogCta
    {
        $factory = BlogCta::factory();

        return ($translations === null ? $factory->withTranslations() : $factory->withTranslations($translations))->create($attributes);
    }

    public function test_the_blog_lists_only_live_posts_of_its_language(): void
    {
        $this->livePost();
        BlogPost::factory()->draft()->withTranslations(['tr' => ['slug' => 'taslak', 'title' => 'Taslak yazı']])->create();
        BlogPost::factory()->scheduled()->withTranslations(['tr' => ['slug' => 'yakinda', 'title' => 'Zamanlanmış yazı']])->create();
        BlogPost::factory()->withTranslations(['en' => ['slug' => 'english-only', 'title' => 'English only post']])->create();

        $this->get('/blog')
            ->assertOk()
            ->assertSee('QR menü rehberi')
            ->assertDontSee('Taslak yazı')
            ->assertDontSee('Zamanlanmış yazı')
            ->assertDontSee('English only post');

        $this->get('/en/blog')->assertOk()->assertSee('English only post')->assertDontSee('QR menü rehberi');
    }

    public function test_an_empty_blog_renders_and_is_not_indexed(): void
    {
        $this->get('/blog')->assertOk()->assertSee(__('blog.empty.title'))->assertSee('noindex, follow', false);
    }

    public function test_a_post_renders_only_when_live_and_translated(): void
    {
        $this->livePost();
        BlogPost::factory()->draft()->withTranslations(['tr' => ['slug' => 'taslak', 'title' => 'Taslak']])->create();
        BlogPost::factory()->scheduled()->withTranslations(['tr' => ['slug' => 'yakinda', 'title' => 'Yakında']])->create();

        $this->get('/blog/qr-menu-rehberi')->assertOk()->assertSee('QR menü rehberi');
        $this->get('/blog/taslak')->assertNotFound();
        $this->get('/blog/yakinda')->assertNotFound();
        $this->get('/en/blog/qr-menu-rehberi')->assertNotFound();
        $this->get('/blog/yok')->assertNotFound();
    }

    public function test_post_seo_has_canonical_hreflang_of_existing_versions_and_structured_data(): void
    {
        $this->livePost(['tr' => ['slug' => 'qr-menu-rehberi', 'title' => 'QR menü rehberi', 'meta_description' => 'Meta açıklaması']]);

        $html = $this->get('/blog/qr-menu-rehberi')->assertOk()->getContent();

        $this->assertStringContainsString('<link rel="canonical" href="'.url('/blog/qr-menu-rehberi').'">', $html);
        $this->assertStringContainsString('hreflang="tr" href="'.url('/blog/qr-menu-rehberi').'"', $html);
        $this->assertStringNotContainsString('<link rel="alternate" hreflang="en"', $html);
        $this->assertStringContainsString('<meta property="og:type" content="article">', $html);
        $this->assertStringContainsString('"@type":"BlogPosting"', $html);
        $this->assertStringContainsString('<meta name="description" content="Meta açıklaması">', $html);
        // The language switcher sends English readers to the English blog index.
        $this->assertStringContainsString('href="'.url('/en/blog').'"', $html);
    }

    public function test_noindex_versions_say_so(): void
    {
        $this->livePost(['tr' => ['slug' => 'gizli', 'title' => 'Gizli', 'noindex' => true]]);

        $this->get('/blog/gizli')->assertOk()->assertSee('noindex, follow', false);
    }

    public function test_markdown_is_rendered_safely_with_a_table_of_contents(): void
    {
        $this->livePost(['tr' => [
            'slug' => 'guvenli',
            'title' => 'Güvenli',
            'body' => [[
                'type' => 'text',
                'data' => ['markdown' => "## Çok önemli başlık\n\n<script>alert(1)</script>\n\n[tıkla](javascript:alert(1)) ve [dış](https://example.com)\n\n# Büyük başlık"],
            ]],
        ]]);

        $html = $this->get('/blog/guvenli')->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('javascript:alert', $html);
        $this->assertStringContainsString('<h2 id="cok-onemli-baslik">', $html);
        $this->assertStringContainsString('href="#cok-onemli-baslik"', $html);
        $this->assertStringContainsString('<h2 id="buyuk-baslik">', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('<a rel="noopener noreferrer" target="_blank" href="https://example.com">', $html);
    }

    public function test_ctas_render_inline_and_in_their_slots_with_counted_links(): void
    {
        $inline = $this->cta(['style' => BlogCtaStyle::Card, 'target' => BlogCtaTarget::Pricing], [
            'tr' => ['heading' => 'Fiyatlara göz atın', 'button_label' => 'Fiyatlar'],
        ]);
        $right = $this->cta([], ['tr' => ['heading' => 'Sağdaki teklif', 'button_label' => 'Başla']]);
        $end = $this->cta(['style' => BlogCtaStyle::Inline], ['tr' => ['heading' => 'Yazı sonu teklifi', 'button_label' => 'Demo iste']]);
        $post = $this->livePost(['tr' => [
            'slug' => 'ctali',
            'title' => 'CTA\'lı yazı',
            'body' => [
                ['type' => 'text', 'data' => ['markdown' => 'Giriş.']],
                ['type' => 'cta', 'data' => ['cta_id' => $inline->id, 'style' => null]],
                ['type' => 'text', 'data' => ['markdown' => 'Devam.']],
            ],
        ]], ['right_cta_id' => $right->id, 'end_cta_id' => $end->id]);

        $html = $this->get('/blog/ctali')->assertOk()->getContent();

        $this->assertStringContainsString('Fiyatlara göz atın', $html);
        $this->assertStringContainsString('Sağdaki teklif', $html);
        $this->assertStringContainsString('Yazı sonu teklifi', $html);
        $this->assertStringContainsString('data-cta-placement="inline"', $html);
        $this->assertStringContainsString('data-cta-placement="right"', $html);
        $this->assertStringContainsString('data-cta-placement="end"', $html);
        $this->assertStringContainsString('data-cta-placement="mobile_bar"', $html);
        $this->assertStringContainsString(e(route('blog.cta', ['cta' => $inline->public_id, 'p' => $post->public_id, 'at' => 'inline', 'l' => 'tr'])), $html);
        $this->assertStringNotContainsString('rel="nofollow" href="'.route('marketing.tr.pricing').'"', $html, 'CTA links go through the counter.');
        $this->assertDoesNotMatchRegularExpression('#<a href="'.preg_quote(route('marketing.tr.pricing'), '#').'" rel="nofollow#', $html);
    }

    public function test_inactive_or_untranslated_ctas_are_not_rendered(): void
    {
        $inactive = $this->cta(['is_active' => false], ['tr' => ['heading' => 'Pasif teklif', 'button_label' => 'X']]);
        $englishOnly = $this->cta([], ['en' => ['heading' => 'English offer', 'button_label' => 'Go']]);
        $this->livePost(['tr' => [
            'slug' => 'yazi',
            'title' => 'Yazı',
            'body' => [
                ['type' => 'text', 'data' => ['markdown' => 'Metin.']],
                ['type' => 'cta', 'data' => ['cta_id' => $inactive->id, 'style' => null]],
            ],
        ]], ['end_cta_id' => $englishOnly->id]);

        $this->get('/blog/yazi')->assertOk()->assertDontSee('Pasif teklif')->assertDontSee('English offer');
    }

    public function test_a_cta_click_is_counted_and_redirected_to_the_stored_target(): void
    {
        $cta = $this->cta(['target' => BlogCtaTarget::Setup]);
        $post = $this->livePost();

        $this->get(route('blog.cta', ['cta' => $cta->public_id, 'p' => $post->public_id, 'at' => 'end', 'l' => 'en']))
            ->assertRedirect(route('marketing.en.setup'))
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get(route('blog.cta', ['cta' => $cta->public_id, 'p' => $post->public_id, 'at' => 'end', 'l' => 'en']));

        $this->assertSame(2, (int) DB::table('blog_cta_clicks')
            ->where(['blog_cta_id' => $cta->id, 'blog_post_id' => $post->id, 'placement' => BlogCtaPlacement::End->value])
            ->value('clicks'));
    }

    public function test_clicks_are_not_counted_for_bots_drafts_or_unknown_placements(): void
    {
        $cta = $this->cta();
        $post = $this->livePost();
        $draft = BlogPost::factory()->draft()->withTranslations(['tr' => ['slug' => 'taslak', 'title' => 'T']])->create();

        $this->withHeader('User-Agent', 'Googlebot/2.1')->get(route('blog.cta', ['cta' => $cta->public_id, 'p' => $post->public_id, 'at' => 'end']))->assertRedirect(route('register'));
        $this->withHeader('User-Agent', 'Mozilla/5.0')->get(route('blog.cta', ['cta' => $cta->public_id, 'p' => $draft->public_id, 'at' => 'end']))->assertRedirect(route('register'));
        $this->get(route('blog.cta', ['cta' => $cta->public_id, 'p' => $post->public_id, 'at' => 'sidebar']))->assertRedirect(route('register'));

        $this->assertSame(0, DB::table('blog_cta_clicks')->count());
    }

    public function test_the_click_redirect_is_not_an_open_redirect(): void
    {
        $custom = $this->cta(['target' => BlogCtaTarget::Custom, 'custom_url' => '/kurulum']);
        $inactive = $this->cta(['is_active' => false]);

        $this->get(route('blog.cta', ['cta' => $custom->public_id, 'to' => 'https://evil.example', 'l' => 'tr']))->assertRedirect('/kurulum');
        $this->get(route('blog.cta', ['cta' => $inactive->public_id]))->assertRedirect(route('marketing.tr.blog'));
        $this->get('/blog/go/'.str_repeat('A', 26))->assertRedirect(route('marketing.tr.blog'));
    }

    public function test_custom_cta_urls_must_be_https_or_a_site_path(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        BlogCta::factory()->create(['target' => BlogCtaTarget::Custom, 'custom_url' => 'javascript:alert(1)']);
    }

    public function test_drafts_are_visible_only_through_a_signed_preview(): void
    {
        $draft = BlogPost::factory()->draft()->withTranslations(['tr' => ['slug' => 'taslak', 'title' => 'Taslak yazı']])->create();

        $this->get(route('blog.preview', ['post' => $draft->public_id, 'locale' => 'tr']))->assertForbidden();

        $this->get(URL::temporarySignedRoute('blog.preview', now()->addHour(), ['post' => $draft->public_id, 'locale' => 'tr']))
            ->assertOk()
            ->assertSee('Taslak yazı')
            ->assertSee(__('blog.preview.draft'))
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->get(URL::temporarySignedRoute('blog.preview', now()->addHour(), ['post' => $draft->public_id, 'locale' => 'en']))->assertNotFound();
    }

    public function test_category_pages_list_their_posts_and_inactive_categories_are_gone(): void
    {
        $category = BlogCategory::factory()->withTranslations(['tr' => ['slug' => 'isletme', 'name' => 'İşletme']])->create();
        $inactive = BlogCategory::factory()->withTranslations(['tr' => ['slug' => 'eski', 'name' => 'Eski']])->create(['is_active' => false]);
        $this->livePost(['tr' => ['slug' => 'a', 'title' => 'Kategorideki yazı']], ['blog_category_id' => $category->id]);
        $this->livePost(['tr' => ['slug' => 'b', 'title' => 'Başka yazı']]);

        $this->get('/blog/kategori/isletme')->assertOk()->assertSee('Kategorideki yazı')->assertDontSee('Başka yazı');
        $this->get('/blog/kategori/eski')->assertNotFound();
        $this->get('/blog')->assertSee('href="'.url('/blog/kategori/isletme').'"', false);
        $this->assertNotNull($inactive);
    }

    public function test_pages_beyond_the_last_one_are_not_found(): void
    {
        $this->livePost();

        $this->get('/blog?page=5')->assertNotFound();
    }

    public function test_the_sitemap_lists_live_indexable_posts_in_their_languages(): void
    {
        $this->livePost(['tr' => ['slug' => 'canli', 'title' => 'C'], 'en' => ['slug' => 'live', 'title' => 'L']]);
        $this->livePost(['tr' => ['slug' => 'gizli', 'title' => 'G', 'noindex' => true]]);
        BlogPost::factory()->draft()->withTranslations(['tr' => ['slug' => 'taslak', 'title' => 'T']])->create();

        $xml = $this->get('/sitemap.xml')->assertOk()->getContent();

        $this->assertStringContainsString('<loc>'.url('/blog/canli').'</loc>', $xml);
        $this->assertStringContainsString('<loc>'.url('/en/blog/live').'</loc>', $xml);
        $this->assertStringNotContainsString('/blog/gizli', $xml);
        $this->assertStringNotContainsString('/blog/taslak', $xml);
        $this->assertStringContainsString('<lastmod>', $xml);
    }

    public function test_faq_blocks_add_faq_structured_data(): void
    {
        $this->livePost(['tr' => [
            'slug' => 'sss',
            'title' => 'SSS',
            'body' => [['type' => 'faq', 'data' => ['items' => [['question' => 'QR menü ücretli mi?', 'answer' => '14 gün **ücretsiz**.']]]]],
        ]]);

        $html = $this->get('/blog/sss')->assertOk()->getContent();

        $this->assertStringContainsString('"@type":"FAQPage"', $html);
        $this->assertStringContainsString('"text":"14 gün ücretsiz."', $html);
    }

    public function test_structured_data_cannot_break_out_of_its_script_element(): void
    {
        $this->livePost(['tr' => ['slug' => 'xss', 'title' => '</script><script>alert(1)</script>']]);

        $html = $this->get('/blog/xss')->assertOk()->getContent();

        $this->assertStringNotContainsString('</script><script>alert(1)', $html);
    }
}
