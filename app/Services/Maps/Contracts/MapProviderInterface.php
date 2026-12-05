<?php

namespace App\Services\Maps\Contracts;

interface MapProviderInterface
{
    /** Unique machine key (e.g. 'osm', 'mapbox', 'google'). */
    public function key(): string;

    /** Human-readable provider label for Admin UI and logs. */
    public function label(): string;

    /** Engine tag stored in geo_route_cache (e.g. 'osrm', 'mapbox', 'google'). */
    public function routeEngine(): string;

    /** Source token used when endpoints were geocoded by this provider. */
    public function geocodeSourceKey(): string;

    /** Source suffix used when distance was routed by this provider. */
    public function routeSourceSuffix(): string;

    /** Badge shown on search autocomplete results from this provider. */
    public function badgeLabel(): string;

    public function geocodingEnabled(): bool;

    public function routingEnabled(): bool;

    /**
     * Search places by free text.
     *
     * @return array{
     *   ok: bool,
     *   places: array<int, array<string, mixed>>,
     *   engine: string,
     *   endpoint: string,
     *   http_status: ?int,
     *   latency_ms: int,
     *   error: ?string
     * }
     */
    public function search(string $query, int $limit = 5): array;

    /**
     * Reverse geocode a coordinate pair into a place name.
     *
     * @return array{
     *   ok: bool,
     *   place: ?array{lat: float, lng: float, name: string, state: ?string, display_name: ?string},
     *   engine: string,
     *   endpoint: string,
     *   http_status: ?int,
     *   latency_ms: int,
     *   error: ?string
     * }
     */
    public function reverse(float $lat, float $lng): array;

    /**
     * Compute real driving distance and duration between two coordinates.
     *
     * @return array{
     *   ok: bool,
     *   route: ?array{distance_km: int, duration_min: int, engine: string, profile: string},
     *   engine: string,
     *   endpoint: string,
     *   http_status: ?int,
     *   latency_ms: int,
     *   error: ?string
     * }
     */
    public function route(float $fromLat, float $fromLng, float $toLat, float $toLng): array;
}
