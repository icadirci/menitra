@extends('layouts.marketing')

{{--
    Home page v2 (design: "Menitra Web Sitesi v2 · QR + Restoran" › SiteHome).
    Plans come from /admin (MarketingContent::plans), the restaurant app price
    from RestaurantAppSetting ($restaurantApp, null while hidden). Mock-up
    screens are decorative (aria-hidden) and their sample data lives in lang.
--}}

@php
    use App\Support\MarketingUrl;

    $trialDays = (int) config('subscriptions.trial_days');
    $cheapest = $plans->sortBy(fn ($plan) => $plan->monthly->minor)->first();
    $mock = __('marketing.home.hero.mock');
    $demoUrl = MarketingUrl::to('contact').'?subject=demo';

    // Table tile colours (light UI of the till): background, border, text.
    $tile = [
        'free' => 'border-[1.5px] border-dashed border-[#C9CDC6] bg-white text-[#17704A]',
        'busy' => 'border border-[#C9D6F3] bg-[#EEF2FC] text-[#2A55B0]',
        'kitchen' => 'border border-[#F2CDB8] bg-[#FCEFE7] text-[#A84A1C]',
        'ready' => 'border border-[#B9E2DF] bg-[#E8F6F5] text-[#0B6E6E]',
        'bill' => 'border border-[#D9CBF2] bg-[#F3EEFB] text-[#6B3FB0]',
    ];
    $deskTables = ['free', 'busy', 'kitchen', 'ready', 'free', 'bill', 'busy', 'free', 'busy', 'free', 'kitchen', 'busy', 'bill', 'ready', 'free'];
    // Waiter phone tiles: free, busy, needs attention.
    $phoneTile = [
        'free' => 'border-[1.5px] border-[#E4E6E1] bg-white text-ink',
        'busy' => 'bg-forest-700 text-white',
        'attn' => 'bg-saffron-500 text-ink',
    ];
    $phoneTables = [['1', 'free'], ['2', 'busy'], ['3', 'busy'], ['4', 'attn'], ['6', 'busy'], ['7', 'free'], ['9', 'attn'], ['11', 'busy'], ['13', 'busy']];
    $panelTone = ['price' => 'text-saffron-500', 'sold' => 'text-[#F2A7B3]', 'live' => 'text-[#9FD8B8]'];
@endphp

@section('title', __('marketing.meta.home_title'))
@section('description', __('marketing.meta.home_description'))
@section('page', 'home')

