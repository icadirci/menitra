<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Enums\DesktopDeviceRole;
use App\Enums\TenantRole;
use App\Filament\App\Navigation\AppNavigationGroup;
use App\Filament\App\Support\PanelContext;
use App\Filament\App\Support\ServiceCall;
use App\Models\DesktopDevice;
use App\Models\Location;
use App\Services\Desktop\DesktopDeviceService;
use App\Services\Desktop\DesktopPairingService;
use App\Services\Desktop\DeviceAllowanceService;
use App\Services\Subscription\FeatureGate;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use UnitEnum;

/**
 * Menitra Desktop devices (docs/architecture/desktop-api.md): create a
 * one-time pairing code for a branch, see paired devices, revoke them.
 *
 * Owners for every branch, managers for their assigned branches
 * (LocationPolicy::manageDesktopDevices, checked in canAccess(), per action
 * and again for the submitted branch); branch staff can't open the page.
 * Writes go through DesktopPairingService / DesktopDeviceService /
 * DeviceAllowanceService, which also enforce the restaurant app add-on
 * (devices only with the add-on, per-role limits after the trial, covered
 * branches). A device over the limits is suspended; "resume" swaps it with
 * one in service.
 */
class ManageDesktopDevices extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|UnitEnum|null $navigationGroup = AppNavigationGroup::Locations;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    protected static ?int $navigationSort = 40;

    protected static ?string $slug = 'desktop-devices';

    /** @var Collection<int, Location>|null */
    private ?Collection $locations = null;

    public static function canAccess(): bool
    {
        $membership = PanelContext::membership();

        return $membership !== null
            && in_array($membership->role, [TenantRole::Owner, TenantRole::Manager], true)
            && $membership->accessibleLocations()->exists();
    }

    public static function getNavigationLabel(): string
    {
        return __('panels.app.desktop.navigation');
    }

    public function getTitle(): string
    {
        return __('panels.app.desktop.title');
    }

    public function getSubheading(): ?string
    {
        $gate = app(FeatureGate::class);
        $tenant = PanelContext::tenant();

        return match (true) {
            ! $gate->restaurantAppActive($tenant) => __('panels.app.desktop.not_in_plan'),
            ! $this->canPair() => __('panels.app.desktop.inactive'),
            $gate->devicesUnlimited($tenant) => __('panels.app.desktop.subheading').' '.__('panels.app.desktop.unlimited'),
            default => __('panels.app.desktop.subheading').' '.__('panels.app.desktop.limits', [
                'limits' => collect(DesktopDeviceRole::cases())
                    ->map(fn (DesktopDeviceRole $role): string => $role->label().' '.$gate->deviceUsage($tenant, $role, withOpenCodes: false).'/'.$gate->deviceLimit($tenant, $role))
                    ->implode(' · '),
            ]),
        };
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pair')
                ->label(__('panels.app.desktop.actions.pair'))
                ->icon(Heroicon::OutlinedLink)
                ->disabled(fn (): bool => ! $this->canPair())
                ->authorize(fn (): bool => $this->locations()->isNotEmpty())
                ->modalHeading(__('panels.app.desktop.actions.pair'))
                ->modalDescription(__('panels.app.desktop.actions.pair_help'))
                ->modalSubmitActionLabel(__('panels.app.desktop.actions.pair_submit'))
                ->modalWidth('md')
                ->schema([
                    Select::make('location_id')
                        ->label(__('panels.app.locations.singular'))
                        ->options(fn (): array => $this->locations()->mapWithKeys(fn (Location $location): array => [$location->getKey() => $location->translate()?->name ?? $location->slug])->all())
                        ->default(fn (): ?int => $this->locations()->first()?->getKey())
                        ->selectablePlaceholder(false)
                        ->required(),
                    Select::make('role')
                        ->label(__('panels.app.desktop.fields.role'))
                        ->options(DesktopDeviceRole::options())
                        ->default(DesktopDeviceRole::Pos->value)
                        ->selectablePlaceholder(false)
                        ->required(),
                    TextInput::make('name')
                        ->label(__('panels.app.desktop.fields.name'))
                        ->placeholder(__('panels.app.desktop.fields.name_placeholder'))
                        ->maxLength(DesktopPairingService::MAX_NAME_LENGTH)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    // The submitted branch comes from the client: re-resolved
                    // among the branches this member may manage.
                    $location = $this->locations()->firstWhere('id', (int) ($data['location_id'] ?? 0)) ?? abort(403);
                    $role = DesktopDeviceRole::tryFrom((string) ($data['role'] ?? '')) ?? abort(422);

                    $code = ServiceCall::run(
                        fn (): string => app(DesktopPairingService::class)->createCode($location, $role, $data['name'] ?? null, PanelContext::membership()),
                        statePath: null,
                    );

                    Notification::make()
                        ->success()
                        ->title(__('panels.app.desktop.notifications.code', ['code' => $code]))
                        ->body(__('panels.app.desktop.notifications.code_help', ['minutes' => (int) config('desktop.pairing_code_ttl')]))
                        ->persistent()
                        ->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => DesktopDevice::query()
                ->with(['location.translations'])
                ->whereIn('location_id', $this->locations()->modelKeys())
                ->orderByRaw('revoked_at IS NOT NULL')
                ->orderByDesc('last_seen_at'))
            ->emptyStateHeading(__('panels.app.desktop.empty'))
            ->emptyStateDescription(__('panels.app.desktop.empty_help'))
            ->columns([
                TextColumn::make('name')
                    ->label(__('panels.app.desktop.fields.name'))
                    ->description(fn (DesktopDevice $record): string => $record->location?->translate()?->name ?? ''),
                TextColumn::make('role')
                    ->label(__('panels.app.desktop.fields.role'))
                    ->state(fn (DesktopDevice $record): string => $record->role->label())
                    ->badge(),
                TextColumn::make('last_seen_at')
                    ->label(__('panels.app.desktop.fields.last_seen'))
                    ->since()
                    ->placeholder('—'),
                TextColumn::make('app_version')
                    ->label(__('panels.app.desktop.fields.version'))
                    ->placeholder('—'),
                TextColumn::make('status')
                    ->label(__('panels.app.desktop.fields.status'))
                    ->state(fn (DesktopDevice $record): string => match (true) {
                        $record->isRevoked() => __('panels.app.desktop.revoked'),
                        $record->isSuspended() => __('panels.app.desktop.suspended'),
                        default => __('panels.app.desktop.active'),
                    })
                    ->color(fn (DesktopDevice $record): string => match (true) {
                        $record->isRevoked() => 'gray',
                        $record->isSuspended() => 'warning',
                        default => 'success',
                    })
                    ->tooltip(fn (DesktopDevice $record): ?string => ! $record->isRevoked() && $record->isSuspended() ? __('panels.app.desktop.suspended_help') : null)
                    ->badge(),
            ])
            ->recordActions([
                Action::make('resume')
                    ->label(__('panels.app.desktop.actions.resume'))
                    ->icon(Heroicon::OutlinedPlayCircle)
                    ->color('warning')
                    ->modalHeading(__('panels.app.desktop.actions.resume'))
                    ->modalDescription(__('panels.app.desktop.actions.resume_help'))
                    ->modalWidth('md')
                    ->visible(fn (DesktopDevice $record): bool => ! $record->isRevoked() && $record->isSuspended())
                    ->authorize(fn (DesktopDevice $record): bool => PanelContext::user()?->can('manageDesktopDevices', $record->location) ?? false)
                    ->schema(fn (DesktopDevice $record): array => [
                        Select::make('instead')
                            ->label(__('panels.app.desktop.fields.instead'))
                            ->helperText(__('panels.app.desktop.fields.instead_help'))
                            ->options(fn (): array => $this->swapOptions($record)),
                    ])
                    ->action(function (DesktopDevice $record, array $data): void {
                        // Only devices of branches this member manages can be suspended instead.
                        $instead = isset($data['instead']) && $data['instead'] !== ''
                            ? (DesktopDevice::query()->whereKey((int) $data['instead'])->whereIn('location_id', $this->locations()->modelKeys())->first() ?? abort(403))
                            : null;

                        ServiceCall::run(fn () => app(DeviceAllowanceService::class)->resume($record, $instead), statePath: null);

                        Notification::make()->success()->title(__('panels.app.desktop.notifications.resumed'))->send();
                    }),
                Action::make('revoke')
                    ->label(__('panels.app.desktop.actions.revoke'))
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('panels.app.desktop.actions.revoke_help'))
                    ->visible(fn (DesktopDevice $record): bool => ! $record->isRevoked())
                    ->authorize(fn (DesktopDevice $record): bool => PanelContext::user()?->can('manageDesktopDevices', $record->location) ?? false)
                    ->action(function (DesktopDevice $record): void {
                        app(DesktopDeviceService::class)->revoke($record);

                        Notification::make()->success()->title(__('panels.app.desktop.notifications.revoked'))->send();
                    }),
            ]);
    }

    /**
     * New devices: the restaurant app add-on outside grace (the limits are checked per code).
     */
    private function canPair(): bool
    {
        return app(FeatureGate::class)->canPairDevices(PanelContext::tenant());
    }

    /**
     * Devices of the same role in service that this member manages.
     *
     * @return array<int, string>
     */
    private function swapOptions(DesktopDevice $device): array
    {
        return DesktopDevice::query()
            ->inService()
            ->with('location.translations')
            ->where('role', $device->role)
            ->whereIn('location_id', $this->locations()->modelKeys())
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (DesktopDevice $other): array => [$other->getKey() => $other->name.' · '.($other->location?->translate()?->name ?? '')])
            ->all();
    }

    /**
     * Branches whose devices this member may manage.
     *
     * @return Collection<int, Location>
     */
    private function locations(): Collection
    {
        $user = PanelContext::user();

        return $this->locations ??= (PanelContext::membership()?->accessibleLocations()
            ->with('translations')
            ->orderBy('sort_order')
            ->get() ?? new Collection)
            ->filter(fn (Location $location): bool => $user?->can('manageDesktopDevices', $location) ?? false)
            ->values();
    }
}
