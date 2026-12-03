<?php

namespace App\Http\Controllers;
use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Models\DigitalProduct;
use App\Models\User;
use App\Services\DigitalCheckout;
use App\Services\DigitalGuestCheckout;
use App\Services\DigitalCollection;
use App\Services\DigitalFiles;
use App\Services\DigitalMeasurement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class DigitalOrderController extends Controller
{
    public function quote(Request $request, DigitalProduct $product, DigitalCheckout $checkout)
    {
        abort_unless(DigitalProduct::published()->whereKey($product->id)->exists(), 404);
        $data = $request->validate(['email' => $request->user() ? 'exclude' : 'required|email:rfc|max:255']);
        $user = $request->user() ?? $checkout->beneficiaryForEmail($data['email']);
        $member = $user?->hasActiveMembership() ?? false;
        return response()->json(['memberActive' => $member,
            'amount' => $member && $product->member_price !== null ? $product->member_price : $product->public_price,
            'currency' => $product->currency])->header('Cache-Control', 'private, no-store');
    }

    public function start(Request $request, DigitalProduct $product, DigitalCheckout $checkout, DigitalGuestCheckout $guests)
    {
        $data = $request->validate(['name' => $request->user() ? 'exclude' : 'nullable|string|max:255',
            'email' => $request->user() ? 'exclude' : 'required|email:rfc|max:255',
            'amount' => 'prohibited', 'price' => 'prohibited', 'currency' => 'prohibited', 'member_price' => 'prohibited',
            'member_at_purchase' => 'prohibited', 'membership_id' => 'prohibited', 'qr_tier' => 'prohibited', 'qr_path' => 'prohibited']);
        $order = $checkout->start($request->user(), $product, $data, $guests->checkoutKey($request, $product->id));
        if ($order->user_id === null) {
            $guests->remember($request, $order);
            $guests->sendConfirmation($order);
        }
        if ($order->hasEmailBeneficiary() && $order->checkout_key === $guests->checkoutKey($request, $product->id)) $guests->remember($request, $order);
        if ($order->payment_provider === 'cobrafacil' && $order->status === 'pending') app(\App\Services\GatewayCheckout::class)->generate($order);
        return redirect($guests->orderPath($order));
    }

    public function show(Request $request, DigitalOrder $order, DigitalGuestCheckout $guests)
    {
        $guests->authorize($request, $order);
        $guest = $order->user_id === null;
        $payer = $order->hasEmailBeneficiary() && $request->user()?->id !== $order->user_id;
        $product = $order->product;
        $payment = $order->payments()->latest('id')->first();
        $grant = $order->access;
        $restricted = $grant?->status === 'suspended' || $payment?->reconciliation_status === 'disputed';
        $accessReady = ! $restricted && $grant?->status === 'active' && $grant?->delivery_status === 'ready' && $order->accessAuthorized();
        $verified = $guest && $guests->verified($request, $order);
        return Inertia::render('digital/order', [
            'order' => ($payer ? $order->only(['reference','product_name','product_slug','public_price','status','amount','currency','expires_at','member_at_purchase','access_terms','support_information']) : $order->toArray()) + ['short_reference'=>$guests->shortReference($order),
                'cover_url' => app(\App\Services\MediaUrl::class)->url($product?->cover_path, 'digital_artwork', 480),
                'collection' => array_intersect_key($order->collection_snapshot, array_flip(['bank', 'account', 'holder', 'currency'])),
                'payments' => $order->payments()->orderByDesc('id')->get(['id', 'status', 'review_note', 'created_at','validation_status','reconciliation_status']),
                'access_ready'=>$accessReady, 'restricted'=>$restricted,
                'delivery_type' => $product?->delivery_type ?? 'pdf', 'access' => $payer ? null : $order->access?->only(['id', 'status', 'delivery_status'])],
            'gateway'=>app(\App\Services\GatewayCheckout::class)->view($order),
            'trackingUrl' => ($guest || $payer) ? $guests->recoveryUrl($request,$order) : url($guests->orderPath($order)),
            'validation' => ['status'=>$payment?->validation_status, 'reconciliation'=>$payment?->reconciliation_status,
                'message'=>$payment?->validation_status === 'rejected' ? ($payment->review_note ?? 'Sube una imagen completa y nítida del comprobante.') : null],
            'canCollect' => ! $order->accessAuthorized() && $order->status === 'pending' && (! $order->expires_at || $order->expires_at->isFuture()) && app(\App\Services\DigitalProductQr::class)->orderReady($order),
            'canReplace' => ! $payer && $request->user()?->hasActiveMembership() && ! $order->member_at_purchase && $order->status === 'pending'
                && ! $order->payments()->exists() && ! \App\Models\GatewayPayment::where('digital_order_id',$order->id)->exists() && $product?->member_price && DigitalCheckout::cents($product->member_price) < DigitalCheckout::cents($order->amount),
            'memberPrice' => $product?->member_price,
            'beneficiary' => $order->hasEmailBeneficiary() ? ['email' => $order->buyer_email, 'payer' => $payer,
                'recovery_url' => $payer ? $guests->recoveryUrl($request, $order) : null] : null,
            'guest' => $guest ? ['name'=>$order->buyer_name, 'email'=>$order->buyer_email, 'recovery_url'=>$guests->recoveryUrl($request, $order),
                'email_available'=>$guests->mailReady(),
                'email_sent'=>DB::table('digital_order_links')->where('digital_order_id', $order->id)->where('purpose', 'verify')->whereNotNull('sent_at')->exists(),
                'verification_pending'=>$request->session()->has('digital.verify.'.$order->id), 'verified'=>$verified,
                // Account existence is disclosed only after proving control of the inbox.
                'account_exists'=>$verified ? User::whereRaw('lower(email) = ?', [$order->buyer_email])->exists() : null,
                'authenticated'=>$request->user() !== null,
                'matching_account'=>$verified && $request->user() && mb_strtolower($request->user()->email) === $order->buyer_email] : null,
        ])->toResponse($request)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function qr(Request $request, DigitalOrder $order, DigitalFiles $files, DigitalGuestCheckout $guests)
    {
        $guests->authorize($request, $order);
        app(\App\Services\GatewayCheckout::class)->assertManual($order);
        abort_unless($order->status === 'pending' && (! $order->expires_at || $order->expires_at->isFuture()) && app(\App\Services\DigitalProductQr::class)->orderReady($order), 422);
        return $files->response($order->collection_snapshot['qr_path'], 'qr-jakawi-'.$guests->shortReference($order).'.'.pathinfo($order->collection_snapshot['qr_path'], PATHINFO_EXTENSION), $request->boolean('download'));
    }

    public function report(Request $request, DigitalOrder $order, DigitalCheckout $checkout, DigitalGuestCheckout $guests)
    {
        $guests->authorize($request, $order);
        $data = $request->validate(['receipt' => 'required|file|mimes:pdf,png,jpg,jpeg|max:25600',
            'reported_bank_reference'=>'nullable|string|max:150', 'reported_paid_at'=>'nullable|date_format:Y-m-d\TH:i']);
        if (! empty($data['reported_paid_at'])) {
            $data['reported_paid_at'] = \Carbon\Carbon::parse($data['reported_paid_at'], 'America/La_Paz')->utc();
            abort_if($data['reported_paid_at']->isFuture(), 422, 'La fecha del pago no puede ser futura.');
        }
        $checkout->report($order, $request->user(), $request->file('receipt'), $data);
        return back()->with('success', 'Estamos validando tu comprobante…');
    }

    public function recover(Request $request, DigitalOrder $order, string $token, DigitalGuestCheckout $guests)
    {
        if (! $request->hasValidSignature()) return Inertia::render('digital/recover')->toResponse($request)->setStatusCode(403)->header('Cache-Control','private, no-store');
        $guests->recover($request, $order, $token);
        $accountLink = DB::table('digital_order_links')->where('digital_order_id', $order->id)->where('token_hash', hash('sha256', $token))
            ->where('purpose', 'account')->whereNotNull('sent_at')->where('expires_at', '>', now())->exists();
        if ($accountLink && $order->user_id) return app(\App\Services\PaidAccount::class)->fromMail($request, $order->user, $guests->orderPath($order));

        if ($order->user_id && $request->user()?->id !== $order->user_id && ! $order->hasEmailBeneficiary()) {
            $request->session()->put('digital.auth_return', $guests->orderPath($order));
            return redirect('/login');
        }
        return redirect($guests->orderPath($order))->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function email(Request $request, DigitalOrder $order, DigitalGuestCheckout $guests)
    {
        $guests->authorize($request, $order);
        if ($order->accessAuthorized() && $order->user_id) {
            $log = $order->notification_log ?? [];
            if (!isset($log['account_access']) || \Carbon\Carbon::parse($log['account_access'])->lt(now()->subMinutes(2))) { unset($log['account_access']); $order->update(['notification_log' => $log]); \App\Jobs\SendPurchaseAccess::dispatch('digital', $order->id); }
            return back()->with('success', 'El acceso se enviará al correo de tu compra.');
        }
        $sent = $guests->sendConfirmation($order, true);
        return back()->with($sent ? 'success' : 'error', $sent ? 'El enlace está en la cola de envío. Revisa tu correo en unos instantes.' : 'El correo no está disponible ahora. Guarda tu enlace privado y vuelve a intentarlo.');
    }

    public function verify(Request $request, DigitalOrder $order, DigitalGuestCheckout $guests)
    {
        $guests->verifyInbox($request, $order);
        return redirect($guests->orderPath($order))->with('success', 'Correo verificado. Completa tu acceso cuando quieras.');
    }

    public function complete(Request $request, DigitalOrder $order, DigitalGuestCheckout $guests)
    {
        $guests->complete($request, $order);
        return redirect($guests->orderPath($order))->with('success', 'Compra vinculada a tu cuenta JAKAWI.');
    }

    public function login(Request $request, DigitalOrder $order, DigitalGuestCheckout $guests)
    {
        $guests->authorize($request, $order);
        $path = $guests->orderPath($order);
        $request->session()->put('digital.auth_return', $path);
        $request->session()->put('url.intended', url($path));
        return redirect('/login');
    }

    public function switchAccount(Request $request, DigitalOrder $order, DigitalGuestCheckout $guests)
    {
        $guests->authorize($request, $order);
        abort_unless($order->user_id === null, 403);
        \Illuminate\Support\Facades\Auth::guard('web')->logout();
        $request->session()->regenerate();
        $request->session()->regenerateToken();
        return $this->login($request, $order, $guests);
    }

    public function requestRecovery(Request $request, DigitalGuestCheckout $guests)
    {
        $data = $request->validate(['email'=>'required|email:rfc|max:255', 'reference'=>['required','string','max:64','regex:/^(?:JK-[0-9]{1,18}|[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})$/iD']]);
        $reference = mb_strtoupper(trim($data['reference']));
        $order = DigitalOrder::whereNull('user_id')->where('buyer_email', mb_strtolower(trim($data['email'])))
            ->when(preg_match('/^JK-[0-9]{1,18}$/D', $reference), fn ($q) => $q->where('id', ltrim(substr($reference, 3), '0') ?: '0'), fn ($q) => $q->where('reference', $data['reference']))->first();
        if ($order) $guests->sendConfirmation($order, true);
        return back()->with('success', 'Si los datos corresponden a una compra, recibirás un enlace para retomarla. Si ya vinculaste tu cuenta, inicia sesión en Mi JAKAWI.');
    }

    public function replace(Request $request, DigitalOrder $order, DigitalGuestCheckout $guests, DigitalCheckout $checkout)
    {
        $guests->authorize($request, $order);
        $request->validate(['not_paid'=>'accepted']);
        $new = $checkout->replace($order, $request->user());
        return redirect($guests->orderPath($new));
    }

    public function library(Request $request)
    {
        $orders = DigitalOrder::where('user_id', $request->user()->id)->with(['access', 'product'])->latest('id')->paginate(25);

        $orders->through(function ($order) { $order->setAttribute('delivery_type', $order->product?->delivery_type ?? 'pdf'); $order->setAttribute('cover_url', app(\App\Services\MediaUrl::class)->url($order->product?->cover_path, 'thumbnail')); return $order; });
        $gifts = DigitalAccessGrant::where('user_id', $request->user()->id)->where('source', 'gift')->latest('id')->paginate(25, ['id','user_id','source','digital_order_id','digital_product_id','gift_product_name','status','delivery_status'], 'gifts_page');

        // Read only the display fields for this page; keep product internals out of the payload.
        $products = $gifts->isEmpty() ? collect() : DigitalProduct::whereKey($gifts->getCollection()->pluck('digital_product_id')->unique())
            ->get(['id', 'delivery_type', 'cover_path'])->keyBy('id');
        $gifts->through(function ($grant) use ($products) { $p = $products->get($grant->digital_product_id); $grant->setAttribute('delivery_type', $p?->delivery_type ?? 'pdf'); $grant->setAttribute('cover_url', app(\App\Services\MediaUrl::class)->url($p?->cover_path, 'thumbnail')); return $grant; });
        return Inertia::render('digital/library', ['orders' => $orders, 'giftAccess' => $gifts]);
    }

    public function download(Request $request, DigitalAccessGrant $access, DigitalFiles $files)
    {
        if (DigitalProduct::find($access->digital_product_id)?->delivery_type === 'hosted_app') {
            abort_unless($access->user_id === $request->user()->id, 403);
            return redirect('/mi-jakawi/productos-digitales/accesos/'.$access->id.'/app');
        }
        if ($access->source === 'gift') {
            abort_unless($access->user_id === $request->user()->id && $access->status === 'active' && $access->delivery_status === 'ready', 403);
            $bytes = Storage::disk('digital-private')->get($access->gift_file_path);
            abort_unless(is_string($bytes) && hash_equals($access->gift_file_sha256, hash('sha256', $bytes)), 503, 'El PDF no está disponible. Contacta con soporte.');
            return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$access->gift_product_slug.'.pdf"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"]);
        }

        return DB::transaction(function () use ($request, $access) {
            $order = DigitalOrder::lockForUpdate()->findOrFail($access->digital_order_id);
            $access = DigitalAccessGrant::lockForUpdate()->findOrFail($access->id);
            abort_unless($access->user_id === $request->user()->id && $order->user_id === $request->user()->id && $order->accessAuthorized() && $access->status === 'active' && $access->delivery_status === 'ready', 403);
            $disk = Storage::disk('digital-private');
            abort_unless($disk->exists($order->file_path), 404);
            // Capture authorized bytes before releasing the lock; refunds cannot race authorization.
            $bytes = $disk->get($order->file_path);
            abort_unless(hash_equals($order->file_sha256, hash('sha256', $bytes)), 503, 'El PDF no está disponible. Contacta con soporte.');
            app(DigitalMeasurement::class)->record('digital_download_requested', $access, $order, false);

            return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$order->product_slug.'.pdf"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"]);
        });
    }
}