@section('content')
    {{-- Hero --}}
    <section class="px-5 pt-[clamp(48px,6vw,88px)] pb-[clamp(56px,7vw,96px)] sm:px-6">
        <div class="mx-auto flex max-w-[1200px] flex-wrap items-center gap-[clamp(40px,5vw,64px)]">
            <div class="flex min-w-0 flex-[1_1_440px] flex-col gap-[26px]">
                <span class="animated fadeInUp inline-flex items-center gap-2 self-start rounded-full border border-line bg-white py-1.5 pr-3.5 pl-1.5 text-sm font-semibold text-[#3A403D]">
                    <span class="rounded-full bg-saffron-500 px-2.5 py-[3px] text-xs font-extrabold text-ink">{{ $restaurantApp?->earlyAccess ? __('marketing.early_access') : __('marketing.home.hero.badge_new') }}</span>
                    {{ __('marketing.home.hero.badge') }}
                </span>
                <h1 class="animated fadeInUp [animation-delay:80ms] font-display text-[clamp(44px,5.6vw,76px)] leading-[0.98] font-bold tracking-[-0.045em] text-balance">{{ __('marketing.home.hero.title') }}</h1>
                <p class="animated fadeInUp [animation-delay:160ms] max-w-[520px] text-[clamp(17px,1.4vw,19px)] text-pretty text-[#4C514E]">{{ __('marketing.home.hero.lead') }}</p>
                <div class="animated fadeInUp [animation-delay:240ms] flex flex-wrap gap-3">
                    <x-ui.button :href="route('register')" size="lg">
                        {{ __('marketing.home.hero.cta_primary', ['days' => $trialDays]) }}
                        <x-ui.icon name="arrow-right" :size="18" :stroke="2.2" />
                    </x-ui.button>
                    <x-ui.button :href="$demoUrl" variant="secondary" size="lg">{{ __('marketing.home.hero.cta_secondary') }}</x-ui.button>
                </div>
                @if ($cheapest)
                    <a href="{{ MarketingUrl::to('pricing') }}" class="animated fadeInUp [animation-delay:300ms] inline-flex items-center gap-2 self-start rounded-button bg-forest-100 px-4 py-3 text-[15px] text-forest-700 no-underline hover:text-forest-900">
                        <span><strong>{{ __('marketing.home.hero.qr_only') }}</strong> {{ __('marketing.home.hero.qr_only_price', ['price' => $cheapest->monthly->format(omitZeroFraction: true)]) }}</span>
                        <x-ui.icon name="chevron" :size="16" :stroke="2.2" class="-rotate-90" />
                    </a>
                @endif
                <ul class="animated fadeInUp [animation-delay:340ms] flex flex-wrap gap-x-[22px] gap-y-2 text-sm text-[#4C514E]">
                    @foreach (__('marketing.home.hero.trust') as $point)
                        <li class="inline-flex items-center gap-[7px]">
                            <x-ui.icon name="check" :size="16" :stroke="2.6" class="text-forest-700" />
                            {{ $point }}
                        </li>
                    @endforeach
                </ul>
            </div>

            {{-- Composition: till window, QR menu phone, waiter phone, sync toasts --}}
            <div class="animated fadeIn [animation-delay:200ms] min-w-0 flex-[1_1_560px]">
                <div class="relative mx-auto h-[540px] w-[600px] max-w-full max-sm:h-[340px] max-sm:origin-top-left max-sm:scale-[0.62]" role="img" aria-label="{{ __('marketing.home.hero.visual_label') }}">
                    <div class="absolute top-0 right-0 w-[520px] max-w-full overflow-hidden rounded-2xl border border-line bg-white shadow-[0_30px_60px_-30px_rgb(21_25_26/0.35)]" aria-hidden="true">
                        <div class="flex h-[34px] items-center gap-[7px] bg-ink px-3 text-[11.5px] text-[#C9CDC8]">
                            <x-ui.logo-mark :size="16" />{{ $mock['window'] }}
                        </div>
                        <div class="flex h-[300px]">
                            <div class="flex w-[52px] flex-col items-center gap-2.5 border-r border-[#E4E6E1] bg-[#F3F4F1] pt-3">
                                @foreach (range(0, 4) as $i)
                                    <span @class(['size-7 rounded-[9px]', 'bg-forest-700' => $i === 0, 'bg-[#E4E6E1]' => $i > 0])></span>
                                @endforeach
                            </div>
                            <div class="flex flex-1 flex-col gap-2.5 bg-[#F3F4F1] px-3.5 py-3">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="flex gap-1">
                                        @foreach ($mock['areas'] as $area)
                                            <span @class(['rounded-lg px-2.5 py-1 text-[11px] font-bold', 'bg-ink text-white' => $loop->first, 'border border-[#E4E6E1] bg-white text-[#4F5652]' => ! $loop->first])>{{ $area }}</span>
                                        @endforeach
                                    </span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-[#E3F3EA] px-2 py-1 text-[11px] font-bold whitespace-nowrap text-[#17704A]"><span class="size-1.5 rounded-full bg-[#17704A]"></span>{{ $mock['synced'] }}</span>
                                </div>
                                <div class="grid flex-1 grid-cols-5 gap-2">
                                    @foreach ($deskTables as $state)
                                        <span class="flex min-h-[52px] flex-col items-center justify-center rounded-[10px] {{ $tile[$state] }}">
                                            <strong class="font-display text-[15px]">{{ $loop->iteration }}</strong>
                                            <span class="text-[10px] font-bold">{{ $mock['status'][$state] }}</span>
                                        </span>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="absolute bottom-0 left-0 h-[400px] w-[200px] rounded-[34px] bg-ink p-2 shadow-[0_30px_50px_-24px_rgb(21_25_26/0.5)]" aria-hidden="true">
                        <div class="flex size-full flex-col overflow-hidden rounded-[27px] bg-[#F7F3EA]">
                            <div class="flex h-24 flex-col justify-end bg-[#183A4A] px-3.5 pb-2.5 text-[#F7F3EA]">
                                <span class="font-display text-xl font-bold tracking-[-0.03em]">{{ $mock['venue'] }}</span>
                                <span class="text-[10px] opacity-80">{{ $mock['venue_kind'] }}</span>
                            </div>
                            <div class="flex gap-[5px] px-3 pt-2.5 pb-1.5">
                                @foreach ($mock['categories'] as $category)
                                    <span @class(['rounded-full px-2 py-1 text-[10px]', 'bg-[#183A4A] font-bold text-[#F7F3EA]' => $loop->first, 'bg-[#EAE3D3] font-semibold' => ! $loop->first])>{{ $category }}</span>
                                @endforeach
                            </div>
                            @foreach ($mock['items'] as $item)
                                <div class="flex items-center gap-[9px] px-3 py-[7px]">
                                    <div @class(['w-[46px] shrink-0 overflow-hidden rounded-[10px]', 'opacity-55' => $item['price'] === null])><x-marketing.dish :kind="$item['dish']" bg="#E5DCC8" pad="8%" /></div>
                                    <span class="flex min-w-0 flex-col leading-tight">
                                        <strong class="text-[11.5px]">{{ $item['name'] }}</strong>
                                        <span @class(['text-[11px] font-bold', 'text-[#A82A3E]' => $item['price'] === null, 'text-[#183A4A]' => $item['price'] !== null])>{{ $item['price'] ?? $mock['sold_out'] }}</span>
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <div class="absolute bottom-[-10px] left-[218px] h-[300px] w-[180px] rounded-[30px] bg-ink p-[7px] shadow-[0_30px_50px_-24px_rgb(21_25_26/0.5)]" aria-hidden="true">
                        <div class="flex size-full flex-col gap-2 overflow-hidden rounded-3xl bg-white px-2.5 pt-[22px] pb-2.5">
                            <span class="font-display text-[17px] font-extrabold tracking-[-0.03em]">{{ $mock['waiter_title'] }}</span>
                            <span class="rounded-[10px] bg-ink px-2 py-[7px] text-[9.5px] font-bold text-white">{{ $mock['waiter_alert'] }}</span>
                            <div class="grid grid-cols-3 gap-[5px]">
                                @foreach ($phoneTables as [$number, $state])
                                    <span class="flex aspect-square items-center justify-center rounded-[10px] font-display text-[15px] font-extrabold {{ $phoneTile[$state] }}">{{ $number }}</span>
                                @endforeach
                            </div>
                        </div>
                    </div>

                    <div class="absolute top-[372px] right-0 hidden w-[186px] flex-col gap-2 sm:flex" aria-hidden="true">
                        @foreach ($mock['toasts'] as $toast)
                            <span class="inline-flex items-center gap-[9px] rounded-[14px] border border-line bg-white py-[9px] pr-3 pl-[9px] text-[12.5px] text-[#3A403D] shadow-[0_12px_24px_-14px_rgb(21_25_26/0.35)]">
                                <span class="inline-flex size-[26px] shrink-0 items-center justify-center rounded-lg bg-forest-100 text-forest-700"><x-ui.icon name="sync" :size="15" :stroke="2.2" /></span>
                                <span><strong class="text-ink">{{ $toast['strong'] }}</strong> {{ $toast['text'] }}</span>
                            </span>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- Two paths: QR only, or QR + restaurant app --}}
    <section id="urunler" class="scroll-mt-20 bg-white px-5 py-[clamp(64px,7vw,104px)] sm:px-6">
        <div class="mx-auto flex max-w-[1200px] flex-col gap-12">
            <div class="flex max-w-[720px] flex-col gap-3.5" data-animate="fadeInUp">
                <p class="text-sm font-bold tracking-[0.06em] text-forest-700 uppercase">{{ __('marketing.home.paths.eyebrow') }}</p>
                <h2 class="font-display text-[clamp(34px,4vw,52px)] leading-[1.02] font-bold tracking-[-0.04em] text-balance">{{ __('marketing.home.paths.title') }}</h2>
                <p class="text-lg text-[#4C514E]">{{ __('marketing.home.paths.lead') }}</p>
            </div>
            <div class="flex flex-wrap gap-5">
                <article class="flex min-w-0 flex-[1_1_440px] flex-col gap-[22px] rounded-panel border border-line bg-paper p-[clamp(28px,3vw,40px)]" data-animate="fadeInUp">
                    <div class="flex items-center gap-3">
                        <span class="inline-flex size-[52px] items-center justify-center rounded-2xl border border-line bg-white text-forest-700"><x-ui.icon name="qr" :size="26" :stroke="1.9" /></span>
                        <span class="flex flex-col leading-tight">
                            <span class="text-[13px] text-[#6B706D]">{{ __('marketing.home.paths.qr.kind') }}</span>
                            <h3 class="font-display text-[28px] font-bold tracking-[-0.03em]">{{ __('marketing.home.paths.qr.title') }}</h3>
                        </span>
                    </div>
                    <p class="text-[#4C514E]">{{ __('marketing.home.paths.qr.body') }}</p>
                    <ul class="flex flex-col gap-3">
                        @foreach (__('marketing.home.paths.qr.bullets') as $bullet)
                            <li class="flex gap-2.5"><x-ui.icon name="check" :stroke="2.4" class="mt-0.5 text-forest-700" />{{ $bullet }}</li>
                        @endforeach
                    </ul>
                    <div class="mt-auto flex flex-wrap items-center justify-between gap-3.5 border-t border-line pt-[22px]">
                        @if ($cheapest)
                            <span class="flex flex-col leading-tight">
                                <span class="text-[13px] text-[#6B706D]">{{ __('marketing.home.paths.qr.price_label') }}</span>
                                <strong class="font-display text-[34px] tracking-[-0.03em]">{{ $cheapest->monthly->format(omitZeroFraction: true) }}</strong>
                            </span>
                        @endif
                        <a href="{{ MarketingUrl::to('products', fragment: 'qr') }}" class="inline-flex h-[50px] items-center rounded-button border border-[#DAD8CF] bg-white px-5 font-bold text-ink no-underline hover:border-ink/40">{{ __('marketing.home.paths.qr.cta') }}</a>
                    </div>
                </article>

                <article class="relative flex min-w-0 flex-[1_1_440px] flex-col gap-[22px] rounded-panel bg-forest-700 p-[clamp(28px,3vw,40px)] text-paper" data-animate="fadeInUp" data-animate-delay="100">
                    <span class="absolute top-6 right-6 rounded-full bg-saffron-500 px-3 py-1.5 text-[12.5px] font-extrabold text-ink max-sm:static max-sm:self-start">{{ $restaurantApp?->earlyAccess ? __('marketing.early_access') : __('marketing.home.paths.app.badge') }}</span>
                    <div class="flex items-center gap-3">
                        <span class="inline-flex size-[52px] shrink-0 items-center justify-center rounded-2xl bg-white/10"><x-ui.icon name="monitor" :size="26" :stroke="1.9" /></span>
                        <span class="flex flex-col leading-tight">
                            <span class="text-[13px] text-[#B9D1C4]">{{ __('marketing.home.paths.app.kind') }}</span>
                            <h3 class="font-display text-[28px] font-bold tracking-[-0.03em]">{{ __('marketing.home.paths.app.title') }}</h3>
                        </span>
                    </div>
                    <p class="text-[#CFE0D6]">{{ __('marketing.home.paths.app.body') }}</p>
                    <ul class="flex flex-col gap-3">
                        @foreach (__('marketing.home.paths.app.bullets') as $bullet)
                            <li class="flex gap-2.5"><x-ui.icon name="check" :stroke="2.4" class="mt-0.5 text-saffron-500" /><span><strong class="text-white">{{ $bullet['title'] }}</strong> — {{ $bullet['body'] }}</span></li>
                        @endforeach
                    </ul>
                    <div class="mt-auto flex flex-wrap items-center justify-between gap-3.5 border-t border-white/15 pt-[22px]">
                        @if ($restaurantApp)
                            <span class="flex flex-col leading-tight">
                                <span class="text-[13px] text-[#B9D1C4]">{{ __('marketing.home.paths.app.price_label') }}</span>
                                <strong class="font-display text-[34px] tracking-[-0.03em]">+{{ $restaurantApp->monthly->format(omitZeroFraction: true) }}</strong>
                            </span>
                        @endif
                        <a href="{{ MarketingUrl::to('products', fragment: 'kasa') }}" class="inline-flex h-[50px] items-center rounded-button bg-paper px-5 font-extrabold text-forest-700 no-underline hover:bg-white">{{ __('marketing.home.paths.app.cta') }}</a>
                    </div>
                </article>
            </div>
        </div>
    </section>

    {{-- Sync --}}
    <section id="senkron" class="scroll-mt-20 bg-ink px-5 py-[clamp(72px,8vw,120px)] text-paper sm:px-6">
        <div class="mx-auto flex max-w-[1200px] flex-col gap-14">
            <div class="flex flex-wrap items-end justify-between gap-6" data-animate="fadeInUp">
                <div class="flex max-w-[680px] flex-col gap-3.5">
                    <p class="text-sm font-bold tracking-[0.06em] text-saffron-500 uppercase">{{ __('marketing.home.sync.eyebrow') }}</p>
                    <h2 class="font-display text-[clamp(34px,4vw,54px)] leading-[1.02] font-bold tracking-[-0.04em] text-balance">{{ __('marketing.home.sync.title') }}</h2>
                </div>
                <p class="max-w-[420px] text-[17px] text-[#B5BBB7]">{{ __('marketing.home.sync.lead') }}</p>
            </div>

            <div class="flex flex-wrap items-center">
                <div class="flex min-w-0 flex-[1_1_320px] flex-col gap-[18px] rounded-[26px] bg-forest-700 p-7" data-animate="fadeInUp">
                    <span class="flex items-center gap-2.5">
                        <span class="inline-flex size-10 items-center justify-center rounded-xl bg-paper"><x-ui.logo-mark :size="28" /></span>
                        <span class="flex flex-col leading-tight"><strong class="text-lg">{{ __('marketing.home.sync.panel_title') }}</strong><span class="text-[13px] text-[#B9D1C4]">{{ __('marketing.home.sync.panel_sub') }}</span></span>
                    </span>
                    <div class="flex flex-col gap-2.5 rounded-2xl bg-white/[0.08] p-3.5" aria-hidden="true">
                        @foreach (__('marketing.home.sync.panel_rows') as $row)
                            <div class="flex items-center justify-between gap-3 text-sm"><span>{{ $row['name'] }}</span><span class="font-bold {{ $panelTone[$row['tone']] ?? '' }}">{{ $row['value'] }}</span></div>
                        @endforeach
                    </div>
                    <span class="text-[13px] text-[#B9D1C4]">{{ __('marketing.home.sync.panel_foot') }}</span>
                </div>
                <div class="relative hidden h-[360px] min-w-[60px] flex-[0_1_120px] md:block" aria-hidden="true">
                    <svg viewBox="0 0 120 360" preserveAspectRatio="none" class="absolute inset-0 size-full"><g fill="none" stroke="#E7A33E" stroke-width="2" stroke-dasharray="5 6"><path d="M0 180 C60 180 60 45 120 45" /><path d="M0 180 C60 180 60 135 120 135" /><path d="M0 180 C60 180 60 225 120 225" /><path d="M0 180 C60 180 60 315 120 315" /></g><circle cx="0" cy="180" r="6" fill="#E7A33E" /></svg>
                </div>
                <ul class="flex min-w-0 flex-[1_1_380px] flex-col gap-3 max-md:mt-3">
                    @foreach (__('marketing.home.sync.devices') as $device)
                        <li class="flex min-h-[78px] items-center gap-3.5 rounded-[20px] border border-[#2E3431] bg-[#1F2422] px-[18px] py-3.5" data-animate="fadeInUp" data-animate-delay="{{ $loop->index * 80 }}">
                            <span class="inline-flex size-[46px] shrink-0 items-center justify-center rounded-[14px] bg-[#2A302D]"><x-ui.icon :name="$device['icon']" :size="24" :stroke="1.9" /></span>
                            <span class="flex min-w-0 flex-1 flex-col leading-snug"><strong class="text-base">{{ $device['title'] }}</strong><span class="text-[13.5px] text-[#9AA09C]">{{ $device['body'] }}</span></span>
                            <span @class(['shrink-0 rounded-full px-2.5 py-[5px] text-xs font-bold whitespace-nowrap', 'bg-[#2A302D] text-[#C9CDC8]' => $device['all'], 'bg-saffron-500/15 text-saffron-500' => ! $device['all']])>{{ $device['all'] ? __('marketing.home.sync.tag_all') : __('marketing.home.sync.tag_app') }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>

            <div class="grid grid-cols-[repeat(auto-fit,minmax(min(260px,100%),1fr))] gap-4">
                @foreach (__('marketing.home.sync.events') as $event)
                    <div class="flex flex-col gap-3 rounded-[22px] border border-[#2E3431] p-6" data-animate="fadeInUp" data-animate-delay="{{ $loop->index * 80 }}">
                        <span class="text-[13px] font-bold text-saffron-500">{{ $event['kicker'] }}</span>
                        <strong class="text-[19px] leading-snug tracking-[-0.01em]">{{ $event['title'] }}</strong>
                        <span class="text-[15px] text-[#9AA09C]">{{ $event['body'] }}</span>
                    </div>
                @endforeach
            </div>
            <p class="flex items-start gap-3 rounded-[18px] bg-[#1F2422] px-5 py-[18px] text-[#C9CDC8]" data-animate="fadeInUp">
                <x-ui.icon name="wifi-off" :size="22" :stroke="2" class="mt-px text-saffron-500" />
                <span><strong class="text-paper">{{ __('marketing.home.sync.offline_title') }}</strong> {{ __('marketing.home.sync.offline_body') }}</span>
            </p>
        </div>
    </section>

    {{-- Product rows: till, waiter, trio --}}
    <section class="px-5 py-[clamp(72px,8vw,120px)] sm:px-6">
        <div class="mx-auto flex max-w-[1200px] flex-col gap-[clamp(72px,8vw,112px)]">
            @php($till = __('marketing.home.till'))
            <div class="flex flex-wrap items-center gap-[clamp(32px,5vw,72px)]">
                <div class="flex min-w-0 flex-[1_1_400px] flex-col gap-[18px]" data-animate="fadeInUp">
                    <span class="text-sm font-bold text-forest-700">{{ $till['kicker'] }}</span>
                    <h2 class="font-display text-[clamp(30px,3.2vw,42px)] leading-[1.05] font-bold tracking-[-0.035em]">{{ $till['title'] }}</h2>
                    <p class="text-[17px] text-[#4C514E]">{{ $till['body'] }}</p>
                    <ul class="grid grid-cols-[repeat(auto-fit,minmax(min(220px,100%),1fr))] gap-x-6 gap-y-2.5">
                        @foreach ($till['bullets'] as $bullet)
                            <li class="flex gap-2.5 text-[15px]"><x-ui.icon name="check" :size="18" :stroke="2.4" class="mt-[3px] text-forest-700" />{{ $bullet }}</li>
                        @endforeach
                    </ul>
                    <a href="{{ MarketingUrl::to('products', fragment: 'kasa') }}" class="self-start font-bold text-forest-700 no-underline hover:text-forest-900">{{ $till['link'] }} →</a>
                </div>
                <div class="min-w-0 flex-[1_1_520px] rounded-panel bg-forest-100 p-[clamp(20px,3vw,36px)]" data-animate="fadeInUp" data-animate-delay="100" aria-hidden="true">
                    <div class="overflow-hidden rounded-[14px] bg-white shadow-[0_24px_48px_-28px_rgb(21_25_26/0.4)]">
                        <div class="flex h-[30px] items-center bg-ink px-3 text-[11px] text-[#C9CDC8]">{{ $till['mock']['window'] }}</div>
                        <div class="flex min-h-[280px] max-sm:flex-col">
                            <div class="flex flex-[1.4] flex-col gap-2.5 bg-[#F3F4F1] p-3.5">
                                <div class="flex flex-wrap gap-1.5">
                                    @foreach ($till['mock']['categories'] as $category)
                                        <span @class(['rounded-lg px-2.5 py-[5px] text-[11px] font-bold', 'bg-forest-700 text-white' => $loop->first, 'border border-[#E4E6E1] bg-white text-[#4F5652]' => ! $loop->first])>{{ $category }}</span>
                                    @endforeach
                                </div>
                                <div class="grid grid-cols-3 gap-2">
                                    @foreach ($till['mock']['products'] as [$name, $price])
                                        <span class="flex flex-col gap-1 rounded-xl border border-[#E4E6E1] bg-white p-2.5 text-xs"><strong>{{ $name }}</strong><span class="text-[#6A716D]">{{ $price }}</span></span>
                                    @endforeach
                                </div>
                            </div>
                            <div class="flex flex-1 flex-col gap-2 border-l border-[#E4E6E1] p-3.5">
                                <strong class="text-sm">{{ $till['mock']['check'] }}</strong>
                                @foreach ($till['mock']['lines'] as [$line, $amount])
                                    <div class="flex justify-between gap-2 text-xs"><span>{{ $line }}</span><span class="font-bold">{{ $amount }}</span></div>
                                @endforeach
                                <div class="mt-auto flex justify-between border-t border-dashed border-[#DADDD7] pt-2 text-sm font-extrabold"><span>{{ $till['mock']['total_label'] }}</span><span>{{ $till['mock']['total'] }}</span></div>
                                <span class="flex h-9 items-center justify-center rounded-[10px] bg-forest-700 text-xs font-extrabold text-white">{{ $till['mock']['pay'] }}</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            @php($waiter = __('marketing.home.waiter'))
            <div class="flex flex-wrap-reverse items-center gap-[clamp(32px,5vw,72px)]">
                <div class="flex min-w-0 flex-[1_1_520px] justify-center gap-5 overflow-hidden rounded-panel bg-[#FDF5E6] p-[clamp(24px,3vw,40px)]" data-animate="fadeInUp" aria-hidden="true">
                    @foreach ($waiter['mock'] as $phone)
                        <div @class(['h-[400px] w-[200px] shrink-0 rounded-[34px] bg-ink p-2', 'max-sm:hidden' => ! $loop->first])>
                            <div class="flex size-full flex-col gap-2.5 overflow-hidden rounded-[27px] bg-white px-3 pt-[30px] pb-3">
                                <span class="text-[10.5px] text-[#6A716D]">{{ $phone['kicker'] }}</span>
                                <strong class="font-display text-[22px] leading-none tracking-[-0.03em]">{{ $phone['title'] }}</strong>
                                <div class="grid grid-cols-2 gap-1.5">
                                    @foreach ($phone['tiles'] as [$name, $status, $state])
                                        <span class="flex min-h-[52px] flex-col justify-between rounded-xl px-2 py-[7px] {{ $phoneTile[$state] }}"><strong class="text-[11.5px]">{{ $name }}</strong><span class="text-[10px]">{{ $status }}</span></span>
                                    @endforeach
                                </div>
                                <span class="mt-auto flex h-10 items-center justify-center rounded-xl bg-forest-700 text-xs font-extrabold text-white">{{ $phone['cta'] }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>
                <div class="flex min-w-0 flex-[1_1_400px] flex-col gap-[18px]" data-animate="fadeInUp" data-animate-delay="100">
                    <span class="text-sm font-bold text-forest-700">{{ $waiter['kicker'] }}</span>
                    <h2 class="font-display text-[clamp(30px,3.2vw,42px)] leading-[1.05] font-bold tracking-[-0.035em]">{{ $waiter['title'] }}</h2>
                    <p class="text-[17px] text-[#4C514E]">{{ $waiter['body'] }}</p>
                    <ul class="grid grid-cols-[repeat(auto-fit,minmax(min(220px,100%),1fr))] gap-x-6 gap-y-2.5">
                        @foreach ($waiter['bullets'] as $bullet)
                            <li class="flex gap-2.5 text-[15px]"><x-ui.icon name="check" :size="18" :stroke="2.4" class="mt-[3px] text-forest-700" />{{ $bullet }}</li>
                        @endforeach
                    </ul>
                    <a href="{{ MarketingUrl::to('products', fragment: 'garson') }}" class="self-start font-bold text-forest-700 no-underline hover:text-forest-900">{{ $waiter['link'] }} →</a>
                </div>
            </div>

            <div class="grid grid-cols-[repeat(auto-fit,minmax(min(280px,100%),1fr))] gap-4">
                @foreach (__('marketing.home.trio') as $card)
                    <a href="{{ MarketingUrl::to($card['page'], fragment: $card['fragment']) }}" class="flex flex-col gap-3 rounded-3xl border border-line bg-white p-[26px] text-ink no-underline transition-colors hover:border-forest-700/30" data-animate="fadeInUp" data-animate-delay="{{ $loop->index * 80 }}">
                        <span class="inline-flex size-12 items-center justify-center rounded-[14px] bg-forest-100 text-forest-700"><x-ui.icon :name="$card['icon']" :size="24" :stroke="1.9" /></span>
                        <strong class="text-xl tracking-[-0.01em]">{{ $card['title'] }}</strong>
                        <span class="text-[#4C514E]">{{ $card['body'] }}</span>
                        <span class="mt-auto text-[13px] font-bold text-forest-700">{{ $card['tag'] }}</span>
                    </a>
                @endforeach
            </div>
        </div>
    </section>

    {{-- Testimonials (managed in /admin; hidden when none are published) --}}
    @if ($testimonials->isNotEmpty())
        <section class="px-5 pb-[clamp(72px,8vw,112px)] sm:px-6">
            <div class="mx-auto flex max-w-[1200px] flex-col gap-10">
                <h2 class="max-w-[620px] font-display text-[clamp(30px,3.4vw,44px)] leading-[1.06] font-bold tracking-[-0.03em] text-balance" data-animate="fadeInUp">{{ __('marketing.testimonials.title') }}</h2>
                <div class="grid grid-cols-[repeat(auto-fit,minmax(min(320px,100%),1fr))] gap-5">
                    @foreach ($testimonials as $testimonial)
                        <figure class="flex flex-col justify-between gap-8 rounded-panel border border-line bg-white p-8" data-animate="fadeInUp" data-animate-delay="{{ ($loop->index % 3) * 100 }}">
                            <blockquote class="font-display text-[22px] leading-[1.3] font-semibold tracking-[-0.02em] text-pretty">“{{ $testimonial['quote'] }}”</blockquote>
                            <figcaption class="flex items-center gap-3">
                                <span class="inline-flex size-12 items-center justify-center rounded-full bg-[#183A4A] font-extrabold text-[#F7F3EA]" aria-hidden="true">{{ $testimonial['initials'] }}</span>
                                <span class="leading-snug">
                                    <span class="block font-bold">{{ $testimonial['name'] }}</span>
                                    @if ($testimonial['role'])
                                        <span class="block text-sm text-[#6B706D]">{{ $testimonial['role'] }}</span>
                                    @endif
                                </span>
                            </figcaption>
                        </figure>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    {{-- Pricing teaser (plans from /admin, restaurant app from RestaurantAppSetting) --}}
    @if ($plans->isNotEmpty())
        <section id="pricing" class="scroll-mt-20 px-5 pb-[clamp(72px,8vw,112px)] sm:px-6">
            <div class="mx-auto flex max-w-[1200px] flex-col gap-7">
                <div class="flex flex-wrap items-end justify-between gap-4" data-animate="fadeInUp">
                    <h2 class="font-display text-[clamp(32px,3.6vw,46px)] leading-[1.04] font-bold tracking-[-0.04em]">{{ __('marketing.home.pricing.title') }}</h2>
                    <a href="{{ MarketingUrl::to('pricing') }}" class="inline-flex h-[50px] items-center rounded-button bg-ink px-5 font-bold text-white no-underline hover:bg-black">{{ __('marketing.home.pricing.cta') }}</a>
                </div>
                <div class="grid grid-cols-[repeat(auto-fit,minmax(min(240px,100%),1fr))] gap-3">
                    @foreach ($plans as $plan)
                        <div class="flex flex-col gap-2.5 rounded-[22px] border border-line bg-white p-[22px]" data-animate="fadeInUp" data-animate-delay="{{ $loop->index * 80 }}">
                            <span class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm font-bold">{{ __('marketing.nav.qr') }} · {{ $plan->name }}</span>
                                @if ($plan->featured)
                                    <span class="rounded-full bg-saffron-500 px-2.5 py-0.5 text-xs font-bold text-ink">{{ __('marketing.pricing.most_popular') }}</span>
                                @endif
                            </span>
                            <strong class="font-display text-[34px] leading-none tracking-[-0.03em]">{{ $plan->monthly->format(omitZeroFraction: true) }}<span class="font-sans text-sm font-semibold opacity-70"> {{ __('marketing.pricing.per_month') }}</span></strong>
                            @if ($plan->description)
                                <span class="text-sm opacity-80">{{ $plan->description }}</span>
                            @endif
                            @if ($plan->yearlySavingPercent)
                                <span class="self-start rounded-full bg-forest-100 px-2 py-0.5 text-xs font-semibold text-forest-700">{{ __('marketing.pricing.yearly_saving', ['percent' => $plan->yearlySavingPercent]) }}</span>
                            @endif
                        </div>
                    @endforeach
                    @if ($restaurantApp)
                        <div class="flex flex-col gap-2.5 rounded-[22px] bg-forest-700 p-[22px] text-paper" data-animate="fadeInUp" data-animate-delay="{{ $plans->count() * 80 }}">
                            <span class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm font-bold">{{ __('marketing.home.pricing.addon_title') }}</span>
                                @if ($restaurantApp->earlyAccess)
                                    <span class="rounded-full bg-saffron-500 px-2.5 py-0.5 text-xs font-bold text-ink">{{ __('marketing.early_access') }}</span>
                                @endif
                            </span>
                            <strong class="font-display text-[34px] leading-none tracking-[-0.03em]">{{ $restaurantApp->monthly->format(omitZeroFraction: true) }}<span class="font-sans text-sm font-semibold opacity-70"> {{ __('marketing.pricing.per_month') }}</span></strong>
                            <span class="text-sm opacity-80">{{ __('marketing.home.pricing.addon_note', ['pos' => $restaurantApp->includedPos, 'waiters' => $restaurantApp->includedWaiters, 'kitchen' => $restaurantApp->includedKitchen]) }}</span>
                        </div>
                    @endif
                </div>
                <p class="text-sm text-muted">{{ __('marketing.pricing.vat_note') }}</p>
            </div>
        </section>
    @endif

    {{-- FAQ (managed in /admin) --}}
    @if ($faqs->isNotEmpty())
        <section id="faq" class="scroll-mt-20 px-5 pb-[clamp(72px,8vw,112px)] sm:px-6">
            <div class="mx-auto flex max-w-[860px] flex-col gap-7">
                <div class="flex flex-col items-center gap-3 text-center" data-animate="fadeInUp">
                    <h2 class="font-display text-[clamp(32px,3.6vw,46px)] font-bold tracking-[-0.04em]">{{ __('marketing.faq.title') }}</h2>
                    <p class="text-muted">
                        {{ __('marketing.faq.lead') }}
                        <a href="{{ MarketingUrl::to('contact') }}" class="font-semibold">{{ __('marketing.faq.contact_link') }}</a>
                        {{ __('marketing.faq.lead_after') }}
                    </p>
                </div>
                <div class="flex flex-col gap-2.5">
                    @foreach ($faqs as $faq)
                        <details class="group rounded-[18px] border border-line bg-white" data-animate="fadeInUp" data-animate-delay="{{ min($loop->index * 60, 300) }}">
                            <summary class="flex min-h-16 cursor-pointer list-none items-center justify-between gap-4 px-[22px] text-[17px] font-bold [&::-webkit-details-marker]:hidden">
                                {{ $faq['question'] }}
                                <x-ui.icon name="plus" :size="22" :stroke="2" class="text-forest-700 transition-transform group-open:rotate-45" />
                            </summary>
                            <p class="px-[22px] pb-5 whitespace-pre-line text-[#4C514E]">{{ $faq['answer'] }}</p>
                        </details>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    {{-- CTA --}}
    <section class="px-5 pb-[clamp(72px,8vw,112px)] sm:px-6">
        <div data-animate="fadeInUp" class="mx-auto flex max-w-[1200px] flex-wrap items-center justify-between gap-7 rounded-[32px] bg-forest-700 p-[clamp(36px,5vw,72px)] text-paper">
            <div class="flex max-w-[620px] flex-col gap-3">
                <h2 class="font-display text-[clamp(32px,3.8vw,50px)] leading-[1.02] font-bold tracking-[-0.04em] text-balance">{{ __('marketing.cta.title') }}</h2>
                <p class="text-[17px] text-[#CFE0D6]">{{ __('marketing.cta.lead', ['days' => $trialDays]) }}</p>
            </div>
            <div class="flex flex-wrap gap-3">
                <x-ui.button :href="route('register')" variant="accent" size="lg" class="font-extrabold">{{ __('marketing.cta.primary') }}</x-ui.button>
                <x-ui.button :href="$demoUrl" variant="inverse" size="lg">{{ __('marketing.cta.secondary') }}</x-ui.button>
            </div>
        </div>
    </section>
@endsection
