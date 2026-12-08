<?php

declare(strict_types=1);

namespace App\Services\Blog;

use App\Enums\BlogCtaPlacement;
use App\Enums\BlogCtaStyle;
use App\Models\BlogCta;
use App\Models\BlogPost;
use App\Models\Translations\BlogPostTranslation;
use App\Services\Media\PlatformMedia;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;

/**
 * Turns a post's language version into view-ready blocks.
 *
 * Markdown is rendered with raw HTML stripped and unsafe links dropped; `#`
 * headings become h2 (the page title is the only h1); h2/h3 get stable ids
 * for the table of contents; external links open in a new tab with
 * noopener/noreferrer. CTAs are rendered only when active and translated
 * into the page's locale, and link through the click counter (/blog/go/…)
 * unless $tracked is false (preview).
 */
final class BlogRenderer
{
    private const int WORDS_PER_MINUTE = 200;

    /** @var array<string, true> */
    private array $usedIds = [];

    /** @var list<array{id: string, text: string, level: int}> */
    private array $toc = [];

    private int $words = 0;

    public function render(BlogPost $post, BlogPostTranslation $translation, string $locale, bool $tracked = true): RenderedPost
    {
        $this->usedIds = [];
        $this->toc = [];
        $this->words = self::wordCount((string) $translation->excerpt);

        $body = $translation->body ?? [];
        $ctas = $this->ctas([...BlogBody::ctaIds($body), $post->left_cta_id, $post->right_cta_id, $post->end_cta_id]);
        $cta = fn (?int $id, BlogCtaPlacement $placement, ?BlogCtaStyle $style = null): ?BlogCtaView => $id === null ? null
            : $this->cta($ctas->get($id), $post, $locale, $placement, $style, $tracked);

        $blocks = [];
        $faq = [];

        foreach ($body as $block) {
            $data = $block['data'];

            $rendered = match ($block['type']) {
                'text' => ['type' => 'html', 'html' => $this->markdown($data['markdown'], $locale, headings: true)],
                'cta' => ($view = $cta($data['cta_id'], BlogCtaPlacement::Inline, BlogCtaStyle::tryFrom((string) $data['style']))) ? ['type' => 'cta', 'cta' => $view] : null,
                'image' => [
                    'type' => 'image',
                    'url' => PlatformMedia::url($data['path']),
                    'alt' => $data['alt'],
                    'caption' => $data['caption'],
                    'wide' => $data['wide'],
                    'width' => $data['width'] ?? null,
                    'height' => $data['height'] ?? null,
                ],
                'callout' => [
                    'type' => 'callout',
                    'tone' => $data['tone'],
                    'title' => $data['title'],
                    'html' => $this->markdown($data['markdown'], $locale),
                ],
                'quote' => ['type' => 'quote', 'text' => $data['text'], 'cite' => $data['cite']],
                'faq' => [
                    'type' => 'faq',
                    'items' => array_map(fn (array $item): array => [
                        'question' => $item['question'],
                        'html' => $this->markdown($item['answer'], $locale),
                    ], $data['items']),
                ],
                default => null,
            };

            if ($block['type'] === 'faq') {
                foreach ($rendered['items'] as $index => $item) {
                    $faq[] = ['question' => $item['question'], 'answer' => Str::squish(html_entity_decode(strip_tags($item['html']->toHtml()), ENT_QUOTES | ENT_HTML5))];
                    $this->words += self::wordCount($item['question'].' '.$data['items'][$index]['answer']);
                }
            }

            $this->words += match ($block['type']) {
                'text', 'callout' => self::wordCount($data['markdown']),
                'quote' => self::wordCount($data['text']),
                default => 0,
            };

            if ($rendered !== null) {
                $blocks[] = $rendered;
            }
        }

        $right = $cta($post->right_cta_id, BlogCtaPlacement::Right);
        $end = $cta($post->end_cta_id, BlogCtaPlacement::End);
        $barSource = $post->right_cta_id ?? $post->end_cta_id;

        return new RenderedPost(
            blocks: $blocks,
            toc: $post->show_toc ? $this->toc : [],
            readingMinutes: max(1, (int) ceil($this->words / self::WORDS_PER_MINUTE)),
            faq: $faq,
            slots: [
                'left' => $cta($post->left_cta_id, BlogCtaPlacement::Left),
                'right' => $right,
                'end' => $end,
                'mobile_bar' => $post->mobile_bar ? $cta($barSource, BlogCtaPlacement::MobileBar) : null,
            ],
        );
    }

