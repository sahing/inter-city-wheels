<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LocationDetectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
    }

    public function test_gps_mode_reverse_geocodes_coordinates_via_nominatim(): void
    {
        config([
            'services.osm.enabled' => true,
            'services.osm.throttle' => false,
        ]);

        Http::fake([
            'nominatim.openstreetmap.org/reverse*' => Http::response([
                'lat' => '22.8765856',
                'lon' => '87.7908631',
                'name' => 'Arambagh',
                'display_name' => 'Arambagh, Hooghly, West Bengal, India',
                'address' => [
                    'town' => 'Arambagh',
                    'state' => 'West Bengal',
                ],
            ], 200),
        ]);

        $this->getJson('/api/locations/detect?mode=gps&lat=22.8766&lng=87.7909')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('source', 'gps')
            ->assertJsonPath('location.name', 'Arambagh')
            ->assertJsonPath('location.state', 'West Bengal')
            ->assertJsonPath('location.accuracy', 'precise');
    }

    public function test_gps_mode_falls_back_to_nearest_catalog_city_when_osm_is_off(): void
    {
        config(['services.osm.enabled' => false]);

        $this->getJson('/api/locations/detect?mode=gps&lat=22.5730&lng=88.3640')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('source', 'gps')
            ->assertJsonPath('location.name', 'Kolkata')
            ->assertJsonPath('location.state', 'West Bengal');
    }

    public function test_gps_mode_rejects_missing_or_invalid_coordinates(): void
    {
        $this->getJson('/api/locations/detect?mode=gps')
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'coordinates_required');

        $this->getJson('/api/locations/detect?mode=gps&lat=200&lng=88.36')
            ->assertStatus(422);
    }

    public function test_network_mode_detects_city_from_public_client_ip(): void
    {
        config(['services.geoip.enabled' => true]);

        Http::fake([
            'ipwho.is/103.21.244.0*' => Http::response([
                'success' => true,
                'city' => 'Kolkata',
                'region' => 'West Bengal',
                'latitude' => 22.5726,
                'longitude' => 88.3639,
            ], 200),
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '103.21.244.0'])
            ->getJson('/api/locations/detect?mode=network')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('source', 'network')
            ->assertJsonPath('location.name', 'Kolkata')
            ->assertJsonPath('location.state', 'West Bengal')
            ->assertJsonPath('location.accuracy', 'approximate');
    }

    public function test_network_mode_queries_outbound_ip_for_loopback_and_degrades_when_disabled(): void
    {
        config(['services.geoip.enabled' => true]);

        Http::fake([
            'ipwho.is/' => Http::response([
                'success' => true,
                'city' => 'Daspur',
                'region' => 'West Bengal',
                'latitude' => 22.6076,
                'longitude' => 87.7228,
            ], 200),
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->getJson('/api/locations/detect?mode=network')
            ->assertOk()
            ->assertJsonPath('location.name', 'Daspur');

        config(['services.geoip.enabled' => false]);

        $this->getJson('/api/locations/detect?mode=network')
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'location_undetected');
    }

    public function test_booking_page_exposes_gps_and_network_pickup_options(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('id="btn-detect-pickup-auto"', false)
            ->assertSee("detectActiveBookingLocation('auto')", false)
            ->assertSee('Detect Current Location (GPS / Network)')
            ->assertDontSee('id="btn-detect-pickup-gps"', false)
            ->assertDontSee('id="btn-detect-pickup-network"', false);

        $jsContent = file_get_contents(public_path('js/app.js')) ?: '';
        $this->assertStringContainsString("detectInitialLocation('\${inputId}', 'auto', event)", $jsContent);
        $this->assertStringContainsString('Detect Current Location (GPS / Network)', $jsContent);
    }

    public function test_booking_page_exposes_map_locator_with_eye_toggle_and_calculates_pinned_route_km(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('id="btn-toggle-booking-map"', $html);
        $this->assertStringContainsString('id="booking-map-toggle-icon"', $html);
        $this->assertStringContainsString('id="rental-forms-stage"', $html);
        $this->assertStringContainsString('id="booking-map-locator-panel"', $html);
        $this->assertStringContainsString('id="booking-map-mode-pickup"', $html);
        $this->assertStringContainsString('id="booking-map-mode-drop"', $html);
        $this->assertStringContainsString('id="booking-map-canvas"', $html);
        $this->assertStringContainsString('toggleBookingMapView()', $html);

        $jsContent = file_get_contents(public_path('js/app.js')) ?: '';
        $this->assertStringContainsString('window.toggleBookingMapView', $jsContent);
        $this->assertStringContainsString('window.setBookingMapPinMode', $jsContent);
        $this->assertStringContainsString('window.syncBookingMapPreview', $jsContent);
        $this->assertStringContainsString('handleBookingMapSelect', $jsContent);
        $this->assertStringContainsString('bookingLocatorMap.invalidateSize(false)', $jsContent);
        $this->assertStringContainsString('bookingLocatorLine.getBounds()', $jsContent);
        $this->assertStringContainsString('bookingLocatorMap.fitBounds(routeBounds', $jsContent);
        $this->assertStringContainsString('if (bookingMapViewOpen && typeof window.syncBookingMapPreview === \'function\')', $jsContent);

        // Pinning coordinates resolves via /api/locations/detect and calculates route KM cleanly
        config([
            'services.maps.primary_provider' => 'osm',
            'services.maps.fallback_provider' => 'none',
            'services.osm.enabled' => true,
            'services.osm.throttle' => false,
        ]);

        Http::fake([
            'nominatim.openstreetmap.org/reverse*' => Http::sequence()
                ->push(['lat' => '24.097336', 'lon' => '88.283070', 'display_name' => 'Banjetia, Berhampore, West Bengal, India', 'address' => ['village' => 'Banjetia', 'state' => 'West Bengal']], 200)
                ->push(['lat' => '22.572600', 'lon' => '88.363900', 'display_name' => 'Kolkata, West Bengal, India', 'address' => ['city' => 'Kolkata', 'state' => 'West Bengal']], 200),
            'router.project-osrm.org/route/v1/driving/*' => Http::response([
                'code' => 'Ok',
                'routes' => [[
                    'distance' => 196400.0,
                    'duration' => 14400.0,
                    'geometry' => [
                        'type' => 'LineString',
                        'coordinates' => [
                            [88.28307, 24.097336],
                            [88.25140, 23.85010],
                            [88.39000, 23.42320],
                            [88.36390, 22.57260],
                        ],
                    ],
                ]],
            ], 200),
        ]);

        $pickupPin = $this->getJson('/api/locations/detect?mode=gps&lat=24.097336&lng=88.283070')
            ->assertOk()
            ->assertJsonPath('location.name', 'Banjetia');

        $dropPin = $this->getJson('/api/locations/detect?mode=gps&lat=22.572600&lng=88.363900')
            ->assertOk()
            ->assertJsonPath('location.name', 'Kolkata');

        $routeQuery = [
            'from' => $pickupPin->json('location.name'),
            'to' => $dropPin->json('location.name'),
            'from_lat' => $pickupPin->json('location.latitude'),
            'from_lng' => $pickupPin->json('location.longitude'),
            'to_lat' => $dropPin->json('location.latitude'),
            'to_lng' => $dropPin->json('location.longitude'),
            'trip_type' => 'oneway',
            'fleet' => 'sedan',
            'include_geometry' => 1,
        ];

        $calc = $this->getJson('/api/routes/calculate?'.http_build_query($routeQuery))
            ->assertOk()
            ->assertJsonPath('route.distance_km', 196)
            ->assertJsonPath('route.distance_source', 'coordinates+osrm_route');

        $geom = $calc->json('route.geometry');
        $this->assertIsArray($geom);
        $this->assertCount(4, $geom);
        $this->assertEquals([24.09734, 88.28307], $geom[0]);
        $this->assertEquals([23.8501, 88.2514], $geom[1]);

        // Clearing HTTP cache must still return persisted road geometry from geo_route_cache without extra OSRM calls
        \Illuminate\Support\Facades\Cache::flush();
        $cachedCalc = $this->getJson('/api/routes/calculate?'.http_build_query($routeQuery))
            ->assertOk()
            ->assertJsonPath('route.cached', true);
        $this->assertCount(4, $cachedCalc->json('route.geometry') ?? []);
        Http::assertSentCount(3); // 2 reverse geocodes + 1 OSRM route call total

        // Also verify Google Maps encoded polyline decoding helper
        $decoded = \App\Services\Maps\MapGateway::decodePolyline('_p~iF~ps|U_ulLnnqC_mqNvxq`@');
        $this->assertIsArray($decoded);
        $this->assertCount(3, $decoded);
        $this->assertEquals([38.5, -120.2], $decoded[0]);
    }
}
