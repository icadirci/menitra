{{--
    Article body: $blocks from BlogRenderer (RenderedPost::$blocks). HTML
    blocks are Markdown rendered with raw HTML stripped; everything else is
    escaped here.
--}}
@foreach ($blocks as $block)
    @switch ($block['type'])
        @case ('html')
            <div class="blog-prose">{{ $block['html'] }}</div>
            @break

        @case ('cta')
            <x-blog.cta :cta="$block['cta']" class="my-10" />
            @break

        @case ('image')
            <figure @class(['my-10', 'lg:-mx-10' => $block['wide']])>
                <img
                    src="{{ $block['url'] }}"
                    alt="{{ $block['alt'] }}"
                    @if ($block['width'] && $block['height']) width="{{ $block['width'] }}" height="{{ $block['height'] }}" @endif
                    loading="lazy"
                    decoding="async"
                    class="h-auto w-full rounded-card bg-forest-100"
                >
                @if ($block['caption'])
                    <figcaption class="mt-3 text-center text-sm text-muted">{{ $block['caption'] }}</figcaption>
                @endif
            </figure>
            @break

        @case ('callout')
            @php
                [$tone, $icon] = match ($block['tone']) {
                    'warning' => ['border-saffron-500/50 bg-saffron-100/70', 'bell'],
                    'info' => ['border-line-strong bg-white', 'bolt'],
                    default => ['border-forest-700/20 bg-forest-100/70', 'sparkle'],
                };
            @endphp
            <aside class="my-8 flex gap-4 rounded-card border p-5 sm:p-6 {{ $tone }}" role="note">
                <span class="mt-0.5 inline-flex size-9 shrink-0 items-center justify-center rounded-full bg-white text-forest-700 shadow-sm">
                    <x-ui.icon :name="$icon" :size="18" />
                </span>
                <div class="min-w-0">
                    @if ($block['title'])
                        <p class="mb-1 font-semibold text-ink">{{ $block['title'] }}</p>
                    @endif
                    <div class="blog-prose blog-prose--compact">{{ $block['html'] }}</div>
                </div>
            </aside>
            @break

        @case ('quote')
            <figure class="my-10 border-l-4 border-forest-700 pl-6">
                <blockquote class="font-display text-[clamp(22px,2.6vw,28px)] leading-snug font-semibold tracking-[-0.015em] text-ink">
                    <p>“{{ $block['text'] }}”</p>
                </blockquote>
                @if ($block['cite'])
                    <figcaption class="mt-3 text-[15px] text-muted">— {{ $block['cite'] }}</figcaption>
                @endif
            </figure>
            @break

        @case ('faq')
            <section class="my-10" aria-label="{{ __('blog.faq') }}">
                <div class="divide-y divide-line overflow-hidden rounded-card border border-line bg-white">
                    @foreach ($block['items'] as $item)
                        <details class="group">
                            <summary class="flex min-h-14 cursor-pointer list-none items-center justify-between gap-4 px-5 py-4 font-semibold text-ink hover:bg-paper/60 sm:px-6 [&::-webkit-details-marker]:hidden">
                                <span>{{ $item['question'] }}</span>
                                <span class="inline-flex size-8 shrink-0 items-center justify-center rounded-full border border-line text-forest-700 transition-transform group-open:rotate-45 motion-reduce:transition-none">
                                    <x-ui.icon name="plus" :size="16" />
                                </span>
                            </summary>
                            <div class="blog-prose blog-prose--compact px-5 pb-5 sm:px-6">{{ $item['html'] }}</div>
                        </details>
                    @endforeach
                </div>
            </section>
            @break
    @endswitch
@endforeach
