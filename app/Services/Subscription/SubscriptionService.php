<?php

declare(strict_types=1);

namespace App\Services\Subscription;

use App\Enums\SubscriptionEventType;
use App\Enums\SubscriptionStatus;
use App\Exceptions\CrossTenantWriteException;
use App\Exceptions\InvalidSubscriptionTransitionException;
use App\Models\Location;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\SubscriptionRestaurantApp;
use App\Models\Tenant;
use App\Support\Billing\RestaurantAppRates;
use App\Support\Billing\RestaurantAppSelection;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The only place subscription state changes (docs/architecture/subscriptions.md).
 *
 * - Every transition runs in a transaction on the row locked FOR UPDATE and
 *   writes one subscription_events row.
 * - Transitions are idempotent: when the locked row shows the transition is
 *   already applied (or not due), nothing is written and no event is logged.
 * - Grace is anchored to the boundary that was missed (trial or period end),
 *   so grace_ends_at equals the access_until shown before the transition and a
 *   late run (scheduler outage, reactivated tenant) never extends access.
 * - Saving the row clears the tenant's resolution cache after commit
 *   (MenuCacheObserver: the entries hold access_until); FeatureGate is
 *   flushed after commit so the same request/job sees the new state.
 * - Rows are read through the tenant scope, so a service call only ever
 *   touches the tenant in TenantContext.
 *
 * activate / renew / markPastDue / resubscribe are the provider-agnostic
 * entry points for the future PaymentGateway adapter.
 */
class SubscriptionService
{
    private const array PAID = [SubscriptionStatus::Active, SubscriptionStatus::PastDue];

    private const array NO_PENDING_APP_CHANGE = [
        'pending_branches' => null,
        'pending_extra_pos' => null,
        'pending_extra_waiter' => null,
        'pending_extra_kitchen' => null,
        'pending_effective_at' => null,
    ];

    public function __construct(private readonly TenantContext $context) {}

    public function startTrial(Tenant $tenant, Plan $plan): Subscription
    {
        return DB::transaction(function () use ($tenant, $plan): Subscription {
            $now = CarbonImmutable::now();

            $subscription = new Subscription;
            $subscription->forceFill([
                'tenant_id' => $tenant->getKey(),
                'plan_id' => $plan->getKey(),
                'status' => SubscriptionStatus::Trialing,
                'trial_ends_at' => $now->addDays($plan->trialDays()),
            ])->save();

            $this->record($subscription, SubscriptionEventType::TrialStarted, null, SubscriptionStatus::Trialing, $now, [
                'plan' => $plan->code,
                'trial_days' => $plan->trialDays(),
            ]);

            return $subscription;
        });
    }

    /**
     * A free subscription granted by the platform (e.g. the theme showcase
     * businesses, ShowcaseSeeder): a new active row with a fixed period end,
     * no price and no provider. Not a payment flow. Repeating the same call
     * returns the existing row; any other live subscription is refused.
     */
    public function startComplimentary(Tenant $tenant, Plan $plan, CarbonImmutable $periodEndsAt, string $reason): Subscription
    {
        $this->ensureCurrentTenant($tenant);
        $now = CarbonImmutable::now();
        $this->ensurePeriod($now, $periodEndsAt);

        return DB::transaction(function () use ($tenant, $plan, $periodEndsAt, $reason, $now): Subscription {
            // Serialises concurrent calls for this tenant (the tenant equals the context, checked above).
            Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->first();

            $live = Subscription::query()->whereNull('ended_at')->first();

            if ($live !== null) {
                if ($live->status === SubscriptionStatus::Active
                    && (int) $live->plan_id === (int) $plan->getKey()
                    && $live->plan_price_id === null
                    && $live->provider === null
                    && $live->current_period_ends_at?->equalTo($periodEndsAt)) {
                    return $live;
                }

                throw InvalidSubscriptionTransitionException::liveSubscriptionExists();
            }

            $subscription = new Subscription;
            $subscription->forceFill([
                'tenant_id' => $tenant->getKey(),
                'plan_id' => $plan->getKey(),
                'status' => SubscriptionStatus::Active,
                'current_period_starts_at' => $now,
                'current_period_ends_at' => $periodEndsAt,
            ])->save();

            $this->record($subscription, SubscriptionEventType::ComplimentaryStarted, null, SubscriptionStatus::Active, $now, [
                'plan' => $plan->code,
                'reason' => $reason,
                'period_ends_at' => $periodEndsAt->toIso8601String(),
            ]);

            DB::afterCommit(fn () => app(FeatureGate::class)->flush());

            return $subscription;
        });
    }

