<?php

namespace App\Services;
use App\Models\Membership;
use App\Models\ChallengeParticipation;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

class MembershipService
{
    public function activate(User $user, ?User $activatedBy, ?CarbonInterface $startsAt = null, ?string $paymentMethod = null, ?string $paymentReference = null, ?string $notes = null, ?string $amountPaid = null, ?int $durationDays = null, int $durationMonths = 0): Membership
    {
        if ($durationDays === null && $durationMonths === 0) $durationMonths = 12;
        $membership = DB::transaction(function () use ($user, $activatedBy, $startsAt, $paymentMethod, $paymentReference, $notes, $amountPaid, $durationDays, $durationMonths): Membership {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());

            if ($lockedUser->activeMembership()->exists()) {
                throw new DomainException('The user already has an active membership.');
            }

            $startsAt ??= now();

            $membership = Membership::create([
                'user_id' => $lockedUser->id,
                'status' => Membership::STATUS_ACTIVE,
                'starts_at' => $startsAt,
                'ends_at' => $durationMonths === 12 ? $startsAt->copy()->addMonthsNoOverflow(12) : $startsAt->copy()->addDays($durationDays ?? (int) config('jakawi.membership.duration_days')),
                'amount_paid' => $amountPaid ?? (string) app(\App\Services\MembershipOffer::class)->current()['amount'],
                'payment_method' => $paymentMethod,
                'payment_reference' => $paymentReference,
                'activated_by' => $activatedBy?->id,
                'notes' => $notes,
            ]);
            app(DigitalGifts::class)->firstActivation($membership);
            return $membership;
        });
        ChallengeParticipation::query()->where('user_id', $user->id)->where('qualification_status', 'qualified')
            ->whereDoesntHave('grant')->whereHas('challenge', fn ($q) => $q->where('reward_eligibility', 'ACTIVE_MEMBERS'))
            ->with('challenge')->get()->each(function (ChallengeParticipation $participation): void {
                if ($participation->challenge->selection_type === 'TOP_N' && $participation->challenge->status === 'closed') app(ChallengeService::class)->finalize($participation->challenge);
                else app(ChallengeService::class)->selectAndMaybeGrant($participation);
            });
        return $membership;
    }

    public function activatePurchase(User $user, string $reference, string $amount, int $days, int $months = 0, ?CarbonInterface $paidAt = null): Membership
    {
        $user = User::lockForUpdate()->findOrFail($user->id);
        $active = $user->activeMembership()->lockForUpdate()->first();
        $active ??= $user->memberships()->where('type', Membership::TYPE_STANDARD)->where('status', Membership::STATUS_ACTIVE)->where('starts_at', '<=', now())->orderByDesc('ends_at')->lockForUpdate()->first();
        if ($active) {
            // Pioneer policy remains authoritative; do not rewrite its historical dates or benefits.
            if ($active->type === Membership::TYPE_PIONEER) throw new \App\Payments\CobraFacilException('pioneer_membership_review');
            $base = $active->ends_at->gt($paidAt ?? now()) ? $active->ends_at->copy() : ($paidAt ?? now())->copy();
            $active->update(['ends_at'=>$months === 12 ? $base->addMonthsNoOverflow(12) : $base->addDays($days)]);
            return $active;
        }
        return $this->activate($user, null, $paidAt, 'cobrafacil', $reference, null, $amount, $days, $months);
    }

    public function activatePioneer(User $user, string $reference, string $amount, array $terms, ?CarbonInterface $paidAt = null): Membership
    {
        return DB::transaction(function () use ($user, $reference, $amount, $terms, $paidAt) {
            $user = User::lockForUpdate()->findOrFail($user->id);
            if ($existing = Membership::where('payment_reference', $reference)->where('user_id', $user->id)->first()) return $existing;
            if (app(PioneerOffer::class)->entitlement($user) || $user->memberships()->where('type', Membership::TYPE_PIONEER)->exists()) {
                throw new \App\Payments\CobraFacilException('pioneer_membership_review');
            }
            // Preserve any existing standard membership; the paid Pionero offer gets its own record.
            $start = $paidAt ?? now();
            $membership = Membership::create(['user_id' => $user->id, 'type' => Membership::TYPE_PIONEER,
                'status' => Membership::STATUS_ACTIVE, 'starts_at' => $start,
                'ends_at' => $start->copy()->addMonthsNoOverflow(15), 'amount_paid' => $amount,
                'payment_method' => 'cobrafacil', 'payment_reference' => $reference]);
            app(PioneerOffer::class)->fulfill($membership, $terms);
            return $membership;
        });
    }

    public function cancel(Membership $membership): Membership
    {
        return DB::transaction(function () use ($membership): Membership {
            $locked = Membership::query()->lockForUpdate()->findOrFail($membership->getKey());
            User::query()->lockForUpdate()->findOrFail($locked->user_id);
            $locked->update(['status' => Membership::STATUS_CANCELLED]);

            return $locked->refresh();
        });
    }
}
