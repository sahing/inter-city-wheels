<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\DriverDueSettlement;
use App\Services\RazorpayService;
use Illuminate\Http\Request;

class RazorpayWebhookController extends Controller
{
    public function __construct(private readonly RazorpayService $razorpay) {}

    /**
     * Handle signed server-to-server Razorpay webhooks as a production safety fallback
     * when a customer closes the browser before the synchronous Checkout handler completes.
     */
    public function handle(Request $request)
    {
        $rawBody = (string) $request->getContent();
        $signature = (string) $request->header('X-Razorpay-Signature', '');

        if (! $this->razorpay->verifyWebhookSignature($rawBody, $signature)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid Razorpay webhook signature.',
            ], 401);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid JSON webhook payload.',
            ], 400);
        }

        $event = (string) ($payload['event'] ?? '');
        $paymentEntity = $payload['payload']['payment']['entity'] ?? [];
        $orderEntity = $payload['payload']['order']['entity'] ?? [];
        $orderId = trim((string) ($paymentEntity['order_id'] ?? $orderEntity['id'] ?? ''));
        $paymentId = trim((string) ($paymentEntity['id'] ?? ''));

        if ($event === 'payment.failed') {
            $reason = trim((string) ($paymentEntity['error_description'] ?? $paymentEntity['error_reason'] ?? 'Payment failed'));
            $this->razorpay->markOrderPaymentFailed($orderId, $paymentId, $reason);

            return response()->json([
                'success' => true,
                'received' => true,
                'event' => $event,
                'status' => 'failed_recorded',
            ]);
        }

        if (! in_array($event, ['payment.captured', 'order.paid'], true)) {
            return response()->json([
                'success' => true,
                'received' => true,
                'ignored' => $event ?: 'unknown_event',
            ]);
        }

        if ($orderId === '' || $paymentId === '') {
            return response()->json([
                'success' => true,
                'received' => true,
                'ignored' => 'missing_order_or_payment_id',
            ]);
        }

        $booking = Booking::where('razorpay_order_id', $orderId)->first();
        if ($booking) {
            $result = $this->razorpay->completeBookingPayment(
                $booking,
                $orderId,
                $paymentId,
                'webhook:'.$signature,
            );

            return response()->json([
                'success' => true,
                'received' => true,
                'target' => 'booking',
                'booking_reference' => $result['booking']->booking_reference,
                'already_verified' => $result['already_verified'],
            ]);
        }

        $settlement = DriverDueSettlement::where('razorpay_order_id', $orderId)->first();
        if ($settlement) {
            $result = $this->razorpay->completeDueSettlementPayment(
                $settlement,
                $paymentId,
                'webhook:'.$signature,
            );

            return response()->json([
                'success' => true,
                'received' => true,
                'target' => 'driver_due_settlement',
                'settlement_reference' => $result['settlement']->settlement_reference,
                'already_verified' => $result['already_verified'],
            ]);
        }

        return response()->json([
            'success' => true,
            'received' => true,
            'ignored' => 'order_not_found',
        ]);
    }
}
