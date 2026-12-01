<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('digital_payments', function (Blueprint $t) {
            $t->string('receipt_mime')->nullable();
            $t->string('validation_status')->nullable()->index();
            $t->uuid('validation_version')->nullable();
            $t->jsonb('validation_result')->nullable();
            $t->unsignedSmallInteger('validation_attempts')->default(0);
            $t->timestampTz('validation_claimed_at')->nullable();
            $t->timestampTz('validated_at')->nullable();
            $t->string('reconciliation_status')->nullable()->index();
            $t->unsignedBigInteger('bank_movement_id')->nullable()->unique();
            $t->foreign('bank_movement_id')->references('id')->on('membership_bank_movements')->restrictOnDelete();
            $t->jsonb('reconciliation_evidence')->nullable();
            $t->timestampTz('reconciliation_reviewed_at')->nullable();
            $t->string('statement_disk')->nullable();
        });
        Schema::table('digital_orders', fn (Blueprint $t) => $t->jsonb('notification_log')->nullable());
    }
    public function down(): void
    {
        throw new RuntimeException('Conservar validaciones y derechos: rollback de imágenes sin borrar evidencia.');
    }
};
