<?php

declare(strict_types=1);

namespace Tests\Feature\Marketing;

use App\Models\User;
use App\Support\GoogleTag;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Google Ads tag: in the <head> of marketing, /register and /email/verify in
 * production only, CSP widened (origins + the snippet's hash) only for those
 * responses, never on menus, /account, panels or token pages.
 */
class GoogleTagTest extends TestCase
{
    use RefreshDatabase;

    private function production(): void
    {
        $this->app['env'] = 'production';
    }

    private function scriptSources(TestResponse $response): string
    {
        preg_match('/script-src ([^;]*)/', (string) $response->headers->get('Content-Security-Policy'), $match);

        return $match[1] ?? '';
    }

    private function assertTag(TestResponse $response, string $label): void
    {
        $html = (string) $response->getContent();
        $head = strstr($html, '</head>', true) ?: '';

        $this->assertStringContainsString('<script async src="https://www.googletagmanager.com/gtag/js?id='.GoogleTag::ID.'"></script>', $head, $label);
        $this->assertStringContainsString('<script>'.GoogleTag::SNIPPET.'</script>', $head, $label);
        $response->assertSee('data-consent-banner', false);

        $scripts = $this->scriptSources($response);
        $this->assertStringContainsString('https://www.googletagmanager.com', $scripts, $label);
        $this->assertStringContainsString(GoogleTag::snippetHash(), $scripts, $label);
        $this->assertStringNotContainsString("'unsafe-inline'", $scripts, $label);
        foreach (['img-src', 'connect-src'] as $directive) {
            preg_match("/{$directive} ([^;]*)/", (string) $response->headers->get('Content-Security-Policy'), $match);
            $this->assertStringContainsString('https://ad.doubleclick.net', $match[1] ?? '', "{$label}: {$directive}");
        }

        // The snippet is the only inline script (JSON-LD is data, not script).
        preg_match_all('/<script\b(?![^>]*\ssrc=")(?![^>]*type="application\/ld\+json")[^>]*>/i', $html, $inline);
        $this->assertCount(1, $inline[0], "{$label}: inline scripts.");
    }

    private function assertNoTag(TestResponse $response, string $label): void
    {
        $response->assertDontSee('googletagmanager.com', false)->assertDontSee('data-consent-banner', false);
        $this->assertStringNotContainsString('google', (string) $response->headers->get('Content-Security-Policy'), $label);
        $this->assertStringNotContainsString('sha256-', (string) $response->headers->get('Content-Security-Policy'), $label);
    }

    public function test_nothing_is_rendered_or_allowed_outside_production(): void
    {
        foreach (['/', '/fiyatlar', '/en/pricing', '/register'] as $path) {
            $this->assertNoTag($this->get($path)->assertOk(), $path);
        }
    }

    public function test_marketing_and_registration_pages_render_the_tag(): void
    {
        $this->production();

        foreach (['/', '/urunler', '/fiyatlar', '/kurulum', '/temalar', '/qr-stand', '/iletisim', '/blog', '/gizlilik', '/en', '/en/pricing', '/register'] as $path) {
            $this->assertTag($this->get($path)->assertOk(), $path);
        }
    }

    public function test_the_email_verification_page_renders_the_tag(): void
    {
        $this->production();
        $this->seed(DemoSeeder::class);

        $user = User::query()->where('email', 'sahip@kahvekonagi.test')->sole();
        $user->forceFill(['email_verified_at' => null])->save();

        $this->assertTag($this->actingAs($user)->get(route('verification.notice'))->assertOk(), '/email/verify');
    }

    public function test_menus_account_panels_and_token_pages_never_get_the_tag(): void
    {
        $this->production();
        $this->seed(DemoSeeder::class);

        $this->get('/')->assertOk(); // a tag page first: the flag must not leak into later responses

        foreach (['/m/kahve-konagi/moda/menu', '/m/kahve-konagi/moda', '/forgot-password', '/reset-password/some-token?email=a@example.com', '/invitations/'.str_repeat('a', 43), '/app/login', '/admin/login'] as $path) {
            $this->assertNoTag($this->get($path), $path);
        }

        $owner = User::query()->where('email', 'sahip@kahvekonagi.test')->sole();
        $this->assertNoTag($this->actingAs($owner)->get('/account')->assertOk(), '/account');
    }
}
