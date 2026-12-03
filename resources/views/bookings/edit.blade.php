@extends('layouts.app')

@section('content')
@php
    $localStops = is_array($booking->local_stops) ? $booking->local_stops : [];
    $allMods = ($booking->modifications ?? collect())->values();
    $statusLower = strtolower(trim((string) $booking->status));
    $isPreConfirm = in_array($statusLower, ['requested', 'bidding', 'pending'], true);
    $isStartedTrip = in_array($statusLower, ['started', 'ongoing', 'in_progress', 'in progress'], true);
    $isTerminal = in_array($statusLower, ['completed', 'cancelled'], true);

    $departureDateVal = $booking->departure_time ? $booking->departure_time->format('Y-m-d') : '';
    $departureTimeVal = $booking->departure_time ? $booking->departure_time->format('H:i') : '';
    $todayDate = now(config('app.timezone', 'UTC'))->format('Y-m-d');
    $minDateVal = ($departureDateVal !== '' && $departureDateVal < $todayDate) ? $departureDateVal : $todayDate;

    $pageHeading = $isPreConfirm
        ? 'Edit Booking'
        : ($isStartedTrip ? 'Edit Active Trip' : 'Edit / Modify Booking');

    $submitLabel = $isPreConfirm
        ? 'Save Booking Changes'
        : ($isStartedTrip ? 'Submit Trip Update' : 'Submit Modification Request');
