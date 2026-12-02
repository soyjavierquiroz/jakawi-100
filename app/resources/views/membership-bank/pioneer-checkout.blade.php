@if($metaBrowser)<script type="application/json" id="membership-meta-context">{!! json_encode($metaBrowser, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>@endif
@vite('resources/js/membership-checkout.ts')
<div class="pioneer-checkout"><header class="pp-intro"><p class="pp-label">JAKAWI · EDICIÓN PIONERO</p><h1>{{$payment->status === 'approved' ? '¡BIENVENIDO A JAKAWI PIONERO!' : '¡ESTÁS A UN PASO DE SER JAKAWI PIONERO!'}}</h1><p>{{$payment->status === 'approved' ? 'Tu membresía está activa. Tu regalo digital ya te está esperando.' : 'Asegura tu membresía especial y todos tus beneficios Pionero.'}}</p></header><div class="pp-columns">
@include('membership-bank.pioneer-summary', ['pioneerAmount' => $payment->amount])
<section class="pp-payment" aria-label="Pago de membresía Pionero">
@if($payment->status === 'approved')<div class="pp-success" role="status"><span class="pp-success-icon" aria-hidden="true">✦</span><h2>Ya eres JAKAWI Pionero.</h2><p>Tu membresía está activa.</p><p>Tu regalo digital ya te está esperando.</p>
@if($ownsAccount)<a href="{{\App\Services\PioneerOffer::GIFT_URL}}" class="discovery-primary-action">ELEGIR MI PRODUCTO DIGITAL</a>
@else<form method="post" action="/membresia/checkout/{{$payment->id}}/acceso">@csrf<button class="discovery-primary-action">ELEGIR MI PRODUCTO DIGITAL</button></form><p class="payment-small">Enviamos tu acceso al correo de la compra. Abre ese enlace para entrar a tu cuenta y elegir tu regalo.</p><a href="/membresia/checkout/login?orden={{$payment->reference}}" class="payment-text-link">Ya tengo acceso · Ingresar y elegir mi producto</a>@endif
</div>
@else
@include('membership-bank.gateway')
@endif
<div class="pp-owner"><strong>{{$buyer->name}}</strong> · {{$buyer->email}}<br>Referencia JKM-{{str_pad((string)$payment->id, 6, '0', STR_PAD_LEFT)}}</div>
</section></div><p class="pp-disclosure">El producto digital se elige posteriormente desde Mi JAKAWI. Los programas de comisiones estarán disponibles cuando sean oficialmente habilitados y sujetos a sus condiciones.</p></div>
@include('membership-bank.pioneer-style')
