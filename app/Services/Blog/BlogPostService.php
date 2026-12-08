<?php

declare(strict_types=1);

namespace App\Services\Blog;

use App\Enums\BlogPostStatus;
use App\Models\BlogCategory;
use App\Models\BlogCta;
use App\Models\BlogPost;
use App\Models\Translations\BlogPostTranslation;
use App\Services\Media\PlatformMedia;
use App\Support\Media\TenantMediaPath;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Creates and updates blog posts with their language versions in one
 * transaction. Everything is validated here again (the /admin form is only
 * presentation): known category and CTAs, images inside platform/blog/,
 * a slug per locale that no other post uses, body blocks through BlogBody.
 *
 * The default locale is required; other locales are optional and removed
 * when left empty. Images no longer referenced are deleted after commit.
 */
final class BlogPostService
{
    /** @var list<string> */
    private const array BASE_FIELDS = [
        'blog_category_id', 'status', 'published_at', 'author_name', 'cover_image_path',
        'is_featured', 'show_toc', 'left_cta_id', 'right_cta_id', 'end_cta_id', 'mobile_bar',
    ];

    public function __construct(private readonly PlatformMedia $media) {}

    /**
     * @param  array<string, mixed>  $data  base fields + translations.{locale}.{field}
     *
     * @throws ValidationException
     */
    public function save(?BlogPost $post, array $data): BlogPost
    {
        $base = $this->base($data);
        $rows = $this->translations($post, is_array($data['translations'] ?? null) ? $data['translations'] : []);

        return DB::transaction(function () use ($post, $base, $rows): BlogPost {
            $oldImages = $post !== null ? $this->images($post) : [];

            $post ??= new BlogPost;
            $post->fill($base)->save();

            foreach ($rows as $locale => $values) {
                if ($values === null) {
                    $post->translations()->where('locale', $locale)->delete();

                    continue;
                }

                $post->translations()->updateOrCreate(['locale' => $locale], $values);
            }

            $post->unsetRelation('translations');

            foreach (array_diff($oldImages, $this->images($post)) as $path) {
                $this->media->deleteAfterCommit($path);
            }

            return $post;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function base(array $data): array
    {
        $base = Arr::only($data, self::BASE_FIELDS);
        $errors = [];

        $status = $base['status'] ?? BlogPostStatus::Draft;
        $status = $status instanceof BlogPostStatus ? $status : BlogPostStatus::tryFrom((string) $status);
        if ($status === null) {
            $errors['status'] = __('validation.in', ['attribute' => 'status']);
        }
        $base['status'] = $status;

        $publishedAt = $base['published_at'] ?? null;
        $base['published_at'] = $publishedAt === null || $publishedAt === ''
            ? ($status === BlogPostStatus::Published ? CarbonImmutable::now() : null)
            : CarbonImmutable::parse($publishedAt);

        $base['blog_category_id'] = $this->existingId($base['blog_category_id'] ?? null, BlogCategory::class, 'blog_category_id', $errors);

        $ctaIds = BlogCta::query()->pluck('id')->all();
        foreach (['left_cta_id', 'right_cta_id', 'end_cta_id'] as $slot) {
            $id = $base[$slot] ?? null;
            $id = $id === null || $id === '' ? null : filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || ($id !== null && ! in_array($id, $ctaIds, true))) {
                $errors[$slot] = __('validation.exists', ['attribute' => $slot]);
            }
            $base[$slot] = $id ?: null;
        }

        $cover = $base['cover_image_path'] ?? null;
        $cover = is_array($cover) ? (array_values($cover)[0] ?? null) : $cover;
        if ($cover !== null && (! is_string($cover) || ! PlatformMedia::ownsIn($cover, PlatformMedia::BLOG_DIRECTORY))) {
            $errors['cover_image_path'] = __('validation.image', ['attribute' => 'cover']);
        }
        $base['cover_image_path'] = $cover;

        $author = trim((string) ($base['author_name'] ?? ''));
        $base['author_name'] = $author === '' ? null : mb_substr($author, 0, 120);

        foreach (['is_featured', 'show_toc', 'mobile_bar'] as $flag) {
            $base[$flag] = filter_var($base[$flag] ?? ($flag !== 'is_featured'), FILTER_VALIDATE_BOOL);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, array<string, mixed>|null> locale => values (null = remove)
     *
     * @throws ValidationException
     */
    private function translations(?BlogPost $post, array $input): array
    {
        $default = config('locales.default');
        $ctaIds = BlogCta::query()->pluck('id')->all();
        $rows = [];
        $errors = [];

        foreach (config('locales.interface') as $locale) {
            $values = is_array($input[$locale] ?? null) ? $input[$locale] : [];
            $title = $this->string($values['title'] ?? null, 200);
            $body = $this->withImageSizes(BlogBody::normalise(is_array($values['body'] ?? null) ? $values['body'] : [], $ctaIds));

            if ($title === null && $body === [] && $locale !== $default) {
                $rows[$locale] = null;

                continue;
            }

            if ($title === null) {
                $errors["translations.{$locale}.title"] = __('validation.required', ['attribute' => __('blog.admin.fields.title')]);
            }

            if ($body === []) {
                $errors["translations.{$locale}.body"] = __('blog.admin.errors.body_required');
            }

            $slug = Str::slug($this->string($values['slug'] ?? null, 160) ?? (string) $title, '-', $locale);
            $slug = mb_substr($slug, 0, 160);

            if ($slug === '') {
                $errors["translations.{$locale}.slug"] = __('validation.required', ['attribute' => __('blog.admin.fields.slug')]);
            } elseif ($this->slugTaken($locale, $slug, $post)) {
                $errors["translations.{$locale}.slug"] = __('blog.admin.errors.slug_taken');
            }

            $canonical = $this->string($values['canonical_url'] ?? null, 2048);
            if ($canonical !== null && (filter_var($canonical, FILTER_VALIDATE_URL) === false || ! str_starts_with($canonical, 'https://'))) {
                $errors["translations.{$locale}.canonical_url"] = __('blog.admin.errors.https_url');
            }

            $rows[$locale] = [
                'slug' => $slug,
                'title' => $title,
                'excerpt' => $this->string($values['excerpt'] ?? null, 600),
                'body' => $body,
                'cover_alt' => $this->string($values['cover_alt'] ?? null, 200),
                'meta_title' => $this->string($values['meta_title'] ?? null, 120),
                'meta_description' => $this->string($values['meta_description'] ?? null, 320),
                'canonical_url' => $canonical,
                'noindex' => filter_var($values['noindex'] ?? false, FILTER_VALIDATE_BOOL),
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }

    /**
     * Stores each body image's pixel size, so the page reserves its space
     * (no layout shift). Read once per new image.
     *
     * @param  list<array{type: string, data: array<string, mixed>}>  $body
     * @return list<array{type: string, data: array<string, mixed>}>
     */
    private function withImageSizes(array $body): array
    {
        foreach ($body as $index => $block) {
            if ($block['type'] !== 'image' || ($block['data']['width'] !== null && $block['data']['height'] !== null)) {
                continue;
            }

            $contents = Storage::disk(TenantMediaPath::DISK)->get($block['data']['path']);
            $size = is_string($contents) ? @getimagesizefromstring($contents) : false;

            if ($size !== false) {
                $body[$index]['data']['width'] = $size[0];
                $body[$index]['data']['height'] = $size[1];
            }
        }

        return $body;
    }

    private function slugTaken(string $locale, string $slug, ?BlogPost $post): bool
    {
        return BlogPostTranslation::query()
            ->where('locale', $locale)
            ->where('slug', $slug)
            ->when($post?->exists, fn ($query) => $query->where('blog_post_id', '!=', $post->getKey()))
            ->exists();
    }

    /**
     * @return list<string>
     */
    private function images(BlogPost $post): array
    {
        $paths = $post->cover_image_path !== null ? [$post->cover_image_path] : [];

        foreach ($post->translations()->get() as $translation) {
            array_push($paths, ...BlogBody::imagePaths($translation->body ?? []));
        }

        return array_values(array_unique($paths));
    }

    /**
     * @param  class-string<Model>  $model
     * @param  array<string, string>  $errors
     */
    private function existingId(mixed $value, string $model, string $field, array &$errors): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($id === false || ! $model::query()->whereKey($id)->exists()) {
            $errors[$field] = __('validation.exists', ['attribute' => $field]);

            return null;
        }

        return $id;
    }

    private function string(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
