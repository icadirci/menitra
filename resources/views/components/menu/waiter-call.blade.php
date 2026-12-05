{{--
    "Waiter" button of table QR menus, shared by every theme and page (layout).
    Rendered on every menu page but shown only by menu.js (waiterCall) when the
    browser holds a valid table token from a table QR scan (#t=… in the QR
    redirect, docs/architecture/notifications.md). The page HTML is the same
    for every guest, so it stays cacheable. No tenant data here.
--}}
@php
    $text = [
        'sent_waiter' => __('menu.waiter_call.sent_waiter'),
        'sent_bill' => __('menu.waiter_call.sent_bill'),
        'expired' => __('menu.waiter_call.expired'),
        'throttled' => __('menu.waiter_call.throttled'),
        'failed' => __('menu.waiter_call.failed'),
    ];
@endphp

<div class="menu-call" x-data="waiterCall(@js($text))" x-show="token !== null" x-cloak>
    <button type="button" class="menu-call__open" x-show="!show" @click="openPanel()" aria-haspopup="dialog">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"></path><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"></path></svg>
        <span>{{ __('menu.waiter_call.open') }}</span>
    </button>

    <div class="menu-call__backdrop" x-show="show" x-transition.opacity @click="closePanel()"></div>

    <div class="menu-call__panel" role="dialog" aria-modal="true" aria-labelledby="menu-call-title"
         x-show="show" x-transition tabindex="-1" x-ref="panel" @keydown.escape="closePanel()">
        <h2 id="menu-call-title" class="menu-call__title">{{ __('menu.waiter_call.title') }}</h2>
        <p class="menu-call__intro">{{ __('menu.waiter_call.intro') }}</p>

        <div class="menu-call__actions">
            <button type="button" class="menu-call__action menu-call__action--primary" :disabled="busy" @click="send('waiter')">
                {{ __('menu.waiter_call.call') }}
            </button>
            <button type="button" class="menu-call__action" :disabled="busy" @click="send('bill')">
                {{ __('menu.waiter_call.bill') }}
            </button>
        </div>

        <button type="button" class="menu-call__close" @click="closePanel()">{{ __('menu.waiter_call.close') }}</button>
    </div>

    <div class="menu-toast" role="status" aria-live="polite">
        <template x-if="message">
            <div class="menu-toast__box"><span x-text="message"></span></div>
        </template>
    </div>
</div>
