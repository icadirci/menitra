<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Firebase Cloud Messaging token of a paired phone (docs/architecture/
     * notifications.md, phase N3). Globally unique: one app install belongs
     * to one device row, so a re-paired phone never receives another
     * device's (or business's) notifications. Cleared on revocation.
     */
    public function up(): void
    {
        Schema::table('desktop_devices', function (Blueprint $table): void {
            $table->string('push_token', 4096)->nullable()->unique();
            $table->string('push_platform', 16)->nullable();
            $table->timestamp('push_token_updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('desktop_devices', function (Blueprint $table): void {
            $table->dropUnique(['push_token']);
            $table->dropColumn(['push_token', 'push_platform', 'push_token_updated_at']);
        });
    }
};
