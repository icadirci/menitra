<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menitra Desktop (docs/architecture/desktop-api.md): paired devices and
     * their one-time pairing codes. Codes and tokens are stored only as
     * SHA-256 hashes. A device belongs to one branch; the composite FKs keep
     * it inside its tenant.
     *
     * Existing plans get the desktop_pos feature: Professional and
     * Multi-Branch on, every other plan off (decided 2026-12-03).
     */
    public function up(): void
    {
        Schema::create('desktop_devices', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('location_id');
            $table->string('name', 64);
            $table->string('role', 16);
            $table->char('token_hash', 64)->unique();
            $table->unsignedBigInteger('paired_by_membership_id')->nullable();
            $table->string('app_version', 32)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'location_id']);

            $table->foreign(['tenant_id', 'location_id'])->references(['tenant_id', 'id'])->on('locations')->cascadeOnDelete();
        });

        Schema::create('desktop_pairing_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('location_id');
            $table->string('role', 16);
            $table->string('name', 64);
            $table->char('code_hash', 64)->unique();
            $table->unsignedBigInteger('created_by_membership_id')->nullable();
            $table->unsignedBigInteger('desktop_device_id')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'location_id']);

            $table->foreign(['tenant_id', 'location_id'])->references(['tenant_id', 'id'])->on('locations')->cascadeOnDelete();
        });

        // Composite FKs that null only the membership / device column on delete
        // (PostgreSQL 15 column list), like tenant_invitations.
        DB::statement('ALTER TABLE desktop_devices ADD CONSTRAINT desktop_devices_paired_by_fk FOREIGN KEY (tenant_id, paired_by_membership_id) REFERENCES tenant_user (tenant_id, id) ON DELETE SET NULL (paired_by_membership_id)');
        DB::statement('ALTER TABLE desktop_pairing_codes ADD CONSTRAINT desktop_pairing_codes_created_by_fk FOREIGN KEY (tenant_id, created_by_membership_id) REFERENCES tenant_user (tenant_id, id) ON DELETE SET NULL (created_by_membership_id)');
        DB::statement('ALTER TABLE desktop_pairing_codes ADD CONSTRAINT desktop_pairing_codes_device_fk FOREIGN KEY (tenant_id, desktop_device_id) REFERENCES desktop_devices (tenant_id, id) ON DELETE SET NULL (desktop_device_id)');
        DB::statement("ALTER TABLE desktop_devices ADD CONSTRAINT desktop_devices_role_check CHECK (role IN ('pos', 'waiter', 'kitchen'))");
        DB::statement("ALTER TABLE desktop_pairing_codes ADD CONSTRAINT desktop_pairing_codes_role_check CHECK (role IN ('pos', 'waiter', 'kitchen'))");

        $now = now();

        foreach (DB::table('plans')->get(['id', 'code']) as $plan) {
            DB::table('plan_limits')->insertOrIgnore([
                'plan_id' => $plan->id,
                'feature' => 'desktop_pos',
                'limit_value' => in_array($plan->code, ['pro', 'multi-branch'], true) ? 1 : 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('plan_limits')->where('feature', 'desktop_pos')->delete();

        Schema::dropIfExists('desktop_pairing_codes');
        Schema::dropIfExists('desktop_devices');
    }
};