    /**
     * Applies every transition that is due by now: trial or period end →
     * grace, grace end → expired. Several in one call when runs were missed.
     * Returns the number of transitions applied (0 = nothing due).
     */
    public function processDue(Subscription $subscription): int
    {
        $applied = 0;

        $this->transition($subscription, function (Subscription $locked, CarbonImmutable $now) use (&$applied): void {
            while ($this->applyDue($locked, $now)) {
                $applied++;
            }
        });

        return $applied;
    }

    /**
     * Cancels at period end: the subscription stays active (or past due)
     * until current_period_ends_at, then moves to grace.
     */
    public function cancel(Subscription $subscription): Subscription
    {
        return $this->transition($subscription, function (Subscription $locked, CarbonImmutable $now): void {
            $this->ensureOpenPeriod($locked, $now);

            if ($locked->cancel_at_period_end) {
                return;
            }

            $locked->forceFill(['cancel_at_period_end' => true, 'canceled_at' => $now])->save();
            $this->record($locked, SubscriptionEventType::CancelRequested, $locked->status, $locked->status, $now, [
                'period_ends_at' => $locked->current_period_ends_at?->toIso8601String(),
            ]);
        });
    }

    /**
     * Withdraws a cancellation before the period ends.
     */
    public function revertCancel(Subscription $subscription): Subscription
    {
        return $this->transition($subscription, function (Subscription $locked, CarbonImmutable $now): void {
            if (! $locked->cancel_at_period_end) {
                return;
            }

            $this->ensureOpenPeriod($locked, $now);

            $locked->forceFill(['cancel_at_period_end' => false, 'canceled_at' => null])->save();
            $this->record($locked, SubscriptionEventType::CancelReverted, $locked->status, $locked->status, $now);
        });
    }

    /**
     * First successful payment: trialing, grace, past due or a complimentary
     * period → active with the paid period. Repeating it with the same period
     * end is a no-op.
     */
    public function activate(
        Subscription $subscription,
        CarbonImmutable $periodStartsAt,
        CarbonImmutable $periodEndsAt,
        ?PlanPrice $price = null,
        ?string $provider = null,
        ?string $providerReference = null,
    ): Subscription {
        $this->ensurePeriod($periodStartsAt, $periodEndsAt);

        return $this->transition($subscription, function (Subscription $locked, CarbonImmutable $now) use ($periodStartsAt, $periodEndsAt, $price, $provider, $providerReference): void {
            if ($locked->status === SubscriptionStatus::Active && $locked->current_period_ends_at?->equalTo($periodEndsAt)) {
                return;
            }

            if (! $this->isUnpaid($locked)) {
                throw InvalidSubscriptionTransitionException::from($locked->status);
            }

            $this->ensurePriceOfPlan($price, (int) $locked->plan_id);
            $from = $locked->status;

            $locked->forceFill([
                'status' => SubscriptionStatus::Active,
                'current_period_starts_at' => $periodStartsAt,
                'current_period_ends_at' => $periodEndsAt,
                'grace_ends_at' => null,
                'cancel_at_period_end' => false,
                'canceled_at' => null,
                'plan_price_id' => $price?->getKey() ?? $locked->plan_price_id,
                'provider' => $provider ?? $locked->provider,
                'provider_reference' => $providerReference ?? $locked->provider_reference,
            ])->save();

            $this->record($locked, SubscriptionEventType::Activated, $from, SubscriptionStatus::Active, $now, [
                'period_ends_at' => $periodEndsAt->toIso8601String(),
            ]);
        });
    }

