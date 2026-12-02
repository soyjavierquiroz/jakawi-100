<?php

namespace App\Services;

use App\Jobs\ProcessGatewayEvent;
use App\Models\{DigitalOrder, GatewayEvent, GatewayPayment, MembershipBankPayment};
use App\Payments\{CobraFacil, CobraFacilException};
use Carbon\Carbon;
use Illuminate\Support\Facades\{Cache, DB};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** One provider lifecycle for the existing two order types. */
class GatewayCheckout
{
    private function descriptionText(string $value): string
    {
        $value = \Normalizer::normalize($value);
        // Discard contact details/technical UUIDs even if pasted into a name.
        $value = preg_replace('/[^\s@]+@[^\s@]+|\b[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\b/iu', ' ', $value);
        $value = str_replace(["'", '’', 'ʼ'], '', $value);
        $value = preg_replace('/[^\p{L}\p{N}\s-]/u', ' ', $value);
        $value = strtoupper(Str::ascii($value));

        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Z0-9 -]/', ' ', $value)));
    }

    private function descriptionPart(string $value, int $limit): string
    {
        if (strlen($value) <= $limit) return $value;
        $part = substr($value, 0, $limit + 1);
        $boundary = strrpos($part, ' ');

        return rtrim($boundary !== false ? substr($part, 0, $boundary) : substr($value, 0, $limit), ' -');
    }

    private function description(DigitalOrder|MembershipBankPayment $order): string
    {
        $digital = $order instanceof DigitalOrder;
        // Digital buyer_name is the immutable beneficiary snapshot, including
        // purchases made for a member by email. Never derive a name from email.
        $name = $digital && filled($order->buyer_name) ? $order->buyer_name : ($order->buyer_name ?: $order->user?->name);
        $name = trim(preg_replace('/[^A-Z -]/', ' ', $this->descriptionText($name ?? '')), ' -');
        $name = preg_replace('/(?<![A-Z])-(?![A-Z])/', ' ', $name);
        $words = preg_split('/\s+/', $name, -1, PREG_SPLIT_NO_EMPTY);
        $initial = isset($words[1]) ? ' '.$words[1][0] : '';
        $beneficiary = $this->descriptionPart($words[0] ?? 'CLIENTE', 24 - strlen($initial)).$initial;
        $reference = $digital ? app(DigitalGuestCheckout::class)->shortReference($order)
            : 'JKM-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT);
        $suffix = ' - '.$beneficiary.' - '.$reference;
        $product = $digital ? ($this->descriptionText($order->product_name) ?: 'PRODUCTO DIGITAL') : (app(PioneerOffer::class)->isPioneer($order->purchase_terms ?? []) ? 'MEMBRESIA JAKAWI PIONERO' : 'MEMBRESIA JAKAWI');

        return $this->descriptionPart($product, 80 - strlen($suffix)).$suffix;
    }

    public function column(DigitalOrder|MembershipBankPayment $order): string
    {
        return $order instanceof DigitalOrder ? 'digital_order_id' : 'membership_bank_payment_id';
    }

    public function latest(DigitalOrder|MembershipBankPayment $order): ?GatewayPayment
    {
        return GatewayPayment::where($this->column($order), $order->id)->latest('id')->first();
    }

    public function paid(DigitalOrder|MembershipBankPayment $order): bool
    {
        return $order instanceof DigitalOrder ? ($order->accessAuthorized() || in_array($order->status, ['confirmed','refunded'])) : $order->status === 'approved';
    }

    private function serialized(DigitalOrder|MembershipBankPayment $order, callable $work): mixed
    {
        try {
            return Cache::lock('gateway-order:'.$this->column($order).':'.$order->id, 90)->block(2, $work);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            throw ValidationException::withMessages(['payment'=>'Tu orden se está actualizando. Espera unos segundos.']);
        }
    }

    public function generate(DigitalOrder|MembershipBankPayment $order): ?GatewayPayment
    {
        return $this->serialized($order, function () use ($order) {
            $order->refresh();
            if ($this->paid($order)) return $this->latest($order);
            abort_unless($order->payment_provider === 'cobrafacil' && app(CobraFacil::class)->ready(), 422, 'El pago automático no está disponible. Puedes elegir otra forma de pago.');
            abort_unless($order instanceof DigitalOrder ? $order->currency === 'BOB' : ($order->purchase_terms['currency'] ?? null) === 'BOB', 422, 'Este cobro requiere una orden en BOB.');
            abort_unless($order instanceof DigitalOrder ? $order->status === 'pending' : $order->status === 'awaiting_payment', 422);
            $last = $this->latest($order);
            if ($last && ! in_array($last->status, ['EXPIRED','CANCELLED','failed'])) {
                // Expiration alone is never proof of non-payment. Query before replacement.
                if ($last->payment_id && $last->expires_at->isPast()) {
                    $this->refresh($last, true);
                    $last->refresh();
                    // The provider can keep an elapsed QR PENDING. Confirm its
                    // cancellation before allowing another payable operation.
                    if ($last->status === 'PENDING') {
                        try { app(CobraFacil::class)->cancel($last->payment_id); }
                        catch (CobraFacilException $e) {
                            GatewayPayment::whereKey($last->id)->whereNull('applied_at')->where('status','PENDING')->update(['error_code'=>$e->reason]);
                            return $last->fresh();
                        }
                        GatewayPayment::whereKey($last->id)->whereNull('applied_at')->where('status','PENDING')
                            ->update(['status'=>'CANCELLED', 'qr_image'=>null]);
                    }
                }
                if (! $last->payment_id && $last->expires_at->copy()->addMinutes(5)->isPast()) $last->update(['status'=>'EXPIRED']);
                $last->refresh();
                if (! in_array($last->status, ['EXPIRED','CANCELLED','failed'])) return $last;
            }
            $g = DB::transaction(function () use ($order) {
                $locked = $order->newQuery()->lockForUpdate()->findOrFail($order->id);
                abort_if($this->paid($locked), 409);
                return GatewayPayment::create([$this->column($order)=>$order->id,
                    'order_key'=>($order instanceof DigitalOrder ? 'JK-D-' : 'JK-M-').$order->reference,
                    'beneficiary_id'=>$order->user_id, 'amount'=>$order->amount, 'currency'=>'BOB',
                    'collection'=>app(CobraFacil::class)->collection(), 'status'=>'creating', 'expires_at'=>now()->addMinutes(30), 'next_check_at'=>now()->addMinute()]);
            });
            try {
                $data = app(CobraFacil::class)->generate(['orderId'=>$g->order_key, 'amount'=>DigitalCheckout::cents($g->amount)/100,
                    'currency'=>'BOB', 'description'=>$this->description($order),
                    'expirationMinutes'=>30, 'singleUse'=>true, 'modifyAmount'=>false,
                    'metadata'=>['kind'=>$order instanceof DigitalOrder ? 'digital' : 'membership', 'order'=>$order->id, 'attempt'=>$g->id]]);
                // Keep a returned identifier even if other response fields are malformed.
                if (is_string($data['paymentId'] ?? null) && strlen($data['paymentId']) <= 150) $g->update(['payment_id'=>$data['paymentId']]);
                $this->validate($g, $data);
                $qr = $data['qrImageBase64'] ?? '';
                $bytes = is_string($qr) && strlen($qr) < 2000000 ? base64_decode($qr, true) : false;
                $image = $bytes ? @getimagesizefromstring($bytes) : false;
                if (! $image || $image['mime'] !== 'image/png' || ($data['status'] ?? null) !== 'PENDING' || empty($data['expiresAt'])) throw new CobraFacilException('invalid_response', true);
                // Naive provider dates are Bolivian. Eloquent stores timestamps without
                // an offset, so normalize explicit offsets to UTC before persistence too.
                $expires = Carbon::parse($data['expiresAt'], 'America/La_Paz')->utc();
                if ($expires->isPast() || $expires->gt(now()->addMinutes(35))) throw new CobraFacilException('invalid_expiration', true);
                DB::transaction(function () use ($g, $qr, $expires) {
                    $current = GatewayPayment::lockForUpdate()->findOrFail($g->id);
                    if ($current->applied_at || $current->status === 'PAID') return;
                    $current->update(['status'=>'PENDING', 'qr_image'=>$qr, 'expires_at'=>$expires, 'next_check_at'=>now()->addSeconds(20)]);
                });
            } catch (\Throwable $e) {
                $known = $e instanceof CobraFacilException && ! $e->uncertain && ! $g->payment_id;
                GatewayPayment::whereKey($g->id)->whereNull('applied_at')->where('status','!=','PAID')->update(['status'=>$known ? 'failed' : 'uncertain', 'error_code'=>$e instanceof CobraFacilException ? $e->reason : 'invalid_response']);
                // Do not retry a POST with an uncertain result; it could create another payable QR.
            }
            return $g->fresh();
        });
    }

    public function validate(GatewayPayment $g, array $data): void
    {
        $amount = $data['amount'] ?? null;
        if (($data['paymentId'] ?? null) !== $g->payment_id || ! $g->payment_id || ($data['orderId'] ?? null) !== $g->order_key
            || ($data['currency'] ?? null) !== $g->currency || ! is_scalar($amount)
            || ! preg_match('/^\d+(?:\.\d{1,2})?$/D', (string)$amount) || DigitalCheckout::cents((string)$amount) !== DigitalCheckout::cents($g->amount)) {
            throw new CobraFacilException('payment_mismatch');
        }
    }

    public function record(string $raw, string $source, string $paymentId): GatewayEvent
    {
        // Hydrate pending explicitly: database defaults are not present on a new
        // Eloquent instance, so the first delivery must not skip its dispatch.
        $event = GatewayEvent::firstOrCreate(['digest'=>hash('sha256', $source.'|'.$raw)], ['payload'=>$raw, 'source'=>$source, 'payment_id'=>$paymentId, 'status'=>'pending']);
        if ($event->status === 'pending') {
            try { ProcessGatewayEvent::dispatch($event->id)->afterCommit(); } catch (\Throwable) { /* Scheduler retries the durable inbox. */ }
        }
        return $event;
    }

    public function refresh(GatewayPayment $g, bool $force = false): void
    {
        if (! $g->payment_id || $g->applied_at || ! app(CobraFacil::class)->configured()) return;
        $claimed = GatewayPayment::whereKey($g->id)->when(! $force, fn ($q) => $q->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at','<=',now())))
            ->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at','<',now()->subSeconds(15)))
            ->update(['last_checked_at'=>now(), 'next_check_at'=>now()->addMinute(), 'checks'=>DB::raw('checks + 1')]);
        if (! $claimed) return;
        try {
            $data = app(CobraFacil::class)->status($g->payment_id);
            $this->validate($g, $data);
            if (($data['status'] ?? null) === 'PAID') {
                $this->record(json_encode(['event'=>'payment.success','data'=>$data], JSON_THROW_ON_ERROR), 'status', $g->payment_id);
            } elseif (in_array($data['status'] ?? null, ['PENDING','EXPIRED','CANCELLED'], true)) {
                // A concurrent paid event cannot be downgraded by an older status response.
                GatewayPayment::whereKey($g->id)->whereNull('applied_at')->where('status','!=','PAID')->update(['status'=>$data['status'], 'error_code'=>null,
                    'next_check_at'=>now()->addSeconds($data['status'] === 'PENDING' ? 45 : 3600)]);
            } else throw new CobraFacilException('invalid_status');
        } catch (CobraFacilException $e) {
            $g->update(['error_code'=>$e->reason, 'next_check_at'=>now()->addMinutes($e->reason === 'rate_limited' || $e->reason === 'http_429' ? 2 : 5)]);
        }
    }

    public function switch(DigitalOrder|MembershipBankPayment $order, string $method): void
    {
        $this->serialized($order, function () use ($order, $method) {
            $order->refresh();
            if ($this->paid($order) || ($order->payment_provider ?? 'manual') === $method) return;
            abort_unless($method === 'manual' || app(CobraFacil::class)->ready(), 422, 'El pago automático no está disponible.');
            if ($method === 'cobrafacil') abort_unless($order instanceof DigitalOrder ? $order->currency === 'BOB' : ($order->purchase_terms['currency'] ?? null) === 'BOB', 422, 'Este cobro requiere una orden en BOB.');
            $g = $this->latest($order);
            if ($g && ! in_array($g->status, ['failed','EXPIRED','CANCELLED'])) {
                if (! $g->payment_id) {
                    // A lost generation response has no status identifier. Wait out its fixed lifetime + margin.
                    abort_unless($g->expires_at->copy()->addMinutes(5)->isPast(), 422, 'Estamos comprobando el QR anterior. Podrás cambiar de método al terminar su vigencia y margen de confirmación.');
                    $g->update(['status'=>'EXPIRED']);
                } else {
                    try { app(CobraFacil::class)->cancel($g->payment_id); }
                    catch (CobraFacilException) {
                        $this->refresh($g, true);
                        throw ValidationException::withMessages(['payment'=>'No pudimos confirmar la anulación. Conservamos tu método actual; reintenta en un momento.']);
                    }
                    $g->refresh();
                    abort_if($g->applied_at || $g->status === 'PAID', 409, 'El pago ya fue confirmado.');
                    $g->update(['status'=>'CANCELLED', 'qr_image'=>null]);
                }
            }
            DB::transaction(function () use ($order, $method) {
                $locked = $order->newQuery()->lockForUpdate()->findOrFail($order->id);
                abort_if($this->paid($locked), 409, 'Pago confirmado.');
                if ($locked instanceof DigitalOrder) abort_if($locked->payments()->where('status','under_review')->exists(), 422, 'Tu pago está en revisión.');
                else abort_unless(in_array($locked->status,['awaiting_payment','rejected']), 422, 'Tu pago está en revisión.');
                if ($method === 'manual' && $locked instanceof MembershipBankPayment) abort_if(app(PioneerOffer::class)->isPioneer($locked->purchase_terms ?? []), 422, 'La oferta Pionero requiere confirmación automática.');
                if ($method === 'manual' && $locked instanceof MembershipBankPayment) abort_unless(app(MembershipBankQr::class)->readyForAmount($locked->amount), 422, 'El respaldo manual no corresponde al importe de esta orden. Contacta con soporte.');
                if ($method === 'manual' && $locked instanceof MembershipBankPayment && !$locked->user_id) abort(422, 'Para usar el respaldo manual, ingresa con tu cuenta o contacta con soporte. Tu orden se conserva.');
                if ($method === 'manual' && $locked instanceof MembershipBankPayment && $locked->user?->hasActiveMembership()) abort(422, 'La renovación requiere confirmación automática. Contacta con soporte para otra forma de pago.');
                if ($method === 'manual' && $locked instanceof DigitalOrder) abort_unless(app(DigitalProductQr::class)->orderReady($locked), 422, 'El QR manual de esta orden no está disponible; contacta con soporte.');
                $locked->update(['payment_provider'=>$method]);
            });
        });
    }

    public function view(DigitalOrder|MembershipBankPayment $order): array
    {
        $g = $this->latest($order);
        $auto = $order->payment_provider === 'cobrafacil';
        return ['method'=>$order->payment_provider ?? 'manual', 'available'=>app(CobraFacil::class)->ready(),
            'status'=>$g?->status, 'payment_id'=>$g?->payment_id, 'expires_at'=>$g?->expires_at?->toIso8601String(),
            'collection'=>array_intersect_key($g?->collection ?? [], array_flip(['bank','holder'])),
            'qr'=>$auto && $g?->status === 'PENDING' && $g->expires_at->isFuture() && $g->qr_image ? 'data:image/png;base64,'.$g->qr_image : null,
            'error'=>$g?->error_code ? 'No pudimos actualizar el pago automático. Puedes reintentar o elegir otra forma de pago.' : null];
    }

    public function assertManual(DigitalOrder|MembershipBankPayment $order): void
    {
        abort_unless(($order->payment_provider ?? 'manual') === 'manual', 422, 'Elige Otra forma de pago antes de usar el pago manual.');
    }
}
