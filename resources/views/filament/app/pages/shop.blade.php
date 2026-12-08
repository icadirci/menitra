{{-- Shop: QR stands and devices (App\Filament\App\Pages\Shop). Every value is escaped. --}}
<x-filament-panels::page>
    <style>
        .mn-shop { display: grid; gap: 1.25rem; grid-template-columns: repeat(auto-fill, minmax(min(100%, 16rem), 1fr)); }
        .mn-shop__card { display: flex; flex-direction: column; overflow: hidden; background: #fff; border: 1px solid var(--gray-200); border-radius: .75rem; }
        .mn-shop__img { width: 100%; aspect-ratio: 4 / 3; object-fit: cover; background: var(--gray-100); }
        .mn-shop__body { display: flex; flex: 1; flex-direction: column; gap: .5rem; padding: 1rem; }
        .mn-shop__name { font-weight: 600; color: var(--gray-950); }
        .mn-shop__muted { font-size: .875rem; color: var(--gray-500); }
        .mn-shop__excerpt { display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 3; overflow: hidden; }
        .mn-shop__badge { position: absolute; right: .5rem; bottom: .5rem; padding: .125rem .5rem; border-radius: 9999px; background: rgb(0 0 0 / .65); color: #fff; font-size: .75rem; font-weight: 600; }
        .mn-shop__open { position: relative; display: block; padding: 0; border: 0; background: none; text-align: start; cursor: pointer; }
        .mn-shop__name .mn-shop__open:hover { text-decoration: underline; }
        .mn-shop__open:focus-visible { outline: 2px solid var(--primary-500); outline-offset: 2px; border-radius: .25rem; }
        .mn-shop__actions { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; }
        .mn-shop__price { margin-top: auto; padding-top: .5rem; font-size: 1.25rem; font-weight: 700; color: var(--gray-950); }
        .mn-shop__wizard { display: grid; gap: .5rem; }
        .mn-shop__wizard li { display: flex; justify-content: space-between; gap: 1rem; }
        .mn-shop__group { display: flex; flex-direction: column; gap: 1rem; }
        .mn-shop__group + .mn-shop__group { margin-top: 1.5rem; }
        .mn-shop__heading { font-size: 1.125rem; font-weight: 700; color: var(--gray-950); }
        .mn-shop__availability { font-size: .875rem; font-weight: 600; color: var(--warning-700); }
        .dark .mn-shop__heading { color: #fff; }
        .dark .mn-shop__availability { color: var(--warning-400); }
        .dark .mn-shop__card { background: var(--gray-900); border-color: rgb(255 255 255 / .1); }
        .dark .mn-shop__img { background: var(--gray-800); }
        .dark .mn-shop__name, .dark .mn-shop__price { color: #fff; }
        .dark .mn-shop__muted { color: var(--gray-400); }
    </style>

    @if ($wizardItems->isNotEmpty())
        {{-- From the setup wizard (/kurulum): confirmed here, added by addWizardCart(). --}}
        <x-filament::section :heading="__('shop.wizard.heading')" :description="__('shop.wizard.help')" icon="heroicon-o-sparkles">
            <ul class="mn-shop__wizard">
                @foreach ($wizardItems as $item)
                    <li wire:key="wizard-{{ $item['product']->public_id }}">
                        <span>{{ $item['quantity'] }} × {{ $item['product']->translate()?->name }}</span>
                        <span class="mn-shop__muted">{{ \App\Support\Money::fromMinor($item['product']->price_amount * $item['quantity'], $item['product']->currency)->format(omitZeroFraction: true) }}</span>
                    </li>
                @endforeach
            </ul>
            <div class="mn-shop__actions" style="margin-top: 1rem; justify-content: flex-start;">
                <x-filament::button wire:click="addWizardCart" icon="heroicon-o-shopping-cart">{{ __('shop.wizard.add') }}</x-filament::button>
                <x-filament::button wire:click="dismissWizardCart" color="gray">{{ __('shop.wizard.dismiss') }}</x-filament::button>
            </div>
        </x-filament::section>
    @endif

    @if ($products->isEmpty())
        <p class="mn-shop__muted">{{ __('shop.empty') }}</p>
    @else
        @foreach ($groups as $group)
        <section class="mn-shop__group" wire:key="group-{{ $group['key'] }}">
        @if (count($groups) > 1)
            <h2 class="mn-shop__heading">{{ $group['label'] }}</h2>
        @endif
        <div class="mn-shop">
            @foreach ($group['products'] as $product)
                <article class="mn-shop__card" wire:key="product-{{ $product->public_id }}">
                    @if ($product->imageUrl())
                        <button type="button" class="mn-shop__open" wire:click="mountAction('details', @js(['product' => $product->public_id]))" tabindex="-1" aria-hidden="true">
                            <img class="mn-shop__img" src="{{ $product->imageUrl() }}" alt="" width="400" height="300" loading="lazy">
                            @if ($product->images->isNotEmpty())
                                <span class="mn-shop__badge">{{ __('shop.gallery_count', ['count' => $product->images->count()]) }}</span>
                            @endif
                        </button>
                    @endif
                    <div class="mn-shop__body">
                        <h3 class="mn-shop__name">
                            <button type="button" class="mn-shop__open" wire:click="mountAction('details', @js(['product' => $product->public_id]))">{{ $product->translate()?->name }}</button>
                        </h3>
                        @if ($excerpt = $product->descriptionExcerpt())
                            <p class="mn-shop__muted mn-shop__excerpt">{{ $excerpt }}</p>
                        @endif
                        @if ($contents = $product->contentsText())
                            <p class="mn-shop__muted"><strong>{{ __('shop.bundle_contents') }}:</strong> {{ $contents }}</p>
                        @endif
                        @if ($product->is_personalized)
                            <p class="mn-shop__muted">{{ __('shop.personalized') }}</p>
                        @elseif ($product->isDevice())
                            <p class="mn-shop__muted">{{ __('shop.apps_installed') }}</p>
                        @endif
                        @if ($availability = $product->availabilityText())
                            <p class="mn-shop__availability">{{ $availability }}</p>
                        @endif
                        <p class="mn-shop__price">{{ $product->price()->format(omitZeroFraction: true) }} <span class="mn-shop__muted">{{ __('shop.per_unit') }}</span></p>
                        <div class="mn-shop__actions">
                            @if ($product->availableQuantity() > 0)
                                {{ ($this->addToCartAction)(['product' => $product->public_id]) }}
                            @endif
                            {{ ($this->detailsAction)(['product' => $product->public_id]) }}
                        </div>
                    </div>
                </article>
            @endforeach
        </div>
        </section>
        @endforeach
        <p class="mn-shop__muted">{{ implode(' · ', $notes) }}</p>
    @endif
</x-filament-panels::page>
