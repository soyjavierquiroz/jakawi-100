@extends('membership-bank.customer-layout')
@section('title','Activa tu membresía')
@section('content')
@if($metaBrowser)<script type="application/json" id="membership-meta-context">{!! json_encode($metaBrowser, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>@endif
@if($metaBrowser || ($gateway['method'] ?? '') === 'cobrafacil')@vite('resources/js/membership-checkout.ts')@endif
@php($canPay = in_array($payment->status, ['awaiting_payment','rejected'],true))
<section class="payment-intro"><p class="discovery-eyebrow text-brand">MEMBRESÍA JAKAWI</p><h1>Activa tu membresía</h1><p class="payment-subtitle">Tu próximo paso para vivir más tu ciudad.</p><div class="payment-price">Bs {{$payment->amount}} <span>BOB</span></div></section>
@if(($gateway['method'] ?? '') !== 'cobrafacil' && ($gateway['available'] ?? false) && $payment->status==='awaiting_payment')<form method="post" action="/membresia/checkout/{{$payment->id}}/pago">@csrf<input type="hidden" name="action" value="cobrafacil"><button class="discovery-primary-action">PAGAR CON COBRAFÁCIL</button></form>@endif
<div class="payment-grid"><div class="payment-summary">
<section class="payment-card" aria-labelledby="buyer-title"><p id="buyer-title" class="discovery-eyebrow text-muted-foreground">Esta membresía será para</p><h2 class="payment-buyer">{{trim($buyer->name) ?: 'Completa tu nombre'}}</h2><p class="payment-email">{{$buyer->email}}</p>@if($ownsAccount && count(preg_split('/\s+/',trim($buyer->name),-1,PREG_SPLIT_NO_EMPTY)) < 2)<a class="payment-text-link" href="/settings/profile">Completar mi nombre en el perfil →</a>@endif<div class="payment-reference"><span>Referencia de compra</span><div><code id="purchase-reference">{{$payment->reference}}</code><button type="button" id="copy-reference" class="payment-copy" aria-label="Copiar referencia de compra">Copiar</button></div><span id="copy-status" role="status" aria-live="polite"></span></div></section>

</div><section class="payment-card payment-operation" aria-live="polite">
@if($payment->status==='approved')
<div class="payment-state payment-state-success"><span class="payment-state-icon" aria-hidden="true">✓</span><p class="discovery-eyebrow">¡Pago confirmado!</p><h2>{{$active ? 'Tu membresía está activa' : 'Tu pago está confirmado'}}</h2>
@if($payment->membership?->effectiveEndsAt())<p>Vigente hasta {{$payment->membership->effectiveEndsAt()->timezone('America/La_Paz')->format('d/m/Y')}}.</p>@endif
@if($ownsAccount)
@if($returnUrl)<a href="{{$returnUrl}}" class="discovery-primary-action">CONTINUAR DONDE ESTABA</a><p class="payment-small">Revisa la disponibilidad y confirma la acción para continuar.</p>@else<a href="/mi-jakawi" class="discovery-primary-action">IR A MI JAKAWI</a>@endif
@else<p>Tu membresía está asociada al correo de esta compra. Te enviamos un enlace para activar o recuperar tu acceso; no necesitas repetir tus datos.</p><form method="post" action="/membresia/checkout/{{$payment->id}}/acceso">@csrf<button class="discovery-secondary-action">REENVIAR MI ACCESO</button></form><a href="/membresia/checkout/login?orden={{$payment->reference}}" class="payment-text-link">Ya tengo acceso · Ingresar</a>@endif
</div>
@if($ownsAccount && $payment->membership && app(\App\Services\MembershipOffer::class)->canRenew($payment->membership))<form method="post" action="/membresia/checkout/renovar">@csrf<button class="discovery-secondary-action">RENOVAR MI MEMBRESÍA</button></form>@endif
@elseif(($gateway['method'] ?? '') === 'cobrafacil')
@include('membership-bank.gateway')
@elseif($payment->status==='PAYMENT_REPORTED')
<div class="payment-state"><h2>¡Recibimos tu aviso de pago!</h2><p>Registrado el {{$payment->reported_at?->timezone('America/La_Paz')->format('d/m/Y H:i')}}. La confirmación bancaria está pendiente.</p><h3 class="payment-next-step" id="adjuntar-comprobante">Adjunta tu comprobante</h3><p>Puedes adjuntarlo ahora o volver a esta página después.</p>@include('membership-bank.receipt-form')</div>
@elseif($payment->status==='under_review')
<div class="payment-state"><span class="payment-state-icon" aria-hidden="true">◷</span><p class="discovery-eyebrow text-brand">Comprobante recibido</p><h2>Estamos verificando tu pago</h2><p>¡Recibimos tu comprobante! Estamos verificando tu pago. Te avisaremos cuando tu membresía esté activa.</p><p class="payment-small">Puedes volver a esta página para consultar tu estado.</p><a class="payment-text-link" href="/membresia/checkout/comprobante/{{$payment->id}}">Consultar mi comprobante privado</a>@if($payment->review_note)<p class="payment-notice">{{$payment->review_note}}</p>@endif<a href="/mi-jakawi" class="discovery-secondary-action">Volver a Mi JAKAWI</a></div>
@else
@if($payment->status==='rejected')<div class="payment-notice payment-notice-error"><p class="discovery-eyebrow">Comprobante observado</p><h2>Corrige tu comprobante</h2><p>{{$payment->review_note ?: 'Necesitamos que revises los datos del pago y vuelvas a presentar tu comprobante.'}}</p><p class="payment-small">Si ya pagaste, corrige tu declaración; no necesitas pagar otra vez.</p></div>@else<p class="payment-chip">Pendiente de pago</p>@endif
@if(!$ready)<div class="payment-state"><h2>El pago por QR estará disponible pronto</h2><p>Aún no habilitamos los cobros. Vuelve cuando el QR bancario esté disponible.</p></div>
@else
@if($payment->status!=='rejected')
<div class="payment-recipient"><p class="discovery-eyebrow text-muted-foreground">Destinatario</p><p class="payment-recipient-name">{{$recipient}}</p><p class="payment-small">Confirma este destinatario en tu aplicación bancaria antes de efectuar el pago.</p><p class="discovery-eyebrow text-muted-foreground">Importe <strong class="text-foreground" style="text-transform:none">Bs {{$payment->amount}}</strong></p></div>
<figure class="payment-qr"><img src="/membresia/checkout/qr" alt="QR bancario original para pagar Bs {{$payment->amount}} por tu membresía JAKAWI" width="340" height="340"><figcaption>Escanea el QR o descárgalo para usarlo en tu app bancaria.</figcaption></figure>
<a href="/membresia/checkout/qr/descargar" class="discovery-secondary-action payment-download" download>↓ Descargar QR</a>
@endif
@if($payment->status==='rejected')
<h2>Corregir comprobante</h2>@include('membership-bank.receipt-form')
@else
<form id="payment-report" method="post" action="/membresia/checkout/aviso">@csrf
<input type="hidden" name="payment_reference" value="{{$payment->reference}}">
<label class="payment-confirmation" for="payment-confirmed"><input id="payment-confirmed" name="payment_confirmed" type="checkbox" value="1" required autocomplete="off"><span>Confirmo que ya realicé la transferencia de Bs {{$payment->amount}} para activar la membresía JAKAWI de {{trim($buyer->name)}}.</span></label>
<button id="report-payment" class="discovery-primary-action" disabled>Ya pagué · Registrar mi aviso</button></form>
@endif
@endif @endif
</section></div>
<script>
(() => {
    const form = document.getElementById('payment-report');
    if (!form) return;
    const checkbox = document.getElementById('payment-confirmed'), button = document.getElementById('report-payment');
    let submitting = false;
    const reset = () => { submitting = false; checkbox.checked = false; button.disabled = true; };
    reset();
    window.addEventListener('pageshow', reset);
    checkbox.addEventListener('change', () => { button.disabled = submitting || !checkbox.checked; });
    form.addEventListener('submit', (event) => {
        if (submitting || !checkbox.checked) { event.preventDefault(); return; }
        submitting = true; button.disabled = true;
    });
})();
(() => {const button=document.getElementById('copy-reference');button.addEventListener('click',async()=>{const reference=document.getElementById('purchase-reference').textContent;const status=document.getElementById('copy-status');try{await navigator.clipboard.writeText(reference);status.textContent='Referencia copiada';}catch{const range=document.createRange();range.selectNodeContents(document.getElementById('purchase-reference'));const selection=window.getSelection();selection.removeAllRanges();selection.addRange(range);status.textContent='Selecciona y copia la referencia';}});})();
(() => {const input=document.getElementById('receipt');if(!input)return;const container=document.getElementById('receipt-preview'),image=document.getElementById('receipt-image-preview'),pdf=document.getElementById('receipt-pdf-preview'),filename=document.getElementById('receipt-filename');let url;input.addEventListener('change',()=>{if(url)URL.revokeObjectURL(url);image.hidden=true;pdf.hidden=true;image.removeAttribute('src');pdf.removeAttribute('data');const file=input.files[0];container.hidden=!file;if(!file)return;filename.textContent=file.name;url=URL.createObjectURL(file);if(file.type==='application/pdf'){pdf.data=url;pdf.hidden=false;}else if(['image/png','image/jpeg'].includes(file.type)){image.src=url;image.hidden=false;}});})();
</script>
@endsection
