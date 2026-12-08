<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\BlogCtas\Pages;

use App\Filament\Admin\Concerns\SavesPlatformTranslations;
use App\Filament\Admin\Resources\BlogCtas\BlogCtaResource;
use Filament\Resources\Pages\CreateRecord;

class CreateBlogCta extends CreateRecord
{
    use SavesPlatformTranslations;

    protected static string $resource = BlogCtaResource::class;

    protected function translationFields(): array
    {
        return ['eyebrow', 'heading', 'body', 'button_label'];
    }

    protected function requiredTranslationFields(): array
    {
        return ['heading', 'button_label'];
    }
}
