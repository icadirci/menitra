<?php

declare(strict_types=1);

namespace App\Services\Blog;

use App\Enums\BlogCtaPlacement;
use App\Enums\BlogCtaStyle;

/**
 * What a CTA component renders: texts in the page's locale, the tracked
 * link and the placement. Built only by BlogRenderer.
 */
final readonly class BlogCtaView
{
    public function __construct(
        public BlogCtaStyle $style,
        public BlogCtaPlacement $placement,
        public string $heading,
        public string $buttonLabel,
        public string $href,
        public bool $external,
        public ?string $eyebrow = null,
        public ?string $body = null,
        public ?string $imageUrl = null,
    ) {}
}
