@extends('layouts.app')

@section('content')
@php
    $userRole = Auth::check() ? Auth::user()->role : null;
    $ps = $platformSettings ?? \App\Models\PlatformSetting::allAdminSettings();
    $isSchedulesOn = ($ps['enable_schedules_and_berths'] ?? '0') === '1';
    $requestedTab = (string) request()->query('tab', '');
    $bookedParam = trim((string) request()->query('booked', ''));
    $bookingParam = trim((string) request()->query('booking', ''));
    $hasValidBookedParam = $bookedParam !== '' && preg_match('/^ICW-[A-Z0-9-]{3,24}$/i', $bookedParam) === 1;
    $hasValidBookingParam = $bookingParam !== '' && preg_match('/^ICW-[A-Z0-9-]{3,24}$/i', $bookingParam) === 1;

    // Search query prefill support (?pickup=...&drop=...&type=...)
    $rawQueryPickup = trim((string) request()->query('pickup', request()->query('from', '')));
    $rawQueryDrop = trim((string) request()->query('drop', request()->query('to', '')));
    $rawQueryType = trim((string) request()->query('type', request()->query('trip_type', '')));
    $formatQueryPlace = static fn (string $v): string => $v === '' ? '' : ($v === strtolower($v) ? ucwords($v) : $v);
    $queryPickup = $formatQueryPlace(mb_substr($rawQueryPickup, 0, 120));
    $queryDrop = $formatQueryPlace(mb_substr($rawQueryDrop, 0, 120));
    $hasCabSearchQuery = ($queryPickup !== '' || $queryDrop !== '' || $rawQueryType !== '');

    $lowerQueryType = strtolower($rawQueryType);
    $initialRentalType = 'oneway';
    if ($lowerQueryType !== '') {
        if (str_contains($lowerQueryType, 'round')) {
            $initialRentalType = 'roundtrip';
        } elseif (str_contains($lowerQueryType, 'local') || str_contains($lowerQueryType, 'city ride') || str_contains($lowerQueryType, 'hourly')) {
            $initialRentalType = 'local';
        } elseif (str_contains($lowerQueryType, 'intercity') || str_contains($lowerQueryType, 'outstation') || str_contains($lowerQueryType, 'one')) {
            $initialRentalType = 'oneway';
        } elseif (str_contains($lowerQueryType, 'airport') || preg_match('/\bstation\b/i', $lowerQueryType) === 1 || str_contains($lowerQueryType, 'transfer')) {
            $initialRentalType = 'airport';
        }
    }

    $allowedTabsForRole = match($userRole) {
        'admin' => ['admin', 'cabs', 'schedules', 'bidding'],
        'driver' => ['bidding', 'driver-trips', 'driver-wallet', 'driver-profile'],
        'customer' => $isSchedulesOn ? ['cabs', 'schedules', 'my-bookings', 'customer-profile'] : ['cabs', 'my-bookings', 'customer-profile'],
        default => $isSchedulesOn ? ['cabs', 'schedules', 'my-bookings'] : ['cabs', 'my-bookings'],
    };
    $defaultTab = match($userRole) {
        'admin' => 'admin',
        'driver' => 'bidding',
        default => 'cabs'
    };
    if (in_array($requestedTab, $allowedTabsForRole, true)) {
        $defaultTab = $requestedTab;
    } elseif (($hasValidBookedParam || $hasValidBookingParam) && in_array('my-bookings', $allowedTabsForRole, true)) {
        $defaultTab = 'my-bookings';
    } elseif ($hasCabSearchQuery && in_array('cabs', $allowedTabsForRole, true)) {
        $defaultTab = 'cabs';
    }

    // Resolve Airport / Station Transfer prefill values
    $airportDirection = 'pickup';
    $initialAirportName = 'Netaji Subhash Chandra Bose Intl (CCU), Kolkata';
    $initialAirportAddress = '';
    if ($initialRentalType === 'airport' && ($queryPickup !== '' || $queryDrop !== '')) {
        $matchHubLabel = static function (string $q) use ($airportHubs): ?string {
            if ($q === '') {
                return null;
            }
            $needle = strtolower(trim(explode(',', $q)[0]));
            foreach ($airportHubs as $hub) {
                if (! ($hub->is_active ?? true)) {
                    continue;
                }
                if (
                    strtolower((string) $hub->city) === $needle
                    || strtoupper((string) $hub->iata_code) === strtoupper($needle)
                    || str_contains(strtolower((string) $hub->airport_name), $needle)
                ) {
                    return "{$hub->airport_name} ({$hub->iata_code}), {$hub->city}";
                }
            }
            return null;
        };
        $looksLikeTerminal = static fn (string $q): bool => preg_match('/\b(airport|station|terminal|junction|railway|jn|ccu|del|bom|blr|maa|hyd)\b/i', $q) === 1;

        $pickupHubMatch = $matchHubLabel($queryPickup);
        $dropHubMatch = $matchHubLabel($queryDrop);

        if ($queryPickup !== '' && $queryDrop !== '') {
            if ($looksLikeTerminal($queryPickup) || ($pickupHubMatch && ! $dropHubMatch && ! $looksLikeTerminal($queryDrop))) {
                $airportDirection = 'pickup';
                $initialAirportName = $pickupHubMatch ?: $queryPickup;
                $initialAirportAddress = $queryDrop;
            } else {
                $airportDirection = 'drop';
                $initialAirportName = $dropHubMatch ?: $queryDrop;
                $initialAirportAddress = $queryPickup;
            }
        } elseif ($queryPickup !== '') {
            if ($looksLikeTerminal($queryPickup) || $pickupHubMatch) {
                $airportDirection = 'pickup';
                $initialAirportName = $pickupHubMatch ?: $queryPickup;
                $initialAirportAddress = '';
            } else {
                $airportDirection = 'drop';
                $initialAirportAddress = $queryPickup;
            }
        } elseif ($queryDrop !== '') {
            $airportDirection = 'drop';
            $initialAirportName = $dropHubMatch ?: $queryDrop;
            $initialAirportAddress = '';
        }
    }

    $initialFromCity = $queryPickup !== '' ? $queryPickup : '';
    $initialToCity = $queryDrop !== '' ? $queryDrop : '';
    $initialLocalCity = $queryPickup !== '' ? $queryPickup : ($queryDrop !== '' ? $queryDrop : '');
    $petRate = (float) ($ps['addon_pet_friendly_rate'] ?? 350);
    $nightRate = (float) ($ps['addon_night_allowance_rate'] ?? 400);
    $luggageRate = (float) ($ps['addon_luggage_carrier_rate'] ?? 200);
    $nightStartRaw = $ps['night_stay_start_hour'] ?? '23:00';
    $nightEndRaw = $ps['night_stay_end_hour'] ?? '06:00';
    $nightWindowLabel = date('g:i A', strtotime($nightStartRaw)) . ' – ' . date('g:i A', strtotime($nightEndRaw));
    $rtMinKm = (int) ($ps['roundtrip_min_km_per_day'] ?? 250);
    $driverAllowanceRate = (float) ($ps['driver_day_allowance'] ?? 0);
    $freeWaitMins = (int) ($ps['free_waiting_minutes'] ?? 45);
    $waitHrRate = (float) ($ps['waiting_charge_per_hour'] ?? 150);
    $freeCancelHrs = (int) ($ps['free_cancellation_hours'] ?? 1);
    $otherCondText = $ps['other_booking_conditions'] ?? '';
@endphp
<main id="app-viewport" class="app-viewport" style="width:100%; max-width:100%; margin:0; padding:0;">

        <!-- ======================================================== -->
        <!-- TAB 1: OUTSTATION CABS (REDESIGNED LUXURY CAR RENTAL)    -->
        <!-- ======================================================== -->
        <section id="tab-cabs" class="tab-pane {{ $defaultTab === 'cabs' ? 'active' : '' }}" style="width:100%; max-width:100%; margin:0; padding:0;">
            <!-- Autocomplete Suggestions Datalist -->
            <datalist id="cities-datalist">
                @foreach($serviceLocations as $loc)
                    @if($loc->is_active)
                        <option value="{{ $loc->name }}, {{ $loc->state }}">{{ $loc->name }}</option>
                        <option value="{{ $loc->name }}">{{ $loc->state }}</option>
                    @endif
                @endforeach
            </datalist>

            <!-- ======================================================== -->
            <!-- 1. HOMEPAGE HERO SECTION                                 -->
            <!-- ======================================================== -->
            <div class="rental-hero-container">
                <!-- Main Bold Uppercase Heading -->
                <h1 class="rental-hero-title">SERVICES ACROSS 2000+ CITIES</h1>
                <p class="rental-hero-subtitle">India's Trusted Car Rental & Outstation Travel Partner.</p>

                <!-- Centered White Booking Panel -->
                <div class="rental-booking-card" id="cab-step-1">
                    <!-- Booking Type Tabs at Top Center -->
                    <div class="rental-tabs-wrapper">
                        <div class="rental-type-tabs">
                            <button type="button" class="rental-type-tab {{ $initialRentalType === 'oneway' ? 'active' : '' }}" data-type="oneway" onclick="switchRentalTab('oneway')">ONE WAY</button>
                            <button type="button" class="rental-type-tab {{ $initialRentalType === 'roundtrip' ? 'active' : '' }}" data-type="roundtrip" onclick="switchRentalTab('roundtrip')">ROUND TRIP</button>
                            <button type="button" class="rental-type-tab {{ $initialRentalType === 'local' ? 'active' : '' }}" data-type="local" onclick="switchRentalTab('local')">LOCAL</button>
                            <button type="button" class="rental-type-tab {{ $initialRentalType === 'airport' ? 'active' : '' }}" data-type="airport" onclick="switchRentalTab('airport')">AIRPORT</button>
                        </div>
                    </div>

                    <!-- Route Lock Banner (shown once location & fare are locked until user explicitly clicks Change Pickup / Destination Location) -->
                    <div id="rental-route-lock-banner" style="display:none; margin-bottom:12px; padding:10px 14px; background:#f0f9ff; border:1px solid #7dd3fc; border-radius:10px; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;">
                        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                            <span class="material-symbols-outlined" style="font-size:18px; color:#0284c7;">lock</span>
                            <span style="font-size:12.5px; font-weight:700; color:#0f172a;">
                                Selected Route &amp; Fare Locked:
                                <span id="rental-route-lock-summary" style="color:#0369a1;"></span>
                            </span>
                            <span id="rental-route-lock-reqid" style="font-size:10.5px; font-weight:700; background:#e0f2fe; color:#0369a1; padding:2px 7px; border-radius:999px;"></span>
                        </div>
                        <button type="button" id="btn-change-route-location" class="btn btn-sm btn-outline-primary" onclick="unlockCabRouteForEdit('pickup')" style="display:inline-flex; align-items:center; gap:5px; font-size:12px; font-weight:700;">
                            <span class="material-symbols-outlined" style="font-size:15px;">edit_location_alt</span>
                            <span>Change Pickup / Destination Location</span>
                        </button>
                    </div>

                    <!-- Quick Initial Pickup Detection (Placed above inputs so city dropdowns never cover or collide with it) -->
                    <div class="rental-geo-bar" id="rental-geo-bar">
                        <span class="rental-geo-label">
                            <span class="material-symbols-outlined" style="font-size:15px; color:#20A9D2;">explore</span>
                            <span>Detect initial pickup:</span>
                        </span>
                        <div class="rental-geo-actions">
                            <button type="button" class="rental-geo-pill" id="btn-detect-pickup-gps" onclick="detectActiveBookingLocation('gps')">
                                <span class="material-symbols-outlined" style="font-size:14px;">my_location</span>
                                <span>Use GPS</span>
                            </button>
                            <button type="button" class="rental-geo-pill" id="btn-detect-pickup-network" onclick="detectActiveBookingLocation('network')">
                                <span class="material-symbols-outlined" style="font-size:14px;">wifi</span>
                                <span>Use Network</span>
                            </button>
                        </div>
                        <span id="rental-geo-status" class="rental-geo-status" aria-live="polite"></span>
                    </div>

                    <!-- Hidden legacy inputs for backward compatibility -->
                    <select id="cab-from-city" style="display:none;">
                        <option value="" selected>Select City</option>
                        @foreach($serviceLocations as $loc)
                            @if($loc->is_active)
                                <option value="{{ strtolower($loc->name) }}">{{ $loc->name }}</option>
                            @endif
                        @endforeach
                    </select>
                    <select id="cab-to-city" style="display:none;">
                        <option value="" selected>Select City</option>
                        @foreach($serviceLocations as $loc)
                            @if($loc->is_active)
                                <option value="{{ strtolower($loc->name) }}">{{ $loc->name }}</option>
                            @endif
                        @endforeach
                    </select>

                    <!-- TAB A: ONE WAY -->
                    <div id="rental-form-oneway" class="rental-tab-panel" style="display:{{ $initialRentalType === 'oneway' ? 'block' : 'none' }};">
                        <div class="rental-form-grid">
                            <!-- FROM -->
                            <div class="rental-field-box">
                                <label class="rental-field-label" for="rental-from-city">FROM</label>
                                <div class="rental-input-wrap">
                                    <span class="material-symbols-outlined rental-input-icon">search</span>
                                    <input type="text" id="rental-from-city" class="rental-input" value="{{ $initialFromCity }}" placeholder="Pickup City / Area" autocomplete="off" onfocus="this.select(); openCityPicker('rental-from-city')" onclick="openCityPicker('rental-from-city')" oninput="handleCityPickerInput('rental-from-city', this.value); syncRentalFromCity(this.value)">
                                    <button type="button" class="rental-locate-btn" title="Detect current pickup location (GPS or Network)" onclick="detectInitialLocation('rental-from-city', 'auto', event)">
                                        <span class="material-symbols-outlined" style="font-size:18px;">my_location</span>
                                    </button>
                                    <button type="button" class="rental-dropdown-toggle-btn" title="View available cities" onclick="toggleCityDropdown('rental-from-city', event)">
                                        <span class="material-symbols-outlined" style="font-size:18px; color:#64748b;">expand_more</span>
                                    </button>
                                    <div id="dropdown-rental-from-city" class="city-picker-dropdown" style="display:none;"></div>
                                </div>
                            </div>

                            <!-- Swap Button -->
                            <button type="button" id="cab-swap-cities-btn" class="rental-swap-btn" title="Swap Route Direction" onclick="swapRentalCities()">
                                <span class="material-symbols-outlined" style="font-size:20px;">swap_horiz</span>
                            </button>

                            <!-- TO -->
                            <div class="rental-field-box">
                                <label class="rental-field-label" for="rental-to-city">TO</label>
                                <div class="rental-input-wrap">
                                    <span class="material-symbols-outlined rental-input-icon">search</span>
                                    <input type="text" id="rental-to-city" class="rental-input" value="{{ $initialToCity }}" placeholder="Destination City / Area" autocomplete="off" onfocus="this.select(); openCityPicker('rental-to-city')" onclick="openCityPicker('rental-to-city')" oninput="handleCityPickerInput('rental-to-city', this.value); syncRentalToCity(this.value)">
                                    <button type="button" class="rental-dropdown-toggle-btn" title="View available cities" onclick="toggleCityDropdown('rental-to-city', event)">
                                        <span class="material-symbols-outlined" style="font-size:18px; color:#64748b;">expand_more</span>
                                    </button>
                                    <button type="button" class="rental-add-stop-btn" title="Add Stop / Multi-City" onclick="showToast('Multi-city stopovers supported for round trips and customized routes.', 'info')">
                                        <span class="material-symbols-outlined" style="font-size:18px;">add_circle</span>
                                    </button>
                                    <div id="dropdown-rental-to-city" class="city-picker-dropdown" style="display:none;"></div>
                                </div>
                            </div>

                            <!-- PICK UP DATE -->
                            <div class="rental-field-box" style="max-width:220px;">
                                <label class="rental-field-label" for="rental-pickup-date">PICK UP DATE</label>
                                <div class="rental-input-wrap">
                                    <input type="date" id="rental-pickup-date" class="rental-input" value="{{ date('Y-m-d', strtotime('+1 day')) }}" onchange="syncRentalDate(this.value)">
                                    <span class="material-symbols-outlined rental-chevron">expand_more</span>
                                </div>
                            </div>

                            <!-- PICK UP TIME -->
                            <div class="rental-field-box" style="max-width:200px;">
                                <label class="rental-field-label" for="rental-pickup-time">PICK UP TIME</label>
                                <div class="rental-input-wrap">
                                    <select id="rental-pickup-time" class="rental-select" onchange="syncRentalTime(this.value)">
                                        <option value="12:15 AM" selected>12:15 AM</option>
                                        <option value="04:00 AM">04:00 AM</option>
                                        <option value="06:00 AM">06:00 AM</option>
                                        <option value="08:30 AM">08:30 AM</option>
                                        <option value="10:00 AM">10:00 AM</option>
                                        <option value="12:00 PM">12:00 PM</option>
                                        <option value="02:30 PM">02:30 PM</option>
                                        <option value="05:00 PM">05:00 PM</option>
                                        <option value="07:30 PM">07:30 PM</option>
                                        <option value="10:00 PM">10:00 PM</option>
                                    </select>
                                    <span class="material-symbols-outlined rental-chevron">expand_more</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- TAB B: ROUND TRIP -->
                    <div id="rental-form-roundtrip" class="rental-tab-panel" style="display:{{ $initialRentalType === 'roundtrip' ? 'block' : 'none' }};">
                        <div class="rental-form-grid">
                            <div class="rental-field-box">
                                <label class="rental-field-label" for="rental-rt-from">FROM</label>
                                <div class="rental-input-wrap">
                                    <span class="material-symbols-outlined rental-input-icon">search</span>
                                    <input type="text" id="rental-rt-from" class="rental-input" value="{{ $initialFromCity }}" placeholder="Pickup City" autocomplete="off" onfocus="this.select(); openCityPicker('rental-rt-from')" onclick="openCityPicker('rental-rt-from')" oninput="handleCityPickerInput('rental-rt-from', this.value); updateRentalRouteStats()">
                                    <button type="button" class="rental-locate-btn" title="Detect current pickup location (GPS or Network)" onclick="detectInitialLocation('rental-rt-from', 'auto', event)">
                                        <span class="material-symbols-outlined" style="font-size:18px;">my_location</span>
                                    </button>
                                    <button type="button" class="rental-dropdown-toggle-btn" title="View available cities" onclick="toggleCityDropdown('rental-rt-from', event)">
                                        <span class="material-symbols-outlined" style="font-size:18px; color:#64748b;">expand_more</span>
                                    </button>
                                    <div id="dropdown-rental-rt-from" class="city-picker-dropdown" style="display:none;"></div>
                                </div>
                            </div>
                            <div class="rental-field-box">
                                <label class="rental-field-label" for="rental-rt-to">TO</label>
                                <div class="rental-input-wrap">
                                    <span class="material-symbols-outlined rental-input-icon">search</span>
                                    <input type="text" id="rental-rt-to" class="rental-input" value="{{ $initialToCity }}" placeholder="Destination City" autocomplete="off" onfocus="this.select(); openCityPicker('rental-rt-to')" onclick="openCityPicker('rental-rt-to')" oninput="handleCityPickerInput('rental-rt-to', this.value); updateRentalRouteStats()">
                                    <button type="button" class="rental-dropdown-toggle-btn" title="View available cities" onclick="toggleCityDropdown('rental-rt-to', event)">
                                        <span class="material-symbols-outlined" style="font-size:18px; color:#64748b;">expand_more</span>
                                    </button>
                                    <div id="dropdown-rental-rt-to" class="city-picker-dropdown" style="display:none;"></div>
                                </div>
                            </div>
                            <div class="rental-field-box" style="max-width:180px;">
                                <label class="rental-field-label">PICK UP DATE</label>
                                <div class="rental-input-wrap">
                                    <input type="date" id="rental-rt-pickup-date" class="rental-input" value="{{ date('Y-m-d', strtotime('+1 day')) }}" onchange="calculateTripDuration()">
                                    <span class="material-symbols-outlined rental-chevron">expand_more</span>
                                </div>
                            </div>
                            <div class="rental-field-box" style="max-width:150px;">
                                <label class="rental-field-label">PICK UP TIME</label>
                                <div class="rental-input-wrap">
                                    <select id="rental-rt-pickup-time" class="rental-select">
                                        <option value="06:00 AM" selected>06:00 AM</option>
                                        <option value="09:00 AM">09:00 AM</option>
                                        <option value="12:00 PM">12:00 PM</option>
                                        <option value="03:00 PM">03:00 PM</option>
                                    </select>
                                    <span class="material-symbols-outlined rental-chevron">expand_more</span>
                                </div>
                            </div>
                            <div class="rental-field-box" style="max-width:180px;">
                                <label class="rental-field-label">RETURN DATE</label>
                                <div class="rental-input-wrap">
                                    <input type="date" id="rental-rt-return-date" class="rental-input" value="{{ date('Y-m-d', strtotime('+3 days')) }}" onchange="calculateTripDuration()">
                                    <span class="material-symbols-outlined rental-chevron">expand_more</span>
                                </div>
                            </div>
                            <div class="rental-field-box" style="max-width:150px;">
                                <label class="rental-field-label">RETURN TIME</label>
                                <div class="rental-input-wrap">
                                    <select id="rental-rt-return-time" class="rental-select">
                                        <option value="08:00 PM" selected>08:00 PM</option>
                                        <option value="05:00 PM">05:00 PM</option>
                                        <option value="10:00 PM">10:00 PM</option>
                                    </select>
                                    <span class="material-symbols-outlined rental-chevron">expand_more</span>
                                </div>
                            </div>
                        </div>
                        <div style="margin-top:10px; display:flex; justify-content:flex-end;">
                            <span id="rental-rt-duration-pill" style="font-size:12px; font-weight:700; color:#0284c7; background:#e0f2fe; padding:3px 10px; border-radius:12px;">Trip Duration: 2 Days</span>
                        </div>
                    </div>

                    <!-- TAB C: LOCAL HOURLY RENTAL -->
                    <div id="rental-form-local" class="rental-tab-panel" style="display:{{ $initialRentalType === 'local' ? 'block' : 'none' }};">
                        <div class="rental-form-grid">
                            <div class="rental-field-box">
                                <label class="rental-field-label" for="rental-local-city">CITY</label>
                                <div class="rental-input-wrap">
                                    <span class="material-symbols-outlined rental-input-icon">location_city</span>
                                    <input type="text" id="rental-local-city" class="rental-input" value="{{ $initialLocalCity }}" placeholder="Select City" autocomplete="off" onfocus="this.select(); openCityPicker('rental-local-city')" onclick="openCityPicker('rental-local-city')" oninput="handleCityPickerInput('rental-local-city', this.value); updateRentalRouteStats()">
                                    <button type="button" class="rental-locate-btn" title="Detect current city (GPS or Network)" onclick="detectInitialLocation('rental-local-city', 'auto', event)">
                                        <span class="material-symbols-outlined" style="font-size:18px;">my_location</span>
                                    </button>
                                    <button type="button" class="rental-dropdown-toggle-btn" title="View available cities" onclick="toggleCityDropdown('rental-local-city', event)">
                                        <span class="material-symbols-outlined" style="font-size:18px; color:#64748b;">expand_more</span>
                                    </button>
                                    <div id="dropdown-rental-local-city" class="city-picker-dropdown" style="display:none;"></div>
                                </div>
                            </div>
                            <div class="rental-field-box" style="max-width:200px;">
                                <label class="rental-field-label">PICK UP DATE</label>
                                <div class="rental-input-wrap">
                                    <input type="date" id="rental-local-date" class="rental-input" value="{{ date('Y-m-d', strtotime('+1 day')) }}">
                                    <span class="material-symbols-outlined rental-chevron">expand_more</span>
                                </div>
                            </div>
                            <div class="rental-field-box" style="max-width:180px;">
                                <label class="rental-field-label">PICK UP TIME</label>
                                <div class="rental-input-wrap">
                                    <select id="rental-local-time" class="rental-select">
                                        <option value="09:00 AM" selected>09:00 AM</option>
                                        <option value="10:00 AM">10:00 AM</option>
                                        <option value="01:00 PM">01:00 PM</option>
                                        <option value="04:00 PM">04:00 PM</option>
                                    </select>
                                    <span class="material-symbols-outlined rental-chevron">expand_more</span>
                                </div>
                            </div>
                            <div class="rental-field-box">
                                <label class="rental-field-label">DURATION / PACKAGE</label>
                                <div class="rental-input-wrap">
                                    <select id="rental-local-package" class="rental-select">
                                        @forelse($localPackages->where('is_active', true) as $lp)
                                            <option value="{{ $lp->package_code }}" {{ $lp->package_code === '8_80' ? 'selected' : '' }}>
                                                {{ $lp->name }} &bull; ₹{{ number_format($lp->sedan_fare) }}
                                            </option>
                                        @empty
                                            <option value="4_40">4 Hours / 40 KM</option>
                                            <option value="8_80" selected>8 Hours / 80 KM (Most Popular)</option>
                                            <option value="10_100">10 Hours / 100 KM (Full Day)</option>
                                            <option value="12_120">12 Hours / 120 KM (Extended)</option>
                                        @endforelse
                                    </select>
                                    <span class="material-symbols-outlined rental-chevron">expand_more</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- TAB D: AIRPORT TRANSFER -->
                    <div id="rental-form-airport" class="rental-tab-panel" style="display:{{ $initialRentalType === 'airport' ? 'block' : 'none' }};">
                        <div style="display:flex; gap:16px; margin-bottom:14px;">
                            <label style="display:flex; align-items:center; gap:6px; font-size:13px; font-weight:700; color:#0f172a; cursor:pointer;">
                                <input type="radio" name="airport_direction" value="pickup" {{ $airportDirection === 'pickup' ? 'checked' : '' }} onchange="toggleAirportDirection('pickup')">
                                <span>Pickup from Airport / Station</span>
                            </label>
                            <label style="display:flex; align-items:center; gap:6px; font-size:13px; font-weight:700; color:#0f172a; cursor:pointer;">
                                <input type="radio" name="airport_direction" value="drop" {{ $airportDirection === 'drop' ? 'checked' : '' }} onchange="toggleAirportDirection('drop')">
                                <span>Drop to Airport / Station</span>
                            </label>
                        </div>
                        <div class="rental-form-grid">
                            <div class="rental-field-box">
                                <label class="rental-field-label" id="rental-airport-label-1">{{ $airportDirection === 'drop' ? 'AIRPORT / STATION / TERMINAL' : 'AIRPORT / TERMINAL' }}</label>
                                <div class="rental-input-wrap">
                                    <span class="material-symbols-outlined rental-input-icon">flight</span>
                                    <input type="text" id="rental-airport-name" class="rental-input" value="{{ $initialAirportName }}" placeholder="Enter Airport / Station / Terminal" list="airport-suggestions-list" oninput="updateRentalRouteStats()">
                                </div>
                            </div>
                            <datalist id="airport-suggestions-list">
                                @foreach($airportHubs as $hub)
                                    <option value="{{ $hub->airport_name }} ({{ $hub->iata_code }}), {{ $hub->city }}">{{ $hub->terminals }}</option>
                                @endforeach
                            </datalist>
                            <div class="rental-field-box">
                                <label class="rental-field-label" id="rental-airport-label-2">{{ $airportDirection === 'drop' ? 'PICKUP CITY / ADDRESS' : 'DESTINATION ADDRESS' }}</label>
                                <div class="rental-input-wrap">
                                    <span class="material-symbols-outlined rental-input-icon">pin_drop</span>
                                    <input type="text" id="rental-airport-address" class="rental-input" value="{{ $initialAirportAddress }}" placeholder="Enter City Area / Hotel / Landmark" oninput="updateRentalRouteStats()">
                                    <button type="button" class="rental-locate-btn" title="Detect current address (GPS or Network)" onclick="detectInitialLocation('rental-airport-address', 'auto', event)">
                                        <span class="material-symbols-outlined" style="font-size:18px;">my_location</span>
                                    </button>
                                </div>
                            </div>
                            <div class="rental-field-box" style="max-width:180px;">
                                <label class="rental-field-label">DATE</label>
                                <div class="rental-input-wrap">
                                    <input type="date" id="rental-airport-date" class="rental-input" value="{{ date('Y-m-d', strtotime('+1 day')) }}">
                                    <span class="material-symbols-outlined rental-chevron">expand_more</span>
                                </div>
                            </div>
                            <div class="rental-field-box" style="max-width:150px;">
                                <label class="rental-field-label">TIME</label>
                                <div class="rental-input-wrap">
                                    <select id="rental-airport-time" class="rental-select">
                                        <option value="12:15 AM">12:15 AM</option>
                                        <option value="06:00 AM">06:00 AM</option>
                                        <option value="11:30 AM" selected>11:30 AM</option>
                                        <option value="04:00 PM">04:00 PM</option>
                                        <option value="08:45 PM">08:45 PM</option>
                                    </select>
                                    <span class="material-symbols-outlined rental-chevron">expand_more</span>
                                </div>
                            </div>
                            <div class="rental-field-box" style="max-width:160px;">
                                <label class="rental-field-label">FLIGHT NO. (OPTIONAL)</label>
                                <div class="rental-input-wrap">
                                    <input type="text" id="rental-airport-flight" class="rental-input" placeholder="e.g. 6E-204" style="text-transform:uppercase;">
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Hidden Date & Time inputs for test backward compatibility -->
                    <input type="hidden" id="cab-pickup-date" value="{{ date('Y-m-d', strtotime('+1 day')) }}">
                    <input type="hidden" id="cab-pickup-time" value="12:15">
                    <input type="hidden" id="cab-return-date" value="{{ date('Y-m-d', strtotime('+3 days')) }}">
                    <input type="hidden" id="cab-return-time" value="17:00">

                    <!-- Instant Highway Route Insight Strip (Required by Automated Tests) -->
                    <div class="cab-route-insight-strip" style="margin-top:14px; background:#0f172a; border-radius:8px; padding:10px 16px; color:#ffffff; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                        <div style="display:flex; align-items:center; gap:8px;">
                            <span class="material-symbols-outlined" style="color:#20A9D2; font-size:18px;">alt_route</span>
                            <span><strong id="step1-route-name">{{ ($queryPickup !== '' && $queryDrop !== '') ? ($queryPickup . ' → ' . $queryDrop) : ($queryPickup !== '' ? ($queryPickup . ' → Select Destination') : 'Enter pickup & destination cities above') }}</strong></span>
                        </div>
                        <div style="display:flex; align-items:center; gap:16px; font-size:12px;">
                            <span><strong id="step1-dist" style="color:#f8fafc;">{{ ($queryPickup !== '' && $queryDrop !== '') ? 'Measuring...' : '-- km' }}</strong> (<span id="step1-time">{{ ($queryPickup !== '' && $queryDrop !== '') ? 'Calculating' : 'Select route' }}</span>)</span>
                            <span>Highway Tolls: <strong id="step1-toll" style="color:#20A9D2;">Calculated on route</strong></span>
                        </div>
                    </div>

                    <!-- CTA Explore Cabs Button -->
                    <div class="rental-cta-container">
                        <button type="button" id="btn-explore-cabs" class="btn-explore-cabs" onclick="exploreCabs()">
                            <span class="material-symbols-outlined" style="font-size:20px;">directions_car</span>
                            <span>EXPLORE CABS</span>
                        </button>
                    </div>
                </div>

                <!-- Laurel Wreath Badge -->
                <div class="rental-laurel-badge">
                    <span style="font-size:16px;">🌿</span>
                    <span>India's Top Rated Car Rental Service</span>
                    <span style="font-size:16px;">🌿</span>
                </div>

                <!-- Floating Trust & Social Proof Pill -->
                <div class="rental-trust-pill-container">
                    <div class="rental-trust-pill">
                        <!-- App Store -->
                        <div class="rental-trust-item">
                            <div class="rental-trust-icon">
                                <svg width="24" height="24" viewBox="0 0 24 24" fill="#0f172a"><path d="M18.71 19.5c-.83 1.24-1.71 2.45-3.05 2.47-1.34.03-1.77-.79-3.29-.79-1.53 0-2 .77-3.27.82-1.31.05-2.3-1.32-3.14-2.53C4.25 17 2.94 12.45 4.7 9.39c.87-1.52 2.43-2.48 4.12-2.51 1.28-.02 2.5.87 3.29.87.78 0 2.26-1.07 3.81-.91.65.03 2.47.26 3.64 1.98-.09.06-2.17 1.28-2.15 3.81.03 3.02 2.65 4.03 2.68 4.04-.03.07-.42 1.44-1.38 2.83M15.97 6.37c.62-.75 1.04-1.8 1.01-2.87-.96.04-2.13.64-2.82 1.44-.6.69-1.13 1.76-.99 2.81 1.07.08 2.18-.63 2.8-1.38z"/></svg>
                            </div>
                            <div class="rental-trust-meta">
                                <span class="rental-trust-source">App Store</span>
                                <span class="rental-trust-stars">★★★★★</span>
                                <span class="rental-trust-count">(4.2K+ Reviews)</span>
                            </div>
                        </div>

                        <!-- Google -->
                        <div class="rental-trust-item">
                            <div class="rental-trust-icon">
                                <svg width="22" height="22" viewBox="0 0 24 24"><path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"/><path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"/><path fill="#FBBC05" d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.06H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.94l2.85-2.22.81-.63z"/><path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.06l3.66 2.84c.87-2.6 3.3-4.52 6.16-4.52z"/></svg>
                            </div>
                            <div class="rental-trust-meta">
                                <span class="rental-trust-source">Google</span>
                                <span class="rental-trust-stars">★★★★★</span>
                                <span class="rental-trust-count">(6.1K+ Reviews)</span>
                            </div>
                        </div>

                        <!-- Play Store -->
                        <div class="rental-trust-item">
                            <div class="rental-trust-icon">
                                <svg width="22" height="22" viewBox="0 0 24 24"><path fill="#4285F4" d="M3.6 1.8L14.2 12.4 3.6 23z"/><path fill="#34A853" d="M17.4 9.2L3.6 1.8l10.6 10.6z"/><path fill="#EA4335" d="M3.6 23l13.8-7.4-3.2-3.2z"/><path fill="#FBBC05" d="M21.2 11.2l-3.8-2-3.2 3.2 3.2 3.2 3.8-2c.8-.5.8-1.9 0-2.4z"/></svg>
                            </div>
                            <div class="rental-trust-meta">
                                <span class="rental-trust-source">Play Store</span>
                                <span class="rental-trust-stars">★★★★★</span>
                                <span class="rental-trust-count">(15.5K+ Reviews)</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ======================================================== -->
            <!-- 2. PROMOTIONAL BANNER SECTION                            -->
            <!-- ======================================================== -->
            <div class="rental-promo-section">
                <div class="rental-promo-grid">
                    @php
                        $promoPaySettings = $platformSettings ?? \App\Models\PlatformSetting::allAdminSettings();
                        $promoAdvPct = $promoPaySettings['payment_advance_pct'] ?? '20';
                        $promoPartPayOn = ($promoPaySettings['payment_show_part_pay'] ?? '1') === '1';
                        $promoCashOn = ($promoPaySettings['payment_show_cash'] ?? '1') === '1';
                    @endphp
                    <!-- Card 1 -->
                    <div class="rental-promo-card card-zero-cost" onclick="exploreCabs()">
                        <span class="rental-promo-badge">PROMO ASSURED</span>
                        <h3 class="rental-promo-title">Book Now</h3>
                        <p class="rental-promo-sub" id="promo-advance-copy">
                            @if($promoPartPayOn && $promoCashOn)
                                Pay {{ $promoAdvPct }}% advance or pay later to driver.
                            @elseif($promoPartPayOn)
                                Pay just {{ $promoAdvPct }}% advance to lock your ride.
                            @elseif($promoCashOn)
                                 Pay directly to driver on pickup.
                            @else
                                Instant online booking confirmation with transparent pricing.
                            @endif
                        </p>
                    </div>

                    <!-- Card 2 -->
                    <div class="rental-promo-card card-chardham" onclick="exploreCabs()">
                        <span class="rental-promo-badge">POPULAR CIRCUITS</span>
                        <h3 class="rental-promo-title">EXCLUSIVE OUTSTATION OFFERS</h3>
                        <p class="rental-promo-sub">Discover special pilgrimage, weekend getaways & custom tours.</p>
                    </div>

                    <!-- Card 3 -->
                    <div class="rental-promo-card card-free-cancel" onclick="exploreCabs()">
                        <span class="rental-promo-badge">PEACE OF MIND</span>
                        <h3 class="rental-promo-title">Free Cancellations</h3>
                        <p class="rental-promo-sub">Zero cancellation fee up to 1 hour before scheduled pickup.</p>
                    </div>
                </div>
            </div>

            <!-- ======================================================== -->
            <!-- STEPPER HEADER (Used for seamless multi-step navigation)  -->
            <!-- ======================================================== -->
            <div class="rental-results-section" style="margin-top:10px; margin-bottom:10px;">
                <div class="cab-stepper-header" style="background:#ffffff; border:1px solid #e2e8f0; border-radius:12px; padding:12px 20px;">
                    <button type="button" class="cab-step-pill active" id="pill-step-1" onclick="goToCabStep(1)">
                        <span class="step-num" id="step-num-1">1</span>
                        <span class="step-label">Route & Time</span>
                    </button>
                    <div class="step-connector"></div>
                    <button type="button" class="cab-step-pill" id="pill-step-2" onclick="goToCabStep(2)">
                        <span class="step-num" id="step-num-2">2</span>
                        <span class="step-label">Choose Cab</span>
                    </button>
                    <div class="step-connector"></div>
                    <button type="button" class="cab-step-pill" id="pill-step-3" onclick="goToCabStep(3)">
                        <span class="step-num" id="step-num-3">3</span>
                        <span class="step-label">Confirm & Ride</span>
                    </button>
                </div>
            </div>

            <!-- ======================================================== -->
            <!-- STEP 2: VEHICLE SEARCH RESULTS COMPARISON                -->
            <!-- ======================================================== -->
            <div id="cab-step-2" class="rental-results-section cab-step-content" style="display:none;">
                <!-- Search Summary Bar with Edit Search CTA -->
                <div class="rental-summary-bar">
                    <div class="rental-summary-info">
                        <span class="material-symbols-outlined" style="color:#20A9D2; font-size:22px;">navigation</span>
                        <span style="font-weight:700; font-size:15px; color:#0f172a;" id="recap-route">{{ ($initialFromCity !== '' && $initialToCity !== '') ? ($initialFromCity . ' → ' . $initialToCity) : 'Select Pickup → Destination' }}</span>
                        <span style="color:#cbd5e1;">•</span>
                        <span id="recap-datetime" style="color:#475569; font-weight:600;">11 Nov 2026, 12:15 AM</span>
                        <span style="color:#cbd5e1;">•</span>
                        <span id="recap-trip-type" style="background:#e0f2fe; color:#0284c7; padding:2px 8px; border-radius:4px; font-weight:700; font-size:11px; text-transform:uppercase;">One Way</span>
                        <span style="color:#cbd5e1;">•</span>
                        <span id="recap-distance" style="font-weight:600; color:#475569;">132 km (~3.5 hrs)</span>
                    </div>
                    <button type="button" id="btn-step2-change-location" class="btn btn-sm btn-secondary" onclick="unlockCabRouteForEdit('pickup')" style="display:flex; align-items:center; gap:6px;">
                        <span class="material-symbols-outlined" style="font-size:15px;">edit_location_alt</span>
                        <span>Change Pickup / Destination Location</span>
                    </button>
                </div>

                <div id="step2-beyond-region-banner" style="display:none; background:#fffbeb; border:1px solid #f59e0b; border-left:4px solid #d97706; border-radius:10px; padding:12px 14px; margin-bottom:14px; color:#92400e; font-size:12.5px; line-height:1.45;">
                    <div style="display:flex; align-items:flex-start; gap:10px;">
                        <span class="material-symbols-outlined" style="color:#d97706; font-size:20px; flex-shrink:0;">warning</span>
                        <div>
                            <div style="font-weight:800; color:#78350f; margin-bottom:2px;">Beyond Regional Service Area — Ride Not Confirmed or Guaranteed</div>
                            <div id="step2-beyond-region-text">This route is outside our core service region. Distance and estimated fare are calculated via route API fallback. You can still submit a booking request, but chauffeur availability is not guaranteed.</div>
                        </div>
                    </div>
                </div>

                <!-- Filters & Sorting Toolbar -->
                <div class="rental-filter-bar">
                    <div class="rental-filter-pills" id="rental-filter-pills">
                        <button type="button" class="rental-filter-pill active" data-category="all" onclick="filterRentalCategory('all', this)">All Cabs</button>
                        @forelse(($allCarTypes ?? collect())->where('is_active', true) as $ct)
                            <button type="button" class="rental-filter-pill" data-category="{{ strtolower($ct->category_key) }}" onclick="filterRentalCategory('{{ strtolower($ct->category_key) }}', this)">{{ $ct->name }}</button>
                        @empty
                            <button type="button" class="rental-filter-pill" data-category="hatchback" onclick="filterRentalCategory('hatchback', this)">Hatchback</button>
                            <button type="button" class="rental-filter-pill" data-category="sedan" onclick="filterRentalCategory('sedan', this)">Sedan</button>
                            <button type="button" class="rental-filter-pill" data-category="suv" onclick="filterRentalCategory('suv', this)">SUV</button>
                            <button type="button" class="rental-filter-pill" data-category="innova" onclick="filterRentalCategory('innova', this)">Innova Crysta</button>
                            <button type="button" class="rental-filter-pill" data-category="tempo" onclick="filterRentalCategory('tempo', this)">Tempo Traveller</button>
                            <button type="button" class="rental-filter-pill" data-category="luxury" onclick="filterRentalCategory('luxury', this)">Luxury</button>
                        @endforelse
                    </div>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <span style="font-size:12.5px; font-weight:600; color:#64748b;">Sort By:</span>
                        <select id="rental-sort-by" onchange="sortRentalResults(this.value)" style="border:1px solid #cbd5e1; border-radius:6px; padding:6px 10px; font-size:12.5px; font-weight:600; color:#0f172a; background:#ffffff;">
                            <option value="recommended">Recommended</option>
                            <option value="price_low">Lowest Price</option>
                            <option value="capacity_high">Highest Capacity</option>
                        </select>
                    </div>
                </div>

                <div id="step2-available-promos-banner" style="display:none; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:10px; padding:10px 14px; margin-bottom:14px; font-size:12px;"></div>

                <!-- Vehicle Comparison Cards Grid -->
                <div class="rental-vehicle-grid" id="rental-vehicles-grid">
                    <!-- Cards will be dynamically calculated & refreshed by JS -->
                </div>

                <!-- Trust Inclusions Highlight Strip -->
                <div class="trust-inclusions-strip" style="margin-top:24px; background:#ffffff; border:1px solid #e2e8f0; border-radius:12px; padding:16px 20px; display:flex; justify-content:space-around; align-items:center; flex-wrap:wrap; gap:16px;">
                    <div class="trust-item" style="display:flex; align-items:center; gap:8px; font-weight:600; font-size:13px; color:#0f172a;">
                        <span class="material-symbols-outlined" style="color:#16a34a;">toll</span>
                        <span>Tolls & Taxes Included</span>
                    </div>
                    <div class="trust-item" style="display:flex; align-items:center; gap:8px; font-weight:600; font-size:13px; color:#0f172a;">
                        <span class="material-symbols-outlined" style="color:#16a34a;">verified</span>
                        <span>Verified Chauffeur</span>
                    </div>
                    <div class="trust-item" style="display:flex; align-items:center; gap:8px; font-weight:600; font-size:13px; color:#0f172a;">
                        <span class="material-symbols-outlined" style="color:#16a34a;">ac_unit</span>
                        <span>Clean & AC Sanitized</span>
                    </div>
                    <div class="trust-item" style="display:flex; align-items:center; gap:8px; font-weight:600; font-size:13px; color:#0f172a;">
                        <span class="material-symbols-outlined" style="color:#16a34a;">lock</span>
                        <span>4-Digit Ride OTP</span>
                    </div>
                </div>
            </div>

            <!-- ======================================================== -->
            <!-- STEP 3: 2-COLUMN PASSENGER DETAILS & CHECKOUT            -->
            <!-- ======================================================== -->
            <div id="cab-step-3" class="rental-results-section cab-step-content" style="display:none;">
                <div class="rental-checkout-grid">
                    <!-- LEFT COLUMN: Passenger & Trip Details Form -->
                    <div class="card" style="padding:24px; background:#ffffff; border:1px solid #e2e8f0; border-radius:14px;">
                        <div style="font-family:'Plus Jakarta Sans',sans-serif; font-size:18px; font-weight:800; color:#0f172a; margin-bottom:16px; display:flex; align-items:center; gap:8px;">
                            <span class="material-symbols-outlined" style="color:#20A9D2;">badge</span>
                            <span>Passenger & Pickup Coordinates</span>
                        </div>

                        @if($userRole === 'customer')
                        @php $savedTravellersList = $customerTravellers ?? collect(); @endphp
                        <div id="cab-saved-travellers-bar" style="display:flex; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px; padding:10px 12px; border-radius:10px; background:#f8fafc; border:1px solid #e2e8f0;">
                            <span style="font-size:11px; font-weight:800; color:#475569; text-transform:uppercase;">Quick-fill Passenger:</span>
                            <button type="button" id="cab-use-my-profile-btn" class="btn btn-xs btn-outline-primary" style="min-height:30px; font-size:11.5px;" onclick="useMyProfileForBooking()">
                                <span>Use My Profile</span>
                            </button>
                            <div id="cab-saved-travellers-chips" style="display:flex; flex-wrap:wrap; gap:6px;">
                                @foreach($savedTravellersList as $st)
                                    @php
                                        $stPayload = ['name' => $st->name, 'phone' => $st->phone, 'email' => $st->email];
                                    @endphp
                                    <button type="button" class="btn btn-xs btn-outline" style="min-height:30px; font-size:11.5px;" onclick='useTravellerForBooking(@json($stPayload))'>
                                        <span>{{ $st->name }}</span>
                                        @if($st->relation)
                                            <span style="color:#64748b;">({{ $st->relation }})</span>
                                        @endif
                                    </button>
                                @endforeach
                            </div>
                        </div>
                        @endif

                        <div class="form-row">
                            <div class="form-group" style="flex:1;">
                                <label class="rental-field-label">Full Name *</label>
                                <div class="input-with-icon">
                                    <span class="material-symbols-outlined">person</span>
                                    <input type="text" id="cab-rider-name" class="form-control" placeholder="Enter passenger full name" value="" required>
                                </div>
                            </div>
                            <div class="form-group" style="flex:1;">
                                <label class="rental-field-label">Mobile Number *</label>
                                <div class="input-with-icon">
                                    <span class="material-symbols-outlined">call</span>
                                    <input type="tel" id="cab-rider-phone" class="form-control" placeholder="Enter mobile number (+91)" value="" required>
                                </div>
                            </div>
                        </div>

                        <div class="form-row" style="margin-top:12px;">
                            <div class="form-group" style="flex:1;">
                                @php
                                    $checkoutAuthUser = Auth::user();
                                    $checkoutEmailVerified = $checkoutAuthUser ? $checkoutAuthUser->hasVerifiedEmail() : false;
                                @endphp
                                <div style="display:flex; justify-content:space-between; align-items:center; gap:6px; flex-wrap:wrap; margin-bottom:4px;">
                                    <label class="rental-field-label" style="margin-bottom:0;">Email Address</label>
                                    @if($checkoutAuthUser)
                                        <span id="cab-rider-email-status" class="admin-badge {{ $checkoutEmailVerified ? 'badge-success' : 'badge-warning' }}" style="font-size:9.5px; padding:1px 7px;">
                                            {{ $checkoutEmailVerified ? '✓ Verified (Once)' : '⚠ Unverified in Profile' }}
                                        </span>
                                    @else
                                        <span id="cab-rider-email-status" class="admin-badge badge-secondary" style="font-size:9.5px; padding:1px 7px; display:none;"></span>
                                    @endif
                                </div>
                                <div class="input-with-icon">
                                    <span class="material-symbols-outlined">mail</span>
                                    <input type="email" id="cab-rider-email" class="form-control" placeholder="Enter email (optional if using profile)" value="">
                                </div>
                            </div>
                            <div class="form-group" style="flex:1;">
                                <label class="rental-field-label">Number of Passengers</label>
                                <div class="input-with-icon">
                                    <span class="material-symbols-outlined">group</span>
                                    <select id="cab-rider-passengers" class="form-control">
                                        <option value="1">1 Passenger</option>
                                        <option value="2">2 Passengers</option>
                                        <option value="3">3 Passengers</option>
                                        <option value="4" selected>4 Passengers</option>
                                        <option value="5">5 Passengers</option>
                                        <option value="6">6 Passengers</option>
                                        <option value="7">7 Passengers</option>
                                        <option value="12">12+ Passengers (Tempo)</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <div class="form-row" style="margin-top:12px;">
                            <div class="form-group" style="flex:1;">
                                <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:4px;">
                                    <label class="rental-field-label" style="margin-bottom:0;">Exact Pickup Address / Landmark *</label>
                                    <div style="display:flex; align-items:center; gap:6px;">
                                        <button type="button" class="rental-geo-pill rental-geo-pill-sm" onclick="detectInitialLocation('cab-pickup-address', 'gps', event)">
                                            <span class="material-symbols-outlined" style="font-size:13px;">my_location</span>
                                            <span>GPS</span>
                                        </button>
                                        <button type="button" class="rental-geo-pill rental-geo-pill-sm" onclick="detectInitialLocation('cab-pickup-address', 'network', event)">
                                            <span class="material-symbols-outlined" style="font-size:13px;">wifi</span>
                                            <span>Network</span>
                                        </button>
                                    </div>
                                </div>
                                <div class="input-with-icon">
                                    <span class="material-symbols-outlined">my_location</span>
                                    <input type="text" id="cab-pickup-address" class="form-control" placeholder="Building, Street, Landmark" value="{{ $queryPickup }}">
                                </div>
                            </div>
                            <div class="form-group" style="flex:1;">
                                <label class="rental-field-label">Exact Drop Address *</label>
                                <div class="input-with-icon">
                                    <span class="material-symbols-outlined" style="color:#0284c7;">pin_drop</span>
                                    <input type="text" id="cab-drop-address" class="form-control" placeholder="Drop Hotel / Landmark" value="{{ $queryDrop }}">
                                </div>
                            </div>
                        </div>

                        @if($userRole === 'customer' || !Auth::check())
                        <div id="cab-save-rider-options" style="margin-top:12px; padding:10px 12px; background:#f0f9ff; border:1px solid #bae6fd; border-radius:8px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                            <div style="display:flex; gap:14px; flex-wrap:wrap; align-items:center;">
                                <label style="display:flex; align-items:center; gap:6px; font-size:12px; font-weight:600; color:#0f172a; cursor:pointer; margin:0;">
                                    <input type="checkbox" id="cab-save-to-profile" style="accent-color:#0284c7;">
                                    <span>Save to My Profile</span>
                                </label>
                                <label style="display:flex; align-items:center; gap:6px; font-size:12px; font-weight:600; color:#0f172a; cursor:pointer; margin:0;">
                                    <input type="checkbox" id="cab-save-to-passengers" checked style="accent-color:#0284c7;">
                                    <span>Save to Passenger List</span>
                                </label>
                            </div>
                            @if($userRole === 'customer')
                            <button type="button" id="cab-save-rider-now-btn" class="btn btn-xs btn-outline-primary" onclick="saveCheckoutRiderToProfileAndList()" style="font-size:11.5px; min-height:28px;">
                                <span>Save Details Now</span>
                            </button>
                            @endif
                        </div>
                        @endif

                        <!-- Special Instructions -->
                        <div class="form-group" style="margin-top:12px;">
                            <label class="rental-field-label">Special Chauffeur Instructions / Flight No.</label>
                            <input type="text" id="cab-special-instructions" class="form-control" placeholder="e.g. Please carry booster seat, flight arriving at Gate 3">
                        </div>

                        <!-- Expected Total KM Run (Extra KM Overrun Calculator Preview) -->
                        <div class="form-group" id="cab-actual-km-group" style="margin-top:12px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:10px 12px;">
                            <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:6px;">
                                <label class="rental-field-label" for="cab-actual-km-input" style="margin-bottom:0;">Expected Total KM Run (Optional Overrun Preview)</label>
                                <span id="cab-actual-km-hint" style="font-size:11px; color:#64748b; font-weight:600;">Leave blank to bill standard booked KM</span>
                            </div>
                            <input type="number" id="cab-actual-km-input" class="form-control" min="0" step="1" placeholder="e.g. Enter total KM (like 230 on a 220 km trip) to preview Extra KM charge" oninput="onCabActualKmInput()">
                        </div>

                        <!-- Add-ons -->
                        <div style="margin-top:16px; padding-top:14px; border-top:1px solid #f1f5f9;">
                            <label class="rental-field-label" style="margin-bottom:8px;">Trip Preferences & Add-ons</label>
                            <div class="addons-group">
                                <label class="addon-item">
                                    <div class="addon-label">
                                        <input type="checkbox" id="addon-tolls" checked onchange="updateTotalCabFare()">
                                        <span>Highway Fastag Tolls</span>
                                    </div>
                                    <span class="addon-price">Included</span>
                                </label>
                                <label class="addon-item">
                                    <div class="addon-label">
                                        <input type="checkbox" id="addon-pet" onchange="updateTotalCabFare()">
                                        <span>Pet Sanitized Cab</span>
                                    </div>
                                    <span class="addon-price" id="addon-price-pet">+₹{{ number_format($petRate) }}</span>
                                </label>
                                <label class="addon-item">
                                    <div class="addon-label">
                                        <input type="checkbox" id="addon-night" onchange="updateTotalCabFare()">
                                        <span>Chauffeur Night Stay <small id="addon-night-hours-label" style="color:#64748b; font-weight:500;">({{ $nightWindowLabel }})</small></span>
                                    </div>
                                    <span class="addon-price" id="addon-price-night">+₹{{ number_format($nightRate) }}</span>
                                </label>
                                <label class="addon-item">
                                    <div class="addon-label">
                                        <input type="checkbox" id="addon-luggage" onchange="updateTotalCabFare()">
                                        <span>Rooftop Luggage Carrier</span>
                                    </div>
                                    <span class="addon-price" id="addon-price-luggage">+₹{{ number_format($luggageRate) }}</span>
                                </label>
                            </div>
                            <div id="cab-fare-conditions-note" style="margin-top:10px; padding:8px 10px; border-radius:8px; background:#f8fafc; border:1px solid #e2e8f0; font-size:11.5px; color:#475569; line-height:1.45;">
                                <strong>Fare Conditions:</strong>
                                <span id="cab-fare-conditions-summary">Round-trip min {{ $rtMinKm }} km/day &bull; {{ $freeWaitMins }} min free wait (₹{{ number_format($waitHrRate) }}/hr extra) &bull; Free cancel {{ $freeCancelHrs }}h prior</span>
                                <div id="cab-fare-conditions-type-terms" style="margin-top:3px; color:#0f172a; font-weight:600;">{{ $ps['terms_'.$initialRentalType] ?? '' }}</div>
                                @if(!empty($otherCondText))
                                    <div id="cab-fare-conditions-global" style="margin-top:2px; color:#64748b;">{{ $otherCondText }}</div>
                                @else
                                    <div id="cab-fare-conditions-global" style="margin-top:2px; color:#64748b; display:none;"></div>
                                @endif
                            </div>
                        </div>

                        <!-- Dynamic Admin Additional Price Fields (Auto Surcharges & Optional Add-ons) -->
                        <div id="cab-price-fields-wrapper" style="display:none; margin-top:14px; padding-top:12px; border-top:1px dashed #e2e8f0;"></div>

                        <!-- Dynamic Form Fields from Database -->
                        @if($dynamicFields->where('is_price_field', false)->count() > 0)
                        <div style="margin-top:14px; padding-top:12px; border-top:1px dashed #e2e8f0;" id="cab-dynamic-fields-wrapper">
                            <label class="rental-field-label">Custom Specifications</label>
                            @foreach($dynamicFields->where('is_price_field', false) as $field)
                            <div class="form-group dynamic-field-item" id="dynamic-field-{{ $field->field_key }}" data-field-key="{{ $field->field_key }}" data-applies-to="{{ $field->applies_to }}" data-conditional="{{ $field->conditional_logic }}" style="margin-bottom:8px;">
                                <label style="font-size:12px; font-weight:600; color:#475569;">{{ $field->label }}</label>
                                <input type="{{ $field->field_type }}" class="form-control cab-dynamic-field" data-key="{{ $field->field_key }}" name="dynamic_{{ $field->field_key }}" placeholder="Enter {{ $field->label }}">
                            </div>
                            @endforeach
                        </div>
                        @endif
                    </div>

                    <!-- RIGHT COLUMN: Sticky Booking Summary -->
                    <div class="card" style="padding:22px; background:#ffffff; border:1px solid #e2e8f0; border-radius:14px; position:sticky; top:80px; box-shadow:0 4px 18px rgba(0,0,0,0.06);">
                        <div style="font-family:'Plus Jakarta Sans',sans-serif; font-size:16px; font-weight:800; color:#0f172a; margin-bottom:14px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:6px;">
                            <span>Booking Summary</span>
                            <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                <button type="button" id="btn-step3-change-location" class="btn btn-sm btn-outline-primary" onclick="unlockCabRouteForEdit('pickup')" style="font-size:11px; padding:3px 8px;">Change Route</button>
                                <button type="button" class="btn btn-sm btn-secondary" onclick="goToCabStep(2)" style="font-size:11px; padding:3px 8px;">Change Cab</button>
                            </div>
                        </div>

                        <!-- Selected Vehicle Snapshot -->
                        <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:12px; margin-bottom:14px; display:flex; align-items:center; gap:12px;">
                            <img id="summary-vehicle-img" src="https://images.unsplash.com/photo-1549399542-7e3f8b79c341?auto=format&fit=crop&w=400&q=80" alt="Selected Cab" style="width:70px; height:45px; object-fit:cover; border-radius:6px;">
                            <div style="flex:1; min-width:0;">
                                <div style="font-weight:800; font-size:14px; color:#0f172a;" id="recap-fleet-title">Executive SUV (Innova Crysta)</div>
                                <div style="font-size:11.5px; color:#64748b;" id="recap-route-mini">{{ ($initialFromCity !== '' && $initialToCity !== '') ? ($initialFromCity . ' → ' . $initialToCity) : 'Select Pickup → Destination' }}</div>
                            </div>
                        </div>

                        <!-- Fare Breakdown Table -->
                        <div style="display:flex; flex-direction:column; gap:8px; font-size:13px; color:#475569;">
                            <div style="display:flex; justify-content:space-between;">
                                <span>Base Route Fare</span>
                                <span id="fare-base" style="font-weight:700; color:#0f172a;" class="text-tabular">₹0</span>
                            </div>
                            <div style="display:flex; justify-content:space-between;">
                                <span>Fastag Tolls & Taxes</span>
                                <span id="fare-tolls" style="font-weight:700; color:#0f172a;" class="text-tabular">₹0</span>
                            </div>
                            <div id="fare-extra-km-row" style="display:none; justify-content:space-between; color:#b45309;">
                                <span>Extra KM Overrun <small id="fare-extra-km-meta" style="font-weight:600;"></small></span>
                                <span id="fare-extra-km" style="font-weight:700;" class="text-tabular">₹0</span>
                            </div>
                            <div id="fare-route-addl-row" style="display:none; justify-content:space-between; color:#0369a1;">
                                <span id="fare-route-addl-label">Route Additional Charge</span>
                                <span id="fare-route-addl" style="font-weight:700;" class="text-tabular">₹0</span>
                            </div>
                            <div id="fare-price-fields-row" style="display:none; justify-content:space-between; color:#7c3aed;">
                                <span>Additional Price Fields</span>
                                <span id="fare-price-fields" style="font-weight:700;" class="text-tabular">₹0</span>
                            </div>
                            <div style="display:flex; justify-content:space-between;">
                                <span>Selected Add-ons</span>
                                <span id="fare-addons" style="font-weight:700; color:#0f172a;" class="text-tabular">₹0</span>
                            </div>
                            <div style="display:flex; justify-content:space-between; color:#16a34a; font-weight:600;">
                                <span id="fare-discount-label">Promo Discount</span>
                                <span id="fare-discount" class="text-tabular">-₹0</span>
                            </div>

                            <!-- Coupon Code Input & Conditional Promo Suggestions -->
                            <div style="margin-top:6px; margin-bottom:6px;">
                                <div id="cab-checkout-offers-box" style="display:none; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:8px; padding:8px 10px; margin-bottom:8px; font-size:11.5px;"></div>
                                <div style="display:flex; gap:6px;">
                                    <input type="text" id="cab-coupon-input" class="form-control" placeholder="COUPON (e.g. FIRSTWHEELS)" style="text-transform:uppercase; font-size:12px; height:36px;" value="">
                                    <button type="button" id="apply-coupon-btn" class="btn btn-secondary" onclick="applyRentalCoupon()" style="height:36px; padding:0 12px; font-size:12px;">Apply</button>
                                    <button type="button" id="clear-coupon-btn" class="btn btn-outline" onclick="clearRentalCoupon()" style="display:none; height:36px; padding:0 10px; font-size:11.5px;">Remove</button>
                                </div>
                                <div id="coupon-msg" style="font-size:11px; font-weight:600; color:#16a34a; margin-top:3px; display:none;"></div>
                            </div>

                            <div style="border-top:1px dashed #cbd5e1; padding-top:10px; margin-top:4px; display:flex; justify-content:space-between; align-items:baseline;">
                                <div>
                                    <div style="font-size:11px; color:#64748b; font-weight:700; text-transform:uppercase;">Total Payable</div>
                                    <div style="font-size:10.5px; color:#16a34a;">GST, Tolls & Driver Included</div>
                                </div>
                                <span id="fare-grand-total" style="font-family:'Plus Jakarta Sans',sans-serif; font-size:24px; font-weight:800; color:#0f172a;" class="text-tabular">₹0</span>
                            </div>
                        </div>

                        @php
                            $paySettings = $platformSettings ?? \App\Models\PlatformSetting::allAdminSettings();
                            $payAdvPct = (float) ($paySettings['payment_advance_pct'] ?? 20);
                            $payAdvLabel = fmod($payAdvPct, 1.0) === 0.0 ? (string) (int) $payAdvPct : rtrim(rtrim(number_format($payAdvPct, 2, '.', ''), '0'), '.');
                            $showFullOnline = ($paySettings['payment_show_full_online'] ?? '1') === '1';
                            $showPartPay = ($paySettings['payment_show_part_pay'] ?? '1') === '1';
                            $showFullUpi = ($paySettings['payment_show_full_upi'] ?? '1') === '1';
                            $showCash = ($paySettings['payment_show_cash'] ?? '1') === '1';
                            if (! $showFullOnline && ! $showPartPay) {
                                $showFullOnline = true;
                            }
                            $defaultPayMode = (($paySettings['payment_default_option'] ?? '') === 'part_pay' && $showPartPay)
                                ? 'part_pay'
                                : ($showFullOnline ? 'full_online' : 'part_pay');
                            $isRazorpayActive = ($paySettings['razorpay_active'] ?? '0') === '1';
                            $isManualUpiActive = $showFullUpi || (! $isRazorpayActive && ! $showCash) || (! $isRazorpayActive && $showFullOnline);
                        @endphp
                        <!-- First Screen: Simple Two-Option Payment Selection (Full Payment vs Partial Payment) -->
                        <div id="checkout-payment-modes-box" style="margin-top:14px; background:#f8fafc; border-radius:8px; padding:12px; border:1px solid #e2e8f0; color-scheme:light; accent-color:#0f172a;">
                            <fieldset style="border:0; padding:0; margin:0;">
                                <legend style="font-size:11.5px; font-weight:700; color:#334155; text-transform:uppercase; margin-bottom:8px; padding:0;">Select Payment Option</legend>
                                <div id="checkout-payment-options-list" style="display:flex; flex-direction:column; gap:8px;">
                                    @if($showFullOnline)
                                    <label class="checkout-pay-opt" data-mode="full_online" for="rental-pay-mode-full" style="display:flex; align-items:center; justify-content:space-between; gap:8px; min-height:44px; padding:8px 10px; border:1px solid #e2e8f0; border-radius:8px; background:#ffffff; font-size:13px; cursor:pointer;">
                                        <span style="display:flex; align-items:center; gap:8px;">
                                            <input type="radio" id="rental-pay-mode-full" name="rental_pay_mode" value="full_online" {{ $defaultPayMode === 'full_online' ? 'checked' : '' }} onchange="onCheckoutPayModeChange(this.value)" style="width:18px; height:18px; flex-shrink:0;">
                                            <span>Full Payment (100% Trip Fare)</span>
                                        </span>
                                        <strong class="checkout-pay-amt" data-amt-for="full_online" style="color:#0f172a; font-size:12.5px;"></strong>
                                    </label>
                                    @endif
                                    @if($showPartPay)
                                    <label class="checkout-pay-opt" data-mode="part_pay" for="rental-pay-mode-part" style="display:flex; align-items:center; justify-content:space-between; gap:8px; min-height:44px; padding:8px 10px; border:1px solid #e2e8f0; border-radius:8px; background:#ffffff; font-size:13px; cursor:pointer;">
                                        <span style="display:flex; align-items:center; gap:8px;">
                                            <input type="radio" id="rental-pay-mode-part" name="rental_pay_mode" value="part_pay" {{ $defaultPayMode === 'part_pay' ? 'checked' : '' }} onchange="onCheckoutPayModeChange(this.value)" style="width:18px; height:18px; flex-shrink:0;">
                                            <span>Partial Payment ({{ $payAdvLabel }}% Advance, Balance to Driver)</span>
                                        </span>
                                        <strong class="checkout-pay-amt" data-amt-for="part_pay" style="color:#0284c7; font-size:12.5px;"></strong>
                                    </label>
                                    <div id="checkout-part-pay-agreed-badge" style="display:none; font-size:11px; color:#15803d; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:6px; padding:4px 8px; margin-left:4px;">
                                        ✓ Agreed to pay remaining balance &amp; additional charges (if any) on trip completion.
                                        <a href="javascript:void(0)" onclick="openCheckoutPaymentStepModal(2)" style="color:#0284c7; font-weight:700; margin-left:4px;">Review</a>
                                    </div>
                                    @endif
                                </div>
                            </fieldset>

                            <!-- Hidden inline mirror kept only for settings sync; customer pays cleanly via the step modal -->
                            <div id="checkout-upi-details-box" style="display:none;" aria-hidden="true">
                                <code id="checkout-upi-id-text">{{ $paySettings['upi_id'] ?? 'intercitywheels@upi' }}</code>
                                <span id="checkout-upi-payee-text">{{ $paySettings['upi_payee_name'] ?? 'Intercity Wheels' }}</span>
                                <strong id="checkout-upi-amount-text">₹2,550</strong>
                                <a id="checkout-upi-app-link" href="#">Open UPI App</a>
                                <div id="checkout-upi-instructions-text">{{ $paySettings['upi_instructions'] ?? '' }}</div>
                                <input type="radio" name="upi_settlement_choice" value="submit_utr" checked>
                                <input type="text" id="checkout-upi-utr" value="">
                                <label id="checkout-driver-collect-opt" style="display:{{ $showCash ? 'flex' : 'none' }};">
                                    <input type="radio" name="upi_settlement_choice" value="driver_collect">
                                </label>
                            </div>

                            <div id="checkout-payable-now-bar" style="margin-top:10px; padding-top:8px; border-top:1px dashed #cbd5e1; display:flex; justify-content:space-between; gap:8px; font-size:12px; color:#334155;">
                                <span>Payable Now to Confirm:</span>
                                <strong id="checkout-payable-now-amount" style="color:#0f172a; text-align:right;">₹2,550</strong>
                            </div>
                        </div>

                        <!-- Terms & Conditions Checkbox -->
                        <div style="margin-top:12px; font-size:11.5px; color:#475569; display:flex; align-items:flex-start; gap:6px; accent-color:#0f172a;">
                            <input type="checkbox" id="rental-terms-agree" checked style="margin-top:2px;">
                            <label for="rental-terms-agree">
                                By proceeding, you agree to <a href="/legal/privacy" target="_blank" style="color:#0284c7; text-decoration:underline;">Privacy Policy</a> and <a href="/legal/terms" target="_blank" style="color:#0284c7; text-decoration:underline;">T&Cs</a>.
                            </label>
                        </div>

                        <div id="step3-beyond-region-banner" style="display:none; margin-top:12px; background:#fffbeb; border:1px solid #f59e0b; border-left:4px solid #d97706; border-radius:8px; padding:10px 12px; font-size:11.5px; color:#92400e; line-height:1.45;">
                            <strong style="display:block; color:#78350f; margin-bottom:2px;">⚠️ Beyond Service Region (Unconfirmed Request)</strong>
                            <span id="step3-beyond-region-text">Your booking will be accepted as a request, not a confirmed/guaranteed ride. Availability depends on chauffeur acceptance.</span>
                        </div>

                        <!-- Confirm & Book Button -->
                        <div style="margin-top:16px;">
                            <button type="button" id="book-cab-confirm-btn" class="btn-explore-cabs" style="width:100%; justify-content:center; padding:14px 20px; font-size:15px;">
                                <span class="material-symbols-outlined" style="font-size:20px;">verified_user</span>
                                <span id="book-cab-confirm-btn-label">CONFIRM & BOOK CAB</span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ======================================================== -->
        <!-- TAB 2: SCHEDULED BUS & BERTH SELECTOR (From Design)      -->
        <!-- ======================================================== -->
        <section id="tab-schedules" class="tab-pane {{ $defaultTab === 'schedules' ? 'active' : '' }}">
            @if(!$isSchedulesEnabled && (!$userRole || $userRole === 'customer'))
                <div class="card" id="schedules-disabled-notice-card" style="max-width:600px; margin:40px auto; text-align:center; padding:32px 24px;">
                    <div style="width:56px; height:56px; border-radius:50%; background:#fff7ed; color:#ea580c; display:flex; align-items:center; justify-content:center; margin:0 auto 16px;">
                        <span class="material-symbols-outlined" style="font-size:32px;">directions_bus</span>
                    </div>
                    <h3 style="font-size:18px; font-weight:700; color:#1e293b; margin-bottom:8px;">Schedules & Berths Offline</h3>
                    <p style="font-size:14px; color:#64748b; line-height:1.5; margin-bottom:20px;">
                        Scheduled sleeper coach and berth bookings are currently unavailable. Please book a comfortable chauffeur-driven cab for your trip!
                    </p>
                    <button type="button" class="btn btn-primary" onclick="switchTab('cabs')">
                        <span class="material-symbols-outlined">directions_car</span>
                        <span>Book Outstation Cab</span>
                    </button>
                </div>
            @endif

            <div id="schedules-booking-container" style="{{ (!$isSchedulesEnabled && (!$userRole || $userRole === 'customer')) ? 'display:none;' : '' }}">
                @if(!$isSchedulesEnabled && $userRole === 'admin')
                    <div style="background:#fffbeb; border:1px solid #fef3c7; border-left:4px solid #f59e0b; padding:12px 16px; border-radius:6px; margin-bottom:16px; display:flex; align-items:center; justify-content:space-between; gap:12px;">
                        <div style="display:flex; align-items:center; gap:10px;">
                            <span class="material-symbols-outlined" style="color:#d97706; font-size:22px;">visibility_off</span>
                            <div>
                                <strong style="color:#92400e; font-size:13px;">Preview Mode (Feature Disabled for Customers)</strong>
                                <p style="color:#b45309; font-size:12px; margin:2px 0 0;">The Schedules & Berths option is currently turned OFF in Admin Settings. Only admins can see this preview.</p>
                            </div>
                        </div>
                        <button type="button" class="btn btn-sm btn-outline" style="white-space:nowrap;" onclick="switchTab('admin'); switchAdminSection('system');">
                            <span>Manage in Settings</span>
                        </button>
                    </div>
                @endif
                <!-- Route Card -->
                <div class="bus-route-header-card animate-load stagger-1">
                <div class="bus-tag-row">
                    <span class="bus-title-code">INTERCITY EXPRESS #8092</span>
                    <span style="color:#64748b; font-weight:600;">Volvo Multi-Axle AC Sleeper</span>
                </div>

                <div class="bus-journey-timeline">
                    <div class="timeline-station">
                        <span class="station-name">Pune</span>
                        <span class="station-time">09:30 PM</span>
                        <span class="station-bay">Swargate Bay 4</span>
                    </div>

                    <div class="timeline-duration-path">
                        <span class="duration-label">9h 15m</span>
                        <div class="path-line-container">
                            <div class="path-node"></div>
                            <div class="path-line-dashed"></div>
                            <span class="material-symbols-outlined path-icon">navigation</span>
                            <div class="path-line-dashed"></div>
                            <div class="path-node" style="background:var(--secondary);"></div>
                        </div>
                        <span class="live-gps-pill">
                            <span class="live-gps-dot"></span> Live GPS
                        </span>
                    </div>

                    <div class="timeline-station" style="text-align:right;">
                        <span class="station-name">Goa</span>
                        <span class="station-time">06:45 AM</span>
                        <span class="station-bay">Panjim KTC</span>
                    </div>
                </div>
            </div>

            <!-- Berth Layout Section -->
            <div style="margin-bottom: 20px;" class="animate-load stagger-2">
                <div class="deck-switcher-wrapper">
                    <div>
                        <h2 style="font-family:var(--font-display); font-size:17px; font-weight:700;">Choose Berths</h2>
                        <p style="font-size:11.5px; color:#64748b;">2+1 Executive Sleeper</p>
                    </div>

                    <div class="deck-switcher">
                        <button type="button" class="deck-btn active" id="deck-switch-lower">Lower Deck</button>
                        <button type="button" class="deck-btn" id="deck-switch-upper">Upper Deck</button>
                    </div>
                </div>

                <div class="bus-coach-card">
                    <div class="cabin-front-header">
                        <div style="display:flex; align-items:center; gap:6px;">
                            <span class="material-symbols-outlined" style="font-size:18px; color:#64748b;">airline_seat_recline_extra</span>
                            <span style="font-weight:600; color:#475569;">Driver Cabin</span>
                        </div>
                        <div style="display:flex; align-items:center; gap:4px; font-weight:600;">
                            <span style="text-transform:uppercase; font-size:10.5px; letter-spacing:0.05em;">Entry</span>
                            <span class="material-symbols-outlined" style="font-size:16px;">logout</span>
                        </div>
                    </div>

                    <!-- Lower Deck Grid -->
                    <div class="deck-grid-container" id="deck-lower-grid">
                        <div class="deck-grid-row">
                            <button type="button" class="berth-cell" data-seat="L1" data-price="850">
                                <div class="berth-cell-top">
                                    <span class="berth-code">L1</span>
                                    <span class="material-symbols-outlined">bed</span>
                                </div>
                                <span class="berth-price">₹850</span>
                            </button>
                            <div class="aisle-indicator"><span class="material-symbols-outlined">straight</span></div>
                            <div class="berth-cell ladies-only" data-seat="L2" data-price="850">
                                <div class="berth-cell-top">
                                    <span class="berth-code">L2</span>
                                    <span class="material-symbols-outlined">female</span>
                                </div>
                                <span class="berth-price">₹850</span>
                            </div>
                            <div class="berth-cell booked" data-seat="L3" data-price="850">
                                <div class="berth-cell-top">
                                    <span class="berth-code">L3</span>
                                    <span class="material-symbols-outlined">lock</span>
                                </div>
                                <span class="berth-price">Booked</span>
                            </div>
                        </div>

                        <div class="deck-grid-row">
                            <button type="button" class="berth-cell selected" data-seat="L4" data-price="850">
                                <div class="berth-cell-top">
                                    <span class="berth-code">L4</span>
                                    <span class="material-symbols-outlined" style="font-variation-settings:'FILL' 1;">check_circle</span>
                                </div>
                                <span class="berth-price">₹850</span>
                            </button>
                            <div class="aisle-indicator"><span class="material-symbols-outlined">straight</span></div>
                            <button type="button" class="berth-cell selected" data-seat="L5" data-price="850">
                                <div class="berth-cell-top">
                                    <span class="berth-code">L5</span>
                                    <span class="material-symbols-outlined" style="font-variation-settings:'FILL' 1;">check_circle</span>
                                </div>
                                <span class="berth-price">₹850</span>
                            </button>
                            <button type="button" class="berth-cell" data-seat="L6" data-price="850">
                                <div class="berth-cell-top">
                                    <span class="berth-code">L6</span>
                                    <span class="material-symbols-outlined">bed</span>
                                </div>
                                <span class="berth-price">₹850</span>
                            </button>
                        </div>

                        <div class="deck-grid-row">
                            <button type="button" class="berth-cell" data-seat="L7" data-price="850">
                                <div class="berth-cell-top">
                                    <span class="berth-code">L7</span>
                                    <span class="material-symbols-outlined">bed</span>
                                </div>
                                <span class="berth-price">₹850</span>
                            </button>
                            <div class="aisle-indicator"><span class="material-symbols-outlined">straight</span></div>
                            <button type="button" class="berth-cell" data-seat="L8" data-price="850">
                                <div class="berth-cell-top">
                                    <span class="berth-code">L8</span>
                                    <span class="material-symbols-outlined">bed</span>
                                </div>
                                <span class="berth-price">₹850</span>
                            </button>
                            <button type="button" class="berth-cell" data-seat="L9" data-price="850">
                                <div class="berth-cell-top">
                                    <span class="berth-code">L9</span>
                                    <span class="material-symbols-outlined">bed</span>
                                </div>
                                <span class="berth-price">₹850</span>
                            </button>
                        </div>
                    </div>

                    <!-- Upper Deck Grid -->
                    <div class="deck-grid-container" id="deck-upper-grid" style="display:none;">
                        <div class="deck-grid-row">
                            <button type="button" class="berth-cell" data-seat="U1" data-price="950">
                                <div class="berth-cell-top">
                                    <span class="berth-code">U1</span>
                                    <span class="material-symbols-outlined">bed</span>
                                </div>
                                <span class="berth-price">₹950</span>
                            </button>
                            <div class="aisle-indicator"><span class="material-symbols-outlined">straight</span></div>
                            <button type="button" class="berth-cell" data-seat="U2" data-price="950">
                                <div class="berth-cell-top">
                                    <span class="berth-code">U2</span>
                                    <span class="material-symbols-outlined">bed</span>
                                </div>
                                <span class="berth-price">₹950</span>
                            </button>
                            <div class="berth-cell booked" data-seat="U3" data-price="950">
                                <div class="berth-cell-top">
                                    <span class="berth-code">U3</span>
                                    <span class="material-symbols-outlined">lock</span>
                                </div>
                                <span class="berth-price">Booked</span>
                            </div>
                        </div>

                        <div class="deck-grid-row">
                            <button type="button" class="berth-cell" data-seat="U4" data-price="950">
                                <div class="berth-cell-top">
                                    <span class="berth-code">U4</span>
                                    <span class="material-symbols-outlined">bed</span>
                                </div>
                                <span class="berth-price">₹950</span>
                            </button>
                            <div class="aisle-indicator"><span class="material-symbols-outlined">straight</span></div>
                            <button type="button" class="berth-cell" data-seat="U5" data-price="950">
                                <div class="berth-cell-top">
                                    <span class="berth-code">U5</span>
                                    <span class="material-symbols-outlined">bed</span>
                                </div>
                                <span class="berth-price">₹950</span>
                            </button>
                            <button type="button" class="berth-cell" data-seat="U6" data-price="950">
                                <div class="berth-cell-top">
                                    <span class="berth-code">U6</span>
                                    <span class="material-symbols-outlined">bed</span>
                                </div>
                                <span class="berth-price">₹950</span>
                            </button>
                        </div>
                    </div>

                    <!-- Legend -->
                    <div class="seat-legend">
                        <div class="legend-item"><div class="legend-box available"></div><span>Available</span></div>
                        <div class="legend-item"><div class="legend-box selected"></div><span>Selected</span></div>
                        <div class="legend-item"><div class="legend-box ladies"></div><span>Ladies</span></div>
                        <div class="legend-item"><div class="legend-box booked"></div><span>Booked</span></div>
                    </div>
                </div>
            </div>

            <!-- Boarding & Dropping Points -->
            <div class="card animate-load stagger-3" style="margin-bottom: 20px;">
                <h3 class="card-title" style="font-size:15px; margin-bottom:12px;">Boarding & Dropping</h3>
                <div style="display:flex; flex-direction:column; gap:12px;">
                    <div class="form-group" style="margin:0;">
                        <label class="form-label" style="color:var(--primary);">
                            <span>● Boarding Terminal</span>
                            <span style="font-weight:400; color:#64748b;">09:30 PM Departure</span>
                        </label>
                        <select class="form-control" style="background:#ffffff;">
                            <option selected>Swargate Bay 4 • 09:30 PM</option>
                            <option>Katraj Bypass • 09:55 PM</option>
                            <option>Khed Shivapur Toll • 10:30 PM</option>
                        </select>
                    </div>

                    <div class="form-group" style="margin:0;">
                        <label class="form-label" style="color:var(--secondary);">
                            <span>● Dropping Terminal</span>
                            <span style="font-weight:400; color:#64748b;">06:45 AM Arrival</span>
                        </label>
                        <select class="form-control" style="background:#ffffff;">
                            <option selected>Panjim KTC Platform 1 • 06:45 AM</option>
                            <option>Mapusa Court Circle • 06:15 AM</option>
                            <option>Margao KTC Station • 07:45 AM</option>
                        </select>
                    </div>
                </div>
            </div>

            <!-- Passenger Details -->
            <div style="margin-bottom: 20px;" class="animate-load stagger-4">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                    <div>
                        <h3 style="font-family:var(--font-display); font-size:15px; font-weight:700;">Passenger Details</h3>
                        <p style="font-size:11.5px; color:#64748b;">Govt. Photo ID required at boarding</p>
                    </div>
                    <span id="passengers-count-badge" style="font-size:11.5px; font-weight:700; background:var(--primary-light); color:var(--primary); padding:3px 9px; border-radius:var(--radius-full);">
                        2 Travellers
                    </span>
                </div>

                <div id="passenger-cards-container"></div>
            </div>

            <!-- Sticky Bottom Checkout Dock -->
            <div class="booking-checkout-dock">
                <div class="dock-price-meta">
                    <span class="dock-seats-label" id="dock-seat-count-label">2 Berths: L4, L5</span>
                    <div class="dock-amount" id="dock-total-price">₹1,700 <small>all incl.</small></div>
                </div>
                <button type="button" id="schedules-pay-btn" class="btn btn-accent" style="min-width:180px;">
                    <span>Proceed to Pay</span>
                    <span class="material-symbols-outlined" style="font-size:18px;">arrow_forward</span>
                </button>
            </div>
            </div>
        </section>

        <!-- ======================================================== -->
        <!-- TAB: CUSTOMER MY BOOKINGS & PASSENGER MANIFEST          -->
        <!-- ======================================================== -->
        @php
            $customerTripsList = collect($customerBookings ?? []);
            $activeTripCount = $customerTripsList->filter(fn ($t) => ! in_array($t->status, ['Completed', 'Cancelled'], true))->count();
            $completedTripCount = $customerTripsList->where('status', 'Completed')->count();
            $allTripCount = $customerTripsList->count();
            $bookedQuery = trim((string) request()->query('booked', ''));
            $bookedHighlight = ($bookedQuery !== '' && preg_match('/^ICW-[A-Z0-9-]{3,24}$/i', $bookedQuery) === 1) ? strtoupper($bookedQuery) : null;
            $custSupportCfg = $platformSettings ?? \App\Models\PlatformSetting::allAdminSettings();
            $custSupportPhone = trim((string) ($custSupportCfg['legal_contact_helpline'] ?? $custSupportCfg['invoice_support_phone'] ?? '700 3434 088')) ?: '700 3434 088';
            $custSupportTel = 'tel:' . (preg_replace('/[^0-9+]/', '', $custSupportPhone) ?: '7003434088');
            $custSupportEmail = trim((string) ($custSupportCfg['legal_contact_email'] ?? 'support@intercitywheels.com')) ?: 'support@intercitywheels.com';
        @endphp
        <section id="tab-my-bookings" class="tab-pane {{ $defaultTab === 'my-bookings' ? 'active' : '' }}">
            <div class="card my-trips-shell">
                <div class="card-header my-trips-header">
                    <div>
                        <h2 class="card-title my-trips-heading">
                            <span class="material-symbols-outlined" style="color:var(--gold-dark); font-size:21px;">confirmation_number</span>
                            <span>My Trips &amp; Booking History</span>
                        </h2>
                        <p class="card-subtitle">Track upcoming rides, chauffeur contact, ride OTPs &amp; 24/7 support at every stage</p>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        <a href="{{ $custSupportTel }}" class="btn btn-sm btn-outline" style="text-decoration:none;" title="Call 24/7 Support">
                            <span class="material-symbols-outlined" style="font-size:15px;">support_agent</span>
                            <span>Support: {{ $custSupportPhone }}</span>
                        </a>
                        <a href="mailto:{{ $custSupportEmail }}" class="btn btn-sm btn-outline" style="text-decoration:none;" title="Email Support">
                            <span class="material-symbols-outlined" style="font-size:15px;">mail</span>
                            <span>Email Support</span>
                        </a>
                        <button type="button" class="btn btn-sm btn-primary" onclick="switchTab('cabs')">
                            <span class="material-symbols-outlined" style="font-size:15px;">add</span>
                            <span>Book a Trip</span>
                        </button>
                    </div>
                </div>

                @auth
                    @if($bookedHighlight)
                    <div class="trips-booked-banner" role="status">
                        <span class="material-symbols-outlined" style="font-size:18px; color:#15803d;">check_circle</span>
                        <span><strong>Booking {{ $bookedHighlight }} confirmed.</strong> Your trip details and boarding OTP are ready below.</span>
                    </div>
                    @endif

                    <div class="trips-toolbar">
                        <div class="trips-filters" role="tablist" aria-label="Filter trips by status">
                            <button type="button" class="trip-filter-pill" data-filter="active" role="tab" aria-selected="false" onclick="filterMyTrips('active')">
                                <span>Upcoming Trips</span>
                                <span class="trip-filter-count" id="trips-count-active">{{ $activeTripCount }}</span>
                            </button>
                            <button type="button" class="trip-filter-pill" data-filter="completed" role="tab" aria-selected="false" onclick="filterMyTrips('completed')">
                                <span>Completed Trips</span>
                                <span class="trip-filter-count" id="trips-count-completed">{{ $completedTripCount }}</span>
                            </button>
                            <button type="button" class="trip-filter-pill active" data-filter="all" role="tab" aria-selected="true" onclick="filterMyTrips('all')">
                                <span>All Trips</span>
                                <span class="trip-filter-count" id="trips-count-all">{{ $allTripCount }}</span>
                            </button>
                        </div>
                        <div class="trips-summary" id="trips-summary">
                            @if($allTripCount === 0)
                                No trips booked yet
                            @else
                                {{ $activeTripCount }} active · {{ $completedTripCount }} completed
                            @endif
                        </div>
                    </div>

                    <div class="customer-bookings-grid" id="my-trips-list">
                        @foreach($customerTripsList as $cb)
                        @php
                            $bucket = $cb->status === 'Completed'
                                ? 'completed'
                                : ($cb->status === 'Cancelled' ? 'cancelled' : 'active');
                            $isHighlighted = $bookedHighlight !== null && strtoupper((string) $cb->booking_reference) === $bookedHighlight;
                            $payBadgeLabel = match($cb->payment_status) {
                                'pending_upi_verification' => $cb->payment_mode === 'part_pay' ? 'Adv UTR Pending Admin' : 'UTR Pending Admin',
                                'awaiting_upi_utr' => 'Awaiting UPI UTR',
                                'driver_collect' => 'Driver Collects',
                                'pay_on_pickup' => 'Pay Driver',
                                'upi_rejected' => 'UTR Rejected · Pay Driver',
                                'pending' => 'Payment Pending',
                                'partial_paid' => $cb->driver_collected_at ? 'Paid in Full' : (((float) $cb->advance_percentage).'% Adv Paid'),
                                default => match($cb->payment_mode) {
                                    'part_pay' => $cb->driver_collected_at ? 'Paid in Full' : (((float) $cb->advance_percentage).'% Adv Paid'),
                                    'cash' => $cb->driver_collected_at ? 'Paid to Driver' : 'Pay Driver',
                                    'full_upi' => 'UPI Confirmed',
                                    default => $cb->payment_gateway === 'upi_manual' ? 'UPI Confirmed' : 'Prepaid',
                                },
                            };
                            $showCustomerUpiPanel = ($cb->payment_mode === 'full_upi' || $cb->payment_gateway === 'upi_manual' || in_array($cb->payment_status, ['pending_upi_verification', 'awaiting_upi_utr', 'upi_rejected'], true))
                                && in_array($cb->payment_status, ['pending_upi_verification', 'awaiting_upi_utr', 'upi_rejected', 'driver_collect'], true)
                                && ! in_array($cb->status, ['Completed', 'Cancelled'], true);
                            $upiPayableNow = ((float) $cb->advance_amount > 0) ? (float) $cb->advance_amount : (float) $cb->total_amount;
                            $custPaySettings = $platformSettings ?? \App\Models\PlatformSetting::allAdminSettings();
@endphp
                        <div class="customer-trip-card{{ $isHighlighted ? ' is-new' : '' }}" id="trip-card-{{ $cb->booking_reference }}" data-booking-ref="{{ $cb->booking_reference }}" data-bucket="{{ $bucket }}" data-status="{{ $cb->status }}">
                            <div class="trip-card-top">
                                <div class="trip-card-title-group" data-booking-part="status summary">
                                    <div class="trip-card-badges">
                                        <span class="trip-ref-badge">{{ $cb->booking_reference }}</span>
                                        <span class="trip-status-pill status-{{ strtolower(str_replace(' ', '-', $cb->status)) }}">{{ $cb->status }}</span>
                                        @if($cb->is_beyond_region && in_array($cb->status, ['Requested', 'Bidding'], true))
                                            <span class="trip-status-pill" style="background:#fef3c7; color:#92400e; border:1px solid #fde68a;">Out of Region · Unconfirmed</span>
                                        @endif
                                        <span class="trip-service-tag">{{ strtoupper($cb->service_type) }}</span>
                                        @if($isHighlighted)
                                            <span class="trip-new-flag">Just booked</span>
                                        @endif
                                    </div>
                                    <div class="trip-card-route">{{ $cb->route_summary }}</div>
                                    <div class="trip-card-date">
                                        <span class="material-symbols-outlined" style="font-size:13px;">schedule</span>
                                        <span>{{ $cb->departure_time ? $cb->departure_time->format('D, d M Y, h:i A') : 'Scheduled Departure' }}</span>
                                    </div>
                                </div>
                                <div class="trip-card-fare-col" data-booking-part="payment receipt">
                                    <div class="trip-card-fare">₹{{ number_format($cb->total_amount) }}</div>
                                    <div class="trip-card-pay-tag">{{ $payBadgeLabel }}</div>
                                </div>
                            </div>

                            <div class="trip-card-grid">
                                <div class="trip-info-tile" data-booking-part="route summary">
                                    <div class="trip-tile-label">Pickup &amp; Drop</div>
                                    <div class="trip-tile-line"><strong>From:</strong> {{ $cb->pickup_location }}</div>
                                    <div class="trip-tile-line"><strong>To:</strong> {{ $cb->drop_location }}</div>
                                    @if($cb->customer_phone)
                                        <div class="trip-tile-sub" style="margin-top:4px;">Passenger: <strong>{{ $cb->customer_name }}</strong> · <a href="tel:{{ $cb->customer_phone }}" class="trip-driver-tel">{{ $cb->customer_phone }}</a></div>
                                    @endif
                                </div>

                                <div class="trip-info-tile" data-booking-part="driver">
                                    <div class="trip-tile-label">Chauffeur &amp; Vehicle</div>
                                    @if($cb->driver)
                                        <div class="trip-tile-line" style="font-weight:700; color:#0f172a;">{{ $cb->driver->name }} (★{{ $cb->driver->rating }})</div>
                                        <div class="trip-tile-sub">{{ $cb->driver->vehicle_model }} · <strong>{{ $cb->driver->vehicle_plate }}</strong> · <a href="tel:{{ $cb->driver->phone }}" class="trip-driver-tel">{{ $cb->driver->phone }}</a></div>
                                    @elseif($bucket === 'completed')
                                        <div class="trip-tile-line" style="color:#475569; font-weight:600;">Trip closed</div>
                                        <div class="trip-tile-sub">Completed journey</div>
                                    @elseif($cb->is_beyond_region && in_array($cb->status, ['Requested', 'Bidding'], true))
                                        <div class="trip-tile-line" style="color:#b45309; font-weight:700;">Availability Not Guaranteed</div>
                                        <div class="trip-tile-sub">Beyond service region — ride not confirmed until chauffeur accepts</div>
                                    @else
                                        <div class="trip-tile-line" style="color:#92400e; font-weight:700;">Allotment in progress</div>
                                        <div class="trip-tile-sub">Verified chauffeur assigned prior to pickup</div>
                                    @endif
                                </div>

                                @if($bucket === 'active')
                                <div class="trip-otp-tile" data-booking-part="otp">
                                    <div class="trip-otp-label">Ride Start OTP</div>
                                    <div class="trip-otp-code">{{ $cb->start_otp }}</div>
                                    <div class="trip-otp-hint">Share with chauffeur</div>
                                </div>
                                @elseif($bucket === 'completed')
                                <div class="trip-state-tile state-completed" data-booking-part="receipt status">
                                    <div class="trip-state-title">✓ Trip Completed</div>
                                    <div class="trip-state-sub">Thanks for riding with us</div>
                                </div>
                                @else
                                <div class="trip-state-tile state-cancelled" data-booking-part="status">
                                    <div class="trip-state-title">Cancelled</div>
                                    <div class="trip-state-sub">No active OTP</div>
                                </div>
                                @endif
                            </div>

                            <div class="trip-card-footer" style="flex-direction:column; align-items:stretch; gap:8px;">
                                @if($showCustomerUpiPanel)
                                <div data-booking-part="payment" style="background:#fffbeb; border:1px solid #fde68a; border-radius:8px; padding:10px 12px; font-size:12px;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:6px; margin-bottom:6px;">
                                        <span style="font-weight:800; color:#92400e;">
                                            @if($cb->payment_status === 'driver_collect' || $cb->payment_collection_by === 'driver')
                                                Driver will collect ₹{{ number_format((float) $cb->balance_amount > 0 ? (float) $cb->balance_amount : (float) $cb->total_amount) }} on trip completion
                                            @elseif($cb->payment_status === 'pending_upi_verification')
                                                UPI UTR <code style="font-weight:800;">{{ $cb->upi_utr }}</code> — Waiting Admin Confirmation
                                            @else
                                                Pay ₹{{ number_format($upiPayableNow) }} to UPI ID: <code>{{ $custPaySettings['upi_id'] ?? 'intercitywheels@upi' }}</code>
                                            @endif
                                        </span>
                                        <span style="font-size:11px; color:#78350f;">UPI ID: <strong>{{ $custPaySettings['upi_id'] ?? 'intercitywheels@upi' }}</strong></span>
                                    </div>
                                    <div style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
                                        <input type="text" id="trip-utr-input-{{ $cb->booking_reference }}" class="form-control" value="{{ $cb->upi_utr }}" placeholder="Enter 12-digit UTR / Ref No." style="flex:1; min-width:170px; height:32px; font-size:12px; font-family:monospace; text-transform:uppercase;">
                                        <button type="button" class="btn btn-xs btn-primary" onclick="submitTripUpiUtr('{{ $cb->booking_reference }}')">
                                            <span>{{ $cb->upi_utr ? 'Update UTR' : 'Submit UTR' }}</span>
                                        </button>
                                        @if($cb->payment_collection_by !== 'driver' && ($custPaySettings['payment_show_cash'] ?? '1') === '1')
                                        <button type="button" class="btn btn-xs btn-outline" onclick="switchTripToDriverCollect('{{ $cb->booking_reference }}')">
                                            <span>Driver Collects on Completion</span>
                                        </button>
                                        @endif
                                    </div>
                                </div>
                                @endif
                                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                                <span class="trip-footer-meta" data-booking-part="payment">
                                    @if($cb->is_beyond_region && in_array($cb->status, ['Requested', 'Bidding'], true))
                                        Pending Availability Check (Beyond Region)
                                    @elseif($cb->payment_status === 'pending_upi_verification')
                                        UTR {{ $cb->upi_utr }} pending Admin confirmation
                                    @elseif($cb->payment_mode === 'part_pay' && $cb->balance_amount > 0 && !$cb->driver_collected_at)
                                        Balance to driver: <strong>₹{{ number_format($cb->balance_amount) }}</strong>
                                    @elseif($cb->payment_collection_by === 'driver' && !$cb->driver_collected_at)
                                        Driver collects on completion: <strong>₹{{ number_format($cb->balance_amount > 0 ? $cb->balance_amount : $cb->total_amount) }}</strong>
                                    @elseif(is_array($cb->passengers) && count($cb->passengers) > 0)
                                        {{ count($cb->passengers) }} passenger(s)
                                    @else
                                        {{ $cb->payment_status === 'paid' && $cb->upi_utr ? 'UPI Verified ('.$cb->upi_utr.')' : 'Escrow Verified' }}
                                    @endif
                                </span>
                                <div class="trip-card-actions" data-booking-part="receipt">
                                    @if($cb->driver && $cb->driver->phone)
                                    <a href="tel:{{ preg_replace('/[^0-9+]/', '', $cb->driver->phone) ?: $cb->driver->phone }}" class="btn btn-xs btn-primary trip-call-driver-btn" style="text-decoration:none;">
                                        <span class="material-symbols-outlined" style="font-size:14px;">call</span>
                                        <span>Call Driver ({{ $cb->driver->phone }})</span>
                                    </a>
                                    @endif
                                    <a href="{{ $custSupportTel }}" class="btn btn-xs trip-btn-secondary trip-call-support-btn" style="text-decoration:none;" title="24/7 Customer Support">
                                        <span class="material-symbols-outlined" style="font-size:14px;">support_agent</span>
                                        <span>Call Support</span>
                                    </a>
                                    <a href="mailto:{{ $custSupportEmail }}?subject={{ rawurlencode('Support for Booking '.$cb->booking_reference) }}" class="btn btn-xs trip-btn-secondary trip-email-support-btn" style="text-decoration:none;" title="Email Customer Support">
                                        <span class="material-symbols-outlined" style="font-size:14px;">mail</span>
                                        <span>Email Support</span>
                                    </a>
                                    @if($cb->payment_status === 'pending' && $cb->payment_gateway === 'razorpay')
                                    <button type="button" class="btn btn-xs btn-primary" onclick="retryRazorpayForBooking('{{ $cb->booking_reference }}')">
                                        <span class="material-symbols-outlined" style="font-size:14px;">payments</span>
                                        <span>Pay Now</span>
                                    </button>
                                    @endif
                                    <button type="button" class="btn btn-xs trip-btn-secondary" onclick="copyTripReference('{{ $cb->booking_reference }}')">
                                        <span class="material-symbols-outlined" style="font-size:14px;">content_copy</span>
                                        <span>Reference</span>
                                    </button>
                                    <button type="button" class="btn btn-xs trip-btn-primary" onclick="openTicketModal('{{ $cb->booking_reference }}')">
                                        <span class="material-symbols-outlined" style="font-size:14px;">confirmation_number</span>
                                        <span>{{ $bucket === 'active' ? 'Digital Boarding Pass' : 'View Trip Ticket' }}</span>
                                    </button>
                                </div>
                                </div>
                            </div>
                        </div>
                        @endforeach
                    </div>

                    <div class="trips-empty" id="trips-empty" style="display:{{ $allTripCount === 0 ? 'block' : 'none' }};">
                        <span class="material-symbols-outlined" style="font-size:34px; color:#64748b; display:block; margin-bottom:6px;">directions_car</span>
                        <div id="trips-empty-title" style="font-weight:700; font-size:14px; color:#0f172a;">No trips booked yet</div>
                        <p id="trips-empty-copy" style="font-size:12px; color:#475569; margin:4px 0 12px;">Book an outstation cab or sleeper berth to see your upcoming and completed trips here.</p>
                        <button type="button" class="btn btn-sm btn-primary" onclick="switchTab('cabs')">Book Outstation Cab</button>
                    </div>
                @else
                    <div class="trips-guest-card" style="padding:18px 0;">
                        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:16px;">
                            <div style="background:#0b0f19; color:#f8fafc; border-radius:10px; padding:18px; display:flex; flex-direction:column; justify-content:space-between; gap:12px;">
                                <div>
                                    <span style="display:inline-block; background:rgba(212,155,76,0.18); color:#f5d061; font-size:10.5px; font-weight:800; padding:3px 9px; border-radius:999px; letter-spacing:0.05em;">CUSTOMER PORTAL</span>
                                    <h3 style="font-size:16px; font-weight:800; color:#ffffff; margin:10px 0 4px;">Sign in to see your trip history</h3>
                                    <p style="font-size:12px; color:#cbd5e1; margin:0; line-height:1.45;">View upcoming rides, completed history, live chauffeur contact and boarding OTPs in one place.</p>
                                </div>
                                <button type="button" class="btn btn-sm btn-gold" onclick="openLoginModal('customer', 'signin')" style="align-self:flex-start;">
                                    <span class="material-symbols-outlined" style="font-size:16px;">login</span>
                                    <span>Sign In / Register</span>
                                </button>
                            </div>

                            <div style="background:#f8fafc; border:1px solid #cbd5e1; border-radius:10px; padding:18px;">
                                <h4 style="font-size:14px; font-weight:800; color:#0f172a; margin:0 0 4px;">Track a Booking Without Signing In</h4>
                                <p style="font-size:12px; color:#475569; margin:0 0 12px;">Enter your booking reference and mobile number used at checkout.</p>
                                <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px; margin-bottom:10px;">
                                    <input type="text" id="trips-track-reference" class="form-control" placeholder="Ref (e.g. ICW-AB12CD)" style="font-size:12.5px;">
                                    <input type="text" id="trips-track-phone" class="form-control" placeholder="Mobile Number" style="font-size:12.5px;">
                                </div>
                                <button type="button" class="btn btn-sm btn-primary" onclick="trackGuestBooking()">
                                    <span class="material-symbols-outlined" style="font-size:15px;">search</span>
                                    <span>Track Booking</span>
                                </button>
                                <div id="trips-track-result" style="margin-top:10px;"></div>
                            </div>
                        </div>
                    </div>
                @endauth
            </div>
        </section>

        @if($userRole === 'customer')
        <!-- ======================================================== -->
        <!-- TAB: CUSTOMER PROFILE, PHONE & SAVED TRAVELLERS          -->
        <!-- ======================================================== -->
        @php
            $custTravellers = $customerTravellers ?? collect();
            $custAvatarNow = Auth::user()->avatar ?: '👤';
        @endphp
        <section id="tab-customer-profile" class="tab-pane {{ $defaultTab === 'customer-profile' ? 'active' : '' }}">
            <div class="card my-trips-shell">
                <div class="card-header my-trips-header">
                    <div>
                        <h2 class="card-title my-trips-heading">
                            <span class="material-symbols-outlined" style="color:var(--gold-dark); font-size:21px;">person</span>
                            <span>My Profile &amp; Saved Travellers</span>
                        </h2>
                        <p class="card-subtitle">Manage your primary mobile number for chauffeur contact &amp; OTPs, plus your saved co-travellers for faster bookings.</p>
                    </div>
                    <button type="button" class="btn btn-sm btn-primary" onclick="switchTab('cabs')">
                        <span class="material-symbols-outlined" style="font-size:15px;">directions_car</span>
                        <span>Book a Ride</span>
                    </button>
                </div>

                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(300px, 1fr)); gap:18px; padding:16px 0 4px;">
                    <!-- CARD 1: PERSONAL PROFILE & PHONE NUMBER -->
                    <div style="background:#f8fafc; border:1px solid var(--outline); border-radius:14px; padding:16px;">
                        <h3 style="font-family:var(--font-display); font-size:15px; font-weight:800; color:#0f172a; margin:0 0 4px;">Account &amp; Phone Number</h3>
                        <p style="font-size:12px; color:#64748b; margin:0 0 14px;">Chauffeurs call this number at pickup and ride OTP updates are sent here.</p>

                        <form id="customer-profile-form" onsubmit="saveCustomerProfile(event)" style="display:grid; gap:12px;">
                            <div>
                                <div style="font-size:11px; font-weight:700; color:#475569; text-transform:uppercase; margin-bottom:6px;">Profile Avatar</div>
                                <div class="avatar-picker-grid" style="display:flex; gap:8px; flex-wrap:wrap;">
                                    @foreach(['👤', '🧑🏻', '👩🏻', '👨🏽', '🧕🏽', '🧔🏻'] as $av)
                                        <button type="button" class="btn btn-xs btn-outline cust-avatar-opt {{ $custAvatarNow === $av ? 'btn-primary' : '' }}" style="min-height:36px; min-width:36px; font-size:17px;" onclick="selectCustomerAvatar('{{ $av }}', this)">{{ $av }}</button>
                                    @endforeach
                                </div>
                                <input type="hidden" id="cust-profile-avatar" value="{{ $custAvatarNow }}">
                            </div>

                            <div class="form-group" style="margin-bottom:0;">
                                <label class="form-label" for="cust-profile-name">Full Name *</label>
                                <input type="text" id="cust-profile-name" class="form-control" value="{{ Auth::user()->name }}" required style="min-height:44px;">
                            </div>

                            <div class="form-group" style="margin-bottom:0;">
                                <label class="form-label" for="cust-profile-phone">Primary Phone Number *</label>
                                <p id="cust-profile-phone-hint" style="font-size:11.5px; color:#64748b; margin:0 0 4px;">Include country code or 10-digit mobile (e.g. +91 98220 11920).</p>
                                <input type="tel" id="cust-profile-phone" class="form-control" inputmode="tel" aria-describedby="cust-profile-phone-hint" value="{{ Auth::user()->phone }}" placeholder="+91 98220 11920" required style="min-height:44px; font-weight:700;">
                            </div>

                            <div class="form-group" style="margin-bottom:0;">
                                <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:4px;">
                                    <label class="form-label" for="cust-profile-email" style="margin-bottom:0;">Email Address</label>
                                    @php $custEmailVerified = Auth::user()->email_verified_at !== null; @endphp
                                    <span id="cust-email-verify-badge" class="admin-badge {{ $custEmailVerified ? 'badge-success' : 'badge-warning' }}" style="font-size:10px; padding:2px 8px;">
                                        {{ $custEmailVerified ? '✓ Verified (Once)' : '⚠ Unverified (No emails sent)' }}
                                    </span>
                                </div>
                                <input type="email" id="cust-profile-email" class="form-control" value="{{ Auth::user()->email }}" style="min-height:44px;">
                                <div id="cust-email-verify-actions" style="margin-top:6px; display:{{ $custEmailVerified ? 'none' : 'flex' }}; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap;">
                                    <span style="font-size:11px; color:#64748b;">Verify your email once to receive booking alerts &amp; receipts.</span>
                                    <button type="button" class="btn btn-xs btn-outline" onclick="sendAccountVerificationEmail()">
                                        <span class="material-symbols-outlined" style="font-size:13px;">mark_email_read</span>
                                        <span>Verify Email Once</span>
                                    </button>
                                </div>
                                <div id="cust-email-verified-note" style="margin-top:4px; font-size:11px; color:#15803d; font-weight:600; display:{{ $custEmailVerified ? 'block' : 'none' }};">
                                    ✓ Verified once — automatically fetched at booking checkout.
                                </div>
                            </div>

                            <button type="submit" id="cust-profile-save-btn" class="btn btn-primary" style="min-height:44px; justify-content:center; font-weight:800;">
                                <span class="material-symbols-outlined" style="font-size:17px;">save</span>
                                <span>Save Profile &amp; Phone</span>
                            </button>
                        </form>
                    </div>

                    <!-- CARD 2: SAVED TRAVELLER LIST -->
                    <div id="customer-travellers-card" style="background:#f8fafc; border:1px solid var(--outline); border-radius:14px; padding:16px;">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:10px;">
                            <div>
                                <h3 style="font-family:var(--font-display); font-size:15px; font-weight:800; color:#0f172a; margin:0 0 2px;">Saved Traveller List</h3>
                                <p style="font-size:12px; color:#64748b; margin:0;">Save family, colleagues, or yourself for 1-click booking autofill.</p>
                            </div>
                            <span class="admin-badge badge-primary" id="cust-travellers-count">{{ count($custTravellers) }} saved</span>
                        </div>

                        <form id="customer-traveller-form" onsubmit="saveCustomerTraveller(event)" style="background:#ffffff; border:1px solid #e2e8f0; border-radius:12px; padding:12px; margin-bottom:14px; display:grid; gap:10px;">
                            <input type="hidden" id="traveller-edit-id" value="">
                            <fieldset style="border:0; padding:0; margin:0; display:grid; gap:10px;">
                                <legend id="traveller-form-legend" style="font-size:11.5px; font-weight:800; color:#334155; text-transform:uppercase; padding:0; margin-bottom:2px;">Add New Traveller</legend>
                                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(150px, 1fr)); gap:8px;">
                                    <div class="form-group" style="margin-bottom:0;">
                                        <label class="form-label" for="traveller-name" style="font-size:11px;">Traveller Name *</label>
                                        <input type="text" id="traveller-name" class="form-control" placeholder="e.g. Riya Sharma" required style="min-height:40px;">
                                    </div>
                                    <div class="form-group" style="margin-bottom:0;">
                                        <label class="form-label" for="traveller-phone" style="font-size:11px;">Phone Number *</label>
                                        <input type="tel" id="traveller-phone" class="form-control" inputmode="tel" placeholder="+91 98765 43210" required style="min-height:40px;">
                                    </div>
                                </div>
                                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(120px, 1fr)); gap:8px;">
                                    <div class="form-group" style="margin-bottom:0;">
                                        <label class="form-label" for="traveller-relation" style="font-size:11px;">Relation</label>
                                        <select id="traveller-relation" class="form-control" style="min-height:40px;">
                                            <option value="Self">Self</option>
                                            <option value="Spouse">Spouse</option>
                                            <option value="Parent">Parent</option>
                                            <option value="Child">Child</option>
                                            <option value="Colleague">Colleague</option>
                                            <option value="Friend">Friend</option>
                                            <option value="Other">Other</option>
                                        </select>
                                    </div>
                                    <div class="form-group" style="margin-bottom:0;">
                                        <label class="form-label" for="traveller-age" style="font-size:11px;">Age</label>
                                        <input type="number" id="traveller-age" class="form-control" min="1" max="120" placeholder="Optional" style="min-height:40px;">
                                    </div>
                                    <div class="form-group" style="margin-bottom:0;">
                                        <label class="form-label" for="traveller-gender" style="font-size:11px;">Gender</label>
                                        <select id="traveller-gender" class="form-control" style="min-height:40px;">
                                            <option value="">Prefer not to say</option>
                                            <option value="Male">Male</option>
                                            <option value="Female">Female</option>
                                            <option value="Other">Other</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="form-group" style="margin-bottom:0;">
                                    <label class="form-label" for="traveller-email" style="font-size:11px;">Email (Optional)</label>
                                    <input type="email" id="traveller-email" class="form-control" placeholder="traveller@example.com" style="min-height:40px;">
                                </div>
                                <label for="traveller-default" style="display:flex; align-items:center; gap:8px; font-size:12px; color:#334155; cursor:pointer;">
                                    <input type="checkbox" id="traveller-default" style="width:16px; height:16px;">
                                    <span>Set as Default Traveller for bookings</span>
                                </label>
                            </fieldset>
                            <div style="display:flex; gap:8px; justify-content:flex-end; flex-wrap:wrap;">
                                <button type="button" id="traveller-cancel-btn" class="btn btn-sm btn-outline" style="display:none; min-height:40px;" onclick="resetCustomerTravellerForm()">Cancel</button>
                                <button type="submit" id="traveller-save-btn" class="btn btn-sm btn-primary" style="min-height:40px; font-weight:800;">
                                    <span class="material-symbols-outlined" style="font-size:16px;">person_add</span>
                                    <span id="traveller-save-label">Add Traveller</span>
                                </button>
                            </div>
                        </form>

                        <div id="customer-travellers-list" style="display:grid; gap:10px;">
                            @forelse($custTravellers as $tr)
                                @php
                                    $trPayload = [
                                        'id' => $tr->id,
                                        'name' => $tr->name,
                                        'phone' => $tr->phone,
                                        'email' => $tr->email,
                                        'age' => $tr->age,
                                        'gender' => $tr->gender,
                                        'relation' => $tr->relation,
                                        'is_default' => (bool) $tr->is_default,
                                    ];
                                @endphp
                                <div style="background:#ffffff; border:1px solid #e2e8f0; border-radius:10px; padding:12px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                                    <div>
                                        <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                            <strong style="font-size:13.5px; color:#0f172a;">{{ $tr->name }}</strong>
                                            @if($tr->relation)
                                                <span class="admin-badge badge-secondary" style="font-size:10px;">{{ $tr->relation }}</span>
                                            @endif
                                            @if($tr->is_default)
                                                <span class="admin-badge badge-success" style="font-size:10px;">Default</span>
                                            @endif
                                        </div>
                                        <div style="font-size:12px; color:#475569; margin-top:3px;">
                                            <span>{{ $tr->phone }}</span>
                                            @if($tr->age || $tr->gender)
                                                <span> &bull; {{ implode(', ', array_filter([$tr->age ? $tr->age.' yrs' : null, $tr->gender])) }}</span>
                                            @endif
                                            @if($tr->email)
                                                <span> &bull; {{ $tr->email }}</span>
                                            @endif
                                        </div>
                                    </div>
                                    <div style="display:flex; gap:6px; flex-wrap:wrap;">
                                        <button type="button" class="btn btn-xs btn-outline" onclick='useTravellerForBooking(@json($trPayload))'>Use for Booking</button>
                                        <button type="button" class="btn btn-xs btn-outline" onclick='editCustomerTraveller(@json($trPayload))'>Edit</button>
                                        <button type="button" class="btn btn-xs btn-outline" style="color:#ef4444; border-color:#fca5a5;" onclick="deleteCustomerTraveller({{ $tr->id }})">Remove</button>
                                    </div>
                                </div>
                            @empty
                                <div style="text-align:center; padding:18px; color:#64748b; font-size:12.5px; background:#ffffff; border:1px dashed #cbd5e1; border-radius:10px;">
                                    No saved travellers yet. Add your frequent co-travellers above for 1-click booking!
                                </div>
                            @endforelse
                        </div>
                    </div>
                </div>
            </div>
        </section>
        @endif

        @if($userRole === 'driver' || $userRole === 'admin')
        <!-- ======================================================== -->
        <!-- TAB 3: DRIVER BIDDING MARKETPLACE & AUCTION              -->
        <!-- ======================================================== -->
        <section id="tab-bidding" class="tab-pane {{ $defaultTab === 'bidding' ? 'active' : '' }}">
            <!-- Chauffeur Master Header & Navigation -->
            @include('partials.driver_header', ['activeDriverTab' => 'bidding'])

            <div class="driver-panel-card driver-bidding-shell animate-load stagger-2">
                <div class="driver-panel-card-header driver-bidding-header">
                    <div class="driver-bidding-title-group">
                        <span class="driver-header-icon-badge" aria-hidden="true">
                            <span class="material-symbols-outlined">hail</span>
                        </span>
                        <div>
                            <h2 class="driver-panel-card-title">
                                <span>Available Outstation Trips for Driver Bidding</span>
                            </h2>
                            <p class="driver-panel-card-subtitle">Review route, distance &amp; submit a lower bid directly below. Customer contact &amp; exact addresses unlock only if you win the auction.</p>
                        </div>
                    </div>
                    <div class="driver-bidding-live-controls">
                        <span class="driver-live-pill">
                            <span class="driver-live-dot" aria-hidden="true"></span>
                            <span>LIVE</span>
                        </span>
                        <button type="button" id="driver-auctions-refresh-btn" class="btn btn-sm btn-outline driver-refresh-btn" onclick="refreshDriverAuctions()" aria-label="Refresh live auctions" title="Refresh live auctions">
                            <span class="material-symbols-outlined driver-refresh-icon" aria-hidden="true">refresh</span>
                            <span class="driver-refresh-label">Refresh</span>
                        </button>
                    </div>
                </div>

                <div class="driver-panel-card-body">
                    <!-- Collapsible How Bidding Works (Collapsed on mobile, open on desktop) -->
                    <details class="bidding-howto-disclosure" id="bidding-howto-disclosure">
                        <summary class="bidding-howto-summary">
                            <span class="bidding-howto-summary-left">
                                <span class="bidding-howto-qmark" aria-hidden="true">?</span>
                                <span class="bidding-howto-summary-title">How Bidding Works &bull; 3 Steps</span>
                            </span>
                            <span class="material-symbols-outlined bidding-howto-chevron" aria-hidden="true">expand_more</span>
                        </summary>
                        <div class="bidding-howto-grid">
                            <div class="bidding-howto-step">
                                <span class="admin-badge badge-primary" style="font-size:10px; padding:2px 7px; flex-shrink:0;">1</span>
                                <div><strong>Pick an Open Trip</strong><span class="step-sub">Trips stay open below until a driver is allotted.</span></div>
                            </div>
                            <div class="bidding-howto-step">
                                <span class="admin-badge badge-gold" style="font-size:10px; padding:2px 7px; flex-shrink:0;">2</span>
                                <div><strong>Bid Lower to Lead</strong><span class="step-sub">Agree to T&amp;C and bid within the allowed floor &amp; cap.</span></div>
                            </div>
                            <div class="bidding-howto-step">
                                <span class="admin-badge badge-success" style="font-size:10px; padding:2px 7px; flex-shrink:0;">3</span>
                                <div><strong>Win &amp; Unlock</strong><span class="step-sub">Allotted trips move to My Assigned Trips with details.</span></div>
                            </div>
                        </div>
                    </details>

                    <!-- Unified Search, Horizontally Scrollable Status Pills & View Switcher -->
                    <div class="driver-auction-toolbar">
                        <search class="driver-auction-search-wrap">
                            <span class="material-symbols-outlined driver-search-icon" aria-hidden="true">search</span>
                            <input
                                type="search"
                                id="driver-auction-search-input"
                                class="driver-auction-search-input"
                                placeholder="Search booking ID, city, or route..."
                                aria-label="Search auctions by booking ID, city, or route"
                                oninput="setDriverAuctionSearch(this.value)"
                            >
                            <button
                                type="button"
                                id="driver-auction-search-clear"
                                class="driver-search-clear-btn"
                                onclick="clearDriverAuctionSearch()"
                                aria-label="Clear auction search"
                                hidden
                            >
                                <span class="material-symbols-outlined" aria-hidden="true">close</span>
                            </button>
                        </search>

                        <div class="admin-trip-type-filters driver-filter-strip" id="driver-bidding-status-filters" role="group" aria-label="Filter auctions by bid status">
                            <div class="driver-filter-pills-scroll">
                                <span class="admin-trip-type-label driver-filter-prefix">Status:</span>
                                <button type="button" class="admin-trip-type-btn active" data-bid-filter="all" onclick="setDriverAuctionFilter('all', this)">
                                    All <span id="bidding-count-all">(0)</span>
                                </button>
                                <button type="button" class="admin-trip-type-btn" data-bid-filter="fresh" onclick="setDriverAuctionFilter('fresh', this)">
                                    Fresh (No Bids) <span id="bidding-count-fresh">(0)</span>
                                </button>
                                <button type="button" class="admin-trip-type-btn" data-bid-filter="active_bids" onclick="setDriverAuctionFilter('active_bids', this)">
                                    Bid Placed <span id="bidding-count-active">(0)</span>
                                </button>
                                <button type="button" class="admin-trip-type-btn" data-bid-filter="my_bids" onclick="setDriverAuctionFilter('my_bids', this)">
                                    My Bids <span id="bidding-count-mine">(0)</span>
                                </button>
                                <button type="button" class="admin-trip-type-btn" data-bid-filter="allotted" onclick="setDriverAuctionFilter('allotted', this)">
                                    Allotted <span id="bidding-count-allotted">(0)</span>
                                </button>
                            </div>
                        </div>

                        <div class="driver-auction-subbar">
                            <span id="driver-auctions-visible-count" class="driver-visible-count">Loading live auctions…</span>
                            <div class="driver-view-segmented" role="group" aria-label="Switch auction display mode">
                                <button type="button" class="admin-trip-type-btn" data-bid-view="cards" onclick="setDriverAuctionView('cards', this)" title="Card View">Cards</button>
                                <button type="button" class="admin-trip-type-btn active" data-bid-view="table" onclick="setDriverAuctionView('table', this)" title="Compact Table View">
                                    <span class="driver-desktop-only-label">Table</span>
                                    <span class="driver-mobile-only-label">Compact</span>
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="bidding-cards-list" id="bidding-cards-stream"></div>
                </div>
            </div>

            <!-- Driver Registered Vehicles & Approval Status -->
            <div class="card driver-panel-card driver-fleet-preview-card animate-load stagger-3">
                <div class="driver-panel-card-header driver-fleet-preview-head">
                    <div style="display:flex; align-items:center; gap:8px; min-width:0;">
                        <span class="driver-header-icon-badge" aria-hidden="true">
                            <span class="material-symbols-outlined">garage</span>
                        </span>
                        <span style="font-family:var(--font-display); font-weight:800; font-size:14px; color:#0f172a;">My Registered Cars ({{ count($driverMyVehicles) }})</span>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline driver-fleet-add-btn" onclick="openDriverListVehicleModal()">
                        <span class="material-symbols-outlined" aria-hidden="true" style="font-size:14px;">add</span>
                        <span>Add Car</span>
                    </button>
                </div>

                <div class="driver-fleet-preview-grid" id="driver-my-vehicles-grid">
                    @forelse($driverMyVehicles as $v)
                        <div id="driver-my-veh-card-{{ $v->id }}" class="driver-compact-item-card">
                            <div style="min-width:0; flex:1;">
                                <div style="font-weight:700; font-size:13px; color:#0f172a; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;" id="driver-veh-title-{{ $v->id }}">{{ $v->vehicle_model }}</div>
                                <div style="font-size:11.5px; color:#64748b; margin-top:3px; display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                    <span class="driver-plate-pill">{{ $v->vehicle_plate }}</span>
                                    @if($v->status === 'Approved')
                                        <span class="admin-badge badge-success" style="font-size:10px; padding:2px 7px;">Approved</span>
                                    @elseif($v->status === 'Pending')
                                        <span class="admin-badge badge-warning" style="font-size:10px; padding:2px 7px;">Pending</span>
                                    @else
                                        <span class="admin-badge badge-danger" style="font-size:10px; padding:2px 7px;">Rejected</span>
                                    @endif
                                </div>
                            </div>
                            <button type="button" class="btn btn-sm btn-outline driver-item-details-btn"
                                onclick='openDriverVehicleDetails(@json($v))'>
                                <span>Details</span>
                            </button>
                        </div>
                    @empty
                        <div style="grid-column: 1 / -1; text-align:center; padding:16px; color:#94a3b8; font-size:12px;">
                            No cars registered yet. Click <strong>"Add Car"</strong> to submit your vehicle for admin approval.
                        </div>
                    @endforelse
                </div>
            </div>
        </section>

        <!-- ======================================================== -->
        <!-- TAB: DRIVER MY ASSIGNED TRIPS & OTP VERIFICATION        -->
        <!-- ======================================================== -->
        <section id="tab-driver-trips" class="tab-pane {{ $defaultTab === 'driver-trips' ? 'active' : '' }}">
            <!-- Chauffeur Master Header & Navigation -->
            @include('partials.driver_header', ['activeDriverTab' => 'driver-trips'])

            @php
                $assignedTripList = collect($driverTrips ?? []);
                $pendingStartCount = $assignedTripList->whereIn('status', ['Driver Assigned', 'Confirmed'])->count();
                $inProgressCount = $assignedTripList->where('status', 'Started')->count();
                $completedTripCount = $assignedTripList->where('status', 'Completed')->count();
            @endphp

            <div class="driver-panel-card animate-load stagger-2">
                <div class="driver-panel-card-header">
                    <div class="driver-bidding-title-group">
                        <span class="driver-header-icon-badge" aria-hidden="true">
                            <span class="material-symbols-outlined">local_taxi</span>
                        </span>
                        <div>
                            <h2 class="driver-panel-card-title">
                                <span>My Assigned Outstation Rides</span>
                            </h2>
                            <p class="driver-panel-card-subtitle">Active dispatch queue: call customer, verify 4-digit Ride Start OTP &amp; settle payouts.</p>
                        </div>
                    </div>
                    <div class="driver-bidding-live-controls">
                        <span id="driver-trips-active-count-badge" class="admin-badge badge-success" style="font-size:11px;">
                            {{ $assignedTripList->count() }} Active Rides
                        </span>
                        <button type="button" id="driver-trips-refresh-btn" class="btn btn-sm btn-outline driver-refresh-btn" onclick="refreshDriverTripsList()" aria-label="Refresh assigned rides" title="Refresh assigned rides">
                            <span class="material-symbols-outlined driver-refresh-icon" aria-hidden="true">refresh</span>
                            <span class="driver-refresh-label">Refresh</span>
                        </button>
                    </div>
                </div>

                <div class="driver-panel-card-body">
                    <div id="driver-trips-queue-screen">
                        <details class="bidding-howto-disclosure" id="driver-trips-howto-disclosure">
                            <summary class="bidding-howto-summary">
                                <span class="bidding-howto-summary-left">
                                    <span class="bidding-howto-qmark" aria-hidden="true">?</span>
                                    <span class="bidding-howto-summary-title">How Trip Dispatch Works &bull; 3 Steps</span>
                                </span>
                                <span class="material-symbols-outlined bidding-howto-chevron" aria-hidden="true">expand_more</span>
                            </summary>
                            <div class="bidding-howto-grid">
                                <div class="bidding-howto-step">
                                    <span class="admin-badge badge-primary" style="font-size:10px; padding:2px 7px; flex-shrink:0;">1</span>
                                    <div><strong>Reach Pickup &amp; Call</strong><span class="step-sub">Open a ride card for Maps navigation, customer phone &amp; fare duty.</span></div>
                                </div>
                                <div class="bidding-howto-step">
                                    <span class="admin-badge badge-gold" style="font-size:10px; padding:2px 7px; flex-shrink:0;">2</span>
                                    <div><strong>Verify 4-Digit Start OTP</strong><span class="step-sub">Enter the customer&rsquo;s 4-digit OTP at pickup before starting.</span></div>
                                </div>
                                <div class="bidding-howto-step">
                                    <span class="admin-badge badge-success" style="font-size:10px; padding:2px 7px; flex-shrink:0;">3</span>
                                    <div><strong>Complete &amp; Settle Wallet</strong><span class="step-sub">Record final odometer KM, collect any balance &amp; credit payout.</span></div>
                                </div>
                            </div>
                        </details>

                        <div class="driver-auction-toolbar" style="margin-bottom:14px;">
                            <search class="driver-auction-search-wrap">
                                <span class="material-symbols-outlined driver-search-icon" aria-hidden="true">search</span>
                                <input
                                    type="search"
                                    id="driver-trip-search-input"
                                    class="driver-auction-search-input"
                                    placeholder="Search booking ID, city, or passenger..."
                                    aria-label="Search assigned rides by booking ID, city, or passenger"
                                    oninput="setDriverTripSearch(this.value)"
                                >
                                <button
                                    type="button"
                                    id="driver-trip-search-clear"
                                    class="driver-search-clear-btn"
                                    onclick="clearDriverTripSearch()"
                                    aria-label="Clear assigned trip search"
                                    hidden
                                >
                                    <span class="material-symbols-outlined" aria-hidden="true">close</span>
                                </button>
                            </search>

                            <div class="admin-trip-type-filters driver-filter-strip" id="driver-trips-status-filters" role="group" aria-label="Filter assigned rides by status">
                                <div class="driver-filter-pills-scroll">
                                    <span class="admin-trip-type-label driver-filter-prefix">Status:</span>
                                    <button type="button" class="admin-trip-type-btn active" data-trip-filter="all" onclick="setDriverTripFilter('all', this)">
                                        All ({{ $assignedTripList->count() }})
                                    </button>
                                    <button type="button" class="admin-trip-type-btn" data-trip-filter="assigned" onclick="setDriverTripFilter('assigned', this)">
                                        Pending Start ({{ $pendingStartCount }})
                                    </button>
                                    <button type="button" class="admin-trip-type-btn" data-trip-filter="started" onclick="setDriverTripFilter('started', this)">
                                        In Progress ({{ $inProgressCount }})
                                    </button>
                                    <button type="button" class="admin-trip-type-btn" data-trip-filter="completed" onclick="setDriverTripFilter('completed', this)">
                                        Completed ({{ $completedTripCount }})
                                    </button>
                                </div>
                            </div>
                            <div class="driver-auction-subbar">
                                <span id="driver-trips-visible-count" class="driver-visible-count">{{ $assignedTripList->count() }} assigned {{ $assignedTripList->count() === 1 ? 'trip' : 'trips' }}</span>
                                <div class="driver-view-segmented" role="group" aria-label="Switch assigned trips view">
                                    <button type="button" class="admin-trip-type-btn" data-trip-view="cards" onclick="setDriverTripView('cards', this)" title="Card View">Cards</button>
                                    <button type="button" class="admin-trip-type-btn active" data-trip-view="table" onclick="setDriverTripView('table', this)" title="Compact Table View">
                                        <span class="driver-desktop-only-label">Table</span>
                                        <span class="driver-mobile-only-label">Compact</span>
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div id="driver-trips-empty-state" style="display:{{ $assignedTripList->isEmpty() ? 'block' : 'none' }}; text-align:center; padding:32px 20px; color:var(--text-muted); background:var(--surface-base); border:1px solid var(--outline); border-radius:10px;">
                            <span class="material-symbols-outlined" style="font-size:38px; color:#cbd5e1; display:block; margin-bottom:8px;">local_taxi</span>
                            <div style="font-weight:700; font-size:14px; color:var(--text-main);">No assigned rides in your queue currently</div>
                            <p style="font-size:12px; margin:4px 0 14px;">Switch to the &ldquo;Live Bids &amp; Auctions&rdquo; tab to bid on upcoming passenger outstation trips.</p>
                            <button type="button" class="btn btn-sm btn-primary" onclick="switchTab('bidding')">
                                <span>Open Bidding Marketplace</span>
                            </button>
                        </div>

                        <div class="auction-table-wrap driver-trips-view" id="driver-trips-view-wrap" style="display:{{ $assignedTripList->isEmpty() ? 'none' : 'block' }};">
                            <table class="admin-data-table admin-table-compact driver-trips-table" data-no-table-tools="1">
                                <thead>
                                    <tr>
                                        <th>When &amp; Booking</th>
                                        <th>Route, Pickup &amp; Passenger</th>
                                        <th>Status</th>
                                        <th>Bid / Payout &amp; Duty</th>
                                        <th style="text-align:right;">Dispatch Action</th>
                                    </tr>
                                </thead>
                                <tbody id="driver-trips-table-body">
                                    @foreach($assignedTripList as $dt)
                                        @php
                                            $tripBucket = $dt->status === 'Started'
                                                ? 'started'
                                                : ($dt->status === 'Completed' ? 'completed' : 'assigned');
                                            $driverCollectDue = 0.0;
                                            if ($dt->driver_collected_at === null) {
                                                if ($dt->payment_mode === 'part_pay' && (float) $dt->balance_amount > 0) {
                                                    $driverCollectDue = (float) $dt->balance_amount;
                                                } elseif (
                                                    $dt->payment_collection_by === 'driver'
                                                    || in_array($dt->payment_status, ['pay_on_pickup', 'driver_collect', 'upi_rejected', 'pending_upi_verification', 'awaiting_upi_utr'], true)
                                                ) {
                                                    $driverCollectDue = (float) ($dt->balance_amount > 0 ? $dt->balance_amount : $dt->total_amount);
                                                }
                                            }
                                            $isUpiPendingAdmin = in_array($dt->payment_status, ['pending_upi_verification', 'awaiting_upi_utr'], true);
                                            $whenText = $dt->departure_time
                                                ? $dt->departure_time->format('D, d M Y · h:i A')
                                                : ($dt->trip_date ? \Carbon\Carbon::parse($dt->trip_date)->format('d M Y').($dt->trip_time ? ' · '.$dt->trip_time : '') : 'Scheduled');
                                            $custTelClean = preg_replace('/[^0-9+]/', '', (string) $dt->customer_phone) ?: (string) $dt->customer_phone;
                                            $searchHay = strtolower(trim(implode(' ', [
                                                $dt->booking_reference,
                                                $dt->route_summary,
                                                $dt->pickup_location,
                                                $dt->drop_location,
                                                $dt->customer_name,
                                                $dt->customer_phone,
                                                $dt->status,
                                            ])));
                                            $badgeCls = $dt->status === 'Confirmed'
                                                ? 'badge-success'
                                                : ($dt->status === 'Driver Assigned'
                                                    ? 'badge-gold'
                                                    : ($dt->status === 'Started'
                                                        ? 'badge-info'
                                                        : ($dt->status === 'Completed' ? 'badge-primary' : 'badge-secondary')));
                                        @endphp
                                        <tr class="driver-trip-row" id="driver-trip-box-{{ $dt->id }}" data-booking-ref="{{ $dt->booking_reference }}" data-trip-bucket="{{ $tripBucket }}" data-search="{{ $searchHay }}">
                                            <td data-col="booking">
                                                <div class="driver-trip-ref-line">
                                                    <span class="booking-ref-link driver-trip-ref-code">{{ $dt->booking_reference }}</span>
                                                    @if($dt->driver_payout_amount !== null)
                                                        <span class="driver-trip-won-chip">Won via driver bidding</span>
                                                    @endif
                                                </div>
                                                <div class="driver-trip-when-text">{{ $whenText }}</div>
                                            </td>
                                            <td data-col="route" data-booking-part="trip">
                                                <div class="driver-trip-route-heading">{{ $dt->route_summary }}</div>
                                                @if($dt->assigned_driver_id && $dt->status !== 'Cancelled')
                                                    <div class="driver-trip-timeline">
                                                        <div class="driver-trip-stop">
                                                            <span class="driver-stop-dot is-pickup" aria-hidden="true"></span>
                                                            <span><strong>Pickup:</strong> {{ $dt->pickup_location }}</span>
                                                        </div>
                                                        <div class="driver-trip-stop">
                                                            <span class="driver-stop-dot is-drop" aria-hidden="true"></span>
                                                            <span><strong>Drop:</strong> {{ $dt->drop_location }}</span>
                                                        </div>
                                                    </div>
                                                    <div class="driver-trip-customer-bar">
                                                        <span class="driver-trip-customer-label">{{ $dt->customer_name }}</span>
                                                        <a href="tel:{{ $custTelClean }}" class="driver-trip-call-pill" aria-label="Call {{ $dt->customer_name }}">
                                                            <span class="material-symbols-outlined" aria-hidden="true">call</span>
                                                            <span>{{ $dt->customer_phone }}</span>
                                                        </a>
                                                    </div>
                                                @else
                                                    <div class="cell-subtext">Customer name &amp; contact unlock once allotted.</div>
                                                @endif
                                            </td>
                                            <td data-col="status" data-booking-part="status">
                                                <span class="admin-badge {{ $badgeCls }}" id="driver-trip-status-badge-{{ $dt->id }}">
                                                    {{ $dt->status }}
                                                </span>
                                            </td>
                                            <td data-col="payment" data-booking-part="payment">
                                                <div class="driver-trip-payout-group">
                                                    @if($dt->driver_payout_amount !== null)
                                                        <div class="driver-trip-payout-amt text-tabular">₹{{ number_format((float) $dt->driver_payout_amount) }}</div>
                                                        <div class="driver-trip-payout-lbl">Your winning bid payout</div>
                                                    @else
                                                        <div class="driver-trip-payout-amt text-tabular">₹{{ number_format($dt->total_amount) }}</div>
                                                        <div class="driver-trip-payout-lbl">All-Inclusive Fare</div>
                                                    @endif
                                                </div>
                                                @if($dt->driver_collected_at !== null)
                                                    <div class="driver-trip-duty-pill is-settled">Collected ₹{{ number_format((float) $dt->driver_collected_amount) }}</div>
                                                @elseif($driverCollectDue > 0)
                                                    <div class="driver-trip-duty-pill is-collect">
                                                        {{ $isUpiPendingAdmin ? 'UPI Unconfirmed · Collect ₹'.number_format($driverCollectDue).' if unpaid' : 'Collect ₹'.number_format($driverCollectDue).' on Drop' }}
                                                    </div>
                                                @else
                                                    <div class="driver-trip-duty-pill is-prepaid">Prepaid &bull; Collect ₹0</div>
                                                @endif
                                            </td>
                                            <td data-col="actions">
                                                <div id="driver-trip-actions-{{ $dt->id }}" class="driver-trip-actions-cell">
                                                    @if($dt->status === 'Driver Assigned' || $dt->status === 'Confirmed')
                                                        <button type="button" class="driver-card-bid-cta driver-trip-primary-cta" onclick='openDriverTripScreen(@json($dt))'>
                                                            <span class="material-symbols-outlined" aria-hidden="true" style="font-size:16px;">pin</span>
                                                            <span>Pickup &amp; Enter OTP</span>
                                                        </button>
                                                        <button type="button" class="driver-card-icon-btn driver-trip-sec-btn" onclick='openDriverTripDetails(@json($dt))' title="Quick Details" aria-label="Quick details for {{ $dt->booking_reference }}">
                                                            <span class="material-symbols-outlined" aria-hidden="true">visibility</span>
                                                        </button>
                                                    @elseif($dt->status === 'Started')
                                                        <button type="button" class="driver-card-bid-cta is-started driver-trip-primary-cta" onclick='openDriverTripScreen(@json($dt))'>
                                                            <span class="material-symbols-outlined" aria-hidden="true" style="font-size:16px;">flag</span>
                                                            <span>{{ $driverCollectDue > 0 ? 'Collect ₹'.number_format($driverCollectDue).' & Complete' : 'Complete Trip & Settle' }}</span>
                                                        </button>
                                                        <button type="button" class="driver-card-icon-btn driver-trip-sec-btn" onclick="openInvoiceModal({{ $dt->id }})" title="View Invoice" aria-label="View invoice for {{ $dt->booking_reference }}">
                                                            <span class="material-symbols-outlined" aria-hidden="true">receipt_long</span>
                                                        </button>
                                                    @else
                                                        <button type="button" class="driver-trip-completed-cta driver-trip-primary-cta" onclick='openDriverTripScreen(@json($dt))'>
                                                            <span class="material-symbols-outlined" aria-hidden="true" style="font-size:16px;">verified</span>
                                                            <span>Summary &amp; Settlement</span>
                                                        </button>
                                                        <button type="button" class="driver-card-icon-btn driver-trip-sec-btn" onclick="openInvoiceModal({{ $dt->id }})" title="View Invoice" aria-label="View invoice for {{ $dt->booking_reference }}">
                                                            <span class="material-symbols-outlined" aria-hidden="true">receipt_long</span>
                                                        </button>
                                                    @endif
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                    <tr id="driver-trips-filter-empty" style="display:none;">
                                        <td colspan="5" style="text-align:center; padding:24px; color:var(--text-muted); font-size:12.5px;">
                                            No assigned rides match your current search or filter.
                                            <button type="button" class="btn btn-sm btn-outline" style="margin-left:8px;" onclick="resetDriverTripFilters()">Reset Filters</button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- SCREEN 2: DEDICATED TRIP DISPATCH, CALL CUSTOMER & PROMINENT OTP ENTRY -->
                    <div id="driver-trip-dispatch-screen" hidden style="display:none;">
                        <div class="driver-dispatch-nav-row">
                            <button type="button" class="btn btn-sm btn-secondary" onclick="closeDriverTripScreen()" style="min-height:38px;">
                                <span class="material-symbols-outlined" aria-hidden="true" style="font-size:16px;">arrow_back</span>
                                <span>Back to All Trips</span>
                            </button>
                            <span id="dispatch-trip-status-badge" class="admin-badge badge-gold">Driver Assigned</span>
                        </div>

                        <div class="driver-dispatch-hero-bar">
                            <div class="driver-dispatch-hero-left">
                                <div class="driver-dispatch-hero-ref" id="dispatch-trip-ref">ICW-0000</div>
                                <div class="driver-dispatch-hero-route" id="dispatch-trip-route">Route</div>
                            </div>
                            <div class="driver-dispatch-hero-payout">
                                <span class="driver-dispatch-hero-payout-lbl">Your Bid / Payout</span>
                                <strong id="dispatch-trip-payout" class="driver-dispatch-hero-payout-val text-tabular">₹0</strong>
                            </div>
                        </div>

                        <!-- Step-wise Dispatch Progress -->
                        <nav aria-label="Trip Dispatch Steps" style="margin-bottom:14px;">
                            <ol class="driver-dispatch-steps">
                                <li id="dispatch-step-1" class="driver-dispatch-step-item">1. Pickup &amp; Call Customer</li>
                                <li id="dispatch-step-2" class="driver-dispatch-step-item">2. Verify Start OTP</li>
                                <li id="dispatch-step-3" class="driver-dispatch-step-item">3. Collect &amp; Complete</li>
                            </ol>
                        </nav>

                        <div class="driver-dispatch-info-grid">
                            <!-- WHEN & WHERE TO PICK UP -->
                            <div class="driver-dispatch-info-card">
                                <div class="driver-dispatch-card-kicker is-amber">When &amp; Where to Pick Up</div>
                                <div style="margin-bottom:10px;">
                                    <div class="driver-dispatch-field-lbl">Pickup Date &amp; Time</div>
                                    <div id="dispatch-trip-when" class="driver-dispatch-when-val">Scheduled</div>
                                </div>
                                <div class="driver-trip-timeline" style="margin-bottom:10px;">
                                    <div class="driver-trip-stop">
                                        <span class="driver-stop-dot is-pickup" aria-hidden="true"></span>
                                        <div>
                                            <div class="driver-dispatch-field-lbl">Exact Pickup Location</div>
                                            <div id="dispatch-trip-pickup" style="font-size:13px; font-weight:700; color:#0f172a; line-height:1.4;">—</div>
                                        </div>
                                    </div>
                                    <div class="driver-trip-stop">
                                        <span class="driver-stop-dot is-drop" aria-hidden="true"></span>
                                        <div>
                                            <div class="driver-dispatch-field-lbl">Drop Destination</div>
                                            <div id="dispatch-trip-drop" style="font-size:12.5px; font-weight:600; color:#334155; line-height:1.4;">—</div>
                                        </div>
                                    </div>
                                </div>
                                <div class="driver-dispatch-map-actions">
                                    <a id="dispatch-map-pickup-btn" href="#" target="_blank" rel="noopener noreferrer" class="driver-dispatch-map-btn">
                                        <span class="material-symbols-outlined" aria-hidden="true" style="font-size:15px;">navigation</span>
                                        <span>Navigate Pickup</span>
                                    </a>
                                    <a id="dispatch-map-route-btn" href="#" target="_blank" rel="noopener noreferrer" class="driver-dispatch-map-btn is-secondary">
                                        <span class="material-symbols-outlined" aria-hidden="true" style="font-size:15px;">alt_route</span>
                                        <span>Full Route</span>
                                    </a>
                                </div>
                            </div>

                            <!-- WHOM TO PICK UP & CALL CUSTOMER -->
                            <div class="driver-dispatch-info-card is-split">
                                <div>
                                    <div class="driver-dispatch-card-kicker is-sky">Passenger Contact &amp; Collection Duty</div>
                                    <div id="dispatch-trip-customer-name" style="font-size:15px; font-weight:800; color:#0f172a;">Passenger</div>
                                    <div id="dispatch-trip-customer-phone" style="font-size:13px; font-weight:700; color:#475569; margin-top:2px;">—</div>
                                    <div id="dispatch-trip-fare-pills" class="driver-dispatch-fare-pills" style="margin-top:10px;">
                                        <div class="driver-dispatch-fare-pill"><span>Total Fare</span><strong id="dispatch-fare-total" class="text-tabular">₹0</strong></div>
                                        <div class="driver-dispatch-fare-pill"><span>Prepaid Online</span><strong id="dispatch-fare-online" class="text-tabular">₹0</strong></div>
                                        <div class="driver-dispatch-fare-pill is-due"><span>Due on Drop</span><strong id="dispatch-fare-due" class="text-tabular">₹0</strong></div>
                                    </div>
                                    <div id="dispatch-trip-collection-summary" style="margin-top:10px; padding:8px 10px; border-radius:8px; background:#fffbeb; border:1px solid #fde68a; font-size:12px; font-weight:700; color:#92400e;">—</div>
                                </div>
                                <a id="dispatch-call-customer-btn" href="#" class="btn btn-primary" style="width:100%; min-height:48px; justify-content:center; text-decoration:none; font-size:14px; font-weight:800; border-radius:11px;">
                                    <span class="material-symbols-outlined" aria-hidden="true" style="font-size:19px;">call</span>
                                    <span>Call Customer for Exact Location</span>
                                </a>
                            </div>
                        </div>

                        <!-- PROMINENT OTP ENTRY PANEL (Step 2: Driver Assigned / Confirmed) -->
                        <div id="dispatch-otp-card" style="display:none; background:linear-gradient(135deg, #fffbeb 0%, #ffffff 100%); border:2px solid #d49b4c; border-radius:14px; padding:18px; text-align:center;">
                            <div style="font-size:11.5px; font-weight:800; color:#b45309; text-transform:uppercase; letter-spacing:0.06em;">Step 2 • Start Ride Verification</div>
                            <h3 style="font-size:17px; font-weight:800; color:#0f172a; margin:4px 0 6px;">Enter Passenger 4-Digit Ride Start OTP</h3>
                            <p id="driver-dispatch-otp-hint" style="font-size:12.5px; color:#475569; margin:0 auto 14px; max-width:420px;">
                                Confirm you have met the passenger at pickup and ask for their 4-digit Ride Start OTP to begin the trip.
                            </p>
                            <form id="driver-dispatch-otp-form" method="POST" onsubmit="submitDispatchStartOtp(event)" style="max-width:340px; margin:0 auto;">
                                <label for="driver-dispatch-otp-input" class="driver-otp-visible-label">4-Digit Ride Start OTP</label>
                                <input
                                    type="text"
                                    id="driver-dispatch-otp-input"
                                    name="otp"
                                    inputmode="numeric"
                                    autocomplete="one-time-code"
                                    pattern="\d{4}"
                                    maxlength="4"
                                    aria-invalid="false"
                                    aria-describedby="driver-dispatch-otp-hint"
                                    data-error="driver-dispatch-otp-error"
                                    placeholder="••••"
                                    required
                                    class="driver-dispatch-otp-input text-tabular"
                                    oninput="handleDriverOtpInput(this)"
                                >
                                <div id="driver-dispatch-otp-error" class="driver-inline-field-error">Please enter the valid 4-digit numeric OTP from the passenger.</div>
                                <button type="submit" id="driver-dispatch-otp-submit" class="btn btn-primary" style="width:100%; min-height:48px; justify-content:center; font-size:14.5px; font-weight:800; border-radius:11px;">
                                    <span class="material-symbols-outlined" aria-hidden="true" style="font-size:19px;">check_circle</span>
                                    <span>Verify OTP &amp; Start Trip</span>
                                </button>
                            </form>
                        </div>

                        <!-- ACTIVE TRIP COMPLETION PANEL (Step 3: Started) -->
                        <div id="dispatch-active-card" style="display:none; background:#eff6ff; border:2px solid #3b82f6; border-radius:14px; padding:18px; text-align:center;">
                            <div style="font-size:11.5px; font-weight:800; color:#1d4ed8; text-transform:uppercase; letter-spacing:0.06em;">Step 3 • Ride In Progress</div>
                            <h3 style="font-size:17px; font-weight:800; color:#0f172a; margin:4px 0 8px;">Trip Started — Ready for Drop-Off Settlement</h3>
                            <p id="dispatch-active-collect-note" style="font-size:13px; color:#1e3a8a; margin:0 auto 12px; max-width:460px; font-weight:600;">—</p>
                            <div id="dispatch-actual-km-box" style="max-width:340px; margin:0 auto 14px; background:#ffffff; border:1px solid #bfdbfe; border-radius:10px; padding:10px 12px; text-align:left;">
                                <label for="dispatch-actual-km-input" style="display:block; font-size:11.5px; font-weight:700; color:#1e3a8a; margin-bottom:4px;">Actual Total KM Run (For Extra KM Reconciliation)</label>
                                <input type="number" id="dispatch-actual-km-input" class="form-control" min="0" step="1" aria-invalid="false" placeholder="Enter odometer / total trip KM" oninput="updateDispatchActualKmPreview()" style="height:40px; font-weight:700;">
                                <div id="dispatch-actual-km-preview" style="font-size:11px; color:#475569; margin-top:4px;">Booked KM: —</div>
                            </div>
                            <button type="button" id="dispatch-complete-trip-btn" class="btn btn-accent" style="min-height:48px; padding:0 24px; font-size:14.5px; font-weight:800; border-radius:11px;">
                                <span class="material-symbols-outlined" aria-hidden="true" style="font-size:19px;">flag</span>
                                <span id="dispatch-complete-trip-label">Complete Trip &amp; Settle</span>
                            </button>
                        </div>

                        <!-- COMPLETED TRIP SUMMARY PANEL -->
                        <div id="dispatch-completed-card" style="display:none; background:#f0fdf4; border:1.5px solid #86efac; border-radius:14px; padding:18px; text-align:center;">
                            <div style="font-size:12px; font-weight:800; color:#15803d; text-transform:uppercase;">✓ Trip Completed &amp; Settled</div>
                            <p id="dispatch-completed-note" style="font-size:13px; color:#166534; margin:6px 0 14px;">Payout and collection details are recorded in your Payment History.</p>
                            <div style="display:flex; justify-content:center; flex-wrap:wrap; gap:10px;">
                                <button type="button" id="dispatch-completed-invoice-btn" class="btn btn-outline" style="min-height:44px;" onclick="openActiveDispatchTripInvoice()">
                                    <span class="material-symbols-outlined" aria-hidden="true" style="font-size:17px;">receipt_long</span>
                                    <span>View Trip Invoice</span>
                                </button>
                                <button type="button" class="btn btn-primary" style="min-height:44px;" onclick="switchTab('driver-wallet')">
                                    <span class="material-symbols-outlined" aria-hidden="true" style="font-size:17px;">account_balance_wallet</span>
                                    <span>View in Wallet &amp; Payment History</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ======================================================== -->
        <!-- TAB: DRIVER WALLET & PAYMENT HISTORY CONSOLE             -->
        <!-- ======================================================== -->
        @php
            $payHistoryData = $driverPaymentHistory ?? app(\App\Services\DriverPaymentHistoryService::class)->buildForDriver($driverProfile ?? null);
            $paySummary = $payHistoryData['summary'] ?? [];
            $tripPayRecords = $payHistoryData['trip_records'] ?? [];
            $ledgerRecords = $payHistoryData['transactions'] ?? [];
        @endphp
        <section id="tab-driver-wallet" class="tab-pane {{ $defaultTab === 'driver-wallet' ? 'active' : '' }}">
            <!-- Chauffeur Master Header & Navigation -->
            @include('partials.driver_header', ['activeDriverTab' => 'driver-wallet'])

            <div class="driver-panel-card animate-load stagger-2">
                <div class="driver-panel-card-header">
                    <div class="driver-bidding-title-group">
                        <span class="driver-header-icon-badge" aria-hidden="true">
                            <span class="material-symbols-outlined">account_balance_wallet</span>
                        </span>
                        <div>
                            <h2 class="driver-panel-card-title">
                                <span>Chauffeur Wallet &amp; Payment History</span>
                            </h2>
                            <p class="driver-panel-card-subtitle">Trip-wise payment parts, winning bid payouts, customer collections &amp; verified ledger settlements.</p>
                        </div>
                    </div>
                    <span class="admin-badge badge-success" style="font-size:11px;">IMPS Active</span>
                </div>

                <div class="driver-panel-card-body">
                    <!-- Uniform Hero Wallet + Metric Grid -->
                    <div class="driver-wallet-kpi-grid" style="margin-bottom:16px;">
                        <div class="driver-wallet-hero-cell">
                            <div class="driver-wallet-hero-top">
                                <span class="driver-wallet-hero-label">Available Wallet Balance</span>
                                <span class="driver-wallet-kyc-chip">KYC VERIFIED</span>
                            </div>
                            <div class="driver-wallet-hero-amount text-tabular" id="driver-wallet-bal-display">₹{{ number_format((float) ($paySummary['wallet_balance'] ?? ($driverProfile->wallet_balance ?? 0))) }}</div>
                            <div class="driver-wallet-hero-sub">Available for instant IMPS / UPI withdrawal</div>
                        </div>
                        <div class="auction-metric-cell driver-wallet-stat-cell">
                            <div class="auction-metric-label">Collected from Customers</div>
                            <div class="auction-metric-value" id="driver-wallet-collected-display" style="color:#0284c7;">₹{{ number_format((float) ($paySummary['total_driver_collected'] ?? 0)) }}</div>
                            <div class="cell-subtext">Cash / UPI received directly</div>
                        </div>
                        <div class="auction-metric-cell driver-wallet-stat-cell">
                            <div class="auction-metric-label">Total Bid / Trip Earnings</div>
                            <div class="auction-metric-value gold" id="driver-wallet-earnings-display">₹{{ number_format((float) ($paySummary['total_driver_earnings'] ?? 0)) }}</div>
                            <div class="cell-subtext">Earned across completed rides</div>
                        </div>
                        <div class="auction-metric-cell driver-wallet-stat-cell">
                            <div class="auction-metric-label">Completed Rides &amp; Rating</div>
                            <div class="auction-metric-value" id="driver-wallet-trips-display">{{ (int) ($paySummary['trips_count'] ?? ($driverProfile->trips_count ?? 0)) }} Trips</div>
                            <div class="cell-subtext">★{{ $paySummary['rating'] ?? ($driverProfile->rating ?? '4.90') }} top-rated partner</div>
                        </div>
                    </div>

                    @php
                        $payoutProfile = $payHistoryData['payout_profile'] ?? [];
                        $payoutReqs = $payHistoryData['payout_requests'] ?? [];
                        $dueSettlements = $payHistoryData['due_settlements'] ?? [];
                        $prefMethod = $payoutProfile['preferred_payout_method'] ?? ($driverProfile->preferred_payout_method ?? 'upi');
                        $hasUpiCfg = ! empty($payoutProfile['has_upi']);
                        $hasBankCfg = ! empty($payoutProfile['has_bank']);
                        $availWalletBal = (float) ($paySummary['wallet_balance'] ?? ($driverProfile->wallet_balance ?? 0));
                        $companyDueAmt = (float) ($paySummary['company_due_amount'] ?? max(0, -$availWalletBal));
                        $companyUpiId = $platformSettings['upi_id'] ?? 'intercitywheels@upi';
                        $companyUpiName = $platformSettings['upi_payee_name'] ?? 'Intercity Wheels';
                        $razorpayReadyForDue = ($platformSettings['razorpay_active'] ?? '0') === '1';
                    @endphp
                    <!-- Company Due Settlement Card (Shown when Wallet Balance < 0) -->
                    <div id="driver-company-due-card" style="display:{{ $companyDueAmt > 0 ? 'block' : 'none' }}; background:#fef2f2; border:1.5px solid #fca5a5; border-radius:12px; padding:16px; margin-bottom:18px;">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
                            <div style="display:flex; align-items:center; gap:10px;">
                                <span class="material-symbols-outlined" style="color:#dc2626; font-size:24px;">account_balance_wallet</span>
                                <div>
                                    <div style="font-weight:800; font-size:14px; color:#991b1b;">Company Due Payable: <span id="driver-company-due-amount-display">₹{{ number_format($companyDueAmt) }}</span></div>
                                    <div style="font-size:12px; color:#7f1d1d;">You collected more than your winning bid / payout on customer-pay trips. Pay the remaining company share via Gateway or Manual UPI.</div>
                                </div>
                            </div>
                        </div>

                        <form id="driver-due-settlement-form" onsubmit="submitDriverDueSettlement(event)" style="display:grid; gap:12px; accent-color:#0f172a;">
                            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:10px; align-items:end;">
                                <div class="form-group" style="margin-bottom:0;">
                                    <label class="form-label" for="driver-due-amount-input" style="font-size:11px; font-weight:700; color:#7f1d1d; text-transform:uppercase;">Amount to Pay Company (₹)</label>
                                    <input type="number" id="driver-due-amount-input" class="form-control" min="1" step="0.01" value="{{ $companyDueAmt > 0 ? $companyDueAmt : '' }}" style="min-height:42px; font-weight:800;" required oninput="updateDriverDueUpiLink()">
                                </div>
                                <fieldset style="border:0; padding:0; margin:0;">
                                    <legend style="font-size:11px; font-weight:700; color:#7f1d1d; text-transform:uppercase; margin-bottom:4px; padding:0;">Payment Mode</legend>
                                    <div style="display:flex; gap:8px; flex-wrap:wrap;">
                                        @if($razorpayReadyForDue)
                                        <label for="due-channel-gateway" style="display:flex; align-items:center; gap:6px; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; background:#ffffff; cursor:pointer; font-size:12.5px; min-height:42px; flex:1;">
                                            <input type="radio" id="due-channel-gateway" name="driver_due_channel" value="gateway" checked onchange="toggleDriverDueChannel()" style="width:16px; height:16px;">
                                            <span>Payment Gateway</span>
                                        </label>
                                        @endif
                                        <label for="due-channel-upi" style="display:flex; align-items:center; gap:6px; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; background:#ffffff; cursor:pointer; font-size:12.5px; min-height:42px; flex:1;">
                                            <input type="radio" id="due-channel-upi" name="driver_due_channel" value="upi_manual" {{ $razorpayReadyForDue ? '' : 'checked' }} onchange="toggleDriverDueChannel()" style="width:16px; height:16px;">
                                            <span>Manual UPI (QR / UTR)</span>
                                        </label>
                                    </div>
                                </fieldset>
                            </div>

                            <div id="driver-due-upi-box" class="driver-due-upi-box" style="display:{{ $razorpayReadyForDue ? 'none' : 'grid' }};">
                                <div id="driver-due-upi-qr" style="width:92px; height:92px; display:flex; align-items:center; justify-content:center; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px;"></div>
                                <div style="display:grid; gap:8px; min-width:0; width:100%;">
                                    <div style="display:flex; flex-wrap:wrap; align-items:center; gap:8px;">
                                        <span style="font-size:12px; color:#334155;">Company UPI ID: <strong id="driver-due-company-upi" style="font-family:monospace;">{{ $companyUpiId }}</strong></span>
                                        <a id="driver-due-upi-deep-link" href="upi://pay?pa={{ urlencode($companyUpiId) }}&pn={{ urlencode($companyUpiName) }}&am={{ $companyDueAmt }}&cu=INR" class="btn btn-xs btn-outline" style="min-height:30px; text-decoration:none;">
                                            <span class="material-symbols-outlined" style="font-size:14px;">open_in_new</span>
                                            <span>Open UPI App</span>
                                        </a>
                                    </div>
                                    <div class="form-group" style="margin-bottom:0;">
                                        <label class="form-label" for="driver-due-upi-utr" style="font-size:11px; font-weight:700; color:#475569;">12-Digit UPI UTR / Transaction Reference *</label>
                                        <input type="text" id="driver-due-upi-utr" class="form-control" placeholder="e.g. 432198765432" style="min-height:40px; font-family:monospace; text-transform:uppercase;">
                                    </div>
                                </div>
                            </div>

                            <div style="display:flex; justify-content:flex-end;">
                                <button type="submit" id="driver-due-submit-btn" class="btn btn-primary" style="min-height:44px; font-weight:800;">
                                    <span class="material-symbols-outlined" style="font-size:17px;">payments</span>
                                    <span>Pay Remaining Due to Company</span>
                                </button>
                            </div>
                        </form>
                    </div>

                    <!-- Request Payout Card (Deducts Wallet & Sends for Admin Approval) -->
                    <div style="background:#f8fafc; border:1px solid var(--outline); border-radius:12px; padding:14px 16px; margin-bottom:18px;">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
                            <div style="display:flex; align-items:center; gap:10px; min-width:0;">
                                <span class="material-symbols-outlined" style="color:var(--primary); font-size:22px; flex-shrink:0;">account_balance</span>
                                <div>
                                    <div style="font-weight:800; font-size:13.5px; color:var(--text-main);">Request Wallet Payout (Admin Approval Required)</div>
                                    <div id="driver-wallet-payout-dest-summary" class="cell-subtext">{{ $payoutProfile['summary_label'] ?? ($driverProfile ? $driverProfile->payoutSummaryLabel() : 'Configure UPI or Bank in Driver Profile') }}</div>
                                </div>
                            </div>
                            <button type="button" class="btn btn-xs btn-outline" onclick="switchTab('driver-profile')" style="min-height:32px;">
                                <span class="material-symbols-outlined" style="font-size:14px;">settings</span>
                                <span>Manage UPI / Bank in Profile</span>
                            </button>
                        </div>

                        <form id="driver-wallet-withdraw-form" onsubmit="submitDriverPayoutRequest(event)" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(210px, 1fr)); gap:10px; align-items:end; accent-color:#0f172a;">
                            <fieldset style="border:0; padding:0; margin:0;">
                                <legend style="font-size:11px; font-weight:700; color:#475569; text-transform:uppercase; margin-bottom:4px; padding:0;">Payout Method</legend>
                                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                                    <label for="withdraw-method-upi" style="display:flex; align-items:center; gap:6px; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; background:#ffffff; cursor:pointer; font-size:12.5px; min-height:42px; flex:1;">
                                        <input type="radio" id="withdraw-method-upi" name="driver_withdraw_method" value="upi" {{ $prefMethod === 'upi' ? 'checked' : '' }} style="width:16px; height:16px;">
                                        <span>UPI {{ $hasUpiCfg ? '('.($payoutProfile['payout_upi_id'] ?? '').')' : '(Not set)' }}</span>
                                    </label>
                                    <label for="withdraw-method-bank" style="display:flex; align-items:center; gap:6px; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; background:#ffffff; cursor:pointer; font-size:12.5px; min-height:42px; flex:1;">
                                        <input type="radio" id="withdraw-method-bank" name="driver_withdraw_method" value="bank" {{ $prefMethod === 'bank' ? 'checked' : '' }} style="width:16px; height:16px;">
                                        <span>Bank {{ $hasBankCfg ? '('.($payoutProfile['bank_name'] ?? 'Bank').')' : '(Not set)' }}</span>
                                    </label>
                                </div>
                            </fieldset>
                            <div class="form-group" style="margin-bottom:0;">
                                <label class="form-label" for="driver-withdraw-amount" style="font-size:11px; font-weight:700; color:#475569; text-transform:uppercase;">Amount (Min ₹100)</label>
                                <input type="number" id="driver-withdraw-amount" class="form-control" min="100" step="1" value="{{ $availWalletBal >= 100 ? (int) floor($availWalletBal) : '' }}" placeholder="Enter ₹ amount" style="min-height:42px; font-weight:700;" required>
                            </div>
                            <button type="submit" id="driver-payout-withdraw-btn" class="btn btn-primary" data-wallet-balance="{{ $availWalletBal }}" style="min-height:42px; justify-content:center; font-weight:800;">
                                <span class="material-symbols-outlined" style="font-size:16px;">payments</span>
                                <span>Submit Payout Request</span>
                            </button>
                        </form>
                    </div>

                    <!-- Payout Requests & Admin Approval Status -->
                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:8px;">
                        <div>
                            <span id="driver-payout-requests-caption" style="font-family:var(--font-display); font-weight:800; font-size:13.5px; color:var(--text-main);">Payout Requests &amp; Approval Status</span>
                            <div class="cell-subtext">Tracks wallet deduction, Admin approval, and Manual or Gateway API transfer reference</div>
                        </div>
                        <span class="cell-subtext" id="driver-payout-requests-count">{{ count($payoutReqs) }} requests</span>
                    </div>
                    <div tabindex="0" role="region" aria-labelledby="driver-payout-requests-caption" class="driver-responsive-table-wrap" style="margin-bottom:18px;">
                        <table class="admin-data-table admin-table-compact driver-responsive-table">
                            <caption>Driver payout requests and Admin processing status</caption>
                            <thead>
                                <tr>
                                    <th>Request Ref</th>
                                    <th>Destination</th>
                                    <th>Amount</th>
                                    <th>Status &amp; Mode</th>
                                    <th>Transaction Ref &amp; Notes</th>
                                </tr>
                            </thead>
                            <tbody id="driver-payout-requests-body">
                                @forelse($payoutReqs as $pr)
                                    <tr>
                                        <th>
                                            <div class="booking-ref-link">{{ $pr['payout_reference'] }}</div>
                                            <div class="cell-subtext">{{ $pr['requested_at_label'] ?? '—' }}</div>
                                        </th>
                                        <td data-col-label="Destination">
                                            <div class="cell-primary-text">{{ strtoupper($pr['payout_method'] ?? 'bank') }}</div>
                                            <div class="cell-subtext">{{ $pr['destination_summary'] }}</div>
                                        </td>
                                        <td data-col-label="Amount" class="text-tabular">
                                            <strong>₹{{ number_format((float) $pr['amount']) }}</strong>
                                        </td>
                                        <td data-col-label="Status & Mode">
                                            @if($pr['status'] === 'paid')
                                                <span class="admin-badge badge-success" style="font-size:10px;">PAID ({{ strtoupper($pr['payout_mode'] ?? 'manual') }})</span>
                                            @elseif($pr['status'] === 'rejected')
                                                <span class="admin-badge badge-danger" style="font-size:10px;">REJECTED &amp; REFUNDED</span>
                                            @else
                                                <span class="admin-badge badge-warning" style="font-size:10px;">PENDING ADMIN APPROVAL</span>
                                            @endif
                                        </td>
                                        <td data-col-label="Transaction Ref & Notes">
                                            @if(!empty($pr['transaction_reference']))
                                                <div class="cell-primary-text" style="font-family:monospace;">Ref: {{ $pr['transaction_reference'] }}</div>
                                            @endif
                                            <div class="cell-subtext">{{ $pr['admin_notes'] ?? ($pr['status'] === 'pending' ? 'Deducted from wallet; awaiting Admin review.' : 'Processed') }}</div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" style="text-align:center; padding:18px; color:var(--text-muted); font-size:12px;">
                                            No payout requests submitted yet. Save your UPI or Bank details in Profile and request a withdrawal above.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    <!-- Company Due Settlements History -->
                    <div id="driver-due-settlements-section" style="display:{{ count($dueSettlements) > 0 ? 'block' : 'none' }}; margin-bottom:18px;">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:8px;">
                            <div>
                                <span id="driver-due-settlements-caption" style="font-family:var(--font-display); font-weight:800; font-size:13.5px; color:var(--text-main);">Company Due Settlements</span>
                                <div class="cell-subtext">Payments submitted to clear negative wallet balances from excess customer collections</div>
                            </div>
                            <span class="cell-subtext" id="driver-due-settlements-count">{{ count($dueSettlements) }} records</span>
                        </div>
                        <div tabindex="0" role="region" aria-labelledby="driver-due-settlements-caption" class="driver-responsive-table-wrap">
                            <table class="admin-data-table admin-table-compact driver-responsive-table">
                                <caption>Driver company due settlement submissions</caption>
                                <thead>
                                    <tr>
                                        <th>Settlement Ref</th>
                                        <th>Channel &amp; UTR / Payment ID</th>
                                        <th>Amount</th>
                                        <th>Status</th>
                                        <th>Verification Notes</th>
                                    </tr>
                                </thead>
                                <tbody id="driver-due-settlements-body">
                                    @foreach($dueSettlements as $ds)
                                        <tr>
                                            <th>
                                                <div class="booking-ref-link">{{ $ds['settlement_reference'] }}</div>
                                                <div class="cell-subtext">{{ $ds['submitted_at_label'] ?? '—' }}</div>
                                            </th>
                                            <td data-col-label="Channel & Ref">
                                                <div class="cell-primary-text">{{ $ds['payment_channel'] === 'gateway' ? 'Payment Gateway' : 'Manual UPI' }}</div>
                                                <div class="cell-subtext" style="font-family:monospace;">{{ $ds['upi_utr'] ?: ($ds['razorpay_payment_id'] ?: '—') }}</div>
                                            </td>
                                            <td data-col-label="Amount" class="text-tabular"><strong>₹{{ number_format((float) $ds['amount']) }}</strong></td>
                                            <td data-col-label="Status">
                                                @if($ds['status'] === 'paid')
                                                    <span class="admin-badge badge-success" style="font-size:10px;">SETTLED &amp; CREDITED</span>
                                                @elseif($ds['status'] === 'rejected')
                                                    <span class="admin-badge badge-danger" style="font-size:10px;">REJECTED</span>
                                                @else
                                                    <span class="admin-badge badge-warning" style="font-size:10px;">PENDING VERIFICATION</span>
                                                @endif
                                            </td>
                                            <td data-col-label="Notes"><div class="cell-subtext">{{ $ds['admin_notes'] ?? 'Awaiting Admin verification' }}</div></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Trip-Wise Payment Parts & Bidding Breakdown -->
                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:8px;">
                        <div>
                            <span id="driver-trip-pay-caption" style="font-family:var(--font-display); font-weight:800; font-size:13.5px; color:var(--text-main);">Trip-Wise Payment Part Record</span>
                            <div class="cell-subtext">Shows your bidding amount, customer collections, online parts paid, and wallet reconciliation per trip</div>
                        </div>
                        <span class="cell-subtext" id="driver-trip-pay-count">{{ count($tripPayRecords) }} trips</span>
                    </div>
                    <div tabindex="0" role="region" aria-labelledby="driver-trip-pay-caption" class="driver-responsive-table-wrap" id="driver-trip-payment-history-wrap" style="margin-bottom:18px;">
                        <table class="admin-data-table admin-table-compact driver-responsive-table">
                            <caption>Trip-wise payment part records, bidding amount, and collections</caption>
                            <thead>
                                <tr>
                                    <th>Trip &amp; Mode</th>
                                    <th>Fare &amp; Bid Amount</th>
                                    <th>Payment Parts Received</th>
                                    <th>Clarification</th>
                                </tr>
                            </thead>
                            <tbody id="driver-trip-payment-history-body">
                                @forelse($tripPayRecords as $tr)
                                    <tr>
                                        <th>
                                            <div class="booking-ref-link">{{ $tr['booking_reference'] }}</div>
                                            <div class="cell-primary-text" style="font-size:12px;">{{ $tr['route_summary'] }}</div>
                                            <div class="cell-subtext">{{ $tr['payment_mode_label'] }} &bull; {{ $tr['status'] }}</div>
                                        </th>
                                        <td data-col-label="Fare & Bid Amount" class="text-tabular">
                                            <div class="cell-primary-text">Fare: ₹{{ number_format((float) $tr['total_fare']) }}</div>
                                            @if($tr['is_bid_won'] && $tr['bidding_amount'] !== null)
                                                <div style="margin-top:3px;">
                                                    <span class="admin-badge badge-success" style="font-size:9.5px; padding:1px 6px;">Winning Bid: ₹{{ number_format((float) $tr['bidding_amount']) }}</span>
                                                </div>
                                            @else
                                                <div class="cell-subtext">Standard Payout (90%): ₹{{ number_format((float) $tr['driver_payout']) }}</div>
                                            @endif
                                        </td>
                                        <td data-col-label="Payment Parts Received">
                                            <div class="driver-part-pills">
                                                <span class="driver-part-chip">
                                                    <span>Online to Platform</span>
                                                    <strong>₹{{ number_format((float) $tr['platform_received_amount']) }}</strong>
                                                </span>
                                                @if((float) $tr['driver_collected_amount'] > 0)
                                                    <span class="driver-part-chip is-collected">
                                                        <span>Collected by You</span>
                                                        <strong>₹{{ number_format((float) $tr['driver_collected_amount']) }}</strong>
                                                    </span>
                                                @elseif((float) $tr['pending_driver_collection'] > 0)
                                                    <span class="driver-part-chip is-debit">
                                                        <span>Due from Customer</span>
                                                        <strong>₹{{ number_format((float) $tr['pending_driver_collection']) }}</strong>
                                                    </span>
                                                @endif
                                                @if($tr['status'] === 'Completed')
                                                    @if((float) $tr['wallet_credited_part'] > 0)
                                                        <span class="driver-part-chip is-credit">
                                                            <span>Wallet Credited</span>
                                                            <strong>+₹{{ number_format((float) $tr['wallet_credited_part']) }}</strong>
                                                        </span>
                                                    @elseif((float) $tr['wallet_debited_part'] > 0)
                                                        <span class="driver-part-chip is-debit">
                                                            <span>Platform Margin Settled</span>
                                                            <strong>-₹{{ number_format((float) $tr['wallet_debited_part']) }}</strong>
                                                        </span>
                                                    @else
                                                        <span class="driver-part-chip">
                                                            <span>Wallet Adjustment</span>
                                                            <strong>₹0 (Exact Match)</strong>
                                                        </span>
                                                    @endif
                                                    <span class="driver-part-chip is-collected">
                                                        <span>Total Part Received</span>
                                                        <strong>₹{{ number_format((float) $tr['total_received_by_driver']) }}</strong>
                                                    </span>
                                                @endif
                                            </div>
                                        </td>
                                        <td data-col-label="Clarification" style="max-width:290px;">
                                            <div style="font-size:11.5px; color:#334155; line-height:1.45;">{{ $tr['clarification'] }}</div>
                                            @if(!empty($tr['driver_collected_at_label']))
                                                <div class="cell-subtext" style="margin-top:4px; color:#15803d;">Collected on {{ $tr['driver_collected_at_label'] }}</div>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="4" style="text-align:center; padding:22px; color:var(--text-muted); font-size:12px;">
                                            Trip-wise payment parts, bid amounts, and customer collections will appear here once trips are assigned or completed.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    <!-- Recent Wallet Ledger Table -->
                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:8px;">
                        <div>
                            <span id="driver-ledger-caption" style="font-family:var(--font-display); font-weight:800; font-size:13.5px; color:var(--text-main);">Transaction Ledger &amp; Settlement Record</span>
                            <div class="cell-subtext">Audit log of every credit, platform margin settlement, and bank withdrawal</div>
                        </div>
                        <span class="cell-subtext" id="driver-wallet-ledger-count">{{ count($ledgerRecords) }} latest entries</span>
                    </div>
                    <div tabindex="0" role="region" aria-labelledby="driver-ledger-caption" class="driver-responsive-table-wrap">
                        <table class="admin-data-table admin-table-compact driver-responsive-table">
                            <caption>Wallet transaction ledger with trip clarification and running balance</caption>
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Transaction Record &amp; Clarification</th>
                                    <th>Type</th>
                                    <th style="text-align:right;">Amount</th>
                                    <th style="text-align:right;">Balance After</th>
                                </tr>
                            </thead>
                            <tbody id="driver-wallet-ledger-body">
                                @forelse($ledgerRecords as $wt)
                                    @php
                                        $wtType = $wt['type'] ?? 'credit';
                                        $wtAmount = (float) ($wt['amount'] ?? 0);
                                        $tb = $wt['trip_breakdown'] ?? null;
                                    @endphp
                                    <tr>
                                        <th>
                                            <div class="cell-primary-text">{{ $wt['date_label'] ?? '—' }}</div>
                                            <div class="cell-subtext">{{ $wt['time_label'] ?? '' }}</div>
                                        </th>
                                        <td data-col-label="Transaction Record & Clarification">
                                            <div class="cell-primary-text">
                                                {{ $wt['reason_label'] ?? 'Transaction' }}
                                                @if(!empty($wt['booking_reference']))
                                                    &bull; <span class="booking-ref-link">{{ $wt['booking_reference'] }}</span>
                                                @endif
                                            </div>
                                            <div class="cell-subtext" style="color:#334155; margin-top:2px; line-height:1.4;">{{ $wt['description'] ?? 'Wallet settlement' }}</div>
                                            @if($tb)
                                                <div class="cell-subtext" style="margin-top:3px; font-size:10.5px; color:#64748b;">
                                                    {{ $tb['route_summary'] }} &bull;
                                                    Fare: ₹{{ number_format((float) $tb['total_fare']) }} &bull;
                                                    {{ $tb['is_bid_won'] ? 'Your Bid' : 'Payout' }}: ₹{{ number_format((float) $tb['driver_payout']) }}
                                                    @if((float) $tb['driver_collected_amount'] > 0)
                                                        &bull; Collected: ₹{{ number_format((float) $tb['driver_collected_amount']) }}
                                                    @endif
                                                </div>
                                            @endif
                                        </td>
                                        <td data-col-label="Type">
                                            <span class="admin-badge {{ $wtAmount == 0.0 ? 'badge-info' : ($wtType === 'credit' ? 'badge-success' : 'badge-warning') }}" style="font-size:10px;">
                                                {{ $wtAmount == 0.0 ? 'SETTLED' : strtoupper($wtType) }}
                                            </span>
                                        </td>
                                        <td data-col-label="Amount" style="text-align:right;" class="text-tabular">
                                            <strong style="color:{{ $wtAmount == 0.0 ? '#0284c7' : ($wtType === 'credit' ? 'var(--success)' : 'var(--danger)') }};">
                                                {{ $wtAmount == 0.0 ? '₹0' : (($wtType === 'credit' ? '+' : '-').'₹'.number_format($wtAmount)) }}
                                            </strong>
                                        </td>
                                        <td data-col-label="Balance After" style="text-align:right;" class="text-tabular">
                                            <span class="cell-primary-text">₹{{ number_format((float) ($wt['balance_after'] ?? 0)) }}</span>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" style="text-align:center; padding:22px; color:var(--text-muted); font-size:12px;">
                                            Completed trip payouts, customer collection settlements, and bank withdrawals will appear here.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>

        <!-- ======================================================== -->
        <!-- TAB: DRIVER PROFILE & FLEET CONFIGURATION               -->
        <!-- ======================================================== -->
        <section id="tab-driver-profile" class="tab-pane {{ $defaultTab === 'driver-profile' ? 'active' : '' }}">
            <!-- Chauffeur Master Header & Navigation -->
            @include('partials.driver_header', ['activeDriverTab' => 'driver-profile'])

            <div style="display:grid; grid-template-columns: 1fr 1.6fr; gap:18px; margin-bottom:20px;" class="driver-profile-grid">
                <!-- Chauffeur Identity & Details Card -->
                <div class="driver-panel-card animate-load stagger-2">
                    <div class="driver-panel-card-header">
                        <div>
                            <h3 class="driver-panel-card-title">
                                <span class="material-symbols-outlined" style="color:var(--primary); font-size:20px;">account_circle</span>
                                <span>Chauffeur Identity & Profile</span>
                            </h3>
                            <p class="driver-panel-card-subtitle">Official details shared with passengers upon confirmation</p>
                        </div>
                        <button type="button" class="btn btn-sm btn-outline-gold" onclick="openDriverEditProfileModal()">
                            <span class="material-symbols-outlined" style="font-size:14px;">edit</span>
                            <span>Edit Profile</span>
                        </button>
                    </div>

                    <div class="driver-panel-card-body">
                        <div style="display:flex; align-items:center; gap:14px; padding-bottom:14px; margin-bottom:14px; border-bottom:1px solid var(--outline-light);">
                            <div class="driver-avatar-display" style="font-size:36px; width:60px; height:60px; border-radius:50%; background:linear-gradient(135deg, rgba(212,155,76,0.2) 0%, rgba(212,155,76,0.05) 100%); border:2px solid var(--primary); display:flex; align-items:center; justify-content:center; overflow:hidden; flex-shrink:0; cursor:pointer;" onclick="openDriverEditProfileModal()" title="Click to Change Avatar">
                                @include('partials.avatar', ['avatar' => $driverProfile->avatar ?? null, 'fallback' => '👨🏽‍✈️', 'alt' => $driverProfile->name ?? 'Driver'])
                            </div>
                            <div style="min-width:0;">
                                <h4 class="driver-name-display" style="font-size:16px; font-weight:800; color:var(--text-main); margin:0 0 4px;">
                                    {{ $driverProfile->name ?? 'Ramesh Patil' }}
                                </h4>
                                <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap; margin-bottom:5px;">
                                    <span class="admin-badge badge-success" style="font-size:10px;">VERIFIED PARTNER</span>
                                    <span class="admin-badge badge-primary" style="font-size:10px;">EXP: 7+ YRS</span>
                                </div>
                                <div style="font-size:12px; color:var(--text-muted); display:flex; align-items:center; gap:4px;">
                                    <span class="material-symbols-outlined" style="font-size:15px; color:#94a3b8;">call</span>
                                    <span class="driver-phone-display" style="font-weight:600; color:var(--text-main);">{{ $driverProfile->phone ?? '+91 98765 43210' }}</span>
                                </div>
                            </div>
                        </div>

                        <div class="driver-details-grid">
                            @php
                                $driverAccountUser = Auth::user();
                                $driverEmailVerified = $driverAccountUser && $driverAccountUser->email_verified_at !== null;
                            @endphp
                            <div class="driver-details-row" style="align-items:center;">
                                <span class="driver-details-label">Account Email</span>
                                <span class="driver-details-value" style="display:flex; align-items:center; gap:6px; flex-wrap:wrap; justify-content:flex-end;">
                                    <span id="driver-profile-email-display">{{ $driverAccountUser?->email ?? 'Not set' }}</span>
                                    <span id="driver-email-verify-badge" class="admin-badge {{ $driverEmailVerified ? 'badge-success' : 'badge-warning' }}" style="font-size:9.5px; padding:1px 7px;">
                                        {{ $driverEmailVerified ? '✓ Verified (Once)' : '⚠ Unverified' }}
                                    </span>
                                    <button type="button" id="driver-email-verify-btn" class="btn btn-xs btn-outline" onclick="sendAccountVerificationEmail()" style="font-size:10px; padding:2px 7px; display:{{ $driverEmailVerified ? 'none' : 'inline-flex' }};">
                                        Verify Once
                                    </button>
                                </span>
                            </div>
                            <div class="driver-details-row">
                                <span class="driver-details-label">Primary Vehicle</span>
                                <span class="driver-details-value driver-vehicle-display">{{ $driverProfile->vehicle_model ?? 'Toyota Innova Crysta' }}</span>
                            </div>
                            <div class="driver-details-row">
                                <span class="driver-details-label">Registration Plate</span>
                                <span class="driver-details-value driver-plate-display" style="font-family:monospace; color:var(--gold-dark);">{{ $driverProfile->vehicle_plate ?? 'MH 12 QX 4920' }}</span>
                            </div>
                            <div class="driver-details-row">
                                <span class="driver-details-label">Driving Licence No.</span>
                                <span class="driver-details-value driver-licence-display" id="driver-profile-licence-display" style="font-family:monospace; color:#0f172a;">{{ $driverProfile?->driving_licence_number ?: 'Not added' }}</span>
                            </div>
                            <div class="driver-details-row">
                                <span class="driver-details-label">Fleet Category</span>
                                <span class="driver-details-value driver-category-display" style="text-transform:uppercase;">{{ $driverProfile->fleet_category ?? 'SUV' }}</span>
                            </div>
                            <div class="driver-details-row">
                                <span class="driver-details-label">Operating Hub / City</span>
                                <span class="driver-details-value driver-city-display">{{ $driverProfile->city ?? 'Pune & Mumbai Hub' }}</span>
                            </div>
                            <div class="driver-details-row">
                                <span class="driver-details-label">Rating &amp; Trips</span>
                                <span class="driver-details-value" style="color:var(--gold-dark);">★{{ $driverProfile->rating ?? '4.90' }} <span style="color:var(--text-muted); font-weight:500;">({{ $driverProfile->trips_count ?? 840 }} Trips)</span></span>
                            </div>
                            <div class="driver-details-row">
                                <span class="driver-details-label">Payout Destination</span>
                                <span class="driver-details-value" id="driver-profile-payout-summary">{{ $driverProfile ? $driverProfile->payoutSummaryLabel() : 'Not configured' }}</span>
                            </div>
                            <div class="driver-details-row" style="align-items:center;">
                                <span class="driver-details-label">Duty Status</span>
                                <button type="button" class="driver-duty-toggle-pill {{ ($driverProfile->is_online ?? true) ? 'online' : 'offline' }} driver-duty-pill-toggle" onclick="toggleDriverDutyStatus()" style="cursor:pointer; border:none;">
                                    <span class="status-indicator-dot {{ ($driverProfile->is_online ?? true) ? 'bg-success' : 'bg-secondary' }} driver-duty-dot"></span>
                                    <span class="driver-duty-text">{{ ($driverProfile->is_online ?? true) ? 'Duty Online' : 'Off Duty' }}</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Right Column: Registered Fleet & Vehicle Management -->
                <div style="display:flex; flex-direction:column; gap:16px;">
                    <!-- Registered Vehicles Card -->
                    <div class="driver-panel-card animate-load stagger-3" style="margin-bottom:0;">
                        <div class="driver-panel-card-header">
                            <div>
                                <h3 class="driver-panel-card-title">
                                    <span class="material-symbols-outlined" style="color:var(--primary); font-size:20px;">garage</span>
                                    <span>Registered Fleet &amp; Vehicles</span>
                                </h3>
                                <p class="driver-panel-card-subtitle">Manage approved cabs and submit additional vehicles for verification</p>
                            </div>
                            <button type="button" class="btn btn-sm btn-primary" onclick="openDriverListVehicleModal()">
                                <span class="material-symbols-outlined" style="font-size:14px;">add</span>
                                <span>Add New Vehicle</span>
                            </button>
                        </div>

                        <div class="driver-panel-card-body">
                            <div class="driver-fleet-preview-grid" id="driver-profile-vehicles-grid">
                                @forelse($driverMyVehicles as $v)
                                    <div class="driver-compact-item-card">
                                        <div style="min-width:0; flex:1;">
                                            <div style="font-weight:700; font-size:13px; color:var(--text-main); white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">{{ $v->vehicle_model }}</div>
                                            <div style="font-size:11.5px; color:var(--text-muted); margin-top:2px; display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                                <span style="font-family:monospace; font-weight:700; color:var(--gold-dark);">{{ $v->vehicle_plate }}</span>
                                                @if($v->status === 'Approved')
                                                    <span class="admin-badge badge-success" style="font-size:10px; padding:2px 7px;">Approved</span>
                                                @elseif($v->status === 'Pending')
                                                    <span class="admin-badge badge-warning" style="font-size:10px; padding:2px 7px;">Pending</span>
                                                @else
                                                    <span class="admin-badge badge-danger" style="font-size:10px; padding:2px 7px;">Rejected</span>
                                                @endif
                                            </div>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-outline driver-item-details-btn"
                                            onclick='openDriverVehicleDetails(@json($v))'>
                                            <span>Details</span>
                                        </button>
                                    </div>
                                @empty
                                    <div style="grid-column:1 / -1; text-align:center; padding:24px 16px; color:var(--text-muted); font-size:12.5px;">
                                        No cars listed yet. Click <strong>&ldquo;Add New Vehicle&rdquo;</strong> to register your first vehicle.
                                    </div>
                                @endforelse
                            </div>
                        </div>
                    </div>

                    <!-- Driver Payout Collection Methods (UPI & Bank Account) -->
                    <div class="driver-panel-card animate-load stagger-3" style="margin-bottom:0;" id="driver-payout-profile-card">
                        <div class="driver-panel-card-header">
                            <div>
                                <h3 class="driver-panel-card-title">
                                    <span class="material-symbols-outlined" style="color:var(--primary); font-size:20px;">account_balance</span>
                                    <span>Payout Collection Details (UPI &amp; Bank Account)</span>
                                </h3>
                                <p class="driver-panel-card-subtitle">Configure how you receive wallet payouts via UPI or Banking System</p>
                            </div>
                            <span class="admin-badge badge-info" style="font-size:10.5px;">Required for Withdrawals</span>
                        </div>

                        <div class="driver-panel-card-body">
                            <form id="driver-payout-settings-form" onsubmit="saveDriverPayoutDetails(event)" style="accent-color:#0f172a;">
                                @php $drvPrefPay = $driverProfile->preferred_payout_method ?? 'upi'; @endphp
                                <fieldset style="border:0; padding:0; margin:0 0 12px 0;">
                                    <legend style="font-size:11.5px; font-weight:700; color:#334155; text-transform:uppercase; margin-bottom:6px; padding:0;">Preferred Payout Method</legend>
                                    <div style="display:flex; gap:10px; flex-wrap:wrap;">
                                        <label for="driver-pref-upi" style="display:flex; align-items:center; gap:8px; padding:8px 12px; border:1px solid #cbd5e1; border-radius:8px; background:#f8fafc; cursor:pointer; font-size:13px; min-height:42px;">
                                            <input type="radio" id="driver-pref-upi" name="driver_pref_payout_method" value="upi" {{ $drvPrefPay === 'upi' ? 'checked' : '' }} style="width:17px; height:17px;">
                                            <span><strong>UPI Transfer</strong> (Instant VPA)</span>
                                        </label>
                                        <label for="driver-pref-bank" style="display:flex; align-items:center; gap:8px; padding:8px 12px; border:1px solid #cbd5e1; border-radius:8px; background:#f8fafc; cursor:pointer; font-size:13px; min-height:42px;">
                                            <input type="radio" id="driver-pref-bank" name="driver_pref_payout_method" value="bank" {{ $drvPrefPay === 'bank' ? 'checked' : '' }} style="width:17px; height:17px;">
                                            <span><strong>Bank Account</strong> (IMPS / NEFT)</span>
                                        </label>
                                    </div>
                                </fieldset>

                                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(210px, 1fr)); gap:12px; padding:12px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; margin-bottom:12px;">
                                    <div class="form-group" style="margin-bottom:0;">
                                        <label class="form-label" for="driver-payout-upi-id">Driver UPI ID (VPA)</label>
                                        <input type="text" id="driver-payout-upi-id" class="form-control" value="{{ $driverProfile->payout_upi_id ?? '' }}" placeholder="e.g. ramesh@okicici" autocomplete="off" autocapitalize="none" spellcheck="false">
                                    </div>
                                    <div class="form-group" style="margin-bottom:0;">
                                        <label class="form-label" for="driver-payout-upi-name">UPI Registered Name</label>
                                        <input type="text" id="driver-payout-upi-name" class="form-control" value="{{ $driverProfile->payout_upi_name ?? '' }}" placeholder="Name shown in UPI app">
                                    </div>
                                </div>

                                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:12px; padding:12px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; margin-bottom:14px;">
                                    <div class="form-group" style="margin-bottom:0;">
                                        <label class="form-label" for="driver-bank-holder">Bank Account Holder Name</label>
                                        <input type="text" id="driver-bank-holder" class="form-control" value="{{ $driverProfile->bank_account_holder ?? '' }}" placeholder="Full name as in bank">
                                    </div>
                                    <div class="form-group" style="margin-bottom:0;">
                                        <label class="form-label" for="driver-bank-name">Bank Name</label>
                                        <input type="text" id="driver-bank-name" class="form-control" value="{{ $driverProfile->bank_name ?? '' }}" placeholder="e.g. HDFC Bank / SBI">
                                    </div>
                                    <div class="form-group" style="margin-bottom:0;">
                                        <label class="form-label" for="driver-bank-account">Account Number</label>
                                        <input type="text" id="driver-bank-account" class="form-control" value="{{ $driverProfile->bank_account_number ?? '' }}" placeholder="Bank account number" inputmode="numeric" autocomplete="off">
                                    </div>
                                    <div class="form-group" style="margin-bottom:0;">
                                        <label class="form-label" for="driver-bank-ifsc">IFSC Code</label>
                                        <input type="text" id="driver-bank-ifsc" class="form-control" maxlength="11" value="{{ $driverProfile->bank_ifsc ?? '' }}" placeholder="e.g. HDFC0001029" style="text-transform:uppercase; font-family:monospace;" autocapitalize="characters" spellcheck="false">
                                    </div>
                                </div>

                                <div style="display:flex; justify-content:flex-end;">
                                    <button type="submit" id="driver-save-payout-btn" class="btn btn-primary btn-sm" style="min-height:40px;">
                                        <span class="material-symbols-outlined" style="font-size:16px;">save</span>
                                        <span>Save Payout Settings</span>
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <!-- Chauffeur Documents & Guidelines Card -->
                    <div class="driver-panel-card animate-load stagger-4" style="margin-bottom:0;">
                        <div class="driver-panel-card-header">
                            <div>
                                <h4 class="driver-panel-card-title" style="font-size:14.5px;">
                                    <span class="material-symbols-outlined" style="color:var(--primary); font-size:18px;">verified_user</span>
                                    <span>Chauffeur Standards &amp; Compliance</span>
                                </h4>
                                <p class="driver-panel-card-subtitle">Active license, permit verification &amp; punctuality benchmarks</p>
                            </div>
                            <span class="admin-badge badge-success" style="font-size:10.5px;">Compliant</span>
                        </div>
                        <div class="driver-panel-card-body">
                            <div class="auction-metrics-grid">
                                <div class="auction-metric-cell">
                                    <div class="auction-metric-label">Commercial License</div>
                                    <div class="auction-metric-value success" style="font-size:14px;">✓ Verified Active</div>
                                    <div class="driver-licence-compliance-display" style="font-size:11px; font-family:monospace; color:#475569; margin-top:2px;">{{ $driverProfile?->driving_licence_number ?: 'Not added' }}</div>
                                </div>
                                <div class="auction-metric-cell">
                                    <div class="auction-metric-label">Vehicle Permit</div>
                                    <div class="auction-metric-value success" style="font-size:14px;">✓ All India Tourist Permit</div>
                                </div>
                                <div class="auction-metric-cell">
                                    <div class="auction-metric-label">Punctuality Score</div>
                                    <div class="auction-metric-value gold" style="font-size:14px;">★ 99.4% On-time</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
        @endif

        @if($userRole === 'admin')
        <!-- ======================================================== -->
        <!-- TAB 4: BOOTSTRAP ADMIN 3 / ADMINLTE 3 SIDE PANEL & PORTAL -->
        <!-- ======================================================== -->
        <section id="tab-admin" class="tab-pane {{ $defaultTab === 'admin' ? 'active' : '' }}" style="width:100%; max-width:100%; margin:0; padding:0;">
            <div class="adminlte-wrapper" id="admin-lte-app" style="width:100%; max-width:100%; margin:0; border-radius:0; border:none; border-top:1px solid rgba(255,255,255,0.08);">
                <!-- Mobile Backdrop Overlay (Tap to close sidebar on mobile/tablet) -->
                <div class="admin-sidebar-overlay" id="admin-sidebar-overlay" onclick="toggleAdminSidebar(false)"></div>

                <!-- AdminLTE 3 Side Panel -->
                <aside class="admin-sidebar" id="admin-sidebar">
                    <!-- Brand Link / Logo -->
                    <div class="admin-sidebar-brand">
                        <a href="{{ url('/') }}" class="admin-brand-content" style="text-decoration:none; color:inherit;">
                            <img src="{{ asset('assets/logo.jpg') }}" alt="Intercity Wheels Logo" class="admin-brand-img">
                            <div class="admin-brand-text">
                                <span class="admin-brand-title">Intercity</span>                                
                            </div>
                        </a>
                        <button type="button" class="admin-sidebar-close-btn" onclick="toggleAdminSidebar(false)" aria-label="Close Sidebar">
                            <span class="material-symbols-outlined">close</span>
                        </button>
                    </div>

                    <!-- User Panel -->
                    <div class="admin-user-panel">
                        <div class="admin-user-avatar">
                            <span>👨🏻‍💼</span>
                            <span class="admin-online-badge"></span>
                        </div>
                        <div class="admin-user-info">
                            <span class="admin-user-name" id="admin-panel-user-name">{{ $currentUser ? $currentUser->name : 'Platform Admin' }}</span>
                            <span class="admin-user-role">Super Admin • Online</span>
                        </div>
                    </div>

                    <!-- Sidebar Search -->
                    <div class="admin-sidebar-search">
                        <div class="admin-search-wrapper">
                            <span class="material-symbols-outlined admin-search-icon">search</span>
                            <input type="text" placeholder="Search navigation..." id="admin-menu-search" oninput="filterAdminMenu(this.value)">
                        </div>
                    </div>

                    <!-- Sidebar Navigation Menu -->
                    <nav class="admin-sidebar-nav">
                        <ul class="admin-nav-list" id="admin-nav-list">
                            <!-- 1. MAIN OVERVIEW -->
                            <li class="admin-nav-header">MAIN OVERVIEW</li>
                            <li class="admin-nav-item">
                                <a href="javascript:void(0)" class="admin-nav-link active" data-section="dashboard" onclick="switchAdminSection('dashboard')">
                                    <span class="material-symbols-outlined admin-nav-icon">dashboard</span>
                                    <span class="admin-nav-text">Dashboard</span>
                                    <span class="admin-nav-badge badge-gold">KPI</span>
                                </a>
                            </li>

                            <!-- 2. BOOKINGS & DISPATCH -->
                            <li class="admin-nav-item admin-nav-group" data-nav-group="dispatch">
                                <a href="javascript:void(0)" class="admin-nav-link admin-nav-parent" onclick="toggleAdminNavGroup('dispatch')">
                                    <span class="material-symbols-outlined admin-nav-icon">receipt_long</span>
                                    <span class="admin-nav-text">Bookings &amp; Dispatch</span>
                                    <span class="material-symbols-outlined admin-nav-chevron" id="admin-chevron-dispatch" style="font-size:17px; margin-left:auto; transition:transform 0.2s; transform:rotate(180deg);">expand_more</span>
                                </a>
                                <ul id="admin-subnav-dispatch" class="admin-nav-sublist" style="list-style:none; padding:4px 0 6px 26px; margin:0; display:flex; flex-direction:column; gap:2px;">
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="bookings" onclick="switchAdminSection('bookings')" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">receipt_long</span>
                                            <span class="admin-nav-text">Bookings Management</span>
                                            <span class="admin-nav-badge badge-primary" id="admin-badge-bookings-count">{{ count($recentBookings) }}</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="bidding" onclick="switchAdminSection('bidding')" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">gavel</span>
                                            <span class="admin-nav-text">Driver Bidding</span>
                                            <span class="admin-nav-badge badge-gold">Auction</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="booking-types" onclick="switchAdminSection('booking-types')" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">category</span>
                                            <span class="admin-nav-text">Booking Types &amp; Packages</span>
                                            <span class="admin-nav-badge badge-gold">4 Types</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="workflow" onclick="switchAdminSection('workflow')" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">linear_scale</span>
                                            <span class="admin-nav-text">Trip Pipeline Stages</span>
                                            <span class="admin-nav-badge badge-info">{{ count($workflowStages) }} Stages</span>
                                        </a>
                                    </li>
                                </ul>
                            </li>

                            <!-- 3. FLEET & CAR TYPES -->
                            @php $pendingVehiclesCount = $driverVehicles->where('status', 'Pending')->count(); @endphp
                            <li class="admin-nav-item admin-nav-group" data-nav-group="fleet">
                                <a href="javascript:void(0)" class="admin-nav-link admin-nav-parent" onclick="toggleAdminNavGroup('fleet')">
                                    <span class="material-symbols-outlined admin-nav-icon">directions_car</span>
                                    <span class="admin-nav-text">Fleet &amp; Vehicles</span>
                                    <span class="material-symbols-outlined admin-nav-chevron" id="admin-chevron-fleet" style="font-size:17px; margin-left:auto; transition:transform 0.2s;">expand_more</span>
                                </a>
                                <ul id="admin-subnav-fleet" class="admin-nav-sublist" style="list-style:none; padding:4px 0 6px 26px; margin:0; display:none; flex-direction:column; gap:2px;">
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="car-types" onclick="switchAdminSection('car-types')" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">directions_car</span>
                                            <span class="admin-nav-text">Car Types & Fleet Setup</span>
                                            <span class="admin-nav-badge badge-primary" id="admin-badge-car-types-count">{{ count($allCarTypes ?? []) }} Types</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="fleet" onclick="switchAdminSection('fleet')" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">local_taxi</span>
                                            <span class="admin-nav-text">Drivers &amp; Bidding Marketplace</span>
                                            <span class="admin-nav-badge badge-success">{{ count($drivers) }} Online</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="vehicles" onclick="switchAdminSection('vehicles')" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">no_crash</span>
                                            <span class="admin-nav-text">Driver Vehicles &amp; Approvals</span>
                                            @if($pendingVehiclesCount > 0)
                                                <span class="admin-nav-badge badge-danger" id="admin-badge-pending-vehicles">{{ $pendingVehiclesCount }} Pending</span>
                                            @else
                                                <span class="admin-nav-badge badge-success" id="admin-badge-pending-vehicles">{{ count($driverVehicles) }} Cars</span>
                                            @endif
                                        </a>
                                    </li>
                                </ul>
                            </li>

                            <!-- 4. NETWORK & ROUTES -->
                            @php $pendingDiscoveredCount = ($discoveredLocations ?? collect())->where('approval_status', 'pending')->count(); @endphp
                            <li class="admin-nav-item admin-nav-group" data-nav-group="network">
                                <a href="javascript:void(0)" class="admin-nav-link admin-nav-parent" onclick="toggleAdminNavGroup('network')">
                                    <span class="material-symbols-outlined admin-nav-icon">alt_route</span>
                                    <span class="admin-nav-text">Network &amp; Routes</span>
                                    <span class="material-symbols-outlined admin-nav-chevron" id="admin-chevron-network" style="font-size:17px; margin-left:auto; transition:transform 0.2s;">expand_more</span>
                                </a>
                                <ul id="admin-subnav-network" class="admin-nav-sublist" style="list-style:none; padding:4px 0 6px 26px; margin:0; display:none; flex-direction:column; gap:2px;">
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="cab-routes" onclick="switchAdminSection('cab-routes')" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">alt_route</span>
                                            <span class="admin-nav-text">Outstation Cab Routes</span>
                                            <span class="admin-nav-badge badge-primary" id="admin-badge-cab-routes-count">{{ count($allCabRoutes) }}</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="locations" onclick="switchAdminSection('locations')" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">pin_drop</span>
                                            <span class="admin-nav-text">Service Locations &amp; Hubs</span>
                                            <span class="admin-nav-badge badge-primary" id="admin-badge-locations-count">{{ count($serviceLocations) }}</span>
                                            <span class="admin-nav-badge" id="admin-badge-discovered-pending" style="background:#f59e0b; color:#fff; margin-left:4px; {{ $pendingDiscoveredCount > 0 ? '' : 'display:none;' }}" title="Beyond-region cities pending approval">{{ $pendingDiscoveredCount }}</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="berth-routes" onclick="switchAdminSection('berth-routes')" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">directions_bus</span>
                                            <span class="admin-nav-text">Berth Routes &amp; Schedules</span>
                                            <span class="admin-nav-badge badge-info" id="admin-badge-berth-routes-count">{{ count($berthRoutes) }}</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="berth-layouts" onclick="switchAdminSection('berth-layouts')" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">airline_seat_recline_extra</span>
                                            <span class="admin-nav-text">Berth &amp; Seat Layouts</span>
                                            <span class="admin-nav-badge badge-gold" id="admin-badge-berths-count">{{ count($allSeatLayouts) }}</span>
                                        </a>
                                    </li>
                                </ul>
                            </li>

                            <!-- 5. PRICING & FINANCIALS -->
                            @php $pendingPayoutsCount = ($adminPayoutRequests ?? collect())->where('status', 'pending')->count(); @endphp
                            <li class="admin-nav-item admin-nav-group" data-nav-group="financials">
                                <a href="javascript:void(0)" class="admin-nav-link admin-nav-parent" onclick="toggleAdminNavGroup('financials')">
                                    <span class="material-symbols-outlined admin-nav-icon">currency_rupee</span>
                                    <span class="admin-nav-text">Pricing &amp; Financials</span>
                                    <span class="material-symbols-outlined admin-nav-chevron" id="admin-chevron-financials" style="font-size:17px; margin-left:auto; transition:transform 0.2s;">expand_more</span>
                                </a>
                                <ul id="admin-subnav-financials" class="admin-nav-sublist" style="list-style:none; padding:4px 0 6px 26px; margin:0; display:none; flex-direction:column; gap:2px;">
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="pricing" onclick="switchAdminSection('pricing')" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">currency_rupee</span>
                                            <span class="admin-nav-text">Fares &amp; Surcharges</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="coupons" onclick="switchAdminSection('coupons')" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">local_offer</span>
                                            <span class="admin-nav-text">Coupons &amp; Promotions</span>
                                            <span class="admin-nav-badge badge-gold" id="admin-badge-coupons-count">{{ count($allCoupons ?? $coupons ?? []) }}</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="payouts" onclick="switchAdminSection('payouts'); loadAdminPayoutRequests();" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">account_balance_wallet</span>
                                            <span class="admin-nav-text">Driver Payout Approvals</span>
                                            <span class="admin-nav-badge {{ $pendingPayoutsCount > 0 ? 'badge-danger' : 'badge-success' }}" id="admin-badge-pending-payouts">{{ $pendingPayoutsCount }} Pending</span>
                                        </a>
                                    </li>
                                </ul>
                            </li>

                            <!-- 6. USERS & FORM SETUP -->
                            <li class="admin-nav-item admin-nav-group" data-nav-group="users">
                                <a href="javascript:void(0)" class="admin-nav-link admin-nav-parent" onclick="toggleAdminNavGroup('users')">
                                    <span class="material-symbols-outlined admin-nav-icon">manage_accounts</span>
                                    <span class="admin-nav-text">Users &amp; Form Setup</span>
                                    <span class="material-symbols-outlined admin-nav-chevron" id="admin-chevron-users" style="font-size:17px; margin-left:auto; transition:transform 0.2s;">expand_more</span>
                                </a>
                                <ul id="admin-subnav-users" class="admin-nav-sublist" style="list-style:none; padding:4px 0 6px 26px; margin:0; display:none; flex-direction:column; gap:2px;">
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="users" onclick="switchAdminSection('users')" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">manage_accounts</span>
                                            <span class="admin-nav-text">Users & Drivers</span>
                                            <span class="admin-nav-badge badge-info" id="admin-badge-users-count">{{ count($allUsers) }}</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-nav-link admin-nav-sublink" data-section="form-builder" onclick="switchAdminSection('form-builder')" style="padding:6px 10px; font-size:12px;">
                                            <span class="material-symbols-outlined admin-nav-icon" style="font-size:16px;">dynamic_form</span>
                                            <span class="admin-nav-text">Dynamic Form Builder</span>
                                            <span class="admin-nav-badge badge-primary" id="admin-badge-fields-count">{{ count($dynamicFields) }}</span>
                                        </a>
                                    </li>
                                </ul>
                            </li>

                            <!-- 7. SETTINGS & SYSTEM -->
                            <li class="admin-nav-item admin-nav-group" data-nav-group="system">
                                <a href="javascript:void(0)" class="admin-nav-link" data-section="system" onclick="toggleAdminNavGroup('system'); switchAdminSection('system'); switchSystemSubTab('overview');">
                                    <span class="material-symbols-outlined admin-nav-icon">admin_panel_settings</span>
                                    <span class="admin-nav-text">System Settings &amp; Health</span>
                                    <span class="material-symbols-outlined admin-nav-chevron" id="admin-chevron-system" style="font-size:17px; margin-left:auto; transition:transform 0.2s;">expand_more</span>
                                </a>
                                <ul id="admin-subnav-system" class="admin-nav-sublist" style="list-style:none; padding:4px 0 6px 28px; margin:0; display:none; flex-direction:column; gap:2px;">
                                    <li>
                                        <a href="javascript:void(0)" class="admin-system-sublink active" data-system-sub="overview" onclick="switchAdminSection('system'); switchSystemSubTab('overview');" style="display:flex; align-items:center; gap:6px; padding:5px 10px; border-radius:6px; font-size:11.5px; font-weight:600; color:#cbd5e1; text-decoration:none;">
                                            <span class="material-symbols-outlined" style="font-size:14px;">tune</span>
                                            <span>Overview &amp; Features</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-system-sublink" data-system-sub="payments" onclick="switchAdminSection('system'); switchSystemSubTab('payments');" style="display:flex; align-items:center; gap:6px; padding:5px 10px; border-radius:6px; font-size:11.5px; font-weight:600; color:#cbd5e1; text-decoration:none;">
                                            <span class="material-symbols-outlined" style="font-size:14px;">payments</span>
                                            <span>Payments &amp; Gateway</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-system-sublink" data-system-sub="invoice" onclick="switchAdminSection('system'); switchSystemSubTab('invoice');" style="display:flex; align-items:center; gap:6px; padding:5px 10px; border-radius:6px; font-size:11.5px; font-weight:600; color:#cbd5e1; text-decoration:none;">
                                            <span class="material-symbols-outlined" style="font-size:14px;">receipt_long</span>
                                            <span>Invoice Template</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-system-sublink" data-system-sub="legal" onclick="switchAdminSection('system'); switchSystemSubTab('legal');" style="display:flex; align-items:center; gap:6px; padding:5px 10px; border-radius:6px; font-size:11.5px; font-weight:600; color:#cbd5e1; text-decoration:none;">
                                            <span class="material-symbols-outlined" style="font-size:14px;">policy</span>
                                            <span>Legal &amp; Policy Pages</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-system-sublink" data-system-sub="emails" onclick="switchAdminSection('system'); switchSystemSubTab('emails');" style="display:flex; align-items:center; gap:6px; padding:5px 10px; border-radius:6px; font-size:11.5px; font-weight:600; color:#cbd5e1; text-decoration:none;">
                                            <span class="material-symbols-outlined" style="font-size:14px;">mail</span>
                                            <span>Emails &amp; Templates</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="javascript:void(0)" class="admin-system-sublink" data-system-sub="auth" onclick="switchAdminSection('system'); switchSystemSubTab('auth');" style="display:flex; align-items:center; gap:6px; padding:5px 10px; border-radius:6px; font-size:11.5px; font-weight:600; color:#cbd5e1; text-decoration:none;">
                                            <span class="material-symbols-outlined" style="font-size:14px;">passkey</span>
                                            <span>Auth &amp; Clerk</span>
                                        </a>
                                    </li>
                                </ul>
                            </li>
                        </ul>
                    </nav>

                    <!-- Sidebar Footer -->
                    <div class="admin-sidebar-footer">
                        <div class="admin-footer-status">
                            <span class="status-pulse-dot"></span>
                            <span>Developed by <a href="https://mabia.in">Mabia.in</a></span>
                        </div>
                        <button type="button" class="btn btn-sm btn-outline" style="padding:4px 8px; font-size:11px;" onclick="switchTab('cabs')" title="Exit Admin to Booking Portal">
                            <span class="material-symbols-outlined" style="font-size:14px;">logout</span>
                        </button>
                    </div>
                </aside>

                <!-- Main Content Wrapper -->
                <main class="admin-main-wrapper">
                    <!-- Top Navbar -->
                    <header class="admin-top-navbar">
                        <div class="admin-top-left">
                            <button type="button" class="admin-menu-toggle-btn" id="admin-sidebar-toggle-btn" onclick="toggleAdminSidebar()" title="Toggle Sidebar">
                                <span class="material-symbols-outlined">menu</span>
                            </button>
                            <div class="admin-breadcrumbs">
                                <span class="crumb-home">Admin</span>
                                <span class="crumb-separator">/</span>
                                <span class="crumb-active" id="admin-crumb-title">Dashboard</span>
                            </div>
                        </div>

                        <div class="admin-top-right">
                            <span class="admin-live-chip">
                                <span class="admin-live-dot"></span>
                                <span class="admin-live-text">Engine Live</span>
                            </span>
                            <button type="button" class="btn btn-sm btn-primary" id="admin-quick-add-field-btn" onclick="openAddDynamicFieldModal()">
                                <span class="material-symbols-outlined" style="font-size:15px;">add_circle</span>
                                <span>Add Field</span>
                            </button>
                        </div>
                    </header>

                    <!-- Page Body & Modular Tab Sections -->
                    <div class="admin-page-content">
                        <!-- 1. DASHBOARD OVERVIEW -->
                        <div class="admin-section active" id="admin-sec-dashboard">
                            <!-- Small-Boxes KPI Row -->
                            <div class="admin-kpi-grid">
                                <div class="admin-small-box box-gold">
                                    <div class="box-inner">
                                        <div class="box-stat" id="admin-stat-bookings">1,284</div>
                                        <div class="box-label">Outstation Trips Completed</div>
                                    </div>
                                    <span class="material-symbols-outlined box-bg-icon">receipt_long</span>
                                    <a href="javascript:void(0)" class="box-footer" onclick="switchAdminSection('bookings')">
                                        <span>View live audit</span>
                                        <span class="material-symbols-outlined" style="font-size:14px;">arrow_forward</span>
                                    </a>
                                </div>

                                <div class="admin-small-box box-emerald">
                                    <div class="box-inner">
                                        <div class="box-stat">{{ count($drivers) }} Drivers</div>
                                        <div class="box-label">Verified Chauffeurs Active</div>
                                    </div>
                                    <span class="material-symbols-outlined box-bg-icon">local_taxi</span>
                                    <a href="javascript:void(0)" class="box-footer" onclick="switchAdminSection('fleet')">
                                        <span>Driver auction monitor</span>
                                        <span class="material-symbols-outlined" style="font-size:14px;">arrow_forward</span>
                                    </a>
                                </div>

                                <div class="admin-small-box box-amber">
                                    <div class="box-inner">
                                        <div class="box-stat" id="admin-stat-custom-fields">{{ count($dynamicFields) }} Fields</div>
                                        <div class="box-label">Dynamic Form Custom Inputs</div>
                                    </div>
                                    <span class="material-symbols-outlined box-bg-icon">dynamic_form</span>
                                    <a href="javascript:void(0)" class="box-footer" onclick="switchAdminSection('form-builder')">
                                        <span>Customize form fields</span>
                                        <span class="material-symbols-outlined" style="font-size:14px;">arrow_forward</span>
                                    </a>
                                </div>

                                <div class="admin-small-box box-obsidian">
                                    <div class="box-inner">
                                        <div class="box-stat">{{ count($workflowStages) }} Stages</div>
                                        <div class="box-label">Lifecycle Pipeline Stages</div>
                                    </div>
                                    <span class="material-symbols-outlined box-bg-icon">linear_scale</span>
                                    <a href="javascript:void(0)" class="box-footer" onclick="switchAdminSection('workflow')">
                                        <span>Inspect pipeline</span>
                                        <span class="material-symbols-outlined" style="font-size:14px;">arrow_forward</span>
                                    </a>
                                </div>
                            </div>

                            <!-- Split Grid: Live Bidding & Recent Bookings -->
                            <div class="admin-card-grid-split">
                                <!-- Active Drivers & Fleet -->
                                <div class="card card-fleet-roster">
                                    <div class="card-header">
                                        <div>
                                            <h3 class="card-title">
                                                <span class="material-symbols-outlined" style="color:var(--primary); font-size:18px;">local_taxi</span>
                                                <span>Active Fleet & Bidding Status</span>
                                            </h3>
                                            <p class="card-subtitle">Verified chauffeurs ready for outstation rides</p>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-outline" onclick="switchAdminSection('fleet')">View All</button>
                                    </div>
                                    <div class="admin-table-responsive">
                                        <table class="admin-data-table driver-roster-table">
                                            <thead>
                                                <tr>
                                                    <th scope="col">Driver</th>
                                                    <th scope="col">Vehicle</th>
                                                    <th scope="col">Rating</th>
                                                    <th scope="col">Wallet</th>
                                                    <th scope="col">Status</th>
                                                </tr>
                                            </thead>
                                            <tbody id="admin-dashboard-fleet-tbody">
                                                @forelse($drivers as $driver)
                                                @php
                                                    $drvWallet = (float) ($driver->wallet_balance ?? 0);
                                                    $drvTel = preg_replace('/[^0-9+]/', '', (string) ($driver->phone ?? ''));
                                                @endphp
                                                <tr>
                                                    <td class="drv-roster-cell-id">
                                                        <div class="drv-roster-id">
                                                            <span class="drv-roster-avatar">@include('partials.avatar', ['avatar' => $driver->avatar ?? null, 'fallback' => '👨🏽‍✈️', 'alt' => $driver->name])</span>
                                                            <div class="drv-roster-idtext">
                                                                <div class="drv-roster-name">{{ $driver->name }}</div>
                                                                @if(! empty($driver->phone))
                                                                    <a class="drv-roster-phone" href="tel:{{ $drvTel }}" title="Call {{ $driver->name }}">{{ $driver->phone }}</a>
                                                                @endif
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td class="drv-roster-cell-vehicle">
                                                        <div class="drv-roster-vehicle">
                                                            <span class="drv-roster-model">{{ $driver->vehicle_model }}</span>
                                                            <span class="drv-plate-pill">{{ $driver->vehicle_plate }}</span>
                                                        </div>
                                                    </td>
                                                    <td class="drv-roster-cell-rating">
                                                        <span class="rating-pill">⭐ {{ number_format($driver->rating, 2) }}</span>
                                                    </td>
                                                    <td class="drv-roster-cell-wallet">
                                                        <span class="drv-roster-wallet {{ $drvWallet < 0 ? 'is-negative' : 'is-positive' }}">₹{{ number_format($drvWallet) }}</span>
                                                    </td>
                                                    <td class="drv-roster-cell-status">
                                                        <span class="admin-badge badge-success">Online</span>
                                                    </td>
                                                </tr>
                                                @empty
                                                <tr data-empty-row="1">
                                                    <td colspan="5" style="text-align:center; color:#94a3b8; padding:20px;">No active drivers online.</td>
                                                </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    <div class="admin-pagination-bar" id="pag-bar-dashboard-fleet"></div>
                                </div>

                                <!-- Recent Bookings Log -->
                                <div class="card">
                                    <div class="card-header">
                                        <div>
                                            <h3 class="card-title">
                                                <span class="material-symbols-outlined" style="color:var(--primary); font-size:18px;">receipt_long</span>
                                                <span>Recent Booking Transactions</span>
                                            </h3>
                                            <p class="card-subtitle">Real-time audit log of customer bookings</p>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-outline" onclick="switchAdminSection('bookings')">Audit All</button>
                                    </div>
                                    <div class="admin-table-responsive">
                                        <table class="admin-data-table">
                                            <thead>
                                                <tr>
                                                    <th>Reference</th>
                                                    <th>Route</th>
                                                    <th>Amount</th>
                                                    <th>OTP</th>
                                                    <th>Status</th>
                                                </tr>
                                            </thead>
                                            <tbody id="admin-recent-bookings-tbody">
                                                @forelse($recentBookings as $b)
                                                <tr>
                                                    <td>
                                                        <span style="font-family:monospace; font-weight:700; color:var(--primary);">{{ $b->booking_reference }}</span>
                                                        <div style="font-size:10px; color:#64748b;">{{ $b->customer_name }}</div>
                                                    </td>
                                                    <td>
                                                        <div style="font-size:12px; font-weight:600;">{{ $b->route_summary }}</div>
                                                        <div style="font-size:10px; color:#64748b;">{{ ucfirst($b->service_type) }}</div>
                                                    </td>
                                                    <td style="font-weight:800; color:#0f172a;">₹{{ number_format($b->total_amount) }}</td>
                                                    <td>
                                                        <span class="admin-otp-pill">{{ $b->start_otp }}</span>
                                                    </td>
                                                    <td>
                                                        <span class="admin-badge badge-gold">{{ $b->status }}</span>
                                                    </td>
                                                </tr>
                                                @empty
                                                <tr data-empty-row="1">
                                                    <td colspan="5" style="text-align:center; color:#94a3b8; padding:20px;">
                                                        No bookings recorded yet. Create one in Cabs or Schedules!
                                                    </td>
                                                </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    <div class="admin-pagination-bar" id="pag-bar-dashboard-bookings"></div>
                                </div>
                            </div>
                        </div>

                        <!-- 2. DRIVER BIDDING MARKETPLACE -->
                        <div class="admin-section" id="admin-sec-bidding">
                            <div class="card" style="margin-bottom:20px;">
                                <div class="card-header" style="flex-wrap:wrap; gap:12px;">
                                    <div>
                                        <h3 class="card-title">
                                            <span class="material-symbols-outlined" style="color:var(--primary); font-size:20px; vertical-align:middle;">gavel</span>
                                            <span>Driver Bidding Marketplace</span>
                                        </h3>
                                        <p class="card-subtitle">
                                            Publish a booking to verified drivers (and the Driver Console). Drivers bid downwards; the lowest bid wins once you approve it.
                                            Customer identity and exact addresses stay hidden until approval.
                                        </p>
                                    </div>
                                    <div style="display:flex; gap:8px; align-items:center;">
                                        <select id="admin-bidding-filter-status" class="form-control" style="height:36px; font-size:12.5px; width:150px;" onchange="renderAdminBiddings()">
                                            <option value="all" selected>All auctions</option>
                                            <option value="open">Open</option>
                                            <option value="closed">Closed</option>
                                            <option value="awarded">Allotted</option>
                                            <option value="cancelled">Cancelled</option>
                                        </select>
                                        <button type="button" class="btn btn-outline" onclick="renderAdminBiddings()">
                                            <span class="material-symbols-outlined" style="font-size:16px;">refresh</span> Refresh
                                        </button>
                                    </div>
                                </div>
                                <div style="background:#f8fafc; border-bottom:1px solid #e2e8f0; padding:12px 18px; display:flex; align-items:flex-end; justify-content:space-between; gap:12px; flex-wrap:wrap;">
                                    <div style="display:flex; align-items:flex-end; gap:12px; flex-wrap:wrap;">
                                        <div class="form-group" style="margin:0;">
                                            <label class="form-label" for="bidding-setting-min-pct" style="font-size:11px;">Min Service Charge % (Max Bid Cap)</label>
                                            <input type="number" id="bidding-setting-min-pct" class="form-control" min="0" max="90" step="0.5" value="{{ $ps['bidding_min_service_charge_pct'] ?? 15 }}" style="width:140px; height:34px; font-weight:700;">
                                        </div>
                                        <div class="form-group" style="margin:0;">
                                            <label class="form-label" for="bidding-setting-max-pct" style="font-size:11px;">Max Service Charge % (Instant-Win Floor)</label>
                                            <input type="number" id="bidding-setting-max-pct" class="form-control" min="0" max="95" step="0.5" value="{{ $ps['bidding_max_service_charge_pct'] ?? 75 }}" style="width:155px; height:34px; font-weight:700;">
                                        </div>
                                        <button type="button" class="btn btn-sm btn-primary" onclick="saveBiddingServiceChargeSettings()">
                                            <span class="material-symbols-outlined" style="font-size:15px;">save</span>
                                            <span>Save Bid Limits</span>
                                        </button>
                                    </div>
                                    <div style="font-size:11.5px; color:#64748b; max-width:340px; line-height:1.4;">
                                        Example: On ₹5,000, 10% min caps bids at ₹4,500; 50% max sets ₹2,500 floor where the first driver to quote it wins immediately.
                                    </div>
                                </div>
                                <div class="card-body" style="padding:0;">
                                    <table class="admin-data-table admin-table-compact" id="admin-biddings-table">
                                        <thead>
                                            <tr>
                                                <th>Booking</th>
                                                <th>Route</th>
                                                <th>Status</th>
                                                <th>Start price</th>
                                                <th>Lowest bid</th>
                                                <th>Admin profit</th>
                                                <th>Bids</th>
                                                <th>Closes</th>
                                                <th style="text-align:right;">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody id="admin-biddings-tbody">
                                            <tr>
                                                <td colspan="9" style="text-align:center; padding:30px; color:#94a3b8;">
                                                    Loading auctions…
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                                <div class="admin-pagination-bar" id="pag-bar-admin-biddings"></div>
                            </div>

                            <div class="card" style="padding:16px 18px;">
                                <div style="display:flex; gap:10px; align-items:flex-start;">
                                    <span class="material-symbols-outlined" style="color:var(--primary);">info</span>
                                    <div style="font-size:12.5px; color:#475569; line-height:1.7;">
                                        <strong>How it works:</strong> open an auction from a booking's row (gavel icon in Bookings Management),
                                        set the start price and the minimum admin margin, then share the link or let drivers bid directly in the Driver Console.
                                        Every new bid must undercut the current lowest bid by at least ₹1.
                                        When you approve the winner, the booking becomes <em>Driver Assigned</em>, the driver receives the customer's
                                        name, mobile and full addresses, and their payout is fixed at their winning bid.
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 3. BOOKINGS MANAGEMENT (DIRECTLY AFTER DASHBOARD) -->
                        <div class="admin-section" id="admin-sec-bookings">
                            <div class="card" style="margin-bottom:20px;">
                                <div class="card-header" style="flex-wrap:wrap; gap:12px;">
                                    <div>
                                        <h3 class="card-title">
                                            <span class="material-symbols-outlined" style="color:var(--primary); font-size:20px; vertical-align:middle;">receipt_long</span>
                                            <span>Outstation Bookings & Dispatch Management</span>
                                        </h3>
                                        <p class="card-subtitle">Live passenger dispatch, chauffeur allotment, fare breakdown & GST tax invoices</p>
                                    </div>
                                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                        <button type="button" class="btn btn-sm btn-outline-gold" onclick="openAdminInvoiceTemplateEditor()" title="Customize Tax Invoice Template & Styles">
                                            <span class="material-symbols-outlined" style="font-size:15px;">receipt_long</span>
                                            <span>Invoice Template</span>
                                        </button>
                                        <button type="button" class="btn btn-sm btn-outline" onclick="reloadAdminBookings()" title="Reload Bookings">
                                            <span class="material-symbols-outlined" style="font-size:15px;">refresh</span>
                                            <span>Refresh</span>
                                        </button>
                                        <button type="button" class="btn btn-sm btn-primary" onclick="openAddBookingModal()">
                                            <span class="material-symbols-outlined" style="font-size:16px;">add</span>
                                            <span>New Booking</span>
                                        </button>
                                    </div>
                                </div>

                                <!-- Filter & Search Toolbar -->
                                <div class="admin-bookings-toolbar">
                                    <div class="admin-search-box">
                                        <span class="material-symbols-outlined">search</span>
                                        <input type="text" id="admin-booking-search-input" placeholder="Search reference, customer, phone, city..." oninput="handleBookingFilterChange()">
                                    </div>
                                    <div class="admin-toolbar-filters">
                                        <div class="admin-filter-item">
                                            <label>Status:</label>
                                            <select id="admin-booking-filter-status" onchange="handleBookingFilterChange()">
                                                <option value="all">All Statuses (Queue Order)</option>
                                                <option value="active">Active Queue (Pending / In Progress)</option>
                                                <option value="Requested">Requested</option>
                                                <option value="Bidding">Bidding</option>
                                                <option value="Confirmed">Confirmed</option>
                                                <option value="Driver Assigned">Driver Assigned</option>
                                                <option value="Started">Trip Started</option>
                                                <option value="Completed">Completed</option>
                                                <option value="Cancelled">Cancelled</option>
                                            </select>
                                        </div>
                                        <div class="admin-filter-item">
                                            <label>Service:</label>
                                            <select id="admin-booking-filter-service" onchange="handleBookingFilterChange()">
                                                <option value="all">All Services</option>
                                                <option value="cab">Cabs</option>
                                                <option value="bus">Sleeper Berths</option>
                                            </select>
                                        </div>
                                        <div class="admin-filter-item">
                                            <label for="admin-booking-sort-select">Arrange:</label>
                                            <select id="admin-booking-sort-select" onchange="handleBookingSortChange(this.value)">
                                                <option value="dispatch_default">Requested Oldest → Completed Last (Default)</option>
                                                <option value="date_asc">Date Created (Oldest → Newest)</option>
                                                <option value="date_desc">Date Created (Newest → Oldest)</option>
                                                <option value="amount_asc">Fare (Low → High)</option>
                                                <option value="amount_desc">Fare (High → Low)</option>
                                                <option value="status_asc">Status (Pending → Completed)</option>
                                                <option value="status_desc">Status (Completed → Requested)</option>
                                            </select>
                                        </div>
                                        <button type="button" class="btn btn-xs btn-outline" onclick="resetAdminBookingsFilters()" title="Reset status, filters and default queue order">Reset</button>
                                        <span class="admin-count-pill" id="admin-bookings-filter-count">{{ count($dispatchBookings ?? $recentBookings) }} Bookings</span>
                                    </div>
                                </div>

                                <!-- Compact Booking Type Filter Pills -->
                                <div class="admin-trip-type-filters" id="admin-booking-trip-type-filters" role="group" aria-label="Filter bookings by trip type">
                                    <span class="admin-trip-type-label">Booking Type:</span>
                                    <button type="button" class="admin-trip-type-btn active" data-trip-type="all" onclick="setBookingTripTypeFilter('all', this)">All</button>
                                    <button type="button" class="admin-trip-type-btn" data-trip-type="oneway" onclick="setBookingTripTypeFilter('oneway', this)">One-Way</button>
                                    <button type="button" class="admin-trip-type-btn" data-trip-type="roundtrip" onclick="setBookingTripTypeFilter('roundtrip', this)">Round-Trip</button>
                                    <button type="button" class="admin-trip-type-btn" data-trip-type="local" onclick="setBookingTripTypeFilter('local', this)">Local</button>
                                    <button type="button" class="admin-trip-type-btn" data-trip-type="airport" onclick="setBookingTripTypeFilter('airport', this)">Airport</button>
                                </div>

                                <div class="admin-table-responsive">
                                    <table class="admin-data-table admin-table-compact" id="admin-bookings-table">
                                        <thead>
                                            <tr>
                                                <th>REF & DATE</th>
                                                <th>CUSTOMER & CONTACT</th>
                                                <th>SERVICE & ROUTE</th>
                                                <th>FARE & PAYMENT</th>
                                                <th>ALLOTTED CHAUFFEUR</th>
                                                <th>START OTP</th>
                                                <th>STATUS</th>
                                                <th style="text-align:right;">ACTIONS</th>
                                            </tr>
                                        </thead>
                                        <tbody id="admin-bookings-table-tbody">
                                            @forelse(($dispatchBookings ?? $recentBookings) as $b)
                                            @php
                                                $bStatusSortRank = match($b->status) {
                                                    'Requested' => 0,
                                                    'Bidding' => 1,
                                                    'Confirmed' => 2,
                                                    'Driver Assigned' => 3,
                                                    'Started' => 4,
                                                    'Cancelled' => 5,
                                                    'Completed' => 6,
                                                    default => 7,
                                                };
                                                $bCreatedTs = $b->created_at ? $b->created_at->timestamp : (int) $b->id;
                                            @endphp
                                            <tr id="booking-row-{{ $b->id }}" data-id="{{ $b->id }}" data-ref="{{ $b->booking_reference }}" data-status="{{ $b->status }}" data-status-rank="{{ $bStatusSortRank }}" data-created-ts="{{ $bCreatedTs }}" data-amount="{{ (float) $b->total_amount }}" data-service="{{ $b->service_type }}" data-trip-type="{{ strtolower($b->trip_type ?? 'oneway') }}" data-search="{{ strtolower($b->booking_reference . ' ' . $b->customer_name . ' ' . $b->customer_phone . ' ' . $b->route_summary . ' ' . $b->pickup_location . ' ' . $b->drop_location . ' ' . ($b->cab_type ?? '')) }}">
                                                <td data-sort-value="{{ $bCreatedTs }}">
                                                    <a href="javascript:void(0)" onclick="openViewBookingModal({{ $b->id }})" class="booking-ref-link" title="Click to inspect booking">
                                                        {{ $b->booking_reference }}
                                                    </a>
                                                    <div class="cell-subtext">{{ $b->created_at ? $b->created_at->format('d M, h:i A') : 'Recent' }}</div>
                                                </td>
                                                <td>
                                                    <a href="javascript:void(0)" onclick="openAdminBookingCustomerProfile({{ $b->id }})" class="cell-primary-text" style="color:#0f172a; text-decoration:underline; text-decoration-color:#cbd5e1;" title="View customer profile & bookings">
                                                        {{ $b->customer_name }}
                                                    </a>
                                                    <div class="cell-subtext">
                                                        <a href="tel:{{ $b->customer_phone }}" style="color:#64748b; text-decoration:none;">{{ $b->customer_phone }}</a>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div style="display:flex; align-items:center; gap:4px; flex-wrap:wrap;">
                                                        <span class="admin-badge {{ $b->service_type === 'cab' ? 'badge-primary' : 'badge-gold' }}" style="font-size:9.5px; padding:1px 5px;">
                                                            {{ strtoupper($b->service_type) }}
                                                        </span>
                                                        @if($b->service_type === 'cab' && $b->cab_type)
                                                            <span class="admin-badge badge-secondary" style="font-size:9.5px; padding:1px 5px;" title="Cab Type">
                                                                {{ $b->cab_type }}
                                                            </span>
                                                        @endif
                                                        @if($b->is_beyond_region)
                                                            <span class="admin-badge badge-warning" style="font-size:9px; padding:1px 5px;" title="Beyond service region — availability not guaranteed">
                                                                OUT OF REGION
                                                            </span>
                                                        @endif
                                                        <span class="cell-primary-text">{{ $b->route_summary }}</span>
                                                    </div>
                                                    <div class="cell-subtext truncate-subtext" title="{{ $b->pickup_location }} → {{ $b->drop_location }}">
                                                        {{ $b->pickup_location }} → {{ $b->drop_location }}
                                                    </div>
                                                </td>
                                                <td data-sort-value="{{ (float) $b->total_amount }}">
                                                    <div class="cell-primary-text text-tabular" style="font-weight:800; color:#0f172a;">
                                                        ₹{{ number_format($b->total_amount) }}
                                                    </div>
                                                    @php
                                                        $adminPayDot = $b->status === 'Cancelled'
                                                            ? 'bg-danger'
                                                            : (in_array($b->payment_status, ['pending_availability', 'pending_upi_verification', 'awaiting_upi_utr', 'pending', 'driver_collect', 'pay_on_pickup', 'upi_rejected'], true)
                                                                ? 'bg-warning'
                                                                : 'bg-success');
                                                        $adminPayLabel = match($b->payment_status) {
                                                            'pending_availability' => 'Unconfirmed / Out of Region',
                                                            'pending_upi_verification' => 'UPI Pending Admin'.($b->upi_utr ? ' (UTR: '.$b->upi_utr.')' : ''),
                                                            'awaiting_upi_utr' => 'Awaiting UPI UTR',
                                                            'driver_collect' => 'Driver Collects ₹'.number_format($b->balance_amount > 0 ? $b->balance_amount : $b->total_amount),
                                                            'upi_rejected' => 'UTR Rejected · Driver Collects',
                                                            'pay_on_pickup' => 'Pay Driver ₹'.number_format($b->balance_amount > 0 ? $b->balance_amount : $b->total_amount),
                                                            'partial_paid' => 'Part Paid (Bal ₹'.number_format($b->balance_amount).' Driver)',
                                                            'pending' => 'Online Payment Pending',
                                                            default => $b->payment_mode === 'full_upi'
                                                                ? ($b->driver_collected_at ? 'Collected by Driver' : 'UPI Confirmed'.($b->upi_utr ? ' ('.$b->upi_utr.')' : ''))
                                                                : ($b->driver_collected_at ? 'Driver Collected ₹'.number_format((float) $b->driver_collected_amount) : 'Prepaid (Escrow)'),
                                                        };
                            @endphp
                                                    <div class="cell-subtext">
                                                        <span class="status-indicator-dot {{ $adminPayDot }}"></span>
                                                        <span>{{ $adminPayLabel }}</span>
                                                    </div>
                                                </td>
                                                <td id="booking-driver-cell-{{ $b->id }}">
                                                    @if($b->driver)
                                                    <div class="driver-allotted-card">
                                                        <a href="javascript:void(0)" onclick="openAdminDriverProfileModal({{ $b->driver->id }})" class="cell-primary-text" style="color:var(--primary); text-decoration:underline;" title="View driver profile & trips">{{ $b->driver->name }}</a>
                                                        <span class="driver-plate-pill">{{ $b->driver->vehicle_plate }}</span>
                                                        <button type="button" class="btn-link-action" onclick="openAllotDriverModal({{ $b->id }})" title="Change Driver">Change</button>
                                                    </div>
                                                    @else
                                                    <button type="button" class="btn btn-xs btn-outline-gold" onclick="openAllotDriverModal({{ $b->id }})">
                                                        <span class="material-symbols-outlined" style="font-size:13px;">person_add</span>
                                                        <span>Allot Driver</span>
                                                    </button>
                                                    @endif
                                                </td>
                                                <td>
                                                    <span class="admin-otp-pill">{{ $b->start_otp }}</span>
                                                </td>
                                                <td data-sort-value="{{ $bStatusSortRank }}">
                                                    <span class="admin-badge @if($b->status === 'Confirmed') badge-success @elseif($b->status === 'Driver Assigned') badge-gold @elseif($b->status === 'Started') badge-info @elseif($b->status === 'Completed') badge-primary @else badge-secondary @endif" id="booking-status-badge-{{ $b->id }}">
                                                        {{ $b->status }}
                                                    </span>
                                                </td>
                                                <td style="text-align:right;">
                                                    <div class="admin-actions-compact">
                                                        <button type="button" class="btn-action-icon btn-action-driver" onclick="openAllotDriverModal({{ $b->id }})" title="Allot / Change Chauffeur">
                                                            <span class="material-symbols-outlined">local_taxi</span>
                                                        </button>
                                                        <button type="button" class="btn-action-icon btn-action-view" onclick="openViewBookingModal({{ $b->id }})" title="View Details & Payment Breakdown">
                                                            <span class="material-symbols-outlined">visibility</span>
                                                        </button>
                                                        <button type="button" class="btn-action-icon btn-action-edit" onclick="openEditBookingModal({{ $b->id }})" title="Edit Booking">
                                                            <span class="material-symbols-outlined">edit</span>
                                                        </button>
                                                        <button type="button" class="btn-action-icon btn-action-invoice" onclick="openInvoiceModal({{ $b->id }})" title="Generate Tax Invoice">
                                                            <span class="material-symbols-outlined">receipt</span>
                                                        </button>
                                                        <button type="button" class="btn-action-icon" style="background:#f0f7ff; color:#1d4ed8; border:1px solid #bfdbfe;" onclick="openBiddingForBooking({{ $b->id }})" title="Send to driver bidding (Configure & Preview)">
                                                            <span class="material-symbols-outlined">gavel</span>
                                                        </button>
                                                        @if($b->service_type === 'cab' && ! in_array($b->status, ['Completed', 'Cancelled'], true))
                                                        <button type="button" class="btn-action-icon" style="background:#f0fdf4; color:#15803d; border:1px solid #bbf7d0;" onclick="copyBookingBidInvitation({{ $b->id }}, this)" title="Copy Formatted WhatsApp Bid Invitation">
                                                            <span class="material-symbols-outlined">content_copy</span>
                                                        </button>
                                                        <button type="button" class="btn-action-icon" style="background:#ecfdf5; color:#047857; border:1px solid #6ee7b7;" onclick="shareBookingBidOnWhatsApp({{ $b->id }}, this)" title="Share Bid Invitation on WhatsApp">
                                                            <span class="material-symbols-outlined">share</span>
                                                        </button>
                                                        @endif
                                                    </div>
                                                </td>
                                            </tr>
                                            @empty
                                            <tr id="admin-bookings-empty-row">
                                                <td colspan="8" style="text-align:center; padding:35px 20px; color:#94a3b8;">
                                                    <span class="material-symbols-outlined" style="font-size:32px; color:#cbd5e1; display:block; margin-bottom:6px;">inbox</span>
                                                    <span>No customer bookings found. Click "New Booking" to manually log an outstation trip.</span>
                                                </td>
                                            </tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                                <div class="admin-pagination-bar" id="pag-bar-admin-bookings"></div>
                            </div>
                        </div>

                        <!-- 3. USERS & DRIVERS DIRECTORY (AFTER BOOKINGS) -->
                        <div class="admin-section" id="admin-sec-users">
                            <div class="card" style="margin-bottom:20px;">
                                <div class="card-header" style="flex-wrap:wrap; gap:12px;">
                                    <div>
                                        <h3 class="card-title">
                                            <span class="material-symbols-outlined" style="color:var(--primary); font-size:20px; vertical-align:middle;">manage_accounts</span>
                                            <span>Registered Users & Chauffeur Directory</span>
                                        </h3>
                                        <p class="card-subtitle">Comprehensive account registry: traveler customers, verified chauffeurs & platform administrators</p>
                                    </div>
                                    <div style="display:flex; align-items:center; gap:8px;">
                                        <button type="button" class="btn btn-sm btn-outline" onclick="reloadAdminUsers()" title="Reload Directory">
                                            <span class="material-symbols-outlined" style="font-size:15px;">refresh</span>
                                            <span>Refresh</span>
                                        </button>
                                        <button type="button" class="btn btn-sm btn-primary" onclick="openAddUserModal()">
                                            <span class="material-symbols-outlined" style="font-size:16px;">person_add</span>
                                            <span>New User / Driver</span>
                                        </button>
                                    </div>
                                </div>

                                <!-- Filter & Search Toolbar -->
                                <div class="admin-bookings-toolbar">
                                    <div class="admin-search-box">
                                        <span class="material-symbols-outlined">search</span>
                                        <input type="text" id="admin-user-search-input" placeholder="Search by name, email, phone, role..." oninput="handleUserFilterChange()">
                                    </div>
                                    <div class="admin-toolbar-filters">
                                        <div class="admin-filter-item">
                                            <label>Role:</label>
                                            <select id="admin-user-filter-role" onchange="handleUserFilterChange()">
                                                <option value="all">All Roles</option>
                                                <option value="customer">Customers (Travelers)</option>
                                                <option value="driver">Chauffeur Partners</option>
                                                <option value="admin">Platform Admins</option>
                                            </select>
                                        </div>
                                        <span class="admin-count-pill" id="admin-users-filter-count">{{ count($allUsers ?? []) }} Accounts</span>
                                    </div>
                                </div>

                                <div class="admin-table-responsive">
                                    <table class="admin-data-table admin-table-compact" id="admin-users-table">
                                        <thead>
                                            <tr>
                                                <th>USER & IDENTITY</th>
                                                <th>ROLE &amp; ACCESS LEVEL</th>
                                                <th>CONTACT DETAILS</th>
                                                <th>VEHICLE / FLEET (DRIVERS)</th>
                                                <th>TRIPS / ACTIVITY</th>
                                                <th>REGISTRATION DATE</th>
                                                <th style="text-align:right;">ACTIONS</th>
                                            </tr>
                                        </thead>
                                        <tbody id="admin-users-table-tbody">
                                            @forelse($allUsers ?? [] as $u)
                                            @php
                                                $driver = $u->role === 'driver' ? $u->driverProfile() : null;
                                                $trips = 0;
                                                if ($u->role === 'customer') {
                                                    $trips = \App\Models\Booking::where('customer_phone', $u->phone)->orWhere('customer_email', $u->email)->count();
                                                } elseif ($driver) {
                                                    $trips = $driver->trips_count;
                                                }
                                                $isSelfAdmin = Auth::id() === $u->id && $u->role === 'admin';
                    @endphp
                                            <tr id="user-row-{{ $u->id }}" data-id="{{ $u->id }}" data-role="{{ $u->role }}" data-search="{{ strtolower($u->name . ' ' . $u->email . ' ' . $u->phone . ' ' . $u->role . ' ' . ($driver ? $driver->vehicle_plate . ' ' . $driver->vehicle_model : '')) }}">
                                                <td>
                                                    <div style="display:flex; align-items:center; gap:8px;">
                                                        <span style="font-size:20px; width:30px; height:30px; border-radius:50%; background:#f1f5f9; display:inline-flex; align-items:center; justify-content:center; overflow:hidden; flex-shrink:0;">
                                                            @include('partials.avatar', ['avatar' => $u->avatar ?? null, 'fallback' => $u->role === 'admin' ? '🛡️' : ($u->role === 'driver' ? '👨🏽‍✈️' : '👤'), 'alt' => $u->name])
                                                        </span>
                                                        <div>
                                                            <div class="cell-primary-text">{{ $u->name }}</div>
                                                            <div class="cell-subtext">ID: #USR-{{ str_pad($u->id, 4, '0', STR_PAD_LEFT) }}</div>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                                        <span class="admin-badge @if($u->role === 'admin') badge-gold @elseif($u->role === 'driver') badge-success @else badge-primary @endif">
                                                            {{ strtoupper($u->role) }}
                                                        </span>
                                                        <select class="form-control" style="width:auto; min-width:110px; height:28px; padding:2px 6px; font-size:11px; font-weight:600;"
                                                            aria-label="Change access level for {{ $u->name }}"
                                                            data-prev-role="{{ $u->role }}"
                                                            onchange="changeUserRole({{ $u->id }}, this.value, this)"
                                                            @if($isSelfAdmin) disabled title="Cannot change your own active admin role" @endif>
                                                            <option value="customer" {{ $u->role === 'customer' ? 'selected' : '' }}>Customer</option>
                                                            <option value="driver" {{ $u->role === 'driver' ? 'selected' : '' }}>Driver</option>
                                                            <option value="admin" {{ $u->role === 'admin' ? 'selected' : '' }}>Admin</option>
                                                        </select>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div class="cell-primary-text" style="font-size:11.5px; display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                                        <span>{{ $u->email }}</span>
                                                        @if($u->email_verified_at)
                                                            <span id="user-email-verify-badge-{{ $u->id }}" class="admin-badge badge-success" style="font-size:9.5px; padding:1px 6px;" title="Verified once permanently for this email">
                                                                ✓ Verified
                                                            </span>
                                                        @else
                                                            <button type="button"
                                                                id="user-email-verify-badge-{{ $u->id }}"
                                                                class="admin-badge badge-warning"
                                                                style="font-size:9.5px; padding:1px 6px; border:none; cursor:pointer;"
                                                                onclick="toggleAdminUserEmailVerification({{ $u->id }})"
                                                                title="Unverified email — click once to verify">
                                                                Verify Once
                                                            </button>
                                                        @endif
                                                    </div>
                                                    <div class="cell-subtext">
                                                        <a href="tel:{{ $u->phone }}" style="color:#64748b; text-decoration:none;">{{ $u->phone }}</a>
                                                    </div>
                                                </td>
                                                <td>
                                                    @if($driver)
                                                    <div class="driver-allotted-card">
                                                        <span class="cell-primary-text">{{ $driver->vehicle_model }}</span>
                                                        <div style="display:flex; gap:4px; align-items:center; margin-top:2px; flex-wrap:wrap;">
                                                            <span class="driver-plate-pill">{{ $driver->vehicle_plate }}</span>
                                                            @if(!empty($driver->driving_licence_number))
                                                                <span class="admin-badge badge-secondary" style="font-size:9.5px; font-family:monospace; padding:1px 5px;" title="Driving Licence Number">DL: {{ $driver->driving_licence_number }}</span>
                                                            @endif
                                                            <span style="color:#f59e0b; font-weight:700; font-size:10px;">★{{ $driver->rating }}</span>
                                                            <span style="color:#15803d; font-weight:700; font-size:10px;">₹{{ number_format($driver->wallet_balance) }}</span>
                                                        </div>
                                                    </div>
                                                    @elseif($u->role === 'driver')
                                                    <span style="color:#d97706; font-size:11px;">Vehicle Pending</span>
                                                    @else
                                                    <span style="color:#94a3b8; font-size:11px;">Standard Passenger</span>
                                                    @endif
                                                </td>
                                                <td>
                                                    <div class="cell-primary-text text-tabular">{{ $trips }} Trips</div>
                                                    <div class="cell-subtext">{{ $u->role === 'driver' ? 'Completed Rides' : 'Bookings Logged' }}</div>
                                                </td>
                                                <td>
                                                    <div class="cell-subtext">{{ $u->created_at ? $u->created_at->format('d M Y') : 'Recent' }}</div>
                                                </td>
                                                <td style="text-align:right;">
                                                    <div class="admin-actions-compact">
                                                        <button type="button" class="btn-action-icon btn-action-view" onclick="openViewUserModal({{ $u->id }})" title="View Profile & Trips">
                                                            <span class="material-symbols-outlined">visibility</span>
                                                        </button>
                                                        <button type="button" class="btn-action-icon btn-action-edit" onclick="openEditUserModal({{ $u->id }})" title="Edit Account">
                                                            <span class="material-symbols-outlined">edit</span>
                                                        </button>
                                                        <button type="button" class="btn-action-icon btn-action-invoice" onclick="quickDemoLogin('{{ $u->role }}')" title="Switch to this Role Perspective">
                                                            <span class="material-symbols-outlined">login</span>
                                                        </button>
                                                    </div>
                                                </td>
                                            </tr>
                                            @empty
                                            <tr id="admin-users-empty-row">
                                                <td colspan="7" style="text-align:center; padding:35px 20px; color:#94a3b8;">
                                                    <span class="material-symbols-outlined" style="font-size:32px; color:#cbd5e1; display:block; margin-bottom:6px;">group</span>
                                                    <span>No registered users found. Click "New User / Driver" to register an account.</span>
                                                </td>
                                            </tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                                <div class="admin-pagination-bar" id="pag-bar-admin-users"></div>
                            </div>
                        </div>

                        <!-- 4. DYNAMIC FORM BUILDER -->
                        <div class="admin-section" id="admin-sec-form-builder">
                            <div class="card" style="margin-bottom:20px;">
                                <div class="card-header">
                                    <div>
                                        <h3 class="card-title">
                                            <span class="material-symbols-outlined" style="color:var(--primary); font-size:18px;">dynamic_form</span>
                                            <span>Dynamic Booking Form Fields Manager</span>
                                        </h3>
                                        <p class="card-subtitle">Custom fields rendered directly on the passenger checkout modal based on rules</p>
                                    </div>
                                    <button type="button" class="btn btn-sm btn-primary" id="admin-add-field-btn" onclick="openAddDynamicFieldModal()">
                                        <span class="material-symbols-outlined" style="font-size:16px;">add</span>
                                        <span>Add Custom Field</span>
                                    </button>
                                </div>

                                <div id="admin-fields-list"></div>
                            </div>

                            <!-- Live Form Preview -->
                            <div class="card">
                                <div class="card-header">
                                    <div>
                                        <h3 class="card-title">
                                            <span class="material-symbols-outlined" style="color:#6366f1; font-size:18px;">visibility</span>
                                            <span>Live Customer Checkout Form Preview</span>
                                        </h3>
                                        <p class="card-subtitle">Simulated view of injected dynamic fields during ride reservation</p>
                                    </div>
                                    <span class="admin-badge badge-primary">Client Preview</span>
                                </div>
                                <div style="background:#f8fafc; border:1px dashed #cbd5e1; border-radius:var(--radius-sm); padding:16px;">
                                    <div style="font-size:11.5px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:12px;">Active Dynamic Controls</div>
                                    <div id="admin-preview-fields-container" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(240px, 1fr)); gap:12px;">
                                        <!-- Dynamically synced via JavaScript -->
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 3. TRIP PIPELINE WORKFLOW -->
                        <div class="admin-section" id="admin-sec-workflow">
                            <div class="card" style="margin-bottom:20px;">
                                <div class="card-header">
                                    <div>
                                        <h3 class="card-title">
                                            <span class="material-symbols-outlined" style="color:var(--primary); font-size:18px;">linear_scale</span>
                                            <span>Trip Lifecycle State Machine Pipeline</span>
                                        </h3>
                                        <p class="card-subtitle">Configurable booking stages executed by the backend workflow engine</p>
                                    </div>
                                    <span class="notice-tag">Automated Engine</span>
                                </div>

                                <div class="workflow-stages-track" id="admin-workflow-track">
                                    @foreach($workflowStages as $idx => $stage)
                                    <div class="workflow-stage-pill {{ $idx === 1 ? 'active' : '' }}">
                                        <span style="font-size: 16px; color: var(--primary);">0{{ $idx + 1 }}</span>
                                        <div>
                                            <div style="font-size: 12.5px; font-weight: 700;">{{ $stage->stage_name }}</div>
                                            <div style="font-size: 10.5px; color: #64748b; font-weight: 500;">{{ $stage->description }}</div>
                                        </div>
                                    </div>
                                    @if(!$loop->last)
                                    <span class="material-symbols-outlined workflow-stage-arrow">arrow_forward</span>
                                    @endif
                                    @endforeach
                                </div>
                            </div>

                            <!-- Workflow Stage Details Grid -->
                            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(280px, 1fr)); gap:14px;">
                                @foreach($workflowStages as $idx => $stage)
                                <div class="card" style="padding:16px;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                                        <span style="font-size:11px; font-weight:800; color:var(--primary); letter-spacing:0.05em;">STAGE 0{{ $idx + 1 }}</span>
                                        <span class="admin-badge badge-success">Active</span>
                                    </div>
                                    <div style="font-family:var(--font-display); font-size:15px; font-weight:700; color:#0f172a;">{{ $stage->stage_name }}</div>
                                    <div style="font-size:11.5px; color:#64748b; margin:6px 0 12px;">{{ $stage->description }}</div>
                                    <div style="border-top:1px solid #f1f5f9; padding-top:8px; font-size:10.5px; color:#94a3b8; font-family:monospace;">
                                        Key: {{ $stage->stage_key }}
                                    </div>
                                </div>
                                @endforeach
                            </div>
                        </div>

                        <!-- 4. FARES & SURCHARGES -->
                        <div class="admin-section" id="admin-sec-pricing">
                            <div class="card" style="margin-bottom:20px;">
                                <div class="card-header" style="flex-wrap:wrap; gap:12px;">
                                    <div>
                                        <h3 class="card-title">
                                            <span class="material-symbols-outlined" style="color:var(--primary); font-size:20px; vertical-align:middle;">tune</span>
                                            <span>Bulk Rates, Night Stay & Fare Conditions Manager</span>
                                        </h3>
                                        <p class="card-subtitle">Set per-km car type rates, night stay rates & hours, local package hours, and fare conditions in one clean view</p>
                                    </div>
                                    <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                        <span class="admin-badge badge-primary" style="font-size:11px; padding:4px 8px;">{{ count($allCarTypes ?? []) }} Car Types</span>
                                        <span class="admin-badge badge-gold" style="font-size:11px; padding:4px 8px;" id="pricing-night-summary-pill">Night: ₹{{ number_format($nightRate) }} ({{ $nightWindowLabel }})</span>
                                        <span class="admin-badge badge-success" style="font-size:11px; padding:4px 8px;">{{ count($localPackages ?? []) }} Local Pkgs</span>
                                    </div>
                                </div>

                                <!-- Sub-Nav Tabs -->
                                <div class="admin-sub-tabs-bar">
                                    <button type="button" class="admin-sub-tab-btn active admin-pricing-tab-btn" data-tab="car-rates" onclick="switchPricingSubTab('car-rates')">
                                        <span class="material-symbols-outlined" style="font-size:16px;">directions_car</span>
                                        <span>Car Type Per-KM Rates (Bulk)</span>
                                    </button>
                                    <button type="button" class="admin-sub-tab-btn admin-pricing-tab-btn" data-tab="conditions" onclick="switchPricingSubTab('conditions')">
                                        <span class="material-symbols-outlined" style="font-size:16px;">bedtime</span>
                                        <span>Night Stay, Hours & Conditions</span>
                                    </button>
                                    <button type="button" class="admin-sub-tab-btn admin-pricing-tab-btn" data-tab="local-rates" onclick="switchPricingSubTab('local-rates')">
                                        <span class="material-symbols-outlined" style="font-size:16px;">schedule</span>
                                        <span>Local Packages (Hours & Rates)</span>
                                    </button>
                                    <button type="button" class="admin-sub-tab-btn admin-pricing-tab-btn" data-tab="route-rates" onclick="switchPricingSubTab('route-rates')">
                                        <span class="material-symbols-outlined" style="font-size:16px;">alt_route</span>
                                        <span>Outstation Route Bulk Adjust</span>
                                    </button>
                                    <button type="button" class="admin-sub-tab-btn admin-pricing-tab-btn" data-tab="price-fields" onclick="switchPricingSubTab('price-fields')">
                                        <span class="material-symbols-outlined" style="font-size:16px;">add_card</span>
                                        <span>Additional Price Fields</span>
                                    </button>
                                </div>

                                <!-- PANEL 1: BULK CAR TYPE PER-KM RATES -->
                                <div class="admin-pricing-tab-panel" id="admin-pricing-panel-car-rates" style="display:block;">
                                    <!-- Booking Type Selector Bar -->
                                    <div style="padding:12px 18px; background:#fffdf7; border-bottom:1px solid #fde68a; display:flex; gap:10px; align-items:center; justify-content:space-between; flex-wrap:wrap;">
                                        <div style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;" id="pricing-booking-type-pills">
                                            <span style="font-size:11.5px; font-weight:800; color:#92400e; text-transform:uppercase; margin-right:4px;">Booking Type:</span>
                                            <button type="button" class="btn btn-xs btn-primary admin-bt-rate-pill active" data-booking-type="oneway" onclick="switchPricingBookingTypeTab('oneway')">One-Way</button>
                                            <button type="button" class="btn btn-xs btn-outline admin-bt-rate-pill" data-booking-type="roundtrip" onclick="switchPricingBookingTypeTab('roundtrip')">Round-Trip</button>
                                            <button type="button" class="btn btn-xs btn-outline admin-bt-rate-pill" data-booking-type="local" onclick="switchPricingBookingTypeTab('local')">Local Hourly</button>
                                            <button type="button" class="btn btn-xs btn-outline admin-bt-rate-pill" data-booking-type="airport_pickup" onclick="switchPricingBookingTypeTab('airport_pickup')">Airport Pickup</button>
                                            <button type="button" class="btn btn-xs btn-outline admin-bt-rate-pill" data-booking-type="airport_drop" onclick="switchPricingBookingTypeTab('airport_drop')">Airport Drop</button>
                                        </div>
                                        <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                            <span id="pricing-formula-badge" style="font-size:11px; color:#78350f; background:#fef3c7; border:1px solid #fcd34d; border-radius:6px; padding:4px 9px; font-weight:700;">Formula: Base Fare + (Rate/KM × KM) + (Extra KM × Extra KM Rate)</span>
                                            <button type="button" class="btn btn-xs btn-gold" onclick="openAddDynamicFieldModal(true)">
                                                <span class="material-symbols-outlined" style="font-size:14px;">add_card</span>
                                                <span>+ Add Price Field</span>
                                            </button>
                                        </div>
                                    </div>

                                    <div class="admin-bookings-toolbar" style="padding:12px 18px; background:#f8fafc; border-bottom:1px solid #e2e8f0; display:flex; gap:10px; align-items:center; flex-wrap:wrap; justify-content:space-between;">
                                        <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                            <span style="font-size:12px; font-weight:700; color:#334155;">Quick Adjust All:</span>
                                            <button type="button" class="btn btn-xs btn-outline" onclick="applyCarTypeBulkPercent(5)" title="Increase all per-km rates by 5%">+5%</button>
                                            <button type="button" class="btn btn-xs btn-outline" onclick="applyCarTypeBulkPercent(10)" title="Increase all per-km rates by 10%">+10%</button>
                                            <button type="button" class="btn btn-xs btn-outline" onclick="applyCarTypeBulkPercent(-5)" title="Decrease all per-km rates by 5%">-5%</button>
                                            <button type="button" class="btn btn-xs btn-outline" onclick="applyCarTypeFlatDelta(1)" title="Add ₹1/km to all">+₹1/km</button>
                                            <button type="button" class="btn btn-xs btn-outline" onclick="syncCarTypeExtraKm()" title="Match Extra KM rate to Rate/KM">Sync Extra KM = Rate/KM</button>
                                            <button type="button" id="reset-bt-rates-btn" class="btn btn-xs btn-outline-danger" style="display:none;" onclick="resetBookingTypeRates()" title="Revert this booking type to default Car Type rates">Reset to One-Way Defaults</button>
                                        </div>
                                        <button type="button" id="bulk-save-car-rates-btn" class="btn btn-sm btn-primary" onclick="bulkSaveCarTypeRates()">
                                            <span class="material-symbols-outlined" style="font-size:16px;">save</span>
                                            <span id="bulk-save-car-rates-label">Save All Car Type Rates</span>
                                        </button>
                                    </div>

                                    <div class="table-responsive">
                                        <table class="admin-table-compact" id="admin-bulk-car-rates-table">
                                            <thead>
                                                <tr>
                                                    <th>Car Type & Key</th>
                                                    <th>Base Fare (₹)</th>
                                                    <th>Rate / KM (₹)</th>
                                                    <th>Extra KM Rate (₹)</th>
                                                    <th id="bulk-ct-extra-hour-th">Extra Hour Rate (₹)</th>
                                                    <th style="text-align:center;">Active</th>
                                                </tr>
                                            </thead>
                                            <tbody id="admin-bulk-car-rates-tbody">
                                                @forelse($allCarTypes ?? [] as $ct)
                                                <tr data-car-type-id="{{ $ct->id }}" data-category-key="{{ strtolower($ct->category_key) }}">
                                                    <td>
                                                        <div style="font-weight:700; color:#0f172a;">{{ $ct->name }}</div>
                                                        <div style="font-size:11px; color:#64748b;">key: <code>{{ $ct->category_key }}</code> &bull; {{ $ct->seats }}</div>
                                                    </td>
                                                    <td>
                                                        <input type="number" step="50" min="0" class="form-control bulk-ct-min-fare" value="{{ $ct->base_fare_min }}" style="max-width:120px; height:34px; font-weight:700;">
                                                    </td>
                                                    <td>
                                                        <input type="number" step="0.5" min="1" class="form-control bulk-ct-rate-km" value="{{ $ct->rate_per_km }}" style="max-width:110px; height:34px; font-weight:700;">
                                                    </td>
                                                    <td>
                                                        <input type="number" step="0.5" min="0" class="form-control bulk-ct-extra-km" value="{{ $ct->extra_km_rate }}" style="max-width:110px; height:34px;">
                                                    </td>
                                                    <td>
                                                        <input type="number" step="10" min="0" class="form-control bulk-ct-extra-hr" value="{{ $ct->extra_hour_rate ?? 0 }}" style="max-width:110px; height:34px;">
                                                    </td>
                                                    <td style="text-align:center;">
                                                        <input type="checkbox" class="bulk-ct-active" {{ $ct->is_active ? 'checked' : '' }}>
                                                    </td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="6" style="text-align:center; padding:20px; color:#94a3b8;">No car types configured yet.</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                <!-- PANEL 2: NIGHT STAY, HOURS & BOOKING CONDITIONS -->
                                <div class="admin-pricing-tab-panel" id="admin-pricing-panel-conditions" style="display:none; padding:18px 20px;">
                                    <div class="admin-card-grid-split">
                                        <!-- Left: Night Stay & Surcharges -->
                                        <div style="background:#ffffff; border:1px solid #e2e8f0; border-radius:10px; padding:18px;">
                                            <h4 style="font-size:14.5px; font-weight:800; color:#0f172a; margin:0 0 4px; display:flex; align-items:center; gap:6px;">
                                                <span class="material-symbols-outlined" style="color:var(--gold); font-size:18px;">bedtime</span>
                                                <span>Night Stay Rate, Hours & Add-ons</span>
                                            </h4>
                                            <p style="font-size:12px; color:#64748b; margin:0 0 14px;">Saved directly to the server and applied to every live quote & booking.</p>

                                            <div style="display:flex; flex-direction:column; gap:12px;">
                                                <div class="form-group" style="margin:0;">
                                                    <label class="form-label" for="rule-night-charge">Night Stay / Halt Allowance Rate (₹)</label>
                                                    <div class="input-with-icon">
                                                        <span class="material-symbols-outlined">bedtime</span>
                                                        <input type="number" id="rule-night-charge" class="form-control" min="0" step="10" value="{{ $nightRate }}">
                                                    </div>
                                                </div>

                                                <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
                                                    <div class="form-group" style="margin:0;">
                                                        <label class="form-label" for="rule-night-start">Night Hours Start</label>
                                                        <input type="time" id="rule-night-start" class="form-control" value="{{ $nightStartRaw }}">
                                                    </div>
                                                    <div class="form-group" style="margin:0;">
                                                        <label class="form-label" for="rule-night-end">Night Hours End</label>
                                                        <input type="time" id="rule-night-end" class="form-control" value="{{ $nightEndRaw }}">
                                                    </div>
                                                </div>

                                                <div class="form-group" style="margin:0;">
                                                    <label class="form-label" for="rule-pet-charge">Pet Sanitization & Carrier Fee (₹)</label>
                                                    <div class="input-with-icon">
                                                        <span class="material-symbols-outlined">pets</span>
                                                        <input type="number" id="rule-pet-charge" class="form-control" min="0" step="10" value="{{ $petRate }}">
                                                    </div>
                                                </div>

                                                <div class="form-group" style="margin:0;">
                                                    <label class="form-label" for="rule-luggage-charge">Top Roof Luggage Carrier Fee (₹)</label>
                                                    <div class="input-with-icon">
                                                        <span class="material-symbols-outlined">luggage</span>
                                                        <input type="number" id="rule-luggage-charge" class="form-control" min="0" step="10" value="{{ $luggageRate }}">
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Right: Hours, Min KM & Other Conditions -->
                                        <div style="background:#ffffff; border:1px solid #e2e8f0; border-radius:10px; padding:18px;">
                                            <h4 style="font-size:14.5px; font-weight:800; color:#0f172a; margin:0 0 4px; display:flex; align-items:center; gap:6px;">
                                                <span class="material-symbols-outlined" style="color:var(--primary); font-size:18px;">gavel</span>
                                                <span>Hours, Minimum Billing & Other Conditions</span>
                                            </h4>
                                            <p style="font-size:12px; color:#64748b; margin:0 0 14px;">Standard rules shown on trip summary and policy matrix.</p>

                                            <div style="display:flex; flex-direction:column; gap:12px;">
                                                <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
                                                    <div class="form-group" style="margin:0;">
                                                        <label class="form-label" for="rule-rt-min-km">Round-Trip Min KM / Day</label>
                                                        <input type="number" id="rule-rt-min-km" class="form-control" min="0" max="2000" value="{{ $rtMinKm }}">
                                                    </div>
                                                    <div class="form-group" style="margin:0;">
                                                        <label class="form-label" for="rule-driver-allowance">Driver Day Allowance (₹)</label>
                                                        <input type="number" id="rule-driver-allowance" class="form-control" min="0" step="10" value="{{ $driverAllowanceRate }}" title="0 = Included in per-km rate">
                                                    </div>
                                                </div>

                                                <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:10px;">
                                                    <div class="form-group" style="margin:0;">
                                                        <label class="form-label" for="rule-waiting-grace">Free Wait (Mins)</label>
                                                        <input type="number" id="rule-waiting-grace" class="form-control" min="0" max="480" value="{{ $freeWaitMins }}">
                                                    </div>
                                                    <div class="form-group" style="margin:0;">
                                                        <label class="form-label" for="rule-waiting-hour-rate">Extra Hr Wait (₹)</label>
                                                        <input type="number" id="rule-waiting-hour-rate" class="form-control" min="0" step="10" value="{{ $waitHrRate }}">
                                                    </div>
                                                    <div class="form-group" style="margin:0;">
                                                        <label class="form-label" for="rule-free-cancel-hours">Free Cancel (Hrs)</label>
                                                        <input type="number" id="rule-free-cancel-hours" class="form-control" min="0" max="168" value="{{ $freeCancelHrs }}">
                                                    </div>
                                                </div>

                                                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:10px;">
                                                    <div class="form-group" style="margin:0;">
                                                        <label class="form-label" for="rule-bidding-min-pct">Min Bidding Service Charge (%)</label>
                                                        <input type="number" id="rule-bidding-min-pct" class="form-control" min="0" max="90" step="0.5" value="{{ $ps['bidding_min_service_charge_pct'] ?? 15 }}" title="Drivers cannot bid higher than Fare × (1 - Min%)">
                                                    </div>
                                                    <div class="form-group" style="margin:0;">
                                                        <label class="form-label" for="rule-bidding-max-pct">Max Bidding Service Charge / Auto-Win (%)</label>
                                                        <input type="number" id="rule-bidding-max-pct" class="form-control" min="0" max="95" step="0.5" value="{{ $ps['bidding_max_service_charge_pct'] ?? 75 }}" title="Driver reaching Fare × (1 - Max%) becomes instant winner">
                                                    </div>
                                                </div>

                                                <div class="form-group" style="margin:0;">
                                                    <label class="form-label" for="rule-other-conditions">Global Booking Conditions / Notes</label>
                                                    <textarea id="rule-other-conditions" class="form-control" rows="2" placeholder="e.g. Tolls, state taxes & parking as applicable.">{{ $otherCondText }}</textarea>
                                                </div>

                                                <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
                                                    <div class="form-group" style="margin:0;">
                                                        <label class="form-label" for="rule-terms-oneway" style="font-size:11px;">One-Way Terms</label>
                                                        <textarea id="rule-terms-oneway" class="form-control" rows="2" style="font-size:11.5px;">{{ $ps['terms_oneway'] ?? '' }}</textarea>
                                                    </div>
                                                    <div class="form-group" style="margin:0;">
                                                        <label class="form-label" for="rule-terms-roundtrip" style="font-size:11px;">Round-Trip Terms</label>
                                                        <textarea id="rule-terms-roundtrip" class="form-control" rows="2" style="font-size:11.5px;">{{ $ps['terms_roundtrip'] ?? '' }}</textarea>
                                                    </div>
                                                    <div class="form-group" style="margin:0;">
                                                        <label class="form-label" for="rule-terms-local" style="font-size:11px;">Local Rental Terms</label>
                                                        <textarea id="rule-terms-local" class="form-control" rows="2" style="font-size:11.5px;">{{ $ps['terms_local'] ?? '' }}</textarea>
                                                    </div>
                                                    <div class="form-group" style="margin:0;">
                                                        <label class="form-label" for="rule-terms-airport" style="font-size:11px;">Airport Transfer Terms</label>
                                                        <textarea id="rule-terms-airport" class="form-control" rows="2" style="font-size:11.5px;">{{ $ps['terms_airport'] ?? '' }}</textarea>
                                                    </div>
                                                </div>

                                                <button type="button" id="save-pricing-rules-btn" class="btn btn-gold btn-block" onclick="savePricingConditions()" style="margin-top:4px;">
                                                    <span class="material-symbols-outlined">save</span>
                                                    <span>Save Night Stay, Hours & Conditions</span>
                                                </button>
                                                <button type="button" class="btn btn-sm btn-outline btn-block" onclick="switchAdminSection('system'); switchSystemSubTab('payments');" style="margin-top:6px;">
                                                    <span class="material-symbols-outlined" style="font-size:16px;">payments</span>
                                                    <span>Configure Checkout Payment Modes & Advance %</span>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- PANEL 3: LOCAL PACKAGES BULK HOURS & RATES -->
                                <div class="admin-pricing-tab-panel" id="admin-pricing-panel-local-rates" style="display:none;">
                                    <div class="admin-bookings-toolbar" style="padding:12px 18px; background:#f8fafc; border-bottom:1px solid #e2e8f0; display:flex; gap:12px; align-items:center; flex-wrap:wrap; justify-content:space-between;">
                                        <span style="font-size:12px; color:#475569;">Edit local rental hours, included KMs, package fares, and extra hour/km overrun rates together.</span>
                                        <button type="button" id="bulk-save-local-packages-btn" class="btn btn-sm btn-primary" onclick="bulkSaveLocalPackages()">
                                            <span class="material-symbols-outlined" style="font-size:16px;">save</span>
                                            <span>Save All Local Packages</span>
                                        </button>
                                    </div>

                                    <div class="table-responsive">
                                        <table class="admin-table-compact" id="admin-bulk-local-packages-table">
                                            <thead>
                                                <tr>
                                                    <th>Package</th>
                                                    <th>Hours</th>
                                                    <th>Included KM</th>
                                                    <th>Sedan Fare (₹)</th>
                                                    <th>SUV Fare (₹)</th>
                                                    <th>Extra KM (₹/km)</th>
                                                    <th>Extra Hour (₹/hr)</th>
                                                    <th style="text-align:center;">Active</th>
                                                </tr>
                                            </thead>
                                            <tbody id="admin-bulk-local-packages-tbody">
                                                @forelse($localPackages ?? [] as $lp)
                                                <tr data-package-id="{{ $lp->id }}">
                                                    <td>
                                                        <div style="font-weight:700; color:#0f172a;">{{ $lp->name }}</div>
                                                        <div style="font-size:11px; color:#64748b;"><code>{{ $lp->package_code }}</code> &bull; {{ $lp->city }}</div>
                                                    </td>
                                                    <td><input type="number" min="1" class="form-control bulk-lp-hours" value="{{ $lp->duration_hours }}" style="max-width:80px; height:34px;"></td>
                                                    <td><input type="number" min="1" class="form-control bulk-lp-km" value="{{ $lp->included_km }}" style="max-width:90px; height:34px;"></td>
                                                    <td><input type="number" min="0" step="50" class="form-control bulk-lp-sedan" value="{{ $lp->sedan_fare }}" style="max-width:105px; height:34px; font-weight:700;"></td>
                                                    <td><input type="number" min="0" step="50" class="form-control bulk-lp-suv" value="{{ $lp->suv_fare }}" style="max-width:105px; height:34px; font-weight:700;"></td>
                                                    <td><input type="number" min="0" step="0.5" class="form-control bulk-lp-extra-km" value="{{ $lp->extra_km_rate }}" style="max-width:95px; height:34px;"></td>
                                                    <td><input type="number" min="0" step="10" class="form-control bulk-lp-extra-hr" value="{{ $lp->extra_hour_rate }}" style="max-width:95px; height:34px;"></td>
                                                    <td style="text-align:center;"><input type="checkbox" class="bulk-lp-active" {{ $lp->is_active ? 'checked' : '' }}></td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="8" style="text-align:center; padding:20px; color:#94a3b8;">No local packages configured yet.</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                <!-- PANEL 4: OUTSTATION ROUTE BULK ADJUST -->
                                <div class="admin-pricing-tab-panel" id="admin-pricing-panel-route-rates" style="display:none; padding:18px 20px;">
                                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:14px; margin-bottom:16px;">
                                        <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:14px;">
                                            <div style="font-weight:700; font-size:13px; color:#0f172a; margin-bottom:4px;">1. Sync All Routes to Car Type Per-KM Rates</div>
                                            <p style="font-size:11.5px; color:#64748b; margin:0 0 10px;">Clears custom fixed route overrides so every outstation route calculates dynamically from your Car Type ₹/km rates + route toll.</p>
                                            <button type="button" class="btn btn-sm btn-outline" onclick="bulkAdjustCabRoutes('use_car_type_rates')">Use Car Type Rates Everywhere</button>
                                        </div>

                                        <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:14px;">
                                            <div style="font-weight:700; font-size:13px; color:#0f172a; margin-bottom:4px;">2. Bulk Set Round-Trip Return Discount %</div>
                                            <p style="font-size:11.5px; color:#64748b; margin:0 0 10px;">Apply a uniform return discount percentage across all outstation routes.</p>
                                            <div style="display:flex; gap:8px; align-items:center;">
                                                <input type="number" id="bulk-route-rt-discount" class="form-control" min="0" max="100" step="1" value="5" style="max-width:95px; height:34px;">
                                                <button type="button" class="btn btn-sm btn-primary" onclick="bulkAdjustCabRoutes('set_roundtrip_discount')">Apply %</button>
                                            </div>
                                        </div>

                                        <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:14px;">
                                            <div style="font-weight:700; font-size:13px; color:#0f172a; margin-bottom:4px;">3. Bulk Adjust Custom Route Fares (%)</div>
                                            <p style="font-size:11.5px; color:#64748b; margin:0 0 10px;">Scale any existing fixed route overrides by a percentage (e.g. 10 or -5).</p>
                                            <div style="display:flex; gap:8px; align-items:center;">
                                                <input type="number" id="bulk-route-percent" class="form-control" min="-90" max="500" step="1" value="10" style="max-width:95px; height:34px;">
                                                <button type="button" class="btn btn-sm btn-gold" onclick="bulkAdjustCabRoutes('percent_adjust')">Scale Fares</button>
                                            </div>
                                        </div>
                                    </div>

                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                                        <span style="font-size:12px; font-weight:700; color:#334155;">Inline Route Tolls & Return Discount ({{ count($allCabRoutes ?? []) }} routes)</span>
                                        <button type="button" class="btn btn-sm btn-primary" onclick="bulkAdjustCabRoutes('inline_save')">
                                            <span class="material-symbols-outlined" style="font-size:16px;">save</span>
                                            <span>Save Inline Route Edits</span>
                                        </button>
                                    </div>
                                    <div class="table-responsive" style="max-height:360px; overflow-y:auto;">
                                        <table class="admin-table-compact" id="admin-bulk-routes-table">
                                            <thead>
                                                <tr>
                                                    <th>Route</th>
                                                    <th>Distance</th>
                                                    <th>Base Toll (₹)</th>
                                                    <th>Return Disc (%)</th>
                                                    <th>Route Add'l (₹)</th>
                                                    <th>Additional Label</th>
                                                    <th>Sedan Override (₹)</th>
                                                    <th>SUV Override (₹)</th>
                                                </tr>
                                            </thead>
                                            <tbody id="admin-bulk-routes-tbody">
                                                @forelse($allCabRoutes ?? [] as $cr)
                                                <tr data-route-id="{{ $cr->id }}">
                                                    <td style="font-weight:700; color:#0f172a;">{{ $cr->from_city }} → {{ $cr->to_city }}</td>
                                                    <td>{{ $cr->distance_km }} km</td>
                                                    <td><input type="number" min="0" class="form-control bulk-rt-toll" value="{{ $cr->base_toll }}" style="max-width:90px; height:32px;"></td>
                                                    <td><input type="number" min="0" max="100" step="0.5" class="form-control bulk-rt-disc" value="{{ $cr->roundtrip_discount_pct ?? 0 }}" style="max-width:80px; height:32px;"></td>
                                                    <td><input type="number" min="0" step="10" class="form-control bulk-rt-additional" value="{{ $cr->additional_amount }}" placeholder="0" style="max-width:95px; height:32px;"></td>
                                                    <td><input type="text" class="form-control bulk-rt-additional-label" value="{{ $cr->additional_amount_label }}" placeholder="e.g. Ghat / State Fee" style="min-width:130px; height:32px;"></td>
                                                    <td><input type="number" min="0" class="form-control bulk-rt-sedan" value="{{ $cr->sedan_fare }}" placeholder="Auto" style="max-width:95px; height:32px;"></td>
                                                    <td><input type="number" min="0" class="form-control bulk-rt-suv" value="{{ $cr->suv_fare }}" placeholder="Auto" style="max-width:95px; height:32px;"></td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="8" style="text-align:center; padding:20px; color:#94a3b8;">No routes configured yet.</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                <!-- PANEL 5: ADMIN ADDITIONAL PRICE FIELDS -->
                                <div class="admin-pricing-tab-panel" id="admin-pricing-panel-price-fields" style="display:none; padding:18px 20px;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:14px;">
                                        <div>
                                            <h4 style="font-size:14.5px; font-weight:800; color:#0f172a; margin:0 0 3px;">Additional Dynamic Price Fields</h4>
                                            <p style="font-size:12px; color:#64748b; margin:0;">Configure flat, per-km, or percentage surcharges scoped to a specific route type, specific corridor, and/or booking type.</p>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-primary" onclick="openAddDynamicFieldModal(true)">
                                            <span class="material-symbols-outlined" style="font-size:16px;">add_card</span>
                                            <span>Add Additional Price Field</span>
                                        </button>
                                    </div>
                                    <div id="admin-pricing-price-fields-list"></div>
                                </div>
                            </div>
                        </div>

                        <!-- ======================================================== -->
                        <!-- 4C. COUPONS & CONDITIONAL PROMOTIONS -->
                        <div class="admin-section" id="admin-sec-coupons">
                            <div class="card" style="margin-bottom:20px;">
                                <div class="card-header" style="flex-wrap:wrap; gap:12px;">
                                    <div>
                                        <h3 class="card-title">
                                            <span class="material-symbols-outlined" style="color:var(--primary); font-size:20px; vertical-align:middle;">local_offer</span>
                                            <span>Discount Coupons &amp; Auto-Applied Promotions</span>
                                        </h3>
                                        <p class="card-subtitle">Design conditional discounts by date range, booking type, car type, route, customer, driver, max redemptions, and checkout auto-apply rules</p>
                                    </div>
                                    <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                        <button type="button" class="btn btn-sm btn-outline" onclick="loadAdminCoupons()">
                                            <span class="material-symbols-outlined" style="font-size:15px;">refresh</span>
                                            <span>Refresh</span>
                                        </button>
                                        <button type="button" id="admin-add-coupon-btn" class="btn btn-sm btn-primary" onclick="openAddCouponModal()">
                                            <span class="material-symbols-outlined" style="font-size:16px;">add</span>
                                            <span>Issue Discount Coupon</span>
                                        </button>
                                    </div>
                                </div>

                                <div class="admin-bookings-toolbar">
                                    <div class="admin-search-box">
                                        <span class="material-symbols-outlined">search</span>
                                        <input type="text" id="admin-coupon-search-input" placeholder="Search promo code or title..." oninput="loadAdminCoupons()">
                                    </div>
                                    <div class="admin-toolbar-filters">
                                        <div class="admin-filter-item">
                                            <label>Filter:</label>
                                            <select id="admin-coupon-filter-status" onchange="loadAdminCoupons()">
                                                <option value="all">All Coupons</option>
                                                <option value="active">Active Only</option>
                                                <option value="auto_apply">Auto-Applied Only</option>
                                                <option value="inactive">Inactive</option>
                                            </select>
                                        </div>
                                        <span class="admin-count-pill" id="admin-coupons-filter-count">{{ count($allCoupons ?? $coupons ?? []) }} Coupons</span>
                                    </div>
                                </div>

                                <div class="admin-table-responsive">
                                    <table class="admin-data-table admin-table-compact" id="admin-coupons-table">
                                        <thead>
                                            <tr>
                                                <th>Promo Code &amp; Title</th>
                                                <th>Discount Value</th>
                                                <th>Conditional Logic (Date / Type / Car / Route / User / Driver)</th>
                                                <th>Max Redemptions &amp; Per User</th>
                                                <th>Checkout Mode</th>
                                                <th>Status</th>
                                                <th style="text-align:right;">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody id="admin-coupons-tbody">
                                            <tr><td colspan="7" style="text-align:center; padding:24px; color:#94a3b8;">Click Refresh or Coupons tab to load promotions...</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <!-- 4B. BOOKING TYPES & PACKAGES MANAGEMENT (Admin Master)   -->
                        <!-- ======================================================== -->
                        @php
                            $activeRouteCarTypes = ($allCarTypes ?? collect())->where('is_active', true)->values();
                            if ($activeRouteCarTypes->isEmpty()) {
                                $activeRouteCarTypes = ($allCarTypes ?? collect())->values();
                            }
@endphp
                        <div class="admin-section" id="admin-sec-booking-types">
                            <div class="card" style="margin-bottom:20px;">
                                <div class="card-header" style="flex-wrap:wrap; gap:12px;">
                                    <div>
                                        <h3 class="card-title">
                                            <span class="material-symbols-outlined" style="color:var(--primary); font-size:20px; vertical-align:middle;">category</span>
                                            <span>Master Booking Types, Routes & Fares Manager</span>
                                        </h3>
                                        <p class="card-subtitle">Uniform modular management for Outstation Highway Routes (One Way & Round Trip), Local Hourly Packages, Airport Transit Hubs, and City Fare Rules</p>
                                    </div>
                                    <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                        <span class="admin-badge badge-primary" style="font-size:11px; padding:4px 8px;" id="admin-bt-total-routes-pill">{{ count($allCabRoutes) }} One-Way</span>
                                        <span class="admin-badge badge-success" style="font-size:11px; padding:4px 8px;" id="admin-bt-total-roundtrip-pill">{{ count($allCabRoutes) }} Round-Trip</span>
                                        <span class="admin-badge badge-warning" style="font-size:11px; padding:4px 8px;" id="admin-bt-total-packages-pill">{{ count($localPackages) }} Local Pkgs</span>
                                        <span class="admin-badge badge-gold" style="font-size:11px; padding:4px 8px;" id="admin-bt-total-airports-pill">{{ count($airportHubs) }} Airports</span>
                                    </div>
                                </div>

                                <!-- Modular Sub-Nav Tabs -->
                                <div class="admin-sub-tabs-bar">
                                    <button type="button" class="admin-sub-tab-btn active admin-bt-tab-btn" data-tab="oneway" onclick="switchBookingTypeTab('oneway')">
                                        <span class="material-symbols-outlined" style="font-size:16px;">arrow_forward</span>
                                        <span>One-Way (Outstation Highway Routes)</span>
                                        <span class="badge-pill" id="admin-tab-count-outstation">{{ count($allCabRoutes) }}</span>
                                    </button>
                                    <button type="button" class="admin-sub-tab-btn admin-bt-tab-btn" data-tab="roundtrip" onclick="switchBookingTypeTab('roundtrip')">
                                        <span class="material-symbols-outlined" style="font-size:16px;">sync_alt</span>
                                        <span>Round-Trip Outstation</span>
                                        <span class="badge-pill" id="admin-tab-count-roundtrip">{{ count($allCabRoutes) }}</span>
                                    </button>
                                    <button type="button" class="admin-sub-tab-btn admin-bt-tab-btn" data-tab="local" onclick="switchBookingTypeTab('local')">
                                        <span class="material-symbols-outlined" style="font-size:16px;">schedule</span>
                                        <span>Local Hourly Packages</span>
                                        <span class="badge-pill" id="admin-tab-count-local">{{ count($localPackages) }}</span>
                                    </button>
                                    <button type="button" class="admin-sub-tab-btn admin-bt-tab-btn" data-tab="airport" onclick="switchBookingTypeTab('airport')">
                                        <span class="material-symbols-outlined" style="font-size:16px;">flight</span>
                                        <span>Airport Transit Hubs</span>
                                        <span class="badge-pill" id="admin-tab-count-airport">{{ count($airportHubs) }}</span>
                                    </button>
                                    <button type="button" class="admin-sub-tab-btn admin-bt-tab-btn" data-tab="rules" onclick="switchBookingTypeTab('rules')">
                                        <span class="material-symbols-outlined" style="font-size:16px;">rule</span>
                                        <span>Fare Rules & Policy Matrix</span>
                                    </button>
                                </div>

                                <!-- SUB-PANEL 1: ONE-WAY OUTSTATION HIGHWAY ROUTES -->
                                <div class="admin-bt-tab-panel" id="admin-bt-panel-oneway" style="display:block;">
                                    <div id="admin-bt-quick-add-route-bar" style="padding:10px 18px; background:#eff6ff; border-bottom:1px solid #bfdbfe; display:flex; gap:10px; align-items:center; flex-wrap:wrap; justify-content:space-between;">
                                        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; flex:1;">
                                            <span style="font-size:11.5px; font-weight:800; color:#1e40af; display:inline-flex; align-items:center; gap:5px;">
                                                <span class="material-symbols-outlined" style="font-size:16px;">add_road</span>
                                                <span>Quick Add Route:</span>
                                            </span>
                                            <input type="text" id="admin-bt-quick-from" class="form-control" list="route-cities-list" placeholder="From City (e.g. Murshidabad)" style="max-width:190px; height:32px; font-size:12px;">
                                            <button type="button" class="btn btn-xs btn-outline" onclick="swapQuickAddRouteCities()" title="Swap From & To" style="height:32px; padding:0 8px;">⇄</button>
                                            <input type="text" id="admin-bt-quick-to" class="form-control" list="route-cities-list" placeholder="To City (e.g. Kolkata)" style="max-width:190px; height:32px; font-size:12px;">
                                            <button type="button" class="btn btn-sm btn-primary" onclick="quickCalculateAndOpenRouteModal()" style="height:32px; display:inline-flex; align-items:center; gap:5px;">
                                                <span class="material-symbols-outlined" style="font-size:15px;">calculate</span>
                                                <span>Calculate &amp; Add Route</span>
                                            </button>
                                        </div>
                                        <span style="font-size:11px; color:#475569;">Pre-fills cities &amp; auto-calculates distance &amp; customer fares in the popup</span>
                                    </div>
                                    <div class="admin-bookings-toolbar" style="padding:12px 18px; background:#f8fafc; border-bottom:1px solid #e2e8f0; display:flex; gap:12px; align-items:center; flex-wrap:wrap; justify-content:space-between;">
                                        <div style="display:flex; gap:12px; align-items:center; flex:1; flex-wrap:wrap;">
                                            <div class="admin-search-box" style="flex:1; min-width:190px; max-width:260px;">
                                                <span class="material-symbols-outlined">search</span>
                                                <input type="text" id="admin-bt-route-search-input" placeholder="Search from or to city..." oninput="handleCabRouteSearch(this.value)">
                                            </div>
                                            <div class="admin-filter-item">
                                                <label>Status:</label>
                                                <select id="admin-bt-route-filter-status" onchange="handleCabRouteFilter()">
                                                    <option value="all">All Routes</option>
                                                    <option value="active">Active Only</option>
                                                    <option value="inactive">Inactive</option>
                                                </select>
                                            </div>
                                            <div class="admin-filter-item">
                                                <label>Car Type:</label>
                                                <select id="bt-oneway-default-car-select" class="booking-type-car-select" onchange="saveBookingTypeCarTypeRule('oneway', this.value)" title="Optional default Car Type for One-Way bookings">
                                                    <option value="">-- Any / All Car Types --</option>
                                                    @foreach(($allCarTypes ?? collect())->where('is_active', true) as $ct)
                                                        <option value="{{ strtolower($ct->category_key) }}" {{ ($platformSettings['default_car_type_oneway'] ?? '') === strtolower($ct->category_key) ? 'selected' : '' }}>{{ $ct->name }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <span class="admin-count-pill" id="admin-bt-routes-filter-count">{{ count($allCabRoutes) }} Routes</span>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-primary" onclick="openAddCabRouteModal()">
                                            <span class="material-symbols-outlined" style="font-size:16px;">add</span>
                                            <span>Add One-Way / Highway Route</span>
                                        </button>
                                    </div>

                                    <div class="table-responsive">
                                        <table class="admin-table-compact">
                                            <thead>
                                                <tr>
                                                    <th>Highway Route & Schedule</th>
                                                    <th>Distance</th>
                                                    <th>Est. Time</th>
                                                    <th>Highway Toll</th>
                                                    <th>Fare Schedule as per Car Type</th>
                                                    <th>Roundtrip Policy</th>
                                                    <th>Status</th>
                                                    <th style="text-align:right;">Actions</th>
                                                </tr>
                                            </thead>
                                            <tbody id="admin-bt-routes-tbody">
                                                @forelse($allCabRoutes as $cr)
                                                <tr id="admin-bt-cab-route-row-{{ $cr->id }}" data-route-id="{{ $cr->id }}" data-status="{{ $cr->is_active ? 'active' : 'inactive' }}" data-search="{{ strtolower($cr->from_city . ' ' . $cr->to_city) }}">
                                                    <td>
                                                        <div style="font-weight:700; color:#0f172a; display:flex; align-items:center; gap:6px;">
                                                            <span>{{ $cr->from_city }}</span>
                                                            <span style="color:var(--primary);">➔</span>
                                                            <span>{{ $cr->to_city }}</span>
                                                        </div>
                                                        @if(!empty($cr->departure_schedule))
                                                            <div style="font-size:11px; color:#0284c7; font-weight:600; margin-top:2px;">
                                                                ⏱️ {{ $cr->departure_schedule }}
                                                                <span class="admin-badge badge-info" style="font-size:9px; padding:1px 5px;">{{ $cr->schedule_frequency ?: 'Daily Express' }}</span>
                                                            </div>
                                                        @else
                                                            <div style="font-size:11px; color:#64748b;">Daily Corridor &bull; On-Demand 24x7</div>
                                                        @endif
                                                    </td>
                                                    <td>
                                                        <span class="admin-badge badge-primary" style="font-family:monospace; font-size:11.5px;">
                                                            🛣️ {{ $cr->distance_km }} KM
                                                        </span>
                                                    </td>
                                                    <td>
                                                        <span style="font-size:11.5px; font-weight:600; color:#334155;">⏱️ {{ $cr->estimated_time }}</span>
                                                    </td>
                                                    <td>
                                                        <strong style="color:#0f172a;">₹{{ number_format($cr->base_toll) }}</strong>
                                                    </td>
                                                    <td>
                                                        <div class="admin-route-fare-schedule" data-route-id="{{ $cr->id }}" data-roundtrip="0" style="font-size:11px; line-height:1.5; color:#334155; display:flex; flex-wrap:wrap; gap:4px 10px;">
                                                            @foreach($activeRouteCarTypes as $ct)
                                                                @php $ctFare = round($cr->getFareForCarType($ct->category_key, (float) $ct->rate_per_km, (float) ($ct->base_fare_min ?? 0))); @endphp
                                                                <span>{{ $ct->name }}: <strong>₹{{ number_format($ctFare) }}</strong></span>
                                                            @endforeach
                                                            @if((float) ($cr->additional_amount ?? 0) > 0)
                                                                <div style="width:100%; font-size:10.5px; color:#0369a1; font-weight:700;">+ ₹{{ number_format($cr->additional_amount) }} ({{ $cr->additional_amount_label ?: 'Route additional' }})</div>
                                                            @endif
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <span style="font-size:11px; color:#16a34a; font-weight:600;">
                                                            {{ $cr->roundtrip_discount_pct > 0 ? $cr->roundtrip_discount_pct . '% Return Disc.' : $rtMinKm . ' KM/Day Min' }}
                                                        </span>
                                                        @if(!empty($cr->default_car_type))
                                                            <div style="margin-top:3px;"><span class="admin-badge badge-secondary" style="font-size:9.5px; padding:1px 5px;" title="Specific Car Type">Car: {{ strtoupper($cr->default_car_type) }}</span></div>
                                                        @endif
                                                    </td>
                                                    <td>
                                                        @if($cr->is_active)
                                                            <span class="admin-badge badge-success" style="cursor:pointer;" onclick="toggleCabRouteStatus({{ $cr->id }})" id="bt-cab-route-status-badge-{{ $cr->id }}" title="Click to toggle status">Active</span>
                                                        @else
                                                            <span class="admin-badge badge-danger" style="cursor:pointer;" onclick="toggleCabRouteStatus({{ $cr->id }})" id="bt-cab-route-status-badge-{{ $cr->id }}" title="Click to toggle status">Inactive</span>
                                                        @endif
                                                    </td>
                                                    <td style="text-align:right;">
                                                        <div class="admin-action-btn-group" style="justify-content:flex-end;">
                                                            <button type="button" class="admin-btn-action btn-action-edit" onclick="openEditCabRouteModal({{ $cr->id }})" title="Edit Route">
                                                                <span class="material-symbols-outlined">edit</span>
                                                            </button>
                                                            <button type="button" class="admin-btn-action btn-action-delete" onclick="deleteCabRoute({{ $cr->id }})" title="Delete Route">
                                                                <span class="material-symbols-outlined">delete</span>
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="8" style="text-align:center; padding:20px; color:#94a3b8;">No outstation routes configured yet.</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                <!-- SUB-PANEL 2: ROUND-TRIP OUTSTATION ROUTES & DISCOUNTS -->
                                <div class="admin-bt-tab-panel" id="admin-bt-panel-roundtrip" style="display:none;">
                                    <div class="admin-bookings-toolbar" style="padding:12px 18px; background:#f8fafc; border-bottom:1px solid #e2e8f0; display:flex; gap:12px; align-items:center; flex-wrap:wrap; justify-content:space-between;">
                                        <div style="display:flex; gap:12px; align-items:center; flex:1; flex-wrap:wrap;">
                                            <div class="admin-search-box" style="flex:1; min-width:190px; max-width:260px;">
                                                <span class="material-symbols-outlined">search</span>
                                                <input type="text" id="admin-bt-rt-route-search-input" placeholder="Search round-trip corridor..." oninput="handleCabRouteSearch(this.value)">
                                            </div>
                                            <div class="admin-filter-item">
                                                <label>Status:</label>
                                                <select id="admin-bt-rt-route-filter-status" onchange="handleCabRouteFilter()">
                                                    <option value="all">All Routes</option>
                                                    <option value="active">Active Only</option>
                                                    <option value="inactive">Inactive</option>
                                                </select>
                                            </div>
                                            <div class="admin-filter-item">
                                                <label>Car Type:</label>
                                                <select id="bt-rt-default-car-select" class="booking-type-car-select" onchange="saveBookingTypeCarTypeRule('roundtrip', this.value)" title="Optional default Car Type for Round-Trip bookings">
                                                    <option value="">-- Any / All Car Types --</option>
                                                    @foreach(($allCarTypes ?? collect())->where('is_active', true) as $ct)
                                                        <option value="{{ strtolower($ct->category_key) }}" {{ ($platformSettings['default_car_type_roundtrip'] ?? '') === strtolower($ct->category_key) ? 'selected' : '' }}>{{ $ct->name }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <span class="admin-count-pill" id="admin-bt-rt-routes-filter-count">{{ count($allCabRoutes) }} Routes</span>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-primary" onclick="openAddCabRouteModal()">
                                            <span class="material-symbols-outlined" style="font-size:16px;">add</span>
                                            <span>Add Round-Trip Route</span>
                                        </button>
                                    </div>

                                    <div class="table-responsive">
                                        <table class="admin-table-compact">
                                            <thead>
                                                <tr>
                                                    <th>Round-Trip Corridor</th>
                                                    <th>Return Distance</th>
                                                    <th>Return Discount & Policy</th>
                                                    <th>Round-Trip Fare Schedule (2x - Disc.)</th>
                                                    <th>Specific Car Type</th>
                                                    <th>Status</th>
                                                    <th style="text-align:right;">Actions</th>
                                                </tr>
                                            </thead>
                                            <tbody id="admin-bt-roundtrip-routes-tbody">
                                                @forelse($allCabRoutes as $cr)
                                                @php
                                                    $discFactor = max(0, 1 - (($cr->roundtrip_discount_pct ?? 0) / 100));
                        @endphp
                                                <tr id="admin-bt-rt-route-row-{{ $cr->id }}" data-route-id="{{ $cr->id }}" data-status="{{ $cr->is_active ? 'active' : 'inactive' }}" data-search="{{ strtolower($cr->from_city . ' ' . $cr->to_city) }}">
                                                    <td>
                                                        <div style="font-weight:700; color:#0f172a; display:flex; align-items:center; gap:6px;">
                                                            <span>{{ $cr->from_city }}</span>
                                                            <span style="color:#16a34a;">⇄</span>
                                                            <span>{{ $cr->to_city }}</span>
                                                        </div>
                                                        <div style="font-size:11px; color:#64748b;">Round-Trip &bull; Night Halt ₹{{ number_format($nightRate) }}/night</div>
                                                    </td>
                                                    <td>
                                                        <span class="admin-badge badge-primary" style="font-family:monospace; font-size:11.5px;">
                                                            🔁 {{ $cr->distance_km * 2 }} KM
                                                        </span>
                                                        <div style="font-size:10.5px; color:#64748b; margin-top:2px;">{{ $rtMinKm }} KM/Day Min</div>
                                                    </td>
                                                    <td>
                                                        <span style="font-size:11.5px; color:#16a34a; font-weight:700;">
                                                            {{ $cr->roundtrip_discount_pct > 0 ? $cr->roundtrip_discount_pct . '% Return Disc.' : 'Standard (0% Disc.)' }}
                                                        </span>
                                                    </td>
                                                    <td>
                                                        <div class="admin-route-fare-schedule" data-route-id="{{ $cr->id }}" data-roundtrip="1" style="font-size:11px; line-height:1.5; color:#334155; display:flex; flex-wrap:wrap; gap:4px 10px;">
                                                            @foreach($activeRouteCarTypes as $ct)
                                                                @php
                                                                    $ctOneWay = $cr->getFareForCarType($ct->category_key, (float) $ct->rate_per_km, (float) ($ct->base_fare_min ?? 0), false);
                                                                    $ctRtFare = round(($ctOneWay * 2) * $discFactor) + round((float) ($cr->additional_amount ?? 0));
                                                                @endphp
                                                                <span>{{ $ct->name }}: <strong>₹{{ number_format($ctRtFare) }}</strong></span>
                                                            @endforeach
                                                            @if((float) ($cr->additional_amount ?? 0) > 0)
                                                                <div style="width:100%; font-size:10.5px; color:#0369a1; font-weight:700;">+ ₹{{ number_format($cr->additional_amount) }} ({{ $cr->additional_amount_label ?: 'Route additional' }})</div>
                                                            @endif
                                                        </div>
                                                    </td>
                                                    <td>
                                                        @if(!empty($cr->default_car_type))
                                                            <span class="admin-badge badge-secondary" style="font-size:10px; padding:2px 6px;">Car: {{ strtoupper($cr->default_car_type) }}</span>
                                                        @else
                                                            <span style="font-size:11px; color:#94a3b8;">Any Car Type</span>
                                                        @endif
                                                    </td>
                                                    <td>
                                                        @if($cr->is_active)
                                                            <span class="admin-badge badge-success" style="cursor:pointer;" onclick="toggleCabRouteStatus({{ $cr->id }})" id="bt-rt-route-status-badge-{{ $cr->id }}" title="Click to toggle status">Active</span>
                                                        @else
                                                            <span class="admin-badge badge-danger" style="cursor:pointer;" onclick="toggleCabRouteStatus({{ $cr->id }})" id="bt-rt-route-status-badge-{{ $cr->id }}" title="Click to toggle status">Inactive</span>
                                                        @endif
                                                    </td>
                                                    <td style="text-align:right;">
                                                        <div class="admin-action-btn-group" style="justify-content:flex-end;">
                                                            <button type="button" class="admin-btn-action btn-action-edit" onclick="openEditCabRouteModal({{ $cr->id }})" title="Edit Route & Return Discount">
                                                                <span class="material-symbols-outlined">edit</span>
                                                            </button>
                                                            <button type="button" class="admin-btn-action btn-action-delete" onclick="deleteCabRoute({{ $cr->id }})" title="Delete Route">
                                                                <span class="material-symbols-outlined">delete</span>
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="7" style="text-align:center; padding:20px; color:#94a3b8;">No round-trip routes configured yet.</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                <!-- SUB-PANEL 2: LOCAL HOURLY RENTAL PACKAGES -->
                                <div class="admin-bt-tab-panel" id="admin-bt-panel-local" style="display:none;">
                                    <div class="admin-bookings-toolbar" style="padding:12px 18px; background:#f8fafc; border-bottom:1px solid #e2e8f0; display:flex; gap:12px; align-items:center; flex-wrap:wrap; justify-content:space-between;">
                                        <div style="display:flex; gap:12px; align-items:center; flex:1; max-width:550px;">
                                            <div class="admin-search-box" style="flex:1;">
                                                <span class="material-symbols-outlined">search</span>
                                                <input type="text" id="admin-local-pkg-search-input" placeholder="Search package code, name or city..." oninput="handleLocalPackageSearch(this.value)">
                                            </div>
                                            <div class="admin-filter-item">
                                                <label>Status:</label>
                                                <select id="admin-local-pkg-filter-status" onchange="handleLocalPackageFilter()">
                                                    <option value="all">All Packages</option>
                                                    <option value="active">Active Only</option>
                                                    <option value="inactive">Inactive</option>
                                                </select>
                                            </div>
                                            <span class="admin-count-pill" id="admin-local-packages-filter-count">{{ count($localPackages) }} Packages</span>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-primary" onclick="openAddLocalPackageModal()">
                                            <span class="material-symbols-outlined" style="font-size:16px;">add</span>
                                            <span>Add Local Package</span>
                                        </button>
                                    </div>

                                    <div class="table-responsive">
                                        <table class="admin-table-compact">
                                            <thead>
                                                <tr>
                                                    <th>Package Code & Name</th>
                                                    <th>Applicable City</th>
                                                    <th>Duration & Distance</th>
                                                    <th>Sedan Package Rate</th>
                                                    <th>SUV Package Rate</th>
                                                    <th>Overrun Extra Charges</th>
                                                    <th>Status</th>
                                                    <th style="text-align:right;">Actions</th>
                                                </tr>
                                            </thead>
                                            <tbody id="admin-local-packages-tbody">
                                                @forelse($localPackages as $lp)
                                                <tr id="admin-local-pkg-row-{{ $lp->id }}" data-status="{{ $lp->is_active ? 'active' : 'inactive' }}" data-search="{{ strtolower($lp->package_code . ' ' . $lp->name . ' ' . $lp->city) }}">
                                                    <td>
                                                        <div style="font-weight:700; color:#0f172a;">{{ $lp->name }}</div>
                                                        <div style="font-size:11px; font-family:monospace; color:#64748b;">Code: <strong>{{ $lp->package_code }}</strong></div>
                                                    </td>
                                                    <td>
                                                        <span class="admin-badge badge-info" style="font-size:11px;">📍 {{ $lp->city }}</span>
                                                    </td>
                                                    <td>
                                                        <span style="font-size:11.5px; font-weight:600; color:#334155;">⏱️ {{ $lp->duration_hours }} hrs &bull; 🛣️ {{ $lp->included_km }} km</span>
                                                    </td>
                                                    <td>
                                                        <strong style="color:var(--primary); font-size:13px;">₹{{ number_format($lp->sedan_fare) }}</strong>
                                                    </td>
                                                    <td>
                                                        <strong style="color:var(--primary); font-size:13px;">₹{{ number_format($lp->suv_fare) }}</strong>
                                                    </td>
                                                    <td>
                                                        <span style="font-size:11px; color:#64748b;">+₹{{ number_format($lp->extra_km_rate) }}/km &bull; +₹{{ number_format($lp->extra_hour_rate) }}/hr</span>
                                                        @if(!empty($lp->default_car_type))
                                                            <div style="margin-top:3px;"><span class="admin-badge badge-secondary" style="font-size:9.5px; padding:1px 5px;" title="Specific Car Type">Car: {{ strtoupper($lp->default_car_type) }}</span></div>
                                                        @endif
                                                    </td>
                                                    <td>
                                                        @if($lp->is_active)
                                                            <span class="admin-badge badge-success" style="cursor:pointer;" onclick="toggleLocalPackageStatus({{ $lp->id }})" id="local-pkg-status-badge-{{ $lp->id }}" title="Click to toggle status">Active</span>
                                                        @else
                                                            <span class="admin-badge badge-danger" style="cursor:pointer;" onclick="toggleLocalPackageStatus({{ $lp->id }})" id="local-pkg-status-badge-{{ $lp->id }}" title="Click to toggle status">Inactive</span>
                                                        @endif
                                                    </td>
                                                    <td style="text-align:right;">
                                                        <div class="admin-action-btn-group" style="justify-content:flex-end;">
                                                            <button type="button" class="admin-btn-action btn-action-edit" onclick="openEditLocalPackageModal({{ $lp->id }})" title="Edit Package">
                                                                <span class="material-symbols-outlined">edit</span>
                                                            </button>
                                                            <button type="button" class="admin-btn-action btn-action-delete" onclick="deleteLocalPackage({{ $lp->id }})" title="Delete Package">
                                                                <span class="material-symbols-outlined">delete</span>
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="8" style="text-align:center; padding:20px; color:#94a3b8;">No local rental packages configured yet.</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                <!-- SUB-PANEL 3: AIRPORT TRANSIT HUBS & TERMINALS -->
                                <div class="admin-bt-tab-panel" id="admin-bt-panel-airport" style="display:none;">
                                    <div class="admin-bookings-toolbar" style="padding:12px 18px; background:#f8fafc; border-bottom:1px solid #e2e8f0; display:flex; gap:12px; align-items:center; flex-wrap:wrap; justify-content:space-between;">
                                        <div style="display:flex; gap:12px; align-items:center; flex:1; max-width:550px;">
                                            <div class="admin-search-box" style="flex:1;">
                                                <span class="material-symbols-outlined">search</span>
                                                <input type="text" id="admin-airport-search-input" placeholder="Search airport name, IATA code, or city..." oninput="handleAirportHubSearch(this.value)">
                                            </div>
                                            <div class="admin-filter-item">
                                                <label>Status:</label>
                                                <select id="admin-airport-filter-status" onchange="handleAirportHubFilter()">
                                                    <option value="all">All Airports</option>
                                                    <option value="active">Active Only</option>
                                                    <option value="inactive">Inactive</option>
                                                </select>
                                            </div>
                                            <span class="admin-count-pill" id="admin-airports-filter-count">{{ count($airportHubs) }} Airports</span>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-primary" onclick="openAddAirportHubModal()">
                                            <span class="material-symbols-outlined" style="font-size:16px;">add</span>
                                            <span>Add Airport Hub</span>
                                        </button>
                                    </div>

                                    <div class="table-responsive">
                                        <table class="admin-table-compact">
                                            <thead>
                                                <tr>
                                                    <th>Airport Name & Code</th>
                                                    <th>City & Operating Terminals</th>
                                                    <th>Pickup Surcharge</th>
                                                    <th>Drop Surcharge</th>
                                                    <th>Base City Fares (Sedan / SUV)</th>
                                                    <th>Status</th>
                                                    <th style="text-align:right;">Actions</th>
                                                </tr>
                                            </thead>
                                            <tbody id="admin-airports-tbody">
                                                @forelse($airportHubs as $ah)
                                                <tr id="admin-airport-row-{{ $ah->id }}" data-status="{{ $ah->is_active ? 'active' : 'inactive' }}" data-search="{{ strtolower($ah->airport_name . ' ' . $ah->iata_code . ' ' . $ah->city) }}">
                                                    <td>
                                                        <div style="font-weight:700; color:#0f172a; display:flex; align-items:center; gap:6px;">
                                                            <span class="material-symbols-outlined" style="font-size:16px; color:var(--primary);">flight</span>
                                                            <span>{{ $ah->airport_name }}</span>
                                                        </div>
                                                        <div style="font-size:11px; font-family:monospace; color:#64748b;">IATA: <strong style="color:var(--primary);">{{ $ah->iata_code }}</strong></div>
                                                    </td>
                                                    <td>
                                                        <div style="font-weight:600; color:#1e293b;">📍 {{ $ah->city }}</div>
                                                        <div style="font-size:11px; color:#64748b;">{{ $ah->terminals }}</div>
                                                    </td>
                                                    <td>
                                                        <strong style="color:#0f172a;">₹{{ number_format($ah->pickup_surcharge) }}</strong>
                                                        <div style="font-size:10px; color:#64748b;">Parking + Entry</div>
                                                    </td>
                                                    <td>
                                                        <strong style="color:#0f172a;">₹{{ number_format($ah->drop_surcharge) }}</strong>
                                                        <div style="font-size:10px; color:#64748b;">Departure Toll</div>
                                                    </td>
                                                    <td>
                                                        <span style="font-size:11.5px; color:#475569;">
                                                            Sedan: <strong>₹{{ number_format($ah->sedan_base_fare) }}</strong> &bull; SUV: <strong>₹{{ number_format($ah->suv_base_fare) }}</strong>
                                                        </span>
                                                        @if(!empty($ah->default_car_type))
                                                            <div style="margin-top:3px;"><span class="admin-badge badge-secondary" style="font-size:9.5px; padding:1px 5px;" title="Specific Car Type">Car: {{ strtoupper($ah->default_car_type) }}</span></div>
                                                        @endif
                                                    </td>
                                                    <td>
                                                        @if($ah->is_active)
                                                            <span class="admin-badge badge-success" style="cursor:pointer;" onclick="toggleAirportHubStatus({{ $ah->id }})" id="airport-status-badge-{{ $ah->id }}" title="Click to toggle status">Active</span>
                                                        @else
                                                            <span class="admin-badge badge-danger" style="cursor:pointer;" onclick="toggleAirportHubStatus({{ $ah->id }})" id="airport-status-badge-{{ $ah->id }}" title="Click to toggle status">Inactive</span>
                                                        @endif
                                                    </td>
                                                    <td style="text-align:right;">
                                                        <div class="admin-action-btn-group" style="justify-content:flex-end;">
                                                            <button type="button" class="admin-btn-action btn-action-edit" onclick="openEditAirportHubModal({{ $ah->id }})" title="Edit Airport">
                                                                <span class="material-symbols-outlined">edit</span>
                                                            </button>
                                                            <button type="button" class="admin-btn-action btn-action-delete" onclick="deleteAirportHub({{ $ah->id }})" title="Delete Airport">
                                                                <span class="material-symbols-outlined">delete</span>
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="7" style="text-align:center; padding:20px; color:#94a3b8;">No airport hubs configured yet.</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                <!-- SUB-PANEL 4: FARE RULES & POLICY MATRIX -->
                                <div class="admin-bt-tab-panel" id="admin-bt-panel-rules" style="display:none; padding:18px 20px;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; flex-wrap:wrap; gap:8px;">
                                        <span style="font-size:12px; color:#475569;">Live fare rules synced with <strong>Fares & Surcharges</strong>.</span>
                                        <button type="button" class="btn btn-sm btn-primary" onclick="switchAdminSection('pricing'); switchPricingSubTab('conditions');">
                                            <span class="material-symbols-outlined" style="font-size:15px;">tune</span>
                                            <span>Edit All Rates, Night Hours & Conditions</span>
                                        </button>
                                    </div>
                                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:16px;">
                                        <!-- 1. ONE WAY -->
                                        <div style="background:#ffffff; border:1px solid #cbd5e1; border-top:4px solid #0284c7; border-radius:8px; padding:16px; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                                            <div style="display:flex; justify-content:space-between; align-items:flex-start;">
                                                <div>
                                                    <span class="admin-badge badge-primary" style="font-size:10px;">TYPE 1</span>
                                                    <h4 style="font-size:15px; font-weight:800; color:#0f172a; margin:6px 0 2px;">One Way Outstation</h4>
                                                </div>
                                                <span class="status-indicator-dot bg-success" title="Active"></span>
                                            </div>
                                            <p style="font-size:11.5px; color:#64748b; margin:6px 0 10px;">Point-to-point outstation drop. Pay only for one side travel.</p>
                                            <div style="font-size:11.5px; display:flex; flex-direction:column; gap:6px; background:#f1f5f9; padding:8px 10px; border-radius:6px;">
                                                <div><strong>Formula:</strong> Distance (KM) &times; Fleet Rate + Highway Toll</div>
                                                <div><strong>Bidding:</strong> Enabled (Driver Auction)</div>
                                                <div><strong>Min Billing:</strong> Point-to-point route matrix distance</div>
                                            </div>
                                            <div style="margin-top:10px; padding-top:8px; border-top:1px dashed #e2e8f0;">
                                                <label for="rule-car-type-oneway" style="display:block; font-size:10.5px; font-weight:700; color:#475569; margin-bottom:4px;">Specific Car Type (Optional)</label>
                                                <select id="rule-car-type-oneway" class="form-control booking-type-car-select" style="font-size:11.5px; padding:4px 8px;" onchange="saveBookingTypeCarTypeRule('oneway', this.value)">
                                                    <option value="">-- Any / All Car Types --</option>
                                                    @foreach(($allCarTypes ?? collect())->where('is_active', true) as $ct)
                                                        <option value="{{ strtolower($ct->category_key) }}" {{ ($platformSettings['default_car_type_oneway'] ?? '') === strtolower($ct->category_key) ? 'selected' : '' }}>{{ $ct->name }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div style="margin-top:10px; padding-top:8px; border-top:1px dashed #e2e8f0;">
                                                <label for="bt-terms-oneway" style="display:block; font-size:10.5px; font-weight:700; color:#475569; margin-bottom:4px;">One-Way Terms &amp; Conditions</label>
                                                <textarea id="bt-terms-oneway" class="form-control" rows="2" style="font-size:11.5px; margin-bottom:6px;">{{ $ps['terms_oneway'] ?? '' }}</textarea>
                                                <button type="button" class="btn btn-xs btn-primary" onclick="saveBookingTypeTerms('oneway')">Save One-Way Terms</button>
                                            </div>
                                        </div>

                                        <!-- 2. ROUND TRIP -->
                                        <div style="background:#ffffff; border:1px solid #cbd5e1; border-top:4px solid #16a34a; border-radius:8px; padding:16px; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                                            <div style="display:flex; justify-content:space-between; align-items:flex-start;">
                                                <div>
                                                    <span class="admin-badge badge-success" style="font-size:10px;">TYPE 2</span>
                                                    <h4 style="font-size:15px; font-weight:800; color:#0f172a; margin:6px 0 2px;">Round Trip Outstation</h4>
                                                </div>
                                                <span class="status-indicator-dot bg-success" title="Active"></span>
                                            </div>
                                            <p style="font-size:11.5px; color:#64748b; margin:6px 0 10px;">Multi-day return trips with chauffeur dedicated for duration.</p>
                                            <div style="font-size:11.5px; display:flex; flex-direction:column; gap:6px; background:#f1f5f9; padding:8px 10px; border-radius:6px;">
                                                <div><strong>Min Guarantee:</strong> {{ $rtMinKm }} KM / Calendar Day</div>
                                                <div><strong>Night Halt Fee:</strong> ₹{{ number_format($nightRate) }} / night ({{ $nightWindowLabel }})</div>
                                                <div><strong>Return Date:</strong> Enforced post-pickup</div>
                                            </div>
                                            <div style="margin-top:10px; padding-top:8px; border-top:1px dashed #e2e8f0;">
                                                <label for="rule-car-type-roundtrip" style="display:block; font-size:10.5px; font-weight:700; color:#475569; margin-bottom:4px;">Specific Car Type (Optional)</label>
                                                <select id="rule-car-type-roundtrip" class="form-control booking-type-car-select" style="font-size:11.5px; padding:4px 8px;" onchange="saveBookingTypeCarTypeRule('roundtrip', this.value)">
                                                    <option value="">-- Any / All Car Types --</option>
                                                    @foreach(($allCarTypes ?? collect())->where('is_active', true) as $ct)
                                                        <option value="{{ strtolower($ct->category_key) }}" {{ ($platformSettings['default_car_type_roundtrip'] ?? '') === strtolower($ct->category_key) ? 'selected' : '' }}>{{ $ct->name }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div style="margin-top:10px; padding-top:8px; border-top:1px dashed #e2e8f0;">
                                                <label for="bt-terms-roundtrip" style="display:block; font-size:10.5px; font-weight:700; color:#475569; margin-bottom:4px;">Round-Trip Terms &amp; Conditions</label>
                                                <textarea id="bt-terms-roundtrip" class="form-control" rows="2" style="font-size:11.5px; margin-bottom:6px;">{{ $ps['terms_roundtrip'] ?? '' }}</textarea>
                                                <button type="button" class="btn btn-xs btn-primary" onclick="saveBookingTypeTerms('roundtrip')">Save Round-Trip Terms</button>
                                            </div>
                                        </div>

                                        <!-- 3. LOCAL RENTAL -->
                                        <div style="background:#ffffff; border:1px solid #cbd5e1; border-top:4px solid #d97706; border-radius:8px; padding:16px; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                                            <div style="display:flex; justify-content:space-between; align-items:flex-start;">
                                                <div>
                                                    <span class="admin-badge badge-warning" style="font-size:10px; background:#fef3c7; color:#92400e;">TYPE 3</span>
                                                    <h4 style="font-size:15px; font-weight:800; color:#0f172a; margin:6px 0 2px;">Local Hourly Rentals</h4>
                                                </div>
                                                <span class="status-indicator-dot bg-success" title="Active"></span>
                                            </div>
                                            <p style="font-size:11.5px; color:#64748b; margin:6px 0 10px;">Intra-city hourly rental packages for multi-stop city travel.</p>
                                            <div style="font-size:11.5px; display:flex; flex-direction:column; gap:6px; background:#f1f5f9; padding:8px 10px; border-radius:6px;">
                                                <div><strong>Packages:</strong> 4h/40km, 8h/80km, 10h/100km, 12h/120km</div>
                                                <div><strong>Extra KM Rate:</strong> ₹14.00 / km</div>
                                                <div><strong>Extra Hour Rate:</strong> ₹150.00 / hour</div>
                                            </div>
                                            <div style="margin-top:10px; padding-top:8px; border-top:1px dashed #e2e8f0;">
                                                <label for="rule-car-type-local" style="display:block; font-size:10.5px; font-weight:700; color:#475569; margin-bottom:4px;">Specific Car Type (Optional)</label>
                                                <select id="rule-car-type-local" class="form-control booking-type-car-select" style="font-size:11.5px; padding:4px 8px;" onchange="saveBookingTypeCarTypeRule('local', this.value)">
                                                    <option value="">-- Any / All Car Types --</option>
                                                    @foreach(($allCarTypes ?? collect())->where('is_active', true) as $ct)
                                                        <option value="{{ strtolower($ct->category_key) }}" {{ ($platformSettings['default_car_type_local'] ?? '') === strtolower($ct->category_key) ? 'selected' : '' }}>{{ $ct->name }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div style="margin-top:10px; padding-top:8px; border-top:1px dashed #e2e8f0;">
                                                <label for="bt-terms-local" style="display:block; font-size:10.5px; font-weight:700; color:#475569; margin-bottom:4px;">Local Rental Terms &amp; Conditions</label>
                                                <textarea id="bt-terms-local" class="form-control" rows="2" style="font-size:11.5px; margin-bottom:6px;">{{ $ps['terms_local'] ?? '' }}</textarea>
                                                <button type="button" class="btn btn-xs btn-primary" onclick="saveBookingTypeTerms('local')">Save Local Terms</button>
                                            </div>
                                        </div>

                                        <!-- 4. AIRPORT TRANSFERS -->
                                        <div style="background:#ffffff; border:1px solid #cbd5e1; border-top:4px solid #8b5cf6; border-radius:8px; padding:16px; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                                            <div style="display:flex; justify-content:space-between; align-items:flex-start;">
                                                <div>
                                                    <span class="admin-badge badge-gold" style="font-size:10px;">TYPE 4</span>
                                                    <h4 style="font-size:15px; font-weight:800; color:#0f172a; margin:6px 0 2px;">Airport Transit</h4>
                                                </div>
                                                <span class="status-indicator-dot bg-success" title="Active"></span>
                                            </div>
                                            <p style="font-size:11.5px; color:#64748b; margin:6px 0 10px;">Airport Pickup & Drop with flight number tracking option.</p>
                                            <div style="font-size:11.5px; display:flex; flex-direction:column; gap:6px; background:#f1f5f9; padding:8px 10px; border-radius:6px;">
                                                <div><strong>Modes:</strong> Pickup from Airport / Drop to Airport</div>
                                                <div><strong>Terminal Surcharge:</strong> ₹250 flat (parking/entry)</div>
                                                <div><strong>Flight Delay Buffer:</strong> 45 minutes free wait</div>
                                            </div>
                                            <div style="margin-top:10px; padding-top:8px; border-top:1px dashed #e2e8f0;">
                                                <label for="rule-car-type-airport" style="display:block; font-size:10.5px; font-weight:700; color:#475569; margin-bottom:4px;">Specific Car Type (Optional)</label>
                                                <select id="rule-car-type-airport" class="form-control booking-type-car-select" style="font-size:11.5px; padding:4px 8px;" onchange="saveBookingTypeCarTypeRule('airport', this.value)">
                                                    <option value="">-- Any / All Car Types --</option>
                                                    @foreach(($allCarTypes ?? collect())->where('is_active', true) as $ct)
                                                        <option value="{{ strtolower($ct->category_key) }}" {{ ($platformSettings['default_car_type_airport'] ?? '') === strtolower($ct->category_key) ? 'selected' : '' }}>{{ $ct->name }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div style="margin-top:10px; padding-top:8px; border-top:1px dashed #e2e8f0;">
                                                <label for="bt-terms-airport" style="display:block; font-size:10.5px; font-weight:700; color:#475569; margin-bottom:4px;">Airport Transfer Terms &amp; Conditions</label>
                                                <textarea id="bt-terms-airport" class="form-control" rows="2" style="font-size:11.5px; margin-bottom:6px;">{{ $ps['terms_airport'] ?? '' }}</textarea>
                                                <button type="button" class="btn btn-xs btn-primary" onclick="saveBookingTypeTerms('airport')">Save Airport Terms</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 5. DRIVERS & FLEET MANAGEMENT -->
                        @php
                            $fleetDriversList = $allDrivers ?? $drivers ?? collect();
                            $driverEmailsByLast10 = [];
                            foreach (($allUsers ?? []) as $usr) {
                                if ($usr->role === 'driver' && ! empty($usr->phone)) {
                                    $dDigits = preg_replace('/[^0-9]/', '', (string) $usr->phone) ?? '';
                                    $dKey = strlen($dDigits) >= 10 ? substr($dDigits, -10) : $dDigits;
                                    if ($dKey !== '') {
                                        $driverEmailsByLast10[$dKey] = (string) $usr->email;
                                    }
                                }
                            }
@endphp
                        <div class="admin-section" id="admin-sec-fleet">
                            <div class="card">
                                <div class="card-header" style="flex-wrap:wrap; gap:12px;">
                                    <div>
                                        <h3 class="card-title">
                                            <span class="material-symbols-outlined" style="color:var(--primary); font-size:18px;">badge</span>
                                            <span>Registered Fleet &amp; Driver Verification Directory</span>
                                        </h3>
                                        <p class="card-subtitle">Chauffeurs verified with Police Clearances &amp; Commercial Permits</p>
                                    </div>
                                    <span class="admin-count-pill" id="admin-fleet-filter-count">{{ count($fleetDriversList) }} Chauffeurs</span>
                                </div>

                                <!-- Search & Filter Toolbar -->
                                <div class="admin-bookings-toolbar">
                                    <div class="admin-search-box" style="flex:1; min-width:260px;">
                                        <span class="material-symbols-outlined">search</span>
                                        <input type="text" id="admin-fleet-search-input" placeholder="Search by driver name, phone number, email, or car number..." oninput="handleAdminFleetFilterChange()">
                                    </div>
                                    <div class="admin-toolbar-filters">
                                        <div class="admin-filter-item">
                                            <label for="admin-fleet-filter-category">Category:</label>
                                            <select id="admin-fleet-filter-category" onchange="handleAdminFleetFilterChange()">
                                                <option value="all">All Categories</option>
                                                <option value="sedan">Sedan</option>
                                                <option value="prime">Prime</option>
                                                <option value="suv">SUV</option>
                                                <option value="luxury">Luxury</option>
                                                <option value="sleeper_van">Sleeper Van</option>
                                            </select>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-outline" onclick="document.getElementById('admin-fleet-search-input').value=''; document.getElementById('admin-fleet-filter-category').value='all'; handleAdminFleetFilterChange();">
                                            <span>Reset</span>
                                        </button>
                                    </div>
                                </div>

                                <div class="admin-table-responsive">
                                    <table class="admin-data-table">
                                        <thead>
                                            <tr>
                                                <th>Chauffeur</th>
                                                <th>Vehicle Model &amp; Plate</th>
                                                <th>Category</th>
                                                <th>Rating &amp; Trips</th>
                                                <th>Wallet Escrow</th>
                                                <th>Compliance</th>
                                            </tr>
                                        </thead>
                                        <tbody id="admin-fleet-directory-tbody">
                                            @forelse($fleetDriversList as $driver)
                                            @php
                                                $drvDigits = preg_replace('/[^0-9]/', '', (string) $driver->phone) ?? '';
                                                $drvLast10 = strlen($drvDigits) >= 10 ? substr($drvDigits, -10) : $drvDigits;
                                                $drvEmail = $driverEmailsByLast10[$drvLast10] ?? '';
                                                $plateCompact = preg_replace('/\s+/', '', (string) $driver->vehicle_plate) ?? '';
                                                $fleetSearchBlob = strtolower(trim(implode(' ', array_filter([
                                                    $driver->name,
                                                    $driver->phone,
                                                    $drvDigits,
                                                    $drvEmail,
                                                    $driver->vehicle_model,
                                                    $driver->vehicle_plate,
                                                    $plateCompact,
                                                    $driver->fleet_category,
                                                ]))));
                    @endphp
                                            <tr class="admin-fleet-row" data-search="{{ $fleetSearchBlob }}" data-category="{{ strtolower((string) $driver->fleet_category) }}">
                                                <td>
                                                    <div style="display:flex; align-items:center; gap:10px;">
                                                        <span style="font-size:22px; width:32px; height:32px; border-radius:50%; overflow:hidden; display:inline-flex; align-items:center; justify-content:center; flex-shrink:0;">@include('partials.avatar', ['avatar' => $driver->avatar ?? null, 'fallback' => '👨🏽‍✈️', 'alt' => $driver->name])</span>
                                                        <div>
                                                            <div style="font-weight:700; font-size:13px;">{{ $driver->name }}</div>
                                                            <div style="font-size:11px; color:#64748b;">{{ $driver->phone }}</div>
                                                            @if($drvEmail !== '')
                                                                <div style="font-size:11px; color:#0284c7;">{{ $drvEmail }}</div>
                                                            @endif
                                                        </div>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div style="font-weight:600; font-size:12.5px;">{{ $driver->vehicle_model }}</div>
                                                    <div style="font-size:11px; font-family:monospace; color:#0f172a; font-weight:700;">{{ $driver->vehicle_plate }}</div>
                                                </td>
                                                <td>
                                                    <span class="admin-badge badge-secondary">{{ strtoupper($driver->fleet_category) }}</span>
                                                </td>
                                                <td>
                                                    <div style="font-weight:700; font-size:12px;">⭐ {{ number_format($driver->rating, 2) }}</div>
                                                    <div style="font-size:10.5px; color:#64748b;">{{ $driver->trips_count }} Trips Completed</div>
                                                </td>
                                                <td>
                                                    <span style="font-weight:800; font-size:13px; color:#16a34a;">₹{{ number_format($driver->wallet_balance) }}</span>
                                                </td>
                                                <td>
                                                    <span class="admin-badge badge-success">✓ Verified</span>
                                                </td>
                                            </tr>
                                            @empty
                                            <tr data-empty-row="1">
                                                <td colspan="6" style="text-align:center; padding:24px; color:#94a3b8;">No drivers registered yet.</td>
                                            </tr>
                                            @endforelse
                                            <tr id="admin-fleet-empty-row" data-empty-row="1" style="display:none;">
                                                <td colspan="6" style="text-align:center; padding:24px; color:#64748b;">No drivers match your search criteria.</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                                <div class="admin-pagination-bar" id="pag-bar-admin-fleet"></div>
                            </div>
                        </div>

                        <!-- 6.5 DRIVER PAYOUT APPROVALS -->
                        @php
                            $adminPayoutList = collect($adminPayoutRequests ?? []);
                            $pendingPayoutBadgeCount = $adminPayoutList->where('status', 'pending')->count();
                        @endphp
                        <div class="admin-section" id="admin-sec-payouts">
                            <div class="card">
                                <div class="card-header" style="flex-wrap:wrap; gap:10px;">
                                    <div>
                                        <h3 class="card-title">
                                            <span class="material-symbols-outlined" style="color:var(--primary); font-size:18px;">account_balance_wallet</span>
                                            <span>Driver Wallet Payout Approvals</span>
                                        </h3>
                                        <p class="card-subtitle">Approve driver withdrawal requests via Manual Transfer (UTR/IMPS) or Payment Gateway API, or reject &amp; refund to wallet</p>
                                    </div>
                                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                        <select id="admin-payouts-status-filter" class="form-control" style="height:34px; font-size:12px;" onchange="loadAdminPayoutRequests(this.value)">
                                            <option value="all">All Requests</option>
                                            <option value="pending">Pending Approval</option>
                                            <option value="paid">Paid</option>
                                            <option value="rejected">Rejected &amp; Refunded</option>
                                        </select>
                                        <button type="button" class="btn btn-sm btn-outline" onclick="loadAdminPayoutRequests()">
                                            <span class="material-symbols-outlined" style="font-size:15px;">refresh</span>
                                            <span>Refresh</span>
                                        </button>
                                    </div>
                                </div>

                                <div class="driver-responsive-table-wrap" tabindex="0" role="region" aria-label="Driver Payout Requests">
                                    <table class="admin-data-table admin-table-compact driver-responsive-table">
                                        <thead>
                                            <tr>
                                                <th>Request Ref</th>
                                                <th>Driver</th>
                                                <th>Destination (UPI / Bank)</th>
                                                <th>Amount</th>
                                                <th>Status &amp; Mode</th>
                                                <th style="text-align:right;">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody id="admin-payouts-tbody">
                                            @forelse($adminPayoutList as $pr)
                                                <tr>
                                                    <th>
                                                        <div class="booking-ref-link">{{ $pr->payout_reference }}</div>
                                                        <div class="cell-subtext">{{ $pr->requested_at ? $pr->requested_at->format('d M Y, h:i A') : $pr->created_at?->format('d M Y, h:i A') }}</div>
                                                    </th>
                                                    <td data-col-label="Driver">
                                                        <div class="cell-primary-text">{{ $pr->driver?->name ?? 'Driver' }}</div>
                                                        <div class="cell-subtext">{{ $pr->driver?->phone ?? '' }}</div>
                                                    </td>
                                                    <td data-col-label="Destination">
                                                        <div class="cell-primary-text">{{ strtoupper($pr->payout_method) }}</div>
                                                        <div class="cell-subtext">{{ $pr->destinationSummary() }}</div>
                                                    </td>
                                                    <td data-col-label="Amount" class="text-tabular">
                                                        <strong>₹{{ number_format((float) $pr->amount) }}</strong>
                                                    </td>
                                                    <td data-col-label="Status & Mode">
                                                        @if($pr->status === 'paid')
                                                            <span class="admin-badge badge-success" style="font-size:10px;">PAID ({{ strtoupper($pr->payout_mode ?? 'manual') }})</span>
                                                            @if($pr->transaction_reference)
                                                                <div class="cell-subtext" style="font-family:monospace;">Ref: {{ $pr->transaction_reference }}</div>
                                                            @endif
                                                        @elseif($pr->status === 'rejected')
                                                            <span class="admin-badge badge-danger" style="font-size:10px;">REJECTED &amp; REFUNDED</span>
                                                        @else
                                                            <span class="admin-badge badge-warning" style="font-size:10px;">PENDING APPROVAL</span>
                                                        @endif
                                                    </td>
                                                    <td data-col-label="Action" style="text-align:right;">
                                                        @if($pr->status === 'pending')
                                                            @php
                                                                $prPayload = [
                                                                    'id' => $pr->id,
                                                                    'payout_reference' => $pr->payout_reference,
                                                                    'driver_name' => $pr->driver?->name,
                                                                    'amount' => (float) $pr->amount,
                                                                    'payout_method' => $pr->payout_method,
                                                                    'destination_summary' => $pr->destinationSummary(),
                                                                ];
                                                            @endphp
                                                            <button type="button" class="btn btn-xs btn-primary" onclick='openAdminProcessPayoutModal(@json($prPayload))'>
                                                                <span>Approve / Process</span>
                                                            </button>
                                                        @else
                                                            <span class="cell-subtext">{{ $pr->processed_at?->format('d M, h:i A') ?? 'Processed' }}</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="6" style="text-align:center; padding:24px; color:#64748b;">No driver payout requests yet.</td>
                                                </tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <!-- Driver Company Due Settlements (Manual UPI Verification) -->
                            <div class="card" style="margin-top:16px;">
                                <div class="card-header" style="flex-wrap:wrap; gap:10px;">
                                    <div>
                                        <h3 class="card-title">
                                            <span class="material-symbols-outlined" style="color:#0284c7; font-size:18px;">payments</span>
                                            <span>Driver Company Due Settlements</span>
                                        </h3>
                                        <p class="card-subtitle">Verify Manual UPI UTRs (or view Gateway settlements) from drivers clearing excess customer collections</p>
                                    </div>
                                    <button type="button" class="btn btn-sm btn-outline" onclick="loadAdminDueSettlements()">
                                        <span class="material-symbols-outlined" style="font-size:15px;">refresh</span>
                                        <span>Refresh</span>
                                    </button>
                                </div>
                                <div class="driver-responsive-table-wrap" tabindex="0" role="region" aria-label="Driver Due Settlements">
                                    <table class="admin-data-table admin-table-compact driver-responsive-table">
                                        <thead>
                                            <tr>
                                                <th>Settlement Ref</th>
                                                <th>Driver</th>
                                                <th>Channel &amp; UTR / Payment ID</th>
                                                <th>Amount</th>
                                                <th>Status</th>
                                                <th style="text-align:right;">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody id="admin-due-settlements-tbody">
                                            @forelse(($adminDueSettlements ?? []) as $ds)
                                                <tr>
                                                    <th>
                                                        <div class="booking-ref-link">{{ $ds->settlement_reference }}</div>
                                                        <div class="cell-subtext">{{ $ds->submitted_at ? $ds->submitted_at->format('d M Y, h:i A') : $ds->created_at?->format('d M Y, h:i A') }}</div>
                                                    </th>
                                                    <td data-col-label="Driver">
                                                        <div class="cell-primary-text">{{ $ds->driver?->name ?? 'Driver' }}</div>
                                                        <div class="cell-subtext">Wallet: ₹{{ number_format((float) ($ds->driver?->wallet_balance ?? 0)) }}</div>
                                                    </td>
                                                    <td data-col-label="Channel & UTR">
                                                        <div class="cell-primary-text">{{ $ds->payment_channel === 'gateway' ? 'Payment Gateway' : 'Manual UPI' }}</div>
                                                        <div class="cell-subtext" style="font-family:monospace;">{{ $ds->upi_utr ?: ($ds->razorpay_payment_id ?: '—') }}</div>
                                                    </td>
                                                    <td data-col-label="Amount" class="text-tabular"><strong>₹{{ number_format((float) $ds->amount) }}</strong></td>
                                                    <td data-col-label="Status">
                                                        @if($ds->status === 'paid')
                                                            <span class="admin-badge badge-success" style="font-size:10px;">SETTLED</span>
                                                        @elseif($ds->status === 'rejected')
                                                            <span class="admin-badge badge-danger" style="font-size:10px;">REJECTED</span>
                                                        @else
                                                            <span class="admin-badge badge-warning" style="font-size:10px;">PENDING VERIFICATION</span>
                                                        @endif
                                                    </td>
                                                    <td data-col-label="Action" style="text-align:right;">
                                                        @if($ds->status === 'pending_verification')
                                                            <div style="display:inline-flex; gap:6px;">
                                                                <button type="button" class="btn btn-xs btn-primary" onclick="processAdminDueSettlement({{ $ds->id }}, 'approve')">Verify &amp; Credit</button>
                                                                <button type="button" class="btn btn-xs btn-outline" style="color:#ef4444; border-color:#fca5a5;" onclick="processAdminDueSettlement({{ $ds->id }}, 'reject')">Reject</button>
                                                            </div>
                                                        @else
                                                            <span class="cell-subtext">{{ $ds->verified_at?->format('d M, h:i A') ?? 'Processed' }}</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="6" style="text-align:center; padding:22px; color:#64748b;">No driver due settlements submitted yet.</td>
                                                </tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <!-- 7. SYSTEM & HEALTH -->
                        <div class="admin-section" id="admin-sec-system">
                            <div class="admin-sub-tabs" id="admin-system-subtabs" style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:16px; border-bottom:1px solid #e2e8f0; padding-bottom:10px;">
                                <button type="button" class="admin-sub-tab-btn active admin-system-tab-btn" data-tab="overview" onclick="switchSystemSubTab('overview')">
                                    <span class="material-symbols-outlined" style="font-size:16px;">tune</span>
                                    <span>Overview &amp; Features</span>
                                </button>
                                <button type="button" class="admin-sub-tab-btn admin-system-tab-btn" data-tab="payments" onclick="switchSystemSubTab('payments')">
                                    <span class="material-symbols-outlined" style="font-size:16px;">payments</span>
                                    <span>Payments &amp; Gateway</span>
                                </button>
                                <button type="button" class="admin-sub-tab-btn admin-system-tab-btn" data-tab="invoice" onclick="switchSystemSubTab('invoice')">
                                    <span class="material-symbols-outlined" style="font-size:16px;">receipt_long</span>
                                    <span>Invoice Template</span>
                                </button>
                                <button type="button" class="admin-sub-tab-btn admin-system-tab-btn" data-tab="legal" onclick="switchSystemSubTab('legal')">
                                    <span class="material-symbols-outlined" style="font-size:16px;">policy</span>
                                    <span>Legal &amp; Policy Pages</span>
                                </button>
                                <button type="button" class="admin-sub-tab-btn admin-system-tab-btn" data-tab="emails" onclick="switchSystemSubTab('emails')">
                                    <span class="material-symbols-outlined" style="font-size:16px;">mail</span>
                                    <span>Emails &amp; Templates</span>
                                </button>
                                <button type="button" class="admin-sub-tab-btn admin-system-tab-btn" data-tab="auth" onclick="switchSystemSubTab('auth')">
                                    <span class="material-symbols-outlined" style="font-size:16px;">passkey</span>
                                    <span>Auth &amp; Clerk</span>
                                </button>
                            </div>

                            <div id="admin-system-panel-overview" class="admin-system-tab-panel" style="display:block;">
                            <div class="admin-card-grid-split">
                                <div class="card">
                                    <div class="card-header">
                                        <div>
                                            <h3 class="card-title">
                                                <span class="material-symbols-outlined" style="color:var(--primary); font-size:18px;">dns</span>
                                                <span>Server & Framework Environment</span>
                                            </h3>
                                            <p class="card-subtitle">Active runtime and persistence stack</p>
                                        </div>
                                    </div>

                                    <div style="display:flex; flex-direction:column; gap:10px; font-size:12.5px;">
                                        <div style="display:flex; justify-content:space-between; padding:8px 0; border-bottom:1px solid #f1f5f9;">
                                            <span style="color:#64748b;">Backend Framework</span>
                                            <strong>Laravel 12.69.3</strong>
                                        </div>
                                        <div style="display:flex; justify-content:space-between; padding:8px 0; border-bottom:1px solid #f1f5f9;">
                                            <span style="color:#64748b;">PHP Engine</span>
                                            <strong>PHP {{ PHP_VERSION }}</strong>
                                        </div>
                                        <div style="display:flex; justify-content:space-between; padding:8px 0; border-bottom:1px solid #f1f5f9;">
                                            <span style="color:#64748b;">Database Connection</span>
                                            <strong style="color:#16a34a;">SQLite (Online)</strong>
                                        </div>
                                        <div style="display:flex; justify-content:space-between; padding:8px 0; border-bottom:1px solid #f1f5f9;">
                                            <span style="color:#64748b;">Map Provider</span>
                                            <strong>OpenStreetMap / Leaflet 1.9.4</strong>
                                        </div>
                                        <div style="display:flex; justify-content:space-between; padding:8px 0;">
                                            <span style="color:#64748b;">Design System</span>
                                            <strong>AdminLTE 3 • Logo Gold Theme</strong>
                                        </div>
                                    </div>
                                </div>

                                @if(config('demo.enabled'))
                                <div class="card demo-only">
                                    <div class="card-header">
                                        <div>
                                            <h3 class="card-title">
                                                <span class="material-symbols-outlined" style="color:#0284c7; font-size:18px;">switch_account</span>
                                                <span>Instant Demo Role Switch</span>
                                            </h3>
                                            <p class="card-subtitle">Quickly test platform permissions across roles</p>
                                        </div>
                                    </div>

                                    <div style="display:flex; flex-direction:column; gap:10px;">
                                        <button type="button" class="btn btn-outline btn-block" style="justify-content:flex-start;" onclick="quickDemoLogin('admin')">
                                            <span>👨🏻‍💼</span> <span>Login as System Admin</span>
                                        </button>
                                        <button type="button" class="btn btn-outline btn-block" style="justify-content:flex-start;" onclick="quickDemoLogin('driver')">
                                            <span>👨🏽‍✈️</span> <span>Login as Verified Driver</span>
                                        </button>
                                        <button type="button" class="btn btn-outline btn-block" style="justify-content:flex-start;" onclick="quickDemoLogin('customer')">
                                            <span>👤</span> <span>Login as Customer</span>
                                        </button>
                                    </div>
                                </div>
                                @endif
                            </div>

                            <!-- Platform Feature & Booking Module Controls -->
                            <div class="card" style="margin-top:20px;">
                                <div class="card-header" style="flex-wrap:wrap; gap:10px;">
                                    <div>
                                        <h3 class="card-title" style="display:flex; align-items:center; gap:8px;">
                                            <span class="material-symbols-outlined" style="color:var(--primary); font-size:20px;">tune</span>
                                            <span>Platform Feature & Booking Module Controls</span>
                                        </h3>
                                        <p class="card-subtitle">Turn booking services ON or OFF across the public customer portal and mobile dock</p>
                                    </div>
                                    <span class="admin-badge badge-primary">Modules Toggle</span>
                                </div>

                                <div style="padding:16px 20px;">
                                    <!-- Schedule & Berth Feature Switch Row -->
                                    <div style="background:#ffffff; border:1px solid #e2e8f0; border-radius:8px; padding:16px 18px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px;">
                                        <div style="display:flex; align-items:flex-start; gap:14px; max-width:650px;">
                                            <div style="width:42px; height:42px; border-radius:8px; background:rgba(217,119,6,0.1); color:#d97706; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                                <span class="material-symbols-outlined" style="font-size:24px;">directions_bus</span>
                                            </div>
                                            <div>
                                                <div style="display:flex; align-items:center; gap:10px;">
                                                    <span style="font-weight:700; font-size:15px; color:#1e293b;">Schedules & Sleeper Berths Booking Option</span>
                                                    <span id="setting-schedules-berths-badge" class="badge {{ ($isSchedulesEnabled ?? false) ? 'badge-success' : 'badge-danger' }}" style="font-size:11px; padding:2px 8px;">
                                                        {{ ($isSchedulesEnabled ?? false) ? 'ON (Active)' : 'OFF (Disabled)' }}
                                                    </span>
                                                </div>
                                                <p style="font-size:12.5px; color:#64748b; margin:4px 0 0; line-height:1.45;">
                                                    Enable or disable the <strong>Schedules & Berths</strong> booking channel for passengers. When kept <strong>OFF</strong>, the Schedules navigation tab, dropdown item, and mobile dock button remain hidden from customers, focusing the platform strictly on Outstation Cabs.
                                                </p>
                                            </div>
                                        </div>

                                        <div style="display:flex; align-items:center; gap:12px;">
                                            <label class="switch-toggle" style="position:relative; display:inline-block; width:52px; height:28px; margin:0; cursor:pointer;">
                                                <input type="checkbox" id="setting-schedules-berths-toggle" {{ ($isSchedulesEnabled ?? false) ? 'checked' : '' }} onchange="toggleAdminSchedulesAndBerths(this.checked)" style="opacity:0; width:0; height:0;">
                                                <span class="switch-slider" style="position:absolute; cursor:pointer; top:0; left:0; right:0; bottom:0; background-color:{{ ($isSchedulesEnabled ?? false) ? '#10b981' : '#cbd5e1' }}; transition:.3s; border-radius:28px;">
                                                    <span style="position:absolute; content:''; height:20px; width:20px; left:{{ ($isSchedulesEnabled ?? false) ? '28px' : '4px' }}; bottom:4px; background-color:white; transition:.3s; border-radius:50%; box-shadow:0 1px 3px rgba(0,0,0,0.2);"></span>
                                                </span>
                                            </label>
                                            <button type="button" class="btn btn-sm {{ ($isSchedulesEnabled ?? false) ? 'btn-outline-danger' : 'btn-primary' }}" id="setting-schedules-berths-btn" onclick="toggleAdminSchedulesAndBerths(!document.getElementById('setting-schedules-berths-toggle').checked)">
                                                <span class="material-symbols-outlined" style="font-size:15px;">{{ ($isSchedulesEnabled ?? false) ? 'power_settings_new' : 'check_circle' }}</span>
                                                <span>{{ ($isSchedulesEnabled ?? false) ? 'Turn OFF' : 'Turn ON' }}</span>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            </div>

                            <div id="admin-system-panel-payments" class="admin-system-tab-panel" style="display:none;">
                            <!-- Checkout Payment Options & Advance Percentage Settings -->
                            @php
                                $adminPaySettings = $platformSettings ?? \App\Models\PlatformSetting::allAdminSettings();
                                $adminAdvPct = $adminPaySettings['payment_advance_pct'] ?? '20';
                                $adminPayDefault = $adminPaySettings['payment_default_option'] ?? 'full_online';
    @endphp
                            <div class="card" id="admin-payment-options-card">
                                <div class="card-header" style="flex-wrap:wrap; gap:10px;">
                                    <div>
                                        <h3 class="card-title" style="display:flex; align-items:center; gap:8px;">
                                            <span class="material-symbols-outlined" style="color:var(--primary); font-size:20px;">payments</span>
                                            <span>Checkout Payment Options & Advance Percentage</span>
                                        </h3>
                                        <p class="card-subtitle">Control which payment modes customers see at checkout and set the advance percentage for Part Pay</p>
                                    </div>
                                    <span class="admin-badge badge-gold">Checkout Controls</span>
                                </div>

                                <form id="admin-payment-options-form" onsubmit="saveAdminPaymentOptions(event)" style="padding:16px 20px;">
                                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:16px; margin-bottom:16px;">
                                        <div class="form-group" style="margin-bottom:0;">
                                            <label class="form-label" for="setting-payment-advance-pct">
                                                <span style="font-weight:700;">Advance Payment Percentage (%)</span>
                                                <span style="font-size:11px; color:#64748b;">(1% – 99% for Part Pay)</span>
                                            </label>
                                            <div class="input-with-icon">
                                                <span class="material-symbols-outlined">percent</span>
                                                <input type="number" id="setting-payment-advance-pct" class="form-control" min="1" max="99" step="1" value="{{ $adminAdvPct }}" required>
                                            </div>
                                        </div>

                                        <div class="form-group" style="margin-bottom:0;">
                                            <label class="form-label" for="setting-payment-default-option">
                                                <span style="font-weight:700;">Default Selected Option</span>
                                                <span style="font-size:11px; color:#64748b;">(Pre-selected at checkout)</span>
                                            </label>
                                            <select id="setting-payment-default-option" class="form-control">
                                                <option value="full_online" {{ $adminPayDefault === 'full_online' ? 'selected' : '' }}>Full Pay Online (Card / NetBanking / UPI)</option>
                                                <option value="part_pay" {{ $adminPayDefault === 'part_pay' ? 'selected' : '' }}>Part Pay (Advance % + Balance to Driver)</option>
                                                <option value="full_upi" {{ $adminPayDefault === 'full_upi' ? 'selected' : '' }}>Full UPI Payment</option>
                                                <option value="cash" {{ $adminPayDefault === 'cash' ? 'selected' : '' }}>Cash / Pay Later to Chauffeur</option>
                                            </select>
                                        </div>
                                    </div>

                                    <div style="font-size:12px; font-weight:700; color:#334155; margin-bottom:8px;">Visible Checkout Payment Options</div>
                                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:10px; margin-bottom:16px;">
                                        <label style="display:flex; align-items:center; gap:8px; padding:10px 12px; border:1px solid #e2e8f0; border-radius:8px; background:#f8fafc; cursor:pointer; font-size:13px;">
                                            <input type="checkbox" id="setting-pay-show-part" {{ ($adminPaySettings['payment_show_part_pay'] ?? '1') === '1' ? 'checked' : '' }}>
                                            <span><strong>Part Pay</strong> (Advance %)</span>
                                        </label>
                                        <label style="display:flex; align-items:center; gap:8px; padding:10px 12px; border:1px solid #e2e8f0; border-radius:8px; background:#f8fafc; cursor:pointer; font-size:13px;">
... [truncated for diff preview]