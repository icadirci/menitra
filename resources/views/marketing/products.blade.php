@extends('layouts.marketing')

{{--
    Products page (design: "Menitra Web Sitesi v2 · QR + Restoran" › SiteProducts).
    Copy in lang marketing.products; it claims only what restano, menitra-desktop
    and menitra_mobile provide. Mock-up screens are decorative (aria-hidden).
--}}

@php
    use App\Support\MarketingUrl;

    $copy = __('marketing.products');
    $mock = $copy['mock'];
    $demoUrl = MarketingUrl::to('contact').'?subject=demo';
    // Sections available on every plan (green) vs. with the restaurant app (saffron).
    $onEveryPlan = ['qr' => true, 'kasa' => false, 'garson' => false, 'mutfak' => false, 'panel' => true, 'donanim' => true, 'karsilastir' => true];
    $phoneStyles = [
        'kiln' => ['screen' => 'bg-[#F4EFE6] text-[#2B211A]', 'cover' => 'bg-[#2B211A] text-[#F4EFE6]', 'name' => 'font-sans text-[15px] font-extrabold tracking-[0.2em]', 'dish' => '#E9DCCB'],
        'lodos' => ['screen' => 'bg-[#F7F3EA] text-[#183A4A]', 'cover' => 'bg-[#183A4A] text-[#F7F3EA]', 'name' => 'font-display text-[19px] font-bold tracking-[-0.03em]', 'dish' => '#E5DCC8'],
        'konak' => ['screen' => 'bg-[#FBF4EA] text-[#5A2A1A]', 'cover' => 'bg-[#7A2E1E] text-[#FBF4EA]', 'name' => 'font-serif text-base font-semibold italic', 'dish' => '#EFDCC4'],
    ];
    $floorTile = [
        'free' => 'border-[1.5px] border-dashed border-[#C9CDC6] bg-white text-[#17704A]',
        'busy' => 'border border-[#C9D6F3] bg-[#EEF2FC] text-[#2A55B0]',
        'kitchen' => 'border border-[#F2CDB8] bg-[#FCEFE7] text-[#A84A1C]',
        'ready' => 'border border-[#B9E2DF] bg-[#E8F6F5] text-[#0B6E6E]',
        'bill' => 'border border-[#D9CBF2] bg-[#F3EEFB] text-[#6B3FB0]',
    ];
    $floor = [['free', ''], ['busy', '₺640'], ['kitchen', '₺2.180'], ['ready', '₺1.560'], ['free', ''], ['bill', '₺4.920'], ['busy', '₺3.870'], ['free', ''], ['busy', '₺980'], ['free', ''], ['kitchen', '₺6.340'], ['free', ''], ['bill', '₺4.500'], ['ready', ''], ['busy', '₺1.240'], ['free', ''], ['busy', '₺2.310'], ['free', '']];
    $phoneTile = ['free' => 'border-[1.5px] border-[#E4E6E1] bg-white text-ink', 'busy' => 'bg-forest-700 text-white', 'attn' => 'bg-saffron-500 text-ink'];
    $waiterTiles = [['1', 'free'], ['2', 'busy'], ['3', 'busy'], ['4', 'attn'], ['5', 'busy'], ['6', 'attn'], ['7', 'busy'], ['8', 'free'], ['9', 'attn'], ['10', 'free'], ['11', 'busy'], ['13', 'busy']];
    $kdsTone = ['new' => 'border-saffron-500 text-saffron-500', 'prep' => 'border-[#6FA8FF] text-[#6FA8FF]', 'ready' => 'border-[#5FD39A] text-[#5FD39A]'];
    $visualBg = ['qr' => 'bg-[#EEE7DA]', 'kasa' => 'bg-forest-100', 'garson' => 'bg-[#FDF5E6]', 'mutfak' => 'bg-[#E8E9E5]', 'panel' => 'bg-forest-100'];
@endphp

@section('title', __('marketing.meta.products_title'))
@section('description', __('marketing.meta.products_description'))
@section('page', 'products')

