<?php

namespace App\Services;

use App\Models\{DigitalOrder, User};
use App\Notifications\DigitalOrderStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Notification, URL};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Order-scoped capabilities and inbox proofs, using the existing web session and mailer. */
class DigitalGuestCheckout
{
    public function pullAuthReturn(Request $request): ?string
    {
        $path = $request->session()->pull('digital.auth_return');
        return is_string($path) && preg_match('~^/(?:productos-digitales/[a-zA-Z0-9_-]+/comprar|mi-jakawi/productos-digitales/pedidos/[a-f0-9-]{36})$~D', $path) ? $path : null;
    }

    public function checkoutKey(Request $request, int $productId): string
    {
        $key = 'digital.checkout.'.$productId;
        if (! $request->session()->has($key)) {
            // Two requests may load the same session before either has saved it.
            $request->session()->put($key, hash_hmac('sha256', 'digital-checkout-v1|'.$request->session()->getId().'|'.$productId, config('app.key')));
        }
        return hash('sha256', $request->session()->get($key));
    }

    public function authorize(Request $request, DigitalOrder $order): void
    {
        abort_unless(($order->user_id !== null && $request->user()?->id === $order->user_id)
            || $this->canPay($request, $order), 404);
    }

    public function canPay(Request $request, DigitalOrder $order): bool
    {
        // Only a capability issued when creating this order permits payment management.
        // An email lookup never provides this capability, account access or a digital grant.
        return ($order->user_id === null || $order->hasEmailBeneficiary())
            && $request->session()->get('digital.orders.'.$order->id) === true;
    }

    public function remember(Request $request, DigitalOrder $order): void
    {
        $request->session()->put('digital.orders.'.$order->id, true);
    }

    public function orderPath(DigitalOrder $order): string
    {
        return '/mi-jakawi/productos-digitales/pedidos/'.$order->reference;
    }

    public function shortReference(DigitalOrder $order): string
    {
        return 'JK-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT);
    }

    public function mailReady(): bool
    {
        $mailer = config('mail.default');
        $transport = config('mail.mailers.'.$mailer.'.transport');
        // Never log a personal verification URL and pretend it was delivered.
        return app()->environment('testing') ? in_array($transport, ['array','smtp'], true)
            : in_array($transport, ['smtp','ses','ses-v2','postmark','resend','mailgun','sendmail'], true);
    }

    public function link(DigitalOrder $order, string $purpose): array
    {
        $token = Str::random(64);
        $expires = now()->addHours(48);
        $id = DB::table('digital_order_links')->insertGetId(['digital_order_id'=>$order->id,
            'token_hash'=>hash('sha256', $token), 'purpose'=>$purpose, 'expires_at'=>$expires,
            'created_at'=>now(), 'updated_at'=>now()]);
        return ['id'=>$id, 'token'=>$token, 'url'=>URL::temporarySignedRoute('digital.orders.recover', $expires, ['order'=>$order->reference, 'token'=>$token])];
    }

    public function recoveryUrl(Request $request, DigitalOrder $order): string
    {
        $key = 'digital.recovery.'.$order->id;
        $link = $request->session()->get($key);
        if (! is_array($link) || ! DB::table('digital_order_links')->where('id', $link['id'])->where('expires_at', '>', now())->exists()) {
            $link = $this->link($order, 'recovery');
            $request->session()->put($key, $link);
        }
        return $link['url'];
    }

    public function sendConfirmation(DigitalOrder $order, bool $resend = false): bool
    {
        if ($order->user_id !== null || ! $this->mailReady()) return false;
        return DB::transaction(function () use ($order, $resend) {
            DigitalOrder::lockForUpdate()->findOrFail($order->id);
            $links = DB::table('digital_order_links')->where('digital_order_id', $order->id)->where('purpose', 'verify');
            // A queued link also counts: repeated POSTs cannot queue duplicate confirmation mail.
            if ($resend ? (clone $links)->where('created_at', '>', now()->subMinutes(2))->exists() : $links->exists()) return true;
            $link = $this->link($order, 'verify');
            \App\Jobs\SendDigitalOrderEmail::dispatch($order->id, $link['url'], 'confirmation', $link['id']);
            return true;
        });
    }

    public function recover(Request $request, DigitalOrder $order, string $token): void
    {
        abort_unless($request->hasValidSignature(), 403);
        $link = DB::table('digital_order_links')->where('digital_order_id', $order->id)
            ->where('token_hash', hash('sha256', $token))->where('expires_at', '>', now())->first();
        abort_unless($link, 404);
        if ($order->user_id !== null) {
            if ($order->hasEmailBeneficiary()) $this->remember($request, $order);
            return;
        }
        $this->remember($request, $order);
        // GET only opens the order. Scanners cannot consume the inbox proof or create a user.
        if ($link->purpose === 'verify' && $link->sent_at && ! $link->consumed_at) $request->session()->put('digital.verify.'.$order->id, $link->id);
    }

