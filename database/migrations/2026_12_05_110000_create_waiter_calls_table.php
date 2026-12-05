<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Guest calls from table QR menus (docs/architecture/notifications.md,
     * phase N1). Append-only history for the /app calls screen; pruned after
     * 90 days. The table's branch is enforced by the composite FK.
     */
    public function up(): void
    {
        Schema::create('waiter_calls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('location_id');
            $table->unsignedBigInteger('location_table_id');
            $table->string('reason', 16);
            $table->timestamp('created_at');

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'location_id', 'created_at']);
            $table->index('created_at');

            $table->foreign(['tenant_id', 'location_id'])->references(['tenant_id', 'id'])->on('locations')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'location_id', 'location_table_id'])
                ->references(['tenant_id', 'location_id', 'id'])
                ->on('location_tables')
                ->cascadeOnDelete();
        });

        DB::statement("ALTER TABLE waiter_calls ADD CONSTRAINT waiter_calls_reason_check CHECK (reason IN ('waiter', 'bill'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('waiter_calls');
    }
};
