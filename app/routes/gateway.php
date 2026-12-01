<?php

use App\Http\Controllers\GatewayController;
use Illuminate\Support\Facades\Route;

// Registered outside web/session/CSRF middleware. The exact raw body is authenticated instead.
Route::post('/payments/cobrafacil/webhook', [GatewayController::class,'webhook'])->middleware('throttle:180,1');
Route::middleware('web')->group(function () {
    Route::post('/membresia/checkout/renovar', function (\Illuminate\Http\Request $request, \App\Services\MembershipBankCheckout $checkout) { $checkout->start($request->user(), true); return redirect('/membresia/checkout'); })->middleware(['auth','throttle:5,1']);
    Route::match(['GET','POST'], '/mi-jakawi/productos-digitales/pedidos/{order:reference}/pago', [GatewayController::class,'digital'])->middleware('throttle:20,1');
    Route::match(['GET','POST'], '/membresia/checkout/{payment}/pago', [GatewayController::class,'membership'])->middleware(['auth','throttle:20,1']);
});
