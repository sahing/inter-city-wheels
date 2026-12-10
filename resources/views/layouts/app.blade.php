<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'Intercity Wheels') }} | Connecting Cities, Anytime</title>
    <meta name="description" content="Laravel-powered premium intercity cab bookings, luxury sleeper bus berths, and real-time driver bidding marketplace across India.">

    <!-- PWA Meta Tags -->
    <link rel="manifest" href="{{ asset('manifest.json') }}">
    <meta name="theme-color" content="#d49b4c">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Intercity Wheels">
    <link rel="apple-touch-icon" href="{{ asset('icons/apple-touch-icon.png') }}">
    <link rel="icon" type="image/png" sizes="192x192" href="{{ asset('icons/icon-192x192.png') }}">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('icons/icon-96x96.png') }}">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="application-name" content="Intercity Wheels">
    <meta name="msapplication-TileColor" content="#0b1120">
    <meta name="msapplication-TileImage" content="{{ asset('icons/icon-144x144.png') }}">

    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">

    <!-- Material Symbols Outlined -->
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" />

    <!-- Leaflet CSS for OpenStreetMap -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">

    <!-- Custom Styles -->
    <link rel="stylesheet" href="{{ asset('css/styles.css') }}?v={{ @filemtime(public_path('css/styles.css')) ?: 1 }}">
</head>
@php
    $userRole = Auth::check() ? Auth::user()->role : null;
    $isSchedulesEnabled = isset($isSchedulesEnabled) 
        ? $isSchedulesEnabled 
        : (\App\Models\PlatformSetting::get('enable_schedules_and_berths', '0') === '1');
    $requestedTab = (string) request()->query('tab', '');
    $bookedParam = trim((string) request()->query('booked', ''));
    $bookingParam = trim((string) request()->query('booking', ''));
    $editParam = trim((string) request()->query('edit', ''));
    $hasValidBookedParam = $bookedParam !== '' && preg_match('/^ICW-[A-Z0-9-]{3,24}$/i', $bookedParam) === 1;
    $hasValidBookingParam = $bookingParam !== '' && preg_match('/^ICW-[A-Z0-9-]{3,24}$/i', $bookingParam) === 1;
    $hasValidEditParam = $editParam !== '' && preg_match('/^ICW-[A-Z0-9-]{3,24}$/i', $editParam) === 1;

    $allowedTabsForRole = match($userRole) {
        'admin' => ['admin', 'cabs', 'schedules', 'bidding'],
        'driver' => ['bidding', 'driver-trips', 'driver-wallet', 'driver-profile'],
        'customer' => $isSchedulesEnabled ? ['cabs', 'schedules', 'my-bookings', 'customer-profile'] : ['cabs', 'my-bookings', 'customer-profile'],
        default => $isSchedulesEnabled ? ['cabs', 'schedules', 'my-bookings'] : ['cabs', 'my-bookings'],
    };

    $defaultTab = match($userRole) {
        'admin' => 'admin',
        'driver' => 'bidding',
        default => 'cabs'
    };

    if (in_array($requestedTab, $allowedTabsForRole, true)) {
        $defaultTab = $requestedTab;
    } elseif ($hasValidEditParam && in_array('cabs', $allowedTabsForRole, true)) {
        $defaultTab = 'cabs';
    } elseif (($hasValidBookedParam || $hasValidBookingParam) && in_array('my-bookings', $allowedTabsForRole, true)) {
        $defaultTab = 'my-bookings';
    }

    $bodyClasses = [];
    if ($defaultTab === 'admin') {
        $bodyClasses[] = 'role-admin-mode';
        $bodyClasses[] = 'admin-active-view';
    } elseif ($userRole === 'driver') {
        $bodyClasses[] = 'role-driver-mode';
    }
    if (in_array($defaultTab, ['bidding', 'driver-trips', 'driver-wallet', 'driver-profile'], true)) {
        $bodyClasses[] = 'driver-active-view';
    }
    if (! config('demo.enabled')) {
        $bodyClasses[] = 'no-demo';
    }
