<?php

namespace App\Http\Controllers;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Models\DigitalPayment;
use App\Services\DigitalCheckout;
use App\Services\DigitalCollection;
use App\Services\DigitalFiles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;

class AdminDigitalSalesController extends Controller
{
    public function settings(DigitalCollection $collection)
    {
        $v = $collection->settings();
        if ($v) {
            unset($v['qr_path'],$v['qr_sha256']);
        }

        return Inertia::render('admin/digital/settings', ['settings' => $v, 'ready' => $collection->current() !== null, 'sharedQrs'=>app(\App\Services\DigitalProductQr::class)->sharedAdminState()]);
    }

    public function saveSettings(Request $request, DigitalCollection $collection, DigitalFiles $files)
    {
        $data = $request->validate(['bank' => 'required|string|max:150', 'account' => 'required|string|max:100', 'holder' => 'required|string|max:200', 'currency' => 'required|in:BOB,USD', 'enabled' => 'required|boolean', 'variable_amount_qr' => 'prohibited', 'qr' => 'prohibited']);
        DB::transaction(function () use ($request, $data) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', [DigitalCollection::KEY]);
            $setting = AppSetting::where('key', DigitalCollection::KEY)->lockForUpdate()->first();
            $old = $setting?->value ?? [];
            $key = hash('sha256', mb_strtoupper(trim($data['bank'])).'|'.preg_replace('/[\s-]+/', '', mb_strtoupper($data['account'])));
            $sameAccount = collect(['bank','account','holder','currency'])->every(fn ($field) => ($old[$field] ?? null) === $data[$field]);
            $v = $data + ['version' => $sameAccount && ($old['account_key'] ?? null) === $key && filled($old['version'] ?? null) ? $old['version'] : (string) Str::uuid(), 'account_key' => $key];
            AppSetting::updateOrCreate(['key' => DigitalCollection::KEY], ['value' => $v]);
            AuditLog::create(['actor_user_id' => $request->user()->id, 'action' => 'digital_collection_configured', 'subject_type' => AppSetting::class, 'subject_id' => AppSetting::where('key', DigitalCollection::KEY)->value('id'), 'metadata' => ['version' => $v['version'], 'enabled' => $v['enabled']]]);
        });

