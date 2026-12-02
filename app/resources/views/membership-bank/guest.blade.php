@extends('membership-bank.customer-layout')
@section('title','Membresía anual JAKAWI CLUB')
@section('content')
<section class="payment-card membership-purchase" aria-labelledby="membership-title">
<p class="discovery-eyebrow text-brand">MEMBRESÍA ANUAL JAKAWI CLUB</p>
<h1 id="membership-title">12 meses de beneficios</h1>
<div class="payment-price">Bs {{$offer['amount']}} <span>BOB / año</span></div>
@if($pendingManual)
<div class="payment-notice"><h2>Tienes una orden anterior</h2><p>Tu orden de pago manual se conserva con sus condiciones originales. Consúltala antes de iniciar otra compra.</p></div>
<a class="discovery-primary-action" href="{{$pendingManual->origin === 'COM' ? route('membership.checkout.historical', $pendingManual->reference, false) : 'https://jakawi.club/activar'}}">CONSULTAR MI ORDEN ANTERIOR</a>
@elseif(!$automaticReady)
<p class="payment-notice" role="status">El pago automático no está disponible en este momento. Vuelve a intentarlo en unos minutos.</p>
@else
<form method="post" action="/membresia/checkout" class="payment-guest-form">@csrf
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
@if(!$buyer)<a href="/membresia/checkout/login" class="payment-text-link">Ya tengo cuenta · Ingresar</a>@endif
@endif
</section>
<style>.membership-checkout .payment-main{max-width:42rem;padding-top:24px;padding-bottom:32px}.membership-purchase h1{font-size:clamp(1.6rem,4vw,2.1rem);line-height:1.2;margin-top:10px}.membership-purchase .payment-price{margin:16px 0 24px}.payment-guest-form{display:grid;gap:16px}.payment-guest-form label{display:grid;gap:6px;font-weight:600}.payment-guest-form input{width:100%;min-height:3rem;border:1px solid var(--border);border-radius:.75rem;padding:.75rem 1rem;background:var(--background);color:var(--foreground);font:inherit}.payment-guest-form button,.membership-purchase>.discovery-primary-action{width:100%}.membership-purchase .payment-text-link{display:inline-block;margin-top:16px}</style>
<script>document.querySelector('.payment-guest-form')?.addEventListener('submit',function(){this.querySelector('button').disabled=true;});</script>
@endsection
