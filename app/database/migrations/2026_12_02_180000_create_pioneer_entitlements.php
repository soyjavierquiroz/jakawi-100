<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('pioneer_entitlements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('membership_id')->unique()->constrained()->restrictOnDelete();
            $t->jsonb('terms');
            $t->timestampTz('recognized_at');
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('pioneer_entitlements')->exists()) {
            throw new RuntimeException('Conservar los derechos Pionero durante rollback.');
        }
        Schema::dropIfExists('pioneer_entitlements');
    }
};
