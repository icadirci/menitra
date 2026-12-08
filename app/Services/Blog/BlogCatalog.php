<?php

declare(strict_types=1);

namespace App\Services\Blog;

use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\Translations\BlogCategoryTranslation;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Read side of the public blog. Only live posts with a language version in
 * the requested locale; only that locale's translation is loaded (no
 * fallback to another language on public pages).
 */
final class BlogCatalog
{
    public const int PER_PAGE = 12;

    public function posts(string $locale, ?BlogCategory $category = null, int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        return $this->live($locale)
            ->when($category, fn (Builder $query) => $query->where('blog_category_id', $category->getKey()))
            ->orderByDesc('is_featured')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function findPost(string $locale, string $slug): ?BlogPost
    {
        return $this->live($locale)
            ->whereHas('translations', fn (Builder $query) => $query->where('locale', $locale)->where('slug', $slug))
            ->with(['translations'])
            ->first();
    }

    /**
     * @return Collection<int, BlogPost>
     */
    public function related(BlogPost $post, string $locale, int $limit = 3): Collection
    {
        $related = $this->live($locale)
            ->whereKeyNot($post->getKey())
            ->when($post->blog_category_id, fn (Builder $query) => $query->where('blog_category_id', $post->blog_category_id))
            ->latest('published_at')
            ->limit($limit)
            ->get();

        if ($related->count() < $limit) {
            $related = $related->concat($this->live($locale)
                ->whereKeyNot([$post->getKey(), ...$related->modelKeys()])
                ->latest('published_at')
                ->limit($limit - $related->count())
                ->get());
        }

        return $related;
    }

    public function findCategory(string $locale, string $slug): ?BlogCategory
    {
        $translation = BlogCategoryTranslation::query()->where('locale', $locale)->where('slug', $slug)->first();

        return $translation === null ? null : BlogCategory::query()
            ->active()
            ->whereKey($translation->blog_category_id)
            ->with('translations')
            ->first();
    }

    /**
     * Active categories translated into $locale that have at least one live post there.
     *
     * @return Collection<int, BlogCategory>
     */
    public function categories(string $locale): Collection
    {
        return BlogCategory::query()
            ->active()
            ->whereHas('translations', fn (Builder $query) => $query->where('locale', $locale))
            ->whereHas('posts', fn (Builder $query) => $query->live()->inLocale($locale))
            ->with(['translations' => fn (HasMany $query) => $query->where('locale', $locale)])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * Every live post (all language versions), for the sitemap.
     *
     * @return Collection<int, BlogPost>
     */
    public function sitemapPosts(): Collection
    {
        return BlogPost::query()->live()->with('translations')->orderByDesc('published_at')->get();
    }

    /**
     * @return Collection<int, BlogCategory>
     */
    public function sitemapCategories(): Collection
    {
        return BlogCategory::query()->active()->whereHas('posts', fn (Builder $query) => $query->live())->with('translations')->get();
    }

    private function live(string $locale): Builder
    {
        return BlogPost::query()
            ->live()
            ->inLocale($locale)
            ->with([
                'translations' => fn (HasMany $query) => $query->where('locale', $locale),
                'category.translations' => fn (HasMany $query) => $query->where('locale', $locale),
            ]);
    }
}
