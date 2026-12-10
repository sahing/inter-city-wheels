@extends('layouts.app')

@section('content')
@php
    $localStops = is_array($booking->local_stops) ? $booking->local_stops : [];
    $pendingMods = ($booking->modifications ?? collect())->where('status', 'pending')->values();
    $allMods = ($booking->modifications ?? collect())->values();
    $departureInputValue = $booking->departure_time ? $booking->departure_time->format('Y-m-d\TH:i') : '';
    $cabTypeValue = strtolower((string) ($booking->cab_type ?? ''));
    $statusChoices = ['Requested', 'Bidding', 'Confirmed', 'Driver Assigned', 'Started', 'Completed', 'Cancelled'];
@endphp
<main class="app-viewport" style="padding:20px 16px 48px; max-width:1180px; margin:0 auto;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:16px;">
        <div>
            <a href="{{ url('/?tab=admin&section=bookings') }}" class="btn btn-sm btn-outline" style="text-decoration:none; display:inline-flex; align-items:center; gap:6px; margin-bottom:8px;">
                <span class="material-symbols-outlined" style="font-size:16px;">arrow_back</span>
                <span>Back to Admin Bookings</span>
            </a>
            <h1 style="font-family:var(--font-display); font-size:22px; font-weight:800; color:#0f172a; margin:0; display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                <span>Booking Details &amp; Edit</span>
                <span class="admin-badge badge-primary" style="font-family:monospace; font-size:13px;">{{ $booking->booking_reference }}</span>
                <span class="admin-badge badge-info" id="dedicated-booking-status-pill">{{ $booking->status }}</span>
            </h1>
            <p style="font-size:12.5px; color:#64748b; margin:4px 0 0;">
                Scheduled: <strong id="dedicated-header-scheduled">{{ $booking->departure_time ? $booking->departure_time->format('D, d M Y, h:i A') : 'Not scheduled' }}</strong>
                &bull; Created {{ $booking->created_at?->format('d M Y, h:i A') ?? '—' }}
                &bull; OTP: <span class="admin-otp-pill">{{ $booking->start_otp ?: '----' }}</span>
            </p>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <a href="{{ url('/?tab=admin&section=bookings&booking='.urlencode((string) $booking->booking_reference)) }}" class="btn btn-sm btn-outline" style="text-decoration:none;">
                <span>Open Dispatch List</span>
            </a>
        </div>
    </div>

    @if($pendingMods->count() > 0)
    <div class="card" id="admin-pending-modifications-card" style="margin-bottom:18px; border:1px solid #f59e0b; background:#fffbeb;">
        <div class="card-header" style="border-bottom:1px solid #fde68a;">
            <div>
                <h2 class="card-title" style="color:#92400e; display:flex; align-items:center; gap:6px;">
                    <span class="material-symbols-outlined" style="font-size:19px;">pending_actions</span>
                    <span>Pending Customer Modification Requests ({{ $pendingMods->count() }})</span>
                </h2>
                <p class="card-subtitle" style="color:#78350f;">Approve to apply the requested change directly to this booking, or reject with a note.</p>
            </div>
        </div>
        <div style="padding:14px 18px; display:grid; gap:10px;">
            @foreach($pendingMods as $mod)
            <div id="pending-mod-row-{{ $mod->id }}" style="background:#ffffff; border:1px solid #fde68a; border-radius:8px; padding:12px 14px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                <div style="flex:1; min-width:240px;">
                    <div style="font-size:12.5px; font-weight:800; color:#0f172a;">
                        {{ ucfirst(str_replace('_', ' ', $mod->field_changed)) }}
                        <span class="admin-badge badge-warning" style="font-size:10px; margin-left:6px;">PENDING</span>
                    </div>
                    <div style="font-size:12px; color:#475569; margin-top:4px;">
                        <span style="color:#b91c1c; text-decoration:line-through;">{{ $mod->old_value ?: '—' }}</span>
                        <span style="margin:0 6px;">&rarr;</span>
                        <strong style="color:#15803d;">{{ $mod->new_value ?: '—' }}</strong>
                    </div>
                    @if($mod->reason)
                        <div style="font-size:11.5px; color:#64748b; margin-top:3px;">Reason: "{{ $mod->reason }}"</div>
                    @endif
                    <div style="font-size:11px; color:#94a3b8; margin-top:2px;">
                        Requested by {{ $mod->changed_by_name ?: 'Customer' }} on {{ $mod->created_at?->format('d M Y, h:i A') }}
                    </div>
                </div>
                <div style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                    <input type="text" id="mod-admin-note-{{ $mod->id }}" class="form-control" placeholder="Optional admin note" style="height:32px; font-size:12px; width:190px;">
                    <button type="button" class="btn btn-xs btn-primary" onclick="reviewBookingModification({{ $booking->id }}, {{ $mod->id }}, 'approve')">
                        <span class="material-symbols-outlined" style="font-size:14px;">check</span>
                        <span>Approve</span>
                    </button>
                    <button type="button" class="btn btn-xs btn-outline" style="color:#b91c1c; border-color:#fca5a5;" onclick="reviewBookingModification({{ $booking->id }}, {{ $mod->id }}, 'reject')">
                        <span class="material-symbols-outlined" style="font-size:14px;">close</span>
                        <span>Reject</span>
                    </button>
                </div>
            </div>
            @endforeach
        </div>
    </div>
    @endif

    <div style="display:grid; grid-template-columns:minmax(0, 2fr) minmax(280px, 1fr); gap:18px; align-items:start;">
        <!-- LEFT: DIRECT EDIT FORM -->
        <div class="card">
            <div class="card-header">
                <div>
                    <h2 class="card-title">Edit Booking Details, Route &amp; Schedule</h2>
                    <p class="card-subtitle">All route, stop, schedule, and status edits are recorded in the booking audit log.</p>
                </div>
            </div>
            <div style="padding:18px 20px;">
                <form id="dedicated-edit-booking-form" onsubmit="submitDedicatedEditBooking(event, {{ $booking->id }})">
                    <div style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:8px;">Customer Information</div>
                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:12px; margin-bottom:14px;">
                        <div class="form-group">
                            <label class="form-label" for="edit-customer-name">Passenger Name *</label>
                            <input type="text" id="edit-customer-name" class="form-control" value="{{ $booking->customer_name }}" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="edit-customer-phone">Mobile Phone *</label>
                            <input type="text" id="edit-customer-phone" class="form-control" value="{{ $booking->customer_phone }}" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="edit-customer-email">Email Address</label>
                            <input type="email" id="edit-customer-email" class="form-control" value="{{ $booking->customer_email }}">
                        </div>
                    </div>

                    <div style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin:16px 0 8px;">Scheduled Date, Route &amp; Stops</div>
                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:12px; margin-bottom:12px;">
                        <div class="form-group">
                            <label class="form-label" for="edit-departure-time">Scheduled Pickup Date &amp; Time</label>
                            <input type="datetime-local" id="edit-departure-time" class="form-control" value="{{ $departureInputValue }}" data-initial-value="{{ $departureInputValue }}">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="edit-service-type">Service Type</label>
                            <select id="edit-service-type" class="form-control">
                                <option value="cab" {{ $booking->service_type === 'cab' ? 'selected' : '' }}>Outstation / Local Cab</option>
                                <option value="bus" {{ $booking->service_type === 'bus' ? 'selected' : '' }}>Volvo Sleeper Berth</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="edit-trip-type">Trip Type</label>
                            <select id="edit-trip-type" class="form-control">
                                <option value="oneway" {{ $booking->trip_type === 'oneway' ? 'selected' : '' }}>One-Way</option>
                                <option value="roundtrip" {{ $booking->trip_type === 'roundtrip' ? 'selected' : '' }}>Round-Trip</option>
                                <option value="local" {{ $booking->trip_type === 'local' ? 'selected' : '' }}>Local Hourly</option>
                                <option value="airport" {{ $booking->trip_type === 'airport' ? 'selected' : '' }}>Airport Transfer</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="edit-cab-type">Cab Type</label>
                            <select id="edit-cab-type" class="form-control">
                                <option value="">-- Auto / Unspecified --</option>
                                @foreach($allCarTypes as $ct)
                                    @php $ck = strtolower($ct->category_key); @endphp
                                    <option value="{{ $ck }}" {{ $cabTypeValue === $ck ? 'selected' : '' }}>{{ $ct->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div class="form-group" style="margin-bottom:12px;">
                        <label class="form-label" for="edit-route-summary">Route Summary *</label>
                        <input type="text" id="edit-route-summary" class="form-control" value="{{ $booking->route_summary }}" required>
                    </div>

                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:12px;">
                        <div class="form-group">
                            <label class="form-label" for="edit-pickup-location">Pickup Address *</label>
                            <input type="text" id="edit-pickup-location" class="form-control" value="{{ $booking->pickup_location }}" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="edit-drop-location">Drop Address *</label>
                            <input type="text" id="edit-drop-location" class="form-control" value="{{ $booking->drop_location }}" required>
                        </div>
                    </div>

                    <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:12px; margin-bottom:14px;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                            <span style="font-size:11.5px; font-weight:700; color:#334155;">Local Stops / Multi-Stop Itinerary</span>
                            <button type="button" class="btn btn-xs btn-outline" onclick="addAdminBookingStop()">+ Add Stop</button>
                        </div>
                        <div id="admin-edit-stops-list" style="display:grid; gap:6px;">
                            @foreach($localStops as $idx => $stop)
                                <div class="admin-stop-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="text" class="form-control admin-local-stop-input" value="{{ $stop }}" placeholder="Stop location">
                                    <button type="button" class="btn btn-xs btn-outline" onclick="this.closest('.admin-stop-row').remove()">Remove</button>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <div style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin:16px 0 8px;">Fare &amp; Distance Reconciliation (₹)</div>
                    <div style="display:grid; grid-template-columns:repeat(4, 1fr); gap:10px; margin-bottom:10px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:10px;">
                        <div class="form-group" style="margin:0;">
                            <label class="form-label" for="edit-booked-km">Booked KM</label>
                            <input type="number" id="edit-booked-km" class="form-control" min="0" step="1" value="{{ (int) ($booking->booked_distance_km ?? 0) }}" oninput="recalcDedicatedExtraKm()">
                        </div>
                        <div class="form-group" style="margin:0;">
                            <label class="form-label" for="edit-actual-km">Actual KM</label>
                            <input type="number" id="edit-actual-km" class="form-control" min="0" step="1" value="{{ (int) ($booking->actual_distance_km ?? $booking->booked_distance_km ?? 0) }}" oninput="recalcDedicatedExtraKm()">
                        </div>
                        <div class="form-group" style="margin:0;">
                            <label class="form-label" for="edit-extra-km-rate">Extra KM Rate</label>
                            <input type="number" id="edit-extra-km-rate" class="form-control" min="0" step="0.5" value="{{ (float) ($booking->extra_km_rate ?? 0) }}" oninput="recalcDedicatedExtraKm()">
                        </div>
                        <div class="form-group" style="margin:0;">
                            <label class="form-label" for="edit-extra-km-fare">Extra KM Fare</label>
                            <input type="number" id="edit-extra-km-fare" class="form-control" min="0" step="1" value="{{ (int) round((float) ($booking->extra_km_fare ?? 0)) }}" oninput="recalcDedicatedTotalFare()">
                        </div>
                    </div>
                    <div style="display:grid; grid-template-columns:repeat(3, 1fr); gap:10px; margin-bottom:10px;">
                        <div class="form-group">
                            <label class="form-label" for="edit-base-fare">Base Fare *</label>
                            <input type="number" id="edit-base-fare" class="form-control" step="1" value="{{ (int) round((float) $booking->base_fare) }}" oninput="recalcDedicatedTotalFare()" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="edit-toll-fare">Toll Fare</label>
                            <input type="number" id="edit-toll-fare" class="form-control" step="1" value="{{ (int) round((float) $booking->toll_fare) }}" oninput="recalcDedicatedTotalFare()">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="edit-addon-fare">Addons</label>
                            <input type="number" id="edit-addon-fare" class="form-control" step="1" value="{{ (int) round((float) $booking->addon_fare) }}" oninput="recalcDedicatedTotalFare()">
                        </div>
                    </div>
                    <div style="display:grid; grid-template-columns:repeat(3, 1fr); gap:10px; margin-bottom:12px;">
                        <div class="form-group">
                            <label class="form-label" for="edit-route-additional-fare">Route Additional</label>
                            <input type="number" id="edit-route-additional-fare" class="form-control" min="0" step="1" value="{{ (int) round((float) ($booking->route_additional_fare ?? 0)) }}" oninput="recalcDedicatedTotalFare()">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="edit-custom-price-fields-fare">Price Fields</label>
                            <input type="number" id="edit-custom-price-fields-fare" class="form-control" min="0" step="1" value="{{ (int) round((float) ($booking->custom_price_fields_fare ?? 0)) }}" oninput="recalcDedicatedTotalFare()">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="edit-discount-fare">Discount</label>
                            <input type="number" id="edit-discount-fare" class="form-control" min="0" step="1" value="{{ (int) round((float) $booking->discount_fare) }}" oninput="recalcDedicatedTotalFare()">
                        </div>
                    </div>

                    <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:10px 14px; margin-bottom:14px; display:flex; justify-content:space-between; align-items:center;">
                        <span style="font-size:12px; font-weight:600; color:#475569;">Computed Total Amount:</span>
                        <span style="font-size:16px; font-weight:800; color:var(--primary);" id="edit-computed-total">₹{{ number_format((float) $booking->total_amount) }}</span>
                    </div>

                    <div style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin:14px 0 8px;">Dispatch Status &amp; Chauffeur</div>
                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:12px; margin-bottom:14px;">
                        <div class="form-group">
                            <label class="form-label" for="edit-status">Booking Status</label>
                            <select id="edit-status" class="form-control">
                                @foreach($statusChoices as $st)
                                    <option value="{{ $st }}" {{ (string) $booking->status === $st ? 'selected' : '' }}>{{ $st }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="edit-start-otp">Start Ride OTP</label>
                            <input type="text" id="edit-start-otp" class="form-control" maxlength="6" value="{{ $booking->start_otp }}">
                        </div>
                    </div>

                    <div style="margin-bottom:16px;">
                        @include('partials.admin_driver_allotment_picker', [
                            'prefix' => 'edit',
                            'selectId' => 'edit-driver-id',
                            'carTypes' => $allCarTypes ?? collect(),
                            'selectedCarCategory' => $booking->service_type === 'cab' ? $cabTypeValue : '',
                            'customerPhone' => $booking->customer_phone,
                            'customerName' => $booking->customer_name,
                            'assignedDriver' => $assignedDriverPayload ?? null,
                            'allowUnassign' => true,
                        ])
                    </div>

                    <div style="background:#eff6ff; border:1px solid #bfdbfe; border-radius:8px; padding:10px 14px; margin-bottom:16px;">
                        <label for="edit-notify-customer" style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:13px; font-weight:700; color:#1e40af; margin:0;">
                            <input type="checkbox" id="edit-notify-customer" name="notify_customer" value="1" checked style="width:16px; height:16px;">
                            <span>Send email notification to customer</span>
                        </label>
                        <div style="font-size:11px; color:#475569; margin-top:3px; padding-left:24px;">Uncheck to save changes silently without emailing the customer.</div>
                    </div>

                    <div style="display:flex; justify-content:flex-end; gap:10px; border-top:1px solid #e2e8f0; padding-top:14px;">
                        <a href="{{ url('/?tab=admin&section=bookings') }}" class="btn btn-secondary btn-sm" style="text-decoration:none;">Cancel</a>
                        <button type="submit" id="dedicated-save-booking-btn" class="btn btn-primary btn-sm">
                            <span class="material-symbols-outlined" style="font-size:15px;">save</span>
                            <span>Save Booking Changes</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- RIGHT: SNAPSHOT & MODIFICATION AUDIT TRAIL -->
        <div style="display:grid; gap:16px;">
            <div class="card">
                <div class="card-header">
                    <h3 class="card-title" style="font-size:14px;">Booking Summary</h3>
                </div>
                <div style="padding:14px 16px; font-size:12.5px; display:grid; gap:8px;">
                    <div><strong>Customer:</strong> {{ $booking->customer_name }} ({{ $booking->customer_phone }})</div>
                    <div><strong>Email:</strong> {{ $booking->customer_email ?: 'Not provided' }}</div>
                    <div><strong>Payment:</strong> {{ strtoupper((string) ($booking->payment_mode ?? 'full_online')) }} ({{ strtoupper((string) ($booking->payment_status ?? 'paid')) }})</div>
                    <div><strong>Driver:</strong> {{ $booking->driver ? "{$booking->driver->name} · {$booking->driver->vehicle_plate}" : 'Unassigned' }}</div>
                    @if($localStops !== [])
                    <div>
                        <strong>Stops:</strong>
                        <ol style="margin:4px 0 0 18px; padding:0;">
                            @foreach($localStops as $st)
                                <li>{{ $st }}</li>
                            @endforeach
                        </ol>
                    </div>
                    @endif
                </div>
            </div>

            <div class="card" id="admin-booking-modifications-card">
                <div class="card-header">
                    <div>
                        <h3 class="card-title" style="font-size:14px;">Modification Audit Log</h3>
                        <p class="card-subtitle" style="font-size:11px;">History of user requests and admin changes</p>
                    </div>
                </div>
                <div id="dedicated-modifications-list" style="padding:12px 16px; display:grid; gap:8px; max-height:420px; overflow-y:auto;">
                    @forelse($allMods as $m)
                        @php
                            $mBadge = match ($m->status) {
                                'approved' => 'badge-success',
                                'rejected' => 'badge-danger',
                                default => 'badge-warning',
                            };
                        @endphp
                        <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:9px 11px; font-size:11.5px;">
                            <div style="display:flex; justify-content:space-between; align-items:center; gap:6px; margin-bottom:4px;">
                                <strong style="color:#0f172a;">{{ ucfirst(str_replace('_', ' ', $m->field_changed)) }}</strong>
                                <span class="admin-badge {{ $mBadge }}" style="font-size:9.5px;">{{ strtoupper($m->status) }}</span>
                            </div>
                            <div style="color:#475569;">
                                <span style="color:#b91c1c;">{{ $m->old_value ?: '—' }}</span>
                                <span> &rarr; </span>
                                <span style="color:#15803d; font-weight:600;">{{ $m->new_value ?: '—' }}</span>
                            </div>
                            <div style="color:#64748b; font-size:10.5px; margin-top:4px;">
                                {{ ucfirst($m->role) }}: {{ $m->changed_by_name ?: 'System' }} &bull; {{ $m->created_at?->format('d M Y, h:i A') }}
                            </div>
                            @if($m->admin_note)
                                <div style="color:#334155; font-size:10.5px; margin-top:2px;">Note: {{ $m->admin_note }}</div>
                            @endif
                        </div>
                    @empty
                        <div style="text-align:center; padding:18px; color:#94a3b8; font-size:12px;">No route or schedule modifications recorded yet.</div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</main>

<script>
document.addEventListener('DOMContentLoaded', function () {
    if (typeof window.initAdminAllotmentWorkflow === 'function') {
        window.initAdminAllotmentWorkflow('edit', {
            selectId: 'edit-driver-id',
            requestedCar: @json($booking->service_type === 'cab' ? $cabTypeValue : ''),
            customerName: @json($booking->customer_name ?? ''),
            customerPhone: @json($booking->customer_phone ?? ''),
            assignedDriver: @json($assignedDriverPayload ?? null),
            allowUnassign: true
        });
    }
});

function addAdminBookingStop() {
    const list = document.getElementById('admin-edit-stops-list');
    if (!list) return;
    const row = document.createElement('div');
    row.className = 'admin-stop-row';
    row.style.cssText = 'display:flex; gap:6px; align-items:center;';
    row.innerHTML = '<input type="text" class="form-control admin-local-stop-input" placeholder="Stop location">' +
        '<button type="button" class="btn btn-xs btn-outline" onclick="this.closest(\'.admin-stop-row\').remove()">Remove</button>';
    list.appendChild(row);
}

function recalcDedicatedExtraKm() {
    const booked = Number(document.getElementById('edit-booked-km')?.value) || 0;
    const actual = Number(document.getElementById('edit-actual-km')?.value) || 0;
    const rate = Number(document.getElementById('edit-extra-km-rate')?.value) || 0;
    if (booked > 0) {
        const extraFareEl = document.getElementById('edit-extra-km-fare');
        if (extraFareEl) extraFareEl.value = Math.round(Math.max(0, actual - booked) * rate);
    }
    recalcDedicatedTotalFare();
}

function recalcDedicatedTotalFare() {
    const num = (id) => Number(document.getElementById(id)?.value) || 0;
    const total = Math.max(0, Math.round(
        num('edit-base-fare') + num('edit-toll-fare') + num('edit-extra-km-fare') +
        num('edit-route-additional-fare') + num('edit-custom-price-fields-fare') +
        num('edit-addon-fare') - num('edit-discount-fare')
    ));
    const el = document.getElementById('edit-computed-total');
    if (el) el.textContent = '₹' + total.toLocaleString('en-IN');
}

async function submitDedicatedEditBooking(event, bookingId) {
    event.preventDefault();
    const btn = document.getElementById('dedicated-save-booking-btn');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const stops = Array.from(document.querySelectorAll('.admin-local-stop-input'))
        .map(el => el.value.trim())
        .filter(Boolean);

    const departureEl = document.getElementById('edit-departure-time');
    const currentDeparture = departureEl ? departureEl.value : '';
    const initialDeparture = departureEl ? (departureEl.dataset.initialValue || '') : '';

    const editAllotMeta = typeof window.getAllotWorkflowSubmissionMeta === 'function'
        ? window.getAllotWorkflowSubmissionMeta('edit')
        : {};

    const payload = {
        customer_name: document.getElementById('edit-customer-name').value.trim(),
        customer_phone: document.getElementById('edit-customer-phone').value.trim(),
        customer_email: document.getElementById('edit-customer-email').value.trim() || null,
        service_type: document.getElementById('edit-service-type').value,
        trip_type: document.getElementById('edit-trip-type').value,
        cab_type: document.getElementById('edit-cab-type').value || null,
        route_summary: document.getElementById('edit-route-summary').value.trim(),
        pickup_location: document.getElementById('edit-pickup-location').value.trim(),
        drop_location: document.getElementById('edit-drop-location').value.trim(),
        local_stops: stops,
        booked_distance_km: Number(document.getElementById('edit-booked-km').value) || 0,
        actual_distance_km: Number(document.getElementById('edit-actual-km').value) || 0,
        extra_km_rate: Number(document.getElementById('edit-extra-km-rate').value) || 0,
        extra_km_fare: Number(document.getElementById('edit-extra-km-fare').value) || 0,
        route_additional_fare: Number(document.getElementById('edit-route-additional-fare').value) || 0,
        custom_price_fields_fare: Number(document.getElementById('edit-custom-price-fields-fare').value) || 0,
        base_fare: Number(document.getElementById('edit-base-fare').value) || 0,
        toll_fare: Number(document.getElementById('edit-toll-fare').value) || 0,
        addon_fare: Number(document.getElementById('edit-addon-fare').value) || 0,
        discount_fare: Number(document.getElementById('edit-discount-fare').value) || 0,
        status: document.getElementById('edit-status').value,
        start_otp: document.getElementById('edit-start-otp').value.trim(),
        assigned_driver_id: document.getElementById('edit-driver-id').value || null,
        notify_customer: Boolean(document.getElementById('edit-notify-customer')?.checked),
        ...editAllotMeta,
    };

    if (currentDeparture !== initialDeparture) {
        if (currentDeparture) {
            payload.departure_time = currentDeparture;
        } else if (initialDeparture) {
            payload.departure_time = '';
            payload.clear_departure_time = true;
        }
    }

    if (btn) btn.disabled = true;
    try {
        const res = await fetch('/api/admin/bookings/' + bookingId, {
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify(payload),
        });
        const data = await res.json();
        if (res.ok && data.success) {
            if (typeof showToast === 'function') showToast(data.message || 'Booking updated!', 'success');
            window.location.reload();
        } else {
            const msg = data.message || 'Could not update booking.';
            if (typeof showToast === 'function') showToast(msg, 'warning');
            else alert(msg);
        }
    } catch (err) {
        console.error('submitDedicatedEditBooking', err);
        if (typeof showToast === 'function') showToast('Network error saving booking.', 'warning');
    } finally {
        if (btn) btn.disabled = false;
    }
}

async function reviewBookingModification(bookingId, modId, action) {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const note = document.getElementById('mod-admin-note-' + modId)?.value.trim() || '';
    const notify = Boolean(document.getElementById('edit-notify-customer')?.checked ?? true);

    try {
        const res = await fetch(`/api/admin/bookings/${bookingId}/modifications/${modId}/review`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify({ action, admin_note: note || null, notify_customer: notify }),
        });
        const data = await res.json();
        if (res.ok && data.success) {
            if (typeof showToast === 'function') showToast(data.message || 'Modification reviewed.', 'success');
            window.location.reload();
        } else {
            if (typeof showToast === 'function') showToast(data.message || 'Failed to review modification.', 'warning');
        }
    } catch (err) {
        console.error('reviewBookingModification', err);
        if (typeof showToast === 'function') showToast('Network error reviewing modification.', 'warning');
    }
}
</script>
@endsection
