@extends('membership-bank.customer-layout')
@section('title','Activa tu membresía')
@section('content')
<section class="payment-intro"><p class="discovery-eyebrow text-brand">{{$offer['name']}}</p><h1>Activa tu membresía</h1><p class="payment-subtitle">12 meses de beneficios. Tu cuenta gratuita está incluida.</p><div class="payment-price">Bs {{$offer['amount']}} <span>BOB / año</span></div></section>
<section class="payment-card" style="max-width:38rem;margin:auto">
<h2>Tus datos para recibir la membresía</h2><p class="payment-small">Puedes pagar ahora. Después de confirmar el pago te enviaremos el acceso a tu correo.</p>
<form method="post" action="/membresia/checkout" class="payment-guest-form">@csrf
<label>Nombre<input name="name" autocomplete="name" required maxlength="120" value="{{old('name')}}"></label>
<label>Correo electrónico<input name="email" type="email" autocomplete="email" required maxlength="254" value="{{old('email')}}"></label>
<p class="payment-small">Si ya tienes JAKAWI, usa el correo de tu cuenta. No necesitas una contraseña para pagar.</p>
<button class="discovery-primary-action">CONTINUAR AL PAGO</button>
</form><a href="/membresia/checkout/login" class="payment-text-link">Ya tengo cuenta · Ingresar</a>
</section>
<style>.payment-guest-form{display:grid;gap:1.25rem;margin-top:1.5rem}.payment-guest-form label{display:grid;gap:.5rem;font-weight:600}.payment-guest-form input{width:100%;min-height:3rem;border:1px solid var(--border);border-radius:.75rem;padding:.75rem 1rem;background:var(--background);color:var(--foreground);font:inherit}.payment-guest-form button{width:100%}</style>
@endsection
