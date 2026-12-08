{{-- Table of contents ($toc from BlogRenderer); the active section is marked by blogArticle (Alpine). --}}
<nav aria-label="{{ __('blog.toc') }}">
    @unless ($compact ?? false)
        <p class="mb-3 text-xs font-bold tracking-[0.14em] text-muted uppercase">{{ __('blog.toc') }}</p>
    @endunless
    <ol class="flex flex-col border-l border-line">
        @foreach ($toc as $item)
            <li>
                <a
                    href="#{{ $item['id'] }}"
                    @class([
                        '-ml-px block border-l-2 border-transparent py-1.5 pr-2 text-[14px] leading-snug text-muted no-underline transition-colors hover:text-ink',
                        'pl-4' => $item['level'] === 2,
                        'pl-7' => $item['level'] === 3,
                    ])
                    x-bind:class="{ 'border-forest-700! text-forest-700! font-semibold': active === @js($item['id']) }"
                    x-bind:aria-current="active === @js($item['id']) ? 'location' : null"
                >{{ $item['text'] }}</a>
            </li>
        @endforeach
    </ol>
</nav>
