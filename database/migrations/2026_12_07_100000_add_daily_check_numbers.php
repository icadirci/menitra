<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Check numbers start again at 1 every business day (user decision
     * 2026-12-07). The day changes at an hour each branch chooses in /app
     * (kasa ayarları), because some places are open past midnight. A check's
     * number is unique within its branch and number day.
     */
    public function up(): void
    {
        Schema::table('location_pos_settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('check_number_reset_hour')->default(5);
        });
        DB::statement('ALTER TABLE location_pos_settings ADD CONSTRAINT location_pos_settings_reset_hour_check CHECK (check_number_reset_hour <= 23)');

        Schema::table('pos_location_sync', function (Blueprint $table): void {
            $table->date('number_day')->nullable();
        });

        Schema::table('pos_checks', function (Blueprint $table): void {
            $table->date('number_day')->nullable();
        });
        // Checks from before this change keep their numbers on the day they were opened.
        DB::statement('UPDATE pos_checks SET number_day = (opened_at::date)');
        DB::statement('ALTER TABLE pos_checks ALTER COLUMN number_day SET NOT NULL');

        Schema::table('pos_checks', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'location_id', 'number']);
            $table->unique(['tenant_id', 'location_id', 'number_day', 'number']);
        });
    }

    /**
     * The old per-branch unique number is not restored: daily numbers repeat.
     */
    public function down(): void
    {
        Schema::table('pos_checks', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'location_id', 'number_day', 'number']);
            $table->dropColumn('number_day');
        });
        Schema::table('pos_location_sync', function (Blueprint $table): void {
            $table->dropColumn('number_day');
        });
        Schema::table('location_pos_settings', function (Blueprint $table): void {
            $table->dropColumn('check_number_reset_hour');
        });
    }
};
