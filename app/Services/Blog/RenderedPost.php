<?php

declare(strict_types=1);

namespace App\Services\Blog;

/**
 * A post's language version prepared for the view (BlogRenderer).
 *
 * @phpstan-type Block array{type: string}&array<string, mixed>
 */
final readonly class RenderedPost
{
    /**
     * @param  list<array<string, mixed>>  $blocks  view-ready blocks (html, cta, image, callout, quote, faq)
     * @param  list<array{id: string, text: string, level: int}>  $toc  h2/h3 headings of the text blocks
     * @param  list<array{question: string, answer: string}>  $faq  plain-text FAQ for structured data
     * @param  array<string, BlogCtaView|null>  $slots  left, right, end, mobile_bar
     */
    public function __construct(
        public array $blocks,
        public array $toc,
        public int $readingMinutes,
        public array $faq,
        public array $slots,
    ) {}

    public function slot(string $name): ?BlogCtaView
    {
        return $this->slots[$name] ?? null;
    }
}
