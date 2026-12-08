<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\BlogCtas\Pages;

use App\Filament\Admin\Resources\BlogCtas\BlogCtaResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListBlogCtas extends ListRecords
{
    protected static string $resource = BlogCtaResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
