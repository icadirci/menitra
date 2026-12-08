<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Where a CTA was shown when it was clicked (blog_cta_clicks.placement).
 */
enum BlogCtaPlacement: string implements HasLabel
{
    case Inline = 'inline';
    case Left = 'left';
    case Right = 'right';
    case End = 'end';
    case MobileBar = 'mobile_bar';

    public function getLabel(): string
    {
        return __("blog.admin.placements.{$this->value}");
    }
}