    /**
     * A renewal payment: active, past due or grace (after a paid period) →
     * active with the new period. A period end at or before the current one
     * is a repeat and changes nothing.
     */
    public function renew(
        Subscription $subscription,
        CarbonImmutable $periodEndsAt,
        ?CarbonImmutable $periodStartsAt = null,
        ?PlanPrice $price = null,
    ): Subscription {
        return $this->transition($subscription, function (Subscription $locked, CarbonImmutable $now) use ($periodEndsAt, $periodStartsAt, $price): void {
            $currentEnd = $locked->current_period_ends_at;

            if (! in_array($locked->status, [...self::PAID, SubscriptionStatus::Grace], true) || $currentEnd === null) {
                throw InvalidSubscriptionTransitionException::from($locked->status);
            }

            if ($periodEndsAt->lessThanOrEqualTo($currentEnd)) {
                return;
            }

            $startsAt = $periodStartsAt ?? $currentEnd;
            $this->ensurePeriod($startsAt, $periodEndsAt);
            $this->ensurePriceOfPlan($price, (int) $locked->plan_id);
            $from = $locked->status;

            $locked->forceFill([
                'status' => SubscriptionStatus::Active,
                'current_period_starts_at' => $startsAt,
                'current_period_ends_at' => $periodEndsAt,
                'grace_ends_at' => null,
                'cancel_at_period_end' => false,
                'canceled_at' => null,
                'plan_price_id' => $price?->getKey() ?? $locked->plan_price_id,
            ])->save();

            $this->record($locked, SubscriptionEventType::Renewed, $from, SubscriptionStatus::Active, $now, [
                'period_ends_at' => $periodEndsAt->toIso8601String(),
            ]);
        });
    }

    /**
     * Switches the plan while no paid period is running (trialing, grace,
     * past due or a complimentary period), so there is nothing to prorate. Used by the payment flow just
     * before activate() when the owner pays for a different plan. The same
     * plan again is a no-op.
     */
    public function changePlan(Subscription $subscription, Plan $plan): Subscription
    {
        return $this->transition($subscription, function (Subscription $locked, CarbonImmutable $now) use ($plan): void {
            if ((int) $locked->plan_id === (int) $plan->getKey()) {
                return;
            }

            if (! $this->isUnpaid($locked)) {
                throw InvalidSubscriptionTransitionException::from($locked->status);
            }

            $previous = Plan::query()->find($locked->plan_id);

            $locked->forceFill(['plan_id' => $plan->getKey(), 'plan_price_id' => null])->save();
            $this->record($locked, SubscriptionEventType::PlanChanged, $locked->status, $locked->status, $now, [
                'from_plan' => $previous?->code,
                'to_plan' => $plan->code,
            ]);
        });
    }

    /**
     * A paid upgrade to a higher plan during a running paid period: the plan
     * changes at once, the period stays (the remaining days were prorated by
     * the payment). The same plan again is a no-op.
     */
    public function upgrade(Subscription $subscription, Plan $plan, PlanPrice $price): Subscription
    {
        return $this->transition($subscription, function (Subscription $locked, CarbonImmutable $now) use ($plan, $price): void {
            if ((int) $locked->plan_id === (int) $plan->getKey()) {
                return;
            }

            $this->ensureOpenPeriod($locked, $now);
            $this->ensurePriceOfPlan($price, (int) $plan->getKey());
            $previous = Plan::query()->find($locked->plan_id);

            $locked->forceFill(['plan_id' => $plan->getKey(), 'plan_price_id' => $price->getKey()])->save();
            $this->record($locked, SubscriptionEventType::PlanChanged, $locked->status, $locked->status, $now, [
                'from_plan' => $previous?->code,
                'to_plan' => $plan->code,
                'mode' => 'upgrade',
                'period_ends_at' => $locked->current_period_ends_at?->toIso8601String(),
            ]);
        });
    }

