<div class="payment-state" aria-live="polite">
<h2>{{ $gateway['qr'] ? '¡Tu orden está lista!' : 'Confirma tu orden de membresía' }}</h2>
<p>Membresía JAKAWI · {{$payment->purchase_terms['duration_days'] ?? config('jakawi.membership.duration_days')}} días</p>
<p class="payment-price">Bs {{$payment->amount}} <span>BOB</span></p>
<p class="discovery-eyebrow text-brand">PASO 1 — PAGA CON ESTE QR</p>
@if($gateway['qr'])
<figure class="payment-qr"><img src="{{$gateway['qr']}}" alt="QR exclusivo de tu orden de membresía" width="340" height="340"><figcaption>CobraFácil · Banco Económico · QR exclusivo de tu orden.</figcaption></figure>
<a href="{{$gateway['qr']}}" download="jakawi-membresia.png" class="discovery-secondary-action payment-download">GUARDAR QR</a>
<p class="payment-small">Vigente hasta {{\Carbon\Carbon::parse($gateway['expires_at'])->timezone('America/La_Paz')->format('H:i')}}.</p>
@else
@if($gateway['status']==='EXPIRED')<p>El QR venció. Puedes generar uno nuevo para esta orden.</p>@endif
@if(in_array($gateway['status'],['uncertain','creating']))<p>Estamos comprobando el QR anterior para evitar un segundo cobro.</p>@endif
<form method="post" action="/membresia/checkout/{{$payment->id}}/pago">@csrf<input type="hidden" name="action" value="generate"><button class="discovery-primary-action">{{$gateway['status'] ? 'REINTENTAR · GENERAR QR' : 'GENERAR ORDEN DE PAGO'}}</button></form>
@endif
<div class="payment-notice"><p class="discovery-eyebrow text-brand">PASO 2 — ESTAMOS CONFIRMANDO TU PAGO</p><span aria-hidden="true" class="payment-state-icon">◷</span><p>Cuando tu banco confirme el pago, continuaremos automáticamente.</p></div>
<p class="discovery-eyebrow text-brand">PASO 3 — TU MEMBRESÍA DISPONIBLE</p><p>Encontrarás tus beneficios en Mi JAKAWI.</p>
@if($gateway['error'])<p role="status">{{$gateway['error']}}</p>@endif
<form method="post" action="/membresia/checkout/{{$payment->id}}/pago">@csrf<input type="hidden" name="action" value="manual"><button class="payment-text-link">OTRA FORMA DE PAGO</button></form>
</div>
<script>
(() => {
 const expected = @json($gateway), endpoint = @json('/membresia/checkout/'.$payment->id.'/pago');
 let pending = false;
 setInterval(async () => {
   if (document.hidden || pending) return;
   pending = true;
   try { const r = await fetch(endpoint,{headers:{Accept:'application/json'},cache:'no-store'}); if(r.ok){const d=await r.json();if(d.paid || JSON.stringify(d.gateway)!==JSON.stringify(expected)) location.reload();} } catch {} finally { pending=false; }
 },6000);
 document.querySelectorAll('form').forEach(form => form.addEventListener('submit',()=>{form.querySelectorAll('button').forEach(b=>b.disabled=true);}));
})();
</script>
