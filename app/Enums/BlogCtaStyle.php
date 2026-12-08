<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Look of a blog call to action. Each style works in every placement; the
 * side rails render a narrow variant of it.
 */
enum BlogCtaStyle: string implements HasLabel
{
    /** Dark brand band across the article width. */
    case Banner = 'banner';
    /** White card, optional image next to the text. */
    case Card = 'card';
    /** Light box with an accent border, reads like part of the text. */
    case Inline = 'inline';
    /** Only the button (and the heading as its label line). */
    case Button = 'button';

    public function getLabel(): string
    {
        return __("blog.admin.cta_styles.{$this->value}");
    }
}
