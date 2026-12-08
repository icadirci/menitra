@props(['page' => 'home', 'alternates' => null])

{{--
    $contact (ContactDetails, /admin site settings) and $restaurantApp
    (RestaurantAppOffer or null) come from the view composer in AppServiceProvider.
--}}

@php
    use App\Support\MarketingUrl;

    $columns = [
        __('marketing.footer.products') => [
            ['label' => __('marketing.footer.qr'), 'href' => MarketingUrl::to('products', fragment: 'qr')],
            ['label' => __('marketing.footer.till'), 'href' => MarketingUrl::to('products', fragment: 'kasa')],
            ['label' => __('marketing.footer.waiter'), 'href' => MarketingUrl::to('products', fragment: 'garson')],
            ['label' => __('marketing.footer.kitchen'), 'href' => MarketingUrl::to('products', fragment: 'mutfak')],
            ['label' => __('marketing.footer.panel'), 'href' => MarketingUrl::to('products', fragment: 'panel')],
            ['label' => __('marketing.footer.themes'), 'href' => MarketingUrl::to('themes')],
            ['label' => __('shop.marketing.nav'), 'href' => MarketingUrl::to('stands')],
        ],
        __('marketing.footer.menitra') => [
            ['label' => __('marketing.nav.pricing'), 'href' => MarketingUrl::to('pricing')],
            ['label' => __('marketing.footer.how'), 'href' => MarketingUrl::to('home', fragment: 'senkron')],
            ['label' => __('blog.nav'), 'href' => MarketingUrl::to('blog')],
            ['label' => __('marketing.footer.demo'), 'href' => MarketingUrl::to('contact').'?subject=demo'],
            ['label' => __('marketing.footer.contact'), 'href' => MarketingUrl::to('contact')],
        ],
        __('marketing.footer.support') => [
            ['label' => __('marketing.footer.help'), 'href' => MarketingUrl::to('home', fragment: 'faq')],
            ['label' => __('marketing.nav.setup'), 'href' => MarketingUrl::to('setup')],
            ['label' => __('marketing.footer.hardware'), 'href' => MarketingUrl::to('setup', fragment: 'uyumluluk')],
            ['label' => __('marketing.footer.register'), 'href' => route('register')],
            ['label' => __('marketing.footer.login'), 'href' => route('login')],
            ['label' => __('marketing.footer.reset'), 'href' => route('password.request')],
        ],
    ];
@endphp

<footer class="bg-ink text-[#C9CDC8]">
    <div class="mx-auto flex max-w-[1200px] flex-col gap-12 px-5 pt-16 pb-8 sm:px-6">
        <div class="flex flex-wrap gap-x-10 gap-y-12">
            <div class="flex max-w-[360px] flex-[1_1_300px] flex-col gap-[18px]">
                <a href="{{ MarketingUrl::to('home') }}" class="self-start text-paper no-underline" aria-label="{{ __('auth.home_link') }}">
                    <x-ui.logo :size="34" />
                </a>
                <p class="text-[15px] text-[#9AA09C]">{{ __('marketing.footer.tagline') }}</p>

                @if ($restaurantApp)
                    <ul class="flex flex-wrap gap-2" aria-label="{{ __('marketing.footer.apps_label') }}">
                        @foreach (__('marketing.products.downloads.apps') as $app)
                            <li>
                                <a href="{{ MarketingUrl::to('products', fragment: 'indir') }}" class="inline-flex h-12 flex-col justify-center rounded-input border border-[#343A37] px-3.5 leading-tight text-paper no-underline hover:border-saffron-500">
                                    <span class="text-[11px] text-[#9AA09C]">{{ $app[0] }}</span>
                                    <span class="text-sm font-bold">
                                        {{ $app[1] }}
                                        @if ($restaurantApp->earlyAccess)
                                            <span class="font-medium text-saffron-500">· {{ __('marketing.early_access') }}</span>
                                        @endif
                                    </span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($contact->email || $contact->phone)
                    <ul class="flex flex-col gap-2 text-[15px]">
                        @if ($contact->email)
                            <li class="flex items-center gap-2.5">
                                <x-ui.icon name="mail" :size="18" class="text-[#8E938F]" />
                                <a href="mailto:{{ $contact->email }}" class="break-all text-paper no-underline hover:text-saffron-500">{{ $contact->email }}</a>
                            </li>
                        @endif
                        @if ($contact->phone)
                            <li class="flex items-center gap-2.5">
                                <x-ui.icon name="chat" :size="18" class="text-[#8E938F]" />
                                <a href="{{ $contact->telUrl() }}" class="text-paper no-underline hover:text-saffron-500">{{ $contact->phone }}</a>
                                @if ($contact->whatsappUrl())
                                    <a href="{{ $contact->whatsappUrl() }}" class="text-sm text-saffron-500 underline-offset-4 hover:underline" rel="noopener" target="_blank">WhatsApp</a>
                                @endif
                            </li>
                        @endif
                    </ul>
                @endif

                @if ($contact->socials !== [])
                    <ul class="flex flex-wrap gap-2" aria-label="{{ __('marketing.footer.social_label') }}">
                        @foreach ($contact->socials as $social)
                            <li>
                                <a
                                    href="{{ $social['url'] }}"
                                    class="inline-flex size-10 items-center justify-center rounded-input border border-white/10 text-[#E8E9E6] hover:border-saffron-500 hover:text-saffron-500"
                                    rel="noopener me"
                                    target="_blank"
                                    aria-label="{{ __('marketing.footer.social_link', ['network' => $social['network']->label()]) }}"
                                ><x-ui.icon :name="$social['network']->value" :size="18" /></a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            @foreach ($columns as $heading => $links)
                <nav aria-label="{{ $heading }}" class="flex flex-[1_1_160px] flex-col gap-3">
                    <h2 class="mb-1 text-[13px] font-bold tracking-[0.06em] text-paper uppercase">{{ $heading }}</h2>
                    @foreach ($links as $link)
                        <a href="{{ $link['href'] }}" class="text-[15px] text-[#C9CDC8] no-underline hover:text-saffron-500">{{ $link['label'] }}</a>
                    @endforeach
                </nav>
            @endforeach
        </div>

        <div class="flex flex-wrap items-center justify-between gap-4 border-t border-[#2A302D] pt-6 text-sm text-[#8A918D]">
            <span>{{ __('marketing.footer.copyright', ['year' => now()->year]) }}</span>
            <nav class="flex flex-wrap gap-x-5 gap-y-2" aria-label="{{ __('legal.eyebrow') }}">
                <a href="{{ MarketingUrl::to('privacy') }}" class="text-[#8A918D] no-underline hover:text-saffron-500">{{ __('marketing.footer.privacy') }}</a>
                <a href="{{ MarketingUrl::to('terms') }}" class="text-[#8A918D] no-underline hover:text-saffron-500">{{ __('marketing.footer.terms') }}</a>
                {{-- Shown by google-tag.js only while the Ads tag is configured. --}}
                <button type="button" data-consent-open hidden class="cursor-pointer text-[#8A918D] hover:text-saffron-500">{{ __('marketing.consent.settings') }}</button>
            </nav>
            <x-marketing.language-switcher :page="$page" :alternates="$alternates" dark />
        </div>
    </div>
</footer>
