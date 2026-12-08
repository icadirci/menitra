<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\BlogPosts\Pages;

use App\Filament\Admin\Concerns\SavesBlogPost;
use App\Filament\Admin\Resources\BlogPosts\BlogPostResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditBlogPost extends EditRecord
{
    use SavesBlogPost;

    protected static string $resource = BlogPostResource::class;

    protected function getHeaderActions(): array
    {
        return [
            BlogPostResource::previewActions(),
            DeleteAction::make(),
        ];
    }
}
