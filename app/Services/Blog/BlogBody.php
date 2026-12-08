<?php

declare(strict_types=1);

namespace App\Services\Blog;

use App\Enums\BlogCtaStyle;
use App\Services\Media\PlatformMedia;

/**
 * The block list of a blog post's language version (blog_post_translations.body).
 *
 * normalise() is the only way into the column: it keeps known block types
 * and their allow-listed fields, trims and caps strings, drops empty blocks,
 * CTA references that are not in $ctaIds and image paths outside
 * platform/blog/. The result is a plain list of {type, data}.
 *
 * Block types:
 *  - text     {markdown}                       Markdown, raw HTML stripped at render time
 *  - cta      {cta_id, style|null}             reusable BlogCta; style overrides the CTA's own
 *  - image    {path, alt, caption|null, wide, width|null, height|null}
 *                                              uploaded through PlatformMedia; size filled in by BlogPostService
 *  - callout  {tone, title|null, markdown}     tip / info / warning box
 *  - quote    {text, cite|null}
 *  - faq      {items: [{question, answer}]}    also emitted as FAQPage structured data
 */
final class BlogBody
{
    public const array TYPES = ['text', 'cta', 'image', 'callout', 'quote', 'faq'];

    public const array CALLOUT_TONES = ['tip', 'info', 'warning'];

    public const int MAX_BLOCKS = 200;

    public const int MAX_FAQ_ITEMS = 20;

    /**
     * @param  array<array-key, mixed>  $blocks  Filament Builder state (keyed by uuid) or a stored list
     * @param  list<int>  $ctaIds  CTAs that may be referenced
     * @return list<array{type: string, data: array<string, mixed>}>
     */
    public static function normalise(array $blocks, array $ctaIds): array
    {
        $clean = [];

        foreach (array_slice(array_values($blocks), 0, self::MAX_BLOCKS) as $block) {
            if (! is_array($block) || ! in_array($block['type'] ?? null, self::TYPES, true) || ! is_array($block['data'] ?? null)) {
                continue;
            }

            $data = match ($block['type']) {
                'text' => self::text($block['data']),
                'cta' => self::cta($block['data'], $ctaIds),
                'image' => self::image($block['data']),
                'callout' => self::callout($block['data']),
                'quote' => self::quote($block['data']),
                'faq' => self::faq($block['data']),
            };

            if ($data !== null) {
                $clean[] = ['type' => $block['type'], 'data' => $data];
            }
        }

        return $clean;
    }

    /**
     * @param  array<array-key, mixed>  $blocks
     * @return list<string>
     */
    public static function imagePaths(array $blocks): array
    {
        $paths = [];

        foreach ($blocks as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'image' && is_string($block['data']['path'] ?? null)) {
                $paths[] = $block['data']['path'];
            }
        }

        return $paths;
    }

    /**
     * @param  array<array-key, mixed>  $blocks
     * @return list<int>
     */
    public static function ctaIds(array $blocks): array
    {
        $ids = [];

        foreach ($blocks as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'cta' && is_int($block['data']['cta_id'] ?? null)) {
                $ids[] = $block['data']['cta_id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private static function text(array $data): ?array
    {
        $markdown = self::string($data['markdown'] ?? null, 20000);

        return $markdown === null ? null : ['markdown' => $markdown];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $ctaIds
     * @return array<string, mixed>|null
     */
    private static function cta(array $data, array $ctaIds): ?array
    {
        $id = filter_var($data['cta_id'] ?? null, FILTER_VALIDATE_INT);

        if ($id === false || ! in_array($id, $ctaIds, true)) {
            return null;
        }

        $style = $data['style'] ?? null;
        // Filament hands enum-backed selects over as enum instances.
        $style = $style instanceof BlogCtaStyle ? $style : (is_string($style) ? BlogCtaStyle::tryFrom($style) : null);

        return ['cta_id' => $id, 'style' => $style?->value];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private static function image(array $data): ?array
    {
        $path = $data['path'] ?? null;

        // A single FileUpload's state can still be [uuid => path].
        if (is_array($path)) {
            $path = array_values($path)[0] ?? null;
        }

        if (! is_string($path) || ! PlatformMedia::ownsIn($path, PlatformMedia::BLOG_DIRECTORY)) {
            return null;
        }

        return [
            'path' => $path,
            'alt' => self::string($data['alt'] ?? null, 200) ?? '',
            'caption' => self::string($data['caption'] ?? null, 300),
            'wide' => filter_var($data['wide'] ?? false, FILTER_VALIDATE_BOOL),
            'width' => self::dimension($data['width'] ?? null),
            'height' => self::dimension($data['height'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private static function callout(array $data): ?array
    {
        $markdown = self::string($data['markdown'] ?? null, 4000);

        if ($markdown === null) {
            return null;
        }

        $tone = in_array($data['tone'] ?? null, self::CALLOUT_TONES, true) ? $data['tone'] : 'tip';

        return ['tone' => $tone, 'title' => self::string($data['title'] ?? null, 120), 'markdown' => $markdown];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private static function quote(array $data): ?array
    {
        $text = self::string($data['text'] ?? null, 1000);

        return $text === null ? null : ['text' => $text, 'cite' => self::string($data['cite'] ?? null, 160)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private static function faq(array $data): ?array
    {
        $items = [];

        foreach (is_array($data['items'] ?? null) ? array_values($data['items']) : [] as $item) {
            $question = is_array($item) ? self::string($item['question'] ?? null, 255) : null;
            $answer = is_array($item) ? self::string($item['answer'] ?? null, 4000) : null;

            if ($question !== null && $answer !== null) {
                $items[] = ['question' => $question, 'answer' => $answer];
            }
        }

        return $items === [] ? null : ['items' => array_slice($items, 0, self::MAX_FAQ_ITEMS)];
    }

    private static function dimension(mixed $value): ?int
    {
        $value = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);

        return $value === false ? null : $value;
    }

    private static function string(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim(str_replace("\r\n", "\n", $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
