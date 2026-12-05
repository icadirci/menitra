<?php

declare(strict_types=1);

namespace App\Filament\App\Livewire;

use App\Enums\TenantRole;
use App\Filament\App\Support\PanelContext;
use App\Models\WaiterCall;
use App\Services\WaiterCalls\WaiterCallService;
use App\Tenancy\TenantContext;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Pop-up for new waiter calls on every /app page (render hook,
 * docs/architecture/notifications.md § Delivery): owners and managers of the
 * branch, while calls are active. Polls every 5 seconds, also in a
 * background tab; each new call shows a Filament notification and asks the
 * page script for a sound and a browser notification.
 */
class WaiterCallAlerts extends Component
{
    /** Most calls announced in one poll. */
    private const int MAX_BATCH = 10;

    #[Locked]
    public bool $active = false;

    #[Locked]
    public int $lastId = 0;

    public function mount(): void
    {
        $this->active = $this->eligible();
        $this->lastId = $this->active ? (int) $this->calls()->max('id') : 0;
    }

    public function check(): void
    {
        if (! $this->active || ! $this->eligible()) {
            $this->active = false;

            return;
        }

        $calls = $this->calls()
            ->where('id', '>', $this->lastId)
            ->with(['table:id,name', 'location.translations'])
            ->orderBy('id')
            ->limit(self::MAX_BATCH)
            ->get();

        foreach ($calls as $call) {
            $title = __("panels.app.waiter_calls.alert.{$call->reason->value}", ['table' => $call->table?->name ?? '—']);
            $body = $call->location?->translate()?->name ?? '';

            Notification::make()
                ->warning()
                ->icon(Heroicon::OutlinedBellAlert)
                ->title($title)
                ->body($body)
                ->duration(20000)
                ->send();

            $this->dispatch('menitra-waiter-call', title: $title, body: $body);
            $this->lastId = max($this->lastId, (int) $call->id);
        }
    }

    public function render(): View
    {
        return view('filament.app.waiter-call-alerts');
    }

    private function eligible(): bool
    {
        $membership = PanelContext::membership();

        return $membership !== null
            && in_array($membership->role, [TenantRole::Owner, TenantRole::Manager], true)
            && app(WaiterCallService::class)->isActive(app(TenantContext::class)->tenant());
    }

    /**
     * @return Builder<WaiterCall>
     */
    private function calls(): Builder
    {
        $membership = PanelContext::membership();

        return WaiterCall::query()->unless(
            $membership?->role->reachesAllLocations() ?? false,
            fn (Builder $query) => $query->whereIn('location_id', $membership?->assignedLocationIds() ?? []),
        );
    }
}
