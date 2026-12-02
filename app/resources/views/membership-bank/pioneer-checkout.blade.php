@if($metaBrowser)<script type="application/json" id="membership-meta-context">{!! json_encode($metaBrowser, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>@endif
@vite('resources/js/membership-checkout.ts')
<div class="pioneer-checkout pp-order"><div class="pp-columns"><div class="pp-offer"><header class="pp-intro"><h1>{{$payment->status === 'approved' ? '¡Bienvenido a JAKAWI PIONERO!' : '¡Ya casi eres Pionero!'}}</h1></header>
@include('membership-bank.pioneer-summary', ['pioneerAmount' => $payment->amount, 'pioneerTerms' => $payment->purchase_terms])
</div><section class="pp-payment" aria-label="Pago de membresía Pionero">
@if($payment->status === 'approved')<div class="pp-success" role="status"><p>Tu membresía está activa. Elige tu regalo digital cuando quieras.</p>
@if($ownsAccount)<a href="{{\App\Services\PioneerOffer::GIFT_URL}}" class="discovery-primary-action">ELEGIR MI REGALO DIGITAL</a>
@else<form method="post" action="/membresia/checkout/{{$payment->id}}/acceso">@csrf<button class="discovery-primary-action">ELEGIR MI REGALO DIGITAL</button></form><p class="payment-small">Enviamos tu acceso al correo de la compra. Abre ese enlace para entrar a tu cuenta y elegir tu regalo.</p><a href="/membresia/checkout/login?orden={{$payment->reference}}" class="payment-text-link">Ya tengo acceso · Ingresar y elegir mi producto</a>@endif
</div>
@else
@include('membership-bank.gateway', ['leanPioneer' => true])
@endif
<div class="pp-owner"><span>{{$buyer->name}}</span><span>{{$buyer->email}}</span><span>JKM-{{str_pad((string)$payment->id, 6, '0', STR_PAD_LEFT)}}</span></div>
</section></div></div>
@include('membership-bank.pioneer-style')
