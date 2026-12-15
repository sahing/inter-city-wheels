<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CarType;
use App\Models\Driver;
use App\Models\DriverVehicle;
use App\Services\ImageCompressionService;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class VehicleAdminController extends Controller
{
    private const MAX_VEHICLE_PHOTOS = 4;

    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * Driver uploads a car photo for vehicle submission or listing update.
     */
    public function uploadDriverPhoto(Request $request)
    {
        $driver = $request->user()?->driverProfile();
        if (! $driver) {
            return response()->json([
                'success' => false,
                'message' => 'No driver profile is linked to this account.',
            ], 403);
        }

        $request->validate([
            'image' => 'required|file|mimes:png,jpg,jpeg,webp,gif|max:5120',
            'crop_x' => 'nullable|numeric|min:0',
            'crop_y' => 'nullable|numeric|min:0',
            'crop_w' => 'nullable|numeric|min:1',
            'crop_h' => 'nullable|numeric|min:1',
        ]);

        $cropRect = ($request->filled('crop_w') && $request->filled('crop_h')) ? [
            'x' => (float) $request->input('crop_x', 0),
            'y' => (float) $request->input('crop_y', 0),
            'w' => (float) $request->input('crop_w'),
            'h' => (float) $request->input('crop_h'),
        ] : null;

        $url = $this->storeOptimizedVehiclePhoto($request->file('image'), (int) $driver->id, $cropRect);

        return response()->json([
            'success' => true,
            'photo_url' => $url,
            'image_url' => $url,
            'message' => 'Car photo uploaded successfully.',
        ]);
    }

    /**
     * Driver updates car photo(s) on one of their own registered vehicles.
     */
    public function updateDriverPhotos(Request $request, $id)
    {
        $driver = $request->user()?->driverProfile();
        if (! $driver) {
            return response()->json([
                'success' => false,
                'message' => 'No driver profile is linked to this account.',
            ], 403);
        }

        $vehicle = DriverVehicle::findOrFail($id);
        if ((int) $vehicle->driver_id !== (int) $driver->id) {
            return response()->json([
                'success' => false,
                'message' => 'You can only update photos for your own vehicles.',
            ], 403);
        }

        $request->validate([
            'vehicle_photos' => 'nullable|array|max:'.self::MAX_VEHICLE_PHOTOS,
            'vehicle_photos.*' => 'string|max:255',
            'photos' => 'nullable|array|max:'.self::MAX_VEHICLE_PHOTOS,
            'photos.*' => 'file|mimes:png,jpg,jpeg,webp,gif|max:5120',
        ]);

        $existing = $vehicle->photoUrls();
        $next = $request->has('vehicle_photos')
            ? $this->normalisePhotoUrls($request->input('vehicle_photos'))
            : $existing;

        if ($request->hasFile('photos')) {
            foreach ((array) $request->file('photos') as $file) {
                if ($file instanceof UploadedFile && count($next) < self::MAX_VEHICLE_PHOTOS) {
                    $next[] = $this->storeOptimizedVehiclePhoto($file, (int) $driver->id);
                }
            }
            $next = $this->normalisePhotoUrls($next);
        }

        foreach (array_diff($existing, $next) as $removedUrl) {
            $this->deleteLocalVehiclePhoto($removedUrl);
        }

        $vehicle->update(['vehicle_photos' => $next]);

        return response()->json([
            'success' => true,
            'vehicle' => $vehicle->fresh(),
            'vehicle_photos' => $next,
            'message' => 'Car photos updated successfully.',
        ]);
    }

    // Driver submits their car for approval
    public function driverStore(Request $request)
    {
        $validated = $request->validate([
            'vehicle_model' => 'required|string|max:120',
            'vehicle_plate' => 'required|string|max:30|unique:driver_vehicles,vehicle_plate',
            'fleet_category' => ['required', 'string', CarType::validationRule()],
            'seating_capacity' => 'required|integer|min:2|max:60',
            'berth_capacity' => 'nullable|integer|min:0|max:40',
            'coach_code' => 'nullable|string|max:30',
            'fuel_type' => 'required|string|in:Diesel,Petrol,EV,CNG',
            'model_year' => 'required|integer|min:1950|max:'.(date('Y') + 1),
            'rc_number' => 'nullable|string|max:60',
            'features' => 'nullable|array',
            'features.*' => 'string|max:60',
            'vehicle_photos' => 'nullable|array|max:'.self::MAX_VEHICLE_PHOTOS,
            'vehicle_photos.*' => 'string|max:255',
            'photos' => 'nullable|array|max:'.self::MAX_VEHICLE_PHOTOS,
            'photos.*' => 'file|mimes:png,jpg,jpeg,webp,gif|max:5120',
        ]);

        $currentUser = $request->user();
        $driver = $currentUser?->driverProfile();

        if (! $driver) {
            return response()->json([
                'success' => false,
                'message' => 'No driver profile is linked to this account.',
            ], 403);
        }

        $photoUrls = $this->normalisePhotoUrls($request->input('vehicle_photos'));
        if ($request->hasFile('photos')) {
            foreach ((array) $request->file('photos') as $file) {
                if ($file instanceof UploadedFile && count($photoUrls) < self::MAX_VEHICLE_PHOTOS) {
                    $photoUrls[] = $this->storeOptimizedVehiclePhoto($file, (int) $driver->id);
                }
            }
            $photoUrls = $this->normalisePhotoUrls($photoUrls);
        }

        $vehicle = DriverVehicle::create([
            'driver_id' => $driver->id,
            'user_id' => $currentUser->id,
            'driver_name' => $currentUser->name,
            'driver_phone' => $currentUser->phone,
            'vehicle_model' => $validated['vehicle_model'],
            'vehicle_plate' => strtoupper($validated['vehicle_plate']),
            'fleet_category' => $validated['fleet_category'],
            'seating_capacity' => $validated['seating_capacity'],
            'berth_capacity' => $validated['berth_capacity'] ?? 0,
            'coach_code' => $validated['coach_code'] ?? null,
            'fuel_type' => $validated['fuel_type'],
            'model_year' => (string) $validated['model_year'],
            'rc_number' => $validated['rc_number'] ?? null,
            'features' => $this->normaliseFeatures($request->input('features')),
            'vehicle_photos' => $photoUrls,
            'status' => 'Pending', // Pending admin approval!
            'is_active' => false,
        ]);

        $this->notifications->vehicleSubmitted($vehicle);

        return response()->json([
            'success' => true,
            'message' => "Vehicle '{$vehicle->vehicle_model}' ({$vehicle->vehicle_plate}) listed successfully! Status is Pending Admin Approval.",
            'vehicle' => $vehicle,
        ]);
    }

    // Admin registers a new vehicle directly under a driver profile
    public function adminStoreForDriver(Request $request, $driverId)
    {
        $driver = Driver::findOrFail($driverId);

        $validated = $request->validate([
            'vehicle_model' => 'required|string|max:120',
            'vehicle_plate' => 'required|string|max:30|unique:driver_vehicles,vehicle_plate',
            'fleet_category' => ['required', 'string', CarType::validationRule(true)],
            'seating_capacity' => 'required|integer|min:2|max:60',
            'berth_capacity' => 'nullable|integer|min:0|max:40',
            'coach_code' => 'nullable|string|max:30',
            'fuel_type' => 'required|string|in:Diesel,Petrol,EV,CNG',
            'model_year' => 'required|integer|min:1950|max:'.(date('Y') + 1),
            'rc_number' => 'nullable|string|max:60',
            'status' => 'nullable|string|in:Pending,Approved,Rejected',
            'admin_notes' => 'nullable|string|max:500',
            'features' => 'nullable|array',
            'features.*' => 'string|max:60',
            'photos' => 'nullable|array|max:'.self::MAX_VEHICLE_PHOTOS,
            'photos.*' => 'file|mimes:png,jpg,jpeg,webp,gif|max:5120',
        ]);

        $photoUrls = [];
        if ($request->hasFile('photos')) {
            foreach ((array) $request->file('photos') as $file) {
                if ($file instanceof UploadedFile && count($photoUrls) < self::MAX_VEHICLE_PHOTOS) {
                    $photoUrls[] = $this->storeOptimizedVehiclePhoto($file, (int) $driver->id);
                }
            }
            $photoUrls = $this->normalisePhotoUrls($photoUrls);
        }

        $status = $validated['status'] ?? 'Approved';
        $vehicle = DriverVehicle::create([
            'driver_id' => $driver->id,
            'driver_name' => $driver->name,
            'driver_phone' => $driver->phone,
            'vehicle_model' => trim((string) $validated['vehicle_model']),
            'vehicle_plate' => strtoupper(trim((string) $validated['vehicle_plate'])),
            'fleet_category' => strtolower(trim((string) $validated['fleet_category'])),
            'seating_capacity' => (int) $validated['seating_capacity'],
            'berth_capacity' => (int) ($validated['berth_capacity'] ?? 0),
            'coach_code' => trim((string) ($validated['coach_code'] ?? '')) ?: null,
            'fuel_type' => $validated['fuel_type'],
            'model_year' => (string) $validated['model_year'],
            'rc_number' => trim((string) ($validated['rc_number'] ?? '')) ?: null,
            'features' => $this->normaliseFeatures($request->input('features')),
            'vehicle_photos' => $photoUrls,
            'status' => $status,
            'is_active' => $status === 'Approved',
            'admin_notes' => trim((string) ($validated['admin_notes'] ?? '')) ?: ($status === 'Approved' ? 'Added & approved by Admin.' : null),
        ]);

        $this->syncDriverApprovalStatus($vehicle);

        return response()->json([
            'success' => true,
            'message' => "Vehicle '{$vehicle->vehicle_model}' ({$vehicle->vehicle_plate}) added under Driver #{$driver->id}.",
            'vehicle' => $vehicle,
        ]);
    }

    // Admin lists all vehicles (with optional status filter)
    public function index(Request $request)
    {
        $query = DriverVehicle::with('driver');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $vehicles = $query->latest()->get();

        return response()->json([
            'success' => true,
            'vehicles' => $vehicles,
        ]);
    }

    public function show($id)
    {
        $vehicle = DriverVehicle::with('driver')->findOrFail($id);

        return response()->json([
            'success' => true,
            'vehicle' => $vehicle,
        ]);
    }

    // Admin updates/edits any vehicle
    public function update(Request $request, $id)
    {
        $vehicle = DriverVehicle::findOrFail($id);

        $validated = $request->validate([
            'driver_name' => 'required|string|max:100',
            'driver_phone' => 'required|string|max:30',
            'vehicle_model' => 'required|string|max:120',
            'vehicle_plate' => 'required|string|max:30|unique:driver_vehicles,vehicle_plate,'.$id,
            'fleet_category' => ['required', 'string', CarType::validationRule(true)],
            'seating_capacity' => 'required|integer|min:2|max:60',
            'berth_capacity' => 'nullable|integer|min:0|max:40',
            'coach_code' => 'nullable|string|max:30',
            'fuel_type' => 'nullable|string|max:40',
            'model_year' => 'nullable|string|max:10',
            'rc_number' => 'nullable|string|max:60',
            'features' => 'nullable|array',
            'features.*' => 'string|max:60',
            'vehicle_photos' => 'nullable|array|max:'.self::MAX_VEHICLE_PHOTOS,
            'vehicle_photos.*' => 'string|max:255',
            'status' => 'required|string|in:Pending,Approved,Rejected',
            'admin_notes' => 'nullable|string',
            'is_active' => 'nullable|boolean',
        ]);

        $validated['vehicle_plate'] = strtoupper($validated['vehicle_plate']);
        $validated['is_active'] = $validated['status'] === 'Approved'
            && $request->boolean('is_active', $vehicle->is_active);

        // Only rewrite amenities when the admin form sent them, so a partial
        // update from another surface never silently drops the feature list.
        if ($request->has('features')) {
            $validated['features'] = $this->normaliseFeatures($request->input('features'));
        }
        if ($request->has('vehicle_photos')) {
            $validated['vehicle_photos'] = $this->normalisePhotoUrls($request->input('vehicle_photos'));
        }

        $vehicle->update($validated);
        $this->syncDriverApprovalStatus($vehicle);

        return response()->json([
            'success' => true,
            'message' => "Vehicle '{$vehicle->vehicle_plate}' updated successfully by Admin!",
            'vehicle' => $vehicle,
        ]);
    }

    // Admin 1-click Approval
    public function approve(Request $request, $id)
    {
        $vehicle = DriverVehicle::findOrFail($id);
        $notes = $request->input('admin_notes', 'Approved by Platform Admin. Commercial documents verified.');

        $vehicle->update([
            'status' => 'Approved',
            'is_active' => true,
            'admin_notes' => $notes,
        ]);
        $this->syncDriverApprovalStatus($vehicle);

        $this->notifications->vehicleStatusChanged($vehicle, 'Approved');

        return response()->json([
            'success' => true,
            'message' => "Vehicle '{$vehicle->vehicle_model}' ({$vehicle->vehicle_plate}) has been APPROVED and activated!",
            'vehicle' => $vehicle,
        ]);
    }

    // Admin 1-click Rejection
    public function reject(Request $request, $id)
    {
        $vehicle = DriverVehicle::findOrFail($id);
        $notes = $request->input('admin_notes', 'Rejected by Platform Admin. Registration / Fitness certificate discrepancy.');

        $vehicle->update([
            'status' => 'Rejected',
            'is_active' => false,
            'admin_notes' => $notes,
        ]);
        $this->syncDriverApprovalStatus($vehicle);

        $this->notifications->vehicleStatusChanged($vehicle, 'Rejected');

        return response()->json([
            'success' => true,
            'message' => "Vehicle '{$vehicle->vehicle_plate}' has been rejected.",
            'vehicle' => $vehicle,
        ]);
    }

    public function destroy($id)
    {
        $vehicle = DriverVehicle::findOrFail($id);
        $plate = $vehicle->vehicle_plate;
        $photos = $vehicle->photoUrls();
        $vehicle->delete();

        foreach ($photos as $photoUrl) {
            $this->deleteLocalVehiclePhoto($photoUrl);
        }

        return response()->json([
            'success' => true,
            'message' => "Vehicle '{$plate}' deleted successfully.",
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function normalisePhotoUrls(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }

        $clean = [];
        foreach ($input as $url) {
            if (! is_string($url)) {
                continue;
            }
            $trimmed = trim($url);
            if ($trimmed === '' || str_contains($trimmed, '..')) {
                continue;
            }
            if (! str_starts_with($trimmed, '/uploads/') && ! preg_match('#^https?://#i', $trimmed)) {
                continue;
            }
            if (! in_array($trimmed, $clean, true)) {
                $clean[] = $trimmed;
            }
            if (count($clean) >= self::MAX_VEHICLE_PHOTOS) {
                break;
            }
        }

        return $clean;
    }

    /**
     * @param  array{x: float, y: float, w: float, h: float}|null  $cropRect
     */
    private function storeOptimizedVehiclePhoto(UploadedFile $file, int $driverId, ?array $cropRect = null): string
    {
        $dir = public_path('uploads/driver-vehicles');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $baseName = 'veh-'.$driverId.'-'.time().'-'.substr(bin2hex(random_bytes(4)), 0, 8);
        try {
            $saved = app(ImageCompressionService::class)->storeUnderLimit(
                $file,
                $dir,
                $baseName,
                ImageCompressionService::MAX_UNDER_30KB,
                $cropRect
            );

            return '/uploads/driver-vehicles/'.$saved['filename'];
        } catch (\Throwable) {
            // Fall back to direct file storage only when GD is unavailable.
        }

        $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
        if (! in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true)) {
            $ext = 'jpg';
        }
        $filename = $baseName.'.'.$ext;
        $file->move($dir, $filename);

        return '/uploads/driver-vehicles/'.$filename;
    }

    private function deleteLocalVehiclePhoto(?string $url): void
    {
        $val = trim((string) $url);
        if ($val === '' || ! str_starts_with($val, '/uploads/driver-vehicles/') || str_contains($val, '..')) {
            return;
        }

        $filename = basename($val);
        if ($filename === '' || $filename === '.' || $filename === '..') {
            return;
        }

        $path = public_path('uploads/driver-vehicles/'.$filename);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Keep only amenities from the shared catalogue, matched case-insensitively.
     * Unknown labels are dropped so the fleet never carries unrenderable data.
     *
     * @return array<int, string>
     */
    private function normaliseFeatures(mixed $input): array
    {
        if (is_string($input)) {
            $input = preg_split('/[,;\n]+/', $input) ?: [];
        }

        if (! is_array($input)) {
            return [];
        }

        $catalogue = DriverVehicle::FEATURES;
        $features = [];

        foreach ($input as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $label = trim($candidate);

            foreach ($catalogue as $known) {
                if ($label !== '' && strcasecmp($known, $label) === 0) {
                    if (! in_array($known, $features, true)) {
                        $features[] = $known;
                    }

                    break;
                }
            }
        }

        return $features;
    }

    private function syncDriverApprovalStatus(DriverVehicle $vehicle): void
    {
        if (! $vehicle->driver_id) {
            return;
        }

        $driver = Driver::find($vehicle->driver_id);
        if (! $driver) {
            return;
        }

        $approvedVehicle = DriverVehicle::query()
            ->where('driver_id', $driver->id)
            ->where('status', 'Approved')
            ->where('is_active', true)
            ->latest('id')
            ->first();

        if ($approvedVehicle) {
            $driver->update([
                'vehicle_model' => $approvedVehicle->vehicle_model,
                'vehicle_plate' => $approvedVehicle->vehicle_plate,
                'fleet_category' => $approvedVehicle->fleet_category,
                'is_verified' => true,
            ]);

            return;
        }

        $driver->update([
            'is_verified' => false,
            'is_online' => false,
        ]);
    }
}
