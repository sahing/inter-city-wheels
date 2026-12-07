<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class DriverProfileAndLayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_unverified_driver_cannot_go_online(): void
    {
        $driverUser = User::where('role', 'driver')->firstOrFail();
        $driver = Driver::where('phone', $driverUser->phone)->firstOrFail();
        $driver->update(['is_verified' => false, 'is_online' => false]);

        $this->actingAs($driverUser)
            ->postJson('/api/driver/toggle-online')
            ->assertForbidden()
            ->assertJsonPath('success', false);

        $this->assertFalse($driver->fresh()->is_online);
    }

    public function test_driver_can_get_and_update_profile()
    {
        $driverUser = User::where('role', 'driver')->first();
        if (! $driverUser) {
            $driverUser = User::factory()->create([
                'name' => 'Kishore Kumar',
                'email' => 'kishore.driver@intercitywheels.com',
                'role' => 'driver',
                'phone' => '+91 98300 11223',
            ]);
        }

        $driver = Driver::where('phone', $driverUser->phone)->first();
        if (! $driver) {
            $driver = Driver::create([
                'name' => $driverUser->name,
                'phone' => $driverUser->phone,
                'vehicle_model' => 'Maruti Suzuki Ertiga',
                'vehicle_plate' => 'WB 02 AB 1234',
                'fleet_category' => 'suv',
                'rating' => 4.92,
                'trips_count' => 520,
                'wallet_balance' => 12500,
                'is_verified' => true,
                'is_online' => true,
                'avatar' => '👨🏽‍✈️',
            ]);
        }

        // 1. Get Profile API
        $response = $this->actingAs($driverUser)->getJson('/api/driver/profile');
        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'profile' => [
                    'name' => $driver->name,
                    'vehicle_plate' => $driver->vehicle_plate,
                ],
            ]);

        // 2. Update Profile API (including Driving Licence Number)
        $updatePayload = [
            'name' => 'Kishore K. Driver',
            'phone' => '+91 98300 99999',
            'driving_licence_number' => 'wb-0120180012345',
            'avatar' => '👨🏻‍✈️',
        ];

        $updateResponse = $this->actingAs($driverUser)->postJson('/api/driver/profile', $updatePayload);
        $updateResponse->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Driver profile updated successfully.',
            ])
            ->assertJsonPath('profile.driving_licence_number', 'WB-0120180012345');

        $this->assertDatabaseHas('drivers', [
            'id' => $driver->id,
            'name' => 'Kishore K. Driver',
            'vehicle_plate' => $driver->vehicle_plate,
            'driving_licence_number' => 'WB-0120180012345',
            'avatar' => '👨🏻‍✈️',
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $driverUser->id,
            'name' => 'Kishore K. Driver',
            'phone' => '+91 98300 99999',
        ]);

        $this->actingAs($driverUser)->postJson('/api/driver/profile', [
            'vehicle_model' => 'Unapproved Vehicle Change',
            'vehicle_plate' => 'WB 06 XY 9988',
            'fleet_category' => 'prime',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['vehicle_model', 'vehicle_plate', 'fleet_category']);
    }

    public function test_driver_can_toggle_duty_online_status()
    {
        $driverUser = User::where('role', 'driver')->first();
        $driver = Driver::firstOrCreate(
            ['phone' => $driverUser->phone ?? '+91 98220 11920'],
            [
                'name' => $driverUser->name,
                'vehicle_model' => 'Toyota Innova Crysta',
                'vehicle_plate' => 'MH 12 QX 4920',
                'fleet_category' => 'suv',
                'is_online' => true,
                'is_verified' => true,
            ]
        );

        $initialStatus = $driver->is_online;

        $response = $this->actingAs($driverUser)->postJson('/api/driver/toggle-online');
        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'is_online' => ! $initialStatus,
            ]);

        $this->assertDatabaseHas('drivers', [
            'id' => $driver->id,
            'is_online' => ! $initialStatus,
        ]);
    }

    public function test_driver_panel_renders_uniform_navigation_and_edit_profile_modal()
    {
        $driverUser = User::where('role', 'driver')->first();

        $response = $this->actingAs($driverUser)->get('/');
        $response->assertStatus(200);

        // Assert Driver Master Header Banner components & full-page desktop classes
        $response->assertSee('role-driver-mode', false);
        $response->assertSee('driver-active-view', false);
        $response->assertSee('Available Outstation Trips for Driver Bidding', false);
        $response->assertSee('driver-master-banner', false);

        $css = file_get_contents(public_path('css/styles.css')) ?: '';
        $this->assertStringContainsString('#tab-bidding,', $css);
        $this->assertStringContainsString('body.driver-active-view .main-header .header-container', $css);
        $response->assertSee('driver-duty-toggle-pill', false);
        $response->assertSee('openDriverEditProfileModal', false);
        $response->assertSee('Edit Profile', false);
        $response->assertSee('Register Car', false);

        // Assert Uniform Subnav Pills
        $response->assertSee('driver-subnav-bar', false);
        $response->assertSee('Live Bids & Auctions', false);
        $response->assertSee('My Assigned Trips', false);
        $response->assertSee('Wallet & Payouts', false);
        $response->assertSee('Chauffeur Profile & Fleet', false);

        // Assert Driver Profile Pane & Edit Profile Modal
        $response->assertSee('id="tab-driver-profile"', false);
        $response->assertSee('id="driver-profile-licence-display"', false);
        $response->assertSee('id="driver-edit-profile-modal"', false);
        $response->assertSee('id="driver-edit-profile-form"', false);
        $response->assertSee('id="driver-edit-licence"', false);
        $response->assertDontSee('id="driver-edit-model"', false);
        $response->assertSee('submit it for admin approval', false);
        $response->assertSee('id="driver-payout-settings-form"', false);
        $response->assertSee('Save Profile Changes', false);

        // Assert Screen-Wise Driver Trips Dispatch & Prominent OTP Entry UI
        $response->assertSee('id="driver-trips-queue-screen"', false);
        $response->assertSee('id="driver-trip-dispatch-screen"', false);
        $response->assertSee('id="dispatch-call-customer-btn"', false);
        $response->assertSee('id="driver-dispatch-otp-form"', false);
        $response->assertSee('id="driver-dispatch-otp-input"', false);
        $response->assertSee('Call Customer for Exact Location', false);
        $response->assertSee('Verify OTP &amp; Start Trip', false);

        // Assert Mobile-First Driver Console Components
        $response->assertSee('driver-banner-primary-bar', false);
        $response->assertSee('driver-banner-utility-grid', false);
        $response->assertSee('id="bidding-howto-disclosure"', false);
        $response->assertSee('id="driver-auction-search-input"', false);
        $response->assertSee('id="driver-auction-sheet-dialog"', false);
        $response->assertSee('driver-wallet-hero-cell', false);

        // Assert Redesigned My Assigned Trips Queue & Dispatch Screen Workflows
        $response->assertSee('id="driver-trips-howto-disclosure"', false);
        $response->assertSee('id="driver-trip-search-input"', false);
        $response->assertSee('data-no-table-tools="1"', false);
        $response->assertSee('id="driver-trips-refresh-btn"', false);
        $response->assertSee('id="dispatch-map-pickup-btn"', false);
        $response->assertSee('id="dispatch-map-route-btn"', false);
        $response->assertSee('id="driver-dispatch-otp-error"', false);
        $response->assertSee('id="driver-trip-complete-dialog"', false);
    }

    public function test_driver_can_configure_upi_and_bank_payout_details_in_profile(): void
    {
        $driverUser = User::where('role', 'driver')->firstOrFail();
        $driver = Driver::where('phone', $driverUser->phone)->firstOrFail();

        // Reject missing UPI ID when UPI is selected
        $this->actingAs($driverUser)->postJson('/api/driver/profile/payout-details', [
            'preferred_payout_method' => 'upi',
            'payout_upi_id' => '',
        ])->assertStatus(422)->assertJsonValidationErrors(['payout_upi_id']);

        // Reject invalid IFSC when bank is selected
        $this->actingAs($driverUser)->postJson('/api/driver/profile/payout-details', [
            'preferred_payout_method' => 'bank',
            'bank_account_holder' => 'Ramesh Driver',
            'bank_name' => 'SBI',
            'bank_account_number' => '123456789012',
            'bank_ifsc' => 'BADIFSC',
        ])->assertStatus(422)->assertJsonValidationErrors(['bank_ifsc']);

        // Save both UPI and Bank details successfully
        $res = $this->actingAs($driverUser)->postJson('/api/driver/profile/payout-details', [
            'preferred_payout_method' => 'bank',
            'payout_upi_id' => 'ramesh.cab@okaxis',
            'payout_upi_name' => 'Ramesh Patil',
            'bank_account_holder' => 'Ramesh Patil',
            'bank_name' => 'State Bank of India',
            'bank_account_number' => '301245678901',
            'bank_ifsc' => 'sbin0001234',
        ]);

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('profile.preferred_payout_method', 'bank')
            ->assertJsonPath('profile.payout_upi_id', 'ramesh.cab@okaxis')
            ->assertJsonPath('profile.bank_ifsc', 'SBIN0001234');

        $this->assertDatabaseHas('drivers', [
            'id' => $driver->id,
            'preferred_payout_method' => 'bank',
            'payout_upi_id' => 'ramesh.cab@okaxis',
            'bank_name' => 'State Bank of India',
            'bank_ifsc' => 'SBIN0001234',
        ]);
    }

    public function test_admin_can_view_and_update_driver_driving_licence(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();

        $createRes = $this->actingAs($admin)->postJson('/api/admin/users', [
            'name' => 'Arjun Sen',
            'email' => 'arjun.dl@example.com',
            'phone' => '+91 98301 77889',
            'role' => 'driver',
            'password' => 'driverpass123',
            'vehicle_model' => 'Honda City',
            'vehicle_plate' => 'WB 04 DL 1122',
            'fleet_category' => 'prime',
            'driving_licence_number' => 'wb-0420200099887',
        ])->assertStatus(201);

        $userId = (int) $createRes->json('user.id');
        $this->assertDatabaseHas('drivers', [
            'phone' => '+91 98301 77889',
            'driving_licence_number' => 'WB-0420200099887',
        ]);

        $this->actingAs($admin)->putJson("/api/admin/users/{$userId}", [
            'driving_licence_number' => 'dl-0120220055443',
        ])->assertOk()->assertJsonPath('driver.driving_licence_number', 'DL-0120220055443');

        $adminHtml = $this->actingAs($admin)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('id="add-driver-licence"', $adminHtml);
        $this->assertStringContainsString('id="edit-driver-licence"', $adminHtml);
        $this->assertStringContainsString('id="view-user-driver-licence"', $adminHtml);
        $this->assertStringContainsString('DL-0120220055443', $adminHtml);
    }

    public function test_driver_can_upload_profile_image_and_admin_can_view_it_when_checking_driver_profile(): void
    {
        $driverUser = User::where('role', 'driver')->firstOrFail();
        $driver = Driver::where('phone', $driverUser->phone)->firstOrFail();
        $admin = User::where('role', 'admin')->firstOrFail();
        $customer = User::where('role', 'customer')->firstOrFail();

        // Customer cannot upload a driver profile image
        $this->actingAs($customer)
            ->postJson('/api/driver/profile/upload-image', [
                'image' => UploadedFile::fake()->image('hack.jpg', 200, 200),
            ])
            ->assertForbidden();

        // Non-image files are rejected
        $this->actingAs($driverUser)
            ->postJson('/api/driver/profile/upload-image', [
                'image' => UploadedFile::fake()->create('doc.pdf', 50, 'application/pdf'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['image']);

        // Driver uploads a valid profile image
        $uploadRes = $this->actingAs($driverUser)->post('/api/driver/profile/upload-image', [
            'image' => UploadedFile::fake()->image('chauffeur.jpg', 320, 320),
        ], ['Accept' => 'application/json']);

        $uploadRes->assertOk()
            ->assertJsonPath('success', true);

        $avatarUrl = (string) $uploadRes->json('avatar_url');
        $this->assertStringStartsWith('/uploads/driver-avatars/driver-'.$driver->id.'-', $avatarUrl);

        $savedFilePath = public_path(ltrim($avatarUrl, '/'));
        $this->assertFileExists($savedFilePath);

        try {
            $this->assertSame($avatarUrl, $driver->fresh()->avatar);
            $this->assertSame($avatarUrl, $driverUser->fresh()->avatar);

            // Saving other driver profile fields preserves the uploaded photo URL
            $this->actingAs($driverUser)->postJson('/api/driver/profile', [
                'name' => $driver->name,
                'phone' => $driver->phone,
                'avatar' => $avatarUrl,
                'city' => 'Pune',
            ])->assertOk()->assertJsonPath('profile.avatar', $avatarUrl);

            // Driver portal renders the uploaded image instead of raw text
            $driverHtml = $this->actingAs($driverUser)->get('/')->assertOk()->getContent();
            $this->assertStringContainsString('id="driver-edit-photo-input"', $driverHtml);
            $this->assertStringContainsString('<img src="'.$avatarUrl.'"', $driverHtml);

            // Admin checking driver profile via /api/admin/drivers/{id}/profile sees the uploaded image
            $this->actingAs($admin)->getJson("/api/admin/drivers/{$driver->id}/profile")
                ->assertOk()
                ->assertJsonPath('user.avatar', $avatarUrl)
                ->assertJsonPath('driver.avatar', $avatarUrl);

            // Admin checking driver via /api/admin/users/{id} and /api/admin/users sees the uploaded image
            $this->actingAs($admin)->getJson("/api/admin/users/{$driverUser->id}")
                ->assertOk()
                ->assertJsonPath('user.avatar', $avatarUrl)
                ->assertJsonPath('driver.avatar', $avatarUrl);

            $usersList = $this->actingAs($admin)->getJson('/api/admin/users')->assertOk()->json('users');
            $matchedRow = collect($usersList)->firstWhere('id', $driverUser->id);
            $this->assertNotNull($matchedRow);
            $this->assertSame($avatarUrl, $matchedRow['avatar']);
            $this->assertSame($avatarUrl, $matchedRow['driver']['avatar']);

            // Admin view renders the driver photo inspection UI and avatar image in directories
            $adminHtml = $this->actingAs($admin)->get('/')->assertOk()->getContent();
            $this->assertStringContainsString('id="view-user-driver-photo"', $adminHtml);
            $this->assertStringContainsString('id="view-user-driver-photo-link"', $adminHtml);
            $this->assertStringContainsString('<img src="'.$avatarUrl.'"', $adminHtml);

            // Driver can remove/reset the uploaded photo and old file is cleaned up
            $this->actingAs($driverUser)->postJson('/api/driver/profile/upload-image', [
                'remove' => true,
            ])->assertOk()->assertJsonPath('avatar_url', '👨🏽‍✈️');

            $this->assertFileDoesNotExist($savedFilePath);
            $this->assertSame('👨🏽‍✈️', $driver->fresh()->avatar);
            $this->assertSame('👨🏽‍✈️', $driverUser->fresh()->avatar);
        } finally {
            if (is_file($savedFilePath)) {
                @unlink($savedFilePath);
            }
        }
    }
}
