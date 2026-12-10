<!-- ======================================================== -->
<!-- MODAL: VIEW ALL CARS FOR DRIVER (Admin Fleet Popup)      -->
<!-- ======================================================== -->
<div class="modal-overlay" id="admin-driver-cars-modal">
    <div class="modal-dialog" style="max-width: 820px;">
        <div class="modal-header">
            <div>
                <h3 class="modal-title" style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <span class="material-symbols-outlined" style="color:var(--primary); font-size:20px;">directions_car</span>
                    <span id="admin-driver-cars-modal-title">Driver Fleet &amp; Car Approvals</span>
                    <span id="admin-driver-cars-modal-id-pill" class="icw-driver-id-pill">#ID</span>
                </h3>
                <p id="admin-driver-cars-modal-subtitle" style="font-size:11.5px; color:#64748b; margin:2px 0 0;">Review cars, inspect uploaded car photos, check Car Features, and approve/reject submissions.</p>
            </div>
            <button type="button" class="modal-close-btn" onclick="closeModal('admin-driver-cars-modal')">×</button>
        </div>
        <div class="modal-body" style="padding:16px 20px; max-height:72vh; overflow-y:auto;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
                <div style="display:flex; gap:6px; flex-wrap:wrap;" id="admin-driver-cars-modal-summary"></div>
                <select id="admin-driver-cars-modal-filter" class="form-control" style="height:32px; width:auto; font-size:12px;" onchange="filterAdminDriverCarsModal(this.value)">
                    <option value="all">All Vehicles</option>
                    <option value="Pending">Pending Only</option>
                    <option value="Approved">Approved Only</option>
                    <option value="Rejected">Rejected Only</option>
                </select>
            </div>
            <div id="admin-driver-cars-modal-list" class="icw-driver-cars-popup-grid"></div>
        </div>
        <div class="modal-footer" style="padding:12px 20px; border-top:1px solid var(--outline); display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
            <span style="font-size:11.5px; color:#64748b;">Need profile, DL, wallet or trips management?</span>
            <div style="display:flex; gap:8px;">
                <button type="button" class="btn btn-sm btn-outline" onclick="closeModal('admin-driver-cars-modal')">Close</button>
                <a id="admin-driver-cars-manage-link" href="#" class="btn btn-sm btn-primary" style="text-decoration:none;">
                    <span class="material-symbols-outlined" style="font-size:15px;">manage_accounts</span>
                    <span>Open Full Driver Details</span>
                </a>
            </div>
        </div>
    </div>
</div>

