{{--
    "Try the look" panel of the theme showcase menus (ShowcaseDemo → ThemeSettings::$demo),
    rendered by layouts/menu only when $theme->demo is set. A plain GET form: every choice is a
    `demo[...]` query parameter that the server allow-lists and applies to this page view only.
    Changing a choice submits the form; without JavaScript the "Apply" button does.
--}}
@props(['demo'])

<div class="menu-demo" x-data="{ open: false }" @keydown.escape.window="open = false">
    <button type="button" class="menu-demo__toggle" @click="open = true" aria-haspopup="dialog" aria-controls="menu-demo-panel" :aria-expanded="open ? 'true' : 'false'">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
        <span class="menu-sr">{{ __('menu.demo.button') }}</span>
    </button>

    <div class="menu-demo__backdrop" x-show="open" x-cloak @click="open = false"></div>

    <section id="menu-demo-panel" class="menu-demo__panel" role="dialog" aria-modal="true" aria-labelledby="menu-demo-title"
             x-show="open" x-cloak x-effect="open && $nextTick(() => $refs.close.focus())">
        <header class="menu-demo__head">
            <h2 id="menu-demo-title" class="menu-demo__title">{{ __('menu.demo.title') }}</h2>
            <button type="button" class="menu-demo__close" x-ref="close" @click="open = false">
                <span aria-hidden="true">×</span>
                <span class="menu-sr">{{ __('menu.demo.close') }}</span>
            </button>
        </header>

        <p class="menu-demo__intro">{{ __('menu.demo.intro') }}</p>

        <form method="get" action="{{ $demo->action }}" class="menu-demo__form">
            @foreach ($demo->hidden as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach

            @foreach ($demo->controls as $control)
                <fieldset class="menu-demo__field">
                    <legend class="menu-demo__legend">{{ $control['label'] }}</legend>
                    <div class="menu-demo__choices">
                        @foreach ($control['choices'] as $value => $label)
                            <label class="menu-demo__choice">
                                <input type="radio" name="demo[{{ $control['name'] }}]" value="{{ $value }}"
                                       @checked((string) $value === $control['value']) @change="$el.form.requestSubmit()">
                                <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @endforeach

            <div class="menu-demo__actions">
                <button type="submit" class="menu-demo__apply">{{ __('menu.demo.apply') }}</button>
                @if ($demo->applied !== [])
                    <a href="{{ $demo->resetUrl() }}" class="menu-demo__reset">{{ __('menu.demo.reset') }}</a>
                @endif
            </div>
        </form>
    </section>
</div>
