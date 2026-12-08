<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BlogCtaPlacement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Daily click counter of one CTA in one post and placement. Written only by
 * BlogCtaClickRecorder (atomic upsert); holds no visitor data.
 */
class BlogCtaClick extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'placement' => BlogCtaPlacement::class,
            'day' => 'date',
            'clicks' => 'integer',
        ];
    }

    public function cta(): BelongsTo
    {
        return $this->belongsTo(BlogCta::class, 'blog_cta_id');
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(BlogPost::class, 'blog_post_id');
    }
}
