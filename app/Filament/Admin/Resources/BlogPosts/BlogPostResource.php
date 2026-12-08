<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\BlogPosts;

use App\Enums\BlogCtaStyle;
use App\Enums\BlogPostStatus;
use App\Filament\Admin\Forms\PlatformImageUpload;
use App\Filament\Admin\Forms\PlatformTranslatableFields;
use App\Filament\Admin\Navigation\AdminNavigationGroup;
use App\Filament\Admin\Resources\BlogPosts\Pages\CreateBlogPost;
use App\Filament\Admin\Resources\BlogPosts\Pages\EditBlogPost;
use App\Filament\Admin\Resources\BlogPosts\Pages\ListBlogPosts;
use App\Models\BlogCategory;
use App\Models\BlogCta;
use App\Models\BlogPost;
use App\Services\Blog\BlogBody;
use App\Services\Media\PlatformMedia;
use App\Support\BlogUrl;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * Blog posts: content blocks per language, CTA placement, SEO and a signed
 * preview. Saved only by BlogPostService (pages); authorization: BlogPostPolicy.
 */
class BlogPostResource extends Resource
{
    protected static ?string $model = BlogPost::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedNewspaper;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Blog;

    protected static ?int $navigationSort = 10;

    /** Preview links stay valid this long (they also reach drafts). */
    public const int PREVIEW_HOURS = 24;

