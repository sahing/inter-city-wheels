<?php

namespace App\Services\Maps;

use App\Models\MapApiLog;
use App\Models\PlatformSetting;
use App\Services\GeoCacheService;
use App\Services\LocationSearchCacheService;
use App\Services\Maps\Contracts\MapProviderInterface;
use App\Services\Maps\Providers\GoogleMapsProvider;
use App\Services\Maps\Providers\MapboxMapProvider;
use App\Services\Maps\Providers\OsmMapProvider;
use App\Services\RegionalLocationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Modular Map & Routing Gateway.
 *
 * Enforces a strict DB-first, cache-first lookup pipeline so external map APIs
 * (Mapbox, OpenStreetMap, Google Maps, or future drivers) are only invoked as
 * a fallback when the local database cache does not already have the answer.
 * Every cache hit and API call is recorded in map_api_logs for Admin analytics.
 */
class MapGateway
{
    /** @var array<string, MapProviderInterface> */
    private array $providers = [];

    private readonly GeoCacheService $geoCache;

    private readonly LocationSearchCacheService $locationSearchCache;

    private readonly MapApiLogger $logger;

    /**
     * @param  iterable<MapProviderInterface>|null  $providers
     */
    public function __construct(
        ?GeoCacheService $geoCache = null,
        ?LocationSearchCacheService $locationSearchCache = null,
        ?MapApiLogger $logger = null,
        ?iterable $providers = null,
    ) {
        $this->geoCache = $geoCache ?? new GeoCacheService;
        $this->locationSearchCache = $locationSearchCache ?? new LocationSearchCacheService;
        $this->logger = $logger ?? new MapApiLogger;

        if ($providers !== null) {
            foreach ($providers as $provider) {
                $this->registerProvider($provider);
            }
        } else {
            $this->registerProvider(new GoogleMapsProvider);
            $this->registerProvider(new MapboxMapProvider);
            $this->registerProvider(new OsmMapProvider);
        }
    }

    /**
     * Shared Guzzle/cURL options for outbound map & geolocation HTTP calls.
     * Forces IPv4 DNS resolution on environments where dual-stack AAAA lookups stall.
     *
     * @return array<string, mixed>
     */
    public static function httpClientOptions(): array
    {
        return defined('CURL_IPRESOLVE_V4')
            ? ['curl' => [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4]]
            : [];
    }

    public function registerProvider(MapProviderInterface $provider): void
    {
        $this->providers[$provider->key()] = $provider;
    }

    /**
     * @return array<string, MapProviderInterface>
     */
    public function providers(): array
    {
        return $this->providers;
    }

