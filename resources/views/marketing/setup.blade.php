@extends('layouts.marketing')

{{--
    Setup wizard (docs/architecture/setup-wizard.md). $wizard is the Alpine
    config (SetupController, amounts in minor units) or null without public
    plans; $onsite the on-site installation fee settings or null; the
    compatibility and "why us" sections are server-rendered for every visitor.
--}}

@php
    use App\Support\Money;
    use App\Support\MarketingUrl;

    $devices = __('marketing.setup.devices');
    $kitchenOptions = ['screen', 'printer', 'both', 'none'];
    $deviceIcons = [
        'pos_pc' => 'monitor', 'receipt_printer' => 'print', 'kitchen_display' => 'kitchen', 'kitchen_printer' => 'print',
        'waiter_phone' => 'phone', 'qr_stand' => 'qr', 'fiscal_pos' => 'card',
    ];
    $choice = 'flex cursor-pointer flex-col gap-1 rounded-[18px] border-2 p-4 text-left transition-colors focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-forest-700/20';
    $choiceOn = 'border-forest-700 bg-forest-100';
    $choiceOff = 'border-line bg-white hover:border-ink/30';
@endphp

@section('title', __('marketing.setup.meta_title'))
@section('description', __('marketing.setup.meta_description'))
@section('page', 'setup')

