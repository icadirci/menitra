<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\BlogCategory;
use App\Models\BlogPost;

/**
 * URLs of the public blog (routes marketing.{locale}.blog[.post|.category]).
 * A post or category has a URL only in the locales it is translated into.
 */
final class BlogUrl
{
    public static function index(?string $locale = null, int $page = 1): string
    {
        $url = MarketingUrl::to('blog', $locale);

        return $page > 1 ? $url.'?page='.$page : $url;
    }

    public static function post(BlogPost $post, string $locale): ?string
    {
        $slug = $post->translationIn($locale)?->slug;

        return $slug === null ? null : route("marketing.{$locale}.blog.post", ['slug' => $slug]);
    }

    public static function category(BlogCategory $category, string $locale, int $page = 1): ?string
    {
        $slug = $category->translationIn($locale)?->slug;

        if ($slug === null) {
            return null;
        }

        $url = route("marketing.{$locale}.blog.category", ['slug' => $slug]);

        return $page > 1 ? $url.'?page='.$page : $url;
    }

    /**
     * @return array<string, string> locale => URL, only where the post is translated
     */
    public static function postAlternates(BlogPost $post): array
    {
        return self::alternates(fn (string $locale): ?string => self::post($post, $locale));
    }

    /**
     * @return array<string, string>
     */
    public static function categoryAlternates(BlogCategory $category): array
    {
        return self::alternates(fn (string $locale): ?string => self::category($category, $locale));
    }

    /**
     * @param  callable(string): ?string  $url
     * @return array<string, string>
     */
    private static function alternates(callable $url): array
    {
        $urls = [];

        foreach (config('locales.interface') as $locale) {
            if (($found = $url($locale)) !== null) {
                $urls[$locale] = $found;
            }
        }

        return $urls;
    }
}
