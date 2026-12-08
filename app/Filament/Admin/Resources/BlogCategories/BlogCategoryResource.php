<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\BlogCategories;

use App\Filament\Admin\Forms\PlatformTranslatableFields;
use App\Filament\Admin\Navigation\AdminNavigationGroup;
use App\Filament\Admin\Resources\BlogCategories\Pages\CreateBlogCategory;
use App\Filament\Admin\Resources\BlogCategories\Pages\EditBlogCategory;
use App\Filament\Admin\Resources\BlogCategories\Pages\ListBlogCategories;
use App\Models\BlogCategory;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Blog categories. Saved by BlogCategoryService; authorization: BlogCategoryPolicy.
 * Deleting a category keeps its posts (they become uncategorised).
 */
class BlogCategoryResource extends Resource
{
    protected static ?string $model = BlogCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolder;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Blog;

    protected static ?int $navigationSort = 20;

    public static function getModelLabel(): string
    {
        return __('blog.admin.categories.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('blog.admin.categories.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->columnSpanFull()
                ->schema([
                    Toggle::make('is_active')
                        ->label(__('blog.admin.fields.is_active'))
                        ->helperText(__('blog.admin.categories.active_help'))
                        ->default(true),
                ]),
            PlatformTranslatableFields::make(fn (string $locale, bool $isDefault): array => [
                TextInput::make('name')
                    ->label(__('blog.admin.fields.name'))
                    ->required($isDefault)
                    ->maxLength(120),
                TextInput::make('slug')
                    ->label(__('blog.admin.fields.slug'))
                    ->helperText(__('blog.admin.fields.slug_help'))
                    ->maxLength(120),
                Textarea::make('description')
                    ->label(__('blog.admin.fields.description'))
                    ->helperText(__('blog.admin.categories.description_help'))
                    ->rows(3)
                    ->maxLength(600),
                TextInput::make('meta_title')
                    ->label(__('blog.admin.fields.meta_title'))
                    ->helperText(__('blog.admin.fields.meta_title_help'))
                    ->maxLength(120),
                Textarea::make('meta_description')
                    ->label(__('blog.admin.fields.meta_description'))
                    ->helperText(__('blog.admin.fields.meta_description_help'))
                    ->rows(2)
                    ->maxLength(320),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('translations')->withCount('posts'))
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->columns([
                TextColumn::make('name')
                    ->label(__('blog.admin.fields.name'))
                    ->state(fn (BlogCategory $record): ?string => $record->translate()?->name),
                TextColumn::make('locales')
                    ->label(__('blog.admin.fields.languages'))
                    ->state(fn (BlogCategory $record): array => $record->translations->pluck('locale')->map(fn (string $locale): string => strtoupper($locale))->all())
                    ->badge(),
                TextColumn::make('posts_count')
                    ->label(__('blog.admin.categories.posts')),
                IconColumn::make('is_active')
                    ->label(__('blog.admin.fields.is_active'))
                    ->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBlogCategories::route('/'),
            'create' => CreateBlogCategory::route('/create'),
            'edit' => EditBlogCategory::route('/{record}/edit'),
        ];
    }
}
