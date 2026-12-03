<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Coupon;
use App\Models\PlatformSetting;
use App\Models\Referral;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ReferralService
{
    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Link a newly registered user to a referrer when a valid referral code is supplied.
     */
    public function attachReferralOnRegistration(User $newUser, ?string $rawCode): ?Referral
    {
        $newUser->ensureReferralCode();

        if (! Schema::hasTable('referrals') || ! Schema::hasColumn('users', 'referred_by_user_id')) {
            return null;
        }

        $code = strtoupper(trim((string) $rawCode));
        if ($code === '') {
            return null;
        }

        $referrer = User::whereRaw('UPPER(referral_code) = ?', [$code])->first();
        if (! $referrer || (int) $referrer->id === (int) $newUser->id) {
            return null;
        }

        if ($newUser->referred_by_user_id !== null) {
            return $newUser->referralRecord;
        }

        $newUser->forceFill(['referred_by_user_id' => $referrer->id])->save();

        return Referral::firstOrCreate(
            ['referred_user_id' => $newUser->id],
            [
                'referrer_user_id' => $referrer->id,
                'referral_code' => $referrer->referral_code ?: $code,
                'status' => Referral::STATUS_REGISTERED,
            ]
        );
    }

    /**
     * Check whether a booking qualifies a pending referral and issue the admin-configured
     * discount coupon to the referrer (idempotent).
     */
    public function handleBookingQualifyingEvent(Booking $booking): ?Coupon
    {
        if (! Schema::hasTable('referrals') || ! Schema::hasTable('coupons')) {
            return null;
        }

        $settings = PlatformSetting::referralSettings();
        if (($settings['referral_enabled'] ?? '1') !== '1') {
            return null;
        }

        $qualifyingEvent = (string) ($settings['referral_qualifying_event'] ?? 'trip_completed');
        $statusMatches = match ($qualifyingEvent) {
            'booking_confirmed' => in_array((string) $booking->status, [
                BookingWorkflow::CONFIRMED,
                BookingWorkflow::DRIVER_ASSIGNED,
                BookingWorkflow::STARTED,
                BookingWorkflow::COMPLETED,
            ], true),
            default => (string) $booking->status === BookingWorkflow::COMPLETED,
        };

        if (! $statusMatches || ! $booking->customer_user_id) {
            return null;
        }

        $rewarded = DB::transaction(function () use ($booking, $settings) {
            $referral = Referral::where('referred_user_id', $booking->customer_user_id)
                ->where('status', Referral::STATUS_REGISTERED)
                ->lockForUpdate()
                ->first();

            if (! $referral) {
                return null;
            }

            $referrer = User::find($referral->referrer_user_id);
            $referred = User::find($referral->referred_user_id);
            if (! $referrer) {
                return null;
            }

            $type = ($settings['referral_coupon_type'] ?? 'flat') === 'percentage' ? 'percentage' : 'flat';
            $value = max(1.0, (float) ($settings['referral_coupon_value'] ?? 200));
            if ($type === 'percentage') {
                $value = min(100.0, $value);
            }

            $maxDiscountRaw = $settings['referral_coupon_max_discount'] ?? '';
            $maxDiscount = ($type === 'percentage' && $maxDiscountRaw !== '' && is_numeric($maxDiscountRaw) && (float) $maxDiscountRaw > 0)
                ? round((float) $maxDiscountRaw, 2)
                : null;
            $minSpend = max(0.0, (float) ($settings['referral_coupon_min_spend'] ?? 0));
            $expiryDays = max(1, (int) ($settings['referral_coupon_expiry_days'] ?? 30));

            do {
                $couponCode = 'REF'.strtoupper(Str::random(7));
            } while (Coupon::where('code', $couponCode)->exists());

            $discountLabel = $type === 'percentage'
                ? rtrim(rtrim(number_format($value, 2), '0'), '.').'% OFF'
                : '₹'.number_format($value, 0).' OFF';

            $coupon = Coupon::create([
                'code' => $couponCode,
                'title' => "Referral Reward ({$discountLabel})",
                'description' => $referred
                    ? "Earned for referring {$referred->name}"
                    : 'Referral reward coupon',
                'type' => $type,
                'value' => $value,
                'max_discount' => $maxDiscount,
                'min_spend' => $minSpend,
                'starts_at' => now(),
                'expires_at' => now()->addDays($expiryDays),
                'usage_limit' => 1,
                'per_user_limit' => 1,
                'used_count' => 0,
                'target_user_ids' => [(int) $referrer->id],
                'auto_apply' => false,
                'show_on_checkout' => true,
                'is_active' => true,
            ]);

            $referral->forceFill([
                'status' => Referral::STATUS_REWARDED,
                'qualifying_booking_id' => $booking->id,
                'reward_coupon_id' => $coupon->id,
                'rewarded_at' => now(),
            ])->save();

            return [$referrer, $referred, $coupon];
        });

        if (! $rewarded) {
            return null;
        }

        [$referrer, $referred, $coupon] = $rewarded;
        $this->notifications->referralRewardIssued($referrer, $coupon, $referred);

        return $coupon;
    }

    /**
     * Summary payload for a user's profile / referral dashboard.
     *
     * @return array<string, mixed>
     */
    public function summaryForUser(User $user): array
    {
        $code = $user->ensureReferralCode() ?? '';
        $settings = PlatformSetting::referralSettings();

        $referrals = Schema::hasTable('referrals')
            ? Referral::with(['referred:id,name', 'rewardCoupon'])
                ->where('referrer_user_id', $user->id)
                ->latest('id')
                ->get()
            : collect();

        return [
            'enabled' => ($settings['referral_enabled'] ?? '1') === '1',
            'referral_code' => $code,
            'referral_link' => $code !== '' ? url('/?ref='.urlencode($code)) : url('/'),
            'settings' => $settings,
            'total_referred' => $referrals->count(),
            'rewarded_count' => $referrals->where('status', Referral::STATUS_REWARDED)->count(),
            'referrals' => $referrals->map(function (Referral $r) {
                $c = $r->rewardCoupon;

                return [
                    'id' => $r->id,
                    'referred_name' => $r->referred?->name ?? 'Friend',
                    'status' => $r->status,
                    'created_at' => $r->created_at?->format('d M Y'),
                    'rewarded_at' => $r->rewarded_at?->format('d M Y'),
                    'coupon' => $c ? [
                        'code' => $c->code,
                        'type' => $c->type,
                        'value' => (float) $c->value,
                        'min_spend' => (float) ($c->min_spend ?? 0),
                        'expires_at' => $c->expires_at?->format('d M Y'),
                        'redeemable' => $c->isRedeemableAt(),
                        'used_count' => (int) $c->used_count,
                    ] : null,
                ];
            })->values()->all(),
        ];
    }
}
