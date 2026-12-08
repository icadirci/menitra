<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BlogPostStatus;
use App\Models\Concerns\HasTranslations;
use App\Models\Translations\BlogPostTranslation;
use App\Services\Blog\BlogBody;
use App\Services\Media\PlatformMedia;
use Database\Factories\BlogPostFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Marketing blog post (platform content, not tenant-owned). Written only
 * through BlogPostService. Live = published and published_at in the past;
 * a language version exists only where the post has a translation (public
 * pages never fall back to another language).
 */
class BlogPost extends Model
{
    /** @use HasFactory<BlogPostFactory> */
    use HasFactory, HasTranslations, HasUlids;

    /** @var list<string> */
    protected $fillable = [
        'blog_category_id',
        'status',
        'published_at',
        'author_name',
        'cover_image_path',
        'is_featured',
        'show_toc',
        'left_cta_id',
        'right_cta_id',
        'end_cta_id',
        'mobile_bar',
    ];

    protected static function booted(): void
    {
        // Body images and the cover go with the post (after commit, PlatformMedia prefix only).
        static::deleting(function (self $post): void {
            $media = app(PlatformMedia::class);
            $media->deleteAfterCommit($post->cover_image_path);

            foreach ($post->translations()->get() as $translation) {
                foreach (BlogBody::imagePaths($translation->body ?? []) as $path) {
                    $media->deleteAfterCommit($path);
                }
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => BlogPostStatus::class,
            'published_at' => 'immutable_datetime',
            'is_featured' => 'boolean',
            'show_toc' => 'boolean',
            'mobile_bar' => 'boolean',
        ];
    }

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(BlogCategory::class, 'blog_category_id');
    }

    public function leftCta(): BelongsTo
    {
        return $this->belongsTo(BlogCta::class, 'left_cta_id');
    }

    public function rightCta(): BelongsTo
    {
        return $this->belongsTo(BlogCta::class, 'right_cta_id');
    }

    public function endCta(): BelongsTo
    {
        return $this->belongsTo(BlogCta::class, 'end_cta_id');
    }

    public function clicks(): HasMany
    {
        return $this->hasMany(BlogCtaClick::class);
    }

    /**
     * Live posts: published, published_at reached.
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query
            ->where('status', BlogPostStatus::Published)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now());
    }

    /**
     * Posts with a language version in $locale.
     */
    public function scopeInLocale(Builder $query, string $locale): Builder
    {
        return $query->whereHas('translations', fn (Builder $translation) => $translation->where('locale', $locale));
    }

    public function isLive(): bool
    {
        return $this->status === BlogPostStatus::Published
            && $this->published_at !== null
            && $this->published_at->isPast();
    }

    public function isScheduled(): bool
    {
        return $this->status === BlogPostStatus::Published
            && $this->published_at !== null
            && $this->published_at->isFuture();
    }

    public function translationIn(string $locale): ?BlogPostTranslation
    {
        /** @var BlogPostTranslation|null */
        return $this->translations->firstWhere('locale', $locale);
    }

    public function coverUrl(): ?string
    {
        return $this->cover_image_path !== null ? PlatformMedia::url($this->cover_image_path) : null;
    }

    protected function translationModel(): string
    {
        return BlogPostTranslation::class;
    }

    protected function translationFallbackLocale(): ?string
    {
        return config('locales.default');
    }
}
