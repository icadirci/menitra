@props(['post', 'featured' => false, 'headingLevel' => 'h2'])

{{-- Post teaser in lists. $post carries only the page locale's translation (BlogCatalog). --}}

@php
    $locale = app()->getLocale();
    $translation = $post->translationIn($locale);
    $url = \App\Support\BlogUrl::post($post, $locale);
    $category = $post->category?->is_active ? $post->category?->translationIn($locale) : null;
@endphp

@if ($translation && $url)
    <article {{ $attributes->class([
        'group relative flex overflow-hidden rounded-card border border-line bg-white transition-shadow hover:shadow-card focus-within:shadow-card',
        'flex-col lg:grid lg:grid-cols-[minmax(0,7fr)_minmax(0,5fr)]' => $featured,
        'flex-col' => ! $featured,
    ]) }}>
        <div @class(['relative overflow-hidden bg-forest-100', 'aspect-[16/9] lg:aspect-auto lg:min-h-[360px]' => $featured, 'aspect-[16/9]' => ! $featured])>
            @if ($post->coverUrl())
                <img
                    src="{{ $post->coverUrl() }}"
                    alt=""
                    @if ($featured) fetchpriority="high" @else loading="lazy" @endif
                    decoding="async"
                    class="absolute inset-0 size-full object-cover transition-transform duration-500 group-hover:scale-[1.03] motion-reduce:transition-none"
                >
            @else
                {{-- No cover: brand pattern instead of an empty grey box. --}}
                <div aria-hidden="true" class="absolute inset-0 grid place-items-center bg-[radial-gradient(circle_at_30%_20%,var(--color-saffron-100),transparent_55%),linear-gradient(135deg,var(--color-forest-100),var(--color-paper))] text-forest-700/70">
                    <x-ui.logo-mark :size="$featured ? 72 : 48" />
                </div>
            @endif
        </div>

        <div @class(['flex flex-1 flex-col gap-3', 'p-6 sm:p-8 lg:justify-center lg:p-10' => $featured, 'p-6' => ! $featured])>
            <div class="flex flex-wrap items-center gap-2 text-sm text-muted">
                @if ($featured)
                    <span class="rounded-label bg-saffron-500 px-2 py-0.5 text-xs font-bold tracking-[0.08em] text-ink uppercase">{{ __('blog.featured') }}</span>
                @endif
                @if ($category)
                    <span class="font-semibold text-forest-700">{{ $category->name }}</span>
                    <span aria-hidden="true">·</span>
                @endif
                <time datetime="{{ $post->published_at?->toDateString() }}">{{ $post->published_at?->locale($locale)->translatedFormat('j F Y') }}</time>
            </div>

            <{{ $headingLevel }} @class([
                'font-display font-bold tracking-[-0.025em] text-ink text-balance',
                'text-[clamp(26px,3.2vw,38px)] leading-[1.08]' => $featured,
                'text-xl leading-snug' => ! $featured,
            ])>
                {{-- The whole card is clickable through the stretched link; one link per card for screen readers. --}}
                <a href="{{ $url }}" class="text-inherit no-underline after:absolute after:inset-0 after:content-[''] focus-visible:outline-none">{{ $translation->title }}</a>
            </{{ $headingLevel }}>

            @if ($translation->excerpt)
                <p @class(['text-muted', 'text-lg line-clamp-4' => $featured, 'text-[15px] line-clamp-3' => ! $featured])>{{ $translation->excerpt }}</p>
            @endif

            <p class="mt-auto flex items-center gap-1.5 pt-2 text-sm font-semibold text-forest-700">
                <x-ui.icon name="clock" :size="16" />
                {{ trans_choice('blog.reading_time', $minutes = \App\Services\Blog\BlogRenderer::estimateMinutes($translation), ['count' => $minutes]) }}
                <x-ui.icon name="arrow-right" :size="16" class="ml-auto transition-transform group-hover:translate-x-1 motion-reduce:transition-none" />
            </p>
        </div>
    </article>
@endif
