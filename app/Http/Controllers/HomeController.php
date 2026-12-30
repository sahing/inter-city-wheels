<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Admin\AbandonedCartAdminController;
use App\Models\AbandonedCart;
use App\Models\BerthRoute;
use App\Models\Booking;
use App\Models\Coupon;
use App\Models\Driver;
use App\Models\DriverDueSettlement;
use App\Models\DriverPayoutRequest;
use App\Models\DriverVehicle;
use App\Models\DynamicFormField;
use App\Models\EmailLog;
use App\Models\GeoPlaceCache;
use App\Models\RouteFare;
use App\Models\SeatLayout;
use App\Models\ServiceLocation;
use App\Models\WalletTransaction;
use App\Models\WorkflowStage;
use App\Services\DriverPaymentHistoryService;

class HomeController extends Controller
{
    public function index()
    {
        $routes = RouteFare::where('is_active', true)->get();
        $allCabRoutes = RouteFare::latest()->get();
        $drivers = Driver::where('is_online', true)->get();
        $lowerBerths = SeatLayout::where('deck', 'lower')->get();
        $upperBerths = SeatLayout::where('deck', 'upper')->get();
        $dynamicFields = DynamicFormField::with('routeFare')->where('is_active', true)->orderBy('order_index')->get();
        $allDynamicFields = DynamicFormField::with('routeFare')->orderBy('order_index')->get();
        $workflowStages = WorkflowStage::where('is_active', true)->orderBy('order_index')->get();
        $coupons = Coupon::where('is_active', true)->get();
        $allCoupons = Coupon::orderByDesc('is_active')->orderByDesc('id')->get();
        $recentBookings = Booking::with('driver')->latest()->get();
        $dispatchBookings = Booking::with('driver')->dispatchOrder()->get();
        $allDrivers = \App\Support\DriverDirectoryHelper::deduplicateDrivers(
            Driver::with(['vehicles' => static function ($vq): void {
                $vq->where('status', 'Approved')
                    ->where('is_active', true)
                    ->orderByDesc('id');
            }])->orderBy('name')->get()
        );
        $allUsers = \App\Models\User::latest()->get();
        $currentUser = auth()->user();

        // Admin Datasets for Locations, Berth Routes, Berth Layouts & Vehicles
        $serviceLocations = ServiceLocation::orderBy('name')->get();
        try {
            $discoveredLocations = GeoPlaceCache::query()
                ->orderByRaw("CASE approval_status WHEN 'pending' THEN 0 WHEN 'cached' THEN 1 WHEN 'approved' THEN 2 ELSE 3 END")
                ->orderByDesc('is_beyond_region')
                ->orderByDesc('hits')
                ->orderByDesc('updated_at')
                ->limit(100)
                ->get();
        } catch (\Throwable) {
            $discoveredLocations = collect();
        }
        $berthRoutes = BerthRoute::with('seatLayouts')->latest()->get();
        $allSeatLayouts = SeatLayout::orderBy('coach_code')->orderBy('deck')->orderBy('berth_number')->get();
        $driverVehicles = DriverVehicle::with('driver')->latest()->get();
        $localPackages = \App\Models\LocalPackage::orderBy('duration_hours')->get();
        $airportHubs = \App\Models\AirportHub::orderBy('city')->get();
        $allCarTypes = \App\Models\CarType::orderBy('order_index')->get();
        $bookingTypeRates = \Illuminate\Support\Facades\Schema::hasTable('booking_type_car_rates')
            ? \App\Models\BookingTypeCarRate::all()
            : collect();
        $platformSettings = \App\Models\PlatformSetting::allAdminSettings();
        $isSchedulesEnabled = $platformSettings['enable_schedules_and_berths'] === '1';

        // Role-specific datasets.
        //
        // A GET must not write. This previously reassigned the first booking in
        // the table to whichever driver loaded the page, and matched a
        // customer's trips by first name, so customers with a common name saw
        // each other's bookings. Ownership is now the account link, with a
        // precise phone match for bookings made before accounts were linked.
        $customerBookings = collect();
        $customerTravellers = collect();
        $driverProfile = null;
        $driverTrips = collect();
        $driverMyVehicles = collect();
        $driverWalletTransactions = collect();
        $driverPaymentHistory = app(DriverPaymentHistoryService::class)->buildForDriver(null);
        $adminPayoutRequests = collect();
        $adminDueSettlements = collect();
        $adminEmailLogs = collect();
        $adminEmailLogStats = ['total' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
        $adminMapLogs = collect();
        $adminMapLogStats = [
            'total' => 0,
            'cache_hits' => 0,
            'billable_calls' => 0,
            'failed' => 0,
            'cache_hit_rate' => 0,
            'avg_latency_ms' => 0,
            'by_provider' => [],
        ];
        $adminAbandonedCarts = collect();
        $adminAbandonedCartStats = [
            'total' => 0,
            'unconverted' => 0,
            'abandoned' => 0,
            'in_progress' => 0,
            'contacted' => 0,
            'converted' => 0,
            'dismissed' => 0,
            'with_contact' => 0,
            'potential_revenue' => 0.0,
            'conversion_rate' => 0.0,
        ];
        $referralSummary = null;
        $referralSettings = \App\Models\PlatformSetting::referralSettings();

        if ($currentUser && $currentUser->role === 'customer') {
            $customerTravellers = $currentUser->travellers()->get();
            $referralSummary = app(\App\Services\ReferralService::class)->summaryForUser($currentUser);
            $digits = preg_replace('/[^0-9]/', '', (string) $currentUser->phone) ?? '';
            $last10 = strlen($digits) >= 10 ? substr($digits, -10) : $digits;
            $email = strtolower(trim((string) $currentUser->email));

            $customerBookings = Booking::with(['driver', 'modifications'])
                ->where(function ($query) use ($currentUser, $last10, $email) {
                    $query->where('customer_user_id', $currentUser->id);

                    if ($email !== '') {
                        $query->orWhereRaw('LOWER(customer_email) = ?', [$email]);
                    }

                    if (strlen($last10) === 10) {
                        $query->orWhere('customer_phone', 'like', '%'.$last10.'%')
                            ->orWhereRaw(
                                "REPLACE(REPLACE(REPLACE(REPLACE(customer_phone, ' ', ''), '-', ''), '+', ''), '(', '') LIKE ?",
                                ['%'.$last10]
                            );
                    }
                })
                ->latest()
                ->get();
        }

        if ($currentUser && $currentUser->role === 'driver') {
            $driverProfile = $currentUser->driverProfile();

            if ($driverProfile) {
                $driverMyVehicles = DriverVehicle::where('driver_id', $driverProfile->id)->latest()->get();
                $driverWalletTransactions = WalletTransaction::with(['booking.assignedBid', 'booking.walletTransactions'])
                    ->where('driver_id', $driverProfile->id)
                    ->latest('id')
                    ->take(30)
                    ->get();

                $driverTrips = Booking::with(['driver', 'assignedBid', 'walletTransactions'])
                    ->where('assigned_driver_id', $driverProfile->id)
                    ->where('status', '!=', 'Cancelled')
                    ->latest()
                    ->get();

                $driverPaymentHistory = app(DriverPaymentHistoryService::class)->buildForDriver($driverProfile);
            }
        } elseif ($currentUser && $currentUser->role === 'admin') {
            $adminPayoutRequests = DriverPayoutRequest::with(['driver', 'processor'])->latest('id')->limit(100)->get();
            $adminDueSettlements = DriverDueSettlement::with(['driver', 'verifier'])->latest('id')->limit(100)->get();
            if (\Illuminate\Support\Facades\Schema::hasTable('email_logs')) {
                $adminEmailLogs = EmailLog::orderByDesc('id')->limit(25)->get();
                $adminEmailLogStats = [
                    'total' => EmailLog::count(),
                    'sent' => EmailLog::where('status', EmailLog::STATUS_SENT)->count(),
                    'failed' => EmailLog::where('status', EmailLog::STATUS_FAILED)->count(),
                    'skipped' => EmailLog::where('status', EmailLog::STATUS_SKIPPED)->count(),
                ];
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('map_api_logs')) {
                $adminMapLogs = \App\Models\MapApiLog::orderByDesc('id')->limit(25)->get();
                $totalMap = \App\Models\MapApiLog::count();
                $cacheHitsMap = \App\Models\MapApiLog::where('cache_hit', true)->count();
                $billableMap = \App\Models\MapApiLog::where('is_billable', true)->count();
                $failedMap = \App\Models\MapApiLog::where('status', \App\Models\MapApiLog::STATUS_FAILED)->count();
                $avgLatencyMap = (int) round((float) (\App\Models\MapApiLog::where('is_billable', true)->whereNotNull('latency_ms')->avg('latency_ms') ?? 0));
                $byProviderMap = \App\Models\MapApiLog::query()
                    ->where('is_billable', true)
                    ->selectRaw('provider, COUNT(*) as calls')
                    ->groupBy('provider')
                    ->pluck('calls', 'provider')
                    ->all();
                $adminMapLogStats = [
                    'total' => $totalMap,
                    'cache_hits' => $cacheHitsMap,
                    'billable_calls' => $billableMap,
                    'failed' => $failedMap,
                    'cache_hit_rate' => $totalMap > 0 ? (int) round(($cacheHitsMap / $totalMap) * 100) : 0,
                    'avg_latency_ms' => $avgLatencyMap,
                    'by_provider' => $byProviderMap,
                ];
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('abandoned_carts')) {
                $adminAbandonedCarts = AbandonedCart::with(['user', 'convertedBooking'])
                    ->unconverted()
                    ->orderByDesc('last_activity_at')
                    ->orderByDesc('id')
                    ->limit(30)
                    ->get();
                $adminAbandonedCartStats = AbandonedCartAdminController::computeStats();
            }
            $driverProfile = Driver::first();
            if ($driverProfile) {
                $driverMyVehicles = DriverVehicle::where('driver_id', $driverProfile->id)->latest()->get();
                $driverWalletTransactions = WalletTransaction::with(['booking.assignedBid', 'booking.walletTransactions'])
                    ->where('driver_id', $driverProfile->id)
                    ->latest('id')
                    ->take(30)
                    ->get();
                $driverTrips = Booking::with(['driver', 'assignedBid', 'walletTransactions'])
                    ->where('assigned_driver_id', $driverProfile->id)
                    ->where('status', '!=', 'Cancelled')
                    ->latest()
                    ->get();

                $driverPaymentHistory = app(DriverPaymentHistoryService::class)->buildForDriver($driverProfile);
            }
        }

        return view('intercity', compact(
            'routes',
            'allCabRoutes',
            'drivers',
            'allDrivers',
            'lowerBerths',
            'upperBerths',
            'dynamicFields',
            'allDynamicFields',
            'workflowStages',
            'coupons',
            'allCoupons',
            'recentBookings',
            'dispatchBookings',
            'currentUser',
            'customerBookings',
            'customerTravellers',
            'driverProfile',
            'driverTrips',
            'allUsers',
            'serviceLocations',
            'discoveredLocations',
            'berthRoutes',
            'allSeatLayouts',
            'driverVehicles',
            'driverMyVehicles',
            'driverWalletTransactions',
            'driverPaymentHistory',
            'adminPayoutRequests',
            'adminDueSettlements',
            'adminEmailLogs',
            'adminEmailLogStats',
            'adminMapLogs',
            'adminMapLogStats',
            'adminAbandonedCarts',
            'adminAbandonedCartStats',
            'localPackages',
            'airportHubs',
            'allCarTypes',
            'bookingTypeRates',
            'platformSettings',
            'isSchedulesEnabled',
            'referralSummary',
            'referralSettings'
        ));
    }
}
