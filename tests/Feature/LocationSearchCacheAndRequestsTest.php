<?php

namespace Tests\Feature;

use App\Models\LocationSearchRequest;
use App\Models\ServiceLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LocationSearchCacheAndRequestsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.osm.enabled' => true,
            'services.osm.db_cache' => true,
            'services.osm.throttle' => false,
            'services.osm.negative_cache_hours' => 24,
        ]);
        Http::preventStrayRequests();
    }

    public function test_failed_geocoder_search_is_cached_in_the_database_for_24_hours(): void
    {
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([], 200),
        ]);

        $first = $this->getJson('/api/locations/search?q=Nowhereville');
        $first->assertOk()
            ->assertJsonPath('negative_cache_hit', false)
            ->assertJsonPath('locations.0.needs_geocode', true);

        $second = $this->getJson('/api/locations/search?q=Nowhereville');
        $second->assertOk()
            ->assertJsonPath('negative_cache_hit', true)
            ->assertJsonPath('locations.0.needs_geocode', true);

        Http::assertSentCount(1);
        $this->assertDatabaseHas('location_search_requests', [
            'query' => 'Nowhereville',
            'status' => 'unresolved',
            'search_count' => 1,
            'cache_hits' => 1,
        ]);
    }

    public function test_temporary_geocoder_errors_are_not_negative_cached(): void
    {
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::sequence()
                ->push([], 503)
                ->push([], 200),
        ]);

        $this->getJson('/api/locations/search?q=Somewhereelse')
            ->assertOk()
            ->assertJsonPath('negative_cache_hit', false);
        $this->assertDatabaseMissing('location_search_requests', [
            'query' => 'Somewhereelse',
        ]);

        $this->getJson('/api/locations/search?q=Somewhereelse')
            ->assertOk()
            ->assertJsonPath('negative_cache_hit', false);
        $this->assertDatabaseHas('location_search_requests', [
            'query' => 'Somewhereelse',
            'search_count' => 1,
        ]);
        Http::assertSentCount(2);
    }

    public function test_customer_can_request_an_unresolved_location_and_admin_can_add_it(): void
    {
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([], 200),
        ]);

        $this->getJson('/api/locations/search?q=Newtown')->assertOk();
        $this->postJson('/api/locations/requests', ['query' => 'Newtown'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $admin = User::factory()->create(['role' => 'admin']);
        $request = LocationSearchRequest::query()->firstOrFail();

        $this->actingAs($admin)
            ->getJson('/api/admin/location-search-requests')
            ->assertOk()
            ->assertJsonPath('location_search_requests.0.status', 'pending')
            ->assertJsonPath('location_search_requests.0.query', 'Newtown');

        $this->actingAs($admin)
            ->get('/?tab=admin&section=locations')
            ->assertOk()
            ->assertSee('admin-location-search-requests-table', false)
            ->assertSee('Unresolved Customer Location Searches')
            ->assertSee('admin-location-request-id', false);

        $this->actingAs($admin)
            ->postJson("/api/admin/location-search-requests/{$request->id}/resolve", [
                'name' => 'Newtown',
                'state' => 'West Bengal',
                'latitude' => 22.9,
                'longitude' => 88.4,
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('location.name', 'Newtown')
            ->assertJsonPath('request.status', 'resolved');

        $this->assertDatabaseHas('service_locations', [
            'name' => 'Newtown',
            'state' => 'West Bengal',
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('location_search_requests', [
            'id' => $request->id,
            'status' => 'resolved',
        ]);
    }

    public function test_adding_service_location_directly_resolves_unresolved_search_and_returns_coordinates(): void
    {
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([], 200),
        ]);

        $this->getJson('/api/locations/search?q=Kalna')
            ->assertOk()
            ->assertJsonPath('locations.0.needs_geocode', true);

        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->postJson('/api/admin/locations', [
                'name' => 'Kalna',
                'state' => 'West Bengal',
                'latitude' => 23.2226,
                'longitude' => 88.3666,
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('location_search_requests', [
            'query' => 'Kalna',
            'status' => 'resolved',
        ]);

        $after = $this->getJson('/api/locations/search?q=Kalna')
            ->assertOk()
            ->assertJsonPath('locations.0.name', 'Kalna')
            ->assertJsonPath('locations.0.is_registered', true)
            ->assertJsonPath('locations.0.latitude', 23.2226)
            ->assertJsonPath('locations.0.longitude', 88.3666);

        $this->assertArrayNotHasKey('needs_geocode', $after->json('locations.0'));
    }

    public function test_non_admin_cannot_read_unresolved_location_searches(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);

        $this->actingAs($customer)
            ->getJson('/api/admin/location-search-requests')
            ->assertForbidden();
    }

    public function test_location_search_caps_results_and_omits_redundant_display_name(): void
    {
        foreach (range(1, 12) as $i) {
            ServiceLocation::create([
                'name' => "Hub City {$i}",
                'state' => 'West Bengal',
                'latitude' => 22.5 + ($i * 0.01),
                'longitude' => 88.3 + ($i * 0.01),
                'is_active' => true,
            ]);
        }

        $emptyQueryRes = $this->getJson('/api/locations/search?q=&limit=5')->assertOk();
        $this->assertLessThanOrEqual(5, $emptyQueryRes->json('count'));
        $this->assertCount($emptyQueryRes->json('count'), $emptyQueryRes->json('locations'));

        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([
                [
                    'lat' => '22.8766',
                    'lon' => '87.7909',
                    'display_name' => 'Arambagh, Hooghly, West Bengal, 712601, India',
                    'address' => [
                        'town' => 'Arambagh',
                        'county' => 'Hooghly',
                        'state' => 'West Bengal',
                    ],
                ],
            ], 200),
        ]);

        $geoRes = $this->getJson('/api/locations/search?q=Arambagh&limit=5')->assertOk();
        $geoPlace = collect($geoRes->json('locations'))->firstWhere('name', 'Arambagh');
        $this->assertNotNull($geoPlace);
        $this->assertSame('Hooghly', $geoPlace['city']);
        $this->assertArrayNotHasKey('display_name', $geoPlace);

        $js = file_get_contents(public_path('js/app.js')) ?: '';
        $this->assertStringNotContainsString("fetchLocationsFromServer(inputId, '')", $js);
        $this->assertStringContainsString('abortPendingLocationSearch', $js);
        $this->assertStringContainsString('new AbortController()', $js);
    }
}
