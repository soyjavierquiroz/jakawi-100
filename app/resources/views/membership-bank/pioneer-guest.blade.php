<div class="pioneer-checkout"><div class="pp-columns"><div class="pp-offer"><header class="pp-intro"><h1>¡Ya casi eres Pionero!</h1></header>
@include('membership-bank.pioneer-summary', ['pioneerAmount' => $offer['amount'], 'pioneerTerms' => $offer])
</div><section class="pp-payment"><h2>Completa tu compra Pionero</h2><p class="pp-form-note">Ingresa tus datos para generar tu QR exclusivo de pago.</p>
@if($pendingManual)<p class="payment-notice">Tu orden anterior conserva sus condiciones originales.</p><a class="discovery-primary-action" href="{{$pendingManual->origin === 'COM' ? route('membership.checkout.historical', $pendingManual->reference, false) : 'https://jakawi.club/activar'}}">CONSULTAR MI ORDEN ANTERIOR</a>
@elseif(!$offer['enabled'])<p class="payment-notice">La oferta Pionero está cerrada.</p><a href="/membresia/checkout?oferta=standard">Consultar membresía estándar</a>
@elseif(!$automaticReady)<p class="payment-notice" role="status">El pago automático no está disponible en este momento. Vuelve a intentarlo en unos minutos.</p>
@else
<form method="post" action="/membresia/checkout" class="pp-form">@csrf<input type="hidden" name="offer" value="pioneer">
@if($buyer)<p>Tu membresía será para <strong>{{$buyer->name}}</strong><br>{{$buyer->email}}</p>
@else<label>Nombre<input name="name" autocomplete="name" required maxlength="120" value="{{old('name')}}"></label><label>Correo electrónico<input name="email" type="email" autocomplete="email" required maxlength="254" value="{{old('email')}}"></label><p class="payment-small">Si ya tienes JAKAWI, usa el correo de tu cuenta.</p>@endif
<button class="discovery-primary-action">GENERAR MI QR DE PAGO</button><p class="payment-small">Pago seguro con CobraFácil · Confirmación automática · Sin comprobantes</p></form>
@if(!$buyer)<a href="/membresia/checkout/login?oferta=pioneer" class="payment-text-link">Ya tengo cuenta · Ingresar</a>@endif
@endif
</section></div></div>
@include('membership-bank.pioneer-style')
<script>document.querySelector('.pp-form')?.addEventListener('submit',function(){this.querySelector('button').disabled=true;});</script>
