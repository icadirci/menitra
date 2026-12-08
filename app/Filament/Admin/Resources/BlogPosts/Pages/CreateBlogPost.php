<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\BlogPosts\Pages;

use App\Filament\Admin\Concerns\SavesBlogPost;
use App\Filament\Admin\Resources\BlogPosts\BlogPostResource;
use Filament\Resources\Pages\CreateRecord;

class CreateBlogPost extends CreateRecord
{
    use SavesBlogPost;

    protected static string $resource = BlogPostResource::class;

    /** Stay on the post after creating it: previewing and polishing come next. */
    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
