@extends('membership-bank.customer-layout')
@section('title','Activa tu membresía JAKAWI CLUB')
@section('content')
@if(app(\App\Services\PioneerOffer::class)->isPioneer($offer))
@include('membership-bank.pioneer-guest')
@else
<div class="premium-checkout"><header class="pc-intro"><p class="discovery-eyebrow text-brand">MEMBRESÍA ANUAL JAKAWI CLUB</p><h1>Tu próximo año puede darte más.</h1><p>Precios de miembro, beneficios y nuevos planes por descubrir.</p></header><div class="pc-columns">
<section class="pc-summary pc-guest-summary"><div class="pc-member-card"><div class="pc-card-top"><strong>JAKAWI CLUB</strong><span>ANUAL</span></div><p>MEMBRESÍA ANUAL JAKAWI CLUB</p><h2>12 meses de beneficios</h2><div class="pc-total"><span>Un solo pago · BOB</span><strong>Bs {{number_format((float)$offer['amount'], 2, ',', '.')}}</strong></div><p class="pc-annual-note">Un solo pago. 12 meses de membresía.</p></div><ul class="pc-guest-value"><li>Precios especiales en productos digitales seleccionados</li><li>Beneficios de partners según sus condiciones</li><li>Experiencias con acceso para miembros</li></ul><div class="pc-trust"><span aria-hidden="true">✓</span><div><strong>Una cuenta. Todo JAKAWI.</strong><p>Tu cuenta gratuita y tus compras se conservan.</p></div></div></section>
<section class="pc-payment"><p class="discovery-eyebrow text-brand">EMPIEZA AQUÍ</p><h2 class="pc-form-title">Casi es tuya.</h2><p class="pc-form-note">Solo necesitamos los datos de quien disfrutará la membresía.</p>
@if($pendingManual)
<div class="payment-notice"><h2>Tienes una orden anterior</h2><p>Tu orden de pago manual se conserva con sus condiciones originales. Consúltala antes de iniciar otra compra.</p></div>
<a class="discovery-primary-action" href="{{$pendingManual->origin === 'COM' ? route('membership.checkout.historical', $pendingManual->reference, false) : 'https://jakawi.club/activar'}}">CONSULTAR MI ORDEN ANTERIOR</a>
@elseif(!$automaticReady)
<p class="payment-notice" role="status">El pago automático no está disponible en este momento. Vuelve a intentarlo en unos minutos.</p>
@else
<form method="post" action="/membresia/checkout" class="pc-guest-form payment-guest-form">@csrf<input type="hidden" name="offer" value="standard">
@if($buyer)
<div><p class="payment-small">Tu membresía será para</p><p><strong>{{$buyer->name}}</strong><br>{{$buyer->email}}</p></div>
@else
<label>Nombre<input name="name" autocomplete="name" required maxlength="120" value="{{old('name')}}"></label>
<label>Correo electrónico<input name="email" type="email" autocomplete="email" required maxlength="254" value="{{old('email')}}"></label>
<p class="payment-small">Si ya tienes JAKAWI, usa el correo de tu cuenta. Después del pago te enviaremos el acceso, sin repetir tus datos.</p>
@endif
<button class="discovery-primary-action">GENERAR ORDEN DE PAGO</button>
<p class="payment-small">Recibirás un QR exclusivo de CobraFácil. Tu membresía se activará automáticamente al confirmar el pago.</p>
</form>
@if(!$buyer)<a href="/membresia/checkout/login?oferta=standard" class="payment-text-link">Ya tengo cuenta · Ingresar</a>@endif
@endif
</section></div></div>
@include('membership-bank.premium-style')
<script>document.querySelector('.payment-guest-form')?.addEventListener('submit',function(){this.querySelector('button').disabled=true;});</script>
@endif
@endsection
