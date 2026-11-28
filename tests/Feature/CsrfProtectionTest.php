<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P0-3 — CSRF is enforced on browser-reachable state-changing routes.
 *
 * Laravel's CSRF middleware short-circuits when the app reports itself as
 * running unit tests, so these tests switch the app environment for the request
 * to observe the real behaviour instead of the test shortcut.
 */
class CsrfProtectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function actingAsRealBrowserApp(): void
    {
        // Disables the "running unit tests" bypass inside ValidateCsrfToken.
        $this->app['env'] = 'production';
    }

    public function test_api_post_without_a_token_is_rejected(): void
    {
        $this->actingAsRealBrowserApp();

        $this->actingAs(User::where('role', 'customer')->firstOrFail())->postJson('/api/bookings', [
            'service_type' => 'cab',
            'from_city' => 'Pune',
            'to_city' => 'Goa',
            'pickup_location' => 'Baner',
            'customer_name' => 'No Token',
            'customer_phone' => '+91 90000 12345',
        ])->assertStatus(419);
    }

    public function test_login_post_without_a_token_is_rejected(): void
    {
        $this->actingAsRealBrowserApp();

        $this->postJson('/login', [
            'email' => 'customer@intercitywheels.com',
            'password' => 'password123',
        ])->assertStatus(419);
    }

    public function test_admin_write_without_a_token_is_rejected(): void
    {
        $this->actingAsRealBrowserApp();

        $admin = User::where('role', 'admin')->firstOrFail();

        $this->actingAs($admin)
            ->postJson('/api/admin/settings/toggle-feature', ['enabled' => true])
            ->assertStatus(419);
    }

    public function test_request_with_a_valid_token_is_accepted(): void
    {
        $this->actingAsRealBrowserApp();

        $customer = User::where('role', 'customer')->firstOrFail();

        $this->actingAs($customer)
            ->withSession(['_token' => 'known-token'])
            ->withHeader('X-CSRF-TOKEN', 'known-token')
            ->postJson('/api/bookings', [
                'service_type' => 'cab',
                'trip_type' => 'oneway',
                'from_city' => 'Pune',
                'to_city' => 'Goa',
                'pickup_location' => 'Baner',
                'drop_location' => 'Panjim',
                'customer_name' => 'With Token',
                'customer_phone' => '+91 90000 12346',
            ])->assertStatus(200);
    }

    public function test_home_page_ships_a_csrf_meta_tag_for_the_spa(): void
    {
        $this->get('/')
            ->assertStatus(200)
            ->assertSee('name="csrf-token"', false);
    }

    public function test_csrf_token_endpoint_refreshes_session_token_for_manual_upi_booking(): void
    {
        $this->actingAsRealBrowserApp();

        $customer = User::where('role', 'customer')->firstOrFail();

        // Stale token rejected with 419
        $this->actingAs($customer)
            ->withSession(['_token' => 'fresh-session-token'])
            ->withHeader('X-CSRF-TOKEN', 'stale-token')
            ->postJson('/api/bookings', [
                'service_type' => 'cab',
                'trip_type' => 'oneway',
                'from_city' => 'Pune',
                'to_city' => 'Goa',
                'pickup_location' => 'Baner',
                'drop_location' => 'Panjim',
                'customer_name' => 'Manual UPI Rider',
                'customer_phone' => '+91 90000 12346',
                'payment_mode' => 'full_online',
                'payment_channel' => 'manual_upi',
                'upi_utr' => 'UTR99887766',
            ])->assertStatus(419);

        // /api/csrf-token returns the active session token, which succeeds for Manual UPI full payment
        $tokenRes = $this->actingAs($customer)
            ->withSession(['_token' => 'fresh-session-token'])
            ->getJson('/api/csrf-token')
            ->assertOk()
            ->assertJsonPath('success', true);

        $freshToken = (string) $tokenRes->json('csrf_token');
        $this->assertNotSame('', $freshToken);

        $this->actingAs($customer)
            ->withSession(['_token' => $freshToken])
            ->withHeader('X-CSRF-TOKEN', $freshToken)
            ->postJson('/api/bookings', [
                'service_type' => 'cab',
                'trip_type' => 'oneway',
                'from_city' => 'Pune',
                'to_city' => 'Goa',
                'pickup_location' => 'Baner',
                'drop_location' => 'Panjim',
                'customer_name' => 'Manual UPI Rider',
                'customer_phone' => '+91 90000 12346',
                'payment_mode' => 'full_online',
                'payment_channel' => 'manual_upi',
                'upi_utr' => 'UTR99887766',
            ])->assertOk()
            ->assertJsonPath('booking.payment_gateway', 'upi_manual')
            ->assertJsonPath('booking.upi_utr', 'UTR99887766');

        $jsContent = file_get_contents(public_path('js/app.js')) ?: '';
        $this->assertStringContainsString('refreshCsrfToken', $jsContent);
        $this->assertStringContainsString('response.status === 419', $jsContent);
    }
}
