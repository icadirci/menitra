<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\BlogCtaStyle;
use App\Enums\BlogCtaTarget;
use App\Enums\BlogPostStatus;
use App\Filament\Admin\Resources\BlogCategories\Pages\CreateBlogCategory;
use App\Filament\Admin\Resources\BlogCtas\Pages\CreateBlogCta;
use App\Filament\Admin\Resources\BlogPosts\Pages\CreateBlogPost;
use App\Filament\Admin\Resources\BlogPosts\Pages\EditBlogPost;
use App\Models\BlogCategory;
use App\Models\BlogCta;
use App\Models\BlogPost;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * /admin blog resources: any platform role, nobody else; posts are saved
 * through BlogPostService.
 */
class BlogAdminTest extends TestCase
{
    use RefreshDatabase;

    private function asPlatform(?User $user = null): void
    {
        $this->actingAs($user ?? User::factory()->platformStaff()->create());
        Filament::setCurrentPanel('admin');
    }

    public function test_platform_roles_can_open_the_blog_resources(): void
    {
        foreach ([User::factory()->superAdmin()->create(), User::factory()->platformStaff()->create()] as $user) {
            $this->actingAs($user)->get('/admin/blog-posts')->assertOk();
            $this->actingAs($user)->get('/admin/blog-posts/create')->assertOk();
            $this->actingAs($user)->get('/admin/blog-categories')->assertOk();
            $this->actingAs($user)->get('/admin/blog-ctas')->assertOk();
            $this->actingAs($user)->get('/admin/blog-ctas/create')->assertOk();
        }
    }

    public function test_business_users_cannot_reach_the_blog_resources(): void
    {
        $owner = TenantMembership::factory()->for(Tenant::factory())->create()->user;

        $this->actingAs($owner)->get('/admin/blog-posts')->assertForbidden();
        $this->actingAs($owner)->get('/admin/blog-ctas')->assertForbidden();
    }

    public function test_a_post_is_created_with_blocks_slug_and_cta_slots(): void
    {
        $this->asPlatform();
        $cta = BlogCta::factory()->withTranslations()->create();

        Livewire::test(CreateBlogPost::class)
            ->fillForm([
                'status' => BlogPostStatus::Published->value,
                'right_cta_id' => $cta->id,
                'translations' => [
                    'tr' => [
                        'title' => 'Kafeler için QR menü: 7 ipucu',
                        'slug' => '',
                        'excerpt' => 'Kısa özet',
                        'body' => [
                            'a' => ['type' => 'text', 'data' => ['markdown' => '## Giriş']],
                            'b' => ['type' => 'cta', 'data' => ['cta_id' => $cta->id, 'style' => BlogCtaStyle::Inline->value]],
                        ],
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $post = BlogPost::query()->with('translations')->sole();
        $translation = $post->translationIn('tr');

        $this->assertTrue($post->isLive());
        $this->assertSame($cta->id, $post->right_cta_id);
        $this->assertSame('kafeler-icin-qr-menu-7-ipucu', $translation->slug);
        $this->assertEquals([
            ['type' => 'text', 'data' => ['markdown' => '## Giriş']],
            ['type' => 'cta', 'data' => ['cta_id' => $cta->id, 'style' => 'inline']],
        ], $translation->body);
        $this->assertNull($post->translationIn('en'));

        $this->get('/blog/kafeler-icin-qr-menu-7-ipucu')->assertOk()->assertSee('Ücretsiz deneyin');
    }

    public function test_slugs_are_unique_per_language_and_the_default_language_is_required(): void
    {
        $this->asPlatform();
        BlogPost::factory()->withTranslations(['tr' => ['slug' => 'ayni', 'title' => 'İlk']])->create();

        Livewire::test(CreateBlogPost::class)
            ->fillForm(['translations' => ['tr' => [
                'title' => 'İkinci',
                'slug' => 'ayni',
                'body' => ['a' => ['type' => 'text', 'data' => ['markdown' => 'Metin']]],
            ]]])
            ->call('create')
            ->assertHasFormErrors(['translations.tr.slug']);

        Livewire::test(CreateBlogPost::class)
            ->fillForm(['translations' => ['en' => [
                'title' => 'English',
                'body' => ['a' => ['type' => 'text', 'data' => ['markdown' => 'Text']]],
            ]]])
            ->call('create')
            ->assertHasFormErrors(['translations.tr.title']);

        $this->assertSame(1, BlogPost::query()->count());
    }

    public function test_a_post_is_updated_and_an_emptied_language_is_removed(): void
    {
        $this->asPlatform();
        $post = BlogPost::factory()->withTranslations([
            'tr' => ['slug' => 'yazi', 'title' => 'Yazı'],
            'en' => ['slug' => 'post', 'title' => 'Post'],
        ])->create();

        Livewire::test(EditBlogPost::class, ['record' => $post->getRouteKey()])
            ->assertFormSet(['translations.tr.title' => 'Yazı'])
            ->fillForm(['translations' => [
                'tr' => ['title' => 'Yeni başlık', 'slug' => 'yazi', 'body' => ['a' => ['type' => 'text', 'data' => ['markdown' => 'Yeni metin']]]],
                'en' => ['title' => '', 'slug' => '', 'body' => []],
            ]])
            ->call('save')
            ->assertHasNoFormErrors();

        $post->refresh()->load('translations');
        $this->assertSame('Yeni başlık', $post->translationIn('tr')->title);
        $this->assertNull($post->translationIn('en'));
    }

    public function test_ctas_are_created_and_custom_urls_are_validated(): void
    {
        $this->asPlatform();

        Livewire::test(CreateBlogCta::class)
            ->fillForm([
                'name' => 'Kötü bağlantı',
                'style' => BlogCtaStyle::Button->value,
                'target' => BlogCtaTarget::Custom->value,
                'custom_url' => 'javascript:alert(1)',
                'translations' => ['tr' => ['heading' => 'Başlık', 'button_label' => 'Git']],
            ])
            ->call('create')
            ->assertHasFormErrors(['custom_url']);

        Livewire::test(CreateBlogCta::class)
            ->fillForm([
                'name' => 'Kurulum',
                'style' => BlogCtaStyle::Card->value,
                'target' => BlogCtaTarget::Custom->value,
                'custom_url' => '/kurulum',
                'translations' => ['tr' => ['heading' => 'Kuruluma bakın', 'button_label' => 'Sihirbaz']],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('/kurulum', BlogCta::query()->sole()->destination('tr'));
    }

    public function test_category_slugs_come_from_the_name(): void
    {
        $this->asPlatform();

        Livewire::test(CreateBlogCategory::class)
            ->fillForm(['is_active' => true, 'translations' => ['tr' => ['name' => 'İşletme Yönetimi']]])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('isletme-yonetimi', BlogCategory::query()->with('translations')->sole()->translationIn('tr')->slug);
    }
}
