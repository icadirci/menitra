<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Per-page SEO data for layouts/marketing when the page is not one of the
 * fixed MarketingUrl::PAGES (blog posts, categories, paginated lists).
 * Without it the layout derives canonical and hreflang from the page name.
 */
final readonly class PageSeo
{
    /**
     * @param  array<string, string>  $alternates  locale => URL; the language switcher falls back to the blog index for missing locales
     * @param  list<array<string, mixed>>  $jsonLd  schema.org objects, encoded safely by the layout
     */
    public function __construct(
        public string $canonical,
        public array $alternates = [],
        public string $ogType = 'website',
        public ?string $image = null,
        public bool $noindex = false,
        public ?string $publishedTime = null,
        public ?string $modifiedTime = null,
        public ?string $section = null,
        public array $jsonLd = [],
        public ?string $prev = null,
        public ?string $next = null,
    ) {}

    public function xDefault(): ?string
    {
        return $this->alternates[config('locales.default')] ?? null;
    }

    /**
     * JSON for <script type="application/ld+json">: `<`, `>` and `&` are
     * escaped, so tenant-free admin text can never close the script element.
     */
    public function jsonLdScript(array $object): string
    {
        return (string) json_encode(
            ['@context' => 'https://schema.org', ...$object],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
        );
    }
}
