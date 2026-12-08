<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * On-site installation offered by the setup wizard (docs/architecture/
     * setup-wizard.md): free (or home_amount) in the home province, a fixed
     * fee elsewhere. Amounts in kuruş, KDV-inclusive. Additive only.
     */
    public function up(): void
    {
        Schema::table('shop_settings', function (Blueprint $table): void {
            $table->boolean('onsite_setup_enabled')->default(true);
            $table->string('onsite_setup_home_province', 40)->default('Şanlıurfa');
            $table->bigInteger('onsite_setup_home_amount')->default(0);
            $table->bigInteger('onsite_setup_amount')->default(1_000_000);
        });

        DB::statement('ALTER TABLE shop_settings ADD CONSTRAINT shop_settings_onsite_amounts CHECK (onsite_setup_home_amount >= 0 AND onsite_setup_amount >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE shop_settings DROP CONSTRAINT IF EXISTS shop_settings_onsite_amounts');

        Schema::table('shop_settings', function (Blueprint $table): void {
            $table->dropColumn(['onsite_setup_enabled', 'onsite_setup_home_province', 'onsite_setup_home_amount', 'onsite_setup_amount']);
        });
    }
};
