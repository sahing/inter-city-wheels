<?php

namespace App\Services\Maps\Providers;

use App\Models\PlatformSetting;
use App\Services\Maps\ApiKeyPoolManager;
use App\Services\Maps\Contracts\MapProviderInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MapboxMapProvider implements MapProviderInterface
{
    private readonly ApiKeyPoolManager $keyPool;

    public function __construct(?ApiKeyPoolManager $keyPool = null)
    {
        $this->keyPool = $keyPool ?? new ApiKeyPoolManager;
    }

    public function key(): string
    {
        return 'mapbox';
    }

    public function label(): string
    {
        return 'Mapbox (Geocoding + Directions)';
    }

    public function routeEngine(): string
    {
        return 'mapbox';
    }

    public function geocodeSourceKey(): string
    {
        return 'mapbox_geocode';
    }

    public function routeSourceSuffix(): string
    {
        return 'mapbox_route';
    }

    public function badgeLabel(): string
    {
        return 'Mapbox';
    }

    public function geocodingEnabled(): bool
    {
        return $this->isEnabledFlag() && $this->baseUrl() !== '' && $this->keyPool->hasActiveKey('mapbox');
    }

    public function routingEnabled(): bool
    {
        return $this->isEnabledFlag() && $this->baseUrl() !== '' && $this->keyPool->hasActiveKey('mapbox');
    }

    public function search(string $query, int $limit = 5): array
    {
        $baseUrl = $this->baseUrl();
        $path = '/geocoding/v5/mapbox.places/'.rawurlencode($query).'.json';
        $endpoint = rtrim($baseUrl, '/').$path;

        $params = [
            'limit' => max(1, min(10, $limit)),
            'language' => 'en',
            'types' => 'place,locality,district,region,neighborhood,poi,address',
        ];
        if ($this->countryCodes() !== '') {
            $params['country'] = $this->countryCodes();
        }
        $geofence = \App\Services\RegionalLocationService::geofenceConfig();
        if ($geofence['enabled']) {
            $params['proximity'] = sprintf('%F,%F', $geofence['proximity_lng'], $geofence['proximity_lat']);
            if (\App\Services\RegionalLocationService::isGeofenceSearchStrict()) {
                $params['bbox'] = sprintf(
                    '%F,%F,%F,%F',
                    $geofence['min_lng'],
                    $geofence['min_lat'],
                    $geofence['max_lng'],
                    $geofence['max_lat']
                );
            }
        }

        $res = $this->executeWithKeyRotation($baseUrl, $path, $params);
        if (! $res['ok']) {
            return [
                'ok' => false,
                'places' => [],
                'engine' => 'mapbox_geocoding',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => $res['error'],
                'key_id' => $res['key_id'],
                'key_label' => $res['key_label'],
            ];
        }

        $payload = $res['json'];
        if (! is_array($payload) || ! isset($payload['features']) || ! is_array($payload['features'])) {
            return [
                'ok' => false,
                'places' => [],
                'engine' => 'mapbox_geocoding',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => is_array($payload) ? (string) ($payload['message'] ?? 'Invalid Mapbox geocoding response') : 'Invalid JSON payload',
                'key_id' => $res['key_id'],
                'key_label' => $res['key_label'],
            ];
        }

        $places = [];
        foreach ($payload['features'] as $feature) {
            $normalized = is_array($feature) ? $this->normalizeFeature($feature) : null;
            if ($normalized !== null) {
                $places[] = $normalized;
            }
        }

        return [
            'ok' => true,
            'places' => $places,
            'engine' => 'mapbox_geocoding',
            'endpoint' => $endpoint,
            'http_status' => $res['http_status'],
            'latency_ms' => $res['latency_ms'],
            'error' => null,
            'key_id' => $res['key_id'],
            'key_label' => $res['key_label'],
        ];
    }

    public function reverse(float $lat, float $lng): array
    {
        $baseUrl = $this->baseUrl();
        $path = sprintf('/geocoding/v5/mapbox.places/%F,%F.json', round($lng, 6), round($lat, 6));
        $endpoint = rtrim($baseUrl, '/').$path;

        $res = $this->executeWithKeyRotation($baseUrl, $path, [
            'limit' => 1,
            'language' => 'en',
            'types' => 'place,locality,district,region',
        ]);

        if (! $res['ok']) {
            return [
                'ok' => false,
                'place' => null,
                'engine' => 'mapbox_geocoding',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => $res['error'],
                'key_id' => $res['key_id'],
                'key_label' => $res['key_label'],
            ];
        }

        $payload = $res['json'];
        $first = is_array($payload['features'][0] ?? null) ? $this->normalizeFeature($payload['features'][0]) : null;

        return [
            'ok' => is_array($payload) && isset($payload['features']),
            'place' => $first !== null ? [
                'lat' => (float) $first['latitude'],
                'lng' => (float) $first['longitude'],
                'name' => (string) $first['name'],
                'state' => $first['state'] ?? null,
                'display_name' => $first['display_name'] ?? null,
            ] : null,
            'engine' => 'mapbox_geocoding',
            'endpoint' => $endpoint,
            'http_status' => $res['http_status'],
            'latency_ms' => $res['latency_ms'],
            'error' => is_array($payload) && isset($payload['message']) ? (string) $payload['message'] : null,
            'key_id' => $res['key_id'],
            'key_label' => $res['key_label'],
        ];
    }

    public function route(float $fromLat, float $fromLng, float $toLat, float $toLng): array
    {
        $baseUrl = $this->baseUrl();
        $profile = $this->profile();
        $path = sprintf('/directions/v5/mapbox/%s/%F,%F;%F,%F', $profile, $fromLng, $fromLat, $toLng, $toLat);
        $endpoint = rtrim($baseUrl, '/').$path;

        $res = $this->executeWithKeyRotation($baseUrl, $path, [
            'overview' => 'full',
            'geometries' => 'geojson',
            'alternatives' => 'false',
            'steps' => 'false',
        ]);

        if (! $res['ok']) {
            return [
                'ok' => false,
                'route' => null,
                'engine' => 'mapbox_directions',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => $res['error'],
                'key_id' => $res['key_id'],
                'key_label' => $res['key_label'],
            ];
        }

        $payload = $res['json'];
        if (! is_array($payload) || ($payload['code'] ?? 'Ok') !== 'Ok') {
            return [
                'ok' => false,
                'route' => null,
                'engine' => 'mapbox_directions',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => is_array($payload) ? (string) ($payload['message'] ?? $payload['code'] ?? 'Mapbox directions error') : 'Invalid JSON payload',
                'key_id' => $res['key_id'],
                'key_label' => $res['key_label'],
            ];
        }

        $route = $payload['routes'][0] ?? null;
        if (! is_array($route) || ! isset($route['distance'], $route['duration']) || (float) $route['distance'] <= 0) {
            return [
                'ok' => true,
                'route' => null,
                'engine' => 'mapbox_directions',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => 'No route returned by Mapbox',
                'key_id' => $res['key_id'],
                'key_label' => $res['key_label'],
            ];
        }

        $geometry = \App\Services\Maps\MapGateway::extractGeoJsonLatLng($route['geometry'] ?? null);

        return [
            'ok' => true,
            'route' => array_filter([
                'distance_km' => max(1, (int) round(((float) $route['distance']) / 1000)),
                'duration_min' => max(1, (int) round(((float) $route['duration']) / 60)),
                'engine' => 'mapbox',
                'profile' => $profile,
                'geometry' => $geometry,
            ], static fn ($v) => $v !== null),
            'engine' => 'mapbox_directions',
            'endpoint' => $endpoint,
            'http_status' => $res['http_status'],
            'latency_ms' => $res['latency_ms'],
            'error' => null,
            'key_id' => $res['key_id'],
            'key_label' => $res['key_label'],
        ];
    }

    /**
     * Execute HTTP GET across the rotated key pool, failing over automatically
     * to the next key on HTTP 401/402/403/429 rate-limit/quota errors.
     *
     * @param  array<string, mixed>  $query
     * @return array{ok: bool, json: mixed, http_status: ?int, latency_ms: int, error: ?string, key_id: ?string, key_label: ?string}
     */
    private function executeWithKeyRotation(string $baseUrl, string $path, array $query): array
    {
        $candidates = $this->keyPool->candidateKeys('mapbox');
        if ($candidates === []) {
            return [
                'ok' => false,
                'json' => null,
                'http_status' => null,
                'latency_ms' => 0,
                'error' => 'All Mapbox API keys are paused or in rate-limit cooldown',
                'key_id' => null,
                'key_label' => null,
            ];
        }

        $lastRes = null;
        foreach ($candidates as $candidate) {
            $token = (string) $candidate['key'];
            $keyId = (string) $candidate['id'];
            $keyLabel = (string) $candidate['label'];

            $res = $this->request($baseUrl, $path, $query + ['access_token' => $token]);
            $res['key_id'] = $keyId;
            $res['key_label'] = $keyLabel;

            if ($res['ok']) {
                $this->keyPool->recordSuccess('mapbox', $keyId);

                return $res;
            }

            $this->keyPool->recordFailure('mapbox', $keyId, $res['http_status'], $res['error']);
            $lastRes = $res;

            if (! $this->keyPool->isRetryableKeyError($res['http_status'])) {
                return $res;
            }
        }

        return $lastRes ?? [
            'ok' => false,
            'json' => null,
            'http_status' => null,
            'latency_ms' => 0,
            'error' => 'Mapbox API call failed',
            'key_id' => null,
            'key_label' => null,
        ];
    }

    /**
     * Proxy a 256px Mapbox Streets raster tile using a pooled access token without exposing tokens in HTML.
     *
     * @return array{ok: bool, body: string, content_type: string}|null
     */
    public function fetchRasterTile(int $z, int $x, int $y): ?array
    {
        if (! $this->routingEnabled() && ! $this->geocodingEnabled()) {
            return null;
        }

        $candidates = $this->keyPool->candidateKeys('mapbox');
        if ($candidates === []) {
            return null;
        }

        $baseUrl = rtrim($this->baseUrl(), '/');
        $path = sprintf('/styles/v1/mapbox/streets-v12/tiles/256/%d/%d/%d', $z, $x, $y);
        $timeout = max(2.0, min(8.0, $this->timeout()));

        foreach ($candidates as $cand) {
            $token = trim((string) ($cand['key'] ?? ''));
            if ($token === '') {
                continue;
            }
            try {
                $response = Http::withOptions(\App\Services\Maps\MapGateway::httpClientOptions())
                    ->timeout($timeout)
                    ->get($baseUrl.$path, [
                        'access_token' => $token,
                    ]);
                if ($response->successful() && $response->body() !== '') {
                    return [
                        'ok' => true,
                        'body' => $response->body(),
                        'content_type' => $response->header('Content-Type') ?: 'image/png',
                    ];
                }
            } catch (\Throwable $e) {
                Log::debug('Mapbox tile proxy warning: '.$e->getMessage());
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{ok: bool, json: mixed, http_status: ?int, latency_ms: int, error: ?string}
     */
    private function request(string $baseUrl, string $path, array $query): array
    {
        $started = microtime(true);

        try {
            $send = fn () => Http::withOptions(\App\Services\Maps\MapGateway::httpClientOptions())
                ->timeout($this->timeout())
                ->acceptJson()
                ->get(rtrim($baseUrl, '/').$path, $query);

            try {
                $response = $send();
            } catch (\Throwable $firstErr) {
                if (! str_contains($firstErr->getMessage(), 'Resolving timed out')) {
                    throw $firstErr;
                }
                $response = $send();
            }
        } catch (\Throwable $e) {
            Log::warning('Mapbox request failed: '.$e->getMessage());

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
            $msg = 'HTTP '.$response->status();
            $jsonErr = $response->json();
            if (is_array($jsonErr) && ! empty($jsonErr['message'])) {
                $msg .= ': '.$jsonErr['message'];
            }
            Log::warning('Mapbox request failed: '.$msg);

            return [
                'ok' => false,
                'json' => $jsonErr,
                'http_status' => $response->status(),
                'latency_ms' => $latencyMs,
                'error' => $msg,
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
     * @param  array<string, mixed>  $feature
     * @return array<string, mixed>|null
     */
    private function normalizeFeature(array $feature): ?array
    {
        $center = $feature['center'] ?? $feature['geometry']['coordinates'] ?? null;
        if (! is_array($center) || count($center) < 2 || ! is_numeric($center[0]) || ! is_numeric($center[1])) {
            return null;
        }

        $lng = (float) $center[0];
        $lat = (float) $center[1];

        $name = trim((string) ($feature['text'] ?? ''));
        if ($name === '') {
            $name = trim(explode(',', (string) ($feature['place_name'] ?? ''))[0]);
        }
        if ($name === '') {
            return null;
        }

        $state = null;
        $district = null;
        $place = null;
        $locality = null;
        $neighborhood = null;

        $context = is_array($feature['context'] ?? null) ? $feature['context'] : [];
        foreach ($context as $ctx) {
            if (! is_array($ctx)) {
                continue;
            }
            $id = (string) ($ctx['id'] ?? '');
            $candidate = trim((string) ($ctx['text'] ?? ''));
            if ($candidate === '') {
                continue;
            }

            if (str_starts_with($id, 'region.')) {
                $state = $candidate;
            } elseif (str_starts_with($id, 'district.')) {
                $district ??= $candidate;
            } elseif (str_starts_with($id, 'place.')) {
                $place ??= $candidate;
            } elseif (str_starts_with($id, 'locality.')) {
                $locality ??= $candidate;
            } elseif (str_starts_with($id, 'neighborhood.')) {
                $neighborhood ??= $candidate;
            }
        }

        if ($state === null && $district !== null) {
            $state = $district;
        }

        $displayName = isset($feature['place_name']) ? (string) $feature['place_name'] : $name;
        $city = \App\Services\GeoCacheService::formatCityParts(
            [$neighborhood, $locality, $place, $district],
            $name,
            $state
        ) ?? \App\Services\GeoCacheService::extractCityContext($name, $state, $displayName);

        return [
            'name' => $name,
            'city' => $city,
            'state' => $state,
            'latitude' => $lat,
            'longitude' => $lng,
            'display_name' => $displayName,
            'place_type' => is_array($feature['place_type'] ?? null) ? ($feature['place_type'][0] ?? null) : null,
            'type' => 'geocoded',
            'badge' => $this->badgeLabel(),
            'is_registered' => false,
            'source' => 'mapbox',
        ];
    }

    private function isEnabledFlag(): bool
    {
        $db = PlatformSetting::safeGet('mapbox_enabled');
        if ($db !== null && $db !== '') {
            return $db === '1';
        }

        return (bool) config('services.mapbox.enabled', false);
    }

    private function baseUrl(): string
    {
        return trim((string) config('services.mapbox.base_url', 'https://api.mapbox.com'));
    }

    private function profile(): string
    {
        $db = PlatformSetting::safeGet('mapbox_profile');
        $raw = $db !== null && $db !== '' ? $db : (string) config('services.mapbox.profile', 'driving');

        return in_array($raw, ['driving', 'driving-traffic'], true) ? $raw : 'driving';
    }

    private function countryCodes(): string
    {
        return trim((string) config('services.mapbox.country_codes', 'in'));
    }

    private function timeout(): float
    {
        return max(0.5, (float) config('services.mapbox.timeout', 4.0));
    }
}
