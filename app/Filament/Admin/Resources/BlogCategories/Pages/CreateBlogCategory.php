<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\BlogCategories\Pages;

use App\Filament\Admin\Concerns\SavesBlogCategory;
use App\Filament\Admin\Resources\BlogCategories\BlogCategoryResource;
use Filament\Resources\Pages\CreateRecord;

class CreateBlogCategory extends CreateRecord
{
    use SavesBlogCategory;

    protected static string $resource = BlogCategoryResource::class;
}
