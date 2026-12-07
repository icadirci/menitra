<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Enums\BillingInterval;
use App\Enums\PaymentMethod;
use App\Exceptions\CheckoutNotAllowedException;
use App\Models\DesktopDevice;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\RestaurantAppSetting;
use App\Models\Tenant;
use App\Models\TenantBillingProfile;
use App\Models\User;
use App\Services\Billing\BankTransferService;
use App\Services\Billing\BillingCalculator;
use App\Services\Billing\BillingProfileService;
use App\Services\Billing\BillingQuote;
use App\Services\Billing\CheckoutEligibility;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentMethods;
use App\Services\Billing\UpgradeQuote;
use App\Services\Desktop\DeviceAllowanceService;
use App\Services\Marketing\MarketingContent;
use App\Services\Marketing\PricingPlan;
use App\Support\Billing\RestaurantAppRates;
use App\Support\Billing\RestaurantAppSelection;
use App\Support\MarketingUrl;
use App\Support\Money;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;

/**
 * Pay / renew / upgrade (docs/architecture/subscriptions.md § Payments).
 *
 * Billing period toggle with the yearly advantage and the number of years
 * (multi-year payments; also extends a running subscription), plan cards (price, the
 * per-month equivalent and saving of yearly billing, plan highlights, the
 * prorated amount of an upgrade), the restaurant app add-on (branches and
 * extra devices; during a paid period only more of it, as a prorated
 * upgrade: decreases are scheduled on the subscription page), billing
 * details and an order summary, then off to the provider's hosted payment
 * page (3-D Secure).
 *
 * What can be bought and the amount are decided by CheckoutService and
 * BillingCalculator; everything shown here is display only and recomputed
 * when the checkout starts. Owner-only (TenantPolicy::manageSettings),
 * checked again in the service.
 */
class Checkout extends Page
{
    protected static ?string $slug = 'subscription/checkout';

    protected static bool $shouldRegisterNavigation = false;

    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** Preselected plan code (registration's "pay now", the pricing page). */
    #[Url]
    public ?string $plan = null;

    private ?CheckoutEligibility $eligibility = null;

    /** @var list<Plan>|null */
    private ?array $plans = null;

    /** @var array<string, PricingPlan|null> */
    private array $display = [];

    /** @var array<string, UpgradeQuote> */
    private array $upgrades = [];

    private RestaurantAppSelection|false|null $currentApp = false;

    private ?bool $appOffered = null;

    /** @var array<string, Collection<int, DesktopDevice>> */
    private array $suspensions = [];

    private ?BillingCalculator $calculator = null;

    private ?int $maxYears = null;

    private TenantBillingProfile|false|null $profile = false;

    /** @var list<PaymentMethod>|null */
    private ?array $methods = null;

    private Payment|false|null $openTransfer = false;

    public static function canAccess(): bool
    {
        $context = app(TenantContext::class);
        $user = auth()->user();

        return $context->check()
            && $user instanceof User
            && $user->can('manageSettings', $context->tenant());
    }

    public function getTitle(): string
    {
        return match (true) {
            ! $this->eligibility()->isActivePeriod() => __('billing.checkout.title'),
            $this->eligibility()->allowed => __('billing.checkout.title_active'),
            default => __('billing.checkout.title_upgrade'),
        };
    }

    public function getSubheading(): ?string
    {
        return __('billing.checkout.subheading');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label(__('billing.actions.back_to_subscription'))
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(fn (): string => ViewSubscription::getUrl()),
        ];
    }

