@extends('layouts.public')

{{--
    Marketing pages. Sections: title, description, page (marketing route page
    name for canonical/hreflang, e.g. "home"), content.
--}}

@push('meta')
    @php
        $page = trim($__env->yieldContent('page', 'home'));
        // Blog posts, categories and paginated lists pass $seo (App\Support\PageSeo); fixed pages derive it from their name.
        $seo ??= null;
        $canonical = $seo?->canonical ?? \App\Support\MarketingUrl::to($page);
        $alternates = $seo ? $seo->alternates : \App\Support\MarketingUrl::alternates($page);
        $xDefault = $seo ? $seo->xDefault() : \App\Support\MarketingUrl::to($page, config('locales.default'));
    @endphp
    <meta name="description" content="@yield('description')">
    @if ($seo?->noindex)
        <meta name="robots" content="noindex, follow">
    @endif
    <link rel="canonical" href="{{ $canonical }}">
    @foreach ($alternates as $locale => $url)
        <link rel="alternate" hreflang="{{ $locale }}" href="{{ $url }}">
    @endforeach
    @if ($xDefault && $alternates !== [])
        <link rel="alternate" hreflang="x-default" href="{{ $xDefault }}">
    @endif
    @if ($seo?->prev)
        <link rel="prev" href="{{ $seo->prev }}">
    @endif
    @if ($seo?->next)
        <link rel="next" href="{{ $seo->next }}">
    @endif
    <meta property="og:type" content="{{ $seo?->ogType ?? 'website' }}">
    <meta property="og:site_name" content="{{ __('auth.brand') }}">
    <meta property="og:title" content="@yield('title')">
    <meta property="og:description" content="@yield('description')">
    <meta property="og:url" content="{{ $canonical }}">
    <meta property="og:locale" content="{{ app()->getLocale() === 'tr' ? 'tr_TR' : 'en_US' }}">
    @if ($seo?->image)
        <meta property="og:image" content="{{ $seo->image }}">
        <meta name="twitter:card" content="summary_large_image">
    @endif
    @if ($seo?->publishedTime)
        <meta property="article:published_time" content="{{ $seo->publishedTime }}">
    @endif
    @if ($seo?->modifiedTime)
        <meta property="article:modified_time" content="{{ $seo->modifiedTime }}">
    @endif
    @if ($seo?->section)
        <meta property="article:section" content="{{ $seo->section }}">
    @endif
    @foreach ($seo?->jsonLd ?? [] as $object)
        <script type="application/ld+json">{!! $seo->jsonLdScript($object) !!}</script>
    @endforeach
@endpush

@section('document_title')@yield('title')@endsection

@section('tracking')
    <x-google-tag />
@endsection

@section('body')
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 focus:rounded-input focus:bg-white focus:px-4 focus:py-3 focus:font-semibold focus:shadow-card">{{ __('marketing.skip_to_content') }}</a>

    <x-marketing.nav :page="trim($__env->yieldContent('page', 'home'))" :alternates="isset($seo) ? $seo->alternates : null" />

    <main id="main">
        @yield('content')
    </main>

    <x-marketing.footer :page="trim($__env->yieldContent('page', 'home'))" :alternates="isset($seo) ? $seo->alternates : null" />
@endsection
