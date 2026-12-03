<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Enums\PosStaffRole;
use App\Filament\App\Navigation\AppNavigationGroup;
use App\Filament\App\Support\PanelContext;
use App\Filament\App\Support\ServiceCall;
use App\Models\Location;
use App\Models\PosStaff;
use App\Services\Pos\PosStaffService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use UnitEnum;

/**
 * Till staff of Menitra Desktop (name, role, PIN, branch). Owners manage
 * everyone; managers the staff of their own branches (PosStaffPolicy). The
 * PIN is typed twice, stored only as a hash and never shown again. Writes go
 * through PosStaffService.
 */
class ManagePosStaff extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|UnitEnum|null $navigationGroup = AppNavigationGroup::Locations;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static ?int $navigationSort = 45;

    protected static ?string $slug = 'pos-staff';

    /** @var Collection<int, Location>|null */
    private ?Collection $locations = null;

    public static function canAccess(): bool
    {
        return PanelContext::user()?->can('viewAny', PosStaff::class) ?? false;
    }

    public static function getNavigationLabel(): string
    {
        return __('panels.app.pos_staff.navigation');
    }

    public function getTitle(): string
    {
        return __('panels.app.pos_staff.title');
    }

    public function getSubheading(): ?string
    {
        return __('panels.app.pos_staff.subheading');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label(__('panels.app.pos_staff.actions.create'))
                ->icon(Heroicon::OutlinedUserPlus)
                ->authorize(fn (): bool => PanelContext::user()?->can('create', PosStaff::class) ?? false)
                ->modalHeading(__('panels.app.pos_staff.actions.create'))
                ->modalWidth('md')
                ->schema([...$this->detailFields(), ...$this->pinFields()])
                ->action(function (array $data): void {
                    $this->authorizeLocation($data['location_id'] ?? null);

                    ServiceCall::run(fn () => app(PosStaffService::class)->create($data, $data['pin'] ?? null), statePath: null);

                    Notification::make()->success()->title(__('panels.app.pos_staff.notifications.created'))->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->staffQuery())
            ->defaultSort('sort_order')
            ->emptyStateHeading(__('panels.app.pos_staff.empty'))
            ->emptyStateDescription(__('panels.app.pos_staff.empty_help'))
            ->columns([
                TextColumn::make('name')->label(__('panels.app.pos_staff.fields.name'))->searchable(),
                TextColumn::make('role')
                    ->label(__('panels.app.pos_staff.fields.role'))
                    ->state(fn (PosStaff $record): string => $record->role->label())
                    ->badge(),
                TextColumn::make('location')
                    ->label(__('panels.app.locations.singular'))
                    ->state(fn (PosStaff $record): string => $record->location?->translate()?->name ?? __('panels.app.pos_staff.all_locations')),
                IconColumn::make('is_active')->label(__('panels.app.pos_staff.fields.is_active'))->boolean(),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label(__('filament-actions::edit.single.label'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->authorize(fn (PosStaff $record): bool => PanelContext::user()?->can('update', $record) ?? false)
                    ->modalWidth('md')
                    ->fillForm(fn (PosStaff $record): array => [
                        'name' => $record->name,
                        'role' => $record->role->value,
                        'location_id' => $record->location_id,
                        'is_active' => $record->is_active,
                    ])
                    ->schema([
                        ...$this->detailFields(),
                        Toggle::make('is_active')->label(__('panels.app.pos_staff.fields.is_active')),
                    ])
                    ->action(function (PosStaff $record, array $data): void {
                        $this->authorizeLocation($data['location_id'] ?? null);

                        ServiceCall::run(fn () => app(PosStaffService::class)->update($record, $data), statePath: null);

                        Notification::make()->success()->title(__('panels.app.pos_staff.notifications.saved'))->send();
                    }),
                Action::make('changePin')
                    ->label(__('panels.app.pos_staff.actions.change_pin'))
                    ->icon(Heroicon::OutlinedKey)
                    ->color('gray')
                    ->authorize(fn (PosStaff $record): bool => PanelContext::user()?->can('update', $record) ?? false)
                    ->modalWidth('sm')
                    ->schema($this->pinFields())
                    ->action(function (PosStaff $record, array $data): void {
                        ServiceCall::run(fn () => app(PosStaffService::class)->changePin($record, $data['pin'] ?? null), statePath: null);

                        Notification::make()->success()->title(__('panels.app.pos_staff.notifications.pin_changed'))->send();
                    }),
                DeleteAction::make()
                    ->authorize(fn (PosStaff $record): bool => PanelContext::user()?->can('delete', $record) ?? false)
                    ->modalDescription(__('panels.app.pos_staff.confirm.delete'))
                    ->using(function (PosStaff $record): bool {
                        app(PosStaffService::class)->delete($record);

                        return true;
                    }),
            ]);
    }

    /**
     * @return list<mixed>
     */
    private function detailFields(): array
    {
        $isOwner = PanelContext::membership()?->isOwner() ?? false;

        return [
            TextInput::make('name')
                ->label(__('panels.app.pos_staff.fields.name'))
                ->required()
                ->maxLength(PosStaffService::MAX_NAME_LENGTH),
            Select::make('role')
                ->label(__('panels.app.pos_staff.fields.role'))
                ->options(PosStaffRole::options())
                ->default(PosStaffRole::Waiter->value)
                ->selectablePlaceholder(false)
                ->required(),
            Select::make('location_id')
                ->label(__('panels.app.locations.singular'))
                ->options(fn (): array => $this->locations()->mapWithKeys(fn (Location $location): array => [$location->getKey() => $location->translate()?->name ?? $location->slug])->all())
                ->placeholder($isOwner ? __('panels.app.pos_staff.all_locations') : null)
                ->default(fn (): ?int => $isOwner ? null : $this->locations()->first()?->getKey())
                ->required(! $isOwner),
        ];
    }

    /**
     * @return list<mixed>
     */
    private function pinFields(): array
    {
        return [
            TextInput::make('pin')
                ->label(__('panels.app.pos_staff.fields.pin'))
                ->helperText(__('panels.app.pos_staff.fields.pin_help'))
                ->password()
                ->revealable()
                ->regex('/^\d{4}$/')
                ->required(),
            TextInput::make('pin_confirmation')
                ->label(__('panels.app.pos_staff.fields.pin_confirmation'))
                ->password()
                ->same('pin')
                ->required()
                ->dehydrated(false),
        ];
    }

    /**
     * The submitted branch comes from the client: re-checked against the
     * policy (managers can't create "every branch" staff or use other branches).
     */
    private function authorizeLocation(mixed $locationId): void
    {
        $location = $locationId === null || $locationId === ''
            ? null
            : ($this->locations()->firstWhere('id', (int) $locationId) ?? abort(403));

        abort_unless(PanelContext::user()?->can('assignLocation', [PosStaff::class, $location]) ?? false, 403);
    }

    /**
     * Owners: every staff member. Managers: staff of their branches and the
     * "every branch" staff (read-only for them).
     */
    private function staffQuery(): Builder
    {
        $membership = PanelContext::membership();

        return PosStaff::query()
            ->with('location.translations')
            ->unless(
                $membership?->isOwner() ?? false,
                fn (Builder $query) => $query->where(fn (Builder $q) => $q->whereNull('location_id')->orWhereIn('location_id', $this->locations()->modelKeys())),
            );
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