    /**
     * Sets the restaurant app add-on of the live subscription at once (a
     * trial choice, a paid activation or upgrade); null removes it. $rates
     * is the copy the add-on keeps (what was paid, or the current rates for
     * a trial choice). A pending period-end change is dropped. Covered
     * branches are kept while they fit and filled up with the tenant's other
     * branches (the default branch first). The same configuration again is
     * a no-op.
     */
    public function setRestaurantApp(Subscription $subscription, ?RestaurantAppSelection $selection, ?RestaurantAppRates $rates, string $reason): Subscription
    {
        if ($selection !== null && $rates === null) {
            throw new InvalidArgumentException('An add-on needs the rates it was bought at.');
        }

        return $this->transition($subscription, function (Subscription $locked, CarbonImmutable $now) use ($selection, $rates, $reason): void {
            if (! $locked->isLive()) {
                throw InvalidSubscriptionTransitionException::from($locked->status);
            }

            $app = SubscriptionRestaurantApp::query()->where('subscription_id', $locked->getKey())->lockForUpdate()->first();
            $from = $app?->selection();

            if ($selection === null) {
                if ($app === null) {
                    return;
                }

                $app->delete();
                $this->record($locked, SubscriptionEventType::RestaurantAppChanged, $locked->status, $locked->status, $now, [
                    'from' => $from?->toArray(),
                    'to' => null,
                    'reason' => $reason,
                ]);

                return;
            }

            if ($app !== null && $from->equals($selection) && $app->rates() == $rates && ! $app->hasPendingChange()) {
                return;
            }

            $app ??= (new SubscriptionRestaurantApp)->forceFill(['subscription_id' => $locked->getKey()]);
            $app->fillConfiguration($selection, $rates)->forceFill(self::NO_PENDING_APP_CHANGE)->save();
            $this->syncCoveredLocations($app);

            $this->record($locked, SubscriptionEventType::RestaurantAppChanged, $locked->status, $locked->status, $now, [
                'from' => $from?->toArray(),
                'to' => $selection->toArray(),
                'reason' => $reason,
            ]);
        });
    }

    /**
     * A decrease or removal (null) of the add-on that applies at the period
     * end (decided 2026-12-07: no mid-period decreases, no refunds). The
     * current configuration again clears a pending change. An increase is
     * never scheduled: it is a prorated upgrade payment.
     */
    public function scheduleRestaurantAppChange(Subscription $subscription, ?RestaurantAppSelection $selection): Subscription
    {
        return $this->transition($subscription, function (Subscription $locked, CarbonImmutable $now) use ($selection): void {
            // Only a paid period has an end to wait for; without one the add-on is simply set.
            if (! in_array($locked->status, self::PAID, true) || $locked->current_period_ends_at === null || $locked->isComplimentary()) {
                throw InvalidSubscriptionTransitionException::from($locked->status);
            }

            $app = SubscriptionRestaurantApp::query()->where('subscription_id', $locked->getKey())->lockForUpdate()->first()
                ?? throw new InvalidArgumentException('There is no add-on to change.');
            // A renewal stacks the next segment from the current end, so the running segment ends
            // where the stacked one starts.
            $effectiveAt = $locked->current_period_starts_at?->isAfter($now) === true ? $locked->current_period_starts_at : $locked->current_period_ends_at;
            $current = $app->selection();

            if ($selection !== null && ($selection->branches > $current->branches
                || $selection->extraPos > $current->extraPos
                || $selection->extraWaiter > $current->extraWaiter
                || $selection->extraKitchen > $current->extraKitchen)) {
                throw new InvalidArgumentException('Only decreases wait for the period end.');
            }

            $pending = $selection === null
                ? ['pending_branches' => 0, 'pending_extra_pos' => 0, 'pending_extra_waiter' => 0, 'pending_extra_kitchen' => 0, 'pending_effective_at' => $effectiveAt]
                : ($selection->equals($current)
                    ? self::NO_PENDING_APP_CHANGE
                    : ['pending_branches' => $selection->branches, 'pending_extra_pos' => $selection->extraPos, 'pending_extra_waiter' => $selection->extraWaiter, 'pending_extra_kitchen' => $selection->extraKitchen, 'pending_effective_at' => $effectiveAt]);

            $app->forceFill($pending);

            if (! $app->isDirty()) {
                return;
            }

            $app->save();
            $this->record($locked, SubscriptionEventType::RestaurantAppChangeScheduled, $locked->status, $locked->status, $now, [
                'from' => $current->toArray(),
                // null = removal; equal to `from` = a pending change was withdrawn.
                'to' => $selection?->toArray(),
                'effective_at' => $app->pending_effective_at?->toIso8601String(),
            ]);
        });
    }

