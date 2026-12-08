<?php

declare(strict_types=1);

namespace App\Enums;

use App\Support\MarketingUrl;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a blog CTA leads. Built-in targets are resolved here, in the
 * visitor's locale, so a page or path change never breaks published posts;
 * `custom` uses the CTA's own validated URL.
 */
enum BlogCtaTarget: string implements HasLabel
{
    case Register = 'register';
    case RegisterWithApp = 'register_app';
    case Pricing = 'pricing';
    case ProductsQr = 'products_qr';
    case ProductsApp = 'products_app';
    case Setup = 'setup';
    case Stands = 'stands';
    case Themes = 'themes';
    case Demo = 'demo';
    case Contact = 'contact';
    case Custom = 'custom';

    public function getLabel(): string
    {
        return __("blog.admin.cta_targets.{$this->value}");
    }

    /**
     * URL of a built-in target; null for `custom`.
     */
    public function url(string $locale): ?string
    {
        return match ($this) {
            self::Register => route('register'),
            self::RegisterWithApp => route('register', ['app' => 1]),
            self::Pricing => MarketingUrl::to('pricing', $locale),
            self::ProductsQr => MarketingUrl::to('products', $locale, 'qr'),
            self::ProductsApp => MarketingUrl::to('products', $locale, 'kasa'),
            self::Setup => MarketingUrl::to('setup', $locale),
            self::Stands => MarketingUrl::to('stands', $locale),
            self::Themes => MarketingUrl::to('themes', $locale),
            self::Demo => MarketingUrl::to('contact', $locale).'?subject=demo',
            self::Contact => MarketingUrl::to('contact', $locale),
            self::Custom => null,
        };
    }
}
