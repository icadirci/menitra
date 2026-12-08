{{-- Share links ($url, $title): plain links + copy (Alpine, clipboard API). --}}
@php
    $encodedUrl = rawurlencode($url);
    $encodedTitle = rawurlencode($title);
    $networks = [
        ['label' => 'WhatsApp', 'icon' => 'chat', 'href' => 'https://wa.me/?text='.$encodedTitle.'%20'.$encodedUrl],
        ['label' => 'LinkedIn', 'icon' => 'linkedin', 'href' => 'https://www.linkedin.com/sharing/share-offsite/?url='.$encodedUrl],
        ['label' => 'X', 'icon' => 'x', 'href' => 'https://x.com/intent/post?url='.$encodedUrl.'&text='.$encodedTitle],
        ['label' => 'Facebook', 'icon' => 'facebook', 'href' => 'https://www.facebook.com/sharer/sharer.php?u='.$encodedUrl],
    ];
@endphp

<div class="mt-14 flex flex-col gap-4 border-t border-line pt-8 sm:flex-row sm:items-center sm:justify-between" x-data="{ copied: false }">
    <p class="font-semibold text-ink">{{ __('blog.share.title') }}</p>
    <ul class="flex flex-wrap gap-2">
        @foreach ($networks as $network)
            <li>
                <a href="{{ $network['href'] }}" target="_blank" rel="noopener noreferrer" class="inline-flex size-11 items-center justify-center rounded-full border border-line-strong bg-white text-ink no-underline transition-colors hover:border-forest-700 hover:text-forest-700">
                    <span class="sr-only">{{ __('blog.share.on', ['network' => $network['label']]) }}</span>
                    <x-ui.icon :name="$network['icon']" :size="18" />
                </a>
            </li>
        @endforeach
        <li>
            <button
                type="button"
                class="inline-flex h-11 cursor-pointer items-center gap-2 rounded-full border border-line-strong bg-white px-4 text-sm font-semibold text-ink transition-colors hover:border-forest-700 hover:text-forest-700"
                x-on:click="navigator.clipboard?.writeText(@js($url)).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
            >
                <x-ui.icon name="check" :size="16" x-show="copied" x-cloak />
                <span x-text="copied ? @js(__('blog.share.copied')) : @js(__('blog.share.copy'))">{{ __('blog.share.copy') }}</span>
            </button>
        </li>
    </ul>
</div>
