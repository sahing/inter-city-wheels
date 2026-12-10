<?php

namespace Tests\Feature;

use App\Models\GeoPlaceCache;
use App\Models\MapApiLog;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GeofenceAndRateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Cache::flush();
        Http::preventStrayRequests();
    }

    private function enableWestBengalGeofence(string $mode = 'either_in_region'): void
    {
        PlatformSetting::set('map_geofence_enabled', '1');
        PlatformSetting::set('map_geofence_mode', $mode);
        PlatformSetting::set('map_geofence_label', 'West Bengal');
        PlatformSetting::set('map_geofence_min_lat', '21.40');
        PlatformSetting::set('map_geofence_max_lat', '27.35');
        PlatformSetting::set('map_geofence_min_lng', '85.80');
        PlatformSetting::set('map_geofence_max_lng', '89.90');
        PlatformSetting::set('map_geofence_proximity_lat', '23.50');
        PlatformSetting::set('map_geofence_proximity_lng', '88.25');
    }

    public function test_geofenced_mapbox_search_sends_bbox_and_filters_outside_results(): void
    {
        $this->enableWestBengalGeofence('either_in_region');
        config([
            'services.maps.primary_provider' => 'mapbox',
            'services.maps.fallback_provider' => 'none',
            'services.mapbox.enabled' => true,
            'services.mapbox.access_token' => 'pk.test_geofence_123',
            'services.osm.enabled' => false,
        ]);

        Http::fake([
            'api.mapbox.com/geocoding/v5/mapbox.places/*' => function ($request) {
                $data = $request->data();
                $this->assertArrayHasKey('bbox', $data);
                $this->assertArrayHasKey('proximity', $data);

                return Http::response([
                    'features' => [
                        [
                            'text' => 'Faraway Place',
                            'place_name' => 'Faraway Place, Nagaland, India',
                            'center' => [94.5418, 26.3890], // outside West Bengal lng > 89.90
                            'context' => [['id' => 'region.1', 'text' => 'Nagaland']],
                        ],
                        [
                            'text' => 'Kanapukur',
                            'place_name' => 'Kanapukur, Murshidabad, West Bengal, India',
                            'center' => [88.2950, 24.3010], // inside West Bengal
                            'context' => [['id' => 'region.2', 'text' => 'West Bengal']],
                        ],
                    ],
                ], 200);
            },
        ]);

        $res = $this->getJson('/api/locations/search?q=Kanapukur')->assertOk();
        $names = collect($res->json('locations'))->pluck('name')->all();

        $this->assertContains('Kanapukur', $names);
        $this->assertNotContains('Faraway Place', $names);
        $res->assertJsonPath('geofence_active', true);
    }

    public function test_either_in_region_allows_one_outside_endpoint_and_blocks_both_outside(): void
    {
        $this->enableWestBengalGeofence('either_in_region');
        config([
            'services.maps.primary_provider' => 'mapbox',
            'services.maps.fallback_provider' => 'none',
            'services.mapbox.enabled' => true,
            'services.mapbox.access_token' => 'pk.test_geofence_123',
            'services.osm.enabled' => false,
        ]);

        Http::fake([
            'api.mapbox.com/directions/v5/mapbox/*' => Http::response([
                'code' => 'Ok',
                'routes' => [['distance' => 1520000.0, 'duration' => 90000.0]],
            ], 200),
        ]);

        // 1. Kolkata (inside WB) -> Delhi (outside WB): allowed in either_in_region mode
        $this->getJson('/api/routes/calculate?'.http_build_query([
            'from' => 'Kolkata',
            'to' => 'Delhi',
            'trip_type' => 'oneway',
            'fleet' => 'sedan',
        ]))->assertOk()->assertJsonPath('success', true);

        // 2. Delhi (outside WB) -> Mumbai (outside WB): blocked with 422 outside_service_region
        $this->getJson('/api/routes/calculate?'.http_build_query([
            'from' => 'Delhi',
            'to' => 'Mumbai',
            'trip_type' => 'oneway',
            'fleet' => 'sedan',
        ]))->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'outside_service_region');

        // 3. Booking submission with both endpoints outside is also rejected
        $customer = User::factory()->create(['role' => 'customer']);
        $this->actingAs($customer)->postJson('/api/bookings', [
            'service_type' => 'cab',
            'trip_type' => 'oneway',
            'from_city' => 'Delhi',
            'to_city' => 'Mumbai',
            'pickup_location' => 'Connaught Place',
            'drop_location' => 'Bandra',
            'customer_name' => 'Test Rider',
            'customer_phone' => '9876543210',
            'fleet_category' => 'sedan',
            'payment_mode' => 'cash',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'outside_service_region');
    }

    public function test_both_in_region_blocks_route_when_either_endpoint_is_outside(): void
    {
        $this->enableWestBengalGeofence('both_in_region');

        $this->getJson('/api/routes/calculate?'.http_build_query([
            'from' => 'Kolkata',
            'to' => 'Delhi',
            'trip_type' => 'oneway',
            'fleet' => 'sedan',
        ]))->assertStatus(422)
            ->assertJsonPath('code', 'outside_service_region');
    }

    public function test_either_in_region_search_allows_outside_destination_when_pickup_is_inside(): void
    {
        $this->enableWestBengalGeofence('either_in_region');

        // Without other_lat/other_lng, Delhi (outside WB) is filtered out
        $strictRes = $this->getJson('/api/locations/search?q=Delhi')->assertOk();
        $this->assertFalse(collect($strictRes->json('locations'))->contains(fn (array $loc): bool => ($loc['name'] ?? '') === 'Delhi' && empty($loc['needs_geocode'])));

        // When pickup is inside WB (Kolkata: 22.5726, 88.3639), Delhi is allowed for destination search
        $flexRes = $this->getJson('/api/locations/search?q=Delhi&other_lat=22.5726&other_lng=88.3639')->assertOk();
        $this->assertTrue(collect($flexRes->json('locations'))->contains(fn (array $loc): bool => ($loc['name'] ?? '') === 'Delhi' && empty($loc['needs_geocode'])));
    }

    public function test_exact_geo_place_cache_hit_in_search_is_logged_to_map_api_logs(): void
    {
        GeoPlaceCache::create([
            'query_key' => hash('sha256', 'place|chaltakhali'),
            'query' => 'Chaltakhali',
            'name' => 'Chaltakhali',
            'state' => 'West Bengal',
            'latitude' => 22.62998,
            'longitude' => 88.015785,
            'display_name' => 'Chaltakhali, Amta II, Howrah, West Bengal, India',
            'source_provider' => 'mapbox',
            'resolved_at' => now(),
        ]);

        $this->getJson('/api/locations/search?q=chaltakhali')
            ->assertOk()
            ->assertJsonPath('locations.0.name', 'Chaltakhali');

        $this->assertDatabaseHas('map_api_logs', [
            'provider' => 'db_cache',
            'engine' => 'geo_place_cache',
            'operation' => 'search',
            'status' => MapApiLog::STATUS_CACHE_HIT,
            'query_summary' => 'chaltakhali',
        ]);
    }

    public function test_public_map_endpoints_include_rate_limit_headers_and_admin_can_save_geofence(): void
    {
        $searchRes = $this->getJson('/api/locations/search?q=Kolkata')->assertOk();
        $this->assertNotNull($searchRes->headers->get('X-RateLimit-Limit'));

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/admin/settings/maps', [
            'map_primary_provider' => 'mapbox',
            'map_fallback_provider' => 'osm',
            'map_route_ttl_days' => 30,
            'map_place_ttl_days' => 90,
            'mapbox_enabled' => true,
            'osm_enabled' => true,
            'map_geofence_enabled' => true,
            'map_geofence_mode' => 'either_in_region',
            'map_geofence_label' => 'West Bengal',
            'map_geofence_min_lat' => 21.40,
            'map_geofence_max_lat' => 27.35,
            'map_geofence_min_lng' => 85.80,
            'map_geofence_max_lng' => 89.90,
            'map_geofence_proximity_lat' => 23.50,
            'map_geofence_proximity_lng' => 88.25,
        ])->assertOk()
            ->assertJsonPath('map_settings.map_geofence_enabled', '1')
            ->assertJsonPath('map_settings.map_geofence_mode', 'either_in_region');
    }
}
