<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sales data of Menitra Desktop and Mobile (docs/desktop-plan.md § Faz D5,
     * docs/architecture/desktop-api.md § Sales). Devices upload an operation
     * log (pos_operations, client ULIDs); the server applies it in order and
     * keeps the derived state in pos_checks and its children. Kept
     * indefinitely (user decision 2026-12-04); additive only.
     *
     * pos_location_sync holds one row per branch: the feed sequence and the
     * check number counter. It is locked for every upload, so sequence
     * numbers of a branch commit in order and the feed never skips one.
     */
    public function up(): void
    {
        Schema::create('pos_location_sync', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('location_id');
            $table->unsignedBigInteger('seq')->default(0);
            $table->unsignedBigInteger('next_check_number')->default(1);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'location_id']);
            $table->foreign(['tenant_id', 'location_id'])->references(['tenant_id', 'id'])->on('locations')->cascadeOnDelete();
        });

        Schema::create('pos_checks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('location_id');
            $table->char('public_id', 26);
            $table->unsignedBigInteger('number');
            $table->unsignedInteger('local_number')->nullable();
            $table->string('kind', 8)->default('dine');
            $table->unsignedBigInteger('location_table_id')->nullable();
            $table->string('status', 10)->default('open');
            $table->unsignedSmallInteger('guests')->default(0);
            $table->unsignedBigInteger('waiter_pos_staff_id')->nullable();
            $table->string('customer_name', 200)->nullable();
            $table->text('customer_phone')->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedSmallInteger('discount_percent')->default(0);
            $table->unsignedSmallInteger('service_percent')->default(0);
            $table->bigInteger('total')->default(0);
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('opened_by_pos_staff_id')->nullable();
            $table->unsignedBigInteger('closed_by_pos_staff_id')->nullable();
            $table->string('cancel_reason', 120)->nullable();
            $table->unsignedBigInteger('seq')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'public_id']);
            $table->unique(['tenant_id', 'location_id', 'number']);
            $table->index(['tenant_id', 'location_id', 'seq']);
            $table->index(['tenant_id', 'location_id', 'status']);

            $table->foreign(['tenant_id', 'location_id'])->references(['tenant_id', 'id'])->on('locations')->cascadeOnDelete();
        });

        // Composite FKs whose nullable column is cleared on delete (PostgreSQL 15
        // column list), so the tenant_id of the check is never touched.
        DB::statement('ALTER TABLE pos_checks ADD CONSTRAINT pos_checks_table_fk FOREIGN KEY (tenant_id, location_id, location_table_id) REFERENCES location_tables (tenant_id, location_id, id) ON DELETE SET NULL (location_table_id)');
        foreach (['waiter_pos_staff_id', 'opened_by_pos_staff_id', 'closed_by_pos_staff_id'] as $column) {
            DB::statement("ALTER TABLE pos_checks ADD CONSTRAINT pos_checks_{$column}_fk FOREIGN KEY (tenant_id, {$column}) REFERENCES pos_staff (tenant_id, id) ON DELETE SET NULL ({$column})");
        }
        DB::statement("ALTER TABLE pos_checks ADD CONSTRAINT pos_checks_kind_check CHECK (kind IN ('dine', 'take', 'delivery'))");
        DB::statement("ALTER TABLE pos_checks ADD CONSTRAINT pos_checks_status_check CHECK (status IN ('open', 'paid', 'cancelled'))");
        DB::statement('ALTER TABLE pos_checks ADD CONSTRAINT pos_checks_percent_check CHECK (discount_percent <= 100 AND service_percent <= 100)');

        Schema::create('pos_check_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('pos_check_id');
            $table->char('public_id', 26);
            // Catalog references are kept as text: an item deleted later must
            // not remove or change what was sold.
            $table->char('item_public_id', 26)->nullable();
            $table->char('variant_public_id', 26)->nullable();
            $table->string('name', 200);
            $table->string('option', 120)->nullable();
            $table->bigInteger('unit_price');
            $table->unsignedInteger('qty');
            $table->unsignedInteger('sent_qty')->default(0);
            $table->string('note', 200)->nullable();
            $table->unsignedSmallInteger('vat_rate');
            $table->string('station', 8)->default('hot');
            $table->unsignedBigInteger('added_by_pos_staff_id')->nullable();
            $table->timestamp('added_at');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'public_id']);
            $table->index(['tenant_id', 'pos_check_id']);
            $table->foreign(['tenant_id', 'pos_check_id'])->references(['tenant_id', 'id'])->on('pos_checks')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE pos_check_lines ADD CONSTRAINT pos_check_lines_staff_fk FOREIGN KEY (tenant_id, added_by_pos_staff_id) REFERENCES pos_staff (tenant_id, id) ON DELETE SET NULL (added_by_pos_staff_id)');
        DB::statement('ALTER TABLE pos_check_lines ADD CONSTRAINT pos_check_lines_qty_check CHECK (sent_qty <= qty AND vat_rate <= 100)');

        Schema::create('pos_check_voids', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('pos_check_id');
            $table->char('line_public_id', 26);
            $table->string('name', 200);
            $table->unsignedInteger('qty');
            $table->bigInteger('amount');
            $table->string('reason', 120);
            $table->unsignedBigInteger('pos_staff_id')->nullable();
            $table->timestamp('voided_at');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'pos_check_id']);
            $table->foreign(['tenant_id', 'pos_check_id'])->references(['tenant_id', 'id'])->on('pos_checks')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE pos_check_voids ADD CONSTRAINT pos_check_voids_staff_fk FOREIGN KEY (tenant_id, pos_staff_id) REFERENCES pos_staff (tenant_id, id) ON DELETE SET NULL (pos_staff_id)');

        Schema::create('pos_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('pos_check_id');
            $table->char('public_id', 26);
            $table->string('method', 8);
            $table->bigInteger('amount');
            $table->bigInteger('tendered')->nullable();
            $table->unsignedBigInteger('pos_staff_id')->nullable();
            $table->timestamp('paid_at');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'public_id']);
            $table->index(['tenant_id', 'pos_check_id']);
            $table->foreign(['tenant_id', 'pos_check_id'])->references(['tenant_id', 'id'])->on('pos_checks')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE pos_payments ADD CONSTRAINT pos_payments_staff_fk FOREIGN KEY (tenant_id, pos_staff_id) REFERENCES pos_staff (tenant_id, id) ON DELETE SET NULL (pos_staff_id)');
        DB::statement("ALTER TABLE pos_payments ADD CONSTRAINT pos_payments_method_check CHECK (method IN ('cash', 'card', 'meal'))");
        DB::statement('ALTER TABLE pos_payments ADD CONSTRAINT pos_payments_amount_check CHECK (amount > 0)');

        Schema::create('pos_kitchen_tickets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('location_id');
            $table->unsignedBigInteger('pos_check_id');
            $table->char('public_id', 26);
            $table->string('status', 8)->default('new');
            $table->string('note', 200)->nullable();
            $table->unsignedBigInteger('sent_by_pos_staff_id')->nullable();
            $table->timestamp('sent_at');
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('done_at')->nullable();
            // "Still waiting" reminders while the ticket stays ready (N6).
            $table->unsignedSmallInteger('reminders_sent')->default(0);
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'public_id']);
            $table->index(['tenant_id', 'pos_check_id']);
            $table->index(['tenant_id', 'location_id', 'status']);
            $table->foreign(['tenant_id', 'location_id'])->references(['tenant_id', 'id'])->on('locations')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'pos_check_id'])->references(['tenant_id', 'id'])->on('pos_checks')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE pos_kitchen_tickets ADD CONSTRAINT pos_kitchen_tickets_staff_fk FOREIGN KEY (tenant_id, sent_by_pos_staff_id) REFERENCES pos_staff (tenant_id, id) ON DELETE SET NULL (sent_by_pos_staff_id)');
        DB::statement("ALTER TABLE pos_kitchen_tickets ADD CONSTRAINT pos_kitchen_tickets_status_check CHECK (status IN ('new', 'prep', 'ready', 'done'))");

        Schema::create('pos_kitchen_ticket_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('pos_kitchen_ticket_id');
            $table->char('line_public_id', 26);
            $table->string('name', 320);
            $table->string('note', 200)->nullable();
            $table->string('station', 8)->default('hot');
            $table->unsignedInteger('qty');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'pos_kitchen_ticket_id']);
            $table->foreign(['tenant_id', 'pos_kitchen_ticket_id'])->references(['tenant_id', 'id'])->on('pos_kitchen_tickets')->cascadeOnDelete();
        });

        Schema::create('pos_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('location_id');
            $table->char('public_id', 26);
            $table->unsignedBigInteger('desktop_device_id')->nullable();
            $table->unsignedBigInteger('pos_staff_id')->nullable();
            $table->string('type', 24);
            $table->jsonb('payload');
            $table->timestamp('occurred_at');
            $table->string('status', 10);
            $table->string('error', 40)->nullable();
            $table->unsignedBigInteger('seq')->nullable();
            $table->timestamp('created_at');

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'public_id']);
            $table->index(['tenant_id', 'location_id', 'seq']);
            $table->foreign(['tenant_id', 'location_id'])->references(['tenant_id', 'id'])->on('locations')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE pos_operations ADD CONSTRAINT pos_operations_device_fk FOREIGN KEY (tenant_id, desktop_device_id) REFERENCES desktop_devices (tenant_id, id) ON DELETE SET NULL (desktop_device_id)');
        DB::statement('ALTER TABLE pos_operations ADD CONSTRAINT pos_operations_staff_fk FOREIGN KEY (tenant_id, pos_staff_id) REFERENCES pos_staff (tenant_id, id) ON DELETE SET NULL (pos_staff_id)');
        DB::statement("ALTER TABLE pos_operations ADD CONSTRAINT pos_operations_status_check CHECK (status IN ('applied', 'rejected'))");

        // "Order ready" notifications point at their ticket (notifications N6).
        Schema::table('staff_notifications', function (Blueprint $table): void {
            $table->unsignedBigInteger('pos_kitchen_ticket_id')->nullable();
            $table->foreign(['tenant_id', 'pos_kitchen_ticket_id'])->references(['tenant_id', 'id'])->on('pos_kitchen_tickets')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('staff_notifications', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'pos_kitchen_ticket_id']);
            $table->dropColumn('pos_kitchen_ticket_id');
        });

        Schema::dropIfExists('pos_operations');
        Schema::dropIfExists('pos_kitchen_ticket_items');
        Schema::dropIfExists('pos_kitchen_tickets');
        Schema::dropIfExists('pos_payments');
        Schema::dropIfExists('pos_check_voids');
        Schema::dropIfExists('pos_check_lines');
        Schema::dropIfExists('pos_checks');
        Schema::dropIfExists('pos_location_sync');
    }
};
