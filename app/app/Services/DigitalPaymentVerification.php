<?php

namespace App\Services;

use App\Models\{DigitalOrder, DigitalPayment, MembershipBankPayment, User};
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Validation\ValidationException;

/** Integration of the existing receipt reader, digital rights and imported bank ledger. */
class DigitalPaymentVerification
{
    private function account(?string $value): string { return preg_replace('/[\s-]+/', '', mb_strtoupper($value ?? '')); }

    public function decision(DigitalOrder $order, array $data): array
    {
        $review = fn ($reason) => ['status'=>'review_required', 'reason'=>$reason];
        if (($data['confidence'] ?? null) !== 'high' || empty($data['amount']) || empty($data['currency']) || empty($data['recipient'])) {
            return ['status'=>'rejected', 'reason'=>'unreadable'];
        }
        if (($data['alteration_status'] ?? null) !== 'no_visible_signs' || ($data['transfer_status'] ?? null) !== 'completed') return $review('inconsistent');
        if ($data['amount'] !== $order->amount || $data['currency'] !== $order->currency) return $review('amount_currency');
        $collection = $order->collection_snapshot;
        if (! app(MembershipReceiptVision::class)->recipientMatches($data['recipient'], $collection['holder'])) return $review('recipient');
        if (empty($data['destination_bank']) || preg_replace('/^BANCO /','',JakawiBankReconciliation::normalized($data['destination_bank'])) !== preg_replace('/^BANCO /','',JakawiBankReconciliation::normalized($collection['bank']))) return $review('recipient');
        $account = $this->account($data['destination_account'] ?? null);
        if ($account !== '') {
            $expected = $this->account($collection['account']);
            $matches = $account === $expected;
            if (preg_match('/\A(\d{3,})[*X•]+(\d{3,})\z/u', $account, $m)) $matches = ctype_digit($expected) && strlen($expected) > strlen($m[1].$m[2]) && str_starts_with($expected, $m[1]) && str_ends_with($expected, $m[2]);
            if (! $matches) return $review('recipient');
        }
        $reference = $data['reference'] ?? '';
        if (! preg_match('/\A[A-Z0-9][A-Z0-9._-]{3,149}\z/D', $reference) || preg_match('/\A(?:JK-\d+|JAKAWI|PAGO|COMPRA|TRANSFERENCIA|DEPOSITO)\z/iD', $reference) || $reference === mb_strtoupper($order->reference)) return $review('identity_missing');
        foreach (['amount','currency','recipient','reference','date','time','destination_bank'] as $field) if (empty($data[$field]) || empty($data['evidence'][$field])) return $review('identity_missing');
        try { $paid = \Carbon\Carbon::parse($data['date'].' '.$data['time'], 'America/La_Paz'); }
        catch (\Throwable) { return $review('date'); }
        if ($paid->lt($order->created_at->copy()->subMinutes(5)) || $paid->gt(now()->addMinutes(5))) return $review('date');
        return ['status'=>'approved', 'reason'=>'receipt_checks_passed'];
    }

