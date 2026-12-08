<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\BlogCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BlogCategory>
 */
class BlogCategoryFactory extends Factory
{
    public function definition(): array
    {
        return ['is_active' => true, 'sort_order' => 0];
    }

    /**
     * @param  array<string, array<string, mixed>>  $translations  locale => fields (slug, name, …)
     */
    public function withTranslations(array $translations): static
    {
        return $this->afterCreating(function (BlogCategory $category) use ($translations): void {
            foreach ($translations as $locale => $fields) {
                $category->translations()->create(['locale' => $locale, ...$fields]);
            }
        });
    }
}
