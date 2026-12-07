{{--
    Restaurant app promo + price calculator on the pricing page. Needs $plans,
    $restaurantApp (RestaurantAppOffer) and $calculator (PricingController) and
    runs inside the page's x-data scope (yearly, app) and uses its $hasYearly. Display only: amounts are
    in minor units; "start" carries the chosen quantities (never amounts) to /register, and the server
    prices them again (BillingCalculator).
--}}
@php
    use App\Support\MarketingUrl;

    $included = [
        'pos' => $restaurantApp->includedPos,
        'waiters' => $restaurantApp->includedWaiters,
        'kitchen' => $restaurantApp->includedKitchen,
    ];
    $steppers = [
        ['key' => 'branches', 'min' => 1, 'label' => __('marketing.app_offer.branches'), 'help' => $restaurantApp->hasBranchDiscount()
            ? __('marketing.app_offer.branches_help_discount', ['price' => $restaurantApp->monthly->format(omitZeroFraction: true), 'additional' => $restaurantApp->additionalBranch->format(omitZeroFraction: true)])
            : __('marketing.app_offer.branches_help', ['price' => $restaurantApp->monthly->format(omitZeroFraction: true)])],
        ['key' => 'pos', 'min' => 0, 'label' => __('marketing.app_offer.extra_pos'), 'help' => __('marketing.app_offer.extra_pos_help', ['price' => $restaurantApp->extraPos->format(omitZeroFraction: true)])],
        ['key' => 'waiter', 'min' => 0, 'label' => __('marketing.app_offer.extra_waiter'), 'help' => __('marketing.app_offer.extra_waiter_help', ['price' => $restaurantApp->extraWaiter->format(omitZeroFraction: true)])],
        ['key' => 'kitchen', 'min' => 0, 'label' => __('marketing.app_offer.extra_kitchen'), 'help' => __('marketing.app_offer.extra_kitchen_help', ['price' => $restaurantApp->extraKitchen->format(omitZeroFraction: true)])],
    ];
    $extraLines = [
        'pos' => __('marketing.app_offer.line_pos'),
        'waiter' => __('marketing.app_offer.line_waiter'),
        'kitchen' => __('marketing.app_offer.line_kitchen'),
    ];
    $demoUrl = MarketingUrl::to('contact').'?subject=demo';
@endphp

{{-- Promo band --}}
<section class="px-5 pb-[clamp(40px,5vw,64px)] sm:px-6">
    <div class="relative mx-auto flex max-w-[1200px] flex-wrap items-center gap-x-12 gap-y-6 overflow-hidden rounded-[28px] bg-ink p-[clamp(28px,4vw,48px)] text-paper" data-animate="fadeInUp">
        <span aria-hidden="true" class="pointer-events-none absolute -top-24 -right-16 size-72 rounded-full bg-saffron-500/20 blur-3xl"></span>
        <div class="relative flex min-w-0 flex-[2_1_480px] flex-col gap-3">
            <p class="flex flex-wrap items-center gap-2 text-[13px] font-semibold tracking-[0.1em] text-saffron-500 uppercase">
                {{ __('marketing.app_offer.promo_eyebrow') }}
                @if ($restaurantApp->earlyAccess)
                    <span class="rounded-full bg-saffron-500 px-2 py-0.5 text-[11px] font-bold tracking-normal text-ink normal-case">{{ __('marketing.early_access') }}</span>
                @endif
            </p>
            <h2 class="font-display text-[clamp(26px,3vw,38px)] leading-[1.1] font-bold tracking-[-0.03em] text-balance">{{ __('marketing.app_offer.promo_title') }}</h2>
            <p class="text-[#C9CDC8]">{{ __('marketing.app_offer.promo_lead', ['price' => $restaurantApp->monthly->format(omitZeroFraction: true), ...$included]) }}</p>
        </div>
        <a
            href="#hesapla"
            class="relative inline-flex min-h-[54px] items-center gap-2 rounded-input bg-saffron-500 px-6 font-semibold text-ink no-underline shadow-[0_14px_30px_-14px_rgb(231_163_62/0.9)] hover:bg-[#D9932C] hover:text-ink focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-saffron-500/40"
            x-on:click="app = true"
        >
            {{ __('marketing.app_offer.promo_cta') }}
            <x-ui.icon name="arrow-right" :size="18" :stroke="2.2" />
        </a>
    </div>
</section>

