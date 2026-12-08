@props(['page' => 'home', 'alternates' => null])

@php
    use App\Support\MarketingUrl;

    // Links with 'page' are whole pages (marked as current there); the others jump to a section.
    $links = [
        ['label' => __('marketing.nav.qr'), 'href' => MarketingUrl::to('products', fragment: 'qr')],
        ['label' => __('marketing.nav.app'), 'href' => MarketingUrl::to('products', fragment: 'kasa')],
        ['label' => __('marketing.nav.setup'), 'href' => MarketingUrl::to('setup'), 'page' => 'setup'],
        ['label' => __('marketing.nav.pricing'), 'href' => MarketingUrl::to('pricing'), 'page' => 'pricing'],
        ['label' => __('marketing.nav.contact'), 'href' => MarketingUrl::to('contact'), 'page' => 'contact'],
    ];
@endphp

<header
    class="sticky top-0 z-40 border-b border-line bg-paper/95 backdrop-blur supports-[backdrop-filter]:bg-paper/85"
    x-data="{ open: false }"
    x-on:keydown.escape.window="open = false"
>
    <div class="mx-auto flex h-[76px] max-w-[1200px] items-center justify-between gap-4 px-5 sm:px-6">
        <a href="{{ MarketingUrl::to('home') }}" class="text-ink no-underline" aria-label="{{ __('auth.home_link') }}">
            <x-ui.logo />
        </a>

        <nav class="hidden items-center gap-1 min-[1100px]:flex" aria-label="{{ __('marketing.nav.label') }}">
            @foreach ($links as $link)
                <a
                    href="{{ $link['href'] }}"
                    @if (($link['page'] ?? null) === $page) aria-current="page" @endif
                    @class([
                        'inline-flex h-10 items-center rounded-input px-2.5 text-[15px] font-medium whitespace-nowrap no-underline hover:bg-forest-100 hover:text-forest-900',
                        'bg-forest-100 text-forest-700' => ($link['page'] ?? null) === $page,
                        'text-graphite' => ($link['page'] ?? null) !== $page,
                    ])
                >{{ $link['label'] }}</a>
            @endforeach
        </nav>

        <div class="flex shrink-0 items-center gap-2">
            <x-marketing.language-switcher :page="$page" :alternates="$alternates" class="hidden xl:flex" />
            @auth
                <a href="{{ route('account') }}" class="hidden h-11 items-center rounded-input px-4 text-[15px] font-semibold whitespace-nowrap text-ink no-underline hover:bg-white sm:inline-flex">{{ __('marketing.nav.account') }}</a>
            @else
                <a href="{{ route('login') }}" class="hidden h-11 items-center rounded-input px-4 text-[15px] font-semibold whitespace-nowrap text-ink no-underline hover:bg-white sm:inline-flex">{{ __('marketing.nav.login') }}</a>
            @endauth
            <x-ui.button :href="route('register')" size="sm" class="whitespace-nowrap shadow-none">{{ __('marketing.nav.get_started') }}</x-ui.button>
            <button
                type="button"
                class="inline-flex size-11 cursor-pointer items-center justify-center rounded-input border border-[#DAD8CF] bg-white text-ink min-[1100px]:hidden"
                x-on:click="open = ! open"
                x-bind:aria-expanded="open.toString()"
                aria-controls="mobile-nav"
            >
                <span class="sr-only" x-text="open ? @js(__('marketing.nav.close_menu')) : @js(__('marketing.nav.open_menu'))">{{ __('marketing.nav.open_menu') }}</span>
                <x-ui.icon name="menu" x-show="! open" />
                <x-ui.icon name="close" x-show="open" x-cloak />
            </button>
        </div>
    </div>

    <div id="mobile-nav" class="border-t border-line bg-paper min-[1100px]:hidden" x-show="open" x-cloak x-transition.opacity>
        <nav class="mx-auto flex max-w-[1200px] flex-col gap-1 px-5 py-4" aria-label="{{ __('marketing.nav.label') }}">
            @foreach ($links as $link)
                <a
                    href="{{ $link['href'] }}"
                    @if (($link['page'] ?? null) === $page) aria-current="page" @endif
                    @class([
                        'flex min-h-12 items-center rounded-input px-3 text-base font-semibold text-ink no-underline hover:bg-forest-100',
                        'bg-forest-100' => ($link['page'] ?? null) === $page,
                    ])
                    x-on:click="open = false"
                >{{ $link['label'] }}</a>
            @endforeach
            @auth
                <a href="{{ route('account') }}" class="flex min-h-12 items-center rounded-input px-3 text-base font-semibold text-ink no-underline hover:bg-forest-100">{{ __('marketing.nav.account') }}</a>
            @else
                <a href="{{ route('login') }}" class="flex min-h-12 items-center rounded-input px-3 text-base font-semibold text-ink no-underline hover:bg-forest-100">{{ __('marketing.nav.login') }}</a>
            @endauth
            <x-marketing.language-switcher :page="$page" :alternates="$alternates" class="mt-2 px-3" />
        </nav>
    </div>
</header>
