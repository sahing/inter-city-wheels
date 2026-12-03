<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Referral extends Model
{
    public const STATUS_REGISTERED = 'registered';

    public const STATUS_QUALIFIED = 'qualified';

    public const STATUS_REWARDED = 'rewarded';

    protected $fillable = [
        'referrer_user_id',
        'referred_user_id',
        'referral_code',
        'status',
        'qualifying_booking_id',
        'reward_coupon_id',
        'rewarded_at',
    ];

    protected $casts = [
        'rewarded_at' => 'datetime',
    ];

    public function referrer()
    {
        return $this->belongsTo(User::class, 'referrer_user_id');
    }

    public function referred()
    {
        return $this->belongsTo(User::class, 'referred_user_id');
    }

    public function qualifyingBooking()
    {
        return $this->belongsTo(Booking::class, 'qualifying_booking_id');
    }

    public function rewardCoupon()
    {
        return $this->belongsTo(Coupon::class, 'reward_coupon_id');
    }
}