<!-- ======================================================== -->
<!-- MODAL: EDIT DRIVER VEHICLE & APPROVAL STATUS (Admin)     -->
<!-- ======================================================== -->
<div class="modal-overlay" id="admin-vehicle-modal">
    <div class="modal-dialog" style="max-width: 600px;">
        <div class="modal-header">
            <h3 class="modal-title" style="display:flex; align-items:center; gap:8px;">
                <span class="material-symbols-outlined" style="color:var(--primary); font-size:20px;">no_crash</span>
                <span>Edit Vehicle &amp; Approval Status</span>
            </h3>
            <button type="button" class="modal-close-btn" onclick="closeModal('admin-vehicle-modal')">×</button>
        </div>
        <div class="modal-body" style="padding:16px 20px;">
            <form id="admin-vehicle-form" onsubmit="saveAdminVehicle(event)">
                <input type="hidden" id="admin-veh-id" value="">

                <div class="admin-veh-modal-photos-box" id="admin-veh-photos-box">
                    <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:8px;">
                        <span style="font-size:11.5px; font-weight:700; color:#0f172a; display:flex; align-items:center; gap:5px;">
                            <span class="material-symbols-outlined" style="font-size:16px; color:var(--primary);">photo_library</span>
                            <span>Driver Submitted Car Photos</span>
                        </span>
                        <span id="admin-veh-photos-count-pill" class="admin-badge badge-secondary" style="font-size:10px;">0 photos</span>
                    </div>
                    <div id="admin-veh-photos-gallery" class="admin-veh-photos-gallery"></div>
                </div>

                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:12px; margin-bottom:12px;">
                    <div class="form-group">
                        <label class="form-label" for="admin-veh-driver-name">Driver Partner Name *</label>
                        <input type="text" id="admin-veh-driver-name" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="admin-veh-driver-phone">Driver Phone *</label>
                        <input type="text" id="admin-veh-driver-phone" class="form-control" required>
                    </div>
                </div>

                <div style="display:grid; grid-template-columns: 1.4fr 1fr; gap:12px; margin-bottom:12px;">
                    <div class="form-group">
                        <label class="form-label" for="admin-veh-model">Vehicle Make &amp; Model *</label>
                        <input type="text" id="admin-veh-model" class="form-control" placeholder="e.g. Toyota Innova Crysta" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="admin-veh-plate">License Plate Number *</label>
                        <input type="text" id="admin-veh-plate" class="form-control" placeholder="e.g. MH 12 QX 4920" style="text-transform:uppercase;" required>
                    </div>
                </div>

                <div style="display:grid; grid-template-columns: 1fr 1fr 1fr; gap:12px; margin-bottom:12px;">
                    <div class="form-group">
                        <label class="form-label" for="admin-veh-category">Fleet Class *</label>
                        <select id="admin-veh-category" class="form-control">
                            <option value="sedan">Comfort Sedan</option>
                            <option value="prime">Prime Sedan</option>
                            <option value="suv">Executive SUV</option>
                            <option value="luxury">Luxury Class</option>
                            <option value="sleeper_van">Sleeper Berth Van</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="admin-veh-seats">Seats *</label>
                        <input type="number" id="admin-veh-seats" class="form-control" min="2" max="60" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="admin-veh-berths">Berths Fitted</label>
                        <input type="number" id="admin-veh-berths" class="form-control" min="0" max="40" value="0">
                    </div>
                </div>

                <div style="display:grid; grid-template-columns: 1fr 1fr 1fr; gap:12px; margin-bottom:12px;">
                    <div class="form-group">
                        <label class="form-label" for="admin-veh-coach">Coach Code (If Berth Fitted)</label>
                        <input type="text" id="admin-veh-coach" class="form-control" placeholder="e.g. 5510">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="admin-veh-year">Model Year</label>
                        <input type="text" id="admin-veh-year" class="form-control" placeholder="2023">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="admin-veh-fuel">Fuel Type</label>
                        <select id="admin-veh-fuel" class="form-control">
                            <option value="Diesel">Diesel</option>
                            <option value="Petrol">Petrol</option>
                            <option value="EV">Electric (EV)</option>
                            <option value="CNG">CNG</option>
                        </select>
                    </div>
                </div>

                <div class="form-group" style="margin-bottom:12px;">
                    <label class="form-label" for="admin-veh-rc">Registration Certificate (RC) Number</label>
                    <input type="text" id="admin-veh-rc" class="form-control" placeholder="e.g. RC-MH12-984129">
                </div>

                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:12px; margin-bottom:12px;">
                    <div class="form-group">
                        <label class="form-label" for="admin-veh-status">Admin Approval Status *</label>
                        <select id="admin-veh-status" class="form-control" style="font-weight:700;">
                            <option value="Pending">⏳ Pending Approval</option>
                            <option value="Approved">✅ Approved &amp; Active</option>
                            <option value="Rejected">❌ Rejected</option>
                        </select>
                    </div>
                    <div class="form-group" style="display:flex; align-items:flex-end; padding-bottom:10px;">
                        <label style="display:flex; align-items:center; gap:6px; cursor:pointer; font-size:12.5px;">
                            <input type="checkbox" id="admin-veh-active">
                            <span>Active in Fleet System</span>
                        </label>
                    </div>
                </div>

                <div class="form-group" style="margin-bottom:14px;">
                    <label class="form-label" for="admin-veh-notes">Admin Verification Notes / Rejection Reason</label>
                    <textarea id="admin-veh-notes" class="form-control" rows="2" placeholder="e.g. Verified commercial permit and insurance"></textarea>
                </div>

                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; border-top:1px solid var(--outline); padding-top:12px;">
                    <div style="display:flex; gap:6px; flex-wrap:wrap;">
                        <button type="button" class="btn btn-outline-danger btn-sm" onclick="deleteVehicleFromModal()" style="color:#ef4444; border-color:#fca5a5;">
                            <span class="material-symbols-outlined" style="font-size:14px;">delete</span>
                            <span>Delete</span>
                        </button>
                        <button type="button" id="admin-veh-modal-approve-btn" class="btn btn-sm btn-primary" onclick="approveVehicleFromModal()">
                            <span class="material-symbols-outlined" style="font-size:14px;">check_circle</span>
                            <span>Approve</span>
                        </button>
                        <button type="button" id="admin-veh-modal-reject-btn" class="btn btn-sm btn-outline" style="color:#dc2626; border-color:#fca5a5;" onclick="rejectVehicleFromModal()">
                            <span class="material-symbols-outlined" style="font-size:14px;">cancel</span>
                            <span>Reject</span>
                        </button>
                    </div>
                    <div style="display:flex; gap:8px;">
                        <button type="button" class="btn btn-secondary btn-sm" onclick="closeModal('admin-vehicle-modal')">Cancel</button>
                        <button type="submit" class="btn btn-primary btn-sm">
                            <span class="material-symbols-outlined" style="font-size:15px;">save</span>
                            <span>Save Changes</span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ======================================================== -->