        return back()->with('success', 'Configuración digital guardada.');
    }

    public function saveSharedQr(Request $request)
    {
        $request->validate([
            'public_qr'=>'nullable|image|mimes:png,jpg,jpeg|max:10240',
            'member_qr'=>'nullable|image|mimes:png,jpg,jpeg|max:10240',
            'reuse_confirmed'=>'accepted',
        ]);
        DB::transaction(function () use ($request) {
            AppSetting::where('key', DigitalCollection::KEY)->lockForUpdate()->first();
            $account = app(DigitalCollection::class)->current();
            if (! $account || $account['currency'] !== 'BOB') {
                throw \Illuminate\Validation\ValidationException::withMessages(['public_qr'=>'Autoriza primero la cuenta receptora en BOB.', 'member_qr'=>'Autoriza primero la cuenta receptora en BOB.']);
            }
            $service = app(\App\Services\DigitalProductQr::class);
            $saved = collect($service->sharedAdminState())->keyBy('tier');
            $errors = [];
            foreach (['public'=>'49.00', 'member'=>'29.00'] as $tier=>$amount) {
                if (! $request->hasFile($tier.'_qr') && ! ($saved[$tier]['current'] ?? false)) $errors[$tier.'_qr'] = 'Sube el QR reutilizable de Bs '.(int)$amount.'.';
            }
            if ($errors) throw \Illuminate\Validation\ValidationException::withMessages($errors);
            if ($request->hasFile('public_qr') && $request->hasFile('member_qr')
                && hash_file('sha256',$request->file('public_qr')->getRealPath()) === hash_file('sha256',$request->file('member_qr')->getRealPath())) {
                throw \Illuminate\Validation\ValidationException::withMessages(['member_qr'=>'Los importes son distintos. Sube el QR bancario de Bs 29.']);
            }
            // Validate both before writing either image to private storage.
            foreach (['public'=>'49.00', 'member'=>'29.00'] as $tier=>$amount) {
                if (! $request->hasFile($tier.'_qr')) continue;
                try {
                    $service->validateSave(new \App\Models\DigitalProduct(['currency'=>'BOB','public_price'=>$amount]), 'public', $request->file($tier.'_qr'), true);
                } catch (\Illuminate\Validation\ValidationException $e) {
                    throw \Illuminate\Validation\ValidationException::withMessages([$tier.'_qr'=>implode(' ', $e->validator->errors()->all())]);
                }
            }
            foreach (['public'=>'49.00', 'member'=>'29.00'] as $tier=>$amount) {
                if (! $request->hasFile($tier.'_qr')) continue;
                try {
                    $service->saveShared(['amount'=>$amount, 'currency'=>'BOB'], $request->file($tier.'_qr'), $request->user()->id);
                } catch (\Illuminate\Validation\ValidationException $e) {
                    throw \Illuminate\Validation\ValidationException::withMessages([$tier.'_qr'=>implode(' ', $e->validator->errors()->all())]);
                }
            }
        });
        return back()->with('success', 'QR compartidos guardados.')->with('shared_qr_saved', true);
    }

    public function sharedQrFile(\App\Models\AppSetting $setting, string $kind, DigitalFiles $files)
    {
        abort_unless(str_starts_with($setting->key, \App\Services\DigitalProductQr::SHARED_PREFIX), 404);
        $path = $setting->value[$kind === 'qr' ? 'qr_path' : 'evidence_path'] ?? null;
        abort_unless($path, 404);
        if ($kind === 'statement' && $payment->statement_disk === 'membership-private') return \Illuminate\Support\Facades\Storage::disk('membership-private')->download($path, 'extracto.pdf', ['Cache-Control'=>'private, no-store']);
        return $files->response($path, basename($path), false);
    }

    public function disableSharedQr(Request $request, \App\Models\AppSetting $setting)
    {
        abort_unless(str_starts_with($setting->key, \App\Services\DigitalProductQr::SHARED_PREFIX), 404);
        DB::transaction(function () use ($setting, $request) {
            AppSetting::where('key', DigitalCollection::KEY)->lockForUpdate()->first();
            $setting = AppSetting::whereKey($setting->id)->lockForUpdate()->firstOrFail();
            $value=$setting->value; $value['enabled']=false; $setting->update(['value'=>$value]);
            AuditLog::create(['actor_user_id'=>$request->user()->id,'action'=>'digital_shared_qr_disabled','subject_type'=>AppSetting::class,'subject_id'=>$setting->id,'metadata'=>[]]);
        });
        return back()->with('success', 'QR compartido desactivado. Órdenes y evidencias conservadas.');
    }

    public function index(Request $request)
    {
        $data = $request->validate(['q' => 'nullable|string|max:100', 'status' => 'nullable|in:pending,confirmed,refunded,expired']);
        $q = DigitalOrder::with(['user:id,name,email', 'access'])->latest('id');
        if ($data['status'] ?? null) {
            $q->where('status', $data['status']);
        }
        if ($data['q'] ?? null) {
            $search = '%'.addcslashes($data['q'], '\\%_').'%';
            $q->where(function ($query) use ($search, $data) {
                $query->whereRaw('reference::text ILIKE ?', [$search])->orWhere('product_name', 'ilike', $search)
                    ->orWhere('buyer_email', 'ilike', $search)->orWhere('buyer_name', 'ilike', $search);
                if (preg_match('/^JK-([0-9]{1,18})$/iD', trim($data['q']), $match)) $query->orWhere('id', (int) $match[1]);
            });
        }
        $confirmed = DigitalPayment::whereIn('status', ['confirmed', 'refunded'])->selectRaw('currency,sum(received_amount) as gross,sum(COALESCE(refund_amount,0)) as refunds')->groupBy('currency')->get();

        return Inertia::render('admin/digital/orders', ['orders' => $q->paginate(25)->withQueryString()->through(function ($order) { $order->setAttribute('buyer', $order->user?->only('name','email') ?? ['name'=>$order->buyer_name,'email'=>$order->buyer_email]); return $order; }), 'totals' => $confirmed]);
    }

    public function show(DigitalOrder $order)
    {
        return Inertia::render('admin/digital/order', ['order' => $order->toArray() + ['collection' => array_intersect_key($order->collection_snapshot, array_flip(['bank', 'account', 'holder', 'currency', 'account_key', 'qr_tier', 'shared_key'])), 'buyer' => $order->user?->only('name', 'email') ?? ['name'=>$order->buyer_name, 'email'=>$order->buyer_email], 'payments' => $order->payments()->orderByDesc('id')->get()->each(fn ($p) => $p->setAttribute('statement_available',filled($p->statement_path)))->makeVisible(['validation_result','reconciliation_evidence']), 'access' => $order->access], 'gatewayPayments'=>\App\Models\GatewayPayment::where('digital_order_id',$order->id)->latest('id')->get(), 'audit' => AuditLog::where('subject_type', DigitalOrder::class)->where('subject_id', $order->id)->latest('id')->get(['id', 'action', 'metadata', 'created_at'])]);
    }

    public function file(DigitalPayment $payment, string $kind, DigitalFiles $files)
    {
        abort_unless(in_array($kind, ['receipt', 'statement']), 404);
        $path = $payment->{$kind.'_path'};
        abort_unless($path, 404);

        if ($kind === 'statement' && $payment->statement_disk === 'membership-private') return \Illuminate\Support\Facades\Storage::disk('membership-private')->download($path, 'extracto.pdf', ['Cache-Control'=>'private, no-store']);
        return $files->response($path, $kind.'.'.pathinfo($path, PATHINFO_EXTENSION));
    }

    public function confirm(Request $request, DigitalPayment $payment, DigitalCheckout $checkout)
    {
        $data = $request->validate(['bank_reference' => 'required|string|max:150|regex:/^[A-Za-z0-9][A-Za-z0-9._-]{3,149}$/', 'bank_date' => 'required|date_format:Y-m-d|before_or_equal:today', 'received_amount' => 'required|decimal:0,2|gt:0', 'currency' => 'required|in:BOB,USD', 'account_key' => 'required|string|size:64', 'bank_verified' => 'accepted', 'statement' => 'required|file|mimes:pdf|max:25600']);
        $data['statement'] = $request->file('statement');
        $checkout->confirm($payment, $request->user(), $data);

        return back()->with('success', 'Pago confirmado; consulta el estado de entrega.');
    }

    public function reject(Request $request, DigitalPayment $payment, DigitalCheckout $checkout)
    {
        $data = $request->validate(['reason' => 'required|string|max:3000']);
        $checkout->reject($payment, $request->user(), $data['reason']);

        return back();
    }

    public function retry(Request $request, DigitalAccessGrant $access, DigitalCheckout $checkout)
    {
        $checkout->deliver($access, $request->user());

        return back();
    }

    public function dispute(Request $request, DigitalPayment $payment)
    {
        $data = $request->validate(['import_id'=>'required|integer|exists:membership_bank_imports,id','reason'=>'required|string|max:3000','complete_statement'=>'accepted']);
        app(\App\Services\DigitalPaymentVerification::class)->dispute($payment, $request->user(), $data['import_id'], $data['reason'], true);
        return back()->with('success','Incidencia bancaria registrada; solo el acceso de este pedido está restringido.');
    }

    public function retryValidation(Request $request, DigitalPayment $payment)
    {
        DB::transaction(function () use ($payment) {
            $payment = DigitalPayment::lockForUpdate()->findOrFail($payment->id);
            abort_unless($payment->status === 'under_review' && $payment->validation_status === 'review_required',422);
            $version = (string) \Illuminate\Support\Str::uuid();
            $payment->update(['validation_version'=>$version,'validation_status'=>'queued','validation_attempts'=>0,'validation_claimed_at'=>null]);
            \App\Jobs\ValidateDigitalReceipt::dispatch($payment->id,$version);
        });
        return back();
    }

    public function refund(Request $request, DigitalOrder $order, DigitalCheckout $checkout)
    {
        $data = $request->validate(['reference' => 'required|string|max:150', 'reason' => 'required|string|max:3000', 'refund_completed' => 'accepted']);
        $checkout->refund($order, $request->user(), $data['reference'], $data['reason']);

        return back()->with('success', 'Devolución registrada; acceso revocado.');
    }

    public function incident(Request $request, DigitalOrder $order, DigitalCheckout $checkout)
    {
        $data = $request->validate(['reason' => 'required|string|max:3000']);
        $checkout->audit($request->user(),'digital_incident_recorded',$order,['reason' => $data['reason']]);

        return back();
    }
}
