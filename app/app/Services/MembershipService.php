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
    public function activate(User $user, ?User $activatedBy, ?CarbonInterface $startsAt = null, ?string $paymentMethod = null, ?string $paymentReference = null, ?string $notes = null, ?string $amountPaid = null, ?int $durationDays = null): Membership
    {
        $membership = DB::transaction(function () use ($user, $activatedBy, $startsAt, $paymentMethod, $paymentReference, $notes, $amountPaid, $durationDays): Membership {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());

            if ($lockedUser->activeMembership()->exists()) {
                throw new DomainException('The user already has an active membership.');
            }

            $startsAt ??= now();

            $membership = Membership::create([
                'user_id' => $lockedUser->id,
                'status' => Membership::STATUS_ACTIVE,
                'starts_at' => $startsAt,
                'ends_at' => $startsAt->copy()->addDays($durationDays ?? (int) config('jakawi.membership.duration_days')),
                'amount_paid' => $amountPaid ?? (string) config('jakawi.membership.price_bob'),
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

    public function activatePurchase(User $user, string $reference, string $amount, int $days): Membership
    {
        $user = User::lockForUpdate()->findOrFail($user->id);
        $active = $user->activeMembership()->lockForUpdate()->first();
        if ($active) {
            // Pioneer policy remains authoritative; do not rewrite its historical dates or benefits.
            if ($active->type === Membership::TYPE_PIONEER) throw new \App\Payments\CobraFacilException('pioneer_membership_review');
            $active->update(['ends_at'=>$active->ends_at->copy()->addDays($days)]);
            return $active;
        }
        return $this->activate($user, null, null, 'cobrafacil', $reference, null, $amount, $days);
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
