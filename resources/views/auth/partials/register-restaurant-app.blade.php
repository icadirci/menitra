{{--
    Restaurant app add-on on the sign-up form (product step). Needs $restaurantApp
    (RestaurantAppOffer), $appSelection (from ?app=1&branches=…, or null) and
    $appMaxBranches (the plan's max_locations, null = unlimited). Only
    quantities are submitted (restaurant_app[...]); the amounts shown are a
    preview and the server prices the choice again at checkout. Works
    without JavaScript (plain checkbox and number fields).
--}}
@php
    $old = old('restaurant_app');
    $initial = is_array($old)
        ? [
            'enabled' => filter_var($old['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'branches' => is_numeric($old['branches'] ?? null) ? (int) $old['branches'] : 1,
            'pos' => is_numeric($old['pos'] ?? null) ? (int) $old['pos'] : 0,
            'waiter' => is_numeric($old['waiter'] ?? null) ? (int) $old['waiter'] : 0,
            'kitchen' => is_numeric($old['kitchen'] ?? null) ? (int) $old['kitchen'] : 0,
        ]
        : [
            'enabled' => $appSelection !== null,
            'branches' => $appSelection?->branches ?? 1,
            'pos' => $appSelection?->extraPos ?? 0,
            'waiter' => $appSelection?->extraWaiter ?? 0,
            'kitchen' => $appSelection?->extraKitchen ?? 0,
        ];
    $maxBranches = min($appMaxBranches ?? 50, 50);
    $fields = [
        ['key' => 'branches', 'min' => 1, 'max' => $maxBranches, 'label' => __('restaurant_app.register.branches'), 'help' => $restaurantApp->hasBranchDiscount()
            ? __('marketing.app_offer.branches_help_discount', ['price' => $restaurantApp->monthly->format(omitZeroFraction: true), 'additional' => $restaurantApp->additionalBranch->format(omitZeroFraction: true)])
            : __('marketing.app_offer.branches_help', ['price' => $restaurantApp->monthly->format(omitZeroFraction: true)])],
        ['key' => 'pos', 'min' => 0, 'max' => 50, 'label' => __('restaurant_app.register.extra_pos'), 'help' => __('marketing.app_offer.extra_pos_help', ['price' => $restaurantApp->extraPos->format(omitZeroFraction: true)])],
        ['key' => 'waiter', 'min' => 0, 'max' => 50, 'label' => __('restaurant_app.register.extra_waiter'), 'help' => __('marketing.app_offer.extra_waiter_help', ['price' => $restaurantApp->extraWaiter->format(omitZeroFraction: true)])],
        ['key' => 'kitchen', 'min' => 0, 'max' => 50, 'label' => __('restaurant_app.register.extra_kitchen'), 'help' => __('marketing.app_offer.extra_kitchen_help', ['price' => $restaurantApp->extraKitchen->format(omitZeroFraction: true)])],
    ];
@endphp
<fieldset
    class="flex flex-col gap-3 rounded-input border border-line-strong px-4 py-4 has-[:checked]:border-forest-700"
    x-data="{
        enabled: @js($initial['enabled']),
        branches: @js(max(1, min($initial['branches'], $maxBranches))),
        pos: @js(max(0, min($initial['pos'], 50))),
        waiter: @js(max(0, min($initial['waiter'], 50))),
        kitchen: @js(max(0, min($initial['kitchen'], 50))),
        rates: @js($restaurantApp->calculatorAmounts()),
        currency: @js($restaurantApp->monthly->currency),
        locale: @js(str_replace('_', '-', app()->getLocale())),
        monthly() { return this.rates.monthly + (this.branches - 1) * this.rates.additional + this.pos * this.rates.pos + this.waiter * this.rates.waiter + this.kitchen * this.rates.kitchen },
        fmt(minor) { return new Intl.NumberFormat(this.locale, { style: 'currency', currency: this.currency, minimumFractionDigits: minor % 100 ? 2 : 0, maximumFractionDigits: 2 }).format(minor / 100) },
        step(key, delta, min, max) { this[key] = Math.min(max, Math.max(min, Number(this[key]) + delta)) },
    }"
>
    <legend class="mb-1 flex flex-wrap items-center gap-2 text-[15px] font-semibold text-ink">
        {{ __('restaurant_app.register.title') }}
        @if ($restaurantApp->earlyAccess)
            <span class="rounded-full bg-saffron-500 px-2 py-0.5 text-[11px] font-bold text-ink">{{ __('marketing.early_access') }}</span>
        @endif
    </legend>

    <label class="flex cursor-pointer items-start gap-3">
        <input type="hidden" name="restaurant_app[enabled]" value="0">
        <input type="checkbox" name="restaurant_app[enabled]" value="1" class="mt-1 size-4 shrink-0 accent-forest-700" x-model="enabled" @checked($initial['enabled'])>
        <span class="flex flex-col gap-0.5">
            <span class="text-[15px] font-semibold text-ink">{{ __('restaurant_app.register.add') }}</span>
            <span class="text-[13px] text-muted">{{ __('restaurant_app.register.add_help', ['pos' => $restaurantApp->includedPos, 'waiters' => $restaurantApp->includedWaiters, 'kitchen' => $restaurantApp->includedKitchen]) }}</span>
        </span>
    </label>

    <div class="flex flex-col gap-3" x-show="enabled">
        <ul class="flex flex-col divide-y divide-line border-y border-line">
            @foreach ($fields as $field)
                <li class="flex flex-wrap items-center justify-between gap-3 py-3">
                    <label for="app-{{ $field['key'] }}" class="flex min-w-0 flex-col">
                        <span class="text-[15px] font-semibold text-ink">{{ $field['label'] }}</span>
                        <span class="text-[13px] text-muted">{{ $field['help'] }}</span>
                    </label>
                    <div class="flex items-center gap-1">
                        <button
                            type="button"
                            class="hidden size-9 cursor-pointer items-center justify-center rounded-full border border-line-strong text-ink hover:bg-paper disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-forest-700/20"
                            x-bind:class="'!inline-flex'"
                            aria-label="{{ __('marketing.app_offer.decrease', ['item' => $field['label']]) }}"
                            x-bind:disabled="{{ $field['key'] }} <= {{ $field['min'] }}"
                            x-on:click="step('{{ $field['key'] }}', -1, {{ $field['min'] }}, {{ $field['max'] }})"
                        ><x-ui.icon name="minus" :size="14" :stroke="2.4" /></button>
                        <input
                            id="app-{{ $field['key'] }}"
                            type="number"
                            inputmode="numeric"
                            name="restaurant_app[{{ $field['key'] }}]"
                            value="{{ $initial[$field['key']] }}"
                            min="{{ $field['min'] }}"
                            max="{{ $field['max'] }}"
                            x-model.number="{{ $field['key'] }}"
                            class="h-10 w-16 rounded-input border border-line-strong px-2 text-center text-[15px] tabular-nums"
                        >
                        <button
                            type="button"
                            class="hidden size-9 cursor-pointer items-center justify-center rounded-full border border-line-strong text-ink hover:bg-paper disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-forest-700/20"
                            x-bind:class="'!inline-flex'"
                            aria-label="{{ __('marketing.app_offer.increase', ['item' => $field['label']]) }}"
                            x-bind:disabled="{{ $field['key'] }} >= {{ $field['max'] }}"
                            x-on:click="step('{{ $field['key'] }}', 1, {{ $field['min'] }}, {{ $field['max'] }})"
                        ><x-ui.icon name="plus" :size="14" :stroke="2.4" /></button>
                    </div>
                    @error('restaurant_app.'.$field['key'])
                        <p class="w-full text-[13px] text-[#B42318]">{{ $message }}</p>
                    @enderror
                </li>
            @endforeach
        </ul>
        @if ($appMaxBranches === 1)
            <p class="text-[13px] text-muted">{{ __('restaurant_app.register.single_branch') }}</p>
        @endif
        <p class="flex flex-wrap items-baseline justify-between gap-2 text-[15px]" x-cloak>
            <span class="font-semibold text-ink">{{ __('restaurant_app.register.monthly') }}</span>
            <span class="font-display text-xl font-bold tabular-nums" x-text="fmt(monthly())"></span>
        </p>
        <p class="rounded-input bg-forest-100/40 px-3 py-2 text-[13px] text-forest-900">{{ __('restaurant_app.register.trial_note') }}</p>
    </div>
</fieldset>