@endphp
<body class="{{ implode(' ', $bodyClasses) }}">

    <script>
        // Auth state for client-side gates (e.g. booking confirmation).
        window.INTERCITY_AUTH = {
            authenticated: @json(Auth::check()),
            role: @json(Auth::check() ? Auth::user()->role : null),
            userId: @json(Auth::id()),
        };

        // Demo affordances (one-tap login, simulated providers) are off in
        // production. See config/demo.php / INTERCITY_DEMO_MODE.
        window.INTERCITY_CONFIG = { demo: @json((bool) config('demo.enabled')) };
    </script>

    @unless(config('demo.enabled'))
        <style>
            /* Production: remove every demonstration-only affordance from the UI. */
            body.no-demo [onclick*="quickDemoLogin"],
            body.no-demo [onclick*="quickFillDemo"],
            body.no-demo [onclick*="selectAltDemoProfile"],
            body.no-demo #alternate-auth-modal,
            body.no-demo #demo-accounts-row,
            body.no-demo .demo-only { display: none !important; }
        </style>
    @endunless

    <!-- Top Announcement Bar -->
    @php
        $topSupportSettings = $platformSettings ?? \App\Models\PlatformSetting::allAdminSettings();
        $topSupportPhone = trim((string) ($topSupportSettings['legal_contact_helpline'] ?? $topSupportSettings['invoice_support_phone'] ?? '700 3434 088')) ?: '700 3434 088';
        $topSupportTel = 'tel:' . (preg_replace('/[^0-9+]/', '', $topSupportPhone) ?: '7003434088');
        $topSupportEmail = trim((string) ($topSupportSettings['legal_contact_email'] ?? 'support@intercitywheels.com')) ?: 'support@intercitywheels.com';
    @endphp
    <div class="top-notice-bar">
        <div class="notice-container">
            <div class="notice-left">
                <span class="notice-tag">Intercity Wheels Pvt. Ltd.</span>
                <span class="notice-message">
                    <span class="material-symbols-outlined" aria-hidden="true">bolt</span>
                    <span>Verified Outstation Cabs, Luxury Sleeper Berths available</span>
                </span>
            </div>
            <div class="notice-right">
                <a href="{{ $topSupportTel }}" class="notice-contact notice-contact-helpline">
                    <span class="material-symbols-outlined" aria-hidden="true">support_agent</span>
                    <span>24/7 Helpline: {{ $topSupportPhone }}</span>
                </a>
                <a href="mailto:{{ $topSupportEmail }}" class="notice-contact notice-contact-support">
                    <span class="material-symbols-outlined" aria-hidden="true">mail</span>
                    <span>Support</span>
                </a>
                <button type="button" class="notice-contact notice-contact-sos" onclick="showToast('Emergency SOS dispatch ready for active rides. Helpline: {{ $topSupportPhone }}', 'warning')">
                    <span class="material-symbols-outlined" aria-hidden="true">shield</span>
                    <span>SOS Safety</span>
                </button>
            </div>
        </div>
    </div>

    <!-- Main Luxury Brand Header -->
    <header class="main-header">
        <div class="header-container{{ Auth::guest() ? ' header-container-guest' : '' }}">
            <!-- Brand Logo & Tagline -->
            <a href="{{ url('/') }}" class="brand-link" style="cursor:pointer; text-decoration:none;">
                <img src="{{ asset('assets/logo.jpg') }}" alt="Intercity Wheels Logo" class="brand-logo-img">
                <div class="brand-fallback-title">
                    <span class="brand-name">INTERCITY WHEELS</span>
                    <span class="brand-tagline">Connecting Cities, Anytime</span>
                </div>
            </a>

            <!-- Desktop Navigation Tabs (Strictly Role Filtered) -->
            <nav class="main-nav" aria-label="Main Navigation">
                @if(!$userRole || $userRole === 'customer')
                    {{-- CUSTOMER / GUEST VIEW --}}
                    <button class="nav-tab-btn {{ $defaultTab === 'cabs' ? 'active' : '' }}" data-target="cabs">
                        <span class="material-symbols-outlined">directions_car</span>
                        <span>Outstation Cabs</span>
                    </button>
                    @if($isSchedulesEnabled)
                    <button class="nav-tab-btn {{ $defaultTab === 'schedules' ? 'active' : '' }}" data-target="schedules" id="nav-tab-btn-schedules">
                        <span class="material-symbols-outlined">directions_bus</span>
                        <span>Schedules & Berths</span>
                    </button>
                    @endif
                    {{-- Trips are reachable without signing in: guests get a sign-in /
                         track-a-booking panel instead of a history list. --}}
                    <button class="nav-tab-btn {{ $defaultTab === 'my-bookings' ? 'active' : '' }}" data-target="my-bookings">
                        <span class="material-symbols-outlined">confirmation_number</span>
                        <span>My Trips</span>
                        @if(count($customerBookings ?? []) > 0)
                            <span class="nav-tab-badge badge-primary">{{ count($customerBookings ?? []) }}</span>
                        @endif
                    </button>
                    @auth
                    <button class="nav-tab-btn {{ $defaultTab === 'customer-profile' ? 'active' : '' }}" data-target="customer-profile">
                        <span class="material-symbols-outlined">person</span>
                        <span>My Profile</span>
                    </button>
                    @endauth
                @elseif($userRole === 'driver')
                    {{-- DRIVER / CHAUFFEUR PARTNER VIEW --}}
                    <button class="nav-tab-btn {{ $defaultTab === 'bidding' ? 'active' : '' }}" data-target="bidding" aria-current="{{ $defaultTab === 'bidding' ? 'page' : 'false' }}">
                        <span class="material-symbols-outlined">local_offer</span>
                        <span>Live Bids & Auctions</span>
                    </button>
                    <button class="nav-tab-btn {{ $defaultTab === 'driver-trips' ? 'active' : '' }}" data-target="driver-trips" aria-current="{{ $defaultTab === 'driver-trips' ? 'page' : 'false' }}">
                        <span class="material-symbols-outlined">local_taxi</span>
                        <span>My Assigned Trips</span>
                        <span class="nav-tab-badge badge-success">{{ count($driverTrips ?? []) }}</span>
                    </button>
                    <button class="nav-tab-btn {{ $defaultTab === 'driver-wallet' ? 'active' : '' }}" data-target="driver-wallet" aria-current="{{ $defaultTab === 'driver-wallet' ? 'page' : 'false' }}">
                        <span class="material-symbols-outlined">account_balance_wallet</span>
                        <span>Driver Wallet</span>
                    </button>
                    <button class="nav-tab-btn {{ $defaultTab === 'driver-profile' ? 'active' : '' }}" data-target="driver-profile" aria-current="{{ $defaultTab === 'driver-profile' ? 'page' : 'false' }}">
                        <span class="material-symbols-outlined">badge</span>
                        <span>Driver Profile & Fleet</span>
                    </button>
                @elseif($userRole === 'admin')
                    {{-- ADMIN VIEW --}}
                    <button class="nav-tab-btn {{ $defaultTab === 'admin' ? 'active' : '' }}" data-target="admin">
                        <span class="material-symbols-outlined">admin_panel_settings</span>
                        <span>Admin Panel</span>
                    </button>
                    <button class="nav-tab-btn {{ $defaultTab === 'cabs' ? 'active' : '' }}" data-target="cabs" title="Customer View: Cabs">
                        <span class="material-symbols-outlined">directions_car</span>
                        <span>Cabs (Preview)</span>
                    </button>
                    <button class="nav-tab-btn {{ $defaultTab === 'schedules' ? 'active' : '' }}" data-target="schedules" title="Customer View: Schedules">
                        <span class="material-symbols-outlined">directions_bus</span>
                        <span>Berths (Preview)</span>
                        <span id="admin-preview-berths-badge" class="badge {{ $isSchedulesEnabled ? 'badge-success' : 'badge-gold' }}" style="font-size:9px; padding:1px 5px; margin-left:4px;">
                            {{ $isSchedulesEnabled ? 'LIVE' : 'OFF' }}
                        </span>
                    </button>
                    <button class="nav-tab-btn {{ $defaultTab === 'bidding' ? 'active' : '' }}" data-target="bidding" title="Driver View: Auctions">
                        <span class="material-symbols-outlined">local_offer</span>
                        <span>Driver Console (Preview)</span>
                    </button>
                @endif
            </nav>

            <!-- Header Right Actions: Role-Based Auth & Admin -->
            <div class="header-actions">
                @auth
                    <div class="app-notif-menu" id="app-notif-menu">
                        <button type="button" class="app-notif-btn" id="app-notif-btn" onclick="toggleAppNotifications()" aria-label="Notifications" title="Notifications">
                            <span class="material-symbols-outlined">notifications</span>
                            <span class="app-notif-badge" id="app-notif-badge" style="display:none;">0</span>
                        </button>
                        <div class="app-notif-dropdown" id="app-notif-dropdown" style="display:none;">
                            <div class="app-notif-header">
                                <span class="app-notif-title">Notifications</span>
                                <button type="button" class="app-notif-mark-all" onclick="markAllNotificationsRead()">Mark all read</button>
                            </div>
                            <div class="app-notif-list" id="app-notif-list">
                                <div class="app-notif-empty">Loading notifications...</div>
                            </div>
                            <a class="app-notif-view-all" href="{{ route('notifications.index') }}">View all notifications</a>
                        </div>
                    </div>

                    <div class="user-profile-menu" id="user-profile-menu">
                        <button type="button" class="user-profile-btn" id="user-profile-btn" onclick="toggleUserMenu()">
                            <span class="user-avatar-badge">@include('partials.avatar', ['avatar' => Auth::user()->avatar, 'fallback' => Auth::user()->role === 'admin' ? '🛡️' : (Auth::user()->role === 'driver' ? '👨🏽‍✈️' : '👤'), 'alt' => Auth::user()->name])</span>
                            <div class="user-meta-info">
                                <span class="user-meta-name">{{ Auth::user()->name }}</span>
                                <span class="user-meta-role role-{{ Auth::user()->role }}">{{ strtoupper(Auth::user()->role) }}</span>
                            </div>
                            <span class="material-symbols-outlined" style="font-size:16px; color:#94a3b8;">expand_more</span>
                        </button>
                        <div class="user-dropdown-shelf" id="user-dropdown-shelf" style="display:none;">
                            <div class="dropdown-user-header">
                                <div class="dropdown-user-name">{{ Auth::user()->name }}</div>
                                <div class="dropdown-user-email">{{ Auth::user()->email }}</div>
                                <div class="dropdown-role-indicator role-{{ Auth::user()->role }}">
                                    Logged In Role: <strong>{{ ucfirst(Auth::user()->role) }}</strong>
                                </div>
                            </div>
                            <div class="dropdown-divider"></div>
                            @if(Auth::user()->role === 'customer')
                                <div class="dropdown-section-title">Customer Menu</div>
                                <button type="button" class="dropdown-item-btn" onclick="switchTab('my-bookings'); toggleUserMenu();">
                                    <span class="material-symbols-outlined dropdown-item-icon" style="font-size:18px; color:var(--primary);">confirmation_number</span>
                                    <div class="dropdown-item-text">
                                        <span class="dropdown-item-title">My Trips & Tickets</span>
                                        <span class="dropdown-item-sub">Live passes, receipts & OTPs</span>
                                    </div>
                                </button>
                                <button type="button" class="dropdown-item-btn" onclick="switchTab('customer-profile'); toggleUserMenu();">
                                    <span class="material-symbols-outlined dropdown-item-icon" style="font-size:18px; color:#d49b4c;">person</span>
                                    <div class="dropdown-item-text">
                                        <span class="dropdown-item-title">My Profile &amp; Travellers</span>
                                        <span class="dropdown-item-sub">Phone number &amp; saved travellers</span>
                                    </div>
                                </button>
                                <button type="button" class="dropdown-item-btn" onclick="switchTab('cabs'); toggleUserMenu();">
                                    <span class="material-symbols-outlined dropdown-item-icon" style="font-size:18px; color:#2563eb;">directions_car</span>
                                    <div class="dropdown-item-text">
                                        <span class="dropdown-item-title">Book Outstation Cab</span>
                                        <span class="dropdown-item-sub">One-way, round trip & airport</span>
                                    </div>
                                </button>
                                @if($isSchedulesEnabled)
                                <button type="button" class="dropdown-item-btn" id="dropdown-item-schedules" onclick="switchTab('schedules'); toggleUserMenu();">
                                    <span class="material-symbols-outlined dropdown-item-icon" style="font-size:18px; color:#0d9488;">directions_bus</span>
                                    <div class="dropdown-item-text">
                                        <span class="dropdown-item-title">Luxury Sleeper Berths</span>
                                        <span class="dropdown-item-sub">Reserve AC sleeper coach</span>
                                    </div>
                                </button>
                                @endif
                            @elseif(Auth::user()->role === 'driver')
                                <div class="dropdown-section-title">Chauffeur Console</div>
                                <button type="button" class="dropdown-item-btn" onclick="switchTab('driver-trips'); toggleUserMenu();">
                                    <span class="material-symbols-outlined dropdown-item-icon" style="font-size:18px; color:#16a34a;">local_taxi</span>
                                    <div class="dropdown-item-text">
                                        <span class="dropdown-item-title">Assigned Trips</span>
                                        <span class="dropdown-item-sub">Active rides & route duty</span>
                                    </div>
                                </button>
                                <button type="button" class="dropdown-item-btn" onclick="switchTab('bidding'); toggleUserMenu();">
                                    <span class="material-symbols-outlined dropdown-item-icon" style="font-size:18px; color:var(--primary);">local_offer</span>
                                    <div class="dropdown-item-text">
                                        <span class="dropdown-item-title">Live Bids & Auctions</span>
                                        <span class="dropdown-item-sub">Bid on customer ride requests</span>
                                    </div>
                                </button>
                                <button type="button" class="dropdown-item-btn" onclick="switchTab('driver-wallet'); toggleUserMenu();">
                                    <span class="material-symbols-outlined dropdown-item-icon" style="font-size:18px; color:#0284c7;">account_balance_wallet</span>
                                    <div class="dropdown-item-text">
                                        <span class="dropdown-item-title">Chauffeur Wallet</span>
                                        <span class="dropdown-item-sub">Earnings & instant payout</span>
                                    </div>
                                </button>
                                <button type="button" class="dropdown-item-btn" onclick="switchTab('driver-profile'); toggleUserMenu();">
                                    <span class="material-symbols-outlined dropdown-item-icon" style="font-size:18px; color:#64748b;">badge</span>
                                    <div class="dropdown-item-text">
                                        <span class="dropdown-item-title">Driver Profile & Fleet</span>
                                        <span class="dropdown-item-sub">KYC, documents & vehicles</span>
                                    </div>
                                </button>
                            @elseif(Auth::user()->role === 'admin')
                                <div class="dropdown-section-title">Platform Administration</div>
                                <button type="button" class="dropdown-item-btn active-role" onclick="switchTab('admin'); toggleUserMenu();">
                                    <span class="material-symbols-outlined dropdown-item-icon" style="font-size:18px; color:#0284c7;">admin_panel_settings</span>
                                    <div class="dropdown-item-text">
                                        <span class="dropdown-item-title">AdminLTE 3 Portal</span>
                                        <span class="dropdown-item-sub">Fleet, dispatch & financial audit</span>
                                    </div>
                                </button>
                                @if(config('demo.enabled'))
                                <div class="dropdown-divider"></div>
                                <div class="dropdown-section-title">Role Perspective Preview</div>
                                <button type="button" class="dropdown-item-btn" onclick="quickDemoLogin('customer')">
                                    <span class="dropdown-item-icon">👤</span>
                                    <div class="dropdown-item-text">
                                        <span class="dropdown-item-title">Customer Preview</span>
                                        <span class="dropdown-item-sub">Book Cabs & Berths</span>
                                    </div>
                                </button>
                                <button type="button" class="dropdown-item-btn" onclick="quickDemoLogin('driver')">
                                    <span class="dropdown-item-icon">👨🏽‍✈️</span>
                                    <div class="dropdown-item-text">
                                        <span class="dropdown-item-title">Driver Preview</span>
                                        <span class="dropdown-item-sub">Live Bids, Trips & Wallet</span>
                                    </div>
                                </button>
                                @endif
                            @endif
                            <div class="dropdown-divider"></div>
                            <form id="logout-form" action="{{ route('logout') }}" method="POST" style="display:none;">
                                @csrf
                            </form>
                            <button type="button" class="dropdown-item-btn dropdown-logout-btn" onclick="performLogout()">
                                <span class="material-symbols-outlined" style="font-size:17px; color:#ef4444;">logout</span>
                                <span>Sign Out</span>
                            </button>
                        </div>
                    </div>

                    {{-- Admin Ops: Visible ONLY when authenticated as Admin --}}
                    @if($userRole === 'admin')
                        <button class="btn-outline-gold admin-highlight-active" onclick="handleAdminOpsClick()" title="Operations & Config Console">
                            <span class="material-symbols-outlined" style="font-size:17px;">admin_panel_settings</span>
                            <span>Admin Ops</span>
                        </button>
                    @endif
                @else
                    <!-- Minimal MVP Distraction-Free Sign In & Sign Up for Customers -->
                    <div class="header-auth-actions" style="display:flex; align-items:center; gap:8px;">
                        <button type="button" class="btn-auth-trigger header-auth-btn" onclick="openLoginModal('customer', 'signin')">
                            <span class="material-symbols-outlined">login</span>
                            <span>Sign In</span>
                        </button>
                        <button type="button" class="btn btn-sm btn-primary header-auth-btn" onclick="openLoginModal('customer', 'signup')">
                            <span class="material-symbols-outlined">person_add</span>
                            <span>Sign Up</span>
                        </button>
                    </div>
                @endauth
            </div>
        </div>
    </header>

    <!-- Main Content Yield -->
    @yield('content')

    <!-- ======================================================== -->
    <!-- MODAL: ROLE-BASED AUTHENTICATION (SIGN IN & SIGN UP)     -->
    <!-- ======================================================== -->
    <div class="modal-overlay" id="login-modal">
        <div class="modal-dialog auth-modal-dialog" style="max-width: 460px;">
            <div class="modal-header auth-modal-header">
                <div class="auth-header-brand">
                    <img src="{{ asset('assets/logo.jpg') }}" alt="Intercity Wheels" class="auth-logo-img">
                    <div>
                        <h3 class="modal-title" id="auth-modal-title" style="color:#ffffff;">Customer Sign In</h3>
                        <p class="auth-header-subtitle" id="auth-modal-subtitle">Sign in or create your passenger account</p>
                    </div>
                </div>
                <button type="button" class="modal-close-btn" style="color:#cbd5e1;" onclick="closeModal('login-modal')">×</button>
            </div>

            <div class="modal-body auth-modal-body">
                <!-- Top Mode Switcher: Sign In vs Sign Up -->
                <div class="auth-mode-nav" style="display:flex; background:#f1f5f9; border-radius:8px; padding:3px; margin-bottom:14px; gap:4px;">
                    <button type="button" class="auth-mode-btn active" id="tab-btn-signin" onclick="switchAuthMode('signin')" style="flex:1; padding:8px 12px; border:none; border-radius:6px; font-weight:700; font-size:12.5px; cursor:pointer; background:#ffffff; color:#0f172a; box-shadow:0 1px 3px rgba(0,0,0,0.08); display:flex; align-items:center; justify-content:center; gap:6px;">
                        <span class="material-symbols-outlined" style="font-size:16px;">login</span>
                        <span>Sign In</span>
                    </button>
                    <button type="button" class="auth-mode-btn" id="tab-btn-signup" onclick="switchAuthMode('signup')" style="flex:1; padding:8px 12px; border:none; border-radius:6px; font-weight:700; font-size:12.5px; cursor:pointer; background:transparent; color:#64748b; display:flex; align-items:center; justify-content:center; gap:6px;">
                        <span class="material-symbols-outlined" style="font-size:16px;">person_add</span>
                        <span>Sign Up</span>
                    </button>
                </div>

                <!-- ================= SECTION 1: SIGN IN (CUSTOMER ONLY) ================= -->
                @php
                    $clerkUiEnabled = (\App\Models\PlatformSetting::safeGet('clerk_login_enabled', '0') ?? '0') === '1';
                @endphp
                <div id="auth-signin-container">

                    <!-- PRIMARY SIGN IN: FIREBASE ID & GOOGLE -->
                    <div class="alternate-auth-section" id="alternate-auth-signin" style="margin-top:0; margin-bottom:10px;">
                        <div class="alternate-auth-buttons">
                            <button type="button" class="btn-alternate-auth btn-firebase-google" id="btn-auth-firebase-google" onclick="handleAlternateLogin('firebase')" title="Sign in with Google" style="padding:9px 12px; font-weight:700;">
                                <svg width="18" height="18" viewBox="0 0 24 24" style="flex-shrink:0;">
                                    <path fill="#4285F4" d="M23.745 12.27c0-.7-.06-1.4-.19-2.07H12v4.51h6.6c-.29 1.52-1.14 2.8-2.4 3.66v3.05h3.88c2.27-2.09 3.66-5.17 3.66-9.15z"/>
                                    <path fill="#34A853" d="M12 24c3.24 0 5.95-1.08 7.93-2.91l-3.88-3.05c-1.08.72-2.45 1.16-4.05 1.16-3.12 0-5.77-2.1-6.72-4.93H1.25v3.15C3.26 21.36 7.33 24 12 24z"/>
                                    <path fill="#FBBC05" d="M5.28 14.27c-.25-.72-.38-1.49-.38-2.27s.13-1.55.38-2.27V6.58H1.25C.45 8.18 0 9.98 0 12s.45 3.82 1.25 5.42l4.03-3.15z"/>
                                    <path fill="#EA4335" d="M12 4.75c1.77 0 3.35.61 4.6 1.8l3.42-3.42C17.95 1.19 15.24 0 12 0 7.33 0 3.26 2.64 1.25 6.58l4.03 3.15c.95-2.83 3.6-4.98 6.72-4.98z"/>
                                </svg>
                                <span>Google</span>
                            </button>
                            @if($clerkUiEnabled)
                            <button type="button" class="btn-alternate-auth btn-clerk-auth" id="btn-auth-clerk" onclick="handleAlternateLogin('clerk')" title="Sign in with Clerk" style="padding:9px 12px; font-weight:700;">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" style="flex-shrink:0;">
                                    <rect width="24" height="24" rx="4" fill="#6C47FF"/>
                                    <path d="M12 6.5C8.96 6.5 6.5 8.96 6.5 12C6.5 15.04 8.96 17.5 12 17.5C13.88 17.5 15.54 16.55 16.52 15.11L14.73 13.91C14.15 14.87 13.15 15.5 12 15.5C10.07 15.5 8.5 13.93 8.5 12C8.5 10.07 10.07 8.5 12 8.5C13.15 8.5 14.15 9.13 14.73 10.09L16.52 8.89C15.54 7.45 13.88 6.5 12 6.5Z" fill="white"/>
                                </svg>
                                <span>Clerk Auth</span>
                            </button>
                            @endif
                        </div>
                        <div class="auth-divider" style="margin:12px 0 10px;">
                            <span>or sign in with email</span>
                        </div>
                    </div>

                    <!-- Retired OTP Toggle (Kept hidden in DOM for backward-compatibility) -->
                    <div class="signin-method-toggle" style="display:none;">
                        <button type="button" class="method-toggle-btn" id="method-btn-otp" onclick="switchSignInMethod('otp')">
                            <span class="material-symbols-outlined">smartphone</span>
                            <span>Mobile OTP Login</span>
                        </button>
                        <button type="button" class="method-toggle-btn active" id="method-btn-password" onclick="switchSignInMethod('password')">
                            <span class="material-symbols-outlined">key</span>
                            <span>Email & Password</span>
                        </button>
                    </div>

                    <!-- Retired OTP Form (Kept hidden in DOM) -->
                    <div id="signin-view-otp" style="display:none;">
                        <form id="otp-request-form" onsubmit="handleSendOtp(event)">
                            <div class="form-group" style="margin-bottom:12px;">
                                <label class="form-label" for="login-otp-phone">Enter Mobile Number</label>
                                <div style="display:flex; align-items:stretch; gap:6px;">
                                    <span style="display:flex; align-items:center; background:#f1f5f9; border:1px solid #cbd5e1; border-radius:6px; padding:0 10px; font-size:13px; font-weight:700; color:#334155;">🇮🇳 +91</span>
                                    <input type="tel" id="login-otp-phone" class="form-control" placeholder="10-digit mobile number" maxlength="10" required pattern="[0-9]{10}" style="font-weight:700; font-size:14px; letter-spacing:0.5px;" value="9876543210">
                                </div>
                                <span style="font-size:11px; color:#64748b; margin-top:3px; display:block;">Instant OTP authentication via Fast2SMS SMS Gateway.</span>
                            </div>
                            <button type="submit" id="btn-send-otp" class="btn btn-primary btn-block">
                                <span id="btn-send-otp-text">Send Verification OTP</span>
                            </button>
                        </form>
                        <form id="otp-verify-form" onsubmit="handleVerifyOtp(event)" style="display:none;">
                            <div id="otp-live-preview-box">
                                <strong id="otp-display-number">1234</strong>
                            </div>
                            <input type="text" id="login-otp-input">
                            <button type="submit" id="btn-verify-otp">Verify & Sign In</button>
                        </form>
                    </div>

                    <!-- ACTIVE CREDENTIALS SIGN IN: EMAIL & PASSWORD -->
                    <div id="signin-view-password" style="display:block;">
                        <form id="role-login-form" action="{{ route('login') }}" method="POST" onsubmit="handleFormLogin(event)">
                            @csrf
                            <input type="hidden" name="role" id="login-role-input" value="customer">

                            <div class="form-group" style="margin-bottom:10px;">
                                <label class="form-label" for="login-email" style="font-size:12px; margin-bottom:4px;">Account Email</label>
                                <div class="input-with-icon">
                                    <span class="material-symbols-outlined">mail</span>
                                    <input type="email" name="email" id="login-email" class="form-control" autocomplete="email" placeholder="user@intercitywheels.com" required value="{{ config('demo.enabled') ? 'customer@intercitywheels.com' : '' }}">
                                </div>
                            </div>

                            <div class="form-group" style="margin-bottom:10px;">
                                <label class="form-label" for="login-password" style="font-size:12px; margin-bottom:4px;">Password</label>
                                <div class="input-with-icon">
                                    <span class="material-symbols-outlined">lock</span>
                                    <input type="password" name="password" id="login-password" class="form-control" autocomplete="current-password" placeholder="••••••••" required value="{{ config('demo.enabled') ? 'password123' : '' }}">
                                </div>
                            </div>

                            <div class="auth-form-options" style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; font-size:11.5px;">
                                <label style="display:flex; align-items:center; gap:6px; cursor:pointer; color:#475569;">
                                    <input type="checkbox" name="remember" id="login-remember" value="1" checked>
                                    <span>Remember session</span>
                                </label>
                                <span style="color:#0284c7; font-weight:600; cursor:pointer;" onclick="showToast('Password recovery token sent to your email.', 'info')">Forgot?</span>
                            </div>

                            <button type="submit" id="login-submit-btn" class="btn btn-primary btn-block" style="height:42px; font-size:13px; font-weight:700;">
                                <span class="material-symbols-outlined" style="font-size:17px;">lock_open</span>
                                <span id="login-submit-label">Sign In as Customer</span>
                            </button>
                        </form>
                    </div>

                    @if(config('demo.enabled'))
                    <!-- Quick 1-Click Demo Helper -->
                    <div id="demo-accounts-row" style="display:flex; align-items:center; justify-content:center; gap:6px; margin-top:10px; font-size:11px; color:#64748b;">
                        <span>Demo Account:</span>
                        <button type="button" class="btn btn-xs btn-outline" onclick="quickFillDemo('customer')" style="font-size:10px; padding:2px 7px; border-radius:10px; background:#ffffff;">Passenger</button>
                    </div>
                    @endif

                    <!-- Toggle to Sign Up -->
                    <div class="auth-switch-prompt" style="text-align:center; font-size:12px; color:#475569; margin-top:12px; padding-top:10px; border-top:1px dashed #e2e8f0;">
                        Don't have an account yet? 
                        <a href="javascript:void(0)" onclick="switchAuthMode('signup')" style="color:var(--primary); font-weight:700; text-decoration:none;">Create Account (Sign Up)</a>
                    </div>
                </div>

                <!-- ================= SECTION 2: SIGN UP (CUSTOMER ONLY) ================= -->
                <div id="auth-signup-container" style="display:none;">

                    <!-- Instant Alternate Registration at top -->
                    <div class="alternate-auth-section" id="alternate-auth-signup" style="margin-top:0; margin-bottom:10px;">
                        <div class="alternate-auth-buttons">
                            <button type="button" class="btn-alternate-auth btn-firebase-google" id="btn-signup-firebase-google" onclick="handleAlternateLogin('firebase')" title="Sign up with Google via Firebase" style="padding:9px 12px; font-weight:700;">
                                <svg width="18" height="18" viewBox="0 0 24 24" style="flex-shrink:0;">
                                    <path fill="#4285F4" d="M23.745 12.27c0-.7-.06-1.4-.19-2.07H12v4.51h6.6c-.29 1.52-1.14 2.8-2.4 3.66v3.05h3.88c2.27-2.09 3.66-5.17 3.66-9.15z"/>
                                    <path fill="#34A853" d="M12 24c3.24 0 5.95-1.08 7.93-2.91l-3.88-3.05c-1.08.72-2.45 1.16-4.05 1.16-3.12 0-5.77-2.1-6.72-4.93H1.25v3.15C3.26 21.36 7.33 24 12 24z"/>
                                    <path fill="#FBBC05" d="M5.28 14.27c-.25-.72-.38-1.49-.38-2.27s.13-1.55.38-2.27V6.58H1.25C.45 8.18 0 9.98 0 12s.45 3.82 1.25 5.42l4.03-3.15z"/>
                                    <path fill="#EA4335" d="M12 4.75c1.77 0 3.35.61 4.6 1.8l3.42-3.42C17.95 1.19 15.24 0 12 0 7.33 0 3.26 2.64 1.25 6.58l4.03 3.15c.95-2.83 3.6-4.98 6.72-4.98z"/>
                                </svg>
                                <span>Google</span>
                            </button>
                            @if($clerkUiEnabled)
                            <button type="button" class="btn-alternate-auth btn-clerk-auth" id="btn-signup-clerk" onclick="handleAlternateLogin('clerk')" title="Sign up with Clerk" style="padding:9px 12px; font-weight:700;">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" style="flex-shrink:0;">
                                    <rect width="24" height="24" rx="4" fill="#6C47FF"/>
                                    <path d="M12 6.5C8.96 6.5 6.5 8.96 6.5 12C6.5 15.04 8.96 17.5 12 17.5C13.88 17.5 15.54 16.55 16.52 15.11L14.73 13.91C14.15 14.87 13.15 15.5 12 15.5C10.07 15.5 8.5 13.93 8.5 12C8.5 10.07 10.07 8.5 12 8.5C13.15 8.5 14.15 9.13 14.73 10.09L16.52 8.89C15.54 7.45 13.88 6.5 12 6.5Z" fill="white"/>
                                </svg>
                                <span>Clerk Auth</span>
                            </button>
                            @endif
                        </div>
                        <div class="auth-divider" style="margin:12px 0 10px;">
                            <span>or register with email</span>
                        </div>
                    </div>

                    <form id="auth-signup-form" onsubmit="handleFormRegister(event)">
                        <input type="hidden" id="signup-role-input" value="customer">

                        <div class="form-group" style="margin-bottom:10px;">
                            <label class="form-label" for="signup-name">Full Name *</label>
                            <div class="input-with-icon">
                                <span class="material-symbols-outlined">badge</span>
                                <input type="text" id="signup-name" class="form-control" autocomplete="name" placeholder="e.g. Rahul Sharma" required>
                            </div>
                        </div>

                        <div class="auth-signup-contact-grid" style="display:grid; grid-template-columns: 1fr 1fr; gap:10px; margin-bottom:10px;">
                            <div class="form-group" style="margin-bottom:0;">
                                <label class="form-label" for="signup-phone">Mobile Number *</label>
                                <div class="input-with-icon">
                                    <span class="material-symbols-outlined">call</span>
                                    <input type="tel" id="signup-phone" class="form-control" autocomplete="tel" placeholder="9876543210" maxlength="10" required pattern="[0-9]{10}">
                                </div>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label class="form-label" for="signup-email">Email Address *</label>
                                <div class="input-with-icon">
                                    <span class="material-symbols-outlined">mail</span>
                                    <input type="email" id="signup-email" class="form-control" autocomplete="email" placeholder="rahul@example.com" required>
                                </div>
                            </div>
                        </div>

                        <div class="form-group" style="margin-bottom:10px;">
                            <label class="form-label" for="signup-password">Choose Password *</label>
                            <div class="input-with-icon">
                                <span class="material-symbols-outlined">lock</span>
                                <input type="password" id="signup-password" class="form-control" autocomplete="new-password" placeholder="At least 6 characters" minlength="6" required>
                            </div>
                        </div>

                        <div class="form-group" style="margin-bottom:10px;">
                            <label class="form-label" for="signup-referral-code">Referral Code (Optional)</label>
                            <div class="input-with-icon">
                                <span class="material-symbols-outlined">card_giftcard</span>
                                <input type="text" id="signup-referral-code" class="form-control" placeholder="e.g. ICWREFXXXXXX" style="text-transform:uppercase;">
                            </div>
                        </div>

                        <button type="submit" id="signup-submit-btn" class="btn btn-primary btn-block" style="height:44px; font-size:13.5px; margin-top:4px;">
                            <span class="material-symbols-outlined" style="font-size:18px;">how_to_reg</span>
                            <span id="signup-submit-label">Create Customer Account</span>
                        </button>
                    </form>

                    <!-- Toggle to Sign In -->
                    <div class="auth-switch-prompt" style="text-align:center; font-size:12px; color:#475569; margin-top:14px; padding-top:12px; border-top:1px dashed #e2e8f0;">
                        Already registered? 
                        <a href="javascript:void(0)" onclick="switchAuthMode('signin')" style="color:var(--primary); font-weight:700; text-decoration:none;">Sign In to Your Account</a>
                    </div>
                </div>

                <div class="auth-portal-links" style="text-align:center; font-size:11px; color:#64748b; margin-top:10px;">
                    <a href="{{ route('driver.portal') }}" style="color:#475569; font-weight:600; text-decoration:none;">Driver Partner Portal</a>
                    &nbsp;&middot;&nbsp;
                    <a href="{{ route('admin.portal') }}" style="color:#475569; font-weight:600; text-decoration:none;">Admin Sign In</a>
                </div>

                <!-- Terms & Privacy Policy Legal Agreement Notice -->
                <div class="login-terms-notice" style="text-align:center; font-size:11px; color:#64748b; margin-top:12px; line-height:1.4;">
                    By proceeding, you agree to 
                    <a href="{{ $platformSettings['privacy_policy_url'] ?? '/privacy-policy' }}" id="login-link-privacy" target="_blank" style="color:var(--primary); font-weight:600; text-decoration:underline;">Privacy Policy</a> 
                    and 
                    <a href="{{ $platformSettings['terms_conditions_url'] ?? '/terms-conditions' }}" id="login-link-terms" target="_blank" style="color:var(--primary); font-weight:600; text-decoration:underline;">T&Cs</a>.
                </div>
            </div>
        </div>
    </div>

    <!-- ======================================================== -->
    <!-- MODAL: ALTERNATE AUTHENTICATION (FIREBASE / CLERK)       -->
    <!-- ======================================================== -->
    <!-- ======================================================== -->
    <!-- MODAL: BOOKING LOGIN GATE (required before payment)      -->
    <!-- ======================================================== -->
    <div class="modal-overlay" id="booking-login-gate-modal">
        <div class="modal-dialog" style="max-width: 420px;">
            <div class="modal-header">
                <h3 class="modal-title">Sign in before payment</h3>
                <button type="button" class="modal-close-btn" onclick="closeModal('booking-login-gate-modal')">×</button>
            </div>
            <div class="modal-body">
                <p style="font-size:12.5px; color:#475569; margin:0 0 14px;">
                    Your trip details are saved. Sign in to track your payment attempts, lock your fare, link the booking to your account and receive your ride OTP.
                </p>
                @if(config('demo.enabled'))
                <button type="button" class="btn btn-primary btn-block" onclick="oneTapBookingLogin()" style="height:44px; font-size:13.5px; margin-bottom:10px;">
                    <span class="material-symbols-outlined" style="font-size:18px;">bolt</span>
                    <span>Continue with one tap</span>
                </button>
                @endif
                <button type="button" class="btn btn-outline btn-block" onclick="closeModal('booking-login-gate-modal'); openLoginModal('customer','signin')" style="height:40px; font-size:12.5px; margin-bottom:8px;">
                    <span class="material-symbols-outlined" style="font-size:16px;">login</span>
                    <span>Sign in with mobile or email</span>
                </button>
                <button type="button" class="btn btn-outline btn-block" onclick="closeModal('booking-login-gate-modal'); openLoginModal('customer','signup')" style="height:40px; font-size:12.5px;">
                    <span class="material-symbols-outlined" style="font-size:16px;">person_add</span>
                    <span>New user? Create account &amp; continue</span>
                </button>
                <p style="font-size:11px; color:#94a3b8; text-align:center; margin:12px 0 0;">
                    Your checkout &amp; selected payment step will resume automatically once you are signed in.
                </p>
            </div>
        </div>
    </div>

    @if(config('demo.enabled'))
    <div class="modal-overlay" id="alternate-auth-modal">
        <div class="modal-dialog auth-modal-dialog" style="max-width: 440px;">
            <div class="modal-header auth-modal-header">
                <div class="auth-header-brand">
                    <span id="alt-modal-brand-icon" style="font-size:24px; display:flex; align-items:center;">🔥</span>
                    <div>
                        <h3 class="modal-title" id="alt-modal-title" style="color:#ffffff;">Alternate Sign In</h3>
                        <p class="auth-header-subtitle" id="alt-modal-subtitle">Firebase & Clerk Authentication Portal</p>
                    </div>
                </div>
                <button type="button" class="modal-close-btn" style="color:#cbd5e1;" onclick="closeModal('alternate-auth-modal')">×</button>
            </div>

            <div class="modal-body auth-modal-body">
                <!-- Status Notice -->
                <div id="alt-status-notice" style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:10px 12px; margin-bottom:14px; font-size:12px; color:#475569; display:flex; align-items:center; gap:8px;">
                    <span class="material-symbols-outlined" id="alt-status-icon" style="color:#0284c7; font-size:20px;">info</span>
                    <span id="alt-status-text">Authenticate instantly with your account credentials.</span>
                </div>

                <!-- Provider Badge & Selected Role Info -->
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px; background:#f1f5f9; padding:8px 12px; border-radius:6px; font-size:12px;">
                    <span style="color:#64748b; font-weight:600;">Provider: <strong id="alt-provider-name" style="color:#0f172a;">Firebase (Google)</strong></span>
                    <span style="color:#64748b; font-weight:600;">Target Role: <strong id="alt-role-name" style="color:var(--primary); text-transform:capitalize;">Customer</strong></span>
                </div>

                @if(config('demo.enabled'))
                <!-- 1-Click Fast Profiles -->
                <div style="margin-bottom:14px;">
                    <label class="form-label" style="font-size:11.5px; font-weight:700; color:#475569; margin-bottom:6px; display:block;">Quick Simulated Accounts</label>
                    <div style="display:grid; grid-template-columns: 1fr; gap:6px;">
                        <button type="button" class="btn btn-outline" onclick="selectAltDemoProfile('customer')" style="text-align:left; justify-content:flex-start; padding:8px 10px; font-size:12px; background:#ffffff; border-color:#cbd5e1; gap:8px;">
                            <span style="font-size:16px;">👤</span>
                            <div style="flex:1;">
                                <div style="font-weight:700; color:#0f172a;">Priya Sharma (Passenger)</div>
                                <div style="font-size:11px; color:#64748b;">priya.customer@gmail.com</div>
                            </div>
                            <span style="font-size:11px; color:#0284c7; font-weight:700;">Select &rarr;</span>
                        </button>
                        <button type="button" class="btn btn-outline" onclick="selectAltDemoProfile('driver')" style="text-align:left; justify-content:flex-start; padding:8px 10px; font-size:12px; background:#ffffff; border-color:#cbd5e1; gap:8px;">
                            <span style="font-size:16px;">👨🏽‍✈️</span>
                            <div style="flex:1;">
                                <div style="font-weight:700; color:#0f172a;">Rajesh Chauffeur (Driver)</div>
                                <div style="font-size:11px; color:#64748b;">rajesh.driver@gmail.com</div>
                            </div>
                            <span style="font-size:11px; color:#0284c7; font-weight:700;">Select &rarr;</span>
                        </button>
                    </div>
                </div>

                <!-- Divider -->
                <div class="auth-divider" style="margin:10px 0;">
                    <span>Or specify account credentials</span>
                </div>
                @endif

                <!-- Custom Account Input Form -->
                <form id="alt-auth-form" onsubmit="submitAlternateAuthForm(event)">
                    <input type="hidden" id="alt-input-provider" value="firebase">
                    <input type="hidden" id="alt-input-role" value="customer">

                    <div class="form-group" id="alt-group-firebase-id" style="margin-bottom:10px;">
                        <label class="form-label" for="alt-input-firebase-id" style="font-size:11.5px; display:flex; justify-content:space-between; align-items:center;">
                            <span>Firebase User ID (UID)</span>
                            <span style="font-weight:normal; color:#64748b; font-size:10.5px;">Auto-generated or custom</span>
                        </label>
                        <input type="text" id="alt-input-firebase-id" class="form-control" placeholder="e.g. fb_usr_9876543210" value="{{ config('demo.enabled') ? 'fb_usr_priya_sharma_9876' : '' }}" style="font-family:monospace; font-size:12px;">
                    </div>

                    <div class="form-group" style="margin-bottom:10px;">
                        <label class="form-label" for="alt-input-name" style="font-size:11.5px;">Full Name</label>
                        <input type="text" id="alt-input-name" class="form-control" placeholder="Your full name" value="{{ config('demo.enabled') ? 'Priya Sharma' : '' }}" required>
                    </div>

                    <div class="form-group" style="margin-bottom:12px;">
                        <label class="form-label" for="alt-input-email" style="font-size:11.5px;">Email Address</label>
                        <input type="email" id="alt-input-email" class="form-control" placeholder="name@domain.com" value="{{ config('demo.enabled') ? 'priya.customer@gmail.com' : '' }}" required>
                    </div>

                    <div class="form-group" style="margin-bottom:12px;">
                        <label class="form-label" for="alt-input-password" style="font-size:11.5px; display:flex; justify-content:space-between; align-items:center;">
                            <span>Offline Account Password</span>
                            <span style="font-weight:normal; color:#64748b; font-size:10.5px;">{{ config('demo.enabled') ? 'Default: password123' : 'Enter password' }}</span>
                        </label>
                        <input type="text" id="alt-input-password" class="form-control" placeholder="Set password" value="{{ config('demo.enabled') ? 'password123' : '' }}">
                    </div>

                    <button type="submit" id="alt-submit-btn" class="btn btn-primary btn-block" style="height:42px; font-size:13px;">
                        <span class="material-symbols-outlined" style="font-size:17px;">verified_user</span>
                        <span id="alt-submit-label">Sign In with Firebase</span>
                    </button>
                </form>

                <div id="alt-db-sync-notice" style="margin-top:10px; font-size:11.5px; color:#065f46; background:#ecfdf5; border:1px solid #a7f3d0; border-radius:6px; padding:8px 10px; line-height:1.4; display:flex; align-items:center; gap:6px;">
                    <span class="material-symbols-outlined" style="font-size:17px; color:#059669;">database</span>
                    <span><strong>Offline Database Sync:</strong> Saved in local database with credential access so you can sign in with any method.</span>
                </div>

                <div id="alt-env-tip" style="margin-top:12px; font-size:11px; color:#64748b; background:#f0f9ff; border:1px dashed #7dd3fc; border-radius:6px; padding:8px 10px; line-height:1.4;">
                    💡 <strong>Live SDK Setup:</strong> Add <code>FIREBASE_API_KEY</code> or <code>CLERK_PUBLISHABLE_KEY</code> in <code>.env</code> to trigger the live popup window automatically.
                </div>
            </div>
        </div>
    </div>
    @endif

    <!-- Toast Shelf -->
    <div class="toast-shelf" id="toast-shelf"></div>

    <!-- Global App State -->
    @php
        $jsUser = Auth::user() ? [
            'id' => Auth::user()->id,
            'name' => Auth::user()->name,
            'email' => Auth::user()->email,
            'email_verified' => Auth::user()->hasVerifiedEmail(),
            'role' => Auth::user()->role,
            'phone' => Auth::user()->phone,
            'avatar' => Auth::user()->avatar ?? '👤',
        ] : null;
        $jsLocations = isset($serviceLocations) 
            ? $serviceLocations 
            : \App\Models\ServiceLocation::orderBy('name')->get();
        $jsCabRoutes = isset($allCabRoutes) 
            ? $allCabRoutes 
            : \App\Models\RouteFare::where('is_active', true)->get();
        $jsCarTypes = isset($allCarTypes)
            ? $allCarTypes
            : \App\Models\CarType::orderBy('order_index')->get();
        $jsBookingTypeRates = isset($bookingTypeRates)
            ? $bookingTypeRates
            : (\Illuminate\Support\Facades\Schema::hasTable('booking_type_car_rates')
                ? \App\Models\BookingTypeCarRate::all()
                : collect());
        $jsDynamicFields = isset($allDynamicFields)
            ? $allDynamicFields
            : (\App\Models\DynamicFormField::with('routeFare')->orderBy('order_index')->get());
        $jsLocalPackages = isset($localPackages)
            ? $localPackages
            : \App\Models\LocalPackage::orderBy('duration_hours')->get();
        $jsAirportHubs = isset($airportHubs)
            ? $airportHubs
            : \App\Models\AirportHub::orderBy('city')->get();
        $alternateAuthConfig = app(\App\Services\AlternateAuthService::class)->getPublicConfig();
    @endphp
    <script>
        window.CURRENT_USER = {!! json_encode($jsUser) !!};
        window.INITIAL_SERVICE_LOCATIONS = {!! json_encode($jsLocations) !!};
        window.INITIAL_CAB_ROUTES = {!! json_encode($jsCabRoutes) !!};
        window.INITIAL_CAR_TYPES = {!! json_encode($jsCarTypes) !!};
        window.INITIAL_BOOKING_TYPE_RATES = {!! json_encode($jsBookingTypeRates) !!};
        window.INITIAL_DYNAMIC_FIELDS = {!! json_encode($jsDynamicFields) !!};
        window.INITIAL_LOCAL_PACKAGES = {!! json_encode($jsLocalPackages) !!};
        window.INITIAL_AIRPORT_HUBS = {!! json_encode($jsAirportHubs) !!};
        window.ALTERNATE_AUTH_CONFIG = {!! json_encode($alternateAuthConfig) !!};
        window.PLATFORM_SETTINGS = {!! json_encode($platformSettings ?? \App\Models\PlatformSetting::allAdminSettings()) !!};
        window.ICW_APP_TIMEZONE = @json((string) config('app.timezone', 'UTC'));
    </script>

    <!-- Leaflet JS -->
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
    <!-- Zero-dependency UPI QR Code Generator -->
    <script src="{{ asset('js/qrcode.js') }}?v={{ @filemtime(public_path('js/qrcode.js')) ?: 1 }}"></script>
    <!-- Application Logic -->
    <script src="{{ asset('js/app.js') }}?v={{ @filemtime(public_path('js/app.js')) ?: 1 }}"></script>

    <!-- PWA: Service Worker Registration & Install Prompt -->
    <script>
    (function() {
        // ─── Service Worker Registration ──────────────────────
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', function() {
                navigator.serviceWorker.register('/sw.js', { scope: '/' })
                    .then(function(reg) {
                        console.log('[PWA] Service Worker registered (scope: ' + reg.scope + ')');
                        // Check for updates periodically
                        setInterval(function() { reg.update(); }, 60 * 60 * 1000);
                    })
                    .catch(function(err) {
                        console.warn('[PWA] SW registration failed:', err);
                    });
            });
        }

        // ─── PWA Install Prompt ───────────────────────────────
        var deferredPrompt = null;

        window.addEventListener('beforeinstallprompt', function(e) {
            e.preventDefault();
            deferredPrompt = e;
            // Show install buttons across the page
            var installBtns = document.querySelectorAll('#footer-pwa-install-btn, #pwa-install-banner-btn');
            installBtns.forEach(function(btn) {
                btn.style.display = 'inline-flex';
            });
            // Show a subtle install banner on mobile if not dismissed before
            if (window.innerWidth < 768 && !sessionStorage.getItem('pwa-banner-dismissed')) {
                showPWAInstallBanner();
            }
        });

        window.installPWA = function() {
            if (!deferredPrompt) {
                var isInstalled = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
                if (typeof showToast === 'function') {
                    var message = isInstalled
                        ? 'Intercity Wheels is already installed on this device.'
                        : /iphone|ipad|ipod/i.test(navigator.userAgent)
                            ? 'To install, tap Share, then choose "Add to Home Screen".'
                            : 'To install, open your browser menu and choose "Install app" or "Add to Home screen".';
                    showToast(message, 'info');
                }
                return;
            }
            deferredPrompt.prompt();
            deferredPrompt.userChoice.then(function(result) {
                if (result.outcome === 'accepted') {
                    console.log('[PWA] User accepted install');
                    if (typeof showToast === 'function') {
                        showToast('🎉 Intercity Wheels added to your home screen!', 'success');
                    }
                }
                deferredPrompt = null;
                var installBtns = document.querySelectorAll('#footer-pwa-install-btn, #pwa-install-banner-btn');
                installBtns.forEach(function(btn) { btn.style.display = 'none'; });
                dismissPWABanner();
            });
        };

        window.addEventListener('appinstalled', function() {
            console.log('[PWA] App installed');
            deferredPrompt = null;
            var installBtns = document.querySelectorAll('#footer-pwa-install-btn, #pwa-install-banner-btn');
            installBtns.forEach(function(btn) { btn.style.display = 'none'; });
            dismissPWABanner();
        });

        // ─── Mobile Install Banner ────────────────────────────
        function showPWAInstallBanner() {
            if (document.getElementById('pwa-install-banner')) return;
            var banner = document.createElement('div');
            banner.id = 'pwa-install-banner';
            banner.style.cssText = 'position:fixed;bottom:70px;left:12px;right:12px;z-index:9999;background:linear-gradient(135deg,#0f172a 0%,#1e293b 100%);border:1px solid #d49b4c;border-radius:14px;padding:14px 16px;display:flex;align-items:center;gap:12px;box-shadow:0 8px 32px rgba(0,0,0,0.5);animation:slideUp 0.4s ease-out;';
            banner.innerHTML = ''
                + '<div style="flex-shrink:0;width:44px;height:44px;background:linear-gradient(135deg,#d49b4c,#b8860b);border-radius:10px;display:flex;align-items:center;justify-content:center;">'
                + '  <span class="material-symbols-outlined" style="font-size:24px;color:#0b1120;">install_mobile</span>'
                + '</div>'
                + '<div style="flex:1;min-width:0;">'
                + '  <div style="font-weight:700;font-size:13px;color:#fff;margin-bottom:2px;">Install Intercity Wheels</div>'
                + '  <div style="font-size:11px;color:#94a3b8;line-height:1.3;">Add to home screen for instant access &amp; offline support</div>'
                + '</div>'
                + '<button id="pwa-install-banner-btn" onclick="installPWA()" style="flex-shrink:0;background:linear-gradient(135deg,#d49b4c,#b8860b);color:#0b1120;border:none;border-radius:8px;padding:8px 16px;font-weight:800;font-size:12px;cursor:pointer;font-family:inherit;">Install</button>'
                + '<button onclick="dismissPWABanner()" style="flex-shrink:0;background:none;border:none;color:#64748b;font-size:20px;cursor:pointer;padding:4px;line-height:1;">&times;</button>';
            document.body.appendChild(banner);
        }

        window.dismissPWABanner = function() {
            var b = document.getElementById('pwa-install-banner');
            if (b) b.remove();
            sessionStorage.setItem('pwa-banner-dismissed', '1');
        };
    })();
    </script>
    <style>
        @keyframes slideUp {
            from { transform: translateY(100px); opacity: 0; }
            to   { transform: translateY(0); opacity: 1; }
        }
    </style>
</body>
</html>