<!-- MODAL: ADMIN CAR PHOTO & APPROVAL REVIEW                 -->
<!-- ======================================================== -->
<div class="modal-overlay" id="admin-vehicle-photo-modal">
    <div class="modal-dialog" style="max-width: 680px;">
        <div class="modal-header">
            <h3 class="modal-title" style="display:flex; align-items:center; gap:8px;">
                <span class="material-symbols-outlined" style="color:var(--primary); font-size:20px;">photo_library</span>
                <span>Car Photos &amp; Approval Review</span>
                <span id="admin-veh-photo-status-badge" class="admin-badge badge-warning">Pending</span>
            </h3>
            <button type="button" class="modal-close-btn" onclick="closeModal('admin-vehicle-photo-modal')">×</button>
        </div>
        <div class="modal-body" style="padding:16px 20px;">
            <div id="admin-veh-photo-summary" style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:10px 12px; margin-bottom:14px; font-size:12px;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:6px;">
                    <strong id="admin-veh-photo-title" style="font-size:14px; color:#0f172a;">Vehicle Model</strong>
                    <span id="admin-veh-photo-plate" class="admin-badge badge-gold" style="font-family:monospace;">PLATE</span>
                </div>
                <div id="admin-veh-photo-meta" style="color:#475569; margin-top:4px;">Driver &amp; RC Info</div>
            </div>

            <div id="admin-veh-photo-stage" class="admin-veh-photo-stage">
                <div style="text-align:center; padding:32px 16px; color:#94a3b8; font-size:12.5px;">No car photos submitted yet.</div>
            </div>
            <div id="admin-veh-photo-thumbs" class="admin-veh-photo-thumbs"></div>

            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; border-top:1px solid var(--outline); padding-top:12px; margin-top:14px;">
                <button type="button" class="btn btn-sm btn-outline" onclick="openEditFromPhotoModal()">
                    <span class="material-symbols-outlined" style="font-size:15px;">edit</span>
                    <span>Edit Full Details</span>
                </button>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="button" id="admin-veh-photo-reject-btn" class="btn btn-sm btn-outline" style="color:#dc2626; border-color:#fca5a5;" onclick="rejectVehicleFromPhotoModal()">
                        <span class="material-symbols-outlined" style="font-size:15px;">close</span>
                        <span>Reject</span>
                    </button>
                    <button type="button" id="admin-veh-photo-approve-btn" class="btn btn-sm btn-primary" onclick="approveVehicleFromPhotoModal()">
                        <span class="material-symbols-outlined" style="font-size:15px;">check</span>
                        <span>Approve Vehicle</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
