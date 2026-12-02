<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('purchase_access_pending')->default(false);
        });
        Schema::table('membership_bank_payments', function (Blueprint $table) {
            $table->string('checkout_key', 64)->nullable()->unique();
            $table->timestamp('access_email_sent_at')->nullable();
        });
        $qr = DB::table('app_settings')->where('key', 'membership_bank_qr')->first();
        if ($qr) {
            $value = json_decode($qr->value, true);
            if (is_array($value) && !isset($value['amount'])) {
                // Original manual QR represented Bs 100. Keep that historical amount.
                $value['amount'] = '100.00';
                DB::table('app_settings')->where('id', $qr->id)->update(['value' => json_encode($value)]);
            }
        }
        DB::table('app_settings')->insertOrIgnore(['key' => 'membership_annual_offer',
            'value' => json_encode(['amount' => '100.00']), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Rollback code without dropping purchase/account evidence created after deployment.
    }
};
