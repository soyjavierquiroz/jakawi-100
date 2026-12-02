<?php

namespace App\Services;
use App\Models\AuditLog;
use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Models\DigitalPayment;
use App\Models\DigitalProduct;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DigitalCheckout
{
    private function transaction(callable $work): mixed
    {
        try {
            return DB::transaction($work);
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                throw ValidationException::withMessages(['payment' => 'El comprobante o ingreso bancario ya está asignado. Actualiza el pedido.']);
            }
            throw $e;
        }
    }

    public static function cents(string $value): int
    {
        [$a,$b] = array_pad(explode('.', $value, 2), 2, '');

        return ((int) $a) * 100 + (int) str_pad(substr($b, 0, 2), 2, '0');
    }

    public function audit(?User $actor, string $action, DigitalOrder $order, array $metadata = []): void
    {
        AuditLog::create(['actor_user_id' => $actor?->id, 'action' => $action, 'subject_type' => DigitalOrder::class, 'subject_id' => $order->id, 'metadata' => $metadata]);
    }

    public function beneficiaryForEmail(string $email, bool $lock = false): ?User
    {
        $query = User::whereRaw('lower(email) = ?', [mb_strtolower(trim($email))]);
        $users = ($lock ? $query->lockForUpdate() : $query)->limit(2)->get();
        // Ambiguous legacy addresses cannot designate a beneficiary.
        return $users->count() === 1 && $users->first()->hasActiveMembership() ? $users->first() : null;
    }

    public function start(?User $user, DigitalProduct $product, array $guest = [], ?string $checkoutKey = null): DigitalOrder
    {
        return $this->transaction(function () use ($user, $product, $guest, $checkoutKey) {
            $actor = $user;
            $byEmail = ! $actor && filled($guest['email'] ?? null);
            if ($byEmail) $user = $this->beneficiaryForEmail($guest['email'], true);
            $byEmail = $byEmail && $user !== null;
            $user = $user ? User::lockForUpdate()->findOrFail($user->id) : null;
            abort_unless($actor || (filled($guest['email'] ?? null) && $checkoutKey), 422);
            $product = DigitalProduct::published()->lockForUpdate()->findOrFail($product->id);
            $membership = $user?->activeMembership()->lockForUpdate()->first();
            if ($byEmail && ! $membership) { $user = null; $byEmail = false; }
            app(DigitalCatalog::class)->assertInternal($product);
            \App\Models\AppSetting::where('key', DigitalCollection::KEY)->lockForUpdate()->first();
            $existing = DigitalOrder::where('digital_product_id', $product->id)
                ->where(function ($q) use ($checkoutKey) {
                    $q->where('status', 'pending');
                    if ($checkoutKey) $q->orWhere(fn ($q) => $q->where('status', 'confirmed')->where('checkout_key', $checkoutKey)->where(fn ($q) => $q->whereNull('user_id')->orWhere('collection_snapshot->beneficiary_by_email', true)));
                })
                ->where(function ($q) use ($actor, $checkoutKey) {
                    if ($actor) $q->where('user_id', $actor->id);
                    if ($checkoutKey) $q->orWhere(fn ($q) => $q->where('checkout_key', $checkoutKey)->where(fn ($q) => $q->whereNull('user_id')->orWhere('collection_snapshot->beneficiary_by_email', true)));
                })->lockForUpdate()->first();
            if ($existing && ($existing->payment_provider === 'cobrafacil' || $existing->status === 'confirmed' || (! $existing->expires_at || $existing->expires_at->isFuture()) || $existing->payments()->where('status', 'under_review')->exists())) {
                if (! $actor && $existing->buyer_email !== mb_strtolower(trim($guest['email']))) {
                    throw ValidationException::withMessages(['email' => 'Tu orden emitida conserva su destinatario. Retómala antes de cambiar el correo.']);
                }
                return $existing;
            }
            if ($existing) {
                $existing->update(['status' => 'expired']);
            }
            if (! $user && ! filled($guest['name'] ?? null)) {
                throw ValidationException::withMessages(['name' => 'Escribe tu nombre para continuar con el precio público.']);
            }
            if ($byEmail && DigitalOrder::where('user_id', $user->id)->where('digital_product_id', $product->id)->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages(['email' => 'No pudimos generar otra orden para este correo. El titular puede revisar sus compras en Mi JAKAWI.']);
            }
            $sale = app(DigitalSaleAvailability::class);
            if (! $sale->canSell($product)) {
                throw ValidationException::withMessages(['product' => implode(' ', $sale->missing($product)) ?: 'El propietario todavía no ha autorizado la venta de este producto.']);
            }
            abort_if($user && DigitalAccessGrant::where('user_id', $user->id)->where('digital_product_id', $product->id)->where('status', 'active')->exists(), 422, 'No se puede generar una nueva compra para esta cuenta.');
            abort_unless($product->public_price && ($product->delivery_type === 'hosted_app' ? app(HostedApps::class)->ready($product) : ($product->file_path && Storage::disk('digital-private')->exists($product->file_path))), 422, 'Producto pendiente de preparar.');
            \App\Models\AppSetting::where('key', app(DigitalProductQr::class)->key($product))->lockForUpdate()->first();
            abort_unless(app(DigitalProductQr::class)->missing($product) === [], 422, 'Completa ambos precios y QR del producto.');
            $snapshot = app(DigitalProductQr::class)->snapshot($product, $membership !== null);
            if ($byEmail) $snapshot['beneficiary_by_email'] = true;
            $order = DigitalOrder::create(['reference' => (string) Str::uuid(), 'user_id' => $user?->id, 'buyer_name' => $user?->name ?? trim($guest['name']), 'buyer_email' => mb_strtolower(trim($user?->email ?? $guest['email'])), 'checkout_key' => $actor ? null : $checkoutKey, 'digital_product_id' => $product->id, 'partner_id' => $product->partner_id, 'product_name' => $product->name, 'product_slug' => $product->slug, 'public_price' => $product->public_price, 'amount' => $membership && $product->member_price !== null ? $product->member_price : $product->public_price, 'currency' => $product->currency, 'member_at_purchase' => $membership !== null, 'membership_id' => $membership?->id, 'file_path' => $product->file_path, 'file_sha256' => $product->file_sha256, 'access_terms' => $product->access_terms, 'support_information' => $product->support_information, 'collection_snapshot' => $snapshot, 'status' => 'pending', 'payment_provider'=>app(\App\Payments\CobraFacil::class)->ready() && $product->currency === 'BOB' ? 'cobrafacil' : 'manual', 'expires_at' => $snapshot['valid_until'] ?? null]);
            $this->audit($actor, 'digital_order_started', $order);
            app(DigitalMeasurement::class)->record('digital_checkout_started', $order, $order);
            app(DigitalMeasurement::class)->record('digital_order_pending', $order, $order);
            if ($user) DB::afterCommit(fn () => app(DigitalGuestCheckout::class)->notifyOrder($order));

            return $order;
        });
    }

    public function replace(DigitalOrder $order, User $user): DigitalOrder
    {
        return $this->transaction(function () use ($order, $user) {
            // Match start's user -> product -> order lock ordering.
            User::lockForUpdate()->findOrFail($user->id);
            $product = DigitalProduct::lockForUpdate()->findOrFail($order->digital_product_id);
            $order = DigitalOrder::lockForUpdate()->findOrFail($order->id);
            abort_unless(($order->user_id === null || $order->user_id === $user->id)
                && $order->status === 'pending' && ! $order->payments()->exists()
                && ! \App\Models\GatewayPayment::where('digital_order_id',$order->id)->exists()
                && $user->hasActiveMembership() && ! $order->member_at_purchase
                && self::cents($product->member_price) < self::cents($order->amount), 422, 'Este pedido no puede sustituirse.');
            $order->update(['status'=>'expired']);
            $new = $this->start($user, $product);
            $this->audit($user, 'digital_order_replaced', $order, ['replacement_reference'=>$new->reference]);
            return $new;
        });
    }

    public function report(DigitalOrder $order, ?User $user, UploadedFile $receipt, array $reported = []): DigitalPayment
    {
        return $this->transaction(function () use ($order, $user, $receipt, $reported) {
            $order = DigitalOrder::lockForUpdate()->findOrFail($order->id);
            abort_unless($order->user_id === $user?->id && $user !== null || app(DigitalGuestCheckout::class)->canPay(request(), $order), 403);
            abort_unless($order->status === 'pending', 422, 'Pedido ya procesado.');
            app(GatewayCheckout::class)->assertManual($order);
            // A buyer may have paid before a shared QR was retired. Bank review remains authoritative.
            $hash = hash_file('sha256', $receipt->getRealPath());
            $existing = DigitalPayment::where('receipt_sha256', $hash)->first();
            if ($existing) {
                abort_unless($existing->digital_order_id === $order->id, 422, 'Comprobante ya presentado para otro pedido.');

                return $existing;
            }
            abort_if($order->payments()->where('status', 'under_review')->exists(), 422, 'Ya hay un comprobante en revisión.');
            $file = app(DigitalFiles::class)->store($receipt, 'receipts');
            $payment = $order->payments()->create(['receipt_path' => $file['path'], 'receipt_sha256' => $file['sha256'], 'status' => 'under_review', 'reported_bank_reference' => $reported['reported_bank_reference'] ?? null, 'reported_paid_at' => $reported['reported_paid_at'] ?? null, 'receipt_mime' => $receipt->getMimeType(), 'validation_status' => 'queued', 'validation_version' => (string) Str::uuid()]);
            $this->audit($user, 'digital_payment_reported', $order, ['payment_id' => $payment->id]);
            \App\Jobs\ValidateDigitalReceipt::dispatch($payment->id, $payment->validation_version);

            return $payment;
        });
    }

    public function confirm(DigitalPayment $payment, User $admin, array $evidence): DigitalOrder
    {
        abort_unless($admin->is_admin, 403);

        return $this->transaction(function () use ($payment, $admin, $evidence) {
            $order = DigitalOrder::lockForUpdate()->findOrFail($payment->digital_order_id);
            $payment = DigitalPayment::lockForUpdate()->findOrFail($payment->id);
            app(GatewayCheckout::class)->assertManual($order);
            $reference = mb_strtoupper(trim($evidence['bank_reference'] ?? ''));
            if ($payment->status === 'confirmed' && $payment->reconciliation_status !== 'disputed') {
                abort_unless($reference === $payment->bank_reference, 409, 'Ya confirmado con otra referencia bancaria.');

                if ($payment->reconciliation_status !== 'disputed') return $order;
            }
            $restoring = $payment->reconciliation_status === 'disputed';
            abort_unless(in_array($order->status, ['pending','confirmed'], true) && ($payment->status === 'under_review' || $restoring), 422, 'Pago no disponible para confirmar.');
            abort_unless(($evidence['bank_verified'] ?? false) && $reference !== '' && ! empty($evidence['bank_date']) && ! empty($evidence['statement']) && ($evidence['account_key'] ?? null) === $order->collection_snapshot['account_key'], 422, 'Verifica el abono real y adjunta evidencia bancaria.');
            abort_unless(($evidence['currency'] ?? null) === $order->currency && self::cents((string) ($evidence['received_amount'] ?? '0')) === self::cents($order->amount), 422, 'Importe o moneda no coinciden con el pedido.');
            abort_if(($evidence['bank_date'] ?? '') < $order->created_at->timezone('America/La_Paz')->toDateString(), 422, 'El ingreso precede al pedido.');
            if (isset($evidence['movement_id'])) {
                DB::statement('LOCK TABLE membership_bank_payments, membership_bank_movements IN SHARE ROW EXCLUSIVE MODE');
                abort_if(\App\Models\MembershipBankPayment::where('bank_movement_id',$evidence['movement_id'])->exists() || DigitalPayment::where('bank_movement_id',$evidence['movement_id'])->where('id','<>',$payment->id)->exists(),422,'Movimiento ya aplicado.');
            }
            app(BankPaymentReference::class)->forDigital($order->collection_snapshot, $reference);
            abort_if(DigitalPayment::where('bank_account_key', $order->collection_snapshot['account_key'])->where('bank_reference', $reference)->where('id', '<>', $payment->id)->exists(), 422, 'Ingreso bancario ya utilizado.');
            $file = isset($evidence['import']) ? ['path'=>$evidence['import']->path, 'sha256'=>$evidence['import']->sha256] : app(DigitalFiles::class)->store($evidence['statement'], 'statements');
            $payment->update(['status' => 'confirmed', 'validation_status'=>$payment->validation_status === 'approved' ? 'approved' : ($payment->validation_status ? 'manual' : null), 'bank_account_key' => $order->collection_snapshot['account_key'], 'bank_reference' => $reference, 'bank_date' => $evidence['bank_date'], 'received_amount' => $order->amount, 'currency' => $order->currency, 'statement_path' => $file['path'], 'statement_sha256' => $file['sha256'], 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'statement_disk'=>isset($evidence['import']) ? 'membership-private' : 'digital-private', 'bank_movement_id'=>$evidence['movement_id'] ?? null, 'reconciliation_status'=>'reconciled', 'reconciliation_reviewed_at'=>now(), 'reconciliation_evidence'=>$evidence['reconciliation_evidence'] ?? ['manual_bank_verified'=>true,'statement_sha256'=>$file['sha256']]]);
            $order->update(['status' => 'confirmed', 'confirmed_at' => now()]);
            $this->audit($admin, 'digital_payment_confirmed', $order, ['payment_id' => $payment->id, 'bank_reference' => $reference, 'statement_sha256' => $file['sha256']]);
            app(DigitalMeasurement::class)->record('digital_purchase_confirmed', $order, $order);
            if ($restoring) {
                $order->access()->where('status','suspended')->update(['status'=>'active','revoked_at'=>null]);
                DB::afterCommit(fn () => app(DigitalGuestCheckout::class)->notifyEvent($order, 'restored', 'restored:'.$payment->id.':'.$payment->reconciliation_reviewed_at->timestamp));
            }
            $guestPurchase = $order->user_id === null;
            if ($guestPurchase) app(PaidAccount::class)->digital($order);
            $this->grantPaidOrder($order->refresh(), $admin);
            if ($guestPurchase) \App\Jobs\SendPurchaseAccess::dispatch('digital', $order->id)->beforeCommit();

            return $order->refresh();
        });
    }

    public function confirmProvider(DigitalOrder $order, \App\Models\GatewayPayment $gateway): void
    {
        if ($order->status === 'confirmed') return;
        abort_unless($gateway->status === 'PAID' && $gateway->digital_order_id === $order->id
            && $gateway->amount === $order->amount && $gateway->currency === $order->currency, 422);
        // Provider confirmation is financial evidence; no receipt upload or IA job.
        $payment = $order->payments()->create(['gateway_payment_id'=>$gateway->id, 'status'=>'confirmed',
            'bank_account_key'=>$gateway->collection['account_key'], 'bank_reference'=>$gateway->bank_transaction_id,
            'bank_date'=>$gateway->paid_at->timezone('America/La_Paz')->toDateString(), 'received_amount'=>$gateway->amount,
            'currency'=>$gateway->currency, 'reviewed_at'=>now(), 'reconciliation_status'=>'provider_confirmed',
            'reconciliation_evidence'=>['provider'=>'cobrafacil','payment_id'=>$gateway->payment_id]]);
        $order->update(['status'=>'confirmed','confirmed_at'=>$gateway->paid_at,'payment_provider'=>'cobrafacil']);
        $this->audit(null, 'digital_payment_confirmed', $order, ['payment_id'=>$payment->id,'provider'=>'cobrafacil']);
        app(DigitalMeasurement::class)->record('digital_purchase_confirmed', $order, $order);
        $guestPurchase = $order->user_id === null;
        if ($guestPurchase) app(PaidAccount::class)->digital($order);
        $this->grantPaidOrder($order->refresh());
        if ($guestPurchase) \App\Jobs\SendPurchaseAccess::dispatch('digital', $order->id)->beforeCommit();
    }

    public function grantPaidOrder(DigitalOrder $order, ?User $actor = null): void
    {
        abort_unless($order->accessAuthorized() && $order->user_id !== null && ($actor === null || $actor->is_admin || $actor->id === $order->user_id), 403);
        $grant = DigitalAccessGrant::firstOrCreate(['digital_order_id' => $order->id], ['user_id' => $order->user_id, 'digital_product_id' => $order->digital_product_id, 'status' => 'active', 'delivery_status' => 'pending', 'granted_at' => now()]);
        $this->fulfill($grant, $actor);
    }

    public function deliver(DigitalAccessGrant $grant, User $admin): void
    {
        abort_unless($admin->is_admin, 403);
        $this->fulfill($grant, $admin);
    }

    private function fulfill(DigitalAccessGrant $grant, ?User $admin): void
    {
        $this->transaction(function () use ($grant, $admin) {
            $order = DigitalOrder::lockForUpdate()->findOrFail($grant->digital_order_id);
            $grant = DigitalAccessGrant::lockForUpdate()->findOrFail($grant->id);
            abort_unless($order->accessAuthorized() && $grant->status === 'active', 422);
            if ($grant->delivery_status === 'ready') {
                return;
            }
            $product = DigitalProduct::findOrFail($grant->digital_product_id);
            $hosted = $product->delivery_type === 'hosted_app';
            $valid = $hosted && app(HostedApps::class)->ready($product);
            try {
                $disk = Storage::disk('digital-private');
                $valid = $hosted ? $valid : ($disk->exists($order->file_path) && hash_equals($order->file_sha256, hash('sha256', $disk->get($order->file_path))));
            } catch (\Throwable) {
            }
            $grant->update(['delivery_type' => $hosted ? 'hosted_app' : 'pdf', 'delivery_attempts' => $grant->delivery_attempts + 1, 'delivery_status' => $valid ? 'ready' : 'failed', 'delivery_error' => $valid ? null : ($hosted ? 'APP_UNAVAILABLE' : 'PDF_UNAVAILABLE'), 'delivered_at' => $valid ? now() : null]);
            $this->audit($admin, $valid ? 'digital_access_granted' : 'digital_delivery_failed', $order, ['grant_id' => $grant->id]);
            if ($valid) {
                app(DigitalMeasurement::class)->record('digital_access_granted', $grant, $order);
                DB::afterCommit(fn () => app(DigitalGuestCheckout::class)->notifyReady($order));
            }
        });
    }

    public function reject(DigitalPayment $payment, User $admin, string $reason): void
    {
        abort_unless($admin->is_admin, 403);
        $this->transaction(function () use ($payment, $admin, $reason) {
            $order = DigitalOrder::lockForUpdate()->findOrFail($payment->digital_order_id);
            $payment = DigitalPayment::lockForUpdate()->findOrFail($payment->id);
            if ($payment->status === 'rejected') {
                return;
            }
            abort_unless($order->status === 'pending' && $payment->status === 'under_review' && $payment->validation_status !== 'approved' && trim($reason) !== '', 422, 'Un acceso aprobado requiere la revisión de conciliación con evidencia bancaria.');
            $payment->update(['status' => 'rejected', 'validation_status'=>$payment->validation_status ? 'rejected' : null, 'validation_claimed_at'=>null, 'review_note' => $reason, 'reviewed_by' => $admin->id, 'reviewed_at' => now()]);
            $this->audit($admin, 'digital_payment_rejected', $order, ['payment_id' => $payment->id, 'reason' => $reason]);
        });
    }

    public function refund(DigitalOrder $order, User $admin, string $reference, string $reason): void
    {
        abort_unless($admin->is_admin, 403);
        $this->transaction(function () use ($order, $admin, $reference, $reason) {
            $order = DigitalOrder::lockForUpdate()->findOrFail($order->id);
            if ($order->status === 'refunded') {
                return;
            }
            abort_unless($order->status === 'confirmed' && trim($reference) !== '' && trim($reason) !== '', 422);
            $payment = $order->payments()->where('status', 'confirmed')->lockForUpdate()->firstOrFail();
            $payment->update(['status' => 'refunded', 'refund_reference' => $reference, 'refund_amount' => $order->amount, 'refunded_by' => $admin->id]);
            $grant = $order->access()->lockForUpdate()->first();
            $grant?->update(['status' => 'revoked', 'revoked_at' => now()]);
            $order->update(['status' => 'refunded', 'refunded_at' => now()]);
            $this->audit($admin,'digital_refund_recorded',$order,['reference' => $reference, 'reason' => $reason, 'amount' => $order->amount]);
        });
    }
}
