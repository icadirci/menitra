<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\SubscriptionStatus;
use App\Exceptions\InvalidSubscriptionTransitionException;
use App\Models\RestaurantAppSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Subscription\SubscriptionService;
use App\Support\Billing\RestaurantAppRates;
use App\Support\Billing\RestaurantAppSelection;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The owner's own changes to the restaurant app add-on in /app
 * (docs/architecture/subscriptions.md § Restaurant app add-on). Anything
 * that costs money goes through CheckoutService instead:
 *
 * - during the trial the choice is changed freely (current rates, nothing paid yet);
 * - during a paid period decreases and removal are scheduled for the period
 *   end (no refunds) and can be withdrawn until then;
 * - the covered branches are chosen within the paid branch count.
 *
 * Owner-only (TenantPolicy::manageSettings), checked here as well as on the page.
 */
class RestaurantAppService
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly BillingCalculator $calculator,
        private readonly TenantContext $context,
    ) {}

    /**
     * The live subscription with its add-on, read through the tenant scope.
     */
    public function live(): ?Subscription
    {
        return Subscription::query()->with(['plan', 'restaurantApp.locations'])->whereNull('ended_at')->latest('id')->first();
    }

    /**
     * Nothing is paid yet, so the choice can change at once.
     */
    public function canChoose(?Subscription $subscription): bool
    {
        return $subscription?->status === SubscriptionStatus::Trialing;
    }

    /**
     * A paid period with an end to wait for, and an add-on to decrease.
     */
    public function canScheduleDecrease(?Subscription $subscription): bool
    {
        return $subscription !== null
            && $subscription->restaurantApp !== null
            && in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue], true)
            && ! $subscription->isComplimentary()
            && $subscription->current_period_ends_at?->isFuture() === true;
    }

    /**
     * Trial only: sets (or removes, null) the add-on with today's rates.
     *
     * @throws AuthorizationException|ValidationException
     */
    public function choose(User $user, ?RestaurantAppSelection $selection): Subscription
    {
        $subscription = $this->authorizedLive($user);

        if (! $this->canChoose($subscription)) {
            throw ValidationException::withMessages(['restaurant_app' => __('restaurant_app.errors.not_in_trial')]);
        }

        if ($selection !== null && $subscription->restaurantApp === null && ! RestaurantAppSetting::current()->is_public) {
            throw ValidationException::withMessages(['restaurant_app' => __('restaurant_app.errors.not_offered')]);
        }

        $this->ensureBranchesFit($subscription, $selection);

        return $this->subscriptions->setRestaurantApp($subscription, $selection, $selection === null ? null : RestaurantAppRates::current(), 'owner');
    }

    /**
     * A decrease, or removal (null), from the period end. More of the add-on
     * is a payment (CheckoutService).
     *
     * @throws AuthorizationException|ValidationException
     */
    public function scheduleDecrease(User $user, ?RestaurantAppSelection $selection): Subscription
    {
        $subscription = $this->authorizedLive($user);

        if (! $this->canScheduleDecrease($subscription)) {
            throw ValidationException::withMessages(['restaurant_app' => __('restaurant_app.errors.no_paid_period')]);
        }

        try {
            return $this->subscriptions->scheduleRestaurantAppChange($subscription, $selection);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['restaurant_app' => __('restaurant_app.errors.increase_is_payment')]);
        } catch (InvalidSubscriptionTransitionException) {
            throw ValidationException::withMessages(['restaurant_app' => __('restaurant_app.errors.no_paid_period')]);
        }
    }

    /**
     * Keeps the current add-on after the period end after all.
     *
     * @throws AuthorizationException|ValidationException
     */
    public function withdrawScheduledChange(User $user): Subscription
    {
        $subscription = $this->authorizedLive($user);

        if (! $this->canScheduleDecrease($subscription)) {
            throw ValidationException::withMessages(['restaurant_app' => __('restaurant_app.errors.no_paid_period')]);
        }

        return $this->subscriptions->scheduleRestaurantAppChange($subscription, $subscription->restaurantApp->selection());
    }

    /**
     * Which branches use the add-on: at least one, at most the branch count.
     *
     * @param  list<int|string>  $locationIds
     *
     * @throws AuthorizationException|ValidationException
     */
    public function chooseLocations(User $user, array $locationIds): void
    {
        $subscription = $this->authorizedLive($user);

        if ($subscription?->restaurantApp === null) {
            throw ValidationException::withMessages(['location_ids' => __('restaurant_app.errors.no_add_on')]);
        }

        $this->subscriptions->setRestaurantAppLocations($subscription, $locationIds);
    }

    /**
     * @throws AuthorizationException
     */
    private function authorizedLive(User $user): ?Subscription
    {
        if (! $this->context->check() || ! $user->can('manageSettings', $this->context->tenant())) {
            throw new AuthorizationException;
        }

        return $this->live();
    }

    /**
     * @throws ValidationException
     */
    private function ensureBranchesFit(Subscription $subscription, ?RestaurantAppSelection $selection): void
    {
        $max = $subscription->plan === null ? 0 : $this->calculator->maxAppBranches($subscription->plan);

        if ($selection !== null && $max !== null && $selection->branches > $max) {
            throw ValidationException::withMessages(['branches' => __('restaurant_app.errors.branches_over_plan', ['max' => $max])]);
        }
    }
}
