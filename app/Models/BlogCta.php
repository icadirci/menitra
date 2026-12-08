<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BlogCtaStyle;
use App\Enums\BlogCtaTarget;
use App\Models\Concerns\HasTranslations;
use App\Models\Translations\BlogCtaTranslation;
use App\Services\Media\PlatformMedia;
use Database\Factories\BlogCtaFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * Reusable call to action of the blog (e.g. "Start your free trial"),
 * placed inline in a post's body or in its side/end slots. Editing it
 * changes every post that uses it.
 */
class BlogCta extends Model
{
    /** @use HasFactory<BlogCtaFactory> */
    use HasFactory, HasTranslations, HasUlids;

    /** @var list<string> */
    protected $fillable = [
        'name',
        'style',
        'target',
        'custom_url',
        'image_path',
        'is_active',
    ];

    /** https:// URL or a path on this site (not protocol-relative). */
    public const string CUSTOM_URL_PATTERN = '#^(https://[^\s<>"]+|/(?!/)[^\s<>"]*)$#';

    protected static function booted(): void
    {
        // The form validates too; this keeps any other writer from storing a javascript:/http: target.
        static::saving(function (self $cta): void {
            if ($cta->target === BlogCtaTarget::Custom && preg_match(self::CUSTOM_URL_PATTERN, (string) $cta->custom_url) !== 1) {
                throw new InvalidArgumentException('A custom blog CTA needs an https:// URL or a site path.');
            }

            if ($cta->target !== BlogCtaTarget::Custom) {
                $cta->custom_url = null;
            }

            if ($cta->isDirty('image_path') && $cta->image_path !== null && ! PlatformMedia::ownsIn($cta->image_path, PlatformMedia::BLOG_DIRECTORY)) {
                throw new InvalidArgumentException('Blog CTA images must be stored through PlatformMedia.');
            }
        });

        static::updated(function (self $cta): void {
            if ($cta->wasChanged('image_path')) {
                app(PlatformMedia::class)->deleteAfterCommit($cta->getOriginal('image_path'));
            }
        });

        static::deleted(fn (self $cta) => app(PlatformMedia::class)->deleteAfterCommit($cta->image_path));
    }

    protected function casts(): array
    {
        return [
            'style' => BlogCtaStyle::class,
            'target' => BlogCtaTarget::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function clicks(): HasMany
    {
        return $this->hasMany(BlogCtaClick::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Where the button leads, in the visitor's locale.
     */
    public function destination(string $locale): ?string
    {
        return $this->target === BlogCtaTarget::Custom ? $this->custom_url : $this->target->url($locale);
    }

    protected function translationModel(): string
    {
        return BlogCtaTranslation::class;
    }

    protected function translationFallbackLocale(): ?string
    {
        return config('locales.default');
    }
}
