<div class="pc-gateway" aria-live="polite">
<div class="pc-pay-heading"><span class="pc-step">01</span><div><h2>{{!empty($leanPioneer) ? 'PAGA CON QR COBRAFÁCIL' : 'Paga con QR CobraFácil'}}</h2><p>{{!empty($leanPioneer) ? '' : 'Importe único y definitivo: '}}Bs {{number_format((float)$payment->amount, 2, ',', '.')}}</p></div></div>
@if($gateway['qr'])
<figure class="payment-qr"><img src="{{$gateway['qr']}}" alt="QR dinámico CobraFácil exclusivo de tu orden" width="280" height="280"></figure>
<div class="pc-collection"><strong>{{$gateway['collection']['bank'] ?? 'CobraFácil'}}</strong>@if(!empty($gateway['collection']['holder']))<span>{{$gateway['collection']['holder']}}</span>@endif</div>
<a href="{{$gateway['qr']}}" download="jakawi-membresia.png" class="discovery-secondary-action payment-download">GUARDAR QR</a>
<p class="pc-expiry">@if(!empty($leanPioneer))QR válido hasta las <time datetime="{{\Carbon\Carbon::parse($gateway['expires_at'])->toIso8601String()}}" title="{{\Carbon\Carbon::parse($gateway['expires_at'])->timezone('America/La_Paz')->format('d/m/Y H:i')}} · Bolivia">{{\Carbon\Carbon::parse($gateway['expires_at'])->timezone('America/La_Paz')->format('H:i')}}</time>@else Válido hasta el {{\Carbon\Carbon::parse($gateway['expires_at'])->timezone('America/La_Paz')->format('d/m/Y H:i')}} · Bolivia @endif</p>
@endif
<div class="pc-status"><span class="pc-status-dot" aria-hidden="true"></span><h3 id="gateway-title">{{ match($gateway['status']) { 'PENDING' => 'Esperando tu pago', 'EXPIRED' => 'El QR venció. Genera uno nuevo.', 'CANCELLED' => 'Este cobro fue cancelado', 'failed' => 'No pudimos generar tu QR. Reintenta.', default => 'Estamos preparando tu QR' } }}</h3><p id="gateway-pending" @if($gateway['status'] !== 'PENDING') hidden @endif>@if(empty($leanPioneer))Al confirmarse, esta página se actualizará automáticamente.@endif</p></div>
<div id="gateway-recovery" @if($gateway['qr']) hidden @endif>
@if(in_array($gateway['status'],['uncertain','creating']))<p class="payment-small">Estamos comprobando el QR anterior para evitar un segundo cobro.</p>@endif
<form method="post" action="/membresia/checkout/{{$payment->id}}/pago">@csrf<input type="hidden" name="action" value="generate"><button class="discovery-primary-action">{{$gateway['status'] === 'EXPIRED' ? 'GENERAR NUEVO QR' : 'REINTENTAR · GENERAR QR'}}</button></form>
</div>
<button type="button" id="gateway-check" hidden>Verificar ahora</button>
<div id="gateway-error" role="alert" @if(!$gateway['error']) hidden @endif><p class="payment-small">No pudimos actualizar el estado. Volveremos a comprobarlo automáticamente.</p></div>
<p class="pc-mobile-trust">{{!empty($leanPioneer) ? 'Pago seguro con CobraFácil · Confirmación automática · Sin comprobantes' : '✓ Confirmación automática · Sin comprobantes'}}</p>
</div>
<script type="application/json" id="gateway-status-context">{!! json_encode(['gateway'=>$gateway,'endpoint'=>'/membresia/checkout/'.$payment->id.'/pago'], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>