    public function verifyInbox(Request $request, DigitalOrder $order): void
    {
        $this->authorize($request, $order);
        DB::transaction(function () use ($request, $order) {
            $link = DB::table('digital_order_links')->where('id', $request->session()->get('digital.verify.'.$order->id))
                ->where('digital_order_id', $order->id)->where('purpose', 'verify')->whereNotNull('sent_at')
                ->whereNull('consumed_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            abort_unless($link && $order->user_id === null, 403, 'Abre el enlace que enviamos a tu correo.');
            DB::table('digital_order_links')->where('id', $link->id)->update(['consumed_at'=>now()]);
        });
        $request->session()->forget('digital.verify.'.$order->id);
        $request->session()->put('digital.verified.'.$order->id, ['email'=>$order->buyer_email, 'until'=>now()->addMinutes(30)->timestamp]);
    }

    public function verified(Request $request, DigitalOrder $order): bool
    {
        $proof = $request->session()->get('digital.verified.'.$order->id);
        return is_array($proof) && ($proof['email'] ?? null) === $order->buyer_email && ($proof['until'] ?? 0) > time();
    }

    public function complete(Request $request, DigitalOrder $order): User
    {
        $this->authorize($request, $order);
        abort_unless($order->user_id === null && $this->verified($request, $order), 403, 'Verifica primero tu correo.');
        $newUser = false;
        $user = DB::transaction(function () use ($request, $order, &$newUser) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['digital-email:'.$order->buyer_email]);
            $existing = User::whereRaw('lower(email) = ?', [$order->buyer_email])->lockForUpdate()->get();
            if ($request->user()) {
                abort_unless($existing->count() === 1 && $existing->first()->id === $request->user()->id, 403, 'Inicia sesión con la cuenta del correo verificado.');
                $user = $existing->first();
            } else {
                if ($existing->isNotEmpty()) throw ValidationException::withMessages(['account'=>'Ya tienes JAKAWI. Inicia sesión o recupera tu acceso para vincular esta compra.']);
                $data = $request->validate(['password'=>['required','string', \Illuminate\Validation\Rules\Password::default()]]);
                // This is an explicit account completion AFTER inbox verification, with a real chosen password.
                $user = User::create(['name'=>$order->buyer_name, 'email'=>$order->buyer_email, 'password'=>$data['password']]);
                $user->profile()->create();
                app(ReferralCodeService::class)->ensureFor($user);
                $newUser = true;
            }
            if (! $user->hasVerifiedEmail()) $user->markEmailAsVerified();
            $user = User::lockForUpdate()->findOrFail($user->id);
            $locked = DigitalOrder::lockForUpdate()->findOrFail($order->id);
            abort_unless($locked->user_id === null, 409);
            // Resolve the existing pending-order uniqueness guard without changing either issued price.
            $conflict = DigitalOrder::where('user_id', $user->id)->where('digital_product_id', $locked->digital_product_id)->where('status', 'pending')->first();
            if ($locked->status === 'pending' && $conflict) throw ValidationException::withMessages(['account'=>'Ya tienes otro pedido pendiente de esta aplicación. Contacta con soporte para conservar ambos pagos.']);
            // Only this verified transition may set the once-null owner; the model keeps sale snapshots immutable.
            DB::table('digital_orders')->where('id', $locked->id)->whereNull('user_id')->update(['user_id'=>$user->id, 'buyer_verified_at'=>now(), 'updated_at'=>now()]);
            // The same verified once-null beneficiary transition applies to its provider attempts.
            \App\Models\GatewayPayment::where('digital_order_id',$locked->id)->whereNull('beneficiary_id')->update(['beneficiary_id'=>$user->id]);
            $locked->refresh();
            app(DigitalCheckout::class)->audit($user, 'digital_guest_linked', $locked);
            if ($locked->accessAuthorized()) app(DigitalCheckout::class)->grantPaidOrder($locked, $user);
            return $user;
        });
        if ($newUser) {
            Auth::login($user);
            $request->session()->regenerate();
            event(new \Illuminate\Auth\Events\Registered($user));
        }
        $request->session()->forget(['digital.verified.'.$order->id, 'digital.verify.'.$order->id]);
        return $user;
    }

    public function notifyOrder(DigitalOrder $order): void
    {
        if (! $this->mailReady() || ! $order->user_id) return;
        \App\Jobs\SendDigitalOrderEmail::dispatch($order->id, url($this->orderPath($order)), 'order');
    }

    public function notifyReceipt(DigitalOrder $order): void
    {
        if (! $this->mailReady()) return;
        $url = $order->user_id ? url($this->orderPath($order)) : $this->link($order, 'recovery')['url'];
        \App\Jobs\SendDigitalOrderEmail::dispatch($order->id, $url, 'receipt');
    }

    public function notifyEvent(DigitalOrder $order, string $stage, string $event): void
    {
        if (! $this->mailReady()) return;
        $url = $order->user_id ? url($this->orderPath($order)) : $this->link($order, 'recovery')['url'];
        \App\Jobs\SendDigitalOrderEmail::dispatch($order->id, $url, $stage, eventKey: $event);
    }

    public function notifyReady(DigitalOrder $order): void
    {
        if (! $this->mailReady() || ! $order->user_id || $order->user?->purchase_access_pending) return;
        \App\Jobs\SendDigitalOrderEmail::dispatch($order->id, url('/mi-jakawi/productos-digitales'), 'ready');
    }
}
