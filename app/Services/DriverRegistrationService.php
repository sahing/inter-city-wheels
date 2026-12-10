<?php

namespace App\Services;

use App\Models\Driver;
use App\Models\DriverVehicle;
use App\Models\User;

class DriverRegistrationService
{
    /**
     * Create an unverified driver profile and queue the supplied vehicle for review.
     *
     * @param  array<string, mixed>  $details
     * @return array{driver: Driver, vehicle: DriverVehicle}
     */
    public function register(User $user, array $details): array
    {
        $driver = Driver::create([
            'name' => $user->name,
            'phone' => $user->phone,
            'avatar' => $user->avatar,
            'vehicle_model' => trim((string) $details['vehicle_model']),
            'vehicle_plate' => strtoupper(trim((string) $details['vehicle_plate'])),
            'fleet_category' => $details['fleet_category'],
            'driving_licence_number' => isset($details['driving_licence_number'])
                ? strtoupper(trim((string) $details['driving_licence_number']))
                : null,
            'rating' => 0,
            'trips_count' => 0,
            'wallet_balance' => 0,
            'is_verified' => false,
            'is_online' => false,
        ]);

        $vehicle = DriverVehicle::create([
            'driver_id' => $driver->id,
            'user_id' => $user->id,
            'driver_name' => $user->name,
            'driver_phone' => $user->phone,
            'vehicle_model' => trim((string) $details['vehicle_model']),
            'vehicle_plate' => strtoupper(trim((string) $details['vehicle_plate'])),
            'fleet_category' => $details['fleet_category'],
            'seating_capacity' => (int) $details['seating_capacity'],
            'berth_capacity' => 0,
            'fuel_type' => $details['fuel_type'],
            'model_year' => (string) $details['model_year'],
            'rc_number' => $details['rc_number'] ?? null,
            'features' => [],
            'vehicle_photos' => array_values((array) ($details['vehicle_photos'] ?? [])),
            'status' => 'Pending',
            'is_active' => false,
        ]);

        return ['driver' => $driver, 'vehicle' => $vehicle];
    }
}
