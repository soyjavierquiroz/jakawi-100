@if($metaBrowser)<script type="application/json" id="membership-meta-context">{!! json_encode($metaBrowser, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>@endif
@vite('resources/js/membership-checkout.ts')
<div class="pioneer-checkout pp-order"><div class="pp-columns"><div class="pp-offer"><header class="pp-intro"><p class="pp-label">JAKAWI · EDICIÓN PIONERO</p><h1>@if($payment->status === 'approved')¡BIENVENIDO A JAKAWI PIONERO!@else<span class="pp-title-full">¡ESTÁS A UN PASO DE SER JAKAWI PIONERO!</span><span class="pp-title-mobile">¡YA CASI ERES JAKAWI PIONERO!</span>@endif</h1><p>{{$payment->status === 'approved' ? 'Ya tienes tu membresía especial, tu insignia permanente y tu regalo digital a elección.' : 'Asegura hoy los beneficios especiales de quienes entran antes del lanzamiento oficial.'}}</p></header>
@include('membership-bank.pioneer-summary', ['pioneerAmount' => $payment->amount, 'pioneerTerms' => $payment->purchase_terms])
</div><section class="pp-payment" aria-label="Pago de membresía Pionero">
@if($payment->status === 'approved')<div class="pp-success" role="status"><span class="pp-success-icon" aria-hidden="true">✦</span><h2>¡BIENVENIDO A JAKAWI PIONERO!</h2><p>Ya tienes tu membresía especial, tu insignia permanente y tu regalo digital a elección.</p>
@if($ownsAccount)<a href="{{\App\Services\PioneerOffer::GIFT_URL}}" class="discovery-primary-action">ELEGIR MI PRODUCTO DIGITAL</a>
@else<form method="post" action="/membresia/checkout/{{$payment->id}}/acceso">@csrf<button class="discovery-primary-action">ELEGIR MI PRODUCTO DIGITAL</button></form><p class="payment-small">Enviamos tu acceso al correo de la compra. Abre ese enlace para entrar a tu cuenta y elegir tu regalo.</p><a href="/membresia/checkout/login?orden={{$payment->reference}}" class="payment-text-link">Ya tengo acceso · Ingresar y elegir mi producto</a>@endif
</div>
@else
<p class="pp-pay-callout">COMPLETA TU PAGO Y ASEGURA TU CONDICIÓN PIONERO</p>
@include('membership-bank.gateway')
<p class="pp-mobile-presale">Esta es una oferta especial para quienes ingresan antes del lanzamiento oficial de JAKAWI.</p>
@endif
<div class="pp-owner"><strong>{{$buyer->name}}</strong> · {{$buyer->email}}<br>Referencia JKM-{{str_pad((string)$payment->id, 6, '0', STR_PAD_LEFT)}}</div>
</section></div><p class="pp-disclosure">Los programas comerciales operarán cuando estén oficialmente habilitados y bajo sus condiciones. El regalo se elige después de la compra desde Mi JAKAWI.</p></div>
@include('membership-bank.pioneer-style')
