{{--
    +/- number input bound to an Alpine property of the surrounding scope,
    which provides change(key, delta, min). Range min..50.
--}}
@props(['model', 'label', 'help' => null, 'min' => 0])

<div {{ $attributes->class('flex flex-wrap items-center justify-between gap-3 py-4') }}>
    <div class="flex min-w-0 flex-col">
        <span class="font-semibold" id="stepper-{{ $model }}">{{ $label }}</span>
        @if ($help)
            <span class="text-sm text-muted">{{ $help }}</span>
        @endif
    </div>
    <div class="flex items-center gap-1 rounded-full border border-line bg-paper p-1" role="group" aria-labelledby="stepper-{{ $model }}">
        <button
            type="button"
            class="inline-flex size-10 cursor-pointer items-center justify-center rounded-full text-ink hover:bg-white disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-forest-700/20"
            aria-label="{{ __('marketing.setup.decrease', ['item' => $label]) }}"
            x-bind:disabled="{{ $model }} <= {{ $min }}"
            x-on:click="change('{{ $model }}', -1, {{ $min }})"
        ><x-ui.icon name="minus" :size="16" :stroke="2.4" /></button>
        <output class="w-9 text-center font-display text-lg font-bold tabular-nums" aria-live="polite" x-text="{{ $model }}"></output>
        <button
            type="button"
            class="inline-flex size-10 cursor-pointer items-center justify-center rounded-full text-ink hover:bg-white disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-forest-700/20"
            aria-label="{{ __('marketing.setup.increase', ['item' => $label]) }}"
            x-bind:disabled="{{ $model }} >= 50"
            x-on:click="change('{{ $model }}', 1, {{ $min }})"
        ><x-ui.icon name="plus" :size="16" :stroke="2.4" /></button>
    </div>
</div>
