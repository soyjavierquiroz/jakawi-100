<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Provider attempts reference the existing commercial orders; no second order ledger.
        Schema::create('gateway_payments', function (Blueprint $t) {
            $t->id();
            $t->string('provider')->default('cobrafacil');
            $t->foreignId('digital_order_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('membership_bank_payment_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('order_key', 100)->index();
            $t->string('payment_id', 150)->nullable()->unique();
            $t->foreignId('beneficiary_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->decimal('amount', 12, 2);
            $t->string('currency', 3);
            $t->jsonb('collection');
            $t->string('status')->index();
            $t->text('qr_image')->nullable();
            $t->timestampTz('expires_at');
            $t->timestampTz('last_checked_at')->nullable();
            $t->timestampTz('next_check_at')->nullable()->index();
            $t->unsignedInteger('checks')->default(0);
            $t->timestampTz('paid_at')->nullable();
            $t->timestampTz('applied_at')->nullable();
            $t->string('bank_transaction_id', 150)->nullable()->unique();
            $t->decimal('commission', 12, 2)->nullable();
            $t->decimal('net_amount', 12, 2)->nullable();
            $t->string('error_code')->nullable();
            $t->timestampsTz();
        });
        Schema::create('gateway_events', function (Blueprint $t) {
            $t->id();
            $t->string('digest', 64)->unique();
            $t->string('payment_id', 150)->index();
            $t->string('source');
            $t->text('payload'); // Encrypted original body; never serialized to a browser.
            $t->string('status')->default('pending')->index();
            $t->string('error_code')->nullable();
            $t->timestampTz('processed_at')->nullable();
            $t->timestampsTz();
        });
        Schema::table('digital_orders', fn (Blueprint $t) => $t->string('payment_provider')->nullable());
        Schema::table('membership_bank_payments', function (Blueprint $t) {
            $t->string('payment_provider')->nullable();
            $t->jsonb('purchase_terms')->nullable();
            // Multiple distinct paid renewals may reference the same entitlement.
            $t->dropUnique(['membership_id']);
            $t->index('membership_id');
        });
        Schema::table('digital_payments', function (Blueprint $t) {
            $t->string('receipt_path')->nullable()->change();
            $t->string('receipt_sha256', 64)->nullable()->change();
            $t->foreignId('gateway_payment_id')->nullable()->unique()->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Rollback de imágenes; conservar pagos, eventos y derechos.');
    }
};
