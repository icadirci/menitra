@extends('layouts.marketing')

{{--
    Blog post. Layout by width:
      xl  [toc + left CTA] [article 720] [right CTA, sticky]
      lg  [article] [right CTA, sticky]; toc collapses above the text
      <lg single column; side CTAs move below the text, the mobile bar
          (right or end CTA) slides in after a quarter of the article
    Data: BlogController::article() — $rendered (RenderedPost), $seo (PageSeo).
--}}

@php
    $locale = app()->getLocale();
    $left = $rendered->slot('left');
    $right = $rendered->slot('right');
    $end = $rendered->slot('end');
    $bar = $rendered->slot('mobile_bar');
    $hasLeft = $rendered->toc !== [] || $left !== null;
    $hasRight = $right !== null;
    $grid = match (true) {
        $hasLeft && $hasRight => 'lg:grid-cols-[minmax(0,1fr)_280px] xl:grid-cols-[220px_minmax(0,720px)_300px]',
        $hasLeft => 'xl:grid-cols-[220px_minmax(0,720px)]',
        $hasRight => 'lg:grid-cols-[minmax(0,1fr)_280px] xl:grid-cols-[minmax(0,720px)_300px]',
        default => '',
    };
@endphp

@section('title', $translation->meta_title ?? $translation->title)
@section('description', $translation->meta_description ?? $translation->excerpt ?? __('blog.meta_description'))
@section('page', 'blog')

