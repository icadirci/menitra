@extends('layouts.marketing')

{{-- Blog list and category lists ($category set). $seo: App\Support\PageSeo. --}}

@php
    $locale = app()->getLocale();
    $categoryText = $category?->translationIn($locale);
    $page = $posts->currentPage();
    $pageSuffix = $page > 1 ? ' · '.__('blog.pagination.page', ['page' => $page]) : '';
    // The first post of the unfiltered first page is shown large.
    $lead = $category === null && $page === 1 ? $posts->first() : null;
    $grid = $lead ? $posts->getCollection()->slice(1)->values() : $posts->getCollection();
@endphp

@section('title', ($categoryText ? ($categoryText->meta_title ?? $categoryText->name.' · '.__('blog.title')) : __('blog.meta_title')).$pageSuffix)
@section('description', $categoryText ? ($categoryText->meta_description ?? $categoryText->description ?? __('blog.meta_description')) : __('blog.meta_description'))
@section('page', 'blog')

@section('content')
    <section class="px-5 pt-[clamp(48px,7vw,96px)] pb-10 sm:px-6">
        <div class="mx-auto flex max-w-[1200px] flex-col gap-6">
            @if ($categoryText)
                <nav aria-label="{{ __('blog.breadcrumb.label') }}" class="text-sm text-muted">
                    <a href="{{ \App\Support\BlogUrl::index() }}" class="font-semibold text-forest-700 no-underline hover:underline">{{ __('blog.title') }}</a>
                    <span aria-hidden="true" class="mx-1.5">/</span>
                    <span aria-current="page">{{ $categoryText->name }}</span>
                </nav>
            @else
                <p class="text-sm font-bold tracking-[0.14em] text-forest-700 uppercase">{{ __('blog.eyebrow') }}</p>
            @endif

            <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between lg:gap-12">
                <h1 class="max-w-[760px] font-display text-[clamp(38px,5.4vw,64px)] leading-[1.02] font-bold tracking-[-0.045em] text-balance">
                    {{ $categoryText?->name ?? __('blog.heading') }}
                </h1>
                <p class="max-w-[440px] text-lg text-pretty text-[#4C514E]">{{ $categoryText?->description ?? __('blog.lead') }}</p>
            </div>

            @if ($categories->isNotEmpty())
                {{-- Category filter: plain links, horizontally scrollable on phones. --}}
                <nav aria-label="{{ __('blog.categories') }}" class="-mx-5 overflow-x-auto px-5 [scrollbar-width:none] sm:mx-0 sm:px-0">
                    <ul class="flex w-max gap-2 pt-2">
                        <li>
                            <a href="{{ \App\Support\BlogUrl::index() }}" @if (! $category) aria-current="page" @endif @class([
                                'inline-flex min-h-11 items-center rounded-full border px-4 text-[15px] font-semibold whitespace-nowrap no-underline transition-colors',
                                'border-forest-700 bg-forest-700 text-white' => ! $category,
                                'border-line-strong bg-white text-ink hover:border-ink/40' => (bool) $category,
                            ])>{{ __('blog.all') }}</a>
                        </li>
                        @foreach ($categories as $item)
                            @php($current = $category?->is($item))
                            <li>
                                <a href="{{ \App\Support\BlogUrl::category($item, $locale) }}" @if ($current) aria-current="page" @endif @class([
                                    'inline-flex min-h-11 items-center rounded-full border px-4 text-[15px] font-semibold whitespace-nowrap no-underline transition-colors',
                                    'border-forest-700 bg-forest-700 text-white' => $current,
                                    'border-line-strong bg-white text-ink hover:border-ink/40' => ! $current,
                                ])>{{ $item->translationIn($locale)?->name }}</a>
                            </li>
                        @endforeach
                    </ul>
                </nav>
            @endif
        </div>
    </section>

    <section class="px-5 pb-[clamp(64px,8vw,112px)] sm:px-6">
        <div class="mx-auto max-w-[1200px]">
            @if ($posts->isEmpty())
                <div class="flex flex-col items-center gap-4 rounded-panel border border-dashed border-line-strong bg-white/60 px-6 py-20 text-center">
                    <x-ui.icon name="edit" :size="28" class="text-forest-700" />
                    <p class="font-display text-2xl font-bold">{{ __('blog.empty.title') }}</p>
                    <p class="max-w-[440px] text-muted">{{ __('blog.empty.lead') }}</p>
                    <x-ui.button :href="\App\Support\MarketingUrl::to('products')" variant="secondary">{{ __('blog.empty.cta') }}</x-ui.button>
                </div>
            @else
                @if ($lead)
                    <x-blog.post-card :post="$lead" featured class="mb-8" />
                @endif

                {{-- A conversion band after the second row when the page goes on, else after the list. --}}
                @foreach ([$grid->take(6), $grid->slice(6)] as $chunk)
                    @if ($chunk->isNotEmpty())
                        <div class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
                            @foreach ($chunk as $post)
                                <x-blog.post-card :post="$post" />
                            @endforeach
                        </div>
                    @endif
                    @if ($loop->first)
                        @include('marketing.blog.partials.trial-band', ['class' => 'my-12'])
                    @endif
                @endforeach

                {{ $posts->onEachSide(1)->links('marketing.blog.partials.pagination') }}
            @endif
        </div>
    </section>
@endsection
