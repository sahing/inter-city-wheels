<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DriverCompletedTripFareDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_driver_can_view_own_completed_trip_invoice_and_is_blocked_from_others(): void
    {
        $driverUser = User::where('role', 'driver')->firstOrFail();
        $driver = $driverUser->driverProfile();
        $this->assertNotNull($driver);

        $otherDriver = Driver::create([
            'name' => 'Other Driver',
            'phone' => '+91 98111 00099',
            'vehicle_model' => 'Honda City',
            'vehicle_plate' => 'MH 12 OT 0099',
            'fleet_category' => 'prime',
            'is_verified' => true,
            'is_online' => true,
        ]);

        $ownTrip = Booking::create([
            'booking_reference' => 'ICW-DRV-INV-1',
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'route_summary' => 'Kolkata → Murshidabad',
            'pickup_location' => 'Salt Lake, Kolkata',
            'drop_location' => 'Berhampore, Murshidabad',
            'customer_name' => 'Test Rider',
            'customer_phone' => '+91 98000 00000',
            'selected_units' => ['sedan'],
            'base_fare' => 2500,
            'toll_fare' => 300,
            'extra_km_fare' => 264,
            'booked_distance_km' => 200,
            'actual_distance_km' => 222,
            'extra_km' => 22,
            'extra_km_rate' => 12,
            'total_amount' => 3064,
            'status' => 'Completed',
            'start_otp' => '1234',
            'assigned_driver_id' => $driver->id,
            'driver_payout_amount' => 981.8,
            'driver_collected_amount' => 3064,
            'driver_collected_at' => now(),
        ]);

        $otherTrip = Booking::create([
            'booking_reference' => 'ICW-DRV-INV-2',
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'route_summary' => 'Pune → Mumbai',
            'pickup_location' => 'Kothrud, Pune',
            'drop_location' => 'Dadar, Mumbai',
            'customer_name' => 'Other Rider',
            'customer_phone' => '+91 98000 11111',
            'base_fare' => 2800,
            'total_amount' => 2800,
            'status' => 'Completed',
            'start_otp' => '5678',
            'assigned_driver_id' => $otherDriver->id,
        ]);

        // Driver can fetch itemized invoice for their own assigned completed trip
        $this->actingAs($driverUser)
            ->getJson("/api/driver/trips/{$ownTrip->id}/invoice")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('booking.booking_reference', 'ICW-DRV-INV-1')
            ->assertJsonPath('invoice.charges.base_fare', 2500)
            ->assertJsonPath('invoice.charges.toll_fare', 300)
            ->assertJsonPath('invoice.charges.extra_km_fare', 264)
            ->assertJsonPath('invoice.charges.total_amount', 3064);

        // Driver cannot fetch invoice for another driver's trip
        $this->actingAs($driverUser)
            ->getJson("/api/driver/trips/{$otherTrip->id}/invoice")
            ->assertStatus(403);

        // Driver view renders both the itemized fare breakdown container and invoice modal
        $html = $this->actingAs($driverUser)->get('/?tab=bidding')->assertOk()->getContent();
        $this->assertStringContainsString('id="dispatch-completed-fare-breakdown"', $html);
        $this->assertStringContainsString('id="dispatch-completed-invoice-btn"', $html);
        $this->assertStringContainsString('id="admin-invoice-modal"', $html);
    }
}
