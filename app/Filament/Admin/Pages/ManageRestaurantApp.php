<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Navigation\AdminNavigationGroup;
use App\Filament\App\Forms\MoneyInput;
use App\Models\RestaurantAppSetting;
use App\Models\User;
use App\Support\Money;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Prices of the "Restoran & Kafe Uygulaması" add-on shown on the marketing
 * site and charged at checkout (new purchases; running periods keep the rates
 * they were bought at). Super admins only (RestaurantAppSettingPolicy),
 * checked in canAccess() and again in save().
 */
class ManageRestaurantApp extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Subscriptions;

    protected static ?int $navigationSort = 20;

    protected static ?string $slug = 'restaurant-app';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->can('update', RestaurantAppSetting::class);
    }

    public static function getNavigationLabel(): string
    {
        return __('restaurant_app.admin.title');
    }

    public function getTitle(): string
    {
        return __('restaurant_app.admin.title');
    }

    public function getSubheading(): ?string
    {
        return __('restaurant_app.admin.subheading');
    }

    public function mount(): void
    {
        $settings = RestaurantAppSetting::current();

        $this->form->fill($settings->only($settings->getFillable()));
    }

    public function form(Schema $schema): Schema
    {
        $count = fn (string $name): TextInput => TextInput::make($name)
            ->label(__("restaurant_app.admin.{$name}"))
            ->required()
            ->integer()
            ->minValue(0)
            ->maxValue(50);

        return $schema
            ->statePath('data')
            ->components([
                Section::make(__('restaurant_app.admin.visibility'))
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        Toggle::make('is_public')
                            ->label(__('restaurant_app.admin.is_public'))
                            ->helperText(__('restaurant_app.admin.is_public_help')),
                        Toggle::make('is_early_access')
                            ->label(__('restaurant_app.admin.is_early_access'))
                            ->helperText(__('restaurant_app.admin.is_early_access_help')),
                    ]),
                Section::make(__('restaurant_app.admin.prices'))
                    ->description(__('restaurant_app.admin.prices_help'))
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        MoneyInput::make('monthly_amount')
                            ->label(__('restaurant_app.admin.monthly_amount'))
                            ->required()
                            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (is_string($value) && Money::isValidDecimalString($value) && Money::fromDecimalString($value)->minor <= 0) {
                                    $fail(__('restaurant_app.admin.monthly_amount_positive'));
                                }
                            }),
                        MoneyInput::make('additional_branch_amount')
                            ->label(__('restaurant_app.admin.additional_branch_amount'))
                            ->helperText(__('restaurant_app.admin.additional_branch_amount_help'))
                            ->required(),
                        TextInput::make('yearly_months')
                            ->label(__('restaurant_app.admin.yearly_months'))
                            ->helperText(__('restaurant_app.admin.yearly_months_help'))
                            ->required()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(12),
                        MoneyInput::make('extra_pos_amount')->label(__('restaurant_app.admin.extra_pos_amount'))->required(),
                        MoneyInput::make('extra_waiter_amount')->label(__('restaurant_app.admin.extra_waiter_amount'))->required(),
                        MoneyInput::make('extra_kitchen_amount')->label(__('restaurant_app.admin.extra_kitchen_amount'))->required(),
                    ]),
                Section::make(__('restaurant_app.admin.included'))
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        $count('included_pos_devices'),
                        $count('included_waiter_devices'),
                        $count('included_kitchen_displays'),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label(__('panels.admin.site_settings.save'))->submit('save'),
                    ]),
                ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        RestaurantAppSetting::current()->fill($this->form->getState())->save();

        Notification::make()->success()->title(__('admin.notifications.saved'))->send();
    }
}
