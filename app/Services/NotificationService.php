<?php

namespace App\Services;

use App\Models\BiddingSession;
use App\Models\Booking;
use App\Models\BookingModification;
use App\Models\Coupon;
use App\Models\Driver;
use App\Models\DriverPayoutRequest;
use App\Models\DriverVehicle;
use App\Models\EmailLog;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Notifications\PlatformAlertNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Throwable;

class NotificationService
{
    /**
     * @var array{target: string, triggered_by: string}|null
     */
    private ?array $resendContext = null;

    private bool $suppressCustomerEmail = false;

    public function withoutCustomerEmail(callable $callback): mixed
    {
        $prev = $this->suppressCustomerEmail;
        $this->suppressCustomerEmail = true;

        try {
            return $callback();
        } finally {
            $this->suppressCustomerEmail = $prev;
        }
    }
    public function bookingCreated(Booking $booking, string $source = 'customer', array $beyondCities = []): void
    {
        $booking->loadMissing('customer', 'driver');

        $fare = '₹'.number_format((float) $booking->total_amount);
        $departure = $booking->departure_time
            ? $booking->departure_time->format('d M Y, h:i A')
            : 'Scheduled Departure';
        $isManualUpi = $booking->payment_gateway === 'upi_manual' || $booking->payment_mode === 'full_upi';
        $paymentLine = match ($booking->payment_mode) {
            'part_pay' => 'Payment: '.((float) $booking->advance_percentage).'% Advance (₹'.number_format((float) $booking->advance_amount).')'
                .($isManualUpi && $booking->upi_utr ? " via Manual UPI (UTR {$booking->upi_utr} • Pending Verification)" : '')
                .' • Balance ₹'.number_format((float) $booking->balance_amount).' to Driver',
            'full_upi' => $booking->payment_collection_by === 'driver'
                ? "Payment: Full UPI ({$fare}) — Driver to collect on completion"
                : ($booking->upi_utr
                    ? "Payment: Full UPI ({$fare}) — UTR {$booking->upi_utr} (Pending Admin Confirmation)"
                    : "Payment: Full UPI ({$fare}) — Awaiting UTR / Admin Confirmation"),
            'cash' => "Payment: Pay Cash / UPI to Chauffeur ({$fare})",
            default => $isManualUpi
                ? ($booking->upi_utr
                    ? "Payment: Full Payment via Manual UPI ({$fare}) — UTR {$booking->upi_utr} (Pending Admin Confirmation)"
                    : "Payment: Full Payment via Manual UPI ({$fare}) — Awaiting UTR / Admin Confirmation")
                : "Payment: Full Online ({$fare})",
        };

        $ticketUrl = URL::temporarySignedRoute(
            'api.bookings.show',
            now()->addDays(7),
            ['reference' => $booking->booking_reference]
        );

        $isBeyondRegion = (bool) $booking->is_beyond_region;
        $customerFocus = $isBeyondRegion
            ? 'status'
            : ($isManualUpi && ! $booking->upi_utr && $booking->payment_collection_by !== 'driver'
                ? 'payment'
                : 'otp');
        $customerBookingUrl = url('/?tab=my-bookings&booking='.urlencode((string) $booking->booking_reference).'&focus='.$customerFocus);

        $customerTitle = $isBeyondRegion
            ? "Booking Request Recorded (Unconfirmed · Beyond Region): {$booking->booking_reference}"
            : "Booking Confirmed: {$booking->booking_reference}";
        $customerBody = $isBeyondRegion
            ? "Your {$booking->service_type} request ({$booking->route_summary}) for {$fare} has been logged, but this route lies beyond our regional area. Ride confirmation and vehicle availability are NOT guaranteed."
            : "Your {$booking->service_type} trip ({$booking->route_summary}) for {$fare} has been recorded.";
        $customerLines = [
            "Reference: {$booking->booking_reference}",
            "Route: {$booking->route_summary}",
            "Pickup: {$booking->pickup_location}",
            "Drop: {$booking->drop_location}",
            "Departure: {$departure}",
            "Estimated Fare: {$fare}",
            $paymentLine,
            "Ride Start OTP: {$booking->start_otp}",
        ];
        if ($isBeyondRegion) {
            $customerLines[] = 'Availability Status: NOT Confirmed / NOT Guaranteed (Beyond Regional Service Area)';
        }

        $customerNotification = new PlatformAlertNotification(
            event: 'booking.created',
            title: $customerTitle,
            message: $customerBody,
            category: 'booking',
            meta: [
                'booking_id' => $booking->id,
                'booking_reference' => $booking->booking_reference,
                'route_summary' => $booking->route_summary,
                'pickup' => $booking->pickup_location,
                'drop' => $booking->drop_location,
                'departure' => $departure,
                'fare' => $fare,
                'otp' => $booking->start_otp,
                'payment_info' => $paymentLine,
                'status' => $booking->status,
                'is_beyond_region' => $isBeyondRegion,
                'availability_status' => $booking->availability_status ?? ($isBeyondRegion ? 'unconfirmed' : 'guaranteed'),
                'total_amount' => (float) $booking->total_amount,
                'payment_mode' => $booking->payment_mode,
                'advance_amount' => $booking->advance_amount,
                'balance_amount' => $booking->balance_amount,
                'start_otp' => $booking->start_otp,
                'tab' => 'my-bookings',
                'focus' => $customerFocus,
            ],
            lines: $customerLines,
            actionLabel: 'View Booking Details',
            actionUrl: $customerBookingUrl,
            sendEmail: PlatformSetting::isEmailEventEnabled('booking.created'),
        );

        $this->notifyBookingCustomer($booking, $customerNotification);

        $adminLines = [
            "Reference: {$booking->booking_reference}",
            "Customer: {$booking->customer_name} ({$booking->customer_phone})",
            "Route: {$booking->route_summary}",
            "Departure: {$departure}",
            "Total Fare: {$fare}",
            "Current Status: {$booking->status}",
        ];
        if ($isBeyondRegion) {
            $adminLines[] = 'Region Notice: Outside regional area — Ride NOT confirmed / availability unverified.';
            if ($beyondCities !== []) {
                $adminLines[] = 'Out-of-Region City Queue: '.implode(', ', $beyondCities).' (Pending Admin Approval to add to City List).';
            }
        }

        $beyondSummary = $beyondCities !== [] ? ' Out-of-region area(s) queued for city approval: '.implode(', ', $beyondCities).'.' : '';

        $adminNotification = new PlatformAlertNotification(
            event: 'booking.created',
            title: $isBeyondRegion
                ? "Out-of-Region Request {$booking->booking_reference} ({$fare})"
                : "New Booking {$booking->booking_reference} ({$fare})",
            message: $isBeyondRegion
                ? "{$booking->customer_name} requested an out-of-region route ({$booking->route_summary}) via {$source}. Ride is unconfirmed.{$beyondSummary}"
                : "{$booking->customer_name} booked {$booking->route_summary} via {$source}.",
            category: 'booking',
            meta: [
                'booking_id' => $booking->id,
                'booking_reference' => $booking->booking_reference,
                'route_summary' => $booking->route_summary,
                'pickup' => $booking->pickup_location,
                'drop' => $booking->drop_location,
                'departure' => $departure,
                'fare' => $fare,
                'otp' => $booking->start_otp,
                'payment_info' => $paymentLine,
                'customer_name' => $booking->customer_name,
                'customer_phone' => $booking->customer_phone,
                'status' => $booking->status,
                'is_beyond_region' => $isBeyondRegion,
                'beyond_region_cities' => $beyondCities,
                'tab' => 'admin',
                'section' => $isBeyondRegion ? 'locations' : 'bookings',
                'focus' => $isBeyondRegion ? 'locations' : 'summary',
                'ticket_url' => $ticketUrl,
            ],
            lines: $adminLines,
            actionLabel: $isBeyondRegion ? 'Review & Approve City' : 'Open Admin Dispatch',
            actionUrl: $isBeyondRegion
                ? url('/?tab=admin&section=locations#admin-discovered-cities-card')
                : url('/?tab=admin&section=bookings&booking='.urlencode((string) $booking->booking_reference)),
            sendEmail: PlatformSetting::isEmailEventEnabled('booking.created'),
        );

        $this->notifyAdmins($adminNotification);
    }

