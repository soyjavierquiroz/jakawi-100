<div class="payment-state" aria-live="polite">
<h2 id="gateway-title">{{ match($gateway['status']) { 'PENDING' => 'Esperando tu pago', 'EXPIRED' => 'El QR venció', 'CANCELLED' => 'Este cobro fue cancelado', default => 'Estamos preparando tu QR' } }}</h2>
<p id="gateway-pending" @if($gateway['status'] !== 'PENDING') hidden @endif>La confirmación es automática. Puedes mantener esta página abierta.</p>
@if($gateway['qr'])
<figure class="payment-qr"><img src="{{$gateway['qr']}}" alt="QR dinámico CobraFácil exclusivo de tu orden" width="280" height="280"><figcaption>CobraFácil · QR exclusivo de esta orden</figcaption></figure>
<p class="payment-small">Válido hasta el {{\Carbon\Carbon::parse($gateway['expires_at'])->timezone('America/La_Paz')->format('d/m/Y H:i')}} (hora de Bolivia).</p>
<a href="{{$gateway['qr']}}" download="jakawi-membresia.png" class="discovery-secondary-action payment-download">GUARDAR QR</a>
@endif
<div id="gateway-recovery" @if($gateway['qr']) hidden @endif>
@if(in_array($gateway['status'],['uncertain','creating']))<p>Estamos comprobando el QR anterior para evitar un segundo cobro.</p>@endif
<form method="post" action="/membresia/checkout/{{$payment->id}}/pago">@csrf<input type="hidden" name="action" value="generate"><button class="discovery-primary-action">{{$gateway['status'] === 'EXPIRED' ? 'GENERAR NUEVO QR' : 'REINTENTAR · GENERAR QR'}}</button></form>
</div>
<button type="button" id="gateway-check" hidden>Verificar ahora</button>
<p class="payment-small">Tu membresía se activará cuando CobraFácil confirme el pago.</p>
<div id="gateway-error" role="alert" @if(!$gateway['error']) hidden @endif><p>No pudimos actualizar el estado. Volveremos a comprobarlo automáticamente.</p></div>
</div>
<script type="application/json" id="gateway-status-context">{!! json_encode(['gateway'=>$gateway,'endpoint'=>'/membresia/checkout/'.$payment->id.'/pago'], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>
