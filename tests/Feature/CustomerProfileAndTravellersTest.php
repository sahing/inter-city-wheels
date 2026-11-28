<?php

namespace Tests\Feature;

use App\Models\CustomerTraveller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerProfileAndTravellersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_customer_can_update_profile_phone_number_and_email(): void
    {
        $customer = User::factory()->create([
            'role' => 'customer',
            'name' => 'Aarav Sen',
            'phone' => '9800011111',
            'email' => 'aarav@example.com',
        ]);

        $this->actingAs($customer)->getJson('/api/customer/profile')
            ->assertOk()
            ->assertJsonPath('profile.name', 'Aarav Sen')
            ->assertJsonPath('profile.phone', '9800011111');

        $this->actingAs($customer)->postJson('/api/customer/profile', [
            'name' => 'Aarav Sen Updated',
            'phone' => '+91 98765 43210',
            'email' => 'aarav.updated@example.com',
            'avatar' => '🧔🏻',
        ])->assertOk()
            ->assertJsonPath('profile.name', 'Aarav Sen Updated')
            ->assertJsonPath('profile.phone', '+91 98765 43210')
            ->assertJsonPath('profile.email', 'aarav.updated@example.com');

        $fresh = $customer->fresh();
        $this->assertSame('Aarav Sen Updated', $fresh->name);
        $this->assertSame('+91 98765 43210', $fresh->phone);
        $this->assertSame('aarav.updated@example.com', $fresh->email);
    }

    public function test_customer_can_add_edit_set_default_and_delete_saved_travellers(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $otherCustomer = User::factory()->create(['role' => 'customer']);

        // Create two travellers, second marked as default
        $t1 = $this->actingAs($customer)->postJson('/api/customer/travellers', [
            'name' => 'Riya Sen',
            'phone' => '+91 98111 22222',
            'relation' => 'Spouse',
            'age' => 29,
            'gender' => 'Female',
            'is_default' => true,
        ])->assertStatus(201);
        $t1Id = (int) $t1->json('traveller.id');

        $t2 = $this->actingAs($customer)->postJson('/api/customer/travellers', [
            'name' => 'Rohan Sen',
            'phone' => '+91 98111 33333',
            'relation' => 'Parent',
            'age' => 58,
            'gender' => 'Male',
            'is_default' => true,
        ])->assertStatus(201);
        $t2Id = (int) $t2->json('traveller.id');

        // Default flag moved to t2
        $this->assertFalse((bool) CustomerTraveller::findOrFail($t1Id)->is_default);
        $this->assertTrue((bool) CustomerTraveller::findOrFail($t2Id)->is_default);

        // Update t1 phone and name
        $this->actingAs($customer)->putJson("/api/customer/travellers/{$t1Id}", [
            'name' => 'Riya S.',
            'phone' => '+91 99999 88888',
            'relation' => 'Spouse',
        ])->assertOk()
            ->assertJsonPath('traveller.name', 'Riya S.')
            ->assertJsonPath('traveller.phone', '+91 99999 88888');

        // Another customer cannot edit or delete someone else's traveller
        $this->actingAs($otherCustomer)->putJson("/api/customer/travellers/{$t1Id}", [
            'name' => 'Hacked',
            'phone' => '9999999999',
        ])->assertStatus(404);
        $this->actingAs($otherCustomer)->deleteJson("/api/customer/travellers/{$t1Id}")
            ->assertStatus(404);

        // Owner deletes t1
        $this->actingAs($customer)->deleteJson("/api/customer/travellers/{$t1Id}")
            ->assertOk()
            ->assertJsonCount(1, 'travellers');
    }

    public function test_customer_portal_renders_profile_tab_and_saved_travellers(): void
    {
        $customer = User::factory()->create([
            'role' => 'customer',
            'name' => 'Meera Nair',
            'phone' => '+91 98450 12345',
        ]);
        CustomerTraveller::create([
            'user_id' => $customer->id,
            'name' => 'Vikram Nair',
            'phone' => '+91 98450 99999',
            'relation' => 'Spouse',
            'is_default' => true,
        ]);

        $html = $this->actingAs($customer)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('id="tab-customer-profile"', $html);
        $this->assertStringContainsString('id="customer-profile-form"', $html);
        $this->assertStringContainsString('id="cust-profile-phone"', $html);
        $this->assertStringContainsString('id="customer-traveller-form"', $html);
        $this->assertStringContainsString('Vikram Nair', $html);
        $this->assertStringContainsString('id="cab-saved-travellers-bar"', $html);
    }

    public function test_driver_and_guest_cannot_access_customer_profile_endpoints(): void
    {
        $driver = User::where('role', 'driver')->firstOrFail();

        $this->getJson('/api/customer/profile')->assertStatus(401);
        $this->actingAs($driver)->getJson('/api/customer/profile')->assertStatus(403);
        $this->actingAs($driver)->postJson('/api/customer/travellers', [
            'name' => 'Test',
            'phone' => '9876543210',
        ])->assertStatus(403);
    }

    public function test_ten_digit_indian_numbers_are_uniformly_formatted_to_plus_91(): void
    {
        $customer = User::factory()->create([
            'role' => 'customer',
            'name' => 'Priya Das',
            'phone' => '9812345678',
        ]);

        // 10-digit profile update -> +91 XXXXX XXXXX
        $this->actingAs($customer)->postJson('/api/customer/profile', [
            'name' => 'Priya Das',
            'phone' => '9876543210',
        ])->assertOk()
            ->assertJsonPath('profile.phone', '+91 98765 43210');

        // 11-digit with leading 0 on traveller -> +91 XXXXX XXXXX
        $t1 = $this->actingAs($customer)->postJson('/api/customer/travellers', [
            'name' => 'Amit Das',
            'phone' => '09811122233',
            'relation' => 'Spouse',
        ])->assertStatus(201)
            ->assertJsonPath('traveller.phone', '+91 98111 22233');

        // 12-digit with 91 prefix on traveller update -> +91 XXXXX XXXXX
        $t1Id = (int) $t1->json('traveller.id');
        $this->actingAs($customer)->putJson("/api/customer/travellers/{$t1Id}", [
            'name' => 'Amit Das',
            'phone' => '919988776655',
            'relation' => 'Spouse',
        ])->assertOk()
            ->assertJsonPath('traveller.phone', '+91 99887 76655');
    }

    public function test_route_and_customer_fields_are_not_autofilled_and_checkout_can_save_to_profile_and_passenger_list(): void
    {
        $customer = User::factory()->create([
            'role' => 'customer',
            'name' => 'Ananya Roy',
            'phone' => '+91 98300 11122',
            'email' => 'ananya@example.com',
            'email_verified_at' => now(),
        ]);

        // Bare root must NOT auto-fill Kolkata/Mayapur or prefill passenger details
        $guestHtml = $this->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="rental-from-city"[^>]*value=""/', $guestHtml);
        $this->assertMatchesRegularExpression('/id="rental-to-city"[^>]*value=""/', $guestHtml);
        $this->assertMatchesRegularExpression('/id="rental-rt-from"[^>]*value=""/', $guestHtml);
        $this->assertMatchesRegularExpression('/id="rental-rt-to"[^>]*value=""/', $guestHtml);
        $this->assertMatchesRegularExpression('/id="cab-pickup-address"[^>]*value=""/', $guestHtml);
        $this->assertMatchesRegularExpression('/id="cab-drop-address"[^>]*value=""/', $guestHtml);
        $this->assertMatchesRegularExpression('/id="cab-rider-name"[^>]*value=""/', $guestHtml);
        $this->assertMatchesRegularExpression('/id="cab-rider-phone"[^>]*value=""/', $guestHtml);
        $this->assertMatchesRegularExpression('/id="cab-rider-email"[^>]*value=""/', $guestHtml);
        $this->assertStringNotContainsString('Aditya Sharma', $guestHtml);

        $custHtml = $this->actingAs($customer)->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="cab-rider-name"[^>]*value=""/', $custHtml);
        $this->assertMatchesRegularExpression('/id="cab-rider-phone"[^>]*value=""/', $custHtml);
        $this->assertMatchesRegularExpression('/id="cab-rider-email"[^>]*value=""/', $custHtml);
        $this->assertStringContainsString('id="cab-save-to-profile"', $custHtml);
        $this->assertStringContainsString('id="cab-save-to-passengers"', $custHtml);
        $this->assertStringContainsString('id="cab-save-rider-now-btn"', $custHtml);
        $this->assertStringContainsString('useMyProfileForBooking', $custHtml);

        // Saving entered checkout customer details to both Profile and Passenger List during booking
        $bookRes = $this->actingAs($customer)->postJson('/api/bookings', [
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'from_city' => 'Pune',
            'to_city' => 'Goa',
            'pickup_location' => 'Kothrud Stand, Pune',
            'drop_location' => 'Panaji Bus Hub, Goa',
            'customer_name' => 'Ananya Roy Chatterjee',
            'customer_phone' => '9876501234',
            'customer_email' => 'ananya@example.com',
            'fleet_category' => 'sedan',
            'save_to_profile' => true,
            'save_to_passenger_list' => true,
        ])->assertOk();

        $bookRes->assertJsonPath('saved_profile.name', 'Ananya Roy Chatterjee')
            ->assertJsonPath('saved_profile.phone', '+91 98765 01234')
            ->assertJsonPath('saved_profile.email_verified', true);

        $freshUser = $customer->fresh();
        $this->assertSame('Ananya Roy Chatterjee', $freshUser->name);
        $this->assertSame('+91 98765 01234', $freshUser->phone);
        $this->assertNotNull($freshUser->email_verified_at);

        $this->assertDatabaseHas('customer_travellers', [
            'user_id' => $customer->id,
            'name' => 'Ananya Roy Chatterjee',
            'phone' => '+91 98765 01234',
            'email' => 'ananya@example.com',
        ]);
    }
}
