<!-- ======================================================== -->
<!-- UNIFORM MASTER DRIVER CONSOLE HEADER & SUBNAV           -->
<!-- ======================================================== -->
@php
    $drvIsOnline = (bool) ($driverProfile->is_online ?? true);
    $drvIsVerified = $driverProfile ? (bool) $driverProfile->is_verified : true;
    $drvRating = $driverProfile->rating ?? '4.90';
    $drvTripsCount = $driverProfile->trips_count ?? 840;
    $drvWalletBal = (float) ($driverProfile->wallet_balance ?? 14500);
    $drvSupportCfg = $platformSettings ?? \App\Models\PlatformSetting::allAdminSettings();
    $drvSupportPhone = trim((string) ($drvSupportCfg['legal_contact_helpline'] ?? $drvSupportCfg['invoice_support_phone'] ?? '700 3434 088')) ?: '700 3434 088';
    $drvSupportTel = 'tel:' . (preg_replace('/[^0-9+]/', '', $drvSupportPhone) ?: '7003434088');
    $drvSupportEmail = trim((string) ($drvSupportCfg['legal_contact_email'] ?? 'support@intercitywheels.com')) ?: 'support@intercitywheels.com';
@endphp
<div class="driver-master-banner animate-load stagger-1">
    <div class="driver-banner-left">
        <button type="button" class="driver-banner-avatar-wrap" onclick="openDriverEditProfileModal()" aria-label="Edit chauffeur avatar and profile" title="Click to Edit Profile">
            <span class="driver-banner-avatar driver-avatar-display">
                @include('partials.avatar', ['avatar' => $driverProfile->avatar ?? null, 'fallback' => '👨🏽‍✈️', 'alt' => $driverProfile->name ?? 'Driver'])
            </span>
            <span class="driver-avatar-status-dot {{ $drvIsOnline ? 'online' : 'offline' }} driver-duty-dot" aria-hidden="true"></span>
        </button>

        <div class="driver-banner-info">
            <div class="driver-banner-name-row">
                <span class="driver-banner-name driver-name-display">{{ $driverProfile->name ?? Auth::user()?->name ?? 'Driver' }}</span>
                <span class="admin-badge {{ $drvIsVerified ? 'badge-success' : 'badge-warning' }} driver-verified-pill">
                    {{ $drvIsVerified ? 'VERIFIED' : 'PENDING KYC' }}
                </span>
            </div>

            <div class="driver-banner-status-inline">
                <span class="driver-inline-rating">
                    <span class="driver-rating-star" aria-hidden="true">★</span>
                    <span>{{ $drvRating }}</span>
                    <span class="driver-inline-trips">({{ $drvTripsCount }})</span>
                </span>
                <button type="button" class="driver-duty-toggle-pill {{ $drvIsOnline ? 'online' : 'offline' }} driver-duty-pill-toggle" onclick="toggleDriverDutyStatus()" aria-pressed="{{ $drvIsOnline ? 'true' : 'false' }}" title="Click to toggle Online/Offline duty">
                    <span class="status-indicator-dot {{ $drvIsOnline ? 'bg-success' : 'bg-secondary' }} driver-duty-dot" aria-hidden="true"></span>
                    <span class="driver-duty-text">{{ $drvIsOnline ? 'Duty Online' : 'Off Duty' }}</span>
                </button>
            </div>

            <div class="driver-banner-meta">
                <span class="driver-vehicle-display">{{ $driverProfile->vehicle_model ?? 'Vehicle pending approval' }}</span>
                <span class="driver-meta-sep" aria-hidden="true">&bull;</span>
                <span class="driver-plate-code driver-plate-display">{{ $driverProfile->vehicle_plate ?? 'Not registered' }}</span>
            </div>
        </div>
    </div>

    <div class="driver-banner-right">
        <div class="driver-banner-primary-bar">
            <button type="button" class="driver-banner-metric" onclick="switchTab('driver-wallet')" aria-label="Open Wallet and Payouts">
                <span class="driver-banner-metric-label">Wallet</span>
                <span class="driver-banner-metric-val driver-header-wallet-bal">₹{{ number_format($drvWalletBal) }}</span>
            </button>
            <button type="button" class="btn btn-sm btn-primary driver-banner-action-btn driver-add-car-btn" onclick="openDriverListVehicleModal()" aria-label="Register Car">
                <span class="material-symbols-outlined" aria-hidden="true" style="font-size:16px;">add_circle</span>
                <span>Add Car</span>
            </button>
        </div>

        <div class="driver-banner-utility-grid">
            <a href="{{ $drvSupportTel }}" class="btn btn-sm btn-outline driver-banner-action-btn driver-util-light" aria-label="Call Driver Support" title="Call 24/7 Driver Support: {{ $drvSupportPhone }}">
                <span class="material-symbols-outlined" aria-hidden="true" style="font-size:15px;">support_agent</span>
                <span>Support</span>
            </a>
            <a href="mailto:{{ $drvSupportEmail }}" class="btn btn-sm btn-outline driver-banner-action-btn driver-util-light" aria-label="Email Driver Support" title="Email Support: {{ $drvSupportEmail }}">
                <span class="material-symbols-outlined" aria-hidden="true" style="font-size:15px;">mail</span>
                <span>Help Desk</span>
            </a>
            <button type="button" class="btn btn-sm btn-outline-gold driver-banner-action-btn driver-util-edit" onclick="openDriverEditProfileModal()" aria-label="Edit Profile">
                <span class="material-symbols-outlined" aria-hidden="true" style="font-size:15px;">edit_square</span>
                <span>Edit</span>
            </button>
        </div>
    </div>
