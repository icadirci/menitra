<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\BlogCtas\Pages;

use App\Filament\Admin\Concerns\SavesPlatformTranslations;
use App\Filament\Admin\Resources\BlogCtas\BlogCtaResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditBlogCta extends EditRecord
{
    use SavesPlatformTranslations;

    protected static string $resource = BlogCtaResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function translationFields(): array
    {
        return ['eyebrow', 'heading', 'body', 'button_label'];
    }

    protected function requiredTranslationFields(): array
    {
        return ['heading', 'button_label'];
    }
}
