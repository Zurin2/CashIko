<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Give businesses that already had Premium before billing existed one active
 * paid period, dated from this deploy.
 *
 * Without this row the pricing page would claim "no active billing" for a
 * premium store and a scheduled downgrade would have no period end to land
 * on. No payment row is invented: nothing was charged, this is state
 * migration, not a sale.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $endsAt = $now->copy()->addDays((int) config('plans.period_days', 30));

        $businesses = DB::table('businesses')
            ->where('plan', 'premium')
            ->orderBy('id')
            ->get(['id']);

        foreach ($businesses as $business) {
            $hasActive = DB::table('subscriptions')
                ->where('business_id', $business->id)
                ->where('status', 'active')
                ->exists();

            if ($hasActive) {
                continue;
            }

            DB::table('subscriptions')->insert([
                'business_id' => $business->id,
                'plan' => 'premium',
                'price' => config('plans.prices.premium', 199.00),
                'status' => 'active',
                'current_period_start' => $now,
                'current_period_end' => $endsAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * Data backfill only. Deleting on rollback could remove a real upgrade
     * period, so the rows are left in place.
     */
    public function down(): void
    {
        //
    }
};
