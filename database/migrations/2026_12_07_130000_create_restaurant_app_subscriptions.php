<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Billing the restaurant app add-on (docs/architecture/subscriptions.md
     * § Restaurant app add-on, decided 2026-12-07):
     *
     * - restaurant_app_settings: the first branch keeps the full price, every
     *   further branch costs `additional_branch_amount` (volume discount).
     * - subscription_restaurant_apps: the add-on of a subscription (one row
     *   per subscription; no row = no add-on). Quantities plus a copy of the
     *   rates at purchase time, so a later price change in /admin never
     *   alters a running period. `pending_*` holds a decrease or removal
     *   that applies at `pending_effective_at`, the end of the paid segment
     *   running when it was scheduled (pending_branches = 0 removes it).
     * - subscription_restaurant_app_locations: the branches the add-on covers
     *   (at most `branches`); devices pair only there.
     * - payment_restaurant_apps: what a payment bought (quantities, rates and
     *   the add-on's part of the amount), applied as stored when the payment
     *   succeeds, so card and bank transfer apply the same thing.
     * - desktop_devices.suspended_at: devices over the paid limit after a
     *   trial or a decrease are suspended (never deleted); sales upload keeps
     *   working.
     *
     * Additive only.
     */
    public function up(): void
    {
        Schema::table('restaurant_app_settings', function (Blueprint $table): void {
            $table->bigInteger('additional_branch_amount')->default(74_900)->after('monthly_amount');
        });

        DB::statement('ALTER TABLE restaurant_app_settings DROP CONSTRAINT restaurant_app_settings_values');
        DB::statement('ALTER TABLE restaurant_app_settings ADD CONSTRAINT restaurant_app_settings_values CHECK (monthly_amount > 0 AND additional_branch_amount >= 0 AND extra_pos_amount >= 0 AND extra_waiter_amount >= 0 AND extra_kitchen_amount >= 0 AND yearly_months BETWEEN 1 AND 12)');

        Schema::create('subscription_restaurant_apps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('subscription_id')->unique();
            $this->configurationColumns($table);
            $table->unsignedSmallInteger('pending_branches')->nullable();
            $table->unsignedSmallInteger('pending_extra_pos')->nullable();
            $table->unsignedSmallInteger('pending_extra_waiter')->nullable();
            $table->unsignedSmallInteger('pending_extra_kitchen')->nullable();
            // The end of the paid segment running when the change was scheduled.
            $table->timestamp('pending_effective_at')->nullable();
            $table->timestamps();

            $table->index('pending_effective_at');

            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'subscription_id'])->references(['tenant_id', 'id'])->on('subscriptions')->cascadeOnDelete();
        });

        $this->configurationChecks('subscription_restaurant_apps');
        // All set or none (num_nulls: a partly null row must not pass as "unknown").
        DB::statement('ALTER TABLE subscription_restaurant_apps ADD CONSTRAINT subscription_restaurant_apps_pending CHECK (
            num_nulls(pending_branches, pending_extra_pos, pending_extra_waiter, pending_extra_kitchen, pending_effective_at) IN (0, 5)
            AND COALESCE(pending_branches BETWEEN 0 AND 50 AND pending_extra_pos BETWEEN 0 AND 50 AND pending_extra_waiter BETWEEN 0 AND 50 AND pending_extra_kitchen BETWEEN 0 AND 50, TRUE)
        )');

        Schema::create('subscription_restaurant_app_locations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('subscription_restaurant_app_id');
            $table->unsignedBigInteger('location_id');
            $table->timestamps();

            $table->unique(['subscription_restaurant_app_id', 'location_id']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'location_id']);
            $table->foreign(['tenant_id', 'subscription_restaurant_app_id'])->references(['tenant_id', 'id'])->on('subscription_restaurant_apps')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'location_id'])->references(['tenant_id', 'id'])->on('locations')->cascadeOnDelete();
        });

        Schema::create('payment_restaurant_apps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('payment_id')->unique();
            $this->configurationColumns($table);
            // The add-on's part of the payment for all its periods, before an upgrade credit.
            $table->bigInteger('amount');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'payment_id'])->references(['tenant_id', 'id'])->on('payments')->cascadeOnDelete();
        });

        $this->configurationChecks('payment_restaurant_apps');
        DB::statement('ALTER TABLE payment_restaurant_apps ADD CONSTRAINT payment_restaurant_apps_amount CHECK (amount >= 0)');

        Schema::table('desktop_devices', function (Blueprint $table): void {
            $table->timestamp('suspended_at')->nullable()->after('revoked_at');
        });
    }

    public function down(): void
    {
        Schema::table('desktop_devices', function (Blueprint $table): void {
            $table->dropColumn('suspended_at');
        });

        Schema::dropIfExists('payment_restaurant_apps');
        Schema::dropIfExists('subscription_restaurant_app_locations');
        Schema::dropIfExists('subscription_restaurant_apps');

        DB::statement('ALTER TABLE restaurant_app_settings DROP CONSTRAINT restaurant_app_settings_values');
        DB::statement('ALTER TABLE restaurant_app_settings ADD CONSTRAINT restaurant_app_settings_values CHECK (monthly_amount > 0 AND extra_pos_amount >= 0 AND extra_waiter_amount >= 0 AND extra_kitchen_amount >= 0 AND yearly_months BETWEEN 1 AND 12)');

        Schema::table('restaurant_app_settings', function (Blueprint $table): void {
            $table->dropColumn('additional_branch_amount');
        });
    }

    /**
     * Quantities and the rates they were bought at (kuruş, monthly, KDV-inclusive).
     */
    private function configurationColumns(Blueprint $table): void
    {
        $table->unsignedSmallInteger('branches');
        $table->unsignedSmallInteger('extra_pos')->default(0);
        $table->unsignedSmallInteger('extra_waiter')->default(0);
        $table->unsignedSmallInteger('extra_kitchen')->default(0);
        $table->bigInteger('first_branch_amount');
        $table->bigInteger('additional_branch_amount');
        $table->bigInteger('extra_pos_amount');
        $table->bigInteger('extra_waiter_amount');
        $table->bigInteger('extra_kitchen_amount');
        $table->unsignedSmallInteger('included_pos_devices');
        $table->unsignedSmallInteger('included_waiter_devices');
        $table->unsignedSmallInteger('included_kitchen_displays');
        $table->unsignedSmallInteger('yearly_months');
        $table->char('currency', 3);
    }

    private function configurationChecks(string $table): void
    {
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_quantities CHECK (branches BETWEEN 1 AND 50 AND extra_pos BETWEEN 0 AND 50 AND extra_waiter BETWEEN 0 AND 50 AND extra_kitchen BETWEEN 0 AND 50)");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_rates CHECK (first_branch_amount >= 0 AND additional_branch_amount >= 0 AND extra_pos_amount >= 0 AND extra_waiter_amount >= 0 AND extra_kitchen_amount >= 0 AND yearly_months BETWEEN 1 AND 12)");
    }
};
