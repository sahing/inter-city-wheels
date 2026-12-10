<?php

namespace Tests\Feature;

use App\Models\DriverVehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UserRegistrationAndOtpLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_customer_can_register_new_account()
    {
        $payload = [
            'name' => 'Aarav Ganguly',
            'email' => 'aarav.ganguly@example.com',
            'phone' => '9831122334',
            'password' => 'securepass123',
            'role' => 'customer',
        ];

        $response = $this->postJson('/register', $payload);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'target_tab' => 'cabs',
            ]);

        $this->assertDatabaseHas('users', [
            'email' => 'aarav.ganguly@example.com',
            'name' => 'Aarav Ganguly',
            'role' => 'customer',
        ]);

        $this->assertAuthenticated();
    }

    public function test_driver_can_register_new_account_with_vehicle()
    {
        $payload = [
            'name' => 'Subhash Chauffeur',
            'email' => 'subhash.driver@example.com',
            'phone' => '9832233445',
            'password' => 'driverpass123',
            'vehicle_model' => 'Toyota Innova Crysta',
            'vehicle_plate' => 'WB 06 QX 7788',
            'fleet_category' => 'suv',
            'seating_capacity' => 7,
            'fuel_type' => 'Diesel',
            'model_year' => 2024,
            'rc_number' => 'RC-WB06-7788',
        ];

        $response = $this->postJson('/driver/register', $payload);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'target_tab' => 'bidding',
            ]);

        $this->assertDatabaseHas('users', [
            'email' => 'subhash.driver@example.com',
            'role' => 'driver',
        ]);

        $this->assertDatabaseHas('drivers', [
            'phone' => '+91 98322 33445',
            'vehicle_model' => 'Toyota Innova Crysta',
            'vehicle_plate' => 'WB 06 QX 7788',
            'is_verified' => false,
            'is_online' => false,
        ]);
        $this->assertDatabaseHas('driver_vehicles', [
            'user_id' => $response->json('user.id'),
            'vehicle_model' => 'Toyota Innova Crysta',
            'vehicle_plate' => 'WB 06 QX 7788',
            'fleet_category' => 'suv',
            'seating_capacity' => 7,
            'fuel_type' => 'Diesel',
            'model_year' => '2024',
            'status' => 'Pending',
            'is_active' => false,
        ]);

        $this->assertAuthenticated();
    }

    public function test_driver_registration_rejects_missing_vehicle_details_without_creating_demo_data(): void
    {
        $this->postJson('/driver/register', [
            'name' => 'No Vehicle Driver',
            'email' => 'no.vehicle@example.com',
            'phone' => '9832233446',
            'password' => 'driverpass123',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors([
                'vehicle_model',
                'vehicle_plate',
                'fleet_category',
                'seating_capacity',
                'fuel_type',
                'model_year',
            ]);

        $this->assertDatabaseMissing('users', ['email' => 'no.vehicle@example.com']);
        $this->assertDatabaseMissing('drivers', ['phone' => '+91 98322 33446']);
    }

    public function test_customer_register_endpoint_refuses_driver_role()
    {
        $this->postJson('/register', [
            'name' => 'Wrong Endpoint',
            'email' => 'wrong.endpoint@example.com',
            'phone' => '9832233499',
            'password' => 'driverpass123',
            'role' => 'driver',
        ])->assertStatus(422);

        $this->assertDatabaseMissing('users', ['email' => 'wrong.endpoint@example.com']);
    }

    public function test_dedicated_login_portals_and_clean_customer_popup_render()
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Customer Sign In')
            ->assertDontSee('onclick="selectLoginRole(\'driver\')"', false)
            ->assertDontSee('onclick="selectLoginRole(\'admin\')"', false)
            ->assertDontSee('id="signup-driver-fields"', false);

        $this->get('/login')->assertOk()->assertSee('Customer Sign In');
        $this->get('/driver')
            ->assertOk()
            ->assertSee('Driver Partner')
            ->assertSee('portal-auth-driver', false)
            ->assertSee('/driver/register', false)
            ->assertSee('name="vehicle_model"', false)
            ->assertSee('name="vehicle_plate"', false)
            ->assertSee('name="fleet_category"', false)
            ->assertSee('name="seating_capacity"', false)
            ->assertSee('name="fuel_type"', false)
            ->assertSee('name="model_year"', false)
            ->assertSee('id="portal-veh-photo-input"', false)
            ->assertSee('id="portal-veh-cropper-box"', false)
            ->assertSee('id="portal-veh-crop-canvas"', false)
            ->assertSee('id="portal-veh-crop-attach-btn"', false)
            ->assertDontSee('value="Toyota Innova Crysta"', false);
        $this->get('/admin')->assertOk()->assertSee('Platform Admin Sign In')->assertDontSee('portal-signup-form', false);
    }

    public function test_driver_and_admin_login_endpoints_enforce_their_roles()
    {
        $this->postJson('/driver/login', [
            'email' => 'customer@intercitywheels.com',
            'password' => 'password123',
        ])->assertStatus(422);

        $this->postJson('/driver/login', [
            'email' => 'driver@intercitywheels.com',
            'password' => 'password123',
        ])->assertOk()->assertJsonPath('target_tab', 'bidding');

        $this->postJson('/logout')->assertOk();

        $this->postJson('/admin/login', [
            'email' => 'driver@intercitywheels.com',
            'password' => 'password123',
        ])->assertStatus(422);

        $this->postJson('/admin/login', [
            'email' => 'admin@intercitywheels.com',
            'password' => 'password123',
        ])->assertOk()->assertJsonPath('target_tab', 'admin');
    }

    public function test_mobile_otp_can_be_dispatched_and_shows_otp_in_demo_mode()
    {
        $phone = '9876543210';

        $response = $this->postJson('/auth/send-otp', [
            'phone' => $phone,
            'role' => 'customer',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'message',
                'phone',
                'otp',
                'display_otp',
                'sms_sent',
                'is_demo',
            ]);

        $otp = $response->json('otp');
        $this->assertNotEmpty($otp);
        $this->assertEquals(4, strlen($otp));
    }

    public function test_fast2sms_api_is_called_when_key_is_provided()
    {
        config(['services.fast2sms.api_key' => 'test_fast2sms_key_123']);

        Http::fake([
            'https://www.fast2sms.com/dev/bulkV2' => Http::response([
                'return' => true,
                'request_id' => 'v2_req_9988',
                'message' => ['SMS sent successfully.'],
            ], 200),
        ]);

        $response = $this->postJson('/auth/send-otp', [
            'phone' => '9876543210',
            'role' => 'customer',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'sms_sent' => true,
                'is_demo' => false,
            ]);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://www.fast2sms.com/dev/bulkV2' &&
                $request->hasHeader('authorization', 'test_fast2sms_key_123');
        });
    }

    public function test_user_can_verify_otp_and_login()
    {
        $phone = '9839988776';

        // 1. Send OTP
        $sendResponse = $this->postJson('/auth/send-otp', ['phone' => $phone]);
        $sendResponse->assertStatus(200);
        $otp = $sendResponse->json('otp');

        // 2. Verify with correct OTP
        $verifyResponse = $this->postJson('/auth/verify-otp', [
            'phone' => $phone,
            'otp' => $otp,
            'role' => 'customer',
        ]);

        $verifyResponse->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'phone' => '+91 98399 88776',
        ]);
    }

    public function test_otp_cannot_create_a_driver_without_vehicle_details(): void
    {
        $phone = '9839988777';
        $sendResponse = $this->postJson('/auth/send-otp', [
            'phone' => $phone,
            'role' => 'driver',
        ])->assertOk();

        $this->postJson('/auth/verify-otp', [
            'phone' => $phone,
            'otp' => $sendResponse->json('otp'),
            'role' => 'driver',
        ])->assertUnprocessable()
            ->assertJsonPath('success', false);

        $this->assertDatabaseMissing('users', ['phone' => '+91 98399 88777']);
        $this->assertDatabaseMissing('drivers', ['phone' => '+91 98399 88777']);
    }

    public function test_invalid_otp_fails_with_proper_error()
    {
        $phone = '9839988776';

        $this->postJson('/auth/send-otp', ['phone' => $phone]);

        $verifyResponse = $this->postJson('/auth/verify-otp', [
            'phone' => $phone,
            'otp' => '999999', // wrong OTP
        ]);

        $verifyResponse->assertStatus(422)
            ->assertJson([
                'success' => false,
                'code' => 'otp_invalid',
            ])
            ->assertJsonPath('attempts_left', 4);

        $this->assertGuest();
    }

    public function test_modal_renders_sign_up_and_mobile_otp_options()
    {
        $response = $this->get('/');
        $response->assertStatus(200);

        // Assert Sign In & Sign Up toggle buttons
        $response->assertSee('tab-btn-signin', false);
        $response->assertSee('tab-btn-signup', false);
        $response->assertSee('Create Account', false);

        // Assert Mobile OTP Sign In View
        $response->assertSee('method-btn-otp', false);
        $response->assertSee('Mobile OTP Login', false);
        $response->assertSee('otp-request-form', false);
        $response->assertSee('Fast2SMS', false);
        $response->assertSee('otp-live-preview-box', false);

        // Assert Registration Form
        $response->assertSee('auth-signup-form', false);
        $response->assertSee('signup-name', false);
        $response->assertSee('signup-phone', false);
        $response->assertSee('signup-email', false);
        $response->assertSee('signup-password', false);
    }

    public function test_driver_registration_can_upload_crop_and_compress_car_photo_under_30kb(): void
    {
        $savedPath = null;
        try {
            $largeCarPhoto = UploadedFile::fake()->image('driver-car.jpg', 1200, 900);

            $response = $this->post('/driver/register', [
                'name' => 'Rohan Partner',
                'email' => 'rohan.photo.driver@example.com',
                'phone' => '9811122233',
                'password' => 'driverpass123',
                'vehicle_model' => 'Hyundai Aura',
                'vehicle_plate' => 'MH 14 RX 9090',
                'fleet_category' => 'sedan',
                'seating_capacity' => 4,
                'fuel_type' => 'CNG',
                'model_year' => 2024,
                'crop_x' => 100,
                'crop_y' => 75,
                'crop_w' => 800,
                'crop_h' => 500,
                'photos' => [$largeCarPhoto],
            ], [
                'Accept' => 'application/json',
            ]);

            $response->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('target_tab', 'bidding');

            $vehicle = DriverVehicle::where('vehicle_plate', 'MH 14 RX 9090')->firstOrFail();
            $photos = $vehicle->photoUrls();
            $this->assertCount(1, $photos);
            $this->assertStringStartsWith('/uploads/driver-vehicles/', $photos[0]);

            $savedPath = public_path(ltrim($photos[0], '/'));
            $this->assertFileExists($savedPath);
            $this->assertLessThanOrEqual(30720, filesize($savedPath));
        } finally {
            if ($savedPath && is_file($savedPath)) {
                @unlink($savedPath);
            }
        }
    }
}
