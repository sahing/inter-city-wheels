<?php

namespace Tests\Feature;

use App\Models\BerthRoute;
use App\Models\Driver;
use App\Models\DriverVehicle;
use App\Models\SeatLayout;
use App\Models\ServiceLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class AdminFleetAndBerthManagementTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;

    protected User $driverUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->adminUser = User::where('role', 'admin')->first();
        $this->driverUser = User::where('role', 'driver')->first();
    }

    public function test_admin_can_manage_service_locations(): void
    {
        // 1. List locations
        $res = $this->actingAs($this->adminUser)->getJson('/api/admin/locations');
        $res->assertStatus(200);
        $res->assertJsonStructure(['success', 'locations']);

        // 2. Create location
        $createRes = $this->actingAs($this->adminUser)->postJson('/api/admin/locations', [
            'name' => 'Ahmedabad',
            'state' => 'Gujarat',
            'latitude' => 23.0225,
            'longitude' => 72.5714,
            'airport_code' => 'AMD',
            'has_airport_service' => true,
            'is_active' => true,
        ]);
        $createRes->assertStatus(200);
        $createRes->assertJson(['success' => true]);

        $this->assertDatabaseHas('service_locations', [
            'name' => 'Ahmedabad',
            'airport_code' => 'AMD',
            'is_active' => true,
        ]);

        $loc = ServiceLocation::where('name', 'Ahmedabad')->first();

        // 3. Update location
        $updateRes = $this->actingAs($this->adminUser)->putJson("/api/admin/locations/{$loc->id}", [
            'name' => 'Ahmedabad Central',
            'state' => 'Gujarat',
            'latitude' => 23.0300,
            'longitude' => 72.5800,
            'airport_code' => 'AMD',
            'has_airport_service' => true,
            'is_active' => true,
        ]);
        $updateRes->assertStatus(200);
        $this->assertDatabaseHas('service_locations', ['name' => 'Ahmedabad Central']);

        // 4. Toggle status
        $toggleRes = $this->actingAs($this->adminUser)->postJson("/api/admin/locations/{$loc->id}/toggle");
        $toggleRes->assertStatus(200);
        $loc->refresh();
        $this->assertFalse($loc->is_active);

        // 5. Delete location
        $delRes = $this->actingAs($this->adminUser)->deleteJson("/api/admin/locations/{$loc->id}");
        $delRes->assertStatus(200);
        $this->assertDatabaseMissing('service_locations', ['id' => $loc->id]);
    }

    public function test_admin_can_manage_berth_routes(): void
    {
        // 1. List berth routes
        $res = $this->actingAs($this->adminUser)->getJson('/api/admin/berth-routes');
        $res->assertStatus(200);
        $res->assertJsonStructure(['success', 'routes']);

        // 2. Create berth route
        $createRes = $this->actingAs($this->adminUser)->postJson('/api/admin/berth-routes', [
            'from_city' => 'Pune',
            'to_city' => 'Surat',
            'operator_name' => 'Gujarat Travels Sleeper',
            'coach_code' => 'GT-4401',
            'vehicle_type' => 'BharatBenz Luxury AC Berth',
            'departure_time' => '10:15 PM',
            'arrival_time' => '05:30 AM',
            'base_price' => 750,
            'total_berths' => 32,
            'is_active' => true,
        ]);
        $createRes->assertStatus(200);
        $this->assertDatabaseHas('berth_routes', [
            'coach_code' => 'GT-4401',
            'from_city' => 'Pune',
            'to_city' => 'Surat',
        ]);

        $route = BerthRoute::where('coach_code', 'GT-4401')->first();

        // 3. Update berth route
        $updateRes = $this->actingAs($this->adminUser)->putJson("/api/admin/berth-routes/{$route->id}", [
            'from_city' => 'Pune',
            'to_city' => 'Surat',
            'operator_name' => 'Gujarat Travels Royal Sleeper',
            'coach_code' => 'GT-4401',
            'vehicle_type' => 'BharatBenz Luxury AC Berth',
            'departure_time' => '10:30 PM',
            'arrival_time' => '05:45 AM',
            'base_price' => 800,
            'total_berths' => 32,
            'is_active' => true,
        ]);
        $updateRes->assertStatus(200);
        $this->assertDatabaseHas('berth_routes', ['base_price' => 800]);

        // 4. Toggle status
        $toggleRes = $this->actingAs($this->adminUser)->postJson("/api/admin/berth-routes/{$route->id}/toggle");
        $toggleRes->assertStatus(200);
        $route->refresh();
        $this->assertFalse($route->is_active);

        // 5. Delete berth route
        $delRes = $this->actingAs($this->adminUser)->deleteJson("/api/admin/berth-routes/{$route->id}");
        $delRes->assertStatus(200);
        $this->assertDatabaseMissing('berth_routes', ['id' => $route->id]);
    }

    public function test_admin_can_manage_custom_berths_per_vehicle(): void
    {
        // 1. List berths for coach
        $res = $this->actingAs($this->adminUser)->getJson('/api/admin/berths?coach_code=5510');
        $res->assertStatus(200);
        $res->assertJsonStructure(['success', 'berths']);

        // 2. Add custom berth to vehicle / coach
        $createRes = $this->actingAs($this->adminUser)->postJson('/api/admin/berths', [
            'coach_code' => '5510',
            'operator_name' => 'Executive Urbania Transit',
            'deck' => 'lower',
            'berth_number' => 'B8',
            'berth_type' => 'window',
            'price' => 600,
            'is_ladies_quota' => true,
            'is_booked' => false,
        ]);
        $createRes->assertStatus(200);
        $this->assertDatabaseHas('seat_layouts', [
            'coach_code' => '5510',
            'berth_number' => 'B8',
            'is_ladies_quota' => true,
        ]);

        $berth = SeatLayout::where('coach_code', '5510')->where('berth_number', 'B8')->first();

        // 3. Update berth details
        $updateRes = $this->actingAs($this->adminUser)->putJson("/api/admin/berths/{$berth->id}", [
            'coach_code' => '5510',
            'operator_name' => 'Executive Urbania Transit',
            'deck' => 'lower',
            'berth_number' => 'B8',
            'berth_type' => 'double_sleeper',
            'price' => 900,
            'is_ladies_quota' => false,
            'is_booked' => true,
        ]);
        $updateRes->assertStatus(200);
        $this->assertDatabaseHas('seat_layouts', [
            'id' => $berth->id,
            'price' => 900,
            'is_booked' => true,
        ]);

        // 4. Delete berth
        $delRes = $this->actingAs($this->adminUser)->deleteJson("/api/admin/berths/{$berth->id}");
        $delRes->assertStatus(200);
        $this->assertDatabaseMissing('seat_layouts', ['id' => $berth->id]);
    }

    public function test_driver_can_list_vehicle_and_pending_approval_by_admin(): void
    {
        // 1. Driver submits a new vehicle
        $payload = [
            'vehicle_model' => 'Toyota Rumion Hybrid',
            'vehicle_plate' => 'MH 12 ZZ 9999',
            'fleet_category' => 'suv',
            'seating_capacity' => 7,
            'berth_capacity' => 0,
            'fuel_type' => 'CNG',
            'model_year' => '2024',
            'rc_number' => 'RC-MH12-999999',
        ];

        $driverRes = $this->actingAs($this->driverUser)->postJson('/api/driver/vehicles', $payload);
        $driverRes->assertStatus(200);
        $driverRes->assertJson([
            'success' => true,
            'vehicle' => [
                'vehicle_plate' => 'MH 12 ZZ 9999',
                'status' => 'Pending',
                'is_active' => false,
            ],
        ]);

        $this->assertDatabaseHas('driver_vehicles', [
            'vehicle_plate' => 'MH 12 ZZ 9999',
            'status' => 'Pending',
            'is_active' => false,
        ]);

        $veh = DriverVehicle::where('vehicle_plate', 'MH 12 ZZ 9999')->first();

        // 2. Admin views vehicles
        $adminRes = $this->actingAs($this->adminUser)->getJson('/api/admin/vehicles?status=Pending');
        $adminRes->assertStatus(200);
        $adminRes->assertJsonFragment(['vehicle_plate' => 'MH 12 ZZ 9999']);

        // 3. Admin approves vehicle
        $approveRes = $this->actingAs($this->adminUser)->postJson("/api/admin/vehicles/{$veh->id}/approve");
        $approveRes->assertStatus(200);

        $veh->refresh();
        $this->assertEquals('Approved', $veh->status);
        $this->assertTrue($veh->is_active);
    }

    public function test_admin_can_reject_and_edit_vehicle(): void
    {
        $veh = DriverVehicle::where('vehicle_plate', 'MH 12 TS 9901')->first();

        // 1. Admin rejects vehicle
        $rejectRes = $this->actingAs($this->adminUser)->postJson("/api/admin/vehicles/{$veh->id}/reject", [
            'admin_notes' => 'Commercial permit expired.',
        ]);
        $rejectRes->assertStatus(200);

        $veh->refresh();
        $this->assertEquals('Rejected', $veh->status);
        $this->assertFalse($veh->is_active);

        // 2. Admin edits vehicle
        $editRes = $this->actingAs($this->adminUser)->putJson("/api/admin/vehicles/{$veh->id}", [
            'driver_name' => 'Suniel Jadhav',
            'driver_phone' => '+91 98225 33412',
            'vehicle_model' => 'Toyota Fortuner GR Sport',
            'vehicle_plate' => 'MH 12 TS 9901',
            'fleet_category' => 'luxury',
            'seating_capacity' => 7,
            'berth_capacity' => 0,
            'fuel_type' => 'Diesel',
            'model_year' => '2024',
            'status' => 'Approved',
            'is_active' => true,
        ]);
        $editRes->assertStatus(200);
        $this->assertDatabaseHas('driver_vehicles', [
            'id' => $veh->id,
            'vehicle_model' => 'Toyota Fortuner GR Sport',
            'status' => 'Approved',
            'is_active' => true,
        ]);

        // 3. Admin deletes vehicle
        $delRes = $this->actingAs($this->adminUser)->deleteJson("/api/admin/vehicles/{$veh->id}");
        $delRes->assertStatus(200);
        $this->assertDatabaseMissing('driver_vehicles', ['id' => $veh->id]);
    }

    public function test_vehicle_approval_controls_driver_eligibility_and_requires_admin(): void
    {
        $driverUser = User::factory()->create([
            'name' => 'Fleet Review Driver',
            'role' => 'driver',
            'phone' => '+91 98888 12345',
        ]);
        $driver = Driver::create([
            'name' => $driverUser->name,
            'phone' => $driverUser->phone,
            'vehicle_model' => 'Initial Vehicle',
            'vehicle_plate' => 'MH 99 AA 1234',
            'fleet_category' => 'suv',
            'rating' => 0,
            'trips_count' => 0,
            'wallet_balance' => 0,
            'is_verified' => false,
            'is_online' => false,
        ]);
        $vehicle = DriverVehicle::create([
            'driver_id' => $driver->id,
            'user_id' => $driverUser->id,
            'driver_name' => $driverUser->name,
            'driver_phone' => $driverUser->phone,
            'vehicle_model' => 'Toyota Innova Hycross',
            'vehicle_plate' => 'MH 99 BB 5678',
            'fleet_category' => 'suv',
            'seating_capacity' => 7,
            'berth_capacity' => 0,
            'fuel_type' => 'Hybrid',
            'model_year' => '2025',
            'status' => 'Pending',
            'is_active' => false,
        ]);

        $this->actingAs($driverUser)
            ->postJson("/api/admin/vehicles/{$vehicle->id}/approve")
            ->assertForbidden();
        $this->assertSame('Pending', $vehicle->fresh()->status);

        $this->actingAs($this->adminUser)
            ->postJson("/api/admin/vehicles/{$vehicle->id}/approve")
            ->assertOk()
            ->assertJsonPath('vehicle.status', 'Approved')
            ->assertJsonPath('vehicle.is_active', true);

        $this->assertDatabaseHas('drivers', [
            'id' => $driver->id,
            'is_verified' => true,
            'vehicle_model' => 'Toyota Innova Hycross',
            'vehicle_plate' => 'MH 99 BB 5678',
        ]);

        $this->actingAs($this->adminUser)
            ->postJson("/api/admin/vehicles/{$vehicle->id}/reject")
            ->assertOk()
            ->assertJsonPath('vehicle.status', 'Rejected')
            ->assertJsonPath('vehicle.is_active', false);

        $this->assertDatabaseHas('drivers', [
            'id' => $driver->id,
            'is_verified' => false,
            'is_online' => false,
        ]);
    }

    public function test_admin_panel_renders_new_setup_sections_and_links(): void
    {
        $response = $this->actingAs($this->adminUser)->get('/');
        $response->assertStatus(200);

        // Check Navigation Links
        $response->assertSee('data-section="locations"', false);
        $response->assertSee('data-section="berth-routes"', false);
        $response->assertSee('data-section="berth-layouts"', false);
        $response->assertSee('data-section="vehicles"', false);

        // Check Admin Sections
        $response->assertSee('id="admin-sec-locations"', false);
        $response->assertSee('id="admin-sec-berth-routes"', false);
        $response->assertSee('id="admin-sec-berth-layouts"', false);
        $response->assertSee('id="admin-sec-vehicles"', false);

        // Check Modals
        $response->assertSee('id="admin-location-modal"', false);
        $response->assertSee('id="admin-berth-route-modal"', false);
        $response->assertSee('id="admin-berth-modal"', false);
        $response->assertSee('id="admin-vehicle-modal"', false);
        $response->assertSee('id="driver-list-vehicle-modal"', false);
    }

    public function test_admin_drivers_fleet_directory_renders_search_email_and_pagination(): void
    {
        $response = $this->actingAs($this->adminUser)->get('/');
        $response->assertStatus(200)
            ->assertSee('id="admin-fleet-search-input"', false)
            ->assertSee('id="admin-fleet-filter-category"', false)
            ->assertSee('id="admin-fleet-directory-tbody"', false)
            ->assertSee('id="pag-bar-admin-fleet"', false)
            ->assertSee($this->driverUser->email)
            ->assertSee('handleAdminFleetFilterChange()', false);
    }

    public function test_driver_can_upload_car_photos_and_admin_can_view_them_during_approval(): void
    {
        $uploadedFiles = [];

        try {
            // 1. Driver uploads car photos
            $upload1 = $this->actingAs($this->driverUser)->postJson('/api/driver/vehicles/upload-photo', [
                'image' => UploadedFile::fake()->image('front-view.jpg', 800, 600),
            ]);
            $upload1->assertOk()->assertJsonPath('success', true);
            $photoUrl1 = (string) $upload1->json('photo_url');
            $this->assertStringStartsWith('/uploads/driver-vehicles/', $photoUrl1);
            $uploadedFiles[] = public_path(ltrim($photoUrl1, '/'));
            $this->assertFileExists(public_path(ltrim($photoUrl1, '/')));

            $upload2 = $this->actingAs($this->driverUser)->postJson('/api/driver/vehicles/upload-photo', [
                'image' => UploadedFile::fake()->image('interior.png', 800, 600),
            ]);
            $upload2->assertOk()->assertJsonPath('success', true);
            $photoUrl2 = (string) $upload2->json('photo_url');
            $uploadedFiles[] = public_path(ltrim($photoUrl2, '/'));

            // 2. Driver registers a new vehicle with the uploaded photos
            $submitRes = $this->actingAs($this->driverUser)->postJson('/api/driver/vehicles', [
                'vehicle_model' => 'Toyota Innova Hycross',
                'vehicle_plate' => 'MH 12 PH 7701',
                'fleet_category' => 'suv',
                'seating_capacity' => 7,
                'berth_capacity' => 0,
                'fuel_type' => 'Diesel',
                'model_year' => '2025',
                'rc_number' => 'RC-MH12-770100',
                'vehicle_photos' => [$photoUrl1, $photoUrl2],
            ]);
            $submitRes->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('vehicle.status', 'Pending')
                ->assertJsonPath('vehicle.vehicle_photos.0', $photoUrl1)
                ->assertJsonPath('vehicle.vehicle_photos.1', $photoUrl2);

            $vehId = (int) $submitRes->json('vehicle.id');

            // 3. Another driver cannot modify this vehicle's photos
            $otherDriverUser = User::factory()->create([
                'role' => 'driver',
                'phone' => '+91 98111 66778',
            ]);
            Driver::create([
                'name' => 'Another Driver',
                'phone' => '+91 98111 66778',
                'vehicle_model' => 'Dzire',
                'vehicle_plate' => 'MH 12 OT 1122',
                'fleet_category' => 'sedan',
                'is_verified' => true,
                'is_online' => true,
            ]);
            $this->actingAs($otherDriverUser)
                ->postJson("/api/driver/vehicles/{$vehId}/photos", ['vehicle_photos' => []])
                ->assertStatus(403);

            // 4. Admin sees the photos via show API and rendered admin approval table & photo modal
            $this->actingAs($this->adminUser)
                ->getJson("/api/admin/vehicles/{$vehId}")
                ->assertOk()
                ->assertJsonPath('vehicle.vehicle_photos.0', $photoUrl1)
                ->assertJsonPath('vehicle.vehicle_photos.1', $photoUrl2);

            $adminHtml = $this->actingAs($this->adminUser)->get('/')->assertOk()->getContent();
            $this->assertStringContainsString("id=\"admin-veh-photos-strip-{$vehId}\"", $adminHtml);
            $this->assertStringContainsString($photoUrl1, $adminHtml);
            $this->assertStringContainsString('id="admin-veh-photos-gallery"', $adminHtml);
            $this->assertStringContainsString('id="admin-vehicle-photo-modal"', $adminHtml);

            // 5. Driver dashboard renders the vehicle photo uploader, photo card, and Cards/Table view toggle
            $driverHtml = $this->actingAs($this->driverUser)->get('/')->assertOk()->getContent();
            $this->assertStringContainsString('id="driver-new-veh-photos-input"', $driverHtml);
            $this->assertStringContainsString('id="driver-profile-vehicles-card"', $driverHtml);
            $this->assertStringContainsString('data-fleet-view="cards"', $driverHtml);
            $this->assertStringContainsString('data-fleet-view="table"', $driverHtml);
            $this->assertStringContainsString('driver-fleet-photo-card', $driverHtml);
            $this->assertStringContainsString('id="driver-profile-vehicles-table"', $driverHtml);
            $this->assertStringContainsString($photoUrl1, $driverHtml);

            // 6. Admin approves the vehicle after reviewing photos
            $this->actingAs($this->adminUser)
                ->postJson("/api/admin/vehicles/{$vehId}/approve")
                ->assertOk()
                ->assertJsonPath('vehicle.status', 'Approved');
        } finally {
            foreach ($uploadedFiles as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    public function test_admin_main_list_groups_by_driver_and_dedicated_driver_manage_page_works(): void
    {
        $driver = Driver::create([
            'name' => 'Vikram Deshmukh',
            'phone' => '+91 98220 77889',
            'avatar' => '👨🏽‍✈️',
            'vehicle_model' => 'Toyota Innova',
            'vehicle_plate' => 'MH 12 AB 1111',
            'fleet_category' => 'suv',
            'rating' => 4.85,
            'trips_count' => 14,
            'wallet_balance' => 1200.00,
            'is_verified' => true,
            'is_online' => true,
            'driving_licence_number' => 'MH12-2019-998877',
            'city' => 'Pune',
        ]);

        DriverVehicle::create([
            'driver_id' => $driver->id,
            'user_id' => $this->driverUser->id,
            'driver_name' => $driver->name,
            'driver_phone' => $driver->phone,
            'vehicle_model' => 'Toyota Innova',
            'vehicle_plate' => 'MH 12 AB 1111',
            'fleet_category' => 'suv',
            'seating_capacity' => 6,
            'fuel_type' => 'Diesel',
            'model_year' => '2023',
            'status' => 'Approved',
            'is_active' => true,
        ]);

        DriverVehicle::create([
            'driver_id' => $driver->id,
            'user_id' => $this->driverUser->id,
            'driver_name' => $driver->name,
            'driver_phone' => $driver->phone,
            'vehicle_model' => 'Maruti Ertiga',
            'vehicle_plate' => 'MH 12 CD 2222',
            'fleet_category' => 'suv',
            'seating_capacity' => 6,
            'fuel_type' => 'CNG',
            'model_year' => '2024',
            'status' => 'Pending',
            'is_active' => false,
        ]);

        // Non-admins are blocked from dedicated driver manage page & update endpoints
        $this->actingAs($this->driverUser)->get("/admin/drivers/{$driver->id}")->assertForbidden();
        $this->actingAs($this->driverUser)->putJson("/api/admin/drivers/{$driver->id}", [
            'name' => 'Hack',
            'phone' => '+91 90000 00000',
        ])->assertForbidden();

        // Main Admin Panel groups both vehicles under ONE driver group row showing Driver ID, verified icon tooltip, View Cars modal trigger & Details link
        $adminHtml = $this->actingAs($this->adminUser)->get('/')->assertOk()->getContent();
        $this->assertSame(1, substr_count($adminHtml, "id=\"admin-veh-driver-row-{$driver->id}\""));
        $this->assertStringContainsString("ID #{$driver->id}", $adminHtml);
        $this->assertStringContainsString("/admin/drivers/{$driver->id}", $adminHtml);
        $this->assertStringContainsString('icw-verified-tick', $adminHtml);
        $this->assertStringContainsString('role="tooltip"', $adminHtml);
        $this->assertStringContainsString('id="admin-driver-cars-modal"', $adminHtml);
        $this->assertStringContainsString('View Cars (2)', $adminHtml);
        $this->assertStringContainsString('MH 12 AB 1111', $adminHtml);
        $this->assertStringContainsString('MH 12 CD 2222', $adminHtml);

        // Dedicated Driver Detail & Management page displays Driver ID prominently + all vehicles + edit modals
        $manageHtml = $this->actingAs($this->adminUser)->get("/admin/drivers/{$driver->id}")->assertOk()->getContent();
        $this->assertStringContainsString("Driver ID #{$driver->id}", $manageHtml);
        $this->assertStringContainsString('Vikram Deshmukh', $manageHtml);
        $this->assertStringContainsString('MH12-2019-998877', $manageHtml);
        $this->assertStringContainsString('MH 12 AB 1111', $manageHtml);
        $this->assertStringContainsString('MH 12 CD 2222', $manageHtml);
        $this->assertStringContainsString('icw-car-icon-btn', $manageHtml);
        $this->assertStringContainsString('assets/logo.jpg', $manageHtml);
        $this->assertStringContainsString('id="admin-vehicle-modal"', $manageHtml);
        $this->assertStringContainsString('id="admin-vehicle-photo-modal"', $manageHtml);

        // Admin updates driver profile, compliance, payout account & wallet adjustment from detail page
        $this->actingAs($this->adminUser)
            ->putJson("/api/admin/drivers/{$driver->id}", [
                'name' => 'Vikram Deshmukh Senior',
                'phone' => '+91 98220 77889',
                'city' => 'Mumbai',
                'driving_licence_number' => 'MH01-2020-554433',
                'is_verified' => true,
                'is_online' => false,
                'preferred_payout_method' => 'upi',
                'payout_upi_id' => 'vikram@okicici',
                'wallet_adjustment' => 350,
                'wallet_adjustment_note' => 'Airport toll reimbursement',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('driver.name', 'Vikram Deshmukh Senior')
            ->assertJsonPath('driver.city', 'Mumbai')
            ->assertJsonPath('driver.wallet_balance', 1550);

        $this->assertDatabaseHas('drivers', [
            'id' => $driver->id,
            'name' => 'Vikram Deshmukh Senior',
            'city' => 'Mumbai',
            'driving_licence_number' => 'MH01-2020-554433',
            'payout_upi_id' => 'vikram@okicici',
            'is_online' => 0,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'driver_id' => $driver->id,
            'type' => 'credit',
            'reason' => 'adjustment',
            'amount' => 350,
        ]);

        // Admin registers another vehicle directly under Driver #id
        $this->actingAs($this->adminUser)
            ->postJson("/api/admin/drivers/{$driver->id}/vehicles", [
                'vehicle_model' => 'Toyota Hyryder',
                'vehicle_plate' => 'MH 12 EF 3333',
                'fleet_category' => 'prime',
                'seating_capacity' => 4,
                'fuel_type' => 'Petrol',
                'model_year' => 2025,
                'rc_number' => 'RC-MH12-333333',
                'status' => 'Approved',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('vehicle.driver_id', $driver->id)
            ->assertJsonPath('vehicle.vehicle_plate', 'MH 12 EF 3333');
    }
}