@section('content')
    <div x-data="blogArticle({ storageKey: @js('blog-bar-'.$post->public_id) })">
        {{-- Reading progress. --}}
        <div class="pointer-events-none fixed inset-x-0 top-0 z-50 h-[3px]" aria-hidden="true">
            <div class="h-full origin-left bg-saffron-500" style="transform: scaleX(0)" x-bind:style="`transform: scaleX(${progress})`"></div>
        </div>

        @if ($preview)
            <div class="border-b border-saffron-500/40 bg-saffron-100 px-5 py-3 text-center text-sm font-semibold text-[#6B4510]" role="status">
                {{ __('blog.preview.notice') }}
                @if (! $post->isLive())
                    · {{ $post->isScheduled() ? __('blog.preview.scheduled', ['date' => $post->published_at->locale($locale)->translatedFormat('j F Y H:i')]) : __('blog.preview.draft') }}
                @endif
            </div>
        @endif

        <header class="px-5 pt-[clamp(40px,6vw,80px)] sm:px-6">
            <div class="mx-auto flex max-w-[840px] flex-col items-center gap-5 text-center">
                <nav aria-label="{{ __('blog.breadcrumb.label') }}" class="text-sm text-muted">
                    <ol class="flex flex-wrap items-center justify-center gap-1.5">
                        <li><a href="{{ \App\Support\BlogUrl::index() }}" class="font-semibold text-forest-700 no-underline hover:underline">{{ __('blog.title') }}</a></li>
                        @if ($category && $categoryName)
                            <li aria-hidden="true">/</li>
                            <li><a href="{{ \App\Support\BlogUrl::category($category, $locale) }}" class="font-semibold text-forest-700 no-underline hover:underline">{{ $categoryName }}</a></li>
                        @endif
                    </ol>
                </nav>

                <h1 class="font-display text-[clamp(34px,5vw,58px)] leading-[1.04] font-bold tracking-[-0.04em] text-balance">{{ $translation->title }}</h1>

                @if ($translation->excerpt)
                    <p class="max-w-[680px] text-[clamp(18px,2vw,21px)] leading-relaxed text-pretty text-[#4C514E]">{{ $translation->excerpt }}</p>
                @endif

                <div class="flex flex-wrap items-center justify-center gap-x-3 gap-y-2 text-[15px] text-muted">
                    <span class="inline-flex items-center gap-2.5">
                        <span aria-hidden="true" class="inline-flex size-9 items-center justify-center rounded-full bg-forest-700 font-display text-sm font-bold text-white">{{ mb_strtoupper(mb_substr($author, 0, 1)) }}</span>
                        <span class="font-semibold text-ink">{{ $author }}</span>
                    </span>
                    @if ($post->published_at)
                        <span aria-hidden="true">·</span>
                        <time datetime="{{ $post->published_at->toAtomString() }}">{{ $post->published_at->locale($locale)->translatedFormat('j F Y') }}</time>
                    @endif
                    <span aria-hidden="true">·</span>
                    <span class="inline-flex items-center gap-1.5"><x-ui.icon name="clock" :size="16" />{{ trans_choice('blog.reading_time', $rendered->readingMinutes, ['count' => $rendered->readingMinutes]) }}</span>
                </div>
            </div>

            @if ($post->coverUrl())
                <div class="mx-auto mt-10 max-w-[1120px]">
                    <div class="relative aspect-[16/9] overflow-hidden rounded-panel bg-forest-100">
                        <img src="{{ $post->coverUrl() }}" alt="{{ $translation->cover_alt ?? '' }}" fetchpriority="high" decoding="async" class="absolute inset-0 size-full object-cover">
                    </div>
                </div>
            @endif
        </header>

        <div class="px-5 py-[clamp(40px,6vw,72px)] sm:px-6">
            <div class="mx-auto grid max-w-[1320px] grid-cols-[minmax(0,720px)] justify-center gap-10 xl:gap-14 {{ $grid }}">
                @if ($hasLeft)
                    <aside class="hidden xl:block" aria-label="{{ __('blog.toc') }}">
                        <div class="sticky top-28 flex max-h-[calc(100vh-8rem)] flex-col gap-8 overflow-y-auto pb-4 [scrollbar-width:thin]">
                            @if ($rendered->toc !== [])
                                @include('marketing.blog.partials.toc', ['toc' => $rendered->toc])
                            @endif
                            @if ($left)
                                <x-blog.cta :cta="$left" narrow />
                            @endif
                        </div>
                    </aside>
                @endif

                <article x-ref="article" class="min-w-0">
                    @if ($rendered->toc !== [])
                        <details class="group mb-10 rounded-card border border-line bg-white xl:hidden">
                            <summary class="flex min-h-14 cursor-pointer list-none items-center justify-between px-5 font-semibold [&::-webkit-details-marker]:hidden">
                                {{ __('blog.toc') }}
                                <x-ui.icon name="chevron" :size="18" class="transition-transform group-open:rotate-180 motion-reduce:transition-none" />
                            </summary>
                            <div class="px-5 pb-5">
                                @include('marketing.blog.partials.toc', ['toc' => $rendered->toc, 'compact' => true])
                            </div>
                        </details>
                    @endif

                    @include('marketing.blog.partials.blocks', ['blocks' => $rendered->blocks])

                    {{-- Side CTAs have no rail on smaller screens: they follow the text. --}}
                    @if ($left)
                        <x-blog.cta :cta="$left" class="mt-12 xl:hidden" />
                    @endif
                    @if ($right && ! $bar)
                        <x-blog.cta :cta="$right" class="mt-12 lg:hidden" />
                    @endif

                    <div x-ref="end">
                        @if ($end)
                            <x-blog.cta :cta="$end" class="mt-14" />
                        @endif
                    </div>

                    @if ($shareUrl)
                        @include('marketing.blog.partials.share', ['url' => $shareUrl, 'title' => $translation->title])
                    @endif
                </article>

                @if ($hasRight)
                    <aside class="hidden lg:block" aria-label="{{ $right->heading }}">
                        <div class="sticky top-28 flex flex-col gap-6">
                            <x-blog.cta :cta="$right" narrow />
                        </div>
                    </aside>
                @endif
            </div>
        </div>

        @if ($related->isNotEmpty())
            <section class="border-t border-line bg-white px-5 py-[clamp(56px,7vw,96px)] sm:px-6" aria-labelledby="related-heading">
                <div class="mx-auto max-w-[1200px]">
                    <div class="mb-8 flex items-end justify-between gap-6">
                        <h2 id="related-heading" class="font-display text-[clamp(26px,3vw,36px)] font-bold tracking-[-0.03em]">{{ __('blog.related') }}</h2>
                        <a href="{{ \App\Support\BlogUrl::index() }}" class="hidden items-center gap-1.5 font-semibold text-forest-700 no-underline hover:underline sm:inline-flex">
                            {{ __('blog.all_posts') }} <x-ui.icon name="arrow-right" :size="18" />
                        </a>
                    </div>
                    <div class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($related as $item)
                            <x-blog.post-card :post="$item" heading-level="h3" class="bg-paper" />
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        @if ($bar)
            {{-- Mobile CTA bar: appears after a quarter of the article, hides near the end CTA, dismissible for the session. --}}
            <div
                class="fixed inset-x-0 bottom-0 z-40 px-3 pb-[max(12px,env(safe-area-inset-bottom))] lg:hidden"
                x-show="showBar"
                x-cloak
                x-transition:enter="transition duration-300 ease-out motion-reduce:transition-none"
                x-transition:enter-start="translate-y-full opacity-0"
                x-transition:leave="transition duration-200 ease-in motion-reduce:transition-none"
                x-transition:leave-end="translate-y-full opacity-0"
            >
                <div class="mx-auto flex max-w-[560px] items-center gap-3 rounded-card bg-ink/95 p-2.5 pl-4 text-paper shadow-card backdrop-blur" data-cta-placement="mobile_bar">
                    <p class="line-clamp-2 min-w-0 flex-1 text-sm leading-snug font-semibold">{{ $bar->heading }}</p>
                    <a href="{{ $bar->href }}" rel="nofollow{{ $bar->external ? ' noopener noreferrer' : '' }}" @if ($bar->external) target="_blank" @endif class="inline-flex min-h-11 shrink-0 items-center rounded-button bg-saffron-500 px-4 text-sm font-semibold text-ink no-underline">{{ $bar->buttonLabel }}</a>
                    <button type="button" x-on:click="dismissBar()" class="inline-flex size-10 shrink-0 cursor-pointer items-center justify-center rounded-input text-[#A9AEAA] hover:text-paper">
                        <span class="sr-only">{{ __('blog.close_bar') }}</span>
                        <x-ui.icon name="close" :size="18" />
                    </button>
                </div>
            </div>
        @endif
    </div>
@endsection