@section('content')
    <section class="px-5 pt-[clamp(56px,8vw,104px)] pb-[clamp(32px,4vw,56px)] text-center sm:px-6">
        <div class="mx-auto flex max-w-[780px] flex-col items-center gap-[22px]">
            <p class="text-[13px] font-semibold tracking-[0.12em] text-forest-700 uppercase">{{ __('marketing.setup.eyebrow') }}</p>
            <h1 class="font-display text-[clamp(40px,5.6vw,68px)] leading-none font-bold tracking-[-0.045em] text-balance">{{ __('marketing.setup.title') }}</h1>
            <p class="max-w-[620px] text-lg text-pretty text-[#4C514E]">{{ __('marketing.setup.lead') }}</p>
            <p class="inline-flex items-center gap-2 rounded-full bg-forest-100 px-4 py-2 text-sm font-semibold text-forest-900">
                <x-ui.icon name="check" :size="16" :stroke="2.4" />
                {{ __('marketing.setup.no_limit') }}
            </p>
        </div>
    </section>

    @if ($wizard)
        <section class="px-5 pb-[clamp(56px,7vw,96px)] sm:px-6">
            <noscript>
                <p class="mx-auto max-w-[760px] rounded-[18px] border border-line bg-white p-6 text-center">
                    {{ __('marketing.setup.noscript') }}
                    <a href="{{ MarketingUrl::to('pricing') }}" class="font-semibold text-forest-700">{{ __('marketing.nav.pricing') }}</a> ·
                    <a href="{{ MarketingUrl::to('contact') }}?subject=devices" class="font-semibold text-forest-700">{{ __('marketing.nav.contact') }}</a>
                </p>
            </noscript>

            <div class="mx-auto max-w-[960px] scroll-mt-24" x-cloak x-data="setupWizard(@js($wizard))" x-ref="top">
                {{-- Questions --}}
                <div class="flex flex-col gap-6 rounded-[28px] border border-line bg-white p-[clamp(24px,3.5vw,40px)]" x-show="! done">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <h2 class="font-display text-[clamp(24px,2.6vw,32px)] leading-tight font-bold tracking-[-0.03em]">
                            @foreach (__('marketing.setup.steps') as $key => $label)
                                <span x-show="current() === '{{ $key }}'">{{ $label }}</span>
                            @endforeach
                        </h2>
                        <p class="text-sm font-semibold text-muted" x-text="@js(__('marketing.setup.step_of', ['current' => '__C__', 'total' => '__T__'])).replace('__C__', step + 1).replace('__T__', steps().length)"></p>
                    </div>
                    <div class="h-1.5 overflow-hidden rounded-full bg-paper" aria-hidden="true">
                        <div class="h-full rounded-full bg-forest-700 transition-all" x-bind:style="`width: ${(step + 1) / steps().length * 100}%`"></div>
                    </div>

                    {{-- 1. Business --}}
                    <div class="flex flex-col gap-5" x-show="current() === 'business'">
                        @if ($restaurantApp)
                            <fieldset class="flex flex-col gap-3">
                                <legend class="mb-3 text-sm font-semibold">{{ __('marketing.setup.mode.label') }}</legend>
                                <div class="grid gap-3 sm:grid-cols-2">
                                    @foreach (['qr', 'app'] as $mode)
                                        <button type="button" role="radio" class="{{ $choice }}" x-bind:class="mode === '{{ $mode }}' ? '{{ $choiceOn }}' : '{{ $choiceOff }}'" x-bind:aria-checked="(mode === '{{ $mode }}').toString()" x-on:click="setMode('{{ $mode }}')">
                                            <span class="font-display text-lg font-bold">{{ __("marketing.setup.mode.{$mode}.title") }}</span>
                                            <span class="text-sm text-muted">{{ __("marketing.setup.mode.{$mode}.body") }}</span>
                                        </button>
                                    @endforeach
                                </div>
                            </fieldset>
                        @endif
                        <div class="flex flex-col divide-y divide-line border-y border-line">
                            <x-marketing.stepper model="branches" :min="1" :label="__('marketing.setup.branches')" />
                            <x-marketing.stepper model="tables" :min="0" :label="__('marketing.setup.tables')" :help="__('marketing.setup.tables_help')" />
                        </div>
                    </div>

                    {{-- 2. Team and kitchen (till mode) --}}
                    <div class="flex flex-col gap-5" x-show="current() === 'team'">
                        <div class="flex flex-col divide-y divide-line border-y border-line">
                            <x-marketing.stepper model="waiters" :min="0" :label="__('marketing.setup.waiters')" :help="__('marketing.setup.waiters_help')" />
                        </div>
                        <fieldset>
                            <legend class="mb-3 text-sm font-semibold">{{ __('marketing.setup.kitchen.label') }}</legend>
                            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                @foreach ($kitchenOptions as $option)
                                    <button type="button" role="radio" class="{{ $choice }} items-center text-center font-semibold" x-bind:class="kitchen === '{{ $option }}' ? '{{ $choiceOn }}' : '{{ $choiceOff }}'" x-bind:aria-checked="(kitchen === '{{ $option }}').toString()" x-on:click="kitchen = '{{ $option }}'">{{ __("marketing.setup.kitchen.{$option}") }}</button>
                                @endforeach
                            </div>
                        </fieldset>
                    </div>

                    {{-- 3. What they already have (till mode) --}}
                    <fieldset class="flex flex-col gap-3" x-show="current() === 'devices'">
                        <legend class="text-sm font-semibold">{{ __('marketing.setup.owned.label') }}</legend>
                        <p class="text-sm text-muted">{{ __('marketing.setup.owned.help') }}</p>
                        <template x-for="device in ownable()" x-bind:key="device.key">
                            <label class="flex cursor-pointer items-start gap-3 rounded-[16px] border border-line p-4 hover:border-ink/30">
                                <input type="checkbox" class="mt-1 size-5 accent-forest-700" x-model="owned[device.key]">
                                <span class="flex flex-col">
                                    <span class="font-semibold" x-text="config.text.devices[device.key]"></span>
                                    @foreach ($devices as $key => $device)
                                        <span class="text-sm text-muted" x-show="device.key === '{{ $key }}'">{{ $device['need'] }}</span>
                                    @endforeach
                                </span>
                            </label>
                        </template>
                    </fieldset>

                    {{-- 4. Installation --}}
                    <div class="flex flex-col gap-5" x-show="current() === 'install'">
                        @if ($onsite)
                            <fieldset>
                                <legend class="mb-3 text-sm font-semibold">{{ __('marketing.setup.onsite.label') }}</legend>
                                <div class="grid gap-3 sm:grid-cols-2">
                                    <button type="button" role="radio" class="{{ $choice }}" x-bind:class="! onsite ? '{{ $choiceOn }}' : '{{ $choiceOff }}'" x-bind:aria-checked="(! onsite).toString()" x-on:click="onsite = false">
                                        <span class="font-display text-lg font-bold">{{ __('marketing.setup.onsite.self') }}</span>
                                        <span class="text-sm text-muted">{{ __('marketing.setup.onsite.self_help') }}</span>
                                    </button>
                                    <button type="button" role="radio" class="{{ $choice }}" x-bind:class="onsite ? '{{ $choiceOn }}' : '{{ $choiceOff }}'" x-bind:aria-checked="onsite.toString()" x-on:click="onsite = true">
                                        <span class="font-display text-lg font-bold">{{ __('marketing.setup.onsite.visit') }}</span>
                                        <span class="text-sm text-muted">{{ __('marketing.setup.onsite.visit_help') }}</span>
                                    </button>
                                </div>
                            </fieldset>
                            <label class="flex flex-col gap-2" x-show="onsite">
                                <span class="text-sm font-semibold">{{ __('marketing.setup.onsite.province') }}</span>
                                <select x-model="province" class="h-12 rounded-input border border-line bg-paper px-3 text-[15px] focus:border-forest-700 focus:outline-none focus:ring-4 focus:ring-forest-700/15">
                                    <template x-for="name in config.provinces" x-bind:key="name">
                                        <option x-bind:value="name" x-text="name" x-bind:selected="name === province"></option>
                                    </template>
                                </select>
                                <span class="font-semibold text-forest-700" x-show="onsiteFee() !== null" x-text="onsiteFee() === 0 ? @js(__('marketing.setup.onsite.free')) : fmt(onsiteFee())"></span>
                            </label>
                        @else
                            <p class="text-muted">{{ __('marketing.setup.onsite.self_help') }}</p>
                        @endif
                    </div>

                    <div class="flex flex-wrap justify-between gap-3 border-t border-line pt-5">
                        <x-ui.button type="button" variant="secondary" x-show="step > 0" x-on:click="back()">
                            <x-ui.icon name="arrow-left" :size="18" :stroke="2.2" />{{ __('marketing.setup.back') }}
                        </x-ui.button>
                        <x-ui.button type="button" class="ml-auto" x-on:click="next()">
                            <span x-text="isLast() ? @js(__('marketing.setup.see_result')) : @js(__('marketing.setup.next'))">{{ __('marketing.setup.next') }}</span>
                            <x-ui.icon name="arrow-right" :size="18" :stroke="2.2" />
                        </x-ui.button>
                    </div>
                </div>

                {{-- Result --}}
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)]" x-show="done">
                    <div class="flex flex-col gap-4 rounded-[28px] border border-line bg-white p-[clamp(24px,3.5vw,40px)]">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <h2 class="font-display text-[clamp(24px,2.6vw,32px)] font-bold tracking-[-0.03em]">{{ __('marketing.setup.result.devices') }}</h2>
                            <button type="button" class="cursor-pointer text-sm font-semibold text-forest-700 hover:underline" x-on:click="back()">{{ __('marketing.setup.edit') }}</button>
                        </div>
                        <ul class="flex flex-col divide-y divide-line">
                            <template x-for="device in devices()" x-bind:key="device.key">
                                <li class="flex items-start justify-between gap-4 py-4">
                                    <div class="flex min-w-0 flex-col gap-1">
                                        <span class="font-semibold" x-text="config.text.devices[device.key]"></span>
                                        @foreach ($devices as $key => $device)
                                            <span class="text-sm text-muted" x-show="device.key === '{{ $key }}'">{{ $device['need'] }}</span>
                                        @endforeach
                                        <span class="text-sm font-semibold" x-bind:class="device.owned ? 'text-forest-700' : 'text-[#8A5A14]'" x-show="device.owned || ! device.available" x-text="device.owned ? @js(__('marketing.setup.result.have')) : @js(__('marketing.setup.result.supply'))"></span>
                                        <template x-if="! device.owned && device.available">
                                            <label class="mt-1 flex cursor-pointer items-start gap-3 rounded-[14px] border p-2.5" x-bind:class="device.want ? 'border-forest-700 bg-forest-100' : 'border-line'">
                                                <input type="checkbox" class="mt-0.5 size-5 shrink-0 accent-forest-700" x-bind:checked="device.want" x-on:change="toggleBuy(device.key)">
                                                <span class="flex min-w-0 flex-col text-sm">
                                                    <span class="font-semibold">{{ __('marketing.setup.result.buy') }}</span>
                                                    <span class="text-muted" x-show="device.want && coveredBy(device.key).length" x-text="coveredBy(device.key).map((p) => p.name).join(', ')"></span>
                                                    <span class="text-muted" x-show="! device.want">{{ __('marketing.setup.result.supply') }}</span>
                                                </span>
                                            </label>
                                        </template>
                                        <span class="flex flex-wrap gap-x-3" x-show="! device.owned && device.want && coveredBy(device.key).length">
                                            <template x-for="product in coveredBy(device.key)" x-bind:key="product.id">
                                                <button type="button" class="cursor-pointer text-sm font-semibold text-forest-700 hover:underline" x-on:click="details(product.id)" x-text="@js(__('marketing.setup.result.details', ['name' => '__N__'])).replace('__N__', product.name)"></button>
                                            </template>
                                        </span>
                                    </div>
                                    <span class="shrink-0 rounded-full bg-paper px-3 py-1 font-display font-bold tabular-nums" x-text="'× ' + device.qty"></span>
                                </li>
                            </template>
                            <li class="flex items-start justify-between gap-4 py-4" x-show="mode === 'app'">
                                <div class="flex min-w-0 flex-col gap-1">
                                    <span class="font-semibold">{{ $devices['fiscal_pos']['title'] }}</span>
                                    <span class="text-sm text-muted">{{ $devices['fiscal_pos']['need'] }}</span>
                                </div>
                                <span class="shrink-0 rounded-full bg-saffron-500/15 px-3 py-1 text-sm font-semibold text-[#6B4510]">{{ __('marketing.setup.result.required') }}</span>
                            </li>
                        </ul>
                    </div>

                    <div class="flex flex-col gap-5 rounded-[28px] bg-ink p-[clamp(24px,3.5vw,40px)] text-paper lg:sticky lg:top-24 lg:self-start">
                        <h2 class="font-display text-xl font-bold">{{ __('marketing.setup.result.title') }}</h2>
                        <template x-if="plan()">
                            <dl class="flex flex-col gap-2.5 text-[15px]">
                                <div class="flex justify-between gap-4">
                                    <dt>{{ __('marketing.setup.result.package') }}: <span class="font-semibold" x-text="plan().name"></span></dt>
                                    <dd class="tabular-nums" x-text="fmt(planCost(plan()))"></dd>
                                </div>
                                <div class="flex justify-between gap-4" x-show="withApp()">
                                    <dt>{{ __('marketing.setup.result.app') }} <span class="text-[#9AA09C]" x-text="'· ' + @js(__('marketing.setup.result.app_branches', ['count' => '__N__'])).replace('__N__', branches)"></span></dt>
                                    <dd class="tabular-nums" x-text="fmt(appCost() - extraWaiters() * (config.app?.rates.waiter ?? 0))"></dd>
                                </div>
                                <div class="flex justify-between gap-4" x-show="extraWaiters() > 0">
                                    <dt>{{ __('marketing.setup.result.extra_waiters') }} <span class="text-[#9AA09C]" x-text="'× ' + extraWaiters()"></span></dt>
                                    <dd class="tabular-nums" x-text="fmt(extraWaiters() * (config.app?.rates.waiter ?? 0))"></dd>
                                </div>
                                <div class="mt-2 flex flex-wrap items-baseline justify-between gap-2 border-t border-white/15 pt-4">
                                    <dt class="font-semibold">{{ __('marketing.setup.result.monthly') }}</dt>
                                    <dd class="font-display text-[36px] leading-none font-bold tracking-[-0.04em] tabular-nums" x-text="fmt(total())"></dd>
                                </div>
                                <p class="text-sm text-[#9AA09C]">{{ __('marketing.setup.result.monthly_note') }}</p>
                            </dl>
                        </template>
                        <p class="text-[#C9CDC8]" x-show="! plan()">{{ __('marketing.setup.result.no_plan') }}</p>

                        <div class="flex flex-col gap-2 border-t border-white/15 pt-4 text-[15px]" x-show="devicesTotal() > 0">
                            <h3 class="text-sm font-semibold text-[#C9CDC8]">{{ __('marketing.setup.result.products') }}</h3>
                            <ul class="flex flex-col gap-2.5">
                                <template x-for="line in purchases()" x-bind:key="line.product.id">
                                    <li class="flex items-start gap-3">
                                        <img x-show="line.product.image" x-bind:src="line.product.image" alt="" width="40" height="40" loading="lazy" class="size-10 shrink-0 rounded-lg bg-white/10 object-cover">
                                        <span class="flex min-w-0 flex-1 flex-col">
                                            <span><span class="tabular-nums" x-text="line.qty + ' × '"></span><button type="button" class="cursor-pointer text-start underline decoration-white/30 underline-offset-4 hover:text-saffron-500 hover:decoration-saffron-500" x-on:click="details(line.product.id)" x-bind:aria-label="@js(__('marketing.setup.result.details', ['name' => '__N__'])).replace('__N__', line.product.name)" x-text="line.product.name"></button></span>
                                            <span class="text-[13px] text-[#9AA09C]" x-show="line.product.contents" x-text="line.product.contents"></span>
                                            <span class="text-[13px] text-saffron-500" x-show="line.product.availability" x-text="line.product.availability"></span>
                                        </span>
                                        <span class="shrink-0 tabular-nums" x-text="fmt(line.qty * line.product.price)"></span>
                                    </li>
                                </template>
                            </ul>
                            <p class="flex justify-between gap-4 border-t border-white/10 pt-2 font-semibold">
                                <span>{{ __('marketing.setup.result.devices_total') }}</span>
                                <span class="tabular-nums" x-text="fmt(devicesTotal())"></span>
                            </p>
                            <p class="text-sm text-[#9AA09C]">{{ __('marketing.setup.result.devices_note') }}</p>
                        </div>

                        @if ($onsite)
                            <div class="flex flex-col gap-1 border-t border-white/15 pt-4 text-[15px]" x-show="onsiteFee() !== null">
                                <p class="flex justify-between gap-4">
                                    <span>{{ __('marketing.setup.result.onsite') }} · <span x-text="province"></span></span>
                                    <span class="tabular-nums" x-text="onsiteFee() === 0 ? @js(__('marketing.setup.onsite.free')) : fmt(onsiteFee())"></span>
                                </p>
                                <p class="text-sm text-[#9AA09C]" x-show="branches > 1">{{ __('marketing.setup.result.onsite_multi') }}</p>
                            </div>
                        @endif

                        <div class="flex flex-col gap-2.5">
                            @if ($account === null)
                                <a href="{{ route('register') }}" x-show="plan()" x-bind:href="registerUrl()" class="inline-flex min-h-[52px] items-center justify-center gap-2 rounded-input bg-saffron-500 px-4 font-semibold text-ink no-underline hover:bg-[#D9932C] hover:text-ink focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-saffron-500/40" x-text="bought().length ? @js(__('marketing.setup.result.cta_start_devices')) : @js(__('marketing.setup.result.cta_start'))">{{ __('marketing.setup.result.cta_start') }}</a>
                            @elseif ($account === 'owner')
                                {{-- Signed-in owner: the devices go to their own shop cart (confirmed there), no second registration. --}}
                                <a href="{{ $wizard['urls']['shop'] }}" x-show="bought().length" x-bind:href="shopUrl()" class="inline-flex min-h-[52px] items-center justify-center gap-2 rounded-input bg-saffron-500 px-4 font-semibold text-ink no-underline hover:bg-[#D9932C] hover:text-ink focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-saffron-500/40">{{ __('marketing.setup.result.cta_shop') }}</a>
                            @else
                                <p class="rounded-input bg-white/10 p-3 text-sm text-[#C9CDC8]">{{ __('marketing.setup.result.signed_in') }}</p>
                            @endif
                            <a href="{{ MarketingUrl::to('contact') }}?subject=devices" x-bind:href="quoteUrl()" class="inline-flex min-h-[52px] items-center justify-center gap-2 rounded-input border border-white/20 px-4 font-semibold text-paper no-underline hover:border-saffron-500 hover:text-saffron-500">{{ __('marketing.setup.result.cta_quote') }}</a>
                            @if ($shopOpen)
                                <a href="{{ MarketingUrl::to('stands') }}" class="text-center text-sm font-semibold text-[#C9CDC8] hover:text-saffron-500">{{ __('marketing.setup.result.cta_stands') }}</a>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </section>

        {{-- Product details (server-rendered; the description is ShopProduct::descriptionHtml(), raw HTML stripped). --}}
        @foreach ($detailProducts as $product)
            <dialog id="setup-product-{{ $product->public_id }}" aria-labelledby="setup-product-{{ $product->public_id }}-title"
                class="m-auto w-[min(640px,calc(100%-2rem))] max-h-[calc(100dvh-2rem)] overflow-y-auto rounded-[24px] bg-white p-0 text-ink shadow-xl backdrop:bg-ink/60"
                x-data x-on:click.self="$el.close()">
                <x-marketing.product-gallery :images="$product->imageUrls()" :alt="$product->translate()?->name ?? ''" fit="contain" />
                <div class="flex flex-col gap-4 p-[clamp(20px,3vw,32px)]">
                    <div class="flex items-start justify-between gap-4">
                        <h2 id="setup-product-{{ $product->public_id }}-title" class="font-display text-2xl font-bold tracking-[-0.02em]">{{ $product->translate()?->name }}</h2>
                        <form method="dialog">
                            <button class="grid size-10 shrink-0 cursor-pointer place-items-center rounded-full border border-line hover:bg-paper" aria-label="{{ __('shop.actions.close') }}">
                                <x-ui.icon name="close" :size="18" />
                            </button>
                        </form>
                    </div>
                    <p class="flex flex-wrap items-baseline justify-between gap-2">
                        <span class="font-display text-2xl font-bold">{{ $product->price()->format(omitZeroFraction: true) }} <span class="font-sans text-sm font-normal text-muted">{{ __('shop.per_unit') }}</span></span>
                        @if ($availability = $product->availabilityText())
                            <span class="text-sm font-semibold text-[#8A5A14]">{{ $availability }}</span>
                        @endif
                    </p>
                    @if ($contents = $product->contentsText())
                        <p class="text-[15px]"><span class="font-semibold">{{ __('shop.bundle_contents') }}:</span> {{ $contents }}</p>
                    @endif
                    @if ($description = $product->descriptionHtml())
                        <div class="space-y-3 text-[15px] leading-relaxed text-muted [&_a]:text-forest-700 [&_a]:underline [&_ol]:list-decimal [&_ol]:pl-5 [&_strong]:font-semibold [&_strong]:text-ink [&_ul]:list-disc [&_ul]:pl-5">{{ $description }}</div>
                    @endif
                    <p class="text-sm text-muted">{{ __('marketing.setup.result.details_note') }}</p>
                </div>
            </dialog>
        @endforeach
    @endif

    {{-- Compatibility (server-rendered) --}}
    <section id="uyumluluk" class="scroll-mt-20 border-y border-line bg-white px-5 py-[clamp(56px,7vw,96px)] sm:px-6">
        <div class="mx-auto flex max-w-[1200px] flex-col gap-10">
            <div class="flex max-w-[720px] flex-col gap-4">
                <p class="text-[13px] font-semibold tracking-[0.12em] text-forest-700 uppercase">{{ __('marketing.setup.compat.eyebrow') }}</p>
                <h2 class="font-display text-[clamp(30px,3.6vw,46px)] leading-[1.05] font-bold tracking-[-0.04em] text-balance">{{ __('marketing.setup.compat.title') }}</h2>
                <p class="text-lg text-[#4C514E]">{{ __('marketing.setup.compat.lead') }}</p>
            </div>
            <ul class="grid grid-cols-[repeat(auto-fill,minmax(min(260px,100%),1fr))] gap-5">
                @foreach ($devices as $key => $device)
                    <li @class(['flex flex-col gap-3 rounded-[22px] border p-6', 'border-saffron-500/50 bg-saffron-500/10' => $key === 'fiscal_pos', 'border-line bg-paper' => $key !== 'fiscal_pos'])>
                        <span class="inline-flex size-11 items-center justify-center rounded-[14px] bg-white text-forest-700"><x-ui.icon :name="$deviceIcons[$key]" :size="22" /></span>
                        <h3 class="font-display text-lg font-bold">{{ $device['title'] }}</h3>
                        <p class="text-[15px] text-muted">{{ $device['need'] }}</p>
                    </li>
                @endforeach
                <li class="flex flex-col gap-3 rounded-[22px] border border-line bg-paper p-6">
                    <span class="inline-flex size-11 items-center justify-center rounded-[14px] bg-white text-forest-700"><x-ui.icon name="wifi-off" :size="22" /></span>
                    <h3 class="font-display text-lg font-bold">{{ __('marketing.setup.compat.internet.title') }}</h3>
                    <p class="text-[15px] text-muted">{{ __('marketing.setup.compat.internet.need') }}</p>
                </li>
            </ul>
        </div>
    </section>

    {{-- Why buy from us --}}
    <section class="px-5 py-[clamp(56px,7vw,96px)] sm:px-6">
        <div class="mx-auto flex max-w-[1200px] flex-col gap-10">
            <div class="flex max-w-[720px] flex-col gap-4">
                <h2 class="font-display text-[clamp(28px,3.2vw,40px)] leading-[1.1] font-bold tracking-[-0.035em] text-balance">{{ __('marketing.setup.why.title') }}</h2>
                <p class="text-lg text-[#4C514E]">{{ __('marketing.setup.why.lead') }}</p>
            </div>
            <ul class="grid grid-cols-[repeat(auto-fill,minmax(min(240px,100%),1fr))] gap-5">
                @foreach (__('marketing.setup.why.items') as $item)
                    <li class="flex flex-col gap-3">
                        <span class="inline-flex size-11 items-center justify-center rounded-[14px] bg-forest-100 text-forest-700"><x-ui.icon :name="$item['icon']" :size="22" /></span>
                        <h3 class="font-display text-lg font-bold">{{ $item['title'] }}</h3>
                        <p class="text-[15px] text-muted">{{ $item['body'] }}</p>
                    </li>
                @endforeach
            </ul>

            @if ($onsite)
                <div class="flex flex-col gap-2 rounded-[22px] bg-forest-100 p-6 text-forest-900">
                    <h3 class="font-display text-lg font-bold">{{ __('marketing.setup.onsite_info.title') }}</h3>
                    <p>
                        {{ $onsite['homeAmount'] === 0
                            ? __('marketing.setup.onsite_info.home_free', ['province' => $onsite['home']])
                            : __('marketing.setup.onsite_info.home_paid', ['province' => $onsite['home'], 'amount' => Money::fromMinor($onsite['homeAmount'])->format(omitZeroFraction: true)]) }}
                        {{ __('marketing.setup.onsite_info.other', ['amount' => Money::fromMinor($onsite['amount'])->format(omitZeroFraction: true)]) }}
                    </p>
                </div>
            @endif
        </div>
    </section>
@endsection
