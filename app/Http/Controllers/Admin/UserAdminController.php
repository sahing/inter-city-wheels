<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\CarType;
use App\Models\Driver;
use App\Models\DriverVehicle;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\DriverPaymentHistoryService;
use App\Support\DriverDirectoryHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class UserAdminController extends Controller
{
    public function searchDrivers(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:100',
            'selected_id' => 'nullable|integer',
            'fleet_category' => 'nullable|string|max:50',
            'car_type' => 'nullable|string|max:50',
            'include_selected' => 'nullable|boolean',
            'limit' => 'nullable|integer|min:1|max:50',
            'offset' => 'nullable|integer|min:0|max:500',
        ]);

        $search = trim((string) ($validated['search'] ?? ''));
        $category = DriverDirectoryHelper::normalizeCategory(
            $validated['fleet_category'] ?? $validated['car_type'] ?? ''
        );
        $limit = (int) ($validated['limit'] ?? 15);
        $offset = (int) ($validated['offset'] ?? 0);
        $selectedId = (int) ($validated['selected_id'] ?? 0);
        $includeSelected = $request->has('include_selected')
            ? $request->boolean('include_selected')
            : ($category === '' && $offset === 0);

        $query = Driver::query()->with([
            'vehicles' => static function ($vq): void {
                $vq->where('status', 'Approved')
                    ->where('is_active', true)
                    ->orderByDesc('id');
            },
        ]);

        if ($category !== '') {
            $query->where(function (Builder $drivers) use ($category): void {
                DriverDirectoryHelper::applyCategoryCondition($drivers, $category);

                $drivers->orWhereHas('vehicles', static function (Builder $vq) use ($category): void {
                    $vq->where('status', 'Approved')->where('is_active', true);
                    DriverDirectoryHelper::applyCategoryCondition($vq, $category);
                });
            });
        }

        if ($search !== '') {
            $digits = preg_replace('/\D+/', '', $search) ?? '';
            $normalizedPlate = str_replace([' ', '-', '.'], '', $search);

            $query->where(function (Builder $drivers) use ($search, $digits, $normalizedPlate): void {
                $drivers->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('vehicle_model', 'like', "%{$search}%")
                    ->orWhere('vehicle_plate', 'like', "%{$search}%")
                    ->orWhere('driving_licence_number', 'like', "%{$search}%")
                    ->orWhereHas('vehicles', static function (Builder $vq) use ($search, $normalizedPlate): void {
                        $vq->where('status', 'Approved')
                            ->where('is_active', true)
                            ->where(function (Builder $inner) use ($search, $normalizedPlate): void {
                                $inner->where('vehicle_model', 'like', "%{$search}%")
                                    ->orWhere('vehicle_plate', 'like', "%{$search}%")
                                    ->orWhere('rc_number', 'like', "%{$search}%");

                                if ($normalizedPlate !== '') {
                                    $inner->orWhereRaw(
                                        "REPLACE(REPLACE(REPLACE(vehicle_plate, ' ', ''), '-', ''), '.', '') LIKE ?",
                                        ['%'.$normalizedPlate.'%']
                                    );
                                }
                            });
                    });

                if ($digits !== '') {
                    $drivers->orWhereRaw(
                        "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?",
                        ['%'.$digits.'%']
                    );
                }

                if ($normalizedPlate !== '') {
                    $drivers->orWhereRaw(
                        "REPLACE(REPLACE(REPLACE(vehicle_plate, ' ', ''), '-', ''), '.', '') LIKE ?",
                        ['%'.$normalizedPlate.'%']
                    );
                }

                if (ctype_digit($search)) {
                    $drivers->orWhere('id', (int) $search);
                }
            });
        }

        if ($search !== '' && ctype_digit($search)) {
            $query->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [(int) $search]);
        }

        $matched = $query
            ->orderByDesc('is_verified')
            ->orderBy('name')
            ->orderBy('id')
            ->get([
                'id',
                'name',
                'phone',
                'avatar',
                'vehicle_model',
                'vehicle_plate',
                'fleet_category',
                'rating',
                'is_verified',
                'is_online',
                'driving_licence_number',
            ]);

        $deduped = DriverDirectoryHelper::deduplicateDrivers(
            $matched,
            $selectedId > 0 ? $selectedId : null
        );

        if ($includeSelected && $selectedId > 0 && ! $deduped->contains('id', $selectedId)) {
            $selectedDriver = Driver::query()
                ->with([
                    'vehicles' => static function ($vq): void {
                        $vq->where('status', 'Approved')
                            ->where('is_active', true)
                            ->orderByDesc('id');
                    },
                ])
                ->whereKey($selectedId)
                ->first([
                    'id',
                    'name',
                    'phone',
                    'avatar',
                    'vehicle_model',
                    'vehicle_plate',
                    'fleet_category',
                    'rating',
                    'is_verified',
                    'is_online',
                    'driving_licence_number',
                ]);

            if ($selectedDriver) {
                $selectedKey = DriverDirectoryHelper::canonicalDriverKey($selectedDriver);
                if (! $deduped->contains(fn (Driver $d) => DriverDirectoryHelper::canonicalDriverKey($d) === $selectedKey)) {
                    $deduped->prepend($selectedDriver);
                }
            }
        }

        $totalMatching = $deduped->count();
        $sliced = $deduped->slice($offset, $limit)->values();
        $hasMore = ($offset + $sliced->count()) < $totalMatching;

        $driversPayload = $sliced
            ->map(fn (Driver $driver) => DriverDirectoryHelper::formatDriverForAllotment($driver, $category, $search))
            ->values();

        return response()->json([
            'success' => true,
            'drivers' => $driversPayload,
            'total_matching' => $totalMatching,
            'has_more' => $hasMore,
            'offset' => $offset,
            'limit' => $limit,
            'applied_fleet_category' => $category !== '' ? $category : null,
        ]);
    }

    /**
     * Display a listing of registered users.
     */
    public function index(Request $request)
    {
        $query = User::latest();

        if ($request->filled('role') && $request->role !== 'all') {
            $query->where('role', $request->role);
        }

        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(function ($q) use ($s) {
                $q->where('name', 'like', "%{$s}%")
                    ->orWhere('email', 'like', "%{$s}%")
                    ->orWhere('phone', 'like', "%{$s}%");
            });
        }

        $users = $query->get()->map(function ($u) {
            $driver = $u->role === 'driver' ? $u->driverProfile() : null;
            $tripsCount = 0;
            if ($u->role === 'customer') {
                $tripsCount = Booking::where('customer_phone', $u->phone)->orWhere('customer_email', $u->email)->count();
            } elseif ($driver) {
                $tripsCount = $driver->trips_count;
            }

            $resolvedAvatar = $driver
                ? $this->resolveDriverAvatar($u, $driver)
                : ($u->avatar ?? $this->defaultAvatarForRole($u->role));

            return [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role,
                'phone' => $u->phone,
                'avatar' => $resolvedAvatar,
                'created_at' => $u->created_at ? $u->created_at->format('d M Y') : 'N/A',
                'driver' => $driver ? [
                    'id' => $driver->id,
                    'avatar' => $driver->avatar ?: $resolvedAvatar,
                    'vehicle_model' => $driver->vehicle_model,
                    'vehicle_plate' => $driver->vehicle_plate,
                    'fleet_category' => $driver->fleet_category,
                    'driving_licence_number' => $driver->driving_licence_number,
                    'city' => $driver->city,
                    'rating' => $driver->rating,
                    'wallet_balance' => $driver->wallet_balance,
                    'is_online' => $driver->is_online,
                    'is_verified' => (bool) $driver->is_verified,
                ] : null,
                'trips_count' => $tripsCount,
            ];
        });

        return response()->json([
            'success' => true,
            'users' => $users,
        ]);
    }

    /**
     * Store a newly created user / driver in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|unique:users,email',
            'phone' => 'required|string|max:20',
            'role' => 'required|in:customer,driver,admin',
            'password' => 'required|string|min:8',
            'vehicle_model' => 'nullable|required_if:role,driver|string|max:120',
            'vehicle_plate' => [
                'required_if:role,driver',
                'nullable',
                'string',
                'max:30',
                'unique:drivers,vehicle_plate',
                'unique:driver_vehicles,vehicle_plate',
            ],
            'fleet_category' => 'nullable|required_if:role,driver|string|in:sedan,prime,suv,luxury,sleeper_van',
            'driving_licence_number' => 'nullable|string|max:50',
        ]);

        $avatar = $this->defaultAvatarForRole($validated['role']);

        $user = User::create([
            'name' => $validated['name'],
            'email' => strtolower(trim($validated['email'])),
            'phone' => $validated['phone'],
            'role' => $validated['role'],
            'avatar' => $avatar,
            'password' => Hash::make($validated['password']),
        ]);
        if ($request->boolean('email_verified')) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        if ($validated['role'] === 'driver') {
            $this->ensureDriverProfile($user, $validated);
        }

        return response()->json([
            'success' => true,
            'message' => 'Registered new '.ucfirst($user->role).' account successfully!',
            'user' => $user,
        ], 201);
    }

    /**
     * Resolve customer profile and booking history from a booking ID.
     */
    public function customerProfileByBooking($bookingId)
    {
        $booking = Booking::findOrFail($bookingId);
        $user = null;

        if ($booking->customer_user_id) {
            $user = User::find($booking->customer_user_id);
        }
        if (! $user && $booking->customer_phone) {
            $user = User::where('phone', $booking->customer_phone)->first();
        }
        if (! $user && $booking->customer_email) {
            $user = User::where('email', $booking->customer_email)->first();
        }

        $bookingsQuery = Booking::query();
        if ($user) {
            $bookingsQuery->where('customer_user_id', $user->id)
                ->orWhere('customer_phone', $user->phone)
                ->orWhere('customer_email', $user->email);
        } else {
            $bookingsQuery->where('customer_phone', $booking->customer_phone);
        }

        $bookings = $bookingsQuery->latest()->take(20)->get();

        return response()->json([
            'success' => true,
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->role,
                'avatar' => $user->avatar ?? $this->defaultAvatarForRole($user->role),
            ] : [
                'id' => null,
                'name' => $booking->customer_name,
                'email' => $booking->customer_email ?: '—',
                'phone' => $booking->customer_phone,
                'role' => 'customer',
                'avatar' => '👤',
            ],
            'driver' => null,
            'bookings' => $bookings,
        ]);
    }

    /**
     * Resolve driver profile, linked user account, and assigned trips by Driver ID.
     */
    public function driverProfile($driverId)
    {
        $driver = Driver::findOrFail($driverId);
        $user = $this->findLinkedDriverUser($driver);
        $bookings = Booking::where('assigned_driver_id', $driver->id)->latest()->take(20)->get();
        $resolvedAvatar = $this->resolveDriverAvatar($user, $driver);

        $driverPayload = $driver->toArray();
        $driverPayload['avatar'] = $driver->avatar ?: $resolvedAvatar;

        return response()->json([
            'success' => true,
            'user' => [
                'id' => $user?->id,
                'name' => $user?->name ?? $driver->name,
                'email' => $user?->email ?? '—',
                'phone' => $driver->phone,
                'role' => 'driver',
                'avatar' => $resolvedAvatar,
            ],
            'driver' => $driverPayload,
            'bookings' => $bookings,
        ]);
    }

    /**
     * Dedicated Driver Details & Full Management page (/admin/drivers/{id}).
     */
    public function manageDriverPage($id)
    {
        $driver = Driver::findOrFail($id);
        $linkedUser = $this->findLinkedDriverUser($driver);
        $resolvedAvatar = $this->resolveDriverAvatar($linkedUser, $driver);

        $vehicles = DriverVehicle::query()
            ->where('driver_id', $driver->id)
            ->orderByRaw("CASE status WHEN 'Pending' THEN 0 WHEN 'Approved' THEN 1 ELSE 2 END")
            ->latest('id')
            ->get();

        $assignedTrips = Booking::with(['assignedBid', 'customer'])
            ->where('assigned_driver_id', $driver->id)
            ->latest('id')
            ->take(40)
            ->get();

        $paymentHistory = app(DriverPaymentHistoryService::class)->buildForDriver($driver, 30);
        $allCarTypes = CarType::orderBy('order_index')->get();

        return view('admin.driver-manage', [
            'driver' => $driver,
            'linkedUser' => $linkedUser,
            'resolvedAvatar' => $resolvedAvatar,
            'vehicles' => $vehicles,
            'assignedTrips' => $assignedTrips,
            'paymentHistory' => $paymentHistory,
            'allCarTypes' => $allCarTypes,
        ]);
    }

    /**
     * Update a driver profile, compliance toggles, payout account, and optional wallet adjustment.
     */
    public function updateDriver(Request $request, $id)
    {
        $driver = Driver::findOrFail($id);
        $linkedUser = $this->findLinkedDriverUser($driver);

        $validated = $request->validate([
            'name' => 'required|string|max:120',
            'phone' => 'required|string|max:24',
            'email' => 'nullable|email|max:160'.($linkedUser ? '|unique:users,email,'.$linkedUser->id : ''),
            'city' => 'nullable|string|max:120',
            'driving_licence_number' => 'nullable|string|max:50',
            'vehicle_model' => 'nullable|string|max:120',
            'vehicle_plate' => 'nullable|string|max:30',
            'fleet_category' => 'nullable|string|in:sedan,prime,suv,luxury,sleeper_van',
            'rating' => 'nullable|numeric|min:0|max:5',
            'is_verified' => 'sometimes|boolean',
            'is_online' => 'sometimes|boolean',
            'preferred_payout_method' => 'nullable|string|in:upi,bank',
            'payout_upi_id' => 'nullable|string|max:120',
            'payout_upi_name' => 'nullable|string|max:120',
            'bank_account_holder' => 'nullable|string|max:120',
            'bank_name' => 'nullable|string|max:120',
            'bank_account_number' => 'nullable|string|max:40',
            'bank_ifsc' => 'nullable|string|max:20',
            'wallet_adjustment' => 'nullable|numeric|min:-100000|max:100000',
            'wallet_adjustment_note' => 'nullable|string|max:220',
        ]);

        $cleanName = trim((string) $validated['name']);
        $cleanPhone = trim((string) $validated['phone']);
        $dl = strtoupper(trim((string) ($validated['driving_licence_number'] ?? '')));
        $city = trim((string) ($validated['city'] ?? ''));

        $driverUpdate = [
            'name' => $cleanName,
            'phone' => $cleanPhone,
            'city' => $city !== '' ? $city : null,
            'driving_licence_number' => $dl !== '' ? $dl : null,
            'is_verified' => $request->has('is_verified') ? $request->boolean('is_verified') : $driver->is_verified,
            'is_online' => $request->has('is_online') ? $request->boolean('is_online') : $driver->is_online,
            'preferred_payout_method' => $validated['preferred_payout_method'] ?? $driver->preferred_payout_method ?? 'upi',
            'payout_upi_id' => trim((string) ($validated['payout_upi_id'] ?? '')) ?: null,
            'payout_upi_name' => trim((string) ($validated['payout_upi_name'] ?? '')) ?: null,
            'bank_account_holder' => trim((string) ($validated['bank_account_holder'] ?? '')) ?: null,
            'bank_name' => trim((string) ($validated['bank_name'] ?? '')) ?: null,
            'bank_account_number' => trim((string) ($validated['bank_account_number'] ?? '')) ?: null,
            'bank_ifsc' => strtoupper(trim((string) ($validated['bank_ifsc'] ?? ''))) ?: null,
        ];

        if (! empty($validated['vehicle_model'])) {
            $driverUpdate['vehicle_model'] = trim((string) $validated['vehicle_model']);
        }
        if (! empty($validated['vehicle_plate'])) {
            $driverUpdate['vehicle_plate'] = strtoupper(trim((string) $validated['vehicle_plate']));
        }
        if (! empty($validated['fleet_category'])) {
            $driverUpdate['fleet_category'] = strtolower(trim((string) $validated['fleet_category']));
        }
        if (array_key_exists('rating', $validated) && $validated['rating'] !== null) {
            $driverUpdate['rating'] = round((float) $validated['rating'], 2);
        }

        $adjustment = round((float) ($validated['wallet_adjustment'] ?? 0), 2);
        $adjustmentNote = trim((string) ($validated['wallet_adjustment_note'] ?? ''));

        DB::transaction(function () use ($driver, $linkedUser, $driverUpdate, $validated, $cleanName, $cleanPhone, $adjustment, $adjustmentNote): void {
            $driver->update($driverUpdate);

            DriverVehicle::where('driver_id', $driver->id)->update([
                'driver_name' => $cleanName,
                'driver_phone' => $cleanPhone,
            ]);

            if ($linkedUser) {
                $userFields = [
                    'name' => $cleanName,
                    'phone' => $cleanPhone,
                ];
                if (! empty($validated['email'])) {
                    $userFields['email'] = strtolower(trim((string) $validated['email']));
                }
                $linkedUser->update($userFields);
            }

            if (abs($adjustment) >= 0.01) {
                $locked = Driver::whereKey($driver->id)->lockForUpdate()->firstOrFail();
                $nextBalance = round((float) ($locked->wallet_balance ?? 0) + $adjustment, 2);
                $locked->update(['wallet_balance' => $nextBalance]);

                WalletTransaction::create([
                    'driver_id' => $locked->id,
                    'booking_id' => null,
                    'type' => $adjustment >= 0 ? WalletTransaction::TYPE_CREDIT : WalletTransaction::TYPE_DEBIT,
                    'reason' => WalletTransaction::REASON_ADJUSTMENT,
                    'amount' => abs($adjustment),
                    'balance_after' => $nextBalance,
                    'description' => $adjustmentNote !== ''
                        ? "Admin Adjustment: {$adjustmentNote}"
                        : 'Admin manual wallet adjustment',
                ]);
            }
        });

        return response()->json([
            'success' => true,
            'message' => "Driver #{$driver->id} ({$driver->name}) updated successfully.",
            'driver' => $driver->fresh(),
            'user' => $linkedUser?->fresh(),
        ]);
    }

    /**
     * Display the specified user.
     */
    public function show($id)
    {
        $user = User::findOrFail($id);
        $driver = $user->role === 'driver' ? $user->driverProfile() : null;

        $bookings = $driver
            ? Booking::where('assigned_driver_id', $driver->id)->latest()->take(20)->get()
            : Booking::where('customer_phone', $user->phone)
                ->orWhere('customer_email', $user->email)
                ->latest()
                ->take(5)
                ->get();

        $userPayload = $user->toArray();
        $driverPayload = $driver?->toArray();
        if ($driver) {
            $resolvedAvatar = $this->resolveDriverAvatar($user, $driver);
            $userPayload['avatar'] = $resolvedAvatar;
            $driverPayload['avatar'] = $driver->avatar ?: $resolvedAvatar;
        }

        return response()->json([
            'success' => true,
            'user' => $userPayload,
            'driver' => $driverPayload,
            'bookings' => $bookings,
        ]);
    }

    /**
     * Update the specified user in storage.
     */
    public function update(Request $request, $id)
    {
        $user = User::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:120',
            'email' => 'sometimes|required|email|unique:users,email,'.$user->id,
            'phone' => 'sometimes|required|string|max:20',
            'role' => 'sometimes|required|in:customer,driver,admin',
            'password' => 'nullable|string|min:6',
            'driving_licence_number' => 'nullable|string|max:50',
        ]);

        if (
            isset($validated['role'])
            && (int) $user->id === (int) auth()->id()
            && $validated['role'] !== 'admin'
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot remove admin permission from your own active administrator account.',
            ], 422);
        }

        if (
            isset($validated['role'])
            && $validated['role'] === 'driver'
            && $user->role !== 'driver'
            && ! $user->driverProfile()
        ) {
            return response()->json([
                'success' => false,
                'message' => 'A driver must submit real vehicle details for approval before driver access is granted.',
            ], 422);
        }

        if (! empty($validated['password'])) {
            $validated['password'] = Hash::make($validated['password']);
        } else {
            unset($validated['password']);
        }

        if (isset($validated['role']) && $validated['role'] !== $user->role) {
            if (! $user->avatar || in_array($user->avatar, ['👤', '👨🏽‍✈️', '🛡️'], true)) {
                $validated['avatar'] = $this->defaultAvatarForRole($validated['role']);
            }
        }

        $emailChanged = isset($validated['email']) && strtolower(trim((string) $validated['email'])) !== strtolower(trim((string) $user->email));
        if ($emailChanged) {
            $validated['email'] = strtolower(trim((string) $validated['email']));
        }

        $dlNumberInput = $validated['driving_licence_number'] ?? null;
        unset($validated['driving_licence_number']);

        $user->update($validated);
        if ($request->has('email_verified')) {
            $user->forceFill([
                'email_verified_at' => $request->boolean('email_verified') ? ($user->email_verified_at ?? now()) : null,
            ])->save();
        } elseif ($emailChanged) {
            $user->forceFill(['email_verified_at' => null])->save();
        }
        $user->refresh();

        $driver = $user->role === 'driver'
            ? $this->ensureDriverProfile($user, $dlNumberInput !== null ? ['driving_licence_number' => $dlNumberInput] : [])
            : null;

        return response()->json([
            'success' => true,
            'message' => "User account {$user->name} updated successfully!",
            'user' => $user,
            'driver' => $driver,
        ]);
    }

    /**
     * Grant or change a user's access level (customer, driver, or admin).
     */
    public function updateRole(Request $request, $id)
    {
        $user = User::findOrFail($id);

        $validated = $request->validate([
            'role' => 'required|in:customer,driver,admin',
        ]);

        if (
            $validated['role'] === 'driver'
            && $user->role !== 'driver'
            && ! $user->driverProfile()
        ) {
            return response()->json([
                'success' => false,
                'message' => 'A driver must submit real vehicle details for approval before driver access is granted.',
            ], 422);
        }

        if ((int) $user->id === (int) auth()->id() && $validated['role'] !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Cannot remove admin permission from your own active administrator account.',
            ], 422);
        }

        $updates = ['role' => $validated['role']];
        if (! $user->avatar || in_array($user->avatar, ['👤', '👨🏽‍✈️', '🛡️'], true)) {
            $updates['avatar'] = $this->defaultAvatarForRole($validated['role']);
        }

        $user->update($updates);
        $user->refresh();

        $driver = $user->role === 'driver'
            ? $this->ensureDriverProfile($user)
            : null;

        $roleLabel = match ($user->role) {
            'admin' => 'Platform Admin',
            'driver' => 'Driver Partner',
            default => 'Customer',
        };

        return response()->json([
            'success' => true,
            'message' => "{$user->name} now has {$roleLabel} access.",
            'user' => $user,
            'driver' => $driver,
        ]);
    }

    /**
     * Change the access level for a selected group of accounts.
     */
    public function bulkUpdateRole(Request $request)
    {
        $validated = $request->validate([
            'user_ids' => 'required|array|min:1|max:100',
            'user_ids.*' => 'required|integer|distinct|exists:users,id',
            'role' => 'required|in:customer,driver,admin',
        ]);

        if (
            in_array((int) auth()->id(), array_map('intval', $validated['user_ids']), true)
            && $validated['role'] !== 'admin'
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot remove admin permission from your own active administrator account.',
            ], 422);
        }

        $users = User::whereIn('id', $validated['user_ids'])->get();

        if (
            $validated['role'] === 'driver'
            && $users->contains(fn (User $user) => $user->role !== 'driver' && ! $user->driverProfile())
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Each driver must submit real vehicle details for approval before driver access is granted.',
            ], 422);
        }

        DB::transaction(function () use ($users, $validated) {
            foreach ($users as $user) {
                $updates = ['role' => $validated['role']];
                if (! $user->avatar || in_array($user->avatar, ['👤', '👨🏽‍✈️', '🛡️'], true)) {
                    $updates['avatar'] = $this->defaultAvatarForRole($validated['role']);
                }

                $user->update($updates);
                if ($validated['role'] === 'driver') {
                    $this->ensureDriverProfile($user->fresh());
                }
            }
        });

        return response()->json([
            'success' => true,
            'updated' => $users->count(),
            'message' => 'Access level updated for '.$users->count().' account(s).',
        ]);
    }

    /**
     * Verify a user's email address once (anti-spam one-time verification).
     * Once verified, status stays verified for that email.
     */
    public function toggleEmailVerification(Request $request, $id)
    {
        $user = User::findOrFail($id);

        if ($user->email_verified_at !== null) {
            return response()->json([
                'success' => true,
                'already_verified' => true,
                'message' => "{$user->email} is already verified (verified once permanently for this email).",
                'user' => $user,
            ]);
        }

        $user->forceFill([
            'email_verified_at' => now(),
        ])->save();

        return response()->json([
            'success' => true,
            'already_verified' => false,
            'message' => "{$user->email} marked as verified.",
            'user' => $user->fresh(),
        ]);
    }

    /**
     * Remove the specified user from storage.
     */
    public function destroy($id)
    {
        $user = User::findOrFail($id);

        // Prevent self-deletion of super admin
        if ($user->id === auth()->id() && $user->role === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete your own active administrator account.',
            ], 422);
        }

        $userName = $user->name;
        $user->delete();

        return response()->json([
            'success' => true,
            'message' => "User {$userName} has been removed.",
        ]);
    }

    private function isImageAvatar(?string $value): bool
    {
        $val = trim((string) $value);
        if ($val === '') {
            return false;
        }

        if (str_starts_with($val, '/uploads/') && ! str_contains($val, '..')) {
            return preg_match('#^/uploads/[A-Za-z0-9/_\.-]+$#', $val) === 1;
        }

        return (str_starts_with($val, 'https://') || str_starts_with($val, 'http://'))
            && filter_var($val, FILTER_VALIDATE_URL) !== false;
    }

    private function resolveDriverAvatar(?User $user, ?Driver $driver): string
    {
        $driverAvatar = trim((string) ($driver?->avatar ?? ''));
        $userAvatar = trim((string) ($user?->avatar ?? ''));

        if ($this->isImageAvatar($driverAvatar)) {
            return $driverAvatar;
        }
        if ($this->isImageAvatar($userAvatar)) {
            return $userAvatar;
        }

        return $driverAvatar !== '' ? $driverAvatar : ($userAvatar !== '' ? $userAvatar : '👨🏽‍✈️');
    }

    private function findLinkedDriverUser(Driver $driver): ?User
    {
        $user = User::where('role', 'driver')->where('phone', $driver->phone)->first();
        if ($user) {
            return $user;
        }

        $digits = preg_replace('/[^0-9]/', '', (string) $driver->phone) ?? '';
        $lastTen = substr($digits, -10);
        if (strlen($lastTen) !== 10) {
            return null;
        }

        return User::where('role', 'driver')
            ->where('phone', 'like', '%'.$lastTen.'%')
            ->first();
    }

    private function defaultAvatarForRole(string $role): string
    {
        return match ($role) {
            'admin' => '🛡️',
            'driver' => '👨🏽‍✈️',
            default => '👤',
        };
    }

    /**
     * Ensure a driver account has a profile built from submitted vehicle details.
     */
    private function ensureDriverProfile(User $user, array $input = []): Driver
    {
        $existing = $user->driverProfile();

        if ($existing) {
            $dirty = false;
            if (! empty($input['vehicle_model'])) {
                $existing->vehicle_model = trim((string) $input['vehicle_model']);
                $dirty = true;
            }
            if (! empty($input['vehicle_plate'])) {
                $existing->vehicle_plate = strtoupper(trim((string) $input['vehicle_plate']));
                $dirty = true;
            }
            if (! empty($input['fleet_category'])) {
                $existing->fleet_category = strtolower(trim((string) $input['fleet_category']));
                $dirty = true;
            }
            if (array_key_exists('driving_licence_number', $input)) {
                $dl = strtoupper(trim((string) ($input['driving_licence_number'] ?? '')));
                $existing->driving_licence_number = $dl !== '' ? $dl : null;
                $dirty = true;
            }
            if ($dirty) {
                $existing->save();
            }

            return $existing;
        }

        $phone = trim((string) $user->phone);
        $vehicleModel = trim((string) ($input['vehicle_model'] ?? ''));
        $plate = strtoupper(trim((string) ($input['vehicle_plate'] ?? '')));
        $fleetCategory = strtolower(trim((string) ($input['fleet_category'] ?? '')));

        $requestedDl = strtoupper(trim((string) ($input['driving_licence_number'] ?? '')));

        if ($phone === '' || $vehicleModel === '' || $plate === '' || $fleetCategory === '') {
            throw ValidationException::withMessages([
                'vehicle_model' => 'Real vehicle details are required to create a driver profile.',
            ]);
        }

        return Driver::firstOrCreate(
            ['phone' => $phone],
            [
                'name' => $user->name,
                'avatar' => '👨🏽‍✈️',
                'vehicle_model' => $vehicleModel,
                'vehicle_plate' => $plate,
                'fleet_category' => $fleetCategory,
                'driving_licence_number' => $requestedDl !== '' ? $requestedDl : null,
                'rating' => 0,
                'trips_count' => 0,
                'wallet_balance' => 0,
                'is_verified' => false,
                'is_online' => false,
            ]
        );
    }
}
