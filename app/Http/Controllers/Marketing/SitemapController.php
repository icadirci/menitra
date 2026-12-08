<?php

declare(strict_types=1);

namespace App\Http\Controllers\Marketing;

use App\Http\Controllers\Controller;
use App\Services\Blog\BlogCatalog;
use App\Support\BlogUrl;
use App\Support\MarketingUrl;
use Illuminate\Http\Response;

/**
 * /sitemap.xml (central domain): every public marketing page in every
 * platform locale, with hreflang alternates, then live blog posts and
 * categories with live posts, each only in the languages it is translated
 * into (posts marked noindex are left out). Tenant menus are not listed.
 */
class SitemapController extends Controller
{
    public function __invoke(BlogCatalog $blog): Response
    {
        $entries = array_map(fn (string $page): array => [
            'alternates' => MarketingUrl::alternates($page),
            'lastmod' => null,
        ], MarketingUrl::PAGES);

        foreach ($blog->sitemapPosts() as $post) {
            $alternates = array_filter(
                BlogUrl::postAlternates($post),
                fn (string $locale): bool => ! $post->translationIn($locale)?->noindex && $post->translationIn($locale)?->canonical_url === null,
                ARRAY_FILTER_USE_KEY,
            );

            if ($alternates !== []) {
                $entries[] = ['alternates' => $alternates, 'lastmod' => $post->updated_at?->toAtomString()];
            }
        }

        foreach ($blog->sitemapCategories() as $category) {
            if (($alternates = BlogUrl::categoryAlternates($category)) !== []) {
                $entries[] = ['alternates' => $alternates, 'lastmod' => null];
            }
        }

        return response()
            ->view('marketing.sitemap', ['entries' => $entries])
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }
}
