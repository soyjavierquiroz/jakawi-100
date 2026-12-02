<?php

namespace App\Services;

use App\Models\{DigitalOrder, MembershipBankPayment, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Password, URL};
use Illuminate\Support\Str;

/** Paid delivery prepares an owner, never a browser session or marketing consent. */
class PaidAccount
{
    public function resolve(string $name, string $email): User
    {
        $email = mb_strtolower(trim($email));
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['paid-account:'.$email]);
        $users = User::whereRaw('lower(btrim(email)) = ?', [$email])->lockForUpdate()->limit(2)->get();
        if ($users->count() > 1) throw new \App\Payments\CobraFacilException('account_identity_review');
        if ($users->count() === 1) return $users->first();
        $user = User::create(['name' => $name, 'email' => $email, 'password' => Str::password(64)]);
        $user->forceFill(['purchase_access_pending' => true])->save();
        $user->profile()->create();
        app(ReferralCodeService::class)->ensureFor($user);
        return $user;
    }

    public function digital(DigitalOrder $order): void
    {
        if ($order->user_id !== null) return;
        $user = $this->resolve($order->buyer_name, $order->buyer_email);
        // Once-null owner transition; preserve issued price, product and financial terms.
        $snapshot = $order->collection_snapshot;
        $snapshot['beneficiary_by_email'] = true;
        DB::table('digital_orders')->where('id', $order->id)->whereNull('user_id')->update([
            'user_id' => $user->id, 'collection_snapshot' => json_encode($snapshot), 'updated_at' => now()]);
        \App\Models\GatewayPayment::where('digital_order_id', $order->id)->whereNull('beneficiary_id')->update(['beneficiary_id' => $user->id]);
        $order->refresh();
    }

    public function mailUrl(DigitalOrder|MembershipBankPayment $order): array
    {
        $claim = Str::random(64);
        $reset = $order->user->purchase_access_pending ? Password::broker()->createToken($order->user) : null;
        if ($order instanceof DigitalOrder) {
            $link = app(DigitalGuestCheckout::class)->link($order, 'account');
            // Add the existing Fortify password token to the signed recovery URL.
            $url = URL::temporarySignedRoute('digital.orders.recover', now()->addHours(48),
                ['order' => $order->reference, 'token' => $link['token'], 'access' => $reset]);
            return ['url' => $url, 'link_id' => $link['id']];
        }
        $order->update(['claim_hash' => hash('sha256', $claim)]);
        return ['url' => URL::temporarySignedRoute('membership.checkout.access', now()->addHours(48),
            ['payment' => $order->reference, 'claim' => $claim, 'access' => $reset]), 'link_id' => null];
    }

    public function fromMail(Request $request, User $owner, string $return): \Symfony\Component\HttpFoundation\Response
    {
        $request->session()->put('purchase.auth_return', $return);
        $request->session()->put('url.intended', url($return));
        if ($request->user()?->id === $owner->id) return redirect($return);
        if ($owner->purchase_access_pending && is_string($request->query('access'))
            && Password::broker()->tokenExists($owner, $request->query('access'))) {
            // Possession of the emailed token is proven by Fortify when setting the password.
            return redirect(route('password.reset', ['token' => $request->query('access'), 'email' => $owner->email]));
        }
        return redirect('/login')->with('status', 'Ingresa con la cuenta que recibió la compra. Si necesitas recuperar tu acceso, usa tu correo.');
    }

    public function pullReturn(Request $request): ?string
    {
        $path = $request->session()->pull('purchase.auth_return');
        return is_string($path) && preg_match('~^/(?:membresia/checkout(?:\?orden=[a-f0-9-]{36})?|mi-jakawi/regalo-pionero|mi-jakawi/productos-digitales/pedidos/[a-f0-9-]{36})$~D', $path) ? $path : null;
    }
}
