<?php

declare(strict_types=1);

namespace App\Models\Translations;

use App\Models\BlogPost;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One language version of a blog post. `body` is the ordered block list
 * written only through BlogPostService (normalised by BlogBody).
 */
class BlogPostTranslation extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'locale',
        'slug',
        'title',
        'excerpt',
        'body',
        'cover_alt',
        'meta_title',
        'meta_description',
        'canonical_url',
        'noindex',
    ];

    protected function casts(): array
    {
        return [
            'body' => 'array',
            'noindex' => 'boolean',
        ];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(BlogPost::class, 'blog_post_id');
    }
}
