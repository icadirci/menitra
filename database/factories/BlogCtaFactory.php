<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BlogCtaStyle;
use App\Enums\BlogCtaTarget;
use App\Models\BlogCta;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BlogCta>
 */
class BlogCtaFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'CTA '.$this->faker->unique()->word(),
            'style' => BlogCtaStyle::Banner,
            'target' => BlogCtaTarget::Register,
            'is_active' => true,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $translations  locale => heading, button_label, …
     */
    public function withTranslations(array $translations = [
        'tr' => ['heading' => 'Ücretsiz deneyin', 'button_label' => 'Hemen başla'],
        'en' => ['heading' => 'Try it free', 'button_label' => 'Start now'],
    ]): static
    {
        return $this->afterCreating(function (BlogCta $cta) use ($translations): void {
            foreach ($translations as $locale => $fields) {
                $cta->translations()->create(['locale' => $locale, ...$fields]);
            }
        });
    }
}
