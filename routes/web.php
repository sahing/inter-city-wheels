<?php

use App\Http\Controllers\Admin\AbandonedCartAdminController;
use App\Http\Controllers\Admin\AirportHubAdminController;
use App\Http\Controllers\Admin\BerthRouteAdminController;
use App\Http\Controllers\Admin\BiddingAdminController;
use App\Http\Controllers\Admin\BookingAdminController;
use App\Http\Controllers\Admin\BookingTypeRateAdminController;
use App\Http\Controllers\Admin\CabRouteAdminController;
use App\Http\Controllers\Admin\CarTypeAdminController;
use App\Http\Controllers\Admin\CouponAdminController;
use App\Http\Controllers\Admin\DriverDueSettlementAdminController;
use App\Http\Controllers\Admin\DriverPayoutAdminController;
use App\Http\Controllers\Admin\DynamicFormController;
use App\Http\Controllers\Admin\LocalPackageAdminController;
use App\Http\Controllers\Admin\LocationAdminController;
use App\Http\Controllers\Admin\PlatformSettingAdminController;
use App\Http\Controllers\Admin\SeatLayoutAdminController;
use App\Http\Controllers\Admin\UserAdminController;
use App\Http\Controllers\Admin\VehicleAdminController;
use App\Http\Controllers\Admin\WorkflowConfigController;
use App\Http\Controllers\Api\AbandonedCartController;
use App\Http\Controllers\Api\BiddingController;
use App\Http\Controllers\Api\LocationSearchController;
use App\Http\Controllers\Api\RazorpayWebhookController;
use App\Http\Controllers\Api\RouteCalculationController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BiddingPageController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\CustomerProfileController;
use App\Http\Controllers\DriverBiddingController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\NotificationController;
use App\Models\AirportHub;
use App\Models\CarType;
use App\Models\LocalPackage;
use App\Models\PlatformSetting;
use App\Models\ServiceLocation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public Portal
|--------------------------------------------------------------------------
*/

Route::get('/', [HomeController::class, 'index'])->name('home');

/*
|--------------------------------------------------------------------------
| Authentication Routes (Role-based, OTP & Alternate Providers)
|--------------------------------------------------------------------------
| Login, registration, OTP dispatch and provider callbacks must stay public.
*/

Route::get('/login', [AuthController::class, 'showCustomerPortal'])->name('login.portal');
Route::post('/login', [AuthController::class, 'login'])->name('login');
Route::post('/register', [AuthController::class, 'register'])->name('register');

Route::get('/driver', [AuthController::class, 'showDriverPortal'])->name('driver.portal');
Route::post('/driver/login', [AuthController::class, 'driverLogin'])->name('driver.login');
Route::post('/driver/register', [AuthController::class, 'driverRegister'])->name('driver.register');

Route::get('/admin', [AuthController::class, 'showAdminPortal'])->name('admin.portal');
Route::post('/admin/login', [AuthController::class, 'adminLogin'])->name('admin.login');

Route::post('/auth/send-otp', [AuthController::class, 'sendMobileOtp'])->name('auth.sendOtp');
Route::post('/auth/verify-otp', [AuthController::class, 'verifyMobileOtp'])->name('auth.verifyOtp');
Route::get('/email/verify/{id}/{hash}', [AuthController::class, 'verifyEmailLink'])
    ->middleware(['signed', 'throttle:12,1'])
    ->name('verification.verify');
Route::get('/auth/alternate-config', [AuthController::class, 'alternateConfig'])->name('auth.alternateConfig');
Route::post('/auth/firebase-login', [AuthController::class, 'firebaseLogin'])->name('auth.firebaseLogin');

/*
| Demo-only authentication surfaces. Each of these can authenticate a caller
| without credentials, so `demo` middleware answers 404 unless demo mode is on.
| See config/demo.php and INTERCITY_DEMO_MODE.
*/
Route::middleware('demo')->group(function () {
    Route::post('/auth/alternate-login', [AuthController::class, 'alternateLogin'])->name('auth.alternateLogin');
    Route::post('/auth/clerk-login', [AuthController::class, 'clerkLogin'])->name('auth.clerkLogin');
    Route::post('/login/quick-demo', [AuthController::class, 'quickDemoLogin'])->name('login.demo');
});
Route::match(['get', 'post'], '/logout', [AuthController::class, 'logout'])->name('logout');

Route::middleware('auth')->group(function () {
    Route::get('/bookings/{reference}/edit', [BookingController::class, 'editPage'])->name('bookings.edit');
    Route::get('/notifications', [NotificationController::class, 'page'])->name('notifications.index');
    Route::post('/notifications/bulk-delete', [NotificationController::class, 'bulkDeleteRead'])->name('notifications.bulkDelete');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markPageRead'])->name('notifications.markRead');
});

/*
|--------------------------------------------------------------------------
| Health Check
|--------------------------------------------------------------------------
*/

Route::get('/health', function () {
    return response()->json([
        'status' => 'healthy',
        'framework' => 'Laravel 12 (PHP '.PHP_VERSION.')',
        'database' => 'connected',
        'timestamp' => now()->toIso8601String(),
    ]);
});