    public function biddingOpened(BiddingSession $session): void
    {
        $session->loadMissing('booking');
        $bidUrl = route('bidding.page', ['token' => $session->token]);
        $startAmount = '₹'.number_format((float) $session->start_amount);
        $routeText = "{$session->pickup_city} → {$session->drop_city}";

        $driverUsers = $this->resolveVerifiedDriverUsers();
        if ($driverUsers->isEmpty()) {
            return;
        }

        $notification = new PlatformAlertNotification(
            event: 'bidding.opened',
            title: "New Ride Auction: {$routeText}",
            message: "Max driver payout {$startAmount}. Place your lowest bid now.",
            category: 'bidding',
            meta: [
                'session_id' => $session->id,
                'token' => $session->token,
                'booking_reference' => $session->booking?->booking_reference,
                'route_summary' => $routeText,
                'start_amount' => (float) $session->start_amount,
                'tab' => 'bidding',
            ],
            lines: [
                "Route: {$routeText}",
                "Max Driver Offer: {$startAmount}",
            ],
            actionLabel: 'Open Bidding Room',
            actionUrl: $bidUrl,
            sendEmail: PlatformSetting::isEmailEventEnabled('bidding.opened'),
        );

        foreach ($driverUsers as $user) {
            $this->notifyUser($user, $notification);
        }
    }

    public function bidPlaced(BiddingSession $session, Driver $driver, float $amount, bool $instantWin = false): void
    {
        $session->loadMissing('booking');
        $ref = $session->booking?->booking_reference ?? ('#'.$session->booking_id);
        $formatted = '₹'.number_format($amount);

        $notification = new PlatformAlertNotification(
            event: 'bidding.bid_placed',
            title: $instantWin
                ? "Instant Win Bid on {$ref} ({$formatted})"
                : "New Driver Bid on {$ref} ({$formatted})",
            message: "{$driver->name} ({$driver->vehicle_plate}) bid {$formatted} for {$session->pickup_city} → {$session->drop_city}.",
            category: 'bidding',
            meta: [
                'session_id' => $session->id,
                'booking_id' => $session->booking_id,
                'booking_reference' => $ref,
                'route_summary' => "{$session->pickup_city} → {$session->drop_city}",
                'driver_id' => $driver->id,
                'driver_name' => $driver->name,
                'bid_amount' => $formatted,
                'instant_win' => $instantWin,
                'tab' => 'admin',
                'section' => 'bidding',
                'focus' => 'bidding',
            ],
            actionLabel: 'Review Bids',
            actionUrl: url('/?tab=admin&section=bidding'),
            sendEmail: PlatformSetting::isEmailEventEnabled('bidding.bid_placed'),
        );

        $this->notifyAdmins($notification);
    }

    public function driverAllotted(Booking $booking, ?Driver $driver, ?float $payout = null): void
    {
        $booking->loadMissing('customer', 'driver');

        if ($driver) {
            $customerNotification = new PlatformAlertNotification(
                event: 'booking.driver_assigned',
                title: "Chauffeur Assigned: {$booking->booking_reference}",
                message: "{$driver->name} ({$driver->vehicle_model} • {$driver->vehicle_plate}) is assigned for {$booking->route_summary}. Ride OTP: {$booking->start_otp}.",
                category: 'booking',
                meta: [
                    'booking_id' => $booking->id,
                    'booking_reference' => $booking->booking_reference,
                    'route_summary' => $booking->route_summary,
                    'driver_name' => $driver->name,
                    'driver_phone' => $driver->phone,
                    'vehicle_model' => $driver->vehicle_model,
                    'vehicle_plate' => $driver->vehicle_plate,
                    'otp' => $booking->start_otp,
                    'start_otp' => $booking->start_otp,
                    'tab' => 'my-bookings',
                    'focus' => 'driver',
                ],
                lines: [
                    "Booking Reference: {$booking->booking_reference}",
                    "Chauffeur: {$driver->name} ({$driver->phone})",
                    "Vehicle: {$driver->vehicle_model} ({$driver->vehicle_plate})",
                    "Route: {$booking->route_summary}",
                    "Pickup: {$booking->pickup_location}",
                    "Ride Start OTP: {$booking->start_otp}",
                ],
                actionLabel: 'View Chauffeur & OTP',
                actionUrl: url('/?tab=my-bookings&booking='.urlencode((string) $booking->booking_reference).'&focus=driver'),
                sendEmail: PlatformSetting::isEmailEventEnabled('booking.driver_assigned'),
            );

            $this->notifyBookingCustomer($booking, $customerNotification);

            $driverUser = $this->resolveDriverUser($driver);
            if ($driverUser) {
                $payoutText = $payout !== null
                    ? '₹'.number_format($payout)
                    : '₹'.number_format((float) ($booking->driver_payout_amount ?? $booking->total_amount));

                $driverNotification = new PlatformAlertNotification(
                    event: 'booking.driver_assigned',
                    title: "Trip Allotted: {$booking->booking_reference}",
                    message: "You have been assigned {$booking->route_summary} (Payout: {$payoutText}). Pickup: {$booking->pickup_location}.",
                    category: 'trip',
                    meta: [
                        'booking_id' => $booking->id,
                        'booking_reference' => $booking->booking_reference,
                        'route_summary' => $booking->route_summary,
                        'driver_name' => $driver->name,
                        'driver_phone' => $driver->phone,
                        'vehicle_model' => $driver->vehicle_model,
                        'vehicle_plate' => $driver->vehicle_plate,
                        'customer_name' => $booking->customer_name,
                        'customer_phone' => $booking->customer_phone,
                        'payout' => $payoutText,
                        'tab' => 'driver-trips',
                        'focus' => 'trip',
                    ],
                    lines: [
                        "Reference: {$booking->booking_reference}",
                        "Route: {$booking->route_summary}",
                        "Pickup: {$booking->pickup_location}",
                        "Drop: {$booking->drop_location}",
                        "Passenger: {$booking->customer_name} ({$booking->customer_phone})",
                        "Estimated Payout: {$payoutText}",
                    ],
                    actionLabel: 'Open Assigned Trips',
                    actionUrl: url('/?tab=driver-trips&booking='.urlencode((string) $booking->booking_reference)),
                    sendEmail: PlatformSetting::isEmailEventEnabled('booking.driver_assigned'),
                );

                $this->notifyUser($driverUser, $driverNotification);
            }

            $adminNotification = new PlatformAlertNotification(
                event: 'booking.driver_assigned',
                title: "Driver Allotted: {$booking->booking_reference}",
                message: "{$driver->name} ({$driver->vehicle_plate}) assigned to {$booking->route_summary}.",
                category: 'booking',
                meta: [
                    'booking_id' => $booking->id,
                    'booking_reference' => $booking->booking_reference,
                    'driver_id' => $driver->id,
                    'tab' => 'admin',
                    'section' => 'bookings',
                    'focus' => 'driver',
                ],
                actionLabel: 'View Booking',
                actionUrl: url('/?tab=admin&section=bookings&booking='.urlencode((string) $booking->booking_reference)),
                sendEmail: false,
            );

            $this->notifyAdmins($adminNotification);

            return;
        }

        $unassignedNotification = new PlatformAlertNotification(
            event: 'booking.driver_unassigned',
            title: "Chauffeur Reassignment: {$booking->booking_reference}",
            message: "Your trip {$booking->booking_reference} ({$booking->route_summary}) is being reassigned to another verified chauffeur.",
            category: 'booking',
            meta: [
                'booking_id' => $booking->id,
                'booking_reference' => $booking->booking_reference,
                'route_summary' => $booking->route_summary,
                'status' => $booking->status,
                'tab' => 'my-bookings',
                'focus' => 'driver',
            ],
            actionLabel: 'Check Trip Status',
            actionUrl: url('/?tab=my-bookings&booking='.urlencode((string) $booking->booking_reference).'&focus=driver'),
            sendEmail: PlatformSetting::isEmailEventEnabled('booking.driver_unassigned'),
        );

        $this->notifyBookingCustomer($booking, $unassignedNotification);
    }

