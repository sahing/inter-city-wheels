                            <div id="admin-system-panel-maps" class="admin-system-tab-panel" style="display:none;">
                                @php
                                    $mapCfg = $platformSettings ?? \App\Models\PlatformSetting::allAdminSettings();
                                    $mapPrimary = $mapCfg['map_primary_provider'] ?? 'google';
                                    $mapFallback = $mapCfg['map_fallback_provider'] ?? 'mapbox';
                                    $mapRoutingMode = $mapCfg['map_provider_routing_mode'] ?? 'priority_fallback';
                                    $mapDbCacheOn = ($mapCfg['map_db_cache_enabled'] ?? '1') === '1';
                                    $mapLogCacheHitsOn = ($mapCfg['map_log_cache_hits'] ?? '1') === '1';
                                    $osmEnabledOn = ($mapCfg['osm_enabled'] ?? '1') === '1';
                                    $mapboxEnabledOn = ($mapCfg['mapbox_enabled'] ?? '0') === '1';
                                    $mapboxTokenSet = ($mapCfg['mapbox_token_configured'] ?? '0') === '1';
                                    $mapboxTokenPreview = $mapCfg['mapbox_token_preview'] ?? '';
                                    $mapboxProfileVal = $mapCfg['mapbox_profile'] ?? 'driving';
                                    $googleEnabledOn = ($mapCfg['google_maps_enabled'] ?? '0') === '1';
                                    $googleKeySet = ($mapCfg['google_maps_key_configured'] ?? '0') === '1';
                                    $googleKeyPreview = $mapCfg['google_maps_key_preview'] ?? '';
                                    $mStats = $adminMapLogStats ?? ['total' => 0, 'cache_hits' => 0, 'billable_calls' => 0, 'failed' => 0, 'cache_hit_rate' => 0, 'avg_latency_ms' => 0, 'by_provider' => []];
                                    $rotMode = $mapCfg['map_key_rotation_mode'] ?? 'time_window';
                                    $rotInterval = $mapCfg['map_key_rotation_interval_minutes'] ?? '60';
                                    $rotCooldown = $mapCfg['map_key_cooldown_minutes'] ?? '15';
                                    $mapboxPoolList = is_array($mapCfg['mapbox_key_pool'] ?? null) ? $mapCfg['mapbox_key_pool'] : [];
                                    $googlePoolList = is_array($mapCfg['google_key_pool'] ?? null) ? $mapCfg['google_key_pool'] : [];
                                    $geofenceOn = ($mapCfg['map_geofence_enabled'] ?? '0') === '1';
                                    $geofenceMode = $mapCfg['map_geofence_mode'] ?? 'either_in_region';
                                    $geofenceLabel = $mapCfg['map_geofence_label'] ?? 'West Bengal';
                                    $geofenceMinLat = $mapCfg['map_geofence_min_lat'] ?? '21.40';
                                    $geofenceMaxLat = $mapCfg['map_geofence_max_lat'] ?? '27.35';
                                    $geofenceMinLng = $mapCfg['map_geofence_min_lng'] ?? '85.80';
                                    $geofenceMaxLng = $mapCfg['map_geofence_max_lng'] ?? '89.90';
                                    $geofenceProxLat = $mapCfg['map_geofence_proximity_lat'] ?? '23.50';
                                    $geofenceProxLng = $mapCfg['map_geofence_proximity_lng'] ?? '88.25';
                                @endphp
                                <!-- Modular Map Providers & DB Cache Configuration Card -->
                                <div class="card" id="admin-map-settings-card" style="margin-bottom:20px;">
                                    <div class="card-header" style="flex-wrap:wrap; gap:10px;">
                                        <div>
                                            <h3 class="card-title" style="display:flex; align-items:center; gap:8px;">
                                                <span class="material-symbols-outlined" style="color:#0284c7; font-size:20px;">route</span>
                                                <span>Modular Map API Providers &amp; DB Cache Strategy</span>
                                            </h3>
                                            <p class="card-subtitle">Always reads your local database cache (<code>geo_route_cache</code> &amp; <code>geo_place_cache</code>) first. Fixed provider sequence: <strong>Google Maps (if active) → Mapbox (if active) → OpenStreetMap (if active) → No Result</strong>.</p>
                                        </div>
                                        <span class="admin-badge badge-success" id="setting-map-cache-badge">
                                            {{ $mapDbCacheOn ? '⚡ DB Cache First Active' : 'DB Cache Bypassed' }}
                                        </span>
                                    </div>

                                    <form id="admin-map-settings-form" onsubmit="saveAdminMapSettings(event)" style="padding:16px 20px;">
                                        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(190px, 1fr)); gap:14px; margin-bottom:16px;">
                                            <div class="form-group" style="margin-bottom:0;">
                                                <label class="form-label" for="setting-map-provider-routing-mode">Map API Shuffle / Routing Mode</label>
                                                <select id="setting-map-provider-routing-mode" class="form-control">
                                                    <option value="priority_fallback" {{ $mapRoutingMode === 'priority_fallback' ? 'selected' : '' }}>Primary → Fallback (Fixed Order)</option>
                                                    <option value="time_window" {{ $mapRoutingMode === 'time_window' ? 'selected' : '' }}>Timely Interval Shuffle (Active Map APIs)</option>
                                                    <option value="round_robin" {{ $mapRoutingMode === 'round_robin' ? 'selected' : '' }}>Round-Robin Shuffle (Active Map APIs)</option>
                                                    <option value="random_shuffle" {{ $mapRoutingMode === 'random_shuffle' ? 'selected' : '' }}>Random Shuffle (Active Map APIs)</option>
                                                </select>
                                            </div>
                                            <div class="form-group" style="margin-bottom:0;">
                                                <label class="form-label" for="setting-map-primary-provider">Primary Map API Provider</label>
                                                <select id="setting-map-primary-provider" class="form-control">
                                                    <option value="osm" {{ $mapPrimary === 'osm' ? 'selected' : '' }}>OpenStreetMap (Nominatim + OSRM)</option>
                                                    <option value="mapbox" {{ $mapPrimary === 'mapbox' ? 'selected' : '' }}>Mapbox (Geocoding + Directions)</option>
                                                    <option value="google" {{ $mapPrimary === 'google' ? 'selected' : '' }}>Google Maps (Geocoding + Directions)</option>
                                                </select>
                                            </div>
                                            <div class="form-group" style="margin-bottom:0;">
                                                <label class="form-label" for="setting-map-fallback-provider">Fallback Provider (if Primary Fails)</label>
                                                <select id="setting-map-fallback-provider" class="form-control">
                                                    <option value="osm" {{ $mapFallback === 'osm' ? 'selected' : '' }}>OpenStreetMap (Nominatim + OSRM)</option>
                                                    <option value="mapbox" {{ $mapFallback === 'mapbox' ? 'selected' : '' }}>Mapbox (Geocoding + Directions)</option>
                                                    <option value="google" {{ $mapFallback === 'google' ? 'selected' : '' }}>Google Maps (Geocoding + Directions)</option>
                                                    <option value="none" {{ $mapFallback === 'none' ? 'selected' : '' }}>None (Local Haversine Estimate Only)</option>
                                                </select>
                                            </div>
                                            <div class="form-group" style="margin-bottom:0;">
                                                <label class="form-label" for="setting-map-route-ttl">Route DB Cache TTL (Days)</label>
                                                <input type="number" id="setting-map-route-ttl" class="form-control" min="0" max="3650" value="{{ $mapCfg['map_route_ttl_days'] ?? '30' }}">
                                            </div>
                                            <div class="form-group" style="margin-bottom:0;">
                                                <label class="form-label" for="setting-map-place-ttl">Place DB Cache TTL (Days)</label>
                                                <input type="number" id="setting-map-place-ttl" class="form-control" min="0" max="3650" value="{{ $mapCfg['map_place_ttl_days'] ?? '90' }}">
                                            </div>
                                        </div>

                                        <div style="display:flex; gap:16px; flex-wrap:wrap; padding:10px 14px; background:#f0f9ff; border:1px solid #bae6fd; border-radius:8px; margin-bottom:14px;">
                                            <label style="display:flex; align-items:center; gap:8px; cursor:pointer; margin:0; font-size:12.5px; font-weight:700; color:#0369a1;">
                                                <input type="checkbox" id="setting-map-db-cache" {{ $mapDbCacheOn ? 'checked' : '' }}>
                                                <span>Always Check DB Cache First (Avoid Paying for Repeat Lookups)</span>
                                            </label>
                                            <label style="display:flex; align-items:center; gap:8px; cursor:pointer; margin:0; font-size:12.5px; font-weight:600; color:#334155;">
                                                <input type="checkbox" id="setting-map-log-cache-hits" {{ $mapLogCacheHitsOn ? 'checked' : '' }}>
                                                <span>Log Cache Hits in Analytics Table</span>
                                            </label>
                                        </div>

                                        <!-- Multi-Key Rotation / Shuffling Policy -->
                                        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:12px; padding:12px 14px; background:#fefce8; border:1px solid #fde68a; border-radius:8px; margin-bottom:16px;">
                                            <div class="form-group" style="margin-bottom:0;">
                                                <label class="form-label" for="setting-map-key-rotation-mode" style="font-size:11.5px; font-weight:700;">API Key Shuffle / Rotation Strategy</label>
                                                <select id="setting-map-key-rotation-mode" class="form-control" style="height:32px; font-size:12px;">
                                                    <option value="time_window" {{ $rotMode === 'time_window' ? 'selected' : '' }}>Timely Interval Rotation (Time Window)</option>
                                                    <option value="round_robin" {{ $rotMode === 'round_robin' ? 'selected' : '' }}>Sequential Round-Robin (Per API Call)</option>
                                                    <option value="random_shuffle" {{ $rotMode === 'random_shuffle' ? 'selected' : '' }}>Random Shuffle (Per API Call)</option>
                                                    <option value="least_used" {{ $rotMode === 'least_used' ? 'selected' : '' }}>Least-Used Quota Balance</option>
                                                </select>
                                            </div>
                                            <div class="form-group" style="margin-bottom:0;">
                                                <label class="form-label" for="setting-map-key-rotation-interval" style="font-size:11.5px; font-weight:700;">Time-Window Switch Every (Minutes)</label>
                                                <input type="number" id="setting-map-key-rotation-interval" class="form-control" min="1" max="10080" value="{{ $rotInterval }}" style="height:32px; font-size:12px;">
                                            </div>
                                            <div class="form-group" style="margin-bottom:0;">
                                                <label class="form-label" for="setting-map-key-cooldown" style="font-size:11.5px; font-weight:700;">Rate-Limit (429/403) Cooldown (Minutes)</label>
                                                <input type="number" id="setting-map-key-cooldown" class="form-control" min="0" max="1440" value="{{ $rotCooldown }}" style="height:32px; font-size:12px;">
                                            </div>
                                        </div>

                                        <!-- Provider Credentials Grid -->
                                        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:14px; margin-bottom:16px;">
                                            <!-- OpenStreetMap -->
                                            <div style="border:1px solid #e2e8f0; border-radius:10px; padding:14px; background:#f8fafc;">
                                                <div style="display:flex; justify-content:space-between; align-items:center; gap:6px; margin-bottom:8px; flex-wrap:wrap;">
                                                    <strong style="font-size:13px; color:#0f172a;">OpenStreetMap (OSM + OSRM)</strong>
                                                    <div style="display:flex; align-items:center; gap:6px;">
                                                        <span id="setting-osm-status-badge" class="admin-badge {{ $osmEnabledOn ? 'badge-success' : 'badge-danger' }}" style="font-size:10px;">{{ $osmEnabledOn ? '● ACTIVE' : '○ INACTIVE' }}</span>
                                                        <button type="button" id="setting-osm-toggle-btn" class="btn btn-xs btn-outline" onclick="toggleAdminMapProviderCard('osm')">{{ $osmEnabledOn ? 'Deactivate' : 'Activate' }}</button>
                                                    </div>
                                                </div>
                                                <p style="font-size:11.5px; color:#64748b; margin:0 0 10px;">Uses Nominatim for place geocoding and OSRM for road driving KM.</p>
                                                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:12px; font-weight:700; color:#1e293b;">
                                                    <input type="checkbox" id="setting-osm-enabled" {{ $osmEnabledOn ? 'checked' : '' }} onchange="syncAdminMapProviderCardUi('osm')">
                                                    <span>Enable OpenStreetMap Provider</span>
                                                </label>
                                            </div>

                                            <!-- Mapbox -->
                                            <div style="border:1px solid #cbd5e1; border-radius:10px; padding:14px; background:#ffffff;">
                                                <div style="display:flex; justify-content:space-between; align-items:center; gap:6px; margin-bottom:8px; flex-wrap:wrap;">
                                                    <strong style="font-size:13px; color:#0f172a;">Mapbox API</strong>
                                                    <div style="display:flex; align-items:center; gap:6px;">
                                                        <span id="setting-mapbox-status-badge" class="admin-badge {{ $mapboxEnabledOn ? 'badge-success' : 'badge-danger' }}" style="font-size:10px;">{{ $mapboxEnabledOn ? '● ACTIVE' : '○ INACTIVE' }}</span>
                                                        <button type="button" id="setting-mapbox-toggle-btn" class="btn btn-xs btn-outline" onclick="toggleAdminMapProviderCard('mapbox')">{{ $mapboxEnabledOn ? 'Deactivate' : 'Activate' }}</button>
                                                        <span id="setting-mapbox-token-badge" class="admin-badge {{ $mapboxTokenSet ? 'badge-success' : 'badge-warning' }}" style="font-size:10px;">
                                                            {{ $mapboxTokenSet ? 'Token OK' : 'No Token' }}
                                                        </span>
                                                    </div>
                                                </div>
                                                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:12px; font-weight:700; color:#1e293b; margin-bottom:10px;">
                                                    <input type="checkbox" id="setting-mapbox-enabled" {{ $mapboxEnabledOn ? 'checked' : '' }} onchange="syncAdminMapProviderCardUi('mapbox')">
                                                    <span>Enable Mapbox Geocoding &amp; Directions</span>
                                                </label>
                                                <div class="form-group" style="margin-bottom:8px;">
                                                    <label class="form-label" for="setting-mapbox-token" style="font-size:11px;">
                                                        Access Token
                                                        @if($mapboxTokenSet)
                                                            <span style="color:#16a34a; font-weight:600;">({{ $mapboxTokenPreview }})</span>
                                                        @endif
                                                    </label>
                                                    <input type="password" id="setting-mapbox-token" class="form-control" value="" autocomplete="new-password" placeholder="{{ $mapboxTokenSet ? 'Leave blank to keep existing token' : 'pk.eyJ1...' }}" style="font-size:12px;">
                                                </div>
                                                <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap;">
                                                    <select id="setting-mapbox-profile" class="form-control" style="height:30px; font-size:11.5px; width:150px;">
                                                        <option value="driving" {{ $mapboxProfileVal === 'driving' ? 'selected' : '' }}>Profile: driving</option>
                                                        <option value="driving-traffic" {{ $mapboxProfileVal === 'driving-traffic' ? 'selected' : '' }}>Profile: driving-traffic</option>
                                                    </select>
                                                    @if($mapboxTokenSet)
                                                        <label style="display:flex; align-items:center; gap:5px; font-size:11px; color:#dc2626; cursor:pointer; margin:0;">
                                                            <input type="checkbox" id="setting-mapbox-clear-token">
                                                            <span>Clear Token</span>
                                                        </label>
                                                    @endif
                                                </div>
                                            </div>

                                            <!-- Google Maps (Modular Ready) -->
                                            <div style="border:1px solid #cbd5e1; border-radius:10px; padding:14px; background:#ffffff;">
                                                <div style="display:flex; justify-content:space-between; align-items:center; gap:6px; margin-bottom:8px; flex-wrap:wrap;">
                                                    <strong style="font-size:13px; color:#0f172a;">Google Maps API</strong>
                                                    <div style="display:flex; align-items:center; gap:6px;">
                                                        <span id="setting-google-status-badge" class="admin-badge {{ $googleEnabledOn ? 'badge-success' : 'badge-danger' }}" style="font-size:10px;">{{ $googleEnabledOn ? '● ACTIVE' : '○ INACTIVE' }}</span>
                                                        <button type="button" id="setting-google-toggle-btn" class="btn btn-xs btn-outline" onclick="toggleAdminMapProviderCard('google')">{{ $googleEnabledOn ? 'Deactivate' : 'Activate' }}</button>
                                                        <span id="setting-google-maps-key-badge" class="admin-badge {{ $googleKeySet ? 'badge-success' : 'badge-secondary' }}" style="font-size:10px;">
                                                            {{ $googleKeySet ? 'Key OK' : 'No Key' }}
                                                        </span>
                                                    </div>
                                                </div>
                                                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:12px; font-weight:700; color:#1e293b; margin-bottom:10px;">
                                                    <input type="checkbox" id="setting-google-maps-enabled" {{ $googleEnabledOn ? 'checked' : '' }} onchange="syncAdminMapProviderCardUi('google')">
                                                    <span>Enable Google Maps Geocoding &amp; Directions</span>
                                                </label>
                                                <div class="form-group" style="margin-bottom:8px;">
                                                    <label class="form-label" for="setting-google-maps-key" style="font-size:11px;">
                                                        API Key
                                                        @if($googleKeySet)
                                                            <span style="color:#16a34a; font-weight:600;">({{ $googleKeyPreview }})</span>
                                                        @endif
                                                    </label>
                                                    <input type="password" id="setting-google-maps-key" class="form-control" value="" autocomplete="new-password" placeholder="{{ $googleKeySet ? 'Leave blank to keep existing key' : 'AIzaSy...' }}" style="font-size:12px;">
                                                </div>
                                                @if($googleKeySet)
                                                    <label style="display:flex; align-items:center; gap:5px; font-size:11px; color:#dc2626; cursor:pointer; margin:0;">
                                                        <input type="checkbox" id="setting-google-maps-clear-key">
                                                        <span>Clear API Key</span>
                                                    </label>
                                                @endif
                                            </div>
                                        </div>

                                        <!-- Regional Geofencing Policy -->
                                        <div style="border:1px solid #cbd5e1; border-radius:10px; padding:14px; background:#f8fafc; margin-bottom:16px;">
                                            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:10px;">
                                                <div>
                                                    <strong style="font-size:13px; color:#0f172a;">Regional Search &amp; Booking Geofence</strong>
                                                    <div style="font-size:11.5px; color:#64748b;">Restricts map geocoding inside your service bounding box and enforces pickup/drop regional rules.</div>
                                                </div>
                                                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:12.5px; font-weight:700; color:#0369a1; margin:0;">
                                                    <input type="checkbox" id="setting-map-geofence-enabled" {{ $geofenceOn ? 'checked' : '' }}>
                                                    <span>Enable Geofence</span>
                                                </label>
                                            </div>
                                            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(150px, 1fr)); gap:10px;">
                                                <div class="form-group" style="margin-bottom:0;">
                                                    <label class="form-label" for="setting-map-geofence-mode" style="font-size:11px;">Trip Endpoint Rule</label>
                                                    <select id="setting-map-geofence-mode" class="form-control" style="height:32px; font-size:12px;">
                                                        <option value="either_in_region" {{ $geofenceMode === 'either_in_region' ? 'selected' : '' }}>Either Pickup OR Drop in Region</option>
                                                        <option value="both_in_region" {{ $geofenceMode === 'both_in_region' ? 'selected' : '' }}>Both Pickup &amp; Drop in Region</option>
                                                    </select>
                                                </div>
                                                <div class="form-group" style="margin-bottom:0;">
                                                    <label class="form-label" for="setting-map-geofence-label" style="font-size:11px;">Region Name</label>
                                                    <input type="text" id="setting-map-geofence-label" class="form-control" value="{{ $geofenceLabel }}" style="height:32px; font-size:12px;">
                                                </div>
                                                <div class="form-group" style="margin-bottom:0;">
                                                    <label class="form-label" for="setting-map-geofence-min-lat" style="font-size:11px;">South Min Lat</label>
                                                    <input type="number" step="0.0001" id="setting-map-geofence-min-lat" class="form-control" value="{{ $geofenceMinLat }}" style="height:32px; font-size:12px;">
                                                </div>
                                                <div class="form-group" style="margin-bottom:0;">
                                                    <label class="form-label" for="setting-map-geofence-max-lat" style="font-size:11px;">North Max Lat</label>
                                                    <input type="number" step="0.0001" id="setting-map-geofence-max-lat" class="form-control" value="{{ $geofenceMaxLat }}" style="height:32px; font-size:12px;">
                                                </div>
                                                <div class="form-group" style="margin-bottom:0;">
                                                    <label class="form-label" for="setting-map-geofence-min-lng" style="font-size:11px;">West Min Lng</label>
                                                    <input type="number" step="0.0001" id="setting-map-geofence-min-lng" class="form-control" value="{{ $geofenceMinLng }}" style="height:32px; font-size:12px;">
                                                </div>
                                                <div class="form-group" style="margin-bottom:0;">
                                                    <label class="form-label" for="setting-map-geofence-max-lng" style="font-size:11px;">East Max Lng</label>
                                                    <input type="number" step="0.0001" id="setting-map-geofence-max-lng" class="form-control" value="{{ $geofenceMaxLng }}" style="height:32px; font-size:12px;">
                                                </div>
                                                <div class="form-group" style="margin-bottom:0;">
                                                    <label class="form-label" for="setting-map-geofence-prox-lat" style="font-size:11px;">Center Bias Lat</label>
                                                    <input type="number" step="0.0001" id="setting-map-geofence-prox-lat" class="form-control" value="{{ $geofenceProxLat }}" style="height:32px; font-size:12px;">
                                                </div>
                                                <div class="form-group" style="margin-bottom:0;">
                                                    <label class="form-label" for="setting-map-geofence-prox-lng" style="font-size:11px;">Center Bias Lng</label>
                                                    <input type="number" step="0.0001" id="setting-map-geofence-prox-lng" class="form-control" value="{{ $geofenceProxLng }}" style="height:32px; font-size:12px;">
                                                </div>
                                            </div>
                                        </div>

                                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; border-top:1px solid #e2e8f0; padding-top:12px;">
                                            <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                                <select id="admin-map-test-provider-select" class="form-control" style="height:32px; font-size:12px; width:175px;">
                                                    <option value="auto">Test Active Chain (Cache First)</option>
                                                    <option value="mapbox">Test Mapbox Live API</option>
                                                    <option value="osm">Test OpenStreetMap Live API</option>
                                                    <option value="google">Test Google Maps Live API</option>
                                                </select>
                                                <button type="button" class="btn btn-sm btn-outline" onclick="testAdminMapProvider()">
                                                    <span class="material-symbols-outlined" style="font-size:15px;">science</span>
                                                    <span>Probe Route</span>
                                                </button>
                                            </div>
                                            <button type="submit" id="save-map-settings-btn" class="btn btn-sm btn-primary">
                                                <span class="material-symbols-outlined" style="font-size:16px;">save</span>
                                                <span>Save Map Provider Settings</span>
                                            </button>
                                        </div>
                                    </form>
                                </div>

                                <!-- API Key Pool Manager Card (Multi-Key Array & Timely Shuffling) -->
                                <div class="card" id="admin-map-key-pool-card" style="margin-bottom:20px;">
                                    <div class="card-header" style="flex-wrap:wrap; gap:10px;">
                                        <div>
                                            <h3 class="card-title" style="display:flex; align-items:center; gap:8px;">
                                                <span class="material-symbols-outlined" style="color:#d97706; font-size:20px;">vpn_key</span>
                                                <span>API Key Rotation Pool (Multi-Key Array)</span>
                                            </h3>
                                            <p class="card-subtitle">Store multiple Mapbox or Google Maps keys. Active keys are shuffled/rotated automatically, and rate-limited keys are placed in cooldown with instant failover to the next key.</p>
                                        </div>
                                        <span class="admin-badge badge-info" id="map-key-pool-count-badge">
                                            Mapbox: {{ count($mapboxPoolList) }} · Google: {{ count($googlePoolList) }}
                                        </span>
                                    </div>
                                    <div style="padding:16px 20px;">
                                        <div style="display:grid; grid-template-columns:160px 180px 1fr auto; gap:10px; align-items:end; margin-bottom:16px; flex-wrap:wrap;" class="admin-map-add-key-grid">
                                            <div>
                                                <label class="form-label" for="admin-map-pool-provider" style="font-size:11px; font-weight:700;">Provider</label>
                                                <select id="admin-map-pool-provider" class="form-control" style="height:34px; font-size:12px;">
                                                    <option value="mapbox">Mapbox</option>
                                                    <option value="google">Google Maps</option>
                                                </select>
                                            </div>
                                            <div>
                                                <label class="form-label" for="admin-map-pool-label" style="font-size:11px; font-weight:700;">Key Label (Optional)</label>
                                                <input type="text" id="admin-map-pool-label" class="form-control" placeholder="e.g. Free Tier #2" style="height:34px; font-size:12px;">
                                            </div>
                                            <div>
                                                <label class="form-label" for="admin-map-pool-keys-input" style="font-size:11px; font-weight:700;">API Key(s) — Single or One Per Line / Comma-Separated</label>
                                                <textarea id="admin-map-pool-keys-input" class="form-control" rows="2" placeholder="Paste one key or multiple keys (one per line) to add to the array..." style="font-size:12px;"></textarea>
                                            </div>
                                            <div>
                                                <button type="button" class="btn btn-sm btn-primary" onclick="addAdminMapPoolKeys()" style="height:36px;">
                                                    <span class="material-symbols-outlined" style="font-size:16px;">add</span>
                                                    <span>Add Key(s)</span>
                                                </button>
                                            </div>
                                        </div>

                                        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(340px, 1fr)); gap:16px;">
                                            <div>
                                                <div style="font-weight:700; font-size:12.5px; color:#0f172a; margin-bottom:8px;">Mapbox Keys (<span id="mapbox-pool-count">{{ count($mapboxPoolList) }}</span>)</div>
                                                <div id="admin-mapbox-key-pool-list" style="display:flex; flex-direction:column; gap:8px;">
                                                    @forelse($mapboxPoolList as $kp)
                                                        <div class="admin-map-key-row" style="border:1px solid #e2e8f0; border-radius:8px; padding:10px 12px; background:{{ $kp['is_active'] ? '#ffffff' : '#f8fafc' }}; display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap;">
                                                            <div style="min-width:0;">
                                                                <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                                                    <strong style="font-size:12px; color:#0f172a;">{{ $kp['label'] }}</strong>
                                                                    <code style="font-size:11px; color:#475569;">{{ $kp['masked'] }}</code>
                                                                    <span class="admin-badge {{ $kp['is_active'] ? 'badge-success' : 'badge-secondary' }}" style="font-size:10px;">{{ $kp['is_active'] ? 'Active' : 'Paused' }}</span>
                                                                    @if(! empty($kp['in_cooldown']))
                                                                        <span class="admin-badge badge-danger" style="font-size:10px;">Cooldown</span>
                                                                    @endif
                                                                </div>
                                                                <div style="font-size:10.5px; color:#64748b; margin-top:3px;">
                                                                    Uses: <strong>{{ (int) $kp['usage_count'] }}</strong> · Errors: <strong>{{ (int) $kp['error_count'] }}</strong>
                                                                    @if(! empty($kp['last_error']))
                                                                        · <span style="color:#dc2626;">{{ \Illuminate\Support\Str::limit($kp['last_error'], 45) }}</span>
                                                                    @endif
                                                                </div>
                                                            </div>
                                                            <div style="display:flex; gap:5px; align-items:center;">
                                                                @if(! empty($kp['in_cooldown']))
                                                                    <button type="button" class="btn btn-xs btn-outline" onclick="resetAdminMapKeyCooldown('mapbox', '{{ $kp['id'] }}')">Clear Cooldown</button>
                                                                @endif
                                                                <button type="button" class="btn btn-xs btn-outline" onclick="toggleAdminMapKey('mapbox', '{{ $kp['id'] }}')">{{ $kp['is_active'] ? 'Pause' : 'Activate' }}</button>
                                                                <button type="button" class="btn btn-xs btn-outline" style="color:#dc2626; border-color:#fecaca;" onclick="deleteAdminMapKey('mapbox', '{{ $kp['id'] }}')">Remove</button>
                                                            </div>
                                                        </div>
                                                    @empty
                                                        <div style="padding:12px; border:1px dashed #cbd5e1; border-radius:8px; text-align:center; font-size:12px; color:#64748b;">No Mapbox keys added yet.</div>
                                                    @endforelse
                                                </div>
                                            </div>
                                            <div>
                                                <div style="font-weight:700; font-size:12.5px; color:#0f172a; margin-bottom:8px;">Google Maps Keys (<span id="google-pool-count">{{ count($googlePoolList) }}</span>)</div>
                                                <div id="admin-google-key-pool-list" style="display:flex; flex-direction:column; gap:8px;">
                                                    @forelse($googlePoolList as $kp)
                                                        <div class="admin-map-key-row" style="border:1px solid #e2e8f0; border-radius:8px; padding:10px 12px; background:{{ $kp['is_active'] ? '#ffffff' : '#f8fafc' }}; display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap;">
                                                            <div style="min-width:0;">
                                                                <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                                                    <strong style="font-size:12px; color:#0f172a;">{{ $kp['label'] }}</strong>
                                                                    <code style="font-size:11px; color:#475569;">{{ $kp['masked'] }}</code>
                                                                    <span class="admin-badge {{ $kp['is_active'] ? 'badge-success' : 'badge-secondary' }}" style="font-size:10px;">{{ $kp['is_active'] ? 'Active' : 'Paused' }}</span>
                                                                    @if(! empty($kp['in_cooldown']))
                                                                        <span class="admin-badge badge-danger" style="font-size:10px;">Cooldown</span>
                                                                    @endif
                                                                </div>
                                                                <div style="font-size:10.5px; color:#64748b; margin-top:3px;">
                                                                    Uses: <strong>{{ (int) $kp['usage_count'] }}</strong> · Errors: <strong>{{ (int) $kp['error_count'] }}</strong>
                                                                    @if(! empty($kp['last_error']))
                                                                        · <span style="color:#dc2626;">{{ \Illuminate\Support\Str::limit($kp['last_error'], 45) }}</span>
                                                                    @endif
                                                                </div>
                                                            </div>
                                                            <div style="display:flex; gap:5px; align-items:center;">
                                                                @if(! empty($kp['in_cooldown']))
                                                                    <button type="button" class="btn btn-xs btn-outline" onclick="resetAdminMapKeyCooldown('google', '{{ $kp['id'] }}')">Clear Cooldown</button>
                                                                @endif
                                                                <button type="button" class="btn btn-xs btn-outline" onclick="toggleAdminMapKey('google', '{{ $kp['id'] }}')">{{ $kp['is_active'] ? 'Pause' : 'Activate' }}</button>
                                                                <button type="button" class="btn btn-xs btn-outline" style="color:#dc2626; border-color:#fecaca;" onclick="deleteAdminMapKey('google', '{{ $kp['id'] }}')">Remove</button>
                                                            </div>
                                                        </div>
                                                    @empty
                                                        <div style="padding:12px; border:1px dashed #cbd5e1; border-radius:8px; text-align:center; font-size:12px; color:#64748b;">No Google Maps keys added yet.</div>
                                                    @endforelse
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Map API Call & Cache Analytics Log Card -->
                                <div class="card" id="admin-map-logs-card">
                                    <div class="card-header" style="flex-wrap:wrap; gap:10px;">
                                        <div>
                                            <h3 class="card-title" style="display:flex; align-items:center; gap:8px;">
                                                <span class="material-symbols-outlined" style="color:#0284c7; font-size:20px;">analytics</span>
                                                <span>Map API Call Log &amp; Cache Cost Savings</span>
                                            </h3>
                                            <p class="card-subtitle">Every external Map API request and DB cache hit is logged here so admins can monitor API spend, latency, fallbacks, and cache hit efficiency.</p>
                                        </div>
                                        <div style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
                                            <span class="admin-badge badge-info" id="map-log-stat-total">Lookups: {{ $mStats['total'] }}</span>
                                            <span class="admin-badge badge-success" id="map-log-stat-cache">Cache Hits: {{ $mStats['cache_hits'] }} ({{ $mStats['cache_hit_rate'] }}%)</span>
                                            <span class="admin-badge badge-warning" id="map-log-stat-billable">External API Calls: {{ $mStats['billable_calls'] }}</span>
                                            <span class="admin-badge badge-danger" id="map-log-stat-failed">Failed: {{ $mStats['failed'] }}</span>
                                            <span class="admin-badge badge-secondary" id="map-log-stat-latency">Avg Latency: {{ $mStats['avg_latency_ms'] }} ms</span>
                                        </div>
                                    </div>
                                    <div style="padding:12px 20px; border-bottom:1px solid #e2e8f0; background:#f8fafc; display:flex; gap:8px; flex-wrap:wrap; align-items:center; justify-content:space-between;">
                                        <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                                            <select id="admin-map-log-provider-filter" class="form-control" style="height:32px; font-size:12px; width:145px;" onchange="loadAdminMapLogs(1)">
                                                <option value="all">All Providers</option>
                                                <option value="db_cache">DB Cache Only</option>
                                                <option value="mapbox">Mapbox</option>
                                                <option value="osm">OpenStreetMap</option>
                                                <option value="google">Google Maps</option>
                                            </select>
                                            <select id="admin-map-log-operation-filter" class="form-control" style="height:32px; font-size:12px; width:135px;" onchange="loadAdminMapLogs(1)">
                                                <option value="all">All Operations</option>
                                                <option value="route">Route KM</option>
                                                <option value="search">Search</option>
                                                <option value="geocode">Geocode</option>
                                                <option value="reverse">Reverse GPS</option>
                                            </select>
                                            <select id="admin-map-log-status-filter" class="form-control" style="height:32px; font-size:12px; width:140px;" onchange="loadAdminMapLogs(1)">
                                                <option value="all">All Statuses</option>
                                                <option value="cache_hit">Cache Hits</option>
                                                <option value="success">API Success</option>
                                                <option value="failed">API Failed</option>
                                                <option value="empty">Empty Result</option>
                                            </select>
                                            <input type="text" id="admin-map-log-search" class="form-control" placeholder="Search city, route, endpoint..." style="height:32px; font-size:12px; min-width:190px;" onkeydown="if(event.key==='Enter'){event.preventDefault();loadAdminMapLogs(1);}">
                                            <button type="button" class="btn btn-xs btn-outline" onclick="loadAdminMapLogs(1)">Filter</button>
                                        </div>
                                        <div style="display:flex; gap:8px; align-items:center;">
                                            <button type="button" class="btn btn-xs btn-outline" onclick="loadAdminMapLogs(1)">
                                                <span class="material-symbols-outlined" style="font-size:14px;">refresh</span>
                                                <span>Refresh</span>
                                            </button>
                                            <button type="button" class="btn btn-xs btn-outline" style="color:#b91c1c; border-color:#fecaca;" onclick="clearAdminMapLogs()">
                                                <span class="material-symbols-outlined" style="font-size:14px;">delete_sweep</span>
                                                <span>Clear Logs</span>
                                            </button>
                                        </div>
                                    </div>
                                    <div class="table-responsive" style="max-height:380px; overflow-y:auto;">
                                        <table class="admin-table" id="admin-map-logs-table">
                                            <thead>
                                                <tr>
                                                    <th>Timestamp</th>
                                                    <th>Provider / Engine</th>
                                                    <th>Operation</th>
                                                    <th>Query / Route</th>
                                                    <th>Result / Cost</th>
                                                    <th>Distance / Time</th>
                                                    <th>Latency</th>
                                                </tr>
                                            </thead>
                                            <tbody id="admin-map-logs-tbody">
                                                @forelse(($adminMapLogs ?? collect()) as $mlog)
                                                    @php
                                                        $mBadgeClass = $mlog->cache_hit
                                                            ? 'badge-success'
                                                            : ($mlog->status === 'success' ? 'badge-info' : ($mlog->status === 'failed' ? 'badge-danger' : 'badge-warning'));
                                                        $mBadgeLabel = $mlog->cache_hit
                                                            ? '⚡ DB Cache Hit (₹0)'
                                                            : ($mlog->status === 'success' ? '🌐 API Call' : ($mlog->status === 'failed' ? '✕ Failed' : ucfirst((string) $mlog->status)));
                                                    @endphp
                                                    <tr>
                                                        <td style="font-size:11.5px; color:#475569; white-space:nowrap;">{{ $mlog->created_at?->format('d M Y, h:i:s A') }}</td>
                                                        <td style="font-size:11.5px;">
                                                            <strong style="color:#0f172a;">{{ strtoupper((string) $mlog->provider) }}</strong>
                                                            @if($mlog->engine)
                                                                <div style="font-size:10px; color:#64748b;"><code>{{ $mlog->engine }}</code></div>
                                                            @endif
                                                            @if(! empty($mlog->meta['key_label']))
                                                                <div style="font-size:10px; color:#0284c7;">Key: {{ $mlog->meta['key_label'] }}</div>
                                                            @endif
                                                        </td>
                                                        <td><span class="admin-badge badge-secondary" style="font-size:10px;">{{ $mlog->operation }}</span></td>
                                                        <td style="font-size:11.5px; max-width:260px;">
                                                            <div style="font-weight:600; color:#1e293b; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="{{ $mlog->query_summary }}">{{ $mlog->query_summary ?: '—' }}</div>
                                                            @if($mlog->error_message)
                                                                <div style="font-size:10.5px; color:#dc2626;">{{ \Illuminate\Support\Str::limit($mlog->error_message, 80) }}</div>
                                                            @elseif($mlog->endpoint)
                                                                <div style="font-size:10px; color:#64748b; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">{{ $mlog->endpoint }}</div>
                                                            @endif
                                                        </td>
                                                        <td><span class="admin-badge {{ $mBadgeClass }}" style="font-size:10px;">{{ $mBadgeLabel }}</span></td>
                                                        <td style="font-size:11.5px; color:#334155;">
                                                            @if($mlog->distance_km)
                                                                <strong>{{ $mlog->distance_km }} km</strong>
                                                                @if($mlog->duration_min)
                                                                    <span style="color:#64748b;">({{ $mlog->duration_min }} min)</span>
                                                                @endif
                                                            @else
                                                                —
                                                            @endif
                                                        </td>
                                                        <td style="font-size:11.5px; color:#475569; white-space:nowrap;">
                                                            {{ $mlog->latency_ms !== null ? $mlog->latency_ms . ' ms' : ($mlog->cache_hit ? '0 ms' : '—') }}
                                                        </td>
                                                    </tr>
                                                @empty
                                                    <tr>
                                                        <td colspan="7" style="text-align:center; padding:24px; color:#64748b; font-size:12.5px;">No map API lookups or cache hits logged yet.</td>
                                                    </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    <div id="admin-map-logs-pagination" style="padding:8px 20px; border-top:1px solid #e2e8f0; display:flex; justify-content:space-between; align-items:center; font-size:11.5px; color:#64748b;">
                                        <span>Showing latest entries</span>
                                    </div>
                                </div>
                            </div>