    /**
     * The branches that use the add-on (owner's choice): ids of the
     * tenant's branches, at least one and at most the branch count.
     *
     * @param  list<int|string>  $locationIds
     *
     * @throws ValidationException
     */
    public function setRestaurantAppLocations(Subscription $subscription, array $locationIds): Subscription
    {
        return $this->transition($subscription, function (Subscription $locked) use ($locationIds): void {
            $app = SubscriptionRestaurantApp::query()->where('subscription_id', $locked->getKey())->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['location_ids' => __('restaurant_app.errors.no_add_on')]);
            $ids = array_values(array_unique(array_map(intval(...), array_filter($locationIds, fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id))))));
            // Through the tenant scope: another tenant's branch id simply isn't found.
            $found = Location::query()->whereIn('id', $ids)->pluck('id')->all();

            if ($ids === [] || count($found) !== count($ids) || count($locationIds) !== count($ids)) {
                throw ValidationException::withMessages(['location_ids' => __('restaurant_app.errors.locations_invalid')]);
            }

            if (count($ids) > $app->branches) {
                throw ValidationException::withMessages(['location_ids' => __('restaurant_app.errors.locations_over', ['max' => $app->branches])]);
            }

            $app->locations()->sync($ids);
        });
    }

    /**
     * A failed renewal payment while the period is still running.
     */
    public function markPastDue(Subscription $subscription): Subscription
    {
        return $this->transition($subscription, function (Subscription $locked, CarbonImmutable $now): void {
            if ($locked->status === SubscriptionStatus::PastDue) {
                return;
            }

            if ($locked->status !== SubscriptionStatus::Active) {
                throw InvalidSubscriptionTransitionException::from($locked->status);
            }

            $locked->forceFill(['status' => SubscriptionStatus::PastDue])->save();
            $this->record($locked, SubscriptionEventType::PaymentFailed, SubscriptionStatus::Active, SubscriptionStatus::PastDue, $now);
        });
    }

    /**
     * Subscribing again after expiry: a new active row; earlier rows stay as
     * history. Repeating the same call returns the existing row; any other
     * live subscription is refused (also by the partial unique index).
     */
    public function resubscribe(
        Tenant $tenant,
        Plan $plan,
        CarbonImmutable $periodStartsAt,
        CarbonImmutable $periodEndsAt,
        ?PlanPrice $price = null,
        ?string $provider = null,
        ?string $providerReference = null,
    ): Subscription {
        $this->ensureCurrentTenant($tenant);
        $this->ensurePeriod($periodStartsAt, $periodEndsAt);
        $this->ensurePriceOfPlan($price, (int) $plan->getKey());

        return DB::transaction(function () use ($tenant, $plan, $periodStartsAt, $periodEndsAt, $price, $provider, $providerReference): Subscription {
            // Serialises concurrent calls for this tenant (the tenant equals the context, checked above).
            Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->first();

            $live = Subscription::query()->whereNull('ended_at')->first();

            if ($live !== null) {
                if ($live->status === SubscriptionStatus::Active
                    && (int) $live->plan_id === (int) $plan->getKey()
                    && $live->current_period_ends_at?->equalTo($periodEndsAt)) {
                    return $live;
                }

                throw InvalidSubscriptionTransitionException::liveSubscriptionExists();
            }

            $now = CarbonImmutable::now();
            $previous = Subscription::query()->latest('id')->first();

            $subscription = new Subscription;
            $subscription->forceFill([
                'tenant_id' => $tenant->getKey(),
                'plan_id' => $plan->getKey(),
                'plan_price_id' => $price?->getKey(),
                'status' => SubscriptionStatus::Active,
                'current_period_starts_at' => $periodStartsAt,
                'current_period_ends_at' => $periodEndsAt,
                'provider' => $provider,
                'provider_reference' => $providerReference,
            ])->save();

            $this->record($subscription, SubscriptionEventType::Reactivated, $previous?->status, SubscriptionStatus::Active, $now, [
                'plan' => $plan->code,
                'previous_subscription_id' => $previous?->getKey(),
                'period_ends_at' => $periodEndsAt->toIso8601String(),
            ]);

            DB::afterCommit(fn () => app(FeatureGate::class)->flush());

            return $subscription;
        });
    }

    /**
     * One due transition on the locked row; false when nothing is due.
     */
    private function applyDue(Subscription $locked, CarbonImmutable $now): bool
    {
        if ($this->applyDueRestaurantAppChange($locked, $now)) {
            return true;
        }

        $status = $locked->status;

        if ($status === SubscriptionStatus::Trialing && $locked->trial_ends_at !== null && $now->greaterThanOrEqualTo($locked->trial_ends_at)) {
            $this->enterGrace($locked, $locked->trial_ends_at, 'trial_ended', $now);

            return true;
        }

        if (in_array($status, self::PAID, true) && $locked->current_period_ends_at !== null && $now->greaterThanOrEqualTo($locked->current_period_ends_at)) {
            $reason = match (true) {
                $locked->cancel_at_period_end => 'canceled',
                $status === SubscriptionStatus::PastDue => 'payment_failed',
                default => 'period_ended',
            };
            $this->enterGrace($locked, $locked->current_period_ends_at, $reason, $now);

            return true;
        }

        if ($status === SubscriptionStatus::Grace && $locked->grace_ends_at !== null && $now->greaterThanOrEqualTo($locked->grace_ends_at)) {
            $locked->forceFill(['status' => SubscriptionStatus::Expired, 'ended_at' => $now])->save();
            $this->record($locked, SubscriptionEventType::Expired, SubscriptionStatus::Grace, SubscriptionStatus::Expired, $now, [
                'grace_ends_at' => $locked->grace_ends_at->toIso8601String(),
            ]);

            return true;
        }

        return false;
    }

    /**
     * A scheduled decrease or removal of the add-on whose time has come. The
     * rates stay those the add-on was bought at.
     */
    private function applyDueRestaurantAppChange(Subscription $locked, CarbonImmutable $now): bool
    {
        $app = SubscriptionRestaurantApp::query()
            ->where('subscription_id', $locked->getKey())
            ->where('pending_effective_at', '<=', $now)
            ->lockForUpdate()
            ->first();

        if ($app === null) {
            return false;
        }

        $from = $app->selection();
        $to = $app->isPendingRemoval() ? null : $app->pendingSelection();

        if ($to === null) {
            $app->delete();
        } else {
            $app->fillConfiguration($to, $app->rates())->forceFill(self::NO_PENDING_APP_CHANGE)->save();
            $this->syncCoveredLocations($app);
        }

        $this->record($locked, SubscriptionEventType::RestaurantAppChanged, $locked->status, $locked->status, $now, [
            'from' => $from->toArray(),
            'to' => $to?->toArray(),
            'reason' => 'scheduled',
        ]);

        return true;
    }

    private function enterGrace(Subscription $locked, CarbonImmutable $boundary, string $reason, CarbonImmutable $now): void
    {
        $from = $locked->status;
        $graceEndsAt = $boundary->addDays((int) config('subscriptions.grace_days'));

        $locked->forceFill(['status' => SubscriptionStatus::Grace, 'grace_ends_at' => $graceEndsAt])->save();
        $this->record($locked, SubscriptionEventType::GraceStarted, $from, SubscriptionStatus::Grace, $now, [
            'reason' => $reason,
            'boundary' => $boundary->toIso8601String(),
            'grace_ends_at' => $graceEndsAt->toIso8601String(),
        ]);
    }

    /**
     * Runs $apply on the row re-read FOR UPDATE through the tenant scope and
     * refreshes the caller's instance afterwards.
     *
     * @param  Closure(Subscription, CarbonImmutable): void  $apply
     */
    private function transition(Subscription $subscription, Closure $apply): Subscription
    {
        $locked = DB::transaction(function () use ($subscription, $apply): Subscription {
            $locked = Subscription::query()->whereKey($subscription->getKey())->lockForUpdate()->firstOrFail();

            $apply($locked, CarbonImmutable::now());

            DB::afterCommit(fn () => app(FeatureGate::class)->flush());

            return $locked;
        });

        $subscription->setRawAttributes($locked->getAttributes(), true);

        return $subscription;
    }

    /**
     * Keeps the covered branches that still exist while they fit and fills
     * the rest with the tenant's other branches, the default branch first.
     */
    private function syncCoveredLocations(SubscriptionRestaurantApp $app): void
    {
        $keep = array_slice($app->locations()->orderBy('locations.id')->pluck('locations.id')->all(), 0, $app->branches);
        $missing = $app->branches - count($keep);

        if ($missing > 0) {
            $keep = [...$keep, ...Location::query()
                ->whereNotIn('id', $keep)
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->limit($missing)
                ->pluck('id')
                ->all()];
        }

        $app->locations()->sync($keep);
    }

    /**
     * No paid period is running: trialing, grace, past due, or active without
     * a price and provider (a complimentary period, also right after
     * changePlan() moved it to the plan being paid for).
     */
    private function isUnpaid(Subscription $locked): bool
    {
        return in_array($locked->status, [SubscriptionStatus::Trialing, SubscriptionStatus::Grace, SubscriptionStatus::PastDue], true)
            || ($locked->status === SubscriptionStatus::Active && $locked->plan_price_id === null && $locked->provider === null);
    }

    private function ensureOpenPeriod(Subscription $locked, CarbonImmutable $now): void
    {
        if (! in_array($locked->status, self::PAID, true)
            || $locked->current_period_ends_at === null
            || $now->greaterThanOrEqualTo($locked->current_period_ends_at)) {
            throw InvalidSubscriptionTransitionException::from($locked->status);
        }
    }

    private function ensurePeriod(CarbonImmutable $startsAt, CarbonImmutable $endsAt): void
    {
        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            throw new InvalidArgumentException('A subscription period must end after it starts.');
        }
    }

    private function ensurePriceOfPlan(?PlanPrice $price, int $planId): void
    {
        if ($price !== null && (int) $price->plan_id !== $planId) {
            throw new InvalidArgumentException('The price does not belong to the subscription\'s plan.');
        }
    }

    private function ensureCurrentTenant(Tenant $tenant): void
    {
        if (! $this->context->check() || $this->context->id() !== (int) $tenant->getKey()) {
            throw new CrossTenantWriteException('Subscriptions can only be changed for the tenant in the current TenantContext.');
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function record(
        Subscription $subscription,
        SubscriptionEventType $type,
        ?SubscriptionStatus $from,
        ?SubscriptionStatus $to,
        CarbonImmutable $at,
        array $meta = [],
    ): void {
        (new SubscriptionEvent)->forceFill([
            'tenant_id' => $subscription->tenant_id,
            'subscription_id' => $subscription->getKey(),
            'type' => $type,
            'from_status' => $from,
            'to_status' => $to,
            'meta' => $meta,
            'occurred_at' => $at,
        ])->save();
    }
}
