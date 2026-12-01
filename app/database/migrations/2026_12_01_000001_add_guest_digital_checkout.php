<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('digital_orders', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id')->nullable()->change();
            $t->timestampTz('expires_at')->nullable()->change();
            $t->string('buyer_name')->nullable();
            $t->string('buyer_email')->nullable();
            $t->string('checkout_key', 64)->nullable();
            $t->timestampTz('buyer_verified_at')->nullable();
        });
        DB::statement("CREATE UNIQUE INDEX digital_guest_pending_order ON digital_orders(checkout_key,digital_product_id) WHERE status = 'pending' AND checkout_key IS NOT NULL");
        Schema::table('digital_payments', function (Blueprint $t) {
            $t->string('reported_bank_reference', 150)->nullable();
            $t->timestampTz('reported_paid_at')->nullable();
        });
        Schema::create('digital_order_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('digital_order_id')->constrained()->restrictOnDelete();
            $t->string('token_hash', 64)->unique();
            $t->string('purpose', 16);
            $t->timestampTz('expires_at');
            $t->timestampTz('consumed_at')->nullable();
            $t->timestampTz('sent_at')->nullable();
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        // Additive release: rollback application images, retaining guest orders and proofs.
        throw new RuntimeException('Conservar pedidos invitados: utilizar rollback de imágenes sin revertir datos.');
    }
};
