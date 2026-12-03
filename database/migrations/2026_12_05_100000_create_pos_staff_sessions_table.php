<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menitra Desktop staff sessions (docs/desktop-plan.md § Faz D4): a POS
     * staff member signs in on a paired device with their PIN and gets a
     * short-lived token for management writes. The token is stored only as a
     * SHA-256 hash; a session belongs to one device and one staff member of
     * the same tenant (composite FKs).
     */
    public function up(): void
    {
        Schema::create('pos_staff_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('desktop_device_id');
            $table->unsignedBigInteger('pos_staff_id');
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'pos_staff_id']);

            $table->foreign(['tenant_id', 'desktop_device_id'])->references(['tenant_id', 'id'])->on('desktop_devices')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'pos_staff_id'])->references(['tenant_id', 'id'])->on('pos_staff')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_staff_sessions');
    }
};