@endphp
<main class="app-viewport" style="padding:20px 16px 48px; max-width:1120px; margin:0 auto;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:16px;">
        <div>
            <a href="{{ url('/?tab=my-bookings') }}" class="btn btn-sm btn-outline" style="text-decoration:none; display:inline-flex; align-items:center; gap:6px; margin-bottom:8px;">
                <span class="material-symbols-outlined" style="font-size:16px;">arrow_back</span>
                <span>Back to My Trips</span>
            </a>
            <h1 id="customer-booking-edit-heading" style="font-family:var(--font-display); font-size:22px; font-weight:800; color:#0f172a; margin:0; display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                <span>{{ $pageHeading }}</span>
                <span class="trip-ref-badge" style="font-size:13px;">{{ $booking->booking_reference }}</span>
                <span class="trip-status-pill status-{{ strtolower(str_replace(' ', '-', (string) $booking->status)) }}">{{ $booking->status }}</span>
            </h1>
            <p style="font-size:12.5px; color:#64748b; margin:4px 0 0;">
                Scheduled: <strong>{{ $booking->departure_time ? $booking->departure_time->format('D, d M Y, h:i A') : 'Not scheduled' }}</strong>
                &bull; Service: <strong>{{ strtoupper((string) $booking->service_type) }}</strong>
                @if($booking->start_otp && ! $isTerminal)
                    &bull; Ride Start OTP: <strong style="font-family:monospace; color:#0f172a;">{{ $booking->start_otp }}</strong>
                @endif
            </p>
        </div>
    </div>

    @if($isTerminal)
        <div style="background:#fef2f2; border:1px solid #fecaca; color:#991b1b; border-radius:10px; padding:12px 16px; margin-bottom:18px; font-size:13px; display:flex; align-items:center; gap:8px;">
            <span class="material-symbols-outlined" style="font-size:18px;">lock</span>
            <span>This trip is <strong>{{ $booking->status }}</strong> and can no longer be edited.</span>
        </div>
    @elseif($isPreConfirm)
        <div style="background:#ecfdf5; border:1px solid #a7f3d0; color:#065f46; border-radius:10px; padding:12px 16px; margin-bottom:18px; font-size:13px; display:flex; align-items:center; gap:8px;">
            <span class="material-symbols-outlined" style="font-size:18px;">edit_note</span>
            <span>Your booking is not confirmed yet — changes to route, locations, stops, or travel date &amp; time save directly to your booking.</span>
        </div>
    @elseif($isStartedTrip)
        <div style="background:#fffbeb; border:1px solid #fde68a; color:#92400e; border-radius:10px; padding:12px 16px; margin-bottom:18px; font-size:13px; display:flex; align-items:center; gap:8px;">
            <span class="material-symbols-outlined" style="font-size:18px;">directions_car</span>
            <span>Your trip is currently in progress — submit updated drop location, stops, route, or schedule for dispatch &amp; driver confirmation.</span>
        </div>
    @else
        <div style="background:#eff6ff; border:1px solid #bfdbfe; color:#1e40af; border-radius:10px; padding:12px 16px; margin-bottom:18px; font-size:13px; display:flex; align-items:center; gap:8px;">
            <span class="material-symbols-outlined" style="font-size:18px;">edit_calendar</span>
            <span>Your booking is confirmed — edits submit a modification request for Admin &amp; dispatch approval.</span>
        </div>
    @endif

    <div style="display:grid; grid-template-columns:minmax(0, 1.75fr) minmax(280px, 1fr); gap:18px; align-items:start;">
        <!-- LEFT: EDIT BOOKING FORM -->
        <div class="card">
            <div class="card-header">
                <div>
                    <h2 class="card-title">Route, Locations, Stops &amp; Schedule</h2>
                    <p class="card-subtitle">Update any trip details below before or during your journey.</p>
                </div>
            </div>
            <div style="padding:18px 20px;">
                <form id="customer-booking-edit-form"
                      aria-labelledby="customer-booking-edit-heading"
                      data-ref="{{ $booking->booking_reference }}"
                      data-orig-date="{{ $departureDateVal }}"
                      data-orig-time="{{ $departureTimeVal }}"
                      data-orig-stops="{{ implode(', ', $localStops) }}"
                      onsubmit="submitCustomerBookingEditPage(event)">

                    <div id="cust-edit-feedback" role="status" aria-live="polite" style="display:none; margin-bottom:14px; padding:10px 12px; border-radius:8px; font-size:12.5px; font-weight:600;"></div>

                    <div class="form-group" style="margin-bottom:12px;">
                        <label class="form-label" for="cust-edit-route-summary">Route Summary</label>
                        <input type="text" id="cust-edit-route-summary" name="route_summary" class="form-control" value="{{ $booking->route_summary }}" placeholder="e.g. Pune -> Mumbai" {{ $isTerminal ? 'disabled' : '' }}>
                    </div>

                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:12px; margin-bottom:12px;">
                        <div class="form-group">
                            <label class="form-label" for="cust-edit-pickup">Pickup Location</label>
                            <input type="text" id="cust-edit-pickup" name="pickup_location" class="form-control" autocomplete="street-address" value="{{ $booking->pickup_location }}" {{ $isTerminal ? 'disabled' : '' }}>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="cust-edit-drop">Drop Location</label>
                            <input type="text" id="cust-edit-drop" name="drop_location" class="form-control" autocomplete="street-address" value="{{ $booking->drop_location }}" {{ $isTerminal ? 'disabled' : '' }}>
                        </div>
                    </div>

                    <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:12px; margin-bottom:14px;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                            <span style="font-size:12px; font-weight:700; color:#334155;">Stops / Waypoints</span>
                            @if(! $isTerminal)
                                <button type="button" class="btn btn-xs btn-outline" onclick="addCustomerBookingStop()">+ Add Stop</button>
                            @endif
                        </div>
                        <div id="cust-edit-stops-list" style="display:grid; gap:6px;">
                            @forelse($localStops as $stop)
                                <div class="cust-stop-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="text" name="local_stops[]" class="form-control cust-local-stop-input" value="{{ $stop }}" placeholder="Stop location" {{ $isTerminal ? 'disabled' : '' }}>
                                    @if(! $isTerminal)
                                        <button type="button" class="btn btn-xs btn-outline" onclick="this.closest('.cust-stop-row').remove()">Remove</button>
                                    @endif
                                </div>
                            @empty
                                @if(! $isTerminal)
                                    <div class="cust-stop-row" style="display:flex; gap:6px; align-items:center;">
                                        <input type="text" name="local_stops[]" class="form-control cust-local-stop-input" value="" placeholder="Add stop (optional)">
                                        <button type="button" class="btn btn-xs btn-outline" onclick="this.closest('.cust-stop-row').remove()">Remove</button>
                                    </div>
                                @else
                                    <div style="font-size:12px; color:#94a3b8;">No intermediate stops recorded.</div>
                                @endif
                            @endforelse
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:12px; margin-bottom:12px;">
                        <div class="form-group">
                            <label class="form-label" for="cust-edit-date">Travel Date</label>
                            <input type="date" id="cust-edit-date" name="departure_date" class="form-control" min="{{ $minDateVal }}" value="{{ $departureDateVal }}" {{ $isTerminal ? 'disabled' : '' }}>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="cust-edit-time">Pickup Time</label>
                            <input type="time" id="cust-edit-time" name="departure_time" class="form-control" value="{{ $departureTimeVal }}" {{ $isTerminal ? 'disabled' : '' }}>
                        </div>
                    </div>

                    <div class="form-group" style="margin-bottom:16px;">
                        <label class="form-label" for="cust-edit-reason">Reason / Notes for Dispatch</label>
                        <textarea id="cust-edit-reason" name="reason" class="form-control" rows="2" placeholder="Optional note explaining the change" {{ $isTerminal ? 'disabled' : '' }}></textarea>
                    </div>

                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; border-top:1px solid var(--outline, #e2e8f0); padding-top:14px;">
                        <a href="{{ url('/?tab=my-bookings') }}" class="btn btn-secondary btn-sm" style="text-decoration:none;">
                            <span>Cancel</span>
                        </a>
                        @if(! $isTerminal)
                            <button type="submit" id="cust-edit-submit-btn" class="btn btn-primary btn-sm">
                                <span class="material-symbols-outlined" style="font-size:16px;">save</span>
                                <span>{{ $submitLabel }}</span>
                            </button>
                        @endif
                    </div>
                </form>
            </div>
        </div>

        <!-- RIGHT: TRIP SUMMARY & MODIFICATION HISTORY -->
        <div style="display:grid; gap:16px;">
            <div class="card">
                <div class="card-header">
                    <h2 class="card-title" style="font-size:14px;">Booking Snapshot</h2>
                </div>
                <div style="padding:14px 16px; display:grid; gap:8px; font-size:12.5px;">
                    <div style="display:flex; justify-content:space-between; gap:8px;">
                        <span style="color:#64748b;">Total Fare</span>
                        <strong style="color:#0f172a;">₹{{ number_format((float) $booking->total_amount) }}</strong>
                    </div>
                    <div style="display:flex; justify-content:space-between; gap:8px;">
                        <span style="color:#64748b;">Trip Type</span>
                        <strong>{{ ucfirst((string) $booking->trip_type) }}</strong>
                    </div>
                    <div style="display:flex; justify-content:space-between; gap:8px;">
                        <span style="color:#64748b;">Passenger</span>
                        <strong>{{ $booking->customer_name }}</strong>
                    </div>
                    @if($booking->customer_phone)
                    <div style="display:flex; justify-content:space-between; gap:8px;">
                        <span style="color:#64748b;">Phone</span>
                        <strong>{{ $booking->customer_phone }}</strong>
                    </div>
                    @endif
                    @if($booking->driver)
                    <div style="border-top:1px solid #e2e8f0; padding-top:8px; margin-top:4px;">
                        <div style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Assigned Chauffeur</div>
                        <div style="font-weight:700; color:#0f172a;">{{ $booking->driver->name }} (★{{ $booking->driver->rating }})</div>
                        <div style="font-size:12px; color:#475569;">{{ $booking->driver->vehicle_model }} · {{ $booking->driver->vehicle_plate }}</div>
                    </div>
                    @endif
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <h2 class="card-title" style="font-size:14px;">Modification History ({{ $allMods->count() }})</h2>
                </div>
                <div style="padding:12px 14px; display:grid; gap:8px; max-height:420px; overflow-y:auto;">
                    @forelse($allMods as $mod)
                        <div class="trip-mod-log">
                            <div class="trip-mod-log-meta">
                                <strong>{{ ucwords(str_replace('_', ' ', (string) $mod->field_changed)) }}</strong>
                                <span>by {{ ucfirst((string) $mod->role) }}</span>
                                <span class="trip-mod-badge trip-mod-badge-{{ $mod->status }}">{{ ucfirst((string) $mod->status) }}</span>
                                <span>{{ optional($mod->created_at)->format('d M Y, h:i A') }}</span>
                            </div>
                            <div class="trip-mod-log-diff">
                                <span>{{ $mod->old_value ?: '—' }}</span>
                                <span>&rarr;</span>
                                <strong>{{ $mod->new_value ?: '—' }}</strong>
                            </div>
                            @if($mod->reason || $mod->admin_note)
                                <div class="trip-mod-log-note">
                                    @if($mod->reason)<span>Reason: {{ $mod->reason }}</span>@endif
                                    @if($mod->admin_note)<span>Note: {{ $mod->admin_note }}</span>@endif
                                </div>
                            @endif
                        </div>
                    @empty
                        <div style="text-align:center; padding:16px; color:#94a3b8; font-size:12px;">No modifications recorded yet.</div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</main>

<script>
(function () {
    const form = document.getElementById('customer-booking-edit-form');
    const dateInput = document.getElementById('cust-edit-date');
    const timeInput = document.getElementById('cust-edit-time');
    if (form) {
        form.dataset.dateDirty = '0';
        form.dataset.timeDirty = '0';
    }
    if (dateInput) {
        dateInput.addEventListener('change', () => {
            if (form) form.dataset.dateDirty = '1';
        });
    }
    if (timeInput) {
        timeInput.addEventListener('change', () => {
            if (form) form.dataset.timeDirty = '1';
        });
    }
})();

function addCustomerBookingStop() {
    const list = document.getElementById('cust-edit-stops-list');
    if (!list) return;
    const row = document.createElement('div');
    row.className = 'cust-stop-row';
    row.style.cssText = 'display:flex; gap:6px; align-items:center;';
    row.innerHTML = `
        <input type="text" name="local_stops[]" class="form-control cust-local-stop-input" value="" placeholder="Stop location">
        <button type="button" class="btn btn-xs btn-outline" onclick="this.closest('.cust-stop-row').remove()">Remove</button>
    `;
    list.appendChild(row);
    row.querySelector('input')?.focus();
}

async function submitCustomerBookingEditPage(event) {
    event.preventDefault();
    const form = document.getElementById('customer-booking-edit-form');
    const reference = form?.dataset?.ref || '';
    if (!reference) return;

    const feedbackEl = document.getElementById('cust-edit-feedback');
    const showFeedback = (msg, isSuccess) => {
        if (feedbackEl) {
            feedbackEl.textContent = msg;
            feedbackEl.style.display = 'block';
            feedbackEl.style.background = isSuccess ? '#ecfdf5' : '#fef2f2';
            feedbackEl.style.border = isSuccess ? '1px solid #a7f3d0' : '1px solid #fecaca';
            feedbackEl.style.color = isSuccess ? '#065f46' : '#991b1b';
        }
        if (typeof showToast === 'function') {
            showToast(msg, isSuccess ? 'success' : 'warning');
        }
    };

    const routeSummary = document.getElementById('cust-edit-route-summary')?.value?.trim() || '';
    const pickup = document.getElementById('cust-edit-pickup')?.value?.trim() || '';
    const drop = document.getElementById('cust-edit-drop')?.value?.trim() || '';
    const stops = Array.from(document.querySelectorAll('.cust-local-stop-input'))
        .map(el => el.value.trim())
        .filter(Boolean);
    const stopsJoined = stops.join(', ');
    const origStops = form?.dataset?.origStops || '';

    const dateVal = document.getElementById('cust-edit-date')?.value || '';
    const timeVal = document.getElementById('cust-edit-time')?.value || '';
    const reason = document.getElementById('cust-edit-reason')?.value?.trim() || '';

    const origDate = form?.dataset?.origDate || '';
    const origTime = form?.dataset?.origTime || '';
    const dateDirty = form?.dataset?.dateDirty === '1';
    const timeDirty = form?.dataset?.timeDirty === '1';

    const payload = {};
    if (routeSummary) payload.route_summary = routeSummary;
    if (pickup) payload.pickup_location = pickup;
    if (drop) payload.drop_location = drop;
    if (stopsJoined !== origStops || stops.length > 0) {
        payload.local_stops = stops;
    }
    if (reason) payload.reason = reason;
    if (dateVal && (dateDirty || timeDirty || dateVal !== origDate || timeVal !== origTime)) {
        payload.departure_time = `${dateVal} ${timeVal || '09:00'}`;
    }

    const btn = document.getElementById('cust-edit-submit-btn');
    if (btn) btn.disabled = true;

    try {
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        const res = await fetch(`/api/bookings/${encodeURIComponent(reference)}/modification-request`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify(payload),
        });
        const data = await res.json().catch(() => ({}));
        if (res.ok && data.success) {
            showFeedback(data.message || 'Booking updated successfully!', true);
            setTimeout(() => window.location.reload(), 650);
        } else {
            showFeedback(data.message || 'Could not update booking.', false);
        }
    } catch (err) {
        console.error('submitCustomerBookingEditPage failed:', err);
        showFeedback('Network error updating booking.', false);
    } finally {
        if (btn) btn.disabled = false;
    }
}
</script>
@endsection
