@extends('membership-bank.customer-layout')
@section('title','Tu membresía JAKAWI CLUB')
@section('content')
@if(app(\App\Services\PioneerOffer::class)->isPioneer($payment->purchase_terms ?? []))
@include('membership-bank.pioneer-checkout')
@else
@if($metaBrowser)<script type="application/json" id="membership-meta-context">{!! json_encode($metaBrowser, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>@endif
@if($metaBrowser || ($gateway['method'] ?? '') === 'cobrafacil')@vite('resources/js/membership-checkout.ts')@endif
<div class="premium-checkout">
<header class="pc-intro"><p class="discovery-eyebrow text-brand">JAKAWI CLUB · TU MEMBRESÍA</p><h1>{{$payment->status === 'approved' ? '¡Bienvenido a JAKAWI!' : 'A un paso de disfrutar más.'}}</h1><p>{{$payment->status === 'approved' ? 'Todo listo para tu próximo plan.' : 'Completa tu pago y empieza a descubrir tus beneficios.'}}</p></header>
<div class="pc-columns">
<section class="pc-summary" aria-labelledby="membership-title"><div class="pc-member-card"><div class="pc-card-top"><strong>JAKAWI CLUB</strong><span>MEMBER</span></div><p id="membership-title">{{($payment->purchase_terms['duration_months'] ?? null) === 12 ? 'MEMBRESÍA ANUAL JAKAWI CLUB' : 'MEMBRESÍA JAKAWI CLUB'}}</p><h2>{{($payment->purchase_terms['duration_months'] ?? null) === 12 ? '12 meses de beneficios' : ($payment->purchase_terms['duration_days'] ?? 365).' días de beneficios'}}</h2><div class="pc-total"><span>Total · BOB</span><strong>Bs {{number_format((float)$payment->amount, 2, ',', '.')}}</strong></div></div><div class="pc-beneficiary"><p>Cuenta beneficiaria</p><strong>{{$buyer->name}}</strong><span>{{$buyer->email}}</span><small>Referencia JKM-{{str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT)}}</small></div>
<div class="pc-trust"><span aria-hidden="true">✓</span><div><strong>Tu pago se confirma automáticamente.</strong><p>No necesitas enviar comprobantes.</p></div></div><p class="pc-desktop-note">Precios de miembro, beneficios de partners y experiencias según sus condiciones. Tú eliges qué disfrutar.</p></section>
<section class="pc-payment" aria-label="Pago de membresía">
@if($payment->status==='approved')
<div class="pc-success" role="status"><span class="pc-success-icon" aria-hidden="true">✓</span><p class="discovery-eyebrow text-brand">YA ERES PARTE</p><h2>{{$active ? '¡Tu membresía está activa!' : 'Tu pago está confirmado'}}</h2>
@if($payment->membership?->effectiveEndsAt())<p>Vigente hasta {{$payment->membership->effectiveEndsAt()->timezone('America/La_Paz')->format('d/m/Y')}}.</p>@endif
@if($ownsAccount)
<p>Encuentra tus beneficios y próximos planes en Mi JAKAWI.</p><a href="{{$returnUrl ?: '/mi-jakawi'}}" class="discovery-primary-action">{{$returnUrl ? 'CONTINUAR DONDE ESTABA' : 'IR A MI JAKAWI'}} <span aria-hidden="true">↗</span></a>
@if($returnUrl)<p class="payment-small">Revisa la disponibilidad y confirma la acción para continuar.</p>@endif
@else
<p>Enviamos el acceso al correo de tu compra. Abre ese enlace para entrar a tu cuenta gratuita y disfrutar tu membresía.</p>
<form method="post" action="/membresia/checkout/{{$payment->id}}/acceso">@csrf<button class="discovery-primary-action">REENVIAR MI ENLACE DE ACCESO</button></form>
<a href="/membresia/checkout/login?orden={{$payment->reference}}" class="payment-text-link">Ya tengo acceso · Ingresar</a>
@endif
</div>
@else
@include('membership-bank.gateway')
@endif
</section></div></div>
@include('membership-bank.premium-style')
@endif
@endsection
