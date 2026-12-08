<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BlogPostStatus;
use App\Models\BlogPost;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BlogPost>
 */
class BlogPostFactory extends Factory
{
    public function definition(): array
    {
        return [
            'status' => BlogPostStatus::Published,
            'published_at' => now()->subDay(),
            'show_toc' => true,
            'mobile_bar' => true,
        ];
    }

    public function draft(): static
    {
        return $this->state(['status' => BlogPostStatus::Draft, 'published_at' => null]);
    }

    public function scheduled(): static
    {
        return $this->state(['status' => BlogPostStatus::Published, 'published_at' => now()->addDay()]);
    }

    /**
     * @param  array<string, array<string, mixed>>  $translations  locale => slug, title, body, …
     */
    public function withTranslations(array $translations): static
    {
        return $this->afterCreating(function (BlogPost $post) use ($translations): void {
            foreach ($translations as $locale => $fields) {
                $post->translations()->create([
                    'locale' => $locale,
                    'body' => [['type' => 'text', 'data' => ['markdown' => 'Metin.']]],
                    ...$fields,
                ]);
            }
        });
    }
}
