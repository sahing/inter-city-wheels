<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Driver;
use App\Models\DriverDueSettlement;
use App\Models\PaymentAttempt;
use App\Models\PlatformSetting;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class RazorpayService
{
    public function isReady(): bool
    {
        $creds = PlatformSetting::razorpayCredentials();

        return $creds['enabled']
            && $creds['key_id'] !== ''
            && $creds['key_secret'] !== '';
    }

    /**
     * Create a Razorpay Order via Orders API for the booking's payable-now amount.
     *
     * @return array{order_id: string, amount_paise: int, currency: string, key_id: string, display_name: string, mode: string}
     */
    public function createOrder(Booking $booking, float $amountInr): array
    {
        return $this->createCustomOrder(
            receipt: substr((string) $booking->booking_reference, 0, 40),
            amountInr: $amountInr,
            notes: [
                'booking_reference' => (string) $booking->booking_reference,
                'payment_mode' => (string) ($booking->payment_mode ?? 'full_online'),
                'route_summary' => (string) $booking->route_summary,
            ],
        );
    }

    /**
     * Create a Razorpay Order for a generic platform receipt (e.g. driver company-due settlement).
     *
     * @param  array<string, string>  $notes
     * @return array{order_id: string, amount_paise: int, currency: string, key_id: string, display_name: string, mode: string}
     */
    public function createCustomOrder(string $receipt, float $amountInr, array $notes = []): array
    {
        $creds = PlatformSetting::razorpayCredentials();

        if (! $creds['enabled'] || $creds['key_id'] === '' || $creds['key_secret'] === '') {
            throw new RuntimeException('Razorpay is not configured by the platform administrator.');
        }

        // Razorpay requires minimum 100 paise (₹1.00).
        $amountPaise = max(100, (int) round($amountInr * 100));

        $response = Http::withBasicAuth($creds['key_id'], $creds['key_secret'])
            ->acceptJson()
            ->timeout(12)
            ->post('https://api.razorpay.com/v1/orders', [
                'amount' => $amountPaise,
                'currency' => 'INR',
                'receipt' => substr($receipt, 0, 40),
                'notes' => $notes,
            ]);

        if (! $response->successful()) {
            $errMsg = $response->json('error.description')
                ?? $response->json('message')
                ?? 'Unable to initiate Razorpay checkout order.';

            throw new RuntimeException((string) $errMsg);
        }

        $orderId = (string) ($response->json('id') ?? '');
        if ($orderId === '') {
            throw new RuntimeException('Razorpay did not return a valid order id.');
        }

        return [
            'order_id' => $orderId,
            'amount_paise' => $amountPaise,
            'currency' => (string) ($response->json('currency') ?? 'INR'),
            'key_id' => $creds['key_id'],
            'display_name' => $creds['display_name'],
            'mode' => $creds['mode'],
        ];
    }

    public function verifySignature(string $orderId, string $paymentId, string $signature): bool
    {
        $creds = PlatformSetting::razorpayCredentials();
        if ($creds['key_secret'] === '' || $orderId === '' || $paymentId === '' || $signature === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $orderId.'|'.$paymentId, $creds['key_secret']);

        return hash_equals($expected, $signature);
    }

    /**
     * Verify an inbound Razorpay Webhook X-Razorpay-Signature header against the raw request body.
     */
    public function verifyWebhookSignature(string $rawBody, string $signatureHeader): bool
    {
        $secret = PlatformSetting::razorpayWebhookSecret();
        $sig = trim($signatureHeader);
        if ($secret === '' || $sig === '' || $rawBody === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($expected, $sig);
    }

    /**
     * Idempotently finalize a booking payment verified by Checkout signature or signed Webhook.
     *
     * @return array{booking: Booking, already_verified: bool}
     */
    public function completeBookingPayment(
        Booking $booking,
        string $orderId,
        string $paymentId,
        string $signature,
        ?int $actorUserId = null,
    ): array {
        if (in_array($booking->payment_status, ['paid', 'partial_paid'], true)) {
            return [
                'booking' => $booking->fresh(),
                'already_verified' => true,
            ];
        }

        $alreadyVerified = false;
        $confirmedBooking = DB::transaction(function () use ($booking, $paymentId, $signature, &$alreadyVerified) {
            $locked = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            if (in_array($locked->payment_status, ['paid', 'partial_paid'], true)) {
                $alreadyVerified = true;

                return $locked;
            }

            $targetStatus = ($locked->status === BookingWorkflow::REQUESTED && ! $locked->is_beyond_region)
                ? BookingWorkflow::CONFIRMED
                : (string) $locked->status;

            $paidStatus = $locked->payment_mode === 'part_pay' ? 'partial_paid' : 'paid';

            return app(BookingWorkflow::class)->transition($locked, $targetStatus, [
                'payment_gateway' => 'razorpay',
                'payment_status' => $paidStatus,
                'razorpay_payment_id' => $paymentId,
                'razorpay_signature' => $signature,
            ]);
        });

        if ($alreadyVerified) {
            return [
                'booking' => $confirmedBooking->fresh(),
                'already_verified' => true,
            ];
        }

        $attempt = PaymentAttempt::where('booking_id', $confirmedBooking->id)
            ->where('gateway_order_id', $orderId)
            ->latest('id')
            ->first();

        if ($attempt) {
            $attempt->forceFill([
                'status' => 'verified',
                'gateway_payment_id' => $paymentId,
                'resolved_at' => now(),
            ])->save();
        } else {
            PaymentAttempt::create([
                'booking_id' => $confirmedBooking->id,
                'user_id' => $actorUserId ?? $confirmedBooking->customer_user_id,
                'payment_mode' => (string) ($confirmedBooking->payment_mode ?: 'full_online'),
                'payment_channel' => 'razorpay',
                'amount' => (float) ($confirmedBooking->advance_amount ?? $confirmedBooking->total_amount),
                'status' => 'verified',
                'gateway_order_id' => $orderId,
                'gateway_payment_id' => $paymentId,
                'attempted_at' => now(),
                'resolved_at' => now(),
            ]);
        }

        if ($confirmedBooking->service_type !== 'bus') {
            app(BiddingService::class)->openForNewBooking($confirmedBooking);
        }

        app(NotificationService::class)->bookingCreated($confirmedBooking, 'razorpay');
        app(ReferralService::class)->handleBookingQualifyingEvent($confirmedBooking);

        return [
            'booking' => $confirmedBooking->fresh(),
            'already_verified' => false,
        ];
    }

    /**
     * Idempotently finalize a driver due settlement verified by Checkout signature or signed Webhook.
     *
     * @return array{settlement: DriverDueSettlement, already_verified: bool}
     */
    public function completeDueSettlementPayment(
        DriverDueSettlement $settlement,
        string $paymentId,
        string $signature,
    ): array {
        if ($settlement->status === DriverDueSettlement::STATUS_PAID) {
            return [
                'settlement' => $settlement->fresh('driver'),
                'already_verified' => true,
            ];
        }

        $alreadyVerified = false;
        $updated = DB::transaction(function () use ($settlement, $paymentId, $signature, &$alreadyVerified) {
            $locked = DriverDueSettlement::whereKey($settlement->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === DriverDueSettlement::STATUS_PAID) {
                $alreadyVerified = true;

                return $locked->fresh('driver');
            }

            $lockedDriver = Driver::whereKey($locked->driver_id)->lockForUpdate()->firstOrFail();
            $lockedDriver->wallet_balance = round((float) $lockedDriver->wallet_balance + (float) $locked->amount, 2);
            $lockedDriver->save();

            $tx = WalletTransaction::create([
                'driver_id' => $lockedDriver->id,
                'booking_id' => null,
                'type' => WalletTransaction::TYPE_CREDIT,
                'reason' => WalletTransaction::REASON_ADJUSTMENT,
                'amount' => (float) $locked->amount,
                'balance_after' => $lockedDriver->wallet_balance,
                'description' => "Company due settled via Payment Gateway {$locked->settlement_reference} (Pay ID {$paymentId})",
            ]);

            $locked->forceFill([
                'status' => DriverDueSettlement::STATUS_PAID,
                'razorpay_payment_id' => $paymentId,
                'razorpay_signature' => $signature,
                'wallet_transaction_id' => $tx->id,
                'verified_at' => now(),
            ])->save();

            return $locked->fresh('driver');
        });

        if (! $alreadyVerified) {
            app(NotificationService::class)->dueSettlementVerified($updated, true);
        }

        return [
            'settlement' => $updated,
            'already_verified' => $alreadyVerified,
        ];
    }

    /**
     * Record a failed payment attempt reported by Razorpay webhook without altering already-paid records.
     */
    public function markOrderPaymentFailed(string $orderId, string $paymentId, string $reason): void
    {
        if ($orderId === '') {
            return;
        }

        $attempt = PaymentAttempt::where('gateway_order_id', $orderId)
            ->where('status', 'initiated')
            ->latest('id')
            ->first();

        if ($attempt) {
            $attempt->forceFill([
                'status' => 'failed',
                'gateway_payment_id' => $paymentId !== '' ? $paymentId : $attempt->gateway_payment_id,
                'notes' => mb_substr($reason !== '' ? $reason : 'Razorpay payment failed (webhook)', 0, 250),
                'resolved_at' => now(),
            ])->save();
        }
    }
}
