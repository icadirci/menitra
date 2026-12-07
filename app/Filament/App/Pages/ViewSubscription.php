<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Enums\DesktopDeviceRole;
use App\Enums\PaymentStatus;
use App\Enums\PlanFeature;
use App\Filament\App\Navigation\AppNavigationGroup;
use App\Filament\App\Resources\Team\TeamMemberResource;
use App\Filament\App\Support\ServiceCall;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\RestaurantAppSetting;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\BankTransferService;
use App\Services\Billing\BillingCalculator;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\RestaurantAppService;
use App\Services\Shop\ShopCart;
use App\Services\Subscription\FeatureGate;
use App\Support\Billing\RestaurantAppSelection;
use App\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Subscription overview: plan, status, key dates, plan limits with current
 * usage, the restaurant app add-on, the "pay / renew" entry (Checkout) and
 * the payment history with receipts. Payments are applied by
 * PaymentProcessor through SubscriptionService; the only changes made here
 * are the owner's own add-on changes that cost nothing (RestaurantAppService:
 * the trial choice, a period-end decrease or removal, the covered branches). ?payment={public_id} (the
 * provider's return) shows that payment's outcome, read through the tenant
 * scope. Owner-only (TenantPolicy::manageSettings).
 */
class ViewSubscription extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|UnitEnum|null $navigationGroup = AppNavigationGroup::Business;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static ?int $navigationSort = 40;

    protected static ?string $slug = 'subscription';

    /** The provider's return: which payment to report on. */
    #[Url]
    #[Locked]
    public ?string $payment = null;

    private ?Subscription $subscription = null;

    private bool $loaded = false;

    public static function canAccess(): bool
    {
        $context = app(TenantContext::class);
        $user = auth()->user();

        return $context->check()
            && $user instanceof User
            && $user->can('manageSettings', $context->tenant());
    }

    public static function getNavigationLabel(): string
    {
        return __('panels.app.subscription.navigation');
    }

    public function getTitle(): string
    {
        return __('panels.app.subscription.title');
    }

    protected function getHeaderActions(): array
    {
        $checkout = app(CheckoutService::class);
        $eligibility = $checkout->eligibility();
        // The upgrade button preselects the first higher plan; the extension keeps the current one.
        $upgradePlan = $eligibility->canUpgrade
            ? collect($checkout->payablePlans($eligibility))->first(fn (Plan $plan): bool => $checkout->isUpgrade($eligibility, $plan))
            : null;

        return [
            Action::make('upgrade')
                ->label(__('billing.actions.upgrade'))
                ->icon(Heroicon::OutlinedArrowTrendingUp)
                ->url(Checkout::getUrl($upgradePlan !== null ? ['plan' => $upgradePlan->code] : []))
                ->color($eligibility->allowed ? 'gray' : 'primary')
                ->visible($upgradePlan !== null),
            Action::make('pay')
                ->label(match (true) {
                    $eligibility->subscription?->isComplimentary() === true => __('billing.actions.choose_paid_plan'),
                    $eligibility->isActivePeriod() => __('billing.actions.extend'),
                    default => __('billing.actions.pay'),
                })
                ->icon($eligibility->isActivePeriod() ? Heroicon::OutlinedCalendarDays : Heroicon::OutlinedCreditCard)
                ->url(Checkout::getUrl($eligibility->isActivePeriod() && $eligibility->subscription?->plan !== null ? ['plan' => $eligibility->subscription->plan->code] : []))
                ->color($eligibility->allowed ? 'primary' : 'gray')
                ->disabled(! $eligibility->allowed)
                ->tooltip($eligibility->allowed ? null : __('billing.errors.'.($eligibility->reason ?? 'not_allowed'), [
                    'date' => $eligibility->opensAt?->setTimezone('Europe/Istanbul')->locale(app()->getLocale())->isoFormat('LL'),
                ])),
            Action::make('billingDetails')
                ->label(__('billing.actions.billing_details'))
                ->icon(Heroicon::OutlinedIdentification)
                ->color('gray')
                ->url(ManageBillingProfile::getUrl()),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(Payment::query()->with(['plan.translations', 'restaurantApp'])->whereNull('shop_order_id')->whereIn('status', [PaymentStatus::Succeeded, PaymentStatus::Failed]))
            ->heading(__('billing.history.heading'))
            ->defaultSort('created_at', 'desc')
            ->paginated([10, 25])
            ->emptyStateHeading(__('billing.history.empty'))
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('billing.history.columns.date'))
                    ->formatStateUsing(fn (Payment $record): string => $this->date($record->paid_at ?? $record->failed_at ?? $record->created_at->toImmutable())),
                TextColumn::make('plan_id')
                    ->label(__('billing.history.columns.plan'))
                    ->formatStateUsing(fn (Payment $record): string => ($record->plan?->translate()?->name ?? $record->plan?->code).' · '.$record->periodLabel()
                        .($record->restaurantApp !== null ? ' + '.__('restaurant_app.checkout.section') : '')),
                TextColumn::make('amount')
                    ->label(__('billing.history.columns.amount'))
                    ->formatStateUsing(fn (Payment $record): string => $record->money()->format()),
                TextColumn::make('status')
                    ->label(__('billing.history.columns.status'))
                    ->badge()
                    ->formatStateUsing(fn (Payment $record): string => $record->status->label())
                    ->color(fn (Payment $record): string => $record->status->color()),
                TextColumn::make('receipt_number')
                    ->label(__('billing.history.columns.receipt'))
                    ->placeholder('—'),
            ])
            ->recordActions([
                Action::make('receipt')
                    ->label(__('billing.history.receipt'))
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->visible(fn (Payment $record): bool => $record->isSucceeded())
                    ->url(fn (Payment $record): string => ViewReceipt::getUrl(['payment' => $record->public_id])),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        $subscription = $this->subscription();
        $result = $this->paymentResult() ?? $this->openTransferCallout();

        if ($subscription === null) {
            return $schema->components(array_values(array_filter([
                $result,
                Section::make(__('panels.app.subscription.none.title'))
                    ->schema([Text::make(__('panels.app.subscription.none.body'))]),
                EmbeddedTable::make(),
            ])));
        }

        return $schema->components(array_values(array_filter([
            $result,
            $subscription->isLive() ? null : Section::make(__('panels.app.subscription.expired.title'))
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->schema([Text::make(__('panels.app.subscription.expired.body'))]),
            Section::make(__('panels.app.subscription.sections.plan'))
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextEntry::make('plan')
                        ->label(__('panels.app.subscription.fields.plan'))
                        ->state($subscription->plan?->translate()?->name ?? $subscription->plan?->code),
                    TextEntry::make('status')
                        ->label(__('panels.app.subscription.fields.status'))
                        ->state($subscription->status->label())
                        ->badge()
                        ->color($subscription->status->color()),
                    TextEntry::make('access_until')
                        ->label(__('panels.app.subscription.fields.access_until'))
                        ->state($this->date($subscription->accessUntil()))
                        ->helperText($subscription->isComplimentary()
                            ? __('panels.app.subscription.fields.access_until_complimentary_help')
                            : __('panels.app.subscription.fields.access_until_help')),
                    ...$this->dateEntries($subscription),
                ]),
            $this->restaurantAppSection($subscription),
            Section::make(__('panels.app.subscription.sections.limits'))
                ->description(__('panels.app.subscription.sections.limits_help'))
                ->columns(['default' => 1, 'md' => 3])
                ->schema($this->limitEntries()),
            EmbeddedTable::make(),
            Section::make()
                ->schema([Text::make(__('billing.subscription_note'))]),
        ])));
    }

    /**
     * The add-on: configuration, device limits, covered branches, a
     * scheduled change and the owner's actions. Hidden while it is neither
     * offered nor taken.
     */
    private function restaurantAppSection(Subscription $subscription): ?Section
    {
        $app = $subscription->isLive() ? $subscription->restaurantApp : null;

        if ($app === null && (! $subscription->isLive() || ! RestaurantAppSetting::current()->is_public)) {
            return null;
        }

        $service = app(RestaurantAppService::class);
        $trial = $service->canChoose($subscription);
        $paid = $service->canScheduleDecrease($subscription);
        $active = app(CheckoutService::class)->eligibility()->isActivePeriod();

        $section = Section::make(__('restaurant_app.subscription.title'))
            ->key('restaurantApp')
            ->description(match (true) {
                $app === null => __('restaurant_app.subscription.none'),
                $trial => __('restaurant_app.subscription.trial_unlimited'),
                default => null,
            })
            ->icon(Heroicon::OutlinedDeviceTablet)
            ->headerActions(array_values(array_filter([
                $trial ? $this->chooseAppAction($app?->selection(), $subscription) : null,
                ! $trial && ($active || $app === null) ? Action::make('addToApp')
                    ->label($app === null ? __('restaurant_app.subscription.actions.add') : __('restaurant_app.subscription.actions.increase'))
                    ->icon(Heroicon::OutlinedPlusCircle)
                    ->url(Checkout::getUrl($active && $subscription->plan !== null ? ['plan' => $subscription->plan->code] : [])) : null,
                $paid ? $this->decreaseAppAction($app->selection()) : null,
                $paid && $app->hasPendingChange() ? Action::make('withdrawAppChange')
                    ->label(__('restaurant_app.subscription.actions.withdraw'))
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->action(function (): void {
                        abort_unless(static::canAccess(), 403);
                        ServiceCall::run(fn () => app(RestaurantAppService::class)->withdrawScheduledChange($this->user()), statePath: null);
                        Notification::make()->success()->title(__('restaurant_app.subscription.notifications.withdrawn'))->send();
                    }) : null,
                $app !== null ? $this->appLocationsAction($app->branches, $app->locations->modelKeys()) : null,
            ])));

        if ($app === null) {
            return $section->schema([]);
        }

        $rates = $app->rates();
        $selection = $app->selection();
        $limit = fn (DesktopDeviceRole $role): string => $trial
            ? __('restaurant_app.subscription.unlimited_in_trial', ['count' => $rates->deviceLimit($selection, $role)])
            : (string) $rates->deviceLimit($selection, $role);

        return $section
            ->columns(['default' => 1, 'md' => 4])
            ->schema(array_values(array_filter([
                TextEntry::make('app_branches')
                    ->label(__('restaurant_app.subscription.fields.branches'))
                    ->state((string) $app->branches),
                TextEntry::make('app_pos')
                    ->label(__('restaurant_app.subscription.fields.pos'))
                    ->state($limit(DesktopDeviceRole::Pos)),
                TextEntry::make('app_waiter')
                    ->label(__('restaurant_app.subscription.fields.waiter'))
                    ->state($limit(DesktopDeviceRole::Waiter)),
                TextEntry::make('app_kitchen')
                    ->label(__('restaurant_app.subscription.fields.kitchen'))
                    ->state($limit(DesktopDeviceRole::Kitchen)),
                TextEntry::make('app_locations')
                    ->label(__('restaurant_app.subscription.fields.locations'))
                    ->state($app->locations->map(fn ($location): string => $location->translate()?->name ?? $location->slug)->implode(', ') ?: '—')
                    ->helperText($app->locations->count() < $app->branches ? __('restaurant_app.subscription.fields.locations_free', ['count' => $app->branches - $app->locations->count()]) : null)
                    ->columnSpanFull(),
                $app->hasPendingChange() ? Text::make($app->isPendingRemoval()
                    ? __('restaurant_app.subscription.pending_removal', ['date' => $this->date($app->pending_effective_at)])
                    : __('restaurant_app.subscription.pending_change', ['date' => $this->date($app->pending_effective_at), 'summary' => self::appSummary($app->pendingSelection())]))
                    ->icon(Heroicon::OutlinedClock)
                    ->color('warning')
                    ->columnSpanFull() : null,
            ])));
    }

    /**
     * Trial: add, change or remove the add-on at once (nothing is paid yet).
     */
    private function chooseAppAction(?RestaurantAppSelection $current, Subscription $subscription): Action
    {
        $max = $subscription->plan === null ? 0 : app(BillingCalculator::class)->maxAppBranches($subscription->plan);

        return Action::make('chooseApp')
            ->label($current === null ? __('restaurant_app.subscription.actions.add') : __('restaurant_app.subscription.actions.change'))
            ->icon($current === null ? Heroicon::OutlinedPlusCircle : Heroicon::OutlinedAdjustmentsHorizontal)
            ->modalHeading(__('restaurant_app.subscription.title'))
            ->modalDescription(__('restaurant_app.subscription.choose_help'))
            ->modalWidth('lg')
            ->fillForm([
                'enabled' => true,
                'branches' => $current->branches ?? 1,
                'pos' => $current->extraPos ?? 0,
                'waiter' => $current->extraWaiter ?? 0,
                'kitchen' => $current->extraKitchen ?? 0,
            ])
            ->schema([
                Toggle::make('enabled')->label(__('restaurant_app.register.add'))->live(),
                ...$this->quantityFields(['branches' => 1, 'pos' => 0, 'waiter' => 0, 'kitchen' => 0], $max, fn (Get $get): bool => (bool) $get('enabled')),
            ])
            ->action(function (array $data) use ($max): void {
                abort_unless(static::canAccess(), 403);
                $selection = ($data['enabled'] ?? false)
                    ? ServiceCall::run(fn () => self::selectionFrom($data, $max), statePath: null)
                    : null;
                ServiceCall::run(fn () => app(RestaurantAppService::class)->choose($this->user(), $selection), statePath: null);
                Notification::make()->success()->title(__('restaurant_app.subscription.notifications.saved'))->send();
            });
    }

    /**
     * Paid period: fewer branches or devices, or removal, from the period end.
     */
    private function decreaseAppAction(RestaurantAppSelection $current): Action
    {
        return Action::make('decreaseApp')
            ->label(__('restaurant_app.subscription.actions.decrease'))
            ->icon(Heroicon::OutlinedMinusCircle)
            ->color('gray')
            ->modalHeading(__('restaurant_app.subscription.actions.decrease'))
            ->modalDescription(__('restaurant_app.subscription.decrease_help'))
            ->modalWidth('lg')
            ->fillForm([
                'remove' => false,
                'branches' => $current->branches,
                'pos' => $current->extraPos,
                'waiter' => $current->extraWaiter,
                'kitchen' => $current->extraKitchen,
            ])
            ->schema([
                Toggle::make('remove')->label(__('restaurant_app.subscription.fields.remove'))->live(),
                ...$this->quantityFields(
                    ['branches' => 1, 'pos' => 0, 'waiter' => 0, 'kitchen' => 0],
                    $current->branches,
                    fn (Get $get): bool => ! $get('remove'),
                    ['branches' => $current->branches, 'pos' => $current->extraPos, 'waiter' => $current->extraWaiter, 'kitchen' => $current->extraKitchen],
                ),
            ])
            ->action(function (array $data) use ($current): void {
                abort_unless(static::canAccess(), 403);
                $selection = ($data['remove'] ?? false)
                    ? null
                    : ServiceCall::run(fn () => self::selectionFrom($data, $current->branches), statePath: null);
                ServiceCall::run(fn () => app(RestaurantAppService::class)->scheduleDecrease($this->user(), $selection), statePath: null);
                Notification::make()->success()->title(__('restaurant_app.subscription.notifications.scheduled'))->send();
            });
    }

    /**
     * @param  list<int>  $selected
     */
    private function appLocationsAction(int $branches, array $selected): Action
    {
        return Action::make('appLocations')
            ->label(__('restaurant_app.subscription.actions.locations'))
            ->icon(Heroicon::OutlinedBuildingStorefront)
            ->color('gray')
            ->modalHeading(__('restaurant_app.subscription.actions.locations'))
            ->modalWidth('md')
            ->fillForm(['location_ids' => $selected])
            ->schema([
                CheckboxList::make('location_ids')
                    ->label(__('restaurant_app.subscription.fields.locations'))
                    ->helperText(trans_choice('restaurant_app.subscription.locations_help', $branches, ['count' => $branches]))
                    ->options(fn (): array => TeamMemberResource::locationOptions())
                    ->required()
                    ->minItems(1)
                    ->maxItems($branches),
            ])
            ->action(function (array $data): void {
                abort_unless(static::canAccess(), 403);
                ServiceCall::run(fn () => app(RestaurantAppService::class)->chooseLocations($this->user(), array_values($data['location_ids'] ?? [])), statePath: null);
                Notification::make()->success()->title(__('restaurant_app.subscription.notifications.saved'))->send();
            });
    }

    /**
     * @param  array<string, int>  $min
     * @param  array<string, int>|null  $max  per field (decreases); else MAX_QUANTITY
     * @return list<Grid>
     */
    private function quantityFields(array $min, ?int $maxBranches, \Closure $visible, ?array $max = null): array
    {
        $labels = [
            'branches' => __('restaurant_app.register.branches'),
            'pos' => __('restaurant_app.register.extra_pos'),
            'waiter' => __('restaurant_app.register.extra_waiter'),
            'kitchen' => __('restaurant_app.register.extra_kitchen'),
        ];

        return [Grid::make(['default' => 1, 'sm' => 2])->schema(collect($labels)->map(fn (string $label, string $name): TextInput => TextInput::make($name)
            ->label($label)
            ->integer()
            ->required()
            ->minValue($min[$name])
            ->maxValue($max[$name] ?? ($name === 'branches' && $maxBranches !== null ? min($maxBranches, RestaurantAppSelection::MAX_QUANTITY) : RestaurantAppSelection::MAX_QUANTITY))
            ->visible($visible))->values()->all())];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function selectionFrom(array $data, ?int $maxBranches): RestaurantAppSelection
    {
        return RestaurantAppSelection::make($data['branches'] ?? null, $data['pos'] ?? 0, $data['waiter'] ?? 0, $data['kitchen'] ?? 0, $maxBranches);
    }

    /**
     * "2 branches · +1 till · +2 waiter devices" for notices and history.
     */
    public static function appSummary(RestaurantAppSelection $selection): string
    {
        return collect([
            trans_choice('restaurant_app.subscription.summary.branches', $selection->branches, ['count' => $selection->branches]),
            $selection->extraPos > 0 ? __('restaurant_app.subscription.summary.extra_pos', ['count' => $selection->extraPos]) : null,
            $selection->extraWaiter > 0 ? __('restaurant_app.subscription.summary.extra_waiter', ['count' => $selection->extraWaiter]) : null,
            $selection->extraKitchen > 0 ? __('restaurant_app.subscription.summary.extra_kitchen', ['count' => $selection->extraKitchen]) : null,
        ])->filter()->implode(' · ');
    }

    private function user(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * A bank transfer waiting for the money or for the platform's confirmation.
     */
    private function openTransferCallout(): ?Callout
    {
        $transfer = app(BankTransferService::class)->open(shop: false);

        if ($transfer === null) {
            return null;
        }

        $state = $transfer->transfer_notified_at === null ? 'awaiting' : 'notified';

        return Callout::make(__("billing.bank_transfer.states.{$state}.title"))
            ->description(__("billing.bank_transfer.states.{$state}.body", ['reference' => $transfer->transfer_reference]))
            ->icon(Heroicon::OutlinedBuildingLibrary)
            ->warning()
            ->columnSpanFull()
            ->actions([
                Action::make('openTransfer')
                    ->label(__('billing.bank_transfer.open.action'))
                    ->url(BankTransferPayment::getUrl(['payment' => $transfer->public_id])),
            ]);
    }

    /**
     * The outcome of the payment the provider just returned from.
     */
    private function paymentResult(): ?Callout
    {
        if ($this->payment === null || $this->payment === '') {
            return null;
        }

        $payment = Payment::query()->whereNull('shop_order_id')->where('public_id', $this->payment)->first();

        if ($payment === null) {
            return null;
        }

        $callout = Callout::make(__("billing.result.{$payment->status->value}.title"))
            ->description(__("billing.result.{$payment->status->value}.body", [
                'date' => $this->date($payment->period_ends_at),
            ]))
            ->columnSpanFull();

        // QR stands picked at registration wait in the cart until the plan is paid.
        if ($payment->isSucceeded() && app(ShopCart::class)->quantity() > 0) {
            $callout->actions([
                Action::make('finishStandOrder')
                    ->label(__('shop.actions.finish_order'))
                    ->icon(Heroicon::OutlinedShoppingCart)
                    ->url(ShopCheckout::getUrl()),
            ]);
        }

        return match ($payment->status) {
            PaymentStatus::Succeeded => $callout->success(),
            PaymentStatus::Pending => $callout->info(),
            default => $callout->danger(),
        };
    }

    /**
     * @return list<TextEntry>
     */
    private function dateEntries(Subscription $subscription): array
    {
        $dates = [
            'trial_ends_at' => $subscription->trial_ends_at,
            // A complimentary period's end is already shown as "menu stays online until".
            'current_period_ends_at' => $subscription->isComplimentary() ? null : $subscription->current_period_ends_at,
            'grace_ends_at' => $subscription->grace_ends_at,
            'ended_at' => $subscription->ended_at,
        ];

        $entries = [];

        foreach ($dates as $field => $value) {
            if ($value !== null) {
                $entries[] = TextEntry::make($field)
                    ->label(__("panels.app.subscription.fields.{$field}"))
                    ->state($this->date($value));
            }
        }

        if ($subscription->cancel_at_period_end) {
            $entries[] = TextEntry::make('cancel_at_period_end')
                ->label(__('panels.app.subscription.fields.cancel_at_period_end'))
                ->state(__('panels.app.subscription.fields.cancel_at_period_end_yes'))
                ->color('warning');
        }

        return $entries;
    }

    /**
     * @return list<TextEntry|IconEntry>
     */
    private function limitEntries(): array
    {
        $gate = app(FeatureGate::class);
        $tenant = $this->tenant();
        $entries = [];

        foreach (PlanFeature::cases() as $feature) {
            $limit = $gate->limit($tenant, $feature);

            if ($feature->isBoolean()) {
                $entries[] = IconEntry::make($feature->value)
                    ->label($feature->label())
                    ->state($limit === null || $limit >= 1)
                    ->boolean();

                continue;
            }

            $limitText = $limit === null ? __('plans.unlimited') : (string) $limit;

            $entries[] = TextEntry::make($feature->value)
                ->label($feature->label())
                ->state($gate->tracksUsage($feature)
                    ? __('plans.usage', ['used' => $gate->usage($tenant, $feature), 'limit' => $limitText])
                    : $limitText);
        }

        return $entries;
    }

    /**
     * Timestamps are stored in UTC; the business has no timezone of its own
     * (locations do), so dates are shown in the primary market's timezone.
     */
    private function date(?CarbonImmutable $value): string
    {
        return $value === null
            ? '—'
            : $value->setTimezone('Europe/Istanbul')->locale(app()->getLocale())->isoFormat('LL');
    }

    /**
     * The most recent subscription, read through the tenant scope: the live
     * one, or the last ended (expired) one so its state can be explained.
     */
    private function subscription(): ?Subscription
    {
        if (! $this->loaded) {
            $this->subscription = Subscription::query()
                ->with(['plan.translations', 'restaurantApp.locations.translations'])
                ->latest('id')
                ->first();
            $this->loaded = true;
        }

        return $this->subscription;
    }

    private function tenant(): Tenant
    {
        return app(TenantContext::class)->tenant();
    }
}
