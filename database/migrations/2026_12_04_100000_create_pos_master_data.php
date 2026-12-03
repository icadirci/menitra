<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menitra Desktop master data (docs/desktop-plan.md § Faz D2), additive only:
     *
     * - location_areas: dining areas of a branch (Salon, Bahçe, Teras).
     * - location_tables: area, capacity and floor-plan position.
     * - menu_categories: kitchen station and default VAT rate; menu_items:
     *   optional VAT override (null = the category's rate). Rates are percent
     *   (Turkish KDV 1 / 10 / 20; the allowed list is config desktop.vat_rates).
     * - pos_staff: till staff with a PIN (PBKDF2 hash + salt), separate from
     *   web team members.
     * - location_pos_settings: receipt details, service charge and the menu
     *   that categories created on the desktop go to (chosen on the web).
     */
    public function up(): void
    {
        Schema::create('location_areas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('location_id');
            $table->string('name', 64);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'location_id', 'id']);
            $table->unique(['tenant_id', 'location_id', 'name']);

            $table->foreign(['tenant_id', 'location_id'])->references(['tenant_id', 'id'])->on('locations')->cascadeOnDelete();
        });

        Schema::table('location_tables', function (Blueprint $table): void {
            $table->unsignedBigInteger('location_area_id')->nullable()->after('location_id');
            $table->smallInteger('capacity')->default(4);
            $table->smallInteger('pos_x')->nullable();
            $table->smallInteger('pos_y')->nullable();
            $table->smallInteger('pos_width')->nullable();
        });

        // The area must be one of the table's own branch; deleting an area
        // keeps its tables (area becomes null).
        DB::statement('ALTER TABLE location_tables ADD CONSTRAINT location_tables_area_fk FOREIGN KEY (tenant_id, location_id, location_area_id) REFERENCES location_areas (tenant_id, location_id, id) ON DELETE SET NULL (location_area_id)');
        DB::statement('ALTER TABLE location_tables ADD CONSTRAINT location_tables_capacity_check CHECK (capacity BETWEEN 1 AND 99)');
        DB::statement('ALTER TABLE location_tables ADD CONSTRAINT location_tables_position_check CHECK ((pos_x IS NULL OR pos_x BETWEEN 0 AND 10000) AND (pos_y IS NULL OR pos_y BETWEEN 0 AND 10000) AND (pos_width IS NULL OR pos_width BETWEEN 40 AND 1000))');

        Schema::table('menu_categories', function (Blueprint $table): void {
            $table->string('kitchen_station', 16)->default('hot');
            $table->smallInteger('vat_rate')->default(10);
        });
        DB::statement("ALTER TABLE menu_categories ADD CONSTRAINT menu_categories_kitchen_station_check CHECK (kitchen_station IN ('hot', 'cold', 'grill', 'bar'))");
        DB::statement('ALTER TABLE menu_categories ADD CONSTRAINT menu_categories_vat_rate_check CHECK (vat_rate BETWEEN 0 AND 100)');

        Schema::table('menu_items', function (Blueprint $table): void {
            $table->smallInteger('vat_rate')->nullable();
        });
        DB::statement('ALTER TABLE menu_items ADD CONSTRAINT menu_items_vat_rate_check CHECK (vat_rate IS NULL OR vat_rate BETWEEN 0 AND 100)');

        Schema::create('pos_staff', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            // null = works at every branch of the tenant.
            $table->unsignedBigInteger('location_id')->nullable();
            $table->string('name', 64);
            $table->string('role', 16);
            $table->char('pin_hash', 64);
            $table->char('pin_salt', 32);
            $table->integer('pin_iterations');
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'location_id']);

            $table->foreign(['tenant_id', 'location_id'])->references(['tenant_id', 'id'])->on('locations')->cascadeOnDelete();
        });
        DB::statement("ALTER TABLE pos_staff ADD CONSTRAINT pos_staff_role_check CHECK (role IN ('manager', 'cashier', 'waiter', 'kitchen'))");

        Schema::create('location_pos_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('location_id');
            $table->unsignedBigInteger('pos_menu_id')->nullable();
            $table->string('tax_office', 64)->nullable();
            $table->text('tax_number')->nullable();
            $table->string('receipt_footer', 200)->nullable();
            $table->smallInteger('service_charge_percent')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'location_id']);

            $table->foreign(['tenant_id', 'location_id'])->references(['tenant_id', 'id'])->on('locations')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE location_pos_settings ADD CONSTRAINT location_pos_settings_menu_fk FOREIGN KEY (tenant_id, pos_menu_id) REFERENCES menus (tenant_id, id) ON DELETE SET NULL (pos_menu_id)');
        DB::statement('ALTER TABLE location_pos_settings ADD CONSTRAINT location_pos_settings_service_check CHECK (service_charge_percent BETWEEN 0 AND 25)');
    }

    public function down(): void
    {
        Schema::dropIfExists('location_pos_settings');
        Schema::dropIfExists('pos_staff');

        Schema::table('menu_items', function (Blueprint $table): void {
            $table->dropColumn('vat_rate');
        });

        DB::statement('ALTER TABLE menu_categories DROP CONSTRAINT IF EXISTS menu_categories_kitchen_station_check');
        DB::statement('ALTER TABLE menu_categories DROP CONSTRAINT IF EXISTS menu_categories_vat_rate_check');
        Schema::table('menu_categories', function (Blueprint $table): void {
            $table->dropColumn(['kitchen_station', 'vat_rate']);
        });

        DB::statement('ALTER TABLE location_tables DROP CONSTRAINT IF EXISTS location_tables_area_fk');
        DB::statement('ALTER TABLE location_tables DROP CONSTRAINT IF EXISTS location_tables_capacity_check');
        DB::statement('ALTER TABLE location_tables DROP CONSTRAINT IF EXISTS location_tables_position_check');
        Schema::table('location_tables', function (Blueprint $table): void {
            $table->dropColumn(['location_area_id', 'capacity', 'pos_x', 'pos_y', 'pos_width']);
        });

        Schema::dropIfExists('location_areas');
    }
};