    public function apply(int $paymentId, string $version, array $data): void
    {
        DB::transaction(function () use ($paymentId, $version, $data) {
            $initial = DigitalPayment::findOrFail($paymentId);
            $order = DigitalOrder::lockForUpdate()->findOrFail($initial->digital_order_id);
            $p = DigitalPayment::lockForUpdate()->findOrFail($paymentId);
            if ($p->validation_version !== $version || $p->validation_status !== 'processing' || $p->status !== 'under_review' || $order->status !== 'pending') return;
            $decision = $this->decision($order, $data);
            if ($decision['status'] === 'approved' && $p->reported_bank_reference && MembershipBankCheckout::reference($p->reported_bank_reference) !== ($data['reference'] ?? null)) $decision = ['status'=>'review_required','reason'=>'inconsistent'];
            if ($decision['status'] === 'approved' && $p->reported_paid_at && abs($p->reported_paid_at->diffInMinutes(\Carbon\Carbon::parse($data['date'].' '.$data['time'],'America/La_Paz'),false)) > 5) $decision = ['status'=>'review_required','reason'=>'date'];
            if ($decision['status'] === 'approved') {
                try {
                    if (MembershipBankPayment::where('receipt_sha256', $p->receipt_sha256)->exists()) throw ValidationException::withMessages(['receipt'=>'duplicate']);
                    app(BankPaymentReference::class)->forDigital($order->collection_snapshot, $data['reference']);
                    if (MembershipBankPayment::whereNotNull('receipt_path')->whereRaw('upper(trim(declared_reference)) = ?',[$data['reference']])->exists()) throw ValidationException::withMessages(['reference'=>'duplicate']);
                    if (DigitalPayment::where('bank_account_key',$order->collection_snapshot['account_key'])->where('bank_reference',$data['reference'])->where('id','<>',$p->id)->exists()) throw ValidationException::withMessages(['reference'=>'duplicate']);
                } catch (ValidationException) { $decision = ['status'=>'review_required', 'reason'=>'duplicate']; }
            }
            $result = ['version'=>1, 'model'=>config('receipt_ai.model'), 'receipt_sha256'=>$p->receipt_sha256, 'extracted'=>$data, ...$decision];
            $values = ['validation_status'=>$decision['status'], 'validation_result'=>$result, 'validation_claimed_at'=>null, 'validated_at'=>now()];
            if ($decision['status'] === 'approved') $values += ['bank_reference'=>$data['reference'], 'bank_account_key'=>$order->collection_snapshot['account_key'], 'reconciliation_status'=>'pending'];
            if ($decision['status'] === 'rejected') $values += ['status'=>'rejected', 'review_note'=>'El comprobante no se lee con suficiente claridad. Sube una imagen completa y nítida.'];
            $p->update($values);
            app(DigitalCheckout::class)->audit(null, 'digital_receipt_validation', $order, ['payment_id'=>$p->id, 'validation_version'=>$version, 'decision'=>$decision]);
            if ($decision['status'] === 'approved' && $order->user_id) app(DigitalCheckout::class)->grantPaidOrder($order);
            elseif ($decision['status'] !== 'approved') app(DigitalGuestCheckout::class)->notifyEvent($order, 'receipt', 'receipt:'.$p->id);
        }, 3);
    }

    private function validImport(DigitalOrder $order, object $import, string $date): bool
    {
        $meta = json_decode($import->document_metadata ?? '{}', true);
        try { if (! hash_equals($import->sha256, hash('sha256',Storage::disk('membership-private')->get($import->path)))) return false; } catch (\Throwable) { return false; }
        return $import->processing_status === 'processed' && ($meta['balance_verified'] ?? false) === true
            && ($meta['currency'] ?? null) === $order->currency
            && $this->account($meta['account'] ?? null) === $this->account($order->collection_snapshot['account'])
            && JakawiBankReconciliation::normalized($import->bank) === JakawiBankReconciliation::normalized($order->collection_snapshot['bank'])
            && $import->period_start <= $date && $import->period_end >= $date;
    }

    private function matches(DigitalPayment $p, object $movement): bool
    {
        $d = $p->validation_result['extracted'] ?? [];
        return ! $movement->reconciliation_hold && $movement->reference === $p->bank_reference && $movement->amount === $p->order->amount
            && $movement->credit === $p->order->amount && $movement->debit === '0.00' && $movement->paid_date === ($d['date'] ?? null)
            && (! $movement->paid_time || $movement->paid_time === ($d['time'] ?? null));
    }

