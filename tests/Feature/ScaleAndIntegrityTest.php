<?php

namespace Tests\Feature;

use App\Models\BiddingSession;
use App\Models\Booking;
use App\Models\BookingModification;
use App\Models\Driver;
use App\Models\DriverVehicle;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ScaleAndIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private string $sharedPasswordHash;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->seed(DatabaseSeeder::class);
        $this->sharedPasswordHash = Hash::make('ScalePass@123');
    }

    /**
     * Seed 1,000 customers, 50 drivers (with driver profiles & vehicles),
     * 10 admins, and 100 multi-status bookings in bulk.
     *
     * @return array{customers: list<int>, drivers: list<int>, driverUsers: list<int>, admins: list<int>}
     */
    private function seedScalePopulation(): array
    {
        $now = now()->toDateTimeString();

        // Remove baseline seeded role users to verify exact scale counts cleanly, or count total >= targets
        $customerRows = [];
        for ($i = 1; $i <= 1000; $i++) {
            $customerRows[] = [
                'name' => "Scale Customer {$i}",
                'email' => "scale.cust.{$i}@example.com",
                'phone' => sprintf('91000%05d', $i),
                'password' => $this->sharedPasswordHash,
                'role' => 'customer',
                'email_verified_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($customerRows, 250) as $chunk) {
            DB::table('users')->insert($chunk);
        }

        $driverUserRows = [];
        $driverRows = [];
        for ($d = 1; $d <= 50; $d++) {
            $phone = sprintf('92000%05d', $d);
            $plate = sprintf('WB 01 SC %04d', $d);
            $driverUserRows[] = [
                'name' => "Scale Driver {$d}",
                'email' => "scale.driver.{$d}@example.com",
                'phone' => $phone,
                'password' => $this->sharedPasswordHash,
                'role' => 'driver',
                'email_verified_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $driverRows[] = [
                'name' => "Scale Driver {$d}",
                'phone' => $phone,
                'vehicle_model' => $d % 2 === 0 ? 'Toyota Innova Crysta' : 'Maruti Suzuki Dzire',
                'vehicle_plate' => $plate,
                'fleet_category' => $d % 2 === 0 ? 'suv' : 'sedan',
                'rating' => 4.85,
                'trips_count' => $d,
                'wallet_balance' => 1500.00,
                'is_verified' => true,
                'is_online' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('users')->insert($driverUserRows);
        DB::table('drivers')->insert($driverRows);

        $driverIds = Driver::where('phone', 'like', '92000%')->orderBy('id')->pluck('id')->all();
        $driverUserIds = User::where('email', 'like', 'scale.driver.%')->orderBy('id')->pluck('id')->all();

        $vehicleRows = [];
        foreach ($driverIds as $idx => $driverId) {
            $num = $idx + 1;
            $vehicleRows[] = [
                'driver_id' => $driverId,
                'user_id' => $driverUserIds[$idx] ?? null,
                'driver_name' => "Scale Driver {$num}",
                'driver_phone' => sprintf('92000%05d', $num),
                'vehicle_model' => $num % 2 === 0 ? 'Toyota Innova Crysta' : 'Maruti Suzuki Dzire',
                'vehicle_plate' => sprintf('WB 01 SC %04d', $num),
                'fleet_category' => $num % 2 === 0 ? 'suv' : 'sedan',
                'seating_capacity' => $num % 2 === 0 ? 6 : 4,
                'berth_capacity' => 0,
                'fuel_type' => 'Diesel',
                'model_year' => '2024',
                'status' => 'Approved',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('driver_vehicles')->insert($vehicleRows);

        $adminRows = [];
        for ($a = 1; $a <= 10; $a++) {
            $adminRows[] = [
                'name' => "Scale Admin {$a}",
                'email' => "scale.admin.{$a}@example.com",
                'phone' => sprintf('93000%05d', $a),
                'password' => $this->sharedPasswordHash,
                'role' => 'admin',
                'email_verified_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('users')->insert($adminRows);

        $customerIds = User::where('email', 'like', 'scale.cust.%')->orderBy('id')->pluck('id')->all();
        $adminIds = User::where('email', 'like', 'scale.admin.%')->orderBy('id')->pluck('id')->all();

        // Seed 100 multi-status bookings across the 1,000 customers & 50 drivers
        $statuses = ['Requested', 'Bidding', 'Confirmed', 'Driver Assigned', 'Started', 'Completed', 'Cancelled'];
        $bookingRows = [];
        for ($b = 1; $b <= 100; $b++) {
            $st = $statuses[($b - 1) % count($statuses)];
            $custId = $customerIds[($b * 7) % count($customerIds)];
            $drvId = in_array($st, ['Driver Assigned', 'Started', 'Completed'], true)
                ? $driverIds[$b % count($driverIds)]
                : null;
            $bookingRows[] = [
                'booking_reference' => sprintf('ICW-SCL-%04d', $b),
                'customer_user_id' => $custId,
                'service_type' => 'cab',
                'trip_type' => 'oneway',
                'route_summary' => 'Pune → Mumbai',
                'pickup_location' => "Pickup Point {$b}, Pune",
                'drop_location' => "Drop Point {$b}, Mumbai",
                'departure_time' => now()->addDays(2)->toDateTimeString(),
                'customer_name' => "Scale Customer {$b}",
                'customer_phone' => sprintf('91000%05d', (($b * 7) % 1000) + 1),
                'customer_email' => sprintf('scale.cust.%d@example.com', (($b * 7) % 1000) + 1),
                'assigned_driver_id' => $drvId,
                'base_fare' => 2400,
                'toll_fare' => 200,
                'addon_fare' => 0,
                'discount_fare' => 0,
                'total_amount' => 2600,
                'status' => $st,
                'start_otp' => sprintf('%04d', 1000 + $b),
                'payment_status' => 'paid',
                'payment_mode' => 'full_upi',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('bookings')->insert($bookingRows);

        return [
            'customers' => $customerIds,
            'drivers' => $driverIds,
            'driverUsers' => $driverUserIds,
            'admins' => $adminIds,
        ];
    }

    public function test_site_integrity_and_end_to_end_processes_with_1000_customers_50_drivers_and_10_admins(): void
    {
        $pop = $this->seedScalePopulation();

        // 1. Verify exact scale population counts
        $this->assertGreaterThanOrEqual(1000, User::where('role', 'customer')->count());
        $this->assertGreaterThanOrEqual(50, Driver::count());
        $this->assertGreaterThanOrEqual(50, User::where('role', 'driver')->count());
        $this->assertGreaterThanOrEqual(50, DriverVehicle::where('status', 'Approved')->count());
        $this->assertGreaterThanOrEqual(10, User::where('role', 'admin')->count());
        $this->assertCount(1000, $pop['customers']);
        $this->assertCount(50, $pop['drivers']);
        $this->assertCount(10, $pop['admins']);

        $customerA = User::findOrFail($pop['customers'][499]); // #500
        $customerB = User::findOrFail($pop['customers'][500]); // #501
        $customerLast = User::findOrFail($pop['customers'][999]); // #1000
        $driverUser10 = User::findOrFail($pop['driverUsers'][9]); // #10
        $driverUser25 = User::findOrFail($pop['driverUsers'][24]); // #25
        $driver25 = Driver::findOrFail($pop['drivers'][24]);
        $admin1 = User::findOrFail($pop['admins'][0]);
        $admin7 = User::findOrFail($pop['admins'][6]);
        $admin10 = User::findOrFail($pop['admins'][9]);

        // 2. Portal rendering across Guest, Customer, Driver, and Admin at 1000/50/10 scale
        $this->get('/')->assertOk()->assertSee('SERVICES ACROSS 2000+ CITIES');
        $this->get('/login')->assertOk();
        $this->get('/driver')->assertOk();
        $this->get('/admin')->assertOk();

        $this->actingAs($customerLast)->get('/')->assertOk();
        $this->actingAs($driverUser10)->get('/')->assertOk();
        $this->actingAs($admin10)->get('/?tab=admin')->assertOk()->assertSee('admin-bookings-table-tbody');

        // 3. Customer route calculation & booking creation
        $this->getJson('/api/routes/calculate?from=Pune&to=Goa&trip_type=oneway&fleet=suv')
            ->assertOk()
            ->assertJson(['success' => true]);

        $departure = now(config('app.timezone'))->addDays(3)->setTime(10, 30)->format('Y-m-d H:i');
        $createRes = $this->actingAs($customerA)->postJson('/api/bookings', [
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'from_city' => 'Pune',
            'to_city' => 'Goa',
            'pickup_location' => 'Shivajinagar Gate 1, Pune',
            'drop_location' => 'Panjim Bus Terminal, Goa',
            'departure_time' => $departure,
            'customer_name' => $customerA->name,
            'customer_phone' => $customerA->phone,
            'customer_email' => $customerA->email,
            'fleet_category' => 'suv',
            'payment_mode' => 'cash',
        ])->assertOk()->assertJson(['success' => true]);

        $bookingId = (int) $createRes->json('booking.id');
        $ref = (string) $createRes->json('booking.booking_reference');
        $booking = Booking::findOrFail($bookingId);
        $this->assertSame('Requested', $booking->status);
        $this->assertNotEmpty($booking->start_otp);

        // 4. Customer main booking page edit & direct pre-confirmation modification
        $this->actingAs($customerA)->get("/?edit={$ref}")
            ->assertOk()
            ->assertSee('id="tab-cabs" class="tab-pane active"', false)
            ->assertSee('id="cab-editing-booking-banner"', false);

        $this->actingAs($customerA)->postJson("/api/bookings/{$ref}/modification-request", [
            'pickup_location' => 'Kothrud Depot, Pune',
            'drop_location' => 'Calangute Circle, Goa',
            'reason' => 'Updated pickup point',
        ])->assertOk()->assertJsonPath('direct_applied', true);

        $booking->refresh();
        $this->assertSame('Kothrud Depot, Pune', $booking->pickup_location);
        $this->assertSame('Calangute Circle, Goa', $booking->drop_location);

        // Customer B (another of the 1,000 customers) cannot view, edit, or submit UTR on Customer A's booking
        $this->actingAs($customerB)->getJson("/api/bookings/{$ref}")->assertStatus(403);
        $this->actingAs($customerB)->postJson("/api/bookings/{$ref}/modification-request", [
            'drop_location' => 'Unauthorized Change',
        ])->assertStatus(403);
        $this->actingAs($customerB)->postJson("/api/bookings/{$ref}/upi-utr", [
            'collection_choice' => 'utr',
            'upi_utr' => '123456789012',
        ])->assertStatus(403);

        // My Trips uses "i" button popup instead of inline modification log
        $myTripsHtml = $this->actingAs($customerA)->get('/?tab=my-bookings')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-booking-mod-log=', $myTripsHtml);
        $this->assertStringContainsString("data-booking-mod-info=\"{$ref}\"", $myTripsHtml);
        $this->assertStringContainsString('id="customer-mod-history-dialog"', $myTripsHtml);

        // 5. Admin opens bidding, drivers bid, masked feed protects PII, driver allotted, OTP start, mid-trip edit, completion
        $bidOpenRes = $this->actingAs($admin7)->postJson("/api/admin/bookings/{$booking->id}/bidding", [
            'admin_fee_pct' => 15,
        ])->assertStatus(201)->assertJson(['success' => true]);

        $token = (string) $bidOpenRes->json('session.token');
        $maxDriverPrice = (float) $bidOpenRes->json('session.max_driver_price');
        $this->assertNotEmpty($token);
        $this->assertGreaterThan(500, $maxDriverPrice);

        // Public masked auction feed must NOT expose customer PII
        $maskedRes = $this->getJson("/api/bidding/{$token}")->assertOk();
        $maskedJson = json_encode($maskedRes->json()) ?: '';
        $this->assertStringNotContainsString($customerA->phone, $maskedJson);
        $this->assertStringNotContainsString($customerA->email, $maskedJson);
        $this->assertStringNotContainsString('Kothrud Depot, Pune', $maskedJson);

        // Drivers #10 and #25 submit competitive bids
        $this->actingAs($driverUser10)->postJson("/api/bidding/{$token}/bids", [
            'amount' => max(100, floor($maxDriverPrice - 100)),
            'agreed_terms' => true,
        ])->assertOk();

        $this->actingAs($driverUser25)->postJson("/api/bidding/{$token}/bids", [
            'amount' => max(50, floor($maxDriverPrice - 200)),
            'agreed_terms' => true,
        ])->assertOk();

        // Admin #1 allots Driver #25 to the booking
        $this->actingAs($admin1)->postJson("/api/admin/bookings/{$booking->id}/allot-driver", [
            'driver_id' => $driver25->id,
        ])->assertOk();

        $booking->refresh();
        $this->assertSame('Driver Assigned', $booking->status);
        $this->assertSame($driver25->id, $booking->assigned_driver_id);

        // Non-assigned Driver #10 cannot start Driver #25's trip
        $this->actingAs($driverUser10)->postJson("/api/driver/trips/{$booking->id}/verify-otp", [
            'otp' => $booking->start_otp,
        ])->assertStatus(403);

        // Assigned Driver #25 fails wrong OTP, then succeeds with correct OTP
        $this->actingAs($driverUser25)->postJson("/api/driver/trips/{$booking->id}/verify-otp", [
            'otp' => '0000',
        ])->assertStatus(422);

        $this->actingAs($driverUser25)->postJson("/api/driver/trips/{$booking->id}/verify-otp", [
            'otp' => $booking->start_otp,
        ])->assertOk()->assertJsonPath('booking.status', 'Started');

        // During Started trip, Customer #500 requests drop change -> pending -> Admin #10 approves
        $midTripMod = $this->actingAs($customerA)->postJson("/api/bookings/{$ref}/modification-request", [
            'drop_location' => 'Baga Beach, North Goa',
            'reason' => 'Hotel changed during trip',
        ])->assertStatus(201)->assertJsonPath('direct_applied', false);

        $pendingMod = BookingModification::where('booking_id', $booking->id)
            ->where('status', 'pending')
            ->latest('id')
            ->firstOrFail();

        $this->actingAs($admin10)->postJson("/api/admin/bookings/{$booking->id}/modifications/{$pendingMod->id}/review", [
            'action' => 'approve',
            'admin_note' => 'Approved mid-trip drop change',
            'notify_customer' => false,
        ])->assertOk()->assertJsonPath('modification.status', 'approved');

        $booking->refresh();
        $this->assertSame('Baga Beach, North Goa', $booking->drop_location);

        // Driver #25 completes the trip
        $this->actingAs($driverUser25)->postJson("/api/driver/trips/{$booking->id}/complete")
            ->assertOk()
            ->assertJsonPath('booking.status', 'Completed');

        // Customer cannot modify after completion
        $this->actingAs($customerA)->postJson("/api/bookings/{$ref}/modification-request", [
            'drop_location' => 'Blocked After Complete',
        ])->assertStatus(422);

        // 6. RBAC & Multi-Admin Directory Integrity under 1000/50/10 scale
        $this->actingAs($customerLast)->get("/admin/bookings/{$booking->id}")->assertStatus(403);
        $this->actingAs($driverUser25)->getJson('/api/admin/bookings')->assertStatus(403);
        $this->actingAs($customerLast)->getJson('/api/admin/users')->assertStatus(403);

        $adminUsersRes = $this->actingAs($admin10)->getJson('/api/admin/users')->assertOk();
        $this->assertNotEmpty($adminUsersRes->json());

        $adminBookingsRes = $this->actingAs($admin1)->getJson('/api/admin/bookings')->assertOk();
        $this->assertGreaterThanOrEqual(100, count($adminBookingsRes->json('bookings') ?? $adminBookingsRes->json('data') ?? []));

        // Customer #1000 only sees their own trips (zero leakage of Customer #500's booking)
        $custLastTrips = $this->actingAs($customerLast)->getJson('/api/customer/trips')->assertOk();
        $custLastRefs = collect($custLastTrips->json('bookings') ?? [])->pluck('booking_reference')->all();
        $this->assertNotContains($ref, $custLastRefs);
    }
}
