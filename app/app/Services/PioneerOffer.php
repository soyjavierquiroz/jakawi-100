<?php

namespace App\Services;

use App\Models\{AppSetting, DigitalGift, DigitalProduct, Membership, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** COM owns the offer and its durable rights; CLUB keeps attribution and commission execution. */
class PioneerOffer
{
    public const KEY = 'membership_pioneer_offer';
    public const PRODUCT = 'jakawi_pioneer_v1';
    public const GIFT_URL = '/mi-jakawi/regalo-pionero';

    public function current(): array
    {
        $value = AppSetting::where('key', self::KEY)->value('value') ?? [];
        $launch = config('jakawi.membership.official_launch_date');
        $beforeLaunch = !$launch || now('America/La_Paz')->toDateString() < $launch;
        return ['name' => 'MEMBRESÍA JAKAWI PIONERO', 'amount' => $value['amount'] ?? '100.00',
            'currency' => 'BOB', 'duration_months' => 15, 'product_key' => self::PRODUCT,
            'enabled' => ($value['enabled'] ?? false) === true && $beforeLaunch,
            'expiry_policy' => 'official_launch_plus_15_calendar_months', 'gift_quantity' => 1,
            'gift_value' => '49.00', 'permanent_badge' => true,
            'commercial' => ['direct_membership_percent' => 30, 'partner_max_percent' => 50,
                'status' => 'pending_official_enablement', 'partner_application_required' => true,
                'partner_basis' => 'paid_and_activated_approved_partners']];
    }

    public function eligibleProductCount(): int
    {
        $gifts = app(DigitalGifts::class);
        $products = $gifts->catalogQuery(DigitalProduct::published()->whereHas('partner', fn ($q) => $q->where('slug', 'jakawi-digital')))->with('partner')->get();
        $snapshot = app(DigitalAdminSnapshot::class);
        $previous = [$snapshot->active, $snapshot->settings, $snapshot->health, $snapshot->integrity];
        try {
            $snapshot->start($products->pluck('app_key')->filter()->all());
            return $products->filter(fn ($p) => $gifts->eligible($p, 'welcome'))->count();
        } finally {
            [$snapshot->active, $snapshot->settings, $snapshot->health, $snapshot->integrity] = $previous;
        }
    }

    public function selected(Request $request): bool
    {
        $choice = $request->input('offer', $request->query('oferta'));
        abort_unless($choice === null || in_array($choice, ['standard', 'pioneer'], true), 422, 'Selecciona una oferta válida.');
        if ($choice === 'standard') return false;
        if ($choice === 'pioneer') return true;
        return $this->current()['enabled'];
    }

    public function terms(): array
    {
        $offer = $this->current();
        abort_unless($offer['enabled'], 422, 'La oferta Pionero está cerrada.');
        return $offer + ['accepted_at' => now()->toIso8601String()];
    }

    public function isPioneer(array $terms): bool
    {
        return ($terms['product_key'] ?? null) === self::PRODUCT;
    }

    public function entitlement(User $user): ?object
    {
        return DB::table('pioneer_entitlements')->where('user_id', $user->id)->first();
    }

    /** Call within the payment or backfill transaction, under the existing user lock. */
    public function fulfill(Membership $membership, array $terms): void
    {
        DB::table('pioneer_entitlements')->insertOrIgnore(['user_id' => $membership->user_id,
            'membership_id' => $membership->id, 'terms' => json_encode($terms, JSON_THROW_ON_ERROR),
            'recognized_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        // The existing welcome gift is the single bonus, even if it was already redeemed.
        DigitalGift::firstOrCreate(['kind' => 'welcome', 'user_id' => $membership->user_id],
            ['membership_id' => $membership->id, 'granted_at' => now()]);
    }
}
