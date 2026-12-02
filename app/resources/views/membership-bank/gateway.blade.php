<div class="payment-state" aria-live="polite">
<h2 id="gateway-title">{{ match($gateway['status']) { 'PENDING' => 'Esperando tu pago', 'EXPIRED' => 'El QR venció', 'CANCELLED' => 'Este cobro fue cancelado', default => 'Confirma tu orden de membresía' } }}</h2>
<p id="gateway-pending" @if($gateway['status'] !== 'PENDING') hidden @endif>Todavía no registramos un pago para esta orden</p>
<p>Membresía JAKAWI · @if(($payment->purchase_terms['duration_months'] ?? null) === 12)12 meses calendario@else{{$payment->purchase_terms['duration_days'] ?? config('jakawi.membership.duration_days')}} días@endif</p>
<p class="payment-price">Bs {{$payment->amount}} <span>BOB</span></p>
<p class="discovery-eyebrow text-brand">PASO 1 — PAGA CON ESTE QR</p>
@if($gateway['qr'])
<figure class="payment-qr"><img src="{{$gateway['qr']}}" alt="QR exclusivo de tu orden de membresía" width="340" height="340"><figcaption>CobraFácil · Banco Económico · QR exclusivo de tu orden.</figcaption></figure>
<a href="{{$gateway['qr']}}" download="jakawi-membresia.png" class="discovery-secondary-action payment-download">GUARDAR QR</a>
<p class="payment-small">Vigente hasta {{\Carbon\Carbon::parse($gateway['expires_at'])->timezone('America/La_Paz')->format('H:i')}}.</p>
@endif
<div id="gateway-recovery" @if($gateway['qr']) hidden @endif>
@if($gateway['status']==='EXPIRED')<p>El QR venció. Puedes generar uno nuevo para esta orden.</p>@endif
@if(in_array($gateway['status'],['uncertain','creating']))<p>Estamos comprobando el QR anterior para evitar un segundo cobro.</p>@endif
<form method="post" action="/membresia/checkout/{{$payment->id}}/pago">@csrf<input type="hidden" name="action" value="generate"><button class="discovery-primary-action">{{$gateway['status'] === 'EXPIRED' ? 'GENERAR NUEVO QR' : 'REINTENTAR · GENERAR QR'}}</button></form>
</div>
<button type="button" id="gateway-check" class="payment-text-link" @if(in_array($gateway['status'], ['PAID','EXPIRED','CANCELLED'])) hidden @endif>Verificar ahora</button>
<div class="payment-notice"><p class="discovery-eyebrow text-brand">PASO 2 — ESTAMOS CONFIRMANDO TU PAGO</p><span aria-hidden="true" class="payment-state-icon">◷</span><p>Cuando tu banco confirme el pago, continuaremos automáticamente.</p></div>
<p class="discovery-eyebrow text-brand">PASO 3 — TU MEMBRESÍA DISPONIBLE</p><p>Encontrarás tus beneficios en Mi JAKAWI.</p>
<div id="gateway-error" role="alert" @if(!$gateway['error']) hidden @endif><p>No pudimos comprobar el pago en este momento</p><p>No pudimos actualizar el estado. Volveremos a comprobarlo</p></div>
@if($payment->user_id)<form method="post" action="/membresia/checkout/{{$payment->id}}/pago">@csrf<input type="hidden" name="action" value="manual"><button class="payment-text-link">OTRA FORMA DE PAGO</button></form>@else<p class="payment-small">Si necesitas otra forma de pago, <a href="/membresia/checkout/login?orden={{$payment->reference}}" class="payment-text-link">ingresa con tu cuenta</a> o contacta con soporte. Conserva la referencia de tu orden.</p>@endif
</div>
<script type="application/json" id="gateway-status-context">{!! json_encode(['gateway'=>$gateway,'endpoint'=>'/membresia/checkout/'.$payment->id.'/pago'], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>
