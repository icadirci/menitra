<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Devices in the shop (docs/architecture/setup-wizard.md § S2).
     *
     * - shop_products: kind (qr_stand | device), setup_role (devices only, the
     *   wizard slot), stock_status (in_stock | on_order | out_of_stock) and
     *   supply_days for on-order products. Existing products stay QR stands.
     * - shop_orders: on-site installation bought with the order (fee for the
     *   delivery province, from shop_settings); included in the total.
     *
     * Additive only.
     */
    public function up(): void
    {
        Schema::table('shop_products', function (Blueprint $table): void {
            $table->string('kind', 16)->default('qr_stand');
            $table->string('setup_role', 24)->nullable();
            $table->string('stock_status', 16)->default('in_stock');
            $table->unsignedSmallInteger('supply_days')->nullable();

            $table->index(['kind', 'is_active']);
        });
        DB::statement("ALTER TABLE shop_products ADD CONSTRAINT shop_products_device_fields CHECK ((kind = 'device' AND is_personalized = false) OR (kind <> 'device' AND setup_role IS NULL))");

        Schema::table('shop_orders', function (Blueprint $table): void {
            $table->bigInteger('installation_amount')->default(0);
            $table->string('installation_province', 40)->nullable();
        });
        DB::statement('ALTER TABLE shop_orders DROP CONSTRAINT shop_orders_total');
        DB::statement('ALTER TABLE shop_orders ADD CONSTRAINT shop_orders_total CHECK (total_amount = subtotal_amount + shipping_amount + installation_amount AND total_amount > 0 AND shipping_amount >= 0 AND installation_amount >= 0)');
        DB::statement('ALTER TABLE shop_orders ADD CONSTRAINT shop_orders_installation CHECK ((installation_province IS NULL AND installation_amount = 0) OR installation_province IS NOT NULL)');
    }

    /**
     * Fails while an order has an installation fee (the old total check would
     * no longer hold); such orders are never rewritten silently.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE shop_orders DROP CONSTRAINT IF EXISTS shop_orders_installation');
        DB::statement('ALTER TABLE shop_orders DROP CONSTRAINT shop_orders_total');
        DB::statement('ALTER TABLE shop_orders ADD CONSTRAINT shop_orders_total CHECK (total_amount = subtotal_amount + shipping_amount AND total_amount > 0 AND shipping_amount >= 0)');

        Schema::table('shop_orders', function (Blueprint $table): void {
            $table->dropColumn(['installation_amount', 'installation_province']);
        });

        DB::statement('ALTER TABLE shop_products DROP CONSTRAINT IF EXISTS shop_products_device_fields');

        Schema::table('shop_products', function (Blueprint $table): void {
            $table->dropIndex(['kind', 'is_active']);
            $table->dropColumn(['kind', 'setup_role', 'stock_status', 'supply_days']);
        });
    }
};