{{-- Calculator (needs JavaScript; hidden until Alpine starts) --}}
<section id="hesapla" class="scroll-mt-24 px-5 pb-[clamp(56px,7vw,96px)] sm:px-6" x-cloak>
    <div
        class="mx-auto grid max-w-[1200px] grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)]"
        x-data="{
            plans: @js($calculator['plans']),
            rates: @js($calculator['rates']),
            currency: @js($calculator['currency']),
            locale: @js(str_replace('_', '-', app()->getLocale())),
            code: @js($calculator['defaultPlan']),
            branches: 1,
            pos: 0,
            waiter: 0,
            kitchen: 0,
            plan() { return this.plans.find((p) => p.code === this.code) ?? this.plans[0] },
            extraBranches() { const p = this.plan(); return p.extraMonthly === null ? 0 : Math.max(0, this.branches - p.included) },
            planBase(y) { const p = this.plan(); return y ? p.yearly : p.monthly },
            branchCost(y) { const p = this.plan(); return this.extraBranches() * ((y ? p.extraYearly : p.extraMonthly) ?? 0) },
            period(y, monthly) { return y ? monthly * this.rates.yearlyMonths : monthly },
            appCost(y) { return this.period(y, this.rates.monthly + (this.branches - 1) * this.rates.additional) },
            registerUrl() { return @js(route('register')) + '?' + new URLSearchParams({ plan: this.code, app: '1', branches: Math.min(this.branches, this.plan().maxLocations ?? 50), pos: this.pos, waiter: this.waiter, kitchen: this.kitchen }) },
            extraCost(y, key) { return this.period(y, this[key] * this.rates[key]) },
            total(y) { return this.planBase(y) + this.branchCost(y) + this.appCost(y) + ['pos', 'waiter', 'kitchen'].reduce((sum, key) => sum + this.extraCost(y, key), 0) },
            perMonth(y) { return y ? Math.round(this.total(y) / 12) : this.total(y) },
            overLimit() { const max = this.plan().maxLocations; return max !== null && this.branches > max },
            fmt(minor) { return new Intl.NumberFormat(this.locale, { style: 'currency', currency: this.currency, minimumFractionDigits: minor % 100 ? 2 : 0, maximumFractionDigits: 2 }).format(minor / 100) },
            step(key, delta, min) { this[key] = Math.min(50, Math.max(min, this[key] + delta)) },
        }"
    >
        {{-- Inputs --}}
        <div class="flex flex-col gap-6 rounded-[28px] border border-line bg-white p-[clamp(24px,3.5vw,40px)]">
            <div class="flex flex-col gap-2">
                <h2 class="font-display text-[clamp(26px,3vw,36px)] leading-tight font-bold tracking-[-0.03em]">{{ __('marketing.app_offer.calc_title') }}</h2>
                <p class="text-[15px] text-muted">{{ __('marketing.app_offer.calc_lead', $included) }}</p>
            </div>

            <label class="flex flex-col gap-2">
                <span class="text-sm font-semibold">{{ __('marketing.app_offer.calc_plan') }}</span>
                <select x-model="code" class="h-12 rounded-input border border-line bg-paper px-3 text-[15px] focus:border-forest-700 focus:outline-none focus:ring-4 focus:ring-forest-700/15">
                    @foreach ($plans as $plan)
                        <option value="{{ $plan->code }}">{{ $plan->name }}</option>
                    @endforeach
                </select>
            </label>

            <ul class="flex flex-col divide-y divide-line border-y border-line">
                @foreach ($steppers as $stepper)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-4">
                        <div class="flex min-w-0 flex-col">
                            <span class="font-semibold" id="calc-{{ $stepper['key'] }}">{{ $stepper['label'] }}</span>
                            <span class="text-sm text-muted">{{ $stepper['help'] }}</span>
                        </div>
                        <div class="flex items-center gap-1 rounded-full border border-line bg-paper p-1" role="group" aria-labelledby="calc-{{ $stepper['key'] }}">
                            <button
                                type="button"
                                class="inline-flex size-10 cursor-pointer items-center justify-center rounded-full text-ink hover:bg-white disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-forest-700/20"
                                aria-label="{{ __('marketing.app_offer.decrease', ['item' => $stepper['label']]) }}"
                                x-bind:disabled="{{ $stepper['key'] }} <= {{ $stepper['min'] }}"
                                x-on:click="step('{{ $stepper['key'] }}', -1, {{ $stepper['min'] }})"
                            ><x-ui.icon name="minus" :size="16" :stroke="2.4" /></button>
                            <output class="w-9 text-center font-display text-lg font-bold tabular-nums" aria-live="polite" x-text="{{ $stepper['key'] }}">{{ $stepper['min'] }}</output>
                            <button
                                type="button"
                                class="inline-flex size-10 cursor-pointer items-center justify-center rounded-full text-ink hover:bg-white disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-forest-700/20"
                                aria-label="{{ __('marketing.app_offer.increase', ['item' => $stepper['label']]) }}"
                                x-bind:disabled="{{ $stepper['key'] }} >= 50"
                                x-on:click="step('{{ $stepper['key'] }}', 1, {{ $stepper['min'] }})"
                            ><x-ui.icon name="plus" :size="16" :stroke="2.4" /></button>
                        </div>
                    </li>
                @endforeach
            </ul>

            <p class="rounded-[14px] bg-saffron-500/15 px-4 py-3 text-sm font-medium text-[#6B4510]" role="status" x-show="overLimit()">
                <span x-show="plan().maxLocations === 1">{{ __('marketing.app_offer.single_branch_warning') }}</span>
                <span x-show="plan().maxLocations !== 1" x-text="@js(__('marketing.app_offer.branch_limit_warning', ['count' => '__COUNT__'])).replace('__COUNT__', plan().maxLocations)"></span>
            </p>
        </div>

        {{-- Summary --}}
        <div class="flex flex-col gap-5 rounded-[28px] bg-ink p-[clamp(24px,3.5vw,40px)] text-paper lg:sticky lg:top-24 lg:self-start">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h3 class="font-display text-xl font-bold">{{ __('marketing.app_offer.summary') }}</h3>
                @if ($hasYearly)
                <div class="inline-flex rounded-full bg-white/10 p-1 text-sm font-semibold" role="radiogroup" aria-label="{{ __('marketing.pricing_page.billing_label') }}">
                    <button type="button" role="radio" class="cursor-pointer rounded-full px-3 py-1.5" x-bind:class="yearly ? 'text-[#C9CDC8]' : 'bg-paper text-ink'" x-bind:aria-checked="(! yearly).toString()" x-on:click="yearly = false">{{ __('marketing.pricing_page.monthly') }}</button>
                    <button type="button" role="radio" class="cursor-pointer rounded-full px-3 py-1.5" x-bind:class="yearly ? 'bg-paper text-ink' : 'text-[#C9CDC8]'" x-bind:aria-checked="yearly.toString()" x-on:click="yearly = true">{{ __('marketing.pricing_page.yearly') }}</button>
                </div>
                @endif
            </div>
            <p class="-mt-2 text-sm text-[#9AA09C]" x-text="yearly ? @js(__('marketing.app_offer.summary_yearly')) : @js(__('marketing.app_offer.summary_monthly'))"></p>

            <dl class="flex flex-col gap-2.5 text-[15px]">
                <div class="flex justify-between gap-4">
                    <dt>{{ __('marketing.app_offer.line_plan') }}<span x-text="plan().name"></span></dt>
                    <dd class="tabular-nums" x-text="fmt(planBase(yearly))"></dd>
                </div>
                <div class="flex justify-between gap-4" x-show="extraBranches() > 0">
                    <dt>{{ __('marketing.app_offer.line_extra_branches') }}<span x-text="extraBranches()"></span></dt>
                    <dd class="tabular-nums" x-text="fmt(branchCost(yearly))"></dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt>{{ __('marketing.app_offer.line_app') }}<span x-text="branches"></span></dt>
                    <dd class="tabular-nums" x-text="fmt(appCost(yearly))"></dd>
                </div>
                @foreach ($extraLines as $key => $label)
                    <div class="flex justify-between gap-4" x-show="{{ $key }} > 0">
                        <dt>{{ $label }}<span x-text="{{ $key }}"></span></dt>
                        <dd class="tabular-nums" x-text="fmt(extraCost(yearly, '{{ $key }}'))"></dd>
                    </div>
                @endforeach
            </dl>

            <div class="flex flex-col gap-1 border-t border-white/15 pt-4">
                <p class="flex flex-wrap items-baseline justify-between gap-2">
                    <span class="font-semibold">{{ __('marketing.app_offer.total') }}</span>
                    <span class="font-display text-[40px] leading-none font-bold tracking-[-0.04em] tabular-nums" x-text="fmt(perMonth(yearly))"></span>
                </p>
                <p class="text-sm text-[#9AA09C]" x-show="! yearly">{{ __('marketing.app_offer.total_note_monthly') }}</p>
                <p class="text-sm text-[#9AA09C]" x-show="yearly">{{ __('marketing.app_offer.total_note_yearly') }}<span class="font-semibold text-paper" x-text="fmt(total(true))"></span></p>
            </div>

            <div class="flex flex-col gap-2.5">
                <a
                    href="{{ route('register') }}"
                    x-bind:href="registerUrl()"
                    class="inline-flex min-h-[52px] items-center justify-center gap-2 rounded-input bg-saffron-500 px-4 font-semibold text-ink no-underline hover:bg-[#D9932C] hover:text-ink focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-saffron-500/40"
                >{{ __('marketing.app_offer.cta_start') }}</a>
                <a href="{{ $demoUrl }}" class="inline-flex min-h-[52px] items-center justify-center gap-2 rounded-input border border-white/20 px-4 font-semibold text-paper no-underline hover:border-saffron-500 hover:text-saffron-500">{{ __('marketing.app_offer.cta_talk') }}</a>
            </div>

            @if ($restaurantApp->earlyAccess)
                <p class="text-[13px] text-[#9AA09C]">{{ __('marketing.app_offer.early_note') }}</p>
            @endif
        </div>
    </div>
</section>
