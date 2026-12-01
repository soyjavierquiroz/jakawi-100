<?php

use App\Jobs\RefreshChallengeSocialEntry;
use App\Models\Challenge;
use App\Models\ChallengeSocialEntry;
use App\Services\ChallengeService;
use App\Services\Crm\CrmDeliveryDispatcher;
use App\Services\Meta\MetaDeliveryDispatcher;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('unlocks:expire')->everyMinute()->withoutOverlapping();

Artisan::command('challenges:refresh-rankings', function () {
    $queued = 0;
    Challenge::query()->where('review_status', 'APPROVED')->where('status', 'open')
        ->where('evidence_type', 'SOCIAL_POST')->where('selection_type', 'TOP_N')->where('ranking_visibility', '!=', 'NONE')
        ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
        ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
        ->orderBy('id')->chunkById(50, function ($challenges) use (&$queued) {
            foreach ($challenges as $challenge) {
                if ($queued >= 40) {
                    break;
                }
                $stale = $challenge->socialEntries()->where('refresh_pending', false)
                    ->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<=', now()->subMinutes(max(15, $challenge->ranking_refresh_interval_minutes ?? 30))))
                    ->where(fn ($q) => $q->whereNull('last_refresh_requested_at')->orWhere('last_refresh_requested_at', '<=', now()->subMinutes(max(15, $challenge->ranking_refresh_interval_minutes ?? 30))))
                    ->orderBy('checked_at')->limit(40 - $queued)->pluck('id');
                foreach ($stale as $id) {
                    if (ChallengeSocialEntry::whereKey($id)->where('refresh_pending', false)->update(['refresh_pending' => true, 'last_refresh_requested_at' => now()])) {
                        RefreshChallengeSocialEntry::dispatch($id);
                        $queued++;
                    }
                }
            }
        });
    $this->info("{$queued} actualizaciones de ranking en cola.");
})->purpose('Queue stale Top N social entries');
Schedule::command('challenges:refresh-rankings')->everyMinute()->withoutOverlapping();

Artisan::command('challenges:close-expired', function () {
    $closed = 0;
    Challenge::query()->where('review_status', 'APPROVED')->where('status', 'open')
        ->whereNotNull('ends_at')->where('ends_at', '<=', now())->orderBy('id')
        ->chunkById(50, function ($challenges) use (&$closed) {
            foreach ($challenges as $challenge) {
                DB::transaction(function () use ($challenge, &$closed) {
                    $locked = Challenge::lockForUpdate()->find($challenge->id);
                    if (! $locked || $locked->status !== 'open' || $locked->ends_at?->isFuture()) {
                        return;
                    }
                    $locked->update(['status' => 'closed']);
                    $closed++;
                    if ($locked->evidence_type === 'SOCIAL_POST') {
                        $locked->socialEntries()->select('id')->chunkById(100, function ($entries) {
                            foreach ($entries as $entry) {
                                if (ChallengeSocialEntry::whereKey($entry->id)->where('refresh_pending', false)->update(['refresh_pending' => true])) {
                                    RefreshChallengeSocialEntry::dispatch($entry->id, true)->afterCommit();
                                }
                            }
                        });
                    }
                    app(ChallengeService::class)->finalize($locked);
                });
            }
        });
    $this->info("{$closed} retos cerrados.");
})->purpose('Close expired challenges and queue final social snapshots');
Schedule::command('challenges:close-expired')->everyMinute()->withoutOverlapping();

Artisan::command('growth:dispatch-meta', function (MetaDeliveryDispatcher $dispatcher) {
    $this->info($dispatcher->run().' Meta deliveries processed.');
})->purpose('Dispatch eligible canonical growth events from the Meta outbox');
Schedule::command('growth:dispatch-meta')->everyMinute()->withoutOverlapping(15);

Artisan::command('crm:dispatch', function (CrmDeliveryDispatcher $dispatcher) {
    $this->info($dispatcher->run().' CRM deliveries processed.');
})->purpose('Dispatch the independent CRM outbox');
Schedule::command('crm:dispatch')->everyMinute()->withoutOverlapping(15);

Schedule::command('media:gc')->dailyAt('03:20')->timezone('America/La_Paz')->withoutOverlapping(120);

Artisan::command('commercial:dispatch', function (\App\Services\Commercial\CommercialDispatcher $dispatcher) {
    $this->info($dispatcher->run().' commercial deliveries processed.');
})->purpose('Deliver committed pilot conversions to CLUB from the independent outbox');
Schedule::command('commercial:dispatch')->everyMinute()->withoutOverlapping(15);

// Nonces outlive the complete signature validity window; handoffs/subjects remain durable.
Artisan::command('identity:prune-nonces', function () {
    $count = DB::table('identity_request_nonces')->where('received_at', '<', now()->subMinutes(15))->delete();
    $this->info("{$count} expired identity request nonces removed.");
})->purpose('Prune expired identity transport nonces without deleting links or subjects');
Schedule::command('identity:prune-nonces')->hourly()->withoutOverlapping();

Artisan::command('bank:reconcile-jakawi', function () { $this->info((app(\App\Services\JakawiBankReconciliation::class)->run()+app(\App\Services\DigitalPaymentVerification::class)->reconcile()).' pagos conciliados automáticamente.'); });
Schedule::command('bank:reconcile-jakawi')->everyMinute()->withoutOverlapping(10);

// Preview by default; never visits receipts, archived PDFs or unrelated namespaces.
Illuminate\Support\Facades\Artisan::command('digital:cleanup-assets {--apply}', function () {
    $this->line(json_encode(app(App\Services\DigitalAssetCleanup::class)->sweep((bool)$this->option('apply')), JSON_PRETTY_PRINT));
})->purpose('Review or reclaim unreferenced module QR and editorial images older than 24 hours');

Illuminate\Support\Facades\Schedule::command('digital:cleanup-assets --apply')->dailyAt('03:20')->timezone('America/La_Paz')->withoutOverlapping();

// Read-only catalog indicators; network checks never block catalog HTTP reads.
\Illuminate\Support\Facades\Schedule::command('digital:refresh-admin-health')->everyFiveMinutes()->withoutOverlapping(15)->runInBackground();
