<?php

namespace App\Services;
use App\Models\AnalyticsEvent;
use App\Models\AuditLog;
use App\Models\Membership;
use App\Models\MembershipBankPayment;
use App\Models\User;
use App\Notifications\MembershipBankActivated;
use App\Services\Meta\MetaDeliveryOutbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MembershipBankCheckout
{
    public function ready(?string $amount = null): bool
    {
        return $amount === null ? app(MembershipBankQr::class)->ready() : app(MembershipBankQr::class)->readyForAmount($amount);
    }

    public static function reference(?string $value): ?string
    {
        $value = mb_strtoupper(trim($value ?? ''));

        return $value === '' ? null : $value;
    }

    public function start(User $user, bool $renew = false, bool $pioneer = false): MembershipBankPayment
    {
        return DB::transaction(function () use ($user, $renew, $pioneer) {
            $user = User::lockForUpdate()->findOrFail($user->id);
            if (!$renew && $user->hasActiveMembership()) {
                $previous = MembershipBankPayment::where('user_id', $user->id)->where('origin', 'COM')->forOffer($pioneer && !$renew)->where('status', 'approved')->latest('id')->first();
                if ($previous) return $previous;
                throw ValidationException::withMessages(['payment' => 'Tu membresía ya está activa.']);
            }
            $payment = MembershipBankPayment::where('user_id', $user->id)->where('origin', 'COM')->forOffer($pioneer && !$renew)->whereIn('status', ['awaiting_payment', 'PAYMENT_REPORTED', 'under_review', 'rejected'])->oldest('id')->first();
            if ($payment) {
                return $payment;
            }
            if ($renew) abort_unless(app(\App\Payments\CobraFacil::class)->ready() && (($active = $user->activeMembership()->first()) && app(MembershipOffer::class)->canRenew($active)), 422, 'Esta membresía no admite renovación por este medio.');
            $offer = $pioneer && !$renew ? app(PioneerOffer::class)->terms() : app(MembershipOffer::class)->terms();
            abort_unless(app(\App\Payments\CobraFacil::class)->ready(), 422, 'El pago automático no está disponible. Vuelve a intentarlo en un momento.');
            $payment = MembershipBankPayment::create(['user_id' => $user->id, 'reference' => (string) Str::uuid(),
                'checkout_event_id' => (string) Str::uuid(), 'checkout_at' => now(), 'status' => 'awaiting_payment',
                'buyer_name' => $user->name, 'buyer_email' => $user->email, 'amount' => $offer['amount'],
                'payment_provider' => 'cobrafacil',
                'purchase_terms' => $offer + app(MembershipGuestCheckout::class)->context(request())]);
            $origin = app(\App\Services\Commercial\MembershipAcquisition::class)->fixUser($user, request()->user()?->id === $user->id ? request() : null, 'purchase');
            app(\App\Services\Commercial\MembershipAcquisition::class)->purchase($payment, $origin, $user);
            // Durable canonical event, even if an advertising provider is not configured.
            $context = app(GrowthMeasurementService::class)->context($user->id);
            unset($context['_default_scope']);
            $event = AnalyticsEvent::create([...$context, 'event_id' => $payment->checkout_event_id,
                'event_name' => 'initiate_checkout', 'user_id' => $user->id, 'source_type' => MembershipBankPayment::class,
                'source_id' => $payment->id, 'occurred_at' => $payment->checkout_at,
                'metadata' => ['value' => (float)$payment->amount, 'currency' => 'BOB', 'payment_reference' => $payment->reference]]);
            app(MetaDeliveryOutbox::class)->enqueueNew($event);

            return $payment;
        });
    }

    public function report(MembershipBankPayment $payment, User|null $actor = null, bool $confirmed = false): MembershipBankPayment
    {
        return DB::transaction(function () use ($payment, $actor, $confirmed) {
            $p = MembershipBankPayment::lockForUpdate()->findOrFail($payment->id);
            app(GatewayCheckout::class)->assertManual($p);
            if ($confirmed && in_array($p->status, ['awaiting_payment', 'rejected', 'PAYMENT_REPORTED'], true) && $p->payment_confirmed_at === null) {
                $p->update(['payment_confirmed_at' => now()]);
            }
            if (in_array($p->status, ['awaiting_payment', 'rejected'], true)) {
                $firstReport = $p->reported_at === null;
                $p->update(['status' => 'PAYMENT_REPORTED', 'reported_at' => $p->reported_at ?? now()]);
                if ($actor && $firstReport) { $this->audit($p, $actor, 'membership_payment_reported'); }
            }
            return $p;
        });
    }

    public function approve(int $id, int $movementId, User $admin, bool $strongOnly = false, bool $automatic = false): MembershipBankPayment
    {
        abort_unless($admin->is_admin, 403);

        return DB::transaction(function () use ($id, $movementId, $admin, $strongOnly, $automatic) {
            // Serialize every decision, including across two requests by the same buyer.
            if ($automatic) {
                DB::statement('LOCK TABLE membership_bank_payments, membership_bank_movements IN SHARE ROW EXCLUSIVE MODE');
                $decision = app(JakawiBankReconciliation::class)->decision(DB::table('membership_bank_movements')->find($movementId));
                abort_unless($decision['status'] === 'safe' && $decision['payment_id'] === $id, 422, 'La evidencia dejó de ser segura.');
            }
            $candidate = MembershipBankPayment::findOrFail($id);
            $clubOwner = null;
            if ($candidate->origin === 'CLUB') {
                app(ClubPurchaseIdentity::class)->lock($candidate->club_reference);
                $candidate->refresh();
                if ($candidate->status !== 'approved') {
                    $clubOwner = app(ClubPurchaseIdentity::class)->activationOwner($candidate);
                }
            }
            $owner = $clubOwner?->id ?? $candidate->user_id;
            $user = User::lockForUpdate()->findOrFail($owner);
            $payment = MembershipBankPayment::lockForUpdate()->findOrFail($id);
            if ($payment->status === 'approved') {
                abort_unless($payment->bank_movement_id === $movementId, 422, 'La aprobación ya tiene otro movimiento.');

                return $payment;
            }
            abort_unless(in_array($payment->status, ($automatic ? ['awaiting_payment', 'under_review', 'PAYMENT_REPORTED'] : ['under_review', 'PAYMENT_REPORTED']), true), 422, 'El pago no está en revisión.');
            app(GatewayCheckout::class)->assertManual($payment);
            $movement = DB::table('membership_bank_movements')->where('id', $movementId)->lockForUpdate()->first();
            abort_unless($movement && ! $movement->reconciliation_hold && (float) $movement->debit === 0.0 && $movement->amount === $payment->amount, 422, 'El importe debe coincidir con la orden.');
            app(BankPaymentReference::class)->forMembership($movement);
            abort_if(MembershipBankPayment::where('bank_movement_id', $movementId)->exists(), 422, 'Movimiento ya utilizado.');
            if ($strongOnly) {
                $match = $this->match($payment);
                abort_unless($match['classification'] === 'strong_unique' && $match['candidates'][0]->id === $movementId, 422, 'La coincidencia dejó de ser fuerte y única.');
            }
            abort_unless($user->global_subject_id, 422, 'Falta la identidad global del comprador.');
            abort_if($user->hasActiveMembership(), 422, 'El comprador ya tiene membresía activa.');
            // Existing operational activation service; no conversion/reward recorder.
            $activate = fn () => app(MembershipService::class)->activate($user, $admin, null, 'bank_qr', $payment->reference, null, $payment->amount, $payment->purchase_terms['duration_days'] ?? 365, $payment->purchase_terms['duration_months'] ?? 0);
            $membership = $payment->origin === 'CLUB' && $payment->identity_status !== 'linked'
                ? Membership::withoutEvents($activate) : $activate();
            $payment->update(['status' => 'approved', 'user_id' => $user->id, 'bank_movement_id' => $movementId, 'membership_id' => $membership->id,
                'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'activated_at' => $membership->starts_at]);
            $eventId = 'com:membership:'.$payment->reference.':activated';
            $body = ['schema_version' => 1, 'event_id' => $eventId, 'event_type' => 'membership.activated',
                'global_subject_id' => $payment->origin === 'CLUB' && $payment->identity_status !== 'linked' ? null : $user->global_subject_id, 'membership_reference' => (string) $membership->id,
                'com_reference' => ['type' => 'membership', 'id' => (string) $membership->id],
                'payment_reference' => $payment->reference, 'occurred_at' => $membership->starts_at->toRfc3339String()];
            if ($payment->origin === 'CLUB') {
                $body['origin'] = 'CLUB';
                $body['club_reference'] = $payment->club_reference;
                $body['club_user_uuid'] = $payment->club_user_uuid;
                $body['guest_purchase_id'] = $payment->guest_purchase_id;
                $body['identity_status'] = $payment->identity_status;
            }
            DB::table('commercial_outbox')->insertOrIgnore(['event_id' => $eventId, 'raw_body' => json_encode($body, JSON_THROW_ON_ERROR),
                'status' => 'PENDING', 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
            if ($payment->origin !== 'CLUB' || $payment->identity_status === 'linked') {
                $user->notify(new MembershipBankActivated($payment->reference));
            }
            $this->audit($payment, $admin, 'membership_bank_approved', ['movement_id' => $movementId, 'membership_id' => $membership->id, 'automatic' => $automatic]);

            return $payment->refresh();
        });
    }

    public function approveProvider(MembershipBankPayment $payment, \App\Models\GatewayPayment $gateway): void
    {
        if ($payment->status === 'approved') return;
        $guest = $payment->user_id === null;
        $user = $guest ? app(PaidAccount::class)->resolve($payment->buyer_name, $payment->buyer_email) : User::lockForUpdate()->findOrFail($payment->user_id);
        abort_unless($payment->origin !== 'CLUB' && $payment->user_id === $gateway->beneficiary_id
            && $gateway->status === 'PAID' && $payment->amount === $gateway->amount, 422);
        $terms = $payment->purchase_terms;
        abort_unless(is_array($terms) && ($terms['currency'] ?? null) === 'BOB' && (($terms['duration_months'] ?? 0) === 12 || ($terms['duration_days'] ?? 0) > 0 || (app(PioneerOffer::class)->isPioneer($terms) && ($terms['duration_months'] ?? 0) === 15)), 422);
        $membership = app(PioneerOffer::class)->isPioneer($terms)
            ? app(MembershipService::class)->activatePioneer($user, $payment->reference, $payment->amount, $terms, $gateway->paid_at)
            : app(MembershipService::class)->activatePurchase($user, $payment->reference, $payment->amount, (int)($terms['duration_days'] ?? 0), (int)($terms['duration_months'] ?? 0), $gateway->paid_at);
        $payment->update(['user_id'=>$user->id,'status'=>'approved','payment_provider'=>'cobrafacil','membership_id'=>$membership->id,
            'payment_confirmed_at'=>$gateway->paid_at,'reviewed_at'=>now(),'activated_at'=>$membership->payment_reference === $payment->reference ? $membership->starts_at : now()]);
        if ($guest) {
            $gateway->update(['beneficiary_id' => $user->id]);
            app(\App\Services\Commercial\MembershipAcquisition::class)->identityLinked($payment, $user);
        }
        $eventId = 'com:membership:'.$payment->reference.':activated';
        DB::table('commercial_outbox')->insertOrIgnore(['event_id'=>$eventId, 'raw_body'=>json_encode([
            'schema_version'=>1,'event_id'=>$eventId,'event_type'=>'membership.activated','global_subject_id'=>$user->global_subject_id,
            'membership_reference'=>(string)$membership->id,'com_reference'=>['type'=>'membership','id'=>(string)$membership->id],
            'payment_reference'=>$payment->reference,'occurred_at'=>$payment->activated_at->toRfc3339String()], JSON_THROW_ON_ERROR),
            'status'=>'PENDING','attempts'=>0,'created_at'=>now(),'updated_at'=>now()]);
        \App\Jobs\SendPurchaseAccess::dispatch('membership', $payment->id)->beforeCommit();
        AuditLog::create(['action'=>'membership_bank_approved','subject_type'=>MembershipBankPayment::class,'subject_id'=>$payment->id,
            'metadata'=>['provider'=>'cobrafacil','payment_id'=>$gateway->payment_id,'membership_id'=>$membership->id]]);
    }

    public function match(MembershipBankPayment $payment): array
    {
        $available = DB::table('membership_bank_movements')->where('amount', $payment->amount)->where('debit', 0)->where('reconciliation_hold', false)
            ->whereNotIn('id', MembershipBankPayment::whereNotNull('bank_movement_id')->select('bank_movement_id'));
        $exact = $payment->declared_reference ? (clone $available)->where('reference', $payment->declared_reference)->orderBy('id')->get() : collect();
        if ($exact->isNotEmpty()) {
            $claims = MembershipBankPayment::whereIn('status', ['under_review', 'PAYMENT_REPORTED'])->where('declared_reference', $payment->declared_reference)->count();

            return ['classification' => $exact->count() === 1 && $claims === 1 && app(MembershipReceiptVision::class)->supportsStrongMatch($payment) ? 'strong_unique' : 'ambiguous', 'candidates' => $exact->all()];
        }
        // A different explicit reference is a conflict, never a time-based match.
        $near = $payment->paid_date ? $available->where('paid_date', $payment->paid_date->format('Y-m-d'))
            ->when($payment->declared_reference, fn ($q) => $q->whereNull('reference'))->orderBy('paid_time')->limit(100)->get() : collect();

        return ['classification' => $near->isEmpty() ? 'no_match' : ($payment->extraction_status !== null && $near->count() === 1 && app(MembershipReceiptVision::class)->supportsStrongMatch($payment) ? 'probable' : 'ambiguous'), 'candidates' => $near->all()];
    }

    public function audit(MembershipBankPayment $payment, User $actor, string $action, array $metadata = []): void
    {
        AuditLog::create(['actor_user_id' => $actor->id, 'action' => $action, 'subject_type' => MembershipBankPayment::class, 'subject_id' => $payment->id, 'metadata' => $metadata]);
    }
}
