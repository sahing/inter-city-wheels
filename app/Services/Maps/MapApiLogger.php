<?php

namespace App\Services\Maps;

use App\Models\MapApiLog;
use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Log;

/**
 * Records map API calls and cache hits into map_api_logs for Admin cost & usage analytics.
 *
 * Every failure here is non-fatal so missing tables or transient DB issues never break
 * routing or fare calculation.
 */
class MapApiLogger
{
    private ?bool $tableAvailable = null;

    /**
     * @param  array{
     *   provider: string,
     *   engine?: ?string,
     *   operation: string,
     *   status: string,
     *   is_billable?: bool,
     *   cache_hit?: bool,
     *   query_summary?: ?string,
     *   endpoint?: ?string,
     *   http_status?: ?int,
     *   latency_ms?: ?int,
     *   distance_km?: ?int,
     *   duration_min?: ?int,
     *   error_message?: ?string,
     *   meta?: ?array<string, mixed>
     * }  $entry
     */
    public function record(array $entry): void
    {
        $isCacheHit = (bool) ($entry['cache_hit'] ?? false);
        if ($isCacheHit && ! $this->shouldLogCacheHits()) {
            return;
        }

        if (! $this->isAvailable()) {
            return;
        }

        try {
            $userId = null;
            $ipAddress = null;
            if (function_exists('auth') && auth()->check()) {
                $userId = auth()->id();
            }
            if (function_exists('request') && app()->bound('request')) {
                $ipAddress = request()->ip();
            }

            MapApiLog::create([
                'provider' => mb_substr((string) $entry['provider'], 0, 32),
                'engine' => isset($entry['engine']) && $entry['engine'] !== '' ? mb_substr((string) $entry['engine'], 0, 40) : null,
                'operation' => mb_substr((string) $entry['operation'], 0, 32),
                'status' => mb_substr((string) $entry['status'], 0, 32),
                'is_billable' => (bool) ($entry['is_billable'] ?? false),
                'cache_hit' => $isCacheHit,
                'query_summary' => isset($entry['query_summary']) ? mb_substr((string) $entry['query_summary'], 0, 255) : null,
                'endpoint' => isset($entry['endpoint']) ? mb_substr((string) $entry['endpoint'], 0, 255) : null,
                'http_status' => isset($entry['http_status']) ? (int) $entry['http_status'] : null,
                'latency_ms' => isset($entry['latency_ms']) ? max(0, (int) $entry['latency_ms']) : null,
                'distance_km' => isset($entry['distance_km']) ? max(0, (int) $entry['distance_km']) : null,
                'duration_min' => isset($entry['duration_min']) ? max(0, (int) $entry['duration_min']) : null,
                'error_message' => isset($entry['error_message']) && $entry['error_message'] !== ''
                    ? mb_substr((string) $entry['error_message'], 0, 500)
                    : null,
                'meta' => $entry['meta'] ?? null,
                'user_id' => $userId,
                'ip_address' => $ipAddress ? mb_substr((string) $ipAddress, 0, 45) : null,
            ]);
        } catch (\Throwable $e) {
            $this->tableAvailable = false;
            Log::warning('MapApiLogger write skipped: '.$e->getMessage());
        }
    }

    private function shouldLogCacheHits(): bool
    {
        $setting = PlatformSetting::safeGet('map_log_cache_hits');
        if ($setting !== null && $setting !== '') {
            return $setting === '1';
        }

        return (bool) config('services.maps.log_cache_hits', true);
    }

    private function isAvailable(): bool
    {
        if ($this->tableAvailable !== null) {
            return $this->tableAvailable;
        }

        try {
            $this->tableAvailable = \Illuminate\Support\Facades\Schema::hasTable('map_api_logs');
        } catch (\Throwable) {
            $this->tableAvailable = false;
        }

        return $this->tableAvailable;
    }
}
