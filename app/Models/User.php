<?php

namespace App\Models;

use Illuminate\Auth\MustVerifyEmail as MustVerifyEmailTrait;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, MustVerifyEmailTrait, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'phone',
        'avatar',
        'auth_provider',
        'auth_provider_id',
        'firebase_id',
        'referral_code',
        'referred_by_user_id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isDriver(): bool
    {
        return $this->role === 'driver';
    }

    public function isCustomer(): bool
    {
        return $this->role === 'customer';
    }

    public function travellers()
    {
        return $this->hasMany(CustomerTraveller::class)->orderByDesc('is_default')->orderBy('id');
    }

    public function referralsMade()
    {
        return $this->hasMany(Referral::class, 'referrer_user_id')->latest('id');
    }

    public function referredBy()
    {
        return $this->belongsTo(User::class, 'referred_by_user_id');
    }

    public function referralRecord()
    {
        return $this->hasOne(Referral::class, 'referred_user_id');
    }

    public function ensureReferralCode(): ?string
    {
        if (! Schema::hasColumn('users', 'referral_code')) {
            return null;
        }

        $existing = trim((string) ($this->referral_code ?? ''));
        if ($existing !== '') {
            return $existing;
        }

        do {
            $candidate = 'ICWREF'.strtoupper(Str::random(6));
        } while (static::where('referral_code', $candidate)->exists());

        $this->forceFill(['referral_code' => $candidate])->save();

        return $candidate;
    }

    /**
     * The driver profile that belongs to this account.
     *
     * Registrations create the Driver row with the same phone number, so phone
     * is the join key. A driver account with no profile returns null and the
     * driver endpoints refuse it rather than guessing.
     */
    public function driver()
    {
        return $this->hasOne(Driver::class, 'phone', 'phone');
    }

    /**
     * Resolve this account's driver profile, tolerating the phone formats the
     * platform has stored over time ("+91 98220 11920", "9822011920", ...).
     */
    public function driverProfile(): ?Driver
    {
        $driver = $this->driver()->first();

        if ($driver) {
            return $driver;
        }

        $digits = preg_replace('/[^0-9]/', '', (string) $this->phone) ?? '';
        $lastTen = substr($digits, -10);

        if (strlen($lastTen) !== 10) {
            return null;
        }

        $byLike = Driver::where('phone', 'like', '%'.$lastTen.'%')->first();
        if ($byLike) {
            return $byLike;
        }

        return Driver::whereRaw(
            "REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', '') LIKE ?",
            ['%'.$lastTen]
        )->first();
    }

    public static function findByFirebaseId(?string $firebaseId): ?self
    {
        if (empty($firebaseId)) {
            return null;
        }

        return static::where('firebase_id', $firebaseId)
            ->orWhere(function ($query) use ($firebaseId) {
                $query->where('auth_provider', 'firebase')
                    ->where('auth_provider_id', $firebaseId);
            })->first();
    }
}