    public function reconcile(): int
    {
        $count = 0;
        DigitalPayment::where('validation_status','approved')->whereIn('reconciliation_status',['pending','disputed'])->orderBy('id')->chunkById(50, function ($payments) use (&$count) {
            foreach ($payments as $p) {
                $date = $p->validation_result['extracted']['date'] ?? null;
                if (! $date || ! in_array($p->order->status, ['pending','confirmed'], true)) continue;
                $matches = [];
                foreach (DB::table('membership_bank_movements')->where('reference',$p->bank_reference)->get() as $m) {
                    $import = DB::table('membership_bank_imports')->find($m->import_id);
                    if ($import && $this->validImport($p->order, $import, $date) && $this->matches($p, $m)) $matches[] = [$m,$import];
                }
                // Missing/partial/ambiguous statements NEVER revoke access.
                if (count($matches) !== 1) continue;
                [$m,$import] = $matches[0];
                if (MembershipBankPayment::where('bank_movement_id',$m->id)->exists() || DigitalPayment::where('bank_movement_id',$m->id)->where('id','<>',$p->id)->exists()) continue;
                $admin = User::find($import->admin_id);
                if (! $admin?->is_admin) continue;
                try {
                    app(DigitalCheckout::class)->confirm($p, $admin, ['bank_reference'=>$m->reference,'bank_date'=>$m->paid_date,'received_amount'=>$m->amount,'currency'=>$p->order->currency,
                        'account_key'=>$p->order->collection_snapshot['account_key'],'bank_verified'=>true,'statement'=>$import->path,'import'=>$import,'movement_id'=>$m->id,
                        'reconciliation_evidence'=>['import_id'=>$import->id,'movement_id'=>$m->id,'statement_sha256'=>$import->sha256,'automatic_positive_match'=>true]]);
                    $count++;
                } catch (ValidationException|\Symfony\Component\HttpKernel\Exception\HttpException) { /* Conflict remains for existing administrative review. */ }
            }
        });
        return $count;
    }

    public function dispute(DigitalPayment $payment, User $admin, int $importId, string $reason, bool $complete): void
    {
        abort_unless($admin->is_admin && $complete && trim($reason) !== '', 422);
        DB::transaction(function () use ($payment, $admin, $importId, $reason) {
            $order = DigitalOrder::lockForUpdate()->findOrFail($payment->digital_order_id);
            $p = DigitalPayment::lockForUpdate()->findOrFail($payment->id);
            if ($p->reconciliation_status === 'disputed') return;
            $date = $p->validation_result['extracted']['date'] ?? null;
            $import = DB::table('membership_bank_imports')->find($importId);
            abort_unless($p->validation_status === 'approved' && in_array($p->reconciliation_status,['pending','reconciled'], true) && $date && $import
                && $this->validImport($order, $import, $date) && $import->period_end < now()->timezone('America/La_Paz')->toDateString() && $order->status !== 'refunded', 422, 'Se requiere un extracto íntegro de la cuenta y período del pago.');
            $movements = DB::table('membership_bank_movements')->where('import_id',$import->id)->where('reference',$p->bank_reference)->get();
            foreach ($movements as $m) abort_if($this->matches($p, $m) && ! MembershipBankPayment::where('bank_movement_id',$m->id)->exists(), 422, 'El extracto contiene un ingreso coincidente; concílialo antes de restringir.');
            $p->update(['reconciliation_status'=>'disputed','reconciliation_reviewed_at'=>now(),'reconciliation_evidence'=>['complete_statement_confirmed_by'=>$admin->id,'import_id'=>$import->id,'statement_sha256'=>$import->sha256,'reason'=>$reason]]);
            $order->access()->where('status','active')->update(['status'=>'suspended','revoked_at'=>now()]);
            app(DigitalCheckout::class)->audit($admin, 'digital_reconciliation_disputed', $order, ['payment_id'=>$p->id,'import_id'=>$import->id,'reason'=>$reason]);
            app(DigitalGuestCheckout::class)->notifyEvent($order, 'restricted', 'restricted:'.$p->id.':'.$p->reconciliation_reviewed_at->timestamp);
        });
    }
}