    public function bookingStatusChanged(Booking $booking, string $fromStatus, string $toStatus): void
    {
        if ($fromStatus === $toStatus) {
            return;
        }

        $booking->loadMissing('customer', 'driver');

        $isCancelled = $toStatus === BookingWorkflow::CANCELLED;
        $event = $isCancelled ? 'booking.cancelled' : 'booking.status_updated';
        $title = $isCancelled
            ? "Booking Cancelled: {$booking->booking_reference}"
            : "Booking {$toStatus}: {$booking->booking_reference}";

        $customerNotification = new PlatformAlertNotification(
            event: $event,
            title: $title,
            message: "Your booking {$booking->booking_reference} ({$booking->route_summary}) changed from {$fromStatus} to {$toStatus}.",
            category: 'booking',
            meta: [
                'booking_id' => $booking->id,
                'booking_reference' => $booking->booking_reference,
                'route_summary' => $booking->route_summary,
                'from_status' => $fromStatus,
                'status' => $toStatus,
                'tab' => 'my-bookings',
                'focus' => 'status',
            ],
            lines: [
                "Reference: {$booking->booking_reference}",
                "Route: {$booking->route_summary}",
                "Previous Status: {$fromStatus}",
                "Current Status: {$toStatus}",
            ],
            actionLabel: 'View Booking',
            actionUrl: url('/?tab=my-bookings&booking='.urlencode((string) $booking->booking_reference).'&focus=status'),
            sendEmail: PlatformSetting::isEmailEventEnabled($event),
        );

        $this->notifyBookingCustomer($booking, $customerNotification);

        if ($booking->driver && $isCancelled) {
            $driverUser = $this->resolveDriverUser($booking->driver);
            if ($driverUser) {
                $this->notifyUser($driverUser, new PlatformAlertNotification(
                    event: 'booking.cancelled',
                    title: "Assigned Trip Cancelled: {$booking->booking_reference}",
                    message: "Trip {$booking->booking_reference} ({$booking->route_summary}) has been cancelled.",
                    category: 'trip',
                    meta: [
                        'booking_id' => $booking->id,
                        'booking_reference' => $booking->booking_reference,
                        'route_summary' => $booking->route_summary,
                        'status' => $toStatus,
                        'tab' => 'driver-trips',
                        'focus' => 'status',
                    ],
                    actionLabel: 'View Assigned Trips',
                    actionUrl: url('/?tab=driver-trips&booking='.urlencode((string) $booking->booking_reference)),
                    sendEmail: PlatformSetting::isEmailEventEnabled('booking.cancelled'),
                ));
            }
        }
    }

    public function bookingModificationRequested(Booking $booking, array $modifications): void
    {
        $booking->loadMissing('customer');
        $fields = array_values(array_unique(array_map(
            static fn (BookingModification $m) => str_replace('_', ' ', (string) $m->field_changed),
            $modifications
        )));
        $fieldSummary = implode(', ', $fields);
        $lines = [
            "Reference: {$booking->booking_reference}",
            "Current Route: {$booking->route_summary}",
            'Requested Changes:',
        ];
        foreach ($modifications as $mod) {
            $lines[] = '- '.ucfirst(str_replace('_', ' ', (string) $mod->field_changed)).": {$mod->old_value} → {$mod->new_value}";
        }
        $reason = $modifications[0]->reason ?? null;
        if ($reason) {
            $lines[] = "Reason: {$reason}";
        }

        $emailOn = PlatformSetting::isEmailEventEnabled('booking.modification_requested');

        $this->notifyBookingCustomer($booking, new PlatformAlertNotification(
            event: 'booking.modification_requested',
            title: "Modification Request Logged: {$booking->booking_reference}",
            message: "Your request to update {$fieldSummary} for {$booking->booking_reference} has been sent to Admin for review.",
            category: 'booking',
            meta: [
                'booking_id' => $booking->id,
                'booking_reference' => $booking->booking_reference,
                'route_summary' => $booking->route_summary,
                'status' => $booking->status,
                'tab' => 'my-bookings',
                'focus' => 'status',
            ],
            lines: $lines,
            actionLabel: 'View My Trip',
            actionUrl: url('/?tab=my-bookings&booking='.urlencode((string) $booking->booking_reference).'&focus=status'),
            sendEmail: $emailOn,
        ));

        $this->notifyAdmins(new PlatformAlertNotification(
            event: 'booking.modification_requested',
            title: "Modification Request: {$booking->booking_reference}",
            message: "{$booking->customer_name} requested a change ({$fieldSummary}) on {$booking->booking_reference}.",
            category: 'booking',
            meta: [
                'booking_id' => $booking->id,
                'booking_reference' => $booking->booking_reference,
                'route_summary' => $booking->route_summary,
                'status' => $booking->status,
                'tab' => 'admin',
                'section' => 'bookings',
            ],
            lines: $lines,
            actionLabel: 'Review Request',
            actionUrl: url('/admin/bookings/'.$booking->id),
            sendEmail: $emailOn,
        ));
    }

    public function bookingModificationReviewed(Booking $booking, BookingModification $modification): void
    {
        $booking->loadMissing('customer');
        $approved = $modification->status === BookingModification::STATUS_APPROVED;
        $label = ucfirst(str_replace('_', ' ', (string) $modification->field_changed));
        $statusWord = $approved ? 'Approved' : 'Rejected';
        $lines = [
            "Reference: {$booking->booking_reference}",
            "Field: {$label}",
            "Previous: {$modification->old_value}",
            "Requested: {$modification->new_value}",
            "Decision: {$statusWord}",
        ];
        if (! empty($modification->admin_note)) {
            $lines[] = "Admin Note: {$modification->admin_note}";
        }

        $this->notifyBookingCustomer($booking, new PlatformAlertNotification(
            event: 'booking.modification_updated',
            title: "Modification {$statusWord}: {$booking->booking_reference}",
            message: $approved
                ? "Your {$label} change request for {$booking->booking_reference} was approved and applied."
                : "Your {$label} change request for {$booking->booking_reference} was rejected.",
            category: 'booking',
            meta: [
                'booking_id' => $booking->id,
                'booking_reference' => $booking->booking_reference,
                'route_summary' => $booking->route_summary,
                'status' => $booking->status,
                'tab' => 'my-bookings',
                'focus' => 'status',
            ],
            lines: $lines,
            actionLabel: 'View Updated Booking',
            actionUrl: url('/?tab=my-bookings&booking='.urlencode((string) $booking->booking_reference).'&focus=status'),
            sendEmail: PlatformSetting::isEmailEventEnabled('booking.modification_updated'),
        ));
    }

    /**
     * Notify customer when admin directly updates route/schedule/details on the booking edit page.
     *
     * @param  list<string>  $changeSummaries
     */
    public function bookingModifiedByAdmin(Booking $booking, array $changeSummaries, bool $sendCustomerEmail = true): void
    {
        $booking->loadMissing('customer');
        $lines = array_merge([
            "Reference: {$booking->booking_reference}",
            "Route: {$booking->route_summary}",
            'Scheduled Departure: '.($booking->departure_time ? $booking->departure_time->format('d M Y, h:i A') : 'Scheduled'),
        ], $changeSummaries);

        $this->notifyBookingCustomer($booking, new PlatformAlertNotification(
            event: 'booking.modification_updated',
            title: "Booking Details Updated: {$booking->booking_reference}",
            message: "Admin updated your booking {$booking->booking_reference} ({$booking->route_summary}).",
            category: 'booking',
            meta: [
                'booking_id' => $booking->id,
                'booking_reference' => $booking->booking_reference,
                'route_summary' => $booking->route_summary,
                'status' => $booking->status,
                'tab' => 'my-bookings',
                'focus' => 'status',
            ],
            lines: $lines,
            actionLabel: 'View Booking',
            actionUrl: url('/?tab=my-bookings&booking='.urlencode((string) $booking->booking_reference).'&focus=status'),
            sendEmail: $sendCustomerEmail && PlatformSetting::isEmailEventEnabled('booking.modification_updated'),
        ));
    }

    public function referralRewardIssued(User $referrer, Coupon $coupon, ?User $referred = null): void
    {
        $discountText = $coupon->type === 'percentage'
            ? rtrim(rtrim(number_format((float) $coupon->value, 2), '0'), '.').'% OFF'
            : '₹'.number_format((float) $coupon->value, 0).' OFF';
        $expiryText = $coupon->expires_at ? $coupon->expires_at->format('d M Y') : 'No expiry';

        $this->notifyUser($referrer, new PlatformAlertNotification(
            event: 'referral.reward_issued',
            title: "Referral Coupon Unlocked: {$coupon->code}",
            message: ($referred ? "{$referred->name} completed the qualifying trip! " : '')."Use coupon {$coupon->code} ({$discountText}) on your next booking.",
            category: 'referral',
            meta: [
                'coupon_code' => $coupon->code,
                'discount' => $discountText,
                'expires_at' => $expiryText,
                'tab' => 'customer-profile',
            ],
            lines: [
                "Coupon Code: {$coupon->code}",
                "Discount: {$discountText}",
                'Minimum Booking: ₹'.number_format((float) ($coupon->min_spend ?? 0), 0),
                "Valid Until: {$expiryText}",
            ],
            actionLabel: 'Book With Coupon',
            actionUrl: url('/?tab=cabs'),
            sendEmail: PlatformSetting::isEmailEventEnabled('referral.reward_issued'),
        ));
    }

