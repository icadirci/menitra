<?php

declare(strict_types=1);

namespace App\Http\Controllers\Marketing;

use App\Enums\BlogCtaPlacement;
use App\Http\Controllers\Controller;
use App\Models\BlogCta;
use App\Models\BlogPost;
use App\Services\Blog\BlogCtaClickRecorder;
use App\Support\BlogUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * GET /blog/go/{cta}?p={post}&at={placement}&l={locale} (central domain,
 * throttle:blog-cta): counts the click and redirects to the CTA's target.
 *
 * The destination comes only from the stored CTA, never from the query
 * (no open redirect). Unknown or inactive CTAs go to the blog index; the
 * click is counted only for a live post, a known placement and a visitor
 * that does not announce itself as a bot or link-preview fetcher.
 */
class BlogCtaRedirectController extends Controller
{
    private const string BOT_PATTERN = '/bot|crawl|spider|slurp|preview|facebookexternalhit|whatsapp|telegram|headless/i';

    public function __invoke(Request $request, string $cta, BlogCtaClickRecorder $recorder): RedirectResponse
    {
        $locale = in_array($request->query('l'), config('locales.interface'), true) ? (string) $request->query('l') : config('locales.default');
        $model = BlogCta::query()->active()->where('public_id', $cta)->first();
        $destination = $model?->destination($locale);

        if ($model !== null && $destination !== null) {
            $post = is_string($request->query('p')) ? BlogPost::query()->live()->where('public_id', $request->query('p'))->first() : null;
            $placement = is_string($request->query('at')) ? BlogCtaPlacement::tryFrom($request->query('at')) : null;

            if ($post !== null && $placement !== null && preg_match(self::BOT_PATTERN, (string) $request->userAgent()) !== 1) {
                $recorder->record($model, $post, $placement);
            }
        }

        return redirect()
            ->away($destination ?? BlogUrl::index($locale))
            ->withHeaders(['X-Robots-Tag' => 'noindex, nofollow', 'Cache-Control' => 'no-store, private']);
    }
}
