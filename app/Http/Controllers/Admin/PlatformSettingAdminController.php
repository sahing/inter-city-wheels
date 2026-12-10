<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EmailLog;
use App\Models\MapApiLog;
use App\Models\PlatformSetting;
use App\Services\LocationSearchCacheService;
use App\Services\Maps\ApiKeyPoolManager;
use App\Services\Maps\MapGateway;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class PlatformSettingAdminController extends Controller
{
    public function getSettings()
    {
        return response()->json([
            'success' => true,
            'settings' => PlatformSetting::allAdminSettings(),
            'email_events' => PlatformSetting::emailEventsMeta(),
            'smtp_env' => PlatformSetting::smtpEnvSummary(),
        ]);
    }

    public function updatePolicyUrls(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'privacy_policy_url' => 'required|string|max:255',
            'terms_conditions_url' => 'required|string|max:255',
            'enable_schedules_and_berths' => 'nullable',
        ]);

        PlatformSetting::set('privacy_policy_url', $validated['privacy_policy_url']);
        PlatformSetting::set('terms_conditions_url', $validated['terms_conditions_url']);

        if ($request->has('enable_schedules_and_berths')) {
            $enabled = filter_var($request->input('enable_schedules_and_berths'), FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
            PlatformSetting::set('enable_schedules_and_berths', $enabled);
        }

        return response()->json([
            'success' => true,
            'message' => 'Policy and T&Cs URLs updated successfully!',
            'settings' => [
                'privacy_policy_url' => $validated['privacy_policy_url'],
                'terms_conditions_url' => $validated['terms_conditions_url'],
                'enable_schedules_and_berths' => PlatformSetting::get('enable_schedules_and_berths', '0'),
                'default_car_type_oneway' => PlatformSetting::get('default_car_type_oneway', ''),
                'default_car_type_roundtrip' => PlatformSetting::get('default_car_type_roundtrip', ''),
                'default_car_type_local' => PlatformSetting::get('default_car_type_local', ''),
                'default_car_type_airport' => PlatformSetting::get('default_car_type_airport', ''),
            ],
        ]);
    }

    public function toggleFeature(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $feature = $request->input('feature', 'schedules_and_berths');
        if ($feature === 'schedules_and_berths' || $request->has('enable_schedules_and_berths')) {
            if ($request->has('enabled')) {
                $newVal = filter_var($request->input('enabled'), FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
            } elseif ($request->has('enable_schedules_and_berths')) {
                $newVal = filter_var($request->input('enable_schedules_and_berths'), FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
            } else {
                $current = PlatformSetting::get('enable_schedules_and_berths', '0');
                $newVal = ($current === '1') ? '0' : '1';
            }

            PlatformSetting::set('enable_schedules_and_berths', $newVal);

            return response()->json([
                'success' => true,
                'message' => 'Schedules & Berths option turned '.($newVal === '1' ? 'ON' : 'OFF').' successfully!',
                'feature' => 'schedules_and_berths',
                'enabled' => $newVal === '1',
                'enable_schedules_and_berths' => $newVal,
                'settings' => [
                    'privacy_policy_url' => PlatformSetting::get('privacy_policy_url', '/privacy-policy'),
                    'terms_conditions_url' => PlatformSetting::get('terms_conditions_url', '/terms-conditions'),
                    'enable_schedules_and_berths' => $newVal,
                ],
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Unknown feature specified.',
        ], 400);
    }

    public function updateBookingTypeCarTypes(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'oneway' => 'nullable|string|max:60',
            'roundtrip' => 'nullable|string|max:60',
            'local' => 'nullable|string|max:60',
            'airport' => 'nullable|string|max:60',
        ]);

        foreach (['oneway', 'roundtrip', 'local', 'airport'] as $type) {
            if ($request->has($type)) {
                $val = strtolower(trim((string) ($validated[$type] ?? '')));
                PlatformSetting::set("default_car_type_{$type}", $val);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Booking type car type preferences updated.',
            'settings' => [
                'default_car_type_oneway' => PlatformSetting::get('default_car_type_oneway', ''),
                'default_car_type_roundtrip' => PlatformSetting::get('default_car_type_roundtrip', ''),
                'default_car_type_local' => PlatformSetting::get('default_car_type_local', ''),
                'default_car_type_airport' => PlatformSetting::get('default_car_type_airport', ''),
            ],
        ]);
    }

    /**
     * Persist night stay rate, night hours, surcharges, and booking fare conditions.
     */
    public function updatePricingConditions(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'addon_pet_friendly_rate' => 'required|numeric|min:0',
            'addon_night_allowance_rate' => 'required|numeric|min:0',
            'addon_luggage_carrier_rate' => 'required|numeric|min:0',
            'night_stay_start_hour' => 'required|string|max:10',
            'night_stay_end_hour' => 'required|string|max:10',
            'roundtrip_min_km_per_day' => 'required|integer|min:0|max:2000',
            'driver_day_allowance' => 'nullable|numeric|min:0',
            'free_waiting_minutes' => 'nullable|integer|min:0|max:480',
            'waiting_charge_per_hour' => 'nullable|numeric|min:0',
            'free_cancellation_hours' => 'nullable|integer|min:0|max:168',
            'other_booking_conditions' => 'nullable|string|max:1000',
            'terms_oneway' => 'nullable|string|max:1000',
            'terms_roundtrip' => 'nullable|string|max:1000',
            'terms_local' => 'nullable|string|max:1000',
            'terms_airport' => 'nullable|string|max:1000',
            'bidding_min_service_charge_pct' => 'nullable|numeric|min:0|max:90',
            'bidding_max_service_charge_pct' => 'nullable|numeric|min:0|max:95|gte:bidding_min_service_charge_pct',
        ]);

        $defaults = PlatformSetting::pricingDefaults();
        foreach (array_keys($defaults) as $key) {
            if (array_key_exists($key, $validated)) {
                $val = $validated[$key];
                PlatformSetting::set($key, $val === null ? '' : (string) $val);
            }
        }

        if (array_key_exists('bidding_min_service_charge_pct', $validated) && $validated['bidding_min_service_charge_pct'] !== null) {
            PlatformSetting::set('bidding_admin_fee_pct', (string) $validated['bidding_min_service_charge_pct']);
        }

        return response()->json([
            'success' => true,
            'message' => 'Night stay rate, hours, and booking conditions saved!',
            'settings' => PlatformSetting::allAdminSettings(),
        ]);
    }

    /**
     * Persist per-booking-type fare terms & conditions (oneway, roundtrip, local, airport).
     */
    public function updateBookingTypeTerms(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'trip_type' => 'nullable|string|in:oneway,roundtrip,local,airport',
            'terms' => 'nullable|string|max:1000',
            'terms_oneway' => 'nullable|string|max:1000',
            'terms_roundtrip' => 'nullable|string|max:1000',
            'terms_local' => 'nullable|string|max:1000',
            'terms_airport' => 'nullable|string|max:1000',
        ]);

        if (! empty($validated['trip_type'])) {
            $key = 'terms_'.$validated['trip_type'];
            PlatformSetting::set($key, trim((string) ($validated['terms'] ?? '')));
        }

        foreach (['terms_oneway', 'terms_roundtrip', 'terms_local', 'terms_airport'] as $key) {
            if (array_key_exists($key, $validated)) {
                PlatformSetting::set($key, trim((string) ($validated[$key] ?? '')));
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Ride type terms & conditions saved!',
            'settings' => PlatformSetting::allAdminSettings(),
        ]);
    }

    /**
     * Persist min and max bidding service charge percentages.
     */
    public function updateBiddingSettings(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'bidding_min_service_charge_pct' => 'required|numeric|min:0|max:90',
            'bidding_max_service_charge_pct' => 'required|numeric|min:0|max:95|gte:bidding_min_service_charge_pct',
        ]);

        PlatformSetting::set('bidding_min_service_charge_pct', (string) $validated['bidding_min_service_charge_pct']);
        PlatformSetting::set('bidding_admin_fee_pct', (string) $validated['bidding_min_service_charge_pct']);
        PlatformSetting::set('bidding_max_service_charge_pct', (string) $validated['bidding_max_service_charge_pct']);

        return response()->json([
            'success' => true,
            'message' => 'Bidding service charge limits updated.',
            'settings' => PlatformSetting::allAdminSettings(),
        ]);
    }

    /**
     * Persist checkout payment option visibility, default selection, and advance percentage.
     */
    public function updatePaymentSettings(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'payment_advance_pct' => 'required|numeric|min:1|max:99',
            'payment_show_full_online' => 'required|boolean',
            'payment_show_part_pay' => 'required|boolean',
            'payment_show_full_upi' => 'required|boolean',
            'payment_show_cash' => 'required|boolean',
            'payment_default_option' => 'nullable|string|in:full_online,part_pay,full_upi,cash',
            'upi_id' => 'nullable|string|max:120',
            'upi_payee_name' => 'nullable|string|max:120',
            'upi_instructions' => 'nullable|string|max:500',
            'upi_qr_url' => 'nullable|string|max:2000',
            'payment_gateway' => 'nullable|string|in:manual,razorpay',
            'razorpay_mode' => 'nullable|string|in:test,live',
            'razorpay_key_id' => 'nullable|string|max:120',
            'razorpay_key_secret' => 'nullable|string|max:160',
            'razorpay_webhook_secret' => 'nullable|string|max:200',
            'razorpay_display_name' => 'nullable|string|max:80',
            'razorpayx_account_number' => 'nullable|string|max:60',
        ]);

        $enabledMap = [
            'full_online' => (bool) $validated['payment_show_full_online'],
            'part_pay' => (bool) $validated['payment_show_part_pay'],
            'full_upi' => (bool) $validated['payment_show_full_upi'],
            'cash' => (bool) $validated['payment_show_cash'],
        ];

        $enabledKeys = array_keys(array_filter($enabledMap));
        if ($enabledKeys === []) {
            return response()->json([
                'success' => false,
                'message' => 'Enable at least one checkout payment option.',
            ], 422);
        }

        $gateway = $validated['payment_gateway'] ?? PlatformSetting::get('payment_gateway', 'manual') ?? 'manual';
        $keyIdInput = $request->has('razorpay_key_id')
            ? trim((string) ($validated['razorpay_key_id'] ?? ''))
            : trim((string) (PlatformSetting::get('razorpay_key_id', '') ?? ''));
        $newSecretInput = trim((string) ($validated['razorpay_key_secret'] ?? ''));
        $existingSecret = trim((string) (PlatformSetting::get('razorpay_key_secret', '') ?? ''));

        if ($gateway === 'razorpay' && ($keyIdInput === '' || ($newSecretInput === '' && $existingSecret === ''))) {
            return response()->json([
                'success' => false,
                'message' => 'Enter both Razorpay Key ID and Key Secret before enabling Razorpay.',
            ], 422);
        }

        $defaultOption = $validated['payment_default_option'] ?? $enabledKeys[0];
        if (! in_array($defaultOption, $enabledKeys, true)) {
            $defaultOption = $enabledKeys[0];
        }

        $advPct = (float) $validated['payment_advance_pct'];
        $formattedPct = fmod($advPct, 1.0) === 0.0
            ? (string) (int) $advPct
            : rtrim(rtrim(number_format($advPct, 2, '.', ''), '0'), '.');

        PlatformSetting::set('payment_advance_pct', $formattedPct);
        PlatformSetting::set('payment_show_full_online', $enabledMap['full_online'] ? '1' : '0');
        PlatformSetting::set('payment_show_part_pay', $enabledMap['part_pay'] ? '1' : '0');
        PlatformSetting::set('payment_show_full_upi', $enabledMap['full_upi'] ? '1' : '0');
        PlatformSetting::set('payment_show_cash', $enabledMap['cash'] ? '1' : '0');
        PlatformSetting::set('payment_default_option', $defaultOption);
        PlatformSetting::set('payment_gateway', $gateway);

        if ($request->has('upi_id')) {
            $upiId = trim((string) ($validated['upi_id'] ?? ''));
            if ($enabledMap['full_upi'] && $upiId === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Enter a valid UPI ID when Full UPI payment is enabled.',
                ], 422);
            }
            PlatformSetting::set('upi_id', $upiId ?: 'intercitywheels@upi');
        }
        if ($request->has('upi_payee_name')) {
            PlatformSetting::set('upi_payee_name', trim((string) ($validated['upi_payee_name'] ?? '')) ?: 'Intercity Wheels');
        }
        if ($request->has('upi_instructions')) {
            PlatformSetting::set('upi_instructions', trim((string) ($validated['upi_instructions'] ?? '')));
        }
        if ($request->has('upi_qr_url')) {
            PlatformSetting::set('upi_qr_url', trim((string) ($validated['upi_qr_url'] ?? '')));
        }

        if ($request->has('razorpay_mode') && ! empty($validated['razorpay_mode'])) {
            PlatformSetting::set('razorpay_mode', $validated['razorpay_mode']);
        }
        if ($request->has('razorpay_key_id')) {
            PlatformSetting::set('razorpay_key_id', $keyIdInput);
        }
        if ($newSecretInput !== '') {
            PlatformSetting::set('razorpay_key_secret', $newSecretInput);
        }
        $newWebhookSecretInput = trim((string) ($validated['razorpay_webhook_secret'] ?? ''));
        if ($newWebhookSecretInput !== '') {
            PlatformSetting::set('razorpay_webhook_secret', $newWebhookSecretInput);
        }
        if ($request->has('razorpay_display_name')) {
            PlatformSetting::set('razorpay_display_name', trim((string) ($validated['razorpay_display_name'] ?? '')) ?: 'Intercity Wheels');
        }
        if ($request->has('razorpayx_account_number')) {
            PlatformSetting::set('razorpayx_account_number', trim((string) ($validated['razorpayx_account_number'] ?? '')));
        }

        return response()->json([
            'success' => true,
            'message' => $gateway === 'razorpay'
                ? 'Checkout payment options & Razorpay gateway updated!'
                : 'Checkout payment options & advance percentage updated!',
            'settings' => PlatformSetting::allAdminSettings(),
        ]);
    }

    /**
     * Upload or clear a custom UPI QR Code image for checkout.
     */
    public function uploadUpiQr(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        if ($request->boolean('remove')) {
            PlatformSetting::set('upi_qr_url', '');

            return response()->json([
                'success' => true,
                'upi_qr_url' => '',
                'message' => 'Custom QR cleared. Dynamic QR generated from UPI ID will be used.',
                'settings' => PlatformSetting::allAdminSettings(),
            ]);
        }

        $request->validate([
            'qr_image' => 'required|file|mimes:png,jpg,jpeg,webp,gif|max:2048',
        ]);

        $file = $request->file('qr_image');
        $dir = public_path('uploads/upi-qr');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $ext = strtolower($file->getClientOriginalExtension() ?: 'png');
        $filename = 'upi-qr-'.time().'-'.substr(bin2hex(random_bytes(4)), 0, 8).'.'.$ext;
        $file->move($dir, $filename);

        $publicUrl = '/uploads/upi-qr/'.$filename;
        PlatformSetting::set('upi_qr_url', $publicUrl);

        return response()->json([
            'success' => true,
            'upi_qr_url' => $publicUrl,
            'message' => 'Custom UPI QR code uploaded!',
            'settings' => PlatformSetting::allAdminSettings(),
        ]);
    }

    /**
     * Persist invoice template style, branding, GST rates, and footer notes.
     */
    public function updateInvoiceSettings(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'invoice_template_style' => 'required|string|in:classic_gst,executive_dark,modern_minimal,compact_receipt',
            'invoice_accent_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'invoice_title' => 'required|string|max:60',
            'invoice_prefix' => 'required|string|max:20',
            'invoice_brand_name' => 'required|string|max:80',
            'invoice_company_legal' => 'required|string|max:160',
            'invoice_company_address' => 'required|string|max:300',
            'invoice_gstin' => 'nullable|string|max:40',
            'invoice_sac_code' => 'nullable|string|max:80',
            'invoice_place_of_supply' => 'nullable|string|max:80',
            'invoice_support_phone' => 'nullable|string|max:40',
            'invoice_support_email' => 'nullable|email|max:120',
            'invoice_cgst_pct' => 'required|numeric|min:0|max:25',
            'invoice_sgst_pct' => 'required|numeric|min:0|max:25',
            'invoice_show_stamp' => 'nullable|boolean',
            'invoice_show_otp' => 'nullable|boolean',
            'invoice_show_seal' => 'nullable|boolean',
            'invoice_seal_url' => ['nullable', 'string', 'max:500', 'regex:/^$|^(https?:\/\/|\/uploads\/)/i'],
            'invoice_signature_url' => ['nullable', 'string', 'max:500', 'regex:/^$|^(https?:\/\/|\/uploads\/)/i'],
            'invoice_terms' => 'nullable|string|max:2000',
            'invoice_signatory_name' => 'nullable|string|max:120',
            'invoice_signatory_label' => 'nullable|string|max:80',
        ]);

        foreach (PlatformSetting::invoiceDefaults() as $key => $default) {
            if ($key === 'invoice_show_stamp' || $key === 'invoice_show_otp' || $key === 'invoice_show_seal') {
                PlatformSetting::set($key, $request->boolean($key, true) ? '1' : '0');
                continue;
            }

            if (array_key_exists($key, $validated)) {
                $val = $validated[$key];
                PlatformSetting::set($key, $val === null ? '' : trim((string) $val));
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Invoice template settings saved successfully!',
            'settings' => PlatformSetting::allAdminSettings(),
        ]);
    }

    /**
     * Upload or clear an invoice authorised signature or company seal/stamp image.
     */
    public function uploadInvoiceAsset(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'asset_type' => 'required|string|in:signature,seal',
        ]);

        $assetType = $validated['asset_type'];
        $settingMap = [
            'signature' => [
                'key' => 'invoice_signature_url',
                'label' => 'Authorised signature',
            ],
            'seal' => [
                'key' => 'invoice_seal_url',
                'label' => 'Company seal stamp',
            ],
        ];
        $meta = $settingMap[$assetType];

        if ($request->boolean('remove')) {
            PlatformSetting::set($meta['key'], '');

            return response()->json([
                'success' => true,
                'asset_type' => $assetType,
                'asset_url' => '',
                'message' => $meta['label'].' removed.',
                'settings' => PlatformSetting::allAdminSettings(),
            ]);
        }

        $request->validate([
            'asset_image' => 'required|file|mimes:png,jpg,jpeg,webp,gif|max:2048',
        ]);

        $file = $request->file('asset_image');
        $dir = public_path('uploads/invoice-assets');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $ext = strtolower($file->getClientOriginalExtension() ?: 'png');
        $filename = $assetType.'-'.time().'-'.substr(bin2hex(random_bytes(4)), 0, 8).'.'.$ext;
        $file->move($dir, $filename);

        $publicUrl = '/uploads/invoice-assets/'.$filename;
        PlatformSetting::set($meta['key'], $publicUrl);

        return response()->json([
            'success' => true,
            'asset_type' => $assetType,
            'asset_url' => $publicUrl,
            'message' => $meta['label'].' uploaded successfully!',
            'settings' => PlatformSetting::allAdminSettings(),
        ]);
    }

    /**
     * Persist editable Privacy Policy and Terms & Conditions page content.
     */
    public function updateLegalPages(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'privacy_policy_title' => 'required|string|max:160',
            'privacy_policy_updated_at' => 'required|string|max:60',
            'privacy_policy_body' => 'required|string|max:20000',
            'terms_conditions_title' => 'required|string|max:160',
            'terms_conditions_updated_at' => 'required|string|max:60',
            'terms_conditions_body' => 'required|string|max:20000',
            'about_us_title' => 'nullable|string|max:160',
            'about_us_updated_at' => 'nullable|string|max:60',
            'about_us_body' => 'nullable|string|max:20000',
            'about_us_url' => 'nullable|string|max:255',
            'legal_contact_helpline' => 'nullable|string|max:60',
            'legal_contact_email' => 'nullable|email|max:120',
        ]);

        foreach (PlatformSetting::legalDefaults() as $key => $default) {
            if (array_key_exists($key, $validated)) {
                $val = $validated[$key];
                PlatformSetting::set($key, $val === null ? '' : trim((string) $val));
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Privacy Policy & Terms & Conditions content updated!',
            'settings' => PlatformSetting::allAdminSettings(),
        ]);
    }

    /**
     * Persist Clerk Authentication configuration settings.
     */
    public function updateClerkAuth(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $request->validate([
            'clerk_login_enabled' => 'nullable|boolean',
            'clerk_publishable_key' => 'nullable|string|max:255',
            'clerk_secret_key' => 'nullable|string|max:255',
        ]);

        $enabled = $request->boolean('clerk_login_enabled') ? '1' : '0';
        PlatformSetting::set('clerk_login_enabled', $enabled);

        if ($request->has('clerk_publishable_key')) {
            PlatformSetting::set('clerk_publishable_key', trim((string) $request->input('clerk_publishable_key', '')));
        }

        if ($request->filled('clerk_secret_key')) {
            PlatformSetting::set('clerk_secret_key', trim((string) $request->input('clerk_secret_key')));
        }

        $secretSet = ! empty(PlatformSetting::get('clerk_secret_key')) || ! empty(config('services.clerk.secret_key'));

        return response()->json([
            'success' => true,
            'message' => 'Clerk Authentication settings saved successfully!',
            'settings' => array_merge(PlatformSetting::allAdminSettings(), [
                'clerk_login_enabled' => $enabled,
                'clerk_publishable_key' => PlatformSetting::get('clerk_publishable_key', '') ?? '',
                'clerk_secret_configured' => $secretSet ? '1' : '0',
            ]),
        ]);
    }

    /**
     * Save master email switch, per-event checkboxes, and custom Subject/Body templates.
     */
    public function updateEmailSettings(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'email_notifications_enabled' => 'nullable|boolean',
            'email_global_cc' => 'nullable|string|max:500',
            'events' => 'required|array',
            'events.*.enabled' => 'nullable|boolean',
            'events.*.subject' => 'nullable|string|max:240',
            'events.*.body' => 'nullable|string|max:6000',
            'events.*.target_roles' => 'nullable|string|max:100',
            'events.*.cc_emails' => 'nullable|string|max:500',
        ]);

        if ($request->has('email_notifications_enabled')) {
            PlatformSetting::set(
                'email_notifications_enabled',
                $request->boolean('email_notifications_enabled') ? '1' : '0'
            );
        }

        if ($request->has('email_global_cc')) {
            $rawGlobalCc = trim((string) $request->input('email_global_cc', ''));
            $validGlobal = PlatformSetting::parseEmailList($rawGlobalCc);
            PlatformSetting::set('email_global_cc', implode(', ', $validGlobal));
        }

        $meta = PlatformSetting::emailEventsMeta();
        foreach ($validated['events'] as $slug => $cfg) {
            if (! isset($meta[$slug]) || ! is_array($cfg)) {
                continue;
            }

            if (array_key_exists('enabled', $cfg)) {
                $enabled = filter_var($cfg['enabled'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
                PlatformSetting::set('email_enabled_'.$slug, $enabled);
            }

            if (array_key_exists('subject', $cfg)) {
                $subject = trim((string) ($cfg['subject'] ?? ''));
                PlatformSetting::set(
                    'email_subject_'.$slug,
                    $subject !== '' ? $subject : (string) $meta[$slug]['default_subject']
                );
            }

            if (array_key_exists('body', $cfg)) {
                $body = trim((string) ($cfg['body'] ?? ''));
                PlatformSetting::set(
                    'email_body_'.$slug,
                    $body !== '' ? $body : (string) $meta[$slug]['default_body']
                );
            }

            if (array_key_exists('target_roles', $cfg)) {
                $rawRoles = trim((string) ($cfg['target_roles'] ?? ''));
                PlatformSetting::set('email_target_roles_'.$slug, $rawRoles);
            }

            if (array_key_exists('cc_emails', $cfg)) {
                $rawCc = trim((string) ($cfg['cc_emails'] ?? ''));
                $validList = PlatformSetting::parseEmailList($rawCc);
                PlatformSetting::set('email_cc_'.$slug, implode(', ', $validList));
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Email event preferences & templates saved successfully!',
            'settings' => PlatformSetting::allAdminSettings(),
            'smtp_env' => PlatformSetting::smtpEnvSummary(),
        ]);
    }

    /**
     * Send a test notification email using .env SMTP config (strictly to verified addresses).
     */
    public function sendTestEmail(Request $request, NotificationService $notifications)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'email' => 'nullable|email|max:150',
        ]);

        $targetEmail = strtolower(trim((string) ($validated['email'] ?? auth()->user()->email ?? '')));
        if ($targetEmail === '' || ! $notifications->isEmailAddressVerified($targetEmail)) {
            return response()->json([
                'success' => false,
                'message' => 'Target email must belong to a verified user account to prevent unverified/spam sending.',
            ], 422);
        }

        $sent = $notifications->sendTestEmail(auth()->user(), $targetEmail);

        if (! $sent) {
            return response()->json([
                'success' => false,
                'message' => 'Could not send test email. Check your .env MAIL_* SMTP configuration.',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => "Test email dispatched via .env mailer (".config('mail.default').") to verified address {$targetEmail}.",
            'stats' => $this->emailLogStats(),
        ]);
    }

    /**
     * List recorded outbound email attempts (sent, skipped, failed) for Admin Email Settings.
     */
    public function emailLogs(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        if (! Schema::hasTable('email_logs')) {
            return response()->json([
                'success' => true,
                'logs' => [],
                'stats' => ['total' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0],
                'pagination' => ['current_page' => 1, 'last_page' => 1, 'total' => 0],
            ]);
        }

        $status = strtolower(trim((string) $request->query('status', 'all')));
        $search = trim((string) $request->query('q', ''));
        $eventFilter = trim((string) $request->query('event', ''));
        $perPage = max(5, min(100, (int) $request->query('per_page', 25)));

        $query = EmailLog::query()->orderByDesc('id');

        if (in_array($status, [EmailLog::STATUS_SENT, EmailLog::STATUS_FAILED, EmailLog::STATUS_SKIPPED], true)) {
            $query->where('status', $status);
        }

        if ($eventFilter !== '' && $eventFilter !== 'all') {
            $query->where('event', $eventFilter);
        }

        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(function ($q) use ($like) {
                $q->where('recipient_email', 'like', $like)
                    ->orWhere('recipient_name', 'like', $like)
                    ->orWhere('subject', 'like', $like)
                    ->orWhere('event', 'like', $like)
                    ->orWhere('event_label', 'like', $like)
                    ->orWhere('booking_reference', 'like', $like)
                    ->orWhere('error_message', 'like', $like);
            });
        }

        $paginator = $query->paginate($perPage);

        $logs = collect($paginator->items())->map(function (EmailLog $log) {
            return [
                'id' => $log->id,
                'event' => $log->event,
                'event_label' => $log->event_label ?: $log->event,
                'status' => $log->status,
                'recipient_user_id' => $log->recipient_user_id,
                'recipient_name' => $log->recipient_name,
                'recipient_email' => $log->recipient_email,
                'subject' => $log->subject,
                'body_text' => $log->body_text,
                'mailer' => $log->mailer,
                'from_address' => $log->from_address,
                'booking_reference' => $log->booking_reference,
                'error_message' => $log->error_message,
                'meta' => $log->meta,
                'sent_at' => $log->sent_at ? $log->sent_at->toIso8601String() : ($log->created_at ? $log->created_at->toIso8601String() : null),
                'sent_at_human' => ($log->sent_at ?? $log->created_at)?->format('d M Y, h:i:s A'),
            ];
        })->values();

        return response()->json([
            'success' => true,
            'logs' => $logs,
            'stats' => $this->emailLogStats(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Resend a specific outbound email log entry (respects verified-recipient gate).
     */
    public function resendEmailLog(Request $request, $id, NotificationService $notifications)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        if (! Schema::hasTable('email_logs')) {
            return response()->json([
                'success' => false,
                'message' => 'Email logs table is not available.',
            ], 404);
        }

        $log = EmailLog::findOrFail($id);
        $result = $notifications->resendEmailLog($log, auth()->user());
        $statusCode = $result['success']
            ? 200
            : ($result['status'] === EmailLog::STATUS_FAILED ? 500 : 422);

        return response()->json([
            'success' => $result['success'],
            'status' => $result['status'],
            'message' => $result['message'],
            'log' => $result['log'],
            'stats' => $this->emailLogStats(),
        ], $statusCode);
    }

    /**
     * Save admin referral program & automatic reward coupon settings.
     */
    public function updateReferralSettings(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'referral_enabled' => 'nullable|boolean',
            'referral_qualifying_event' => 'required|string|in:trip_completed,booking_confirmed',
            'referral_coupon_type' => 'required|string|in:percentage,flat',
            'referral_coupon_value' => [
                'required',
                'numeric',
                'min:1',
                function (string $attribute, $value, \Closure $fail) use ($request): void {
                    if ($request->input('referral_coupon_type') === 'percentage' && (float) $value > 100) {
                        $fail('A percentage referral discount cannot exceed 100%.');
                    }
                },
            ],
            'referral_coupon_max_discount' => 'nullable|numeric|min:0',
            'referral_coupon_min_spend' => 'nullable|numeric|min:0',
            'referral_coupon_expiry_days' => 'required|integer|min:1|max:3650',
        ]);

        PlatformSetting::set('referral_enabled', $request->boolean('referral_enabled', true) ? '1' : '0');
        PlatformSetting::set('referral_qualifying_event', $validated['referral_qualifying_event']);
        PlatformSetting::set('referral_coupon_type', $validated['referral_coupon_type']);
        PlatformSetting::set('referral_coupon_value', (string) $validated['referral_coupon_value']);
        PlatformSetting::set(
            'referral_coupon_max_discount',
            isset($validated['referral_coupon_max_discount']) && $validated['referral_coupon_max_discount'] !== ''
                ? (string) $validated['referral_coupon_max_discount']
                : ''
        );
        PlatformSetting::set('referral_coupon_min_spend', (string) ($validated['referral_coupon_min_spend'] ?? 0));
        PlatformSetting::set('referral_coupon_expiry_days', (string) $validated['referral_coupon_expiry_days']);

        return response()->json([
            'success' => true,
            'message' => 'Referral program settings saved successfully!',
            'referral_settings' => PlatformSetting::referralSettings(),
        ]);
    }

    /**
     * Clear email audit logs (all or filtered by status).
     */
    public function clearEmailLogs(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        if (! Schema::hasTable('email_logs')) {
            return response()->json([
                'success' => true,
                'deleted' => 0,
                'stats' => ['total' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0],
            ]);
        }

        $status = strtolower(trim((string) $request->input('status', 'all')));
        $query = EmailLog::query();
        if (in_array($status, [EmailLog::STATUS_SENT, EmailLog::STATUS_FAILED, EmailLog::STATUS_SKIPPED], true)) {
            $query->where('status', $status);
        }

        $deleted = $query->delete();

        return response()->json([
            'success' => true,
            'deleted' => $deleted,
            'message' => $deleted > 0 ? "Cleared {$deleted} email log entries." : 'No matching email log entries to clear.',
            'stats' => $this->emailLogStats(),
        ]);
    }

    /**
     * @return array{total: int, sent: int, failed: int, skipped: int}
     */
    private function emailLogStats(): array
    {
        if (! Schema::hasTable('email_logs')) {
            return ['total' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
        }

        return [
            'total' => EmailLog::count(),
            'sent' => EmailLog::where('status', EmailLog::STATUS_SENT)->count(),
            'failed' => EmailLog::where('status', EmailLog::STATUS_FAILED)->count(),
            'skipped' => EmailLog::where('status', EmailLog::STATUS_SKIPPED)->count(),
        ];
    }

    /**
     * Save modular Map API providers (Mapbox, OpenStreetMap, Google Maps) and DB cache settings.
     */
    public function updateMapSettings(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'map_primary_provider' => 'required|string|in:osm,mapbox,google',
            'map_fallback_provider' => 'required|string|in:none,osm,mapbox,google',
            'map_provider_routing_mode' => 'nullable|string|in:priority_fallback,time_window,round_robin,random_shuffle',
            'map_db_cache_enabled' => 'nullable|boolean',
            'map_route_ttl_days' => 'required|integer|min:0|max:3650',
            'map_place_ttl_days' => 'required|integer|min:0|max:3650',
            'map_log_cache_hits' => 'nullable|boolean',
            'map_key_rotation_mode' => 'nullable|string|in:time_window,round_robin,random_shuffle,least_used',
            'map_key_rotation_interval_minutes' => 'nullable|integer|min:1|max:10080',
            'map_key_cooldown_minutes' => 'nullable|integer|min:0|max:1440',
            'osm_enabled' => 'nullable|boolean',
            'mapbox_enabled' => 'nullable|boolean',
            'mapbox_profile' => 'nullable|string|in:driving,driving-traffic',
            'mapbox_access_token' => 'nullable|string|max:500',
            'clear_mapbox_access_token' => 'nullable|boolean',
            'google_maps_enabled' => 'nullable|boolean',
            'google_maps_api_key' => 'nullable|string|max:500',
            'clear_google_maps_api_key' => 'nullable|boolean',
            'map_geofence_enabled' => 'nullable|boolean',
            'map_geofence_mode' => 'nullable|string|in:either_in_region,both_in_region',
            'map_geofence_label' => 'nullable|string|max:80',
            'map_geofence_min_lat' => 'nullable|numeric|between:-90,90',
            'map_geofence_max_lat' => 'nullable|numeric|between:-90,90',
            'map_geofence_min_lng' => 'nullable|numeric|between:-180,180',
            'map_geofence_max_lng' => 'nullable|numeric|between:-180,180',
            'map_geofence_proximity_lat' => 'nullable|numeric|between:-90,90',
            'map_geofence_proximity_lng' => 'nullable|numeric|between:-180,180',
        ]);

        PlatformSetting::set('map_primary_provider', $validated['map_primary_provider']);
        PlatformSetting::set('map_fallback_provider', $validated['map_fallback_provider']);
        if (! empty($validated['map_provider_routing_mode'])) {
            PlatformSetting::set('map_provider_routing_mode', $validated['map_provider_routing_mode']);
        }
        PlatformSetting::set('map_db_cache_enabled', $request->boolean('map_db_cache_enabled', true) ? '1' : '0');
        PlatformSetting::set('map_route_ttl_days', (string) $validated['map_route_ttl_days']);
        PlatformSetting::set('map_place_ttl_days', (string) $validated['map_place_ttl_days']);
        PlatformSetting::set('map_log_cache_hits', $request->boolean('map_log_cache_hits', true) ? '1' : '0');
        if (! empty($validated['map_key_rotation_mode'])) {
            PlatformSetting::set('map_key_rotation_mode', $validated['map_key_rotation_mode']);
        }
        if (isset($validated['map_key_rotation_interval_minutes'])) {
            PlatformSetting::set('map_key_rotation_interval_minutes', (string) $validated['map_key_rotation_interval_minutes']);
        }
        if (isset($validated['map_key_cooldown_minutes'])) {
            PlatformSetting::set('map_key_cooldown_minutes', (string) $validated['map_key_cooldown_minutes']);
        }

        PlatformSetting::set('osm_enabled', $request->boolean('osm_enabled', true) ? '1' : '0');
        PlatformSetting::set('mapbox_enabled', $request->boolean('mapbox_enabled', false) ? '1' : '0');
        PlatformSetting::set('mapbox_profile', (string) ($validated['mapbox_profile'] ?? 'driving'));
        PlatformSetting::set('google_maps_enabled', $request->boolean('google_maps_enabled', false) ? '1' : '0');
        PlatformSetting::set('map_geofence_enabled', $request->boolean('map_geofence_enabled', false) ? '1' : '0');
        if (! empty($validated['map_geofence_mode'])) {
            PlatformSetting::set('map_geofence_mode', $validated['map_geofence_mode']);
        }
        if (array_key_exists('map_geofence_label', $validated) && trim((string) $validated['map_geofence_label']) !== '') {
            PlatformSetting::set('map_geofence_label', trim((string) $validated['map_geofence_label']));
        }
        foreach ([
            'map_geofence_min_lat',
            'map_geofence_max_lat',
            'map_geofence_min_lng',
            'map_geofence_max_lng',
            'map_geofence_proximity_lat',
            'map_geofence_proximity_lng',
        ] as $gfKey) {
            if (isset($validated[$gfKey])) {
                PlatformSetting::set($gfKey, (string) $validated[$gfKey]);
            }
        }

        $poolMgr = new ApiKeyPoolManager;

        if ($request->boolean('clear_mapbox_access_token')) {
            PlatformSetting::set('mapbox_access_token', '');
        } elseif (! empty($validated['mapbox_access_token'])) {
            $tok = trim((string) $validated['mapbox_access_token']);
            PlatformSetting::set('mapbox_access_token', $tok);
            $poolMgr->addKeys('mapbox', [$tok]);
        }

        if ($request->boolean('clear_google_maps_api_key')) {
            PlatformSetting::set('google_maps_api_key', '');
        } elseif (! empty($validated['google_maps_api_key'])) {
            $gkey = trim((string) $validated['google_maps_api_key']);
            PlatformSetting::set('google_maps_api_key', $gkey);
            $poolMgr->addKeys('google', [$gkey]);
        }

        (new LocationSearchCacheService)->clearRecentFailures();

        $mapCfg = PlatformSetting::mapSettings();
        $activeProvider = $mapCfg['map_active_provider'] ?? 'osm';
        $activeEngine = $activeProvider === 'osm' ? 'osrm' : $activeProvider;
        if (Schema::hasTable('geo_route_cache') && ($mapCfg['map_provider_routing_mode'] ?? 'priority_fallback') === 'priority_fallback') {
            \App\Models\GeoRouteCache::query()
                ->where('engine', '!=', $activeEngine)
                ->update(['expires_at' => now()->subSecond()]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Map provider & cache settings saved successfully!',
            'map_settings' => $mapCfg,
        ]);
    }

    /**
     * Add one or multiple API keys (array / newline-separated) to a provider's rotation pool.
     */
    public function addMapProviderKeys(Request $request, ApiKeyPoolManager $poolMgr)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'provider' => 'required|string|in:mapbox,google',
            'label' => 'nullable|string|max:80',
            'key' => 'nullable|string|max:500',
            'bulk_keys' => 'nullable|string|max:10000',
            'keys' => 'nullable|array|max:50',
        ]);

        $items = [];
        if (! empty($validated['keys']) && is_array($validated['keys'])) {
            foreach ($validated['keys'] as $idx => $entry) {
                if (is_array($entry) && ! empty($entry['key'])) {
                    $items[] = [
                        'label' => $entry['label'] ?? ($validated['label'] ?? null),
                        'key' => (string) $entry['key'],
                        'is_active' => (bool) ($entry['is_active'] ?? true),
                    ];
                } elseif (is_string($entry) && trim($entry) !== '') {
                    $items[] = [
                        'label' => $validated['label'] ? $validated['label'].' #'.($idx + 1) : null,
                        'key' => trim($entry),
                    ];
                }
            }
        }
        if (! empty($validated['key'])) {
            $items[] = [
                'label' => $validated['label'] ?? null,
                'key' => trim((string) $validated['key']),
            ];
        }
        if (! empty($validated['bulk_keys'])) {
            $lines = preg_split('/[\r\n,;]+/', (string) $validated['bulk_keys']) ?: [];
            foreach ($lines as $idx => $line) {
                $clean = trim($line);
                if ($clean !== '') {
                    $items[] = [
                        'label' => ! empty($validated['label']) ? $validated['label'].' #'.($idx + 1) : null,
                        'key' => $clean,
                    ];
                }
            }
        }

        if ($items === []) {
            return response()->json([
                'success' => false,
                'message' => 'Provide at least one API key to add to the pool.',
            ], 422);
        }

        $pool = $poolMgr->addKeys($validated['provider'], $items);
        (new LocationSearchCacheService)->clearRecentFailures();

        return response()->json([
            'success' => true,
            'message' => 'Added '.count($items).' key(s) to '.strtoupper($validated['provider']).' rotation pool.',
            'pool' => $pool,
            'map_settings' => PlatformSetting::mapSettings(),
        ]);
    }

    public function toggleMapProviderKey(string $provider, string $keyId, ApiKeyPoolManager $poolMgr)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }
        if (! in_array($provider, ApiKeyPoolManager::VALID_PROVIDERS, true)) {
            return response()->json(['success' => false, 'message' => 'Unknown provider.'], 422);
        }

        $updated = $poolMgr->toggleKey($provider, $keyId);
        if ($updated === null) {
            return response()->json(['success' => false, 'message' => 'Key not found in pool.'], 404);
        }
        (new LocationSearchCacheService)->clearRecentFailures();

        return response()->json([
            'success' => true,
            'message' => 'Key '.($updated['is_active'] ? 'activated' : 'paused').'.',
            'key' => $updated,
            'pool' => $poolMgr->safePoolSummary($provider),
            'map_settings' => PlatformSetting::mapSettings(),
        ]);
    }

    public function resetMapProviderKeyCooldown(string $provider, string $keyId, ApiKeyPoolManager $poolMgr)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }
        if (! in_array($provider, ApiKeyPoolManager::VALID_PROVIDERS, true)) {
            return response()->json(['success' => false, 'message' => 'Unknown provider.'], 422);
        }

        $updated = $poolMgr->resetCooldown($provider, $keyId);
        if ($updated === null) {
            return response()->json(['success' => false, 'message' => 'Key not found in pool.'], 404);
        }
        (new LocationSearchCacheService)->clearRecentFailures();

        return response()->json([
            'success' => true,
            'message' => 'Key cooldown cleared.',
            'key' => $updated,
            'pool' => $poolMgr->safePoolSummary($provider),
            'map_settings' => PlatformSetting::mapSettings(),
        ]);
    }

    public function deleteMapProviderKey(string $provider, string $keyId, ApiKeyPoolManager $poolMgr)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }
        if (! in_array($provider, ApiKeyPoolManager::VALID_PROVIDERS, true)) {
            return response()->json(['success' => false, 'message' => 'Unknown provider.'], 422);
        }

        $removed = $poolMgr->removeKey($provider, $keyId);
        if (! $removed) {
            return response()->json(['success' => false, 'message' => 'Key not found in pool.'], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Key removed from rotation pool.',
            'pool' => $poolMgr->safePoolSummary($provider),
            'map_settings' => PlatformSetting::mapSettings(),
        ]);
    }

    /**
     * Probe a specific map provider (or the active chain) with a sample route/geocode check.
     */
    public function testMapProvider(Request $request, MapGateway $gateway)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'provider' => 'nullable|string|in:auto,osm,mapbox,google',
            'from_lat' => 'nullable|numeric|between:-90,90',
            'from_lng' => 'nullable|numeric|between:-180,180',
            'to_lat' => 'nullable|numeric|between:-90,90',
            'to_lng' => 'nullable|numeric|between:-180,180',
        ]);

        $fromLat = (float) ($validated['from_lat'] ?? 22.5726); // Kolkata
        $fromLng = (float) ($validated['from_lng'] ?? 88.3639);
        $toLat = (float) ($validated['to_lat'] ?? 24.1750);     // Murshidabad
        $toLng = (float) ($validated['to_lng'] ?? 88.2800);

        $target = (string) ($validated['provider'] ?? 'auto');
        if ($target !== 'auto') {
            $provider = $gateway->providers()[$target] ?? null;
            if (! $provider || ! $provider->routingEnabled()) {
                return response()->json([
                    'success' => false,
                    'message' => strtoupper($target).' provider is disabled or missing credentials.',
                ], 422);
            }

            $res = $provider->route($fromLat, $fromLng, $toLat, $toLng);
            (new \App\Services\Maps\MapApiLogger)->record([
                'provider' => $provider->key(),
                'engine' => $res['engine'] ?? $provider->routeEngine(),
                'operation' => 'route',
                'status' => ($res['ok'] ?? false) && ! empty($res['route']) ? MapApiLog::STATUS_SUCCESS : MapApiLog::STATUS_FAILED,
                'is_billable' => true,
                'cache_hit' => false,
                'query_summary' => 'Admin Test Probe (Kolkata → Murshidabad)',
                'endpoint' => $res['endpoint'] ?? null,
                'http_status' => $res['http_status'] ?? null,
                'latency_ms' => $res['latency_ms'] ?? null,
                'distance_km' => $res['route']['distance_km'] ?? null,
                'duration_min' => $res['route']['duration_min'] ?? null,
                'error_message' => $res['error'] ?? null,
                'meta' => array_filter([
                    'admin_probe' => true,
                    'key_id' => $res['key_id'] ?? null,
                    'key_label' => $res['key_label'] ?? null,
                ], static fn ($v) => $v !== null),
            ]);

            if (! ($res['ok'] ?? false) || empty($res['route'])) {
                return response()->json([
                    'success' => false,
                    'message' => $provider->label().' probe failed: '.($res['error'] ?? 'No route returned'),
                    'probe' => $res,
                ], 422);
            }

            return response()->json([
                'success' => true,
                'message' => $provider->label().' responded in '.($res['latency_ms'] ?? 0).' ms ('.$res['route']['distance_km'].' km).',
                'probe' => $res,
            ]);
        }

        $route = $gateway->route($fromLat, $fromLng, $toLat, $toLng, 'Kolkata', 'Murshidabad');
        if ($route === null) {
            return response()->json([
                'success' => false,
                'message' => 'No configured map provider or cached route could measure the test route.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => (! empty($route['cached']) ? 'Served from DB Cache' : 'Measured via '.strtoupper((string) $route['engine'])).' — '.$route['distance_km'].' km ('.$gateway->formatDuration((int) $route['duration_min']).').',
            'route' => $route,
        ]);
    }

    /**
     * List Map API & DB Cache analytics logs for Admin.
     */
    public function mapApiLogs(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        if (! Schema::hasTable('map_api_logs')) {
            return response()->json([
                'success' => true,
                'logs' => [],
                'stats' => $this->mapApiLogStats(),
                'pagination' => ['current_page' => 1, 'last_page' => 1, 'total' => 0],
            ]);
        }

        $query = MapApiLog::query()->orderByDesc('id');

        $provider = strtolower(trim((string) $request->query('provider', 'all')));
        if ($provider !== '' && $provider !== 'all') {
            $query->where('provider', $provider);
        }

        $operation = strtolower(trim((string) $request->query('operation', 'all')));
        if ($operation !== '' && $operation !== 'all') {
            $query->where('operation', $operation);
        }

        $status = strtolower(trim((string) $request->query('status', 'all')));
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $search = trim((string) $request->query('q', ''));
        if ($search !== '') {
            $query->where(function ($sub) use ($search): void {
                $sub->where('query_summary', 'like', "%{$search}%")
                    ->orWhere('engine', 'like', "%{$search}%")
                    ->orWhere('endpoint', 'like', "%{$search}%")
                    ->orWhere('error_message', 'like', "%{$search}%");
            });
        }

        $perPage = max(10, min(100, (int) $request->query('per_page', 25)));
        $paginator = $query->paginate($perPage);

        $logs = $paginator->getCollection()->map(static function (MapApiLog $log): array {
            return [
                'id' => $log->id,
                'provider' => $log->provider,
                'engine' => $log->engine,
                'operation' => $log->operation,
                'status' => $log->status,
                'is_billable' => (bool) $log->is_billable,
                'cache_hit' => (bool) $log->cache_hit,
                'query_summary' => $log->query_summary,
                'endpoint' => $log->endpoint,
                'http_status' => $log->http_status,
                'latency_ms' => $log->latency_ms,
                'distance_km' => $log->distance_km,
                'duration_min' => $log->duration_min,
                'error_message' => $log->error_message,
                'meta' => $log->meta,
                'created_at' => $log->created_at?->toIso8601String(),
                'created_at_human' => $log->created_at?->format('d M Y, h:i:s A'),
            ];
        })->values();

        return response()->json([
            'success' => true,
            'logs' => $logs,
            'stats' => $this->mapApiLogStats(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Clear Map API audit logs (all or filtered by provider/status).
     */
    public function clearMapApiLogs(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        if (! Schema::hasTable('map_api_logs')) {
            return response()->json([
                'success' => true,
                'deleted' => 0,
                'stats' => $this->mapApiLogStats(),
            ]);
        }

        $provider = strtolower(trim((string) $request->input('provider', 'all')));
        $status = strtolower(trim((string) $request->input('status', 'all')));

        $query = MapApiLog::query();
        if ($provider !== '' && $provider !== 'all') {
            $query->where('provider', $provider);
        }
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $deleted = $query->delete();

        return response()->json([
            'success' => true,
            'deleted' => $deleted,
            'message' => $deleted > 0 ? "Cleared {$deleted} map API log entries." : 'No matching map API log entries to clear.',
            'stats' => $this->mapApiLogStats(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function mapApiLogStats(): array
    {
        if (! Schema::hasTable('map_api_logs')) {
            return [
                'total' => 0,
                'cache_hits' => 0,
                'billable_calls' => 0,
                'failed' => 0,
                'cache_hit_rate' => 0,
                'avg_latency_ms' => 0,
                'by_provider' => [],
            ];
        }

        $total = MapApiLog::count();
        $cacheHits = MapApiLog::where('cache_hit', true)->count();
        $billable = MapApiLog::where('is_billable', true)->count();
        $failed = MapApiLog::where('status', MapApiLog::STATUS_FAILED)->count();
        $avgLatency = (int) round((float) (MapApiLog::where('is_billable', true)->whereNotNull('latency_ms')->avg('latency_ms') ?? 0));
        $byProvider = MapApiLog::query()
            ->where('is_billable', true)
            ->selectRaw('provider, COUNT(*) as calls')
            ->groupBy('provider')
            ->pluck('calls', 'provider')
            ->all();

        return [
            'total' => $total,
            'cache_hits' => $cacheHits,
            'billable_calls' => $billable,
            'failed' => $failed,
            'cache_hit_rate' => $total > 0 ? (int) round(($cacheHits / $total) * 100) : 0,
            'avg_latency_ms' => $avgLatency,
            'by_provider' => $byProvider,
        ];
    }

    /**
     * Persist homepage promotional banner cards configuration.
     */
    public function updatePromoCards(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $validated = $request->validate([
            'promo_cards_enabled' => 'nullable|boolean',
            'cards' => 'required|array|min:1|max:12',
            'cards.*.id' => 'nullable|string|max:60',
            'cards.*.badge' => 'required|string|max:40',
            'cards.*.title' => 'required|string|max:90',
            'cards.*.subtitle' => 'nullable|string|max:240',
            'cards.*.theme' => 'nullable|string|in:amber,emerald,sky,violet,crimson',
            'cards.*.image_url' => 'nullable|string|max:500',
            'cards.*.action_type' => 'nullable|string|in:explore,tab_oneway,tab_roundtrip,tab_local,tab_airport,url',
            'cards.*.action_value' => 'nullable|string|max:300',
            'cards.*.is_active' => 'nullable|boolean',
        ]);

        $sanitizeSafeRef = static function (?string $raw): string {
            $val = trim((string) ($raw ?? ''));
            if ($val === '') {
                return '';
            }
            if (preg_match('#^(https?://|/)#i', $val) === 1) {
                return $val;
            }

            return '';
        };

        $normalizedCards = [];
        foreach ($validated['cards'] as $idx => $card) {
            $actionType = (string) ($card['action_type'] ?? 'explore');
            $actionValue = $actionType === 'url' ? $sanitizeSafeRef($card['action_value'] ?? '') : '';

            $normalizedCards[] = [
                'id' => trim((string) ($card['id'] ?? '')) ?: ('promo_'.($idx + 1)),
                'badge' => trim((string) $card['badge']),
                'title' => trim((string) $card['title']),
                'subtitle' => trim((string) ($card['subtitle'] ?? '')),
                'theme' => (string) ($card['theme'] ?? 'amber'),
                'image_url' => $sanitizeSafeRef($card['image_url'] ?? ''),
                'action_type' => $actionType,
                'action_value' => $actionValue,
                'is_active' => (bool) ($card['is_active'] ?? true),
            ];
        }

        PlatformSetting::set('promo_cards_enabled', $request->boolean('promo_cards_enabled', true) ? '1' : '0');
        PlatformSetting::set('promo_cards_json', json_encode($normalizedCards, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]');

        return response()->json([
            'success' => true,
            'message' => 'Promotional banner cards saved successfully!',
            'promo_cards_settings' => PlatformSetting::promoCardsSettings(),
            'settings' => PlatformSetting::allAdminSettings(),
        ]);
    }

    /**
     * Upload a background image for a promotional banner card.
     */
    public function uploadPromoCardImage(Request $request)
    {
        if (! auth()->check() || auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin role required.',
            ], 403);
        }

        $request->validate([
            'image' => 'required|image|mimes:png,jpg,jpeg,webp|max:2048',
        ]);

        $file = $request->file('image');
        $dir = public_path('uploads/promo-cards');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
        $filename = 'promo-'.time().'-'.substr(bin2hex(random_bytes(4)), 0, 8).'.'.$ext;
        $file->move($dir, $filename);

        return response()->json([
            'success' => true,
            'image_url' => '/uploads/promo-cards/'.$filename,
            'message' => 'Promo card image uploaded successfully!',
        ]);
    }
}
