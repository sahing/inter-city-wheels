<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DistanceUnresolvable;
use App\Exceptions\RegionGeofenceViolation;
use App\Exceptions\SameLocationNotAllowed;
use App\Http\Controllers\Controller;
use App\Services\FareCalculatorService;
use Illuminate\Http\Request;

class RouteCalculationController extends Controller
{
    public function __construct(private readonly FareCalculatorService $fares) {}

    /**
     * Quote a trip.
     *
     * P1-2: this endpoint used to carry its own copy of the pricing formula
     * while the booking endpoint carried another and the browser a third. It is
     * now a thin projection of FareCalculatorService, which is also what the
     * booking endpoint charges, so a quote can no longer disagree with the
     * invoice.
     */
    public function calculate(Request $request)
    {
        $tripType = (string) $request->query('trip_type', 'oneway');

        if (! in_array($tripType, ['oneway', 'roundtrip', 'local', 'airport'], true)) {
            $tripType = 'oneway';
        }

        $from = trim((string) $request->query('from', $tripType === 'local' ? '' : 'Kolkata'));
        $to = trim((string) $request->query('to', $tripType === 'local' ? '' : 'Digha'));

        $requestId = $request->filled('request_id')
            ? mb_substr(trim((string) $request->query('request_id')), 0, 64)
            : null;
        $locationRequestId = $request->filled('location_request_id')
            ? mb_substr(trim((string) $request->query('location_request_id')), 0, 64)
            : null;

        $selectedPriceFields = $request->query('selected_price_fields', []);
        if (is_string($selectedPriceFields)) {
            $selectedPriceFields = array_values(array_filter(array_map('trim', explode(',', $selectedPriceFields))));
        } elseif (! is_array($selectedPriceFields)) {
            $selectedPriceFields = [];
        }

        $options = [
            'include_tolls' => $request->boolean('include_tolls'),
            'pet_friendly' => $request->boolean('pet_friendly'),
            'night_allowance' => $request->boolean('night_allowance'),
            'luggage_carrier' => $request->boolean('luggage_carrier'),
            'coupon_code' => $request->query('coupon'),
            'disable_auto_coupon' => $request->boolean('disable_auto_coupon'),
            'airport_type' => (string) $request->query('airport_type', 'pickup'),
            'actual_km' => $request->filled('actual_km') ? (int) $request->query('actual_km') : null,
            'extra_km' => $request->filled('extra_km') ? (int) $request->query('extra_km') : null,
            'selected_price_fields' => $selectedPriceFields,
            'user_id' => auth()->check() ? auth()->id() : ($request->filled('user_id') ? (int) $request->query('user_id') : null),
            'driver_id' => $request->filled('driver_id') ? (int) $request->query('driver_id') : null,
        ];

        $localStops = $request->query('local_stops', []);
        if (is_string($localStops)) {
            $decodedStops = json_decode($localStops, true);
            $localStops = is_array($decodedStops) ? $decodedStops : array_values(array_filter(array_map('trim', explode('|', $localStops))));
        } elseif (! is_array($localStops)) {
            $localStops = [];
        }

        $localStopsCoords = $request->query('local_stops_coords', []);
        if (is_string($localStopsCoords)) {
            $decodedCoords = json_decode($localStopsCoords, true);
            $localStopsCoords = is_array($decodedCoords) ? $decodedCoords : [];
        } elseif (! is_array($localStopsCoords)) {
            $localStopsCoords = [];
        }

        try {
            $trip = $this->fares->resolveTrip([
                'from_city' => $from,
                'to_city' => $to,
                'trip_type' => $tripType,
                'local_package' => $request->query('local_package'),
                'local_stops' => $localStops,
                'local_stops_coords' => $localStopsCoords,
                'airport_type' => $options['airport_type'],
                'from_lat' => $request->filled('from_lat') ? (float) $request->query('from_lat') : null,
                'from_lng' => $request->filled('from_lng') ? (float) $request->query('from_lng') : null,
                'to_lat' => $request->filled('to_lat') ? (float) $request->query('to_lat') : null,
                'to_lng' => $request->filled('to_lng') ? (float) $request->query('to_lng') : null,
                'include_geometry' => $request->boolean('include_geometry'),
            ]);
        } catch (RegionGeofenceViolation $e) {
            return response()->json([
                'success' => false,
                'code' => 'outside_service_region',
                'message' => $e->getMessage(),
                'request_id' => $requestId,
                'location_request_id' => $locationRequestId,
            ] + $e->toArray(), 422);
        } catch (SameLocationNotAllowed $e) {
            return response()->json([
                'success' => false,
                'code' => 'same_location_not_allowed',
                'message' => $e->getMessage(),
                'request_id' => $requestId,
                'location_request_id' => $locationRequestId,
            ] + $e->toArray(), 422);
        } catch (DistanceUnresolvable $e) {
            return response()->json([
                'success' => false,
                'code' => 'distance_unresolvable',
                'message' => $e->getMessage(),
                'request_id' => $requestId,
                'location_request_id' => $locationRequestId,
            ] + $e->toArray(), 422);
        }

        $fleets = $this->fares->fleetCatalogue();

        $fleetEstimates = [];
        $itemized = [];
        $availablePriceFields = [];
        $availablePromotions = [];
        $routeAdditionalFare = 0.0;
        $routeAdditionalLabel = null;

        foreach ($fleets as $carType) {
            $key = $carType->category_key;
            $quote = $this->fares->quote($trip, $key, [
                'include_tolls' => $options['include_tolls'],
                'actual_km' => $options['actual_km'],
                'extra_km' => $options['extra_km'],
                'selected_price_fields' => $options['selected_price_fields'],
                'user_id' => $options['user_id'],
                'driver_id' => $options['driver_id'],
                'disable_auto_coupon' => $options['disable_auto_coupon'],
            ]);

            if ($availablePriceFields === []) {
                $availablePriceFields = $quote['available_price_fields'] ?? [];
                $availablePromotions = $quote['available_promotions'] ?? [];
                $routeAdditionalFare = (float) ($quote['route_additional_fare'] ?? 0.0);
                $routeAdditionalLabel = $quote['route_additional_label'] ?? null;
            }

            $fleetEstimates[$key] = $quote['total_amount'];

            $itemized[$key] = [
                'name' => $carType->name ?? ucfirst($key),
                'rate_per_km' => $quote['rate_per_km'],
                'fixed_base_fare' => $quote['fixed_base_fare'],
                'extra_km_rate' => $quote['extra_km_rate'],
                'extra_hour_rate' => $quote['extra_hour_rate'],
                'distance_km' => $quote['distance_km'],
                'booked_distance_km' => $quote['booked_distance_km'],
                'actual_distance_km' => $quote['actual_distance_km'],
                'extra_km' => $quote['extra_km'],
                'base_fare' => $quote['base_fare'],
                'toll_fare' => $quote['toll_fare'],
                'extra_km_fare' => $quote['extra_km_fare'],
                'route_additional_fare' => $quote['route_additional_fare'],
                'custom_price_fields_fare' => $quote['custom_price_fields_fare'],
                'subtotal' => $quote['subtotal'],
                'discount_fare' => $quote['discount_fare'],
                'coupon' => $quote['coupon'],
                'total' => $quote['total_amount'],
            ];
        }

        $routeModel = $trip['route'] ?? null;
        $fromCoords = isset($trip['from_lat'], $trip['from_lng'])
            ? ['lat' => (float) $trip['from_lat'], 'lng' => (float) $trip['from_lng']]
            : ($request->filled('from_lat') && $request->filled('from_lng')
                ? ['lat' => (float) $request->query('from_lat'), 'lng' => (float) $request->query('from_lng')]
                : \App\Services\RegionalLocationService::resolveCoordinatesStrict((string) $trip['from_city']));
        $toCoords = isset($trip['to_lat'], $trip['to_lng'])
            ? ['lat' => (float) $trip['to_lat'], 'lng' => (float) $trip['to_lng']]
            : ($request->filled('to_lat') && $request->filled('to_lng')
                ? ['lat' => (float) $request->query('to_lat'), 'lng' => (float) $request->query('to_lng')]
                : \App\Services\RegionalLocationService::resolveCoordinatesStrict((string) $trip['to_city']));

        $routeEngine = $trip['engine'] ?? null;
        $geometry = is_array($trip['geometry'] ?? null) ? $trip['geometry'] : null;
        if (
            $geometry === null
            && $request->boolean('include_geometry')
            && isset($fromCoords['lat'], $fromCoords['lng'], $toCoords['lat'], $toCoords['lng'])
            && ((float) $fromCoords['lat'] !== (float) $toCoords['lat'] || (float) $fromCoords['lng'] !== (float) $toCoords['lng'])
        ) {
            $roadPreview = app(\App\Services\Maps\MapGateway::class)->route(
                (float) $fromCoords['lat'],
                (float) $fromCoords['lng'],
                (float) $toCoords['lat'],
                (float) $toCoords['lng'],
                (string) $trip['from_city'],
                (string) $trip['to_city'],
                true
            );
            if (is_array($roadPreview['geometry'] ?? null)) {
                $geometry = $roadPreview['geometry'];
            }
            if ($routeEngine === null && ! empty($roadPreview['engine'])) {
                $routeEngine = (string) $roadPreview['engine'];
            }
        }

        $payload = [
            'success' => true,
            'request_id' => $requestId,
            'location_request_id' => $locationRequestId,
            'route' => [
                'id' => $routeModel?->id,
                'from_city' => $trip['from_city'],
                'to_city' => $trip['to_city'],
                'from_lat' => $fromCoords['lat'] ?? null,
                'from_lng' => $fromCoords['lng'] ?? null,
                'to_lat' => $toCoords['lat'] ?? null,
                'to_lng' => $toCoords['lng'] ?? null,
                'distance_km' => $trip['distance_km'],
                'local_stops' => $trip['local_stops'] ?? [],
                'estimated_time' => $trip['estimated_time'],
                'base_toll' => $trip['base_toll'],
                'additional_amount' => $routeAdditionalFare,
                'additional_amount_label' => $routeAdditionalLabel,
                'roundtrip_discount_pct' => $trip['roundtrip_discount_pct'],
                'distance_source' => $trip['source'],
                'route_engine' => $routeEngine,
                'geometry' => $geometry,
                'cached' => (bool) ($trip['cached'] ?? false),
                'beyond_region' => (bool) ($trip['beyond_region'] ?? false),
                'availability_guaranteed' => (bool) ($trip['availability_guaranteed'] ?? true),
                'region_note' => $trip['region_note'] ?? null,
            ],
            'fleet_estimates' => $fleetEstimates,
            'itemized_breakdown' => $itemized,
            'available_price_fields' => $availablePriceFields,
            'available_promotions' => $availablePromotions,
            'addons' => $this->fares->addonRates(),
            'conditions' => $this->fares->pricingConditions(),
        ];

        // Optional full itemisation for one fleet, including add-ons and coupon.
        $selectedFleet = $request->query('fleet');

        if (is_string($selectedFleet) && $selectedFleet !== '') {
            $selectedQuote = $this->fares->quote($trip, $selectedFleet, $options);
            $payload['quote'] = $selectedQuote;
            $payload['available_promotions'] = $selectedQuote['available_promotions'] ?? $availablePromotions;
        }

        return response()->json($payload);
    }

    /**
     * Serve raster map tiles matching the currently selected Map provider (Mapbox Streets or OpenStreetMap)
     * without leaking Mapbox tokens into HTML/JS.
     */
    public function tile(int $z, int $x, int $y)
    {
        if ($z < 0 || $z > 20 || $x < 0 || $y < 0) {
            abort(404);
        }

        $activeProvider = \App\Models\PlatformSetting::mapSettings()['map_active_provider'] ?? 'osm';
        if ($activeProvider === 'mapbox') {
            $mbTile = (new \App\Services\Maps\Providers\MapboxMapProvider)->fetchRasterTile($z, $x, $y);
            if ($mbTile !== null && $mbTile['ok']) {
                return response($mbTile['body'], 200, [
                    'Content-Type' => $mbTile['content_type'],
                    'Cache-Control' => 'public, max-age=86400',
                    'X-Map-Tile-Provider' => 'mapbox',
                ]);
            }
        }

        return redirect()->away(sprintf('https://tile.openstreetmap.org/%d/%d/%d.png', $z, $x, $y), 302, [
            'Cache-Control' => 'public, max-age=3600',
            'X-Map-Tile-Provider' => 'osm',
        ]);
    }
}