    public function tripStarted(Booking $booking): void
    {
        $booking->loadMissing('customer', 'driver');
        $driverLabel = $booking->driver
            ? "{$booking->driver->name} ({$booking->driver->vehicle_plate})"
            : 'your chauffeur';

        $customerNotification = new PlatformAlertNotification(
            event: 'trip.started',
            title: "Trip Started: {$booking->booking_reference}",
            message: "Your trip {$booking->route_summary} has commenced with {$driverLabel}. Have a safe journey!",
            category: 'trip',
            meta: [
                'booking_id' => $booking->id,
                'booking_reference' => $booking->booking_reference,
                'route_summary' => $booking->route_summary,
                'status' => $booking->status,
                'tab' => 'my-bookings',
                'focus' => 'status',
            ],
            lines: [
                "Reference: {$booking->booking_reference}",
                "Route: {$booking->route_summary}",
                "Chauffeur: {$driverLabel}",
            ],
            actionLabel: 'Track My Trip',
            actionUrl: url('/?tab=my-bookings&booking='.urlencode((string) $booking->booking_reference).'&focus=status'),
            sendEmail: PlatformSetting::isEmailEventEnabled('trip.started'),
        );

        $this->notifyBookingCustomer($booking, $customerNotification);

        $this->notifyAdmins(new PlatformAlertNotification(
            event: 'trip.started',
            title: "Trip Started: {$booking->booking_reference}",
            message: "OTP verified. {$booking->route_summary} is now in progress.",
            category: 'trip',
            meta: [
                'booking_id' => $booking->id,
                'booking_reference' => $booking->booking_reference,
                'tab' => 'admin',
                'section' => 'bookings',
                'focus' => 'status',
            ],
            actionUrl: url('/?tab=admin&section=bookings&booking='.urlencode((string) $booking->booking_reference)),
            sendEmail: PlatformSetting::isEmailEventEnabled('trip.started'),
        ));
    }

    public function upiUtrSubmitted(Booking $booking): void
    {
        $booking->loadMissing('customer', 'driver');
        $fare = '₹'.number_format((float) $booking->total_amount);

        if ($booking->payment_collection_by === 'driver') {
            $this->notifyAdmins(new PlatformAlertNotification(
                event: 'booking.payment_driver_collect',
                title: "Driver Collection Selected: {$booking->booking_reference}",
                message: "{$booking->customer_name} chose driver collection ({$fare}) on trip completion.",
                category: 'booking',
                meta: [
                    'booking_id' => $booking->id,
                    'booking_reference' => $booking->booking_reference,
                    'fare' => $fare,
                    'tab' => 'admin',
                    'section' => 'bookings',
                    'focus' => 'payment',
                ],
                actionUrl: url('/?tab=admin&section=bookings&booking='.urlencode((string) $booking->booking_reference)),
                sendEmail: false,
            ));

            return;
        }

        $this->notifyAdmins(new PlatformAlertNotification(
            event: 'booking.upi_utr_submitted',
            title: "UPI UTR Submitted: {$booking->booking_reference} ({$fare})",
            message: "{$booking->customer_name} submitted UTR {$booking->upi_utr} for {$fare}. Verify and confirm in Admin Bookings.",
            category: 'booking',
            meta: [
                'booking_id' => $booking->id,
                'booking_reference' => $booking->booking_reference,
                'upi_utr' => $booking->upi_utr,
                'fare' => $fare,
                'tab' => 'admin',
                'section' => 'bookings',
                'focus' => 'payment',
            ],
            lines: [
                "Reference: {$booking->booking_reference}",
                "Amount: {$fare}",
                "UTR: {$booking->upi_utr}",
            ],
            actionLabel: 'Verify UPI UTR',
            actionUrl: url('/?tab=admin&section=bookings&booking='.urlencode((string) $booking->booking_reference).'&focus=payment'),
            sendEmail: PlatformSetting::isEmailEventEnabled('booking.upi_utr_submitted'),
        ));
    }

    public function paymentVerificationUpdated(Booking $booking, string $action): void
    {
        $booking->loadMissing('customer', 'driver');
        $fare = '₹'.number_format((float) $booking->total_amount);
        $isDriverCollect = $action === 'reject_assign_driver';
        $customerEvent = $isDriverCollect ? 'booking.payment_driver_collect' : 'booking.payment_verified';

        $customerTitle = $isDriverCollect
            ? "Pay Driver on Completion: {$booking->booking_reference}"
            : "UPI Payment Confirmed: {$booking->booking_reference}";
        $customerMsg = $isDriverCollect
            ? "Your UPI UTR could not be confirmed by Admin. Please pay {$fare} directly to your chauffeur when the drive is completed."
            : "Admin confirmed your UPI payment ({$fare}".($booking->upi_utr ? " · UTR {$booking->upi_utr}" : '').").";

        $this->notifyBookingCustomer($booking, new PlatformAlertNotification(
            event: $customerEvent,
            title: $customerTitle,
            message: $customerMsg,
            category: 'booking',
            meta: [
                'booking_id' => $booking->id,
                'booking_reference' => $booking->booking_reference,
                'fare' => $fare,
                'payment_status' => $booking->payment_status,
                'payment_collection_by' => $booking->payment_collection_by,
                'upi_utr' => $booking->upi_utr,
                'tab' => 'my-bookings',
                'focus' => 'payment',
            ],
            actionLabel: 'View Payment Status',
            actionUrl: url('/?tab=my-bookings&booking='.urlencode((string) $booking->booking_reference).'&focus=payment'),
            sendEmail: PlatformSetting::isEmailEventEnabled($customerEvent),
        ));

        if ($booking->driver) {
            $driverUser = $this->resolveDriverUser($booking->driver);
            if ($driverUser) {
                $this->notifyUser($driverUser, new PlatformAlertNotification(
                    event: $isDriverCollect ? 'trip.collect_required' : 'trip.payment_verified',
                    title: $isDriverCollect
                        ? "Collect {$fare} on Completion: {$booking->booking_reference}"
                        : "Prepaid Confirmed: {$booking->booking_reference}",
                    message: $isDriverCollect
                        ? "Collect {$fare} from {$booking->customer_name} when the drive is completed."
                        : "Admin confirmed customer's UPI payment ({$fare}). No cash collection needed.",
                    category: 'trip',
                    meta: [
                        'booking_id' => $booking->id,
                        'booking_reference' => $booking->booking_reference,
                        'fare' => $fare,
                        'payment_status' => $booking->payment_status,
                        'payment_collection_by' => $booking->payment_collection_by,
                        'tab' => 'driver-trips',
                        'focus' => 'payment',
                    ],
                    actionUrl: url('/?tab=driver-trips&booking='.urlencode((string) $booking->booking_reference).'&focus=payment'),
                    sendEmail: PlatformSetting::isEmailEventEnabled($isDriverCollect ? 'trip.collect_required' : 'trip.payment_verified'),
                ));
            }
        }
    }

    public function tripCompleted(Booking $booking, float $payout = 0.0): void
    {
        $booking->loadMissing('customer', 'driver');
        $fare = '₹'.number_format((float) $booking->total_amount);

        $customerNotification = new PlatformAlertNotification(
            event: 'trip.completed',
            title: "Trip Completed: {$booking->booking_reference}",
            message: "Your trip {$booking->route_summary} is complete. Total fare: {$fare}.",
            category: 'trip',
            meta: [
                'booking_id' => $booking->id,
                'booking_reference' => $booking->booking_reference,
                'route_summary' => $booking->route_summary,
                'fare' => $fare,
                'total_amount' => (float) $booking->total_amount,
                'tab' => 'my-bookings',
                'focus' => 'receipt',
            ],
            lines: [
                "Reference: {$booking->booking_reference}",
                "Route: {$booking->route_summary}",
                "Total Paid: {$fare}",
            ],
            actionLabel: 'View Trip Receipt',
            actionUrl: url('/?tab=my-bookings&booking='.urlencode((string) $booking->booking_reference).'&focus=receipt'),
            sendEmail: PlatformSetting::isEmailEventEnabled('trip.completed'),
        );

        $this->notifyBookingCustomer($booking, $customerNotification);

        if ($booking->driver) {
            $driverUser = $this->resolveDriverUser($booking->driver);
            if ($driverUser) {
                $payoutText = '₹'.number_format($payout);
                $this->notifyUser($driverUser, new PlatformAlertNotification(
                    event: 'trip.completed',
                    title: "Payout Credited: {$payoutText} ({$booking->booking_reference})",
                    message: "Trip {$booking->booking_reference} completed! {$payoutText} has been credited to your driver wallet.",
                    category: 'wallet',
                    meta: [
                        'booking_id' => $booking->id,
                        'booking_reference' => $booking->booking_reference,
                        'route_summary' => $booking->route_summary,
                        'fare' => $fare,
                        'payout' => $payoutText,
                        'tab' => 'driver-wallet',
                        'focus' => 'wallet',
                    ],
                    lines: [
                        "Reference: {$booking->booking_reference}",
                        "Route: {$booking->route_summary}",
                        "Wallet Credit: {$payoutText}",
                    ],
                    actionLabel: 'View Driver Wallet',
                    actionUrl: url('/?tab=driver-wallet&booking='.urlencode((string) $booking->booking_reference)),
                    sendEmail: PlatformSetting::isEmailEventEnabled('trip.completed'),
                ));
            }
        }

        $this->notifyAdmins(new PlatformAlertNotification(
            event: 'trip.completed',
            title: "Trip Completed: {$booking->booking_reference}",
            message: "{$booking->route_summary} marked completed (Total: {$fare}).",
            category: 'trip',
            meta: [
                'booking_id' => $booking->id,
                'booking_reference' => $booking->booking_reference,
                'tab' => 'admin',
                'section' => 'bookings',
                'focus' => 'status',
            ],
            actionUrl: url('/?tab=admin&section=bookings&booking='.urlencode((string) $booking->booking_reference)),
            sendEmail: PlatformSetting::isEmailEventEnabled('trip.completed'),
        ));
    }

