<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Setup wizard phase S3 (docs/architecture/setup-wizard.md):
     *
     * - shop_product_components: a device with components is a set (e.g. till
     *   set = till computer + receipt printer) sold at its own price; the
     *   components give the wizard roles it covers. Platform data.
     * - shop_products.shipping_amount: extra shipping per unit (heavy items),
     *   added on top of the order's flat shipping; null = none.
     * - shop_order_items.contents: snapshot of a set's contents for fulfilment.
     *
     * Additive only.
     */
    public function up(): void
    {
        Schema::create('shop_product_components', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bundle_id')->constrained('shop_products')->cascadeOnDelete();
            $table->foreignId('component_id')->constrained('shop_products')->restrictOnDelete();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->timestamps();

            $table->unique(['bundle_id', 'component_id']);
        });
        DB::statement('ALTER TABLE shop_product_components ADD CONSTRAINT shop_product_components_values CHECK (bundle_id <> component_id AND quantity BETWEEN 1 AND 100)');

        Schema::table('shop_products', function (Blueprint $table): void {
            $table->bigInteger('shipping_amount')->nullable();
        });
        DB::statement('ALTER TABLE shop_products ADD CONSTRAINT shop_products_shipping CHECK (shipping_amount IS NULL OR shipping_amount >= 0)');

        Schema::table('shop_order_items', function (Blueprint $table): void {
            $table->string('contents', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shop_order_items', function (Blueprint $table): void {
            $table->dropColumn('contents');
        });

        DB::statement('ALTER TABLE shop_products DROP CONSTRAINT IF EXISTS shop_products_shipping');

        Schema::table('shop_products', function (Blueprint $table): void {
            $table->dropColumn('shipping_amount');
        });

        Schema::dropIfExists('shop_product_components');
    }
};
