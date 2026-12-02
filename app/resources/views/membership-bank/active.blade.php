@extends('membership-bank.customer-layout')
@section('title','Tu membresía')
@section('content')
<section class="payment-card"><p class="discovery-eyebrow text-brand">MEMBRESÍA ACTIVA</p><h1>Tu membresía está activa</h1>
<p>@if($membership->type === 'pioneer')Conservas tus condiciones de miembro pionero.@endif
@if($membership->effectiveEndsAt())Vigente hasta {{$membership->effectiveEndsAt()->timezone('America/La_Paz')->format('d/m/Y')}}.@else Tu vigencia se calcula desde el lanzamiento oficial según tus condiciones de pionero.@endif</p>
<a href="/mi-jakawi" class="discovery-primary-action">IR A MI JAKAWI</a>
@if($canRenew)<form method="post" action="/membresia/checkout/renovar">@csrf<button class="discovery-secondary-action">RENOVAR POR 12 MESES MÁS</button></form>@endif
</section>
@endsection
