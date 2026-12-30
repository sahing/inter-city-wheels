<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class AbandonedCart extends Model
{
    use HasFactory;

    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_ABANDONED = 'abandoned';
    public const STATUS_CONTACTED = 'contacted';
    public const STATUS_CONVERTED = 'converted';
    public const STATUS_DISMISSED = 'dismissed';

    /** Minutes of inactivity before an in-progress cart counts as abandoned. */
    public const STALE_AFTER_MINUTES = 15;

    public const STAGE_LABELS = [
        'route_search' => 'Step 1: Route Search & Fare Check',
        'vehicle_selection' => 'Step 2: Vehicle Selection',
        'checkout_details' => 'Step 3: Passenger & Checkout',
        'login_gate' => 'Login Gate (Before Payment)',
        'payment_method' => 'Payment Method Modal',
        'upi_qr' => 'UPI QR / App Screen',
        'upi_utr' => 'UPI UTR Entry Screen',
        'berth_selection' => 'Sleeper Berth Checkout',
    ];

    protected $guarded = [];

    protected $casts = [
        'current_step' => 'integer',
        'furthest_step' => 'integer',
        'distance_km' => 'integer',
        'estimated_total' => 'float',
        'cart_payload' => 'array',
        'converted_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'abandoned_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function convertedBooking()
    {
        return $this->belongsTo(Booking::class, 'converted_booking_id');
    }

    public function scopeUnconverted(Builder $query): Builder
    {
        return $query->whereIn('status', [
            self::STATUS_ABANDONED,
            self::STATUS_IN_PROGRESS,
            self::STATUS_CONTACTED,
        ]);
    }

    public function scopeEffectivelyAbandoned(Builder $query, ?Carbon $cutoff = null): Builder
    {
        $cutoff ??= now()->subMinutes(self::STALE_AFTER_MINUTES);

        return $query->where(function (Builder $q) use ($cutoff) {
            $q->where('status', self::STATUS_ABANDONED)
                ->orWhere(function (Builder $stale) use ($cutoff) {
                    $stale->where('status', self::STATUS_IN_PROGRESS)
                        ->where(function (Builder $time) use ($cutoff) {
                            $time->whereNull('last_activity_at')
                                ->orWhere('last_activity_at', '<=', $cutoff);
                        });
                });
        });
    }

    public function effectiveStatus(?Carbon $cutoff = null): string
    {
        if ($this->status !== self::STATUS_IN_PROGRESS) {
            return (string) $this->status;
        }

        $cutoff ??= now()->subMinutes(self::STALE_AFTER_MINUTES);
        if (! $this->last_activity_at || $this->last_activity_at->lte($cutoff)) {
            return self::STATUS_ABANDONED;
        }

        return self::STATUS_IN_PROGRESS;
    }

    public function stageLabel(): string
    {
        $stage = (string) ($this->abandonment_stage ?? '');

        return self::STAGE_LABELS[$stage] ?? ($stage !== '' ? ucwords(str_replace('_', ' ', $stage)) : 'Checkout');
    }

    public function presentForAdmin(bool $includeFullPayload = false): array
    {
        $effective = $this->effectiveStatus();
        $phone = trim((string) ($this->customer_phone ?: ($this->user?->phone ?? '')));
        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
        $waPhone = strlen($digits) === 10 ? '91'.$digits : $digits;
        $routeText = $this->route_summary ?: trim(($this->from_city ?: '').($this->to_city ? ' → '.$this->to_city : ''));
        $payload = is_array($this->cart_payload) ? $this->cart_payload : [];
        $rawHistory = is_array($payload['stage_history'] ?? null) ? $payload['stage_history'] : [];
        $stageHistory = collect($rawHistory)->map(function ($entry) {
            $stg = (string) ($entry['stage'] ?? '');

            return [
                'stage' => $stg,
                'label' => self::STAGE_LABELS[$stg] ?? ($stg !== '' ? ucwords(str_replace('_', ' ', $stg)) : 'Checkout'),
                'step' => (int) ($entry['step'] ?? 1),
                'at' => $entry['at'] ?? null,
            ];
        })->values()->all();

        if ($stageHistory === [] && $this->abandonment_stage) {
            $stageHistory[] = [
                'stage' => (string) $this->abandonment_stage,
                'label' => $this->stageLabel(),
                'step' => (int) $this->furthest_step,
                'at' => ($this->abandoned_at ?? $this->last_activity_at ?? $this->created_at)?->toIso8601String(),
            ];
        }

        $data = [
            'id' => $this->id,
            'cart_token' => $this->cart_token,
            'user_id' => $this->user_id,
            'is_guest' => $this->user_id === null,
            'status' => $this->status,
            'effective_status' => $effective,
            'service_type' => $this->service_type,
            'trip_type' => $this->trip_type,
            'current_step' => (int) $this->current_step,
            'furthest_step' => (int) $this->furthest_step,
            'abandonment_stage' => $this->abandonment_stage,
            'stage_label' => $this->stageLabel(),
            'stage_history' => $stageHistory,
            'from_city' => $this->from_city,
            'to_city' => $this->to_city,
            'route_summary' => $routeText !== '' ? $routeText : 'Unspecified Route',
            'pickup_location' => $this->pickup_location,
            'drop_location' => $this->drop_location,
            'departure_time' => $this->departure_time,
            'return_time' => $this->return_time,
            'fleet_category' => $this->fleet_category,
            'local_package' => $this->local_package,
            'distance_km' => $this->distance_km,
            'estimated_total' => round((float) $this->estimated_total, 2),
            'coupon_code' => $this->coupon_code,
            'payment_mode' => $this->payment_mode,
            'payment_channel' => $this->payment_channel,
            'customer_name' => $this->customer_name ?: ($this->user?->name ?? 'Guest Visitor'),
            'customer_phone' => $phone !== '' ? $phone : null,
            'customer_email' => $this->customer_email ?: ($this->user?->email ?? null),
            'whatsapp_phone' => strlen($waPhone) >= 10 ? $waPhone : null,
            'has_contact' => $phone !== '' || trim((string) ($this->customer_email ?: ($this->user?->email ?? ''))) !== '',
            'admin_notes' => $this->admin_notes,
            'converted_booking_id' => $this->converted_booking_id,
            'converted_booking_ref' => $this->convertedBooking?->booking_reference,
            'converted_at' => $this->converted_at?->toIso8601String(),
            'last_activity_at' => $this->last_activity_at?->toIso8601String(),
            'last_activity_human' => $this->last_activity_at?->diffForHumans() ?? $this->updated_at?->diffForHumans(),
            'abandoned_at' => $this->abandoned_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'created_at_formatted' => $this->created_at?->format('d M Y, h:i A'),
        ];

        if ($includeFullPayload) {
            $data['cart_payload'] = $this->cart_payload ?? [];
            $data['ip_address'] = $this->ip_address;
            $data['user_agent'] = $this->user_agent;
        }

        return $data;
    }
}
