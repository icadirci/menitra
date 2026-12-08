<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * A blog post is live when it is published and its published_at has passed
 * (a future date schedules it).
 */
enum BlogPostStatus: string implements HasLabel
{
    case Draft = 'draft';
    case Published = 'published';

    public function getLabel(): string
    {
        return __("blog.admin.statuses.{$this->value}");
    }
}
