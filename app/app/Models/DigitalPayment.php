<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DigitalPayment extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['receipt_path', 'receipt_sha256', 'statement_path', 'statement_sha256', 'bank_account_key', 'validation_result', 'reconciliation_evidence'];

    protected function casts(): array
    {
        return ['received_amount' => 'decimal:2', 'refund_amount' => 'decimal:2', 'bank_date' => 'date', 'reviewed_at' => 'datetime', 'reported_paid_at' => 'datetime', 'validation_result' => 'array', 'reconciliation_evidence' => 'array', 'validated_at' => 'datetime', 'validation_claimed_at' => 'datetime', 'reconciliation_reviewed_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(DigitalOrder::class, 'digital_order_id');
    }
}