    public function walletWithdrawal(Driver $driver, float $amount, float $balanceAfter, ?DriverPayoutRequest $payoutRequest = null): void
    {
        $amountText = '₹'.number_format($amount);
        $balanceText = '₹'.number_format($balanceAfter);
        $ref = $payoutRequest?->payout_reference ? " ({$payoutRequest->payout_reference})" : '';
        $dest = $payoutRequest ? $payoutRequest->destinationSummary() : 'Registered payout profile';

        $driverUser = $this->resolveDriverUser($driver);
        if ($driverUser) {
            $this->notifyUser($driverUser, new PlatformAlertNotification(
                event: 'wallet.withdrawal',
                title: "Payout Request Submitted{$ref}: {$amountText}",
                message: "Your payout request of {$amountText} to {$dest} has been deducted from your wallet and sent for Admin approval. Remaining balance: {$balanceText}.",
                category: 'wallet',
                meta: [
                    'amount' => $amount,
                    'balance_after' => $balanceAfter,
                    'payout_reference' => $payoutRequest?->payout_reference,
                    'tab' => 'driver-wallet',
                    'focus' => 'wallet',
                ],
                lines: [
                    "Withdrawal Amount: {$amountText}",
                    "Destination: {$dest}",
                    "Status: Pending Admin Approval",
                    "Remaining Wallet Balance: {$balanceText}",
                ],
                actionLabel: 'View Wallet & Payout Status',
                actionUrl: url('/?tab=driver-wallet'),
                sendEmail: PlatformSetting::isEmailEventEnabled('wallet.withdrawal'),
            ));
        }

        $this->notifyAdmins(new PlatformAlertNotification(
            event: 'wallet.withdrawal',
            title: "Payout Approval Needed{$ref}: {$driver->name} ({$amountText})",
            message: "{$driver->name} requested a payout of {$amountText} via {$dest}. Approve via Manual or Payment Gateway mode.",
            category: 'wallet',
            meta: [
                'driver_id' => $driver->id,
                'payout_request_id' => $payoutRequest?->id,
                'payout_reference' => $payoutRequest?->payout_reference,
                'amount' => $amountText,
                'balance_after' => $balanceText,
                'tab' => 'admin',
                'section' => 'payouts',
                'focus' => 'wallet',
            ],
            actionUrl: url('/?tab=admin&section=payouts'),
            sendEmail: PlatformSetting::isEmailEventEnabled('wallet.withdrawal'),
        ));
    }

    public function payoutProcessed(DriverPayoutRequest $payoutRequest): void
    {
        $payoutRequest->loadMissing('driver');
        $driver = $payoutRequest->driver;
        if (! $driver) {
            return;
        }

        $driverUser = $this->resolveDriverUser($driver);
        if (! $driverUser) {
            return;
        }

        $amountText = '₹'.number_format((float) $payoutRequest->amount);
        $ref = $payoutRequest->payout_reference;
        $isPaid = $payoutRequest->status === DriverPayoutRequest::STATUS_PAID;
        $modeLabel = $payoutRequest->payout_mode === DriverPayoutRequest::MODE_GATEWAY ? 'Payment Gateway API' : 'Manual Transfer';

        $title = $isPaid
            ? "Payout Approved & Paid ({$ref}): {$amountText}"
            : "Payout Rejected & Refunded ({$ref}): {$amountText}";

        $message = $isPaid
            ? "Your payout of {$amountText} to {$payoutRequest->destinationSummary()} was processed via {$modeLabel} (Ref: {$payoutRequest->transaction_reference})."
            : "Your payout request {$ref} for {$amountText} was rejected ({$payoutRequest->admin_notes}). The full amount has been refunded to your wallet.";

        $this->notifyUser($driverUser, new PlatformAlertNotification(
            event: 'wallet.payout_processed',
            title: $title,
            message: $message,
            category: 'wallet',
            meta: [
                'payout_request_id' => $payoutRequest->id,
                'payout_reference' => $ref,
                'amount' => $amountText,
                'status' => $payoutRequest->status,
                'tab' => 'driver-wallet',
                'focus' => 'wallet',
            ],
            actionLabel: 'View Wallet History',
            actionUrl: url('/?tab=driver-wallet'),
            sendEmail: PlatformSetting::isEmailEventEnabled('wallet.payout_processed'),
        ));
    }

    public function dueSettlementSubmitted(\App\Models\DriverDueSettlement $settlement): void
    {
        $settlement->loadMissing('driver');
        $driver = $settlement->driver;
        if (! $driver) {
            return;
        }

        $amountText = '₹'.number_format((float) $settlement->amount);
        $utr = $settlement->upi_utr ?: 'N/A';

        $this->notifyAdmins(new PlatformAlertNotification(
            event: 'wallet.due_submitted',
            title: "Driver Due Verification ({$settlement->settlement_reference}): {$driver->name} ({$amountText})",
            message: "{$driver->name} submitted a company due payment of {$amountText} via Manual UPI (UTR: {$utr}). Verify & credit wallet.",
            category: 'wallet',
            meta: [
                'driver_id' => $driver->id,
                'settlement_id' => $settlement->id,
                'settlement_reference' => $settlement->settlement_reference,
                'amount' => $amountText,
                'tab' => 'admin',
                'section' => 'payouts',
                'focus' => 'wallet',
            ],
            actionUrl: url('/?tab=admin&section=payouts'),
            sendEmail: PlatformSetting::isEmailEventEnabled('wallet.due_submitted'),
        ));
    }

    public function dueSettlementVerified(\App\Models\DriverDueSettlement $settlement, bool $approved): void
    {
        $settlement->loadMissing('driver');
        $driver = $settlement->driver;
        if (! $driver) {
            return;
        }

        $driverUser = $this->resolveDriverUser($driver);
        if (! $driverUser) {
            return;
        }

        $amountText = '₹'.number_format((float) $settlement->amount);
        $ref = $settlement->settlement_reference;
        $channelLabel = $settlement->payment_channel === \App\Models\DriverDueSettlement::CHANNEL_GATEWAY ? 'Payment Gateway' : 'Manual UPI';

        $title = $approved
            ? "Company Due Settled ({$ref}): {$amountText}"
            : "Company Due UTR Rejected ({$ref}): {$amountText}";

        $message = $approved
            ? "Your {$channelLabel} payment of {$amountText} ({$ref}) has been verified and credited to your driver wallet."
            : "Your Manual UPI due submission {$ref} for {$amountText} was rejected ({$settlement->admin_notes}). Please re-check and submit a valid UTR.";

        $this->notifyUser($driverUser, new PlatformAlertNotification(
            event: 'wallet.due_settled',
            title: $title,
            message: $message,
            category: 'wallet',
            meta: [
                'settlement_id' => $settlement->id,
                'settlement_reference' => $ref,
                'amount' => $amountText,
                'status' => $settlement->status,
                'tab' => 'driver-wallet',
                'focus' => 'wallet',
            ],
            actionLabel: 'View Driver Wallet',
            actionUrl: url('/?tab=driver-wallet'),
            sendEmail: PlatformSetting::isEmailEventEnabled('wallet.due_settled'),
        ));
    }