    /**
     * Ordered list of provider keys to attempt on cache miss.
     *
     * Supports fixed Primary -> Fallback order as well as timely/round-robin/random
     * shuffling across all currently active & configured providers.
     *
     * @return list<string>
     */
    public function configuredChain(): array
    {
        $primary = strtolower(trim((string) (PlatformSetting::safeGet('map_primary_provider')
            ?: config('services.maps.primary_provider', 'google'))));
        $fallback = strtolower(trim((string) (PlatformSetting::safeGet('map_fallback_provider')
            ?: config('services.maps.fallback_provider', 'mapbox'))));
        $routingMode = strtolower(trim((string) (PlatformSetting::safeGet('map_provider_routing_mode', 'priority_fallback')
            ?: 'priority_fallback')));

        $priorityOrder = ['google', 'mapbox', 'osm'];
        $baseOrder = [];
        // Keep any custom registered driver (e.g. non-builtin test/extension driver) ahead if selected as primary.
        if ($primary !== '' && $primary !== 'none' && ! in_array($primary, $priorityOrder, true) && isset($this->providers[$primary])) {
            $baseOrder[] = $primary;
        }
        foreach ($priorityOrder as $builtInKey) {
            if (isset($this->providers[$builtInKey]) && ! in_array($builtInKey, $baseOrder, true)) {
                $baseOrder[] = $builtInKey;
            }
        }
        foreach (array_keys($this->providers) as $key) {
            if (! in_array($key, $baseOrder, true)) {
                $baseOrder[] = $key;
            }
        }

        if ($routingMode === 'priority_fallback' || ! in_array($routingMode, ['round_robin', 'time_window', 'random_shuffle'], true)) {
            $enabledOnly = array_values(array_filter(
                $baseOrder,
                fn (string $key): bool => isset($this->providers[$key])
                    && ($this->providers[$key]->geocodingEnabled() || $this->providers[$key]->routingEnabled())
            ));

            return $enabledOnly;
        }

        // Collect all registered & currently enabled providers in canonical priority order.
        $activeProviders = array_values(array_filter(
            $baseOrder,
            fn (string $key): bool => isset($this->providers[$key])
                && ($this->providers[$key]->geocodingEnabled() || $this->providers[$key]->routingEnabled())
        ));

        $count = count($activeProviders);
        if ($count <= 1) {
            return $activeProviders;
        }

        if ($routingMode === 'random_shuffle') {
            shuffle($activeProviders);

            return $activeProviders;
        }

        if ($routingMode === 'round_robin') {
            $startIdx = 0;
            try {
                $seq = (int) Cache::increment('maps:provider_cursor');
                if ($seq <= 0) {
                    Cache::put('maps:provider_cursor', 1, 86400 * 30);
                    $seq = 1;
                }
                $startIdx = ($seq - 1) % $count;
            } catch (\Throwable) {
                $startIdx = 0;
            }

            return array_values(array_merge(
                array_slice($activeProviders, $startIdx),
                array_slice($activeProviders, 0, $startIdx)
            ));
        }

        // 'time_window' — rotate active providers on the configured interval (default 60 min).
        $intervalRaw = PlatformSetting::safeGet('map_key_rotation_interval_minutes', '60');
        $intervalMin = is_numeric($intervalRaw) ? max(1, min(10080, (int) $intervalRaw)) : 60;
        $slot = intdiv((int) floor(now()->timestamp / 60), $intervalMin);
        $startIdx = $slot % $count;

        return array_values(array_merge(
            array_slice($activeProviders, $startIdx),
            array_slice($activeProviders, 0, $startIdx)
        ));
    }

    public function geocodingEnabled(): bool
    {
        foreach ($this->configuredChain() as $key) {
            if ($this->providers[$key]->geocodingEnabled()) {
                return true;
            }
        }

        return false;
    }

