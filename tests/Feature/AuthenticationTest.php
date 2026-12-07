<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_customer_can_login_via_json_request(): void
    {
        $response = $this->postJson('/login', [
            'email' => 'customer@intercitywheels.com',
            'password' => 'password123',
            'role' => 'customer',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'user' => [
                'email' => 'customer@intercitywheels.com',
                'role' => 'customer',
            ],
        ]);
        $response->assertJsonStructure(['success', 'message', 'redirect_url', 'user', 'target_tab']);
        $this->assertAuthenticated();
    }

    public function test_customer_can_login_via_standard_form_post(): void
    {
        $response = $this->post('/login', [
            'email' => 'customer@intercitywheels.com',
            'password' => 'password123',
            'role' => 'customer',
        ]);

        $response->assertStatus(302);
        $response->assertRedirect('/');
        $this->assertAuthenticated();
    }

    public function test_invalid_login_credentials_returns_error(): void
    {
        $response = $this->postJson('/login', [
            'email' => 'customer@intercitywheels.com',
            'password' => 'wrongpassword',
            'role' => 'customer',
        ]);

        $response->assertStatus(422);
        $response->assertJson([
            'success' => false,
            'message' => 'Invalid email or password. Please verify your credentials.',
        ]);
        $this->assertGuest();
    }

    public function test_quick_demo_login_authenticates_requested_role(): void
    {
        $response = $this->postJson('/login/quick-demo', [
            'role' => 'admin',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'user' => [
                'role' => 'admin',
            ],
            'target_tab' => 'admin',
        ]);
        $this->assertAuthenticated();
        $this->assertEquals('admin', Auth::user()->role);
    }

    public function test_user_can_logout_via_post_and_session_cleared(): void
    {
        $user = User::where('role', 'customer')->first();
        $this->actingAs($user);
        $this->assertAuthenticated();

        $response = $this->post('/logout');
        $response->assertStatus(302);
        $response->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_user_can_logout_via_json_request(): void
    {
        $user = User::where('role', 'customer')->first();
        $this->actingAs($user);
        $this->assertAuthenticated();

        $response = $this->postJson('/logout');
        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'message' => 'Successfully logged out.',
        ]);
        $this->assertGuest();
    }

    public function test_user_can_logout_via_get_request(): void
    {
        $user = User::where('role', 'customer')->first();
        $this->actingAs($user);
        $this->assertAuthenticated();

        $response = $this->get('/logout');
        $response->assertStatus(302);
        $response->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_admin_and_driver_logins_redirect_directly_to_their_role_dashboards(): void
    {
        $adminJson = $this->postJson('/admin/login', [
            'email' => 'admin@intercitywheels.com',
            'password' => 'password123',
        ]);
        $adminJson->assertOk()
            ->assertJsonPath('target_tab', 'admin')
            ->assertJsonPath('redirect_url', route('home', ['tab' => 'admin']));

        $this->post('/logout');

        $adminForm = $this->post('/admin/login', [
            'email' => 'admin@intercitywheels.com',
            'password' => 'password123',
        ]);
        $adminForm->assertRedirect(route('home', ['tab' => 'admin']));

        $this->post('/logout');

        $driverJson = $this->postJson('/driver/login', [
            'email' => 'driver@intercitywheels.com',
            'password' => 'password123',
        ]);
        $driverJson->assertOk()
            ->assertJsonPath('target_tab', 'bidding')
            ->assertJsonPath('redirect_url', route('home', ['tab' => 'bidding']));

        $this->post('/logout');

        $driverForm = $this->post('/driver/login', [
            'email' => 'driver@intercitywheels.com',
            'password' => 'password123',
        ]);
        $driverForm->assertRedirect(route('home', ['tab' => 'bidding']));

        $js = file_get_contents(public_path('js/app.js')) ?: '';
        $this->assertStringContainsString("if (activeRole === 'admin' || activeRole === 'driver')", $js);
        $this->assertStringContainsString("buildSameOriginAuthUrl(data.redirect_url, data.target_tab)", $js);
    }

    public function test_bottom_dock_and_footer_show_role_relevant_login_buttons_and_smooth_css(): void
    {
        $guestPage = $this->get('/');
        $guestPage->assertOk()
            ->assertSee('id="mobile-dock-btn-login"', false)
            ->assertSee('id="mobile-dock-btn-driver-login"', false)
            ->assertSee('id="footer-btn-customer-login"', false)
            ->assertSee('id="footer-btn-driver-login"', false);

        $customer = User::where('role', 'customer')->firstOrFail();
        $this->actingAs($customer)->get('/')
            ->assertOk()
            ->assertDontSee('id="mobile-dock-btn-login"', false)
            ->assertDontSee('id="footer-btn-customer-login"', false)
            ->assertSee('id="footer-btn-driver-login"', false);

        $driver = User::where('role', 'driver')->firstOrFail();
        $this->actingAs($driver)->get('/')
            ->assertOk()
            ->assertDontSee('id="mobile-dock-btn-login"', false)
            ->assertDontSee('id="mobile-dock-btn-driver-login"', false)
            ->assertDontSee('id="footer-btn-driver-login"', false);

        $css = file_get_contents(public_path('css/styles.css')) ?: '';
        $this->assertStringContainsString('@keyframes fadeInSmooth', $css);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $css);
    }
}
