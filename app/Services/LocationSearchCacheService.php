<?php

namespace App\Services;

use App\Models\LocationSearchRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LocationSearchCacheService
{
    public function hasRecentFailure(string $query): bool
    {
        $key = $this->queryKey($query);

        if ($key === null) {
            return false;
        }

        $hours = max(1, (int) config('services.osm.negative_cache_hours', 24));

        $row = LocationSearchRequest::query()
            ->where('query_key', $key)
            ->whereNotNull('last_geocode_attempt_at')
            ->where('last_geocode_attempt_at', '>=', now()->subHours($hours))
            ->first();

        if ($row === null) {
            return false;
        }

        $row->increment('cache_hits');

        return true;
    }

    public function recordUnresolvedSearch(string $query, bool $geocodeAttempted): void
    {
        $clean = $this->cleanQuery($query);
        $key = $this->queryKey($clean);

        if ($key === null) {
            return;
        }

        $recentFailure = $geocodeAttempted && $this->hasRecentFailure($clean);
        $now = now();
        DB::table('location_search_requests')->insertOrIgnore([
            'query_key' => $key,
            'query' => $clean,
            'status' => 'unresolved',
            'search_count' => 0,
            'request_count' => 0,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $updates = [
            'query' => $clean,
            'last_seen_at' => $now,
            'updated_at' => $now,
        ];
        if ($geocodeAttempted && ! $recentFailure) {
            $updates['last_geocode_attempt_at'] = $now;
        }

        if (! $recentFailure || ! $geocodeAttempted) {
            DB::table('location_search_requests')
                ->where('query_key', $key)
                ->increment('search_count');
        }
        DB::table('location_search_requests')->where('query_key', $key)->update($updates);
    }

    public function requestLocation(string $query): LocationSearchRequest
    {
        $clean = $this->cleanQuery($query);
        $key = $this->queryKey($clean);

        abort_if($key === null, 422, 'Enter at least three characters for the location request.');

        $now = now();
        DB::table('location_search_requests')->insertOrIgnore([
            'query_key' => $key,
            'query' => $clean,
            'status' => 'unresolved',
            'search_count' => 0,
            'request_count' => 0,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('location_search_requests')
            ->where('query_key', $key)
            ->increment('request_count');
        DB::table('location_search_requests')->where('query_key', $key)->update([
            'query' => $clean,
            'status' => 'pending',
            'requested_at' => $now,
            'last_seen_at' => $now,
            'updated_at' => $now,
        ]);

        return LocationSearchRequest::query()->where('query_key', $key)->firstOrFail();
    }

    public function queryKey(string $query): ?string
    {
        $clean = $this->cleanQuery($query);

        if (mb_strlen($clean) < 3) {
            return null;
        }

        return hash('sha256', 'location-search|'.mb_strtolower($clean));
    }

    public function clearRecentFailures(): int
    {
        if (! Schema::hasTable('location_search_requests')) {
            return 0;
        }

        return LocationSearchRequest::query()
            ->whereIn('status', ['unresolved', 'pending'])
            ->whereNotNull('last_geocode_attempt_at')
            ->update(['last_geocode_attempt_at' => null]);
    }

    public function pruneExpiredSearches(): int
    {
        $hours = max(1, (int) config('services.osm.negative_cache_hours', 24));

        return LocationSearchRequest::query()
            ->where('status', 'unresolved')
            ->where('request_count', 0)
            ->whereNotNull('last_geocode_attempt_at')
            ->where('last_geocode_attempt_at', '<', now()->subHours($hours))
            ->delete();
    }

    private function cleanQuery(string $query): string
    {
        $clean = trim(explode(',', $query)[0]);
        $clean = preg_replace('/\s+/', ' ', $clean) ?? '';

        return mb_substr($clean, 0, 120);
    }
}