    public static function getModelLabel(): string
    {
        return __('blog.admin.posts.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('blog.admin.posts.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Group::make([
                        PlatformTranslatableFields::make(fn (string $locale, bool $isDefault): array => self::languageFields($locale, $isDefault)),
                    ])->columnSpan(['lg' => 2]),

                    Group::make([
                        self::publishingSection(),
                        self::placementSection(),
                    ])->columnSpan(['lg' => 1]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (EloquentBuilder $query) => $query
                ->with(['translations', 'category.translations'])
                ->withSum(['clicks as clicks_30d' => fn (EloquentBuilder $clicks) => $clicks->where('day', '>=', now()->subDays(30)->toDateString())], 'clicks'))
            ->defaultSort('published_at', 'desc')
            ->columns([
                TextColumn::make('title')
                    ->label(__('blog.admin.fields.title'))
                    ->state(fn (BlogPost $record): ?string => $record->translate()?->title)
                    ->description(fn (BlogPost $record): ?string => $record->category?->translate()?->name)
                    ->wrap()
                    ->searchable(query: fn (EloquentBuilder $query, string $search) => $query->whereHas(
                        'translations',
                        fn (EloquentBuilder $translation) => $translation->where('title', 'ilike', '%'.addcslashes($search, '%_\\').'%'),
                    )),
                TextColumn::make('state')
                    ->label(__('blog.admin.fields.status'))
                    ->state(fn (BlogPost $record): string => match (true) {
                        $record->isLive() => __('blog.admin.states.live'),
                        $record->isScheduled() => __('blog.admin.states.scheduled'),
                        default => __('blog.admin.states.draft'),
                    })
                    ->badge()
                    ->color(fn (BlogPost $record): string => match (true) {
                        $record->isLive() => 'success',
                        $record->isScheduled() => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('published_at')
                    ->label(__('blog.admin.fields.published_at'))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                TextColumn::make('locales')
                    ->label(__('blog.admin.fields.languages'))
                    ->state(fn (BlogPost $record): array => $record->translations->pluck('locale')->map(fn (string $locale): string => strtoupper($locale))->all())
                    ->badge()
                    ->color('gray'),
                TextColumn::make('clicks_30d')
                    ->label(__('blog.admin.fields.clicks_30d'))
                    ->numeric()
                    ->default(0)
                    ->sortable(),
                IconColumn::make('is_featured')
                    ->label(__('blog.admin.fields.is_featured'))
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('blog.admin.fields.status'))
                    ->options(BlogPostStatus::class),
                SelectFilter::make('blog_category_id')
                    ->label(__('blog.admin.fields.category'))
                    ->options(fn (): array => self::categoryOptions()),
            ])
            ->recordActions([
                self::previewActions(),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    /**
     * "Preview" / "View" links per language version: the live page once the
     * post is live, else a signed temporary preview URL.
     */
    public static function previewActions(): ActionGroup
    {
        $actions = array_map(
            fn (string $locale): Action => Action::make('preview_'.$locale)
                ->label(fn (BlogPost $record): string => __($record->isLive() ? 'blog.admin.posts.view_in' : 'blog.admin.posts.preview_in', ['locale' => strtoupper($locale)]))
                ->icon(Heroicon::OutlinedEye)
                ->visible(fn (BlogPost $record): bool => $record->translations->contains('locale', $locale))
                ->url(fn (BlogPost $record): string => self::previewUrl($record, $locale))
                ->openUrlInNewTab(),
            config('locales.interface'),
        );

        return ActionGroup::make($actions)
            ->label(__('blog.admin.posts.preview'))
            ->icon(Heroicon::OutlinedEye)
            ->button()
            ->color('gray');
    }

    public static function previewUrl(BlogPost $post, string $locale): string
    {
        if ($post->isLive() && ($url = BlogUrl::post($post, $locale)) !== null) {
            return $url;
        }

        return URL::temporarySignedRoute('blog.preview', now()->addHours(self::PREVIEW_HOURS), ['post' => $post->public_id, 'locale' => $locale]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBlogPosts::route('/'),
            'create' => CreateBlogPost::route('/create'),
            'edit' => EditBlogPost::route('/{record}/edit'),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private static function languageFields(string $locale, bool $isDefault): array
    {
        $prefix = rtrim(route("marketing.{$locale}.blog"), '/').'/';

        return [
            TextInput::make('title')
                ->label(__('blog.admin.fields.title'))
                ->helperText($isDefault ? null : __('blog.admin.posts.optional_locale'))
                ->required($isDefault)
                ->maxLength(200)
                ->live(onBlur: true)
                ->afterStateUpdated(function (Get $get, Set $set, ?string $state) use ($locale): void {
                    if (blank($get('slug')) && filled($state)) {
                        $set('slug', Str::slug($state, '-', $locale));
                    }
                }),
            TextInput::make('slug')
                ->label(__('blog.admin.fields.slug'))
                ->helperText(__('blog.admin.fields.slug_help'))
                ->prefix($prefix)
                ->maxLength(160),
            Textarea::make('excerpt')
                ->label(__('blog.admin.fields.excerpt'))
                ->helperText(__('blog.admin.fields.excerpt_help'))
                ->rows(3)
                ->maxLength(600),
            self::bodyBuilder($isDefault),
            Section::make(__('blog.admin.posts.sections.seo'))
                ->description(__('blog.admin.posts.sections.seo_help'))
                ->icon(Heroicon::OutlinedMagnifyingGlass)
                ->collapsible()
                ->collapsed()
                ->schema([
                    TextInput::make('meta_title')
                        ->label(__('blog.admin.fields.meta_title'))
                        ->helperText(__('blog.admin.fields.meta_title_help'))
                        ->maxLength(120),
                    Textarea::make('meta_description')
                        ->label(__('blog.admin.fields.meta_description'))
                        ->helperText(__('blog.admin.fields.meta_description_help'))
                        ->rows(2)
                        ->maxLength(320),
                    TextInput::make('cover_alt')
                        ->label(__('blog.admin.fields.cover_alt'))
                        ->helperText(__('blog.admin.fields.cover_alt_help'))
                        ->maxLength(200),
                    TextInput::make('canonical_url')
                        ->label(__('blog.admin.fields.canonical_url'))
                        ->helperText(__('blog.admin.fields.canonical_url_help'))
                        ->url()
                        ->startsWith(['https://'])
                        ->maxLength(2048),
                    Toggle::make('noindex')
                        ->label(__('blog.admin.fields.noindex'))
                        ->helperText(__('blog.admin.fields.noindex_help')),
                ]),
        ];
    }

    private static function bodyBuilder(bool $isDefault): Builder
    {
        $markdownToolbar = [
            ['bold', 'italic', 'strike', 'link'],
            ['heading'],
            ['blockquote', 'bulletList', 'orderedList', 'table'],
            ['undo', 'redo'],
        ];

        return Builder::make('body')
            ->label(__('blog.admin.fields.body'))
            ->helperText(__('blog.admin.posts.body_help'))
            ->required($isDefault)
            ->addActionLabel(__('blog.admin.blocks.add'))
            ->blockPickerColumns(['default' => 2, 'md' => 3])
            ->collapsible()
            ->cloneable()
            ->blockNumbers(false)
            ->maxItems(BlogBody::MAX_BLOCKS)
            ->blocks([
                Block::make('text')
                    ->label(__('blog.admin.blocks.text'))
                    ->icon(Heroicon::OutlinedBars3BottomLeft)
                    ->schema([
                        MarkdownEditor::make('markdown')
                            ->hiddenLabel()
                            ->helperText(__('blog.admin.blocks.text_help'))
                            ->toolbarButtons($markdownToolbar)
                            ->fileAttachments(false)
                            ->required()
                            ->maxLength(20000),
                    ]),
                Block::make('cta')
                    ->label(fn (?array $state): string => ($name = BlogCta::query()->whereKey($state['cta_id'] ?? 0)->value('name'))
                        ? __('blog.admin.blocks.cta').' · '.$name
                        : __('blog.admin.blocks.cta'))
                    ->icon(Heroicon::OutlinedCursorArrowRays)
                    ->columns(2)
                    ->schema([
                        Select::make('cta_id')
                            ->label(__('blog.admin.blocks.cta_pick'))
                            ->helperText(__('blog.admin.blocks.cta_help'))
                            ->options(fn (): array => self::ctaOptions())
                            ->searchable()
                            ->required(),
                        Select::make('style')
                            ->label(__('blog.admin.blocks.cta_style'))
                            ->placeholder(__('blog.admin.blocks.cta_style_default'))
                            ->options(BlogCtaStyle::class),
                    ]),
                Block::make('image')
                    ->label(__('blog.admin.blocks.image'))
                    ->icon(Heroicon::OutlinedPhoto)
                    ->columns(2)
                    ->schema([
                        PlatformImageUpload::make('path', PlatformMedia::BLOG_DIRECTORY)
                            ->hiddenLabel()
                            ->required()
                            ->columnSpanFull(),
                        TextInput::make('alt')
                            ->label(__('blog.admin.blocks.image_alt'))
                            ->helperText(__('blog.admin.blocks.image_alt_help'))
                            ->required()
                            ->maxLength(200),
                        TextInput::make('caption')
                            ->label(__('blog.admin.blocks.image_caption'))
                            ->maxLength(300),
                        Toggle::make('wide')
                            ->label(__('blog.admin.blocks.image_wide')),
                    ]),
                Block::make('callout')
                    ->label(__('blog.admin.blocks.callout'))
                    ->icon(Heroicon::OutlinedLightBulb)
                    ->columns(2)
                    ->schema([
                        Select::make('tone')
                            ->label(__('blog.admin.blocks.callout_tone'))
                            ->options(collect(BlogBody::CALLOUT_TONES)->mapWithKeys(fn (string $tone): array => [$tone => __("blog.admin.blocks.tones.{$tone}")])->all())
                            ->default('tip')
                            ->required(),
                        TextInput::make('title')
                            ->label(__('blog.admin.blocks.callout_title'))
                            ->maxLength(120),
                        Textarea::make('markdown')
                            ->label(__('blog.admin.blocks.callout_text'))
                            ->helperText(__('blog.admin.blocks.markdown_hint'))
                            ->rows(3)
                            ->required()
                            ->maxLength(4000)
                            ->columnSpanFull(),
                    ]),
                Block::make('quote')
                    ->label(__('blog.admin.blocks.quote'))
                    ->icon(Heroicon::OutlinedChatBubbleBottomCenterText)
                    ->schema([
                        Textarea::make('text')
                            ->label(__('blog.admin.blocks.quote_text'))
                            ->rows(3)
                            ->required()
                            ->maxLength(1000),
                        TextInput::make('cite')
                            ->label(__('blog.admin.blocks.quote_cite'))
                            ->maxLength(160),
                    ]),
                Block::make('faq')
                    ->label(__('blog.admin.blocks.faq'))
                    ->icon(Heroicon::OutlinedQuestionMarkCircle)
                    ->schema([
                        Repeater::make('items')
                            ->hiddenLabel()
                            ->helperText(__('blog.admin.blocks.faq_help'))
                            ->schema([
                                TextInput::make('question')
                                    ->label(__('blog.admin.blocks.faq_question'))
                                    ->required()
                                    ->maxLength(255),
                                Textarea::make('answer')
                                    ->label(__('blog.admin.blocks.faq_answer'))
                                    ->helperText(__('blog.admin.blocks.markdown_hint'))
                                    ->rows(3)
                                    ->required()
                                    ->maxLength(4000),
                            ])
                            ->itemLabel(fn (array $state): ?string => $state['question'] ?? null)
                            ->collapsible()
                            ->minItems(1)
                            ->maxItems(BlogBody::MAX_FAQ_ITEMS)
                            ->addActionLabel(__('blog.admin.blocks.faq_add')),
                    ]),
            ]);
    }

    private static function publishingSection(): Section
    {
        return Section::make(__('blog.admin.posts.sections.publishing'))
            ->icon(Heroicon::OutlinedCalendarDays)
            ->schema([
                Select::make('status')
                    ->label(__('blog.admin.fields.status'))
                    ->options(BlogPostStatus::class)
                    ->default(BlogPostStatus::Draft)
                    ->required()
                    ->live(),
                DateTimePicker::make('published_at')
                    ->label(__('blog.admin.fields.published_at'))
                    ->helperText(__('blog.admin.fields.published_at_help'))
                    ->seconds(false)
                    ->native(false),
                Select::make('blog_category_id')
                    ->label(__('blog.admin.fields.category'))
                    ->options(fn (): array => self::categoryOptions())
                    ->searchable(),
                TextInput::make('author_name')
                    ->label(__('blog.admin.fields.author_name'))
                    ->helperText(__('blog.admin.fields.author_name_help'))
                    ->maxLength(120),
                Toggle::make('is_featured')
                    ->label(__('blog.admin.fields.is_featured'))
                    ->helperText(__('blog.admin.fields.is_featured_help')),
                PlatformImageUpload::make('cover_image_path', PlatformMedia::BLOG_DIRECTORY)
                    ->label(__('blog.admin.fields.cover'))
                    ->helperText(__('blog.admin.fields.cover_help'))
                    ->imageAspectRatio('16:9')
                    ->automaticallyCropImagesToAspectRatio(),
            ]);
    }

    private static function placementSection(): Section
    {
        $cta = fn (string $field, string $label, string $help): Select => Select::make($field)
            ->label(__("blog.admin.placements.{$label}"))
            ->helperText(__("blog.admin.posts.placement_help.{$help}"))
            ->placeholder(__('blog.admin.posts.no_cta'))
            ->options(fn (): array => self::ctaOptions())
            // A new post starts with the placement of the last one written.
            ->default(fn (): ?int => BlogPost::query()->latest('id')->value($field))
            ->searchable();

        return Section::make(__('blog.admin.posts.sections.placement'))
            ->description(__('blog.admin.posts.sections.placement_help'))
            ->icon(Heroicon::OutlinedViewColumns)
            ->schema([
                $cta('right_cta_id', 'right', 'right'),
                $cta('left_cta_id', 'left', 'left'),
                $cta('end_cta_id', 'end', 'end'),
                Toggle::make('mobile_bar')
                    ->label(__('blog.admin.placements.mobile_bar'))
                    ->helperText(__('blog.admin.posts.placement_help.mobile_bar'))
                    ->default(true),
                Toggle::make('show_toc')
                    ->label(__('blog.admin.fields.show_toc'))
                    ->helperText(__('blog.admin.fields.show_toc_help'))
                    ->default(true),
            ]);
    }

    /**
     * @return array<int, string>
     */
    private static function ctaOptions(): array
    {
        return BlogCta::query()
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get(['id', 'name', 'is_active'])
            ->mapWithKeys(fn (BlogCta $cta): array => [$cta->id => $cta->is_active ? $cta->name : $cta->name.' ('.__('blog.admin.inactive').')'])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private static function categoryOptions(): array
    {
        return BlogCategory::query()
            ->with('translations')
            ->orderBy('sort_order')
            ->get()
            ->mapWithKeys(fn (BlogCategory $category): array => [$category->id => (string) $category->translate()?->name])
            ->all();
    }
}
