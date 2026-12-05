<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Delivery queue of staff notifications to Menitra Desktop and Mobile
     * (docs/architecture/notifications.md, phase N2). The id is the sequence
     * devices poll after. Short-lived: pruned after 2 days.
     *
     * pos_staff_id null = every waiter of the branch; otherwise only that
     * staff member's devices (plus managers when notify_managers).
     */
    public function up(): void
    {
        Schema::create('staff_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('location_id');
            $table->string('type', 24);
            $table->unsignedBigInteger('location_table_id')->nullable();
            $table->unsignedBigInteger('pos_staff_id')->nullable();
            $table->boolean('notify_managers')->default(false);
            $table->timestamp('expires_at');
            $table->timestamp('created_at');

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'location_id', 'id']);
            $table->index('created_at');

            $table->foreign(['tenant_id', 'location_id'])->references(['tenant_id', 'id'])->on('locations')->cascadeOnDelete();
            // MATCH SIMPLE: skipped while the nullable column is null.
            $table->foreign(['tenant_id', 'location_id', 'location_table_id'])
                ->references(['tenant_id', 'location_id', 'id'])
                ->on('location_tables')
                ->cascadeOnDelete();
            $table->foreign(['tenant_id', 'pos_staff_id'])->references(['tenant_id', 'id'])->on('pos_staff')->cascadeOnDelete();
        });

        DB::statement("ALTER TABLE staff_notifications ADD CONSTRAINT staff_notifications_type_check CHECK (type IN ('waiter_call', 'bill_request', 'order_ready'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_notifications');
    }
};
