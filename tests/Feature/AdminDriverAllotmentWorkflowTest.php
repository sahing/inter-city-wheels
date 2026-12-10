<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingModification;
use App\Models\Driver;
use App\Models\DriverVehicle;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDriverAllotmentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = User::where('role', 'admin')->firstOrFail();
        $this->actingAs($this->admin);
    }

    public function test_driver_search_deduplicates_multi_car_drivers_and_filters_by_car_category(): void
    {
        $primaryDriver = Driver::create([
            'name' => 'Multi Car Chauffeur',
            'phone' => '+91 98765 00001',
            'vehicle_model' => 'Maruti Dzire',
            'vehicle_plate' => 'MH 12 MC 1001',
            'fleet_category' => 'sedan',
            'rating' => 4.95,
            'is_verified' => true,
            'is_online' => true,
        ]);

        // Same person accidentally represented with a second phone format
        Driver::create([
            'name' => 'Multi Car Chauffeur Duplicate',
            'phone' => '9876500001',
            'vehicle_model' => 'Maruti Dzire Alt',
            'vehicle_plate' => 'MH 12 MC 1009',
            'fleet_category' => 'sedan',
            'rating' => 4.10,
            'is_verified' => false,
            'is_online' => false,
        ]);

        DriverVehicle::create([
            'driver_id' => $primaryDriver->id,
            'driver_name' => $primaryDriver->name,
            'driver_phone' => $primaryDriver->phone,
            'vehicle_model' => 'Maruti Dzire',
            'vehicle_plate' => 'MH 12 MC 1001',
            'fleet_category' => 'sedan',
            'seating_capacity' => 4,
            'fuel_type' => 'Diesel',
            'model_year' => '2024',
            'status' => 'Approved',
            'is_active' => true,
        ]);

        DriverVehicle::create([
            'driver_id' => $primaryDriver->id,
            'driver_name' => $primaryDriver->name,
            'driver_phone' => $primaryDriver->phone,
            'vehicle_model' => 'Toyota Innova Crysta',
            'vehicle_plate' => 'MH 12 MC 2002',
            'fleet_category' => 'suv',
            'seating_capacity' => 7,
            'fuel_type' => 'Diesel',
            'model_year' => '2024',
            'status' => 'Approved',
            'is_active' => true,
        ]);

        DriverVehicle::create([
            'driver_id' => $primaryDriver->id,
            'driver_name' => $primaryDriver->name,
            'driver_phone' => $primaryDriver->phone,
            'vehicle_model' => 'Mercedes-Benz E-Class',
            'vehicle_plate' => 'MH 12 MC 3003',
            'fleet_category' => 'luxury',
            'seating_capacity' => 4,
            'fuel_type' => 'Petrol',
            'model_year' => '2025',
            'status' => 'Approved',
            'is_active' => true,
        ]);

        // Unfiltered search returns only ONE profile for the multi-car driver
        $allRes = $this->getJson('/api/admin/drivers/search?search=9876500001');
        $allRes->assertOk()->assertJsonPath('success', true);
        $this->assertCount(1, $allRes->json('drivers'));
        $this->assertSame($primaryDriver->id, $allRes->json('drivers.0.id'));
        $this->assertGreaterThanOrEqual(3, $allRes->json('drivers.0.vehicles_count'));

        // Filtering by LUXURY matches via DriverVehicle and highlights the Luxury car
        $luxuryRes = $this->getJson('/api/admin/drivers/search?fleet_category=luxury&search=9876500001');
        $luxuryRes->assertOk()
            ->assertJsonCount(1, 'drivers')
            ->assertJsonPath('drivers.0.id', $primaryDriver->id)
            ->assertJsonPath('drivers.0.vehicle_plate', 'MH 12 MC 3003')
            ->assertJsonPath('drivers.0.fleet_category', 'luxury')
            ->assertJsonPath('applied_fleet_category', 'luxury');

        // Filtering by INNOVA matches their Toyota Innova Crysta
        $innovaRes = $this->getJson('/api/admin/drivers/search?fleet_category=innova&search=9876500001');
        $innovaRes->assertOk()
            ->assertJsonCount(1, 'drivers')
            ->assertJsonPath('drivers.0.vehicle_plate', 'MH 12 MC 2002');

        // Filtering by a category the driver does NOT own returns 0
        $hatchRes = $this->getJson('/api/admin/drivers/search?fleet_category=hatchback&search=9876500001');
        $hatchRes->assertOk()->assertJsonCount(0, 'drivers');

        // Pagination cap prevents loading all drivers at once
        $pagedRes = $this->getJson('/api/admin/drivers/search?limit=5&offset=0');
        $pagedRes->assertOk()
            ->assertJsonPath('limit', 5)
            ->assertJsonCount(5, 'drivers');
        $this->assertGreaterThan(5, (int) $pagedRes->json('total_matching'));
        $this->assertTrue((bool) $pagedRes->json('has_more'));
    }

    public function test_allot_driver_enforces_customer_car_permission_and_records_override_audit(): void
    {
        $booking = Booking::create([
            'booking_reference' => 'ICW-PERM-101',
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'route_summary' => 'Pune → Mumbai',
            'pickup_location' => 'Shivajinagar, Pune',
            'drop_location' => 'Bandra, Mumbai',
            'customer_name' => 'Priya Kulkarni',
            'customer_phone' => '+91 98220 55443',
            'selected_units' => ['sedan'],
            'base_fare' => 2800,
            'total_amount' => 2800,
            'status' => 'Confirmed',
            'start_otp' => '1122',
        ]);

        $suvDriver = Driver::create([
            'name' => 'SUV Only Chauffeur',
            'phone' => '+91 98111 77889',
            'vehicle_model' => 'Maruti Ertiga',
            'vehicle_plate' => 'MH 14 SU 7788',
            'fleet_category' => 'suv',
            'rating' => 4.80,
            'is_verified' => true,
            'is_online' => true,
        ]);

        // Blocked when car filter is enforced and customer permission was not confirmed
        $blockedRes = $this->postJson("/api/admin/bookings/{$booking->id}/allot-driver", [
            'driver_id' => $suvDriver->id,
            'status' => 'Driver Assigned',
            'enforce_car_filter' => true,
            'car_category_override' => false,
            'customer_permission_confirmed' => false,
        ]);
        $blockedRes->assertStatus(422)
            ->assertJsonPath('requires_customer_permission', true);

        // Blocked when override flag is sent without customer permission confirmation
        $unconfirmedRes = $this->postJson("/api/admin/bookings/{$booking->id}/allot-driver", [
            'driver_id' => $suvDriver->id,
            'status' => 'Driver Assigned',
            'car_category_override' => true,
            'customer_permission_confirmed' => false,
        ]);
        $unconfirmedRes->assertStatus(422)
            ->assertJsonPath('requires_customer_permission', true);

        // Allowed once admin calls customer and confirms permission
        $okRes = $this->postJson("/api/admin/bookings/{$booking->id}/allot-driver", [
            'driver_id' => $suvDriver->id,
            'status' => 'Driver Assigned',
            'enforce_car_filter' => false,
            'car_category_override' => true,
            'customer_permission_confirmed' => true,
            'selected_car_category' => 'suv',
            'permission_note' => 'Customer agreed to SUV upgrade over call',
        ]);
        $okRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('booking.assigned_driver_id', $suvDriver->id);

        $this->assertDatabaseHas('booking_modifications', [
            'booking_id' => $booking->id,
            'field_changed' => 'car_category_override',
            'old_value' => 'SEDAN',
            'new_value' => 'SUV',
            'reason' => 'Customer agreed to SUV upgrade over call',
            'status' => BookingModification::STATUS_APPROVED,
        ]);

        // Dedicated update endpoint also enforces permission when car mismatches
        $booking2 = Booking::create([
            'booking_reference' => 'ICW-PERM-102',
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'route_summary' => 'Pune → Goa',
            'pickup_location' => 'Kothrud, Pune',
            'drop_location' => 'Panaji, Goa',
            'customer_name' => 'Amit Shah',
            'customer_phone' => '+91 98220 99881',
            'selected_units' => ['sedan'],
            'base_fare' => 7000,
            'total_amount' => 7000,
            'status' => 'Confirmed',
            'start_otp' => '3344',
        ]);

        $this->putJson("/api/admin/bookings/{$booking2->id}", [
            'assigned_driver_id' => $suvDriver->id,
            'enforce_car_filter' => true,
            'customer_permission_confirmed' => false,
        ])->assertStatus(422)->assertJsonPath('requires_customer_permission', true);
    }

    public function test_admin_allotment_ui_renders_car_filter_call_button_permission_gate_and_search_dropdown(): void
    {
        $booking = Booking::create([
            'booking_reference' => 'ICW-UI-201',
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'route_summary' => 'Pune → Nashik',
            'pickup_location' => 'Deccan, Pune',
            'drop_location' => 'CBS, Nashik',
            'customer_name' => 'Neha Patwardhan',
            'customer_phone' => '+91 98220 11223',
            'selected_units' => ['sedan'],
            'base_fare' => 3400,
            'total_amount' => 3400,
            'status' => 'Confirmed',
            'start_otp' => '5566',
        ]);

        $dashboardHtml = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('id="allot-car-filter"', $dashboardHtml);
        $this->assertStringContainsString('id="allot-call-customer-btn"', $dashboardHtml);
        $this->assertStringContainsString('id="allot-unlock-car-btn"', $dashboardHtml);
        $this->assertStringContainsString('id="allot-permission-gate"', $dashboardHtml);
        $this->assertStringContainsString('id="allot-permission-call-btn"', $dashboardHtml);
        $this->assertStringContainsString('id="allot-permission-checkbox"', $dashboardHtml);
        $this->assertStringContainsString('id="allot-driver-search"', $dashboardHtml);
        $this->assertStringContainsString('id="allot-driver-options"', $dashboardHtml);
        $this->assertStringContainsString('id="add-driver-search"', $dashboardHtml);
        $this->assertStringContainsString('id="bidding-reassign-driver-search"', $dashboardHtml);

        // Dedicated booking edit page renders locked car filter + tel: Call Customer + searchable driver box
        $editHtml = $this->get("/admin/bookings/{$booking->id}")->assertOk()->getContent();
        $this->assertStringContainsString('id="edit-car-filter"', $editHtml);
        $this->assertStringContainsString('User Selected: SEDAN', $editHtml);
        $this->assertStringContainsString('id="edit-call-customer-btn"', $editHtml);
        $this->assertStringContainsString('tel:+919822011223', $editHtml);
        $this->assertStringContainsString('id="edit-unlock-car-btn"', $editHtml);
        $this->assertStringContainsString('id="edit-permission-gate"', $editHtml);
        $this->assertStringContainsString('id="edit-driver-search"', $editHtml);

        // Verify edit-driver-id select does NOT dump all drivers into initial HTML
        $this->assertDoesNotMatchRegularExpression(
            '/<select id="edit-driver-id"[^>]*>(?:\s*<option[^>]*>.*?<\/option>\s*){5,}<\/select>/s',
            $editHtml
        );
    }
}