/*
|--------------------------------------------------------------------------
| Public API (catalogue, search, fare calculation, booking intake)
|--------------------------------------------------------------------------
| Booking intake and lookup stay public so guests can complete a booking
| without an account. Lookup hardening is tracked separately.
*/

Route::prefix('api')->group(function () {
    Route::get('/csrf-token', function () {
        return response()->json([
            'success' => true,
            'csrf_token' => csrf_token(),
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    })->name('api.csrf.token');

    Route::get('/routes/calculate', [RouteCalculationController::class, 'calculate'])
        ->middleware('throttle:60,1')
        ->name('api.routes.calculate');
    Route::get('/maps/tiles/{z}/{x}/{y}', [RouteCalculationController::class, 'tile'])
        ->whereNumber(['z', 'x', 'y'])
        ->middleware('throttle:180,1')
        ->name('api.maps.tile');
    Route::get('/locations/search', [LocationSearchController::class, 'search'])
        ->middleware('throttle:60,1')
        ->name('api.locations.search');
    Route::post('/locations/requests', [LocationSearchController::class, 'requestLocation'])
        ->middleware('throttle:6,1')
        ->name('api.locations.requests.store');
    Route::get('/locations/detect', [LocationSearchController::class, 'detect'])
        ->middleware('throttle:30,1')
        ->name('api.locations.detect');
    Route::get('/locations', function () {
        return response()->json([
            'success' => true,
            'locations' => ServiceLocation::query()
                ->select(['id', 'name', 'state', 'latitude', 'longitude', 'airport_code', 'has_airport_service', 'is_active'])
                ->where('is_active', true)
                ->orderBy('name')
                ->get(),
        ]);
    })->name('api.locations.active');
    Route::get('/local-packages', function (Request $request) {
        $inactiveCarKeys = CarType::where('is_active', false)
            ->pluck('category_key')
            ->map(fn ($k) => strtolower(trim((string) $k)))
            ->filter()
            ->all();

        $packages = LocalPackage::where('is_active', true)
            ->orderBy('duration_hours')
            ->orderBy('included_km')
            ->get()
            ->filter(function (LocalPackage $lp) use ($inactiveCarKeys) {
                $carKey = strtolower(trim((string) ($lp->default_car_type ?? '')));

                return $carKey === '' || ! in_array($carKey, $inactiveCarKeys, true);
            });

        if ($request->filled('city')) {
            $city = trim((string) $request->query('city'));
            $packages = $packages->filter(fn (LocalPackage $lp) => $lp->matchesCity($city));
        }

        return response()->json([
            'success' => true,
            'packages' => $packages->values(),
        ]);
    })->name('api.localPackages.active');
    Route::get('/airport-hubs', function () {
        return response()->json([
            'success' => true,
            'airports' => AirportHub::where('is_active', true)->orderBy('city')->get(),
        ]);
    })->name('api.airportHubs.active');
    Route::get('/car-types', function () {
        return response()->json([
            'success' => true,
            'car_types' => CarType::where('is_active', true)->orderBy('order_index')->get(),
        ]);
    })->name('api.carTypes.active');

    // Checkout / cart abandonment tracking for guests and customers
    Route::post('/abandoned-carts/track', [AbandonedCartController::class, 'track'])
        ->middleware('throttle:60,1')
        ->name('api.abandonedCarts.track');

    // Booking creation requires a signed-in customer — see the authenticated
    // group below. Browsing, quoting and ticket retrieval stay anonymous.

    // Anonymous ticket retrieval: reference + the mobile number on the booking.
    Route::post('/bookings/lookup', [BookingController::class, 'lookup'])->name('api.bookings.lookup');

    // P0-8: private. Authorised by signed URL (handed out at booking time),
    // account ownership, or the booking's mobile number — never by reference alone.
    Route::get('/bookings/{reference}', [BookingController::class, 'show'])->name('api.bookings.show');
});

/*
|--------------------------------------------------------------------------
| Authenticated API (any signed-in role)
|--------------------------------------------------------------------------
*/

Route::prefix('api')->middleware(['auth'])->group(function () {
    Route::get('/auth/user', [AuthController::class, 'current'])->name('api.auth.user');

    // In-app Notifications
    Route::get('/notifications', [NotificationController::class, 'index'])->name('api.notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('api.notifications.readAll');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->name('api.notifications.read');

    // Account Email Verification (Anti-Spam Verified Opt-In)
    Route::post('/email/verification/send', [AuthController::class, 'sendEmailVerification'])
        ->middleware('throttle:6,1')
        ->name('api.email.verification.send');

    // Confirming a booking requires a signed-in customer, so every trip is
    // owned by an account. Guests are sent to the one-tap login gate.
    Route::get('/customer/trips', [BookingController::class, 'myTrips'])->name('api.customer.trips');
    Route::post('/bookings', [BookingController::class, 'store'])->name('api.bookings.store');
    Route::post('/bookings/{reference}/modification-request', [BookingController::class, 'requestModification'])->name('api.bookings.modificationRequest');
    Route::post('/bookings/{reference}/upi-utr', [BookingController::class, 'submitUpiUtr'])->name('api.bookings.upiUtr');
    Route::post('/bookings/{reference}/razorpay/order', [BookingController::class, 'createRazorpayOrder'])->name('api.bookings.razorpay.order');
    Route::post('/bookings/{reference}/razorpay/verify', [BookingController::class, 'verifyRazorpayPayment'])->name('api.bookings.razorpay.verify');
});

/*
|--------------------------------------------------------------------------
| Customer API (customer + admin)
|--------------------------------------------------------------------------
| Accepting a bid locks a fare and allots a driver, so it belongs to the
| customer who owns the request — not to a driver.
*/

Route::prefix('api')->middleware(['auth', 'role:customer,admin'])->group(function () {
    Route::post('/bids/accept', [DriverBiddingController::class, 'acceptBid'])->name('api.bids.accept');
    Route::get('/customer/profile', [CustomerProfileController::class, 'show'])->name('api.customer.profile.show');
    Route::post('/customer/profile', [CustomerProfileController::class, 'updateProfile'])->name('api.customer.profile.update');
    Route::get('/customer/referrals', [CustomerProfileController::class, 'referrals'])->name('api.customer.referrals');
    Route::get('/customer/travellers', [CustomerProfileController::class, 'listTravellers'])->name('api.customer.travellers.index');
    Route::post('/customer/travellers', [CustomerProfileController::class, 'storeTraveller'])->name('api.customer.travellers.store');
    Route::put('/customer/travellers/{id}', [CustomerProfileController::class, 'updateTraveller'])->name('api.customer.travellers.update');
    Route::delete('/customer/travellers/{id}', [CustomerProfileController::class, 'destroyTraveller'])->name('api.customer.travellers.destroy');
});

/*
|--------------------------------------------------------------------------
| Driver Bidding Marketplace
|--------------------------------------------------------------------------
| Drivers arrive from a WhatsApp link. Reading the masked auction is public so
| the page can say what the trip is before asking anybody to sign in; placing a
| bid requires an authenticated, verified driver. The payload from
| GET /api/bidding/{token} is built from the auction row only — no customer
| name, contact, addresses or fare.
*/

Route::get('/bid/{token}', [BiddingPageController::class, 'show'])
    ->name('bidding.page');

Route::prefix('api')->group(function () {
    Route::get('/bidding/{token}', [BiddingController::class, 'show'])
        ->name('api.bidding.show');
    Route::post('/webhooks/razorpay', [RazorpayWebhookController::class, 'handle'])
        ->name('api.webhooks.razorpay');
});

Route::prefix('api')->middleware(['auth', 'role:driver,admin'])->group(function () {
    Route::post('/bidding/{token}/bids', [BiddingController::class, 'placeBid'])
        ->name('api.bidding.bids.store');
    Route::get('/bidding/{token}/mine', [BiddingController::class, 'mine'])
        ->name('api.bidding.mine');
});

/*
|--------------------------------------------------------------------------
| Driver Console (driver + admin)
|--------------------------------------------------------------------------
*/

Route::prefix('api')->middleware(['auth', 'role:driver,admin'])->group(function () {
    // Live auctions for the driver portal: masked, open auctions only.
    Route::get('/driver/auctions', [BiddingController::class, 'activeAuctions'])->name('api.driver.auctions');

    Route::get('/bids', [DriverBiddingController::class, 'getActiveBids'])->name('api.bids.active');
    Route::post('/bids/counter', [DriverBiddingController::class, 'counterOffer'])->name('api.bids.counter');
    Route::post('/bids/submit', [DriverBiddingController::class, 'submitDriverBid'])->name('api.bids.submit');

    Route::get('/driver/trips', [DriverBiddingController::class, 'myTrips'])->name('api.driver.trips.index');
    Route::get('/driver/trips/{id}/invoice', [DriverBiddingController::class, 'tripInvoice'])->name('api.driver.trips.invoice');
    Route::get('/driver/payment-history', [DriverBiddingController::class, 'paymentHistory'])->name('api.driver.paymentHistory');
    Route::post('/driver/trips/{id}/verify-otp', [DriverBiddingController::class, 'verifyStartOtp'])->name('api.driver.trips.verifyOtp');
    Route::post('/driver/trips/{id}/complete', [DriverBiddingController::class, 'completeTrip'])->name('api.driver.trips.complete');
    Route::post('/driver/wallet/withdraw', [DriverBiddingController::class, 'withdrawPayout'])->name('api.driver.wallet.withdraw');
    Route::post('/driver/wallet/due-settlement', [DriverBiddingController::class, 'submitDueSettlement'])->name('api.driver.wallet.dueSettlement');
    Route::post('/driver/wallet/due-settlement/{id}/verify-gateway', [DriverBiddingController::class, 'verifyDueSettlementGateway'])->name('api.driver.wallet.dueSettlement.verifyGateway');
    Route::get('/driver/profile', [DriverBiddingController::class, 'getProfile'])->name('api.driver.profile.get');
    Route::post('/driver/profile', [DriverBiddingController::class, 'updateProfile'])->name('api.driver.profile.update');
    Route::post('/driver/profile/upload-image', [DriverBiddingController::class, 'uploadProfileImage'])->name('api.driver.profile.uploadImage');
    Route::post('/driver/profile/payout-details', [DriverBiddingController::class, 'updatePayoutDetails'])->name('api.driver.profile.payoutDetails');
    Route::post('/driver/toggle-online', [DriverBiddingController::class, 'toggleOnlineStatus'])->name('api.driver.toggleOnline');

    Route::post('/driver/vehicles', [VehicleAdminController::class, 'driverStore'])->name('api.driver.vehicles.store');
    Route::post('/driver/vehicles/upload-photo', [VehicleAdminController::class, 'uploadDriverPhoto'])->name('api.driver.vehicles.uploadPhoto');
    Route::post('/driver/vehicles/{id}/photos', [VehicleAdminController::class, 'updateDriverPhotos'])->name('api.driver.vehicles.updatePhotos');
});

/*
|--------------------------------------------------------------------------
| Admin Operations (admin only)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'role:admin'])->group(function () {
    Route::get('/admin/bookings/{id}', [BookingAdminController::class, 'editPage'])->name('admin.bookings.edit');
    Route::get('/admin/drivers/{id}', [UserAdminController::class, 'manageDriverPage'])->name('admin.drivers.manage');
});

Route::prefix('api')->middleware(['auth', 'role:admin'])->group(function () {
    // Booking Management
    Route::get('/admin/bookings', [BookingAdminController::class, 'index'])->name('api.admin.bookings.index');
    Route::post('/admin/bookings', [BookingAdminController::class, 'store'])->name('api.admin.bookings.store');
    Route::get('/admin/bookings/{id}', [BookingAdminController::class, 'show'])->name('api.admin.bookings.show');
    Route::put('/admin/bookings/{id}', [BookingAdminController::class, 'update'])->name('api.admin.bookings.update');
    Route::post('/admin/bookings/{id}/modifications/{modId}/review', [BookingAdminController::class, 'reviewModification'])->name('api.admin.bookings.modifications.review');
    Route::post('/admin/bookings/{id}/allot-driver', [BookingAdminController::class, 'allotDriver'])->name('api.admin.bookings.allotDriver');
    Route::post('/admin/bookings/{id}/verify-payment', [BookingAdminController::class, 'verifyPayment'])->name('api.admin.bookings.verifyPayment');
    Route::post('/admin/bookings/{id}/resend-email', [BookingAdminController::class, 'resendEmail'])->name('api.admin.bookings.resendEmail');
    Route::get('/admin/bookings/{id}/invoice', [BookingAdminController::class, 'invoice'])->name('api.admin.bookings.invoice');

    // Abandoned Carts & Checkout Drop-off Logs
    Route::get('/admin/abandoned-carts', [AbandonedCartAdminController::class, 'index'])->name('api.admin.abandonedCarts.index');
    Route::get('/admin/abandoned-carts/{id}', [AbandonedCartAdminController::class, 'show'])->name('api.admin.abandonedCarts.show');
    Route::put('/admin/abandoned-carts/{id}', [AbandonedCartAdminController::class, 'update'])->name('api.admin.abandonedCarts.update');
    Route::post('/admin/abandoned-carts/{id}/send-recovery-email', [AbandonedCartAdminController::class, 'sendRecoveryEmail'])->name('api.admin.abandonedCarts.sendEmail');
    Route::post('/admin/abandoned-carts/{id}/convert', [AbandonedCartAdminController::class, 'convertToBooking'])->name('api.admin.abandonedCarts.convert');
    Route::delete('/admin/abandoned-carts/{id}', [AbandonedCartAdminController::class, 'destroy'])->name('api.admin.abandonedCarts.destroy');
    Route::delete('/admin/abandoned-carts', [AbandonedCartAdminController::class, 'clear'])->name('api.admin.abandonedCarts.clear');

    // Users & Drivers Directory
    Route::get('/admin/users', [UserAdminController::class, 'index'])->name('api.admin.users.index');
    Route::post('/admin/users', [UserAdminController::class, 'store'])->name('api.admin.users.store');
    Route::get('/admin/users/{id}', [UserAdminController::class, 'show'])->name('api.admin.users.show');
    Route::get('/admin/bookings/{id}/customer-profile', [UserAdminController::class, 'customerProfileByBooking'])->name('api.admin.bookings.customerProfile');
    Route::get('/admin/drivers/search', [UserAdminController::class, 'searchDrivers'])->name('api.admin.drivers.search');
    Route::get('/admin/drivers/{id}/profile', [UserAdminController::class, 'driverProfile'])->name('api.admin.drivers.profile');
    Route::put('/admin/drivers/{id}', [UserAdminController::class, 'updateDriver'])->name('api.admin.drivers.update');
    Route::post('/admin/drivers/{id}/vehicles', [VehicleAdminController::class, 'adminStoreForDriver'])->name('api.admin.drivers.vehicles.store');
    Route::put('/admin/users/{id}', [UserAdminController::class, 'update'])->name('api.admin.users.update');
    Route::patch('/admin/users/{id}/role', [UserAdminController::class, 'updateRole'])->name('api.admin.users.updateRole');
    Route::patch('/admin/users/bulk-role', [UserAdminController::class, 'bulkUpdateRole'])->name('api.admin.users.bulkUpdateRole');
    Route::delete('/admin/users/{id}', [UserAdminController::class, 'destroy'])->name('api.admin.users.destroy');

    // Dynamic Form & Additional Price Fields Builder
    Route::get('/admin/dynamic-fields', [DynamicFormController::class, 'index'])->name('api.admin.fields.index');
    Route::post('/admin/dynamic-fields', [DynamicFormController::class, 'store'])->name('api.admin.fields.store');
    Route::put('/admin/dynamic-fields/{id}', [DynamicFormController::class, 'update'])->name('api.admin.fields.update');
    Route::post('/admin/dynamic-fields/{id}/toggle', [DynamicFormController::class, 'toggleStatus'])->name('api.admin.fields.toggle');
    Route::delete('/admin/dynamic-fields/{id}', [DynamicFormController::class, 'destroy'])->name('api.admin.fields.destroy');

    // Per-Booking-Type Bulk Rates (One-Way, Round-Trip, Local, Airport Pickup, Airport Drop)
    Route::get('/admin/booking-type-rates', [BookingTypeRateAdminController::class, 'index'])->name('api.admin.bookingTypeRates.index');
    Route::post('/admin/booking-type-rates/bulk', [BookingTypeRateAdminController::class, 'bulkUpdate'])->name('api.admin.bookingTypeRates.bulk');

    // Workflow Stages
    Route::get('/admin/workflows', [WorkflowConfigController::class, 'index'])->name('api.admin.workflows.index');
    Route::put('/admin/workflows/{id}', [WorkflowConfigController::class, 'update'])->name('api.admin.workflows.update');

    // Outstation Cab Routes
    Route::get('/admin/cab-routes', [CabRouteAdminController::class, 'index'])->name('api.admin.cabRoutes.index');
    Route::post('/admin/cab-routes/calculate-distance', [CabRouteAdminController::class, 'calculateDistance'])->name('api.admin.cabRoutes.calculateDistance');
    Route::post('/admin/cab-routes/preview-fares', [CabRouteAdminController::class, 'previewFares'])->name('api.admin.cabRoutes.previewFares');
    Route::post('/admin/cab-routes', [CabRouteAdminController::class, 'store'])->name('api.admin.cabRoutes.store');
    Route::post('/admin/cab-routes/bulk-adjust', [CabRouteAdminController::class, 'bulkAdjust'])->name('api.admin.cabRoutes.bulkAdjust');
    Route::get('/admin/cab-routes/{id}', [CabRouteAdminController::class, 'show'])->name('api.admin.cabRoutes.show');
    Route::put('/admin/cab-routes/{id}', [CabRouteAdminController::class, 'update'])->name('api.admin.cabRoutes.update');
    Route::post('/admin/cab-routes/{id}/toggle', [CabRouteAdminController::class, 'toggleStatus'])->name('api.admin.cabRoutes.toggle');
    Route::delete('/admin/cab-routes/{id}', [CabRouteAdminController::class, 'destroy'])->name('api.admin.cabRoutes.destroy');

    // Local Rental Packages
    Route::get('/admin/local-packages', [LocalPackageAdminController::class, 'index'])->name('api.admin.localPackages.index');
    Route::post('/admin/local-packages', [LocalPackageAdminController::class, 'store'])->name('api.admin.localPackages.store');
    Route::post('/admin/local-packages/bulk-rates', [LocalPackageAdminController::class, 'bulkUpdateRates'])->name('api.admin.localPackages.bulkRates');
    Route::get('/admin/local-packages/{id}', [LocalPackageAdminController::class, 'show'])->name('api.admin.localPackages.show');
    Route::put('/admin/local-packages/{id}', [LocalPackageAdminController::class, 'update'])->name('api.admin.localPackages.update');
    Route::post('/admin/local-packages/{id}/toggle', [LocalPackageAdminController::class, 'toggleStatus'])->name('api.admin.localPackages.toggle');
    Route::delete('/admin/local-packages/{id}', [LocalPackageAdminController::class, 'destroy'])->name('api.admin.localPackages.destroy');

    // Airport Transit Hubs
    Route::get('/admin/airport-hubs', [AirportHubAdminController::class, 'index'])->name('api.admin.airportHubs.index');
    Route::post('/admin/airport-hubs', [AirportHubAdminController::class, 'store'])->name('api.admin.airportHubs.store');
    Route::get('/admin/airport-hubs/{id}', [AirportHubAdminController::class, 'show'])->name('api.admin.airportHubs.show');
    Route::put('/admin/airport-hubs/{id}', [AirportHubAdminController::class, 'update'])->name('api.admin.airportHubs.update');
    Route::post('/admin/airport-hubs/{id}/toggle', [AirportHubAdminController::class, 'toggleStatus'])->name('api.admin.airportHubs.toggle');
    Route::delete('/admin/airport-hubs/{id}', [AirportHubAdminController::class, 'destroy'])->name('api.admin.airportHubs.destroy');

    // Car Types & Fleet Categories
    Route::get('/admin/car-types', [CarTypeAdminController::class, 'index'])->name('api.admin.carTypes.index');
    Route::post('/admin/car-types', [CarTypeAdminController::class, 'store'])->name('api.admin.carTypes.store');
    Route::post('/admin/car-types/upload-image', [CarTypeAdminController::class, 'uploadImage'])->name('api.admin.carTypes.uploadImage');
    Route::post('/admin/car-types/bulk-rates', [CarTypeAdminController::class, 'bulkUpdateRates'])->name('api.admin.carTypes.bulkRates');
    Route::get('/admin/car-types/{id}', [CarTypeAdminController::class, 'show'])->name('api.admin.carTypes.show');
    Route::put('/admin/car-types/{id}', [CarTypeAdminController::class, 'update'])->name('api.admin.carTypes.update');
    Route::post('/admin/car-types/{id}/toggle', [CarTypeAdminController::class, 'toggleStatus'])->name('api.admin.carTypes.toggle');
    Route::delete('/admin/car-types/{id}', [CarTypeAdminController::class, 'destroy'])->name('api.admin.carTypes.destroy');

    // Service Locations & Discovered Out-of-Region City Approvals
    Route::get('/admin/locations', [LocationAdminController::class, 'index'])->name('api.admin.locations.index');
    Route::post('/admin/locations', [LocationAdminController::class, 'store'])->name('api.admin.locations.store');
    Route::get('/admin/locations/{id}', [LocationAdminController::class, 'show'])->name('api.admin.locations.show');
    Route::put('/admin/locations/{id}', [LocationAdminController::class, 'update'])->name('api.admin.locations.update');
    Route::post('/admin/locations/{id}/toggle', [LocationAdminController::class, 'toggleStatus'])->name('api.admin.locations.toggle');
    Route::delete('/admin/locations/{id}', [LocationAdminController::class, 'destroy'])->name('api.admin.locations.destroy');
    Route::get('/admin/discovered-locations', [LocationAdminController::class, 'discovered'])->name('api.admin.discoveredLocations.index');
    Route::post('/admin/discovered-locations/{id}/approve', [LocationAdminController::class, 'approveDiscovered'])->name('api.admin.discoveredLocations.approve');
    Route::post('/admin/discovered-locations/{id}/dismiss', [LocationAdminController::class, 'dismissDiscovered'])->name('api.admin.discoveredLocations.dismiss');
    Route::delete('/admin/discovered-locations/{id}', [LocationAdminController::class, 'dismissDiscovered'])->name('api.admin.discoveredLocations.destroy');
    Route::get('/admin/location-search-requests', [LocationAdminController::class, 'searchRequests'])->name('api.admin.locationSearchRequests.index');
    Route::post('/admin/location-search-requests/{id}/resolve', [LocationAdminController::class, 'resolveSearchRequest'])->name('api.admin.locationSearchRequests.resolve');
    Route::post('/admin/location-search-requests/{id}/dismiss', [LocationAdminController::class, 'dismissSearchRequest'])->name('api.admin.locationSearchRequests.dismiss');

    // Berth Routes
    Route::get('/admin/berth-routes', [BerthRouteAdminController::class, 'index'])->name('api.admin.berthRoutes.index');
    Route::post('/admin/berth-routes', [BerthRouteAdminController::class, 'store'])->name('api.admin.berthRoutes.store');
    Route::get('/admin/berth-routes/{id}', [BerthRouteAdminController::class, 'show'])->name('api.admin.berthRoutes.show');
    Route::put('/admin/berth-routes/{id}', [BerthRouteAdminController::class, 'update'])->name('api.admin.berthRoutes.update');
    Route::post('/admin/berth-routes/{id}/toggle', [BerthRouteAdminController::class, 'toggleStatus'])->name('api.admin.berthRoutes.toggle');
    Route::delete('/admin/berth-routes/{id}', [BerthRouteAdminController::class, 'destroy'])->name('api.admin.berthRoutes.destroy');

    // Seat Layouts & Vehicle Berths
    Route::get('/admin/berths', [SeatLayoutAdminController::class, 'index'])->name('api.admin.berths.index');
    Route::post('/admin/berths', [SeatLayoutAdminController::class, 'store'])->name('api.admin.berths.store');
    Route::get('/admin/berths/{id}', [SeatLayoutAdminController::class, 'show'])->name('api.admin.berths.show');
    Route::put('/admin/berths/{id}', [SeatLayoutAdminController::class, 'update'])->name('api.admin.berths.update');
    Route::delete('/admin/berths/{id}', [SeatLayoutAdminController::class, 'destroy'])->name('api.admin.berths.destroy');

    // Fleet Approvals
    Route::get('/admin/vehicles', [VehicleAdminController::class, 'index'])->name('api.admin.vehicles.index');
    Route::get('/admin/vehicles/{id}', [VehicleAdminController::class, 'show'])->name('api.admin.vehicles.show');
    Route::put('/admin/vehicles/{id}', [VehicleAdminController::class, 'update'])->name('api.admin.vehicles.update');
    Route::post('/admin/vehicles/{id}/approve', [VehicleAdminController::class, 'approve'])->name('api.admin.vehicles.approve');
    Route::post('/admin/vehicles/{id}/reject', [VehicleAdminController::class, 'reject'])->name('api.admin.vehicles.reject');
    Route::delete('/admin/vehicles/{id}', [VehicleAdminController::class, 'destroy'])->name('api.admin.vehicles.destroy');

    // Platform Settings & Legal URLs
    Route::get('/admin/settings', [PlatformSettingAdminController::class, 'getSettings'])->name('api.admin.settings.get');
    Route::post('/admin/settings/policy-urls', [PlatformSettingAdminController::class, 'updatePolicyUrls'])->name('api.admin.settings.updatePolicyUrls');
    Route::post('/admin/settings/toggle-feature', [PlatformSettingAdminController::class, 'toggleFeature'])->name('api.admin.settings.toggleFeature');
    Route::post('/admin/settings/booking-type-car-types', [PlatformSettingAdminController::class, 'updateBookingTypeCarTypes'])->name('api.admin.settings.bookingTypeCarTypes');
    Route::post('/admin/settings/booking-type-terms', [PlatformSettingAdminController::class, 'updateBookingTypeTerms'])->name('api.admin.settings.bookingTypeTerms');
    Route::post('/admin/settings/pricing-conditions', [PlatformSettingAdminController::class, 'updatePricingConditions'])->name('api.admin.settings.pricingConditions');
    Route::post('/admin/settings/bidding', [PlatformSettingAdminController::class, 'updateBiddingSettings'])->name('api.admin.settings.bidding');
    Route::post('/admin/settings/payment-options', [PlatformSettingAdminController::class, 'updatePaymentSettings'])->name('api.admin.settings.paymentOptions');
    Route::post('/admin/settings/upi-qr', [PlatformSettingAdminController::class, 'uploadUpiQr'])->name('api.admin.settings.upiQr');
    Route::post('/admin/settings/invoice-template', [PlatformSettingAdminController::class, 'updateInvoiceSettings'])->name('api.admin.settings.invoiceTemplate');
    Route::post('/admin/settings/invoice-asset', [PlatformSettingAdminController::class, 'uploadInvoiceAsset'])->name('api.admin.settings.invoiceAsset');
    Route::post('/admin/settings/legal-pages', [PlatformSettingAdminController::class, 'updateLegalPages'])->name('api.admin.settings.legalPages');
    Route::post('/admin/settings/clerk-auth', [PlatformSettingAdminController::class, 'updateClerkAuth'])->name('api.admin.settings.clerkAuth');
    Route::post('/admin/settings/email', [PlatformSettingAdminController::class, 'updateEmailSettings'])->name('api.admin.settings.email');
    Route::post('/admin/settings/referrals', [PlatformSettingAdminController::class, 'updateReferralSettings'])->name('api.admin.settings.referrals');
    Route::post('/admin/settings/email/test', [PlatformSettingAdminController::class, 'sendTestEmail'])->name('api.admin.settings.emailTest');
    Route::get('/admin/settings/email/logs', [PlatformSettingAdminController::class, 'emailLogs'])->name('api.admin.settings.emailLogs');
    Route::post('/admin/settings/email/logs/{id}/resend', [PlatformSettingAdminController::class, 'resendEmailLog'])->name('api.admin.settings.emailLogsResend');
    Route::delete('/admin/settings/email/logs', [PlatformSettingAdminController::class, 'clearEmailLogs'])->name('api.admin.settings.emailLogsClear');
    Route::post('/admin/settings/maps', [PlatformSettingAdminController::class, 'updateMapSettings'])->name('api.admin.settings.maps');
    Route::post('/admin/settings/maps/keys', [PlatformSettingAdminController::class, 'addMapProviderKeys'])->name('api.admin.settings.mapKeysAdd');
    Route::post('/admin/settings/maps/keys/{provider}/{keyId}/toggle', [PlatformSettingAdminController::class, 'toggleMapProviderKey'])->name('api.admin.settings.mapKeysToggle');
    Route::post('/admin/settings/maps/keys/{provider}/{keyId}/reset', [PlatformSettingAdminController::class, 'resetMapProviderKeyCooldown'])->name('api.admin.settings.mapKeysReset');
    Route::delete('/admin/settings/maps/keys/{provider}/{keyId}', [PlatformSettingAdminController::class, 'deleteMapProviderKey'])->name('api.admin.settings.mapKeysDelete');
    Route::post('/admin/settings/maps/test', [PlatformSettingAdminController::class, 'testMapProvider'])->name('api.admin.settings.mapsTest');
    Route::get('/admin/settings/maps/logs', [PlatformSettingAdminController::class, 'mapApiLogs'])->name('api.admin.settings.mapLogs');
    Route::delete('/admin/settings/maps/logs', [PlatformSettingAdminController::class, 'clearMapApiLogs'])->name('api.admin.settings.mapLogsClear');
    Route::post('/admin/settings/promo-cards', [PlatformSettingAdminController::class, 'updatePromoCards'])->name('api.admin.settings.promoCards');
    Route::post('/admin/settings/promo-cards/upload-image', [PlatformSettingAdminController::class, 'uploadPromoCardImage'])->name('api.admin.settings.promoCardImage');
    Route::post('/admin/users/{id}/verify-email', [UserAdminController::class, 'toggleEmailVerification'])->name('api.admin.users.verifyEmail');

    // Driver Bidding Marketplace
    Route::get('/admin/biddings', [BiddingAdminController::class, 'index'])->name('api.admin.biddings.index');
    Route::get('/admin/payout-requests', [DriverPayoutAdminController::class, 'index'])->name('api.admin.payoutRequests.index');
    Route::post('/admin/payout-requests/{id}/process', [DriverPayoutAdminController::class, 'process'])->name('api.admin.payoutRequests.process');
    Route::get('/admin/due-settlements', [DriverDueSettlementAdminController::class, 'index'])->name('api.admin.dueSettlements.index');
    Route::post('/admin/due-settlements/{id}/process', [DriverDueSettlementAdminController::class, 'process'])->name('api.admin.dueSettlements.process');
    Route::post('/admin/bookings/{bookingId}/bidding', [BiddingAdminController::class, 'store'])->name('api.admin.bidding.store');
    Route::post('/admin/bookings/{bookingId}/bidding/share', [BiddingAdminController::class, 'share'])->name('api.admin.bidding.share');
    Route::get('/admin/biddings/{id}', [BiddingAdminController::class, 'show'])->name('api.admin.biddings.show');
    Route::post('/admin/biddings/{id}/close', [BiddingAdminController::class, 'close'])->name('api.admin.biddings.close');
    Route::post('/admin/biddings/{id}/award', [BiddingAdminController::class, 'award'])->name('api.admin.biddings.award');
    Route::post('/admin/biddings/{id}/cancel', [BiddingAdminController::class, 'cancel'])->name('api.admin.biddings.cancel');

    // Promotional Coupons
    Route::get('/admin/coupons', [CouponAdminController::class, 'index'])->name('api.admin.coupons.index');
    Route::post('/admin/coupons', [CouponAdminController::class, 'store'])->name('api.admin.coupons.store');
    Route::get('/admin/coupons/{id}', [CouponAdminController::class, 'show'])->name('api.admin.coupons.show');
    Route::put('/admin/coupons/{id}', [CouponAdminController::class, 'update'])->name('api.admin.coupons.update');
    Route::post('/admin/coupons/{id}/toggle', [CouponAdminController::class, 'toggleStatus'])->name('api.admin.coupons.toggle');
    Route::delete('/admin/coupons/{id}', [CouponAdminController::class, 'destroy'])->name('api.admin.coupons.destroy');
});

/*
|--------------------------------------------------------------------------
| Public Policy & Legal Documents
|--------------------------------------------------------------------------
*/

Route::get('/privacy-policy', function () {
    $legal = PlatformSetting::legalSettings();

    return view('legal', [
        'pageTitle' => 'Privacy Policy',
        'contentTitle' => $legal['privacy_policy_title'],
        'updatedAt' => $legal['privacy_policy_updated_at'],
        'body' => $legal['privacy_policy_body'],
        'contactHelpline' => $legal['legal_contact_helpline'],
        'contactEmail' => $legal['legal_contact_email'],
    ]);
})->name('privacy.policy');

Route::get('/terms-conditions', function () {
    $legal = PlatformSetting::legalSettings();

    return view('legal', [
        'pageTitle' => 'Terms & Conditions (T&Cs)',
        'contentTitle' => $legal['terms_conditions_title'],
        'updatedAt' => $legal['terms_conditions_updated_at'],
        'body' => $legal['terms_conditions_body'],
        'contactHelpline' => $legal['legal_contact_helpline'],
        'contactEmail' => $legal['legal_contact_email'],
    ]);
})->name('terms.conditions');

Route::get('/about-us', function () {
    $legal = PlatformSetting::legalSettings();

    return view('legal', [
        'pageTitle' => 'About Us',
        'contentTitle' => $legal['about_us_title'] ?? 'About IntercityWheels',
        'updatedAt' => $legal['about_us_updated_at'] ?? 'November 2026',
        'body' => $legal['about_us_body'] ?? '',
        'contactHelpline' => $legal['legal_contact_helpline'],
        'contactEmail' => $legal['legal_contact_email'],
    ]);
})->name('about.us');