    public function vehicleSubmitted(DriverVehicle $vehicle): void
    {
        $this->notifyAdmins(new PlatformAlertNotification(
            event: 'vehicle.submitted',
            title: "New Fleet Submission: {$vehicle->vehicle_plate}",
            message: "{$vehicle->driver_name} submitted {$vehicle->vehicle_model} ({$vehicle->vehicle_plate}) for approval.",
            category: 'fleet',
            meta: [
                'vehicle_id' => $vehicle->id,
                'vehicle_plate' => $vehicle->vehicle_plate,
                'tab' => 'admin',
                'section' => 'vehicles',
                'focus' => 'fleet',
            ],
            actionUrl: url('/?tab=admin&section=vehicles'),
            sendEmail: PlatformSetting::isEmailEventEnabled('vehicle.submitted'),
        ));
    }

    public function vehicleStatusChanged(DriverVehicle $vehicle, string $status): void
    {
        $driverUser = $vehicle->user_id ? User::find($vehicle->user_id) : null;
        if (! $driverUser && $vehicle->driver_id) {
            $driver = Driver::find($vehicle->driver_id);
            $driverUser = $this->resolveDriverUser($driver);
        }

        if (! $driverUser) {
            return;
        }

        $eventName = 'vehicle.'.strtolower($status);

        $this->notifyUser($driverUser, new PlatformAlertNotification(
            event: $eventName,
            title: "Vehicle {$status}: {$vehicle->vehicle_plate}",
            message: "Your vehicle {$vehicle->vehicle_model} ({$vehicle->vehicle_plate}) was {$status} by Admin.",
            category: 'fleet',
            meta: [
                'vehicle_id' => $vehicle->id,
                'vehicle_plate' => $vehicle->vehicle_plate,
                'status' => $status,
                'tab' => 'driver-profile',
                'focus' => 'fleet',
            ],
            lines: [
                "Vehicle: {$vehicle->vehicle_model} ({$vehicle->vehicle_plate})",
                "Status: {$status}",
                ! empty($vehicle->admin_notes) ? "Notes: {$vehicle->admin_notes}" : '',
            ],
            actionLabel: 'View Driver Fleet',
            actionUrl: url('/?tab=driver-profile'),
            sendEmail: PlatformSetting::isEmailEventEnabled($eventName),
        ));
    }

    /**
     * Send an explicit email verification link (allowed even before email_verified_at is set).
     */
    public function sendEmailVerification(User $user, string $verifyUrl): void
    {
        $notification = new PlatformAlertNotification(
            event: 'auth.email_verification',
            title: 'Verify Your Email Address',
            message: 'Please click the button below to verify your email address.',
            category: 'auth',
            meta: [
                'verify_url' => $verifyUrl,
            ],
            actionLabel: 'Verify Email Address',
            actionUrl: $verifyUrl,
            sendEmail: PlatformSetting::isEmailEventEnabled('auth.email_verification'),
        );

        if (! $notification->sendEmail) {
            $this->recordNotificationEmailLog(
                $notification,
                EmailLog::STATUS_SKIPPED,
                (string) $user->email,
                $user->name,
                $user->id,
                'Disabled in Admin Email Settings'
            );

            return;
        }

        try {
            Notification::route('mail', $user->email)->notify($notification);
            $this->recordNotificationEmailLog(
                $notification,
                EmailLog::STATUS_SENT,
                (string) $user->email,
                $user->name,
                $user->id
            );
        } catch (Throwable $e) {
            Log::warning('Failed to dispatch verification email.', [
                'email' => $user->email,
                'error' => $e->getMessage(),
            ]);
            $this->recordNotificationEmailLog(
                $notification,
                EmailLog::STATUS_FAILED,
                (string) $user->email,
                $user->name,
                $user->id,
                $e->getMessage()
            );
        }
    }

    /**
     * Send an admin SMTP test email strictly to an already-verified email address.
     */
    public function sendTestEmail(User $admin, string $toEmail): bool
    {
        $notification = new PlatformAlertNotification(
            event: 'booking.created',
            title: 'SMTP & Template Configuration Test',
            message: 'Your SMTP configuration from .env is working and email alerts are ready for verified recipients.',
            category: 'system',
            meta: [
                'booking_reference' => 'ICW-TEST-SMTP',
                'route_summary' => 'Kolkata → Murshidabad',
                'fare' => '₹3,100',
                'status' => 'Test Delivered',
                'otp' => '4829',
                'payment_info' => 'Verified SMTP Channel ('.config('mail.default').')',
            ],
            lines: [
                'Triggered by Admin: '.$admin->name,
                'Mailer Driver: '.config('mail.default'),
                'SMTP Host: '.config('mail.mailers.smtp.host').':'.config('mail.mailers.smtp.port'),
            ],
            actionLabel: 'Open Admin Settings',
            actionUrl: url('/?tab=admin&section=system'),
            sendEmail: true,
        );

        $extraMeta = ['is_test' => true, 'triggered_by' => $admin->name];

        if (! $this->isEmailAddressVerified($toEmail)) {
            $this->recordNotificationEmailLog(
                $notification,
                EmailLog::STATUS_SKIPPED,
                $toEmail,
                null,
                null,
                'Blocked by Anti-Spam Gate (recipient email unverified)',
                $extraMeta,
                'SMTP Configuration Test'
            );

            return false;
        }

        try {
            Notification::route('mail', $toEmail)->notify($notification);
            $this->recordNotificationEmailLog(
                $notification,
                EmailLog::STATUS_SENT,
                $toEmail,
                null,
                null,
                null,
                $extraMeta,
                'SMTP Configuration Test'
            );

            return true;
        } catch (Throwable $e) {
            Log::warning('SMTP test email failed.', [
                'email' => $toEmail,
                'error' => $e->getMessage(),
            ]);
            $this->recordNotificationEmailLog(
                $notification,
                EmailLog::STATUS_FAILED,
                $toEmail,
                null,
                null,
                $e->getMessage(),
                $extraMeta,
                'SMTP Configuration Test'
            );

            return false;
        }
    }

    public function userHasVerifiedEmail(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        $email = trim((string) $user->email);
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        return $user->email_verified_at !== null;
    }

