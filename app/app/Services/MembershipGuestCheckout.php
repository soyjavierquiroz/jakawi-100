<?php

namespace App\Services;

use App\Models\{MembershipBankPayment, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Adds guest capabilities to the existing COM membership order and processor. */
class MembershipGuestCheckout
{
    public function current(Request $request): ?MembershipBankPayment
    {
        $reference = $request->query('orden', $request->session()->get('membership.checkout_reference'));
        if (!is_string($reference)) return null;
        $payment = MembershipBankPayment::where('reference', $reference)->where('origin', 'COM')->first();
        if (!$payment) return null;
        $this->authorize($request, $payment);
        $offers = app(PioneerOffer::class);
        if (!$request->filled('orden') || $request->has('offer') || $request->has('oferta')) {
            $matches = $offers->isPioneer($payment->purchase_terms ?? []) === $offers->selected($request);
            abort_if($request->filled('orden') && !$matches, 409, 'Esta orden pertenece a otra oferta. Abre la orden sin cambiar su oferta o inicia la compra desde /membresia/checkout?oferta=pioneer o ?oferta=standard.');
            if (!$matches) return null;
        }
        return $payment;
    }

    public function authorize(Request $request, MembershipBankPayment $payment): void
    {
        abort_unless($payment->origin === 'COM' && (($payment->user_id !== null && $request->user()?->id === $payment->user_id)
            || $request->session()->get('membership.orders.'.$payment->id) === true), 404);
    }

    public function capture(Request $request): void
    {
        if ($request->filled('journey')) {
            $data = $request->validate(['journey' => 'required|in:BENEFIT,EXPERIENCE,SOCIAL_CHALLENGE,UNLOCK',
                'action' => 'required|string', 'resource_id' => 'required|integer|min:1',
                'location_id' => 'nullable|integer|min:1', 'experience_session_id' => 'nullable|integer|min:1',
                'landing_presentation_id' => 'nullable|integer|min:1']);
            $context = array_intersect_key($data, array_flip(['location_id', 'experience_session_id']));
            $context = array_map('intval', array_filter($context, fn ($v) => $v !== null));
            $continuation = app(PublicJourneyContinuation::class);
            try {
                $continuation->set($data['journey'], (int) $data['resource_id'], $data['action'], $context);
                if (!empty($data['landing_presentation_id'])) $continuation->attachLanding((int) $data['landing_presentation_id']);
                abort_unless($continuation->destination($continuation->get()), 422);
            } catch (\InvalidArgumentException) {
                throw \Illuminate\Validation\ValidationException::withMessages(['journey' => 'El contenido de origen no está disponible.']);
            }
        }
        if ($request->filled('producto')) {
            $product = \App\Models\DigitalProduct::published()->where('slug', $request->query('producto'))->firstOrFail();
            $request->session()->put('membership.digital_return', $product->slug);
        }
        $marketing = $request->session()->get('membership.marketing', []);
        foreach (['utm_source','utm_medium','utm_campaign','utm_content','utm_term','source','campaign'] as $key) {
            $value = $request->query($key);
            if (is_string($value) && !isset($marketing[$key])) $marketing[$key] = mb_substr(strip_tags($value), 0, 200);
        }
        $request->session()->put('membership.marketing', $marketing);
    }

    public function create(Request $request): MembershipBankPayment
    {
        if ($payment = $this->current($request)) return $payment;
        $this->capture($request);
        if ($request->user()) {
            $payment = app(MembershipBankCheckout::class)->start($request->user(), false, app(PioneerOffer::class)->selected($request));
        } else {
            $data = $request->validate(['name' => 'required|string|max:120', 'email' => 'required|email:rfc|max:254',
                'price' => 'prohibited', 'amount' => 'prohibited', 'user_id' => 'prohibited']);
            abort_unless(app(\App\Payments\CobraFacil::class)->ready(), 422, 'El pago automático no está disponible. Vuelve a intentarlo en un momento.');
            $pioneer = app(PioneerOffer::class)->selected($request);
            $legacyKey = hash_hmac('sha256', 'membership|'.$request->session()->getId(), config('app.key'));
            $key = hash_hmac('sha256', 'membership|'.$request->session()->getId().'|'.($pioneer ? PioneerOffer::PRODUCT : 'jakawi_annual'), config('app.key'));
            $payment = DB::transaction(function () use ($request, $data, $key, $legacyKey, $pioneer) {
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['membership-checkout:'.$legacyKey]);
                if ($existing = MembershipBankPayment::whereIn('checkout_key', [$key, $legacyKey])->forOffer($pioneer)->first()) return $existing;
                $offer = $pioneer ? app(PioneerOffer::class)->terms() : app(MembershipOffer::class)->terms();
                $p = MembershipBankPayment::create(['reference' => (string) Str::uuid(), 'checkout_key' => $key,
                    'origin' => 'COM', 'user_id' => null, 'buyer_name' => trim($data['name']), 'buyer_email' => mb_strtolower(trim($data['email'])),
                    'status' => 'awaiting_payment', 'payment_provider' => 'cobrafacil', 'amount' => $offer['amount'],
                    'checkout_event_id' => (string) Str::uuid(), 'checkout_at' => now(),
                    'purchase_terms' => $offer + $this->context($request)]);
                $origins = app(\App\Services\Commercial\MembershipAcquisition::class);
                $origin = $origins->insert($origins->candidate($request) ?? ['source' => 'jakawi.com', 'kind' => 'none'], 'purchase');
                $origins->purchase($p, $origin);
                $context = app(GrowthMeasurementService::class)->context(null);
                unset($context['_default_scope']);
                $event = \App\Models\AnalyticsEvent::create([...$context, 'event_id' => $p->checkout_event_id,
                    'event_name' => 'initiate_checkout', 'source_type' => MembershipBankPayment::class, 'source_id' => $p->id, 'occurred_at' => $p->checkout_at,
                    'metadata' => ['value' => (float) $p->amount, 'currency' => 'BOB', 'payment_reference' => $p->reference]]);
                app(\App\Services\Meta\MetaDeliveryOutbox::class)->enqueueNew($event);
                return $p;
            }, 3);
        }
        $request->session()->put('membership.orders.'.$payment->id, true);
        $request->session()->put('membership.checkout_reference', $payment->reference);
        return $payment;
    }

    public function context(Request $request): array
    {
        if (!$request->hasSession()) return ['continuation' => null, 'digital_return' => null, 'marketing' => []];
        $intent = app(PublicJourneyContinuation::class)->get();
        if ($intent) unset($intent['intended_action']); // Payment never authorizes a join/reservation/redemption.
        return ['continuation' => $intent, 'digital_return' => $request->session()->get('membership.digital_return'), 'marketing' => $request->session()->get('membership.marketing', [])];
    }

    public function destination(MembershipBankPayment $payment, Request $request): ?string
    {
        if ($payment->status !== 'approved' || !$request->user() || $request->user()->id !== $payment->user_id) return null;
        $slug = $payment->purchase_terms['digital_return'] ?? null;
        if (is_string($slug) && ($product = \App\Models\DigitalProduct::published()->where('slug', $slug)->first())) return route('digital.buy', $product, false);
        $intent = $payment->purchase_terms['continuation'] ?? null;
        if (!is_array($intent)) return null;
        unset($intent['intended_action']);
        return app(PublicJourneyContinuation::class)->destination($intent);
    }
}
