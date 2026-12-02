<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * @property string $global_subject_id
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password', 'theme_preference', 'marketing_opt_in', 'marketing_opt_in_at', 'marketing_opt_in_source'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'purchase_access_pending'])]
class User extends Authenticatable implements PasskeyUser, OAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    protected static function booted(): void
    {
        // The database is the sole issuer; expose its generated UUID immediately after insert.
        static::created(function (self $user): void {
            $user->setAttribute('global_subject_id', static::query()->whereKey($user->id)->value('global_subject_id'));
        });
    }

    /** @return HasMany<Membership> */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /** @return HasOne<Membership> */
    public function activeMembership(): HasOne
    {
        return $this->hasOne(Membership::class)->active()->latest('starts_at');
    }

    /** @return HasOne<UserProfile> */
    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class);
    }

    public function hasActiveMembership(): bool
    {
        return $this->activeMembership()->exists();
    }

    /** @return HasMany<Redemption> */
    public function redemptions(): HasMany
    {
        return $this->hasMany(Redemption::class);
    }

    /** @return HasMany<AttributionTouch> */
    public function attributionTouches(): HasMany
    {
        return $this->hasMany(AttributionTouch::class);
    }

    /** @return HasMany<CityInterest, $this> */
    public function cityInterests(): HasMany
    {
        return $this->hasMany(CityInterest::class);
    }

    /** @return HasMany<ReferralRelationship> */
    public function referralRelationships(): HasMany
    {
        return $this->hasMany(ReferralRelationship::class, 'referred_user_id');
    }

    /** @return HasMany<Conversion> */
    public function conversions(): HasMany
    {
        return $this->hasMany(Conversion::class);
    }

    /** @return HasMany<ProgramEnrollment> */
    public function programEnrollments(): HasMany
    {
        return $this->hasMany(ProgramEnrollment::class);
    }

    /** @return HasMany<MembershipPurchase> */
    public function recordedMembershipPurchases(): HasMany
    {
        return $this->hasMany(MembershipPurchase::class, 'recorded_by_user_id');
    }

    /** @return HasMany<MembershipPurchase> */
    public function collectedMembershipPurchases(): HasMany
    {
        return $this->hasMany(MembershipPurchase::class, 'collected_by_user_id');
    }

    /** @return HasMany<RewardTransaction> */
    public function rewardTransactions(): HasMany
    {
        return $this->hasMany(RewardTransaction::class, 'beneficiary_user_id');
    }

    /** @return HasMany<RewardPayout> */
    public function rewardPayouts(): HasMany
    {
        return $this->hasMany(RewardPayout::class, 'beneficiary_user_id');
    }

    public function hasActiveProgram(string $programType): bool
    {
        return $this->programEnrollments()->active()->where('program_type', $programType)->exists();
    }

    /** @return HasMany<ExperienceReservation> */
    public function experienceReservations(): HasMany
    {
        return $this->hasMany(ExperienceReservation::class);
    }

    /** @return HasMany<UnlockParticipation> */
    public function unlockParticipations(): HasMany
    {
        return $this->hasMany(UnlockParticipation::class);
    }

    /** @return HasMany<Redemption> */
    public function confirmedRedemptions(): HasMany
    {
        return $this->redemptions()->where('status', Redemption::STATUS_CONFIRMED);
    }

    public function confirmedSavings(): string
    {
        return (string) $this->confirmedRedemptions()->sum('savings_amount');
    }

    /** @return BelongsToMany<Partner, $this> */
    public function partners(): BelongsToMany
    {
        return $this->belongsToMany(Partner::class)
            ->withPivot(['role', 'economic_access'])
            ->withTimestamps();
    }

    public function managesPartner(?int $partnerId): bool
    {
        return $partnerId !== null && $this->partners()->whereKey($partnerId)->exists();
    }

    public function isPartnerOnly(): bool
    {
        return $this->partners()->exists() && ! $this->memberships()->exists();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'purchase_access_pending' => 'boolean',
            'email_verified_at' => 'datetime',
            'marketing_opt_in' => 'boolean',
            'marketing_opt_in_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'is_superadmin' => 'boolean',
            /* @chisel-2fa */
            'two_factor_confirmed_at' => 'datetime',
            /* @end-chisel-2fa */
        ];
    }
}
