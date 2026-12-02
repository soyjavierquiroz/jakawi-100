<?php

namespace App\Services;

use App\Models\AppSetting;

/** One current offer; issued orders keep their own accepted terms. */
class MembershipOffer
{
    public const KEY = 'membership_annual_offer';

    public function current(): array
    {
        $value = AppSetting::where('key', self::KEY)->value('value');
        return ['name' => 'MEMBRESÍA JAKAWI CLUB', 'amount' => $value['amount'] ?? throw new \LogicException('La oferta de membresía no está configurada.'),
            'currency' => 'BOB', 'duration_months' => 12, 'product_key' => 'jakawi_annual',
            'renewal_window_days' => 30];
    }

    public function terms(): array
    {
        return $this->current() + ['accepted_at' => now()->toIso8601String()];
    }

    public function canRenew(\App\Models\Membership $membership): bool
    {
        return $membership->type === 'standard' && $membership->isActive()
            && $membership->effectiveEndsAt()?->lte(now()->addDays(30));
    }
}
