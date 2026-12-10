<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\PlatformSetting;

class InvoiceService
{
    /**
     * Build the structured invoice payload for a booking.
     *
     * @return array<string, mixed>
     */
    public function buildPayload(Booking $booking): array
    {
        $booking->loadMissing('driver');
        $tpl = PlatformSetting::invoiceSettings();

        $prefix = trim((string) ($tpl['invoice_prefix'] ?? 'INV')) ?: 'INV';
        $invoiceNumber = $prefix.'-'.date('Y', strtotime((string) ($booking->created_at ?? now()))).'-'.$booking->booking_reference;
        $invoiceDate = $booking->created_at ? $booking->created_at->format('d M Y, h:i A') : now()->format('d M Y, h:i A');

        $cgstPct = max(0.0, (float) ($tpl['invoice_cgst_pct'] ?? 2.5));
        $sgstPct = max(0.0, (float) ($tpl['invoice_sgst_pct'] ?? 2.5));

        $extraKmFare = (float) ($booking->extra_km_fare ?? 0);
        $routeAdditionalFare = (float) ($booking->route_additional_fare ?? 0);
        $customPriceFieldsFare = (float) ($booking->custom_price_fields_fare ?? 0);

        $taxableBase = round(
            $booking->base_fare
            + $extraKmFare
            + $routeAdditionalFare
            + $customPriceFieldsFare
            + $booking->addon_fare
            - $booking->discount_fare,
            2
        );
        $cgst = round($taxableBase * ($cgstPct / 100), 2);
        $sgst = round($taxableBase * ($sgstPct / 100), 2);

        $termsLines = array_values(array_filter(
            array_map('trim', preg_split('/\r\n|\r|\n/', (string) ($tpl['invoice_terms'] ?? '')) ?: []),
            static fn ($line) => $line !== ''
        ));

        return [
            'invoice_number' => $invoiceNumber,
            'invoice_date' => $invoiceDate,
            'template' => [
                'style' => $tpl['invoice_template_style'] ?? 'classic_gst',
                'accent_color' => $tpl['invoice_accent_color'] ?? '#d49b4c',
                'title' => $tpl['invoice_title'] ?? 'TAX INVOICE',
                'prefix' => $prefix,
                'brand_name' => $tpl['invoice_brand_name'] ?? 'INTERCITY WHEELS',
                'place_of_supply' => $tpl['invoice_place_of_supply'] ?? 'Maharashtra (27)',
                'cgst_pct' => $cgstPct,
                'sgst_pct' => $sgstPct,
                'show_stamp' => ($tpl['invoice_show_stamp'] ?? '1') === '1',
                'show_otp' => ($tpl['invoice_show_otp'] ?? '1') === '1',
                'show_seal' => ($tpl['invoice_show_seal'] ?? '1') === '1',
                'seal_url' => $tpl['invoice_seal_url'] ?? '',
                'signature_url' => $tpl['invoice_signature_url'] ?? '',
                'terms' => $termsLines,
                'signatory_name' => $tpl['invoice_signatory_name'] ?? 'IntercityWheels Mobility Services',
                'signatory_label' => $tpl['invoice_signatory_label'] ?? 'Authorized Signatory',
            ],
            'company' => [
                'brand_name' => $tpl['invoice_brand_name'] ?? 'INTERCITY WHEELS',
                'name' => $tpl['invoice_company_legal'] ?? 'Intercity Wheels Pvt. Ltd.',
                'gstin' => $tpl['invoice_gstin'] ?? ' 19AAJCI2327Q1ZZ',
                'hsn_sac' => $tpl['invoice_sac_code'] ?? '996412 (Passenger Transport Service)',
                'place_of_supply' => $tpl['invoice_place_of_supply'] ?? 'Maharashtra (27)',
                'address' => $tpl['invoice_company_address'] ?? 'Floor 4, Tech Vista Towers, Senapati Bapat Road, Pune - 411016, Maharashtra, India',
                'support_phone' => $tpl['invoice_support_phone'] ?? '700 3434 088',
                'support_email' => $tpl['invoice_support_email'] ?? 'intercitywheelscompany@gmail.com',
                'website' => 'https://intercitywheels.com',
            ],
            'customer' => [
                'name' => $booking->customer_name,
                'phone' => $booking->customer_phone,
                'email' => $booking->customer_email ?? 'intercitywheelscompany@gmail.com',
                'pickup_location' => $booking->pickup_location,
                'drop_location' => $booking->drop_location,
                'trip_type' => strtoupper($booking->trip_type ?? 'One-Way'),
                'service_type' => strtoupper($booking->service_type ?? 'Cab'),
                'cab_type' => $booking->cab_type,
                'route' => $booking->route_summary,
                'travel_date' => $booking->departure_time ? $booking->departure_time->format('d M Y, h:i A') : 'Scheduled Departure',
            ],
            'driver' => $booking->driver ? [
                'name' => $booking->driver->name,
                'phone' => $booking->driver->phone,
                'vehicle_model' => $booking->driver->vehicle_model,
                'vehicle_plate' => $booking->driver->vehicle_plate,
                'rating' => $booking->driver->rating,
            ] : null,
            'charges' => [
                'base_fare' => $booking->base_fare,
                'toll_fare' => $booking->toll_fare,
                'extra_km_fare' => $extraKmFare,
                'route_additional_fare' => $routeAdditionalFare,
                'custom_price_fields_fare' => $customPriceFieldsFare,
                'booked_distance_km' => (int) ($booking->booked_distance_km ?? 0),
                'actual_distance_km' => (int) ($booking->actual_distance_km ?? 0),
                'extra_km' => (int) ($booking->extra_km ?? 0),
                'extra_km_rate' => (float) ($booking->extra_km_rate ?? 0),
                'fare_breakdown' => $booking->fare_breakdown,
                'addon_fare' => $booking->addon_fare,
                'discount_fare' => $booking->discount_fare,
                'taxable_amount' => $taxableBase,
                'cgst' => $cgst,
                'sgst' => $sgst,
                'total_amount' => $booking->total_amount,
            ],
            'payment' => [
                'method' => match ($booking->payment_mode) {
                    'part_pay' => 'Part Pay ('.((float) $booking->advance_percentage).'% Advance Online + Balance to Driver)',
                    'full_upi' => $booking->payment_collection_by === 'driver'
                        ? 'Full UPI (Driver to Collect on Completion)'
                        : 'Full UPI Payment (Direct UPI / UTR)',
                    'cash' => 'Pay Cash / UPI to Chauffeur',
                    default => 'Online Escrow (Prepaid UPI / Card)',
                },
                'payment_mode' => $booking->payment_mode ?? 'full_online',
                'payment_gateway' => $booking->payment_gateway ?? 'manual',
                'payment_status' => $booking->payment_status ?? 'paid',
                'payment_collection_by' => $booking->payment_collection_by ?? 'platform',
                'upi_utr' => $booking->upi_utr,
                'upi_verified_at' => $booking->upi_verified_at?->toIso8601String(),
                'driver_collected_amount' => $booking->driver_collected_amount,
                'advance_percentage' => $booking->advance_percentage ?? 100.0,
                'advance_amount' => $booking->advance_amount ?? (float) $booking->total_amount,
                'balance_amount' => $booking->balance_amount ?? 0.0,
                'transaction_ref' => $booking->razorpay_payment_id
                    ?: ($booking->upi_utr ? 'UTR-'.$booking->upi_utr : ('TXN-'.strtoupper(substr(md5($booking->booking_reference), 0, 10)))),
                'status' => match ($booking->payment_status) {
                    'pending' => 'PAYMENT PENDING',
                    'pending_upi_verification' => 'UPI UTR PENDING ADMIN CONFIRMATION',
                    'awaiting_upi_utr' => 'AWAITING UPI UTR',
                    'driver_collect' => 'DRIVER TO COLLECT ON COMPLETION',
                    'upi_rejected' => 'UTR REJECTED · DRIVER COLLECTS',
                    'partial_paid' => 'PARTIAL ADVANCE ('.((float) $booking->advance_percentage).'%)',
                    'pay_on_pickup' => 'PAY TO CHAUFFEUR',
                    default => match ($booking->payment_mode) {
                        'part_pay' => $booking->driver_collected_at ? 'PAID IN FULL (DRIVER SETTLED)' : 'PARTIAL ADVANCE ('.((float) $booking->advance_percentage).'%)',
                        'cash' => $booking->driver_collected_at ? 'COLLECTED BY CHAUFFEUR' : 'PAY TO CHAUFFEUR',
                        default => 'PAID IN FULL',
                    },
                },
                'start_otp' => $booking->start_otp,
            ],
        ];
    }
}
