<?php

declare(strict_types=1);

namespace Tests\Feature\Marketing;

use App\Enums\MediaType;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Tenant;
use App\Support\Media\TenantMediaPath;
use App\Tenancy\TenantContext;
use Database\Seeders\ShowcaseImageSeeder;
use Database\Seeders\ShowcaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * ShowcaseImageSeeder: sample photos for the theme showcase menus, stored in
 * each business's own media directory, never replacing an existing image.
 */
class ShowcaseImageSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(TenantMediaPath::DISK);
    }

    public function test_every_listed_image_exists_and_matches_a_showcase_business(): void
    {
        $this->assertEqualsCanonicalizing(array_values((array) config('marketing.showcase')), array_keys(ShowcaseImageSeeder::IMAGES));

        foreach (ShowcaseImageSeeder::IMAGES as $slug => $images) {
            foreach ([...$images['categories'], ...$images['items']] as $file) {
                $this->assertFileExists(ShowcaseImageSeeder::path($slug.'/'.$file));
                $this->assertContains(mime_content_type(ShowcaseImageSeeder::path($slug.'/'.$file)), MediaType::Item->mimeTypes());
            }
        }
    }

    public function test_images_are_attached_by_name_inside_each_tenants_directory(): void
    {
        $this->seed([ShowcaseSeeder::class, ShowcaseImageSeeder::class]);

        $context = app(TenantContext::class);
        $this->assertFalse($context->check());

        foreach (ShowcaseImageSeeder::IMAGES as $slug => $images) {
            $tenant = Tenant::query()->where('slug', $slug)->sole();
            $context->set($tenant);

            // A renamed category or item in ShowcaseSeeder would silently lose its photo.
            $this->assertSame(count($images['categories']), MenuCategory::query()->whereNotNull('image_path')->count(), $slug);
            $this->assertSame(count($images['items']), MenuItem::query()->whereNotNull('image_path')->count(), $slug);

            foreach (MenuCategory::query()->whereNotNull('image_path')->pluck('image_path') as $path) {
                $this->assertTrue(TenantMediaPath::isOwnedBy($tenant, $path, MediaType::Category), $path);
                Storage::disk(TenantMediaPath::DISK)->assertExists($path);
            }

            foreach (MenuItem::query()->whereNotNull('image_path')->pluck('image_path') as $path) {
                $this->assertTrue(TenantMediaPath::isOwnedBy($tenant, $path, MediaType::Item), $path);
                Storage::disk(TenantMediaPath::DISK)->assertExists($path);
            }

            $context->clear();

            $this->get("/m/{$slug}")->assertOk()->assertSee('tenants/'.$tenant->public_id.'/', false);
        }
    }

    public function test_seeding_again_keeps_existing_images(): void
    {
        $this->seed([ShowcaseSeeder::class, ShowcaseImageSeeder::class]);
        $files = Storage::disk(TenantMediaPath::DISK)->allFiles();
        $paths = MenuItem::withoutTenantScope()->orderBy('id')->pluck('image_path')->all();

        $this->seed(ShowcaseImageSeeder::class);

        $this->assertSame($paths, MenuItem::withoutTenantScope()->orderBy('id')->pluck('image_path')->all());
        $this->assertCount(count($files), Storage::disk(TenantMediaPath::DISK)->allFiles());
    }

    public function test_missing_showcase_businesses_are_skipped(): void
    {
        $this->seed(ShowcaseImageSeeder::class);

        $this->assertSame([], Storage::disk(TenantMediaPath::DISK)->allFiles());
        $this->assertFalse(app(TenantContext::class)->check());
    }
}
