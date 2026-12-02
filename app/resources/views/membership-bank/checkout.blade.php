@extends('membership-bank.customer-layout')
@section('title','Membresía anual JAKAWI CLUB')
@section('content')
@if($metaBrowser)<script type="application/json" id="membership-meta-context">{!! json_encode($metaBrowser, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>@endif
@if($metaBrowser || ($gateway['method'] ?? '') === 'cobrafacil')@vite('resources/js/membership-checkout.ts')@endif
<section class="payment-card membership-purchase" aria-labelledby="membership-title">
<p class="discovery-eyebrow text-brand">{{($payment->purchase_terms['duration_months'] ?? null) === 12 ? 'MEMBRESÍA ANUAL JAKAWI CLUB' : 'MEMBRESÍA JAKAWI CLUB'}}</p>
<h1 id="membership-title">{{($payment->purchase_terms['duration_months'] ?? null) === 12 ? '12 meses de beneficios' : ($payment->purchase_terms['duration_days'] ?? 365).' días de beneficios'}}</h1>
<div class="payment-price">Bs {{$payment->amount}} <span>BOB</span></div>
<p class="payment-small">{{$buyer->name}} · {{$buyer->email}}<br>Referencia <strong>JKM-{{str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT)}}</strong></p>
@if($payment->status==='approved')
<div class="payment-state payment-state-success" role="status"><span class="payment-state-icon" aria-hidden="true">✓</span><h2>{{$active ? '¡Tu membresía está activa!' : 'Tu pago está confirmado'}}</h2>
@if($payment->membership?->effectiveEndsAt())<p>Vigente hasta {{$payment->membership->effectiveEndsAt()->timezone('America/La_Paz')->format('d/m/Y')}}.</p>@endif
@if($ownsAccount)
<a href="{{$returnUrl ?: '/mi-jakawi'}}" class="discovery-primary-action">{{$returnUrl ? 'CONTINUAR DONDE ESTABA' : 'IR A MI JAKAWI'}}</a>
@if($returnUrl)<p class="payment-small">Revisa la disponibilidad y confirma la acción para continuar.</p>@endif
@else
<p>Te enviamos el acceso al correo de esta compra. Tu cuenta gratuita y tu membresía están asociadas; no necesitas repetir tus datos.</p>
<form method="post" action="/membresia/checkout/{{$payment->id}}/acceso">@csrf<button class="discovery-primary-action">REENVIAR MI ACCESO</button></form>
<a href="/membresia/checkout/login?orden={{$payment->reference}}" class="payment-text-link">Ya tengo acceso · Ingresar</a>
@endif
</div>
@else
@include('membership-bank.gateway')
@endif
</section>
<style>.membership-checkout .payment-main{max-width:42rem;padding-top:24px;padding-bottom:32px}.membership-purchase h1{font-size:clamp(1.6rem,4vw,2.1rem);line-height:1.2;margin-top:10px}.membership-purchase .payment-price{margin:16px 0}.membership-purchase .payment-state{margin-top:20px}.membership-purchase .payment-qr{margin:16px auto}.membership-purchase .payment-qr img{width:min(100%,280px)}.membership-purchase .discovery-primary-action{width:100%}.membership-purchase .payment-download{margin-bottom:12px}.membership-purchase .payment-text-link{display:inline-block;margin-top:12px}#gateway-check{display:none}</style>
@endsection
