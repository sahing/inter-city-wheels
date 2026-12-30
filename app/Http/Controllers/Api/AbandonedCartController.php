<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AbandonedCart;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AbandonedCartController extends Controller
{
    public function track(Request $request): JsonResponse
    {
        $user = auth()->user();
        if ($user && in_array($user->role, ['admin', 'driver'], true)) {
            return response()->json([
                'success' => true,
                'skipped' => true,
            ]);
        }

        // Support JSON body OR FormData with JSON string `payload` (from sendBeacon)
        if ($request->has('payload') && is_string($request->input('payload'))) {
            $decoded = json_decode((string) $request->input('payload'), true);
            if (is_array($decoded)) {
                $request->merge($decoded);
            }
        }

        $validated = $request->validate([
            'cart_token' => ['required', 'string', 'regex:/^[A-Za-z0-9\-_]{8,80}$/'],
            'service_type' => 'nullable|string|in:cab,bus',
            'trip_type' => 'nullable|string|in:oneway,roundtrip,local,airport,bus',
            'current_step' => 'nullable|integer|min:1|max:5',
            'abandonment_stage' => 'nullable|string|in:route_search,vehicle_selection,checkout_details,login_gate,payment_method,upi_qr,upi_utr,berth_selection',
            'from_city' => 'nullable|string|max:150',
            'to_city' => 'nullable|string|max:150',
            'route_summary' => 'nullable|string|max:255',
            'pickup_location' => 'nullable|string|max:255',
            'drop_location' => 'nullable|string|max:255',
            'departure_time' => 'nullable|string|max:80',
            'return_time' => 'nullable|string|max:80',
            'fleet_category' => 'nullable|string|max:50',
            'local_package' => 'nullable|string|max:60',
            'distance_km' => 'nullable|integer|min:0|max:50000',
            'estimated_total' => 'nullable|numeric|min:0|max:9999999',
            'coupon_code' => 'nullable|string|max:50',
            'payment_mode' => 'nullable|string|max:40',
            'payment_channel' => 'nullable|string|max:40',
            'customer_name' => 'nullable|string|max:120',
            'customer_phone' => 'nullable|string|max:30',
            'customer_email' => 'nullable|string|max:150',
            'is_leaving' => 'nullable|boolean',
            'cart_payload' => 'nullable|array',
        ]);

        $token = (string) $validated['cart_token'];
        $existing = AbandonedCart::where('cart_token', $token)->first();

        if ($existing) {
            if ($existing->user_id && $user && (int) $existing->user_id !== (int) $user->id) {
                return response()->json([
                    'success' => true,
                    'skipped' => true,
                ]);
            }

            if ($existing->status === AbandonedCart::STATUS_CONVERTED) {
                return response()->json([
                    'success' => true,
                    'already_converted' => true,
                ]);
            }
        }

        $isLeaving = $request->boolean('is_leaving');
        $stage = $validated['abandonment_stage'] ?? $existing?->abandonment_stage ?? 'route_search';
        $currentStep = (int) ($validated['current_step'] ?? $existing?->current_step ?? 1);
        $furthestStep = max((int) ($existing?->furthest_step ?? 1), $currentStep);

        $fromCity = $this->cleanText($validated['from_city'] ?? $existing?->from_city, 150);
        $toCity = $this->cleanText($validated['to_city'] ?? $existing?->to_city, 150);
        $routeSummary = $this->cleanText($validated['route_summary'] ?? null, 255);
        if ($routeSummary === null && ($fromCity !== null || $toCity !== null)) {
            $routeSummary = trim(($fromCity ?? '').($toCity ? ' → '.$toCity : ''));
        }
        $routeSummary ??= $existing?->route_summary;

        $customerName = $this->cleanText($validated['customer_name'] ?? null, 120)
            ?? $existing?->customer_name
            ?? ($user ? $this->cleanText($user->name, 120) : null);
        $customerPhone = $this->cleanText($validated['customer_phone'] ?? null, 30)
            ?? $existing?->customer_phone
            ?? ($user ? $this->cleanText($user->phone, 30) : null);
        $customerEmail = $this->cleanText($validated['customer_email'] ?? null, 150)
            ?? $existing?->customer_email
            ?? ($user ? $this->cleanText($user->email, 150) : null);

        if ($customerEmail && strtolower($customerEmail) === 'traveller@intercitywheels.com') {
            $customerEmail = $user ? $this->cleanText($user->email, 150) : null;
        }

        $isRecentTrailingSameStage = $existing
            && $existing->status === AbandonedCart::STATUS_ABANDONED
            && $existing->abandonment_stage === $stage
            && $existing->last_activity_at
            && $existing->last_activity_at->gt(now()->subSeconds(15));

        $nextStatus = match (true) {
            $isLeaving || $stage === 'login_gate' || $isRecentTrailingSameStage => AbandonedCart::STATUS_ABANDONED,
            $existing && in_array($existing->status, [AbandonedCart::STATUS_CONTACTED, AbandonedCart::STATUS_DISMISSED], true) => $existing->status,
            default => AbandonedCart::STATUS_IN_PROGRESS,
        };

        $now = now();
        $abandonedAt = $nextStatus === AbandonedCart::STATUS_ABANDONED
            ? ($existing?->abandoned_at ?? $now)
            : $existing?->abandoned_at;

        $incomingPayload = array_key_exists('cart_payload', $validated) && is_array($validated['cart_payload'])
            ? $validated['cart_payload']
            : (is_array($existing?->cart_payload) ? $existing->cart_payload : []);

        $stageHistory = is_array($existing?->cart_payload['stage_history'] ?? null)
            ? $existing->cart_payload['stage_history']
            : [];
        $lastStageEntry = $stageHistory !== [] ? $stageHistory[count($stageHistory) - 1] : null;
        if (! $lastStageEntry || ($lastStageEntry['stage'] ?? null) !== $stage) {
            $stageHistory[] = [
                'stage' => $stage,
                'step' => $currentStep,
                'at' => $now->toIso8601String(),
            ];
            if (count($stageHistory) > 15) {
                $stageHistory = array_slice($stageHistory, -15);
            }
        }
        $incomingPayload['stage_history'] = $stageHistory;

        $attributes = [
            'user_id' => $user?->id ?? $existing?->user_id,
            'status' => $nextStatus,
            'service_type' => $validated['service_type'] ?? $existing?->service_type ?? 'cab',
            'trip_type' => $validated['trip_type'] ?? $existing?->trip_type,
            'current_step' => $currentStep,
            'furthest_step' => $furthestStep,
            'abandonment_stage' => $stage,
            'from_city' => $fromCity,
            'to_city' => $toCity,
            'route_summary' => $routeSummary,
            'pickup_location' => $this->cleanText($validated['pickup_location'] ?? null, 255) ?? $existing?->pickup_location,
            'drop_location' => $this->cleanText($validated['drop_location'] ?? null, 255) ?? $existing?->drop_location,
            'departure_time' => $this->cleanText($validated['departure_time'] ?? null, 80) ?? $existing?->departure_time,
            'return_time' => $this->cleanText($validated['return_time'] ?? null, 80) ?? $existing?->return_time,
            'fleet_category' => $this->cleanText($validated['fleet_category'] ?? null, 50) ?? $existing?->fleet_category,
            'local_package' => $this->cleanText($validated['local_package'] ?? null, 60) ?? $existing?->local_package,
            'distance_km' => array_key_exists('distance_km', $validated) ? $validated['distance_km'] : $existing?->distance_km,
            'estimated_total' => array_key_exists('estimated_total', $validated)
                ? round((float) $validated['estimated_total'], 2)
                : (float) ($existing?->estimated_total ?? 0),
            'coupon_code' => isset($validated['coupon_code']) && trim((string) $validated['coupon_code']) !== ''
                ? strtoupper(mb_substr(trim((string) $validated['coupon_code']), 0, 50))
                : $existing?->coupon_code,
            'payment_mode' => $this->cleanText($validated['payment_mode'] ?? null, 40) ?? $existing?->payment_mode,
            'payment_channel' => $this->cleanText($validated['payment_channel'] ?? null, 40) ?? $existing?->payment_channel,
            'customer_name' => $customerName,
            'customer_phone' => $customerPhone,
            'customer_email' => $customerEmail,
            'cart_payload' => $incomingPayload,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) ($request->userAgent() ?? ''), 0, 255) ?: null,
            'last_activity_at' => $now,
            'abandoned_at' => $abandonedAt,
        ];

        $cart = AbandonedCart::updateOrCreate(
            ['cart_token' => $token],
            $attributes
        );

        return response()->json([
            'success' => true,
            'status' => $cart->effectiveStatus(),
        ]);
    }

    private function cleanText(?string $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, $maxLength);
    }
}
