<?php

namespace Tests\Feature;

use App\Models\GeoPlaceCache;
use App\Models\GeoRouteCache;
use App\Models\MapApiLog;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\LocationDetectionService;
use App\Services\Maps\Contracts\MapProviderInterface;
use App\Services\Maps\MapGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ModularMapProvidersAndLogsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
    }

    private function createAdmin(): User
    {
        return User::create([
            'name' => 'Map Admin',
            'email' => 'map.admin@example.com',
            'phone' => '9876501111',
            'password' => bcrypt('Pass@1234'),
            'role' => 'admin',
        ]);
    }

    public function test_mapbox_geocoding_persists_to_db_cache_and_logs_api_vs_cache_hit(): void
    {
        config([
            'services.maps.primary_provider' => 'mapbox',
            'services.maps.fallback_provider' => 'none',
            'services.mapbox.enabled' => true,
            'services.mapbox.access_token' => 'pk.test_mapbox_token_123',
            'services.osm.enabled' => false,
        ]);

        Http::fake([
            'api.mapbox.com/geocoding/v5/mapbox.places/*' => Http::response([
                'features' => [[
                    'text' => 'Arambagh',
                    'place_name' => 'Arambagh, West Bengal, India',
                    'center' => [87.8561, 22.8744],
                    'place_type' => ['place'],
                    'context' => [
                        ['id' => 'region.123', 'text' => 'West Bengal'],
                    ],
                ]],
            ], 200),
        ]);

        // 1. First search hits Mapbox API, caches in geo_place_cache, and logs billable call
        $res1 = $this->getJson('/api/locations/search?q=Arambagh');
        $res1->assertOk()->assertJsonPath('success', true);

        $mapboxPlace = collect($res1->json('locations'))
            ->first(fn (array $place): bool => ($place['badge'] ?? null) === 'Mapbox');

        $this->assertNotNull($mapboxPlace);
        $this->assertEqualsWithDelta(22.8744, $mapboxPlace['latitude'], 0.0001);
        $this->assertEqualsWithDelta(87.8561, $mapboxPlace['longitude'], 0.0001);

        $this->assertDatabaseHas('geo_place_cache', [
            'name' => 'Arambagh',
            'source_provider' => 'mapbox',
        ]);

        $this->assertDatabaseHas('map_api_logs', [
            'provider' => 'mapbox',
            'engine' => 'mapbox_geocoding',
            'operation' => 'search',
            'status' => MapApiLog::STATUS_SUCCESS,
            'is_billable' => 1,
            'cache_hit' => 0,
        ]);

        // 2. Clear volatile HTTP cache; second search must read DB cache without hitting Mapbox
        Cache::flush();
        $res2 = $this->getJson('/api/locations/search?q=Arambagh');
        $res2->assertOk();

        Http::assertSentCount(1);
    }

    public function test_mapbox_route_distance_is_cached_in_db_and_reused_without_api_call(): void
    {
        config([
            'services.maps.primary_provider' => 'mapbox',
            'services.maps.fallback_provider' => 'osm',
            'services.mapbox.enabled' => true,
            'services.mapbox.access_token' => 'pk.test_mapbox_token_123',
            'services.osm.enabled' => false,
        ]);

        Http::fake([
            'api.mapbox.com/directions/v5/mapbox/driving/*' => Http::response([
                'code' => 'Ok',
                'routes' => [[
                    'distance' => 134600.0,
                    'duration' => 9600.0,
                ]],
            ], 200),
        ]);

        $query = http_build_query([
            'from' => 'Arambagh',
            'to' => 'Digha',
            'from_lat' => 22.8744,
            'from_lng' => 87.8561,
            'to_lat' => 21.6266,
            'to_lng' => 87.5074,
            'trip_type' => 'oneway',
            'fleet' => 'sedan',
        ]);

        // 1. First quote calls Mapbox Directions API
        $first = $this->getJson('/api/routes/calculate?'.$query)->assertOk();
        $first->assertJsonPath('route.distance_km', 135)
            ->assertJsonPath('route.estimated_time', '2h 40m')
            ->assertJsonPath('route.distance_source', 'coordinates+mapbox_route')
            ->assertJsonPath('route.cached', false);

        $this->assertDatabaseHas('geo_route_cache', [
            'distance_km' => 135,
            'duration_min' => 160,
            'engine' => 'mapbox',
        ]);

        $this->assertDatabaseHas('map_api_logs', [
            'provider' => 'mapbox',
            'engine' => 'mapbox_directions',
            'operation' => 'route',
            'status' => MapApiLog::STATUS_SUCCESS,
            'is_billable' => 1,
            'distance_km' => 135,
        ]);

        // 2. Flush volatile cache and even turn Mapbox off: DB cache still answers with 0 API calls
        Cache::flush();
        config(['services.mapbox.enabled' => false]);

        $second = $this->getJson('/api/routes/calculate?'.$query)->assertOk();
        $second->assertJsonPath('route.distance_km', 135)
            ->assertJsonPath('route.cached', true);

        Http::assertSentCount(1);

        $this->assertDatabaseHas('map_api_logs', [
            'provider' => 'db_cache',
            'engine' => 'mapbox',
            'operation' => 'route',
            'status' => MapApiLog::STATUS_CACHE_HIT,
            'is_billable' => 0,
            'cache_hit' => 1,
        ]);
    }

    public function test_primary_provider_failure_logs_error_and_falls_back_to_secondary_provider(): void
    {
        config([
            'services.maps.primary_provider' => 'mapbox',
            'services.maps.fallback_provider' => 'osm',
            'services.mapbox.enabled' => true,
            'services.mapbox.access_token' => 'pk.test_mapbox_token_123',
            'services.osm.enabled' => true,
            'services.osm.throttle' => false,
        ]);

        Http::fake([
            'api.mapbox.com/*' => Http::response(['message' => 'Rate limit exceeded'], 429),
            'router.project-osrm.org/*' => Http::response([
                'code' => 'Ok',
                'routes' => [['distance' => 128000.0, 'duration' => 8100.0]],
            ], 200),
        ]);

        $res = $this->getJson('/api/routes/calculate?'.http_build_query([
            'from' => 'Arambagh',
            'to' => 'Digha',
            'from_lat' => 22.8744,
            'from_lng' => 87.8561,
            'to_lat' => 21.6266,
            'to_lng' => 87.5074,
            'fleet' => 'sedan',
        ]))->assertOk();

        $res->assertJsonPath('route.distance_km', 128)
            ->assertJsonPath('route.distance_source', 'coordinates+osrm_route');

        $this->assertDatabaseHas('map_api_logs', [
            'provider' => 'mapbox',
            'operation' => 'route',
            'status' => MapApiLog::STATUS_FAILED,
            'http_status' => 429,
            'is_billable' => 1,
        ]);
        $this->assertDatabaseHas('map_api_logs', [
            'provider' => 'osm',
            'engine' => 'osrm',
            'operation' => 'route',
            'status' => MapApiLog::STATUS_SUCCESS,
            'is_billable' => 1,
            'distance_km' => 128,
        ]);
    }

    public function test_google_maps_provider_is_modularly_pluggable_and_cached(): void
    {
        config([
            'services.maps.primary_provider' => 'google',
            'services.maps.fallback_provider' => 'none',
            'services.google_maps.enabled' => true,
            'services.google_maps.api_key' => 'AIzaSyTestGoogleKey',
            'services.osm.enabled' => false,
        ]);

        Http::fake([
            'maps.googleapis.com/maps/api/directions/json*' => Http::response([
                'status' => 'OK',
                'routes' => [[
                    'legs' => [[
                        'distance' => ['value' => 142300],
                        'duration' => ['value' => 10200],
                    ]],
                ]],
            ], 200),
        ]);

        $res = $this->getJson('/api/routes/calculate?'.http_build_query([
            'from' => 'Arambagh',
            'to' => 'Digha',
            'from_lat' => 22.8744,
            'from_lng' => 87.8561,
            'to_lat' => 21.6266,
            'to_lng' => 87.5074,
            'fleet' => 'sedan',
        ]))->assertOk();

        $res->assertJsonPath('route.distance_km', 142)
            ->assertJsonPath('route.distance_source', 'coordinates+google_route');

        $this->assertDatabaseHas('geo_route_cache', [
            'distance_km' => 142,
            'engine' => 'google',
        ]);
        $this->assertDatabaseHas('map_api_logs', [
            'provider' => 'google',
            'engine' => 'google_directions',
            'status' => MapApiLog::STATUS_SUCCESS,
        ]);
    }

    public function test_reverse_geocoding_caches_coordinates_in_db(): void
    {
        config([
            'services.maps.primary_provider' => 'mapbox',
            'services.maps.fallback_provider' => 'none',
            'services.mapbox.enabled' => true,
            'services.mapbox.access_token' => 'pk.test_mapbox_token_123',
        ]);

        Http::fake([
            'api.mapbox.com/geocoding/v5/mapbox.places/*' => Http::response([
                'features' => [[
                    'text' => 'Murshidabad',
                    'place_name' => 'Murshidabad, West Bengal, India',
                    'center' => [88.2800, 24.1750],
                    'context' => [
                        ['id' => 'region.1', 'text' => 'West Bengal'],
                    ],
                ]],
            ], 200),
        ]);

        $detector = app(LocationDetectionService::class);
        $first = $detector->detectFromCoordinates(24.1750, 88.2800);
        $second = $detector->detectFromCoordinates(24.1750, 88.2800);

        $this->assertSame('Murshidabad', $first['name'] ?? null);
        $this->assertSame('Murshidabad', $second['name'] ?? null);
        Http::assertSentCount(1);

        $this->assertDatabaseHas('map_api_logs', [
            'provider' => 'mapbox',
            'operation' => 'reverse',
            'status' => MapApiLog::STATUS_SUCCESS,
            'is_billable' => 1,
        ]);
        $this->assertDatabaseHas('map_api_logs', [
            'provider' => 'db_cache',
            'operation' => 'reverse',
            'status' => MapApiLog::STATUS_CACHE_HIT,
            'is_billable' => 0,
        ]);
    }

    public function test_custom_driver_can_be_registered_on_map_gateway_without_modifying_pricing(): void
    {
        $customDriver = new class implements MapProviderInterface
        {
            public function key(): string { return 'custom'; }
            public function label(): string { return 'Custom Map Engine'; }
            public function routeEngine(): string { return 'custom'; }
            public function geocodeSourceKey(): string { return 'custom_geocode'; }
            public function routeSourceSuffix(): string { return 'custom_route'; }
            public function badgeLabel(): string { return 'Custom'; }
            public function geocodingEnabled(): bool { return true; }
            public function routingEnabled(): bool { return true; }

            public function search(string $query, int $limit = 5): array
            {
                return ['ok' => true, 'places' => [], 'engine' => 'custom', 'endpoint' => '/custom', 'http_status' => 200, 'latency_ms' => 1, 'error' => null];
            }

            public function reverse(float $lat, float $lng): array
            {
                return ['ok' => true, 'place' => null, 'engine' => 'custom', 'endpoint' => '/custom', 'http_status' => 200, 'latency_ms' => 1, 'error' => null];
            }

            public function route(float $fromLat, float $fromLng, float $toLat, float $toLng): array
            {
                return [
                    'ok' => true,
                    'route' => ['distance_km' => 99, 'duration_min' => 110, 'engine' => 'custom', 'profile' => 'driving'],
                    'engine' => 'custom_directions',
                    'endpoint' => '/custom/route',
                    'http_status' => 200,
                    'latency_ms' => 5,
                    'error' => null,
                ];
            }
        };

        PlatformSetting::set('map_primary_provider', 'custom');
        PlatformSetting::set('map_fallback_provider', 'none');

        $gateway = new MapGateway(providers: [$customDriver]);
        $result = $gateway->route(22.5726, 88.3639, 24.1750, 88.2800, 'Kolkata', 'Murshidabad');

        $this->assertNotNull($result);
        $this->assertSame(99, $result['distance_km']);
        $this->assertSame('custom', $result['engine']);
        $this->assertSame(1, GeoRouteCache::count());
    }

    public function test_admin_can_configure_map_providers_and_inspect_or_clear_api_logs(): void
    {
        $admin = $this->createAdmin();
        $customer = User::create([
            'name' => 'Non Admin',
            'email' => 'customer.map@example.com',
            'phone' => '9876502222',
            'password' => bcrypt('Pass@1234'),
            'role' => 'customer',
        ]);

        // Non-admin cannot access map settings or logs
        $this->actingAs($customer)->postJson('/api/admin/settings/maps', [])->assertStatus(403);
        $this->actingAs($customer)->getJson('/api/admin/settings/maps/logs')->assertStatus(403);

        // Admin saves Mapbox primary + OSM fallback + secret token
        $saveRes = $this->actingAs($admin)->postJson('/api/admin/settings/maps', [
            'map_primary_provider' => 'mapbox',
            'map_fallback_provider' => 'osm',
            'map_db_cache_enabled' => true,
            'map_route_ttl_days' => 45,
            'map_place_ttl_days' => 120,
            'map_log_cache_hits' => true,
            'osm_enabled' => true,
            'mapbox_enabled' => true,
            'mapbox_profile' => 'driving-traffic',
            'mapbox_access_token' => 'pk.eyJ1IjoiYWRtaW50ZXN0Iiwia2V5IjoiMTIzNCJ9',
            'google_maps_enabled' => false,
        ])->assertOk();

        $saveRes->assertJsonPath('map_settings.map_primary_provider', 'mapbox')
            ->assertJsonPath('map_settings.mapbox_token_configured', '1')
            ->assertJsonMissing(['mapbox_access_token' => 'pk.eyJ1IjoiYWRtaW50ZXN0Iiwia2V5IjoiMTIzNCJ9']);

        // Secret token is stored server-side and never leaked into HTML or allAdminSettings
        $allSettings = PlatformSetting::allAdminSettings();
        $this->assertArrayNotHasKey('mapbox_access_token', $allSettings);
        $this->assertSame('1', $allSettings['mapbox_token_configured']);

        $adminHtml = $this->actingAs($admin)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('id="admin-system-panel-maps"', $adminHtml);
        $this->assertStringContainsString('id="admin-map-logs-table"', $adminHtml);
        $this->assertStringNotContainsString('pk.eyJ1IjoiYWRtaW50ZXN0Iiwia2V5IjoiMTIzNCJ9', $adminHtml);

        // Admin probes Mapbox live API and inspects logs
        Http::fake([
            'api.mapbox.com/directions/v5/mapbox/driving-traffic/*' => Http::response([
                'code' => 'Ok',
                'routes' => [['distance' => 198400.0, 'duration' => 15000.0]],
            ], 200),
        ]);

        $this->actingAs($admin)->postJson('/api/admin/settings/maps/test', [
            'provider' => 'mapbox',
        ])->assertOk();

        $logsRes = $this->actingAs($admin)->getJson('/api/admin/settings/maps/logs?provider=mapbox')
            ->assertOk();
        $this->assertGreaterThanOrEqual(1, count($logsRes->json('logs')));
        $this->assertSame(1, (int) $logsRes->json('stats.billable_calls'));

        // Clear logs
        $this->actingAs($admin)->deleteJson('/api/admin/settings/maps/logs?provider=mapbox')
            ->assertOk()
            ->assertJsonPath('stats.billable_calls', 0);
    }

    public function test_admin_can_manage_multi_key_pool_and_rotate_or_failover_on_rate_limit(): void
    {
        $admin = $this->createAdmin();

        // 1. Admin configures round-robin rotation & adds multiple Mapbox keys
        $this->actingAs($admin)->postJson('/api/admin/settings/maps', [
            'map_primary_provider' => 'mapbox',
            'map_fallback_provider' => 'none',
            'map_db_cache_enabled' => true,
            'map_route_ttl_days' => 30,
            'map_place_ttl_days' => 90,
            'map_log_cache_hits' => true,
            'map_key_rotation_mode' => 'round_robin',
            'map_key_rotation_interval_minutes' => 60,
            'map_key_cooldown_minutes' => 15,
            'osm_enabled' => false,
            'mapbox_enabled' => true,
            'google_maps_enabled' => false,
        ])->assertOk();

        $addRes = $this->actingAs($admin)->postJson('/api/admin/settings/maps/keys', [
            'provider' => 'mapbox',
            'label' => 'Pool Key',
            'bulk_keys' => "pk.key_alpha_111111\npk.key_beta_222222",
        ])->assertOk();

        $pool = $addRes->json('pool');
        $this->assertCount(2, $pool);
        $this->assertSame('Pool Key #1', $pool[0]['label']);
        $this->assertSame('Pool Key #2', $pool[1]['label']);

        // Raw keys are never exposed in HTML
        $html = $this->actingAs($admin)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('id="admin-map-key-pool-card"', $html);
        $this->assertStringNotContainsString('pk.key_alpha_111111', $html);
        $this->assertStringNotContainsString('pk.key_beta_222222', $html);

        // 2. Two distinct uncached routes rotate across Key #1 and Key #2 via round-robin
        $simulateAlpha429 = false;
        Http::fake(function ($request) use (&$simulateAlpha429) {
            parse_str((string) parse_url((string) $request->url(), PHP_URL_QUERY), $q);
            $tok = (string) ($q['access_token'] ?? '');
            if ($simulateAlpha429 && $tok === 'pk.key_alpha_111111') {
                return Http::response(['message' => 'Too Many Requests'], 429);
            }

            return Http::response([
                'code' => 'Ok',
                'routes' => [[
                    'distance' => $simulateAlpha429 ? 145000.0 : 111000.0,
                    'duration' => $simulateAlpha429 ? 9000.0 : 7200.0,
                ]],
            ], 200);
        });

        $this->getJson('/api/routes/calculate?'.http_build_query([
            'from' => 'RouteOneA',
            'to' => 'RouteOneB',
            'from_lat' => 22.8744,
            'from_lng' => 87.8561,
            'to_lat' => 21.6266,
            'to_lng' => 87.5074,
        ]))->assertOk();

        $this->getJson('/api/routes/calculate?'.http_build_query([
            'from' => 'RouteTwoA',
            'to' => 'RouteTwoB',
            'from_lat' => 23.2324,
            'from_lng' => 87.8615,
            'to_lat' => 24.1750,
            'to_lng' => 88.2800,
        ]))->assertOk();

        $tokensSent = Http::recorded()->map(function (array $pair): string {
            parse_str((string) parse_url((string) $pair[0]->url(), PHP_URL_QUERY), $q);

            return (string) ($q['access_token'] ?? '');
        })->values()->all();

        $this->assertSame(['pk.key_alpha_111111', 'pk.key_beta_222222'], $tokensSent);

        // 3. Rate-limit (429) on Key #1 triggers automatic cooldown & failover to Key #2
        $simulateAlpha429 = true;

        $resFailover = $this->getJson('/api/routes/calculate?'.http_build_query([
            'from' => 'RouteThreeA',
            'to' => 'RouteThreeB',
            'from_lat' => 22.5726,
            'from_lng' => 88.3639,
            'to_lat' => 26.7271,
            'to_lng' => 88.3953,
        ]))->assertOk();

        $this->assertSame(145, (int) $resFailover->json('route.distance_km'));

        $poolMgr = new \App\Services\Maps\ApiKeyPoolManager;
        $summaryAfter429 = $poolMgr->safePoolSummary('mapbox');
        $alphaSummary = collect($summaryAfter429)->firstWhere('label', 'Pool Key #1');
        $betaSummary = collect($summaryAfter429)->firstWhere('label', 'Pool Key #2');

        $this->assertTrue((bool) ($alphaSummary['in_cooldown'] ?? false));
        $this->assertSame(1, (int) ($alphaSummary['error_count'] ?? 0));
        $this->assertSame(2, (int) ($betaSummary['usage_count'] ?? 0));

        // 4. Admin can clear cooldown, toggle pause, and delete keys
        $alphaId = (string) $alphaSummary['id'];
        $this->actingAs($admin)->postJson("/api/admin/settings/maps/keys/mapbox/{$alphaId}/reset")
            ->assertOk()
            ->assertJsonPath('key.in_cooldown', false);

        $this->actingAs($admin)->postJson("/api/admin/settings/maps/keys/mapbox/{$alphaId}/toggle")
            ->assertOk()
            ->assertJsonPath('key.is_active', false);

        $this->actingAs($admin)->deleteJson("/api/admin/settings/maps/keys/mapbox/{$alphaId}")
            ->assertOk();

        $this->assertCount(1, $poolMgr->safePoolSummary('mapbox'));
    }

    public function test_time_window_rotation_shuffles_keys_across_timely_intervals(): void
    {
        $poolMgr = new \App\Services\Maps\ApiKeyPoolManager;
        PlatformSetting::set('map_key_rotation_mode', 'time_window');
        PlatformSetting::set('map_key_rotation_interval_minutes', '30');

        $poolMgr->addKeys('mapbox', [
            ['label' => 'Slot A', 'key' => 'pk.slot_a_1111'],
            ['label' => 'Slot B', 'key' => 'pk.slot_b_2222'],
        ]);

        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 4, 10, 5, 0));
        $firstSlotKey = $poolMgr->candidateKeys('mapbox')[0]['key'] ?? '';

        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 4, 10, 35, 0));
        $secondSlotKey = $poolMgr->candidateKeys('mapbox')[0]['key'] ?? '';

        \Carbon\Carbon::setTestNow();

        $this->assertNotSame($firstSlotKey, $secondSlotKey);
        $this->assertEqualsCanonicalizing(['pk.slot_a_1111', 'pk.slot_b_2222'], [$firstSlotKey, $secondSlotKey]);
    }

    public function test_provider_level_shuffle_and_admin_activate_deactivate_controls(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin)->postJson('/api/admin/settings/maps', [
            'map_primary_provider' => 'mapbox',
            'map_fallback_provider' => 'osm',
            'map_provider_routing_mode' => 'round_robin',
            'map_db_cache_enabled' => true,
            'map_route_ttl_days' => 30,
            'map_place_ttl_days' => 90,
            'map_log_cache_hits' => true,
            'osm_enabled' => true,
            'mapbox_enabled' => true,
            'mapbox_access_token' => 'pk.provider_shuffle_token_1',
            'google_maps_enabled' => false,
        ])->assertOk()->assertJsonPath('map_settings.map_provider_routing_mode', 'round_robin');

        $html = $this->actingAs($admin)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('Map APIs, Shuffle &amp; Logs', $html);
        $this->assertStringContainsString('id="setting-map-provider-routing-mode"', $html);
        $this->assertStringContainsString('id="setting-osm-toggle-btn"', $html);
        $this->assertStringContainsString('id="setting-mapbox-toggle-btn"', $html);
        $this->assertStringContainsString('id="setting-google-toggle-btn"', $html);

        Http::fake([
            'api.mapbox.com/directions/v5/mapbox/driving/*' => Http::response([
                'code' => 'Ok',
                'routes' => [['distance' => 120000.0, 'duration' => 7200.0]],
            ], 200),
            'router.project-osrm.org/route/v1/driving/*' => Http::response([
                'code' => 'Ok',
                'routes' => [['distance' => 130000.0, 'duration' => 7800.0]],
            ], 200),
        ]);

        config(['services.osm.throttle' => false]);

        $r1 = $this->getJson('/api/routes/calculate?'.http_build_query([
            'from' => 'ProvShuffle1A',
            'to' => 'ProvShuffle1B',
            'from_lat' => 22.8744,
            'from_lng' => 87.8561,
            'to_lat' => 21.6266,
            'to_lng' => 87.5074,
        ]))->assertOk();

        $r2 = $this->getJson('/api/routes/calculate?'.http_build_query([
            'from' => 'ProvShuffle2A',
            'to' => 'ProvShuffle2B',
            'from_lat' => 23.2324,
            'from_lng' => 87.8615,
            'to_lat' => 24.1750,
            'to_lng' => 88.2800,
        ]))->assertOk();

        $sources = [
            $r1->json('route.distance_source'),
            $r2->json('route.distance_source'),
        ];
        $this->assertEqualsCanonicalizing(['coordinates+mapbox_route', 'coordinates+osrm_route'], $sources);
    }

    public function test_disabled_primary_falls_back_to_enabled_mapbox_and_clears_stale_negative_cache(): void
    {
        config([
            'services.maps.primary_provider' => 'osm',
            'services.maps.fallback_provider' => 'osm',
            'services.osm.enabled' => true,
            'services.osm.throttle' => false,
            'services.mapbox.enabled' => false,
        ]);

        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([], 200),
            'api.mapbox.com/geocoding/v5/mapbox.places/*' => Http::response([
                'features' => [[
                    'place_name' => 'Banjetia, Berhampore, Murshidabad, West Bengal, India',
                    'text' => 'Banjetia',
                    'place_type' => ['locality'],
                    'center' => [88.28307, 24.097336],
                    'context' => [
                        ['id' => 'region.1', 'text' => 'West Bengal'],
                    ],
                ]],
            ], 200),
        ]);

        // 1. Initial lookup with only OSM fails & creates a negative-cache entry
        $this->getJson('/api/locations/search?q=Banjetia')
            ->assertOk()
            ->assertJsonPath('negative_cache_hit', false)
            ->assertJsonPath('locations.0.needs_geocode', true);

        // 2. Admin deactivates OSM and activates Mapbox with a valid key
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/admin/settings/maps', [
            'map_primary_provider' => 'osm',
            'map_fallback_provider' => 'osm',
            'map_provider_routing_mode' => 'priority_fallback',
            'map_route_ttl_days' => 30,
            'map_place_ttl_days' => 90,
            'osm_enabled' => false,
            'mapbox_enabled' => true,
            'mapbox_access_token' => 'pk.test_mapbox_banjetia_key',
            'google_maps_enabled' => false,
        ])->assertOk();

        // 3. Re-searching Banjetia now clears stale negative cache and resolves via Mapbox
        $after = $this->getJson('/api/locations/search?q=Banjetia')->assertOk();
        $after->assertJsonPath('negative_cache_hit', false)
            ->assertJsonPath('locations.0.name', 'Banjetia')
            ->assertJsonPath('locations.0.state', 'West Bengal')
            ->assertJsonPath('locations.0.badge', 'Mapbox');
    }

    public function test_mapbox_tile_proxy_and_full_road_geometry_when_mapbox_selected(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/admin/settings/maps', [
            'map_primary_provider' => 'mapbox',
            'map_fallback_provider' => 'osm',
            'map_provider_routing_mode' => 'priority_fallback',
            'map_route_ttl_days' => 30,
            'map_place_ttl_days' => 90,
            'osm_enabled' => false,
            'mapbox_enabled' => true,
            'mapbox_access_token' => 'pk.test_tile_proxy_secret_token',
            'google_maps_enabled' => false,
        ])->assertOk()->assertJsonPath('map_settings.map_active_provider', 'mapbox');

        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('"map_active_provider":"mapbox"', $html);
        $this->assertStringNotContainsString('pk.test_tile_proxy_secret_token', $html);

        Http::fake([
            'api.mapbox.com/styles/v1/mapbox/streets-v12/tiles/256/7/95/55*' => Http::response('PNGDATA', 200, ['Content-Type' => 'image/png']),
            'api.mapbox.com/directions/v5/mapbox/driving/*' => Http::response([
                'code' => 'Ok',
                'routes' => [[
                    'distance' => 31400.0,
                    'duration' => 2700.0,
                    'geometry' => [
                        'type' => 'LineString',
                        'coordinates' => [
                            [88.38411, 22.82089],
                            [88.37100, 22.74200],
                            [88.35252, 22.63849],
                        ],
                    ],
                ]],
            ], 200),
        ]);

        $this->get('/api/maps/tiles/7/95/55')
            ->assertOk()
            ->assertHeader('X-Map-Tile-Provider', 'mapbox');

        $routeRes = $this->getJson('/api/routes/calculate?'.http_build_query([
            'from' => 'Shyamnagar',
            'to' => 'Belur',
            'from_lat' => 22.82089,
            'from_lng' => 88.38411,
            'to_lat' => 22.63849,
            'to_lng' => 88.35252,
            'trip_type' => 'oneway',
            'fleet' => 'sedan',
            'include_geometry' => 1,
        ]))->assertOk()
            ->assertJsonPath('route.route_engine', 'mapbox')
            ->assertJsonPath('route.distance_km', 31);

        $this->assertCount(3, $routeRes->json('route.geometry') ?? []);
    }

    public function test_multiple_same_named_places_return_distinct_city_context_and_persist(): void
    {
        config([
            'services.maps.primary_provider' => 'mapbox',
            'services.maps.fallback_provider' => 'none',
            'services.mapbox.enabled' => true,
            'services.mapbox.access_token' => 'pk.test_mapbox_multi_123',
            'services.osm.enabled' => false,
        ]);

        Http::fake([
            'api.mapbox.com/geocoding/v5/mapbox.places/*' => Http::response([
                'features' => [
                    [
                        'text' => 'Kantanagar',
                        'place_name' => 'Kantanagar, Sagardighi, Murshidabad, West Bengal, India',
                        'center' => [88.1384, 24.3878],
                        'place_type' => ['locality'],
                        'context' => [
                            ['id' => 'locality.1', 'text' => 'Sagardighi'],
                            ['id' => 'district.1', 'text' => 'Murshidabad'],
                            ['id' => 'region.1', 'text' => 'West Bengal'],
                        ],
                    ],
                    [
                        'text' => 'Kantanagar',
                        'place_name' => 'Kantanagar, Bhagawangola, Murshidabad, West Bengal, India',
                        'center' => [88.3120, 24.3310],
                        'place_type' => ['locality'],
                        'context' => [
                            ['id' => 'locality.2', 'text' => 'Bhagawangola'],
                            ['id' => 'district.2', 'text' => 'Murshidabad'],
                            ['id' => 'region.2', 'text' => 'West Bengal'],
                        ],
                    ],
                    [
                        'text' => 'Kantanagar',
                        'place_name' => 'Kantanagar, Hariharpara, Murshidabad, West Bengal, India',
                        'center' => [88.4200, 24.0850],
                        'place_type' => ['locality'],
                        'context' => [
                            ['id' => 'locality.3', 'text' => 'Hariharpara'],
                            ['id' => 'district.3', 'text' => 'Murshidabad'],
                            ['id' => 'region.3', 'text' => 'West Bengal'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $first = $this->getJson('/api/locations/search?q=Kantanagar')->assertOk();
        $matches = collect($first->json('locations'))
            ->filter(fn (array $loc): bool => ($loc['name'] ?? '') === 'Kantanagar')
            ->values();

        $this->assertCount(3, $matches);
        $this->assertEquals([
            'Sagardighi, Murshidabad',
            'Bhagawangola, Murshidabad',
            'Hariharpara, Murshidabad',
        ], $matches->pluck('city')->all());
        $this->assertEquals([
            'West Bengal',
            'West Bengal',
            'West Bengal',
        ], $matches->pluck('state')->all());

        // Clear volatile cache and confirm all 3 come back from durable DB cache with 0 extra HTTP calls.
        Cache::flush();
        $second = $this->getJson('/api/locations/search?q=Kantanagar')->assertOk();
        $cachedMatches = collect($second->json('locations'))
            ->filter(fn (array $loc): bool => ($loc['name'] ?? '') === 'Kantanagar')
            ->values();

        $this->assertCount(3, $cachedMatches);
        $this->assertEquals([
            'Sagardighi, Murshidabad',
            'Bhagawangola, Murshidabad',
            'Hariharpara, Murshidabad',
        ], $cachedMatches->pluck('city')->all());
        Http::assertSentCount(1);

        $js = file_get_contents(public_path('js/app.js')) ?: '';
        $this->assertStringContainsString('function resolvePickerCityContext', $js);
        $this->assertStringContainsString('city-picker-item-city', $js);
    }

    public function test_map_provider_sequence_is_google_then_mapbox_then_osm_else_no_result(): void
    {
        // Even if legacy setting saved 'osm' as primary, active sequence must be Google -> Mapbox -> OSM -> none.
        PlatformSetting::set('map_primary_provider', 'osm');
        PlatformSetting::set('map_fallback_provider', 'osm');
        PlatformSetting::set('map_provider_routing_mode', 'priority_fallback');

        config([
            'services.google_maps.enabled' => true,
            'services.google_maps.api_key' => 'AIzaSyPriorityTestKey',
            'services.mapbox.enabled' => true,
            'services.mapbox.access_token' => 'pk.priority_test_token',
            'services.osm.enabled' => true,
            'services.osm.throttle' => false,
        ]);

        // 1. All 3 active -> Google first, then Mapbox, then OSM
        $gateway1 = new MapGateway;
        $this->assertSame(['google', 'mapbox', 'osm'], $gateway1->configuredChain());
        $this->assertSame('google', PlatformSetting::mapSettings()['map_active_provider']);

        // 2. Google deactivated -> Mapbox first, then OSM
        config(['services.google_maps.enabled' => false]);
        $gateway2 = new MapGateway;
        $this->assertSame(['mapbox', 'osm'], $gateway2->configuredChain());
        $this->assertSame('mapbox', PlatformSetting::mapSettings()['map_active_provider']);

        // 3. Google & Mapbox deactivated -> OSM only
        config(['services.mapbox.enabled' => false]);
        $gateway3 = new MapGateway;
        $this->assertSame(['osm'], $gateway3->configuredChain());
        $this->assertSame('osm', PlatformSetting::mapSettings()['map_active_provider']);

        // 4. All 3 deactivated -> empty chain & no result from MapGateway
        config(['services.osm.enabled' => false]);
        $gateway4 = new MapGateway;
        $this->assertSame([], $gateway4->configuredChain());
        $this->assertFalse($gateway4->geocodingEnabled());
        $this->assertFalse($gateway4->routingEnabled());
        $this->assertSame('none', PlatformSetting::mapSettings()['map_active_provider']);
        $this->assertSame([], $gateway4->search('UnresolvedCustomVillage'));
        $this->assertNull($gateway4->reverse(22.8744, 87.8561));
        $this->assertNull($gateway4->route(22.8744, 87.8561, 21.6266, 87.5074));
    }

    public function test_mapbox_overrides_stale_osrm_cache_and_stays_consistent_with_geometry(): void
    {
        // Pre-seed a stale OSRM route cache row with a different KM and no geometry.
        GeoRouteCache::create([
            'route_key' => \App\Services\GeoCacheService::routeKey(22.8744, 87.8561, 21.6266, 87.5074),
            'from_name' => 'Arambagh',
            'to_name' => 'Digha',
            'from_lat' => 22.8744,
            'from_lng' => 87.8561,
            'to_lat' => 21.6266,
            'to_lng' => 87.5074,
            'distance_km' => 119,
            'duration_min' => 140,
            'base_toll' => 109,
            'engine' => 'osrm',
            'resolved_at' => now(),
            'expires_at' => now()->addDays(10),
        ]);

        config([
            'services.google_maps.enabled' => false,
            'services.mapbox.enabled' => true,
            'services.mapbox.access_token' => 'pk.mapbox_override_test',
            'services.osm.enabled' => true,
        ]);

        Http::fake([
            'api.mapbox.com/directions/v5/mapbox/driving/*' => Http::response([
                'code' => 'Ok',
                'routes' => [[
                    'distance' => 136400.0,
                    'duration' => 9300.0,
                    'geometry' => [
                        'type' => 'LineString',
                        'coordinates' => [
                            [87.8561, 22.8744],
                            [87.6800, 22.2500],
                            [87.5074, 21.6266],
                        ],
                    ],
                ]],
            ], 200),
        ]);

        $baseParams = [
            'from' => 'Arambagh',
            'to' => 'Digha',
            'from_lat' => 22.8744,
            'from_lng' => 87.8561,
            'to_lat' => 21.6266,
            'to_lng' => 87.5074,
            'trip_type' => 'oneway',
            'fleet' => 'sedan',
        ];

        $initial = $this->getJson('/api/routes/calculate?'.http_build_query($baseParams))->assertOk();
        $mapView = $this->getJson('/api/routes/calculate?'.http_build_query($baseParams + ['include_geometry' => 1]))->assertOk();

        // Both initial quote and map view report the exact same Mapbox KM (136) instead of conflicting with stale OSRM (119).
        $initial->assertJsonPath('route.distance_km', 136)
            ->assertJsonPath('route.route_engine', 'mapbox');
        $mapView->assertJsonPath('route.distance_km', 136)
            ->assertJsonPath('route.route_engine', 'mapbox');
        $this->assertCount(3, $mapView->json('route.geometry') ?? []);
        Http::assertSentCount(1);
    }
}
