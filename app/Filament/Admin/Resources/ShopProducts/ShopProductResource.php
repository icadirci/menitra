<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\ShopProducts;

use App\Enums\SetupDeviceRole;
use App\Enums\ShopProductKind;
use App\Enums\ShopStockStatus;
use App\Filament\Admin\Forms\PlatformImageUpload;
use App\Filament\Admin\Forms\PlatformTranslatableFields;
use App\Filament\Admin\Navigation\AdminNavigationGroup;
use App\Filament\Admin\Resources\ShopProducts\Pages\CreateShopProduct;
use App\Filament\Admin\Resources\ShopProducts\Pages\EditShopProduct;
use App\Filament\Admin\Resources\ShopProducts\Pages\ListShopProducts;
use App\Filament\App\Forms\MoneyInput;
use App\Models\ShopProduct;
use BackedEnum;
use Closure;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Shop products: QR stands and devices (setup wizard). Authorization: ShopProductPolicy (super admins).
 */
class ShopProductResource extends Resource
{
    protected static ?string $model = ShopProduct::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Shop;

    protected static ?int $navigationSort = 20;

    public static function getModelLabel(): string
    {
        return __('shop.admin.products.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('shop.admin.products.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->columns(2)
                ->columnSpanFull()
                ->schema([
                    PlatformImageUpload::make('image_path')
                        ->label(__('shop.admin.products.image'))
                        ->helperText(__('shop.admin.products.image_help'))
                        ->columnSpanFull(),
                    PlatformImageUpload::make('gallery')
                        ->label(__('shop.admin.products.gallery'))
                        ->helperText(__('shop.admin.products.gallery_help', ['max' => ShopProduct::MAX_GALLERY_IMAGES]))
                        ->multiple()
                        ->reorderable()
                        ->appendFiles()
                        ->panelLayout('grid')
                        ->maxFiles(ShopProduct::MAX_GALLERY_IMAGES)
                        ->columnSpanFull()
                        ->dehydrated(false)
                        // Existing paths in the state are client-controllable: only this product's stored images pass.
                        ->preventFilePathTampering(allowFilePathUsing: fn (string $file, ?ShopProduct $record): bool => $record?->images()->where('path', $file)->exists() ?? false)
                        ->loadStateFromRelationshipsUsing(fn (FileUpload $component, ShopProduct $record) => $component->state($record->images->pluck('path')->all()))
                        ->saveRelationshipsUsing(fn (ShopProduct $record, ?array $state) => $record->syncGallery(array_values($state ?? []))),
                    MoneyInput::make('price_amount')
                        ->label(__('shop.admin.products.price'))
                        ->helperText(__('shop.admin.settings.vat_help'))
                        ->required()
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            if (is_scalar($value) && preg_match('/[1-9]/', (string) $value) !== 1) {
                                $fail(__('shop.admin.products.price_positive'));
                            }
                        }),
                    Select::make('kind')
                        ->label(__('shop.admin.products.kind'))
                        ->options(collect(ShopProductKind::cases())->mapWithKeys(fn (ShopProductKind $kind): array => [$kind->value => $kind->label()])->all())
                        ->default(ShopProductKind::QrStand->value)
                        ->required()
                        ->live(),
                    Select::make('setup_role')
                        ->label(__('shop.admin.products.setup_role'))
                        ->helperText(__('shop.admin.products.setup_role_help'))
                        ->options(collect(SetupDeviceRole::cases())->mapWithKeys(fn (SetupDeviceRole $role): array => [$role->value => $role->label()])->all())
                        ->visible(fn (Get $get): bool => self::isDevice($get))
                        ->dehydrateStateUsing(fn (mixed $state, Get $get): mixed => self::isDevice($get) ? $state : null),
                    Select::make('stock_status')
                        ->label(__('shop.admin.products.stock_status'))
                        ->helperText(__('shop.admin.products.stock_status_help'))
                        ->options(collect(ShopStockStatus::cases())->mapWithKeys(fn (ShopStockStatus $status): array => [$status->value => $status->label()])->all())
                        ->default(ShopStockStatus::InStock->value)
                        ->required()
                        ->live(),
                    TextInput::make('supply_days')
                        ->label(__('shop.admin.products.supply_days'))
                        ->integer()->minValue(1)->maxValue(120)
                        ->visible(fn (Get $get): bool => self::status($get) === ShopStockStatus::OnOrder),
                    MoneyInput::make('shipping_amount')
                        ->label(__('shop.admin.products.shipping'))
                        ->helperText(__('shop.admin.products.shipping_help')),
                    Repeater::make('components')
                        ->label(__('shop.admin.products.components'))
                        ->helperText(__('shop.admin.products.components_help'))
                        ->schema([
                            Select::make('component_id')
                                ->label(__('shop.admin.products.component'))
                                ->options(fn (?ShopProduct $record): array => self::componentOptions($record))
                                ->in(fn (?ShopProduct $record): array => array_keys(self::componentOptions($record)))
                                ->required()
                                ->distinct(),
                            TextInput::make('quantity')
                                ->label(__('shop.fields.quantity'))
                                ->integer()->minValue(1)->maxValue(100)->default(1)->required(),
                        ])
                        ->columns(2)
                        ->maxItems(ShopProduct::MAX_COMPONENTS)
                        ->defaultItems(0)
                        ->columnSpanFull()
                        ->visible(fn (Get $get): bool => self::isDevice($get))
                        ->dehydrated(false)
                        ->loadStateFromRelationshipsUsing(fn (Repeater $component, ShopProduct $record) => $component->state(
                            $record->components->map(fn (ShopProduct $part): array => ['component_id' => $part->getKey(), 'quantity' => $part->pivot->quantity])->all(),
                        ))
                        ->saveRelationshipsUsing(fn (ShopProduct $record, ?array $state) => $record->syncComponents(
                            $record->isDevice() ? collect($state ?? [])->mapWithKeys(fn (array $row): array => [(int) $row['component_id'] => $row['quantity']])->all() : [],
                        )),
                    TextInput::make('max_per_order')
                        ->label(__('shop.admin.products.max_per_order'))
                        ->integer()->minValue(1)->maxValue(10000)->default(200)->required(),
                    TextInput::make('stock_quantity')
                        ->label(__('shop.admin.products.stock'))
                        ->helperText(__('shop.admin.products.stock_help'))
                        ->integer()->minValue(-1000000)->maxValue(1000000)
                        ->visible(fn (Get $get): bool => self::status($get) === ShopStockStatus::InStock),
                    Toggle::make('is_personalized')
                        ->label(__('shop.admin.products.personalized'))
                        ->helperText(__('shop.admin.products.personalized_help'))
                        ->default(true)
                        ->visible(fn (Get $get): bool => ! self::isDevice($get)),
                    Toggle::make('is_active')
                        ->label(__('shop.admin.products.active'))
                        ->helperText(__('shop.admin.products.active_help'))
                        ->default(true),
                ]),
            PlatformTranslatableFields::make(fn (string $locale, bool $isDefault): array => [
                TextInput::make('name')
                    ->label(__('shop.admin.products.name'))
                    ->required($isDefault)
                    ->maxLength(120),
                Textarea::make('description')
                    ->label(__('shop.admin.products.description'))
                    ->helperText(__('shop.admin.products.description_help'))
                    ->rows(8)
                    ->maxLength(3000),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['translations', 'components']))
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->columns([
                ImageColumn::make('image_path')
                    ->label(__('shop.admin.products.image'))
                    ->state(fn (ShopProduct $record): ?string => $record->imageUrl()),
                TextColumn::make('name')
                    ->label(__('shop.admin.products.name'))
                    ->state(fn (ShopProduct $record): ?string => $record->translate()?->name),
                TextColumn::make('kind')
                    ->label(__('shop.admin.products.kind'))
                    ->formatStateUsing(fn (ShopProduct $record): string => $record->kind->label().($record->isBundle() ? ' · '.__('shop.admin.products.bundle') : ($record->setup_role ? ' · '.$record->setup_role->label() : '')))
                    ->badge(),
                TextColumn::make('price_amount')
                    ->label(__('shop.admin.products.price'))
                    ->formatStateUsing(fn (ShopProduct $record): string => $record->price()->format()),
                TextColumn::make('stock_status')
                    ->label(__('shop.admin.products.stock_status'))
                    ->formatStateUsing(fn (ShopProduct $record): string => match ($record->stock_status) {
                        ShopStockStatus::InStock => $record->stock_status->label().($record->stock_quantity !== null ? ' ('.$record->stock_quantity.')' : ''),
                        default => $record->availabilityText() ?? $record->stock_status->label(),
                    }),
                IconColumn::make('is_active')
                    ->label(__('shop.admin.products.active'))
                    ->boolean(),
            ])
            ->recordActions([EditAction::make()]);
    }

    /**
     * Single devices that can be part of a set (not sets, never the product itself).
     *
     * @return array<int, string>
     */
    private static function componentOptions(?ShopProduct $record): array
    {
        return ShopProduct::query()
            ->with('translations')
            ->where('kind', ShopProductKind::Device)
            ->whereDoesntHave('components')
            ->when($record?->exists, fn (Builder $query) => $query->whereKeyNot($record->getKey()))
            ->orderBy('sort_order')
            ->get()
            ->mapWithKeys(fn (ShopProduct $product): array => [$product->getKey() => (string) ($product->translate()?->name ?? $product->public_id)])
            ->all();
    }

    private static function isDevice(Get $get): bool
    {
        $kind = $get('kind');

        return ($kind instanceof ShopProductKind ? $kind : ShopProductKind::tryFrom((string) $kind)) === ShopProductKind::Device;
    }

    private static function status(Get $get): ?ShopStockStatus
    {
        $status = $get('stock_status');

        return $status instanceof ShopStockStatus ? $status : ShopStockStatus::tryFrom((string) $status);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListShopProducts::route('/'),
            'create' => CreateShopProduct::route('/create'),
            'edit' => EditShopProduct::route('/{record}/edit'),
        ];
    }
}
