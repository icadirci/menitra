<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pricing of the "Restoran & Kafe Uygulaması" add-on (Menitra Desktop
     * till, waiter phones, kitchen display) shown on the marketing site.
     * Platform data, a single row (id = 1) edited by super admins in /admin.
     * Amounts are monthly, per branch, in kuruş, KDV-inclusive (like plan
     * prices); the yearly price is `yearly_months` × the monthly price.
     *
     * Display only for now: subscriptions and checkout don't charge the
     * add-on yet (docs/architecture/subscriptions.md § Restaurant app add-on).
     * Additive only; without a row the model's defaults apply.
     */
    public function up(): void
    {
        Schema::create('restaurant_app_settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('is_public')->default(true);
            $table->boolean('is_early_access')->default(true);
            $table->bigInteger('monthly_amount')->default(99_900);
            $table->bigInteger('extra_pos_amount')->default(24_900);
            $table->bigInteger('extra_waiter_amount')->default(6_900);
            $table->bigInteger('extra_kitchen_amount')->default(14_900);
            $table->unsignedSmallInteger('included_pos_devices')->default(1);
            $table->unsignedSmallInteger('included_waiter_devices')->default(3);
            $table->unsignedSmallInteger('included_kitchen_displays')->default(1);
            $table->unsignedSmallInteger('yearly_months')->default(8);
            $table->char('currency', 3)->default('TRY');
            $table->timestamps();
        });

        DB::statement('ALTER TABLE restaurant_app_settings ADD CONSTRAINT restaurant_app_settings_single_row CHECK (id = 1)');
        DB::statement('ALTER TABLE restaurant_app_settings ADD CONSTRAINT restaurant_app_settings_values CHECK (monthly_amount > 0 AND extra_pos_amount >= 0 AND extra_waiter_amount >= 0 AND extra_kitchen_amount >= 0 AND yearly_months BETWEEN 1 AND 12)');
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_app_settings');
    }
};
