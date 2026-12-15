@extends('layouts.app')

@section('content')
@php
    $summary = $paymentHistory['summary'] ?? [];
    $transactions = $paymentHistory['transactions'] ?? [];
    $payoutRequests = $paymentHistory['payout_requests'] ?? [];
    $dueSettlements = $paymentHistory['due_settlements'] ?? [];
    $walletBal = (float) ($driver->wallet_balance ?? 0);
    $companyDue = $driver->companyDueAmount();
    $pendingVehiclesCount = $vehicles->where('status', 'Pending')->count();
    $approvedVehiclesCount = $vehicles->where('status', 'Approved')->count();
    $rejectedVehiclesCount = $vehicles->where('status', 'Rejected')->count();
@endphp

<main class="app-viewport" style="padding:20px 16px 56px; max-width:1240px; margin:0 auto;">
    <!-- Top Navigation & Driver Identity Hero -->
    <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:14px; margin-bottom:18px;">
        <div>
            <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:10px;">
                <a href="{{ url('/?tab=admin&section=vehicles') }}" class="btn btn-sm btn-outline" style="text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                    <span class="material-symbols-outlined" style="font-size:16px;">arrow_back</span>
                    <span>Back to Drivers &amp; Fleet</span>
                </a>
                <a href="{{ url('/?tab=admin&section=fleet') }}" class="btn btn-sm btn-outline" style="text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                    <span class="material-symbols-outlined" style="font-size:16px;">badge</span>
                    <span>Driver Directory</span>
                </a>
            </div>

            <div style="display:flex; align-items:center; gap:14px; flex-wrap:wrap;">
                <div style="width:58px; height:58px; border-radius:50%; overflow:hidden; border:2px solid var(--primary); display:flex; align-items:center; justify-content:center; background:#f1f5f9; flex-shrink:0; font-size:28px;">
                    @include('partials.avatar', ['avatar' => $resolvedAvatar ?? $driver->avatar, 'fallback' => '👨🏽‍✈️', 'alt' => $driver->name])
                </div>
                <div>
                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        <span id="driver-manage-id-pill" class="admin-badge badge-primary" style="font-family:monospace; font-size:13px; padding:4px 10px; font-weight:800;">Driver ID #{{ $driver->id }}</span>
                        <h1 id="driver-manage-hero-name" style="font-family:var(--font-display); font-size:22px; font-weight:800; color:#0f172a; margin:0;">
                            {{ $driver->name }}
                        </h1>
                        <span id="driver-manage-verified-badge" class="admin-badge {{ $driver->is_verified ? 'badge-success' : 'badge-warning' }}">
                            {{ $driver->is_verified ? 'Verified Partner' : 'Verification Pending' }}
                        </span>
                        <span id="driver-manage-online-badge" class="admin-badge {{ $driver->is_online ? 'badge-info' : 'badge-secondary' }}">
                            {{ $driver->is_online ? 'Online' : 'Offline' }}
                        </span>
                    </div>
                    <p style="font-size:12.5px; color:#64748b; margin:5px 0 0;">
                        Phone: <strong style="color:#0f172a;">{{ $driver->phone }}</strong>
                        &bull; Email: <strong style="color:#0f172a;">{{ $linkedUser?->email ?? 'Not linked' }}</strong>
                        @if($linkedUser)
                            &bull; User Account: <span style="font-family:monospace; color:#0284c7;">User #{{ $linkedUser->id }}</span>
                        @endif
                        &bull; DL: <strong style="font-family:monospace; color:#0f172a;">{{ $driver->driving_licence_number ?: 'Not listed' }}</strong>
                    </p>
                </div>
            </div>
        </div>

        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            @if(! empty($driver->phone))
                <a href="tel:{{ preg_replace('/[^0-9+]/', '', (string) $driver->phone) }}" class="btn btn-sm btn-outline" style="text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                    <span class="material-symbols-outlined" style="font-size:16px;">call</span>
                    <span>Call Driver</span>
                </a>
            @endif
            <button type="button" class="btn btn-sm btn-primary" onclick="document.getElementById('admin-driver-add-vehicle-card')?.scrollIntoView({ behavior: 'smooth', block: 'start' })">
                <span class="material-symbols-outlined" style="font-size:16px;">add_circle</span>
                <span>Add Car for #{{ $driver->id }}</span>
            </button>
        </div>
    </div>

    <!-- KPI Strip -->
    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(175px, 1fr)); gap:12px; margin-bottom:20px;">
        <div class="card" style="padding:14px 16px;">
            <div style="font-size:11px; color:#64748b; font-weight:700; text-transform:uppercase;">Driver ID &amp; Rating</div>
            <div style="font-size:20px; font-weight:800; color:#0f172a; margin-top:4px; font-family:monospace;">#{{ $driver->id }} &bull; ⭐ {{ number_format((float) $driver->rating, 2) }}</div>
            <div style="font-size:11.5px; color:#64748b; margin-top:2px;">{{ (int) $driver->trips_count }} recorded trips</div>
        </div>
        <div class="card" style="padding:14px 16px;">
            <div style="font-size:11px; color:#64748b; font-weight:700; text-transform:uppercase;">Registered Cars</div>
            <div style="font-size:20px; font-weight:800; color:#0f172a; margin-top:4px;">{{ $vehicles->count() }} Vehicles</div>
            <div style="font-size:11.5px; color:#64748b; margin-top:2px;">{{ $approvedVehiclesCount }} Approved &bull; {{ $pendingVehiclesCount }} Pending &bull; {{ $rejectedVehiclesCount }} Rejected</div>
        </div>
        <div class="card" style="padding:14px 16px;">
            <div style="font-size:11px; color:#64748b; font-weight:700; text-transform:uppercase;">Wallet Escrow</div>
            <div id="driver-manage-wallet-kpi" style="font-size:20px; font-weight:800; color:{{ $walletBal < 0 ? '#dc2626' : '#16a34a' }}; margin-top:4px;">₹{{ number_format($walletBal, 2) }}</div>
            <div style="font-size:11.5px; color:#64748b; margin-top:2px;">
                @if($companyDue > 0)
                    <span style="color:#dc2626; font-weight:700;">Company Due: ₹{{ number_format($companyDue, 2) }}</span>
                @else
                    Earnings: ₹{{ number_format((float) ($summary['total_driver_earnings'] ?? 0), 2) }}
                @endif
            </div>
        </div>
        <div class="card" style="padding:14px 16px;">
            <div style="font-size:11px; color:#64748b; font-weight:700; text-transform:uppercase;">Assigned Trips</div>
            <div style="font-size:20px; font-weight:800; color:#0f172a; margin-top:4px;">{{ $assignedTrips->count() }} Trips</div>
            <div style="font-size:11.5px; color:#64748b; margin-top:2px;">{{ $assignedTrips->where('status', 'Completed')->count() }} Completed</div>
        </div>
    </div>

    <!-- MAIN WORKSPACE GRID -->
    <div style="display:grid; grid-template-columns:minmax(0, 1.35fr) minmax(0, 1fr); gap:18px; align-items:start;">
        <!-- LEFT COLUMN: DRIVER PROFILE & COMPLIANCE FORM -->
        <div class="card">
            <div class="card-header">
                <div>
                    <h2 class="card-title">Manage Driver Profile, Compliance &amp; Payout Account</h2>
                    <p class="card-subtitle">Edit driver identity, verification, online availability, city, DL, payout details, and wallet adjustments for Driver ID #{{ $driver->id }}.</p>
                </div>
            </div>
            <div style="padding:18px 20px;">
                <form id="admin-driver-manage-form" onsubmit="submitAdminDriverManageForm(event, {{ $driver->id }})">
                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(210px, 1fr)); gap:12px; margin-bottom:12px;">
                        <div class="form-group">
                            <label class="form-label" for="dm-name">Driver Name *</label>
                            <input type="text" id="dm-name" class="form-control" value="{{ $driver->name }}" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="dm-phone">Phone Number *</label>
                            <input type="text" id="dm-phone" class="form-control" value="{{ $driver->phone }}" required>
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(210px, 1fr)); gap:12px; margin-bottom:12px;">
                        <div class="form-group">
                            <label class="form-label" for="dm-email">Linked Account Email</label>
                            <input type="email" id="dm-email" class="form-control" value="{{ $linkedUser?->email ?? '' }}" {{ $linkedUser ? '' : 'placeholder=No_linked_user_account' }}>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="dm-dl">Driving Licence (DL) Number</label>
                            <input type="text" id="dm-dl" class="form-control" value="{{ $driver->driving_licence_number ?? '' }}" style="text-transform:uppercase; font-family:monospace;" placeholder="MH12-2019-0048192">
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:12px; margin-bottom:14px;">
                        <div class="form-group">
                            <label class="form-label" for="dm-city">Base City</label>
                            <input type="text" id="dm-city" class="form-control" value="{{ $driver->city ?? '' }}" placeholder="e.g. Pune">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="dm-rating">Rating (0–5)</label>
                            <input type="number" step="0.01" min="0" max="5" id="dm-rating" class="form-control" value="{{ number_format((float) $driver->rating, 2, '.', '') }}">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="dm-category">Primary Category</label>
                            @php
                                $dmCategoryOptions = \App\Models\CarType::dropdownOptions($allCarTypes ?? null);
                                $currentDriverCat = strtolower(trim((string) ($driver->fleet_category ?? '')));
                                if ($currentDriverCat !== '' && ! isset($dmCategoryOptions[$currentDriverCat])) {
                                    $dmCategoryOptions[$currentDriverCat] = \App\Models\CarType::LEGACY_CATEGORIES[$currentDriverCat] ?? strtoupper($currentDriverCat);
                                }
                            @endphp
                            <select id="dm-category" class="form-control">
                                @foreach($dmCategoryOptions as $catKey => $catLabel)
                                    <option value="{{ $catKey }}" {{ $currentDriverCat === $catKey ? 'selected' : '' }}>{{ $catLabel }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(210px, 1fr)); gap:12px; margin-bottom:14px;">
                        <div class="form-group">
                            <label class="form-label" for="dm-vehicle-model">Primary Vehicle Model</label>
                            <input type="text" id="dm-vehicle-model" class="form-control" value="{{ $driver->vehicle_model }}">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="dm-vehicle-plate">Primary Vehicle Plate</label>
                            <input type="text" id="dm-vehicle-plate" class="form-control" value="{{ $driver->vehicle_plate }}" style="text-transform:uppercase; font-family:monospace;">
                        </div>
                    </div>

                    <div style="display:flex; gap:18px; flex-wrap:wrap; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:10px 14px; margin-bottom:14px;">
                        <label style="display:flex; align-items:center; gap:7px; font-size:13px; font-weight:700; cursor:pointer;">
                            <input type="checkbox" id="dm-is-verified" {{ $driver->is_verified ? 'checked' : '' }}>
                            <span>Verified Chauffeur (Allow Bidding &amp; Dispatch)</span>
                        </label>
                        <label style="display:flex; align-items:center; gap:7px; font-size:13px; font-weight:700; cursor:pointer;">
                            <input type="checkbox" id="dm-is-online" {{ $driver->is_online ? 'checked' : '' }}>
                            <span>Online &amp; Available</span>
                        </label>
                    </div>

                    <!-- Payout Details -->
                    <div style="border-top:1px dashed #cbd5e1; padding-top:14px; margin-bottom:14px;">
                        <h3 style="font-size:13px; font-weight:800; color:#0f172a; margin:0 0 10px;">Payout Destination (UPI / Bank)</h3>
                        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:10px; margin-bottom:10px;">
                            <div class="form-group">
                                <label class="form-label" for="dm-payout-method">Preferred Method</label>
                                <select id="dm-payout-method" class="form-control">
                                    <option value="upi" {{ ($driver->preferred_payout_method ?? 'upi') === 'upi' ? 'selected' : '' }}>UPI</option>
                                    <option value="bank" {{ ($driver->preferred_payout_method ?? '') === 'bank' ? 'selected' : '' }}>Bank Transfer (IMPS/NEFT)</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="dm-upi-id">UPI ID</label>
                                <input type="text" id="dm-upi-id" class="form-control" value="{{ $driver->payout_upi_id ?? '' }}" placeholder="driver@upi">
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="dm-upi-name">UPI Registered Name</label>
                                <input type="text" id="dm-upi-name" class="form-control" value="{{ $driver->payout_upi_name ?? '' }}">
                            </div>
                        </div>
                        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(160px, 1fr)); gap:10px;">
                            <div class="form-group">
                                <label class="form-label" for="dm-bank-holder">Bank Account Holder</label>
                                <input type="text" id="dm-bank-holder" class="form-control" value="{{ $driver->bank_account_holder ?? '' }}">
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="dm-bank-name">Bank Name</label>
                                <input type="text" id="dm-bank-name" class="form-control" value="{{ $driver->bank_name ?? '' }}">
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="dm-bank-account">Account Number</label>
                                <input type="text" id="dm-bank-account" class="form-control" value="{{ $driver->bank_account_number ?? '' }}" style="font-family:monospace;">
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="dm-bank-ifsc">IFSC Code</label>
                                <input type="text" id="dm-bank-ifsc" class="form-control" value="{{ $driver->bank_ifsc ?? '' }}" style="text-transform:uppercase; font-family:monospace;">
                            </div>
                        </div>
                    </div>

                    <!-- Wallet Adjustment -->
                    <div style="border-top:1px dashed #cbd5e1; padding-top:14px; margin-bottom:16px;">
                        <h3 style="font-size:13px; font-weight:800; color:#0f172a; margin:0 0 8px;">Audited Wallet Adjustment (Optional)</h3>
                        <div style="display:grid; grid-template-columns:180px 1fr; gap:10px;">
                            <div class="form-group">
                                <label class="form-label" for="dm-wallet-adjustment">Amount (+ / - ₹)</label>
                                <input type="number" step="0.01" id="dm-wallet-adjustment" class="form-control" placeholder="e.g. 500 or -250">
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="dm-wallet-note">Adjustment Note (Logged in Ledger)</label>
                                <input type="text" id="dm-wallet-note" class="form-control" placeholder="e.g. Bonus / Toll reimbursement / Penalty correction">
                            </div>
                        </div>
                    </div>

                    <div style="display:flex; justify-content:flex-end; gap:10px;">
                        <button type="submit" class="btn btn-primary" id="dm-save-profile-btn">
                            <span class="material-symbols-outlined" style="font-size:16px;">save</span>
                            <span>Save Driver #{{ $driver->id }} Changes</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- RIGHT COLUMN: QUICK ADD VEHICLE & PENDING PAYOUTS / DUE SETTLEMENTS -->
        <div style="display:flex; flex-direction:column; gap:16px;">
            <!-- Add Vehicle Card -->
            <div class="card" id="admin-driver-add-vehicle-card">
                <div class="card-header">
                    <div>
                        <h2 class="card-title">Register New Car Under Driver #{{ $driver->id }}</h2>
                        <p class="card-subtitle">Attach a vehicle directly to {{ $driver->name }} with optional car photos.</p>
                    </div>
                </div>
                <div style="padding:14px 18px;">
                    <form id="admin-driver-add-vehicle-form" onsubmit="submitAdminDriverAddVehicleForm(event, {{ $driver->id }})">
                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:10px;">
                            <div class="form-group">
                                <label class="form-label" for="dm-add-veh-model">Car Model *</label>
                                <input type="text" id="dm-add-veh-model" class="form-control" placeholder="Toyota Innova Crysta" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="dm-add-veh-plate">Plate Number *</label>
                                <input type="text" id="dm-add-veh-plate" class="form-control" placeholder="MH 12 XX 1234" style="text-transform:uppercase;" required>
                            </div>
                        </div>
                        <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:10px; margin-bottom:10px;">
                            <div class="form-group">
                                <label class="form-label" for="dm-add-veh-cat">Category</label>
                                <select id="dm-add-veh-cat" class="form-control">
                                    @foreach(\App\Models\CarType::dropdownOptions($allCarTypes ?? null) as $catKey => $catLabel)
                                        <option value="{{ $catKey }}">{{ $catLabel }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="dm-add-veh-seats">Seats</label>
                                <input type="number" id="dm-add-veh-seats" class="form-control" min="2" max="60" value="4" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="dm-add-veh-fuel">Fuel</label>
                                <select id="dm-add-veh-fuel" class="form-control">
                                    <option value="Diesel">Diesel</option>
                                    <option value="Petrol">Petrol</option>
                                    <option value="EV">EV</option>
                                    <option value="CNG">CNG</option>
                                </select>
                            </div>
                        </div>
                        <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:10px; margin-bottom:10px;">
                            <div class="form-group">
                                <label class="form-label" for="dm-add-veh-year">Model Year</label>
                                <input type="number" id="dm-add-veh-year" class="form-control" min="1950" max="{{ date('Y') + 1 }}" value="{{ date('Y') }}" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="dm-add-veh-rc">RC Number</label>
                                <input type="text" id="dm-add-veh-rc" class="form-control" placeholder="RC-MH12-...">
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="dm-add-veh-status">Initial Status</label>
                                <select id="dm-add-veh-status" class="form-control">
                                    <option value="Approved">Approved</option>
                                    <option value="Pending">Pending</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-group" style="margin-bottom:12px;">
                            <label class="form-label" for="dm-add-veh-photos">Car Photos (Up to 4)</label>
                            <input type="file" id="dm-add-veh-photos" class="form-control" accept="image/png,image/jpeg,image/webp,image/gif" multiple>
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary" style="width:100%; justify-content:center;">
                            <span class="material-symbols-outlined" style="font-size:15px;">directions_car</span>
                            <span>Add Car to Driver #{{ $driver->id }}</span>
                        </button>
                    </form>
                </div>
            </div>

            <!-- Payout & Settlement Actions -->
            <div class="card">
                <div class="card-header">
                    <div>
                        <h2 class="card-title">Payout Requests &amp; Company Due Settlements</h2>
                        <p class="card-subtitle">Approve or reject driver withdrawal requests and due verifications.</p>
                    </div>
                </div>
                <div style="padding:14px 18px;">
                    @if(count($payoutRequests) === 0 && count($dueSettlements) === 0)
                        <div style="font-size:12px; color:#64748b;">No payout requests or due settlements submitted yet.</div>
                    @else
                        @foreach(array_slice($payoutRequests, 0, 5) as $pr)
                            <div id="dm-payout-row-{{ $pr['id'] }}" style="border:1px solid #e2e8f0; border-radius:8px; padding:10px 12px; margin-bottom:8px; display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap;">
                                <div>
                                    <div style="font-size:12.5px; font-weight:700;">
                                        Payout {{ $pr['payout_reference'] }} &bull; ₹{{ number_format((float) $pr['amount'], 2) }}
                                    </div>
                                    <div style="font-size:11px; color:#64748b;">{{ $pr['destination_summary'] }} &bull; {{ $pr['requested_at_label'] }}</div>
                                </div>
                                <div style="display:flex; align-items:center; gap:6px;">
                                    <span class="admin-badge {{ $pr['status'] === 'paid' ? 'badge-success' : ($pr['status'] === 'pending' ? 'badge-warning' : 'badge-danger') }}" id="dm-payout-status-{{ $pr['id'] }}">{{ strtoupper($pr['status']) }}</span>
                                    @if($pr['status'] === 'pending')
                                        <button type="button" class="btn btn-xs btn-primary" onclick="processDriverPagePayout({{ $pr['id'] }}, 'approve')">Mark Paid</button>
                                        <button type="button" class="btn btn-xs btn-outline" style="color:#dc2626;" onclick="processDriverPagePayout({{ $pr['id'] }}, 'reject')">Reject</button>
                                    @endif
                                </div>
                            </div>
                        @endforeach

                        @foreach(array_slice($dueSettlements, 0, 5) as $ds)
                            <div id="dm-settlement-row-{{ $ds['id'] }}" style="border:1px solid #e2e8f0; border-radius:8px; padding:10px 12px; margin-bottom:8px; display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap;">
                                <div>
                                    <div style="font-size:12.5px; font-weight:700;">
                                        Due Settlement {{ $ds['settlement_reference'] }} &bull; ₹{{ number_format((float) $ds['amount'], 2) }}
                                    </div>
                                    <div style="font-size:11px; color:#64748b;">UTR: {{ $ds['upi_utr'] ?: ($ds['razorpay_payment_id'] ?: '—') }} &bull; {{ $ds['submitted_at_label'] }}</div>
                                </div>
                                <div style="display:flex; align-items:center; gap:6px;">
                                    <span class="admin-badge {{ $ds['status'] === 'verified' ? 'badge-success' : ($ds['status'] === 'pending' ? 'badge-warning' : 'badge-danger') }}" id="dm-settlement-status-{{ $ds['id'] }}">{{ strtoupper($ds['status']) }}</span>
                                    @if($ds['status'] === 'pending')
                                        <button type="button" class="btn btn-xs btn-primary" onclick="processDriverPageSettlement({{ $ds['id'] }}, 'approve')">Verify</button>
                                        <button type="button" class="btn btn-xs btn-outline" style="color:#dc2626;" onclick="processDriverPageSettlement({{ $ds['id'] }}, 'reject')">Reject</button>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    @endif
                </div>
            </div>
        </div>
    </div>

    <!-- REGISTERED VEHICLES & CAR APPROVALS FOR THIS DRIVER -->
    <div class="card" style="margin-top:20px;">
        <div class="card-header" style="flex-wrap:wrap; gap:10px;">
            <div>
                <h2 class="card-title">
                    <span class="material-symbols-outlined" style="color:var(--primary); font-size:20px; vertical-align:middle;">directions_car</span>
                    <span>Vehicles &amp; Car Approvals for Driver #{{ $driver->id }} ({{ $vehicles->count() }})</span>
                </h2>
                <p class="card-subtitle">Inspect car photos, approve/reject commercial submissions, edit specs &amp; features, or remove vehicles.</p>
            </div>
        </div>

        <div class="admin-table-responsive" style="padding:0 4px;">
            <table class="admin-table-compact admin-mobile-card-table">
                <thead>
                    <tr>
                        <th>Car &amp; Submitted Photos</th>
                        <th>Plate &amp; Class</th>
                        <th>Specs &amp; Features</th>
                        <th>RC &amp; Notes</th>
                        <th>Status</th>
                        <th style="text-align:right;">Actions</th>
                    </tr>
                </thead>
                <tbody id="admin-driver-manage-vehicles-tbody">
                    @forelse($vehicles as $veh)
                    @php
                        $vehPhotos = $veh->photoUrls();
                        $vehFeatures = $veh->featureLabels();
                    @endphp
                    <tr class="admin-veh-row admin-driver-manage-veh-row" data-status="{{ $veh->status }}" id="admin-veh-row-{{ $veh->id }}">
                        <td>
                            @php
                                $primaryVehPhoto = count($vehPhotos) > 0 ? $vehPhotos[0] : asset('assets/logo.jpg');
                                $isFallbackLogo = count($vehPhotos) === 0;
                            @endphp
                            <div style="display:flex; align-items:center; gap:10px;">
                                <div class="admin-veh-photo-strip" id="admin-veh-photos-strip-{{ $veh->id }}">
                                    <button type="button"
                                        class="icw-car-icon-btn"
                                        onclick="openAdminVehiclePhotoModal({{ $veh->id }})"
                                        title="{{ $isFallbackLogo ? 'No car photo uploaded (showing fallback logo) — Click to view' : 'Click to inspect full car photo for '.$veh->vehicle_plate }}"
                                        aria-label="Inspect full car photo for {{ $veh->vehicle_model }} ({{ $veh->vehicle_plate }})">
                                        <img src="{{ $primaryVehPhoto }}"
                                             alt="{{ $isFallbackLogo ? 'Intercity Wheels Logo' : $veh->vehicle_model.' photo' }}"
                                             class="{{ $isFallbackLogo ? 'is-fallback-logo' : '' }}"
                                             onerror="this.onerror=null;this.src='{{ asset('assets/logo.jpg') }}';this.classList.add('is-fallback-logo');">
                                        @if(count($vehPhotos) > 1)
                                            <span class="icw-car-icon-count">+{{ count($vehPhotos) - 1 }}</span>
                                        @endif
                                    </button>
                                </div>
                                <div style="min-width:0;">
                                    <div style="font-weight:700; color:#0f172a;" id="admin-manage-veh-model-{{ $veh->id }}">{{ $veh->vehicle_model }}</div>
                                    <div style="font-size:11px; color:#64748b;" id="admin-manage-veh-meta-{{ $veh->id }}">{{ $veh->seating_capacity }} Seats &bull; {{ $veh->fuel_type }} &bull; {{ $veh->model_year }}</div>
                                    <div style="font-size:10.5px; color:{{ $isFallbackLogo ? '#94a3b8' : 'var(--primary)' }}; font-weight:600; margin-top:2px;">
                                        {{ $isFallbackLogo ? 'Logo fallback · No photo' : count($vehPhotos).' '.(count($vehPhotos) === 1 ? 'Photo' : 'Photos').' · Click icon' }}
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <div><span class="admin-badge badge-gold" id="admin-manage-veh-plate-{{ $veh->id }}" style="font-family:monospace; font-size:11.5px;">{{ $veh->vehicle_plate }}</span></div>
                            <div style="margin-top:4px;"><span class="admin-badge badge-primary" id="admin-manage-veh-cat-{{ $veh->id }}">{{ strtoupper($veh->fleet_category) }}</span></div>
                        </td>
                        <td>
                            <div>{{ $veh->seating_capacity }} Seats{{ $veh->berth_capacity > 0 ? ' • '.$veh->berth_capacity.' Berths' : '' }}</div>
                            @if(count($vehFeatures) > 0)
                                <div style="display:flex; flex-wrap:wrap; gap:3px; max-width:210px; margin-top:4px;">
                                    @foreach(array_slice($vehFeatures, 0, 3) as $feature)
                                        <span class="admin-badge badge-secondary" style="font-size:9.5px; padding:2px 5px;">{{ $feature }}</span>
                                    @endforeach
                                    @if(count($vehFeatures) > 3)
                                        <span class="admin-badge badge-secondary" style="font-size:9.5px; padding:2px 5px;">+{{ count($vehFeatures) - 3 }}</span>
                                    @endif
                                </div>
                            @endif
                        </td>
                        <td>
                            <div style="font-family:monospace; font-size:11px;" id="admin-veh-rc-{{ $veh->id }}">{{ $veh->rc_number ?: 'Pending Upload' }}</div>
                            @if(! empty($veh->admin_notes))
                                <div style="font-size:11px; color:#64748b; margin-top:3px; max-width:220px;">{{ $veh->admin_notes }}</div>
                            @endif
                        </td>
                        <td id="admin-veh-status-cell-{{ $veh->id }}">
                            @if($veh->status === 'Approved')
                                <span class="admin-badge badge-success">Approved</span>
                            @elseif($veh->status === 'Pending')
                                <span class="admin-badge badge-warning">Pending Approval</span>
                            @else
                                <span class="admin-badge badge-danger">Rejected</span>
                            @endif
                        </td>
                        <td style="text-align:right;">
                            <div class="admin-action-btn-group" style="justify-content:flex-end;" id="admin-veh-actions-{{ $veh->id }}">
                                @if($veh->status === 'Pending')
                                    <button type="button" class="btn btn-xs btn-primary btn-veh-approve-{{ $veh->id }}" onclick="approveDriverVehicle({{ $veh->id }})" title="Approve Vehicle">
                                        <span class="material-symbols-outlined" style="font-size:13px;">check</span>
                                        <span>Approve</span>
                                    </button>
                                    <button type="button" class="btn btn-xs btn-outline btn-veh-reject-{{ $veh->id }}" style="color:#ef4444; border-color:#fca5a5;" onclick="rejectDriverVehicle({{ $veh->id }})" title="Reject Vehicle">
                                        <span class="material-symbols-outlined" style="font-size:13px;">close</span>
                                        <span>Reject</span>
                                    </button>
                                @endif
                                <button type="button" class="admin-btn-action btn-action-view" onclick="openAdminVehiclePhotoModal({{ $veh->id }})" title="View Car Photos &amp; Review">
                                    <span class="material-symbols-outlined">photo_library</span>
                                </button>
                                <button type="button" class="admin-btn-action btn-action-edit" onclick="openEditVehicleModal({{ $veh->id }})" title="Edit Vehicle">
                                    <span class="material-symbols-outlined">edit</span>
                                </button>
                                <button type="button" class="admin-btn-action btn-action-delete" onclick="deleteVehicle({{ $veh->id }})" title="Delete Vehicle">
                                    <span class="material-symbols-outlined">delete</span>
                                </button>
                            </div>
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="6" style="text-align:center; padding:22px; color:#94a3b8;">No vehicles registered under Driver #{{ $driver->id }} yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <!-- BOTTOM GRID: ASSIGNED TRIPS & WALLET LEDGER -->
    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(360px, 1fr)); gap:18px; margin-top:20px; align-items:start;">
        <!-- Assigned Trips -->
        <div class="card">
            <div class="card-header">
                <div>
                    <h2 class="card-title">Assigned Trips ({{ $assignedTrips->count() }})</h2>
                    <p class="card-subtitle">Click any booking reference to open the Booking Details &amp; Edit page.</p>
                </div>
            </div>
            <div class="admin-table-responsive">
                <table class="admin-table-compact">
                    <thead>
                        <tr>
                            <th>Booking</th>
                            <th>Route &amp; Schedule</th>
                            <th>Fare / Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($assignedTrips as $trip)
                        <tr>
                            <td>
                                <a href="{{ route('admin.bookings.edit', $trip->id) }}" style="font-family:monospace; font-weight:700; color:var(--primary); text-decoration:none;">
                                    {{ $trip->booking_reference }}
                                </a>
                                <div style="font-size:11px; color:#64748b;">{{ $trip->customer_name }}</div>
                            </td>
                            <td>
                                <div style="font-weight:600; font-size:12px;">{{ $trip->route_summary ?: ($trip->pickup_location.' → '.$trip->drop_location) }}</div>
                                <div style="font-size:11px; color:#64748b;">{{ $trip->departure_time ? $trip->departure_time->format('d M Y, h:i A') : '—' }}</div>
                            </td>
                            <td>
                                <div style="font-weight:700;">₹{{ number_format((float) $trip->total_amount, 2) }}</div>
                                <span class="admin-badge {{ $trip->status === 'Completed' ? 'badge-success' : ($trip->status === 'Cancelled' ? 'badge-danger' : 'badge-info') }}" style="font-size:10px;">{{ $trip->status }}</span>
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="3" style="text-align:center; padding:18px; color:#94a3b8;">No trips assigned to Driver #{{ $driver->id }} yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Wallet Ledger -->
        <div class="card">
            <div class="card-header">
                <div>
                    <h2 class="card-title">Wallet Transactions Ledger</h2>
                    <p class="card-subtitle">Most recent wallet credits, deductions, withdrawals, and admin adjustments.</p>
                </div>
            </div>
            <div class="admin-table-responsive">
                <table class="admin-table-compact">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Description</th>
                            <th style="text-align:right;">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($transactions as $tx)
                        <tr>
                            <td style="white-space:nowrap; font-size:11.5px;">
                                <div>{{ $tx['date_label'] }}</div>
                                <div style="color:#64748b; font-size:10.5px;">{{ $tx['time_label'] }}</div>
                            </td>
                            <td>
                                <div style="font-size:12px; font-weight:600;">{{ $tx['reason_label'] }}</div>
                                <div style="font-size:11px; color:#64748b;">{{ $tx['description'] }}</div>
                            </td>
                            <td style="text-align:right; white-space:nowrap;">
                                <div style="font-weight:800; color:{{ $tx['type'] === 'credit' ? '#16a34a' : '#dc2626' }};">
                                    {{ $tx['type'] === 'credit' ? '+' : '-' }}₹{{ number_format((float) $tx['amount'], 2) }}
                                </div>
                                <div style="font-size:10.5px; color:#64748b;">Bal: ₹{{ number_format((float) $tx['balance_after'], 2) }}</div>
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="3" style="text-align:center; padding:18px; color:#94a3b8;">No wallet transactions recorded yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>

@include('partials.admin-vehicle-modals')
@endsection
