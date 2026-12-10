<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LocationDetectionService;
use App\Services\LocationSearchCacheService;
use App\Services\RegionalLocationService;
use Illuminate\Http\Request;

class LocationSearchController extends Controller
{
    /**
     * Search both registered service locations and regional desired locations.
     */
    public function search(Request $request, LocationSearchCacheService $searchCache)
    {
        $query = mb_substr(trim((string) $request->query('q', '')), 0, 120);
        $limit = max(1, min(15, (int) $request->query('limit', 10)));
        $requestId = $request->filled('request_id')
            ? mb_substr(trim((string) $request->query('request_id')), 0, 64)
            : null;
        $geofence = RegionalLocationService::geofenceConfig();
        $otherInsideGeofence = false;
        if ($geofence['enabled'] && $geofence['mode'] === 'either_in_region') {
            $otherLat = $request->filled('other_lat') ? (float) $request->query('other_lat') : null;
            $otherLng = $request->filled('other_lng') ? (float) $request->query('other_lng') : null;
            if ($otherLat !== null && $otherLng !== null) {
                $otherInsideGeofence = RegionalLocationService::isInsideGeofence($otherLat, $otherLng);
            } elseif ($request->filled('other_city')) {
                $otherCoords = RegionalLocationService::resolveCoordinatesStrict((string) $request->query('other_city'));
                if ($otherCoords !== null) {
                    $otherInsideGeofence = RegionalLocationService::isInsideGeofence((float) $otherCoords['lat'], (float) $otherCoords['lng']);
                }
            }
        }

        $negativeCacheHit = $searchCache->hasRecentFailure($query);
        $locations = RegionalLocationService::search($query, ! $negativeCacheHit, $limit, true);

        if ($geofence['enabled'] && $geofence['mode'] === 'either_in_region' && $otherInsideGeofence && mb_strlen(trim($query)) >= 3) {
            $hasResolved = collect($locations)->contains(fn (array $loc): bool => empty($loc['needs_geocode']));
            if (! $hasResolved) {
                $locations = RegionalLocationService::search($query, ! $negativeCacheHit, $limit, false);
            }
        }

        return response()->json([
            'success' => true,
            'request_id' => $requestId,
            'query' => $query,
            'count' => count($locations),
            'negative_cache_hit' => $negativeCacheHit,
            'geofence_active' => $geofence['enabled'],
            'geofence_mode' => $geofence['mode'],
            'locations' => $locations,
        ]);
    }

    public function requestLocation(Request $request, LocationSearchCacheService $searchCache)
    {
        $validated = $request->validate([
            'query' => 'required|string|min:3|max:120',
        ]);

        $locationRequest = $searchCache->requestLocation($validated['query']);

        return response()->json([
            'success' => true,
            'message' => 'Thanks! We have sent this location to our team for review.',
            'request' => $locationRequest,
        ]);
    }

    /**
     * Detect initial pickup location via browser GPS coordinates or network IP.
     */
    public function detect(Request $request, LocationDetectionService $detector)
    {
        $requestId = $request->filled('request_id')
            ? mb_substr(trim((string) $request->query('request_id')), 0, 64)
            : null;
        $locationRequestId = $request->filled('location_request_id')
            ? mb_substr(trim((string) $request->query('location_request_id')), 0, 64)
            : null;

        $validated = $request->validate([
            'mode' => 'nullable|string|in:auto,gps,network',
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
        ]);

        $mode = $validated['mode'] ?? 'auto';
        $hasCoords = isset($validated['lat'], $validated['lng']);

        if ($mode === 'gps' && ! $hasCoords) {
            return response()->json([
                'success' => false,
                'code' => 'coordinates_required',
                'request_id' => $requestId,
                'location_request_id' => $locationRequestId,
                'message' => 'Latitude and longitude are required for GPS detection.',
            ], 422);
        }

        $detected = ($mode === 'gps' || ($mode === 'auto' && $hasCoords))
            ? $detector->detectFromCoordinates((float) $validated['lat'], (float) $validated['lng'])
            : $detector->detectFromNetwork($request->ip());

        if ($detected === null) {
            return response()->json([
                'success' => false,
                'code' => 'location_undetected',
                'request_id' => $requestId,
                'location_request_id' => $locationRequestId,
                'message' => $mode === 'gps'
                    ? 'Could not match your GPS coordinates to a nearby city or area.'
                    : 'Could not detect your approximate location from the network.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'request_id' => $requestId,
            'location_request_id' => $locationRequestId,
            'source' => $detected['source'],
            'location' => $detected,
        ]);
    }
}
