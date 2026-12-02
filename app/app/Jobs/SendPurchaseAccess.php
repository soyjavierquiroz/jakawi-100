<?php

namespace App\Jobs;

use App\Models\{DigitalOrder, MembershipBankPayment};
use App\Services\PaidAccount;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class SendPurchaseAccess implements ShouldQueue
{
    use Queueable;
    public int $tries = 5;
    public function __construct(public string $kind, public int $orderId)
    {
        $this->onConnection('database')->onQueue('membership-notifications');
    }
    public function backoff(): array { return [30, 120, 600]; }
    public function handle(): void
    {
        DB::transaction(function () {
            $order = ($this->kind === 'digital' ? DigitalOrder::query() : MembershipBankPayment::query())->lockForUpdate()->findOrFail($this->orderId);
            $digital = $order instanceof DigitalOrder;
            if (!$order->user_id || ($digital ? !$order->accessAuthorized() : $order->status !== 'approved')) return;
            if ($digital ? isset($order->notification_log['account_access']) : $order->access_email_sent_at) return;
            $link = app(PaidAccount::class)->mailUrl($order);
            $order->user->notify(new \App\Notifications\PurchaseAccessReady($link['url'], $digital ? $order->product_name : (app(\App\Services\PioneerOffer::class)->isPioneer($order->purchase_terms ?? []) ? 'Membresía JAKAWI PIONERO' : 'Membresía JAKAWI CLUB'), (bool) $order->user->purchase_access_pending));
            if ($digital) {
                $order->update(['notification_log' => [...($order->notification_log ?? []), 'account_access' => now()->toIso8601String()]]);
                DB::table('digital_order_links')->where('id', $link['link_id'])->update(['sent_at' => now()]);
            } else $order->update(['access_email_sent_at' => now()]);
        });
    }
}
