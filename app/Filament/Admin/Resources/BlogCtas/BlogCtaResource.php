<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\BlogCtas;

use App\Enums\BlogCtaStyle;
use App\Enums\BlogCtaTarget;
use App\Filament\Admin\Forms\PlatformImageUpload;
use App\Filament\Admin\Forms\PlatformTranslatableFields;
use App\Filament\Admin\Navigation\AdminNavigationGroup;
use App\Filament\Admin\Resources\BlogCtas\Pages\CreateBlogCta;
use App\Filament\Admin\Resources\BlogCtas\Pages\EditBlogCta;
use App\Filament\Admin\Resources\BlogCtas\Pages\ListBlogCtas;
use App\Models\BlogCta;
use App\Services\Media\PlatformMedia;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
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
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Reusable blog calls to action. A CTA is written once and placed in any
 * number of posts (inline block or side/end slot); editing it updates all
 * of them. Authorization: BlogCtaPolicy.
 */
class BlogCtaResource extends Resource
{
    protected static ?string $model = BlogCta::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCursorArrowRays;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Blog;

    protected static ?int $navigationSort = 30;

    public static function getModelLabel(): string
    {
        return __('blog.admin.ctas.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('blog.admin.ctas.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('blog.admin.ctas.sections.general'))
                ->description(__('blog.admin.ctas.sections.general_help'))
                ->columns(2)
                ->columnSpanFull()
                ->schema([
                    TextInput::make('name')
                        ->label(__('blog.admin.ctas.fields.name'))
                        ->helperText(__('blog.admin.ctas.fields.name_help'))
                        ->required()
                        ->maxLength(120),
                    Toggle::make('is_active')
                        ->label(__('blog.admin.fields.is_active'))
                        ->helperText(__('blog.admin.ctas.fields.active_help'))
                        ->default(true)
                        ->inline(false),
                    Select::make('style')
                        ->label(__('blog.admin.ctas.fields.style'))
                        ->helperText(__('blog.admin.ctas.fields.style_help'))
                        ->options(BlogCtaStyle::class)
                        ->default(BlogCtaStyle::Banner)
                        ->required()
                        ->live(),
                    Select::make('target')
                        ->label(__('blog.admin.ctas.fields.target'))
                        ->options(BlogCtaTarget::class)
                        ->default(BlogCtaTarget::Register)
                        ->required()
                        ->live(),
                    TextInput::make('custom_url')
                        ->label(__('blog.admin.ctas.fields.custom_url'))
                        ->helperText(__('blog.admin.ctas.fields.custom_url_help'))
                        ->visible(fn (Get $get): bool => self::is($get('target'), BlogCtaTarget::Custom))
                        ->required(fn (Get $get): bool => self::is($get('target'), BlogCtaTarget::Custom))
                        ->regex(BlogCta::CUSTOM_URL_PATTERN)
                        ->maxLength(2048)
                        ->columnSpanFull(),
                    PlatformImageUpload::make('image_path', PlatformMedia::BLOG_DIRECTORY)
                        ->label(__('blog.admin.ctas.fields.image'))
                        ->helperText(__('blog.admin.ctas.fields.image_help'))
                        ->visible(fn (Get $get): bool => self::is($get('style'), BlogCtaStyle::Card))
                        ->columnSpanFull(),
                ]),
            PlatformTranslatableFields::make(fn (string $locale, bool $isDefault): array => [
                TextInput::make('eyebrow')
                    ->label(__('blog.admin.ctas.fields.eyebrow'))
                    ->helperText(__('blog.admin.ctas.fields.eyebrow_help'))
                    ->maxLength(80),
                TextInput::make('heading')
                    ->label(__('blog.admin.ctas.fields.heading'))
                    ->required($isDefault)
                    ->maxLength(160),
                Textarea::make('body')
                    ->label(__('blog.admin.ctas.fields.body'))
                    ->rows(3)
                    ->maxLength(600),
                TextInput::make('button_label')
                    ->label(__('blog.admin.ctas.fields.button_label'))
                    ->required($isDefault)
                    ->maxLength(60),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('translations')
                ->withSum(['clicks as clicks_30d' => fn (Builder $clicks) => $clicks->where('day', '>=', now()->subDays(30)->toDateString())], 'clicks'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->label(__('blog.admin.ctas.fields.name'))
                    ->description(fn (BlogCta $record): ?string => $record->translate()?->heading)
                    ->searchable(),
                TextColumn::make('style')
                    ->label(__('blog.admin.ctas.fields.style'))
                    ->badge(),
                TextColumn::make('target')
                    ->label(__('blog.admin.ctas.fields.target'))
                    ->badge()
                    ->color('gray'),
                TextColumn::make('clicks_30d')
                    ->label(__('blog.admin.fields.clicks_30d'))
                    ->numeric()
                    ->default(0)
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label(__('blog.admin.fields.is_active'))
                    ->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->modalDescription(__('blog.admin.ctas.delete_help')),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBlogCtas::route('/'),
            'create' => CreateBlogCta::route('/create'),
            'edit' => EditBlogCta::route('/{record}/edit'),
        ];
    }

    private static function is(mixed $state, BlogCtaStyle|BlogCtaTarget $case): bool
    {
        return $state === $case || $state === $case->value;
    }
}
