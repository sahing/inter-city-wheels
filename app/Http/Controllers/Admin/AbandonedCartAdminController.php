<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\InvalidBookingTransition;
use App\Http\Controllers\Controller;
use App\Models\AbandonedCart;
use App\Models\Booking;
use App\Models\Driver;
use App\Models\EmailLog;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\BiddingService;
use App\Services\BookingReferenceGenerator;
use App\Services\BookingWorkflow;
use App\Services\NotificationService;
use App\Support\IndianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class AbandonedCartAdminController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $cutoff = now()->subMinutes(AbandonedCart::STALE_AFTER_MINUTES);
        $query = AbandonedCart::with(['user', 'convertedBooking'])
            ->orderByDesc('last_activity_at')
            ->orderByDesc('id');

        $status = strtolower(trim((string) $request->query('status', 'unconverted')));
        if ($status === 'unconverted') {
            $query->unconverted();
        } elseif ($status === 'abandoned') {
            $query->effectivelyAbandoned($cutoff);
        } elseif ($status === 'in_progress') {
            $query->where('status', AbandonedCart::STATUS_IN_PROGRESS)
                ->where('last_activity_at', '>', $cutoff);
        } elseif (in_array($status, [
            AbandonedCart::STATUS_CONTACTED,
            AbandonedCart::STATUS_CONVERTED,
            AbandonedCart::STATUS_DISMISSED,
        ], true)) {
            $query->where('status', $status);
        }

        if ($request->filled('stage') && $request->query('stage') !== 'all') {
            $query->where('abandonment_stage', (string) $request->query('stage'));
        }

        if ($request->filled('trip_type') && $request->query('trip_type') !== 'all') {
            $tripType = (string) $request->query('trip_type');
            if ($tripType === 'bus') {
                $query->where('service_type', 'bus');
            } else {
                $query->where('trip_type', $tripType);
            }
        }

        if ($request->boolean('has_contact')) {
            $query->where(function ($q) {
                $q->where(function ($phone) {
                    $phone->whereNotNull('customer_phone')->where('customer_phone', '!=', '');
                })->orWhere(function ($email) {
                    $email->whereNotNull('customer_email')->where('customer_email', '!=', '');
                });
            });
        }

        if ($request->filled('search')) {
            $s = trim((string) $request->query('search'));
            $query->where(function ($q) use ($s) {
                $q->where('customer_name', 'like', "%{$s}%")
                    ->orWhere('customer_phone', 'like', "%{$s}%")
                    ->orWhere('customer_email', 'like', "%{$s}%")
                    ->orWhere('route_summary', 'like', "%{$s}%")
                    ->orWhere('from_city', 'like', "%{$s}%")
                    ->orWhere('to_city', 'like', "%{$s}%")
                    ->orWhere('pickup_location', 'like', "%{$s}%")
                    ->orWhere('drop_location', 'like', "%{$s}%")
                    ->orWhere('fleet_category', 'like', "%{$s}%")
                    ->orWhere('cart_token', 'like', "%{$s}%");
            });
        }

        $perPage = max(5, min(100, (int) $request->query('per_page', 20)));
        $paginator = $query->paginate($perPage);

        $carts = collect($paginator->items())
            ->map(fn (AbandonedCart $cart) => $cart->presentForAdmin(false))
            ->values();

        return response()->json([
            'success' => true,
            'carts' => $carts,
            'stats' => self::computeStats($cutoff),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show($id): JsonResponse
    {
        $cart = AbandonedCart::with(['user', 'convertedBooking'])->findOrFail($id);

        return response()->json([
            'success' => true,
            'cart' => $cart->presentForAdmin(true),
        ]);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $cart = AbandonedCart::with(['user', 'convertedBooking'])->findOrFail($id);

        $validated = $request->validate([
            'status' => 'nullable|string|in:abandoned,in_progress,contacted,dismissed',
            'admin_notes' => 'nullable|string|max:2000',
        ]);

        if (isset($validated['status']) && $cart->status !== AbandonedCart::STATUS_CONVERTED) {
            $cart->status = $validated['status'];
            if ($validated['status'] === AbandonedCart::STATUS_ABANDONED && ! $cart->abandoned_at) {
                $cart->abandoned_at = now();
            }
        }

        if (array_key_exists('admin_notes', $validated)) {
            $cart->admin_notes = $validated['admin_notes'] !== null ? trim((string) $validated['admin_notes']) : null;
        }

        $cart->save();

        return response()->json([
            'success' => true,
            'message' => 'Abandoned cart log updated.',
            'cart' => $cart->fresh(['user', 'convertedBooking'])->presentForAdmin(true),
            'stats' => self::computeStats(),
        ]);
    }

    public function destroy($id): JsonResponse
    {
        $cart = AbandonedCart::findOrFail($id);
        $cart->delete();

        return response()->json([
            'success' => true,
            'message' => 'Abandoned cart log deleted.',
            'stats' => self::computeStats(),
        ]);
    }

    public function clear(Request $request): JsonResponse
    {
        $scope = strtolower(trim((string) $request->query('scope', 'dismissed')));

        $deleted = match ($scope) {
            'converted' => AbandonedCart::where('status', AbandonedCart::STATUS_CONVERTED)->delete(),
            'all' => AbandonedCart::query()->delete(),
            default => AbandonedCart::where('status', AbandonedCart::STATUS_DISMISSED)->delete(),
        };

        return response()->json([
            'success' => true,
            'deleted' => $deleted,
            'message' => $deleted > 0 ? "Cleared {$deleted} abandoned cart record(s)." : 'No matching records to clear.',
            'stats' => self::computeStats(),
        ]);
    }

    public function sendRecoveryEmail(Request $request, $id): JsonResponse
    {
        $cart = AbandonedCart::with(['user', 'convertedBooking'])->findOrFail($id);

        $validated = $request->validate([
            'email' => 'required|email|max:150',
            'subject' => 'required|string|max:200',
            'message' => 'required|string|max:4000',
        ]);

        $toEmail = strtolower(trim((string) $validated['email']));
        $subject = trim((string) $validated['subject']);
        $bodyText = trim((string) $validated['message']);
        $recipientName = $cart->customer_name ?: ($cart->user?->name ?? 'Traveller');

        try {
            Mail::raw($bodyText, function ($mail) use ($toEmail, $recipientName, $subject) {
                $mail->to($toEmail, $recipientName)->subject($subject);
            });

            EmailLog::record([
                'event' => 'abandoned_cart.recovery',
                'event_label' => 'Abandoned Cart Recovery Email',
                'status' => EmailLog::STATUS_SENT,
                'recipient_user_id' => $cart->user_id,
                'recipient_name' => $recipientName,
                'recipient_email' => $toEmail,
                'subject' => $subject,
                'body_text' => $bodyText,
                'mailer' => (string) config('mail.default', 'log'),
                'from_address' => (string) config('mail.from.address', ''),
                'meta' => [
                    'abandoned_cart_id' => $cart->id,
                    'abandonment_stage' => $cart->abandonment_stage,
                    'triggered_by' => auth()->user()?->name ?? 'Admin',
                ],
            ]);
        } catch (Throwable $e) {
            Log::warning('Abandoned cart recovery email failed.', [
                'cart_id' => $cart->id,
                'email' => $toEmail,
                'error' => $e->getMessage(),
            ]);

            EmailLog::record([
                'event' => 'abandoned_cart.recovery',
                'event_label' => 'Abandoned Cart Recovery Email',
                'status' => EmailLog::STATUS_FAILED,
                'recipient_user_id' => $cart->user_id,
                'recipient_name' => $recipientName,
                'recipient_email' => $toEmail,
                'subject' => $subject,
                'body_text' => $bodyText,
                'mailer' => (string) config('mail.default', 'log'),
                'from_address' => (string) config('mail.from.address', ''),
                'error_message' => $e->getMessage(),
                'meta' => ['abandoned_cart_id' => $cart->id],
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Could not send email: '.$e->getMessage(),
            ], 500);
        }

        if (! $cart->customer_email) {
            $cart->customer_email = $toEmail;
        }
        if (! in_array($cart->status, [AbandonedCart::STATUS_CONVERTED, AbandonedCart::STATUS_DISMISSED], true)) {
            $cart->status = AbandonedCart::STATUS_CONTACTED;
        }
        $notePrefix = $cart->admin_notes ? trim($cart->admin_notes)."\n" : '';
        $cart->admin_notes = $notePrefix.'['.now()->format('d M h:i A')."] Recovery email sent to {$toEmail}.";
        $cart->save();

        return response()->json([
            'success' => true,
            'message' => "Recovery email sent to {$toEmail}.",
            'cart' => $cart->fresh(['user', 'convertedBooking'])->presentForAdmin(true),
            'stats' => self::computeStats(),
        ]);
    }

    public function convertToBooking(
        Request $request,
        $id,
        BookingWorkflow $workflow,
        BookingReferenceGenerator $references,
        BiddingService $bidding,
        NotificationService $notifications
    ): JsonResponse {
        $cart = AbandonedCart::with(['user', 'convertedBooking'])->findOrFail($id);

        if ($cart->status === AbandonedCart::STATUS_CONVERTED && $cart->converted_booking_id) {
            return response()->json([
                'success' => false,
                'message' => 'This cart has already been converted to booking '.($cart->convertedBooking?->booking_reference ?? '#'.$cart->converted_booking_id).'.',
            ], 422);
        }

        $validated = $request->validate([
            'customer_name' => 'required|string|max:120',
            'customer_phone' => 'required|string|max:25',
            'customer_email' => 'nullable|email|max:150',
            'service_type' => 'nullable|in:cab,bus',
            'trip_type' => 'nullable|string|in:oneway,roundtrip,local,airport',
            'from_city' => 'required|string|max:150',
            'to_city' => 'required|string|max:150',
            'pickup_location' => 'required|string|max:255',
            'drop_location' => 'required|string|max:255',
            'departure_time' => 'nullable|string|max:80',
            'cab_type' => 'nullable|string|max:40',
            'total_amount' => 'required|numeric|min:0|max:9999999',
            'payment_mode' => 'nullable|string|in:cash,full_online,part_pay,full_upi',
            'status' => 'nullable|string',
            'assigned_driver_id' => 'nullable|integer|exists:drivers,id',
            'notes' => 'nullable|string|max:1000',
        ]);

        $serviceType = $validated['service_type'] ?? ($cart->service_type ?: 'cab');
        $tripType = $validated['trip_type'] ?? (in_array($cart->trip_type, ['oneway', 'roundtrip', 'local', 'airport'], true) ? $cart->trip_type : 'oneway');
        $totalAmount = round((float) $validated['total_amount'], 2);
        $paymentMode = $validated['payment_mode'] ?? ($cart->payment_mode ?: 'cash');
        $assignedDriverId = $validated['assigned_driver_id'] ?? null;

        $requestedStatus = $validated['status']
            ?? ($assignedDriverId ? BookingWorkflow::DRIVER_ASSIGNED : BookingWorkflow::CONFIRMED);

        if (! BookingWorkflow::isKnownStatus($requestedStatus)) {
            return response()->json([
                'success' => false,
                'message' => 'Unknown booking status "'.$requestedStatus.'".',
            ], 422);
        }

        $tz = (string) config('app.timezone', 'UTC');
        $departureFormatted = now($tz)->addHours(2)->format('Y-m-d H:i:s');
        $rawDeparture = trim((string) ($validated['departure_time'] ?? $cart->departure_time ?? ''));
        if ($rawDeparture !== '') {
            try {
                $departureFormatted = Carbon::parse($rawDeparture, $tz)->setTimezone($tz)->format('Y-m-d H:i:s');
            } catch (Throwable) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please enter a valid pickup date & time.',
                ], 422);
            }
        }

        $cleanPhone = IndianPhone::format($validated['customer_phone']);
        $cleanEmail = isset($validated['customer_email']) && trim((string) $validated['customer_email']) !== ''
            ? strtolower(trim((string) $validated['customer_email']))
            : null;

        $customerUserId = $cart->user_id;
        if (! $customerUserId && $cleanEmail) {
            $customerUserId = User::where('role', 'customer')
                ->whereRaw('LOWER(email) = ?', [$cleanEmail])
                ->value('id');
        }
        if (! $customerUserId) {
            $digits = preg_replace('/[^0-9]/', '', $cleanPhone) ?? '';
            $last10 = strlen($digits) >= 10 ? substr($digits, -10) : '';
            if ($last10 !== '') {
                $customerUserId = User::where('role', 'customer')
                    ->where('phone', 'like', '%'.$last10)
                    ->value('id');
            }
        }

        $payConfig = PlatformSetting::paymentSettings();
        $advPct = max(1.0, min(99.0, (float) ($payConfig['payment_advance_pct'] ?? 20)));
        [$advancePct, $advanceAmount, $balanceAmount] = match ($paymentMode) {
            'part_pay' => [
                $advPct,
                $adv = round($totalAmount * ($advPct / 100), 2),
                round(max(0.0, $totalAmount - $adv), 2),
            ],
            'cash' => [0.0, 0.0, $totalAmount],
            default => [100.0, $totalAmount, 0.0],
        };

        $payload = is_array($cart->cart_payload) ? $cart->cart_payload : [];
        $cabType = ! empty($validated['cab_type'])
            ? strtolower(trim((string) $validated['cab_type']))
            : ($cart->fleet_category ? strtolower(trim((string) $cart->fleet_category)) : 'sedan');

        $selectedUnits = $serviceType === 'bus'
            ? (! empty($payload['selected_berths']) && is_array($payload['selected_berths']) ? $payload['selected_berths'] : ['Sleeper Seat'])
            : [$cabType];

        $attributes = [
            'booking_reference' => $references->generate(),
            'customer_user_id' => $customerUserId,
            'service_type' => $serviceType,
            'trip_type' => $tripType,
            'route_summary' => trim($validated['from_city']).' → '.trim($validated['to_city']),
            'pickup_location' => trim($validated['pickup_location']),
            'drop_location' => trim($validated['drop_location']),
            'local_stops' => ! empty($payload['local_stops']) && is_array($payload['local_stops']) ? $payload['local_stops'] : null,
            'departure_time' => $departureFormatted,
            'customer_name' => trim($validated['customer_name']),
            'customer_phone' => $cleanPhone,
            'customer_email' => $cleanEmail,
            'selected_units' => $selectedUnits,
            'booked_distance_km' => (int) ($cart->distance_km ?? 0),
            'actual_distance_km' => (int) ($cart->distance_km ?? 0),
            'base_fare' => $totalAmount,
            'toll_fare' => 0,
            'addon_fare' => 0,
            'discount_fare' => 0,
            'total_amount' => $totalAmount,
            'payment_mode' => $paymentMode,
            'advance_percentage' => $advancePct,
            'advance_amount' => $advanceAmount,
            'balance_amount' => $balanceAmount,
            'payment_gateway' => $paymentMode === 'full_upi' ? 'upi_manual' : 'manual',
            'payment_status' => $paymentMode === 'cash' ? 'pay_on_pickup' : 'pending',
            'payment_collection_by' => in_array($paymentMode, ['cash', 'part_pay'], true) ? 'driver' : 'platform',
            'payment_notes' => 'Manually converted by Admin from Abandoned Cart #'.$cart->id.($validated['notes'] ? ' | '.trim($validated['notes']) : ''),
            'start_otp' => $references->startOtp(),
            'assigned_driver_id' => $assignedDriverId,
            'dynamic_fields_data' => is_array($payload['dynamic_fields'] ?? null) ? $payload['dynamic_fields'] : [],
        ];

        try {
            $booking = $workflow->create($attributes, $requestedStatus, [
                'assigned_driver_id' => $assignedDriverId,
            ]);
        } catch (InvalidBookingTransition $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        if ($serviceType === 'cab' && ! $booking->assigned_driver_id) {
            $bidding->openForNewBooking($booking);
        }

        $booking->load('driver');
        $notifications->bookingCreated($booking, 'admin');
        if ($booking->driver) {
            $notifications->driverAllotted($booking, $booking->driver);
        }

        $notePrefix = $cart->admin_notes ? trim($cart->admin_notes)."\n" : '';
        $cart->forceFill([
            'status' => AbandonedCart::STATUS_CONVERTED,
            'converted_booking_id' => $booking->id,
            'converted_at' => now(),
            'user_id' => $customerUserId ?? $cart->user_id,
            'customer_name' => $booking->customer_name,
            'customer_phone' => $booking->customer_phone,
            'customer_email' => $booking->customer_email ?: $cart->customer_email,
            'admin_notes' => $notePrefix.'['.now()->format('d M h:i A')."] Manually converted to Booking {$booking->booking_reference} by ".(auth()->user()?->name ?? 'Admin').'.',
        ])->save();

        return response()->json([
            'success' => true,
            'message' => "Cart converted to Booking {$booking->booking_reference}!",
            'booking' => $booking,
            'cart' => $cart->fresh(['user', 'convertedBooking'])->presentForAdmin(true),
            'stats' => self::computeStats(),
        ], 201);
    }

    public static function computeStats($cutoff = null): array
    {
        $cutoff ??= now()->subMinutes(AbandonedCart::STALE_AFTER_MINUTES);

        $total = AbandonedCart::count();
        $unconverted = AbandonedCart::unconverted()->count();
        $abandoned = AbandonedCart::effectivelyAbandoned($cutoff)->count();
        $live = AbandonedCart::where('status', AbandonedCart::STATUS_IN_PROGRESS)
            ->where('last_activity_at', '>', $cutoff)
            ->count();
        $contacted = AbandonedCart::where('status', AbandonedCart::STATUS_CONTACTED)->count();
        $converted = AbandonedCart::where('status', AbandonedCart::STATUS_CONVERTED)->count();
        $dismissed = AbandonedCart::where('status', AbandonedCart::STATUS_DISMISSED)->count();

        $withContact = AbandonedCart::unconverted()
            ->where(function ($q) {
                $q->where(function ($phone) {
                    $phone->whereNotNull('customer_phone')->where('customer_phone', '!=', '');
                })->orWhere(function ($email) {
                    $email->whereNotNull('customer_email')->where('customer_email', '!=', '');
                });
            })
            ->count();

        $potentialRevenue = (float) AbandonedCart::unconverted()->sum('estimated_total');
        $denominator = $unconverted + $converted;
        $conversionRate = $denominator > 0 ? round(($converted / $denominator) * 100, 1) : 0.0;

        return [
            'total' => $total,
            'unconverted' => $unconverted,
            'abandoned' => $abandoned,
            'in_progress' => $live,
            'contacted' => $contacted,
            'converted' => $converted,
            'dismissed' => $dismissed,
            'with_contact' => $withContact,
            'potential_revenue' => round($potentialRevenue, 2),
            'conversion_rate' => $conversionRate,
        ];
    }
}
