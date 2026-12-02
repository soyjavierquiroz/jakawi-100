<?php

namespace App\Http\Controllers;

use App\Jobs\ExtractMembershipReceipt;
use App\Models\AnalyticsEvent;
use App\Models\MembershipBankPayment;
use App\Models\User;
use App\Services\MembershipBankCheckout;
use App\Services\MembershipBankImport;
use App\Services\MembershipBankQr;
use App\Services\Meta\MetaBrowserContext;
use App\Services\Meta\MetaEventMapper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MembershipBankController extends Controller
{
    public function show(Request $request, MembershipBankCheckout $checkout)
    {
        if ($request->header('X-Inertia')) return \Inertia\Inertia::location($request->fullUrl());
        $guests = app(\App\Services\MembershipGuestCheckout::class);
        $guests->capture($request);
        if (!$request->filled('orden') && $request->user()?->hasActiveMembership()) {
            $membership = $request->user()->activeMembership()->first();
            return response()->view('membership-bank.active', ['membership' => $membership,
                'canRenew' => app(\App\Services\MembershipOffer::class)->canRenew($membership)])->header('Cache-Control', 'private, no-store');
        }
        $payment = $guests->current($request);
        if (!$payment && $request->user()) {
            $payment = MembershipBankPayment::where('user_id', $request->user()->id)
                ->where('origin', 'COM')->forOffer(app(\App\Services\PioneerOffer::class)->selected($request))
                ->whereIn('status', ['awaiting_payment', 'PAYMENT_REPORTED', 'under_review', 'rejected'])->oldest('id')->first();
        }
        if ($payment?->status === 'approved' && !$request->filled('orden')) $payment = null;
        if (!$payment || ($payment->payment_provider ?? 'manual') === 'manual') {
            $pioneer = app(\App\Services\PioneerOffer::class);
            $selectedPioneer = $payment ? $pioneer->isPioneer($payment->purchase_terms ?? []) : $pioneer->selected($request);
            $offer = $selectedPioneer ? $pioneer->current() : app(\App\Services\MembershipOffer::class)->current();
            return response()->view('membership-bank.guest', ['offer' => $offer,
                'buyer' => $request->user(), 'pendingManual' => $payment,
                'automaticReady' => app(\App\Payments\CobraFacil::class)->ready()])->header('Cache-Control', 'private, no-store');
        }
        $request->session()->put('membership.checkout_reference', $payment->reference);
        $metaBrowser = null;
        if ($payment->wasRecentlyCreated) {
            $event = AnalyticsEvent::where('event_id', $payment->checkout_event_id)->first();
            $descriptor = $event ? app(MetaBrowserContext::class)->descriptor($event) : null;
            if ($descriptor) {
                $metaBrowser = ['provider' => 'META', 'pixel_id' => config('meta.pixel_id'), 'events' => [$descriptor],
                    'cta' => app(MetaEventMapper::class)->map('landing_cta_click')];
            }
        }

        return response()->view('membership-bank.checkout', ['gateway'=>app(\App\Services\GatewayCheckout::class)->view($payment), 'buyer' => (object) ['name' => $payment->buyer_name ?: $payment->user?->name, 'email' => $payment->buyer_email ?: $payment->user?->email], 'recipient' => app(MembershipBankQr::class)->recipient(), 'metaBrowser' => $metaBrowser, 'payment' => $payment, 'ready' => $payment->payment_provider === 'cobrafacil' || $checkout->ready($payment->amount), 'active' => $payment->membership?->isActive() ?? false, 'ownsAccount' => $request->user()?->id === $payment->user_id && $payment->user_id !== null, 'returnUrl' => $guests->destination($payment, $request)])->header('Cache-Control', 'private, no-store');
    }

    public function start(Request $request)
    {
        $payment = app(\App\Services\MembershipGuestCheckout::class)->create($request);
        if ($payment->payment_provider === 'cobrafacil' && $payment->status === 'awaiting_payment') app(\App\Services\GatewayCheckout::class)->generate($payment);
        return redirect('/membresia/checkout?orden='.$payment->reference);
    }

    public function historical(Request $request, MembershipBankPayment $payment, MembershipBankCheckout $checkout)
    {
        app(\App\Services\MembershipGuestCheckout::class)->authorize($request, $payment);
        app(\App\Services\GatewayCheckout::class)->assertManual($payment);
        return response()->view('membership-bank.historical', ['gateway' => ['method' => 'manual', 'available' => false],
            'payment' => $payment, 'buyer' => (object) ['name' => $payment->buyer_name ?: $payment->user?->name, 'email' => $payment->buyer_email ?: $payment->user?->email],
            'recipient' => app(MembershipBankQr::class)->recipient(), 'metaBrowser' => null, 'ready' => $checkout->ready($payment->amount),
            'active' => $payment->membership?->isActive() ?? false, 'ownsAccount' => $request->user()?->id === $payment->user_id,
            'returnUrl' => app(\App\Services\MembershipGuestCheckout::class)->destination($payment, $request)])->header('Cache-Control', 'private, no-store');
    }

    public function access(Request $request, MembershipBankPayment $payment)
    {
        abort_unless($request->hasValidSignature() && $payment->status === 'approved' && $payment->user_id
            && is_string($request->query('claim')) && $payment->claim_hash
            && hash_equals($payment->claim_hash, hash('sha256', $request->query('claim'))), 403);
        $request->session()->put('membership.orders.'.$payment->id, true);
        return app(\App\Services\PaidAccount::class)->fromMail($request, $payment->user, app(\App\Services\PioneerOffer::class)->isPioneer($payment->purchase_terms ?? []) ? \App\Services\PioneerOffer::GIFT_URL : '/membresia/checkout?orden='.$payment->reference);
    }

    public function emailAccess(Request $request, MembershipBankPayment $payment)
    {
        app(\App\Services\MembershipGuestCheckout::class)->authorize($request, $payment);
        abort_unless($payment->status === 'approved', 422);
        if (!$payment->access_email_sent_at || \Carbon\Carbon::parse($payment->access_email_sent_at)->lt(now()->subMinutes(2))) {
            $payment->update(['access_email_sent_at' => null]);
            \App\Jobs\SendPurchaseAccess::dispatch('membership', $payment->id);
        }
        return back()->with('status', 'El acceso se enviará al correo indicado en la compra.');
    }

    public function qr(Request $request, MembershipBankQr $qr)
    {
        $payment = MembershipBankPayment::where('user_id', $request->user()->id)
            ->when($request->filled('orden'), fn ($q) => $q->where('reference', $request->query('orden')))->latest('id')->firstOrFail();
        app(\App\Services\GatewayCheckout::class)->assertManual($payment);
        return $qr->response();
    }

    public function downloadQr(Request $request, MembershipBankQr $qr)
    {
        $payment = MembershipBankPayment::where('user_id', $request->user()->id)
            ->when($request->filled('orden'), fn ($q) => $q->where('reference', $request->query('orden')))->latest('id')->firstOrFail();
        app(\App\Services\GatewayCheckout::class)->assertManual($payment);
        return $qr->response(true);
    }

    public function report(Request $request, MembershipBankCheckout $checkout)
    {
        $data = $request->validate([
            'payment_confirmed' => ['required', 'accepted'],
            'payment_reference' => ['required', 'uuid'],
        ], ['payment_confirmed' => 'Confirma que ya realizaste la transferencia del importe de esta orden.']);
        abort_unless($checkout->ready(), 422, 'Los cobros aún no están habilitados.');
        // A delayed POST must never start another checkout after bank approval.
        $payment = MembershipBankPayment::where('user_id', $request->user()->id)->where('reference', $data['payment_reference'])->firstOrFail();
        $checkout->report($payment, $request->user(), confirmed: true);
        return redirect()->route('membership.checkout.historical', $payment->reference);
    }

    public function submit(Request $request, MembershipBankCheckout $checkout)
    {
        $request->validate(['receipt' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240']]);
        $path = null;
        try {
            DB::transaction(function () use ($request, $checkout, &$path) {
                User::lockForUpdate()->findOrFail($request->user()->id);
                $payment = MembershipBankPayment::where('user_id', $request->user()->id)->whereIn('status', ['awaiting_payment', 'PAYMENT_REPORTED', 'under_review', 'rejected'])->lockForUpdate()->first();
                abort_unless($payment, 422, 'No hay una solicitud que admita correcciones.');
                $file = $request->file('receipt');
                $hash = hash_file('sha256', $file->getRealPath());
                if ($payment->receipt_sha256 === $hash && $payment->status === 'under_review') { return; }
                abort_if($payment->status === 'under_review', 409, 'Comprobante en revisión.');
                $payment = $checkout->report($payment, $request->user());
                $path = $file->storeAs('memberships/receipts/'.$payment->reference, (string) Str::uuid().'.'.$file->extension(), ['disk' => 'minio-media', 'visibility' => 'private']);
                abort_unless($path, 503, 'No se pudo guardar el comprobante.');
                $version = (string) Str::uuid();
                $payment->forceFill(['declared_reference' => null, 'paid_date' => null, 'paid_time' => null, 'origin_bank' => null, 'payer_name' => null,
                    'receipt_path' => $path, 'receipt_disk' => 'minio-media', 'receipt_sha256' => hash_file('sha256', $file->getRealPath()), 'receipt_mime' => $file->getMimeType(),
                    'status' => 'under_review', 'submitted_at' => now(), 'review_note' => null, 'reviewed_by' => null, 'reviewed_at' => null,
                    'extraction_version' => $version, 'extraction_status' => 'pending', 'extraction_json' => null, 'extraction_error' => null,
                    'extraction_attempts' => 0, 'extraction_claimed_at' => null, 'extraction_processed_at' => null])->save();
                ExtractMembershipReceipt::dispatch($payment->id, $version);
                $checkout->audit($payment, $request->user(), 'membership_bank_submitted');
            });
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('minio-media')->delete($path);
            }
            throw $e;
        }

        return redirect('/membresia/checkout');
    }

    public function index(Request $request, MembershipBankCheckout $checkout)
    {
        $data = $request->validate(['q'=>['nullable','string','max:120'], 'estado'=>['nullable','in:confirmados,pendientes,sin-identificar,revision'], 'pago'=>['nullable','integer','min:1'], 'ingreso'=>['nullable','integer','min:1'], 'vista'=>['nullable','in:ajustes']]);
        $statusLabels = ['approved'=>'Confirmado','awaiting_payment'=>'Pendiente de pago','PAYMENT_REPORTED'=>'Esperando confirmación','under_review'=>'En revisión','rejected'=>'Requiere corrección'];
        if (($data['vista'] ?? '') === 'ajustes') {
            return response()->view('membership-bank.settings', ['qrConfigured'=>app(MembershipBankQr::class)->ready(), 'recipient'=>app(MembershipBankQr::class)->recipient()])->header('Cache-Control','private, no-store');
        }
        if (isset($data['pago'])) {
            $p = MembershipBankPayment::with('user')->findOrFail($data['pago']);
            $review = in_array($p->status,['under_review','PAYMENT_REPORTED'],true) ? app(\App\Services\JakawiBankReconciliation::class)->paymentReview($p) : null;
            $linkedMovement = $p->bank_movement_id ? DB::table('membership_bank_movements')->find($p->bank_movement_id) : null;
            $decision = $p->bank_movement_id ? DB::table('jakawi_bank_reconciliations')->where('movement_id',$p->bank_movement_id)->first() : null;
            return response()->view('membership-bank.payment-detail',compact('p','review','linkedMovement','decision','statusLabels'))->header('Cache-Control','private, no-store');
        }
        $incomeQuery = DB::table('jakawi_bank_reconciliations as r')->join('membership_bank_movements as m','m.id','=','r.movement_id')->whereIn('r.status',['unidentified','review_required'])->select('m.*','r.status as reconciliation_status','r.reason','r.evidence');
        if (isset($data['ingreso'])) {
            $income = (clone $incomeQuery)->where('m.id',$data['ingreso'])->first();
            abort_unless($income,404);
            return response()->view('membership-bank.income-detail',compact('income'))->header('Cache-Control','private, no-store');
        }
        $filter = $data['estado'] ?? '';
        $query = trim($data['q'] ?? '');
        $counts = MembershipBankPayment::selectRaw('status, count(*) as total')->groupBy('status')->pluck('total','status');
        $incomeCounts = DB::table('jakawi_bank_reconciliations')->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total','status');
        $summary = ['confirmados'=>$counts['approved']??0, 'pendientes'=>($counts['awaiting_payment']??0)+($counts['PAYMENT_REPORTED']??0), 'sin-identificar'=>$incomeCounts['unidentified']??0, 'revision'=>($counts['under_review']??0)+($counts['rejected']??0)+($incomeCounts['review_required']??0)];
        $payments = MembershipBankPayment::when($filter === 'confirmados',fn($q)=>$q->where('status','approved'))
            ->when($filter === 'pendientes',fn($q)=>$q->whereIn('status',['awaiting_payment','PAYMENT_REPORTED']))
            ->when($filter === 'revision',fn($q)=>$q->whereIn('status',['under_review','rejected']))
            ->when($filter === 'sin-identificar',fn($q)=>$q->whereRaw('1=0'))
            ->when($query !== '', function ($builder) use ($query) {
                $builder->where(function ($q) use ($query) {
                    foreach (['reference','club_reference','buyer_name','buyer_email'] as $field) { $q->orWhere($field,'ilike','%'.$query.'%'); }
                    $q->orWhereHas('user',fn($u)=>$u->where('name','ilike','%'.$query.'%'));
                });
            })->with('user:id,name,email')->latest('id')->paginate(20)->withQueryString();
        $incomes = (clone $incomeQuery)->when($filter === 'sin-identificar',fn($q)=>$q->where('r.status','unidentified'))
            ->when($filter === 'revision',fn($q)=>$q->where('r.status','review_required'))
            ->when(!in_array($filter,['sin-identificar','revision'],true),fn($q)=>$q->whereRaw('1=0'))
            ->when($query !== '',fn($q)=>$q->where('m.reference','ilike','%'.$query.'%'))->orderByDesc('m.id')->paginate(20,['*'],'ingresos_page')->withQueryString();
        $listTitle = ['confirmados'=>'Pagos confirmados','pendientes'=>'Compras pendientes','sin-identificar'=>'Ingresos sin identificar','revision'=>'Casos que requieren revisión'][$filter] ?? 'Todos los pagos';
        return response()->view('membership-bank.admin',compact('payments','incomes','summary','filter','query','statusLabels','listTitle'))->header('Cache-Control','private, no-store');
    }

    public function import(Request $request, MembershipBankImport $import)
    {
        return app(BankStatementController::class)->preview($request, $import);
    }

    public function approve(Request $request, MembershipBankCheckout $checkout)
    {
        $data = $request->validate(['payment_id' => ['required', 'integer'], 'movement_id' => ['required', 'integer']]);
        $checkout->approve($data['payment_id'], $data['movement_id'], $request->user());

        return back()->with('status', 'Pago conciliado y membresía activada.');
    }

    public function batch(Request $request, MembershipBankCheckout $checkout)
    {
        $data = $request->validate(['payments' => ['required', 'array', 'min:1', 'max:100'], 'payments.*' => ['integer', 'distinct']]);
        DB::transaction(function () use ($data, $checkout, $request) {
            foreach (collect($data['payments'])->sort()->all() as $id) {
                $p = MembershipBankPayment::findOrFail($id);
                $match = $checkout->match($p);
                abort_unless($p->status === 'under_review' && $match['classification'] === 'strong_unique', 422, 'Seleccione únicamente coincidencias fuertes y únicas.');
                $checkout->approve($p->id, $match['candidates'][0]->id, $request->user(), true);
            }
        });

        return back()->with('status', 'Lote conciliado y membresías activadas.');
    }

    public function review(Request $request, MembershipBankPayment $payment, MembershipBankCheckout $checkout)
    {
        $data = $request->validate(['decision' => ['required', 'in:rejected,no_match'], 'note' => ['required', 'string', 'max:2000']]);
        DB::transaction(function () use ($payment, $data, $request, $checkout) {
            $p = MembershipBankPayment::lockForUpdate()->findOrFail($payment->id);
            abort_unless($p->status === 'under_review', 422);
            $p->update(['status' => $data['decision'] === 'rejected' ? 'rejected' : 'under_review', 'review_note' => $data['note'],
                'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
            $checkout->audit($p, $request->user(), 'membership_bank_'.$data['decision'], ['note' => $data['note']]);
        });

        return back()->with('status', 'Revisión registrada.');
    }

    public function receipt(Request $request, MembershipBankPayment $payment, MembershipBankCheckout $checkout)
    {
        abort_unless($request->user()->is_admin || $payment->user_id === $request->user()->id, 403);
        abort_unless($payment->receipt_path, 404);
        $checkout->audit($payment, $request->user(), 'membership_bank_receipt_viewed');

        return Storage::disk($payment->receipt_disk ?? 'membership-private')->download($payment->receipt_path, 'comprobante-'.$payment->reference.'.'.pathinfo($payment->receipt_path, PATHINFO_EXTENSION),
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Type' => $payment->receipt_mime]);
    }
}
