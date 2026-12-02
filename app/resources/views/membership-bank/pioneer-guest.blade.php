<div class="pioneer-checkout"><header class="pp-intro"><p class="pp-label">OFERTA ESPECIAL DE PRELANZAMIENTO</p><h1>¡ESTÁS A UN PASO DE SER JAKAWI PIONERO!</h1><p>Asegura hoy los beneficios especiales de quienes entran antes del lanzamiento oficial.</p></header><div class="pp-columns">
@include('membership-bank.pioneer-summary', ['pioneerAmount' => $offer['amount'], 'pioneerTerms' => $offer])
<section class="pp-payment"><h2>Completa tu compra Pionero</h2><p class="pp-form-note">Ingresa tus datos para generar tu QR exclusivo de pago.</p>
@if($pendingManual)<p class="payment-notice">Tu orden anterior conserva sus condiciones originales.</p><a class="discovery-primary-action" href="{{$pendingManual->origin === 'COM' ? route('membership.checkout.historical', $pendingManual->reference, false) : 'https://jakawi.club/activar'}}">CONSULTAR MI ORDEN ANTERIOR</a>
@elseif(!$offer['enabled'])<p class="payment-notice">La oferta Pionero está cerrada.</p><a href="/membresia/checkout?oferta=standard">Consultar membresía estándar</a>
@elseif(!$automaticReady)<p class="payment-notice" role="status">El pago automático no está disponible en este momento. Vuelve a intentarlo en unos minutos.</p>
@else
<form method="post" action="/membresia/checkout" class="pp-form">@csrf<input type="hidden" name="offer" value="pioneer">
@if($buyer)<p>Tu membresía será para <strong>{{$buyer->name}}</strong><br>{{$buyer->email}}</p>
@else<label>Nombre<input name="name" autocomplete="name" required maxlength="120" value="{{old('name')}}"></label><label>Correo electrónico<input name="email" type="email" autocomplete="email" required maxlength="254" value="{{old('email')}}"></label><p class="payment-small">Si ya tienes JAKAWI, usa el correo de tu cuenta. Te enviaremos el acceso después del pago.</p>@endif
<button class="discovery-primary-action">GENERAR MI QR DE PAGO</button><p class="payment-small">Bs {{number_format((float)$offer['amount'], (float)$offer['amount'] == (int)$offer['amount'] ? 0 : 2, ',', '.')}} · Pago único · Confirmación automática</p></form>
@if(!$buyer)<a href="/membresia/checkout/login?oferta=pioneer" class="payment-text-link">Ya tengo cuenta · Ingresar</a>@endif
@endif
</section></div><p class="pp-disclosure">El producto digital se elige posteriormente desde Mi JAKAWI. Los programas de comisiones estarán disponibles cuando sean oficialmente habilitados y sujetos a sus condiciones.</p></div>
@include('membership-bank.pioneer-style')
<script>document.querySelector('.pp-form')?.addEventListener('submit',function(){this.querySelector('button').disabled=true;});</script>
