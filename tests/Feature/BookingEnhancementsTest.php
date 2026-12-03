<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingModification;
use App\Models\Coupon;
use App\Models\User;
use App\Models\Referral;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class BookingEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_newly_registered_user_can_verify_email_address(): void
    {
        Mail::fake();

        $this->postJson('/register', [
            'name' => 'Verify User',
            'phone' => '9876500112',
            'email' => 'verify.user@example.com',
            'password' => 'SecretPass@123',
        ])->assertOk()->assertJson(['success' => true]);

        $user = User::where('email', 'verify.user@example.com')->firstOrFail();
        $this->assertNull($user->email_verified_at);

        $this->actingAs($user)->postJson('/api/email/verification/send')
            ->assertOk()
            ->assertJson(['success' => true]);

        $signedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1(strtolower($user->email)),
            ]
        );

        $this->actingAs($user)->get($signedUrl)
            ->assertRedirect();

        $user->refresh();
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_post_booking_modification_request_approval_direct_edit_and_email_checkbox(): void
    {
        Mail::fake();

        $admin = User::where('role', 'admin')->firstOrFail();
        $customer = User::create([
            'name' => 'Rohan Mehta',
            'email' => 'rohan.mehta@example.com',
            'phone' => '9811122334',
            'password' => bcrypt('Pass@1234'),
            'role' => 'customer',
        ]);
        $customer->forceFill(['email_verified_at' => now()])->save();

        $booking = Booking::create([
            'booking_reference' => 'ICW-MOD-1001',
            'customer_user_id' => $customer->id,
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'route_summary' => 'Pune → Goa',
            'pickup_location' => 'Shivajinagar, Pune',
            'drop_location' => 'Panjim Bus Stand, Goa',
            'departure_time' => now(config('app.timezone'))->addDays(3)->setTime(9, 0),
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'customer_email' => $customer->email,
            'base_fare' => 5400,
            'total_amount' => 5400,
            'status' => 'confirmed',
            'start_otp' => '1234',
        ]);

        $newDeparture = now(config('app.timezone'))->addDays(5)->setTime(11, 30);

        // Customer requests route & date modification
        $modRes = $this->actingAs($customer)->postJson("/api/bookings/{$booking->booking_reference}/modification-request", [
            'pickup_location' => 'Kothrud Stand, Pune',
            'drop_location' => 'Calangute Beach, Goa',
            'departure_time' => $newDeparture->format('Y-m-d H:i'),
            'reason' => 'Flight rescheduled',
        ]);

        $modRes->assertStatus(201)->assertJson(['success' => true]);

        $this->assertDatabaseHas('booking_modifications', [
            'booking_id' => $booking->id,
            'changed_by' => $customer->id,
            'role' => 'customer',
            'field_changed' => 'departure_time',
            'status' => 'pending',
        ]);

        $pendingMod = BookingModification::where('booking_id', $booking->id)
            ->where('field_changed', 'pickup_location')
            ->firstOrFail();

        // Admin approves the pickup change
        $this->actingAs($admin)->postJson("/api/admin/bookings/{$booking->id}/modifications/{$pendingMod->id}/review", [
            'action' => 'approve',
            'admin_note' => 'Updated pickup point',
            'notify_customer' => true,
        ])->assertOk()->assertJsonPath('modification.status', 'approved');

        $booking->refresh();
        $this->assertSame('Kothrud Stand, Pune', $booking->pickup_location);

        // Admin direct edit WITHOUT email notification (notify_customer = false)
        $beforeSentCount = \App\Models\EmailLog::where('status', \App\Models\EmailLog::STATUS_SENT)->count();
        $this->actingAs($admin)->putJson("/api/admin/bookings/{$booking->id}", [
            'drop_location' => 'Baga Circle, Goa',
            'notify_customer' => false,
        ])->assertOk();

        $this->assertDatabaseHas('booking_modifications', [
            'booking_id' => $booking->id,
            'changed_by' => $admin->id,
            'role' => 'admin',
            'field_changed' => 'drop_location',
            'new_value' => 'Baga Circle, Goa',
            'status' => 'approved',
        ]);
        $this->assertSame(
            $beforeSentCount,
            \App\Models\EmailLog::where('status', \App\Models\EmailLog::STATUS_SENT)->count(),
            'No email should be sent when notify_customer is unchecked.'
        );

        // Admin direct edit WITH email notification (notify_customer = true)
        $this->actingAs($admin)->putJson("/api/admin/bookings/{$booking->id}", [
            'route_summary' => 'Pune → North Goa',
            'notify_customer' => true,
        ])->assertOk();

        $this->assertGreaterThan(
            $beforeSentCount,
            \App\Models\EmailLog::where('status', \App\Models\EmailLog::STATUS_SENT)->count(),
            'Email should be sent when notify_customer is checked.'
        );
        $this->assertGreaterThan(0, $customer->notifications()->count());
    }

    public function test_local_trip_multi_location_stops_quote_persistence_and_display(): void
    {
        $customer = User::create([
            'name' => 'Local Rider',
            'email' => 'local.rider@example.com',
            'phone' => '9822233445',
            'password' => bcrypt('Pass@1234'),
            'role' => 'customer',
        ]);

        // 1. Quote calculation with multiple local stops
        $quoteRes = $this->getJson('/api/routes/calculate?trip_type=local&from=Pune&to=Pune&local_package=8_80&fleet=sedan&local_stops[]=Shivajinagar,Pune&local_stops[]=Hinjewadi&local_stops[]=Koregaon+Park')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'quote' => [
                    'booking_type' => 'local',
                ],
            ]);

        $this->assertSame(['Shivajinagar,Pune', 'Hinjewadi', 'Koregaon Park'], $quoteRes->json('route.local_stops'));

        // 2. Booking creation persists local_stops
        $departure = now(config('app.timezone'))->addDays(2)->setTime(10, 0)->format('Y-m-d H:i');
        $bookRes = $this->actingAs($customer)->postJson('/api/bookings', [
            'service_type' => 'cab',
            'trip_type' => 'local',
            'from_city' => 'Pune',
            'to_city' => 'Pune Local',
            'pickup_location' => 'Shivajinagar',
            'drop_location' => 'Koregaon Park',
            'local_package' => '8_80',
            'local_stops' => ['Shivajinagar', 'FC Road', 'Viman Nagar', 'Koregaon Park'],
            'departure_time' => $departure,
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'customer_email' => $customer->email,
            'fleet_category' => 'sedan',
            'payment_mode' => 'cash',
        ])->assertOk()->assertJson(['success' => true]);

        $bookingId = $bookRes->json('booking.id');
        $booking = Booking::findOrFail($bookingId);
        $this->assertSame(['Shivajinagar', 'FC Road', 'Viman Nagar', 'Koregaon Park'], $booking->local_stops);

        $html = $this->actingAs($customer)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('Shivajinagar -&gt; FC Road -&gt; Viman Nagar -&gt; Koregaon Park', $html);
    }

    public function test_referral_program_settings_auto_coupon_reward_and_checkout_validation(): void
    {
        Mail::fake();

        $admin = User::where('role', 'admin')->firstOrFail();
        $driverModel = \App\Models\Driver::firstOrFail();
        $driver = User::where('role', 'driver')->firstOrFail();
        $driverModel->update(['phone' => $driver->phone]);

        // Admin configures referral program settings
        $this->actingAs($admin)->postJson('/api/admin/settings/referrals', [
            'referral_enabled' => true,
            'referral_qualifying_event' => 'trip_completed',
            'referral_coupon_type' => 'percentage',
            'referral_coupon_value' => 20,
            'referral_coupon_max_discount' => 600,
            'referral_coupon_min_spend' => 1500,
            'referral_coupon_expiry_days' => 45,
        ])->assertOk()->assertJsonPath('referral_settings.referral_coupon_type', 'percentage');

        $referrer = User::create([
            'name' => 'Referrer Alice',
            'email' => 'alice.ref@example.com',
            'phone' => '9811100001',
            'password' => bcrypt('Pass@1234'),
            'role' => 'customer',
        ]);
        $refCode = $referrer->ensureReferralCode();
        $this->assertNotEmpty($refCode);

        // Friend signs up with referral code
        $this->postJson('/register', [
            'name' => 'Friend Bob',
            'phone' => '9811100002',
            'email' => 'bob.friend@example.com',
            'password' => 'Pass@1234',
            'referral_code' => $refCode,
        ])->assertOk()->assertJson(['success' => true]);

        $referred = User::where('email', 'bob.friend@example.com')->firstOrFail();
        $this->assertSame($referrer->id, $referred->referred_by_user_id);

        $referral = Referral::where('referred_user_id', $referred->id)->firstOrFail();
        $this->assertSame('registered', $referral->status);

        // Referred user books a ride and completes it via driver
        $booking = Booking::create([
            'booking_reference' => 'ICW-REF-2001',
            'customer_user_id' => $referred->id,
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'route_summary' => 'Pune → Goa',
            'pickup_location' => 'Pune',
            'drop_location' => 'Goa',
            'departure_time' => now(config('app.timezone'))->addDay(),
            'customer_name' => $referred->name,
            'customer_phone' => $referred->phone,
            'customer_email' => $referred->email,
            'assigned_driver_id' => $driverModel->id,
            'base_fare' => 4000,
            'total_amount' => 4000,
            'status' => 'Started',
            'start_otp' => '5566',
        ]);

        $this->actingAs($driver)->postJson("/api/driver/trips/{$booking->id}/complete")
            ->assertOk()
            ->assertJson(['success' => true]);

        $referral->refresh();
        $this->assertSame('rewarded', $referral->status);
        $this->assertNotNull($referral->reward_coupon_id);

        $coupon = Coupon::findOrFail($referral->reward_coupon_id);
        $this->assertSame('percentage', $coupon->type);
        $this->assertEquals(20.0, (float) $coupon->value);
        $this->assertEquals(1500.0, (float) $coupon->min_spend);
        $this->assertEquals(600.0, (float) $coupon->max_discount);

        // Referrer validates & applies generated coupon at checkout
        $quote = $this->actingAs($referrer)
            ->getJson("/api/routes/calculate?from=Pune&to=Goa&trip_type=oneway&fleet=sedan&coupon={$coupon->code}")
            ->assertOk();

        $this->assertSame($coupon->code, $quote->json('quote.coupon.code'));
        $this->assertTrue((bool) $quote->json('quote.coupon.applied'));
        $this->assertGreaterThan(0, (float) $quote->json('quote.coupon.discount'));
    }

    public function test_past_departure_date_time_is_blocked_on_booking_and_modification(): void
    {
        $customer = User::create([
            'name' => 'Time Validator',
            'email' => 'time.validator@example.com',
            'phone' => '9876541230',
            'password' => bcrypt('Pass@1234'),
            'role' => 'customer',
        ]);

        $pastTime = Carbon::now(config('app.timezone'))->subHours(3)->format('Y-m-d H:i');

        $this->actingAs($customer)->postJson('/api/bookings', [
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'from_city' => 'Pune',
            'to_city' => 'Goa',
            'pickup_location' => 'Pune',
            'drop_location' => 'Goa',
            'departure_time' => $pastTime,
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'customer_email' => $customer->email,
            'fleet_category' => 'sedan',
            'payment_mode' => 'cash',
        ])->assertStatus(422)
          ->assertJsonValidationErrors(['departure_time']);

        $futureBooking = Booking::create([
            'booking_reference' => 'ICW-TIME-3001',
            'customer_user_id' => $customer->id,
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'route_summary' => 'Pune → Goa',
            'pickup_location' => 'Pune',
            'drop_location' => 'Goa',
            'departure_time' => now(config('app.timezone'))->addDays(2),
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'customer_email' => $customer->email,
            'base_fare' => 5400,
            'total_amount' => 5400,
            'status' => 'confirmed',
            'start_otp' => '4321',
        ]);

        $this->actingAs($customer)->postJson("/api/bookings/{$futureBooking->booking_reference}/modification-request", [
            'departure_time' => $pastTime,
        ])->assertStatus(422)
          ->assertJsonValidationErrors(['departure_time']);
    }

    public function test_dedicated_admin_booking_edit_page_requires_admin_role(): void
    {
        $customer = User::create([
            'name' => 'Non Admin',
            'email' => 'nonadmin.page@example.com',
            'phone' => '9898989898',
            'password' => bcrypt('Pass@1234'),
            'role' => 'customer',
        ]);

        $booking = Booking::create([
            'booking_reference' => 'ICW-AUTH-4001',
            'customer_user_id' => $customer->id,
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'route_summary' => 'Mumbai → Pune',
            'pickup_location' => 'Dadar, Mumbai',
            'drop_location' => 'Shivajinagar, Pune',
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'base_fare' => 2400,
            'total_amount' => 2400,
            'status' => 'Confirmed',
            'start_otp' => '9988',
        ]);

        $this->actingAs($customer)->get("/admin/bookings/{$booking->id}")
            ->assertStatus(403);
    }

    public function test_signup_retains_pre_signup_guest_bookings_and_multi_stop_draft_contracts(): void
    {
        // Guest creates a booking before registering an account
        $guestBooking = Booking::create([
            'booking_reference' => 'ICW-GUEST-5001',
            'customer_user_id' => null,
            'service_type' => 'cab',
            'trip_type' => 'local',
            'route_summary' => 'Kolkata Local (2 stops)',
            'pickup_location' => 'Salt Lake',
            'drop_location' => 'Park Street',
            'local_stops' => ['Salt Lake', 'Park Street'],
            'customer_name' => 'Guest To Member',
            'customer_phone' => '+91 98300 99887',
            'customer_email' => 'guest.member@example.com',
            'base_fare' => 2400,
            'total_amount' => 2400,
            'status' => 'confirmed',
            'start_otp' => '2233',
        ]);

        // User signs up using the same email/phone
        $this->postJson('/register', [
            'name' => 'Guest To Member',
            'phone' => '9830099887',
            'email' => 'guest.member@example.com',
            'password' => 'SecretPass@123',
        ])->assertOk()->assertJson(['success' => true]);

        $user = User::where('email', 'guest.member@example.com')->firstOrFail();
        $guestBooking->refresh();
        $this->assertSame($user->id, $guestBooking->customer_user_id);

        // New user sees retained pre-signup booking in My Trips & owns it
        $this->actingAs($user)->getJson('/api/customer/trips')
            ->assertOk()
            ->assertJsonFragment(['booking_reference' => 'ICW-GUEST-5001']);

        // Frontend retains multi-stop & local first stop draft state across handleFormRegister
        $js = file_get_contents(public_path('js/app.js')) ?: '';
        $this->assertStringContainsString("'rental-local-first-stop': snapshotInput('rental-local-first-stop')", $js);
        $this->assertStringContainsString('localStops:', $js);
        $this->assertStringContainsString('roundTripStops:', $js);
        $this->assertStringContainsString("window.renderTripStops('local')", $js);
    }

    public function test_customer_can_edit_booking_directly_before_confirmation_and_admin_can_edit_any_time(): void
    {
        Mail::fake();

        $admin = User::where('role', 'admin')->firstOrFail();
        $customer = User::create([
            'name' => 'PreConfirm Customer',
            'email' => 'preconfirm@example.com',
            'phone' => '9876512345',
            'password' => bcrypt('Pass@1234'),
            'role' => 'customer',
        ]);

        $requestedBooking = Booking::create([
            'booking_reference' => 'ICW-PRE-6001',
            'customer_user_id' => $customer->id,
            'service_type' => 'cab',
            'trip_type' => 'local',
            'route_summary' => 'Asansol Local (1 stop)',
            'pickup_location' => 'Asansol Area',
            'drop_location' => 'Asansol Landmark',
            'local_stops' => ['Uluberia'],
            'departure_time' => now(config('app.timezone'))->addDays(2)->setTime(14, 30),
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'customer_email' => $customer->email,
            'base_fare' => 2900,
            'total_amount' => 2900,
            'status' => 'Requested',
            'start_otp' => '0521',
        ]);

        // My Trips HTML exposes direct "Edit Booking" link to the main booking page (?tab=cabs&edit=...)
        $html = $this->actingAs($customer)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('?tab=cabs&amp;edit=ICW-PRE-6001', $html);
        $this->assertStringContainsString("startMainPageBookingEdit('ICW-PRE-6001', event)", $html);
        $this->assertStringContainsString('Edit Booking', $html);

        // Main booking page with ?edit=ICW-PRE-6001 activates #tab-cabs & renders the edit mode banner
        $mainEditHtml = $this->actingAs($customer)->get('/?edit=ICW-PRE-6001')->assertOk()->getContent();
        $this->assertStringContainsString('id="tab-cabs" class="tab-pane active"', $mainEditHtml);
        $this->assertStringContainsString('id="cab-editing-booking-banner"', $mainEditHtml);

        // Dedicated fallback booking edit route enforces ownership as well
        $otherCustomer = User::create([
            'name' => 'Other Rider',
            'email' => 'other.rider@example.com',
            'phone' => '9876599999',
            'password' => bcrypt('Pass@1234'),
            'role' => 'customer',
        ]);
        $this->actingAs($otherCustomer)->get('/bookings/ICW-PRE-6001/edit')->assertStatus(403);
        $this->actingAs($customer)->get('/bookings/ICW-PRE-6001/edit')->assertOk();

        // Customer edits stops & pickup directly before confirmation
        $this->actingAs($customer)->postJson('/api/bookings/ICW-PRE-6001/modification-request', [
            'pickup_location' => 'Asansol Station Gate',
            'local_stops' => ['Durgapur', 'Andal'],
        ])->assertOk()
          ->assertJsonPath('direct_applied', true);

        $requestedBooking->refresh();
        $this->assertSame('Asansol Station Gate', $requestedBooking->pickup_location);
        $this->assertSame(['Durgapur', 'Andal'], $requestedBooking->local_stops);

        // During Started trip, My Trips HTML links to the main booking page with Edit Trip & customer can submit updates
        $pastStartTime = now(config('app.timezone'))->subHours(2)->setSecond(0);
        $requestedBooking->forceFill([
            'status' => 'Started',
            'departure_time' => $pastStartTime,
        ])->save();

        $startedHtml = $this->actingAs($customer)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('?tab=cabs&amp;edit=ICW-PRE-6001', $startedHtml);
        $this->assertStringContainsString('Edit Trip', $startedHtml);
        // Modification history is shown via the "i" info button hover preview & popup dialog, not inline inside the card
        $this->assertStringNotContainsString('data-booking-mod-log=', $startedHtml);
        $this->assertStringContainsString('data-booking-mod-info="ICW-PRE-6001"', $startedHtml);
        $this->assertStringContainsString('id="customer-mod-history-dialog"', $startedHtml);
        $this->assertStringContainsString("openTripModificationHistoryDialog('ICW-PRE-6001'", $startedHtml);

        $startedModRes = $this->actingAs($customer)->postJson('/api/bookings/ICW-PRE-6001/modification-request', [
            'drop_location' => 'Raniganj Bypass Crossing',
            'departure_time' => $pastStartTime->format('Y-m-d H:i'),
            'reason' => 'Mid-trip drop extension',
        ]);
        $startedModRes->assertStatus(201)->assertJsonPath('direct_applied', false);

        $this->assertDatabaseHas('booking_modifications', [
            'booking_id' => $requestedBooking->id,
            'field_changed' => 'drop_location',
            'new_value' => 'Raniganj Bypass Crossing',
            'status' => 'pending',
        ]);

        // JS dynamic trip card renderer also routes Edit directly to main booking page & uses "i" popup for modification history
        $js = file_get_contents(public_path('js/app.js')) ?: '';
        $this->assertStringContainsString('function buildTripCardHtml(booking)', $js);
        $this->assertStringContainsString('/?tab=cabs&edit=${encodeURIComponent(ref)}', $js);
        $this->assertStringContainsString('window.startMainPageBookingEdit =', $js);
        $this->assertStringContainsString('window.submitMainPageBookingEdit =', $js);
        $this->assertStringContainsString('window.openTripModificationHistoryDialog =', $js);
        $this->assertStringContainsString('trip-mod-info-btn', $js);
        $this->assertStringNotContainsString('data-booking-mod-log=', $js);
        $this->assertStringNotContainsString('openRequestModificationModal', $js);

        $this->actingAs($admin)->putJson("/api/admin/bookings/{$requestedBooking->id}", [
            'route_summary' => 'Asansol -> Raniganj (Admin Override)',
            'local_stops' => ['Raniganj'],
            'notify_customer' => false,
        ])->assertOk();

        $requestedBooking->refresh();
        $this->assertSame('Asansol -> Raniganj (Admin Override)', $requestedBooking->route_summary);
        $this->assertSame(['Raniganj'], $requestedBooking->local_stops);

        // Once Completed, customer can no longer edit
        $requestedBooking->forceFill(['status' => 'Completed'])->save();
        $this->actingAs($customer)->postJson('/api/bookings/ICW-PRE-6001/modification-request', [
            'drop_location' => 'Should Be Blocked After Completion',
        ])->assertStatus(422);
    }
}