    public function routingEnabled(): bool
    {
        foreach ($this->configuredChain() as $key) {
            if ($this->providers[$key]->routingEnabled()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Search places by free text. Always checks DB place cache before calling any external API.
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(string $query, int $limit = 5): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 3) {
            return [];
        }

        $limit = max(1, min(10, $limit));
        $lowerQuery = mb_strtolower(trim(explode(',', $query)[0]));
        $strictGeofence = RegionalLocationService::isGeofenceSearchStrict();
        $geofenceCfg = RegionalLocationService::geofenceConfig();
        $geofenceKeyPart = $strictGeofence
            ? sprintf('gf:%s,%s,%s,%s', $geofenceCfg['min_lat'], $geofenceCfg['max_lat'], $geofenceCfg['min_lng'], $geofenceCfg['max_lng'])
            : 'gf:off';

        // 1. Durable DB city cache first (zero external API cost).
        if ($this->dbCacheEnabled()) {
            $stored = $this->geoCache->searchPlaces($query, $limit);
            if ($strictGeofence) {
                $stored = array_values(array_filter(
                    $stored,
                    static fn (array $row): bool => RegionalLocationService::isInsideGeofence((float) $row['lat'], (float) $row['lng'])
                ));
            }
            $hasDirectDbMatch = collect($stored)->contains(function (array $row) use ($lowerQuery): bool {
                $nameLower = mb_strtolower(trim((string) $row['name']));

                return $nameLower === $lowerQuery || str_starts_with($nameLower, $lowerQuery);
            });

            if ($hasDirectDbMatch) {
                $this->logger->record([
                    'provider' => 'db_cache',
                    'engine' => 'geo_place_cache',
                    'operation' => 'search',
                    'status' => MapApiLog::STATUS_CACHE_HIT,
                    'is_billable' => false,
                    'cache_hit' => true,
                    'query_summary' => $query,
                    'meta' => ['result_count' => count($stored)],
                ]);

                return array_map(static fn (array $row): array => [
                    'name' => $row['name'],
                    'city' => $row['city'] ?? GeoCacheService::extractCityContext(
                        (string) $row['name'],
                        $row['state'] ?? null,
                        $row['display_name'] ?? null
                    ),
                    'state' => $row['state'],
                    'display_name' => $row['display_name'],
                    'latitude' => (float) $row['lat'],
                    'longitude' => (float) $row['lng'],
                    'source' => $row['source_provider'] ?? 'db_cache',
                    'cached' => true,
                ], $stored);
            }
        }

        // 2. Negative cache gate prevents repeating failed lookups.
        if ($this->locationSearchCache->hasRecentFailure($query)) {
            $this->logger->record([
                'provider' => 'db_cache',
                'engine' => 'location_search_requests',
                'operation' => 'search',
                'status' => MapApiLog::STATUS_NEGATIVE_CACHE_HIT,
                'is_billable' => false,
                'cache_hit' => true,
                'query_summary' => $query,
            ]);

            return [];
        }

        // 3. Volatile HTTP cache (same active chain + geofence scope).
        $chain = $this->configuredChain();
        $cacheKey = 'maps:search:v3:'.md5(mb_strtolower($query).'|'.$limit.'|'.implode(',', $chain).'|'.$geofenceKeyPart);
        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && $cached !== []) {
                $this->logger->record([
                    'provider' => 'db_cache',
                    'engine' => 'http_cache',
                    'operation' => 'search',
                    'status' => MapApiLog::STATUS_CACHE_HIT,
                    'is_billable' => false,
                    'cache_hit' => true,
                    'query_summary' => $query,
                    'meta' => ['result_count' => count($cached)],
                ]);

                return $cached;
            }
        } catch (\Throwable $e) {
            Log::warning('MapGateway search cache read failed: '.$e->getMessage());
        }

        // 4. Fallback to configured API providers in priority order.
        $fresh = null;
        $usedProvider = null;

        foreach ($chain as $idx => $providerKey) {
            $provider = $this->providers[$providerKey];
            if (! $provider->geocodingEnabled()) {
                continue;
            }

            $res = $provider->search($query, $limit);
            $places = is_array($res['places'] ?? null) ? $res['places'] : [];

            $status = ! ($res['ok'] ?? false)
                ? MapApiLog::STATUS_FAILED
                : ($places === [] ? MapApiLog::STATUS_EMPTY : MapApiLog::STATUS_SUCCESS);

            $this->logger->record([
                'provider' => $provider->key(),
                'engine' => $res['engine'] ?? $provider->key(),
                'operation' => 'search',
                'status' => $status,
                'is_billable' => true,
                'cache_hit' => false,
                'query_summary' => $query,
                'endpoint' => $res['endpoint'] ?? null,
                'http_status' => $res['http_status'] ?? null,
                'latency_ms' => $res['latency_ms'] ?? null,
                'error_message' => $res['error'] ?? null,
                'meta' => array_filter([
                    'result_count' => count($places),
                    'attempt' => $idx + 1,
                    'key_id' => $res['key_id'] ?? null,
                    'key_label' => $res['key_label'] ?? null,
                ], static fn ($v) => $v !== null),
            ]);

            if (($res['ok'] ?? false) && $places !== []) {
                $fresh = $places;
                $usedProvider = $provider;
                break;
            }

            if ($res['ok'] ?? false) {
                $fresh = [];
            }
        }

        if ($fresh === null) {
            return [];
        }

        $hadRawMatch = collect($fresh)->contains(function (array $place) use ($lowerQuery): bool {
            $name = mb_strtolower(trim((string) ($place['name'] ?? '')));

            return $name === $lowerQuery || str_starts_with($name, $lowerQuery);
        });

        if ($strictGeofence && $fresh !== []) {
            $fresh = array_values(array_filter(
                $fresh,
                static fn (array $place): bool => RegionalLocationService::isInsideGeofence(
                    isset($place['latitude']) ? (float) $place['latitude'] : null,
                    isset($place['longitude']) ? (float) $place['longitude'] : null
                )
            ));
        }

