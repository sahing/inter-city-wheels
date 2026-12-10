<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformSetting extends Model
{
    protected $fillable = ['key', 'value'];

    public static function get(string $key, ?string $default = null): ?string
    {
        $setting = static::where('key', $key)->first();

        return $setting ? $setting->value : $default;
    }

    public static function set(string $key, ?string $value): static
    {
        return static::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    public static function isSchedulesAndBerthsEnabled(): bool
    {
        return static::get('enable_schedules_and_berths', '0') === '1';
    }

    /**
     * Default pricing, night stay, hours, and booking condition values.
     *
     * @return array<string, string>
     */
    public static function pricingDefaults(): array
    {
        return [
            'addon_pet_friendly_rate' => '350',
            'addon_night_allowance_rate' => '400',
            'addon_luggage_carrier_rate' => '200',
            'night_stay_start_hour' => '23:00',
            'night_stay_end_hour' => '06:00',
            'roundtrip_min_km_per_day' => '250',
            'driver_day_allowance' => '0',
            'free_waiting_minutes' => '45',
            'waiting_charge_per_hour' => '150',
            'free_cancellation_hours' => '1',
            'other_booking_conditions' => 'Highway tolls, state taxes & parking as applicable. Night stay applies during configured night hours.',
            'terms_oneway' => 'Point-to-point drop only. Highway tolls, state taxes & parking as applicable.',
            'terms_roundtrip' => 'Round-trip min 250 km/day. Night stay, highway tolls, state taxes & parking as applicable.',
            'terms_local' => 'Extra km and extra hour charges apply beyond selected package limits. Parking & tolls extra.',
            'terms_airport' => 'Includes 45 min flight delay buffer. Airport parking & terminal entry charges as applicable.',
            'bidding_min_service_charge_pct' => '15',
            'bidding_max_service_charge_pct' => '75',
        ];
    }

    /**
     * Load all configurable pricing & booking condition settings with defaults.
     *
     * @return array<string, string>
     */
    public static function pricingSettings(): array
    {
        $defaults = static::pricingDefaults();
        $stored = static::whereIn('key', array_keys($defaults))->pluck('value', 'key')->all();

        $resolved = [];
        foreach ($defaults as $key => $default) {
            $val = $stored[$key] ?? null;
            $resolved[$key] = ($val !== null && $val !== '') ? (string) $val : $default;
        }

        return $resolved;
    }

    /**
     * Default checkout payment options and advance percentage.
     *
     * @return array<string, string>
     */
    public static function paymentDefaults(): array
    {
        return [
            'payment_advance_pct' => '20',
            'payment_show_full_online' => '1',
            'payment_show_part_pay' => '1',
            'payment_show_full_upi' => '1',
            'payment_show_cash' => '1',
            'payment_default_option' => 'full_online',
            'upi_id' => 'intercitywheels@upi',
            'upi_payee_name' => 'Intercity Wheels',
            'upi_instructions' => 'Scan QR or pay to this UPI ID via GPay, PhonePe, Paytm, or BHIM, then enter your 12-digit UTR / Ref ID for Admin confirmation (or choose Driver Collection on completion).',
            'upi_qr_url' => '',
            'payment_gateway' => 'manual',
            'razorpay_mode' => 'test',
            'razorpay_key_id' => '',
            'razorpay_display_name' => 'Intercity Wheels',
            'razorpayx_account_number' => '',
        ];
    }

    /**
     * Load all configurable checkout payment settings with defaults.
     * Never exposes the Razorpay Key Secret to public view payloads.
     *
     * @return array<string, string>
     */
    public static function paymentSettings(): array
    {
        $defaults = static::paymentDefaults();
        $stored = static::whereIn('key', array_keys($defaults))->pluck('value', 'key')->all();

        $resolved = [];
        foreach ($defaults as $key => $default) {
            $val = $stored[$key] ?? null;
            $resolved[$key] = ($val !== null && $val !== '') ? (string) $val : $default;
        }

        $secret = static::get('razorpay_key_secret', '');
        $resolved['razorpay_secret_configured'] = ($secret !== null && trim($secret) !== '') ? '1' : '0';

        $webhookSecret = static::razorpayWebhookSecret();
        $resolved['razorpay_webhook_secret_configured'] = $webhookSecret !== '' ? '1' : '0';

        $rzpCreds = static::razorpayCredentials();
        $resolved['razorpay_active'] = ($rzpCreds['enabled'] && $rzpCreds['key_id'] !== '' && $rzpCreds['key_secret'] !== '') ? '1' : '0';

        return $resolved;
    }

    /**
     * Server-only Razorpay Webhook Secret. Never serialize to views.
     */
    public static function razorpayWebhookSecret(): string
    {
        $stored = trim((string) (static::get('razorpay_webhook_secret', '') ?? ''));
        if ($stored !== '') {
            return $stored;
        }

        return trim((string) (config('services.razorpay.webhook_secret') ?? ''));
    }

    /**
     * Server-only Razorpay credentials (Key ID + Secret). Never serialize to views.
     *
     * @return array{enabled: bool, mode: string, key_id: string, key_secret: string, display_name: string}
     */
    public static function razorpayCredentials(): array
    {
        $gateway = static::get('payment_gateway', 'manual') ?? 'manual';
        $keyId = trim((string) (static::get('razorpay_key_id', '') ?? ''));
        $keySecret = trim((string) (static::get('razorpay_key_secret', '') ?? ''));

        if ($keyId === '' && config('services.razorpay.key_id')) {
            $keyId = trim((string) config('services.razorpay.key_id'));
        }
        if ($keySecret === '' && config('services.razorpay.key_secret')) {
            $keySecret = trim((string) config('services.razorpay.key_secret'));
        }

        return [
            'enabled' => $gateway === 'razorpay',
            'mode' => static::get('razorpay_mode', 'test') ?? 'test',
            'key_id' => $keyId,
            'key_secret' => $keySecret,
            'display_name' => trim((string) (static::get('razorpay_display_name', 'Intercity Wheels') ?? 'Intercity Wheels')) ?: 'Intercity Wheels',
        ];
    }

    /**
     * Default invoice template style, company branding, GST rates, and terms.
     *
     * @return array<string, string>
     */
    public static function invoiceDefaults(): array
    {
        return [
            'invoice_template_style' => 'classic_gst',
            'invoice_accent_color' => '#d49b4c',
            'invoice_title' => 'TAX INVOICE',
            'invoice_prefix' => 'INV',
            'invoice_brand_name' => 'INTERCITY WHEELS',
            'invoice_company_legal' => 'IntercityWheels Mobility Services Pvt. Ltd.',
            'invoice_company_address' => 'Floor 4, Tech Vista Towers, Senapati Bapat Road, Pune - 411016, Maharashtra, India',
            'invoice_gstin' => '27AAACI9912K1Z8',
            'invoice_sac_code' => '996412 (Passenger Transport Service)',
            'invoice_place_of_supply' => 'Maharashtra (27)',
            'invoice_support_phone' => '700 3434 088',
            'invoice_support_email' => 'billing@intercitywheels.com',
            'invoice_cgst_pct' => '2.5',
            'invoice_sgst_pct' => '2.5',
            'invoice_show_stamp' => '1',
            'invoice_show_otp' => '1',
            'invoice_show_seal' => '1',
            'invoice_seal_url' => '',
            'invoice_signature_url' => '',
            'invoice_terms' => "1. This is a computer-generated tax invoice and complies with Section 31 of CGST Act 2017.\n2. All tolls and state border permits are included per the scheduled booking agreement.\n3. Disputes are subject to Pune, Maharashtra jurisdiction.",
            'invoice_signatory_name' => 'IntercityWheels Mobility Services',
            'invoice_signatory_label' => 'Authorized Signatory',
        ];
    }

    /**
     * Load all configurable invoice template settings with defaults.
     *
     * @return array<string, string>
     */
    public static function invoiceSettings(): array
    {
        $defaults = static::invoiceDefaults();
        $stored = static::whereIn('key', array_keys($defaults))->pluck('value', 'key')->all();

        $resolved = [];
        foreach ($defaults as $key => $default) {
            $val = $stored[$key] ?? null;
            $resolved[$key] = ($val !== null && $val !== '') ? (string) $val : $default;
        }

        return $resolved;
    }

    /**
     * Default editable content for public Privacy Policy, Terms & Conditions, and About Us pages.
     *
     * @return array<string, string>
     */
    public static function legalDefaults(): array
    {
        return [
            'privacy_policy_title' => 'IntercityWheels Privacy Policy',
            'privacy_policy_updated_at' => 'November 2026',
            'privacy_policy_body' => "IntercityWheels Mobility Services Pvt. Ltd. is committed to protecting your personal information. When you book outstation cabs or sleeper berths through our platform, we collect minimal operational data including name, contact phone, pickup/drop GPS coordinates, and payment receipts solely to deliver and coordinate transport services.\n\n1. Operational Scope & Data Protection\nWe use your contact details, pickup/drop locations, and trip manifests strictly to dispatch verified chauffeurs, calculate transparent toll and GST billing, and send booking updates.\n\n2. Data Retention & Security\nRide records and OTP verifications are stored securely and are never sold or shared with unauthorized third parties.",
            'terms_conditions_title' => 'IntercityWheels Rider & Chauffeur Terms & Conditions',
            'terms_conditions_updated_at' => 'November 2026',
            'terms_conditions_body' => "By accessing or using IntercityWheels.com, customers and driver partners agree to be bound by these Terms of Service. All outstation trips include transparent per-km billing, toll charges, night allowance rules, and real-time OTP validation for verified chauffeur departure.\n\n1. Operational Scope & Service Fulfillment\nIntercityWheels provides verified chauffeur-driven outstation cabs and scheduled sleeper berths connecting major intercity routes and regional transit hubs. Users agree to share accurate pickup locations and verify the 4-digit ride OTP before boarding.\n\n2. Transparent Pricing & Toll Escrow\nAll displayed fares include base km distance, state highway tolls, and applicable GST. Driver bids are binding upon confirmation.",
            'about_us_title' => 'About IntercityWheels',
            'about_us_updated_at' => 'November 2026',
            'about_us_body' => "IntercityWheels Mobility Services Pvt. Ltd. is India's next-generation intercity travel and mobility platform. We connect over 2000+ cities with transparent outstation car rentals, real-time driver bidding, and luxury sleeper berths.\n\n1. Our Mission\nTo make intercity travel dependable, transparent, and enjoyable. We eliminate hidden charges, uncertain driver arrivals, and unfair pricing by providing verified chauffeurs, instant fare calculation, and guaranteed OTP ride start.\n\n2. Safety & Driver Partnership\nOur driver partners are verified chauffeurs with commercial permits and background screening. We believe in fair earnings for drivers with instant digital payouts and low commissions.",
            'about_us_url' => '/about-us',
            'legal_contact_helpline' => '700 3434 088',
            'legal_contact_email' => 'support@intercitywheels.com',
        ];
    }

    /**
     * Load editable Privacy Policy & Terms page content with defaults.
     *
     * @return array<string, string>
     */
    public static function legalSettings(): array
    {
        $defaults = static::legalDefaults();
        $stored = static::whereIn('key', array_keys($defaults))->pluck('value', 'key')->all();

        $resolved = [];
        foreach ($defaults as $key => $default) {
            $val = $stored[$key] ?? null;
            $resolved[$key] = ($val !== null && $val !== '') ? (string) $val : $default;
        }

        return $resolved;
    }

    /**
     * Single source of truth for all email-capable events, default toggles,
     * recipient labels, placeholders, and customizable templates.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function emailEventsMeta(): array
    {
        return [
            'booking_created' => [
                'event' => 'booking.created',
                'label' => 'Booking Created / Confirmed',
                'recipient' => 'Verified Customer & Verified Admins',
                'default_roles' => 'customer,admin',
                'supported_roles' => ['customer', 'admin'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{details}', '{booking_reference}', '{route}', '{pickup}', '{drop}', '{departure}', '{fare}', '{status}', '{otp}', '{payment_info}', '{action_url}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => "{message}\n\n{details}",
            ],
            'booking_driver_assigned' => [
                'event' => 'booking.driver_assigned',
                'label' => 'Chauffeur Assigned / Allotted',
                'recipient' => 'Verified Customer & Verified Driver',
                'default_roles' => 'customer,driver',
                'supported_roles' => ['customer', 'driver'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{details}', '{booking_reference}', '{route}', '{driver_name}', '{driver_phone}', '{vehicle_model}', '{vehicle_plate}', '{otp}', '{payout}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => "{message}\n\n{details}",
            ],
            'booking_driver_unassigned' => [
                'event' => 'booking.driver_unassigned',
                'label' => 'Chauffeur Unassigned / Reassignment',
                'recipient' => 'Verified Customer',
                'default_roles' => 'customer',
                'supported_roles' => ['customer'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{booking_reference}', '{route}', '{status}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => "{message}\n\nReference: {booking_reference} | Status: {status}",
            ],
            'booking_status_updated' => [
                'event' => 'booking.status_updated',
                'label' => 'Booking Status Updated',
                'recipient' => 'Verified Customer',
                'default_roles' => 'customer',
                'supported_roles' => ['customer'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{details}', '{booking_reference}', '{route}', '{from_status}', '{status}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => "{message}\n\n{details}",
            ],
            'booking_cancelled' => [
                'event' => 'booking.cancelled',
                'label' => 'Booking Cancelled',
                'recipient' => 'Verified Customer & Verified Driver',
                'default_roles' => 'customer,driver',
                'supported_roles' => ['customer', 'driver'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{details}', '{booking_reference}', '{route}', '{status}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => "{message}\n\n{details}",
            ],
            'trip_started' => [
                'event' => 'trip.started',
                'label' => 'Trip Started (OTP Verified)',
                'recipient' => 'Verified Customer & Verified Admins',
                'default_roles' => 'customer,admin',
                'supported_roles' => ['customer', 'admin'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{details}', '{booking_reference}', '{route}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => "{message}\n\n{details}",
            ],
            'trip_completed' => [
                'event' => 'trip.completed',
                'label' => 'Trip Completed & Receipt / Driver Credit',
                'recipient' => 'Verified Customer, Verified Driver & Verified Admins',
                'default_roles' => 'customer,driver,admin',
                'supported_roles' => ['customer', 'driver', 'admin'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{details}', '{booking_reference}', '{route}', '{fare}', '{payout}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => "{message}\n\n{details}",
            ],
            'booking_upi_utr_submitted' => [
                'event' => 'booking.upi_utr_submitted',
                'label' => 'UPI UTR Submitted (Verification Alert)',
                'recipient' => 'Verified Admins',
                'default_roles' => 'admin',
                'supported_roles' => ['admin'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{details}', '{booking_reference}', '{upi_utr}', '{fare}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => "{message}\n\n{details}",
            ],
            'booking_payment_verified' => [
                'event' => 'booking.payment_verified',
                'label' => 'UPI Payment Confirmed',
                'recipient' => 'Verified Customer & Verified Driver',
                'default_roles' => 'customer,driver',
                'supported_roles' => ['customer', 'driver'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{booking_reference}', '{upi_utr}', '{fare}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => '{message}',
            ],
            'booking_payment_driver_collect' => [
                'event' => 'booking.payment_driver_collect',
                'label' => 'Collect / Pay Driver Selected',
                'recipient' => 'Verified Customer, Verified Driver & Verified Admins',
                'default_roles' => 'customer,driver,admin',
                'supported_roles' => ['customer', 'driver', 'admin'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{booking_reference}', '{fare}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => '{message}',
            ],
            'bidding_opened' => [
                'event' => 'bidding.opened',
                'label' => 'Ride Auction Opened (Broadcast)',
                'recipient' => 'Verified Drivers',
                'default_roles' => 'driver',
                'supported_roles' => ['driver'],
                'default_enabled' => '0',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{details}', '{booking_reference}', '{route}', '{start_amount}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => "{message}\n\n{details}",
            ],
            'bidding_bid_placed' => [
                'event' => 'bidding.bid_placed',
                'label' => 'New Driver Bid Placed',
                'recipient' => 'Verified Admins',
                'default_roles' => 'admin',
                'supported_roles' => ['admin'],
                'default_enabled' => '0',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{booking_reference}', '{driver_name}', '{bid_amount}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => '{message}',
            ],
            'wallet_withdrawal' => [
                'event' => 'wallet.withdrawal',
                'label' => 'Driver Payout Request Submitted',
                'recipient' => 'Verified Driver & Verified Admins',
                'default_roles' => 'driver,admin',
                'supported_roles' => ['driver', 'admin'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{details}', '{amount}', '{balance_after}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => "{message}\n\n{details}",
            ],
            'wallet_payout_processed' => [
                'event' => 'wallet.payout_processed',
                'label' => 'Driver Payout Approved / Rejected',
                'recipient' => 'Verified Driver',
                'default_roles' => 'driver',
                'supported_roles' => ['driver'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{amount}', '{status}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => '{message}',
            ],
            'wallet_due_submitted' => [
                'event' => 'wallet.due_submitted',
                'label' => 'Company Due Payment Submitted',
                'recipient' => 'Verified Admins',
                'default_roles' => 'admin',
                'supported_roles' => ['admin'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{amount}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => '{message}',
            ],
            'wallet_due_settled' => [
                'event' => 'wallet.due_settled',
                'label' => 'Company Due Verified / Rejected',
                'recipient' => 'Verified Driver',
                'default_roles' => 'driver',
                'supported_roles' => ['driver'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{amount}', '{status}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => '{message}',
            ],
            'vehicle_submitted' => [
                'event' => 'vehicle.submitted',
                'label' => 'New Fleet Vehicle Submitted',
                'recipient' => 'Verified Admins',
                'default_roles' => 'admin',
                'supported_roles' => ['admin'],
                'default_enabled' => '0',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{vehicle_plate}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => '{message}',
            ],
            'vehicle_status' => [
                'event' => 'vehicle.status',
                'label' => 'Vehicle Approved / Rejected',
                'recipient' => 'Verified Driver',
                'default_roles' => 'driver',
                'supported_roles' => ['driver'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{details}', '{vehicle_plate}', '{status}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => "{message}\n\n{details}",
            ],
            'auth_email_verification' => [
                'event' => 'auth.email_verification',
                'label' => 'Account Email Verification Link',
                'recipient' => 'Account Holder (Self Verification)',
                'default_roles' => 'customer,driver,admin',
                'supported_roles' => [],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{verify_url}'],
                'default_subject' => 'Verify Your Email Address — {app_name}',
                'default_body' => "Please verify your email address for {app_name} by clicking the verification link below.\n\nOnce verified, you will receive booking confirmations, chauffeur assignments, ride OTP alerts, and receipts.",
            ],
            'booking_modification_requested' => [
                'event' => 'booking.modification_requested',
                'label' => 'Booking Route/Schedule Modification Requested',
                'recipient' => 'Verified Customer & Verified Admins',
                'default_roles' => 'customer,admin',
                'supported_roles' => ['customer', 'admin'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{details}', '{booking_reference}', '{route}', '{status}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => "{message}\n\n{details}",
            ],
            'booking_modification_updated' => [
                'event' => 'booking.modification_updated',
                'label' => 'Booking Route/Schedule Modified or Reviewed',
                'recipient' => 'Verified Customer',
                'default_roles' => 'customer',
                'supported_roles' => ['customer'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{details}', '{booking_reference}', '{route}', '{status}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => "{message}\n\n{details}",
            ],
            'referral_reward_issued' => [
                'event' => 'referral.reward_issued',
                'label' => 'Referral Reward Coupon Issued',
                'recipient' => 'Verified Customer',
                'default_roles' => 'customer',
                'supported_roles' => ['customer'],
                'default_enabled' => '1',
                'placeholders' => ['{app_name}', '{recipient_name}', '{title}', '{message}', '{details}', '{coupon_code}'],
                'default_subject' => '{title} — {app_name}',
                'default_body' => "{message}\n\n{details}",
            ],
        ];
    }

    /**
     * Map runtime event name (e.g. 'vehicle.approved', 'booking.created') to slug.
     */
    public static function emailEventSlug(string $event): string
    {
        if (in_array($event, ['vehicle.approved', 'vehicle.rejected'], true)) {
            return 'vehicle_status';
        }

        if (in_array($event, ['trip.collect_required', 'trip.payment_verified'], true)) {
            return 'booking_payment_verified';
        }

        return str_replace('.', '_', strtolower(trim($event)));
    }

    /**
     * Default email event toggle & template values.
     *
     * @return array<string, string>
     */
    public static function emailDefaults(): array
    {
        $defaults = [
            'email_notifications_enabled' => '1',
            'email_global_cc' => '',
        ];

        foreach (static::emailEventsMeta() as $slug => $meta) {
            $defaults['email_enabled_'.$slug] = (string) $meta['default_enabled'];
            $defaults['email_subject_'.$slug] = (string) $meta['default_subject'];
            $defaults['email_body_'.$slug] = (string) $meta['default_body'];
            $defaults['email_target_roles_'.$slug] = (string) ($meta['default_roles'] ?? 'customer,driver,admin');
            $defaults['email_cc_'.$slug] = '';
        }

        return $defaults;
    }

    /**
     * Parse comma or semicolon separated list of emails into sanitized array.
     *
     * @return list<string>
     */
    public static function parseEmailList(?string $raw): array
    {
        if (! $raw) {
            return [];
        }

        $parts = preg_split('/[;,]+/', $raw) ?: [];
        $valid = [];
        foreach ($parts as $p) {
            $email = strtolower(trim($p));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $valid[] = $email;
            }
        }

        return array_values(array_unique($valid));
    }

    /**
     * Get configured CC emails for a specific event (including global CC if set).
     *
     * @return list<string>
     */
    public static function getEventCcEmails(string $event): array
    {
        $slug = static::emailEventSlug($event);
        $eventCc = static::parseEmailList(static::get('email_cc_'.$slug, ''));
        $globalCc = static::parseEmailList(static::get('email_global_cc', ''));

        return array_values(array_unique(array_merge($eventCc, $globalCc)));
    }

    /**
     * Check if a specific target role ('customer', 'driver', 'admin') is enabled for an event.
     */
    public static function isRoleTargetEnabledForEvent(string $event, string $role): bool
    {
        $slug = static::emailEventSlug($event);
        $meta = static::emailEventsMeta()[$slug] ?? null;
        $defaultRoles = (string) ($meta['default_roles'] ?? 'customer,driver,admin');
        $raw = (string) (static::get('email_target_roles_'.$slug, $defaultRoles) ?: $defaultRoles);
        $roles = array_map('trim', explode(',', strtolower($raw)));

        return in_array(strtolower(trim($role)), $roles, true);
    }

    /**
     * Load all email toggle & template settings with defaults.
     *
     * @return array<string, string>
     */
    public static function emailSettings(): array
    {
        $defaults = static::emailDefaults();
        $stored = static::whereIn('key', array_keys($defaults))->pluck('value', 'key')->all();

        $resolved = [];
        foreach ($defaults as $key => $default) {
            $val = $stored[$key] ?? null;
            $resolved[$key] = ($val !== null && $val !== '') ? (string) $val : $default;
        }

        return $resolved;
    }

    /**
     * Whether outbound email is globally enabled AND enabled for a specific event.
     */
    public static function isEmailEventEnabled(string $event): bool
    {
        if ((static::get('email_notifications_enabled', '1') ?? '1') !== '1') {
            return false;
        }

        $slug = static::emailEventSlug($event);
        $meta = static::emailEventsMeta()[$slug] ?? null;
        $default = $meta ? (string) $meta['default_enabled'] : '1';

        return (static::get('email_enabled_'.$slug, $default) ?? $default) === '1';
    }

    /**
     * Render admin-configured Subject & Body lines using event placeholders.
     *
     * @param  array<string, scalar>  $tokens
     * @param  list<string>  $lines
     * @return array{subject: string, lines: list<string>}
     */
    public static function resolveEmailTemplate(
        string $event,
        array $tokens,
        string $fallbackTitle,
        string $fallbackMessage,
        array $lines = []
    ): array {
        $slug = static::emailEventSlug($event);
        $meta = static::emailEventsMeta()[$slug] ?? null;
        $appName = (string) config('app.name', 'Intercity Wheels');

        $detailsText = implode("\n", array_values(array_filter(array_map(
            fn ($l) => trim((string) $l),
            $lines
        ))));

        $map = [
            '{app_name}' => $appName,
            '{title}' => $fallbackTitle,
            '{message}' => $fallbackMessage,
            '{details}' => $detailsText,
        ];
        foreach ($tokens as $k => $v) {
            $map['{'.$k.'}'] = is_bool($v) ? ($v ? 'Yes' : 'No') : (string) $v;
        }

        $subjectTpl = (string) (static::get('email_subject_'.$slug, $meta['default_subject'] ?? '{title} — {app_name}')
            ?: ($meta['default_subject'] ?? '{title} — {app_name}'));
        $bodyTpl = (string) (static::get('email_body_'.$slug, $meta['default_body'] ?? "{message}\n\n{details}")
            ?: ($meta['default_body'] ?? "{message}\n\n{details}"));

        $subject = trim(strtr($subjectTpl, $map));
        if ($subject === '') {
            $subject = $fallbackTitle.' — '.$appName;
        }

        $renderedBody = strtr($bodyTpl, $map);
        $paragraphs = preg_split("/\r\n|\n|\r/", $renderedBody) ?: [];
        $outLines = [];
        foreach ($paragraphs as $p) {
            $clean = trim($p);
            if ($clean !== '') {
                $outLines[] = $clean;
            }
        }

        if ($outLines === []) {
            $outLines[] = $fallbackMessage;
        }

        return [
            'subject' => $subject,
            'lines' => $outLines,
        ];
    }

    /**
     * Read-only .env / config/mail SMTP diagnostics (never exposes password).
     *
     * @return array<string, mixed>
     */
    public static function smtpEnvSummary(): array
    {
        $mailer = (string) config('mail.default', 'log');
        $host = (string) config('mail.mailers.smtp.host', '');
        $port = (string) config('mail.mailers.smtp.port', '');
        $scheme = (string) (config('mail.mailers.smtp.scheme') ?? '');
        $username = (string) (config('mail.mailers.smtp.username') ?? '');
        $password = (string) (config('mail.mailers.smtp.password') ?? '');
        $fromAddress = (string) config('mail.from.address', '');
        $fromName = (string) config('mail.from.name', '');

        $isSmtpDriver = $mailer === 'smtp';
        $hasHost = $host !== '' && $host !== '127.0.0.1';
        $hasPassword = $password !== '' && strtolower($password) !== 'null';
        $hasUsername = $username !== '' && strtolower($username) !== 'null';

        return [
            'mailer' => $mailer,
            'host' => $host,
            'port' => $port,
            'scheme' => $scheme !== '' ? $scheme : 'auto / none',
            'from_address' => $fromAddress,
            'from_name' => $fromName,
            'username_set' => $hasUsername,
            'username_preview' => $hasUsername ? $username : '(not set in .env)',
            'password_set' => $hasPassword,
            'smtp_configured' => $isSmtpDriver && $hasHost,
        ];
    }

    /**
     * Default referral program and auto-issued reward coupon configuration.
     *
     * @return array<string, string>
     */
    public static function referralDefaults(): array
    {
        return [
            'referral_enabled' => '1',
            'referral_qualifying_event' => 'trip_completed',
            'referral_coupon_type' => 'flat',
            'referral_coupon_value' => '200',
            'referral_coupon_max_discount' => '',
            'referral_coupon_min_spend' => '1000',
            'referral_coupon_expiry_days' => '30',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function referralSettings(): array
    {
        $defaults = static::referralDefaults();
        $stored = static::whereIn('key', array_keys($defaults))->pluck('value', 'key')->all();

        $resolved = [];
        foreach ($defaults as $key => $default) {
            $val = $stored[$key] ?? null;
            $resolved[$key] = ($val !== null && $val !== '') ? (string) $val : $default;
        }

        return $resolved;
    }

    /**
     * Default modular map provider & DB cache configuration.
     *
     * @return array<string, string>
     */
    public static function mapDefaults(): array
    {
        return [
            'map_primary_provider' => (string) (config('services.maps.primary_provider', 'osm') ?: 'osm'),
            'map_fallback_provider' => (string) (config('services.maps.fallback_provider', 'osm') ?: 'osm'),
            'map_provider_routing_mode' => 'priority_fallback',
            'map_db_cache_enabled' => config('services.maps.cache_first', true) ? '1' : '0',
            'map_route_ttl_days' => (string) max(0, (int) config('services.osm.route_ttl_days', 30)),
            'map_place_ttl_days' => (string) max(0, (int) config('services.osm.place_ttl_days', 90)),
            'map_log_cache_hits' => config('services.maps.log_cache_hits', true) ? '1' : '0',
            'map_key_rotation_mode' => 'time_window',
            'map_key_rotation_interval_minutes' => '60',
            'map_key_cooldown_minutes' => '15',
            'osm_enabled' => config('services.osm.enabled', true) ? '1' : '0',
            'mapbox_enabled' => config('services.mapbox.enabled', false) ? '1' : '0',
            'mapbox_profile' => (string) (config('services.mapbox.profile', 'driving') ?: 'driving'),
            'google_maps_enabled' => config('services.google_maps.enabled', false) ? '1' : '0',
            'map_geofence_enabled' => '0',
            'map_geofence_mode' => 'either_in_region',
            'map_geofence_label' => 'West Bengal',
            'map_geofence_min_lat' => '21.40',
            'map_geofence_max_lat' => '27.35',
            'map_geofence_min_lng' => '85.80',
            'map_geofence_max_lng' => '89.90',
            'map_geofence_proximity_lat' => '23.50',
            'map_geofence_proximity_lng' => '88.25',
        ];
    }

    /**
     * Admin-safe map configuration (never exposes raw API keys/tokens).
     *
     * @return array<string, mixed>
     */
    public static function mapSettings(): array
    {
        $defaults = static::mapDefaults();
        try {
            $stored = static::whereIn('key', array_keys($defaults))->pluck('value', 'key')->all();
        } catch (\Throwable) {
            $stored = [];
        }

        $resolved = [];
        foreach ($defaults as $key => $default) {
            $val = $stored[$key] ?? null;
            $resolved[$key] = ($val !== null && $val !== '') ? (string) $val : $default;
        }

        $poolMgr = new \App\Services\Maps\ApiKeyPoolManager;
        $mapboxPool = $poolMgr->safePoolSummary('mapbox');
        $googlePool = $poolMgr->safePoolSummary('google');

        $mapboxToken = static::mapboxAccessToken();
        $googleKey = static::googleMapsApiKey();

        $resolved['mapbox_token_configured'] = ($mapboxToken !== '' || count($mapboxPool) > 0) ? '1' : '0';
        $resolved['mapbox_token_preview'] = $mapboxToken !== ''
            ? static::maskSecret($mapboxToken)
            : ($mapboxPool[0]['masked'] ?? '');
        $resolved['mapbox_key_pool'] = $mapboxPool;

        $resolved['google_maps_key_configured'] = ($googleKey !== '' || count($googlePool) > 0) ? '1' : '0';
        $resolved['google_maps_key_preview'] = $googleKey !== ''
            ? static::maskSecret($googleKey)
            : ($googlePool[0]['masked'] ?? '');
        $resolved['google_key_pool'] = $googlePool;

        $mapboxActive = $resolved['mapbox_enabled'] === '1' && $resolved['mapbox_token_configured'] === '1';
        $googleActive = $resolved['google_maps_enabled'] === '1' && $resolved['google_maps_key_configured'] === '1';
        $osmActive = $resolved['osm_enabled'] === '1';
        $primaryChoice = $resolved['map_primary_provider'];
        $activeProvider = 'osm';
        if ($primaryChoice === 'mapbox' && $mapboxActive) {
            $activeProvider = 'mapbox';
        } elseif ($primaryChoice === 'google' && $googleActive) {
            $activeProvider = 'google';
        } elseif ($primaryChoice === 'osm' && $osmActive) {
            $activeProvider = 'osm';
        } elseif ($mapboxActive) {
            $activeProvider = 'mapbox';
        } elseif ($googleActive) {
            $activeProvider = 'google';
        }
        $resolved['map_active_provider'] = $activeProvider;

        return $resolved;
    }

    /**
     * Server-only Mapbox access token. Never serialize to public views.
     */
    public static function mapboxAccessToken(): string
    {
        try {
            $stored = trim((string) (static::get('mapbox_access_token', '') ?? ''));
            if ($stored !== '') {
                return $stored;
            }
        } catch (\Throwable) {
        }

        return trim((string) (config('services.mapbox.access_token') ?? ''));
    }

    /**
     * Server-only Google Maps API key. Never serialize to public views.
     */
    public static function googleMapsApiKey(): string
    {
        try {
            $stored = trim((string) (static::get('google_maps_api_key', '') ?? ''));
            if ($stored !== '') {
                return $stored;
            }
        } catch (\Throwable) {
        }

        return trim((string) (config('services.google_maps.api_key') ?? ''));
    }

    /**
     * Safe setting lookup that tolerates missing platform_settings table during isolated unit/schema tests.
     */
    public static function safeGet(string $key, ?string $default = null): ?string
    {
        try {
            return static::get($key, $default);
        } catch (\Throwable) {
            return $default;
        }
    }

    private static function maskSecret(string $secret): string
    {
        $len = strlen($secret);
        if ($len === 0) {
            return '';
        }
        if ($len <= 8) {
            return str_repeat('•', $len);
        }

        return substr($secret, 0, 6).'••••'.substr($secret, -4);
    }

    /**
     * Default promotional banner cards shown below the booking search card.
     *
     * @return list<array<string, mixed>>
     */
    public static function promoCardsDefaults(): array
    {
        return [
            [
                'id' => 'promo_1',
                'badge' => 'PROMO ASSURED',
                'title' => 'Book Now',
                'subtitle' => '{dynamic_advance}',
                'theme' => 'amber',
                'image_url' => '',
                'action_type' => 'explore',
                'action_value' => '',
                'is_active' => true,
            ],
            [
                'id' => 'promo_2',
                'badge' => 'POPULAR CIRCUITS',
                'title' => 'EXCLUSIVE OUTSTATION OFFERS',
                'subtitle' => 'Discover special pilgrimage, weekend getaways & custom tours.',
                'theme' => 'emerald',
                'image_url' => '',
                'action_type' => 'explore',
                'action_value' => '',
                'is_active' => true,
            ],
            [
                'id' => 'promo_3',
                'badge' => 'PEACE OF MIND',
                'title' => 'Free Cancellations',
                'subtitle' => 'Zero cancellation fee up to 1 hour before driver alloted.',
                'theme' => 'sky',
                'image_url' => '',
                'action_type' => 'explore',
                'action_value' => '',
                'is_active' => true,
            ],
        ];
    }

    /**
     * Load configured homepage promotional banner cards with defaults.
     *
     * @return array{promo_cards_enabled: string, promo_cards: list<array<string, mixed>>}
     */
    public static function promoCardsSettings(): array
    {
        $enabled = (static::safeGet('promo_cards_enabled', '1') ?? '1') === '1' ? '1' : '0';
        $rawJson = static::safeGet('promo_cards_json', '') ?? '';
        $decoded = $rawJson !== '' ? json_decode($rawJson, true) : null;
        $cards = [];

        if (is_array($decoded) && $decoded !== []) {
            foreach ($decoded as $idx => $item) {
                if (! is_array($item)) {
                    continue;
                }
                $badge = trim((string) ($item['badge'] ?? ''));
                $title = trim((string) ($item['title'] ?? ''));
                if ($badge === '' && $title === '') {
                    continue;
                }
                $theme = strtolower(trim((string) ($item['theme'] ?? 'amber')));
                if (! in_array($theme, ['amber', 'emerald', 'sky', 'violet', 'crimson'], true)) {
                    $theme = 'amber';
                }
                $actionType = strtolower(trim((string) ($item['action_type'] ?? 'explore')));
                if (! in_array($actionType, ['explore', 'tab_oneway', 'tab_roundtrip', 'tab_local', 'tab_airport', 'url'], true)) {
                    $actionType = 'explore';
                }
                $cards[] = [
                    'id' => trim((string) ($item['id'] ?? '')) ?: ('promo_'.($idx + 1)),
                    'badge' => $badge !== '' ? $badge : 'OFFER',
                    'title' => $title !== '' ? $title : 'Special Offer',
                    'subtitle' => trim((string) ($item['subtitle'] ?? '')),
                    'theme' => $theme,
                    'image_url' => trim((string) ($item['image_url'] ?? '')),
                    'action_type' => $actionType,
                    'action_value' => trim((string) ($item['action_value'] ?? '')),
                    'is_active' => (bool) ($item['is_active'] ?? true),
                ];
            }
        }

        if ($cards === []) {
            $cards = static::promoCardsDefaults();
        }

        return [
            'promo_cards_enabled' => $enabled,
            'promo_cards' => $cards,
        ];
    }

    /**
     * Load all platform settings exposed to the admin & customer UI.
     *
     * @return array<string, mixed>
     */
    public static function allAdminSettings(): array
    {
        $clerkSecretSet = (! empty(static::get('clerk_secret_key')) || ! empty(config('services.clerk.secret_key'))) ? '1' : '0';

        return array_merge([
            'privacy_policy_url' => static::get('privacy_policy_url', '/privacy-policy') ?? '/privacy-policy',
            'terms_conditions_url' => static::get('terms_conditions_url', '/terms-conditions') ?? '/terms-conditions',
            'about_us_url' => static::get('about_us_url', '/about-us') ?? '/about-us',
            'enable_schedules_and_berths' => static::get('enable_schedules_and_berths', '0') ?? '0',
            'default_car_type_oneway' => static::get('default_car_type_oneway', '') ?? '',
            'default_car_type_roundtrip' => static::get('default_car_type_roundtrip', '') ?? '',
            'default_car_type_local' => static::get('default_car_type_local', '') ?? '',
            'default_car_type_airport' => static::get('default_car_type_airport', '') ?? '',
            'clerk_login_enabled' => static::get('clerk_login_enabled', '0') ?? '0',
            'clerk_publishable_key' => static::get('clerk_publishable_key', '') ?? (config('services.clerk.publishable_key') ?? ''),
            'clerk_secret_configured' => $clerkSecretSet,
        ], static::pricingSettings(), static::paymentSettings(), static::invoiceSettings(), static::legalSettings(), static::emailSettings(), static::referralSettings(), static::mapSettings(), static::promoCardsSettings());
    }
}
