<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AdminSiteSettingsController extends Controller
{
    public function index()
    {
        return Inertia::render('admin/site-settings', ['showDemoBanner' => AppSetting::showDemoBanner(), 'membershipOffer' => app(\App\Services\MembershipOffer::class)->current(), 'pioneerOffer' => app(\App\Services\PioneerOffer::class)->current()]);
    }

    public function update(Request $request)
    {
        $data = $request->validate(['show_demo_banner' => ['required', 'boolean'], 'pioneer_enabled' => ['sometimes', 'boolean'], 'pioneer_amount' => ['sometimes', 'required', 'numeric', 'min:1', 'max:99999.99', 'decimal:0,2'], 'membership_amount' => ['sometimes', 'required', 'numeric', 'min:1', 'max:99999.99', 'decimal:0,2']]);
        if (array_key_exists('membership_amount', $data)) {
            $offerBefore = app(\App\Services\MembershipOffer::class)->current();
            $amount = number_format((float) $data['membership_amount'], 2, '.', '');
            AppSetting::updateOrCreate(['key' => \App\Services\MembershipOffer::KEY], ['value' => ['amount' => $amount]]);
            AuditLog::create(['actor_user_id' => $request->user()->id, 'action' => 'membership_offer_updated', 'subject_type' => AppSetting::class, 'metadata' => ['before' => $offerBefore['amount'], 'after' => $amount, 'currency' => 'BOB', 'duration_months' => 12]]);
        }
        if (array_key_exists('pioneer_amount', $data) || array_key_exists('pioneer_enabled', $data)) {
            $beforeOffer = app(\App\Services\PioneerOffer::class)->current();
            $value = ['amount' => isset($data['pioneer_amount']) ? number_format((float) $data['pioneer_amount'], 2, '.', '') : $beforeOffer['amount'],
                'enabled' => (bool) ($data['pioneer_enabled'] ?? $beforeOffer['enabled'])];
            if ($value['enabled']) abort_unless(app(\App\Services\PioneerOffer::class)->eligibleProductCount() > 0, 422, 'No hay productos habilitados para el bono.');
            AppSetting::updateOrCreate(['key' => \App\Services\PioneerOffer::KEY], ['value' => $value]);
            AuditLog::create(['actor_user_id' => $request->user()->id, 'action' => 'pioneer_offer_updated', 'subject_type' => AppSetting::class,
                'metadata' => ['before' => $beforeOffer, 'after' => $value]]);
        }
        $before = AppSetting::showDemoBanner();
        $enabled = (bool) $data['show_demo_banner'];
        AppSetting::updateOrCreate(['key' => 'show_demo_banner'], ['value' => ['enabled' => $enabled]]);
        AuditLog::create(['actor_user_id' => $request->user()->id, 'action' => 'demo_banner_updated', 'subject_type' => AppSetting::class, 'metadata' => ['before' => $before, 'after' => $enabled]]);

        return back()->with('success', 'Ajustes guardados.');
    }
}
