<!-- ======================================================== -->
<!-- DIALOG: SIMPLE 8TH-PASS-FRIENDLY FARE & BIDDING POP-UP   -->
<!-- ======================================================== -->
<dialog id="driver-simple-bid-popup-dialog" class="driver-simple-bid-dialog" closedby="any" aria-labelledby="simple-bid-booking-title">
    <div class="simple-bid-card">
        <!-- Header Bar -->
        <div class="simple-bid-header">
            <div class="simple-bid-header-left">
                <span class="simple-bid-booking-label">BOOKING :</span>
                <span id="simple-bid-booking-title" class="simple-bid-booking-ref">ICW-0000</span>
            </div>
            <div class="simple-bid-header-actions">
                <button type="button" id="simple-bid-more-btn" class="simple-bid-link-btn" onclick="toggleSimpleBidSubView('more')">
                    More Details
                </button>
                <button type="button" class="simple-bid-close-btn" onclick="closeSimpleBidPopup()" aria-label="Close fare pop-up">
                    <span class="material-symbols-outlined" aria-hidden="true" style="font-size:18px;">close</span>
                </button>
            </div>
        </div>

        <!-- Primary View: Clear 3-Row Table -->
        <div id="simple-bid-main-view">
            <div class="simple-bid-table">
                <div class="simple-bid-row">
                    <div class="simple-bid-cell-label">Trip</div>
                    <div class="simple-bid-cell-value" id="simple-bid-trip-cell">—</div>
                </div>
                <div class="simple-bid-row">
                    <div class="simple-bid-cell-label">My cost</div>
                    <div class="simple-bid-cell-value" id="simple-bid-cost-cell">—</div>
                </div>
                <div class="simple-bid-row">
                    <div class="simple-bid-cell-label">Pickup/Drop</div>
                    <div class="simple-bid-cell-value" id="simple-bid-pickup-cell">—</div>
                </div>
            </div>

            <!-- Two Clear Buttons -->
            <div id="simple-bid-actions-bar" class="simple-bid-actions-bar">
                <button type="button" id="simple-bid-confirm-btn" class="simple-bid-btn-confirm" onclick="showSimpleBidSubView('confirm')">
                    CONFIRM @<span id="simple-bid-confirm-btn-amt">0</span>
                </button>
                <button type="button" id="simple-bid-custom-btn" class="simple-bid-btn-custom" onclick="showSimpleBidSubView('custom')">
                    GIVE YOUR PRICE
                </button>
            </div>
            <p id="simple-bid-actions-hint" class="simple-bid-actions-hint">
                Tap <strong style="color:#15803d;">CONFIRM</strong> to get this trip right now, or tap <strong style="color:#0284c7;">GIVE YOUR PRICE</strong> to send your own rate.
            </p>
            <div id="simple-bid-ineligible-note" class="simple-bid-ineligible-note" hidden></div>
        </div>

        <!-- Sub-View 1: Confirm at Lowest Fare -->
        <div id="simple-bid-confirm-panel" class="simple-bid-subpanel is-confirm" hidden>
            <div class="simple-bid-subpanel-head">
                <div>
                    <div class="simple-bid-subpanel-title">Confirm This Trip Now?</div>
                    <p id="simple-bid-confirm-summary" class="simple-bid-subpanel-sub"></p>
                </div>
                <button type="button" class="simple-bid-back-btn" onclick="showSimpleBidSubView('main')">Back</button>
            </div>
            <div id="simple-bid-confirm-rules" class="simple-bid-rules-box"></div>
            <label class="simple-bid-terms-check" for="simple-bid-confirm-terms">
                <input type="checkbox" id="simple-bid-confirm-terms">
                <span>
                    I agree to the <a id="simple-bid-confirm-terms-link" href="/terms-conditions" target="_blank" rel="noopener">Terms &amp; Conditions</a> and will complete this trip on time at this confirmed fare.
                </span>
            </label>
            <div id="simple-bid-confirm-feedback" class="auction-bid-feedback" role="status" aria-live="polite"></div>
            <button type="button" id="simple-bid-confirm-submit-btn" class="simple-bid-btn-confirm simple-bid-btn-full" onclick="submitSimpleBidConfirm()">
                YES, CONFIRM TRIP @ ₹<span id="simple-bid-confirm-submit-amt">0</span>
            </button>
        </div>

        <!-- Sub-View 2: Give Your Price -->
        <div id="simple-bid-custom-panel" class="simple-bid-subpanel is-custom" hidden>
            <div class="simple-bid-subpanel-head">
                <div>
                    <div class="simple-bid-subpanel-title">Send Your Own Price</div>
                    <p id="simple-bid-custom-range-hint" class="simple-bid-subpanel-sub"></p>
                </div>
                <button type="button" class="simple-bid-back-btn" onclick="showSimpleBidSubView('main')">Back</button>
            </div>
            <div class="simple-bid-price-input-box">
                <span class="simple-bid-rupee-sign" aria-hidden="true">₹</span>
                <input
                    id="simple-bid-custom-input"
                    type="number"
                    inputmode="numeric"
                    step="1"
                    class="simple-bid-price-input text-tabular"
                    oninput="updateSimpleBidCustomPreview()"
                    onkeydown="if(event.key==='Enter'){event.preventDefault();submitSimpleBidCustom();}"
                >
            </div>
            <div id="simple-bid-quick-chips" class="simple-bid-quick-chips"></div>
            <div id="simple-bid-custom-sentence" class="simple-bid-sentence-preview"></div>
            <label class="simple-bid-terms-check" for="simple-bid-custom-terms">
                <input type="checkbox" id="simple-bid-custom-terms">
                <span>
                    I agree to the <a id="simple-bid-custom-terms-link" href="/terms-conditions" target="_blank" rel="noopener">Terms &amp; Conditions</a> and confirm I will accept this booking at my price if selected.
                </span>
            </label>
            <div id="simple-bid-custom-feedback" class="auction-bid-feedback" role="status" aria-live="polite"></div>
            <button type="button" id="simple-bid-custom-submit-btn" class="simple-bid-btn-custom simple-bid-btn-full" onclick="submitSimpleBidCustom()">
                SEND MY PRICE
            </button>
        </div>

        <!-- Sub-View 3: Cost Details Breakdown ("Details" link) -->
        <div id="simple-bid-details-panel" class="simple-bid-subpanel is-info" hidden>
            <div class="simple-bid-subpanel-head">
                <div class="simple-bid-subpanel-title">Fare &amp; Cost Details</div>
                <button type="button" class="simple-bid-back-btn" onclick="showSimpleBidSubView('main')">Back</button>
            </div>
            <div id="simple-bid-details-list" class="simple-bid-breakdown-list"></div>
            <p class="simple-bid-note-foot">
                Items marked <strong>Included</strong> are part of your fare. Items marked <strong>Extra</strong> are paid separately as per trip rules.
            </p>
        </div>

        <!-- Sub-View 4: Full Trip Summary ("More Details" link) -->
        <div id="simple-bid-more-panel" class="simple-bid-subpanel is-info" hidden>
            <div class="simple-bid-subpanel-head">
                <div class="simple-bid-subpanel-title">Full Trip Summary</div>
                <button type="button" class="simple-bid-back-btn" onclick="showSimpleBidSubView('main')">Back</button>
            </div>
            <div id="simple-bid-more-list" class="simple-bid-breakdown-list"></div>
            <p class="simple-bid-note-foot">
                Customer name, mobile number, and exact street pickup/drop addresses unlock in <strong>My Assigned Trips</strong> once the trip is confirmed to you.
            </p>
        </div>
    </div>
</dialog>
