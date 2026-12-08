<?php

use App\Http\Controllers\Marketing\BlogController;
use App\Http\Controllers\Marketing\BlogCtaRedirectController;
use App\Http\Controllers\Marketing\ContactController;
use App\Http\Controllers\Marketing\HomeController;
use App\Http\Controllers\Marketing\PricingController;
use App\Http\Controllers\Marketing\ProductsController;
use App\Http\Controllers\Marketing\SetupController;
use App\Http\Controllers\Marketing\SitemapController;
use App\Http\Controllers\Marketing\StandsController;
use App\Http\Controllers\Marketing\ThemeShowcaseController;
use App\Http\Middleware\PreventSharedCaching;
use App\Http\Middleware\SetMarketingLocale;
use App\Support\MarketingUrl;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Central (SaaS marketing) routes
|--------------------------------------------------------------------------
|
| Registered for the central domain only. Tenant subdomains have no route
| here, so e.g. {slug}.menitra.com/ returns 404 until public menus exist.
|
| One route group per platform locale: the default locale (tr) at /, the
| others under /{locale} (e.g. /en). Names: marketing.{locale}.{page}.
| Page names are locale-independent; page paths are localised below
| (e.g. products: /urunler ↔ /en/products), so MarketingUrl and the
| hreflang alternates work unchanged. The former features page
| (/ozellikler ↔ /en/features) redirects permanently to products.
|
*/

$marketingPaths = [
    'products' => ['tr' => 'urunler', 'en' => 'products'],
    'features' => ['tr' => 'ozellikler', 'en' => 'features'], // former page, 301 → products
    'pricing' => ['tr' => 'fiyatlar', 'en' => 'pricing'],
    'stands' => ['tr' => 'qr-stand', 'en' => 'qr-stands'],
    'setup' => ['tr' => 'kurulum', 'en' => 'setup'],
    'contact' => ['tr' => 'iletisim', 'en' => 'contact'],
    'themes' => ['tr' => 'temalar', 'en' => 'themes'],
    'privacy' => ['tr' => 'gizlilik', 'en' => 'privacy'],
    'terms' => ['tr' => 'kullanim-kosullari', 'en' => 'terms'],
    'blog' => ['tr' => 'blog', 'en' => 'blog'],
    'blog_category' => ['tr' => 'kategori', 'en' => 'category'],
];

Route::domain(config('tenancy.central_domain'))->group(function () use ($marketingPaths): void {
    Route::get('sitemap.xml', SitemapController::class)->name('sitemap');

    // Blog (docs/architecture/blog.md): CTA click counter → redirect to the
    // stored target, and the signed draft preview linked from /admin.
    Route::get('blog/go/{cta}', BlogCtaRedirectController::class)
        ->middleware('throttle:blog-cta')
        ->where('cta', '[0-9A-Za-z]{26}')
        ->name('blog.cta');
    Route::get('blog/preview/{post}/{locale}', [BlogController::class, 'preview'])
        ->middleware('signed')
        ->where(['post' => '[0-9A-Za-z]{26}', 'locale' => '[a-z]{2}'])
        ->name('blog.preview');

    foreach (config('locales.interface') as $locale) {
        Route::prefix(MarketingUrl::prefix($locale))
            ->middleware([SetMarketingLocale::class.':'.$locale, PreventSharedCaching::class])
            ->name("marketing.{$locale}.")
            ->group(function () use ($locale, $marketingPaths): void {
                Route::get('/', HomeController::class)->name('home');
                Route::get($marketingPaths['products'][$locale] ?? 'products', ProductsController::class)->name('products');
                Route::permanentRedirect(
                    $marketingPaths['features'][$locale] ?? 'features',
                    '/'.ltrim(MarketingUrl::prefix($locale).'/'.($marketingPaths['products'][$locale] ?? 'products'), '/'),
                );
                Route::get($marketingPaths['pricing'][$locale] ?? 'pricing', PricingController::class)->name('pricing');
                Route::get($marketingPaths['stands'][$locale] ?? 'qr-stands', StandsController::class)->name('stands');
                Route::get($marketingPaths['setup'][$locale] ?? 'setup', SetupController::class)->name('setup');
                Route::get($marketingPaths['themes'][$locale] ?? 'themes', ThemeShowcaseController::class)->name('themes');
                Route::get($marketingPaths['contact'][$locale] ?? 'contact', [ContactController::class, 'show'])->name('contact');
                Route::post($marketingPaths['contact'][$locale] ?? 'contact', [ContactController::class, 'store'])
                    ->middleware('throttle:contact')
                    ->name('contact.store');
                // Blog: list, category lists, posts (one slug per language version).
                $blog = $marketingPaths['blog'][$locale] ?? 'blog';
                Route::get($blog, [BlogController::class, 'index'])->name('blog');
                Route::get($blog.'/'.($marketingPaths['blog_category'][$locale] ?? 'category').'/{slug}', [BlogController::class, 'category'])
                    ->where('slug', '[a-z0-9-]+')
                    ->name('blog.category');
                Route::get($blog.'/{slug}', [BlogController::class, 'show'])
                    ->where('slug', '[a-z0-9-]+')
                    ->name('blog.post');
                // Legal drafts (lang/{locale}/legal.php; legal review pending).
                Route::view($marketingPaths['privacy'][$locale] ?? 'privacy', 'marketing.legal', ['document' => 'privacy'])->name('privacy');
                Route::view($marketingPaths['terms'][$locale] ?? 'terms', 'marketing.legal', ['document' => 'terms'])->name('terms');
            });
    }
});

require __DIR__.'/auth.php';
