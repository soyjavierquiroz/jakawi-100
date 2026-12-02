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
        return Inertia::render('admin/site-settings', ['showDemoBanner' => AppSetting::showDemoBanner(), 'membershipOffer' => app(\App\Services\MembershipOffer::class)->current()]);
    }

    public function update(Request $request)
    {
        $data = $request->validate(['show_demo_banner' => ['required', 'boolean'], 'membership_amount' => ['sometimes', 'required', 'numeric', 'min:1', 'max:99999.99', 'decimal:0,2']]);
        if (array_key_exists('membership_amount', $data)) {
            $offerBefore = app(\App\Services\MembershipOffer::class)->current();
            $amount = number_format((float) $data['membership_amount'], 2, '.', '');
            AppSetting::updateOrCreate(['key' => \App\Services\MembershipOffer::KEY], ['value' => ['amount' => $amount]]);
            AuditLog::create(['actor_user_id' => $request->user()->id, 'action' => 'membership_offer_updated', 'subject_type' => AppSetting::class, 'metadata' => ['before' => $offerBefore['amount'], 'after' => $amount, 'currency' => 'BOB', 'duration_months' => 12]]);
        }
        $before = AppSetting::showDemoBanner();
        $enabled = (bool) $data['show_demo_banner'];
        AppSetting::updateOrCreate(['key' => 'show_demo_banner'], ['value' => ['enabled' => $enabled]]);
        AuditLog::create(['actor_user_id' => $request->user()->id, 'action' => 'demo_banner_updated', 'subject_type' => AppSetting::class, 'metadata' => ['before' => $before, 'after' => $enabled]]);

        return back()->with('success', 'Ajustes guardados.');
    }
}
