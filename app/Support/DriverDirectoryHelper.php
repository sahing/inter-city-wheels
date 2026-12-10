<?php

namespace App\Support;

use App\Models\Driver;
use App\Models\DriverVehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class DriverDirectoryHelper
{
    /**
     * Canonical key for deduplicating drivers across inconsistent phone formats.
     */
    public static function canonicalDriverKey(Driver $driver): string
    {
        $digits = preg_replace('/\D+/', '', (string) ($driver->phone ?? '')) ?? '';
        if (strlen($digits) >= 10) {
            return 'phone:'.substr($digits, -10);
        }

        return 'id:'.$driver->id;
    }

    /**
     * Normalize a booking cab type or fleet category into a filter key.
     */
    public static function normalizeCategory(?string $category): string
    {
        $normalized = strtolower(trim((string) $category));
        if ($normalized === '' || $normalized === 'all' || $normalized === 'admin assigned') {
            return '';
        }

        return $normalized;
    }

    /**
     * Apply a car category condition to either a Driver or DriverVehicle query.
     */
    public static function applyCategoryCondition(Builder $query, string $category): void
    {
        $category = self::normalizeCategory($category);
        if ($category === '') {
            return;
        }

        if ($category === 'innova') {
            $query->where(function (Builder $q) {
                $q->whereRaw('LOWER(fleet_category) = ?', ['innova'])
                    ->orWhere(function (Builder $suvQ) {
                        $suvQ->whereRaw('LOWER(fleet_category) = ?', ['suv'])
                            ->whereRaw('LOWER(vehicle_model) LIKE ?', ['%innova%']);
                    });
            });

            return;
        }

        if ($category === 'tempo') {
            $query->where(function (Builder $q) {
                $q->whereRaw("LOWER(fleet_category) IN ('tempo', 'sleeper_van')")
                    ->orWhereRaw('LOWER(vehicle_model) LIKE ?', ['%tempo%'])
                    ->orWhereRaw('LOWER(vehicle_model) LIKE ?', ['%traveller%'])
                    ->orWhereRaw('LOWER(vehicle_model) LIKE ?', ['%urbania%']);
            });

            return;
        }

        if ($category === 'sleeper_van') {
            $query->whereRaw("LOWER(fleet_category) IN ('sleeper_van', 'tempo')");

            return;
        }

        $query->whereRaw('LOWER(fleet_category) = ?', [$category]);
    }

    /**
     * Check in-memory whether a vehicle model + fleet category satisfies the requested car type.
     */
    public static function vehicleMatchesCategory(?string $fleetCategory, ?string $vehicleModel, string $targetCategory): bool
    {
        $target = self::normalizeCategory($targetCategory);
        if ($target === '') {
            return true;
        }

        $cat = strtolower(trim((string) $fleetCategory));
        $model = strtolower(trim((string) $vehicleModel));

        if ($target === 'innova') {
            return $cat === 'innova' || ($cat === 'suv' && str_contains($model, 'innova'));
        }

        if ($target === 'tempo') {
            return in_array($cat, ['tempo', 'sleeper_van'], true)
                || str_contains($model, 'tempo')
                || str_contains($model, 'traveller')
                || str_contains($model, 'urbania');
        }

        if ($target === 'sleeper_van') {
            return in_array($cat, ['sleeper_van', 'tempo'], true);
        }

        return $cat === $target;
    }

    /**
     * Check whether a driver has any approved active car (or primary car) matching the requested category.
     */
    public static function driverMatchesCategory(Driver $driver, string $targetCategory): bool
    {
        $target = self::normalizeCategory($targetCategory);
        if ($target === '') {
            return true;
        }

        foreach (self::distinctCarsForDriver($driver) as $car) {
            if (self::vehicleMatchesCategory($car['fleet_category'], $car['vehicle_model'], $target)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deduplicate driver profiles by canonical phone key and merge their approved vehicles.
     *
     * @param  Collection<int, Driver>  $drivers
     * @return Collection<int, Driver>
     */
    public static function deduplicateDrivers(Collection $drivers, ?int $preferredDriverId = null): Collection
    {
        $grouped = [];

        foreach ($drivers as $driver) {
            $key = self::canonicalDriverKey($driver);
            if (! isset($grouped[$key])) {
                $grouped[$key] = [];
            }
            $grouped[$key][] = $driver;
        }

        $deduped = collect();

        foreach ($grouped as $bucket) {
            usort($bucket, static function (Driver $a, Driver $b) use ($preferredDriverId): int {
                if ($preferredDriverId !== null) {
                    $aPref = (int) $a->id === $preferredDriverId ? 0 : 1;
                    $bPref = (int) $b->id === $preferredDriverId ? 0 : 1;
                    if ($aPref !== $bPref) {
                        return $aPref <=> $bPref;
                    }
                }

                $aVer = $a->is_verified ? 0 : 1;
                $bVer = $b->is_verified ? 0 : 1;
                if ($aVer !== $bVer) {
                    return $aVer <=> $bVer;
                }

                if ((float) $a->rating !== (float) $b->rating) {
                    return (float) $b->rating <=> (float) $a->rating;
                }

                return (int) $a->id <=> (int) $b->id;
            });

            /** @var Driver $primary */
            $primary = $bucket[0];

            if (count($bucket) > 1) {
                $mergedVehicles = collect();
                foreach ($bucket as $candidate) {
                    if ($candidate->relationLoaded('vehicles')) {
                        $mergedVehicles = $mergedVehicles->concat($candidate->getRelation('vehicles'));
                    }
                }
                $primary->setRelation('vehicles', $mergedVehicles->unique('id')->values());
            }

            $deduped->push($primary);
        }

        return $deduped->values();
    }

    /**
     * Collect distinct approved vehicles for a driver (deduplicating by normalized plate).
     *
     * @return array<int, array{vehicle_model: string, vehicle_plate: string, fleet_category: string}>
     */
    public static function distinctCarsForDriver(Driver $driver): array
    {
        $vehicles = $driver->relationLoaded('vehicles')
            ? $driver->getRelation('vehicles')
            : $driver->vehicles()
                ->where('status', 'Approved')
                ->where('is_active', true)
                ->orderByDesc('id')
                ->get();

        $cars = [];
        $seenPlates = [];

        $pushCar = static function (?string $model, ?string $plate, ?string $category) use (&$cars, &$seenPlates): void {
            $cleanModel = trim((string) $model);
            $cleanPlate = strtoupper(trim((string) $plate));
            $cleanCat = strtolower(trim((string) $category));

            if ($cleanModel === '' && $cleanPlate === '') {
                return;
            }

            $plateKey = preg_replace('/[^A-Z0-9]/', '', $cleanPlate) ?: ('m:'.strtolower($cleanModel).'|'.$cleanCat);
            if (isset($seenPlates[$plateKey])) {
                return;
            }
            $seenPlates[$plateKey] = true;

            $cars[] = [
                'vehicle_model' => $cleanModel !== '' ? $cleanModel : 'Cab',
                'vehicle_plate' => $cleanPlate,
                'fleet_category' => $cleanCat !== '' ? $cleanCat : 'sedan',
            ];
        };

        /** @var DriverVehicle $vehicle */
        foreach ($vehicles as $vehicle) {
            if ($vehicle->status !== 'Approved' || ! $vehicle->is_active) {
                continue;
            }
            $pushCar($vehicle->vehicle_model, $vehicle->vehicle_plate, $vehicle->fleet_category);
        }

        // Fall back / include primary Driver row car when not already represented by an approved vehicle row.
        $pushCar($driver->vehicle_model, $driver->vehicle_plate, $driver->fleet_category);

        return $cars;
    }

    /**
     * Serialize a unique driver profile with their best-matching car highlighted first.
     *
     * @return array<string, mixed>
     */
    public static function formatDriverForAllotment(Driver $driver, string $category = '', string $search = ''): array
    {
        $category = self::normalizeCategory($category);
        $searchLower = strtolower(trim($search));
        $searchPlate = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $search) ?? '');
        $cars = self::distinctCarsForDriver($driver);

        $matchingCars = $category !== ''
            ? array_values(array_filter(
                $cars,
                static fn (array $car) => self::vehicleMatchesCategory($car['fleet_category'], $car['vehicle_model'], $category)
            ))
            : $cars;

        $displayCar = $matchingCars[0] ?? $cars[0] ?? [
            'vehicle_model' => (string) $driver->vehicle_model,
            'vehicle_plate' => (string) $driver->vehicle_plate,
            'fleet_category' => strtolower((string) ($driver->fleet_category ?: 'sedan')),
        ];

        if ($searchLower !== '') {
            $searchPool = $matchingCars !== [] ? $matchingCars : $cars;
            foreach ($searchPool as $candidateCar) {
                $candModel = strtolower($candidateCar['vehicle_model']);
                $candPlate = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $candidateCar['vehicle_plate']) ?? '');
                if (
                    str_contains($candModel, $searchLower)
                    || ($searchPlate !== '' && $candPlate !== '' && str_contains($candPlate, $searchPlate))
                ) {
                    $displayCar = $candidateCar;
                    break;
                }
            }
        }

        return [
            'id' => (int) $driver->id,
            'name' => (string) $driver->name,
            'phone' => (string) $driver->phone,
            'avatar' => $driver->avatar,
            'vehicle_model' => $displayCar['vehicle_model'],
            'vehicle_plate' => $displayCar['vehicle_plate'],
            'fleet_category' => $displayCar['fleet_category'],
            'rating' => $driver->rating,
            'is_verified' => (bool) $driver->is_verified,
            'is_online' => (bool) $driver->is_online,
            'driving_licence_number' => $driver->driving_licence_number,
            'vehicles_count' => count($cars),
            'matching_vehicles_count' => count($matchingCars),
            'registered_cars' => array_slice($matchingCars !== [] ? $matchingCars : $cars, 0, 6),
        ];
    }
}