</div>

<!-- Standardized Uniform Sub-Navigation Pills (Scrollable on Mobile) -->
<nav class="driver-subnav-bar" aria-label="Driver Console Sections">
    <button type="button" class="driver-subnav-btn {{ ($activeDriverTab ?? '') === 'bidding' ? 'active' : '' }}" aria-current="{{ ($activeDriverTab ?? '') === 'bidding' ? 'page' : 'false' }}" onclick="switchTab('bidding')">
        <span class="material-symbols-outlined" aria-hidden="true" style="font-size:16px;">local_offer</span>
        <span>Live Bids & Auctions</span>
    </button>
    <button type="button" class="driver-subnav-btn {{ ($activeDriverTab ?? '') === 'driver-trips' ? 'active' : '' }}" aria-current="{{ ($activeDriverTab ?? '') === 'driver-trips' ? 'page' : 'false' }}" onclick="switchTab('driver-trips')">
        <span class="material-symbols-outlined" aria-hidden="true" style="font-size:16px;">local_taxi</span>
        <span>My Assigned Trips</span>
        <span class="nav-tab-badge badge-success">{{ count($driverTrips ?? []) }}</span>
    </button>
    <button type="button" class="driver-subnav-btn {{ ($activeDriverTab ?? '') === 'driver-wallet' ? 'active' : '' }}" aria-current="{{ ($activeDriverTab ?? '') === 'driver-wallet' ? 'page' : 'false' }}" onclick="switchTab('driver-wallet')">
        <span class="material-symbols-outlined" aria-hidden="true" style="font-size:16px;">account_balance_wallet</span>
        <span>Wallet & Payouts</span>
    </button>
    <button type="button" class="driver-subnav-btn {{ ($activeDriverTab ?? '') === 'driver-profile' ? 'active' : '' }}" aria-current="{{ ($activeDriverTab ?? '') === 'driver-profile' ? 'page' : 'false' }}" onclick="switchTab('driver-profile')">
        <span class="material-symbols-outlined" aria-hidden="true" style="font-size:16px;">person</span>
        <span>Chauffeur Profile & Fleet</span>
        <span class="nav-tab-badge badge-primary">{{ count($driverMyVehicles ?? []) }}</span>
    </button>
</nav>


