<?php

declare(strict_types=1);

namespace App\Filament\Admin\Concerns;

use App\Filament\Admin\Forms\PlatformTranslatableFields;
use App\Filament\App\Support\ServiceCall;
use App\Models\BlogPost;
use App\Services\Blog\BlogPostService;
use Illuminate\Database\Eloquent\Model;

/**
 * Create/Edit page glue for blog posts: BlogPostService validates and saves
 * everything (base fields, language versions, body blocks, images).
 */
trait SavesBlogPost
{
    /** @var list<string> */
    private array $blogTranslationFields = [
        'title', 'slug', 'excerpt', 'body', 'cover_alt', 'meta_title', 'meta_description', 'canonical_url', 'noindex',
    ];

    protected function handleRecordCreation(array $data): Model
    {
        return ServiceCall::run(fn (): BlogPost => app(BlogPostService::class)->save(null, $data));
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var BlogPost $record */
        return ServiceCall::run(fn (): BlogPost => app(BlogPostService::class)->save($record, $data));
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['translations'] = PlatformTranslatableFields::fillFrom($this->getRecord(), $this->blogTranslationFields);

        foreach ($data['translations'] as $locale => $values) {
            $data['translations'][$locale]['body'] = $values['body'] ?? [];
            $data['translations'][$locale]['noindex'] = (bool) ($values['noindex'] ?? false);
        }

        return $data;
    }
}
