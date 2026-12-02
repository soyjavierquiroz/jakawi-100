<?php

namespace App\Jobs;

use App\Models\{GatewayEvent, GatewayPayment};
use App\Payments\CobraFacilException;
use App\Services\{BankPaymentReference, DigitalCheckout, GatewayCheckout, MembershipBankCheckout};
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class ProcessGatewayEvent implements ShouldQueue
{
    use Queueable;
    public int $tries = 5;
    public int $timeout = 60;
    public function __construct(public int $eventId) { $this->onConnection('database')->onQueue('membership-notifications'); }
    public function backoff(): array { return [10,30,60,180]; }

    public function handle(): void
    {
        try {
            DB::transaction(function () {
                $e = GatewayEvent::lockForUpdate()->findOrFail($this->eventId);
                if ($e->status !== 'pending') return;
                $data = json_decode($e->payload, true, 32, JSON_THROW_ON_ERROR)['data'] ?? [];
                $g = GatewayPayment::where('payment_id', $e->payment_id)->lockForUpdate()->first();
                if (! $g && is_string($data['orderId'] ?? null)) {
                    // A generation response may have been lost while the bank still accepted its QR.
                    $candidates = GatewayPayment::where('order_key',$data['orderId'])->whereNull('payment_id');
                    if (isset($data['metadata']['attempt']) && is_scalar($data['metadata']['attempt'])) $candidates->whereKey($data['metadata']['attempt']);
                    $matches = $candidates->lockForUpdate()->limit(2)->get();
                    if ($matches->count() === 1) {
                        $g = $matches->first();
                        $g->payment_id = $e->payment_id;
                        app(GatewayCheckout::class)->validate($g, $data);
                        $g->save();
                    }
                }
                if (! $g) throw new \RuntimeException('Gateway payment identifier not yet registered');
                app(GatewayCheckout::class)->validate($g, $data);
                if (empty($data['paidAt']) || ! is_string($data['paidAt'])) throw new CobraFacilException('missing_paid_at');
                try { $paidAt = Carbon::parse($data['paidAt'], 'America/La_Paz')->utc(); }
                catch (\Throwable) { throw new CobraFacilException('invalid_paid_at'); }
                if ($paidAt->lt($g->created_at->copy()->subMinutes(5)) || $paidAt->gt(now()->addMinutes(5))) throw new CobraFacilException('invalid_paid_at');
                $reference = $data['bankTransactionId'] ?? null;
                if ($reference !== null && (! is_scalar($reference) || strlen((string)$reference) > 150)) throw new CobraFacilException('invalid_bank_reference');
                $reference = $reference === null || trim((string)$reference) === '' ? null : mb_strtoupper(trim((string)$reference));
                if ($g->applied_at && $g->bank_transaction_id && $reference && $g->bank_transaction_id !== $reference) throw new CobraFacilException('bank_reference_mismatch');
                $order = $g->order();
                $order = $order->newQuery()->lockForUpdate()->findOrFail($order->id);
                if ($order->user_id !== $g->beneficiary_id || $order->amount !== $g->amount || ($g->digital_order_id && $order->currency !== $g->currency)) throw new CobraFacilException('order_mismatch');
                app(BankPaymentReference::class)->forGateway($g, $reference);
                $financial = [];
                foreach (['commissionCharged'=>'commission','netAmountReceived'=>'net_amount'] as $remote=>$local) {
                    if (isset($data[$remote])) {
                        if (! is_scalar($data[$remote]) || ! preg_match('/^\d+(?:\.\d{1,2})?$/D',(string)$data[$remote])) throw new CobraFacilException('invalid_financial_data');
                        $financial[$local] = $data[$remote];
                    }
                }
                $g->update(['status'=>'PAID', 'paid_at'=>$paidAt, 'bank_transaction_id'=>$reference ?? $g->bank_transaction_id, 'error_code'=>null, ...$financial]);
                if (! $g->applied_at) {
                    if (app(GatewayCheckout::class)->paid($order)) {
                        // A second payment remains visible for financial review; never grants twice.
                        $g->update(['error_code'=>'order_already_paid']);
                        $e->update(['status'=>'review', 'error_code'=>'order_already_paid']);
                        return;
                    }
                    if ($g->digital_order_id) app(DigitalCheckout::class)->confirmProvider($order, $g);
                    else app(MembershipBankCheckout::class)->approveProvider($order, $g);
                    $g->update(['applied_at'=>now(), 'qr_image'=>null]);
                } elseif ($g->digital_order_id && $reference) {
                    // /status can omit bankTransactionId; a later webhook safely enriches the ledger.
                    $order->payments()->where('gateway_payment_id',$g->id)->update(['bank_reference'=>$reference]);
                }
                $e->update(['status'=>'processed', 'processed_at'=>now(), 'error_code'=>null]);
            }, 3);
        } catch (CobraFacilException|\Illuminate\Validation\ValidationException $e) {
            $code = $e instanceof CobraFacilException ? $e->reason : 'bank_reference_used';
            GatewayEvent::whereKey($this->eventId)->update(['status'=>'review','error_code'=>$code]);
            $event = GatewayEvent::find($this->eventId);
            GatewayPayment::where('payment_id',$event->payment_id)->whereNull('applied_at')->update(['error_code'=>$code]);
        }
    }
}
