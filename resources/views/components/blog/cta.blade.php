@props(['cta', 'narrow' => false])

{{--
    Blog call to action (App\Services\Blog\BlogCtaView). Four styles, each
    with a narrow variant for the side rails and the mobile flow. Links go
    through the click counter (rel=nofollow); external targets open in a new tab.
--}}

@php
    use App\Enums\BlogCtaStyle;

    $style = $cta->style;
    $linkAttributes = 'rel="nofollow'.($cta->external ? ' noopener noreferrer" target="_blank"' : '"');
    $placement = $cta->placement->value;
@endphp

@switch ($style)
    @case (BlogCtaStyle::Banner)
        <aside {{ $attributes->class([
            'blog-cta relative isolate overflow-hidden rounded-panel bg-forest-700 text-white',
            'p-6' => $narrow,
            'p-7 sm:p-10' => ! $narrow,
        ]) }} data-cta-placement="{{ $placement }}" aria-label="{{ $cta->heading }}">
            {{-- Decorative glow + QR-like dot grid; pure CSS, no image request. --}}
            <span aria-hidden="true" class="pointer-events-none absolute -top-24 -right-20 -z-10 size-72 rounded-full bg-saffron-500/25 blur-3xl"></span>
            <span aria-hidden="true" class="pointer-events-none absolute right-6 bottom-6 -z-10 size-24 bg-[radial-gradient(currentColor_1.5px,transparent_1.6px)] [background-size:10px_10px] text-white/15"></span>

            <div @class(['flex flex-col gap-4', 'sm:flex-row sm:items-end sm:justify-between sm:gap-8' => ! $narrow])>
                <div class="flex flex-col gap-2">
                    @if ($cta->eyebrow)
                        <p class="text-xs font-bold tracking-[0.14em] text-saffron-500 uppercase">{{ $cta->eyebrow }}</p>
                    @endif
                    <p @class(['font-display font-bold tracking-[-0.02em] text-balance', 'text-xl leading-tight' => $narrow, 'text-[clamp(24px,3vw,32px)] leading-[1.1]' => ! $narrow])>{{ $cta->heading }}</p>
                    @if ($cta->body)
                        <p class="max-w-[52ch] text-[15px] leading-relaxed text-white/80">{{ $cta->body }}</p>
                    @endif
                </div>
                <a href="{{ $cta->href }}" {!! $linkAttributes !!} @class([
                    'inline-flex min-h-12 shrink-0 items-center justify-center gap-2 rounded-button bg-saffron-500 px-5 text-[15px] font-semibold text-ink no-underline transition-colors hover:bg-[#D9932C] focus-visible:ring-4 focus-visible:ring-saffron-500/40 focus-visible:outline-none',
                    'w-full' => $narrow,
                ])>
                    {{ $cta->buttonLabel }}
                    <x-ui.icon name="arrow-right" :size="18" />
                </a>
            </div>
        </aside>
        @break

    @case (BlogCtaStyle::Card)
        <aside {{ $attributes->class([
            'blog-cta overflow-hidden rounded-card border border-line bg-white shadow-card',
            'grid sm:grid-cols-[minmax(0,220px)_1fr]' => ! $narrow && $cta->imageUrl,
        ]) }} data-cta-placement="{{ $placement }}" aria-label="{{ $cta->heading }}">
            @if ($cta->imageUrl)
                <img src="{{ $cta->imageUrl }}" alt="" loading="lazy" decoding="async" @class([
                    'w-full bg-paper object-cover',
                    'aspect-[16/9]' => $narrow,
                    'aspect-[16/9] sm:aspect-auto sm:h-full' => ! $narrow,
                ])>
            @endif
            <div @class(['flex flex-col gap-3', 'p-5' => $narrow, 'p-6 sm:p-7' => ! $narrow])>
                @if ($cta->eyebrow)
                    <p class="inline-flex items-center gap-1.5 self-start rounded-label bg-forest-100 px-2 py-1 text-xs font-bold tracking-[0.08em] text-forest-700 uppercase">
                        <x-ui.icon name="sparkle" :size="14" />{{ $cta->eyebrow }}
                    </p>
                @endif
                <p @class(['font-display font-bold tracking-[-0.02em] text-ink text-balance', 'text-lg leading-snug' => $narrow, 'text-2xl leading-tight' => ! $narrow])>{{ $cta->heading }}</p>
                @if ($cta->body)
                    <p class="text-[15px] leading-relaxed text-muted">{{ $cta->body }}</p>
                @endif
                <a href="{{ $cta->href }}" {!! $linkAttributes !!} @class([
                    'mt-1 inline-flex min-h-12 items-center justify-center gap-2 rounded-button bg-forest-700 px-5 text-[15px] font-semibold text-white no-underline shadow-cta transition-colors hover:bg-forest-900 focus-visible:ring-4 focus-visible:ring-forest-700/20 focus-visible:outline-none',
                    'w-full' => $narrow,
                    'self-start' => ! $narrow,
                ])>
                    {{ $cta->buttonLabel }}
                    <x-ui.icon name="arrow-right" :size="18" />
                </a>
            </div>
        </aside>
        @break

    @case (BlogCtaStyle::Inline)
        <aside {{ $attributes->class('blog-cta rounded-r-input border-l-4 border-saffron-500 bg-saffron-100/60 px-5 py-4') }} data-cta-placement="{{ $placement }}" aria-label="{{ $cta->heading }}">
            @if ($cta->eyebrow)
                <p class="mb-1 text-xs font-bold tracking-[0.12em] text-[#8A5A12] uppercase">{{ $cta->eyebrow }}</p>
            @endif
            <p class="font-semibold text-ink">{{ $cta->heading }}</p>
            @if ($cta->body)
                <p class="mt-1 text-[15px] leading-relaxed text-graphite">{{ $cta->body }}</p>
            @endif
            <a href="{{ $cta->href }}" {!! $linkAttributes !!} class="group mt-2 inline-flex min-h-11 items-center gap-1.5 font-semibold text-forest-700 underline-offset-4 hover:underline">
                {{ $cta->buttonLabel }}
                <x-ui.icon name="arrow-right" :size="18" class="transition-transform group-hover:translate-x-0.5" />
            </a>
        </aside>
        @break

    @default
        <aside {{ $attributes->class(['blog-cta flex flex-col items-center gap-3 text-center', 'py-2' => ! $narrow]) }} data-cta-placement="{{ $placement }}" aria-label="{{ $cta->heading }}">
            <p class="text-[15px] font-medium text-muted">{{ $cta->heading }}</p>
            <a href="{{ $cta->href }}" {!! $linkAttributes !!} @class([
                'inline-flex min-h-14 items-center justify-center gap-2.5 rounded-button bg-forest-700 px-7 text-base font-semibold text-white no-underline shadow-cta transition-colors hover:bg-forest-900 focus-visible:ring-4 focus-visible:ring-forest-700/20 focus-visible:outline-none',
                'w-full' => $narrow,
            ])>
                {{ $cta->buttonLabel }}
                <x-ui.icon name="arrow-right" :size="18" />
            </a>
            @if ($cta->body)
                <p class="text-sm text-muted">{{ $cta->body }}</p>
            @endif
        </aside>
@endswitch
