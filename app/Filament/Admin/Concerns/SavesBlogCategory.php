<?php

declare(strict_types=1);

namespace App\Filament\Admin\Concerns;

use App\Filament\Admin\Forms\PlatformTranslatableFields;
use App\Filament\App\Support\ServiceCall;
use App\Models\BlogCategory;
use App\Services\Blog\BlogCategoryService;
use Illuminate\Database\Eloquent\Model;

/**
 * Create/Edit page glue for blog categories: BlogCategoryService does the work.
 */
trait SavesBlogCategory
{
    protected function handleRecordCreation(array $data): Model
    {
        return ServiceCall::run(fn (): BlogCategory => app(BlogCategoryService::class)->save(null, $data));
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var BlogCategory $record */
        return ServiceCall::run(fn (): BlogCategory => app(BlogCategoryService::class)->save($record, $data));
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['translations'] = PlatformTranslatableFields::fillFrom($this->getRecord(), ['name', 'slug', 'description', 'meta_title', 'meta_description']);

        return $data;
    }
}
