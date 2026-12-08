<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marketing blog (platform content, not tenant-owned), managed in /admin:
     * categories, reusable calls to action (CTAs) placed in posts, posts with
     * per-locale content blocks and SEO fields, and daily CTA click counters.
     * See docs/architecture/blog.md.
     */
    public function up(): void
    {
        Schema::create('blog_categories', function (Blueprint $table): void {
            $table->id();
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('blog_category_translations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('blog_category_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 10);
            $table->string('slug', 120);
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('meta_title', 120)->nullable();
            $table->string('meta_description', 320)->nullable();
            $table->timestamps();

            $table->unique(['blog_category_id', 'locale']);
            $table->unique(['locale', 'slug']);
        });

        Schema::create('blog_ctas', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('name', 120); // internal, never shown on the site
            $table->string('style', 16);
            $table->string('target', 32);
            $table->string('custom_url', 2048)->nullable();
            $table->string('image_path')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('blog_cta_translations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('blog_cta_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 10);
            $table->string('eyebrow', 80)->nullable();
            $table->string('heading', 160);
            $table->text('body')->nullable();
            $table->string('button_label', 60);
            $table->timestamps();

            $table->unique(['blog_cta_id', 'locale']);
        });

        Schema::create('blog_posts', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('blog_category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 16)->default('draft');
            $table->timestampTz('published_at')->nullable();
            $table->string('author_name', 120)->nullable();
            $table->string('cover_image_path')->nullable();
            $table->boolean('is_featured')->default(false);
            $table->boolean('show_toc')->default(true);
            // CTA slots around the article; inline CTAs live in the body blocks.
            $table->foreignId('left_cta_id')->nullable()->constrained('blog_ctas')->nullOnDelete();
            $table->foreignId('right_cta_id')->nullable()->constrained('blog_ctas')->nullOnDelete();
            $table->foreignId('end_cta_id')->nullable()->constrained('blog_ctas')->nullOnDelete();
            $table->boolean('mobile_bar')->default(true);
            $table->timestamps();

            $table->index(['status', 'published_at']);
        });

        Schema::create('blog_post_translations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('blog_post_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 10);
            $table->string('slug', 160);
            $table->string('title', 200);
            $table->text('excerpt')->nullable();
            // Ordered content blocks (text, CTA, image, callout, quote, FAQ),
            // normalised by BlogBody before every write.
            $table->jsonb('body');
            $table->string('cover_alt', 200)->nullable();
            $table->string('meta_title', 120)->nullable();
            $table->string('meta_description', 320)->nullable();
            $table->string('canonical_url', 2048)->nullable();
            $table->boolean('noindex')->default(false);
            $table->timestamps();

            $table->unique(['blog_post_id', 'locale']);
            $table->unique(['locale', 'slug']);
        });

        Schema::create('blog_cta_clicks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('blog_cta_id')->constrained()->cascadeOnDelete();
            $table->foreignId('blog_post_id')->constrained()->cascadeOnDelete();
            $table->string('placement', 16);
            $table->date('day');
            $table->unsignedInteger('clicks')->default(0);

            $table->unique(['blog_cta_id', 'blog_post_id', 'placement', 'day']);
            $table->index(['blog_post_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blog_cta_clicks');
        Schema::dropIfExists('blog_post_translations');
        Schema::dropIfExists('blog_posts');
        Schema::dropIfExists('blog_cta_translations');
        Schema::dropIfExists('blog_ctas');
        Schema::dropIfExists('blog_category_translations');
        Schema::dropIfExists('blog_categories');
    }
};
