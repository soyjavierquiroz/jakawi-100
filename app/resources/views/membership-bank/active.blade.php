@extends('membership-bank.customer-layout')
@section('title','Tu membresía')
@section('content')
<section class="payment-card"><p class="discovery-eyebrow text-brand">MEMBRESÍA ACTIVA</p><h1>Tu membresía está activa</h1>
<p>@if($membership->type === 'pioneer')Conservas tus condiciones de miembro pionero.@endif
@if($membership->effectiveEndsAt())Vigente hasta {{$membership->effectiveEndsAt()->timezone('America/La_Paz')->format('d/m/Y')}}.@else Tu vigencia se calcula desde el lanzamiento oficial según tus condiciones de pionero.@endif</p>
@if($membership->type === 'pioneer' && app(\App\Services\DigitalGifts::class)->pending($membership->user))<p>Tu regalo digital ya te está esperando.</p><a href="{{\App\Services\PioneerOffer::GIFT_URL}}" class="discovery-primary-action">ELEGIR MI PRODUCTO DIGITAL</a>@else<a href="/mi-jakawi" class="discovery-primary-action">IR A MI JAKAWI</a>@endif
@if($canRenew)<form method="post" action="/membresia/checkout/renovar">@csrf<button class="discovery-secondary-action">RENOVAR POR 12 MESES MÁS</button></form>@endif
</section>
@endsection