        $hasDirectMatch = collect($fresh)->contains(function (array $place) use ($lowerQuery): bool {
            $name = mb_strtolower(trim((string) ($place['name'] ?? '')));

            return $name === $lowerQuery || str_starts_with($name, $lowerQuery);
        });
        if (! $hasDirectMatch && (! $strictGeofence || ! $hadRawMatch)) {
            $this->locationSearchCache->recordUnresolvedSearch($query, true);
        }

        if ($fresh === []) {
            return [];
        }

        // Persist discovered places in durable DB cache immediately.
        $seenNamesForStorage = [];
        foreach ($fresh as $place) {
            $lat = (float) $place['latitude'];
            $lng = (float) $place['longitude'];
            $beyondRegion = ! RegionalLocationService::isWithinServiceRegion($lat, $lng, (string) $place['name']);
            $rawName = (string) $place['name'];
            $nameKey = mb_strtolower(trim($rawName));

            // Keep first occurrence under canonical name key for single-name geocode() lookups,
            // and disambiguate subsequent same-named places (e.g. multiple Kantanagars in a district)
            // by city context + coordinates so they do not overwrite each other in geo_place_cache.
            $storageKey = ! isset($seenNamesForStorage[$nameKey])
                ? $rawName
                : sprintf('%s|%s|%.3f,%.3f', $rawName, (string) ($place['city'] ?? $place['state'] ?? ''), $lat, $lng);
            $seenNamesForStorage[$nameKey] = true;

            $this->geoCache->rememberPlace($rawName, [
                'storage_key' => $storageKey,
                'query' => $rawName,
                'lat' => $lat,
                'lng' => $lng,
                'name' => $rawName,
                'state' => $place['state'] ?? null,
                'display_name' => $place['display_name'] ?? null,
                'is_beyond_region' => $beyondRegion,
                'source_provider' => $usedProvider?->key(),
            ]);
        }

        try {
            Cache::put($cacheKey, $fresh, max(0, (int) config('services.osm.cache_ttl', 604800)));
        } catch (\Throwable $e) {
            Log::warning('MapGateway search cache write failed: '.$e->getMessage());
        }