    public function isEmailAddressVerified(string $email): bool
    {
        $clean = strtolower(trim($email));
        if ($clean === '' || ! filter_var($clean, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        return User::whereRaw('LOWER(email) = ?', [$clean])
            ->whereNotNull('email_verified_at')
            ->exists();
    }

    public function notifyBookingCustomer(Booking $booking, PlatformAlertNotification $notification): void
    {
        if ($this->resendContext !== null && $this->resendContext['target'] === 'driver') {
            return;
        }

        if ($this->suppressCustomerEmail && $notification->sendEmail) {
            $notification = new PlatformAlertNotification(
                event: $notification->event,
                title: $notification->title,
                message: $notification->message,
                category: $notification->category,
                meta: $notification->meta,
                lines: $notification->lines,
                actionLabel: $notification->actionLabel,
                actionUrl: $notification->actionUrl,
                sendEmail: false,
            );
        }

        $customerUser = $this->resolveCustomerUser($booking);
        $bookingEmail = strtolower(trim((string) $booking->customer_email));

        if ($customerUser) {
            $this->notifyUser($customerUser, $notification);
        }

        if ($bookingEmail !== '' && filter_var($bookingEmail, FILTER_VALIDATE_EMAIL)) {
            $userEmail = $customerUser ? strtolower(trim((string) $customerUser->email)) : '';
            if ($userEmail !== $bookingEmail) {
                $this->notifyEmailAddress($bookingEmail, $notification);
            }
        }
    }

    public function notifyAdmins(PlatformAlertNotification $notification): void
    {
        if ($this->resendContext !== null && in_array($this->resendContext['target'], ['customer', 'driver'], true)) {
            return;
        }

        $admins = User::where('role', 'admin')->get();
        foreach ($admins as $admin) {
            $this->notifyUser($admin, $notification);
        }
    }

    public function notifyUser(User $user, PlatformAlertNotification $notification, array $extraMeta = []): void
    {
        if ($this->resendContext !== null) {
            $target = $this->resendContext['target'];
            $role = strtolower((string) ($user->role ?? 'customer'));
            if ($target === 'driver' && $role !== 'driver') {
                return;
            }
            if ($target === 'customer' && $role === 'driver') {
                return;
            }
            $extraMeta = array_merge([
                'manual_resend' => true,
                'triggered_by' => $this->resendContext['triggered_by'],
            ], $extraMeta);
        }

        $channels = $notification->via($user);
        $willEmail = in_array('mail', $channels, true);

        try {
            $user->notify($notification);

            if ($willEmail) {
                $this->recordNotificationEmailLog(
                    $notification,
                    EmailLog::STATUS_SENT,
                    (string) $user->email,
                    $user->name,
                    $user->id,
                    null,
                    $extraMeta
                );
            } elseif (trim((string) $user->email) !== '') {
                $isTargetRoleDisabled = ! PlatformSetting::isRoleTargetEnabledForEvent($notification->event, (string) ($user->role ?? 'customer'));
                $eventDisabled = ! $notification->sendEmail || (! $notification->bypassEventToggle && ! PlatformSetting::isEmailEventEnabled($notification->event));
                $skipReason = $eventDisabled
                    ? 'Disabled in Admin Email Settings'
                    : ($isTargetRoleDisabled
                        ? 'Role ('.ucfirst($user->role ?? 'customer').') unselected for this trigger'
                        : 'Blocked by Anti-Spam Gate (recipient email unverified)');
                $this->recordNotificationEmailLog(
                    $notification,
                    EmailLog::STATUS_SKIPPED,
                    (string) $user->email,
                    $user->name,
                    $user->id,
                    $skipReason,
                    $extraMeta
                );
            }
        } catch (Throwable $e) {
            Log::warning('Failed to deliver notification to user.', [
                'user_id' => $user->id,
                'event' => $notification->event,
                'error' => $e->getMessage(),
            ]);

            if ($willEmail) {
                $this->recordNotificationEmailLog(
                    $notification,
                    EmailLog::STATUS_FAILED,
                    (string) $user->email,
                    $user->name,
                    $user->id,
                    $e->getMessage(),
                    $extraMeta
                );
            }
        }
    }

    public function notifyEmailAddress(string $email, PlatformAlertNotification $notification, array $extraMeta = []): void
    {
        if ($this->resendContext !== null) {
            $extraMeta = array_merge([
                'manual_resend' => true,
                'triggered_by' => $this->resendContext['triggered_by'],
            ], $extraMeta);
        }

        if (! $this->isEmailAddressVerified($email) && $notification->event !== 'auth.email_verification') {
            $this->recordNotificationEmailLog(
                $notification,
                EmailLog::STATUS_SKIPPED,
                $email,
                null,
                null,
                'Blocked by Anti-Spam Gate (recipient email unverified)',
                $extraMeta
            );

            return;
        }

        if (! $notification->sendEmail || (! $notification->bypassEventToggle && ! PlatformSetting::isEmailEventEnabled($notification->event))) {
            $this->recordNotificationEmailLog(
                $notification,
                EmailLog::STATUS_SKIPPED,
                $email,
                null,
                null,
                'Disabled in Admin Email Settings',
                $extraMeta
            );

            return;
        }

        try {
            Notification::route('mail', $email)->notify($notification);
            $this->recordNotificationEmailLog(
                $notification,
                EmailLog::STATUS_SENT,
                $email,
                null,
                null,
                null,
                $extraMeta
            );
        } catch (Throwable $e) {
            Log::warning('Failed to deliver email notification.', [
                'email' => $email,
                'event' => $notification->event,
                'error' => $e->getMessage(),
            ]);
            $this->recordNotificationEmailLog(
                $notification,
                EmailLog::STATUS_FAILED,
                $email,
                null,
                null,
                $e->getMessage(),
                $extraMeta
            );
        }
    }

    /**
     * Resend a previously logged email entry (respects anti-spam verification gate).
     *
     * @return array{success: bool, status: string, message: string, log: ?EmailLog}
     */
    public function resendEmailLog(EmailLog $log, User $admin): array
    {
        $recipientEmail = strtolower(trim((string) $log->recipient_email));
        if ($recipientEmail === '' || ! filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            return [
                'success' => false,
                'status' => EmailLog::STATUS_FAILED,
                'message' => 'This email log entry does not have a valid recipient email address.',
                'log' => null,
            ];
        }

        $isVerificationMail = $log->event === 'auth.email_verification';
        if (! $isVerificationMail && ! $this->isEmailAddressVerified($recipientEmail)) {
            return [
                'success' => false,
                'status' => EmailLog::STATUS_SKIPPED,
                'message' => "Cannot resend to {$recipientEmail}: recipient email is not verified (Anti-Spam Gate). Verify the user's email in Admin → Users first.",
                'log' => null,
            ];
        }

        $lines = preg_split("/\r\n|\n|\r/", (string) ($log->body_text ?? '')) ?: [];
        $lines = array_values(array_filter(array_map('trim', $lines), static fn ($l) => $l !== ''));
        $subject = trim((string) ($log->subject ?? '')) ?: ($log->event_label ?: 'Intercity Wheels Notification');
        $actionUrl = is_array($log->meta) && ! empty($log->meta['action_url'])
            ? (string) $log->meta['action_url']
            : ($log->booking_reference ? url('/?tab=my-bookings&booking='.urlencode((string) $log->booking_reference)) : null);

        $notification = new PlatformAlertNotification(
            event: (string) $log->event,
            title: $subject,
            message: $lines[0] ?? $subject,
            category: is_array($log->meta) && ! empty($log->meta['category']) ? (string) $log->meta['category'] : 'booking',
            meta: array_filter([
                'booking_reference' => $log->booking_reference,
            ], static fn ($v) => $v !== null && $v !== ''),
            lines: $lines,
            actionLabel: $actionUrl ? 'View Details' : null,
            actionUrl: $actionUrl,
            sendEmail: true,
            bypassEventToggle: true,
            useRawContent: true,
        );

        $extraMeta = [
            'manual_resend' => true,
            'resent_from_log_id' => $log->id,
            'triggered_by' => $admin->name,
        ];

        $beforeMaxId = Schema::hasTable('email_logs') ? (int) (EmailLog::max('id') ?? 0) : 0;

        try {
            Notification::route('mail', $recipientEmail)->notify($notification);
            $this->recordNotificationEmailLog(
                $notification,
                EmailLog::STATUS_SENT,
                $recipientEmail,
                $log->recipient_name,
                $log->recipient_user_id,
                null,
                $extraMeta,
                $log->event_label ?: null
            );

            $newLog = Schema::hasTable('email_logs')
                ? EmailLog::where('id', '>', $beforeMaxId)->latest('id')->first()
                : null;

            return [
                'success' => true,
                'status' => EmailLog::STATUS_SENT,
                'message' => "Email resent to {$recipientEmail}.",
                'log' => $newLog,
            ];
        } catch (Throwable $e) {
            Log::warning('Failed to resend email log entry.', [
                'email_log_id' => $log->id,
                'email' => $recipientEmail,
                'error' => $e->getMessage(),
            ]);

            $this->recordNotificationEmailLog(
                $notification,
                EmailLog::STATUS_FAILED,
                $recipientEmail,
                $log->recipient_name,
                $log->recipient_user_id,
                $e->getMessage(),
                $extraMeta,
                $log->event_label ?: null
            );

            $newLog = Schema::hasTable('email_logs')
                ? EmailLog::where('id', '>', $beforeMaxId)->latest('id')->first()
                : null;

            return [
                'success' => false,
                'status' => EmailLog::STATUS_FAILED,
                'message' => 'Failed to resend email: '.$e->getMessage(),
                'log' => $newLog,
            ];
        }
    }

    /**
     * Resend the notification email for a booking's current state (or specific event) as Admin.
     *
     * @return array{success: bool, event: string, message: string, sent_count: int, skipped_count: int, failed_count: int, logs: list<array<string, mixed>>}
     */
    public function resendBookingEmail(Booking $booking, string $eventKey, User $admin, string $target = 'all'): array
    {
        $booking->loadMissing('customer', 'driver');

        $resolvedEvent = $eventKey === 'auto' || trim($eventKey) === ''
            ? $this->defaultEmailEventForBooking($booking)
            : trim($eventKey);

        if ($resolvedEvent === 'booking.driver_assigned' && ! $booking->driver) {
            return [
                'success' => false,
                'event' => $resolvedEvent,
                'message' => 'No driver is currently allotted to this booking.',
                'sent_count' => 0,
                'skipped_count' => 0,
                'failed_count' => 0,
                'logs' => [],
            ];
        }

        $beforeMaxId = Schema::hasTable('email_logs') ? (int) (EmailLog::max('id') ?? 0) : 0;

        $this->resendContext = [
            'target' => in_array($target, ['all', 'customer', 'driver'], true) ? $target : 'all',
            'triggered_by' => $admin->name,
        ];

        try {
            match ($resolvedEvent) {
                'booking.created' => $this->bookingCreated($booking, 'admin_resend'),
                'booking.driver_assigned' => $this->driverAllotted($booking, $booking->driver),
                'booking.driver_unassigned' => $this->driverAllotted($booking, null),
                'booking.cancelled' => $this->bookingStatusChanged($booking, (string) $booking->status, BookingWorkflow::CANCELLED),
                'booking.status_updated' => $this->bookingStatusChanged($booking, BookingWorkflow::REQUESTED, (string) $booking->status),
                'trip.started' => $this->tripStarted($booking),
                'trip.completed' => $this->tripCompleted($booking, (float) ($booking->driver_payout_amount ?? ((float) $booking->total_amount * 0.85))),
                'booking.payment_verified' => $this->paymentVerificationUpdated($booking, 'confirm_utr'),
                'booking.payment_driver_collect' => $this->paymentVerificationUpdated($booking, 'reject_assign_driver'),
                default => $this->bookingCreated($booking, 'admin_resend'),
            };
        } finally {
            $this->resendContext = null;
        }

        $newLogs = Schema::hasTable('email_logs')
            ? EmailLog::where('id', '>', $beforeMaxId)->orderBy('id')->get()
            : collect();

        $sent = $newLogs->where('status', EmailLog::STATUS_SENT);
        $skipped = $newLogs->where('status', EmailLog::STATUS_SKIPPED);
        $failed = $newLogs->where('status', EmailLog::STATUS_FAILED);

        $sentCount = $sent->count();
        $skippedCount = $skipped->count();
        $failedCount = $failed->count();

        $slug = PlatformSetting::emailEventSlug($resolvedEvent);
        $label = PlatformSetting::emailEventsMeta()[$slug]['label'] ?? $resolvedEvent;

        if ($newLogs->isEmpty()) {
            $msg = "No eligible recipient email found for {$label} ({$booking->booking_reference}).";
            if ($target === 'driver' && ! $booking->driver) {
                $msg = 'No driver is currently allotted to this booking.';
            } elseif ($target === 'driver' && $booking->driver && ! $this->resolveDriverUser($booking->driver)) {
                $msg = "Allotted driver {$booking->driver->name} does not have a linked driver user account with an email address.";
            }

            return [
                'success' => false,
                'event' => $resolvedEvent,
                'message' => $msg,
                'sent_count' => 0,
                'skipped_count' => 0,
                'failed_count' => 0,
                'logs' => [],
            ];
        }

        $parts = [];
        if ($sentCount > 0) {
            $parts[] = "{$sentCount} sent (".implode(', ', $sent->pluck('recipient_email')->all()).')';
        }
        if ($skippedCount > 0) {
            $firstReason = (string) ($skipped->first()?->error_message ?? 'Skipped');
            $parts[] = "{$skippedCount} skipped ({$firstReason})";
        }
        if ($failedCount > 0) {
            $firstErr = (string) ($failed->first()?->error_message ?? 'Failed');
            $parts[] = "{$failedCount} failed ({$firstErr})";
        }

        return [
            'success' => $sentCount > 0,
            'event' => $resolvedEvent,
            'message' => "{$label}: ".implode('; ', $parts).'.',
            'sent_count' => $sentCount,
            'skipped_count' => $skippedCount,
            'failed_count' => $failedCount,
            'logs' => $newLogs->map(fn (EmailLog $l) => [
                'id' => $l->id,
                'status' => $l->status,
                'recipient_email' => $l->recipient_email,
                'error_message' => $l->error_message,
            ])->values()->all(),
        ];
    }

    private function defaultEmailEventForBooking(Booking $booking): string
    {
        return match ((string) $booking->status) {
            BookingWorkflow::DRIVER_ASSIGNED => $booking->driver ? 'booking.driver_assigned' : 'booking.driver_unassigned',
            BookingWorkflow::STARTED => 'trip.started',
            BookingWorkflow::COMPLETED => 'trip.completed',
            BookingWorkflow::CANCELLED => 'booking.cancelled',
            default => $booking->driver ? 'booking.driver_assigned' : 'booking.created',
        };
    }

    /**
     * Persist an outbound email audit row for the Admin Email Log.
     *
     * @param  array<string, mixed>  $extraMeta
     */
    private function recordNotificationEmailLog(
        PlatformAlertNotification $notification,
        string $status,
        string $recipientEmail,
        ?string $recipientName = null,
        ?int $recipientUserId = null,
        ?string $errorMessage = null,
        array $extraMeta = [],
        ?string $overrideEventLabel = null
    ): void {
        $tokens = [
            'recipient_name' => $recipientName ?: 'Traveller',
            'action_url' => (string) ($notification->actionUrl ?? ''),
            'route' => (string) ($notification->meta['route_summary'] ?? $notification->meta['route'] ?? ''),
        ];
        foreach ($notification->meta as $k => $v) {
            if (is_scalar($v)) {
                $tokens[(string) $k] = $v;
            }
        }

        if ($notification->useRawContent) {
            $rawLines = array_values(array_filter(array_map(
                static fn ($l) => trim((string) $l),
                $notification->lines
            )));
            $rendered = [
                'subject' => trim($notification->title) !== '' ? $notification->title : (string) config('app.name', 'Intercity Wheels'),
                'lines' => $rawLines !== [] ? $rawLines : [$notification->message],
            ];
        } else {
            $rendered = PlatformSetting::resolveEmailTemplate(
                $notification->event,
                $tokens,
                $notification->title,
                $notification->message,
                $notification->lines
            );
        }

        $slug = PlatformSetting::emailEventSlug($notification->event);
        $evMeta = PlatformSetting::emailEventsMeta()[$slug] ?? null;
        $eventLabel = $overrideEventLabel ?? ($evMeta['label'] ?? $notification->title);

        $meta = array_filter([
            'category' => $notification->category,
            'action_url' => $notification->actionUrl,
            'is_test' => $extraMeta['is_test'] ?? null,
            'manual_resend' => $extraMeta['manual_resend'] ?? null,
            'resent_from_log_id' => $extraMeta['resent_from_log_id'] ?? null,
            'triggered_by' => $extraMeta['triggered_by'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        EmailLog::record([
            'event' => ! empty($extraMeta['is_test']) ? 'system.smtp_test' : $notification->event,
            'event_label' => $eventLabel,
            'status' => $status,
            'recipient_user_id' => $recipientUserId,
            'recipient_name' => $recipientName,
            'recipient_email' => strtolower(trim($recipientEmail)),
            'subject' => mb_substr($rendered['subject'], 0, 250),
            'body_text' => implode("\n", $rendered['lines']),
            'mailer' => (string) config('mail.default', 'log'),
            'from_address' => (string) config('mail.from.address', ''),
            'booking_reference' => isset($notification->meta['booking_reference'])
                ? (string) $notification->meta['booking_reference']
                : null,
            'error_message' => $errorMessage,
            'meta' => $meta !== [] ? $meta : null,
            'sent_at' => now(),
        ]);
    }

    public function resolveCustomerUser(Booking $booking): ?User
    {
        if ($booking->customer_user_id) {
            $user = $booking->customer ?? User::find($booking->customer_user_id);
            if ($user) {
                return $user;
            }
        }

        $email = strtolower(trim((string) $booking->customer_email));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $user = User::where('email', $email)->first();
            if ($user) {
                return $user;
            }
        }

        $digits = preg_replace('/[^0-9]/', '', (string) $booking->customer_phone) ?? '';
        $last10 = strlen($digits) >= 10 ? substr($digits, -10) : $digits;

        if (strlen($last10) === 10) {
            return User::where('phone', 'like', '%'.$last10.'%')->first();
        }

        return null;
    }

    public function resolveDriverUser(?Driver $driver): ?User
    {
        if (! $driver) {
            return null;
        }

        $exact = User::where('role', 'driver')->where('phone', $driver->phone)->first();
        if ($exact) {
            return $exact;
        }

        $digits = preg_replace('/[^0-9]/', '', (string) $driver->phone) ?? '';
        $last10 = strlen($digits) >= 10 ? substr($digits, -10) : $digits;

        if (strlen($last10) === 10) {
            return User::where('role', 'driver')
                ->where('phone', 'like', '%'.$last10.'%')
                ->first();
        }

        return null;
    }

    /**
     * @return Collection<int, User>
     */
    private function resolveVerifiedDriverUsers(): Collection
    {
        $drivers = Driver::where('is_verified', true)->get();
        $users = collect();

        foreach ($drivers as $driver) {
            $user = $this->resolveDriverUser($driver);
            if ($user && ! $users->contains('id', $user->id)) {
                $users->push($user);
            }
        }

        return $users;
    }
}