@section('content')
    {{-- Header --}}
    <section class="px-5 pt-[clamp(56px,6vw,88px)] pb-10 sm:px-6">
        <div class="mx-auto flex max-w-[1200px] flex-col gap-5">
            <p class="animated fadeInUp text-sm font-bold tracking-[0.06em] text-forest-700 uppercase">{{ $copy['eyebrow'] }}</p>
            <h1 class="animated fadeInUp [animation-delay:80ms] max-w-[900px] font-display text-[clamp(40px,5vw,68px)] leading-[0.98] font-bold tracking-[-0.045em] text-balance">{{ $copy['title'] }}</h1>
            <p class="animated fadeInUp [animation-delay:160ms] max-w-[680px] text-lg text-pretty text-[#4C514E]">{{ $copy['lead'] }}</p>
            <div class="animated fadeInUp [animation-delay:240ms] flex flex-wrap gap-2.5 text-sm font-bold">
                <span class="inline-flex items-center gap-2 rounded-full bg-forest-100 px-3 py-1.5 text-forest-700"><span class="size-2 rounded-full bg-forest-700"></span>{{ $copy['legend_all'] }}</span>
                <span class="inline-flex items-center gap-2 rounded-full bg-[#FAE9C6] px-3 py-1.5 text-[#8A5A12]"><span class="size-2 rounded-full bg-saffron-500"></span>{{ $copy['legend_app'] }}</span>
            </div>
        </div>
    </section>

    {{-- Section links --}}
    <nav aria-label="{{ $copy['subnav_label'] }}" class="sticky top-[76px] z-30 border-y border-line bg-paper/95 px-5 backdrop-blur sm:px-6">
        <div class="mx-auto flex max-w-[1200px] gap-1 overflow-x-auto py-2.5">
            @foreach ($copy['subnav'] as $anchor => $label)
                <a href="#{{ $anchor }}" class="inline-flex h-10 shrink-0 items-center gap-2 rounded-input px-3 text-[15px] font-semibold whitespace-nowrap text-graphite no-underline hover:bg-white hover:text-ink">
                    <span @class(['size-2 rounded-full', 'bg-forest-700' => $onEveryPlan[$anchor], 'bg-saffron-500' => ! $onEveryPlan[$anchor]])></span>{{ $label }}
                </a>
            @endforeach
        </div>
    </nav>

    {{-- Product sections --}}
    @foreach ($copy['sections'] as $id => $section)
        @php($all = $onEveryPlan[$id])
        <section id="{{ $id }}" @class(['scroll-mt-36 px-5 py-[clamp(72px,8vw,112px)] sm:px-6', 'bg-white' => $loop->odd === false, 'bg-paper' => $loop->odd])>
            <div class="mx-auto flex max-w-[1200px] flex-col gap-12">
                <div @class(['flex flex-wrap items-center gap-[clamp(32px,5vw,64px)]', 'flex-row-reverse' => $loop->even])>
                    <div class="flex min-w-0 flex-[1_1_380px] flex-col gap-4" data-animate="fadeInUp">
                        <span @class(['inline-flex items-center gap-2 self-start rounded-full px-3 py-1.5 text-[13px] font-extrabold', 'bg-forest-100 text-forest-700' => $all, 'bg-[#FAE9C6] text-[#8A5A12]' => ! $all])>
                            {{ $all ? $copy['legend_all'] : $copy['legend_app'] }}
                            @if (! $all && $restaurantApp?->earlyAccess)
                                <span class="font-semibold">· {{ __('marketing.early_access') }}</span>
                            @endif
                        </span>
                        <span class="text-sm font-bold text-[#6B706D]">{{ $section['kicker'] }}</span>
                        <h2 class="font-display text-[clamp(32px,3.6vw,48px)] leading-[1.02] font-bold tracking-[-0.04em] text-balance">{{ $section['title'] }}</h2>
                        <p class="text-[17px] text-pretty text-[#4C514E]">{{ $section['body'] }}</p>
                    </div>

                    <div class="flex min-h-[380px] min-w-0 flex-[1_1_540px] items-center justify-center overflow-hidden rounded-panel p-[clamp(20px,3vw,36px)] {{ $visualBg[$id] }}" data-animate="fadeInUp" data-animate-delay="100" aria-hidden="true">
                        @switch($id)
                            @case('qr')
                                <div class="flex items-end justify-center gap-4">
                                    @foreach ($mock['phones'] as $phone)
                                        @php($style = $phoneStyles[$phone['style']])
                                        <div @class(['shrink-0 rounded-[30px] bg-ink p-[7px] shadow-[0_24px_40px_-24px_rgb(21_25_26/0.5)]', 'h-[380px] w-[190px]' => $loop->index === 1, 'h-[310px] w-[150px] max-sm:hidden' => $loop->index !== 1])>
                                            <div class="flex size-full flex-col overflow-hidden rounded-3xl {{ $style['screen'] }}">
                                                <div @class(['mb-1.5 flex shrink-0 flex-col justify-end px-3 pb-2.5', $style['cover'], 'h-24' => $loop->index === 1, 'h-20' => $loop->index !== 1])>
                                                    <span class="{{ $style['name'] }}">{{ $phone['name'] }}</span>
                                                    <span class="text-[10px] opacity-80">{{ $phone['sub'] }}</span>
                                                </div>
                                                @foreach ($phone['items'] as [$dish, $name, $price])
                                                    <div class="flex items-center gap-2 px-2.5 py-1.5">
                                                        <div class="w-10 shrink-0 overflow-hidden rounded-lg"><x-marketing.dish :kind="$dish" :bg="$style['dish']" pad="8%" /></div>
                                                        <span class="flex min-w-0 flex-col leading-tight"><strong class="truncate text-[11px]">{{ $name }}</strong><span class="text-[10.5px] font-bold">{{ $price }}</span></span>
                                                    </div>
                                                @endforeach
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                                @break

                            @case('kasa')
                                <div class="w-full overflow-hidden rounded-[14px] bg-white shadow-[0_24px_48px_-28px_rgb(21_25_26/0.4)]">
                                    <div class="flex h-[30px] items-center justify-between bg-ink px-3 text-[11px] text-[#C9CDC8]"><span>{{ $mock['floor_title'] }}</span><span class="text-[#7FD3A0]">● {{ $mock['floor_status'] }}</span></div>
                                    <div class="flex flex-col gap-2.5 bg-[#F3F4F1] p-3.5">
                                        <div class="flex flex-wrap gap-1.5">
                                            @foreach ($mock['legend'] as $state => $label)
                                                <span class="rounded-[7px] px-2 py-[3px] text-[10px] font-bold {{ $floorTile[$state] }}">{{ $label }}</span>
                                            @endforeach
                                        </div>
                                        <div class="grid grid-cols-6 gap-2 max-sm:grid-cols-4">
                                            @foreach ($floor as [$state, $note])
                                                <span class="flex min-h-[58px] flex-col items-center justify-center gap-px rounded-[11px] {{ $floorTile[$state] }}">
                                                    <strong class="font-display text-[15px]">{{ $loop->iteration }}</strong>
                                                    <span class="text-[10px] font-bold">{{ $note !== '' ? $note : $mock['legend'][$state] }}</span>
                                                </span>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>
                                @break

                            @case('garson')
                                <div class="relative">
                                    <div class="h-[420px] w-[210px] rounded-[34px] bg-ink p-2">
                                        <div class="flex size-full flex-col gap-2.5 overflow-hidden rounded-[27px] bg-white px-3 pt-[30px] pb-3">
                                            <strong class="font-display text-[22px] tracking-[-0.03em]">{{ $mock['waiter_title'] }}</strong>
                                            <span class="flex items-center justify-between gap-2 rounded-[10px] bg-ink px-2.5 py-2 text-[10px] font-bold text-white"><span>{{ $mock['waiter_alert'] }}</span><span class="rounded-md bg-saffron-500 px-1.5 py-0.5 text-ink">{{ $mock['waiter_alert_action'] }}</span></span>
                                            <div class="grid grid-cols-3 gap-1.5">
                                                @foreach ($waiterTiles as [$number, $state])
                                                    <span class="flex aspect-square items-center justify-center rounded-xl font-display text-base font-extrabold {{ $phoneTile[$state] }}">{{ $number }}</span>
                                                @endforeach
                                            </div>
                                        </div>
                                    </div>
                                    <span class="absolute -right-24 bottom-16 flex flex-col rounded-[14px] border border-line bg-white px-3.5 py-2.5 text-[12.5px] shadow-[0_12px_24px_-14px_rgb(21_25_26/0.35)] max-sm:hidden"><strong>{{ $mock['waiter_toast'] }}</strong><span class="text-[#6B706D]">{{ $mock['waiter_toast_sub'] }}</span></span>
                                </div>
                                @break

                            @case('mutfak')
                                <div class="grid w-full grid-cols-3 gap-2.5 rounded-[18px] bg-[#121614] p-3.5 text-paper max-sm:grid-cols-1">
                                    @foreach ($mock['kds'] as $column)
                                        <div class="flex flex-col gap-2">
                                            <span class="border-b-2 pb-1.5 text-xs font-extrabold {{ $kdsTone[$column['tone']] }}">{{ $column['title'] }} · {{ count($column['tickets']) }}</span>
                                            @foreach ($column['tickets'] as [$table, $time, $lines])
                                                @php($late = $column['tone'] === 'prep' && $loop->last)
                                                <div @class(['flex flex-col gap-1 rounded-[10px] border p-2.5', 'border-[#A82A3E] bg-[#3A1A20]' => $late, 'border-[#2E3431] bg-[#1C2220]' => ! $late])>
                                                    <div class="flex justify-between text-xs font-bold"><span>{{ $table }}</span><span class="text-[#9AA09C]">{{ $time }}</span></div>
                                                    @foreach ($lines as $line)
                                                        <span class="text-[11.5px] text-[#C9CDC8]">{{ $line }}</span>
                                                    @endforeach
                                                </div>
                                            @endforeach
                                        </div>
                                    @endforeach
                                </div>
                                @break

                            @case('panel')
                                <div class="w-full overflow-hidden rounded-[14px] bg-white shadow-[0_24px_48px_-28px_rgb(21_25_26/0.4)]">
                                    <div class="flex h-8 items-center gap-3 border-b border-[#ECEBE5] bg-[#F3F2EE] px-3 text-[11px] text-[#6B706D]">
                                        <span class="flex gap-1"><span class="size-2 rounded-full bg-[#E3E1D9]"></span><span class="size-2 rounded-full bg-[#E3E1D9]"></span><span class="size-2 rounded-full bg-[#E3E1D9]"></span></span>
                                        <span class="rounded-md bg-white px-2 py-0.5">{{ $mock['panel_url'] }}</span>
                                    </div>
                                    <div class="flex flex-col gap-3 p-4">
                                        <div class="flex items-center justify-between gap-2"><strong class="text-sm">{{ $mock['panel_heading'] }}</strong><x-ui.logo-mark :size="22" /></div>
                                        <div class="overflow-hidden rounded-xl border border-[#ECEBE5] text-[12.5px]">
                                            <div class="grid grid-cols-[1.4fr_1fr_1fr] bg-[#F6F5F1] px-3 py-2 font-bold text-[#6B706D]">
                                                @foreach ($mock['panel_columns'] as $column)
                                                    <span>{{ $column }}</span>
                                                @endforeach
                                            </div>
                                            @foreach ($mock['panel_rows'] as [$name, $price, $status])
                                                <div class="grid grid-cols-[1.4fr_1fr_1fr] items-center border-t border-[#F0EFEA] px-3 py-2.5">
                                                    <span class="font-semibold">{{ $name }}</span>
                                                    <span @class(['font-bold', 'text-[#A82A3E]' => $loop->index === 2, 'text-[#B9771C]' => $loop->first])>{{ $price }}</span>
                                                    <span class="self-start justify-self-start rounded-md bg-[#E3F3EA] px-1.5 py-0.5 text-[10.5px] font-bold text-[#17704A]">{{ $status }}</span>
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>
                                @break
                        @endswitch
                    </div>
                </div>

                <div class="grid grid-cols-[repeat(auto-fit,minmax(min(260px,100%),1fr))] gap-3.5">
                    @foreach ($section['features'] as $feature)
                        <div @class(['flex flex-col gap-2 rounded-card p-[22px]', 'border border-line bg-white' => $loop->parent->odd, 'bg-paper' => ! $loop->parent->odd]) data-animate="fadeInUp" data-animate-delay="{{ ($loop->index % 3) * 70 }}">
                            <span @class(['mb-1 inline-flex size-11 items-center justify-center rounded-[13px]', 'bg-forest-100 text-forest-700' => $all, 'bg-[#FAE9C6] text-[#8A5A12]' => ! $all])>
                                <x-ui.icon :name="$feature['icon']" :size="22" :stroke="1.9" />
                            </span>
                            <h3 class="text-[17px] font-bold">{{ $feature['title'] }}</h3>
                            <p class="text-[15px] text-[#4C514E]">{{ $feature['body'] }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
    @endforeach

    {{-- Hardware + downloads --}}
    <section id="donanim" class="scroll-mt-36 bg-ink px-5 py-[clamp(72px,8vw,112px)] text-paper sm:px-6">
        <div class="mx-auto flex max-w-[1200px] flex-col gap-10">
            <div class="flex flex-wrap items-end justify-between gap-6" data-animate="fadeInUp">
                <div class="flex max-w-[620px] flex-col gap-3.5">
                    <p class="text-sm font-bold tracking-[0.06em] text-saffron-500 uppercase">{{ $copy['hardware']['eyebrow'] }}</p>
                    <h2 class="font-display text-[clamp(32px,3.6vw,48px)] leading-[1.02] font-bold tracking-[-0.04em]">{{ $copy['hardware']['title'] }}</h2>
                </div>
                <p class="max-w-[440px] text-[#B5BBB7]">{{ $copy['hardware']['lead'] }}</p>
            </div>
            <div class="grid grid-cols-[repeat(auto-fit,minmax(min(250px,100%),1fr))] gap-3.5">
                @foreach ($copy['hardware']['items'] as $item)
                    <div class="flex flex-col gap-2 rounded-card border border-[#2E3431] bg-[#1F2422] p-[22px]" data-animate="fadeInUp" data-animate-delay="{{ $loop->index * 70 }}">
                        <span class="mb-1 inline-flex size-11 items-center justify-center rounded-[13px] bg-[#2A302D]"><x-ui.icon :name="$item['icon']" :size="22" :stroke="1.9" /></span>
                        <h3 class="text-[17px] font-bold">{{ $item['title'] }}</h3>
                        <p class="text-[15px] text-[#9AA09C]">{{ $item['body'] }}</p>
                    </div>
                @endforeach
            </div>
            <div id="indir" class="flex scroll-mt-36 flex-wrap items-center gap-3 rounded-[22px] border border-[#2E3431] p-5" data-animate="fadeInUp">
                <strong class="mr-2 text-lg">{{ $copy['downloads']['title'] }}</strong>
                @foreach ($copy['downloads']['apps'] as [$app, $platform])
                    <span class="inline-flex h-12 flex-col justify-center rounded-input border border-[#343A37] px-3.5 leading-tight">
                        <span class="text-[11px] text-[#9AA09C]">{{ $app }}</span>
                        <strong class="text-sm">{{ $platform }}</strong>
                    </span>
                @endforeach
                <span class="flex flex-1 flex-wrap items-center justify-end gap-3">
                    @if ($restaurantApp?->earlyAccess)
                        <span class="text-sm text-[#B5BBB7]">{{ $copy['downloads']['early_note'] }}</span>
                    @endif
                    <a href="{{ $demoUrl }}" class="inline-flex h-12 items-center rounded-button bg-saffron-500 px-5 font-extrabold text-ink no-underline hover:bg-[#D9932C]">{{ $restaurantApp?->earlyAccess ? $copy['downloads']['early_cta'] : $copy['downloads']['cta'] }}</a>
                </span>
            </div>
        </div>
    </section>

    {{-- Comparison --}}
    <section id="karsilastir" class="scroll-mt-36 px-5 py-[clamp(72px,8vw,112px)] sm:px-6">
        <div class="mx-auto flex max-w-[960px] flex-col gap-8">
            <div class="flex flex-col gap-3 text-center" data-animate="fadeInUp">
                <h2 class="font-display text-[clamp(32px,3.6vw,48px)] leading-[1.02] font-bold tracking-[-0.04em]">{{ $copy['compare']['title'] }}</h2>
                <p class="mx-auto max-w-[620px] text-[17px] text-[#4C514E]">{{ $copy['compare']['lead'] }}</p>
            </div>
            <div class="overflow-x-auto rounded-3xl border border-line bg-white" data-animate="fadeInUp" role="region" aria-label="{{ $copy['compare']['label'] }}" tabindex="0">
                <table class="w-full min-w-[520px] border-collapse text-[15px]">
                    <caption class="sr-only">{{ $copy['compare']['label'] }}</caption>
                    <thead class="bg-paper">
                        <tr>
                            <th scope="col" class="px-5 py-4 text-left font-semibold text-[#6B706D]">{{ $copy['compare']['feature'] }}</th>
                            <th scope="col" class="px-3 py-4 text-center font-extrabold">{{ $copy['compare']['qr'] }}</th>
                            <th scope="col" class="bg-forest-100 px-3 py-4 text-center font-extrabold text-forest-700">{{ $copy['compare']['app'] }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($copy['compare']['rows'] as [$feature, $inQr])
                            <tr class="border-t border-[#F3F2EE]">
                                <th scope="row" class="px-5 py-3 text-left font-medium">{{ $feature }}</th>
                                <td class="px-3 py-3 text-center">
                                    <x-ui.icon :name="$inQr ? 'check' : 'minus'" :stroke="2.4" @class(['mx-auto', 'text-forest-700' => $inQr, 'text-[#C9CDC6]' => ! $inQr]) />
                                    <span class="sr-only">{{ $inQr ? $copy['compare']['yes'] : $copy['compare']['no'] }}</span>
                                </td>
                                <td class="bg-[#F4F8F5] px-3 py-3 text-center">
                                    <x-ui.icon name="check" :stroke="2.4" class="mx-auto text-forest-700" />
                                    <span class="sr-only">{{ $copy['compare']['yes'] }}</span>
                                </td>
                            </tr>
                        @endforeach
                        @if ($withAppFrom)
                            <tr class="border-t border-line bg-paper">
                                <th scope="row" class="px-5 py-4 text-left font-bold">{{ $copy['compare']['price_row'] }}</th>
                                <td class="px-3 py-4 text-center font-display text-xl font-bold">{{ $cheapestPlan->monthly->format(omitZeroFraction: true) }}</td>
                                <td class="bg-forest-100 px-3 py-4 text-center font-display text-xl font-bold text-forest-700">{{ $withAppFrom->format(omitZeroFraction: true) }}</td>
                            </tr>
                        @endif
                    </tbody>
                </table>
            </div>
            @if ($withAppFrom)
                <p class="-mt-4 text-center text-sm text-muted">{{ __('marketing.pricing.vat_note') }}</p>
            @endif
            <div class="flex flex-wrap justify-center gap-3">
                <x-ui.button :href="MarketingUrl::to('pricing')" size="lg">{{ $copy['compare']['cta_pricing'] }}</x-ui.button>
                <x-ui.button :href="$demoUrl" variant="secondary" size="lg">{{ $copy['compare']['cta_demo'] }}</x-ui.button>
            </div>
        </div>
    </section>
@endsection
