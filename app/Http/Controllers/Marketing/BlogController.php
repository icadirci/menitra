<?php

declare(strict_types=1);

namespace App\Http\Controllers\Marketing;

use App\Http\Controllers\Controller;
use App\Models\BlogPost;
use App\Models\Translations\BlogPostTranslation;
use App\Services\Blog\BlogCatalog;
use App\Services\Blog\BlogRenderer;
use App\Services\Blog\RenderedPost;
use App\Support\BlogUrl;
use App\Support\MarketingUrl;
use App\Support\PageSeo;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Public blog (central domain, marketing locale groups): list, category
 * list, post, and the signed draft preview for /admin. Posts and
 * categories exist only in the locales they are translated into.
 */
class BlogController extends Controller
{
    public function __construct(
        private readonly BlogCatalog $catalog,
        private readonly BlogRenderer $renderer,
    ) {}

    public function index(Request $request): View
    {
        $locale = app()->getLocale();
        $posts = $this->catalog->posts($locale);
        $this->abortBeyondLastPage($posts);

        $page = $posts->currentPage();

        return view('marketing.blog.index', [
            'posts' => $posts,
            'categories' => $this->catalog->categories($locale),
            'category' => null,
            'seo' => new PageSeo(
                canonical: BlogUrl::index($locale, $page),
                alternates: $page === 1 ? MarketingUrl::alternates('blog') : [],
                noindex: $posts->isEmpty(),
                prev: $page > 1 ? BlogUrl::index($locale, $page - 1) : null,
                next: $posts->hasMorePages() ? BlogUrl::index($locale, $page + 1) : null,
            ),
        ]);
    }

    public function category(Request $request, string $slug): View
    {
        $locale = app()->getLocale();
        $category = $this->catalog->findCategory($locale, $slug) ?? abort(404);
        $posts = $this->catalog->posts($locale, $category);
        $this->abortBeyondLastPage($posts);

        $page = $posts->currentPage();

        return view('marketing.blog.index', [
            'posts' => $posts,
            'categories' => $this->catalog->categories($locale),
            'category' => $category,
            'seo' => new PageSeo(
                canonical: BlogUrl::category($category, $locale, $page),
                alternates: $page === 1 ? BlogUrl::categoryAlternates($category) : [],
                noindex: $posts->isEmpty(),
                prev: $page > 1 ? BlogUrl::category($category, $locale, $page - 1) : null,
                next: $posts->hasMorePages() ? BlogUrl::category($category, $locale, $page + 1) : null,
            ),
        ]);
    }

    public function show(string $slug): View
    {
        $locale = app()->getLocale();
        $post = $this->catalog->findPost($locale, $slug) ?? abort(404);
        $translation = $post->translationIn($locale) ?? abort(404);

        return $this->article($post, $translation, $this->renderer->render($post, $translation, $locale), preview: false);
    }

    /**
     * GET /blog/preview/{post}/{locale} — signed, temporary link from /admin;
     * shows drafts and scheduled posts, noindex, CTA links not counted.
     */
    public function preview(string $post, string $locale): Response
    {
        abort_unless(in_array($locale, config('locales.interface'), true), 404);
        app()->setLocale($locale);

        $model = BlogPost::query()->where('public_id', $post)->with(['translations', 'category.translations'])->first() ?? abort(404);
        $translation = $model->translationIn($locale) ?? abort(404);

        return response($this->article($model, $translation, $this->renderer->render($model, $translation, $locale, tracked: false), preview: true))
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    private function article(BlogPost $post, BlogPostTranslation $translation, RenderedPost $rendered, bool $preview): View
    {
        $locale = app()->getLocale();
        $url = BlogUrl::post($post, $locale);
        $category = $post->category?->is_active ? $post->category : null;
        $categoryName = $category?->translationIn($locale)?->name;
        $description = $translation->meta_description ?? $translation->excerpt;
        $author = $post->author_name ?? __('blog.default_author');

        $jsonLd = [
            [
                '@type' => 'BlogPosting',
                'headline' => $translation->title,
                'description' => $description,
                'image' => $post->coverUrl(),
                'datePublished' => $post->published_at?->toAtomString(),
                'dateModified' => $translation->updated_at?->max($post->updated_at)?->toAtomString(),
                'inLanguage' => $locale,
                'articleSection' => $categoryName,
                'author' => ['@type' => $post->author_name ? 'Person' : 'Organization', 'name' => $author],
                'publisher' => [
                    '@type' => 'Organization',
                    'name' => __('auth.brand'),
                    'logo' => ['@type' => 'ImageObject', 'url' => asset('apple-touch-icon.png')],
                ],
                'mainEntityOfPage' => $url,
            ],
            [
                '@type' => 'BreadcrumbList',
                'itemListElement' => array_values(array_filter([
                    ['@type' => 'ListItem', 'position' => 1, 'name' => __('blog.breadcrumb.home'), 'item' => MarketingUrl::to('home', $locale)],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => __('blog.title'), 'item' => BlogUrl::index($locale)],
                    $category && $categoryName ? ['@type' => 'ListItem', 'position' => 3, 'name' => $categoryName, 'item' => BlogUrl::category($category, $locale)] : null,
                    ['@type' => 'ListItem', 'position' => $category && $categoryName ? 4 : 3, 'name' => $translation->title],
                ])),
            ],
        ];

        if ($rendered->faq !== []) {
            $jsonLd[] = [
                '@type' => 'FAQPage',
                'mainEntity' => array_map(fn (array $item): array => [
                    '@type' => 'Question',
                    'name' => $item['question'],
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['answer']],
                ], $rendered->faq),
            ];
        }

        // Drop empty values so validators don't flag nulls.
        $jsonLd = array_map(fn (array $object): array => array_filter($object, fn (mixed $value): bool => $value !== null && $value !== ''), $jsonLd);

        return view('marketing.blog.show', [
            'post' => $post,
            'translation' => $translation,
            'rendered' => $rendered,
            'category' => $category,
            'categoryName' => $categoryName,
            'author' => $author,
            'related' => $preview ? collect() : $this->catalog->related($post, $locale),
            'preview' => $preview,
            'shareUrl' => $url,
            'seo' => new PageSeo(
                canonical: $translation->canonical_url ?? $url ?? BlogUrl::index($locale),
                alternates: $preview ? [] : BlogUrl::postAlternates($post),
                ogType: 'article',
                image: $post->coverUrl(),
                noindex: $preview || $translation->noindex,
                publishedTime: $post->published_at?->toAtomString(),
                modifiedTime: $post->updated_at?->toAtomString(),
                section: $categoryName,
                jsonLd: $jsonLd,
            ),
        ]);
    }

    private function abortBeyondLastPage(LengthAwarePaginator $posts): void
    {
        abort_if($posts->currentPage() > 1 && $posts->currentPage() > $posts->lastPage(), 404);
    }
}
