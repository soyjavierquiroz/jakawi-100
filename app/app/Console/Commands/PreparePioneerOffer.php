<?php

namespace App\Console\Commands;

use App\Models\{AppSetting, Membership, User};
use App\Services\PioneerOffer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PreparePioneerOffer extends Command
{
    protected $signature = 'pioneer:prepare-offer {--open : Open new Pionero sales}';
    protected $description = 'Preserve historical memberships and add permanent Pionero recognition and one existing gift';

    public function handle(PioneerOffer $offer): int
    {
        $count = $offer->eligibleProductCount();
        if ($this->option('open') && $count === 0) {
            $this->error('No hay productos habilitados para cumplir el bono.');
            return self::FAILURE;
        }
        DB::transaction(function () use ($offer) {
            foreach (Membership::where('type', Membership::TYPE_PIONEER)->orderBy('id')->get() as $membership) {
                User::whereKey($membership->user_id)->lockForUpdate()->firstOrFail();
                $offer->fulfill($membership, $offer->current() + ['historical_conditions_preserved' => true]);
            }
            if ($this->option('open')) {
                $value = AppSetting::where('key', PioneerOffer::KEY)->value('value') ?? [];
                AppSetting::updateOrCreate(['key' => PioneerOffer::KEY], ['value' => ['amount' => $value['amount'] ?? '100.00', 'enabled' => true]]);
            }
        });
        $this->info('Pionero preparado. Productos elegibles: '.$count.'. Derechos conservados sin duplicar regalos.');
        return self::SUCCESS;
    }
}
