<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Enums\TenantRole;
use App\Enums\WaiterCallReason;
use App\Filament\App\Navigation\AppNavigationGroup;
use App\Filament\App\Support\PanelContext;
use App\Models\Location;
use App\Models\WaiterCall;
use App\Services\WaiterCalls\WaiterCallService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use UnitEnum;

/**
 * Guest calls from table QR menus of the member's branches (read-only,
 * refreshed every 5 seconds; docs/architecture/notifications.md). Every role
 * sees the calls of its branches; owners and managers also get pop-ups on
 * every page (WaiterCallAlerts). History is kept 90 days.
 */
class WaiterCalls extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|UnitEnum|null $navigationGroup = AppNavigationGroup::Locations;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBellAlert;

    protected static ?int $navigationSort = 40;

    protected static ?string $slug = 'waiter-calls';

    /** @var Collection<int, Location>|null */
    private ?Collection $locations = null;

    public static function canAccess(): bool
    {
        return PanelContext::membership() !== null;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess() && app(WaiterCallService::class)->planAllows(PanelContext::tenant());
    }

    public static function getNavigationLabel(): string
    {
        return __('panels.app.waiter_calls.navigation');
    }

    public function getTitle(): string
    {
        return __('panels.app.waiter_calls.title');
    }

    public function getSubheading(): ?string
    {
        return app(WaiterCallService::class)->isActive(PanelContext::tenant())
            ? __('panels.app.waiter_calls.subheading')
            : __('panels.app.waiter_calls.inactive');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            // Browser permission for pop-ups in a background tab; the click also unlocks the sound.
            Action::make('enableAlerts')
                ->label(__('panels.app.waiter_calls.enable_alerts'))
                ->icon(Heroicon::OutlinedSpeakerWave)
                ->color('gray')
                ->visible(fn (): bool => in_array(PanelContext::membership()?->role, [TenantRole::Owner, TenantRole::Manager], true))
                ->alpineClickHandler("if ('Notification' in window) { Notification.requestPermission() }"),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->callsQuery())
            ->defaultSort('created_at', 'desc')
            ->poll('5s')
            ->emptyStateHeading(__('panels.app.waiter_calls.empty'))
            ->emptyStateDescription(__('panels.app.waiter_calls.empty_help'))
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('panels.app.waiter_calls.fields.time'))
                    ->since()
                    ->dateTimeTooltip()
                    ->sortable(),
                TextColumn::make('table.name')->label(__('panels.app.waiter_calls.fields.table')),
                TextColumn::make('reason')
                    ->label(__('panels.app.waiter_calls.fields.reason'))
                    ->state(fn (WaiterCall $record): string => $record->reason->label())
                    ->badge()
                    ->color(fn (WaiterCall $record): string => $record->reason === WaiterCallReason::Bill ? 'success' : 'warning'),
                TextColumn::make('location')
                    ->label(__('panels.app.locations.singular'))
                    ->state(fn (WaiterCall $record): string => $record->location?->translate()?->name ?? '')
                    ->visible(fn (): bool => $this->locations()->count() > 1),
            ])
            ->filters([
                SelectFilter::make('location_id')
                    ->label(__('panels.app.locations.singular'))
                    ->options(fn (): array => $this->locations()->mapWithKeys(fn (Location $location): array => [$location->getKey() => $location->translate()?->name ?? $location->slug])->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        // Only among the member's branches: a forged value finds nothing.
                        fn (Builder $q, $value) => $q->where('location_id', (int) $value),
                    ))
                    ->visible(fn (): bool => $this->locations()->count() > 1),
            ]);
    }

    private function callsQuery(): Builder
    {
        return WaiterCall::query()
            ->with(['table:id,name', 'location.translations'])
            ->whereIn('location_id', $this->locations()->modelKeys());
    }

    /**
     * @return Collection<int, Location>
     */
    private function locations(): Collection
    {
        return $this->locations ??= PanelContext::membership()?->accessibleLocations()
            ->with('translations')
            ->orderBy('sort_order')
            ->get() ?? new Collection;
    }
}
