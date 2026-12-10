<?php

namespace App\Services\Maps\Providers;

use App\Models\PlatformSetting;
use App\Services\Maps\ApiKeyPoolManager;
use App\Services\Maps\Contracts\MapProviderInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Modular Google Maps Platform provider (Geocoding API + Directions API).
 *
 * Supports multi-key rotation & automatic rate-limit failover via ApiKeyPoolManager.
 */
class GoogleMapsProvider implements MapProviderInterface
{
    private readonly ApiKeyPoolManager $keyPool;

    public function __construct(?ApiKeyPoolManager $keyPool = null)
    {
        $this->keyPool = $keyPool ?? new ApiKeyPoolManager;
    }

    public function key(): string
    {
        return 'google';
    }

    public function label(): string
    {
        return 'Google Maps (Geocoding + Directions)';
    }

    public function routeEngine(): string
    {
        return 'google';
    }

    public function geocodeSourceKey(): string
    {
        return 'google_geocode';
    }

    public function routeSourceSuffix(): string
    {
        return 'google_route';
    }

    public function badgeLabel(): string
    {
        return 'Google Maps';
    }

    public function geocodingEnabled(): bool
    {
        return $this->isEnabledFlag() && $this->baseUrl() !== '' && $this->keyPool->hasActiveKey('google');
    }

    public function routingEnabled(): bool
    {
        return $this->isEnabledFlag() && $this->baseUrl() !== '' && $this->keyPool->hasActiveKey('google');
    }