    /**
     * Markdown → safe HTML. With $headings, h1 becomes h2 and h2/h3 get ids
     * and enter the table of contents.
     */
    public function markdown(string $markdown, string $locale, bool $headings = false): HtmlString
    {
        $html = Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
            'external_link' => [
                'internal_hosts' => [config('tenancy.central_domain')],
                'open_in_new_window' => true,
                'nofollow' => '',
                'noopener' => 'external',
                'noreferrer' => 'external',
            ],
        ], [new ExternalLinkExtension]);

        if (! $headings) {
            // Headings inside callouts and FAQ answers stay out of the outline.
            return new HtmlString((string) preg_replace('#<(/?)h[1-6]>#', '<$1p>', $html));
        }

        $html = (string) preg_replace('#<(/?)h1>#', '<$1h2>', $html);

        $html = (string) preg_replace_callback('#<h([23])>(.*?)</h\1>#s', function (array $match) use ($locale): string {
            $text = Str::squish(html_entity_decode(strip_tags($match[2]), ENT_QUOTES | ENT_HTML5));
            $id = $this->uniqueId(Str::slug($text, '-', $locale) ?: 'bolum');
            $this->toc[] = ['id' => $id, 'text' => $text, 'level' => (int) $match[1]];

            return "<h{$match[1]} id=\"{$id}\">{$match[2]}</h{$match[1]}>";
        }, $html);

        return new HtmlString($html);
    }

    /**
     * @param  list<int|null>  $ids
     * @return Collection<int, BlogCta>
     */
    private function ctas(array $ids): Collection
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? new Collection : BlogCta::query()->active()->with('translations')->whereKey($ids)->get()->keyBy('id');
    }

    private function cta(?BlogCta $cta, BlogPost $post, string $locale, BlogCtaPlacement $placement, ?BlogCtaStyle $style, bool $tracked): ?BlogCtaView
    {
        $text = $cta?->translations->firstWhere('locale', $locale);
        $destination = $cta?->destination($locale);

        if ($cta === null || $text === null || $destination === null) {
            return null;
        }

        return new BlogCtaView(
            style: $style ?? $cta->style,
            placement: $placement,
            heading: $text->heading,
            buttonLabel: $text->button_label,
            href: $tracked
                ? route('blog.cta', ['cta' => $cta->public_id, 'p' => $post->public_id, 'at' => $placement->value, 'l' => $locale])
                : $destination,
            external: ! str_starts_with($destination, '/') && parse_url($destination, PHP_URL_HOST) !== config('tenancy.central_domain'),
            eyebrow: $text->eyebrow,
            body: $text->body,
            imageUrl: $cta->image_path !== null ? PlatformMedia::url($cta->image_path) : null,
        );
    }

    /**
     * Reading time from the stored blocks without rendering them (post cards).
     */
    public static function estimateMinutes(BlogPostTranslation $translation): int
    {
        $words = self::wordCount((string) $translation->excerpt);

        foreach ($translation->body ?? [] as $block) {
            $data = $block['data'] ?? [];
            $words += match ($block['type'] ?? null) {
                'text', 'callout' => self::wordCount((string) ($data['markdown'] ?? '')),
                'quote' => self::wordCount((string) ($data['text'] ?? '')),
                'faq' => array_sum(array_map(fn (array $item): int => self::wordCount($item['question'].' '.$item['answer']), $data['items'] ?? [])),
                default => 0,
            };
        }

        return max(1, (int) ceil($words / self::WORDS_PER_MINUTE));
    }

    private static function wordCount(string $text): int
    {
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    private function uniqueId(string $id): string
    {
        $candidate = $id;
        $suffix = 2;

        while (isset($this->usedIds[$candidate])) {
            $candidate = $id.'-'.$suffix++;
        }

        $this->usedIds[$candidate] = true;

        return $candidate;
    }
}
