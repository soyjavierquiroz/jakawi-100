<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        // Keep legacy/manual/CLUB orders in the standard bucket. No row is rewritten.
        DB::statement("CREATE UNIQUE INDEX membership_bank_one_open_per_offer ON membership_bank_payments (user_id, origin, (CASE WHEN purchase_terms->>'product_key' = 'jakawi_pioneer_v1' THEN 'pioneer' ELSE 'standard' END)) WHERE status IN ('awaiting_payment','PAYMENT_REPORTED','under_review','rejected')");
        DB::statement('DROP INDEX membership_bank_one_open');
    }

    public function down(): void
    {
        // Payment rights survive image rollback. The old uniqueness rule may no longer
        // be valid after two different offers have been issued to the same account.
        throw new LogicException('Retain the per-offer index when rolling back application images.');
    }
};