    public function search(string $query, int $limit = 5): array
    {
        $baseUrl = $this->baseUrl();
        $path = '/maps/api/geocode/json';
        $endpoint = rtrim($baseUrl, '/').$path;

        $params = [
            'address' => $query,
            'language' => 'en',
        ];
        if ($this->countryCodes() !== '') {
            $params['components'] = 'country:'.strtoupper($this->countryCodes());
        }
        $geofence = \App\Services\RegionalLocationService::geofenceConfig();
        if ($geofence['enabled']) {
            $params['bounds'] = sprintf(
                '%F,%F|%F,%F',
                $geofence['min_lat'],
                $geofence['min_lng'],
                $geofence['max_lat'],
                $geofence['max_lng']
            );
        }

        $res = $this->executeWithKeyRotation($baseUrl, $path, $params);
        if (! $res['ok']) {
            return [
                'ok' => false,
                'places' => [],
                'engine' => 'google_geocoding',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => $res['error'],
                'key_id' => $res['key_id'],
                'key_label' => $res['key_label'],
            ];
        }

        $payload = $res['json'];
        $places = [];
        foreach (array_slice((array) ($payload['results'] ?? []), 0, max(1, $limit)) as $row) {
            $normalized = is_array($row) ? $this->normalizeResult($row) : null;
            if ($normalized !== null) {
                $places[] = $normalized;
            }
        }

        return [
            'ok' => true,
            'places' => $places,
            'engine' => 'google_geocoding',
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
        $path = '/maps/api/geocode/json';
        $endpoint = rtrim($baseUrl, '/').$path;

        $res = $this->executeWithKeyRotation($baseUrl, $path, [
            'latlng' => round($lat, 6).','.round($lng, 6),
            'language' => 'en',
        ]);

        if (! $res['ok']) {
            return [
                'ok' => false,
                'place' => null,
                'engine' => 'google_geocoding',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => $res['error'],
                'key_id' => $res['key_id'],
                'key_label' => $res['key_label'],
            ];
        }

        $payload = $res['json'];
        $first = is_array($payload['results'][0] ?? null) ? $this->normalizeResult($payload['results'][0]) : null;

        return [
            'ok' => true,
            'place' => $first !== null ? [
                'lat' => (float) $first['latitude'],
                'lng' => (float) $first['longitude'],
                'name' => (string) $first['name'],
                'state' => $first['state'] ?? null,
                'display_name' => $first['display_name'] ?? null,
            ] : null,
            'engine' => 'google_geocoding',
            'endpoint' => $endpoint,
            'http_status' => $res['http_status'],
            'latency_ms' => $res['latency_ms'],
            'error' => null,
            'key_id' => $res['key_id'],
            'key_label' => $res['key_label'],
        ];
    }

    public function route(float $fromLat, float $fromLng, float $toLat, float $toLng): array
    {
        $baseUrl = $this->baseUrl();
        $path = '/maps/api/directions/json';
        $endpoint = rtrim($baseUrl, '/').$path;

        $res = $this->executeWithKeyRotation($baseUrl, $path, [
            'origin' => round($fromLat, 6).','.round($fromLng, 6),
            'destination' => round($toLat, 6).','.round($toLng, 6),
            'mode' => 'driving',
        ]);

        if (! $res['ok']) {
            return [
                'ok' => false,
                'route' => null,
                'engine' => 'google_directions',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => $res['error'],
                'key_id' => $res['key_id'],
                'key_label' => $res['key_label'],
            ];
        }

        $payload = $res['json'];
        $leg = $payload['routes'][0]['legs'][0] ?? null;
        $meters = is_array($leg) ? (float) ($leg['distance']['value'] ?? 0) : 0.0;
        $seconds = is_array($leg) ? (float) ($leg['duration']['value'] ?? 0) : 0.0;

        if ($meters <= 0) {
            return [
                'ok' => true,
                'route' => null,
                'engine' => 'google_directions',
                'endpoint' => $endpoint,
                'http_status' => $res['http_status'],
                'latency_ms' => $res['latency_ms'],
                'error' => 'No route returned by Google Maps',
                'key_id' => $res['key_id'],
                'key_label' => $res['key_label'],
            ];
        }

        $encodedPoly = $payload['routes'][0]['overview_polyline']['points'] ?? null;
        $geometry = is_string($encodedPoly) && $encodedPoly !== ''
            ? \App\Services\Maps\MapGateway::decodePolyline($encodedPoly)
            : null;

        return [
            'ok' => true,
            'route' => array_filter([
                'distance_km' => max(1, (int) round($meters / 1000)),
                'duration_min' => max(1, (int) round($seconds / 60)),
                'engine' => 'google',
                'profile' => 'driving',
                'geometry' => $geometry,
            ], static fn ($v) => $v !== null),
            'engine' => 'google_directions',
            'endpoint' => $endpoint,
            'http_status' => $res['http_status'],
            'latency_ms' => $res['latency_ms'],
            'error' => null,
            'key_id' => $res['key_id'],
            'key_label' => $res['key_label'],
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{ok: bool, json: mixed, http_status: ?int, latency_ms: int, error: ?string, key_id: ?string, key_label: ?string}
     */
    private function executeWithKeyRotation(string $baseUrl, string $path, array $query): array
    {
        $candidates = $this->keyPool->candidateKeys('google');
        if ($candidates === []) {
            return [
                'ok' => false,
                'json' => null,
                'http_status' => null,
                'latency_ms' => 0,
                'error' => 'All Google Maps API keys are paused or in rate-limit cooldown',
                'key_id' => null,
                'key_label' => null,
            ];
        }

        $lastRes = null;
        foreach ($candidates as $candidate) {
            $apiKey = (string) $candidate['key'];
            $keyId = (string) $candidate['id'];
            $keyLabel = (string) $candidate['label'];

            $res = $this->request($baseUrl, $path, $query + ['key' => $apiKey]);
            $res['key_id'] = $keyId;
            $res['key_label'] = $keyLabel;

            $payload = $res['json'];
            $apiStatus = is_array($payload) ? (string) ($payload['status'] ?? '') : '';
            $quotaError = in_array($apiStatus, ['OVER_QUERY_LIMIT', 'OVER_DAILY_LIMIT', 'REQUEST_DENIED'], true);

            if ($res['ok'] && is_array($payload) && in_array($apiStatus, ['OK', 'ZERO_RESULTS', 'NOT_FOUND'], true)) {
                $this->keyPool->recordSuccess('google', $keyId);

                return $res;
            }

            $effectiveHttp = $quotaError ? 429 : $res['http_status'];
            $errMsg = $res['error'] ?: (is_array($payload) ? (string) ($payload['error_message'] ?? $apiStatus ?: 'Google Maps API error') : 'Invalid JSON payload');
            $res['ok'] = false;
            $res['error'] = $errMsg;
            if ($quotaError && ! $res['http_status']) {
                $res['http_status'] = 429;
            }

            $this->keyPool->recordFailure('google', $keyId, $effectiveHttp, $errMsg);
            $lastRes = $res;

            if (! $this->keyPool->isRetryableKeyError($effectiveHttp)) {
                return $res;
            }
        }

        return $lastRes ?? [
            'ok' => false,
            'json' => null,
            'http_status' => null,
            'latency_ms' => 0,
            'error' => 'Google Maps API call failed',
            'key_id' => null,
            'key_label' => null,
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
            $response = Http::withOptions(\App\Services\Maps\MapGateway::httpClientOptions())
                ->timeout($this->timeout())
                ->acceptJson()
                ->get(rtrim($baseUrl, '/').$path, $query);
        } catch (\Throwable $e) {
            Log::warning('Google Maps request failed: '.$e->getMessage());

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
            Log::warning('Google Maps request returned HTTP '.$response->status());

            return [
                'ok' => false,
                'json' => $response->json(),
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
    private function normalizeResult(array $row): ?array
    {
        $loc = $row['geometry']['location'] ?? null;
        if (! is_array($loc) || ! isset($loc['lat'], $loc['lng']) || ! is_numeric($loc['lat']) || ! is_numeric($loc['lng'])) {
            return null;
        }

        $components = is_array($row['address_components'] ?? null) ? $row['address_components'] : [];
        $name = '';
        $state = null;
        $sublocality = null;
        $locality = null;
        $district = null;

        foreach ($components as $comp) {
            if (! is_array($comp)) {
                continue;
            }
            $types = is_array($comp['types'] ?? null) ? $comp['types'] : [];
            $longName = trim((string) ($comp['long_name'] ?? ''));
            if ($longName === '') {
                continue;
            }

            if ($name === '' && (in_array('locality', $types, true) || in_array('administrative_area_level_3', $types, true) || in_array('sublocality', $types, true))) {
                $name = $longName;
            }
            if ($sublocality === null && (in_array('sublocality_level_1', $types, true) || in_array('sublocality', $types, true))) {
                $sublocality = $longName;
            }
            if ($locality === null && (in_array('locality', $types, true) || in_array('administrative_area_level_3', $types, true))) {
                $locality = $longName;
            }
            if ($district === null && in_array('administrative_area_level_2', $types, true)) {
                $district = $longName;
            }
            if ($state === null && in_array('administrative_area_level_1', $types, true)) {
                $state = $longName;
            }
        }

        if ($name === '') {
            $name = trim(explode(',', (string) ($row['formatted_address'] ?? ''))[0]);
        }

        if ($name === '') {
            return null;
        }

        $displayName = isset($row['formatted_address']) ? (string) $row['formatted_address'] : $name;
        $city = \App\Services\GeoCacheService::formatCityParts([$sublocality, $locality, $district], $name, $state)
            ?? \App\Services\GeoCacheService::extractCityContext($name, $state, $displayName);

        return [
            'name' => $name,
            'city' => $city,
            'state' => $state,
            'latitude' => (float) $loc['lat'],
            'longitude' => (float) $loc['lng'],
            'display_name' => $displayName,
            'place_type' => $row['types'][0] ?? null,
            'type' => 'geocoded',
            'badge' => $this->badgeLabel(),
            'is_registered' => false,
            'source' => 'google',
        ];
    }

    private function isEnabledFlag(): bool
    {
        $db = PlatformSetting::safeGet('google_maps_enabled');
        if ($db !== null && $db !== '') {
            return $db === '1';
        }

        return (bool) config('services.google_maps.enabled', false);
    }

    private function baseUrl(): string
    {
        return trim((string) config('services.google_maps.base_url', 'https://maps.googleapis.com'));
    }

    private function countryCodes(): string
    {
        return trim((string) config('services.google_maps.country_codes', 'in'));
    }

    private function timeout(): float
    {
        return max(0.5, (float) config('services.google_maps.timeout', 4.0));
    }
}