    public function mount(): void
    {
        $plans = $this->plans();
        $eligibility = $this->eligibility();
        $current = $eligibility->subscription?->plan;
        $selected = collect($plans)->first(fn (Plan $plan): bool => $plan->code === $this->plan)
            ?? collect($plans)->first(fn (Plan $plan): bool => $current !== null && $plan->is($current))
            ?? collect($plans)->first(fn (Plan $plan): bool => $plan->is_featured)
            ?? ($plans[0] ?? null);

        $intervals = $this->intervalsFor($selected);
        $preferred = $eligibility->fixedInterval?->value ?? BillingInterval::Yearly->value;

        $this->form->fill([
            'plan' => $selected?->code,
            'interval' => in_array($preferred, $intervals, true) ? $preferred : ($intervals[0] ?? BillingInterval::Monthly->value),
            'years' => 1,
            'method' => ($this->methods()[0] ?? PaymentMethod::Card)->value,
            'terms' => false,
            ...$this->appState($this->initialApp()),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $eligibility = $this->eligibility();
        $plans = $this->plans();
        $openTransfer = $this->openTransfer();
        $payable = ($eligibility->canPayAnything() || $this->canAddToApp()) && $plans !== [] && $this->methods() !== [] && $openTransfer === null;

        return $schema
            ->statePath('data')
            ->components([
                Hidden::make('plan')
                    ->required()
                    ->in(collect($plans)->pluck('code')->all()),
                Callout::make(__('billing.bank_transfer.open.title'))
                    ->description(__('billing.bank_transfer.open.body', ['reference' => $openTransfer?->transfer_reference]))
                    ->warning()
                    ->columnSpanFull()
                    ->actions([
                        Action::make('openTransfer')
                            ->label(__('billing.bank_transfer.open.action'))
                            ->url(fn (): ?string => $openTransfer !== null ? BankTransferPayment::getUrl(['payment' => $openTransfer->public_id]) : null),
                    ])
                    ->visible($openTransfer !== null),
                Callout::make(__('billing.checkout.not_open.title'))
                    ->description(__('billing.errors.method_unavailable'))
                    ->warning()
                    ->columnSpanFull()
                    ->visible($openTransfer === null && $this->methods() === []),
                Callout::make(__('billing.checkout.not_open.title'))
                    ->description(__('billing.errors.'.($eligibility->reason ?? 'not_allowed'), ['date' => $this->date($eligibility->opensAt)]))
                    ->warning()
                    ->columnSpanFull()
                    ->visible(! ($eligibility->canPayAnything() || $this->canAddToApp()) || $plans === []),
                $this->activePeriodCallout()?->visible($payable),
                Grid::make(['default' => 1, 'lg' => 3])
                    ->columnSpanFull()
                    ->visible($payable)
                    ->schema([
                        Group::make([
                            $this->intervalSection(),
                            $this->plansSection(),
                            $this->appSection(),
                            $this->billingSection(),
                        ])->columnSpan(['default' => 1, 'lg' => 2]),
                        Group::make([
                            $this->summarySection(),
                        ])->columnSpan(['default' => 1, 'lg' => 1]),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('pay'),
        ]);
    }

    /**
     * Runs outside any database transaction: the payment row must survive a
     * provider error, and no lock is held during the HTTP call.
     */
    public function pay(): void
    {
        abort_unless(static::canAccess(), 403);

        $data = $this->form->getState();
        $plan = $this->planByCode($data['plan'] ?? null);
        // An upgrade hides the interval field (hidden fields aren't in the state); it keeps the period's interval.
        $upgrade = $plan !== null && $this->isUpgrade($plan->code);
        $interval = $upgrade
            ? $this->eligibility()->fixedInterval
            : BillingInterval::tryFrom((string) ($data['interval'] ?? ''));
        // Hidden for monthly and upgrades; the service re-checks the number against its limit.
        $periods = ! $upgrade && $interval === BillingInterval::Yearly ? (int) ($data['years'] ?? 1) : 1;
        // Hidden when only one method is on; the service re-checks that it is enabled.
        $method = PaymentMethod::tryFrom((string) ($data['method'] ?? '')) ?? ($this->methods()[0] ?? PaymentMethod::Card);
        $user = auth()->user();

        try {
            $app = $this->requestedApp($data, $plan, strict: true);
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title(collect($exception->errors())->flatten()->first())->send();

            return;
        }

        if ($plan === null || $interval === null || ! $user instanceof User) {
            Notification::make()->danger()->title(__('billing.errors.plan_not_allowed'))->send();

            return;
        }

        try {
            $url = app(CheckoutService::class)->start($this->tenant(), $user, $plan, $interval, (string) request()->ip(), app()->getLocale(), $periods, $method, $app);
        } catch (CheckoutNotAllowedException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        }

        $this->redirect($url);
    }

    /**
     * Restaurant app add-on: on/off, branches and extra devices (quantities
     * only). During a paid period the current add-on can only grow here.
     */
    private function appSection(): Section
    {
        $active = $this->eligibility()->isActivePeriod();
        $current = $this->currentApp();
        $locked = $active && $current !== null;
        $rates = RestaurantAppRates::current();
        $quantity = fn (string $name, string $label, int $min): TextInput => TextInput::make($name)
            ->label($label)
            ->integer()
            ->minValue($min)
            ->maxValue(RestaurantAppSelection::MAX_QUANTITY)
            ->required()
            ->live(onBlur: true)
            ->visible(fn (Get $get): bool => $locked || (bool) $get('app_enabled'));

        return Section::make(__('restaurant_app.checkout.section'))
            ->description($active ? __('restaurant_app.checkout.section_help_active') : __('restaurant_app.checkout.section_help'))
            ->icon(Heroicon::OutlinedDeviceTablet)
            ->visible(fn (): bool => $this->appOffered())
            ->schema([
                Toggle::make('app_enabled')
                    ->label(__('restaurant_app.register.add'))
                    ->helperText(__('restaurant_app.register.add_help', [
                        'pos' => $rates->includedPos,
                        'waiters' => $rates->includedWaiter,
                        'kitchen' => $rates->includedKitchen,
                    ]))
                    ->disabled($locked)
                    ->live(),
                Grid::make(['default' => 1, 'sm' => 2])->schema([
                    $quantity('app_branches', __('restaurant_app.register.branches'), $locked ? $current->branches : 1)
                        ->maxValue(fn (Get $get): int => min(RestaurantAppSelection::MAX_QUANTITY, $this->maxAppBranches($get('plan')) ?? RestaurantAppSelection::MAX_QUANTITY)),
                    $quantity('app_pos', __('restaurant_app.register.extra_pos'), $locked ? $current->extraPos : 0),
                    $quantity('app_waiter', __('restaurant_app.register.extra_waiter'), $locked ? $current->extraWaiter : 0),
                    $quantity('app_kitchen', __('restaurant_app.register.extra_kitchen'), $locked ? $current->extraKitchen : 0),
                ]),
                Text::make(__('restaurant_app.register.single_branch'))
                    ->icon(Heroicon::OutlinedInformationCircle)
                    ->color('gray')
                    ->visible(fn (Get $get): bool => ($locked || (bool) $get('app_enabled')) && $this->maxAppBranches($get('plan')) === 1),
                Callout::make(__('restaurant_app.checkout.suspend_title'))
                    ->description(fn (Get $get): ?string => $this->suspensionText($get))
                    ->warning()
                    ->visible(fn (Get $get): bool => $this->suspensionText($get) !== null),
                Text::make(fn (): ?string => $this->pendingAppText())
                    ->icon(Heroicon::OutlinedClock)
                    ->color('warning')
                    ->visible(fn (): bool => $this->pendingAppText() !== null),
                Text::make($active ? __('restaurant_app.checkout.decrease_note') : __('restaurant_app.checkout.devices_note'))
                    ->icon(Heroicon::OutlinedInformationCircle)
                    ->color('gray')
                    ->size(TextSize::Small)
                    ->visible(fn (Get $get): bool => $locked || (bool) $get('app_enabled')),
            ]);
    }

    /**
     * The add-on the owner asks for, as the service expects it: without a
     * paid period the choice as shown (null = none); during one null keeps
     * the add-on, anything else must be more of it. Strict for paying
     * (ValidationException), lenient for the live summary.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function requestedApp(array $data, ?Plan $plan, bool $strict = false): ?RestaurantAppSelection
    {
        if (! $this->appOffered()) {
            return null;
        }

        $active = $this->eligibility()->isActivePeriod();
        $current = $this->currentApp();
        $enabled = ($active && $current !== null) || filter_var($data['app_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (! $enabled) {
            return null;
        }

        $max = $plan === null ? null : $this->calculator()->maxAppBranches($plan);
        $branches = $data['app_branches'] ?? 1;

        if (! $strict && $max !== null && is_numeric($branches)) {
            $branches = (string) min((int) $branches, max(1, $max));
        }

        try {
            $selection = RestaurantAppSelection::make($branches, $data['app_pos'] ?? 0, $data['app_waiter'] ?? 0, $data['app_kitchen'] ?? 0, $max);
        } catch (ValidationException $exception) {
            if ($strict) {
                throw $exception;
            }

            return null;
        }

        return $active && $current !== null && $selection->equals($current) ? null : $selection;
    }

    /**
     * What the payment would buy of the add-on for $plan (the service's
     * rule); a refused decrease falls back to keeping the add-on.
     */
    private function targetApp(Plan $plan): ?RestaurantAppSelection
    {
        $service = app(CheckoutService::class);

        try {
            return $service->targetRestaurantApp($this->eligibility(), $plan, $this->requestedApp($this->data ?? [], $plan));
        } catch (CheckoutNotAllowedException) {
            return $service->targetRestaurantApp($this->eligibility(), $plan, null);
        }
    }

    private function currentApp(): ?RestaurantAppSelection
    {
        if ($this->currentApp === false) {
            $this->currentApp = $this->eligibility()->subscription?->restaurantApp?->selection();
        }

        return $this->currentApp;
    }

    /**
     * Preselected: the add-on the subscription has (the trial choice, or the
     * running period's).
     */
    private function initialApp(): ?RestaurantAppSelection
    {
        return $this->appOffered() ? $this->currentApp() : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function appState(?RestaurantAppSelection $app): array
    {
        return [
            'app_enabled' => $app !== null,
            'app_branches' => $app->branches ?? 1,
            'app_pos' => $app->extraPos ?? 0,
            'app_waiter' => $app->extraWaiter ?? 0,
            'app_kitchen' => $app->extraKitchen ?? 0,
        ];
    }

    /**
     * Offered while it is public; a business that has it keeps seeing it.
     */
    private function appOffered(): bool
    {
        return $this->appOffered ??= RestaurantAppSetting::current()->is_public || $this->currentApp() !== null;
    }

    /**
     * Paid up to the prepaid limit with no higher plan: more of the add-on
     * is still a prorated upgrade of the current plan.
     */
    private function canAddToApp(): bool
    {
        $eligibility = $this->eligibility();

        return $eligibility->isActivePeriod() && ! $eligibility->allowed && $this->appOffered();
    }

    private function maxAppBranches(?string $code): ?int
    {
        $plan = $this->planByCode($code);

        return $plan === null ? null : $this->calculator()->maxAppBranches($plan);
    }

    /**
     * Paired devices that would stop working with what this payment buys:
     * over the per-role limits, outside the covered branches, or all of them
     * when the add-on is dropped. Professional warning before paying
     * (decided 2026-12-07); DeviceAllowanceService suspends them once paid.
     */
    private function suspensionText(Get $get): ?string
    {
        $plan = $this->planByCode($get('plan'));

        if ($plan === null) {
            return null;
        }

        $target = $this->targetApp($plan);
        $key = json_encode($target?->toArray());
        $devices = $this->suspensions[$key] ??= app(DeviceAllowanceService::class)->wouldSuspend($target);

        if ($devices->isEmpty()) {
            return null;
        }

        if ($target === null) {
            return trans_choice('restaurant_app.checkout.suspend_all', $devices->count(), ['count' => $devices->count()]);
        }

        return __('restaurant_app.checkout.suspend_some', [
            'devices' => $devices->map(fn ($device): string => $device->name.' ('.$device->role->label().', '.($device->location?->translate()?->name ?? '').')')->implode(', '),
        ]);
    }

    private function pendingAppText(): ?string
    {
        $row = $this->eligibility()->subscription?->restaurantApp;

        if ($row === null || ! $row->hasPendingChange()) {
            return null;
        }

        $date = $this->date($row->pending_effective_at);

        return $row->isPendingRemoval()
            ? __('restaurant_app.subscription.pending_removal', ['date' => $date])
            : __('restaurant_app.subscription.pending_change', ['date' => $date, 'summary' => ViewSubscription::appSummary($row->pendingSelection())]);
    }

    private function activePeriodCallout(): ?Callout
    {
        $eligibility = $this->eligibility();
        $subscription = $eligibility->subscription;

        if (! $eligibility->isActivePeriod() || $subscription === null) {
            return null;
        }

        $body = collect([
            $eligibility->canUpgrade ? __('billing.checkout.active.upgrade_help') : null,
            $eligibility->allowed
                ? __('billing.checkout.active.extend_open')
                : __('billing.errors.prepaid_limit', ['date' => $this->date($eligibility->opensAt)]),
        ])->filter()->implode(' ');

        return Callout::make(__('billing.checkout.active.title', [
            'plan' => $subscription->plan?->translate()?->name ?? $subscription->plan?->code,
            'interval' => $eligibility->fixedInterval?->label(),
            'date' => $this->date($subscription->current_period_ends_at),
        ]))
            ->description($body)
            ->icon(Heroicon::OutlinedInformationCircle)
            ->info()
            ->columnSpanFull();
    }

    private function intervalSection(): Section
    {
        return Section::make(__('billing.checkout.sections.interval'))
            ->icon(Heroicon::OutlinedCalendarDays)
            ->schema([
                ToggleButtons::make('interval')
                    ->hiddenLabel()
                    ->options(fn (Get $get): array => collect(BillingInterval::cases())
                        ->mapWithKeys(fn (BillingInterval $interval): array => [$interval->value => $this->intervalLabel($interval, $this->planByCode($get('plan')))])
                        ->all())
                    ->icons([
                        BillingInterval::Monthly->value => Heroicon::OutlinedCalendar,
                        BillingInterval::Yearly->value => Heroicon::OutlinedSparkles,
                    ])
                    ->disableOptionWhen(fn (string $value, Get $get): bool => ! in_array($value, $this->intervalsFor($this->planByCode($get('plan'))), true))
                    ->in(fn (Get $get): array => $this->intervalsFor($this->planByCode($get('plan'))))
                    ->grouped()
                    ->required()
                    ->live()
                    ->visible(fn (Get $get): bool => ! $this->isUpgrade($get('plan'))),
                ToggleButtons::make('years')
                    ->label(__('billing.checkout.fields.years'))
                    ->helperText(fn (): ?string => $this->eligibility()->isActivePeriod() ? __('billing.checkout.years_extend_help', ['date' => $this->date($this->eligibility()->subscription?->current_period_ends_at)]) : null)
                    ->options(fn (): array => collect(range(1, max(1, $this->maxYears())))
                        ->mapWithKeys(fn (int $years): array => [$years => trans_choice('plans.interval_counts.yearly', $years, ['count' => $years])])
                        ->all())
                    ->in(fn (): array => range(1, max(1, $this->maxYears())))
                    ->default(1)
                    ->inline()
                    ->required()
                    ->live()
                    ->visible(fn (Get $get): bool => ! $this->isUpgrade($get('plan')) && $get('interval') === BillingInterval::Yearly->value && $this->maxYears() > 1),
                Text::make(fn (Get $get): ?string => $this->yearlyPerkText($this->planByCode($get('plan'))))
                    ->icon(Heroicon::OutlinedGift)
                    ->color('success')
                    ->weight(FontWeight::Medium)
                    ->visible(fn (Get $get): bool => ! $this->isUpgrade($get('plan')) && $this->yearlyPerkText($this->planByCode($get('plan'))) !== null),
                Text::make(fn (): string => __('billing.checkout.upgrade_interval', ['interval' => $this->eligibility()->fixedInterval?->label()]))
                    ->icon(Heroicon::OutlinedInformationCircle)
                    ->color('gray')
                    ->visible(fn (Get $get): bool => $this->isUpgrade($get('plan'))),
            ]);
    }

    private function plansSection(): Section
    {
        return Section::make(__('billing.checkout.sections.plan'))
            ->description($this->eligibility()->isActivePeriod() ? __('billing.checkout.sections.plan_active') : __('billing.checkout.sections.plan_help'))
            ->icon(Heroicon::OutlinedSquares2x2)
            ->schema([
                View::make('filament.app.checkout.plan-cards')
                    ->viewData(fn (Get $get): array => [
                        'cards' => array_map(fn (Plan $plan): array => $this->planCard($plan, $get('plan'), $get('interval')), $this->plans()),
                        'label' => __('billing.checkout.sections.plan'),
                    ]),
            ]);
    }

    /**
     * Selecting a card (click / Enter / Space). The code is re-checked
     * against the payable plans; the interval falls back to one the plan has.
     */
    public function selectPlan(string $code): void
    {
        abort_unless(static::canAccess(), 403);

        $plan = $this->planByCode($code);

        if ($plan === null) {
            return;
        }

        $this->data['plan'] = $plan->code;
        $intervals = $this->intervalsFor($plan);

        if (! in_array($this->data['interval'] ?? null, $intervals, true)) {
            $this->data['interval'] = $intervals[0] ?? null;
        }

        $this->data['years'] = min(max(1, (int) ($this->data['years'] ?? 1)), max(1, $this->maxYears()));
    }

    /**
     * Display data of one plan card (escaped in the view).
     *
     * @return array<string, mixed>
     */
    private function planCard(Plan $plan, ?string $selected, ?string $interval): array
    {
        $display = $this->display($plan);
        $current = $this->eligibility()->subscription?->plan;
        $isCurrent = $current !== null && $plan->is($current);
        $isUpgrade = $this->isUpgrade($plan->code);
        $yearly = $interval === BillingInterval::Yearly->value && $display?->yearly !== null;

        return [
            'code' => $plan->code,
            'name' => $display?->name ?? $plan->code,
            'description' => $display?->description,
            'selected' => $selected === $plan->code,
            'badge' => match (true) {
                $isCurrent => ['label' => __('billing.checkout.badges.current'), 'tone' => 'gray'],
                $isUpgrade => ['label' => __('billing.checkout.badges.upgrade'), 'tone' => 'success'],
                $plan->is_featured => ['label' => __('billing.checkout.badges.popular'), 'tone' => 'primary'],
                default => null,
            },
            'price' => ($yearly ? $display->yearly : $display?->monthly)?->format(omitZeroFraction: true) ?? '—',
            'suffix' => $yearly ? __('billing.checkout.per_year') : __('billing.checkout.per_month'),
            'note' => $this->priceNote($plan, $interval),
            'saving' => $this->savingText($plan, $interval),
            'upgrade' => $isUpgrade ? __('billing.checkout.upgrade_today', [
                'amount' => $this->upgradeQuote($plan)->total->format(omitZeroFraction: true),
                'days' => $this->upgradeQuote($plan)->remainingDays,
            ]) : null,
            'highlights' => $display?->highlights() ?? [],
            'branch' => $this->branchNote($display),
            'action' => $selected === $plan->code ? __('billing.checkout.selected') : __('billing.checkout.select'),
        ];
    }

    private function billingSection(): Section
    {
        $profile = $this->profile();

        return Section::make(__('billing.checkout.sections.billing'))
            ->icon(Heroicon::OutlinedIdentification)
            ->headerActions([
                Action::make('editBilling')
                    ->label($profile === null ? __('billing.checkout.billing.add') : __('billing.checkout.billing.edit'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->link()
                    ->url(fn (): string => ManageBillingProfile::getUrl(['return' => 'checkout'])),
            ])
            ->schema($profile === null ? [
                Callout::make(__('billing.checkout.billing.missing'))
                    ->warning()
                    ->actions([
                        Action::make('addBilling')
                            ->label(__('billing.checkout.billing.add'))
                            ->url(fn (): string => ManageBillingProfile::getUrl(['return' => 'checkout'])),
                    ]),
            ] : [
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextEntry::make('billing_name')
                        ->label($profile->type->label())
                        ->state($profile->name),
                    TextEntry::make('billing_tax')
                        ->label(__('billing.receipt.tax_id'))
                        ->state(trim(($profile->tax_office ?? '').' '.$this->masked((string) $profile->tax_id))),
                    TextEntry::make('billing_address')
                        ->label(__('billing.profile.fields.address'))
                        ->state(collect([$profile->address, $profile->district, $profile->city])->filter()->implode(', ')),
                    TextEntry::make('billing_email')
                        ->label(__('billing.profile.fields.email'))
                        ->state($profile->email),
                ]),
            ]);
    }

    private function summarySection(): Section
    {
        return Section::make(__('billing.checkout.sections.summary'))
            ->icon(Heroicon::OutlinedReceiptPercent)
            ->schema([
                Text::make(fn (Get $get): string => $this->summaryTitle($get))
                    ->weight(FontWeight::SemiBold),
                TextEntry::make('summary_base')
                    ->label(fn (Get $get): string => $this->years($get) > 1
                        ? __('billing.checkout.summary.base_years', ['period' => trans_choice('plans.interval_counts.yearly', $this->years($get), ['count' => $this->years($get)])])
                        : __('billing.checkout.summary.base'))
                    ->inlineLabel()
                    ->state(fn (Get $get): string => $this->quoteFor($get)?->base->format() ?? '—')
                    ->visible(fn (Get $get): bool => ! $this->isUpgrade($get('plan'))),
                TextEntry::make('summary_extra')
                    ->label(__('billing.checkout.summary.extra'))
                    ->inlineLabel()
                    ->state(fn (Get $get): string => ($quote = $this->quoteFor($get)) === null ? '—'
                        : __('billing.checkout.summary.extra_value', ['count' => $quote->extraLocations, 'amount' => $quote->extra->format()]))
                    ->visible(fn (Get $get): bool => ! $this->isUpgrade($get('plan')) && ($this->quoteFor($get)?->extraLocations ?? 0) > 0),
                TextEntry::make('summary_app')
                    ->label(fn (Get $get): string => __('restaurant_app.checkout.summary_app', ['count' => $this->quoteFor($get)?->app?->branches]))
                    ->inlineLabel()
                    ->state(fn (Get $get): string => $this->quoteFor($get)?->appBranches?->format() ?? '—')
                    ->visible(fn (Get $get): bool => ! $this->isUpgrade($get('plan')) && $this->quoteFor($get)?->hasApp() === true),
                TextEntry::make('summary_app_devices')
                    ->label(__('restaurant_app.checkout.summary_devices'))
                    ->inlineLabel()
                    ->state(fn (Get $get): string => $this->quoteFor($get)?->appDevices?->format() ?? '—')
                    ->visible(fn (Get $get): bool => ! $this->isUpgrade($get('plan')) && $this->quoteFor($get)?->appDevices?->isZero() === false),
                TextEntry::make('summary_upgrade_charge')
                    ->label(fn (Get $get): string => __('billing.checkout.summary.upgrade_charge', ['days' => $this->upgradeFor($get)?->remainingDays]))
                    ->inlineLabel()
                    ->state(fn (Get $get): string => $this->upgradeFor($get)?->charge->format() ?? '—')
                    ->visible(fn (Get $get): bool => $this->isUpgrade($get('plan'))),
                TextEntry::make('summary_upgrade_credit')
                    ->label(__('billing.checkout.summary.upgrade_credit'))
                    ->inlineLabel()
                    ->state(fn (Get $get): string => '−'.($this->upgradeFor($get)?->credit->format() ?? '—'))
                    ->color('success')
                    ->visible(fn (Get $get): bool => $this->isUpgrade($get('plan'))),
                TextEntry::make('summary_total')
                    ->label(__('billing.checkout.summary.total'))
                    ->inlineLabel()
                    ->state(fn (Get $get): string => $this->totalFor($get)?->format() ?? '—')
                    ->helperText(__('billing.checkout.summary.vat_included'))
                    ->size(TextSize::Large)
                    ->weight(FontWeight::Bold),
                Text::make(fn (Get $get): ?string => $this->summarySaving($get))
                    ->icon(Heroicon::OutlinedGift)
                    ->color('success')
                    ->weight(FontWeight::Medium)
                    ->visible(fn (Get $get): bool => $this->summarySaving($get) !== null),
                Callout::make(fn (Get $get): ?string => $this->switchToYearlyText($get))
                    ->icon(Heroicon::OutlinedSparkles)
                    ->info()
                    ->actions([
                        Action::make('switchYearly')
                            ->label(__('billing.checkout.switch_yearly'))
                            ->action(fn (Set $set) => $set('interval', BillingInterval::Yearly->value)),
                    ])
                    ->visible(fn (Get $get): bool => $this->switchToYearlyText($get) !== null),
                TextEntry::make('summary_period')
                    ->label(__('billing.checkout.summary.period'))
                    ->state(fn (Get $get): string => $this->periodText($get))
                    ->icon(Heroicon::OutlinedCalendarDays),
                self::methodField($this->methods()),
                Checkbox::make('terms')
                    ->label(new HtmlString(e(__('billing.checkout.fields.terms')).' <a href="'.e(MarketingUrl::to('terms')).'" target="_blank" rel="noopener" class="underline">'.e(__('billing.checkout.fields.terms_link')).'</a>'))
                    ->accepted()
                    ->validationMessages(['accepted' => __('billing.checkout.fields.terms_required')]),
                Actions::make([
                    Action::make('pay')
                        ->label(fn (Get $get): string => self::isTransfer($get)
                            ? __('billing.bank_transfer.pay_amount', ['amount' => $this->totalFor($get)?->format() ?? ''])
                            : __('billing.checkout.pay_amount', ['amount' => $this->totalFor($get)?->format() ?? '']))
                        ->icon(fn (Get $get): Heroicon => self::isTransfer($get) ? Heroicon::BuildingLibrary : Heroicon::LockClosed)
                        ->size('lg')
                        ->disabled($this->profile() === null)
                        ->submit('pay'),
                ])->fullWidth(),
                Group::make([
                    Text::make(__('billing.checkout.trust.secure'))->icon(Heroicon::OutlinedShieldCheck)->color('gray')->size(TextSize::Small)
                        ->visible(fn (Get $get): bool => ! self::isTransfer($get)),
                    Text::make(__('billing.checkout.trust.card'))->icon(Heroicon::OutlinedCreditCard)->color('gray')->size(TextSize::Small)
                        ->visible(fn (Get $get): bool => ! self::isTransfer($get)),
                    Text::make(__('billing.bank_transfer.trust'))->icon(Heroicon::OutlinedBuildingLibrary)->color('gray')->size(TextSize::Small)
                        ->visible(fn (Get $get): bool => self::isTransfer($get)),
                    Text::make(__('billing.checkout.trust.receipt'))->icon(Heroicon::OutlinedEnvelope)->color('gray')->size(TextSize::Small),
                    Text::make(__('billing.checkout.trust.no_auto'))->icon(Heroicon::OutlinedArrowPath)->color('gray')->size(TextSize::Small),
                ])->dense(),
            ]);
    }

    /**
     * Card / bank transfer, as switched on in /admin; shown only when both are.
     *
     * @param  list<PaymentMethod>  $methods
     */
    public static function methodField(array $methods): ToggleButtons
    {
        return ToggleButtons::make('method')
            ->label(__('billing.methods.label'))
            ->options(collect($methods)->mapWithKeys(fn (PaymentMethod $method): array => [$method->value => $method->label()])->all())
            ->icons([
                PaymentMethod::Card->value => Heroicon::OutlinedCreditCard,
                PaymentMethod::BankTransfer->value => Heroicon::OutlinedBuildingLibrary,
            ])
            ->helperText(fn (Get $get): ?string => self::isTransfer($get) ? __('billing.bank_transfer.method_help') : null)
            ->in(array_map(fn (PaymentMethod $method): string => $method->value, $methods))
            ->required(count($methods) > 1)
            ->grouped()
            ->live()
            ->visible(count($methods) > 1);
    }

    public static function isTransfer(Get $get): bool
    {
        return $get('method') === PaymentMethod::BankTransfer->value;
    }

    /**
     * @return list<PaymentMethod>
     */
    private function methods(): array
    {
        return $this->methods ??= app(PaymentMethods::class)->enabled();
    }

    private function openTransfer(): ?Payment
    {
        if ($this->openTransfer === false) {
            $this->openTransfer = app(BankTransferService::class)->open(shop: false);
        }

        return $this->openTransfer;
    }

    private function intervalLabel(BillingInterval $interval, ?Plan $plan): string
    {
        $saving = $interval === BillingInterval::Yearly ? $this->display($plan)?->yearlySavingPercent : null;

        return $saving !== null
            ? __('billing.checkout.interval_yearly_saving', ['interval' => $interval->label(), 'percent' => $saving])
            : $interval->label();
    }

    /**
     * "Pay 8 months instead of 12 – 4 months free" for the selected plan.
     */
    private function yearlyPerkText(?Plan $plan): ?string
    {
        $display = $this->display($plan);

        if ($display?->yearly === null || $display->monthly->isZero() || $display->yearlySavingPercent === null) {
            return null;
        }

        $paidMonths = $display->yearly->minor / $display->monthly->minor;
        $free = (int) round(12 - $paidMonths);

        return $free >= 1 && abs($paidMonths - round($paidMonths)) < 0.01
            ? trans_choice('billing.checkout.yearly_perk_months', $free, ['paid' => (int) round($paidMonths), 'free' => $free])
            : __('billing.checkout.yearly_perk_percent', ['percent' => $display->yearlySavingPercent]);
    }

    private function priceNote(Plan $plan, ?string $interval): ?string
    {
        $display = $this->display($plan);

        if ($interval === BillingInterval::Yearly->value && $display?->yearlyPerMonth !== null) {
            return __('billing.checkout.per_month_equivalent', ['amount' => $display->yearlyPerMonth->format(omitZeroFraction: true)]);
        }

        if ($interval === BillingInterval::Yearly->value && $display !== null && $display->yearly === null) {
            return __('billing.checkout.monthly_only');
        }

        return null;
    }

    private function savingText(Plan $plan, ?string $interval): ?string
    {
        $display = $this->display($plan);

        if ($interval !== BillingInterval::Yearly->value || $display?->yearly === null || $display->yearlySavingPercent === null) {
            return null;
        }

        return __('billing.checkout.saving', [
            'amount' => $this->yearlySaving($display)->format(omitZeroFraction: true),
            'percent' => $display->yearlySavingPercent,
        ]);
    }

    private function branchNote(?PricingPlan $display): ?string
    {
        if ($display === null || ! $display->hasLocationPricing()) {
            return null;
        }

        return __('billing.checkout.branch_note', [
            'count' => $display->includedLocations,
            'amount' => $display->extraLocationMonthly?->format(omitZeroFraction: true),
        ]);
    }

    private function summaryTitle(Get $get): string
    {
        $plan = $this->planByCode($get('plan'));
        $name = $this->display($plan)?->name ?? $plan?->code ?? '—';

        if ($this->isUpgrade($get('plan'))) {
            return $plan !== null && $plan->is($this->eligibility()->subscription?->plan)
                ? __('restaurant_app.checkout.upgrade_title')
                : __('billing.checkout.summary.upgrade_title', ['plan' => $name]);
        }

        $interval = BillingInterval::tryFrom((string) $get('interval'));

        return $interval === null ? $name : "{$name} · {$interval->periodLabel($this->years($get))}";
    }

    private function summarySaving(Get $get): ?string
    {
        if ($this->isUpgrade($get('plan')) || $get('interval') !== BillingInterval::Yearly->value) {
            return null;
        }

        $display = $this->display($this->planByCode($get('plan')));

        if ($display?->yearly === null || $display->yearlySavingPercent === null) {
            return null;
        }

        return __('billing.checkout.summary.saving', [
            'amount' => $this->yearlySaving($display, $this->years($get))->format(omitZeroFraction: true),
            'percent' => $display->yearlySavingPercent,
            'monthly' => $display->yearlyPerMonth?->format(omitZeroFraction: true),
        ]);
    }

    private function switchToYearlyText(Get $get): ?string
    {
        if ($this->isUpgrade($get('plan')) || $get('interval') !== BillingInterval::Monthly->value) {
            return null;
        }

        $display = $this->display($this->planByCode($get('plan')));

        if ($display?->yearly === null || $display->yearlySavingPercent === null) {
            return null;
        }

        return __('billing.checkout.switch_yearly_hint', [
            'amount' => $this->yearlySaving($display)->format(omitZeroFraction: true),
            'percent' => $display->yearlySavingPercent,
        ]);
    }

    private function yearlySaving(PricingPlan $display, int $years = 1): Money
    {
        return Money::fromMinor(($display->monthly->minor * 12 - (int) $display->yearly?->minor) * $years, $display->monthly->currency);
    }

    private function totalFor(Get $get): ?Money
    {
        return $this->isUpgrade($get('plan'))
            ? $this->upgradeFor($get)?->total
            : $this->quoteFor($get)?->total;
    }

    private function quoteFor(Get $get): ?BillingQuote
    {
        $plan = $this->planByCode($get('plan'));
        $interval = BillingInterval::tryFrom((string) $get('interval'));

        if ($plan === null || $interval === null || $plan->priceFor($interval) === null) {
            return null;
        }

        return $this->calculator()->quote($plan, $interval, $this->years($get), $this->targetApp($plan));
    }

    /**
     * The selected number of years, clamped to what can be paid now (1 for monthly and upgrades).
     */
    private function years(Get $get): int
    {
        if ($this->isUpgrade($get('plan')) || $get('interval') !== BillingInterval::Yearly->value) {
            return 1;
        }

        return min(max(1, (int) $get('years')), max(1, $this->maxYears()));
    }

    private function maxYears(): int
    {
        return $this->maxYears ??= app(CheckoutService::class)->maxPeriods($this->eligibility(), BillingInterval::Yearly);
    }

    private function upgradeFor(Get $get): ?UpgradeQuote
    {
        $plan = $this->planByCode($get('plan'));

        return $plan !== null && $this->isUpgrade($plan->code) ? $this->upgradeQuote($plan) : null;
    }

    private function upgradeQuote(Plan $plan): UpgradeQuote
    {
        $app = $this->targetApp($plan);
        $key = $plan->code.'|'.json_encode($app?->toArray());

        return $this->upgrades[$key] ??= $this->calculator()->upgradeQuote($this->eligibility()->subscription, $plan, $app);
    }

    private function periodText(Get $get): string
    {
        if ($this->isUpgrade($get('plan'))) {
            return __('billing.checkout.summary.upgrade_period', ['date' => $this->date($this->eligibility()->subscription?->current_period_ends_at)]);
        }

        $interval = BillingInterval::tryFrom((string) $get('interval'));

        if ($interval === null) {
            return '—';
        }

        $startsAt = app(CheckoutService::class)->nextPeriodStart($this->eligibility());

        return $this->date($startsAt).' – '.$this->date($startsAt->addMonthsNoOverflow($interval->months() * $this->years($get)));
    }

    private function isUpgrade(?string $code): bool
    {
        $plan = $this->planByCode($code);

        return $plan !== null && app(CheckoutService::class)->isUpgrade($this->eligibility(), $plan, $this->requestedApp($this->data ?? [], $plan));
    }

    /**
     * @return list<string>
     */
    private function intervalsFor(?Plan $plan): array
    {
        if ($plan === null) {
            return [];
        }

        $service = app(CheckoutService::class);

        return collect(BillingInterval::cases())
            ->filter(fn (BillingInterval $interval): bool => $plan->priceFor($interval) !== null
                && ($service->isUpgrade($this->eligibility(), $plan, $this->requestedApp($this->data ?? [], $plan)) || $service->maxPeriods($this->eligibility(), $interval) > 0))
            ->map(fn (BillingInterval $interval): string => $interval->value)
            ->values()
            ->all();
    }

    private function display(?Plan $plan): ?PricingPlan
    {
        if ($plan === null) {
            return null;
        }

        if (! array_key_exists($plan->code, $this->display)) {
            $this->display[$plan->code] = app(MarketingContent::class)->pricingPlan($plan->loadMissing(['translations', 'prices', 'limits']));
        }

        return $this->display[$plan->code];
    }

    /**
     * @return list<Plan>
     */
    private function plans(): array
    {
        if ($this->plans !== null) {
            return $this->plans;
        }

        $plans = app(CheckoutService::class)->payablePlans($this->eligibility());
        $current = $this->eligibility()->subscription?->plan;

        // Paid up to the limit: the current plan can't be extended, but more of the add-on can still be bought.
        if ($this->canAddToApp() && $current !== null && ! collect($plans)->contains(fn (Plan $plan): bool => $plan->is($current))) {
            array_unshift($plans, $current->load(['translations', 'prices', 'limits']));
        }

        return $this->plans = $plans;
    }

    private function eligibility(): CheckoutEligibility
    {
        return $this->eligibility ??= app(CheckoutService::class)->eligibility();
    }

    private function planByCode(?string $code): ?Plan
    {
        return collect($this->plans())->first(fn (Plan $plan): bool => $plan->code === $code);
    }

    private function calculator(): BillingCalculator
    {
        return $this->calculator ??= app(BillingCalculator::class);
    }

    private function profile(): ?TenantBillingProfile
    {
        if ($this->profile === false) {
            $this->profile = app(BillingProfileService::class)->current();
        }

        return $this->profile;
    }

    private function masked(string $value): string
    {
        return strlen($value) <= 4 ? $value : str_repeat('•', strlen($value) - 4).substr($value, -4);
    }

    private function date(?CarbonImmutable $value): string
    {
        return $value === null ? '—' : $value->setTimezone('Europe/Istanbul')->locale(app()->getLocale())->isoFormat('LL');
    }

    private function tenant(): Tenant
    {
        return app(TenantContext::class)->tenant();
    }
}
