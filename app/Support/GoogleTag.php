<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Google Ads tag in the <head> of the public site (docs/architecture/tenancy.md § Security headers).
 *
 * Opt-in per page: only the marketing pages, /register and /email/verify
 * render <x-google-tag /> (never QR menus, /account, the panels, invitations
 * or password reset, whose URLs carry secrets), in production only.
 * Rendering marks the request so SecurityHeaders allows Google's origins and
 * the hash of the inline snippet for that response only. Consent Mode starts
 * "denied"; a stored acceptance (resources/js/lib/consent.js) grants it.
 */
final class GoogleTag
{
    public const string ID = 'AW-18396163067';

    /** The inline snippet; SecurityHeaders allows exactly this text by its hash. */
    public const string SNIPPET = "window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}"
        ."gtag('consent','default',{ad_storage:'denied',ad_user_data:'denied',ad_personalization:'denied',analytics_storage:'denied'});"
        ."try{var c=JSON.parse(localStorage.getItem('menitra.consent'));if(c&&c.choice==='granted'&&Date.now()-c.at<31536e6)gtag('consent','update',{ad_storage:'granted',ad_user_data:'granted',ad_personalization:'granted'});}catch(e){}"
        ."gtag('js',new Date());gtag('config','".self::ID."');";

    /** CSP sources the tag needs, added only to responses that render it. */
    public const array CSP = [
        'script-src' => ['https://www.googletagmanager.com', 'https://www.googleadservices.com', 'https://googleads.g.doubleclick.net', 'https://www.google.com'],
        'img-src' => ['https://www.googletagmanager.com', 'https://www.googleadservices.com', 'https://googleads.g.doubleclick.net', 'https://www.google.com', 'https://www.google.com.tr', 'https://ad.doubleclick.net'],
        'connect-src' => ['https://www.googletagmanager.com', 'https://www.googleadservices.com', 'https://googleads.g.doubleclick.net', 'https://www.google.com', 'https://www.google.com.tr', 'https://pagead2.googlesyndication.com', 'https://ad.doubleclick.net'],
        'frame-src' => ['https://www.googletagmanager.com', 'https://td.doubleclick.net', 'https://bid.g.doubleclick.net'],
    ];

    private const string RENDERED_ATTRIBUTE = 'google_tag.rendered';

    public static function snippetHash(): string
    {
        return "'sha256-".base64_encode(hash('sha256', self::SNIPPET, true))."'";
    }

    public function markRendered(Request $request): void
    {
        $request->attributes->set(self::RENDERED_ATTRIBUTE, true);
    }

    public function rendered(Request $request): bool
    {
        return $request->attributes->get(self::RENDERED_ATTRIBUTE) === true;
    }
}