        return $fresh;
    }

    /**
     * Geocode a single free-text place name using DB cache first, then configured providers.
     *
     * @return array{lat: float, lng: float, name: string, state: ?string, display_name: ?string, source_provider?: ?string, cached?: bool}|null
     */
    public function geocode(string $query): ?array
    {
        $query = trim($query);
        if ($query === '') {
            return null;
        }

        if ($this->dbCacheEnabled()) {
            $stored = $this->geoCache->place($query);
            if ($stored !== null) {
                $this->logger->record([
                    'provider' => 'db_cache',
                    'engine' => 'geo_place_cache',
                    'operation' => 'geocode',
                    'status' => MapApiLog::STATUS_CACHE_HIT,
                    'is_billable' => false,
                    'cache_hit' => true,
                    'query_summary' => $query,
                ]);

                return $stored;
            }
        }

        foreach ($this->search($query, 1) as $result) {
            $sourceProvider = (string) ($result['source'] ?? 'osm');
            $place = [
                'lat' => (float) $result['latitude'],
                'lng' => (float) $result['longitude'],
                'name' => (string) $result['name'],
                'state' => $result['state'] ?? null,
                'display_name' => $result['display_name'] ?? null,
                'source_provider' => $sourceProvider,
            ];

            $this->geoCache->rememberPlace($query, $place);

            return $place;
        }

        return null;
    }

    /**
     * Reverse geocode a coordinate pair. Checks DB cache by rounded coordinates first.
     *
     * @return array{lat: float, lng: float, name: string, state: ?string, display_name: ?string}|null
     */
    public function reverse(float $lat, float $lng): ?array
    {
        if (! $this->validCoordinates($lat, $lng)) {
            return null;
        }

        $latRounded = round($lat, 4);
        $lngRounded = round($lng, 4);
        $coordSummary = round($lat, 6).', '.round($lng, 6);
        $reverseCacheQuery = sprintf('reverse:%.4f,%.4f', $latRounded, $lngRounded);

        if ($this->dbCacheEnabled()) {
            $stored = $this->geoCache->place($reverseCacheQuery);
            if ($stored !== null) {
                $this->logger->record([
                    'provider' => 'db_cache',
                    'engine' => 'geo_place_cache',
                    'operation' => 'reverse',
                    'status' => MapApiLog::STATUS_CACHE_HIT,
                    'is_billable' => false,
                    'cache_hit' => true,
                    'query_summary' => $coordSummary,
                ]);

                return [
                    'lat' => (float) $stored['lat'],
                    'lng' => (float) $stored['lng'],
                    'name' => (string) $stored['name'],
                    'state' => $stored['state'] ?? null,
                    'display_name' => $stored['display_name'] ?? null,
                ];
            }
        }

        foreach ($this->configuredChain() as $idx => $providerKey) {
            $provider = $this->providers[$providerKey];
            if (! $provider->geocodingEnabled()) {
                continue;
            }

            $res = $provider->reverse($lat, $lng);
            $place = $res['place'] ?? null;

            $status = ! ($res['ok'] ?? false)
                ? MapApiLog::STATUS_FAILED
                : ($place === null ? MapApiLog::STATUS_EMPTY : MapApiLog::STATUS_SUCCESS);

            $this->logger->record([
                'provider' => $provider->key(),
                'engine' => $res['engine'] ?? $provider->key(),
                'operation' => 'reverse',
                'status' => $status,
                'is_billable' => true,
                'cache_hit' => false,
                'query_summary' => $coordSummary,
                'endpoint' => $res['endpoint'] ?? null,
                'http_status' => $res['http_status'] ?? null,
                'latency_ms' => $res['latency_ms'] ?? null,
                'error_message' => $res['error'] ?? null,
                'meta' => array_filter([
                    'attempt' => $idx + 1,
                    'key_id' => $res['key_id'] ?? null,
                    'key_label' => $res['key_label'] ?? null,
                ], static fn ($v) => $v !== null),
            ]);

            if (($res['ok'] ?? false) && is_array($place)) {
                $this->geoCache->rememberPlace($reverseCacheQuery, $place + [
                    'source_provider' => $provider->key(),
                ]);

                return $place;
            }
        }

        return null;
    }

    /**
     * Resolve driving distance & duration between two coordinates.
     *
     * Order: Volatile cache -> Durable DB cache (geo_route_cache) -> Configured API provider chain.
     *
     * @return array{distance_km: int, duration_min: int, engine: string, profile: string, cached?: bool}|null
     */
    public function route(
        float $fromLat,
        float $fromLng,
        float $toLat,
        float $toLng,
        ?string $fromName = null,
        ?string $toName = null,
        bool $requireGeometry = false,
    ): ?array {
        if (! $this->validCoordinates($fromLat, $fromLng) || ! $this->validCoordinates($toLat, $toLng)) {
            return null;
        }

        $fromLat = round($fromLat, 5);
        $fromLng = round($fromLng, 5);
        $toLat = round($toLat, 5);
        $toLng = round($toLng, 5);

        $routeSummary = ($fromName && $toName)
            ? trim($fromName).' → '.trim($toName)
            : sprintf('%.4f,%.4f → %.4f,%.4f', $fromLat, $fromLng, $toLat, $toLng);

        $chain = $this->configuredChain();
        $routingMode = strtolower(trim((string) (PlatformSetting::safeGet('map_provider_routing_mode', 'priority_fallback')
            ?: 'priority_fallback')));
        $activeKey = '';
        foreach ($chain as $provKey) {
            if ($this->providers[$provKey]->routingEnabled()) {
                $activeKey = $provKey;
                break;
            }
        }
        $expectedEngine = $activeKey !== '' ? $this->providers[$activeKey]->routeEngine() : null;
        $cacheKey = 'maps:route:'.md5($fromLat.','.$fromLng.'|'.$toLat.','.$toLng.'|'.$activeKey);
        $fallbackCached = null;

        try {
            $httpCached = Cache::get($cacheKey);
            if (is_array($httpCached) && isset($httpCached['distance_km'])) {
                $hasGeom = ! empty($httpCached['geometry']) && is_array($httpCached['geometry']);
                $engineMatches = $expectedEngine === null
                    || $routingMode !== 'priority_fallback'
                    || (($httpCached['engine'] ?? '') === $expectedEngine);
                if ($engineMatches && (! $requireGeometry || $hasGeom)) {
                    $this->logger->record([
                        'provider' => 'db_cache',
                        'engine' => (string) ($httpCached['engine'] ?? 'http_cache'),
                        'operation' => 'route',
                        'status' => MapApiLog::STATUS_CACHE_HIT,
                        'is_billable' => false,
                        'cache_hit' => true,
                        'query_summary' => $routeSummary,
                        'distance_km' => (int) $httpCached['distance_km'],
                        'duration_min' => (int) ($httpCached['duration_min'] ?? 0),
                    ]);

                    return $httpCached;
                }
                if ($engineMatches) {
                    $fallbackCached = $httpCached;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('MapGateway route cache read failed: '.$e->getMessage());
        }

        if ($this->dbCacheEnabled()) {
            $stored = $this->geoCache->route($fromLat, $fromLng, $toLat, $toLng);
            if ($stored !== null) {
                $hasGeom = ! empty($stored['geometry']) && is_array($stored['geometry']);
                $engineMatches = $expectedEngine === null
                    || $routingMode !== 'priority_fallback'
                    || (($stored['engine'] ?? '') === $expectedEngine);
                if ($engineMatches && (! $requireGeometry || $hasGeom)) {
                    $this->logger->record([
                        'provider' => 'db_cache',
                        'engine' => (string) ($stored['engine'] ?? 'geo_route_cache'),
                        'operation' => 'route',
                        'status' => MapApiLog::STATUS_CACHE_HIT,
                        'is_billable' => false,
                        'cache_hit' => true,
                        'query_summary' => $routeSummary,
                        'distance_km' => (int) $stored['distance_km'],
                        'duration_min' => (int) $stored['duration_min'],
                    ]);

                    try {
                        Cache::put($cacheKey, $stored, max(0, (int) config('services.osm.route_cache_ttl', 43200)));
                    } catch (\Throwable) {
                    }

                    return $stored;
                }
                if ($engineMatches) {
                    $fallbackCached = $fallbackCached ?? $stored;
                }
            }
        }

        // DB cache miss: try configured API providers in priority order.
        foreach ($chain as $idx => $providerKey) {
            $provider = $this->providers[$providerKey];
            if (! $provider->routingEnabled()) {
                continue;
            }

            $res = $provider->route($fromLat, $fromLng, $toLat, $toLng);
            $measured = $res['route'] ?? null;

            $status = ! ($res['ok'] ?? false)
                ? MapApiLog::STATUS_FAILED
                : ($measured === null ? MapApiLog::STATUS_EMPTY : MapApiLog::STATUS_SUCCESS);

            $this->logger->record([
                'provider' => $provider->key(),
                'engine' => $res['engine'] ?? $provider->routeEngine(),
                'operation' => 'route',
                'status' => $status,
                'is_billable' => true,
                'cache_hit' => false,
                'query_summary' => $routeSummary,
                'endpoint' => $res['endpoint'] ?? null,
                'http_status' => $res['http_status'] ?? null,
                'latency_ms' => $res['latency_ms'] ?? null,
                'distance_km' => is_array($measured) ? (int) $measured['distance_km'] : null,
                'duration_min' => is_array($measured) ? (int) $measured['duration_min'] : null,
                'error_message' => $res['error'] ?? null,
                'meta' => array_filter([
                    'from_lat' => $fromLat,
                    'from_lng' => $fromLng,
                    'to_lat' => $toLat,
                    'to_lng' => $toLng,
                    'attempt' => $idx + 1,
                    'key_id' => $res['key_id'] ?? null,
                    'key_label' => $res['key_label'] ?? null,
                ], static fn ($v) => $v !== null),
            ]);

            if (($res['ok'] ?? false) && is_array($measured)) {
                $this->geoCache->rememberRoute(
                    $fromLat,
                    $fromLng,
                    $toLat,
                    $toLng,
                    $measured,
                    $provider->routeEngine(),
                    $fromName,
                    $toName
                );

                try {
                    Cache::put($cacheKey, $measured, max(0, (int) config('services.osm.route_cache_ttl', 43200)));
                } catch (\Throwable) {
                }

                return $measured;
            }
        }

        return $fallbackCached;
    }

    /**
     * Convert a GeoJSON LineString geometry into Leaflet [[lat, lng], ...] coordinates.
     *
     * @return list<array{0: float, 1: float}>|null
     */
    public static function extractGeoJsonLatLng(mixed $geometry): ?array
    {
        $raw = is_array($geometry) ? ($geometry['coordinates'] ?? null) : null;
        if (! is_array($raw) || count($raw) < 2) {
            return null;
        }

        $points = [];
        foreach ($raw as $coord) {
            if (is_array($coord) && count($coord) >= 2 && is_numeric($coord[0]) && is_numeric($coord[1])) {
                $points[] = [round((float) $coord[1], 5), round((float) $coord[0], 5)];
            }
        }

        return count($points) >= 2 ? $points : null;
    }

    /**
     * Decode a Google encoded polyline string into Leaflet [[lat, lng], ...] coordinates.
     *
     * @return list<array{0: float, 1: float}>|null
     */
    public static function decodePolyline(string $encoded): ?array
    {
        $len = strlen($encoded);
        if ($len === 0) {
            return null;
        }

        $points = [];
        $index = 0;
        $lat = 0;
        $lng = 0;

        while ($index < $len) {
            $result = 0;
            $shift = 0;
            do {
                if ($index >= $len) {
                    break 2;
                }
                $b = ord($encoded[$index++]) - 63;
                $result |= ($b & 0x1F) << $shift;
                $shift += 5;
            } while ($b >= 0x20);
            $lat += (($result & 1) !== 0) ? ~($result >> 1) : ($result >> 1);

            $result = 0;
            $shift = 0;
            do {
                if ($index >= $len) {
                    break 2;
                }
                $b = ord($encoded[$index++]) - 63;
                $result |= ($b & 0x1F) << $shift;
                $shift += 5;
            } while ($b >= 0x20);
            $lng += (($result & 1) !== 0) ? ~($result >> 1) : ($result >> 1);

            $points[] = [round($lat / 1e5, 5), round($lng / 1e5, 5)];
        }

        return count($points) >= 2 ? $points : null;
    }

    public function formatDuration(int $minutes): string
    {
        $minutes = max(0, $minutes);
        $hours = intdiv($minutes, 60);
        $mins = $minutes % 60;

        if ($hours > 0) {
            return $mins > 0 ? "{$hours}h {$mins}m" : "{$hours}h";
        }

        return "{$mins}m";
    }

    public function providerForEngine(?string $engine): ?MapProviderInterface
    {
        $eng = strtolower(trim((string) $engine));
        if ($eng === '' || $eng === 'osrm' || $eng === 'osm') {
            return $this->providers['osm'] ?? null;
        }
        if ($eng === 'mapbox') {
            return $this->providers['mapbox'] ?? null;
        }
        if ($eng === 'google' || $eng === 'google_maps') {
            return $this->providers['google'] ?? null;
        }

        return $this->providers[$eng] ?? null;
    }

    public function geocodeSourceFor(?string $sourceProvider): string
    {
        $provider = $this->providerForEngine($sourceProvider);

        return $provider ? $provider->geocodeSourceKey() : 'osm_geocode';
    }

    public function routeSourceSuffixFor(?string $engine): string
    {
        $provider = $this->providerForEngine($engine);

        return $provider ? $provider->routeSourceSuffix() : 'osrm_route';
    }

    private function dbCacheEnabled(): bool
    {
        $dbSetting = PlatformSetting::safeGet('map_db_cache_enabled');
        if ($dbSetting !== null && $dbSetting !== '') {
            return $dbSetting === '1';
        }

        return (bool) config('services.maps.cache_first', true);
    }

    private function validCoordinates(float $lat, float $lng): bool
    {
        return $lat >= -90.0 && $lat <= 90.0
            && $lng >= -180.0 && $lng <= 180.0
            && ! ($lat === 0.0 && $lng === 0.0);
    }
}
