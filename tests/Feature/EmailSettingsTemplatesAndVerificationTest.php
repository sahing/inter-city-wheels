<?php

namespace Tests\Feature;

use App\Models\CarType;
use App\Models\Driver;
use App\Models\EmailLog;
use App\Models\PlatformSetting;
use App\Models\RouteFare;
use App\Models\User;
use App\Notifications\PlatformAlertNotification;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EmailSettingsTemplatesAndVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        CarType::create([
            'category_key' => 'sedan',
            'name' => 'Sedan',
            'models' => 'Dzire',
            'rate_per_km' => 13,
            'extra_km_rate' => 13,
            'is_active' => true,
            'order_index' => 1,
        ]);

        RouteFare::create([
            'from_city' => 'Kolkata',
            'to_city' => 'Murshidabad',
            'from_lat' => 22.5726,
            'from_lng' => 88.3639,
            'to_lat' => 24.1759,
            'to_lng' => 88.2802,
            'distance_km' => 220,
            'estimated_time' => '5h 30m',
            'base_toll' => 240,
            'sedan_fare' => 3100,
            'is_active' => true,
        ]);
    }

    public function test_unverified_user_receives_in_app_notification_only_while_verified_user_receives_email(): void
    {
        $unverifiedCustomer = User::factory()->unverified()->create([
            'role' => 'customer',
            'email' => 'unverified.rider@example.com',
            'phone' => '9811100001',
        ]);

        $verifiedCustomer = User::factory()->create([
            'role' => 'customer',
            'email' => 'verified.rider@example.com',
            'phone' => '9811100002',
            'email_verified_at' => now(),
        ]);

        $notification = new PlatformAlertNotification(
            event: 'booking.created',
            title: 'Booking Confirmed: ICW-VERIFY1',
            message: 'Your ride is recorded.',
            meta: ['booking_reference' => 'ICW-VERIFY1', 'route_summary' => 'Kolkata → Murshidabad'],
            sendEmail: true,
        );

        $this->assertSame(['database'], $notification->via($unverifiedCustomer));
        $this->assertSame(['database', 'mail'], $notification->via($verifiedCustomer));
    }

    public function test_admin_can_toggle_event_email_checkboxes_and_customize_email_templates(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $verifiedCustomer = User::factory()->create([
            'role' => 'customer',
            'email' => 'vip@example.com',
            'phone' => '9876543211',
            'email_verified_at' => now(),
        ]);

        // Uncheck booking_created and customize trip_started template
        $res = $this->actingAs($admin)->postJson('/api/admin/settings/email', [
            'email_notifications_enabled' => true,
            'events' => [
                'booking_created' => [
                    'enabled' => false,
                    'subject' => 'Booking {booking_reference} Received ({route})',
                    'body' => "Hello {recipient_name},\nBooking {booking_reference} on {route} for {fare} with OTP {otp}.",
                ],
                'trip_started' => [
                    'enabled' => true,
                    'subject' => 'Custom Trip Live: {booking_reference} ({route})',
                    'body' => "Hi {recipient_name},\nYour trip {booking_reference} started on {route}.",
                ],
            ],
        ]);
        $res->assertOk()->assertJsonPath('success', true);

        $disabledNotif = new PlatformAlertNotification(
            event: 'booking.created',
            title: 'Booking Confirmed: ICW-9001',
            message: 'Recorded.',
            meta: ['booking_reference' => 'ICW-9001', 'route_summary' => 'Kolkata → Murshidabad', 'fare' => '₹3,100', 'otp' => '1234'],
            sendEmail: PlatformSetting::isEmailEventEnabled('booking.created'),
        );
        // Mail suppressed because booking_created checkbox is unchecked (in-app database alert still kept)
        $this->assertFalse($disabledNotif->sendEmail);
        $this->assertSame(['database'], $disabledNotif->via($verifiedCustomer));

        $customNotif = new PlatformAlertNotification(
            event: 'trip.started',
            title: 'Trip Started: ICW-9002',
            message: 'Started.',
            meta: ['booking_reference' => 'ICW-9002', 'route_summary' => 'Kolkata → Murshidabad'],
            sendEmail: PlatformSetting::isEmailEventEnabled('trip.started'),
        );
        $this->assertSame(['database', 'mail'], $customNotif->via($verifiedCustomer));

        $mail = $customNotif->toMail($verifiedCustomer);
        $this->assertSame('Custom Trip Live: ICW-9002 (Kolkata → Murshidabad)', $mail->subject);
        $this->assertStringContainsString('Your trip ICW-9002 started on Kolkata → Murshidabad.', implode("\n", $mail->introLines));

        // Master switch off disables all outbound event mail
        $this->actingAs($admin)->postJson('/api/admin/settings/email', [
            'email_notifications_enabled' => false,
            'events' => [
                'trip_started' => ['enabled' => true],
            ],
        ])->assertOk();

        $this->assertSame(['database'], $customNotif->via($verifiedCustomer));
    }

    public function test_email_verification_flow_and_profile_email_change_resets_verification(): void
    {
        Notification::fake();

        $customer = User::factory()->unverified()->create([
            'role' => 'customer',
            'email' => 'newuser@example.com',
            'phone' => '9876543299',
        ]);

        // Unverified customer sends verification link
        $this->actingAs($customer)->postJson('/api/email/verification/send')
            ->assertOk()
            ->assertJsonPath('success', true);

        Notification::assertSentOnDemand(PlatformAlertNotification::class, function ($n, $channels, $notifiable) {
            return ($notifiable->routes['mail'] ?? null) === 'newuser@example.com'
                && $n->event === 'auth.email_verification'
                && in_array('mail', $channels, true);
        });

        // Clicking signed verification link verifies email
        $signedUrl = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), [
            'id' => $customer->id,
            'hash' => sha1($customer->email),
        ]);

        $this->get($signedUrl)->assertRedirect('/?email_verified=1');
        $this->assertNotNull($customer->fresh()->email_verified_at);

        // Changing email on profile resets verification to prevent sending to unverified email
        $this->actingAs($customer)->postJson('/api/customer/profile', [
            'name' => $customer->name,
            'phone' => $customer->phone,
            'email' => 'changed.unverified@example.com',
        ])->assertOk()->assertJsonPath('profile.email_verified', false);

        $this->assertNull($customer->fresh()->email_verified_at);
    }

    public function test_admin_smtp_test_email_rejects_unverified_and_renders_email_settings_ui(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'email' => 'verified.admin@example.com',
            'email_verified_at' => now(),
        ]);

        User::factory()->unverified()->create([
            'role' => 'customer',
            'email' => 'spam.unverified@example.com',
        ]);

        // Test email rejects unverified target (anti-spam)
        $this->actingAs($admin)->postJson('/api/admin/settings/email/test', [
            'email' => 'spam.unverified@example.com',
        ])->assertStatus(422);

        // Test email succeeds for verified email
        Notification::fake();
        $this->actingAs($admin)->postJson('/api/admin/settings/email/test', [
            'email' => 'verified.admin@example.com',
        ])->assertOk()->assertJsonPath('success', true);

        // Non-admin blocked
        $cust = User::factory()->create(['role' => 'customer']);
        $this->actingAs($cust)->postJson('/api/admin/settings/email', [
            'email_notifications_enabled' => false,
            'events' => [],
        ])->assertStatus(403);

        // Admin UI exposes SMTP env summary, checkboxes, and templates
        $html = $this->actingAs($admin)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('id="admin-system-panel-emails"', $html);
        $this->assertStringContainsString('id="admin-smtp-env-card"', $html);
        $this->assertStringContainsString('id="admin-email-settings-form"', $html);
        $this->assertStringContainsString('id="setting-email-enabled-booking_created"', $html);
        $this->assertStringContainsString('id="setting-email-subject-booking_created"', $html);
        $this->assertStringContainsString('id="setting-email-body-booking_created"', $html);
        $this->assertStringContainsString('MAIL_MAILER', $html);

        $jsContent = file_get_contents(public_path('js/app.js')) ?: '';
        $this->assertStringContainsString('saveAdminEmailSettings', $jsContent);
        $this->assertStringContainsString('sendAdminTestEmail', $jsContent);
        $this->assertStringContainsString('toggleAdminUserEmailVerification', $jsContent);
    }

    public function test_profile_email_is_fetched_and_verified_only_once(): void
    {
        Notification::fake();

        $admin = User::factory()->create([
            'role' => 'admin',
            'email' => 'admin.once@example.com',
            'email_verified_at' => now(),
        ]);

        $customer = User::factory()->unverified()->create([
            'role' => 'customer',
            'name' => 'Riya Sen',
            'email' => 'riya.profile@example.com',
            'phone' => '9830011223',
        ]);

        // 1. Booking fetches customer_email from user profile when omitted or placeholder
        $blankEmailBooking = $this->actingAs($customer)->postJson('/api/bookings', [
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'from_city' => 'Kolkata',
            'to_city' => 'Murshidabad',
            'pickup_location' => 'Salt Lake',
            'drop_location' => 'Berhampore',
            'customer_name' => 'Riya Sen',
            'customer_phone' => '9830011223',
            'fleet_category' => 'sedan',
        ]);
        $blankEmailBooking->assertOk()
            ->assertJsonPath('booking.customer_email', 'riya.profile@example.com');

        $placeholderBooking = $this->actingAs($customer)->postJson('/api/bookings', [
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'from_city' => 'Kolkata',
            'to_city' => 'Murshidabad',
            'pickup_location' => 'Howrah',
            'drop_location' => 'Lalbagh',
            'customer_name' => 'Riya Sen',
            'customer_phone' => '9830011223',
            'customer_email' => 'traveller@intercitywheels.com',
            'fleet_category' => 'sedan',
        ]);
        $placeholderBooking->assertOk()
            ->assertJsonPath('booking.customer_email', 'riya.profile@example.com');

        // 2. One-time verification: unverified user can trigger send once, then stays verified permanently
        $this->actingAs($customer)->postJson('/api/email/verification/send')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonMissingPath('already_verified');

        $firstVerify = $this->actingAs($admin)->postJson('/api/admin/users/' . $customer->id . '/verify-email');
        $firstVerify->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('already_verified', false);
        $this->assertNotNull($firstVerify->json('user.email_verified_at'));

        $customer->refresh();
        $verifiedAt = $customer->email_verified_at;
        $this->assertNotNull($verifiedAt);

        // Re-toggling admin verify endpoint does NOT un-verify
        $secondVerify = $this->actingAs($admin)->postJson('/api/admin/users/' . $customer->id . '/verify-email');
        $secondVerify->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('already_verified', true);
        $this->assertNotNull($secondVerify->json('user.email_verified_at'));

        // Re-requesting verification send does NOT un-verify or re-send
        $this->actingAs($customer->fresh())->postJson('/api/email/verification/send')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('already_verified', true);

        // Saving customer profile with unchanged email keeps email_verified_at intact
        $this->actingAs($customer->fresh())->postJson('/api/customer/profile', [
            'name' => 'Riya Sen Updated',
            'email' => 'riya.profile@example.com',
            'phone' => '9830011223',
        ])->assertOk()->assertJsonPath('profile.email_verified', true);

        $this->assertNotNull($customer->fresh()->email_verified_at);

        // 3. Driver profile saves email, preserves once-verified status if unchanged, resets only on email change
        $driverUser = User::factory()->create([
            'role' => 'driver',
            'name' => 'Suman Das',
            'email' => 'suman.driver@example.com',
            'phone' => '9830099887',
            'email_verified_at' => now(),
        ]);
        Driver::create([
            'name' => 'Suman Das',
            'phone' => '9830099887',
            'vehicle_model' => 'Dzire',
            'vehicle_plate' => 'WB 02 CD 4321',
            'fleet_category' => 'sedan',
            'rating' => 4.9,
            'trips_count' => 10,
            'wallet_balance' => 1000,
            'is_verified' => true,
            'is_online' => true,
        ]);

        $this->actingAs($driverUser)->postJson('/api/driver/profile', [
            'name' => 'Suman Das',
            'phone' => '9830099887',
            'vehicle_plate' => 'WB 02 CD 4321',
            'vehicle_model' => 'Dzire VXi',
            'fleet_category' => 'sedan',
            'email' => 'suman.driver@example.com',
        ])->assertOk()
            ->assertJsonPath('profile.email', 'suman.driver@example.com')
            ->assertJsonPath('profile.email_verified', true);

        $this->actingAs($driverUser->fresh())->postJson('/api/driver/profile', [
            'name' => 'Suman Das',
            'phone' => '9830099887',
            'vehicle_plate' => 'WB 02 CD 4321',
            'vehicle_model' => 'Dzire VXi',
            'fleet_category' => 'sedan',
            'email' => 'suman.new@example.com',
        ])->assertOk()
            ->assertJsonPath('profile.email', 'suman.new@example.com')
            ->assertJsonPath('profile.email_verified', false);

        $this->assertNull($driverUser->fresh()->email_verified_at);

        // 4. Rendered UI & JS expose profile email sync and verify-once indicators
        $custHtml = $this->actingAs($customer->fresh())->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('id="cab-rider-email-status"', $custHtml);
        $this->assertStringContainsString('id="cust-email-verify-badge"', $custHtml);
        $this->assertStringContainsString('id="cust-email-verified-note"', $custHtml);
        $this->assertStringContainsString('"email_verified":true', $custHtml);

        $driverHtml = $this->actingAs($driverUser->fresh())->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('id="driver-profile-email-display"', $driverHtml);
        $this->assertStringContainsString('id="driver-email-verify-badge"', $driverHtml);
        $this->assertStringContainsString('id="driver-edit-email"', $driverHtml);

        $jsContent = file_get_contents(public_path('js/app.js')) ?: '';
        $this->assertStringContainsString('syncCabRiderProfileEmail', $jsContent);
    }

    public function test_admin_email_logs_record_sent_skipped_failed_and_support_filtering_and_clearing(): void
    {
        Notification::fake();

        $admin = User::factory()->create([
            'role' => 'admin',
            'name' => 'Ops Admin',
            'email' => 'ops.verified@example.com',
            'email_verified_at' => now(),
        ]);

        $verifiedCustomer = User::factory()->create([
            'role' => 'customer',
            'name' => 'Verified Rider',
            'email' => 'verified.log@example.com',
            'email_verified_at' => now(),
        ]);

        $unverifiedCustomer = User::factory()->unverified()->create([
            'role' => 'customer',
            'name' => 'Unverified Rider',
            'email' => 'unverified.log@example.com',
        ]);

        /** @var NotificationService $notifier */
        $notifier = app(NotificationService::class);

        // 1. Verified recipient -> logged as 'sent'
        $notifier->notifyUser($verifiedCustomer, new PlatformAlertNotification(
            event: 'booking.created',
            title: 'Booking Confirmed: ICW-LOG1',
            message: 'Confirmed.',
            meta: ['booking_reference' => 'ICW-LOG1', 'route_summary' => 'Kolkata → Digha'],
            sendEmail: true,
        ));

        // 2. Unverified recipient -> suppressed by anti-spam gate & logged as 'skipped'
        $notifier->notifyUser($unverifiedCustomer, new PlatformAlertNotification(
            event: 'booking.created',
            title: 'Booking Confirmed: ICW-LOG2',
            message: 'Confirmed.',
            meta: ['booking_reference' => 'ICW-LOG2', 'route_summary' => 'Kolkata → Digha'],
            sendEmail: true,
        ));

        // 3. Admin SMTP test email -> logged as 'sent'
        $this->actingAs($admin)->postJson('/api/admin/settings/email/test', [
            'email' => 'ops.verified@example.com',
        ])->assertOk();

        // 4. Failed log entry directly recorded
        EmailLog::record([
            'event' => 'trip.started',
            'event_label' => 'Trip Started',
            'status' => EmailLog::STATUS_FAILED,
            'recipient_email' => 'bounce.log@example.com',
            'subject' => 'Trip Live Error',
            'body_text' => 'Body',
            'mailer' => 'smtp',
            'error_message' => 'Connection refused to SMTP host',
        ]);

        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'verified.log@example.com',
            'status' => 'sent',
            'booking_reference' => 'ICW-LOG1',
        ]);
        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'unverified.log@example.com',
            'status' => 'skipped',
            'booking_reference' => 'ICW-LOG2',
        ]);
        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'ops.verified@example.com',
            'status' => 'sent',
            'event' => 'system.smtp_test',
        ]);

        // Non-admin blocked from viewing or clearing email logs
        $this->actingAs($verifiedCustomer)->getJson('/api/admin/settings/email/logs')->assertStatus(403);
        $this->actingAs($verifiedCustomer)->deleteJson('/api/admin/settings/email/logs')->assertStatus(403);

        // Admin filters logs cleanly
        $allRes = $this->actingAs($admin)->getJson('/api/admin/settings/email/logs');
        $allRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('stats.total', 4)
            ->assertJsonPath('stats.sent', 2)
            ->assertJsonPath('stats.skipped', 1)
            ->assertJsonPath('stats.failed', 1);

        $skippedRes = $this->actingAs($admin)->getJson('/api/admin/settings/email/logs?status=skipped&q=ICW-LOG2');
        $skippedRes->assertOk()
            ->assertJsonCount(1, 'logs')
            ->assertJsonPath('logs.0.recipient_email', 'unverified.log@example.com')
            ->assertJsonPath('logs.0.status', 'skipped');

        // Admin HTML & JS expose the Email Log UI and inspector modal
        $html = $this->actingAs($admin)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('id="admin-email-logs-card"', $html);
        $this->assertStringContainsString('id="admin-email-logs-table"', $html);
        $this->assertStringContainsString('id="admin-email-log-modal"', $html);
        $this->assertStringContainsString('verified.log@example.com', $html);

        $jsContent = file_get_contents(public_path('js/app.js')) ?: '';
        $this->assertStringContainsString('loadAdminEmailLogs', $jsContent);
        $this->assertStringContainsString('viewAdminEmailLogDetail', $jsContent);
        $this->assertStringContainsString('clearAdminEmailLogs', $jsContent);

        // Clearing only skipped logs removes skipped row while keeping sent/failed
        $clearSkipped = $this->actingAs($admin)->deleteJson('/api/admin/settings/email/logs?status=skipped');
        $clearSkipped->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('deleted', 1)
            ->assertJsonPath('stats.total', 3)
            ->assertJsonPath('stats.skipped', 0);

        // Clearing remaining logs empties table
        $this->actingAs($admin)->deleteJson('/api/admin/settings/email/logs')
            ->assertOk()
            ->assertJsonPath('deleted', 3)
            ->assertJsonPath('stats.total', 0);
    }

    public function test_booking_state_changes_dispatch_emails_and_log_unverified_skips(): void
    {
        Notification::fake();

        $admin = User::factory()->create([
            'role' => 'admin',
            'name' => 'Ops Admin',
            'email' => 'ops.state@example.com',
            'phone' => '9800000011',
            'email_verified_at' => now(),
        ]);

        $customer = User::factory()->create([
            'role' => 'customer',
            'name' => 'State Rider',
            'email' => 'rider.state@example.com',
            'phone' => '9811100099',
            'email_verified_at' => now(),
        ]);

        $driverUser = User::factory()->create([
            'role' => 'driver',
            'name' => 'State Chauffeur',
            'email' => 'driver.state@example.com',
            'phone' => '9822200099',
            'email_verified_at' => now(),
        ]);

        $driver = Driver::create([
            'name' => 'State Chauffeur',
            'phone' => '9822200099',
            'vehicle_model' => 'Innova',
            'vehicle_plate' => 'WB01ST1234',
            'fleet_category' => 'sedan',
            'is_verified' => true,
            'is_online' => true,
            'wallet_balance' => 0,
        ]);

        // 1. Booking created -> customer + admin get booking.created email
        $bookRes = $this->actingAs($customer)->postJson('/api/bookings', [
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'from_city' => 'Kolkata',
            'to_city' => 'Murshidabad',
            'pickup_location' => 'Salt Lake',
            'drop_location' => 'Berhampore',
            'customer_name' => 'State Rider',
            'customer_phone' => '9811100099',
            'customer_email' => 'rider.state@example.com',
            'fleet_category' => 'sedan',
        ])->assertOk();

        $bookingId = $bookRes->json('booking.id');
        $bookingRef = $bookRes->json('booking.booking_reference');
        $otp = (string) $bookRes->json('booking.start_otp');

        $this->assertDatabaseHas('email_logs', [
            'booking_reference' => $bookingRef,
            'event' => 'booking.created',
            'recipient_email' => 'rider.state@example.com',
            'status' => EmailLog::STATUS_SENT,
        ]);
        $this->assertDatabaseHas('email_logs', [
            'booking_reference' => $bookingRef,
            'event' => 'booking.created',
            'recipient_email' => 'ops.state@example.com',
            'status' => EmailLog::STATUS_SENT,
        ]);

        // 2. Admin allots driver -> customer & driver both get booking.driver_assigned email
        $this->actingAs($admin)->postJson("/api/admin/bookings/{$bookingId}/allot-driver", [
            'driver_id' => $driver->id,
        ])->assertOk();

        $this->assertDatabaseHas('email_logs', [
            'booking_reference' => $bookingRef,
            'event' => 'booking.driver_assigned',
            'recipient_email' => 'rider.state@example.com',
            'status' => EmailLog::STATUS_SENT,
        ]);
        $this->assertDatabaseHas('email_logs', [
            'booking_reference' => $bookingRef,
            'event' => 'booking.driver_assigned',
            'recipient_email' => 'driver.state@example.com',
            'status' => EmailLog::STATUS_SENT,
        ]);

        // 3. Driver starts trip -> customer & admin get trip.started email
        $this->actingAs($driverUser)->postJson("/api/driver/trips/{$bookingId}/verify-otp", [
            'otp' => $otp,
        ])->assertOk();

        $this->assertDatabaseHas('email_logs', [
            'booking_reference' => $bookingRef,
            'event' => 'trip.started',
            'recipient_email' => 'rider.state@example.com',
            'status' => EmailLog::STATUS_SENT,
        ]);
        $this->assertDatabaseHas('email_logs', [
            'booking_reference' => $bookingRef,
            'event' => 'trip.started',
            'recipient_email' => 'ops.state@example.com',
            'status' => EmailLog::STATUS_SENT,
        ]);

        // 4. Driver completes trip -> customer, driver & admin get trip.completed email
        $this->actingAs($driverUser)->postJson("/api/driver/trips/{$bookingId}/complete")
            ->assertOk();

        $this->assertDatabaseHas('email_logs', [
            'booking_reference' => $bookingRef,
            'event' => 'trip.completed',
            'recipient_email' => 'rider.state@example.com',
            'status' => EmailLog::STATUS_SENT,
        ]);
        $this->assertDatabaseHas('email_logs', [
            'booking_reference' => $bookingRef,
            'event' => 'trip.completed',
            'recipient_email' => 'driver.state@example.com',
            'status' => EmailLog::STATUS_SENT,
        ]);
        $this->assertDatabaseHas('email_logs', [
            'booking_reference' => $bookingRef,
            'event' => 'trip.completed',
            'recipient_email' => 'ops.state@example.com',
            'status' => EmailLog::STATUS_SENT,
        ]);

        // 5. Admin updates booking status to Cancelled -> customer & driver get booking.cancelled email
        $this->actingAs($admin)->putJson("/api/admin/bookings/{$bookingId}", [
            'status' => 'Cancelled',
        ])->assertOk();

        $this->assertDatabaseHas('email_logs', [
            'booking_reference' => $bookingRef,
            'event' => 'booking.cancelled',
            'recipient_email' => 'rider.state@example.com',
            'status' => EmailLog::STATUS_SENT,
        ]);
        $this->assertDatabaseHas('email_logs', [
            'booking_reference' => $bookingRef,
            'event' => 'booking.cancelled',
            'recipient_email' => 'driver.state@example.com',
            'status' => EmailLog::STATUS_SENT,
        ]);

        // 6. Guest booking with unverified email records a skipped EmailLog entry instead of dropping silently
        $guestRes = $this->postJson('/api/bookings', [
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'from_city' => 'Kolkata',
            'to_city' => 'Murshidabad',
            'pickup_location' => 'Esplanade',
            'drop_location' => 'Lalbagh',
            'customer_name' => 'Guest Rider',
            'customer_phone' => '9899900011',
            'customer_email' => 'guest.unverified@example.com',
            'fleet_category' => 'sedan',
        ])->assertOk();

        $guestRef = $guestRes->json('booking.booking_reference');
        $this->assertDatabaseHas('email_logs', [
            'booking_reference' => $guestRef,
            'event' => 'booking.created',
            'recipient_email' => 'guest.unverified@example.com',
            'status' => EmailLog::STATUS_SKIPPED,
        ]);
    }

    public function test_admin_can_resend_email_from_email_logs_and_from_booking_modal(): void
    {
        Notification::fake();

        $admin = User::factory()->create([
            'role' => 'admin',
            'name' => 'Resend Admin',
            'email' => 'resend.admin@example.com',
            'email_verified_at' => now(),
        ]);

        $customer = User::factory()->create([
            'role' => 'customer',
            'name' => 'Resend Rider',
            'email' => 'resend.rider@example.com',
            'phone' => '9811199900',
            'email_verified_at' => now(),
        ]);

        $driverUser = User::factory()->create([
            'role' => 'driver',
            'name' => 'Resend Chauffeur',
            'email' => 'resend.driver@example.com',
            'phone' => '9822299900',
            'email_verified_at' => now(),
        ]);

        $driver = Driver::create([
            'name' => 'Resend Chauffeur',
            'phone' => '9822299900',
            'vehicle_model' => 'Dzire',
            'vehicle_plate' => 'WB02RS7777',
            'fleet_category' => 'sedan',
            'is_verified' => true,
            'is_online' => true,
        ]);

        $bookRes = $this->actingAs($customer)->postJson('/api/bookings', [
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'from_city' => 'Kolkata',
            'to_city' => 'Murshidabad',
            'pickup_location' => 'Howrah',
            'drop_location' => 'Berhampore',
            'customer_name' => 'Resend Rider',
            'customer_phone' => '9811199900',
            'customer_email' => 'resend.rider@example.com',
            'fleet_category' => 'sedan',
        ])->assertOk();

        $bookingId = $bookRes->json('booking.id');
        $bookingRef = $bookRes->json('booking.booking_reference');

        // Cannot resend driver_assigned before a driver is allotted
        $this->actingAs($admin)
            ->postJson("/api/admin/bookings/{$bookingId}/resend-email", ['event' => 'booking.driver_assigned'])
            ->assertStatus(422);

        // Allot driver
        $this->actingAs($admin)->postJson("/api/admin/bookings/{$bookingId}/allot-driver", [
            'driver_id' => $driver->id,
        ])->assertOk();

        // Non-admin blocked from both resend endpoints
        $this->actingAs($customer)
            ->postJson("/api/admin/bookings/{$bookingId}/resend-email", ['event' => 'auto'])
            ->assertStatus(403);

        // Admin resends booking's current stage email (auto -> booking.driver_assigned) to customer only
        $resendBooking = $this->actingAs($admin)->postJson("/api/admin/bookings/{$bookingId}/resend-email", [
            'event' => 'auto',
            'target' => 'customer',
        ]);
        $resendBooking->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('event', 'booking.driver_assigned')
            ->assertJsonPath('sent_count', 1);

        // Admin resends failed EmailLog entry
        $failedLog = EmailLog::create([
            'event' => 'booking.driver_assigned',
            'event_label' => 'Chauffeur Assigned / Allotted',
            'status' => EmailLog::STATUS_FAILED,
            'recipient_user_id' => $driverUser->id,
            'recipient_name' => $driverUser->name,
            'recipient_email' => $driverUser->email,
            'subject' => "Trip Allotted: {$bookingRef}",
            'body_text' => "You have been assigned Kolkata → Murshidabad.\nReference: {$bookingRef}",
            'booking_reference' => $bookingRef,
            'error_message' => 'Temporary SMTP timeout',
            'sent_at' => now()->subMinutes(5),
        ]);

        $this->actingAs($customer)
            ->postJson("/api/admin/settings/email/logs/{$failedLog->id}/resend")
            ->assertStatus(403);

        $resendLogRes = $this->actingAs($admin)
            ->postJson("/api/admin/settings/email/logs/{$failedLog->id}/resend");
        $resendLogRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'sent')
            ->assertJsonPath('log.recipient_email', 'resend.driver@example.com');

        // Anti-spam gate prevents resending EmailLog to an unverified email address
        $unverifiedLog = EmailLog::create([
            'event' => 'booking.created',
            'event_label' => 'Booking Created / Confirmed',
            'status' => EmailLog::STATUS_SKIPPED,
            'recipient_email' => 'unverified.resend@example.com',
            'subject' => 'Booking Confirmed',
            'body_text' => 'Body',
            'sent_at' => now(),
        ]);

        $this->actingAs($admin)
            ->postJson("/api/admin/settings/email/logs/{$unverifiedLog->id}/resend")
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('status', 'skipped');

        // Admin HTML & JS expose Resend Email controls in both Email Logs and Booking Modal
        $html = $this->actingAs($admin)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('id="view-booking-resend-email-box"', $html);
        $this->assertStringContainsString('id="view-booking-resend-btn"', $html);
        $this->assertStringContainsString('id="email-log-detail-resend-btn"', $html);

        $jsContent = file_get_contents(public_path('js/app.js')) ?: '';
        $this->assertStringContainsString('resendBookingNotificationEmail', $jsContent);
        $this->assertStringContainsString('resendAdminEmailLog', $jsContent);
        $this->assertStringContainsString('resendCurrentAdminEmailLog', $jsContent);
    }
}
