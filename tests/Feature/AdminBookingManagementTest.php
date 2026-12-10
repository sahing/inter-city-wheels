<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Driver;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminBookingManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        // Admin endpoints now require an authenticated admin (role middleware).
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
    }

    public function test_admin_can_list_all_bookings(): void
    {
        $response = $this->getJson('/api/admin/bookings');
        $response->assertStatus(200);
        $response->assertJsonStructure([
            'success',
            'bookings' => [
                '*' => [
                    'id',
                    'booking_reference',
                    'customer_name',
                    'total_amount',
                    'status',
                    'start_otp',
                ],
            ],
        ]);
    }

    public function test_admin_can_manually_create_booking(): void
    {
        $payload = [
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'from_city' => 'Pune',
            'to_city' => 'Goa',
            'pickup_location' => 'Kothrud, Pune',
            'drop_location' => 'Calangute, Goa',
            'customer_name' => 'Dr. A. P. J. Abdul Kalam',
            'customer_phone' => '+91 98220 99999',
            'customer_email' => 'kalam@isro.org',
            'base_fare' => 6500,
            'toll_fare' => 480,
            'addon_fare' => 350,
            'discount_fare' => 500,
        ];

        $response = $this->postJson('/api/admin/bookings', $payload);
        $response->assertStatus(201);
        $response->assertJson([
            'success' => true,
            'booking' => [
                'customer_name' => 'Dr. A. P. J. Abdul Kalam',
                'service_type' => 'cab',
                'total_amount' => 6830,
            ],
        ]);

        $this->assertDatabaseHas('bookings', [
            'customer_name' => 'Dr. A. P. J. Abdul Kalam',
            'total_amount' => 6830,
        ]);
    }

    public function test_admin_can_show_and_update_booking(): void
    {
        $booking = Booking::first();
        $this->assertNotNull($booking);

        $showRes = $this->getJson("/api/admin/bookings/{$booking->id}");
        $showRes->assertStatus(200);
        $showRes->assertJson([
            'success' => true,
            'booking' => [
                'id' => $booking->id,
                'booking_reference' => $booking->booking_reference,
            ],
        ]);

        $updatePayload = [
            'customer_name' => 'Ratan Tata',
            'pickup_location' => 'Tata Motors Gate, Pune',
            'base_fare' => 5000,
            'toll_fare' => 400,
            'addon_fare' => 0,
            'discount_fare' => 0,
            'status' => 'Confirmed',
        ];

        $updateRes = $this->putJson("/api/admin/bookings/{$booking->id}", $updatePayload);
        $updateRes->assertStatus(200);
        $updateRes->assertJson([
            'success' => true,
            'booking' => [
                'customer_name' => 'Ratan Tata',
                'pickup_location' => 'Tata Motors Gate, Pune',
                'total_amount' => 5400,
            ],
        ]);

        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'customer_name' => 'Ratan Tata',
        ]);
    }

    public function test_admin_can_allot_driver_to_booking(): void
    {
        $booking = Booking::first();
        $driver = Driver::first();
        $this->assertNotNull($booking);
        $this->assertNotNull($driver);

        $response = $this->postJson("/api/admin/bookings/{$booking->id}/allot-driver", [
            'driver_id' => $driver->id,
            'status' => 'Driver Assigned',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'booking' => [
                'id' => $booking->id,
                'assigned_driver_id' => $driver->id,
                'status' => 'Driver Assigned',
            ],
        ]);

        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'assigned_driver_id' => $driver->id,
            'status' => 'Driver Assigned',
        ]);
    }

    public function test_admin_can_search_drivers_by_phone_vehicle_and_license_number(): void
    {
        $driver = Driver::firstOrFail();
        $driver->update(['driving_licence_number' => 'DL-SEARCH-456789']);
        $phoneDigits = preg_replace('/\D+/', '', $driver->phone);

        foreach ([
            $driver->name,
            substr($phoneDigits, -6),
            $driver->vehicle_plate,
            'SEARCH-456789',
            (string) $driver->id,
        ] as $search) {
            $response = $this->getJson('/api/admin/drivers/search?search='.urlencode($search));
            $response->assertOk()->assertJsonPath('success', true);
            $driverIds = collect($response->json('drivers'))->pluck('id')->all();
            $this->assertContains($driver->id, $driverIds, "Driver was not found for search term {$search}.");
        }
    }

    public function test_admin_can_generate_tax_invoice(): void
    {
        $booking = Booking::first();
        $this->assertNotNull($booking);

        $response = $this->getJson("/api/admin/bookings/{$booking->id}/invoice");
        $response->assertStatus(200);
        $response->assertJsonStructure([
            'success',
            'invoice' => [
                'invoice_number',
                'invoice_date',
                'company' => [
                    'name',
                    'gstin',
                    'hsn_sac',
                ],
                'customer' => [
                    'name',
                    'phone',
                    'pickup_location',
                    'drop_location',
                ],
                'charges' => [
                    'base_fare',
                    'toll_fare',
                    'taxable_amount',
                    'cgst',
                    'sgst',
                    'total_amount',
                ],
                'payment' => [
                    'status',
                    'transaction_ref',
                    'start_otp',
                ],
            ],
            'booking',
        ]);
    }

    public function test_admin_bookings_include_and_render_cab_type(): void
    {
        $createRes = $this->postJson('/api/admin/bookings', [
            'service_type' => 'cab',
            'cab_type' => 'innova',
            'trip_type' => 'oneway',
            'from_city' => 'Pune',
            'to_city' => 'Goa',
            'pickup_location' => 'Kothrud, Pune',
            'drop_location' => 'Calangute, Goa',
            'customer_name' => 'Cab Type Tester',
            'customer_phone' => '+91 98220 12345',
            'base_fare' => 7500,
        ]);

        $createRes->assertStatus(201);
        $createRes->assertJsonPath('booking.cab_type', 'INNOVA');
        $bookingId = $createRes->json('booking.id');

        $listRes = $this->getJson('/api/admin/bookings');
        $listRes->assertStatus(200);
        $found = collect($listRes->json('bookings'))->firstWhere('id', $bookingId);
        $this->assertNotNull($found);
        $this->assertSame('INNOVA', $found['cab_type']);

        $updateRes = $this->putJson("/api/admin/bookings/{$bookingId}", [
            'cab_type' => 'sedan',
        ]);
        $updateRes->assertStatus(200);
        $updateRes->assertJsonPath('booking.cab_type', 'SEDAN');

        $pageRes = $this->get('/');
        $pageRes->assertStatus(200);
        $pageRes->assertSee('SEDAN');
    }

    public function test_admin_dashboard_and_bookings_tables_render_pagination_bars(): void
    {
        $pageRes = $this->get('/');
        $bookings = Booking::all();
        $tripTypeCounts = ['all' => $bookings->count()];
        foreach (['oneway', 'roundtrip', 'local', 'airport'] as $tripType) {
            $tripTypeCounts[$tripType] = $bookings->filter(
                fn (Booking $booking) => strtolower($booking->trip_type ?? 'oneway') === $tripType
            )->count();
        }

        $pageRes->assertStatus(200)
            ->assertSee('id="admin-dashboard-fleet-tbody"', false)
            ->assertSee('id="pag-bar-dashboard-fleet"', false)
            ->assertSee('id="admin-recent-bookings-tbody"', false)
            ->assertSee('id="pag-bar-dashboard-bookings"', false)
            ->assertSee('id="admin-bookings-table-tbody"', false)
            ->assertSee('id="pag-bar-admin-bookings"', false)
            ->assertSee('id="allot-driver-search"', false)
            ->assertSee('id="admin-badge-bookings-count">'.$bookings->whereNull('assigned_driver_id')->count().'</span>', false);

        foreach ($tripTypeCounts as $tripType => $count) {
            $pageRes->assertSee('data-trip-type-count="'.$tripType.'">'.$count.'</span>', false);
        }
    }

    public function test_customer_sees_allotted_driver_contact_and_customer_and_driver_can_reach_support(): void
    {
        PlatformSetting::set('legal_contact_helpline', '+91 80011 22334');
        PlatformSetting::set('legal_contact_email', 'helpdesk@intercitywheels.test');

        $customer = User::where('role', 'customer')->firstOrFail();
        $otherCustomer = User::factory()->create([
            'role' => 'customer',
            'phone' => '+91 91111 00001',
        ]);
        $driver = Driver::firstOrFail();
        $driverUser = User::where('role', 'driver')->firstOrFail();

        // Customer creates a confirmed/pending booking (before driver allotment, Support is already reachable)
        $bookRes = $this->actingAs($customer)->postJson('/api/bookings', [
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'from_city' => 'Pune',
            'to_city' => 'Goa',
            'pickup_location' => 'Shivajinagar, Pune',
            'drop_location' => 'Panaji, Goa',
            'customer_name' => 'Asha Kulkarni',
            'customer_phone' => '+91 98888 12345',
            'fleet_category' => 'sedan',
            'payment_mode' => 'cash',
        ])->assertOk();

        $bookingId = (int) $bookRes->json('booking.id');
        $bookingRef = (string) $bookRes->json('booking.booking_reference');

        $beforeHtml = $this->actingAs($customer)->get('/')->getContent();
        $this->assertStringContainsString('tel:+918001122334', $beforeHtml);
        $this->assertStringContainsString('mailto:helpdesk@intercitywheels.test', $beforeHtml);
        $this->assertStringContainsString('Call Support', $beforeHtml);

        // Admin allots a driver (Driver Assigned / Confirmed stage)
        $admin = User::where('role', 'admin')->firstOrFail();
        $this->actingAs($admin)->postJson("/api/admin/bookings/{$bookingId}/allot-driver", [
            'driver_id' => $driver->id,
            'status' => 'Confirmed',
        ])->assertOk();

        // Concerned customer sees allotted driver name, plate, phone & Call Driver button in My Trips, API show & lookup
        $afterHtml = $this->actingAs($customer)->get('/')->getContent();
        $cleanDriverTel = preg_replace('/[^0-9+]/', '', (string) $driver->phone);
        $this->assertStringContainsString($driver->name, $afterHtml);
        $this->assertStringContainsString((string) $driver->phone, $afterHtml);
        $this->assertStringContainsString("tel:{$cleanDriverTel}", $afterHtml);
        $this->assertStringContainsString('Call Driver', $afterHtml);
        $this->assertStringContainsString('+91 98888 12345', $afterHtml);
        $this->assertStringContainsString('id="ticket-call-driver-btn"', $afterHtml);
        $this->assertStringContainsString('id="ticket-call-support-btn"', $afterHtml);

        $this->actingAs($customer)->getJson("/api/bookings/{$bookingRef}")
            ->assertOk()
            ->assertJsonPath('booking.driver.id', $driver->id)
            ->assertJsonPath('booking.driver.phone', $driver->phone);

        // Another unrelated customer cannot view this booking's details or driver phone
        $this->actingAs($otherCustomer)->getJson("/api/bookings/{$bookingRef}")
            ->assertStatus(403);
        $otherHtml = $this->actingAs($otherCustomer)->get('/')->getContent();
        $this->assertStringNotContainsString($bookingRef, $otherHtml);

        // Driver sees both Support contact (across driver console & header) and Confirmed customer contact
        $driverHtml = $this->actingAs($driverUser)->get('/')->getContent();
        $this->assertStringContainsString('tel:+918001122334', $driverHtml);
        $this->assertStringContainsString('mailto:helpdesk@intercitywheels.test', $driverHtml);
        $this->assertStringContainsString('Call Driver Support', $driverHtml);
        $this->assertStringContainsString('+91 98888 12345', $driverHtml);
        $this->assertStringContainsString('Asha Kulkarni', $driverHtml);
    }

    public function test_admin_can_upload_crop_and_compress_car_type_image_under_30kb(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();
        $customer = User::where('role', 'customer')->firstOrFail();

        // Modal renders file picker & interactive cropper controls
        $html = $this->actingAs($admin)->get('/')->getContent();
        $this->assertStringContainsString('id="admin-car-type-file-input"', $html);
        $this->assertStringContainsString('id="car-type-cropper-box"', $html);
        $this->assertStringContainsString('id="car-type-crop-canvas"', $html);
        $this->assertStringContainsString('id="car-type-crop-upload-btn"', $html);

        // Create a rich noisy 1200x800 PNG (> 30 KB raw) so server-side crop & compression must reduce it <= 30 KB
        $tmpPng = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cartype_'.uniqid().'.png';
        $im = imagecreatetruecolor(1200, 800);
        for ($y = 0; $y < 800; $y += 8) {
            for ($x = 0; $x < 1200; $x += 8) {
                $col = imagecolorallocate($im, ($x * 3) % 255, ($y * 5) % 255, (($x + $y) * 7) % 255);
                imagefilledrectangle($im, $x, $y, $x + 7, $y + 7, $col);
            }
        }
        imagepng($im, $tmpPng);
        imagedestroy($im);

        $uploadedFile = new \Illuminate\Http\UploadedFile(
            $tmpPng,
            'large-fleet-photo.png',
            'image/png',
            null,
            true
        );

        // Non-admin cannot upload
        $this->actingAs($customer)
            ->post('/api/admin/car-types/upload-image', ['image' => $uploadedFile], ['Accept' => 'application/json'])
            ->assertStatus(403);

        $uploadRes = $this->actingAs($admin)->post('/api/admin/car-types/upload-image', [
            'image' => $uploadedFile,
            'crop_x' => 100,
            'crop_y' => 80,
            'crop_w' => 960,
            'crop_h' => 600,
        ], ['Accept' => 'application/json']);

        @unlink($tmpPng);

        $uploadRes->assertOk()
            ->assertJsonPath('success', true);

        $imageUrl = (string) $uploadRes->json('image_url');
        $sizeBytes = (int) $uploadRes->json('size_bytes');
        $savedPath = public_path(ltrim($imageUrl, '/'));

        try {
            $this->assertStringStartsWith('/uploads/car-types/car-type-', $imageUrl);
            $this->assertFileExists($savedPath);
            $this->assertGreaterThan(0, $sizeBytes);
            $this->assertLessThanOrEqual(30720, $sizeBytes);
            $this->assertLessThanOrEqual(30720, filesize($savedPath));

            // Save a Car Type using the compressed image URL
            $storeRes = $this->actingAs($admin)->postJson('/api/admin/car-types', [
                'name' => 'EV Executive Sedan',
                'category_key' => 'ev_sedan',
                'badge' => 'Zero Emission',
                'models' => 'Tata Tigor EV, MG ZS EV',
                'seats' => '4 Seats',
                'luggage' => '2 Bags',
                'rate_per_km' => 15.5,
                'image_url' => $imageUrl,
            ]);

            $storeRes->assertStatus(201)
                ->assertJsonPath('car_type.image_url', $imageUrl);
        } finally {
            @unlink($savedPath);
        }
    }

    public function test_admin_can_view_customer_and_driver_profiles_from_bookings_table(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();
        $driver = Driver::firstOrFail();
        $booking = Booking::firstOrFail();
        $booking->forceFill([
            'assigned_driver_id' => $driver->id,
            'status' => 'Driver Assigned',
        ])->save();

        $html = $this->actingAs($admin)->get('/')->getContent();
        $this->assertStringContainsString("openAdminBookingCustomerProfile({$booking->id})", $html);
        $this->assertStringContainsString("openAdminDriverProfileModal({$driver->id})", $html);

        $this->actingAs($admin)->getJson("/api/admin/bookings/{$booking->id}/customer-profile")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user.phone', $booking->customer_phone)
            ->assertJsonStructure(['user' => ['id', 'name', 'phone', 'email', 'role'], 'bookings']);

        $this->actingAs($admin)->getJson("/api/admin/drivers/{$driver->id}/profile")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('driver.id', $driver->id)
            ->assertJsonPath('driver.vehicle_plate', $driver->vehicle_plate)
            ->assertJsonStructure(['user', 'driver', 'bookings']);

        // Booking details endpoint & modal include who booked, route/time, driver/allocation & payment attempts
        $this->actingAs($admin)->getJson("/api/admin/bookings/{$booking->id}")
            ->assertOk()
            ->assertJsonPath('booking.driver.id', $driver->id)
            ->assertJsonStructure([
                'booking' => [
                    'id',
                    'booking_reference',
                    'pickup_location',
                    'drop_location',
                    'customer',
                    'driver',
                    'upi_verifier',
                    'assigned_bid',
                    'payment_attempts',
                ],
            ]);

        $this->assertStringContainsString('id="view-booking-booked-by-meta"', $html);
        $this->assertStringContainsString('id="view-booking-allocation-meta"', $html);
        $this->assertStringContainsString('id="view-booking-created-at"', $html);
    }

    public function test_driver_and_customer_see_allocated_booking_and_contacts_even_with_formatted_phones_and_live_apis(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();

        // Driver account phone lacks country code/spaces while Driver profile has '+91 97654 32100'
        $driver = Driver::create([
            'name' => 'Vikram Joshi',
            'phone' => '+91 97654 32100',
            'vehicle_model' => 'Toyota Innova Hycross',
            'vehicle_plate' => 'MH 14 XY 9090',
            'fleet_category' => 'suv',
            'rating' => 4.9,
            'wallet_balance' => 5000,
            'is_verified' => true,
            'is_online' => true,
        ]);
        $driverUser = User::factory()->create([
            'role' => 'driver',
            'name' => 'Vikram Joshi',
            'phone' => '9765432100',
        ]);

        // Customer account phone lacks country code/spaces while Admin-created booking has '+91 91234 56789'
        $customerUser = User::factory()->create([
            'role' => 'customer',
            'name' => 'Meera Deshmukh',
            'phone' => '9123456789',
        ]);

        $createRes = $this->actingAs($admin)->postJson('/api/admin/bookings', [
            'service_type' => 'cab',
            'cab_type' => 'suv',
            'trip_type' => 'oneway',
            'from_city' => 'Pune',
            'to_city' => 'Mumbai',
            'pickup_location' => 'Viman Nagar, Pune',
            'drop_location' => 'Bandra, Mumbai',
            'customer_name' => 'Meera Deshmukh',
            'customer_phone' => '+91 91234 56789',
            'base_fare' => 3500,
        ])->assertStatus(201);

        $bookingId = (int) $createRes->json('booking.id');
        $ref = (string) $createRes->json('booking.booking_reference');

        // Admin allots driver
        $this->actingAs($admin)->postJson("/api/admin/bookings/{$bookingId}/allot-driver", [
            'driver_id' => $driver->id,
            'status' => 'Driver Assigned',
        ])->assertOk();

        // Driver sees the allotted trip and customer details in BOTH HTML & live API
        $driverHtml = $this->actingAs($driverUser)->get('/')->getContent();
        $this->assertStringContainsString($ref, $driverHtml);
        $this->assertStringContainsString('Meera Deshmukh', $driverHtml);
        $this->assertStringContainsString('+91 91234 56789', $driverHtml);
        $this->assertStringContainsString('Viman Nagar, Pune', $driverHtml);

        $this->actingAs($driverUser)->getJson('/api/driver/trips')
            ->assertOk()
            ->assertJsonPath('driver_id', $driver->id)
            ->assertJsonPath('trips.0.booking_reference', $ref)
            ->assertJsonPath('trips.0.customer_name', 'Meera Deshmukh')
            ->assertJsonPath('trips.0.customer_phone', '+91 91234 56789');

        // Customer sees the allotted driver contact in BOTH HTML & live API
        $customerHtml = $this->actingAs($customerUser)->get('/')->getContent();
        $this->assertStringContainsString($ref, $customerHtml);
        $this->assertStringContainsString('Vikram Joshi', $customerHtml);
        $this->assertStringContainsString('+91 97654 32100', $customerHtml);

        $this->actingAs($customerUser)->getJson('/api/customer/trips')
            ->assertOk()
            ->assertJsonPath('bookings.0.booking_reference', $ref)
            ->assertJsonPath('bookings.0.driver.name', 'Vikram Joshi')
            ->assertJsonPath('bookings.0.driver.phone', '+91 97654 32100');
    }

    public function test_admin_edit_booking_modal_includes_all_workflow_statuses_and_selects_current_status(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();

        $booking = Booking::create([
            'booking_reference' => 'ICW-472443',
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'route_summary' => 'Kolkata → Murshidabad',
            'pickup_location' => 'Salt Lake Sector V',
            'drop_location' => 'Berhampore Central',
            'customer_name' => 'Sourav Ganguly',
            'customer_phone' => '+91 98300 55443',
            'base_fare' => 3100,
            'total_amount' => 3100,
            'status' => 'Requested',
            'start_otp' => '4724',
        ]);

        $html = $this->actingAs($admin)->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('id="admin-edit-booking-modal"', $html);
        $this->assertStringContainsString("/admin/bookings/{$booking->id}", $html);

        $editPageHtml = $this->actingAs($admin)->get("/admin/bookings/{$booking->id}")->assertOk()->getContent();
        $this->assertStringContainsString('id="dedicated-edit-booking-form"', $editPageHtml);
        $this->assertStringContainsString('id="edit-status"', $editPageHtml);
        $this->assertStringContainsString('id="edit-notify-customer"', $editPageHtml);
        $this->assertStringContainsString('Send email notification to customer', $editPageHtml);
        $this->assertStringContainsString('<option value="Requested" selected>', $editPageHtml);
        $this->assertStringContainsString('<option value="Bidding"', $editPageHtml);
        $this->assertStringContainsString('<option value="Confirmed"', $editPageHtml);
        $this->assertStringContainsString('<option value="Driver Assigned"', $editPageHtml);
        $this->assertStringContainsString('<option value="Started"', $editPageHtml);
        $this->assertStringContainsString('<option value="Completed"', $editPageHtml);
        $this->assertStringContainsString('<option value="Cancelled"', $editPageHtml);

        $js = file_get_contents(public_path('js/app.js')) ?: '';
        $this->assertStringContainsString('/admin/bookings/', $js);

        // Edit endpoint correctly handles Requested status
        $showRes = $this->actingAs($admin)->getJson("/api/admin/bookings/{$booking->id}")
            ->assertOk()
            ->assertJsonPath('booking.status', 'Requested');

        $updateRes = $this->actingAs($admin)->putJson("/api/admin/bookings/{$booking->id}", [
            'status' => 'Requested',
            'pickup_location' => 'Salt Lake Sector V Gate 2',
        ])->assertOk()->assertJsonPath('booking.status', 'Requested');

        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'Requested',
            'pickup_location' => 'Salt Lake Sector V Gate 2',
        ]);
    }

    public function test_admin_prominently_sees_selected_pickup_time_and_updates_never_auto_change_it(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();
        $driver = Driver::firstOrFail();
        $otherDriver = Driver::create([
            'name' => 'Rajesh Verma',
            'phone' => '+91 98220 77889',
            'vehicle_model' => 'Toyota Etios',
            'vehicle_plate' => 'MH 12 ZZ 4321',
            'fleet_category' => 'sedan',
            'rating' => 4.85,
            'wallet_balance' => 1500,
            'is_verified' => true,
            'is_online' => true,
        ]);

        $tz = (string) config('app.timezone', 'UTC');
        $selectedDeparture = now($tz)->addDays(4)->setTime(10, 30, 0);
        $expectedDepartureSql = $selectedDeparture->format('Y-m-d H:i:s');
        $expectedPickupLabel = $selectedDeparture->format('d M Y, h:i A');

        // 1. Admin creates a manual booking with an explicit pickup date/time
        $createRes = $this->actingAs($admin)->postJson('/api/admin/bookings', [
            'service_type' => 'cab',
            'cab_type' => 'sedan',
            'trip_type' => 'oneway',
            'from_city' => 'Pune',
            'to_city' => 'Mumbai',
            'pickup_location' => 'Kothrud Stand, Pune',
            'drop_location' => 'Dadar TT, Mumbai',
            'departure_time' => $selectedDeparture->format('Y-m-d\TH:i'),
            'customer_name' => 'Schedule Guard Tester',
            'customer_phone' => '+91 98111 22334',
            'base_fare' => 3000,
            'status' => 'Requested',
        ])->assertStatus(201);

        $bookingId = (int) $createRes->json('booking.id');
        $booking = Booking::findOrFail($bookingId);
        $originalCreatedAt = $booking->created_at?->format('Y-m-d H:i:s');
        $this->assertSame($expectedDepartureSql, $booking->departure_time?->format('Y-m-d H:i:s'));

        // 2. Admin page renders the selected pickup time prominently in table and modals
        $html = $this->actingAs($admin)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('REF &amp; PICKUP TIME', $html);
        $this->assertStringContainsString('admin-pickup-time-pill', $html);
        $this->assertStringContainsString($expectedPickupLabel, $html);
        $this->assertStringContainsString('id="allot-info-pickup-time"', $html);
        $this->assertStringContainsString('id="view-booking-pickup-banner"', $html);
        $this->assertStringContainsString('id="add-departure-time"', $html);
        $this->assertStringContainsString('window.ICW_APP_TIMEZONE', $html);

        // 3. Allotting a driver (and changing driver) must NOT modify departure_time or created_at
        $this->actingAs($admin)->postJson("/api/admin/bookings/{$bookingId}/allot-driver", [
            'driver_id' => $driver->id,
            'status' => 'Driver Assigned',
        ])->assertOk();

        $booking->refresh();
        $this->assertSame($expectedDepartureSql, $booking->departure_time?->format('Y-m-d H:i:s'));
        $this->assertSame($originalCreatedAt, $booking->created_at?->format('Y-m-d H:i:s'));

        // 4. Re-allotting another driver must NOT modify departure_time or created_at
        $this->actingAs($admin)->postJson("/api/admin/bookings/{$bookingId}/allot-driver", [
            'driver_id' => $otherDriver->id,
            'status' => 'Driver Assigned',
        ])->assertOk();

        $booking->refresh();
        $this->assertSame($expectedDepartureSql, $booking->departure_time?->format('Y-m-d H:i:s'));
        $this->assertSame($originalCreatedAt, $booking->created_at?->format('Y-m-d H:i:s'));

        // 5. General admin booking updates (even with empty departure_time without clear flag) must NOT clear or alter departure_time
        $this->actingAs($admin)->putJson("/api/admin/bookings/{$bookingId}", [
            'customer_name' => 'Schedule Guard Tester Updated',
            'departure_time' => '',
            'status' => 'Driver Assigned',
        ])->assertOk();

        $booking->refresh();
        $this->assertSame('Schedule Guard Tester Updated', $booking->customer_name);
        $this->assertSame($expectedDepartureSql, $booking->departure_time?->format('Y-m-d H:i:s'));
        $this->assertSame($originalCreatedAt, $booking->created_at?->format('Y-m-d H:i:s'));

        // 6. Payment verification must NOT modify departure_time or created_at
        $this->actingAs($admin)->postJson("/api/admin/bookings/{$bookingId}/verify-payment", [
            'action' => 'confirm_utr',
            'upi_utr' => 'UTR99887766',
        ])->assertOk();

        $booking->refresh();
        $this->assertSame($expectedDepartureSql, $booking->departure_time?->format('Y-m-d H:i:s'));
        $this->assertSame($originalCreatedAt, $booking->created_at?->format('Y-m-d H:i:s'));

        // 7. Explicit admin update of departure_time works as expected
        $explicitNewDeparture = now($tz)->addDays(6)->setTime(15, 45, 0);
        $this->actingAs($admin)->putJson("/api/admin/bookings/{$bookingId}", [
            'departure_time' => $explicitNewDeparture->format('Y-m-d\TH:i'),
        ])->assertOk();

        $booking->refresh();
        $this->assertSame($explicitNewDeparture->format('Y-m-d H:i:s'), $booking->departure_time?->format('Y-m-d H:i:s'));
    }
}
