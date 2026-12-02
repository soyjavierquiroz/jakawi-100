<?php

namespace App\Http\Controllers;

use App\Models\{DigitalOrder, MembershipBankPayment};
use App\Payments\CobraFacil;
use App\Services\{DigitalGuestCheckout, GatewayCheckout};
use Illuminate\Http\Request;

class GatewayController extends Controller
{
    public function webhook(Request $request, GatewayCheckout $checkout)
    {
        $raw = $request->getContent();
        $signature = $request->header('X-Gateway-Signature', '');
        abort_unless(filled(config('cobrafacil.secret')) && strlen($raw) <= 131072 && preg_match('/^[a-f0-9]{64}$/D', $signature)
            && hash_equals(hash_hmac('sha256', $raw, (string)config('cobrafacil.secret')), $signature), 401);
        try { $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR); } catch (\Throwable) { abort(422); }
        abort_unless(is_array($data) && ($data['event'] ?? null) === 'payment.success' && is_array($data['data'] ?? null)
            && is_string($data['data']['paymentId'] ?? null) && strlen($data['data']['paymentId']) <= 150, 422);
        $checkout->record($raw, 'webhook', $data['data']['paymentId']);
        return response()->json(['received'=>true]);
    }

    public function digital(Request $request, DigitalOrder $order, GatewayCheckout $checkout, DigitalGuestCheckout $guests)
    {
        $guests->authorize($request, $order);
        return $this->action($request, $order, $checkout, $guests->orderPath($order));
    }

    public function membership(Request $request, MembershipBankPayment $payment, GatewayCheckout $checkout)
    {
        app(\App\Services\MembershipGuestCheckout::class)->authorize($request, $payment);
        // Membership checkout has one provider. Historical manual orders keep their own follow-up.
        if ($request->isMethod('POST')) $request->validate(['action' => 'required|in:generate']);
        return $this->action($request, $payment, $checkout, '/membresia/checkout?orden='.$payment->reference);
    }

    private function action(Request $request, DigitalOrder|MembershipBankPayment $order, GatewayCheckout $checkout, string $path)
    {
        if ($request->isMethod('GET')) {
            if ($g = $checkout->latest($order)) $checkout->refresh($g);
            $order->refresh();
            return response()->json(['paid'=>$checkout->paid($order), 'gateway'=>$checkout->view($order)])->header('Cache-Control','private, no-store');
        }
        $data = $request->validate(['action'=>'required|in:generate,manual,cobrafacil']);
        if ($data['action'] === 'generate') $checkout->generate($order);
        else $checkout->switch($order, $data['action']);
        return redirect($path);
    }
}
