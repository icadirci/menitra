{!! '<'.'?xml version="1.0" encoding="UTF-8"?>' !!}
{{-- sitemap.xml: $entries = list<{alternates: array<locale, url>, lastmod: ?string}> (SitemapController). --}}
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">
@foreach ($entries as $entry)
@foreach ($entry['alternates'] as $url)
    <url>
        <loc>{{ $url }}</loc>
@if ($entry['lastmod'])
        <lastmod>{{ $entry['lastmod'] }}</lastmod>
@endif
@foreach ($entry['alternates'] as $locale => $alternate)
        <xhtml:link rel="alternate" hreflang="{{ $locale }}" href="{{ $alternate }}"/>
@endforeach
@if (isset($entry['alternates'][config('locales.default')]))
        <xhtml:link rel="alternate" hreflang="x-default" href="{{ $entry['alternates'][config('locales.default')] }}"/>
@endif
    </url>
@endforeach
@endforeach
</urlset>
