<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\Blog\BlogBody;
use PHPUnit\Framework\TestCase;

class BlogBodyTest extends TestCase
{
    private const string IMAGE = 'platform/blog/0b7c4c4e-2a7d-4f2e-9c1a-1f7a8a9b0c1d.webp';

    public function test_it_keeps_known_blocks_and_allow_listed_fields_only(): void
    {
        $body = BlogBody::normalise([
            'uuid-1' => ['type' => 'text', 'data' => ['markdown' => "  Merhaba \r\n", 'html' => '<b>x</b>']],
            'uuid-2' => ['type' => 'video', 'data' => ['url' => 'https://example.com']],
            'uuid-3' => ['type' => 'cta', 'data' => ['cta_id' => '7', 'style' => 'card']],
            'uuid-4' => ['type' => 'quote', 'data' => ['text' => 'Söz', 'cite' => '']],
        ], [7]);

        $this->assertSame([
            ['type' => 'text', 'data' => ['markdown' => 'Merhaba']],
            ['type' => 'cta', 'data' => ['cta_id' => 7, 'style' => 'card']],
            ['type' => 'quote', 'data' => ['text' => 'Söz', 'cite' => null]],
        ], $body);
    }

    public function test_it_drops_unknown_ctas_foreign_images_and_empty_blocks(): void
    {
        $body = BlogBody::normalise([
            ['type' => 'cta', 'data' => ['cta_id' => 99]],
            ['type' => 'image', 'data' => ['path' => 'tenants/abc/items/x.webp', 'alt' => 'x']],
            ['type' => 'image', 'data' => ['path' => 'platform/shop/0b7c4c4e-2a7d-4f2e-9c1a-1f7a8a9b0c1d.webp', 'alt' => 'x']],
            ['type' => 'text', 'data' => ['markdown' => '   ']],
            ['type' => 'faq', 'data' => ['items' => [['question' => 'Soru?', 'answer' => '']]]],
            'not a block',
        ], [1]);

        $this->assertSame([], $body);
    }

    public function test_images_inside_the_blog_directory_are_kept_with_normalised_fields(): void
    {
        $body = BlogBody::normalise([
            ['type' => 'image', 'data' => ['path' => ['tmp' => self::IMAGE], 'alt' => 'Masa', 'wide' => '1', 'width' => '1600', 'height' => 'x']],
            ['type' => 'callout', 'data' => ['tone' => 'danger', 'markdown' => 'Dikkat']],
        ], []);

        $this->assertSame(['path' => self::IMAGE, 'alt' => 'Masa', 'caption' => null, 'wide' => true, 'width' => 1600, 'height' => null], $body[0]['data']);
        $this->assertSame('tip', $body[1]['data']['tone']);
        $this->assertSame([self::IMAGE], BlogBody::imagePaths($body));
    }
}
