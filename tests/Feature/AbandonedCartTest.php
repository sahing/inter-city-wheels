<?php

namespace Tests\Feature;

use App\Models\AbandonedCart;
use App\Models\Booking;
use App\Models\ServiceLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AbandonedCartTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_guest_checkout_dropoff_is_tracked_and_upserted_by_cart_token(): void
    {
        $token = 'cart_test_guest_123456';

        $res1 = $this->postJson('/api/abandoned-carts/track', [
            'cart_token' => $token,
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'current_step' => 2,
            'abandonment_stage' => 'vehicle_selection',
            'from_city' => 'Pune',
            'to_city' => 'Mumbai',
            'distance_km' => 150,
            'estimated_total' => 2800,
        ]);

        $res1->assertStatus(200)->assertJson([
            'success' => true,
            'status' => AbandonedCart::STATUS_IN_PROGRESS,
        ]);

        $res2 = $this->postJson('/api/abandoned-carts/track', [
            'cart_token' => $token,
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'current_step' => 3,
            'abandonment_stage' => 'checkout_details',
            'fleet_category' => 'suv',
            'customer_name' => 'Aarav Mehta',
            'customer_phone' => '9876543210',
            'customer_email' => 'aarav@example.com',
            'pickup_location' => 'Kothrud, Pune',
            'drop_location' => 'Bandra, Mumbai',
            'estimated_total' => 3450,
            'is_leaving' => true,
        ]);

        $res2->assertStatus(200)->assertJson([
            'success' => true,
            'status' => AbandonedCart::STATUS_ABANDONED,
        ]);

        $this->assertDatabaseCount('abandoned_carts', 1);
        $this->assertDatabaseHas('abandoned_carts', [
            'cart_token' => $token,
            'status' => AbandonedCart::STATUS_ABANDONED,
            'furthest_step' => 3,
            'abandonment_stage' => 'checkout_details',
            'fleet_category' => 'suv',
            'customer_name' => 'Aarav Mehta',
            'customer_phone' => '9876543210',
            'estimated_total' => 3450,
        ]);
    }

    public function test_admin_and_driver_sessions_are_not_logged_as_abandoned_carts(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();

        $this->actingAs($admin)
            ->postJson('/api/abandoned-carts/track', [
                'cart_token' => 'cart_admin_ignored_999',
                'from_city' => 'Pune',
                'to_city' => 'Goa',
            ])
            ->assertStatus(200)
            ->assertJson(['success' => true, 'skipped' => true]);

        $this->assertDatabaseCount('abandoned_carts', 0);
    }

    public function test_completing_booking_marks_abandoned_cart_as_converted(): void
    {
        $customer = User::where('role', 'customer')->firstOrFail();
        $from = ServiceLocation::where('is_active', true)->orderBy('id')->firstOrFail();
        $to = ServiceLocation::where('is_active', true)->where('id', '!=', $from->id)->orderBy('id')->firstOrFail();

        $token = 'cart_convert_flow_777';

        $this->actingAs($customer)->postJson('/api/abandoned-carts/track', [
            'cart_token' => $token,
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'current_step' => 3,
            'abandonment_stage' => 'payment_method',
            'from_city' => $from->name,
            'to_city' => $to->name,
            'fleet_category' => 'sedan',
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone ?: '9876543210',
            'estimated_total' => 2500,
            'is_leaving' => true,
        ])->assertStatus(200);

        $bookRes = $this->actingAs($customer)->postJson('/api/bookings', [
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'from_city' => $from->name,
            'to_city' => $to->name,
            'pickup_location' => $from->name.' Central',
            'drop_location' => $to->name.' Central',
            'customer_name' => $customer->name,
            'customer_phone' => '9876543210',
            'fleet_category' => 'sedan',
            'payment_mode' => 'cash',
            'payment_channel' => 'driver_collect',
            'cart_token' => $token,
        ]);

        $bookRes->assertStatus(200)->assertJson(['success' => true]);
        $bookingId = $bookRes->json('booking.id');

        $this->assertDatabaseHas('abandoned_carts', [
            'cart_token' => $token,
            'status' => AbandonedCart::STATUS_CONVERTED,
            'converted_booking_id' => $bookingId,
        ]);

        // Subsequent stale beacon should not revert a converted cart
        $this->actingAs($customer)->postJson('/api/abandoned-carts/track', [
            'cart_token' => $token,
            'is_leaving' => true,
        ])->assertStatus(200)->assertJson([
            'success' => true,
            'already_converted' => true,
        ]);

        $this->assertSame(
            AbandonedCart::STATUS_CONVERTED,
            AbandonedCart::where('cart_token', $token)->value('status')
        );
    }

    public function test_non_admin_cannot_access_admin_abandoned_cart_endpoints(): void
    {
        $this->getJson('/api/admin/abandoned-carts')->assertStatus(401);

        $customer = User::where('role', 'customer')->firstOrFail();
        $this->actingAs($customer)->getJson('/api/admin/abandoned-carts')->assertStatus(403);
    }

    public function test_admin_can_view_filter_update_and_delete_abandoned_carts_and_dashboard_renders_section(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();

        $abandoned = AbandonedCart::create([
            'cart_token' => 'cart_admin_view_001',
            'status' => AbandonedCart::STATUS_ABANDONED,
            'service_type' => 'cab',
            'trip_type' => 'roundtrip',
            'current_step' => 3,
            'furthest_step' => 3,
            'abandonment_stage' => 'upi_qr',
            'from_city' => 'Kolkata',
            'to_city' => 'Digha',
            'route_summary' => 'Kolkata → Digha',
            'fleet_category' => 'innova',
            'distance_km' => 185,
            'estimated_total' => 6200,
            'customer_name' => 'Rohan Sen',
            'customer_phone' => '9830011223',
            'customer_email' => 'rohan@example.com',
            'last_activity_at' => now()->subMinutes(30),
            'abandoned_at' => now()->subMinutes(30),
        ]);

        AbandonedCart::create([
            'cart_token' => 'cart_admin_view_002',
            'status' => AbandonedCart::STATUS_IN_PROGRESS,
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'current_step' => 2,
            'furthest_step' => 2,
            'abandonment_stage' => 'vehicle_selection',
            'from_city' => 'Pune',
            'to_city' => 'Nashik',
            'route_summary' => 'Pune → Nashik',
            'estimated_total' => 3100,
            'last_activity_at' => now()->subMinutes(2),
        ]);

        // Dashboard renders abandoned cart summary & section
        $this->actingAs($admin)
            ->get('/')
            ->assertStatus(200)
            ->assertSee('Abandoned Carts')
            ->assertSee('admin-sec-abandoned-carts')
            ->assertSee('Rohan Sen')
            ->assertSee('Kolkata → Digha');

        // List & filter
        $listRes = $this->actingAs($admin)->getJson('/api/admin/abandoned-carts?status=abandoned&has_contact=1&search=Rohan');
        $listRes->assertStatus(200)
            ->assertJson([
                'success' => true,
                'pagination' => ['total' => 1],
            ])
            ->assertJsonPath('carts.0.customer_name', 'Rohan Sen')
            ->assertJsonPath('stats.unconverted', 2)
            ->assertJsonPath('stats.with_contact', 1);

        // Show detail
        $this->actingAs($admin)
            ->getJson("/api/admin/abandoned-carts/{$abandoned->id}")
            ->assertStatus(200)
            ->assertJsonPath('cart.cart_token', 'cart_admin_view_001');

        // Update status & follow-up notes
        $this->actingAs($admin)
            ->putJson("/api/admin/abandoned-carts/{$abandoned->id}", [
                'status' => 'contacted',
                'admin_notes' => 'Called customer and shared 10% recovery code.',
            ])
            ->assertStatus(200)
            ->assertJsonPath('cart.status', 'contacted')
            ->assertJsonPath('cart.admin_notes', 'Called customer and shared 10% recovery code.');

        // Dismiss & clear
        $this->actingAs($admin)
            ->putJson("/api/admin/abandoned-carts/{$abandoned->id}", ['status' => 'dismissed'])
            ->assertStatus(200);

        $this->actingAs($admin)
            ->deleteJson('/api/admin/abandoned-carts?scope=dismissed')
            ->assertStatus(200)
            ->assertJson(['success' => true, 'deleted' => 1]);

        $this->assertDatabaseMissing('abandoned_carts', ['id' => $abandoned->id]);
    }

    public function test_guest_step1_route_search_and_stage_trace_are_logged_without_overwriting_abandoned(): void
    {
        $token = 'cart_guest_stage_trace_555';

        $this->postJson('/api/abandoned-carts/track', [
            'cart_token' => $token,
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'current_step' => 1,
            'abandonment_stage' => 'route_search',
            'from_city' => 'Pune',
            'to_city' => 'Goa',
            'distance_km' => 450,
            'estimated_total' => 7200,
        ])->assertStatus(200);

        $this->postJson('/api/abandoned-carts/track', [
            'cart_token' => $token,
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'current_step' => 2,
            'abandonment_stage' => 'vehicle_selection',
            'fleet_category' => 'sedan',
        ])->assertStatus(200);

        $this->postJson('/api/abandoned-carts/track', [
            'cart_token' => $token,
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'current_step' => 3,
            'abandonment_stage' => 'login_gate',
            'is_leaving' => true,
        ])->assertStatus(200)->assertJson(['status' => AbandonedCart::STATUS_ABANDONED]);

        // Trailing same-stage update should not revert abandoned status back to in_progress
        $this->postJson('/api/abandoned-carts/track', [
            'cart_token' => $token,
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'current_step' => 3,
            'abandonment_stage' => 'login_gate',
            'is_leaving' => false,
        ])->assertStatus(200)->assertJson(['status' => AbandonedCart::STATUS_ABANDONED]);

        $admin = User::where('role', 'admin')->firstOrFail();
        $cart = AbandonedCart::where('cart_token', $token)->firstOrFail();

        $detail = $this->actingAs($admin)->getJson("/api/admin/abandoned-carts/{$cart->id}");
        $detail->assertStatus(200)
            ->assertJsonPath('cart.is_guest', true)
            ->assertJsonPath('cart.abandonment_stage', 'login_gate')
            ->assertJsonCount(3, 'cart.stage_history')
            ->assertJsonPath('cart.stage_history.0.stage', 'route_search')
            ->assertJsonPath('cart.stage_history.1.stage', 'vehicle_selection')
            ->assertJsonPath('cart.stage_history.2.stage', 'login_gate');
    }

    public function test_admin_can_send_recovery_email_and_manually_convert_abandoned_cart(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();

        $cart = AbandonedCart::create([
            'cart_token' => 'cart_manual_recover_888',
            'status' => AbandonedCart::STATUS_ABANDONED,
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'current_step' => 3,
            'furthest_step' => 3,
            'abandonment_stage' => 'checkout_details',
            'from_city' => 'Kolkata',
            'to_city' => 'Mandarmani',
            'route_summary' => 'Kolkata → Mandarmani',
            'pickup_location' => 'Salt Lake Sector V, Kolkata',
            'drop_location' => 'Mandarmani Beach Resort',
            'fleet_category' => 'suv',
            'distance_km' => 175,
            'estimated_total' => 4500,
            'customer_name' => 'Ananya Roy',
            'customer_phone' => '9831122334',
            'customer_email' => 'ananya@example.com',
            'last_activity_at' => now()->subMinutes(20),
            'abandoned_at' => now()->subMinutes(20),
        ]);

        // 1. Send Recovery Email
        $emailRes = $this->actingAs($admin)->postJson("/api/admin/abandoned-carts/{$cart->id}/send-recovery-email", [
            'email' => 'ananya@example.com',
            'subject' => 'Finish your Kolkata to Mandarmani trip',
            'message' => 'Hi Ananya, reply to confirm your SUV booking for Rs 4,500.',
        ]);
        $emailRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('cart.status', AbandonedCart::STATUS_CONTACTED);

        $this->assertDatabaseHas('email_logs', [
            'event' => 'abandoned_cart.recovery',
            'recipient_email' => 'ananya@example.com',
            'status' => 'sent',
        ]);

        // 2. Manually Convert Cart to Booking
        $convRes = $this->actingAs($admin)->postJson("/api/admin/abandoned-carts/{$cart->id}/convert", [
            'customer_name' => 'Ananya Roy',
            'customer_phone' => '9831122334',
            'customer_email' => 'ananya@example.com',
            'from_city' => 'Kolkata',
            'to_city' => 'Mandarmani',
            'pickup_location' => 'Salt Lake Sector V, Kolkata',
            'drop_location' => 'Mandarmani Beach Resort',
            'trip_type' => 'oneway',
            'cab_type' => 'suv',
            'total_amount' => 4500,
            'payment_mode' => 'cash',
            'status' => 'Confirmed',
            'notes' => 'Confirmed over phone call',
        ]);

        $convRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('cart.status', AbandonedCart::STATUS_CONVERTED)
            ->assertJsonPath('booking.customer_name', 'Ananya Roy')
            ->assertJsonPath('booking.total_amount', 4500);

        $bookingId = $convRes->json('booking.id');
        $this->assertDatabaseHas('bookings', [
            'id' => $bookingId,
            'route_summary' => 'Kolkata → Mandarmani',
            'status' => 'Confirmed',
        ]);
        $this->assertDatabaseHas('abandoned_carts', [
            'id' => $cart->id,
            'status' => AbandonedCart::STATUS_CONVERTED,
            'converted_booking_id' => $bookingId,
        ]);

        // Second conversion attempt should be rejected cleanly
        $this->actingAs($admin)
            ->postJson("/api/admin/abandoned-carts/{$cart->id}/convert", [
                'customer_name' => 'Ananya Roy',
                'customer_phone' => '9831122334',
                'from_city' => 'Kolkata',
                'to_city' => 'Mandarmani',
                'pickup_location' => 'Salt Lake',
                'drop_location' => 'Mandarmani',
                'total_amount' => 4500,
            ])
            ->assertStatus(422);
    }
}
