<?php

namespace App\Services\Maps\Providers;

use App\Models\PlatformSetting;
use App\Services\Maps\Contracts\MapProviderInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OsmMapProvider implements MapProviderInterface
{
    private const CACHE_PREFIX = 'osm:';
    private const MIN_REQUEST_INTERVAL = 1.0;

    public function key(): string
    {
        return 'osm';
    }

    public function label(): string
    {
        return 'OpenStreetMap (Nominatim + OSRM)';
    }

    public function routeEngine(): string
    {
        return 'osrm';
    }

    public function geocodeSourceKey(): string
    {
        return 'osm_geocode';
    }

    public function routeSourceSuffix(): string
    {
        return 'osrm_route';
    }

    public function badgeLabel(): string
    {
        return 'OpenStreetMap';
    }

    public function geocodingEnabled(): bool
    {
        return $this->isEnabledFlag() && $this->config('nominatim_url') !== '';
    }

    public function routingEnabled(): bool
    {
        return $this->isEnabledFlag() && $this->config('osrm_url') !== '';
    }

    public function search(string $query, int $limit = 5): array
    {
        $baseUrl = $this->config('nominatim_url');
        $endpoint = rtrim($baseUrl, '/').'/search';

        $params = [
            'format' => 'jsonv2',
            'q' => $query,
            'limit' => $limit,
            'addressdetails' => 1,
            'countrycodes' => $this->countryCodes(),
            'accept-language' => 'en',
        ];
        $geofence = \App\Services\RegionalLocationService::geofenceConfig();
        if ($geofence['enabled'] && \App\Services\RegionalLocationService::isGeofenceSearchStrict()) {
            $params['viewbox'] = sprintf(
                '%F,%F,%F,%F',
                $geofence['min_lng'],
                $geofence['max_lat'],
                $geofence['max_lng'],
                $geofence['min_lat']
            );
            $params['bounded'] = 1;
        }

        $res = $this->request($baseUrl, '/search', $params);

        if (! $res['ok']) {
            return [
                'ok' => false,
                'places' => [],
                'engine' => 'nominatim',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => $res['error'],
            ];
        }

        $payload = $res['json'];
        if (! is_array($payload) || isset($payload['error'])) {
            return [
                'ok' => false,
                'places' => [],
                'engine' => 'nominatim',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => is_array($payload) ? (string) ($payload['error'] ?? 'Invalid response') : 'Invalid JSON payload',
            ];
        }

        $results = [];
        foreach ($payload as $row) {
            $place = is_array($row) ? $this->normalize($row) : null;
            if ($place !== null) {
                $results[] = $place;
            }
        }

        return [
            'ok' => true,
            'places' => $results,
            'engine' => 'nominatim',
            'endpoint' => $endpoint,
            'http_status' => $res['http_status'],
            'latency_ms' => $res['latency_ms'],
            'error' => null,
        ];
    }

    public function reverse(float $lat, float $lng): array
    {
        $baseUrl = $this->config('nominatim_url');
        $endpoint = rtrim($baseUrl, '/').'/reverse';

        $res = $this->request($baseUrl, '/reverse', [
            'format' => 'jsonv2',
            'lat' => round($lat, 6),
            'lon' => round($lng, 6),
            'zoom' => 10,
            'addressdetails' => 1,
            'accept-language' => 'en',
        ]);

        if (! $res['ok']) {
            return [
                'ok' => false,
                'place' => null,
                'engine' => 'nominatim',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => $res['error'],
            ];
        }

        $payload = $res['json'];
        if (! is_array($payload) || isset($payload['error'])) {
            return [
                'ok' => false,
                'place' => null,
                'engine' => 'nominatim',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => is_array($payload) ? (string) ($payload['error'] ?? 'Reverse geocode error') : 'Invalid JSON payload',
            ];
        }

        $normalized = $this->normalize($payload);

        return [
            'ok' => true,
            'place' => $normalized !== null ? [
                'lat' => (float) $normalized['latitude'],
                'lng' => (float) $normalized['longitude'],
                'name' => (string) $normalized['name'],
                'state' => $normalized['state'] ?? null,
                'display_name' => $normalized['display_name'] ?? null,
            ] : null,
            'engine' => 'nominatim',
            'endpoint' => $endpoint,
            'http_status' => $res['http_status'],
            'latency_ms' => $res['latency_ms'],
            'error' => null,
        ];
    }

    public function route(float $fromLat, float $fromLng, float $toLat, float $toLng): array
    {
        $baseUrl = $this->config('osrm_url');
        $path = sprintf('/route/v1/driving/%F,%F;%F,%F', $fromLng, $fromLat, $toLng, $toLat);
        $endpoint = rtrim($baseUrl, '/').$path;

        $res = $this->request($baseUrl, $path, [
            'overview' => 'simplified',
            'geometries' => 'geojson',
            'alternatives' => 'false',
            'steps' => 'false',
        ]);

        if (! $res['ok']) {
            return [
                'ok' => false,
                'route' => null,
                'engine' => 'osrm',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => $res['error'],
            ];
        }

        $payload = $res['json'];
        if (! is_array($payload) || ($payload['code'] ?? null) !== 'Ok') {
            return [
                'ok' => false,
                'route' => null,
                'engine' => 'osrm',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => is_array($payload) ? (string) ($payload['message'] ?? $payload['code'] ?? 'OSRM non-Ok response') : 'Invalid JSON payload',
            ];
        }

        $route = $payload['routes'][0] ?? null;
        if (! is_array($route) || ! isset($route['distance'], $route['duration']) || (float) $route['distance'] <= 0) {
            return [
                'ok' => true,
                'route' => null,
                'engine' => 'osrm',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => 'No route returned by OSRM',
            ];
        }

        $geometry = \App\Services\Maps\MapGateway::extractGeoJsonLatLng($route['geometry'] ?? null);

        return [
            'ok' => true,
            'route' => array_filter([
                'distance_km' => max(1, (int) round(((float) $route['distance']) / 1000)),
                'duration_min' => max(1, (int) round(((float) $route['duration']) / 60)),
                'engine' => 'osrm',
                'profile' => 'driving',
                'geometry' => $geometry,
            ], static fn ($v) => $v !== null),
            'engine' => 'osrm',
            'endpoint' => $endpoint,
            'http_status' => $res['http_status'],
            'latency_ms' => $res['latency_ms'],
            'error' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{ok: bool, json: mixed, http_status: ?int, latency_ms: int, error: ?string}
     */
    private function request(string $baseUrl, string $path, array $query): array
    {
        $started = microtime(true);

        try {
            $this->throttle();

            $response = Http::withOptions(\App\Services\Maps\MapGateway::httpClientOptions())
                ->timeout($this->timeout())
                ->acceptJson()
                ->withHeaders([
                    'User-Agent' => $this->userAgent(),
                    'Referer' => (string) config('app.url'),
                ])
                ->get(rtrim($baseUrl, '/').$path, $query);
        } catch (\Throwable $e) {
            Log::warning('OpenStreetMap request failed: '.$e->getMessage());

            return [
                'ok' => false,
                'json' => null,
                'http_status' => null,
                'latency_ms' => (int) round((microtime(true) - $started) * 1000),
                'error' => $e->getMessage(),
            ];
        }

        $latencyMs = (int) round((microtime(true) - $started) * 1000);

        if (! $response->successful()) {
            Log::warning('OpenStreetMap request returned HTTP '.$response->status().' for '.$path);

            return [
                'ok' => false,
                'json' => null,
                'http_status' => $response->status(),
                'latency_ms' => $latencyMs,
                'error' => 'HTTP '.$response->status(),
            ];
        }

        return [
            'ok' => true,
            'json' => $response->json(),
            'http_status' => $response->status(),
            'latency_ms' => $latencyMs,
            'error' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function normalize(array $row): ?array
    {
        if (! isset($row['lat'], $row['lon']) || ! is_numeric($row['lat']) || ! is_numeric($row['lon'])) {
            return null;
        }

        $address = is_array($row['address'] ?? null) ? $row['address'] : [];
        $name = trim((string) ($row['name'] ?? ''));

        if ($name === '') {
            foreach (['city', 'town', 'village', 'hamlet', 'suburb', 'county', 'state'] as $field) {
                if (! empty($address[$field]) && is_string($address[$field])) {
                    $name = trim($address[$field]);
                    break;
                }
            }
        }

        if ($name === '') {
            $name = trim(explode(',', (string) ($row['display_name'] ?? ''))[0]);
        }

        if ($name === '') {
            return null;
        }

        $state = $address['state'] ?? $address['state_district'] ?? $address['county'] ?? null;
        $state = is_string($state) && trim($state) !== '' ? trim($state) : null;
        $displayName = isset($row['display_name']) ? (string) $row['display_name'] : null;

        $city = \App\Services\GeoCacheService::formatCityParts([
            $address['suburb'] ?? null,
            $address['town'] ?? null,
            $address['city'] ?? null,
            $address['municipality'] ?? null,
            $address['county'] ?? null,
            $address['state_district'] ?? null,
        ], $name, $state) ?? \App\Services\GeoCacheService::extractCityContext($name, $state, $displayName);

        return [
            'name' => $name,
            'city' => $city,
            'state' => $state,
            'latitude' => (float) $row['lat'],
            'longitude' => (float) $row['lon'],
            'display_name' => $displayName,
            'osm_type' => $row['osm_type'] ?? null,
            'osm_id' => $row['osm_id'] ?? null,
            'place_type' => $row['type'] ?? null,
            'type' => 'geocoded',
            'badge' => $this->badgeLabel(),
            'is_registered' => false,
            'source' => 'osm',
        ];
    }

    private function throttle(): void
    {
        if (! (bool) config('services.osm.throttle', true)) {
            return;
        }

        $last = (float) Cache::get(self::CACHE_PREFIX.'last_request', 0.0);

        if ($last > 0.0) {
            $wait = self::MIN_REQUEST_INTERVAL - (microtime(true) - $last);

            if ($wait > 0.0) {
                usleep((int) (min($wait, self::MIN_REQUEST_INTERVAL) * 1_000_000));
            }
        }

        Cache::put(self::CACHE_PREFIX.'last_request', microtime(true), 60);
    }

    private function isEnabledFlag(): bool
    {
        $db = PlatformSetting::safeGet('osm_enabled');
        if ($db !== null && $db !== '') {
            return $db === '1';
        }

        return (bool) config('services.osm.enabled', true);
    }

    private function config(string $key): string
    {
        return trim((string) config('services.osm.'.$key, ''));
    }

    private function timeout(): float
    {
        return max(0.5, (float) config('services.osm.timeout', 3.0));
    }

    private function userAgent(): string
    {
        $agent = $this->config('user_agent');

        return $agent !== '' ? $agent : 'IntercityWheels/2.0 ('.config('app.url').')';
    }

    private function countryCodes(): string
    {
        $codes = $this->config('country_codes');

        return $codes !== '' ? $codes : 'in';
    }
}
