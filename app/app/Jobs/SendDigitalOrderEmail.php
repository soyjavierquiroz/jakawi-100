<?php

namespace App\Jobs;

use App\Models\DigitalOrder;
use App\Notifications\DigitalOrderStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\{DB, Notification};

class SendDigitalOrderEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public function backoff(): array { return [60, 300, 1800]; }

    public function __construct(public int $orderId, public string $url, public string $stage, public ?int $linkId = null, public ?string $eventKey = null)
    {
        $this->onConnection(app()->environment('testing') ? 'sync' : 'database')->onQueue('digital-notifications');
        if (app()->environment('testing')) $this->beforeCommit(); else $this->afterCommit();
    }

    public function handle(): void
    {
        if (! app(\App\Services\DigitalGuestCheckout::class)->mailReady()) throw new \RuntimeException('El correo transaccional no está disponible.');
        DB::transaction(function () {
            $order = DigitalOrder::lockForUpdate()->findOrFail($this->orderId);
            $key = $this->eventKey ?? $this->stage.':'.($this->linkId ?? 'default');
            $log = $order->notification_log ?? [];
            if (isset($log[$key])) return;
            if ($this->stage === 'confirmation' && in_array($order->status, ['expired','refunded'], true)) return;
            if ($this->linkId && DB::table('digital_order_links')->where('id',$this->linkId)->whereNotNull('sent_at')->exists()) return;
            if ($this->stage === 'ready' && (! $order->user_id || $order->access?->status !== 'active' || $order->access?->delivery_status !== 'ready' || ! $order->accessAuthorized())) return;
            if ($this->stage === 'restricted' && ! $order->payments()->where('reconciliation_status','disputed')->exists()) return;
            if ($this->stage === 'restored' && ! $order->accessAuthorized()) return;
            $email = $order->user?->email ?? $order->buyer_email;
            if (! $email) return;
            try {
                Notification::route('mail', $email)->notify(new DigitalOrderStatus($order->product_name,
                    app(\App\Services\DigitalGuestCheckout::class)->shortReference($order), $order->currency.' '.$order->amount, $this->url, $this->stage, $order->payment_provider === 'cobrafacil'));
            } catch (\Throwable) { throw new \RuntimeException('No se pudo enviar el correo transaccional del pedido '.$order->id.'.'); }
            if ($this->linkId) DB::table('digital_order_links')->where('id',$this->linkId)->update(['sent_at'=>now()]);
            $log[$key] = now()->toIso8601String();
            $order->update(['notification_log'=>$log]);
        });
    }
}
