<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GatewayPayment extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['qr_image', 'collection'];

    protected function casts(): array
    {
        return ['amount'=>'decimal:2', 'commission'=>'decimal:2', 'net_amount'=>'decimal:2', 'collection'=>'array',
            'qr_image'=>'encrypted', 'expires_at'=>'datetime', 'last_checked_at'=>'datetime', 'next_check_at'=>'datetime',
            'paid_at'=>'datetime', 'applied_at'=>'datetime'];
    }

    public function order(): DigitalOrder|MembershipBankPayment
    {
        return $this->digital_order_id ? DigitalOrder::findOrFail($this->digital_order_id) : MembershipBankPayment::findOrFail($this->membership_bank_payment_id);
    }
}
