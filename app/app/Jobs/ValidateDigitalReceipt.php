<?php
namespace App\Jobs;

use App\Models\DigitalPayment;
use App\Services\{DigitalGuestCheckout, DigitalPaymentVerification, MembershipReceiptVision, ReceiptExtractionException};
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\{DB, Storage};

class ValidateDigitalReceipt implements ShouldQueue
{
    use Queueable;
    public int $tries = 3;
    public int $timeout = 85;
    public function __construct(public int $paymentId, public string $version) { $this->onConnection('database')->onQueue('membership-receipts')->beforeCommit(); }
    public function backoff(): array { return [120,600,1800]; }
    public function handle(MembershipReceiptVision $vision): void
    {
        $p = DB::transaction(function () {
            $p = DigitalPayment::lockForUpdate()->find($this->paymentId);
            if ($p?->gateway_payment_id) return null;
            if (! $p || $p->validation_version !== $this->version || $p->status !== 'under_review' || ! in_array($p->validation_status,['queued','processing'],true)
                || $p->validation_attempts >= 3 || ($p->validation_status === 'processing' && $p->validation_claimed_at?->gt(now()->subSeconds(120)))) return null;
            $p->update(['validation_status'=>'processing','validation_claimed_at'=>now(),'validation_attempts'=>$p->validation_attempts+1]);
            return $p;
        });
        if (! $p) return;
        try {
            $bytes = Storage::disk('digital-private')->get($p->receipt_path);
            if (! hash_equals($p->receipt_sha256, hash('sha256',$bytes))) throw new ReceiptExtractionException('receipt_integrity');
            $data = $vision->extract($bytes, $p->receipt_mime, true);
        } catch (\Throwable $e) {
            $retry = $e instanceof ReceiptExtractionException && $e->retryable && $p->validation_attempts < 3;
            DigitalPayment::whereKey($p->id)->where('validation_version',$this->version)->where('validation_status','processing')
                ->update(['validation_status'=>$retry ? 'queued' : 'review_required','validation_claimed_at'=>null,'validated_at'=>now(),
                    'validation_result'=>json_encode(['status'=>'review_required','reason'=>'service_unavailable','code'=>$e instanceof ReceiptExtractionException ? $e->errorCode : 'receipt_unavailable'])]);
            if ($retry) throw new \RuntimeException('digital_receipt_validation_retry');
            app(DigitalGuestCheckout::class)->notifyEvent($p->order,'receipt','receipt:'.$p->id);
            return;
        }
        app(DigitalPaymentVerification::class)->apply($p->id, $this->version, $data);
    }
    public function failed(?\Throwable $e): void
    {
        $updated = DigitalPayment::whereKey($this->paymentId)->where('validation_version',$this->version)->whereIn('validation_status',['queued','processing'])
            ->update(['validation_status'=>'review_required','validation_claimed_at'=>null,'validated_at'=>now(),'validation_result'=>json_encode(['reason'=>'service_unavailable'])]);
        if ($updated) { $p=DigitalPayment::find($this->paymentId); app(DigitalGuestCheckout::class)->notifyEvent($p->order,'receipt','receipt:'.$p->id); }
    }
}
