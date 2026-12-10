@php
    $prefix = $prefix ?? 'allot';
    $selectId = $selectId ?? ($prefix.'-driver-select');
    $carTypes = $carTypes ?? collect();
    $selectedCarCategory = strtolower(trim((string) ($selectedCarCategory ?? '')));
    $customerPhone = trim((string) ($customerPhone ?? ''));
    $customerName = trim((string) ($customerName ?? ''));
    $cleanCustomerTel = preg_replace('/[^0-9+]/', '', $customerPhone) ?? '';
    $assignedDriver = $assignedDriver ?? null;
    $allowUnassign = (bool) ($allowUnassign ?? false);

    $standardCategories = [
        'hatchback' => 'Hatchback',
        'sedan' => 'Sedan',
        'prime' => 'Prime Sedan',
        'suv' => 'SUV',
        'innova' => 'Innova Crysta',
        'tempo' => 'Tempo Traveller',
        'luxury' => 'Luxury',
        'sleeper_van' => 'Sleeper Van',
    ];

    $categoryOptions = [];
    foreach ($carTypes as $ct) {
        $key = strtolower(trim((string) ($ct->category_key ?? '')));
        if ($key !== '' && ! isset($categoryOptions[$key])) {
            $categoryOptions[$key] = trim((string) ($ct->name ?: ucfirst($key)));
        }
    }
    foreach ($standardCategories as $key => $label) {
        if (! isset($categoryOptions[$key])) {
            $categoryOptions[$key] = $label;
        }
    }
    if ($selectedCarCategory !== '' && ! isset($categoryOptions[$selectedCarCategory])) {
        $categoryOptions[$selectedCarCategory] = strtoupper($selectedCarCategory);
    }

    $assignedId = is_array($assignedDriver) ? ($assignedDriver['id'] ?? null) : ($assignedDriver->id ?? null);
    $assignedName = is_array($assignedDriver) ? ($assignedDriver['name'] ?? '') : ($assignedDriver->name ?? '');
    $assignedModel = is_array($assignedDriver) ? ($assignedDriver['vehicle_model'] ?? '') : ($assignedDriver->vehicle_model ?? '');
    $assignedPlate = is_array($assignedDriver) ? ($assignedDriver['vehicle_plate'] ?? '') : ($assignedDriver->vehicle_plate ?? '');
    $assignedPhone = is_array($assignedDriver) ? ($assignedDriver['phone'] ?? '') : ($assignedDriver->phone ?? '');
    $assignedRating = is_array($assignedDriver) ? ($assignedDriver['rating'] ?? '4.90') : ($assignedDriver->rating ?? '4.90');
    $assignedCategory = is_array($assignedDriver) ? ($assignedDriver['fleet_category'] ?? '') : ($assignedDriver->fleet_category ?? '');
    $assignedLicense = is_array($assignedDriver) ? ($assignedDriver['driving_licence_number'] ?? '') : ($assignedDriver->driving_licence_number ?? '');
    $assignedCars = is_array($assignedDriver) ? ($assignedDriver['registered_cars'] ?? []) : [];
    $assignedCarsCount = is_array($assignedDriver) ? (int) ($assignedDriver['vehicles_count'] ?? count($assignedCars)) : 1;

    $assignedLabel = $assignedId
        ? trim("#{$assignedId} {$assignedName} — {$assignedModel} ({$assignedPlate}) · {$assignedPhone}")
        : '';
@endphp

