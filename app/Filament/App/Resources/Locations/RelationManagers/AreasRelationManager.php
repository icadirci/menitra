<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Locations\RelationManagers;

use App\Filament\App\Support\ServiceCall;
use App\Models\Location;
use App\Models\LocationArea;
use App\Models\User;
use App\Services\Locations\LocationAreaService;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Dining areas of a branch (Salon, Bahçe, Teras) for the Menitra Desktop
 * floor plan. Visible to everyone who may view the branch; changes need
 * LocationPolicy::update. Writes go through LocationAreaService; deleting an
 * area keeps its tables.
 */
class AreasRelationManager extends RelationManager
{
    protected static string $relationship = 'areas';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('panels.app.areas.title');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->can('view', $ownerRecord);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label(__('panels.app.areas.fields.name'))
                ->placeholder(__('panels.app.areas.fields.name_placeholder'))
                ->required()
                ->maxLength(LocationAreaService::MAX_NAME_LENGTH),
            TextInput::make('sort_order')
                ->label(__('panels.app.areas.fields.sort_order'))
                ->integer()
                ->visibleOn('edit'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount('tables'))
            ->defaultSort('sort_order')
            ->recordTitleAttribute('name')
            ->modelLabel(__('panels.app.areas.singular'))
            ->pluralModelLabel(__('panels.app.areas.plural'))
            ->emptyStateHeading(__('panels.app.areas.empty'))
            ->emptyStateDescription(__('panels.app.areas.empty_help'))
            ->columns([
                TextColumn::make('name')->label(__('panels.app.areas.fields.name')),
                TextColumn::make('tables_count')->label(__('panels.app.areas.fields.tables')),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label(__('panels.app.areas.actions.create'))
                    ->authorize(fn (): bool => $this->canChange())
                    ->using(fn (array $data): LocationArea => ServiceCall::run(
                        fn () => app(LocationAreaService::class)->create($this->location(), $data['name'] ?? null),
                        statePath: null,
                    )),
            ])
            ->recordActions([
                EditAction::make()
                    ->authorize(fn (): bool => $this->canChange())
                    ->using(fn (LocationArea $record, array $data): LocationArea => ServiceCall::run(
                        fn () => app(LocationAreaService::class)->update($record, $data),
                        statePath: null,
                    )),
                DeleteAction::make()
                    ->authorize(fn (): bool => $this->canChange())
                    ->modalDescription(__('panels.app.areas.confirm.delete'))
                    ->using(function (LocationArea $record): bool {
                        app(LocationAreaService::class)->delete($record);

                        return true;
                    }),
            ]);
    }

    protected function canCreate(): bool
    {
        return $this->canChange();
    }

    protected function canEdit(Model $record): bool
    {
        return $this->canChange();
    }

    protected function canDelete(Model $record): bool
    {
        return $this->canChange();
    }

    private function canChange(): bool
    {
        $user = auth()->user();

        return ! $this->isReadOnly() && $user instanceof User && $user->can('update', $this->location());
    }

    private function location(): Location
    {
        /** @var Location */
        return $this->getOwnerRecord();
    }
}
