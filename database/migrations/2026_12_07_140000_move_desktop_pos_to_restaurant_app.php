<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The desktop apps move from the desktop_pos plan feature to the
     * restaurant app add-on (decided 2026-12-07, approved with the add-on
     * plan; no live businesses used it). PlanFeature no longer has the case,
     * so its plan_limits rows go.
     */
    public function up(): void
    {
        DB::table('plan_limits')->where('feature', 'desktop_pos')->delete();
    }

    /**
     * Back to the 2026-12-03 rule: Professional and Multi-Branch on, others off.
     */
    public function down(): void
    {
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
};