<div class="allot-workflow-stack" id="{{ $prefix }}-allotment-root" data-allot-prefix="{{ $prefix }}" data-requested-car="{{ $selectedCarCategory }}">
    <!-- LEVEL 1: CAR CATEGORY FILTER & CUSTOMER PERMISSION GATE -->
    <div class="allot-car-filter-card" id="{{ $prefix }}-car-filter-card">
        <div class="allot-car-filter-head">
            <div class="allot-car-filter-title-wrap">
                <span class="allot-step-pill">1</span>
                <label class="form-label allot-car-filter-heading" for="{{ $prefix }}-car-filter">Car Category Filter</label>
                <span class="admin-badge badge-primary allot-requested-car-badge" id="{{ $prefix }}-requested-car-badge">
                    {{ $selectedCarCategory !== '' ? 'User Selected: '.strtoupper($selectedCarCategory) : 'Any Car (Not Specified)' }}
                </span>
            </div>
            <div class="allot-car-filter-head-actions">
                <a
                    href="{{ $cleanCustomerTel !== '' ? 'tel:'.$cleanCustomerTel : 'javascript:void(0)' }}"
                    id="{{ $prefix }}-call-customer-btn"
                    class="btn btn-xs btn-outline allot-call-customer-btn"
                    title="Call customer to confirm or discuss car change"
                    data-customer-tel="{{ $cleanCustomerTel }}"
                    {{ $cleanCustomerTel === '' ? 'aria-disabled=true' : '' }}
                >
                    <span class="material-symbols-outlined" style="font-size:14px;" aria-hidden="true">call</span>
                    <span>Call Customer</span>
                </a>
            </div>
        </div>

        <div class="allot-car-filter-controls">
            <select
                id="{{ $prefix }}-car-filter"
                class="form-control allot-car-filter-select"
                aria-label="Filter drivers by car category"
                {{ $selectedCarCategory !== '' ? 'disabled' : '' }}
            >
                <option value="all" {{ $selectedCarCategory === '' ? 'selected' : '' }}>All Car Categories</option>
                @foreach($categoryOptions as $catKey => $catLabel)
                    <option value="{{ $catKey }}" {{ $selectedCarCategory === $catKey ? 'selected' : '' }}>
                        {{ $catLabel }} ({{ strtoupper($catKey) }})
                    </option>
                @endforeach
            </select>

            <button
                type="button"
                id="{{ $prefix }}-unlock-car-btn"
                class="btn btn-xs btn-outline allot-unlock-car-btn"
                @if($selectedCarCategory === '') style="display:none;" @endif
            >
                <span class="material-symbols-outlined" style="font-size:14px;" aria-hidden="true">lock_open</span>
                <span>Change Car (Ask Customer)</span>
            </button>

            <button
                type="button"
                id="{{ $prefix }}-relock-car-btn"
                class="btn btn-xs btn-outline"
                style="display:none;"
            >
                <span class="material-symbols-outlined" style="font-size:14px;" aria-hidden="true">lock</span>
                <span>Use User's Car</span>
            </button>
        </div>

        <div class="allot-car-filter-hint" id="{{ $prefix }}-car-filter-hint">
            @if($selectedCarCategory !== '')
                Showing only drivers with an approved <strong>{{ strtoupper($selectedCarCategory) }}</strong>. To switch category, call the customer for permission.
            @else
                No car type was locked by the customer — searching across all car categories.
            @endif
        </div>

        <div class="allot-permission-gate" id="{{ $prefix }}-permission-gate" hidden>
            <div class="allot-permission-gate-head">
                <span class="material-symbols-outlined" style="font-size:16px; color:#b45309;" aria-hidden="true">support_agent</span>
                <div>
                    <div class="allot-permission-title">Customer Permission Required to Change Car</div>
                    <div class="allot-permission-desc">
                        Customer selected <strong id="{{ $prefix }}-permission-orig-car">{{ strtoupper($selectedCarCategory ?: 'CAB') }}</strong>.
                        Call <strong id="{{ $prefix }}-permission-customer-label">{{ $customerName !== '' ? $customerName : 'the customer' }}</strong>
                        <span id="{{ $prefix }}-permission-customer-phone">{{ $customerPhone !== '' ? '('.$customerPhone.')' : '' }}</span>
                        before selecting another car category.
                    </div>
                </div>
            </div>

            <div class="allot-permission-actions">
                <a
                    href="{{ $cleanCustomerTel !== '' ? 'tel:'.$cleanCustomerTel : 'javascript:void(0)' }}"
                    id="{{ $prefix }}-permission-call-btn"
                    class="btn btn-xs allot-permission-call-btn"
                    data-customer-tel="{{ $cleanCustomerTel }}"
                >
                    <span class="material-symbols-outlined" style="font-size:14px;" aria-hidden="true">phone_in_talk</span>
                    <span>Call Customer (<span id="{{ $prefix }}-permission-call-phone">{{ $customerPhone ?: 'No phone' }}</span>)</span>
                </a>
                <span class="allot-call-status-pill" id="{{ $prefix }}-call-status-pill">Not called yet</span>
            </div>

            <label class="allot-permission-check-row" for="{{ $prefix }}-permission-checkbox">
                <input type="checkbox" id="{{ $prefix }}-permission-checkbox">
                <span>Customer agreed on call to change car category for this booking</span>
            </label>

            <input
                type="text"
                id="{{ $prefix }}-permission-note"
                class="form-control allot-permission-note"
                maxlength="200"
                placeholder="Optional note (e.g. Customer agreed to SUV upgrade over call)"
            >
        </div>
    </div>

    <!-- LEVEL 2: SEARCHABLE CHAUFFEUR COMBOBOX (1 PROFILE PER DRIVER) -->
    <div class="form-group allot-driver-picker-group">
        <div class="allot-driver-label-row">
            <span class="allot-step-pill">2</span>
            <label class="form-label" for="{{ $prefix }}-driver-search" style="margin:0;">Select Verified Chauffeur</label>
            <span class="allot-dedup-note">1 profile per driver</span>
        </div>

        <div class="allot-driver-picker" id="{{ $prefix }}-driver-picker">
            <div class="allot-driver-input-wrap">
                <span class="material-symbols-outlined allot-driver-search-icon" aria-hidden="true">search</span>
                <input
                    type="search"
                    class="form-control allot-driver-search-input"
                    id="{{ $prefix }}-driver-search"
                    role="combobox"
                    aria-autocomplete="list"
                    aria-expanded="false"
                    aria-controls="{{ $prefix }}-driver-options"
                    aria-describedby="{{ $prefix }}-driver-search-status"
                    placeholder="Type name, phone, plate, car model, or DL..."
                    value="{{ $assignedLabel }}"
                    autocomplete="off"
                    autocorrect="off"
                    autocapitalize="none"
                    spellcheck="false"
                >
                <button
                    type="button"
                    class="allot-driver-clear-btn"
                    id="{{ $prefix }}-driver-clear-btn"
                    aria-label="Clear selected driver"
                    title="Clear selection"
                    {{ ($assignedId || $allowUnassign) ? '' : 'hidden' }}
                >×</button>
                <button
                    type="button"
                    class="allot-driver-toggle-btn"
                    id="{{ $prefix }}-driver-toggle-btn"
                    aria-label="Browse matching chauffeurs"
                    title="Browse matching chauffeurs"
                >
                    <span class="material-symbols-outlined" style="font-size:18px;" aria-hidden="true">expand_more</span>
                </button>
            </div>
            <div
                class="allot-driver-options"
                id="{{ $prefix }}-driver-options"
                role="listbox"
                aria-label="Matching chauffeurs"
                hidden
            ></div>
        </div>

        <div
            id="{{ $prefix }}-driver-search-status"
            class="allot-driver-search-status"
            role="status"
            aria-live="polite"
        >Type or click the dropdown arrow to search matching drivers.</div>

        <select id="{{ $selectId }}" aria-hidden="true" tabindex="-1" style="display:none;">
            <option value="">-- {{ $allowUnassign ? 'None / Unassigned' : 'Choose Chauffeur' }} --</option>
            @if($assignedId)
                <option
                    value="{{ $assignedId }}"
                    selected
                    data-name="{{ $assignedName }}"
                    data-phone="{{ $assignedPhone }}"
                    data-vehicle="{{ $assignedModel }}"
                    data-plate="{{ $assignedPlate }}"
                    data-rating="{{ $assignedRating }}"
                    data-category="{{ $assignedCategory }}"
                    data-license="{{ $assignedLicense }}"
                    data-cars-count="{{ $assignedCarsCount }}"
                >{{ $assignedLabel }}</option>
            @endif
        </select>
    </div>

    <!-- SELECTED DRIVER PREVIEW -->
    <div id="{{ $prefix }}-driver-preview" class="allot-driver-preview-card" style="{{ $assignedId ? '' : 'display:none;' }}">
        <div class="allot-preview-top">
            <div>
                <span id="{{ $prefix }}-preview-name" class="allot-preview-name">{{ $assignedName }}</span>
                <span id="{{ $prefix }}-preview-cars-badge" class="admin-badge badge-primary" style="font-size:10px; margin-left:6px; {{ $assignedCarsCount > 1 ? '' : 'display:none;' }}">
                    {{ $assignedCarsCount }} Cars Registered
                </span>
            </div>
            <span id="{{ $prefix }}-preview-rating" class="allot-preview-rating">★{{ $assignedRating ?: '4.90' }}</span>
        </div>
        <div class="allot-preview-meta">
            <span id="{{ $prefix }}-preview-vehicle">{{ $assignedModel }}</span>
            &bull; Plate: <strong id="{{ $prefix }}-preview-plate">{{ $assignedPlate }}</strong>
            <span id="{{ $prefix }}-preview-category-wrap" style="{{ $assignedCategory ? '' : 'display:none;' }}">
                &bull; <span class="admin-badge badge-secondary" id="{{ $prefix }}-preview-category" style="font-size:9.5px;">{{ strtoupper((string) $assignedCategory) }}</span>
            </span>
        </div>
        <div class="allot-preview-contact">
            Phone: <a id="{{ $prefix }}-preview-phone-link" href="{{ $assignedPhone ? 'tel:'.preg_replace('/[^0-9+]/', '', $assignedPhone) : 'javascript:void(0)' }}" style="color:#166534; font-weight:700; text-decoration:underline;"><span id="{{ $prefix }}-preview-phone">{{ $assignedPhone }}</span></a>
        </div>
        <div id="{{ $prefix }}-preview-cars-list" class="allot-preview-cars-list" style="{{ count($assignedCars) > 1 ? '' : 'display:none;' }}">
            @foreach($assignedCars as $car)
                <span class="allot-car-chip">{{ $car['vehicle_model'] }} ({{ $car['vehicle_plate'] }}) · {{ strtoupper($car['fleet_category']) }}</span>
            @endforeach
        </div>
    </div>
</div>
