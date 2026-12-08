{{-- Blog list conversion band: free trial + pricing (strings in lang/{locale}/blog.php). --}}
<aside class="relative isolate overflow-hidden rounded-panel bg-ink px-6 py-10 text-paper sm:px-10 {{ $class ?? '' }}" aria-label="{{ __('blog.band.title') }}">
    <span aria-hidden="true" class="pointer-events-none absolute -bottom-28 -left-16 -z-10 size-80 rounded-full bg-forest-700/60 blur-3xl"></span>
    <span aria-hidden="true" class="pointer-events-none absolute -top-24 right-0 -z-10 size-64 rounded-full bg-saffron-500/20 blur-3xl"></span>
    <div class="flex flex-col gap-6 md:flex-row md:items-center md:justify-between">
        <div class="flex max-w-[620px] flex-col gap-2">
            <p class="text-xs font-bold tracking-[0.14em] text-saffron-500 uppercase">{{ __('blog.band.eyebrow') }}</p>
            <p class="font-display text-[clamp(24px,3vw,34px)] leading-[1.1] font-bold tracking-[-0.025em] text-balance">{{ __('blog.band.title') }}</p>
            <p class="text-[#A9AEAA]">{{ __('blog.band.lead') }}</p>
        </div>
        <div class="flex shrink-0 flex-col gap-3 sm:flex-row">
            <x-ui.button :href="route('register')" variant="accent">{{ __('blog.band.primary') }}</x-ui.button>
            <x-ui.button :href="\App\Support\MarketingUrl::to('pricing')" variant="inverse">{{ __('blog.band.secondary') }}</x-ui.button>
        </div>
    </div>
</aside>
