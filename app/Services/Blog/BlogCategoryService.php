<?php

declare(strict_types=1);

namespace App\Services\Blog;

use App\Models\BlogCategory;
use App\Models\Translations\BlogCategoryTranslation;
use App\Services\Translations\TranslationWriter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Creates and updates blog categories: the slug of each language version is
 * derived from the name when left empty and must be unique in its locale;
 * translations are written by TranslationWriter::syncPlatform().
 */
final class BlogCategoryService
{
    public function __construct(private readonly TranslationWriter $translations) {}

    /**
     * @param  array<string, mixed>  $data  is_active, sort_order, translations.{locale}.{field}
     *
     * @throws ValidationException
     */
    public function save(?BlogCategory $category, array $data): BlogCategory
    {
        $translations = is_array($data['translations'] ?? null) ? $data['translations'] : [];
        $errors = [];

        foreach ($translations as $locale => $values) {
            if (! is_array($values) || ! is_string($locale)) {
                continue;
            }

            $name = trim((string) ($values['name'] ?? ''));
            $slug = Str::slug(trim((string) ($values['slug'] ?? '')) ?: $name, '-', $locale);
            $translations[$locale]['slug'] = $slug === '' ? null : mb_substr($slug, 0, 120);

            if ($name !== '' && $slug !== '' && $this->slugTaken($locale, $slug, $category)) {
                $errors["translations.{$locale}.slug"] = __('blog.admin.errors.slug_taken');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($category, $data, $translations): BlogCategory {
            $category ??= new BlogCategory;
            $category->fill(Arr::only($data, ['is_active', 'sort_order']))->save();
            $this->translations->syncPlatform($category, $translations, ['name', 'slug']);

            return $category;
        });
    }

    private function slugTaken(string $locale, string $slug, ?BlogCategory $category): bool
    {
        return BlogCategoryTranslation::query()
            ->where('locale', $locale)
            ->where('slug', $slug)
            ->when($category?->exists, fn ($query) => $query->where('blog_category_id', '!=', $category->getKey()))
            ->exists();
    }
}
