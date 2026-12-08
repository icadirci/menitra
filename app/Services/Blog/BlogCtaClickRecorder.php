<?php

declare(strict_types=1);

namespace App\Services\Blog;

use App\Enums\BlogCtaPlacement;
use App\Models\BlogCta;
use App\Models\BlogPost;
use Illuminate\Support\Facades\DB;

/**
 * Counts CTA clicks per post, placement and day with one atomic upsert.
 * Stores no visitor data (no IP, user agent, session or user id).
 */
final class BlogCtaClickRecorder
{
    public function record(BlogCta $cta, BlogPost $post, BlogCtaPlacement $placement): void
    {
        DB::table('blog_cta_clicks')->upsert(
            [[
                'blog_cta_id' => $cta->getKey(),
                'blog_post_id' => $post->getKey(),
                'placement' => $placement->value,
                'day' => now()->toDateString(),
                'clicks' => 1,
            ]],
            ['blog_cta_id', 'blog_post_id', 'placement', 'day'],
            ['clicks' => DB::raw('blog_cta_clicks.clicks + 1')],
        );
    }
}
