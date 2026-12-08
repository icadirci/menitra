{{-- Blog list pagination: plain links (no JS), current page marked with aria-current. --}}
@if ($paginator->hasPages())
    <nav class="mt-14 flex items-center justify-center gap-2" aria-label="{{ __('blog.pagination.label') }}">
        @if ($paginator->onFirstPage())
            <span class="inline-flex size-11 items-center justify-center rounded-input border border-line text-line-strong" aria-hidden="true"><x-ui.icon name="arrow-left" :size="18" /></span>
        @else
            <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="inline-flex size-11 items-center justify-center rounded-input border border-line-strong bg-white text-ink hover:border-ink/40">
                <span class="sr-only">{{ __('blog.pagination.previous') }}</span>
                <x-ui.icon name="arrow-left" :size="18" />
            </a>
        @endif

        <ol class="flex items-center gap-1">
            @foreach ($elements as $element)
                @if (is_string($element))
                    <li class="px-2 text-muted" aria-hidden="true">…</li>
                @else
                    @foreach ($element as $page => $url)
                        <li>
                            @if ($page === $paginator->currentPage())
                                <span aria-current="page" class="inline-flex size-11 items-center justify-center rounded-input bg-forest-700 font-semibold text-white">{{ $page }}</span>
                            @else
                                <a href="{{ $url }}" class="inline-flex size-11 items-center justify-center rounded-input font-semibold text-ink no-underline hover:bg-white">{{ $page }}</a>
                            @endif
                        </li>
                    @endforeach
                @endif
            @endforeach
        </ol>

        @if ($paginator->hasMorePages())
            <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="inline-flex size-11 items-center justify-center rounded-input border border-line-strong bg-white text-ink hover:border-ink/40">
                <span class="sr-only">{{ __('blog.pagination.next') }}</span>
                <x-ui.icon name="arrow-right" :size="18" />
            </a>
        @else
            <span class="inline-flex size-11 items-center justify-center rounded-input border border-line text-line-strong" aria-hidden="true"><x-ui.icon name="arrow-right" :size="18" /></span>
        @endif
    </nav>
@endif
