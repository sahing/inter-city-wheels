<?php

namespace App\Services;

use App\Services\Maps\MapGateway;

/**
 * Backwards-compatible facade around the modular MapGateway.
 *
 * Existing callers (including legacy tests) resolve OsmGeoService; all lookups
 * now run through the DB-cache-first MapGateway and configured providers
 * (OpenStreetMap, Mapbox, Google Maps, or future drivers).
 */
class OsmGeoService
{
    private readonly MapGateway $gateway;

    public function __construct(
        ?GeoCacheService $geoCache = null,
        ?LocationSearchCacheService $locationSearchCache = null,
        ?MapGateway $gateway = null,
    ) {
        $this->gateway = $gateway ?? new MapGateway($geoCache, $locationSearchCache);
    }

    public function enabled(): bool
    {
        return $this->gateway->geocodingEnabled();
    }

    public function routingEnabled(): bool
    {
        return $this->gateway->routingEnabled();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function search(string $query, int $limit = 5): array
    {
        return $this->gateway->search($query, $limit);
    }

    /**
     * @return array{lat: float, lng: float, name: string, state: ?string, display_name: ?string, source_provider?: ?string, cached?: bool}|null
     */
    public function geocode(string $query): ?array
    {
        return $this->gateway->geocode($query);
    }

    /**
     * @return array{lat: float, lng: float, name: string, state: ?string, display_name: ?string}|null
     */
    public function reverse(float $lat, float $lng): ?array
    {
        return $this->gateway->reverse($lat, $lng);
    }

    /**
     * @return array{distance_km: int, duration_min: int, engine: string, profile: string, cached?: bool}|null
     */
    public function route(
        float $fromLat,
        float $fromLng,
        float $toLat,
        float $toLng,
        ?string $fromName = null,
        ?string $toName = null,
    ): ?array {
        return $this->gateway->route($fromLat, $fromLng, $toLat, $toLng, $fromName, $toName);
    }

    public function formatDuration(int $minutes): string
    {
        return $this->gateway->formatDuration($minutes);
    }
}
