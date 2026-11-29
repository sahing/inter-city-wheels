// ==========================================
// Intercity Wheels - Interactive Platform Engine
// ==========================================

// ------------------------------------------------------------------
// CSRF protection for every state-changing request.
//
// Laravel now enforces CSRF on /api/* and the auth endpoints (see
// bootstrap/app.php). Rather than threading a token through ~70 fetch() calls,
// wrap fetch once: unsafe methods get the token from the <meta> tag that
// layouts/app.blade.php renders into every page.
// ------------------------------------------------------------------
(function installCsrfFetchWrapper() {
  if (typeof window.fetch !== 'function') return;

  const originalFetch = window.fetch.bind(window);
  const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

  function csrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : null;
  }

  window.syncCsrfToken = function (token) {
    if (!token) return;
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) meta.setAttribute('content', token);
    document.querySelectorAll('input[name="_token"]').forEach(el => {
      el.value = token;
    });
  };

  let pendingCsrfRefresh = null;
  window.refreshCsrfToken = async function () {
    if (pendingCsrfRefresh) return pendingCsrfRefresh;
    pendingCsrfRefresh = (async () => {
      try {
        const res = await originalFetch('/api/csrf-token', {
          method: 'GET',
          credentials: 'same-origin',
          headers: { 'Accept': 'application/json', 'Cache-Control': 'no-store' },
        });
        if (!res.ok) return csrfToken();
        const data = await res.json();
        if (data && data.csrf_token) {
          window.syncCsrfToken(data.csrf_token);
          return data.csrf_token;
        }
      } catch (_) {
        // Ignore network errors and keep current token
      } finally {
        pendingCsrfRefresh = null;
      }
      return csrfToken();
    })();
    return pendingCsrfRefresh;
  };

  // Sync CSRF token if restored from bfcache or returning from another tab
  if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
    let lastFocusSync = 0;
    window.addEventListener('pageshow', (e) => {
      if (e && e.persisted) {
        window.refreshCsrfToken();
      }
    });
    window.addEventListener('focus', () => {
      const now = Date.now();
      if (now - lastFocusSync > 15000) {
        lastFocusSync = now;
        window.refreshCsrfToken();
      }
    });
  }

  function isSameOriginRequest(input) {
    const rawUrl = typeof input === 'string'
      ? input
      : (input instanceof URL
        ? input.href
        : (input && typeof input.url === 'string' ? input.url : ''));

    if (!rawUrl) return false;

    try {
      const resolved = new URL(rawUrl, window.location.origin);
      return resolved.origin === window.location.origin;
    } catch (_) {
      return false;
    }
  }

  window.fetch = async function (input, init) {
    const method = String(
      (init && init.method) || (typeof input === 'object' && input && input.method) || 'GET'
    ).toUpperCase();

    // Only attach Laravel CSRF headers on same-origin unsafe requests; sending
    // them to external origins (e.g. Firebase/Google APIs) leaks the token and
    // triggers CORS preflight 403 rejections.
    if (SAFE_METHODS.includes(method) || !isSameOriginRequest(input)) {
      return originalFetch(input, init);
    }

    const token = csrfToken();
    const options = Object.assign({}, init || {});
    if (!options.credentials) {
      options.credentials = 'same-origin';
    }
    const headers = new Headers(
      options.headers || (typeof input === 'object' && input ? input.headers : undefined)
    );

    if (token) {
      headers.set('X-CSRF-TOKEN', token);
    }
    if (!headers.has('X-Requested-With')) headers.set('X-Requested-With', 'XMLHttpRequest');

    options.headers = headers;

    const response = await originalFetch(input, options);
    if (response.status === 419 && !options._csrfRetried && !(input instanceof Request)) {
      const freshToken = await window.refreshCsrfToken();
      if (freshToken) {
        const retryHeaders = new Headers(options.headers);
        retryHeaders.set('X-CSRF-TOKEN', freshToken);
        const retryOptions = Object.assign({}, options, {
          headers: retryHeaders,
          _csrfRetried: true,
        });
        return originalFetch(input, retryOptions);
      }
    }

    return response;
  };
})();

function escapeHtml(val) {
  return String(val ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

// Pre-defined Cities & Route Matrix (mutable — synced from DB at runtime)
let CITY_DATABASE = {
  "pune": { name: "Pune", state: "Maharashtra", lat: 18.5204, lng: 73.8567 },
  "goa": { name: "Goa (Panjim)", state: "Goa", lat: 15.4909, lng: 73.8278 },
  "mumbai": { name: "Mumbai", state: "Maharashtra", lat: 19.0760, lng: 72.8777 },
  "bengaluru": { name: "Bengaluru", state: "Karnataka", lat: 12.9716, lng: 77.5946 },
  "hyderabad": { name: "Hyderabad", state: "Telangana", lat: 17.3850, lng: 78.4867 },
  "delhi": { name: "New Delhi", state: "Delhi NCR", lat: 28.6139, lng: 77.2090 },
  "jaipur": { name: "Jaipur", state: "Rajasthan", lat: 26.9124, lng: 75.7873 },
  "chennai": { name: "Chennai", state: "Tamil Nadu", lat: 13.0827, lng: 80.2707 },
  "baharampur": { name: "Baharampur", state: "West Bengal (Murshidabad)", lat: 24.0988, lng: 88.2514 },
  "berhampore": { name: "Berhampore", state: "West Bengal (Murshidabad)", lat: 24.0988, lng: 88.2514 },
  "digha": { name: "Digha", state: "West Bengal (Purba Medinipur)", lat: 21.6266, lng: 87.5074 },
  "newdigha": { name: "New Digha", state: "West Bengal (Purba Medinipur)", lat: 21.6200, lng: 87.5000 },
  "olddigha": { name: "Old Digha", state: "West Bengal (Purba Medinipur)", lat: 21.6300, lng: 87.5150 },
  "mandarmani": { name: "Mandarmani", state: "West Bengal (Purba Medinipur)", lat: 21.6667, lng: 87.7000 },
  "tajpur": { name: "Tajpur", state: "West Bengal (Purba Medinipur)", lat: 21.6500, lng: 87.6500 },
  "shankarpur": { name: "Shankarpur", state: "West Bengal (Purba Medinipur)", lat: 21.6360, lng: 87.5700 },
  "contai": { name: "Contai (Kanthi)", state: "West Bengal (Purba Medinipur)", lat: 21.7780, lng: 87.7510 },
  "haldia": { name: "Haldia", state: "West Bengal (Purba Medinipur)", lat: 22.0667, lng: 88.0667 },
  "kharagpur": { name: "Kharagpur", state: "West Bengal (Paschim Medinipur)", lat: 22.3460, lng: 87.2320 },
  "midnapore": { name: "Midnapore", state: "West Bengal (Paschim Medinipur)", lat: 22.4257, lng: 87.3199 },
  "murshidabad": { name: "Murshidabad", state: "West Bengal (Heritage City)", lat: 24.1750, lng: 88.2800 },
  "jangipur": { name: "Jangipur", state: "West Bengal (Murshidabad)", lat: 24.4686, lng: 88.0700 },
  "farakka": { name: "Farakka", state: "West Bengal (Murshidabad)", lat: 24.8167, lng: 87.9000 },
  "kandi": { name: "Kandi", state: "West Bengal (Murshidabad)", lat: 23.9556, lng: 88.0378 },
  "kolkata": { name: "Kolkata", state: "West Bengal", lat: 22.5726, lng: 88.3639 },
  "mayapur": { name: "Mayapur", state: "West Bengal (Nadia)", lat: 23.4232, lng: 88.3900 },
  "krishnanagar": { name: "Krishnanagar", state: "West Bengal (Nadia)", lat: 23.4000, lng: 88.5000 },
  "siliguri": { name: "Siliguri", state: "West Bengal", lat: 26.7271, lng: 88.3953 },
  "darjeeling": { name: "Darjeeling", state: "West Bengal (Queen of Hills)", lat: 27.0410, lng: 88.2663 },
  "durgapur": { name: "Durgapur", state: "West Bengal", lat: 23.5204, lng: 87.3119 },
  "asansol": { name: "Asansol", state: "West Bengal", lat: 23.6889, lng: 86.9661 },
  "bardhaman": { name: "Bardhaman (Burdwan)", state: "West Bengal", lat: 23.2324, lng: 87.8615 },
  "bolpur": { name: "Bolpur (Santiniketan)", state: "West Bengal (Birbhum)", lat: 23.6700, lng: 87.7200 },
  "tarapith": { name: "Tarapith", state: "West Bengal (Birbhum)", lat: 24.1167, lng: 87.8000 },
  "bakkhali": { name: "Bakkhali", state: "West Bengal (South 24 Parganas)", lat: 21.5630, lng: 88.2580 },
  "malda": { name: "Malda", state: "West Bengal", lat: 25.0108, lng: 88.1411 },
  "puri": { name: "Puri", state: "Odisha", lat: 19.8135, lng: 85.8312 },
  "bhubaneswar": { name: "Bhubaneswar", state: "Odisha", lat: 20.2961, lng: 85.8245 }
};

// Route Distances (km) and base highway times (mutable — synced from DB at runtime)
let ROUTE_MATRIX = {
  "berhampore-digha": { dist: 345, time: "7h 30m", toll: 320 },
  "digha-berhampore": { dist: 345, time: "7h 30m", toll: 320 },
  "baharampur-digha": { dist: 345, time: "7h 30m", toll: 320 },
  "digha-baharampur": { dist: 345, time: "7h 30m", toll: 320 },
  "kolkata-digha": { dist: 185, time: "4h 15m", toll: 180 },
  "digha-kolkata": { dist: 185, time: "4h 15m", toll: 180 },
  "kolkata-mayapur": { dist: 132, time: "3h 30m", toll: 120 },
  "mayapur-kolkata": { dist: 132, time: "3h 30m", toll: 120 },
  "pune-goa": { dist: 450, time: "9h 15m", toll: 480 },
  "goa-pune": { dist: 450, time: "9h 15m", toll: 480 },
  "mumbai-pune": { dist: 152, time: "2h 45m", toll: 320 },
  "pune-mumbai": { dist: 152, time: "2h 45m", toll: 320 },
  "mumbai-goa": { dist: 590, time: "11h 20m", toll: 650 },
  "goa-mumbai": { dist: 590, time: "11h 20m", toll: 650 },
  "bengaluru-hyderabad": { dist: 570, time: "9h 00m", toll: 620 },
  "hyderabad-bengaluru": { dist: 570, time: "9h 00m", toll: 620 },
  "bengaluru-chennai": { dist: 346, time: "6h 15m", toll: 390 },
  "chennai-bengaluru": { dist: 346, time: "6h 15m", toll: 390 },
  "delhi-jaipur": { dist: 280, time: "4h 45m", toll: 340 },
  "jaipur-delhi": { dist: 280, time: "4h 45m", toll: 340 },
  "baharampur-kolkata": { dist: 205, time: "5h 15m", toll: 180 },
  "kolkata-baharampur": { dist: 205, time: "5h 15m", toll: 180 },
  "berhampore-kolkata": { dist: 205, time: "5h 15m", toll: 180 },
  "kolkata-berhampore": { dist: 205, time: "5h 15m", toll: 180 },
  "murshidabad-kolkata": { dist: 218, time: "5h 30m", toll: 180 },
  "kolkata-murshidabad": { dist: 218, time: "5h 30m", toll: 180 },
  "baharampur-farakka": { dist: 102, time: "2h 30m", toll: 90 },
  "farakka-baharampur": { dist: 102, time: "2h 30m", toll: 90 },
  "baharampur-jangipur": { dist: 65, time: "1h 35m", toll: 50 },
  "jangipur-baharampur": { dist: 65, time: "1h 35m", toll: 50 },
  "baharampur-kandi": { dist: 32, time: "55m", toll: 0 },
  "kandi-baharampur": { dist: 32, time: "55m", toll: 0 }
};

// Global App State
const state = {
  activeTab: (window.CURRENT_USER && window.CURRENT_USER.role === 'admin') ? 'admin' : ((window.CURRENT_USER && window.CURRENT_USER.role === 'driver') ? 'bidding' : 'schedules'),

  // Cabs Booking State
  cab: {
    tripType: 'oneway', // oneway, roundtrip, airport
    fromCity: '',
    toCity: '',
    distance: 0,
    travelTime: '',
    selectedFleet: 'suv', // sedan, prime, suv, luxury
    includeTolls: true,
    petFriendly: false,
    nightAllowance: false,
    luggageCarrier: false,
    actualDistanceKm: null,
    selectedPriceFields: [],
    appliedCoupon: null,
    disableAutoCoupon: false,
    discountAmount: 0,
    locationRequestId: 0,
    locationRequestToken: '',
    routeLocked: false,
    lockedRoute: null
  },

  // Schedules / Berth Selection State (From screen.png & code.html)
  schedules: {
    route: 'Pune → Goa',
    operator: 'INTERCITY EXPRESS #8092',
    busType: 'Volvo Multi-Axle AC Sleeper',
    activeDeck: 'lower',
    selectedSeats: [
      { id: 'L4', price: 850, type: 'lower', window: true },
      { id: 'L5', price: 850, type: 'lower', window: false }
    ],
    boardingPoint: 'Swargate Bus Terminal, Bay 4 (09:30 PM)',
    droppingPoint: 'Panjim KTC Bus Stand, Platform 1 (06:45 AM)',
    passengers: [
      { name: 'Rahul Sharma', age: 29, gender: 'male', berth: 'L4' },
      { name: 'Sneha Verma', age: 27, gender: 'female', berth: 'L5' }
    ]
  },

  // Driver Bidding State (live auctions from /api/driver/auctions)
  bidding: {
    availableTrips: [],
    recentAllotted: [],
    filter: 'all',
    search: '',
    viewMode: (typeof window !== 'undefined' && window.innerWidth < 768) ? 'cards' : 'table',
    expandedId: null,
    activeSheetAuctionId: null,
    canBid: true,
    isAdminViewer: false
  },

  // Dynamic Form Builder & Workflow Config (gemini.md requirements)
  admin: {
    activePricingBookingType: 'oneway',
    customFields: [
      { id: 'f_flight_num', label: 'Flight Number (For Airport Pickup)', type: 'text', condition: 'Airport Trips Only', required: false },
      { id: 'f_pet_info', label: 'Pet Breed & Weight', type: 'text', condition: 'Pet-friendly Selected', required: false },
      { id: 'f_gstin', label: 'Company GSTIN for Tax Invoice', type: 'text', condition: 'Optional Corporate', required: false }
    ],
    workflowStages: [
      { id: 'stg-1', name: 'Trip Requested', desc: 'User submits route & requirements' },
      { id: 'stg-2', name: 'Driver Auction & Bidding', desc: 'Registered drivers submit live counter bids' },
      { id: 'stg-3', name: 'Bid Accepted & Escrow Locked', desc: 'Fare locked, ride confirmation emitted' },
      { id: 'stg-4', name: 'OTP Start Validation', desc: 'Driver enters 4-digit customer ride OTP' },
      { id: 'stg-5', name: 'Trip Completed & Payout', desc: 'Tolls reconciled & wallet credited' }
    ],
    pricingRules: {
      sedanPerKm: 12.5,
      suvPerKm: 18.0,
      luxuryPerKm: 28.0,
      petCharge: Number(window.PLATFORM_SETTINGS?.addon_pet_friendly_rate ?? 350),
      nightCharge: Number(window.PLATFORM_SETTINGS?.addon_night_allowance_rate ?? 400),
      luggageCharge: Number(window.PLATFORM_SETTINGS?.addon_luggage_carrier_rate ?? 200)
    }
  },

  // Bookings list
  bookings: [
    {
      id: 'ICW-90412',
      type: 'Bus Berth',
      route: 'Pune → Goa',
      date: 'Tonight, 09:30 PM',
      operator: 'Intercity Express #8092',
      berths: ['L4', 'L5'],
      passengers: ['Rahul Sharma (29/M)', 'Sneha Verma (27/F)'],
      amount: 1700,
      status: 'Confirmed',
      otp: '8492'
    }
  ]
};

// Fleet specs & rates (seeded from defaults, hydrated from CarType DB records)
const DEFAULT_FLEET_TYPES = {
  hatchback: {
    category: 'hatchback',
    name: 'Hatchback Economy',
    models: 'WagonR, Tata Tiago',
    seats: '4 Seats',
    luggage: '2 Bags',
    ratePerKm: 11.0,
    badge: 'Budget Value',
    extraKm: 11,
    image: 'https://images.unsplash.com/photo-1541899481282-d53bffe3c35d?auto=format&fit=crop&w=640&q=80'
  },
  sedan: {
    category: 'sedan',
    name: 'Comfort Sedan',
    models: 'Maruti Dzire, Toyota Etios, Amaze',
    seats: '4 Seats',
    luggage: '3 Bags',
    ratePerKm: 13.0,
    badge: 'Most Popular',
    extraKm: 13,
    image: 'https://images.unsplash.com/photo-1550355291-bbee04a92027?auto=format&fit=crop&w=640&q=80'
  },
  prime: {
    category: 'prime',
    name: 'Prime Executive',
    models: 'Honda City, Hyundai Verna, Ciaz',
    seats: '4 Seats',
    luggage: '3 Bags',
    ratePerKm: 15.0,
    badge: 'Executive Comfort',
    extraKm: 15,
    image: 'https://images.unsplash.com/photo-1590362891988-f77804702088?auto=format&fit=crop&w=640&q=80'
  },
  suv: {
    category: 'suv',
    name: 'Family SUV',
    models: 'Maruti Ertiga, Mahindra Marazzo',
    seats: '6 Seats',
    luggage: '4 Bags',
    ratePerKm: 17.5,
    badge: 'Family Favorite',
    extraKm: 17,
    image: 'https://images.unsplash.com/photo-1533473359331-0135ef1b58bf?auto=format&fit=crop&w=640&q=80'
  },
  innova: {
    category: 'innova',
    name: 'Innova Crysta Premium',
    models: 'Toyota Innova Crysta (Dual AC)',
    seats: '7 Seats',
    luggage: '5 Bags',
    ratePerKm: 21.0,
    badge: 'Highway Champion',
    extraKm: 21,
    image: 'https://images.unsplash.com/photo-1503376780353-7e6692767b70?auto=format&fit=crop&w=640&q=80'
  },
  tempo: {
    category: 'tempo',
    name: 'Tempo Traveller',
    models: 'Force Urbania 12-17 Pushback',
    seats: '12-17 Seats',
    luggage: '10 Bags',
    ratePerKm: 26.0,
    badge: 'Group Travel',
    extraKm: 26,
    image: 'https://images.unsplash.com/photo-1544620347-c4fd4a3d5957?auto=format&fit=crop&w=640&q=80'
  },
  luxury: {
    category: 'luxury',
    name: 'Luxury Business Fleet',
    models: 'Toyota Camry, Mercedes E-Class',
    seats: '4 Seats',
    luggage: '3 Bags',
    ratePerKm: 38.0,
    badge: 'VIP Experience',
    extraKm: 38,
    image: 'https://images.unsplash.com/photo-1563720223185-11003d516935?auto=format&fit=crop&w=640&q=80'
  }
};
let FLEET_TYPES = { ...DEFAULT_FLEET_TYPES };

let mapInstance = null;
let mapRouteLine = null;
let mapMarkers = [];

// ==========================================
// Initialization
// ==========================================
document.addEventListener('DOMContentLoaded', () => {
  // Seed locations from server-rendered window variable
  if (window.INITIAL_SERVICE_LOCATIONS && Array.isArray(window.INITIAL_SERVICE_LOCATIONS)) {
    window.syncAllLocationDropdowns(window.INITIAL_SERVICE_LOCATIONS);
  }

  // Seed booking-type bulk rates and dynamic fields from server-rendered window variables
  if (Array.isArray(window.INITIAL_BOOKING_TYPE_RATES)) {
    window.BOOKING_TYPE_RATES = window.INITIAL_BOOKING_TYPE_RATES;
  } else {
    window.BOOKING_TYPE_RATES = [];
  }

  if (Array.isArray(window.INITIAL_DYNAMIC_FIELDS)) {
    state.admin.customFields = window.INITIAL_DYNAMIC_FIELDS.map(f => ({
      id: `db_${f.id}`,
      dbId: f.id,
      fieldKey: f.field_key,
      label: f.label,
      type: f.field_type || 'text',
      applies: f.applies_to || 'all',
      condition: f.conditional_logic || 'All Bookings',
      required: Boolean(f.is_required),
      isActive: f.is_active !== false && f.is_active !== 0,
      isPriceField: Boolean(f.is_price_field),
      priceAmount: f.price_amount != null ? Number(f.price_amount) : 0,
      priceMode: f.price_mode || 'flat',
      chargeBehavior: f.charge_behavior || 'auto',
      bookingTypeScope: f.booking_type_scope || 'all',
      routeTypeScope: f.route_type_scope || 'all',
      routeFareId: f.route_fare_id ? Number(f.route_fare_id) : null,
      routeFare: f.route_fare || null
    }));
  }

  // Seed car types from server-rendered window variable
  if (window.INITIAL_CAR_TYPES && Array.isArray(window.INITIAL_CAR_TYPES)) {
    window.syncAllCarTypes(window.INITIAL_CAR_TYPES);
  }

  // Merge server-side route fares into ROUTE_MATRIX
  if (window.INITIAL_CAB_ROUTES && Array.isArray(window.INITIAL_CAB_ROUTES)) {
    window.INITIAL_CAB_ROUTES.forEach(r => {
      if (!r.from_city || !r.to_city) return;
      const fKey = r.from_city.toLowerCase().replace(/[^a-z0-9]/g, '');
      const tKey = r.to_city.toLowerCase().replace(/[^a-z0-9]/g, '');
      const entry = {
        dist: parseFloat(r.distance_km) || 0,
        time: r.estimated_time || '',
        toll: parseFloat(r.base_toll) || 0
      };
      ROUTE_MATRIX[`${fKey}-${tKey}`] = entry;
      ROUTE_MATRIX[`${tKey}-${fKey}`] = entry;
    });
  }

  initAuth();
  initNavigation();
  const hasPendingDraft = typeof window.hasPendingPaymentDraft === 'function' && window.hasPendingPaymentDraft();
  initCabsModule({ skipInitialCityReset: hasPendingDraft });
  if (!hasPendingDraft && typeof applySearchQueryFromUrl === 'function') applySearchQueryFromUrl();
  if (typeof window.restorePendingPaymentDraft === 'function') window.restorePendingPaymentDraft();
  initSchedulesModule();
  initBiddingModule();
  initAdminModule();
  initMap();
  updateTotalCabFare();
  if (typeof updateDynamicFieldsVisibility === 'function') updateDynamicFieldsVisibility();
  startBiddingCountdown();

  // Background refresh: keep dropdowns up-to-date with any admin changes
  fetch('/api/locations')
    .then(r => r.json())
    .then(data => {
      const list = Array.isArray(data) ? data : (data && data.locations ? data.locations : null);
      if (list && Array.isArray(list)) {
        window.syncAllLocationDropdowns(list);
      }
    })
    .catch(() => { }); // silent — offline / server error is not critical
});

// ==========================================
// Navigation & Shell Controls
// ==========================================
function initNavigation() {
  const navTabs = document.querySelectorAll('.nav-tab-btn, .mobile-dock-btn');
  navTabs.forEach(tab => {
    tab.addEventListener('click', (e) => {
      const target = tab.dataset.target;
      switchTab(target);
    });
  });

  // Automatically adapt Leaflet maps on viewport resize / rotation
  window.addEventListener('resize', () => {
    if (mapInstance) {
      mapInstance.invalidateSize();
    }
  });
}

function switchTab(tabId, options = {}) {
  // Role-based navigation guard & Feature Flag guard
  const userRole = window.CURRENT_USER?.role;
  const isSchedulesEnabled = window.PLATFORM_SETTINGS?.enable_schedules_and_berths == '1' || window.PLATFORM_SETTINGS?.enable_schedules_and_berths === true;

  if (tabId === 'schedules' && !isSchedulesEnabled && userRole !== 'admin') {
    tabId = 'cabs';
    if (typeof showToast === 'function') {
      showToast('Schedules & Berths option is currently disabled.', 'info');
    }
  }

  if (userRole === 'customer') {
    const customerTabs = isSchedulesEnabled ? ['cabs', 'schedules', 'my-bookings', 'customer-profile'] : ['cabs', 'my-bookings', 'customer-profile'];
    if (!customerTabs.includes(tabId)) {
      tabId = 'cabs';
    }
  } else if (userRole === 'driver') {
    const driverTabs = ['bidding', 'driver-trips', 'driver-wallet', 'driver-profile'];
    if (!driverTabs.includes(tabId)) {
      tabId = 'driver-trips';
    }
  } else if (!userRole) {
    const guestTabs = isSchedulesEnabled ? ['cabs', 'schedules', 'my-bookings'] : ['cabs', 'my-bookings'];
    if (!guestTabs.includes(tabId)) {
      tabId = 'cabs';
    }
  }

  state.activeTab = tabId;

  // Full-width desktop admin & driver panel layout toggle
  const isDriverTab = ['bidding', 'driver-trips', 'driver-wallet', 'driver-profile'].includes(tabId);
  document.body.classList.toggle('admin-active-view', tabId === 'admin');
  document.body.classList.toggle('driver-active-view', isDriverTab);

  // Update header buttons
  document.querySelectorAll('.nav-tab-btn').forEach(btn => {
    btn.classList.toggle('active', btn.dataset.target === tabId);
  });

  // Update mobile bottom dock
  document.querySelectorAll('.mobile-dock-btn').forEach(btn => {
    btn.classList.toggle('active', btn.dataset.target === tabId);
  });

  // Synchronize driver console sub-navigation bar buttons
  document.querySelectorAll('.driver-subnav-btn').forEach(btn => {
    const isMatched = (btn.getAttribute('onclick') || '').includes(`'${tabId}'`);
    btn.classList.toggle('active', isMatched);
  });

  // Show active tab pane
  document.querySelectorAll('.tab-pane').forEach(pane => {
    pane.classList.toggle('active', pane.id === `tab-${tabId}`);
  });

  // Re-size map if cab tab is shown
  if (tabId === 'cabs' && mapInstance) {
    setTimeout(() => {
      mapInstance.invalidateSize();
    }, 200);
  }

  // Refresh live auctions or assigned trips whenever the user switches tabs
  if (tabId === 'bidding' && typeof renderBiddingList === 'function') {
    renderBiddingList();
  } else if (tabId === 'my-bookings' && typeof window.refreshMyBookingsList === 'function') {
    window.refreshMyBookingsList();
  } else if (tabId === 'customer-profile' && typeof window.loadCustomerProfile === 'function') {
    window.loadCustomerProfile();
  } else if (tabId === 'driver-trips') {
    const tripsHowto = document.getElementById('driver-trips-howto-disclosure');
    if (tripsHowto && typeof window !== 'undefined' && !tripsHowto.dataset.userToggled) {
      tripsHowto.open = window.innerWidth >= 768;
    }
    if (typeof window !== 'undefined' && window.innerWidth < 768 && typeof window.setDriverTripView === 'function' && !window._driverTripViewExplicit) {
      window.setDriverTripView('cards');
    }
    if (typeof window.refreshDriverTripsList === 'function') {
      window.refreshDriverTripsList();
    }
  } else if (tabId === 'driver-wallet' && typeof window.refreshDriverPaymentHistory === 'function') {
    window.refreshDriverPaymentHistory();
  }

  if (!options?.skipScrollTop) {
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }
}
window.switchTab = switchTab;

// ==========================================
// 1. Cabs Module Logic & OpenStreetMap
// ==========================================
function initCabsModule(options = {}) {
  const fromSelect = document.getElementById('cab-from-city');
  const toSelect = document.getElementById('cab-to-city');
  const swapBtn = document.getElementById('cab-swap-cities-btn');
  const pickupAddr = document.getElementById('cab-pickup-address');
  const dropAddr = document.getElementById('cab-drop-address');

  if (fromSelect && toSelect) {
    fromSelect.addEventListener('change', handleCityChange);
    toSelect.addEventListener('change', handleCityChange);
  }
  if (pickupAddr) {
    pickupAddr.addEventListener('input', () => { delete pickupAddr.dataset.autoSynced; });
  }
  if (dropAddr) {
    dropAddr.addEventListener('input', () => { delete dropAddr.dataset.autoSynced; });
  }

  // Changing passenger details (name, phone number, email, pickup/drop landmarks) must keep any active login draft current without touching locked route or fare
  ['cab-rider-name', 'cab-rider-phone', 'cab-rider-email', 'cab-rider-passengers', 'cab-pickup-address', 'cab-drop-address', 'cab-special-instructions'].forEach(fieldId => {
    const fieldEl = document.getElementById(fieldId);
    if (!fieldEl || fieldEl.dataset.draftBound === '1') return;
    fieldEl.dataset.draftBound = '1';
    const syncDraftIfPending = () => {
      try {
        if (sessionStorage.getItem(PENDING_PAYMENT_DRAFT_KEY) && typeof window.saveCheckoutDraftBeforeAuthIfActive === 'function') {
          window.saveCheckoutDraftBeforeAuthIfActive();
        }
      } catch (_) { }
    };
    fieldEl.addEventListener('input', syncDraftIfPending);
    fieldEl.addEventListener('change', syncDraftIfPending);
  });

  if (swapBtn) {
    swapBtn.addEventListener('click', () => {
      const tmp = fromSelect.value;
      fromSelect.value = toSelect.value;
      toSelect.value = tmp;

      if (pickupAddr && dropAddr) {
        const tmpAddr = pickupAddr.value;
        pickupAddr.value = dropAddr.value;
        dropAddr.value = tmpAddr;
      }
      handleCityChange();
    });
  }

  // Initialize Date to Tomorrow by default
  const dateInput = document.getElementById('cab-pickup-date');
  if (dateInput && !dateInput.value) {
    const tomorrow = new Date();
    tomorrow.setDate(tomorrow.getDate() + 1);
    dateInput.value = tomorrow.toISOString().split('T')[0];
  }

  if (dateInput) {
    dateInput.addEventListener('change', () => {
      updateRouteRecapTexts();
    });
  }

  const timeInput = document.getElementById('cab-pickup-time');
  if (timeInput) {
    timeInput.addEventListener('change', () => {
      updateRouteRecapTexts();
    });
  }

  // Trip Type Selector
  document.querySelectorAll('.trip-type-pill').forEach(pill => {
    pill.addEventListener('click', () => {
      document.querySelectorAll('.trip-type-pill').forEach(p => p.classList.remove('active'));
      pill.classList.add('active');
      state.cab.tripType = pill.dataset.type;

      const returnDateGroup = document.getElementById('return-date-group');
      if (returnDateGroup) {
        returnDateGroup.style.display = state.cab.tripType === 'roundtrip' ? 'flex' : 'none';
      }
      updateTotalCabFare();
      updateRouteRecapTexts();
    });
  });

  // Fleet selection
  document.querySelectorAll('.fleet-card').forEach(card => {
    card.addEventListener('click', () => {
      document.querySelectorAll('.fleet-card').forEach(c => c.classList.remove('selected'));
      card.classList.add('selected');
      state.cab.selectedFleet = card.dataset.fleet;
      updateTotalCabFare();
      updateRouteRecapTexts();
    });
  });

  // Add-ons toggles
  const tollCheck = document.getElementById('addon-tolls');
  const petCheck = document.getElementById('addon-pet');
  const nightCheck = document.getElementById('addon-night');
  const luggageCheck = document.getElementById('addon-luggage');

  // Every option below changes what the server charges, so re-quote rather
  // than recomputing locally.
  if (tollCheck) tollCheck.addEventListener('change', (e) => { state.cab.includeTolls = e.target.checked; refreshCabQuote(); });
  if (petCheck) petCheck.addEventListener('change', (e) => {
    state.cab.petFriendly = e.target.checked;
    if (typeof updateDynamicFieldsVisibility === 'function') updateDynamicFieldsVisibility();
    refreshCabQuote();
  });
  if (nightCheck) nightCheck.addEventListener('change', (e) => { state.cab.nightAllowance = e.target.checked; refreshCabQuote(); });
  if (luggageCheck) luggageCheck.addEventListener('change', (e) => { state.cab.luggageCarrier = e.target.checked; refreshCabQuote(); });

  // Coupon Application
  const couponBtn = document.getElementById('apply-coupon-btn');
  if (couponBtn) {
    couponBtn.addEventListener('click', applyCouponCode);
  }

  // Book cab CTA (Direct Backend Integration with Real OTP & Ticket)
  const bookCabBtn = document.getElementById('book-cab-confirm-btn');
  if (bookCabBtn) {
    bookCabBtn.addEventListener('click', handleConfirmCabBooking);
  }

  // Initial text sync (skipped when resuming a saved booking draft)
  if (!options.skipInitialCityReset) {
    handleCityChange();
  }
}

// ==========================================
// CAR RENTAL BOOKING FLOW REDESIGN ENGINE
// ==========================================
let activeRentalFilter = 'all';
let activeRentalSort = 'recommended';
let cabLocationRequestSeq = 0;
let cabDetectLocationSeq = 0;
let lastRouteStatsSignature = '';
const locationSearchSeqByInput = {};
const CAB_ROUTE_INPUT_IDS = [
  'rental-from-city',
  'rental-to-city',
  'rental-rt-from',
  'rental-rt-to',
  'rental-local-city',
  'rental-airport-name',
  'rental-airport-address'
];

function mintLocationRequestId(reason = 'route') {
  cabLocationRequestSeq += 1;
  state.cab.locationRequestId = cabLocationRequestSeq;
  state.cab.locationRequestToken = `LOC-${cabLocationRequestSeq}`;
  state.cab.locationRequestReason = reason;
  return cabLocationRequestSeq;
}

function isCabRouteLocked() {
  return Boolean(state.cab.routeLocked && state.cab.lockedRoute);
}

function isCabRouteLockedForField(inputId) {
  return isCabRouteLocked() && CAB_ROUTE_INPUT_IDS.includes(inputId);
}

function notifyCabRouteLocked() {
  if (typeof showToast === 'function') {
    showToast('Pickup & destination are locked for this fare. Click "Change Pickup / Destination Location" to edit the route.', 'info');
  }
}

function readRawRouteSnapshot() {
  const tripType = state.cab.tripType || 'oneway';
  const snapValCoords = (id) => {
    const el = document.getElementById(id);
    if (!el) return { value: '', lat: null, lng: null };
    const lat = el.dataset && el.dataset.lat !== undefined && el.dataset.lat !== '' ? parseFloat(el.dataset.lat) : null;
    const lng = el.dataset && el.dataset.lng !== undefined && el.dataset.lng !== '' ? parseFloat(el.dataset.lng) : null;
    return {
      value: (el.value || '').trim(),
      lat: Number.isFinite(lat) ? lat : null,
      lng: Number.isFinite(lng) ? lng : null
    };
  };

  let from = '';
  let to = '';
  let fromLat = null;
  let fromLng = null;
  let toLat = null;
  let toLng = null;
  let localPackage = document.getElementById('rental-local-package')?.value || '8_80';
  let airportDirection = document.querySelector('input[name="airport_direction"]:checked')?.value || 'pickup';

  if (tripType === 'local') {
    const fMeta = snapValCoords('rental-local-city');
    from = fMeta.value;
    to = from;
    fromLat = fMeta.lat;
    fromLng = fMeta.lng;
  } else if (tripType === 'roundtrip') {
    const fMeta = snapValCoords('rental-rt-from');
    const tMeta = snapValCoords('rental-rt-to');
    from = fMeta.value;
    to = tMeta.value;
    fromLat = fMeta.lat;
    fromLng = fMeta.lng;
    toLat = tMeta.lat;
    toLng = tMeta.lng;
  } else if (tripType === 'airport') {
    const aptEl = document.getElementById('rental-airport-name');
    const apt = (aptEl?.value || '').trim();
    const cityMeta = snapValCoords('rental-airport-address');
    from = airportDirection === 'pickup' ? cityMeta.value : apt;
    to = airportDirection === 'pickup' ? apt : cityMeta.value;
    if (airportDirection === 'drop') {
      fromLat = cityMeta.lat;
      fromLng = cityMeta.lng;
    } else {
      toLat = cityMeta.lat;
      toLng = cityMeta.lng;
    }
  } else {
    const fMeta = snapValCoords('rental-from-city');
    const tMeta = snapValCoords('rental-to-city');
    from = fMeta.value;
    to = tMeta.value;
    fromLat = fMeta.lat;
    fromLng = fMeta.lng;
    toLat = tMeta.lat;
    toLng = tMeta.lng;
  }

  return {
    tripType,
    fromText: from,
    toText: to,
    fromCity: state.cab.fromCity || '',
    toCity: state.cab.toCity || '',
    fromLat,
    fromLng,
    toLat,
    toLng,
    localPackage,
    airportDirection,
    airportName: (document.getElementById('rental-airport-name')?.value || '').trim(),
    airportAddress: (document.getElementById('rental-airport-address')?.value || '').trim(),
    distance: Number(state.cab.distance || 0),
    travelTime: state.cab.travelTime || '',
    tollEstimate: Number(state.cab.tollEstimate || 0)
  };
}

function getEffectiveRouteSnapshot() {
  if (isCabRouteLocked() && state.cab.lockedRoute) {
    return state.cab.lockedRoute;
  }
  return readRawRouteSnapshot();
}

function routePointsSignature(snap) {
  if (!snap) return '';
  return [
    String(snap.tripType || 'oneway').toLowerCase(),
    String(snap.fromText || '').trim().toLowerCase(),
    String(snap.toText || '').trim().toLowerCase(),
    snap.fromLat != null && Number.isFinite(Number(snap.fromLat)) ? Number(snap.fromLat).toFixed(5) : '',
    snap.fromLng != null && Number.isFinite(Number(snap.fromLng)) ? Number(snap.fromLng).toFixed(5) : '',
    snap.toLat != null && Number.isFinite(Number(snap.toLat)) ? Number(snap.toLat).toFixed(5) : '',
    snap.toLng != null && Number.isFinite(Number(snap.toLng)) ? Number(snap.toLng).toFixed(5) : '',
    snap.tripType === 'local' ? String(snap.localPackage || '') : '',
    snap.tripType === 'airport' ? String(snap.airportDirection || '') : ''
  ].join('|');
}

function restoreLockedRouteInputsFromState() {
  const locked = state.cab.lockedRoute;
  if (!locked) return;
  const setCoordInput = (id, value, lat, lng) => {
    const el = document.getElementById(id);
    if (!el) return;
    if (value !== undefined && value !== null) el.value = value;
    if (el.dataset) {
      if (lat != null && Number.isFinite(Number(lat))) el.dataset.lat = String(lat);
      else delete el.dataset.lat;
      if (lng != null && Number.isFinite(Number(lng))) el.dataset.lng = String(lng);
      else delete el.dataset.lng;
    }
  };
  if (locked.tripType === 'roundtrip') {
    setCoordInput('rental-rt-from', locked.fromText, locked.fromLat, locked.fromLng);
    setCoordInput('rental-rt-to', locked.toText, locked.toLat, locked.toLng);
  } else if (locked.tripType === 'local') {
    setCoordInput('rental-local-city', locked.fromText, locked.fromLat, locked.fromLng);
    const pkgEl = document.getElementById('rental-local-package');
    if (pkgEl && locked.localPackage) pkgEl.value = locked.localPackage;
  } else if (locked.tripType === 'airport') {
    const aptEl = document.getElementById('rental-airport-name');
    if (aptEl && locked.airportName !== undefined) aptEl.value = locked.airportName;
    const addrLat = locked.airportDirection === 'drop' ? locked.fromLat : locked.toLat;
    const addrLng = locked.airportDirection === 'drop' ? locked.fromLng : locked.toLng;
    setCoordInput('rental-airport-address', locked.airportAddress, addrLat, addrLng);
    if (locked.airportDirection) {
      const radio = document.querySelector(`input[name="airport_direction"][value="${locked.airportDirection}"]`);
      if (radio) radio.checked = true;
    }
  } else {
    setCoordInput('rental-from-city', locked.fromText, locked.fromLat, locked.fromLng);
    setCoordInput('rental-to-city', locked.toText, locked.toLat, locked.toLng);
  }
}

function applyCabRouteLockUi() {
  const locked = isCabRouteLocked();
  CAB_ROUTE_INPUT_IDS.forEach(id => {
    const el = document.getElementById(id);
    if (!el) return;
    el.readOnly = locked;
    if (el.dataset) {
      if (locked) el.dataset.routeLocked = '1';
      else delete el.dataset.routeLocked;
    }
    el.style.backgroundColor = locked ? '#f8fafc' : '';
    el.style.cursor = locked ? 'not-allowed' : '';
  });

  ['rental-local-package', 'cab-from-city', 'cab-to-city'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.disabled = locked;
  });

  document.querySelectorAll('input[name="airport_direction"]').forEach(radio => {
    radio.disabled = locked;
  });

  document.querySelectorAll('.rental-type-tab').forEach(tab => {
    tab.disabled = locked;
    tab.style.opacity = (locked && !tab.classList.contains('active')) ? '0.5' : '';
    tab.style.cursor = locked ? 'not-allowed' : '';
  });

  const lockControlsSelectors = [
    '#cab-swap-cities-btn',
    '#btn-detect-pickup-gps',
    '#btn-detect-pickup-network',
    '#cab-step-1 .rental-locate-btn',
    '#cab-step-1 .rental-dropdown-toggle-btn',
    '#cab-step-1 .rental-add-stop-btn'
  ];
  document.querySelectorAll(lockControlsSelectors.join(',')).forEach(btn => {
    btn.disabled = locked;
    btn.style.opacity = locked ? '0.45' : '';
    btn.style.pointerEvents = locked ? 'none' : '';
  });

  const banner = document.getElementById('rental-route-lock-banner');
  if (banner) {
    banner.style.display = locked ? 'flex' : 'none';
  }
  const summaryEl = document.getElementById('rental-route-lock-summary');
  const reqIdEl = document.getElementById('rental-route-lock-reqid');
  if (locked && state.cab.lockedRoute) {
    const r = state.cab.lockedRoute;
    const label = r.tripType === 'local'
      ? `${r.fromText} (Local Package)`
      : (r.fromText && r.toText ? `${r.fromText} → ${r.toText}` : '');
    if (summaryEl) summaryEl.textContent = label;
    if (reqIdEl) {
      reqIdEl.textContent = state.cab.locationRequestToken ? `Ref ${state.cab.locationRequestToken}` : '';
    }
  }
}

window.lockCabRoute = function (options = {}) {
  if (!state.cab.locationRequestId || options.mintNew) {
    mintLocationRequestId(options.reason || 'lock');
  }
  const raw = readRawRouteSnapshot();
  state.cab.lockedRoute = Object.assign({}, raw, {
    locationRequestId: Number(state.cab.locationRequestId),
    locationRequestToken: state.cab.locationRequestToken || `LOC-${state.cab.locationRequestId}`,
    quoteSnapshot: state.cab.serverQuote || null,
    lockedAt: Date.now()
  });
  state.cab.routeLocked = true;
  if (typeof closeAllCityDropdowns === 'function') closeAllCityDropdowns();
  applyCabRouteLockUi();
};

window.unlockCabRouteForEdit = function (focusTarget = 'pickup') {
  const prevTripType = state.cab.tripType || 'oneway';
  state.cab.routeLocked = false;
  state.cab.lockedRoute = null;
  mintLocationRequestId('unlock');
  cabQuoteRequestId += 1;
  cabDetectLocationSeq += 1;
  state.cab.serverQuote = null;
  state.cab.quoteError = null;
  lastRouteStatsSignature = '';

  const pInput = document.getElementById('cab-pickup-address');
  const dInput = document.getElementById('cab-drop-address');
  if (pInput && pInput.dataset?.autoSynced === '1') {
    pInput.value = '';
    delete pInput.dataset.autoSynced;
  }
  if (dInput && dInput.dataset?.autoSynced === '1') {
    dInput.value = '';
    delete dInput.dataset.autoSynced;
  }

  applyCabRouteLockUi();
  if (typeof goToCabStep === 'function') goToCabStep(1);
  if (typeof showToast === 'function') {
    showToast('Pickup & destination unlocked. Update route and click EXPLORE CABS for a fresh fare.', 'info');
  }

  const s1 = document.getElementById('cab-step-1');
  if (s1 && typeof s1.scrollIntoView === 'function') {
    s1.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  const focusMap = {
    oneway: focusTarget === 'destination' ? 'rental-to-city' : 'rental-from-city',
    roundtrip: focusTarget === 'destination' ? 'rental-rt-to' : 'rental-rt-from',
    local: 'rental-local-city',
    airport: focusTarget === 'destination' ? 'rental-airport-address' : 'rental-airport-name'
  };
  const focusId = focusMap[prevTripType] || 'rental-from-city';
  setTimeout(() => {
    const targetEl = document.getElementById(focusId);
    if (targetEl && !targetEl.readOnly && typeof targetEl.focus === 'function') {
      targetEl.focus();
    }
  }, 60);
};

window.switchRentalTab = function (type, options = {}) {
  if (isCabRouteLocked() && !options.internal) {
    notifyCabRouteLocked();
    return;
  }
  state.cab.tripType = type;

  // Toggle Tab button active state
  document.querySelectorAll('.rental-type-tab').forEach(tab => {
    tab.classList.toggle('active', tab.dataset.type === type);
  });

  // Toggle panels
  const panels = ['oneway', 'roundtrip', 'local', 'airport'];
  panels.forEach(p => {
    const el = document.getElementById(`rental-form-${p}`);
    if (el) el.style.display = (p === type) ? 'block' : 'none';
  });

  if (type === 'roundtrip') {
    calculateTripDuration();
  }

  if (typeof updateDynamicFieldsVisibility === 'function') {
    updateDynamicFieldsVisibility();
  }

  if (typeof window.updateCabFareConditionsNote === 'function') {
    window.updateCabFareConditionsNote(type);
  }

  if (!options.skipRouteStats) {
    updateRentalRouteStats();
  }
};

window.syncRentalFromCity = function (val) {
  if (isCabRouteLocked()) {
    restoreLockedRouteInputsFromState();
    return;
  }
  if (!val || !String(val).trim()) {
    state.cab.fromCity = '';
    const legacySelect = document.getElementById('cab-from-city');
    if (legacySelect) legacySelect.value = '';
    updateRentalRouteStats();
    return;
  }
  const cityName = val.split(',')[0].trim();
  const clean = cityName.toLowerCase();
  state.cab.fromCity = clean;
  const legacySelect = document.getElementById('cab-from-city');
  if (legacySelect) {
    let opt = Array.from(legacySelect.options).find(o => o.value === clean);
    if (!opt) {
      opt = document.createElement('option');
      opt.value = clean;
      opt.textContent = cityName;
      legacySelect.appendChild(opt);
    }
    legacySelect.value = clean;
  }
  updateRentalRouteStats();
};

window.syncRentalToCity = function (val) {
  if (isCabRouteLocked()) {
    restoreLockedRouteInputsFromState();
    return;
  }
  if (!val || !String(val).trim()) {
    state.cab.toCity = '';
    const legacySelect = document.getElementById('cab-to-city');
    if (legacySelect) legacySelect.value = '';
    updateRentalRouteStats();
    return;
  }
  const cityName = val.split(',')[0].trim();
  const clean = cityName.toLowerCase();
  state.cab.toCity = clean;
  const legacySelect = document.getElementById('cab-to-city');
  if (legacySelect) {
    let opt = Array.from(legacySelect.options).find(o => o.value === clean);
    if (!opt) {
      opt = document.createElement('option');
      opt.value = clean;
      opt.textContent = cityName;
      legacySelect.appendChild(opt);
    }
    legacySelect.value = clean;
  }
  updateRentalRouteStats();
};

function formatQueryPlace(val) {
  const s = String(val || '').trim();
  if (!s) return '';
  if (s === s.toLowerCase()) {
    return s.replace(/\b\w/g, c => c.toUpperCase());
  }
  return s;
}

function mapQueryTripType(rawType) {
  const t = String(rawType || '').trim().toLowerCase();
  if (!t) return null;
  if (t.includes('round')) return 'roundtrip';
  if (t.includes('local') || t.includes('city ride') || t.includes('hourly')) return 'local';
  if (t.includes('intercity') || t.includes('outstation') || /\bone\b/.test(t) || t.includes('oneway') || t.includes('one-way')) return 'oneway';
  if (t.includes('airport') || /\bstation\b/.test(t) || t.includes('transfer')) return 'airport';
  return 'oneway';
}

window.applySearchQueryFromUrl = function () {
  const params = new URLSearchParams(window.location.search);
  const rawPickup = params.get('pickup') ?? params.get('from') ?? '';
  const rawDrop = params.get('drop') ?? params.get('to') ?? '';
  const rawType = params.get('type') ?? params.get('trip_type') ?? '';
  const rawDate = params.get('date') ?? '';
  const rawTime = params.get('time') ?? '';
  const rawReturnDate = params.get('return_date') ?? '';
  const rawReturnTime = params.get('return_time') ?? '';
  const rawPkg = params.get('package') ?? '';
  const rawFlight = params.get('flight') ?? '';

  if (!rawPickup && !rawDrop && !rawType && !rawDate && !rawPkg) {
    return;
  }

  const pickup = formatQueryPlace(rawPickup);
  const drop = formatQueryPlace(rawDrop);
  const mappedType = mapQueryTripType(rawType) || state.cab.tripType || 'oneway';

  if (pickup) {
    const f1 = document.getElementById('rental-from-city');
    const f2 = document.getElementById('rental-rt-from');
    const f3 = document.getElementById('rental-local-city');
    if (f1) f1.value = pickup;
    if (f2) f2.value = pickup;
    if (f3) f3.value = pickup;
    syncRentalFromCity(pickup);
    const pickupAddr = document.getElementById('cab-pickup-address');
    if (pickupAddr) pickupAddr.value = pickup;
  }

  if (drop) {
    const t1 = document.getElementById('rental-to-city');
    const t2 = document.getElementById('rental-rt-to');
    if (t1) t1.value = drop;
    if (t2) t2.value = drop;
    syncRentalToCity(drop);
    const dropAddr = document.getElementById('cab-drop-address');
    if (dropAddr) dropAddr.value = drop;
  }

  if (mappedType === 'local' && !pickup && drop) {
    const f3 = document.getElementById('rental-local-city');
    if (f3) f3.value = drop;
  }

  if (mappedType === 'airport') {
    const dirRadio = document.querySelector('input[name="airport_direction"]:checked');
    if (dirRadio && typeof toggleAirportDirection === 'function') {
      toggleAirportDirection(dirRadio.value);
    }
  }

  if (rawDate) {
    ['rental-pickup-date', 'rental-rt-pickup-date', 'rental-local-date', 'rental-airport-date', 'cab-pickup-date'].forEach(id => {
      const el = document.getElementById(id);
      if (el) el.value = rawDate;
    });
  }
  if (rawReturnDate) {
    ['rental-rt-return-date', 'cab-return-date'].forEach(id => {
      const el = document.getElementById(id);
      if (el) el.value = rawReturnDate;
    });
  }
  if (rawTime) {
    ['rental-pickup-time', 'rental-rt-pickup-time', 'rental-local-time', 'rental-airport-time', 'cab-pickup-time'].forEach(id => {
      const el = document.getElementById(id);
      if (el) {
        const match = Array.from(el.options || []).find(o => o.value.toLowerCase() === rawTime.toLowerCase());
        if (match) el.value = match.value;
      }
    });
  }
  if (rawReturnTime) {
    const rtTimeEl = document.getElementById('rental-rt-return-time');
    if (rtTimeEl) {
      const match = Array.from(rtTimeEl.options || []).find(o => o.value.toLowerCase() === rawReturnTime.toLowerCase());
      if (match) rtTimeEl.value = match.value;
    }
  }
  if (rawPkg) {
    const pkgEl = document.getElementById('rental-local-package');
    if (pkgEl) {
      const match = Array.from(pkgEl.options || []).find(o => o.value.toLowerCase() === rawPkg.toLowerCase());
      if (match) pkgEl.value = match.value;
    }
  }
  if (rawFlight) {
    const flightEl = document.getElementById('rental-airport-flight');
    if (flightEl) flightEl.value = rawFlight.toUpperCase();
  }

  window.switchRentalTab(mappedType);

  if (params.get('auto_search') === '1' && typeof window.exploreCabs === 'function') {
    window.exploreCabs();
  }
};

// ========================================================
// INTERACTIVE CITY PICKER & AUTOCOMPLETE ENGINE
// ========================================================
window.SERVICE_LOCATIONS = window.INITIAL_SERVICE_LOCATIONS || [];
let citySearchDebounceTimer = null;
let currentPickerInputId = null;

function getActiveLocations() {
  if (window.SERVICE_LOCATIONS && window.SERVICE_LOCATIONS.length) {
    return window.SERVICE_LOCATIONS.filter(l => (l.is_active == 1 || l.is_active === true || l.is_active === '1'));
  }
  return Object.entries(CITY_DATABASE).map(([k, c]) => ({
    name: c.name,
    state: c.state,
    latitude: c.lat,
    longitude: c.lng,
    is_active: true
  }));
}

window.openCityPicker = function (inputId) {
  if (isCabRouteLockedForField(inputId)) {
    closeAllCityDropdowns();
    notifyCabRouteLocked();
    return;
  }
  closeAllCityDropdowns();
  currentPickerInputId = inputId;

  // Show the full catalog when opening via focus/click/chevron instead of
  // filtering down to the pre-filled city name (typing still filters live).
  renderCityPickerDropdown(inputId, '');

  // Pre-fetch server suggestions for fast experience
  fetchLocationsFromServer(inputId, '');
};

window.handleCityPickerInput = function (inputId, val) {
  if (isCabRouteLockedForField(inputId)) {
    restoreLockedRouteInputsFromState();
    notifyCabRouteLocked();
    return;
  }
  currentPickerInputId = inputId;

  // Typing invalidates coordinates captured from an earlier suggestion, so a
  // stale pair can never price a different city.
  const typedInput = document.getElementById(inputId);
  if (typedInput) {
    delete typedInput.dataset.lat;
    delete typedInput.dataset.lng;
  }

  renderCityPickerDropdown(inputId, val);

  // Debounced server search: long enough that the geocoder is asked once per
  // pause rather than once per keystroke.
  clearTimeout(citySearchDebounceTimer);
  citySearchDebounceTimer = setTimeout(() => {
    fetchLocationsFromServer(inputId, val);
  }, 400);
};

window.DISCOVERED_CITY_CACHE = window.DISCOVERED_CITY_CACHE || [];
const locationSearchCache = new Map();

function rememberClientLocations(locations) {
  if (!Array.isArray(locations)) return;
  locations.forEach(item => {
    if (!item || !item.name || item.needs_geocode) return;
    const lat = Number(item.latitude);
    const lng = Number(item.longitude);
    if (!Number.isFinite(lat) || !Number.isFinite(lng)) return;
    const key = `${String(item.name).toLowerCase().trim()}|${String(item.state || '').toLowerCase().trim()}`;
    const existingIdx = window.DISCOVERED_CITY_CACHE.findIndex(
      c => `${String(c.name).toLowerCase().trim()}|${String(c.state || '').toLowerCase().trim()}` === key
    );
    const normalized = {
      name: item.name,
      state: item.state || '',
      latitude: lat,
      longitude: lng,
      airport_code: item.airport_code || null,
      is_registered: Boolean(item.is_registered),
      badge: item.badge || (item.is_registered ? 'Registered Hub' : 'OpenStreetMap'),
      type: item.type || 'geocoded',
      cached: Boolean(item.cached),
      beyond_region: Boolean(item.beyond_region),
    };
    if (existingIdx >= 0) {
      window.DISCOVERED_CITY_CACHE[existingIdx] = normalized;
    } else {
      window.DISCOVERED_CITY_CACHE.push(normalized);
    }
  });
}

function fetchLocationsFromServer(inputId, val) {
  if (isCabRouteLockedForField(inputId)) return;
  const clean = (val || '').split(',')[0].trim();
  const cacheKey = clean.toLowerCase();

  const searchSeq = (locationSearchSeqByInput[inputId] || 0) + 1;
  locationSearchSeqByInput[inputId] = searchSeq;

  if (cacheKey.length >= 2 && locationSearchCache.has(cacheKey)) {
    const cachedList = locationSearchCache.get(cacheKey);
    if (currentPickerInputId === inputId && !isCabRouteLockedForField(inputId)) {
      renderCityPickerDropdownItems(inputId, val, cachedList);
    }
    return;
  }

  fetch(`/api/locations/search?q=${encodeURIComponent(clean)}&request_id=${encodeURIComponent(searchSeq)}`)
    .then(r => r.json())
    .then(data => {
      if (isCabRouteLockedForField(inputId)) return;
      if (searchSeq !== locationSearchSeqByInput[inputId]) return;
      if (data && data.request_id != null && String(data.request_id) !== String(searchSeq)) return;
      if (data && data.success && Array.isArray(data.locations)) {
        const hasActionableResult = data.locations.some(loc => !loc.needs_geocode);
        if (cacheKey.length >= 2 && hasActionableResult) {
          locationSearchCache.set(cacheKey, data.locations);
        }
        rememberClientLocations(data.locations);
        if (currentPickerInputId === inputId) {
          renderCityPickerDropdownItems(inputId, val, data.locations);
        }
      }
    })
    .catch(err => {
      console.warn('Live location search error:', err);
    });
}

window.renderCityPickerDropdown = function (inputId, filterText = '') {
  renderCityPickerDropdownItems(inputId, filterText, null);
};

function renderCityPickerDropdownItems(inputId, filterText = '', serverLocations = null) {
  const dropdown = document.getElementById(`dropdown-${inputId}`);
  if (!dropdown) return;

  const cleanFilter = (filterText || '').split(',')[0].toLowerCase().trim();
  let list = [];

  if (serverLocations && Array.isArray(serverLocations) && serverLocations.length > 0) {
    list = serverLocations;
  } else {
    const activeLocs = getActiveLocations().sort((a, b) => a.name.localeCompare(b.name));
    const combined = [...activeLocs, ...window.DISCOVERED_CITY_CACHE];
    list = cleanFilter
      ? combined.filter(l => (l.name && l.name.toLowerCase().includes(cleanFilter)) || (l.state && l.state.toLowerCase().includes(cleanFilter)))
      : activeLocs;
  }

  // Deduplicate items by lowercase name
  const seen = new Set();
  const uniqueList = [];
  list.forEach(item => {
    const key = (item.name || '').toLowerCase().trim();
    if (!seen.has(key)) {
      seen.add(key);
      uniqueList.push(item);
    }
  });

  let html = '';

  if (PICKUP_PICKER_INPUTS.includes(inputId)) {
    html += `
      <div class="city-picker-detect-row">
        <button type="button" class="city-picker-detect-btn" onmousedown="event.preventDefault(); detectInitialLocation('${inputId}', 'gps', event)">
          <span class="material-symbols-outlined" style="font-size:15px; color:#20A9D2;">my_location</span>
          <span>Use GPS Location</span>
        </button>
        <button type="button" class="city-picker-detect-btn" onmousedown="event.preventDefault(); detectInitialLocation('${inputId}', 'network', event)">
          <span class="material-symbols-outlined" style="font-size:15px; color:#0284c7;">wifi</span>
          <span>Detect via Network</span>
        </button>
      </div>
    `;
  }

  // Render locations list
  if (uniqueList.length > 0) {
    const activeInputVal = (document.getElementById(inputId)?.value || '').split(',')[0].toLowerCase().trim();
    html += uniqueList.map(l => {
      const safeName = (l.name || '').replace(/'/g, "\\'");
      const safeState = (l.state || '').replace(/'/g, "\\'");
      const isSelected = activeInputVal !== '' && (l.name || '').toLowerCase().trim() === activeInputVal;
      const numericLat = Number(l.latitude);
      const numericLng = Number(l.longitude);
      const hasCoords = l.latitude !== null && l.latitude !== undefined &&
        l.longitude !== null && l.longitude !== undefined &&
        Number.isFinite(numericLat) && Number.isFinite(numericLng);

      let badgeHtml = '';
      if (l.needs_geocode) {
        badgeHtml = `<span class="city-picker-item-badge" style="background:#fee2e2; color:#b91c1c; font-size:10px;">No coordinates</span>`;
      } else if (l.airport_code) {
        badgeHtml = `<span class="city-picker-item-badge" style="background:#e0f2fe; color:#0284c7;">${l.airport_code}</span>`;
      } else if (l.is_registered || l.badge === 'Registered Hub') {
        badgeHtml = `<span class="city-picker-item-badge" style="background:#dcfce7; color:#15803d; font-size:10px;">Registered Hub</span>`;
      } else if (l.badge === 'OpenStreetMap') {
        badgeHtml = `<span class="city-picker-item-badge" style="background:#e0f2fe; color:#0369a1; font-size:10px;">OpenStreetMap</span>`;
      } else if (l.is_custom || l.badge === 'Desired Location') {
        badgeHtml = `<span class="city-picker-item-badge" style="background:#fef3c7; color:#b45309; font-size:10px;">Desired Location</span>`;
      } else {
        badgeHtml = `<span class="city-picker-item-badge" style="background:#f1f5f9; color:#475569; font-size:10px;">Regional Route</span>`;
      }

      const icon = l.airport_code ? 'flight' : (l.is_custom ? 'pin_drop' : 'location_city');

      return `
        <div class="city-picker-item${isSelected ? ' highlighted' : ''}" ${hasCoords
          ? `onmousedown="event.preventDefault(); selectCityFromPicker('${inputId}', '${safeName}', '${safeState}', ${numericLat}, ${numericLng}, { fromPointer: true })"`
          : 'style="opacity:.55; cursor:not-allowed;" title="No coordinates for this place — type a nearby town or city"'}>
          <div class="city-picker-item-main">
            <span class="material-symbols-outlined" style="font-size:16px; color:${l.is_custom ? '#f59e0b' : '#64748b'};">${icon}</span>
            <div>
              <span class="city-picker-item-name">${l.name}</span>
              <span class="city-picker-item-state">${l.state ? `(${l.state})` : ''}</span>
            </div>
          </div>
          ${badgeHtml}
        </div>
      `;
    }).join('');
  }

  // The server already returns the typed text as a "custom" entry, with real
  // coordinates when it can ground the name. A client-side extra pinned to a
  // default city would price an unknown place as that city, so it is gone.

  if (!html) {
    html = `<div style="padding:10px 12px; font-size:12px; color:#94a3b8; text-align:center;">No locations found for "${filterText}"</div>`;
  }

  dropdown.innerHTML = html;
  dropdown.style.display = 'block';
}

const NEXT_BOOKING_FIELD_MAP = {
  'rental-from-city': 'rental-to-city',
  'rental-to-city': 'rental-pickup-date',
  'rental-rt-from': 'rental-rt-to',
  'rental-rt-to': 'rental-rt-pickup-date',
  'rental-local-city': 'rental-local-date',
  'rental-airport-name': 'rental-airport-address',
  'rental-airport-address': 'rental-airport-date',
};

let suppressCityDropdownCloseUntil = 0;

window.advanceBookingFieldFocus = function (currentInputId) {
  const nextId = NEXT_BOOKING_FIELD_MAP[currentInputId];
  if (!nextId) return;

  const nextEl = document.getElementById(nextId);
  if (!nextEl || nextEl.offsetParent === null) return;

  nextEl.focus({ preventScroll: true });
  if (typeof nextEl.select === 'function' && nextEl.type === 'text') {
    nextEl.select();
  }
};

window.selectCityFromPicker = function (inputId, cityName, stateName, lat, lng, options = {}) {
  if (isCabRouteLockedForField(inputId)) {
    closeAllCityDropdowns();
    notifyCabRouteLocked();
    return;
  }
  const input = document.getElementById(inputId);
  if (!input) return;

  if (options && options.fromPointer) {
    suppressCityDropdownCloseUntil = Date.now() + 350;
  }

  const numericLat = Number(lat);
  const numericLng = Number(lng);
  const hasCoords = Number.isFinite(numericLat) && Number.isFinite(numericLng) &&
    Math.abs(numericLat) <= 90 && Math.abs(numericLng) <= 180 &&
    !(numericLat === 0 && numericLng === 0);

  const formatted = stateName && !stateName.includes('Desired') ? `${cityName}, ${stateName}` : cityName;
  input.value = formatted;

  // Remember the exact coordinates of the suggestion so the quote can be
  // priced from them instead of re-geocoding the name. Any typing clears them.
  if (hasCoords) {
    input.dataset.lat = String(numericLat);
    input.dataset.lng = String(numericLng);
  } else {
    delete input.dataset.lat;
    delete input.dataset.lng;
  }

  // Cache coordinates in client CITY_DATABASE
  const cleanKey = cityName.toLowerCase().trim();
  const slugKey = cityName.toLowerCase().replace(/[^a-z0-9]/g, '');
  if (hasCoords) {
    const entry = {
      name: cityName,
      state: stateName || '',
      lat: numericLat,
      lng: numericLng
    };
    CITY_DATABASE[cleanKey] = entry;
    CITY_DATABASE[slugKey] = entry;
  }

  const dropdown = document.getElementById(`dropdown-${inputId}`);
  if (dropdown) dropdown.style.display = 'none';

  if (inputId === 'rental-from-city') {
    syncRentalFromCity(formatted);
  } else if (inputId === 'rental-to-city') {
    syncRentalToCity(formatted);
  } else if (inputId === 'rental-rt-from' || inputId === 'rental-rt-to' || inputId === 'rental-local-city') {
    updateRentalRouteStats();
  }

  if (options.autoAdvance !== false && NEXT_BOOKING_FIELD_MAP[inputId]) {
    requestAnimationFrame(() => {
      window.advanceBookingFieldFocus(inputId);
    });
  }
};

window.toggleCityDropdown = function (inputId, e) {
  if (e) {
    e.preventDefault();
    e.stopPropagation();
  }
  if (isCabRouteLockedForField(inputId)) {
    closeAllCityDropdowns();
    notifyCabRouteLocked();
    return;
  }
  const dropdown = document.getElementById(`dropdown-${inputId}`);
  if (!dropdown) return;
  if (dropdown.style.display === 'block') {
    dropdown.style.display = 'none';
  } else {
    closeAllCityDropdowns();
    openCityPicker(inputId);
  }
};

window.closeAllCityDropdowns = function () {
  document.querySelectorAll('.city-picker-dropdown').forEach(dd => {
    dd.style.display = 'none';
  });
};

// ========================================================
// INITIAL PICKUP LOCATION DETECTION (GPS & NETWORK)
// ========================================================
const PICKUP_PICKER_INPUTS = ['rental-from-city', 'rental-rt-from', 'rental-local-city'];

function activePickupInputId() {
  const tripType = state.cab.tripType || 'oneway';
  if (tripType === 'roundtrip') return 'rental-rt-from';
  if (tripType === 'local') return 'rental-local-city';
  if (tripType === 'airport') return 'rental-airport-address';
  return 'rental-from-city';
}

function setGeoDetectionStatus(text, isError = false) {
  const statusEl = document.getElementById('rental-geo-status');
  if (!statusEl) return;
  statusEl.textContent = text || '';
  statusEl.style.color = isError ? '#b91c1c' : '#0369a1';
}

function setGeoButtonsDisabled(disabled) {
  ['btn-detect-pickup-gps', 'btn-detect-pickup-network'].forEach(id => {
    const btn = document.getElementById(id);
    if (btn) btn.disabled = disabled;
  });
}

function getBrowserCoordinates() {
  return new Promise((resolve, reject) => {
    if (!navigator.geolocation) {
      reject(new Error('GPS geolocation is not supported in this browser.'));
      return;
    }

    navigator.geolocation.getCurrentPosition(
      (pos) => resolve({
        lat: pos.coords.latitude,
        lng: pos.coords.longitude
      }),
      (err) => {
        if (err && err.code === 1) {
          reject(new Error('Location permission denied. Allow browser location or click "Use Network".'));
        } else if (err && err.code === 3) {
          reject(new Error('GPS timed out. Try again or click "Use Network".'));
        } else {
          reject(new Error('GPS location unavailable. Try "Use Network" instead.'));
        }
      },
      { enableHighAccuracy: true, timeout: 8000, maximumAge: 60000 }
    );
  });
}

function applyDetectedLocation(inputId, loc, source) {
  if (!loc || !loc.name) return;
  if (isCabRouteLockedForField(inputId)) {
    notifyCabRouteLocked();
    return;
  }

  const formatted = loc.state ? `${loc.name}, ${loc.state}` : loc.name;
  const sourceLabel = source === 'gps' ? 'GPS' : 'Network';

  if (inputId === 'cab-pickup-address') {
    // Only fill the exact street/landmark address on Step 3; never mutate locked Step 1 route coordinates or fare.
    const addrInput = document.getElementById('cab-pickup-address');
    if (addrInput) {
      addrInput.value = loc.display_name || formatted;
      if (addrInput.dataset) delete addrInput.dataset.autoSynced;
    }
    showToast(`Pickup address updated via ${sourceLabel}: ${loc.display_name || formatted}`, 'success');
    return;
  }

  if (inputId === 'rental-airport-address') {
    const aptAddr = document.getElementById('rental-airport-address');
    if (aptAddr) {
      aptAddr.value = loc.display_name || formatted;
      if (Number.isFinite(Number(loc.latitude)) && Number.isFinite(Number(loc.longitude))) {
        aptAddr.dataset.lat = String(loc.latitude);
        aptAddr.dataset.lng = String(loc.longitude);
      }
    }
    state.cab.detectedPickup = {
      cityFormatted: formatted,
      displayName: loc.display_name || formatted,
      source: source
    };
    updateRentalRouteStats();
    setGeoDetectionStatus(`${sourceLabel}: ${formatted}`);
    showToast(`Detected via ${sourceLabel}: ${formatted}`, 'success');
    requestAnimationFrame(() => {
      window.advanceBookingFieldFocus('rental-airport-address');
    });
    return;
  }

  selectCityFromPicker(inputId, loc.name, loc.state || '', loc.latitude, loc.longitude);
  state.cab.detectedPickup = {
    cityFormatted: formatted,
    displayName: loc.display_name || formatted,
    source: source
  };

  setGeoDetectionStatus(`${sourceLabel}: ${formatted}`);
  showToast(`Initial pickup set via ${sourceLabel}: ${formatted}`, 'success');
}

window.detectActiveBookingLocation = function (mode = 'auto') {
  const inputId = activePickupInputId();
  if (isCabRouteLockedForField(inputId)) {
    notifyCabRouteLocked();
    return Promise.resolve();
  }
  return window.detectInitialLocation(inputId, mode);
};

window.detectInitialLocation = async function (inputId, mode = 'auto', event) {
  if (event) {
    event.preventDefault();
    event.stopPropagation();
  }

  if (isCabRouteLockedForField(inputId)) {
    closeAllCityDropdowns();
    notifyCabRouteLocked();
    return;
  }

  const detectReqId = ++cabDetectLocationSeq;
  const locReqAtStart = Number(state.cab.locationRequestId || 0);

  closeAllCityDropdowns();
  setGeoButtonsDisabled(true);
  setGeoDetectionStatus(mode === 'network' ? 'Detecting via network...' : 'Detecting location...');

  try {
    let url = '/api/locations/detect';
    const params = new URLSearchParams();
    params.set('request_id', String(detectReqId));
    if (locReqAtStart > 0) params.set('location_request_id', String(locReqAtStart));

    if (mode === 'gps' || mode === 'auto') {
      try {
        const coords = await getBrowserCoordinates();
        params.set('mode', 'gps');
        params.set('lat', String(coords.lat));
        params.set('lng', String(coords.lng));
      } catch (gpsErr) {
        if (mode === 'gps') {
          setGeoDetectionStatus(gpsErr.message, true);
          showToast(gpsErr.message, 'warning');
          return;
        }
        // Auto mode seamlessly falls back to approximate network detection.
        params.set('mode', 'network');
      }
    } else {
      params.set('mode', 'network');
    }

    url += '?' + params.toString();

    const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
    const data = await res.json();

    // Reject stale responses if user triggered a newer detection, edited route, or locked the route
    if (detectReqId !== cabDetectLocationSeq || Number(state.cab.locationRequestId || 0) !== locReqAtStart || isCabRouteLockedForField(inputId)) {
      return;
    }

    if (!res.ok || !data.success || !data.location) {
      const msg = (data && data.message) || 'Could not detect initial pickup location.';
      setGeoDetectionStatus(msg, true);
      showToast(msg, 'warning');
      return;
    }

    applyDetectedLocation(inputId, data.location, data.source || mode);
  } catch (err) {
    console.warn('Location detection error:', err);
    const msg = 'Unable to detect location right now. Please type your pickup city.';
    setGeoDetectionStatus(msg, true);
    showToast(msg, 'warning');
  } finally {
    setGeoButtonsDisabled(false);
  }
};

document.addEventListener('click', function (e) {
  if (Date.now() < suppressCityDropdownCloseUntil) {
    suppressCityDropdownCloseUntil = 0;
    return;
  }
  if (!e.target.closest('.rental-input-wrap')) {
    closeAllCityDropdowns();
  }
});

document.addEventListener('keydown', function (e) {
  if (e.key === 'Escape') {
    closeAllCityDropdowns();
    return;
  }
  if (e.key === 'Enter' && e.target && e.target.id && NEXT_BOOKING_FIELD_MAP[e.target.id]) {
    e.preventDefault();
    const inputId = e.target.id;
    const dropdown = document.getElementById(`dropdown-${inputId}`);
    if (dropdown && dropdown.style.display === 'block' && !e.target.dataset.lat) {
      const firstItem = dropdown.querySelector('.city-picker-item[onmousedown]');
      if (firstItem) {
        firstItem.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }));
        return;
      }
    }
    closeAllCityDropdowns();
    window.advanceBookingFieldFocus(inputId);
  }
});

document.addEventListener('change', function (e) {
  if (e.target && e.target.id === 'rental-airport-name' && String(e.target.value || '').trim() !== '') {
    requestAnimationFrame(() => {
      window.advanceBookingFieldFocus('rental-airport-name');
    });
  }
});

// Sync Car Types across Cab Booking, Filter Pills, and Manual/Edit Booking Dropdowns
window.syncAllCarTypes = async function (carTypesList) {
  let carTypes = carTypesList;
  if (carTypes && !Array.isArray(carTypes) && Array.isArray(carTypes.car_types)) {
    carTypes = carTypes.car_types;
  }
  if (!carTypes) {
    try {
      const res = await fetch('/api/car-types');
      const data = await res.json();
      if (data.success && Array.isArray(data.car_types)) {
        carTypes = data.car_types;
      }
    } catch (e) {
      return;
    }
  }
  if (!Array.isArray(carTypes)) return;

  const activeTypes = carTypes.filter(ct => ct.is_active !== false && ct.is_active !== 0 && ct.is_active !== '0');
  if (activeTypes.length > 0) {
    const nextFleets = {};
    activeTypes.forEach(ct => {
      const key = String(ct.category_key || '').toLowerCase().trim();
      if (!key) return;
      nextFleets[key] = {
        category: key,
        name: ct.name,
        models: ct.models || '',
        seats: String(ct.seats || '4 Seats'),
        luggage: String(ct.luggage || '2 Bags'),
        ratePerKm: Number(ct.rate_per_km) || 12,
        baseFareMin: Number(ct.base_fare_min || 0),
        badge: ct.badge || 'Popular',
        extraKm: Number(ct.extra_km_rate || ct.rate_per_km) || 12,
        extraHourRate: Number(ct.extra_hour_rate || 0),
        image: ct.image_url || 'https://images.unsplash.com/photo-1549399542-7e3f8b79c341?auto=format&fit=crop&w=400&q=80'
      };
    });
    if (Object.keys(nextFleets).length > 0) {
      FLEET_TYPES = nextFleets;
      if (!FLEET_TYPES[state.cab.selectedFleet]) {
        state.cab.selectedFleet = Object.keys(FLEET_TYPES)[0];
      }
    }
  }

  // Update Cab Booking filter pills
  const pillsContainer = document.getElementById('rental-filter-pills');
  if (pillsContainer) {
    const activeCat = activeRentalFilter || 'all';
    const pillsHtml = [
      `<button type="button" class="rental-filter-pill ${activeCat === 'all' ? 'active' : ''}" data-category="all" onclick="filterRentalCategory('all', this)">All Cabs</button>`,
      ...activeTypes.map(ct => {
        const key = String(ct.category_key || '').toLowerCase().trim();
        return `<button type="button" class="rental-filter-pill ${activeCat === key ? 'active' : ''}" data-category="${key}" onclick="filterRentalCategory('${key}', this)">${ct.name}</button>`;
      })
    ].join('');
    pillsContainer.innerHTML = pillsHtml;
  }

  // Update Manual, Edit Booking, and Booking Type Car Type dropdowns
  ['add-cab-type', 'edit-cab-type'].forEach(selectId => {
    const select = document.getElementById(selectId);
    if (!select) return;
    const prevVal = select.value;
    select.innerHTML = '<option value="">-- Auto / Unspecified --</option>' +
      activeTypes.map(ct => {
        const key = String(ct.category_key || '').toLowerCase().trim();
        return `<option value="${key}">${ct.name}</option>`;
      }).join('');
    if (prevVal) {
      if (![...select.options].some(o => o.value === prevVal)) {
        const extraOpt = document.createElement('option');
        extraOpt.value = prevVal;
        extraOpt.textContent = prevVal.toUpperCase();
        select.appendChild(extraOpt);
      }
      select.value = prevVal;
    }
  });

  document.querySelectorAll('.booking-type-car-select').forEach(select => {
    const prevVal = select.value;
    select.innerHTML = '<option value="">-- Any / All Car Types --</option>' +
      activeTypes.map(ct => {
        const key = String(ct.category_key || '').toLowerCase().trim();
        return `<option value="${key}">${ct.name}</option>`;
      }).join('');
    if (prevVal) {
      if (![...select.options].some(o => o.value === prevVal)) {
        const extraOpt = document.createElement('option');
        extraOpt.value = prevVal;
        extraOpt.textContent = prevVal.toUpperCase();
        select.appendChild(extraOpt);
      }
      select.value = prevVal;
    }
  });

  if (typeof renderRentalVehicles === 'function' && document.getElementById('rental-vehicles-grid')) {
    renderRentalVehicles(activeRentalFilter, activeRentalSort);
  }

  if (typeof window.refreshAdminRouteFareDisplays === 'function') {
    window.refreshAdminRouteFareDisplays();
  }
};

// ========================================================
// REAL-TIME LOCATION & ROUTE SYNCHRONIZATION
// ========================================================
window.syncAllLocationDropdowns = async function (locationsList) {
  let locs = locationsList;
  if (locs && !Array.isArray(locs) && Array.isArray(locs.locations)) {
    locs = locs.locations;
  }
  if (!locs) {
    try {
      const res = await fetch('/api/locations');
      const data = await res.json();
      if (data && data.success && Array.isArray(data.locations)) {
        locs = data.locations;
      }
    } catch (err) {
      console.warn('Sync /api/locations error:', err);
    }
  }

  if (!Array.isArray(locs)) return;
  window.SERVICE_LOCATIONS = locs;

  // 1. Update mutable CITY_DATABASE
  locs.forEach(loc => {
    if (!loc || !loc.name) return;
    const cleanKey = loc.name.toLowerCase().trim();
    const slugKey = loc.name.toLowerCase().replace(/[^a-z0-9]/g, '');
    const entry = {
      name: loc.name,
      state: loc.state || '',
      lat: parseFloat(loc.latitude) || 22.5726,
      lng: parseFloat(loc.longitude) || 88.3639
    };
    CITY_DATABASE[cleanKey] = entry;
    CITY_DATABASE[slugKey] = entry;
  });

  // 2. Update #cities-datalist
  const datalist = document.getElementById('cities-datalist');
  if (datalist) {
    datalist.innerHTML = '';
    locs.filter(l => (l.is_active == 1 || l.is_active === true || l.is_active === '1')).forEach(l => {
      const opt1 = document.createElement('option');
      opt1.value = `${l.name}, ${l.state}`;
      opt1.textContent = l.name;
      datalist.appendChild(opt1);

      const opt2 = document.createElement('option');
      opt2.value = l.name;
      opt2.textContent = l.state;
      datalist.appendChild(opt2);
    });
  }

  // 3. Update #route-cities-list
  const routeDatalist = document.getElementById('route-cities-list');
  if (routeDatalist) {
    routeDatalist.innerHTML = '';
    locs.forEach(l => {
      const opt = document.createElement('option');
      opt.value = l.name;
      routeDatalist.appendChild(opt);
    });
  }

  // 4. Update legacy hidden selects (#cab-from-city, #cab-to-city)
  ['cab-from-city', 'cab-to-city'].forEach(id => {
    const sel = document.getElementById(id);
    if (sel) {
      const currentVal = sel.value;
      sel.innerHTML = '<option value="">Select City</option>';
      locs.filter(l => (l.is_active == 1 || l.is_active === true || l.is_active === '1')).forEach(l => {
        const opt = document.createElement('option');
        opt.value = l.name.toLowerCase().trim();
        opt.textContent = l.name;
        if (opt.value === currentVal) opt.selected = true;
        sel.appendChild(opt);
      });
      if (!currentVal) {
        sel.value = '';
      } else if (sel.value !== currentVal) {
        const extraOpt = document.createElement('option');
        extraOpt.value = currentVal;
        extraOpt.textContent = currentVal.replace(/\b\w/g, c => c.toUpperCase());
        extraOpt.selected = true;
        sel.appendChild(extraOpt);
      }
    }
  });

  // 5. Update Admin Manual Booking selects (#add-from-city, #add-to-city)
  ['add-from-city', 'add-to-city'].forEach(id => {
    const sel = document.getElementById(id);
    if (sel) {
      const currentVal = sel.value;
      sel.innerHTML = '<option value="">Select City</option>';
      locs.filter(l => (l.is_active == 1 || l.is_active === true || l.is_active === '1')).forEach(l => {
        const opt = document.createElement('option');
        opt.value = l.name;
        opt.textContent = `${l.name}, ${l.state}`;
        if (opt.value === currentVal) opt.selected = true;
        sel.appendChild(opt);
      });
    }
  });

  // Re-render any visible dropdowns
  document.querySelectorAll('.city-picker-dropdown').forEach(dd => {
    if (dd.style.display === 'block') {
      const inputId = dd.id.replace('dropdown-', '');
      renderCityPickerDropdown(inputId, '');
    }
  });
};

window.swapRentalCities = function () {
  if (isCabRouteLocked()) {
    notifyCabRouteLocked();
    return;
  }
  const fromInput = document.getElementById('rental-from-city');
  const toInput = document.getElementById('rental-to-city');
  if (fromInput && toInput) {
    const tmp = fromInput.value;
    const tmpLat = fromInput.dataset?.lat;
    const tmpLng = fromInput.dataset?.lng;
    fromInput.value = toInput.value;
    if (toInput.dataset?.lat && toInput.dataset?.lng) {
      fromInput.dataset.lat = toInput.dataset.lat;
      fromInput.dataset.lng = toInput.dataset.lng;
    } else if (fromInput.dataset) {
      delete fromInput.dataset.lat;
      delete fromInput.dataset.lng;
    }
    toInput.value = tmp;
    if (tmpLat && tmpLng) {
      toInput.dataset.lat = tmpLat;
      toInput.dataset.lng = tmpLng;
    } else if (toInput.dataset) {
      delete toInput.dataset.lat;
      delete toInput.dataset.lng;
    }
    syncRentalFromCity(fromInput.value);
    syncRentalToCity(toInput.value);
  }
};

window.syncRentalDate = function (val) {
  const hiddenDate = document.getElementById('cab-pickup-date');
  if (hiddenDate) hiddenDate.value = val;
  updateRouteRecapTexts();
};

window.syncRentalTime = function (val) {
  const hiddenTime = document.getElementById('cab-pickup-time');
  if (hiddenTime) hiddenTime.value = val;
  updateRouteRecapTexts();
};

window.calculateTripDuration = function () {
  const pDateVal = document.getElementById('rental-rt-pickup-date')?.value;
  const rDateVal = document.getElementById('rental-rt-return-date')?.value;
  const pill = document.getElementById('rental-rt-duration-pill');
  if (pDateVal && rDateVal && pill) {
    const d1 = new Date(pDateVal);
    const d2 = new Date(rDateVal);
    const diffTime = d2 - d1;
    const diffDays = Math.max(1, Math.ceil(diffTime / (1000 * 60 * 60 * 24)));
    pill.textContent = `Trip Duration: ${diffDays} Day${diffDays > 1 ? 's' : ''}`;
  }
};

window.toggleAirportDirection = function (dir, options = {}) {
  if (isCabRouteLocked() && !options.internal) {
    const prevDir = state.cab.lockedRoute?.airportDirection || 'pickup';
    const prevRadio = document.querySelector(`input[name="airport_direction"][value="${prevDir}"]`);
    if (prevRadio) prevRadio.checked = true;
    notifyCabRouteLocked();
    return;
  }
  const l1 = document.getElementById('rental-airport-label-1');
  const l2 = document.getElementById('rental-airport-label-2');
  if (dir === 'pickup') {
    if (l1) l1.textContent = 'AIRPORT / TERMINAL';
    if (l2) l2.textContent = 'DESTINATION ADDRESS';
  } else {
    if (l1) l1.textContent = 'AIRPORT / STATION / TERMINAL';
    if (l2) l2.textContent = 'PICKUP CITY / ADDRESS';
  }
  updateRentalRouteStats();
};

function updateRentalRouteStats() {
  if (isCabRouteLocked()) {
    updateRouteRecapTexts();
    updateTotalCabFare();
    return;
  }

  let from = '';
  let to = '';

  if (state.cab.tripType === 'oneway') {
    const rawFrom = document.getElementById('rental-from-city')?.value?.split(',')[0].trim().toLowerCase().replace(/[^a-z0-9]/g, '') || '';
    const rawTo = document.getElementById('rental-to-city')?.value?.split(',')[0].trim().toLowerCase().replace(/[^a-z0-9]/g, '') || '';
    from = rawFrom;
    to = rawTo;
    state.cab.fromCity = from;
    state.cab.toCity = to;
  } else if (state.cab.tripType === 'roundtrip') {
    from = document.getElementById('rental-rt-from')?.value?.split(',')[0].trim().toLowerCase().replace(/[^a-z0-9]/g, '') || '';
    to = document.getElementById('rental-rt-to')?.value?.split(',')[0].trim().toLowerCase().replace(/[^a-z0-9]/g, '') || '';
    state.cab.fromCity = from;
    state.cab.toCity = to;
  } else if (state.cab.tripType === 'local') {
    from = document.getElementById('rental-local-city')?.value?.split(',')[0].trim().toLowerCase().replace(/[^a-z0-9]/g, '') || '';
    to = from ? `${from}_local` : '';
    state.cab.fromCity = from;
    state.cab.toCity = to;
  } else if (state.cab.tripType === 'airport') {
    const dir = document.querySelector('input[name="airport_direction"]:checked')?.value || 'pickup';
    const aptRaw = document.getElementById('rental-airport-name')?.value || '';
    const aptCity = (aptRaw.includes(',') ? aptRaw.split(',').pop() : aptRaw).trim().toLowerCase().replace(/[^a-z0-9]/g, '') || '';
    const addrCity = (document.getElementById('rental-airport-address')?.value || '').split(',')[0].trim().toLowerCase().replace(/[^a-z0-9]/g, '') || aptCity;
    from = dir === 'pickup' ? aptCity : addrCity;
    to = dir === 'pickup' ? addrCity : aptCity;
    state.cab.fromCity = from;
    state.cab.toCity = to;
  }

  const currentSig = routePointsSignature(readRawRouteSnapshot());
  if (currentSig !== lastRouteStatsSignature) {
    lastRouteStatsSignature = currentSig;
    mintLocationRequestId('route_stats');
  }

  if (!from || !to) {
    state.cab.distance = 0;
    state.cab.travelTime = '';
    state.cab.tollEstimate = 0;
    updateRouteRecapTexts();
    updateTotalCabFare();
    return;
  }

  const ALIAS_MAP = {
    'berhampore': 'baharampur',
    'berhampur': 'baharampur',
    'baharampur': 'berhampore',
    'calcutta': 'kolkata',
    'dighabeach': 'digha',
    'newdigha': 'digha',
    'olddigha': 'digha',
    'burdwan': 'bardhaman',
    'santiniketan': 'bolpur',
    'bangalore': 'bengaluru',
    'bombay': 'mumbai',
    'madras': 'chennai',
    'panaji': 'goa',
    'panjim': 'goa'
  };

  const routeKey = `${from}-${to}`;
  const aliasKey = `${ALIAS_MAP[from] || from}-${ALIAS_MAP[to] || to}`;
  const reverseKey = `${to}-${from}`;
  const reverseAliasKey = `${ALIAS_MAP[to] || to}-${ALIAS_MAP[from] || from}`;

  let route = ROUTE_MATRIX[routeKey] || ROUTE_MATRIX[aliasKey] || ROUTE_MATRIX[reverseKey] || ROUTE_MATRIX[reverseAliasKey];

  if (!route) {
    // Dynamic distance calculation based on coordinates if available
    const c1 = CITY_DATABASE[from] || CITY_DATABASE[ALIAS_MAP[from]];
    const c2 = CITY_DATABASE[to] || CITY_DATABASE[ALIAS_MAP[to]];
    if (c1 && c2) {
      const rad = Math.PI / 180;
      const dLat = (c2.lat - c1.lat) * rad;
      const dLng = (c2.lng - c1.lng) * rad;
      const a = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(c1.lat * rad) * Math.cos(c2.lat * rad) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
      const c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
      const straightKm = Math.round(6371 * c);
      const roadKm = Math.round(straightKm * 1.25);
      const roadDist = Math.max(roadKm, 25);
      const totalMins = Math.max(20, Math.round((roadDist / 45) * 60));
      const hours = Math.floor(totalMins / 60);
      const mins = totalMins % 60;
      const timeStr = hours > 0 ? (mins > 0 ? `${hours}h ${mins}m` : `${hours}h`) : `${mins}m`;
      route = { dist: roadDist, time: timeStr, toll: Math.round(roadDist * 0.9) };
    } else {
      route = { dist: 0, time: '', toll: 0 };
    }
  }

  state.cab.distance = route.dist;
  state.cab.travelTime = route.time;
  state.cab.tollEstimate = route.toll;

  updateRouteRecapTexts();
  updateTotalCabFare();

  // Server-side route + price calculation (single source of truth, P1-2)
  refreshCabQuote();
}

// ------------------------------------------------------------------
// Server-quoted pricing (P1-2).
//
// The browser no longer decides what a trip costs. It asks
// /api/routes/calculate for the same itemisation the booking endpoint will
// charge (base, tolls, add-ons, coupon) and renders those numbers. If the
// server cannot measure the route it says so, and no fare is shown.
// ------------------------------------------------------------------
function readInputCoords(el) {
  if (!el) return null;
  const lat = parseFloat(el.dataset.lat);
  const lng = parseFloat(el.dataset.lng);
  if (!Number.isFinite(lat) || !Number.isFinite(lng)) return null;
  return { lat, lng };
}

function cabQuoteParams() {
  const snap = getEffectiveRouteSnapshot();
  const tripType = snap.tripType || state.cab.tripType || 'oneway';
  const params = new URLSearchParams();

  let from = '';
  let to = '';

  if (tripType === 'local') {
    from = snap.fromText || '';
    to = from;
    params.set('local_package', snap.localPackage || '8_80');
  } else if (tripType === 'roundtrip' || tripType === 'oneway') {
    from = snap.fromText || '';
    to = snap.toText || '';
  } else if (tripType === 'airport') {
    const dir = snap.airportDirection || 'pickup';
    const apt = snap.airportName || snap.fromText || 'Airport';
    const city = snap.airportAddress || snap.toText || 'City Area';
    from = dir === 'pickup' ? city : apt;
    to = dir === 'pickup' ? apt : city;
    params.set('airport_type', dir);
  }

  if (!from || !to) return null;

  if (!state.cab.locationRequestId) {
    mintLocationRequestId('quote');
  }

  params.set('from', from);
  params.set('to', to);
  params.set('trip_type', tripType);
  params.set('location_request_id', String(state.cab.locationRequestId));

  // When both ends came from a suggestion (or are frozen on routeLock) we know their exact coordinates
  if (tripType === 'oneway' || tripType === 'roundtrip') {
    if (snap.fromLat != null && snap.fromLng != null && Number.isFinite(Number(snap.fromLat)) && Number.isFinite(Number(snap.fromLng))) {
      params.set('from_lat', String(snap.fromLat));
      params.set('from_lng', String(snap.fromLng));
    }
    if (snap.toLat != null && snap.toLng != null && Number.isFinite(Number(snap.toLat)) && Number.isFinite(Number(snap.toLng))) {
      params.set('to_lat', String(snap.toLat));
      params.set('to_lng', String(snap.toLng));
    }
  }

  params.set('fleet', state.cab.selectedFleet || 'suv');
  params.set('include_tolls', state.cab.includeTolls ? '1' : '0');
  if (state.cab.petFriendly) params.set('pet_friendly', '1');
  if (state.cab.nightAllowance) params.set('night_allowance', '1');
  if (state.cab.luggageCarrier) params.set('luggage_carrier', '1');
  if (state.cab.actualDistanceKm !== null && state.cab.actualDistanceKm !== '' && !isNaN(Number(state.cab.actualDistanceKm))) {
    params.set('actual_km', String(Math.max(0, parseInt(state.cab.actualDistanceKm, 10))));
  }
  if (Array.isArray(state.cab.selectedPriceFields) && state.cab.selectedPriceFields.length > 0) {
    state.cab.selectedPriceFields.forEach(k => params.append('selected_price_fields[]', String(k)));
  }
  if (state.cab.appliedCoupon) params.set('coupon', state.cab.appliedCoupon);
  if (state.cab.disableAutoCoupon) params.set('disable_auto_coupon', '1');

  return params;
}

let cabActualKmTimer = null;
window.onCabActualKmInput = function () {
  const input = document.getElementById('cab-actual-km-input');
  const raw = input ? input.value.trim() : '';
  state.cab.actualDistanceKm = raw !== '' ? Math.max(0, parseInt(raw, 10) || 0) : null;
  if (cabActualKmTimer) clearTimeout(cabActualKmTimer);
  cabActualKmTimer = setTimeout(() => {
    refreshCabQuote();
  }, 180);
};

window.toggleCabPriceField = function (fieldKey, checked) {
  const current = new Set(Array.isArray(state.cab.selectedPriceFields) ? state.cab.selectedPriceFields : []);
  if (checked) current.add(String(fieldKey));
  else current.delete(String(fieldKey));
  state.cab.selectedPriceFields = Array.from(current);
  refreshCabQuote();
};

window.renderCabPriceFields = function (availableFields) {
  const wrapper = document.getElementById('cab-price-fields-wrapper');
  if (!wrapper) return;
  const list = Array.isArray(availableFields) ? availableFields : [];
  if (list.length === 0) {
    wrapper.style.display = 'none';
    wrapper.innerHTML = '';
    return;
  }
  const selected = new Set((state.cab.selectedPriceFields || []).map(String));
  wrapper.style.display = 'block';
  wrapper.innerHTML = `
    <label class="rental-field-label" style="margin-bottom:8px;">Route &amp; Booking Type Additional Charges</label>
    <div class="addons-group">
      ${list.map(pf => {
    const modeLabel = pf.price_mode === 'per_km'
      ? `₹${pf.price_amount}/km`
      : (pf.price_mode === 'percentage' ? `${pf.price_amount}%` : `₹${pf.price_amount}`);
    const amtText = `+₹${Math.round(Number(pf.computed_amount || 0)).toLocaleString('en-IN')}`;
    if (pf.charge_behavior === 'auto') {
      return `
            <div class="addon-item" style="background:#f8fafc;">
              <div class="addon-label">
                <input type="checkbox" checked disabled>
                <span>${escapeHtml(pf.label)} <small style="color:#64748b;">(${escapeHtml(modeLabel)} &bull; Auto-added)</small></span>
              </div>
              <span class="addon-price">${amtText}</span>
            </div>
          `;
    }
    const isChecked = selected.has(String(pf.field_key)) || selected.has(String(pf.id)) || Boolean(pf.applied);
    return `
          <label class="addon-item">
            <div class="addon-label">
              <input type="checkbox" ${isChecked ? 'checked' : ''} onchange="toggleCabPriceField('${escapeHtml(pf.field_key)}', this.checked)">
              <span>${escapeHtml(pf.label)} <small style="color:#64748b;">(${escapeHtml(modeLabel)} &bull; Optional)</small></span>
            </div>
            <span class="addon-price">${amtText}</span>
          </label>
        `;
  }).join('')}
    </div>
  `;
};

let cabQuoteRequestId = 0;

async function refreshCabQuote() {
  const params = cabQuoteParams();

  if (!params) {
    if (!isCabRouteLocked()) {
      state.cab.serverQuote = null;
      state.cab.quoteError = null;
    }
    return;
  }

  const requestId = ++cabQuoteRequestId;
  const expectedLocReqId = Number(state.cab.locationRequestId || 0);
  const snapAtStart = getEffectiveRouteSnapshot();
  const expectedSig = routePointsSignature(snapAtStart);
  params.set('request_id', String(requestId));

  try {
    const res = await fetch('/api/routes/calculate?' + params.toString());
    const data = await res.json();

    // A later request or location change supersedes this one (stale responses must not mutate location or fare).
    if (requestId !== cabQuoteRequestId) return;
    if (Number(state.cab.locationRequestId || 0) !== expectedLocReqId) return;
    if (data && data.location_request_id != null && String(data.location_request_id) !== String(expectedLocReqId)) return;
    if (expectedSig && routePointsSignature(getEffectiveRouteSnapshot()) !== expectedSig) return;

    if (data && data.success) {
      state.cab.serverQuote = data;
      state.cab.quoteError = null;

      if (data.route) {
        state.cab.distance = data.route.distance_km;
        state.cab.travelTime = data.route.estimated_time;
        state.cab.tollEstimate = data.route.base_toll;

        // Ground resolved endpoint coordinates onto the locked snapshot & inputs so later refreshes hit identical coordinates
        if (isCabRouteLocked() && state.cab.lockedRoute) {
          if (state.cab.lockedRoute.fromLat == null && data.route.from_lat != null) {
            state.cab.lockedRoute.fromLat = Number(data.route.from_lat);
            state.cab.lockedRoute.fromLng = Number(data.route.from_lng);
          }
          if (state.cab.lockedRoute.toLat == null && data.route.to_lat != null) {
            state.cab.lockedRoute.toLat = Number(data.route.to_lat);
            state.cab.lockedRoute.toLng = Number(data.route.to_lng);
          }
          state.cab.lockedRoute.distance = Number(data.route.distance_km || state.cab.distance || 0);
          state.cab.lockedRoute.travelTime = data.route.estimated_time || state.cab.travelTime || '';
          state.cab.lockedRoute.tollEstimate = Number(data.route.base_toll || state.cab.tollEstimate || 0);
          state.cab.lockedRoute.quoteSnapshot = data;
          restoreLockedRouteInputsFromState();
        }
        updateRouteRecapTexts();
      } else if (isCabRouteLocked() && state.cab.lockedRoute) {
        state.cab.lockedRoute.quoteSnapshot = data;
      }
      if (typeof window.renderCabPriceFields === 'function') {
        const pfList = (data.quote && Array.isArray(data.quote.available_price_fields))
          ? data.quote.available_price_fields
          : (Array.isArray(data.available_price_fields) ? data.available_price_fields : []);
        window.renderCabPriceFields(pfList);
      }
      if (typeof syncBeyondRegionNoticeUi === 'function') syncBeyondRegionNoticeUi();

      // The coupon may have been rejected by the server, OR an auto-apply promotion may be active.
      const qCoupon = data.quote && data.quote.coupon;
      if (state.cab.appliedCoupon && qCoupon && !qCoupon.applied) {
        state.cab.appliedCoupon = null;
        const msgEl = document.getElementById('coupon-msg');
        if (msgEl) {
          msgEl.textContent = '❌ ' + (qCoupon.message || 'Coupon could not be applied.');
          msgEl.style.color = '#dc2626';
          msgEl.style.display = 'block';
        }
      }

      const msgEl = document.getElementById('coupon-msg');
      const clearBtn = document.getElementById('clear-coupon-btn');
      const couponIn = document.getElementById('cab-coupon-input');
      if (qCoupon && qCoupon.applied) {
        if (msgEl) {
          msgEl.textContent = qCoupon.auto_applied
            ? `⚡ Auto-applied ${qCoupon.code}${qCoupon.title ? ' (' + qCoupon.title + ')' : ''} — ₹${Number(qCoupon.discount).toLocaleString('en-IN')} off.`
            : `🎉 Coupon ${qCoupon.code} applied — ₹${Number(qCoupon.discount).toLocaleString('en-IN')} off.`;
          msgEl.style.color = '#16a34a';
          msgEl.style.display = 'block';
        }
        if (couponIn && qCoupon.auto_applied && !state.cab.appliedCoupon) {
          couponIn.value = qCoupon.code;
          state.cab.lastAutoCouponCode = qCoupon.code;
        } else if (!qCoupon.auto_applied) {
          state.cab.lastAutoCouponCode = null;
        }
        if (clearBtn) clearBtn.style.display = 'inline-flex';
      } else {
        if (clearBtn) clearBtn.style.display = 'none';
        if (couponIn && !state.cab.appliedCoupon && state.cab.lastAutoCouponCode && couponIn.value.trim().toUpperCase() === state.cab.lastAutoCouponCode) {
          couponIn.value = '';
        }
        state.cab.lastAutoCouponCode = null;
        if (msgEl && !state.cab.appliedCoupon && (!qCoupon || !qCoupon.message)) {
          msgEl.style.display = 'none';
        }
      }

      if (typeof window.renderCabCheckoutOffers === 'function') {
        const promoList = (data.quote && Array.isArray(data.quote.available_promotions))
          ? data.quote.available_promotions
          : (Array.isArray(data.available_promotions) ? data.available_promotions : []);
        window.renderCabCheckoutOffers(promoList, qCoupon || null);
      }
    } else {
      const keepLockedQuote = isCabRouteLocked()
        && state.cab.lockedRoute?.quoteSnapshot
        && Number(state.cab.lockedRoute.locationRequestId) === expectedLocReqId
        && !state.cab.appliedCoupon;
      if (!keepLockedQuote) {
        state.cab.serverQuote = null;
      }
      state.cab.quoteError = (data && data.message) || 'We could not price this trip.';
      const msgEl = document.getElementById('coupon-msg');
      if (msgEl && state.cab.appliedCoupon) {
        msgEl.textContent = '❌ ' + state.cab.quoteError;
        msgEl.style.color = '#dc2626';
      }
    }
  } catch (err) {
    if (requestId === cabQuoteRequestId && Number(state.cab.locationRequestId || 0) === expectedLocReqId) {
      const keepLockedQuote = isCabRouteLocked()
        && state.cab.lockedRoute?.quoteSnapshot
        && Number(state.cab.lockedRoute.locationRequestId) === expectedLocReqId;
      if (!keepLockedQuote) {
        state.cab.serverQuote = null;
      }
    }
  }

  if (state.cab.currentStep === 2) {
    renderRentalVehicles(activeRentalFilter, activeRentalSort);
  } else if (state.cab.currentStep === 3) {
    updateTotalCabFare();
  }
}

function serverFleetTotal(fleetKey) {
  const breakdown = state.cab.serverQuote && state.cab.serverQuote.itemized_breakdown;

  if (breakdown && breakdown[fleetKey] && typeof breakdown[fleetKey].total === 'number') {
    return breakdown[fleetKey].total;
  }

  return null;
}

// Resolve optional preferred/specific car type configured under a Route, Local Package, Airport Hub, or Booking Type rule
function resolvePreferredCarTypeForBooking(overrides = {}) {
  const tripType = (overrides.tripType || state.cab.tripType || 'oneway').toLowerCase();
  let preferred = '';

  if (tripType === 'oneway' || tripType === 'roundtrip') {
    const fromVal = (overrides.fromCity ?? (tripType === 'roundtrip'
      ? document.getElementById('rental-rt-from')?.value
      : document.getElementById('rental-from-city')?.value) ?? '').split(',')[0].trim().toLowerCase();
    const toVal = (overrides.toCity ?? (tripType === 'roundtrip'
      ? document.getElementById('rental-rt-to')?.value
      : document.getElementById('rental-to-city')?.value) ?? '').split(',')[0].trim().toLowerCase();

    if (fromVal && toVal && Array.isArray(window.INITIAL_CAB_ROUTES)) {
      const route = window.INITIAL_CAB_ROUTES.find(r =>
        r && r.is_active !== false && r.is_active !== 0 &&
        String(r.from_city || '').trim().toLowerCase() === fromVal &&
        String(r.to_city || '').trim().toLowerCase() === toVal
      );
      if (route && route.default_car_type) {
        preferred = String(route.default_car_type).trim().toLowerCase();
      }
    }
  } else if (tripType === 'local') {
    const pkgCode = (overrides.localPackage ?? document.getElementById('rental-local-package')?.value ?? '').trim();
    if (pkgCode && Array.isArray(window.INITIAL_LOCAL_PACKAGES)) {
      const pkg = window.INITIAL_LOCAL_PACKAGES.find(p =>
        p && p.is_active !== false && p.is_active !== 0 &&
        String(p.package_code || '').trim() === pkgCode
      );
      if (pkg && pkg.default_car_type) {
        preferred = String(pkg.default_car_type).trim().toLowerCase();
      }
    }
  } else if (tripType === 'airport') {
    const airportText = (overrides.airportText ?? document.getElementById('rental-airport-name')?.value ?? '').trim().toLowerCase();
    if (airportText && Array.isArray(window.INITIAL_AIRPORT_HUBS)) {
      const hub = window.INITIAL_AIRPORT_HUBS.find(a => {
        if (!a || a.is_active === false || a.is_active === 0) return false;
        const code = String(a.iata_code || '').trim().toLowerCase();
        const name = String(a.airport_name || '').trim().toLowerCase();
        const city = String(a.city || '').trim().toLowerCase();
        return (code && airportText.includes(code)) ||
          (name && airportText.includes(name)) ||
          (city && airportText.includes(city));
      });
      if (hub && hub.default_car_type) {
        preferred = String(hub.default_car_type).trim().toLowerCase();
      }
    }
  }

  if (!preferred && window.PLATFORM_SETTINGS) {
    const ruleVal = window.PLATFORM_SETTINGS[`default_car_type_${tripType}`];
    if (ruleVal) preferred = String(ruleVal).trim().toLowerCase();
  }

  if (preferred && (overrides.allowUnknown || FLEET_TYPES[preferred])) {
    return preferred;
  }
  return '';
}

// Explore Cabs Validation & Results Navigation
window.exploreCabs = function () {
  const tripType = state.cab.tripType || 'oneway';

  if (tripType === 'oneway') {
    const fromVal = document.getElementById('rental-from-city')?.value.trim();
    const toVal = document.getElementById('rental-to-city')?.value.trim();
    if (!fromVal) {
      showToast('Please enter a Pickup City / Location.', 'warning');
      document.getElementById('rental-from-city')?.focus();
      return;
    }
    if (!toVal) {
      showToast('Please enter a Destination City / Location.', 'warning');
      document.getElementById('rental-to-city')?.focus();
      return;
    }
    if (fromVal.toLowerCase() === toVal.toLowerCase()) {
      showToast('Pickup and Destination cannot be identical for One Way trips.', 'warning');
      return;
    }
    if (!isCabRouteLocked()) {
      syncRentalFromCity(fromVal);
      syncRentalToCity(toVal);
    }
  } else if (tripType === 'roundtrip') {
    const rtFrom = document.getElementById('rental-rt-from')?.value.trim();
    const rtTo = document.getElementById('rental-rt-to')?.value.trim();
    if (!rtFrom || !rtTo) {
      showToast('Please specify both Pickup and Destination for Round Trip.', 'warning');
      return;
    }
  } else if (tripType === 'local') {
    const localCity = document.getElementById('rental-local-city')?.value.trim();
    if (!localCity) {
      showToast('Please select a City for Local Rental.', 'warning');
      return;
    }
  } else if (tripType === 'airport') {
    const aptName = document.getElementById('rental-airport-name')?.value.trim();
    const aptAddr = document.getElementById('rental-airport-address')?.value.trim();
    if (!aptName || !aptAddr) {
      showToast('Please specify both Airport/Terminal and City Address.', 'warning');
      return;
    }
  }

  // Apply optional specific Car Type configured for this booking type/route/package/hub
  const preferredCarType = resolvePreferredCarTypeForBooking();
  if (preferredCarType) {
    state.cab.selectedFleet = preferredCarType;
    activeRentalFilter = preferredCarType;
  } else {
    activeRentalFilter = 'all';
  }
  document.querySelectorAll('#rental-filter-pills .rental-filter-pill').forEach(p => {
    p.classList.toggle('active', (p.dataset.category || '') === activeRentalFilter);
  });

  // Compute route stats cleanly if unlocked, then lock location points & request ID while fares are shown
  if (!isCabRouteLocked()) {
    updateRentalRouteStats();
    window.lockCabRoute({ mintNew: !state.cab.locationRequestId, reason: 'explore_cabs' });
  }
  renderRentalVehicles(activeRentalFilter, activeRentalSort);

  // Advance to Step 2
  goToCabStep(2);

  // Smooth scroll down to comparison grid
  const s2 = document.getElementById('cab-step-2');
  if (s2) {
    s2.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
};

// Render Vehicles Comparison Cards
window.renderRentalVehicles = function (filterCat = 'all', sortBy = 'recommended') {
  const grid = document.getElementById('rental-vehicles-grid');
  if (!grid) return;

  activeRentalFilter = filterCat;
  activeRentalSort = sortBy;

  let dist = Number(state.cab.distance || 0);
  if (state.cab.tripType === 'roundtrip') dist = dist * 2;
  if (state.cab.tripType === 'local') {
    const pkg = document.getElementById('rental-local-package')?.value || '8_80';
    dist = pkg === '4_40' ? 40 : (pkg === '8_80' ? 80 : (pkg === '10_100' ? 100 : 120));
  }

  const itemMap = (state.cab.serverQuote && state.cab.serverQuote.itemized_breakdown) || {};

  let fleets = Object.entries(FLEET_TYPES).map(([key, f]) => {
    // Prefer the server's itemised quote for this fleet; only compute a client
    // preview if a valid positive route distance already exists.
    const serverItem = itemMap[key] || null;
    const quotedTotal = serverItem && typeof serverItem.total === 'number' ? serverItem.total : serverFleetTotal(key);

    let baseFare = dist > 0 ? Math.round((f.baseFareMin || 0) + (dist * f.ratePerKm)) : 0;
    let tollFare = state.cab.includeTolls ? Number(state.cab.tollEstimate || 0) : 0;
    if (state.cab.tripType === 'roundtrip') tollFare = Math.round(tollFare * 1.8);
    if (state.cab.tripType === 'local') tollFare = 0;
    const hasCalculatedTotal = quotedTotal !== null || dist > 0;
    let totalFare = quotedTotal !== null ? quotedTotal : (dist > 0 ? (baseFare + tollFare) : null);
    const bookedKmDisplay = serverItem && serverItem.booked_distance_km != null ? serverItem.booked_distance_km : dist;
    const extraKmDisplay = serverItem && serverItem.extra_km_rate != null ? serverItem.extra_km_rate : f.extraKm;
    const promoDiscount = serverItem && Number(serverItem.discount_fare || 0) > 0 ? Math.round(Number(serverItem.discount_fare)) : 0;
    const promoSubtotal = serverItem && Number(serverItem.subtotal || 0) > 0 ? Math.round(Number(serverItem.subtotal)) : null;
    const promoCouponCode = serverItem && serverItem.coupon && serverItem.coupon.applied ? serverItem.coupon.code : '';
    const promoAuto = Boolean(serverItem && serverItem.coupon && serverItem.coupon.auto_applied);

    return {
      key,
      ...f,
      bookedKmDisplay,
      extraKmDisplay,
      calculatedBase: baseFare,
      calculatedToll: tollFare,
      totalFare,
      hasCalculatedTotal,
      promoDiscount,
      promoSubtotal,
      promoCouponCode,
      promoAuto
    };
  });

  // Render Step 2 active promo summary banner when promotions apply or are eligible
  const step2PromoBanner = document.getElementById('step2-available-promos-banner');
  if (step2PromoBanner) {
    const promos = (state.cab.serverQuote && state.cab.serverQuote.quote && Array.isArray(state.cab.serverQuote.quote.available_promotions))
      ? state.cab.serverQuote.quote.available_promotions
      : (state.cab.serverQuote && Array.isArray(state.cab.serverQuote.available_promotions) ? state.cab.serverQuote.available_promotions : []);
    if (promos.length > 0) {
      const chips = promos.slice(0, 4).map(p => {
        const amtTxt = p.type === 'percentage' ? `${p.value}% OFF` : `₹${Math.round(p.value)} OFF`;
        return `<span style="display:inline-flex; align-items:center; gap:4px; background:#ffffff; border:1px solid #86efac; border-radius:6px; padding:3px 8px; font-weight:700; color:#15803d;"><code>${escapeHtml(p.code)}</code> &bull; ${escapeHtml(amtTxt)}${p.auto_apply ? ' <span style="background:#fef3c7; color:#92400e; padding:0 4px; border-radius:3px; font-size:9.5px;">AUTO</span>' : ''}</span>`;
      }).join(' ');
      step2PromoBanner.style.display = 'flex';
      step2PromoBanner.style.flexWrap = 'wrap';
      step2PromoBanner.style.alignItems = 'center';
      step2PromoBanner.style.gap = '8px';
      step2PromoBanner.innerHTML = `<span style="font-weight:800; color:#15803d;">🏷️ Available Promotions on Checkout:</span> ${chips}`;
    } else {
      step2PromoBanner.style.display = 'none';
      step2PromoBanner.innerHTML = '';
    }
  }

  // Filter by Category
  if (filterCat !== 'all') {
    fleets = fleets.filter(f => f.category === filterCat);
  }

  // Sort
  if (sortBy === 'price_low') {
    fleets.sort((a, b) => a.totalFare - b.totalFare);
  } else if (sortBy === 'capacity_high') {
    fleets.sort((a, b) => parseInt(b.seats) - parseInt(a.seats));
  }

  // Render Cards HTML
  grid.innerHTML = fleets.map(f => `
      <article class="rental-vehicle-card">
        <div class="rental-vehicle-media">
          <img src="${f.image}" alt="${f.name}" class="rental-vehicle-img" loading="lazy" decoding="async">
          <span class="rental-category-badge rental-category-badge--overlay">${f.badge}</span>
        </div>
        <div class="rental-vehicle-body">
          <div class="rental-vehicle-head">
            <h3 class="rental-vehicle-name">${f.name}</h3>
          </div>
          <p class="rental-vehicle-models">${f.models} or similar</p>
          <div class="rental-spec-chips">
            <span class="rental-spec-chip"><span class="material-symbols-outlined" style="font-size:14px;">group</span> ${f.seats}</span>
            <span class="rental-spec-chip"><span class="material-symbols-outlined" style="font-size:14px;">luggage</span> ${f.luggage}</span>
            <span class="rental-spec-chip"><span class="material-symbols-outlined" style="font-size:14px;">ac_unit</span> AC</span>
          </div>
          <div class="rental-policy-strip">
            <span>✓ Tolls &amp; taxes included</span>
            <span>✓ Free cancellation</span>
          </div>
          ${f.promoDiscount > 0 ? `<div style="margin-top:6px; display:inline-flex; align-items:center; gap:4px; background:#f0fdf4; border:1px solid #bbf7d0; color:#15803d; font-size:11px; font-weight:700; padding:3px 8px; border-radius:6px;">${f.promoAuto ? '⚡ Auto Offer' : '🏷️ Promo'} ${escapeHtml(f.promoCouponCode)}: -₹${f.promoDiscount.toLocaleString('en-IN')}</div>` : ''}
        </div>
        <div class="rental-vehicle-footer">
          <div class="rental-fare-block">
            ${f.promoDiscount > 0 && f.promoSubtotal ? `<div style="font-size:11px; color:#94a3b8; text-decoration:line-through;">₹${f.promoSubtotal.toLocaleString('en-IN')}</div>` : ''}
            <div class="rental-fare-total">${f.hasCalculatedTotal && f.totalFare !== null ? `₹${f.totalFare.toLocaleString('en-IN')}` : 'Calculating...'}</div>
            <div class="rental-fare-sub">${f.bookedKmDisplay > 0 ? `up to ${f.bookedKmDisplay} km • ` : ''}₹${f.extraKmDisplay}/km after</div>
          </div>
          <button type="button" class="btn-book-vehicle" onclick="selectRentalVehicle('${f.key}')">Book now</button>
        </div>
      </article>
    `).join('');
};

window.filterRentalCategory = function (cat, btn) {
  document.querySelectorAll('.rental-filter-pill').forEach(p => p.classList.remove('active'));
  if (btn) btn.classList.add('active');
  const sortVal = document.getElementById('rental-sort-by')?.value || 'recommended';
  renderRentalVehicles(cat, sortVal);
};

window.sortRentalResults = function (by) {
  renderRentalVehicles(activeRentalFilter, by);
};

window.selectRentalVehicle = function (fleetKey) {
  if (!isCabRouteLocked()) {
    window.lockCabRoute({ mintNew: !state.cab.locationRequestId, reason: 'select_vehicle' });
  }
  state.cab.selectedFleet = fleetKey;
  const fData = FLEET_TYPES[fleetKey] || FLEET_TYPES.suv;

  // Update Step 3 Summary
  const imgEl = document.getElementById('summary-vehicle-img');
  if (imgEl && fData.image) imgEl.src = fData.image;

  const fleetTitle = document.getElementById('recap-fleet-title');
  if (fleetTitle) fleetTitle.textContent = `${fData.name} (${fData.models.split(',')[0]})`;

  // Sync pickup / drop into Step 3 inputs based on locked route (or active trip type)
  const snap = getEffectiveRouteSnapshot();
  let fromVal = '';
  let toVal = '';
  if (state.cab.tripType === 'roundtrip') {
    fromVal = snap.fromText || document.getElementById('rental-rt-from')?.value?.trim() || '';
    toVal = snap.toText || document.getElementById('rental-rt-to')?.value?.trim() || '';
  } else if (state.cab.tripType === 'local') {
    fromVal = snap.fromText || document.getElementById('rental-local-city')?.value?.trim() || '';
    toVal = fromVal ? `${fromVal} Local Sightseeing` : '';
  } else if (state.cab.tripType === 'airport') {
    const dir = snap.airportDirection || document.querySelector('input[name="airport_direction"]:checked')?.value || 'pickup';
    const apt = snap.airportName || document.getElementById('rental-airport-name')?.value?.trim() || '';
    const city = snap.airportAddress || document.getElementById('rental-airport-address')?.value?.trim() || '';
    fromVal = dir === 'pickup' ? apt : city;
    toVal = dir === 'pickup' ? city : apt;
  } else {
    fromVal = snap.fromText || document.getElementById('rental-from-city')?.value?.trim() || '';
    toVal = snap.toText || document.getElementById('rental-to-city')?.value?.trim() || '';
  }

  const pInput = document.getElementById('cab-pickup-address');
  const dInput = document.getElementById('cab-drop-address');
  if (pInput) {
    const detected = state.cab.detectedPickup;
    if (detected && fromVal && detected.cityFormatted === fromVal && detected.displayName && (!pInput.value.trim() || pInput.dataset.autoSynced === '1')) {
      pInput.value = detected.displayName;
      pInput.dataset.autoSynced = '1';
    } else if ((!pInput.value.trim() || pInput.dataset.autoSynced === '1') && fromVal) {
      pInput.value = fromVal.includes('Sector') || fromVal.includes('Bay') || fromVal.includes('Terminal') ? fromVal : `${fromVal} Area`;
      pInput.dataset.autoSynced = '1';
    }
  }
  if (dInput && (!dInput.value.trim() || dInput.dataset.autoSynced === '1') && toVal) {
    dInput.value = toVal.includes('Sector') || toVal.includes('Bay') || toVal.includes('Terminal') ? toVal : `${toVal} Landmark`;
    dInput.dataset.autoSynced = '1';
  }

  // Re-quote the selected cab under the same locked locationRequestId
  refreshCabQuote();
  goToCabStep(3);

  const s3 = document.getElementById('cab-step-3');
  if (s3) {
    s3.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
};

window.updateDynamicFieldsVisibility = function () {
  const isAirport = state.cab.tripType === 'airport';
  const isPetChecked = Boolean(document.getElementById('addon-pet')?.checked);

  document.querySelectorAll('.dynamic-field-item').forEach(el => {
    const key = el.dataset.fieldKey;
    const appliesTo = el.dataset.appliesTo;
    const cond = el.dataset.conditional;

    let show = true;
    if (key === 'flight_number' || appliesTo === 'airport' || cond === 'Airport Trips Only') {
      show = isAirport;
    } else if (key === 'pet_breed' || cond === 'Pet-friendly Selected') {
      show = isPetChecked;
    }

    el.style.display = show ? 'block' : 'none';
  });

  const wrapper = document.getElementById('cab-dynamic-fields-wrapper');
  if (wrapper) {
    const items = Array.from(wrapper.querySelectorAll('.dynamic-field-item'));
    const hasVisible = items.length === 0 || items.some(i => i.style.display !== 'none');
    wrapper.style.display = hasVisible ? 'block' : 'none';
  }
};

window.applyRentalCoupon = function () {
  applyCouponCode();
};

window.clearRentalCoupon = async function () {
  const input = document.getElementById('cab-coupon-input');
  const msgEl = document.getElementById('coupon-msg');
  const clearBtn = document.getElementById('clear-coupon-btn');
  const activeWasAuto = Boolean(state.cab.serverQuote?.quote?.coupon?.auto_applied);
  state.cab.appliedCoupon = null;
  if (activeWasAuto) {
    state.cab.disableAutoCoupon = true;
  }
  if (input) input.value = '';
  if (msgEl) {
    msgEl.style.display = 'none';
    msgEl.textContent = '';
  }
  if (clearBtn) clearBtn.style.display = 'none';
  await refreshCabQuote();
};

window.applyPromotedCoupon = function (code) {
  const input = document.getElementById('cab-coupon-input');
  if (input) input.value = String(code || '').toUpperCase();
  state.cab.disableAutoCoupon = false;
  applyCouponCode();
};

window.renderCabCheckoutOffers = function (offers, activeCoupon) {
  const box = document.getElementById('cab-checkout-offers-box');
  if (!box) return;
  const list = Array.isArray(offers) ? offers : [];
  if (list.length === 0) {
    box.style.display = 'none';
    box.innerHTML = '';
    return;
  }
  box.style.display = 'block';
  box.innerHTML = `
    <div style="font-size:10.5px; font-weight:800; color:#15803d; text-transform:uppercase; letter-spacing:0.04em; margin-bottom:6px;">
      Available Discounts &amp; Promotions
    </div>
    <div style="display:flex; flex-direction:column; gap:6px;">
      ${list.map(offer => {
    const isApplied = Boolean(offer.applied || (activeCoupon && activeCoupon.applied && activeCoupon.code === offer.code));
    const valText = offer.type === 'percentage'
      ? `${offer.value}% off${offer.max_discount ? ` (up to ₹${Math.round(offer.max_discount)})` : ''}`
      : `₹${Math.round(offer.value)} flat off`;
    const saveText = offer.eligible_now && Number(offer.estimated_discount || 0) > 0
      ? `Save ₹${Math.round(offer.estimated_discount).toLocaleString('en-IN')}`
      : `Min spend ₹${Math.round(offer.min_spend || 0).toLocaleString('en-IN')}`;
    const usesTxt = offer.remaining_uses !== null && offer.remaining_uses !== undefined
      ? ` • ${offer.remaining_uses} left`
      : '';
    const badgesHtml = Array.isArray(offer.condition_badges) && offer.condition_badges.length
      ? `<div style="font-size:10px; color:#64748b; margin-top:2px;">${offer.condition_badges.map(b => escapeHtml(b)).join(' &bull; ')}</div>`
      : '';
    return `
          <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; background:#ffffff; border:1px solid ${isApplied ? '#22c55e' : '#dcfce7'}; border-radius:6px; padding:6px 8px;">
            <div>
              <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                <code style="font-weight:800; color:#15803d; background:#dcfce7; padding:1px 5px; border-radius:4px;">${escapeHtml(offer.code)}</code>
                <strong style="color:#0f172a;">${escapeHtml(offer.title || offer.code)}</strong>
                ${offer.auto_apply ? '<span style="font-size:9.5px; background:#fef3c7; color:#92400e; padding:1px 5px; border-radius:4px; font-weight:700;">AUTO</span>' : ''}
              </div>
              <div style="font-size:10.5px; color:#334155; margin-top:2px;">${escapeHtml(valText)} &bull; <span style="color:#15803d; font-weight:700;">${escapeHtml(saveText)}${escapeHtml(usesTxt)}</span></div>
              ${badgesHtml}
            </div>
            ${isApplied
        ? '<span style="font-size:10.5px; font-weight:800; color:#16a34a; white-space:nowrap;">✓ Applied</span>'
        : (offer.eligible_now
          ? `<button type="button" class="btn btn-xs btn-primary" onclick="applyPromotedCoupon('${escapeHtml(offer.code)}')" style="white-space:nowrap;">Apply</button>`
          : '<span style="font-size:10px; color:#94a3b8; white-space:nowrap;">Locked</span>')}
          </div>
        `;
  }).join('')}
    </div>
  `;
};

// Coupons are validated and priced by the server. The browser used to hardcode
// FIRSTWHEELS / INTERCITY100 and invent the discount (P1-2) — a coupon added in
// the admin panel never worked, and an expired one still "applied".
async function applyCouponCode() {
  const input = document.getElementById('cab-coupon-input');
  const val = input ? input.value.trim().toUpperCase() : '';
  const msgEl = document.getElementById('coupon-msg');

  if (msgEl) msgEl.style.display = 'block';

  if (!val) {
    state.cab.appliedCoupon = null;
    if (msgEl) {
      msgEl.textContent = 'Enter a promo code to apply.';
      msgEl.style.color = '#64748b';
    }
    refreshCabQuote();
    return;
  }

  state.cab.disableAutoCoupon = false;
  state.cab.appliedCoupon = val;
  await refreshCabQuote();

  const applied = state.cab.serverQuote && state.cab.serverQuote.quote && state.cab.serverQuote.quote.coupon;

  if (applied && applied.applied) {
    if (msgEl) {
      msgEl.textContent = `🎉 Coupon ${val} applied — ₹${Number(applied.discount).toLocaleString('en-IN')} off.`;
      msgEl.style.color = '#16a34a';
    }
    showToast(`Promo code ${val} applied successfully!`, 'success');
  } else {
    state.cab.appliedCoupon = null;
    const reason = (applied && applied.message) || state.cab.quoteError || 'Coupon could not be applied.';
    if (msgEl) {
      msgEl.textContent = '❌ ' + reason;
      msgEl.style.color = '#dc2626';
    }
    showToast(reason, 'warning');
    refreshCabQuote();
  }
}

// ==========================================
// Stepper Flow Navigation Engine
// ==========================================
window.goToCabStep = function (step) {
  // Update pills & indicators
  for (let i = 1; i <= 3; i++) {
    const pill = document.getElementById(`pill-step-${i}`);
    const num = document.getElementById(`step-num-${i}`);
    if (pill) {
      pill.classList.remove('active', 'completed');
      if (i < step) {
        pill.classList.add('completed');
        if (num) num.innerHTML = '✓';
      } else if (i === step) {
        pill.classList.add('active');
        if (num) num.textContent = String(i);
      } else {
        if (num) num.textContent = String(i);
      }
    }

    const panel = document.getElementById(`cab-step-${i}`);
    if (panel) {
      if (i === 1) {
        // Hero Booking Panel remains visible as top hero section
        panel.style.display = 'block';
      } else {
        panel.style.display = (i === step) ? 'block' : 'none';
      }
    }
  }

  state.cab.currentStep = step;
  updateRouteRecapTexts();
  updateTotalCabFare();

  if (step === 2) {
    renderRentalVehicles(activeRentalFilter, activeRentalSort);
  }

  // On Step 3: sync contact details from input & update dynamic fields
  if (step === 3) {
    if (typeof updateDynamicFieldsVisibility === 'function') updateDynamicFieldsVisibility();
    const pickupInput = document.getElementById('cab-pickup-address');
    if (pickupInput && pickupInput.value) {
      state.cab.pickupAddress = pickupInput.value;
    }
  }
};

window.setQuickCabDate = function (preset) {
  const dateInput = document.getElementById('cab-pickup-date');
  if (!dateInput) return;
  const now = new Date();
  if (preset === 'today') {
    dateInput.value = now.toISOString().split('T')[0];
  } else if (preset === 'tomorrow') {
    const tomorrow = new Date(now);
    tomorrow.setDate(tomorrow.getDate() + 1);
    dateInput.value = tomorrow.toISOString().split('T')[0];
  } else if (preset === 'weekend') {
    const sat = new Date(now);
    const day = now.getDay();
    const diff = (6 - day + 7) % 7 || 7;
    sat.setDate(sat.getDate() + diff);
    dateInput.value = sat.toISOString().split('T')[0];
  }
  updateRouteRecapTexts();
};

function updateRouteRecapTexts() {
  let fromName = '';
  let toName = '';

  if (state.cab.tripType === 'oneway') {
    fromName = document.getElementById('rental-from-city')?.value?.trim() || '';
    toName = document.getElementById('rental-to-city')?.value?.trim() || '';
  } else if (state.cab.tripType === 'roundtrip') {
    fromName = document.getElementById('rental-rt-from')?.value?.trim() || '';
    toName = document.getElementById('rental-rt-to')?.value?.trim() || '';
  } else if (state.cab.tripType === 'local') {
    fromName = document.getElementById('rental-local-city')?.value?.trim() || '';
    toName = fromName ? 'Local Package' : '';
  } else if (state.cab.tripType === 'airport') {
    const dir = document.querySelector('input[name="airport_direction"]:checked')?.value || 'pickup';
    const aptName = document.getElementById('rental-airport-name')?.value?.trim() || '';
    const cityAddr = document.getElementById('rental-airport-address')?.value?.trim() || '';
    fromName = dir === 'drop' ? cityAddr : aptName;
    toName = dir === 'drop' ? aptName : cityAddr;
  }

  const hasRoute = Boolean(fromName && toName);
  const routeLabel = hasRoute ? `${fromName} → ${toName}` : 'Enter pickup & drop city';
  const dist = state.cab.distance || 0;
  const time = state.cab.travelTime || '';
  const toll = state.cab.tollEstimate || 0;

  const dateVal = document.getElementById('rental-pickup-date')?.value || document.getElementById('cab-pickup-date')?.value;
  const timeVal = document.getElementById('rental-pickup-time')?.value || document.getElementById('cab-pickup-time')?.value || '12:15 AM';

  let dateDisplay = '11 Nov 2026, 12:15 AM';
  if (dateVal) {
    const parts = dateVal.split('-');
    if (parts.length === 3) {
      const d = new Date(parts[0], parts[1] - 1, parts[2]);
      dateDisplay = `${d.toLocaleDateString('en-IN', { month: 'short', day: 'numeric', year: 'numeric' })}, ${timeVal}`;
    }
  }

  // Step 1 strip
  const s1Route = document.getElementById('step1-route-name');
  if (s1Route) s1Route.textContent = routeLabel;
  const s1Dist = document.getElementById('step1-dist');
  if (s1Dist) s1Dist.textContent = dist > 0 ? `${dist} km` : '—';
  const s1Time = document.getElementById('step1-time');
  if (s1Time) s1Time.textContent = time || '—';
  const s1Toll = document.getElementById('step1-toll');
  if (s1Toll) s1Toll.textContent = dist > 0 ? `₹${toll} Included` : '—';

  // Step 2 banner
  const recapRoute = document.getElementById('recap-route');
  if (recapRoute) recapRoute.textContent = routeLabel;
  const recapDatetime = document.getElementById('recap-datetime');
  if (recapDatetime) recapDatetime.textContent = dateDisplay;
  const recapTripType = document.getElementById('recap-trip-type');
  if (recapTripType) recapTripType.textContent = state.cab.tripType || 'One Way';
  const recapDistance = document.getElementById('recap-distance');
  if (recapDistance) recapDistance.textContent = dist > 0 ? `${dist} km (~${time || '—'})` : '—';

  // Step 3 banner
  const fleetData = FLEET_TYPES[state.cab.selectedFleet] || FLEET_TYPES.suv;
  const recapFleet = document.getElementById('recap-fleet-title');
  if (recapFleet) recapFleet.textContent = `${fleetData.name} (${fleetData.models.split(',')[0]})`;
  const recapRouteMini = document.getElementById('recap-route-mini');
  if (recapRouteMini) recapRouteMini.textContent = routeLabel;
  if (typeof syncBeyondRegionNoticeUi === 'function') syncBeyondRegionNoticeUi();
}

function syncBeyondRegionNoticeUi() {
  const route = state.cab.serverQuote && state.cab.serverQuote.route;
  const isBeyond = Boolean(route && route.beyond_region);
  const note = (route && route.region_note)
    || 'This route is outside our core regional service area. Distance and estimated fare were calculated via API fallback; ride confirmation and vehicle availability are not guaranteed.';

  const b2 = document.getElementById('step2-beyond-region-banner');
  const b2Text = document.getElementById('step2-beyond-region-text');
  if (b2) b2.style.display = isBeyond ? 'block' : 'none';
  if (b2Text && isBeyond) b2Text.textContent = note;

  const b3 = document.getElementById('step3-beyond-region-banner');
  const b3Text = document.getElementById('step3-beyond-region-text');
  if (b3) b3.style.display = isBeyond ? 'block' : 'none';
  if (b3Text && isBeyond) b3Text.textContent = note;

  const btnLabel = document.getElementById('book-cab-confirm-btn-label');
  if (btnLabel) {
    btnLabel.textContent = isBeyond ? 'SUBMIT UNCONFIRMED REQUEST (OUT OF REGION)' : 'CONFIRM & BOOK CAB';
  }
}

// ==========================================
// Real Backend API Cab Booking Submission
// ==========================================
async function handleConfirmCabBooking() {
  const btn = document.getElementById('book-cab-confirm-btn');
  const nameInput = document.getElementById('cab-rider-name');
  const phoneInput = document.getElementById('cab-rider-phone');
  const emailInput = document.getElementById('cab-rider-email');
  const pickupInput = document.getElementById('cab-pickup-address');
  const dropInput = document.getElementById('cab-drop-address');
  const termsCheck = document.getElementById('rental-terms-agree');

  if (termsCheck && !termsCheck.checked) {
    showToast('Please agree to the Privacy Policy and T&Cs to continue.', 'warning');
    termsCheck.focus();
    return;
  }

  const customerName = nameInput ? nameInput.value.trim() : '';
  const customerPhone = phoneInput ? phoneInput.value.trim() : '';
  const customerEmail = emailInput ? emailInput.value.trim() : '';

  if (!customerName) {
    showToast('Please enter passenger full name.', 'warning');
    if (nameInput) nameInput.focus();
    return;
  }
  if (!customerPhone) {
    showToast('Please enter passenger mobile number.', 'warning');
    if (phoneInput) phoneInput.focus();
    return;
  }

  let fromCityName = '';
  let toCityName = '';
  let pickupLoc = '';
  let dropLoc = '';

  if (state.cab.tripType === 'oneway') {
    fromCityName = document.getElementById('rental-from-city')?.value.split(',')[0].trim() || '';
    toCityName = document.getElementById('rental-to-city')?.value.split(',')[0].trim() || '';
    pickupLoc = (pickupInput && pickupInput.value.trim()) ? pickupInput.value.trim() : (fromCityName ? `${fromCityName} Central Area` : '');
    dropLoc = (dropInput && dropInput.value.trim()) ? dropInput.value.trim() : (toCityName ? `${toCityName} Center` : '');
  } else if (state.cab.tripType === 'roundtrip') {
    fromCityName = document.getElementById('rental-rt-from')?.value.split(',')[0].trim() || '';
    toCityName = document.getElementById('rental-rt-to')?.value.split(',')[0].trim() || '';
    pickupLoc = (pickupInput && pickupInput.value.trim()) ? pickupInput.value.trim() : (fromCityName ? `${fromCityName} Central Area` : '');
    dropLoc = (dropInput && dropInput.value.trim()) ? dropInput.value.trim() : (toCityName ? `${toCityName} Center` : '');
  } else if (state.cab.tripType === 'local') {
    fromCityName = document.getElementById('rental-local-city')?.value.split(',')[0].trim() || '';
    toCityName = fromCityName ? `${fromCityName} Local` : '';
    pickupLoc = (pickupInput && pickupInput.value.trim()) ? pickupInput.value.trim() : (fromCityName ? `${fromCityName} Central` : '');
    dropLoc = (dropInput && dropInput.value.trim()) ? dropInput.value.trim() : (fromCityName ? `${fromCityName} Sightseeing` : '');
  } else if (state.cab.tripType === 'airport') {
    const airportDirection = document.querySelector('input[name="airport_direction"]:checked')?.value || 'pickup';
    const airportName = document.getElementById('rental-airport-name')?.value.trim() || '';
    const cityAddress = document.getElementById('rental-airport-address')?.value.trim() || '';
    const cityExtracted = airportName.split(',').pop()?.trim() || cityAddress.split(',')[0]?.trim() || '';
    fromCityName = cityExtracted;
    toCityName = airportName ? (airportName.includes('(') ? airportName.split('(')[0].trim() : airportName) : '';
    if (airportDirection === 'pickup') {
      pickupLoc = (pickupInput && pickupInput.value.trim()) ? pickupInput.value.trim() : airportName;
      dropLoc = (dropInput && dropInput.value.trim()) ? dropInput.value.trim() : cityAddress;
    } else {
      pickupLoc = (pickupInput && pickupInput.value.trim()) ? pickupInput.value.trim() : cityAddress;
      dropLoc = (dropInput && dropInput.value.trim()) ? dropInput.value.trim() : airportName;
    }
  }

  if (!fromCityName || !toCityName) {
    showToast('Please enter both pickup and drop cities/locations.', 'warning');
    return;
  }

  if (!pickupLoc) pickupLoc = (pickupInput && pickupInput.value.trim()) ? pickupInput.value.trim() : `${fromCityName} Central Area`;
  if (!dropLoc) dropLoc = (dropInput && dropInput.value.trim()) ? dropInput.value.trim() : `${toCityName} Center`;

  // Extract departure and return times
  let departureTimeStr = '';
  let returnTimeStr = '';
  if (state.cab.tripType === 'oneway') {
    const d = document.getElementById('rental-pickup-date')?.value || document.getElementById('cab-pickup-date')?.value;
    const t = document.getElementById('rental-pickup-time')?.value || document.getElementById('cab-pickup-time')?.value || '12:15';
    if (d) departureTimeStr = `${d} ${t}`;
  } else if (state.cab.tripType === 'roundtrip') {
    const d = document.getElementById('rental-rt-pickup-date')?.value || document.getElementById('rental-rt-start-date')?.value || document.getElementById('cab-pickup-date')?.value;
    const t = document.getElementById('rental-rt-pickup-time')?.value || document.getElementById('rental-rt-start-time')?.value || '06:00 AM';
    if (d) departureTimeStr = `${d} ${t}`;

    const rd = document.getElementById('rental-rt-return-date')?.value || document.getElementById('cab-return-date')?.value;
    const rt = document.getElementById('rental-rt-return-time')?.value || '08:00 PM';
    if (rd) returnTimeStr = `${rd} ${rt}`;
  } else if (state.cab.tripType === 'local') {
    const d = document.getElementById('rental-local-date')?.value;
    const t = document.getElementById('rental-local-time')?.value || '10:00';
    if (d) departureTimeStr = `${d} ${t}`;
  } else if (state.cab.tripType === 'airport') {
    const d = document.getElementById('rental-airport-date')?.value;
    const t = document.getElementById('rental-airport-time')?.value || '11:30';
    if (d) departureTimeStr = `${d} ${t}`;
  }

  // Dynamic fields extraction
  const dynamicFieldsData = {};
  document.querySelectorAll('.cab-dynamic-field').forEach(input => {
    const key = input.dataset.key;
    if (key && input.value.trim()) {
      dynamicFieldsData[key] = input.value.trim();
    }
  });

  const csrfMeta = document.querySelector('meta[name="csrf-token"]');
  const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';

  const snap = getEffectiveRouteSnapshot();
  const fromCoords = (snap.fromLat != null && snap.fromLng != null)
    ? { lat: Number(snap.fromLat), lng: Number(snap.fromLng) }
    : null;
  const toCoords = (state.cab.tripType === 'oneway' || state.cab.tripType === 'roundtrip') && snap.toLat != null && snap.toLng != null
    ? { lat: Number(snap.toLat), lng: Number(snap.toLng) }
    : null;

  const selectedPayMode = document.querySelector('input[name="rental_pay_mode"]:checked')?.value || (window.PLATFORM_SETTINGS?.payment_default_option === 'part_pay' ? 'part_pay' : 'full_online');
  const cashAllowed = String(window.PLATFORM_SETTINGS?.payment_show_cash ?? '1') === '1';

  // Require login BEFORE entering any payment modal or confirmation flow so payment attempts are tracked per user
  if (typeof window.isUserLoggedInForPayment === 'function' && !window.isUserLoggedInForPayment()) {
    window.promptLoginBeforePayment(2);
    return;
  }

  if (!state.cab._stepModalReadyToSubmit) {
    window.openCheckoutPaymentStepModal(2, true);
    return;
  }

  const chosenChannel = selectedPayMode === 'cash'
    ? 'driver_collect'
    : (state.cab._stepPaymentChannel || 'manual_upi');
  const stepUtrVal = (state.cab._stepUpiUtr || '').trim().toUpperCase();
  state.cab._stepModalReadyToSubmit = false;

  if (chosenChannel === 'driver_collect' && !cashAllowed && selectedPayMode !== 'cash') {
    showToast('Driver collection on completion is disabled by Admin settings.', 'warning');
    return;
  }

  const origBtnContent = btn ? btn.innerHTML : '';
  if (btn) {
    btn.disabled = true;
  }

  const payload = {
    service_type: 'cab',
    trip_type: state.cab.tripType || 'oneway',
    from_city: fromCityName,
    to_city: toCityName,
    pickup_location: pickupLoc,
    drop_location: dropLoc,
    from_lat: fromCoords ? fromCoords.lat : undefined,
    from_lng: fromCoords ? fromCoords.lng : undefined,
    to_lat: toCoords ? toCoords.lat : undefined,
    to_lng: toCoords ? toCoords.lng : undefined,
    departure_time: departureTimeStr || undefined,
    return_time: returnTimeStr || undefined,
    customer_name: customerName,
    customer_phone: customerPhone,
    customer_email: customerEmail,
    fleet_category: state.cab.selectedFleet || 'suv',
    local_package: document.getElementById('rental-local-package')?.value || '8_80',
    airport_type: document.querySelector('input[name="airport_direction"]:checked')?.value || 'pickup',
    flight_number: document.getElementById('rental-airport-flight')?.value || '',
    include_tolls: state.cab.includeTolls !== false,
    pet_friendly: Boolean(state.cab.petFriendly),
    night_allowance: Boolean(state.cab.nightAllowance),
    luggage_carrier: Boolean(state.cab.luggageCarrier),
    actual_distance_km: (state.cab.actualDistanceKm !== null && state.cab.actualDistanceKm !== '' && !isNaN(Number(state.cab.actualDistanceKm)))
      ? parseInt(state.cab.actualDistanceKm, 10)
      : undefined,
    selected_price_fields: Array.isArray(state.cab.selectedPriceFields) ? state.cab.selectedPriceFields : [],
    coupon_code: state.cab.appliedCoupon || '',
    disable_auto_coupon: Boolean(state.cab.disableAutoCoupon),
    payment_mode: selectedPayMode,
    payment_channel: chosenChannel,
    part_pay_agreed: selectedPayMode === 'part_pay' ? Boolean(state.cab.partPayAgreed) : undefined,
    upi_utr: (chosenChannel === 'manual_upi' && stepUtrVal) ? stepUtrVal : undefined,
    payment_collection_by: chosenChannel === 'driver_collect' ? 'driver' : (chosenChannel === 'manual_upi' && selectedPayMode !== 'part_pay' ? 'platform' : undefined),
    dynamic_fields: dynamicFieldsData,
    save_to_profile: Boolean(document.getElementById('cab-save-to-profile')?.checked),
    save_to_passenger_list: Boolean(document.getElementById('cab-save-to-passengers')?.checked)
  };

  try {
    const res = await fetch('/api/bookings', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify(payload)
    });

    const data = await res.json();

    // Confirming a booking requires a signed-in account. Guests are handed to
    // the one-tap login gate, and the payload is restored after sign-in.
    if (res.status === 401) {
      beginBookingLoginGate(payload);
      return;
    }

    if (data.success && data.booking) {
      const b = data.booking;

      if (data.saved_profile && window.CURRENT_USER) {
        window.CURRENT_USER.name = data.saved_profile.name || window.CURRENT_USER.name;
        window.CURRENT_USER.phone = data.saved_profile.phone ?? window.CURRENT_USER.phone;
        window.CURRENT_USER.email = data.saved_profile.email || window.CURRENT_USER.email;
        if (typeof data.saved_profile.email_verified !== 'undefined') {
          window.CURRENT_USER.email_verified = Boolean(data.saved_profile.email_verified);
        }
        syncCabRiderProfileEmail();
      }
      if (Array.isArray(data.saved_travellers) && typeof window.renderCustomerTravellers === 'function') {
        window.renderCustomerTravellers(data.saved_travellers);
      }

      if (data.requires_razorpay && data.razorpay) {
        try {
          const verifiedData = await launchRazorpayCheckout(b.booking_reference, data.razorpay);
          if (verifiedData && verifiedData.booking) {
            finalizeCabBookingUi(verifiedData.booking, fromCityName, toCityName, customerName);
            return;
          }
        } catch (rzpErr) {
          showToast(rzpErr.message || 'Razorpay payment was not completed. You can retry from My Trips.', 'warning');
          goToCabStep(1);
          switchTab('my-bookings');
          window.showBookingInHistory(b);
          return;
        }
      }

      finalizeCabBookingUi(b, fromCityName, toCityName, customerName);
    } else {
      showToast(data.message || 'Booking validation error. Please verify input.', 'danger');
    }
  } catch (err) {
    // Previously this opened the payment sheet and then minted a ticket with a
    // random reference, so a failed request still looked like a successful
    // booking. A booking only exists once the server says so.
    console.warn('Booking submission error:', err);
    showToast('We could not reach the booking service. Please try again — no booking has been created.', 'danger');
  } finally {
    if (btn) {
      btn.disabled = false;
      btn.innerHTML = origBtnContent;
    }
  }
}

function handleCityChange() {
  if (isCabRouteLocked()) return;
  const fromSelect = document.getElementById('cab-from-city');
  const toSelect = document.getElementById('cab-to-city');
  if (!fromSelect || !toSelect) return;

  const from = fromSelect.value;
  const to = toSelect.value;

  state.cab.fromCity = from;
  state.cab.toCity = to;

  if (!from || !to || (from === to && state.cab.tripType !== 'local')) {
    state.cab.distance = 0;
    state.cab.travelTime = '';
    state.cab.tollEstimate = 0;
    const distEl = document.getElementById('cab-stat-distance');
    if (distEl) distEl.textContent = '—';
    const timeEl = document.getElementById('cab-stat-time');
    if (timeEl) timeEl.textContent = '—';
    const tollEl = document.getElementById('cab-stat-toll');
    if (tollEl) tollEl.textContent = '—';
    updateRouteRecapTexts();
    updateTotalCabFare();
    return;
  }

  const routeKey = `${from}-${to}`;
  const route = ROUTE_MATRIX[routeKey] || { dist: 0, time: '', toll: 0 };

  state.cab.distance = route.dist;
  state.cab.travelTime = route.time;
  state.cab.tollEstimate = route.toll;

  // Update DOM stats (safe — element may not exist on all tabs)
  const distEl = document.getElementById('cab-stat-distance');
  if (distEl) distEl.textContent = `${route.dist} km`;
  const timeEl = document.getElementById('cab-stat-time');
  if (timeEl) timeEl.textContent = route.time;
  const tollEl = document.getElementById('cab-stat-toll');
  if (tollEl) tollEl.textContent = `₹${route.toll}`;

  updateMapRoute(from, to);
  updateRouteRecapTexts();
  updateTotalCabFare();
}

function finalizeCabBookingUi(b, fromCityName, toCityName, customerName) {
  state.cab.routeLocked = false;
  state.cab.lockedRoute = null;
  mintLocationRequestId('booking_completed');
  if (typeof applyCabRouteLockUi === 'function') applyCabRouteLockUi();
  state.cab.partPayAgreed = false;
  state.cab.actualDistanceKm = null;
  state.cab.selectedPriceFields = [];
  state.cab.appliedCoupon = null;
  state.cab.disableAutoCoupon = false;
  const actualKmIn = document.getElementById('cab-actual-km-input');
  if (actualKmIn) actualKmIn.value = '';
  const couponIn = document.getElementById('cab-coupon-input');
  if (couponIn) couponIn.value = '';
  state.cab._stepModalReadyToSubmit = false;
  state.cab._stepPaymentChannel = null;
  state.cab._stepUpiUtr = '';
  const agreedBadge = document.getElementById('checkout-part-pay-agreed-badge');
  if (agreedBadge) agreedBadge.style.display = 'none';
  const utrIn = document.getElementById('checkout-upi-utr');
  if (utrIn) utrIn.value = '';
  const modalUtrIn = document.getElementById('step-modal-upi-utr');
  if (modalUtrIn) modalUtrIn.value = '';
  const agreeCb = document.getElementById('step-part-pay-agree-checkbox');
  if (agreeCb) agreeCb.checked = false;

  const localBooking = {
    id: b.booking_reference,
    type: 'Outstation Cab',
    route: `${fromCityName} → ${toCityName}`,
    date: 'Scheduled',
    operator: `${FLEET_TYPES[state.cab.selectedFleet]?.name || 'Executive SUV'} (Intercity Wheels)`,
    berths: ['Private Car Rental'],
    passengers: [customerName],
    customer_name: b.customer_name || customerName,
    customer_phone: b.customer_phone || '',
    driver: b.driver || null,
    amount: Number(b.total_amount),
    status: b.status || 'Requested',
    otp: String(b.start_otp)
  };

  state.bookings.unshift(localBooking);
  if (b.is_beyond_region) {
    showToast(`⚠️ Booking request saved (Beyond Service Region — NOT Confirmed / Availability Not Guaranteed). Ref: ${b.booking_reference}`, 'warning');
  } else {
    showToast(`🎉 Booking confirmed! Reference: ${b.booking_reference}`, 'success');
  }

  const badge = document.querySelector('.nav-tab-badge.badge-primary');
  if (badge) {
    badge.textContent = String(parseInt(badge.textContent || '0', 10) + 1);
  }

  goToCabStep(1);
  switchTab('my-bookings');
  window.showBookingInHistory(b);
  if (typeof window.refreshAppNotifications === 'function') window.refreshAppNotifications();
}

function loadRazorpaySdk() {
  if (typeof window.Razorpay !== 'undefined') return Promise.resolve();
  return new Promise((resolve, reject) => {
    const existing = document.querySelector('script[src*="checkout.razorpay.com/v1/checkout.js"]');
    if (existing) {
      existing.addEventListener('load', resolve);
      existing.addEventListener('error', () => reject(new Error('Failed to load Razorpay Checkout SDK.')));
      return;
    }
    const script = document.createElement('script');
    script.src = 'https://checkout.razorpay.com/v1/checkout.js';
    script.async = true;
    script.onload = resolve;
    script.onerror = () => reject(new Error('Failed to load Razorpay Checkout SDK.'));
    document.head.appendChild(script);
  });
}

async function launchRazorpayCheckout(bookingReference, rzpConfig) {
  await loadRazorpaySdk();
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

  return new Promise((resolve, reject) => {
    const options = {
      key: rzpConfig.key,
      amount: rzpConfig.amount,
      currency: rzpConfig.currency || 'INR',
      name: rzpConfig.name || 'Intercity Wheels',
      description: rzpConfig.description || `Booking ${bookingReference}`,
      order_id: rzpConfig.order_id,
      prefill: rzpConfig.prefill || {},
      theme: { color: '#d49b4c' },
      modal: {
        ondismiss: () => reject(new Error('Payment popup closed before completion.')),
      },
      handler: async function (response) {
        try {
          const verifyRes = await fetch(`/api/bookings/${encodeURIComponent(bookingReference)}/razorpay/verify`, {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json',
              'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({
              razorpay_order_id: response.razorpay_order_id,
              razorpay_payment_id: response.razorpay_payment_id,
              razorpay_signature: response.razorpay_signature,
            }),
          });
          const verifyData = await verifyRes.json();
          if (verifyRes.ok && verifyData.success) {
            resolve(verifyData);
          } else {
            reject(new Error(verifyData.message || 'Razorpay signature verification failed.'));
          }
        } catch (err) {
          reject(new Error('Network error while verifying Razorpay payment.'));
        }
      },
    };

    const rzp = new window.Razorpay(options);
    rzp.on('payment.failed', (resp) => {
      reject(new Error(resp?.error?.description || 'Razorpay payment failed.'));
    });
    rzp.open();
  });
}

window.retryRazorpayForBooking = async function (reference) {
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
  try {
    const res = await fetch(`/api/bookings/${encodeURIComponent(reference)}/razorpay/order`, {
      method: 'POST',
      headers: {
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken,
      },
    });
    const data = await res.json();
    if (!res.ok || !data.success || !data.razorpay) {
      showToast(data.message || 'Could not start Razorpay checkout.', 'danger');
      return;
    }
    const verified = await launchRazorpayCheckout(reference, data.razorpay);
    if (verified && verified.booking) {
      showToast(verified.message || 'Payment verified! Booking confirmed.', 'success');
      window.showBookingInHistory(verified.booking);
      if (typeof window.refreshAppNotifications === 'function') window.refreshAppNotifications();
    }
  } catch (err) {
    showToast(err.message || 'Payment not completed.', 'warning');
  }
};

function updateTotalCabFare() {
  const fleet = FLEET_TYPES[state.cab.selectedFleet] || FLEET_TYPES.suv;
  const serverQuote = state.cab.serverQuote && state.cab.serverQuote.quote;

  let dist = state.cab.distance;
  if (state.cab.tripType === 'roundtrip') dist = dist * 2;

  let baseFare;
  let tolls;
  let extraKmFare = 0;
  let extraKmCount = 0;
  let extraKmRateVal = fleet.extraKm || fleet.ratePerKm;
  let bookedKmDisplay = dist;
  let routeAdditionalFare = 0;
  let routeAdditionalLabel = 'Route Additional Charge';
  let customPriceFieldsFare = 0;
  let addons;
  let discount;
  let total;

  if (serverQuote) {
    // Authoritative numbers straight from FareCalculatorService.
    baseFare = Number(serverQuote.base_fare) || 0;
    tolls = Number(serverQuote.toll_fare) || 0;
    extraKmFare = Number(serverQuote.extra_km_fare) || 0;
    extraKmCount = Number(serverQuote.extra_km) || 0;
    extraKmRateVal = Number(serverQuote.extra_km_rate) || extraKmRateVal;
    bookedKmDisplay = Number(serverQuote.booked_distance_km || dist) || dist;
    routeAdditionalFare = Number(serverQuote.route_additional_fare) || 0;
    routeAdditionalLabel = serverQuote.route_additional_label || routeAdditionalLabel;
    customPriceFieldsFare = Number(serverQuote.custom_price_fields_fare) || 0;
    addons = Number(serverQuote.addon_fare) || 0;
    discount = Number(serverQuote.discount_fare) || 0;
    total = Number(serverQuote.total_amount) || 0;
  } else if (!state.cab.fromCity || !state.cab.toCity || Number(dist) <= 0) {
    baseFare = 0;
    tolls = 0;
    extraKmFare = 0;
    extraKmCount = 0;
    addons = 0;
    discount = 0;
    total = 0;
  } else {
    baseFare = (fleet.baseFareMin || 0) + (dist * fleet.ratePerKm);
    tolls = state.cab.includeTolls ? (ROUTE_MATRIX[`${state.cab.fromCity}-${state.cab.toCity}`]?.toll || 0) : 0;
    if (state.cab.tripType === 'roundtrip') tolls = tolls * 1.8;

    const actKm = Number(state.cab.actualDistanceKm || 0);
    if (bookedKmDisplay > 0 && actKm > bookedKmDisplay) {
      extraKmCount = actKm - bookedKmDisplay;
      extraKmFare = Math.round(extraKmCount * extraKmRateVal);
    }

    addons = 0;
    if (state.cab.petFriendly) addons += state.admin.pricingRules.petCharge;
    if (state.cab.nightAllowance) addons += state.admin.pricingRules.nightCharge;
    if (state.cab.luggageCarrier) addons += state.admin.pricingRules.luggageCharge;

    const subtotal = Math.round(baseFare + tolls + extraKmFare + addons);
    discount = 0;
    total = Math.max(subtotal - discount, 0);
  }

  state.cab.discountAmount = discount;

  const actualKmHint = document.getElementById('cab-actual-km-hint');
  if (actualKmHint) {
    actualKmHint.textContent = bookedKmDisplay > 0
      ? `Booked: ${bookedKmDisplay} km • Extra KM rate: ₹${extraKmRateVal}/km`
      : `Extra KM rate: ₹${extraKmRateVal}/km`;
  }

  // Update UI breakdown
  const elBase = document.getElementById('fare-base');
  const elTolls = document.getElementById('fare-tolls');
  const elExtraRow = document.getElementById('fare-extra-km-row');
  const elExtraMeta = document.getElementById('fare-extra-km-meta');
  const elExtraAmt = document.getElementById('fare-extra-km');
  const elRouteAddlRow = document.getElementById('fare-route-addl-row');
  const elRouteAddlLabel = document.getElementById('fare-route-addl-label');
  const elRouteAddlAmt = document.getElementById('fare-route-addl');
  const elPriceFieldsRow = document.getElementById('fare-price-fields-row');
  const elPriceFieldsAmt = document.getElementById('fare-price-fields');
  const elAddons = document.getElementById('fare-addons');
  const elDiscount = document.getElementById('fare-discount');
  const elTotal = document.getElementById('fare-grand-total');

  if (elBase) elBase.textContent = `₹${Math.round(baseFare).toLocaleString('en-IN')}`;
  if (elTolls) elTolls.textContent = `₹${Math.round(tolls).toLocaleString('en-IN')}`;
  if (elExtraRow) {
    elExtraRow.style.display = extraKmFare > 0 ? 'flex' : 'none';
    if (elExtraMeta) elExtraMeta.textContent = `(${extraKmCount} km × ₹${extraKmRateVal})`;
    if (elExtraAmt) elExtraAmt.textContent = `₹${Math.round(extraKmFare).toLocaleString('en-IN')}`;
  }
  if (elRouteAddlRow) {
    elRouteAddlRow.style.display = routeAdditionalFare > 0 ? 'flex' : 'none';
    if (elRouteAddlLabel) elRouteAddlLabel.textContent = routeAdditionalLabel;
    if (elRouteAddlAmt) elRouteAddlAmt.textContent = `₹${Math.round(routeAdditionalFare).toLocaleString('en-IN')}`;
  }
  if (elPriceFieldsRow) {
    elPriceFieldsRow.style.display = customPriceFieldsFare > 0 ? 'flex' : 'none';
    if (elPriceFieldsAmt) elPriceFieldsAmt.textContent = `₹${Math.round(customPriceFieldsFare).toLocaleString('en-IN')}`;
  }
  if (elAddons) elAddons.textContent = `₹${Math.round(addons).toLocaleString('en-IN')}`;
  const elDiscountLabel = document.getElementById('fare-discount-label');
  if (elDiscountLabel) {
    const activeC = serverQuote && serverQuote.coupon && serverQuote.coupon.applied ? serverQuote.coupon : null;
    elDiscountLabel.textContent = activeC
      ? `Promo Discount (${activeC.code}${activeC.auto_applied ? ' · Auto' : ''})`
      : 'Promo Discount';
  }
  if (elDiscount) elDiscount.textContent = `-₹${Math.round(discount).toLocaleString('en-IN')}`;
  if (elTotal) elTotal.textContent = `₹${Math.round(total).toLocaleString('en-IN')}`;

  if (typeof window.renderCabPriceFields === 'function') {
    const pfList = (serverQuote && Array.isArray(serverQuote.available_price_fields))
      ? serverQuote.available_price_fields
      : ((state.cab.serverQuote && Array.isArray(state.cab.serverQuote.available_price_fields)) ? state.cab.serverQuote.available_price_fields : []);
    window.renderCabPriceFields(pfList);
  }

  if (typeof updateCheckoutPaymentDisplay === 'function') {
    updateCheckoutPaymentDisplay(total);
  }

  // Update fleet prices on the comparison cards from the same source.
  for (const key of Object.keys(FLEET_TYPES)) {
    const fPriceEl = document.getElementById(`fleet-price-${key}`);
    if (fPriceEl) {
      const quoted = serverFleetTotal(key);
      if (quoted !== null) {
        fPriceEl.textContent = `₹${quoted.toLocaleString('en-IN')}`;
      } else if (!state.cab.fromCity || !state.cab.toCity || Number(dist) <= 0) {
        fPriceEl.textContent = '—';
      } else {
        const fTotal = Math.round(dist * FLEET_TYPES[key].ratePerKm + (state.cab.includeTolls ? (state.cab.tollEstimate || 0) : 0));
        fPriceEl.textContent = `₹${fTotal.toLocaleString('en-IN')}`;
      }
    }
  }
}

// Legacy alias kept because older markup binds applyCouponCode directly.
// The implementation above validates the code server-side.

// Leaflet OpenStreetMap Route Display
function initMap() {
  const mapEl = document.getElementById('live-leaflet-map');
  if (!mapEl || typeof L === 'undefined') return;

  const pune = CITY_DATABASE.pune;
  mapInstance = L.map('live-leaflet-map', {
    zoomControl: true,
    attributionControl: false
  }).setView([pune.lat, pune.lng], 7);

  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 18,
  }).addTo(mapInstance);

  updateMapRoute(state.cab.fromCity, state.cab.toCity);
}

function updateMapRoute(fromKey, toKey) {
  if (!mapInstance || typeof L === 'undefined') return;

  const fromCity = CITY_DATABASE[fromKey] || CITY_DATABASE.pune;
  const toCity = CITY_DATABASE[toKey] || CITY_DATABASE.goa;

  // Clear existing markers & route
  mapMarkers.forEach(m => mapInstance.removeLayer(m));
  mapMarkers = [];
  if (mapRouteLine) mapInstance.removeLayer(mapRouteLine);

  // Custom marker icons
  const originIcon = L.divIcon({
    className: 'custom-map-pin origin-pin',
    html: `<div style="background:#0b0f19;color:#fdfaf5;font-weight:700;font-size:11px;padding:4px 8px;border-radius:20px;border:2px solid #d49b4c;box-shadow:0 2px 6px rgba(0,0,0,0.3);white-space:nowrap;">📍 ${fromCity.name}</div>`,
    iconSize: [80, 30]
  });

  const destIcon = L.divIcon({
    className: 'custom-map-pin dest-pin',
    html: `<div style="background:linear-gradient(135deg, #ebcaa5 0%, #d49b4c 100%);color:#0b0f19;font-weight:800;font-size:11px;padding:4px 8px;border-radius:20px;border:2px solid #0b0f19;box-shadow:0 2px 6px rgba(0,0,0,0.3);white-space:nowrap;">🏁 ${toCity.name}</div>`,
    iconSize: [80, 30]
  });

  const marker1 = L.marker([fromCity.lat, fromCity.lng], { icon: originIcon }).addTo(mapInstance);
  const marker2 = L.marker([toCity.lat, toCity.lng], { icon: destIcon }).addTo(mapInstance);
  mapMarkers.push(marker1, marker2);

  // Curved intermediate route point for realistic highway path
  const midLat = (fromCity.lat + toCity.lat) / 2 + 0.08;
  const midLng = (fromCity.lng + toCity.lng) / 2 - 0.05;

  const latlngs = [
    [fromCity.lat, fromCity.lng],
    [midLat, midLng],
    [toCity.lat, toCity.lng]
  ];

  mapRouteLine = L.polyline(latlngs, {
    color: '#d49b4c',
    weight: 4,
    opacity: 0.9,
    dashArray: '8, 8',
    lineJoin: 'round'
  }).addTo(mapInstance);

  const bounds = L.latLngBounds([
    [fromCity.lat, fromCity.lng],
    [toCity.lat, toCity.lng]
  ]);
  mapInstance.fitBounds(bounds, { padding: [40, 40] });
}

// ==========================================
// 2. Schedules & Berth Reservation (From Prototype)
// ==========================================
function initSchedulesModule() {
  // Deck Switching
  const btnLower = document.getElementById('deck-switch-lower');
  const btnUpper = document.getElementById('deck-switch-upper');
  const lowerGrid = document.getElementById('deck-lower-grid');
  const upperGrid = document.getElementById('deck-upper-grid');

  if (btnLower && btnUpper) {
    btnLower.addEventListener('click', () => {
      btnLower.classList.add('active');
      btnUpper.classList.remove('active');
      lowerGrid.style.display = 'flex';
      upperGrid.style.display = 'none';
      state.schedules.activeDeck = 'lower';
    });
    btnUpper.addEventListener('click', () => {
      btnUpper.classList.add('active');
      btnLower.classList.remove('active');
      upperGrid.style.display = 'flex';
      lowerGrid.style.display = 'none';
      state.schedules.activeDeck = 'upper';
    });
  }

  // Setup Berth Clicks
  document.querySelectorAll('.berth-cell').forEach(cell => {
    cell.addEventListener('click', () => {
      if (cell.classList.contains('booked')) {
        showToast('This berth is already reserved.', 'warning');
        return;
      }
      if (cell.classList.contains('ladies-only')) {
        showToast('Berth reserved under Ladies Quota.', 'warning');
        // allow selection if passenger is female
      }

      const seatCode = cell.dataset.seat;
      const price = parseInt(cell.dataset.price, 10);
      toggleBerthSelection(cell, seatCode, price);
    });
  });

  // Proceed to Pay
  const proceedPayBtn = document.getElementById('schedules-pay-btn');
  if (proceedPayBtn) {
    proceedPayBtn.addEventListener('click', () => {
      if (state.schedules.selectedSeats.length === 0) {
        showToast('Please select at least 1 berth to proceed.', 'warning');
        return;
      }
      openPaymentModal('bus');
    });
  }

  renderPassengerForms();
  updateSchedulesTotal();
}

function toggleBerthSelection(cellElement, seatCode, price) {
  const index = state.schedules.selectedSeats.findIndex(s => s.id === seatCode);
  const icon = cellElement.querySelector('.material-symbols-outlined');

  if (index >= 0) {
    // Deselect
    state.schedules.selectedSeats.splice(index, 1);
    cellElement.classList.remove('selected');
    if (icon) {
      icon.textContent = 'bed';
      icon.style.fontVariationSettings = "'FILL' 0";
    }
    showToast(`Berth ${seatCode} removed.`, 'info');
  } else {
    // Select
    if (state.schedules.selectedSeats.length >= 6) {
      showToast('Maximum 6 berths can be selected per booking.', 'warning');
      return;
    }
    state.schedules.selectedSeats.push({
      id: seatCode,
      coach: cellElement.dataset.coach || null,
      price: price,
      type: state.schedules.activeDeck,
      window: ['L1', 'L4', 'L7', 'U1', 'U4'].includes(seatCode)
    });
    cellElement.classList.add('selected');
    if (icon) {
      icon.textContent = 'check_circle';
      icon.style.fontVariationSettings = "'FILL' 1";
    }
    showToast(`Berth ${seatCode} selected (₹${price})`, 'success');
  }

  renderPassengerForms();
  updateSchedulesTotal();
}

function updateSchedulesTotal() {
  const count = state.schedules.selectedSeats.length;
  const total = state.schedules.selectedSeats.reduce((sum, s) => sum + s.price, 0);

  const seatCodes = state.schedules.selectedSeats.map(s => s.id).join(', ');

  const dockLabel = document.getElementById('dock-seat-count-label');
  const dockTotal = document.getElementById('dock-total-price');
  const passengerBadge = document.getElementById('passengers-count-badge');

  if (dockLabel) {
    dockLabel.textContent = count > 0 ? `${count} Berth${count > 1 ? 's' : ''}: ${seatCodes}` : 'No berths selected';
  }
  if (dockTotal) {
    dockTotal.innerHTML = `₹${total.toLocaleString('en-IN')} <small>all incl.</small>`;
  }
  if (passengerBadge) {
    passengerBadge.textContent = `${count} Traveller${count > 1 ? 's' : ''}`;
  }
}

function renderPassengerForms() {
  const container = document.getElementById('passenger-cards-container');
  if (!container) return;

  const seats = state.schedules.selectedSeats;
  if (seats.length === 0) {
    container.innerHTML = `
      <div style="padding: 20px; text-align: center; color: var(--text-muted); border: 1.5px dashed var(--outline); border-radius: var(--radius-md);">
        <span class="material-symbols-outlined" style="font-size: 28px; color: var(--text-light); margin-bottom: 6px;">airline_seat_recline_extra</span>
        <p style="font-size: 13px; font-weight: 700; color: var(--text-main);">No Berths Selected</p>
        <p style="font-size: 11.5px;">Choose seats from the coach layout above.</p>
      </div>
    `;
    return;
  }

  container.innerHTML = seats.map((seat, i) => {
    const existing = state.schedules.passengers[i] || {
      name: i === 0 ? 'Rahul Sharma' : (i === 1 ? 'Sneha Verma' : ''),
      age: i === 0 ? 29 : (i === 1 ? 27 : 25),
      gender: i === 1 ? 'female' : 'male'
    };

    return `
      <div class="card" style="padding: 14px; margin-bottom: 10px; border-radius: var(--radius-md);">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
          <div style="display: flex; align-items: center; gap: 7px;">
            <span style="width: 20px; height: 20px; border-radius: 50%; background: #0f172a; color: #ffffff; font-size: 10.5px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center;">${i + 1}</span>
            <span style="font-weight: 700; font-size: 13.5px;">Passenger ${i + 1}</span>
          </div>
          <span style="font-size: 11px; font-weight: 700; background: var(--primary-light); color: var(--primary); padding: 2px 7px; border-radius: 4px;">
            ${seat.id} • ${seat.window ? 'Window' : 'Aisle'}
          </span>
        </div>
        <input class="form-control" type="text" placeholder="Full Name" value="${existing.name}" style="margin-bottom: 8px; height: 40px;" onchange="updatePassengerData(${i}, 'name', this.value)">
        <div style="display: flex; gap: 8px; align-items: center;">
          <div style="width: 80px;">
            <input class="form-control" type="number" placeholder="Age" value="${existing.age}" style="height: 40px; text-align: center;" onchange="updatePassengerData(${i}, 'age', this.value)">
          </div>
          <div style="flex: 1; display: flex; gap: 6px;">
            <button type="button" class="btn btn-sm ${existing.gender === 'male' ? 'btn-primary' : 'btn-secondary'}" style="flex: 1; height: 40px; font-size: 12px;" onclick="setPassengerGender(${i}, 'male')">Male</button>
            <button type="button" class="btn btn-sm ${existing.gender === 'female' ? 'btn-primary' : 'btn-secondary'}" style="flex: 1; height: 40px; font-size: 12px;" onclick="setPassengerGender(${i}, 'female')">Female</button>
          </div>
        </div>
      </div>
    `;
  }).join('');
}

window.updatePassengerData = function (idx, field, value) {
  if (!state.schedules.passengers[idx]) {
    state.schedules.passengers[idx] = {};
  }
  state.schedules.passengers[idx][field] = value;
};

window.setPassengerGender = function (idx, gender) {
  if (!state.schedules.passengers[idx]) {
    state.schedules.passengers[idx] = {};
  }
  state.schedules.passengers[idx].gender = gender;
  renderPassengerForms();
};

// ==========================================
// 3. Driver Bidding Marketplace
// ==========================================
// ==========================================
// 3. Driver Bidding Marketplace (live auctions)
// ==========================================
// The portal renders the auctions the operations team has actually published
// (`GET /api/driver/auctions`, masked payload). Bidding itself happens on the
// auction's own page, so there is exactly one bid flow and one reveal rule.
function initLightDismissDialog(dialog, onClose) {
  if (!dialog || dialog.dataset.bound === '1') return;
  dialog.dataset.bound = '1';

  // Progressive enhancement fallback for browsers without native <dialog closedby="any">
  if (!('closedBy' in HTMLDialogElement.prototype)) {
    const isOutside = (e) => {
      const r = dialog.getBoundingClientRect();
      return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
    };
    let pressedOutside = false;
    dialog.addEventListener('pointerdown', (e) => {
      pressedOutside = isOutside(e);
    });
    dialog.addEventListener('pointerup', (e) => {
      if (pressedOutside && isOutside(e)) dialog.close();
      pressedOutside = false;
    });
  }

  dialog.addEventListener('close', () => {
    dialog.returnValue = '';
    if (typeof onClose === 'function') onClose();
  });
}

function initBiddingModule() {
  const howto = document.getElementById('bidding-howto-disclosure');
  if (howto && typeof window !== 'undefined') {
    howto.open = window.innerWidth >= 768;
  }

  const tripsHowto = document.getElementById('driver-trips-howto-disclosure');
  if (tripsHowto && typeof window !== 'undefined') {
    tripsHowto.open = window.innerWidth >= 768;
  }

  if (typeof window !== 'undefined' && window.innerWidth < 768 && typeof window.setDriverTripView === 'function') {
    window.setDriverTripView('cards');
  }

  document.querySelectorAll('[data-bid-view]').forEach(function (el) {
    el.classList.toggle('active', el.dataset.bidView === state.bidding.viewMode);
  });

  initDriverAuctionSheetDialog();
  if (typeof initDriverCompleteDialog === 'function') initDriverCompleteDialog();
  renderBiddingList();
}

function initDriverAuctionSheetDialog() {
  const dialog = document.getElementById('driver-auction-sheet-dialog');
  initLightDismissDialog(dialog, () => {
    state.bidding.activeSheetAuctionId = null;
  });
}

function initDriverCompleteDialog() {
  const dialog = document.getElementById('driver-trip-complete-dialog');
  initLightDismissDialog(dialog, () => {
    window._pendingCompleteTripPayload = null;
    const btn = document.getElementById('driver-complete-confirm-btn');
    if (btn) btn.disabled = false;
  });
}

// Legacy call site in the app bootstrap. Each auction card shows its own
// deadline, so there is no page-level countdown to run any more.
function startBiddingCountdown() {
  /* no-op */
}

window.refreshDriverAuctions = async function () {
  const btn = document.getElementById('driver-auctions-refresh-btn');
  if (btn) btn.classList.add('is-spinning');
  try {
    return await renderBiddingList();
  } finally {
    if (btn) {
      window.setTimeout(() => btn.classList.remove('is-spinning'), 350);
    }
  }
};

window.setDriverAuctionSearch = function (query) {
  state.bidding.search = String(query || '').trim().toLowerCase();
  const clearBtn = document.getElementById('driver-auction-search-clear');
  if (clearBtn) {
    clearBtn.hidden = state.bidding.search.length === 0;
  }
  renderFilteredBiddingCards();
};

window.clearDriverAuctionSearch = function () {
  const input = document.getElementById('driver-auction-search-input');
  if (input) input.value = '';
  window.setDriverAuctionSearch('');
};

window.setDriverAuctionFilter = function (filterKey, btn) {
  state.bidding.filter = filterKey || 'all';
  document.querySelectorAll('#driver-bidding-status-filters [data-bid-filter]').forEach(function (el) {
    el.classList.toggle('active', el.dataset.bidFilter === state.bidding.filter);
  });
  renderFilteredBiddingCards();
};

window.setDriverAuctionView = function (mode) {
  state.bidding.viewMode = mode === 'cards' ? 'cards' : 'table';
  document.querySelectorAll('[data-bid-view]').forEach(function (el) {
    el.classList.toggle('active', el.dataset.bidView === state.bidding.viewMode);
  });
  renderFilteredBiddingCards();
};

window.toggleAuctionBidDrawer = function (auctionId) {
  const id = Number(auctionId || 0);
  if (typeof window !== 'undefined' && window.innerWidth < 768 && document.getElementById('driver-auction-sheet-dialog')) {
    window.openDriverAuctionSheet(id);
    return;
  }
  state.bidding.expandedId = (state.bidding.expandedId === id) ? null : id;
  renderFilteredBiddingCards();
  if (state.bidding.expandedId === id) {
    const input = document.getElementById('console-bid-input-' + id);
    if (input) input.focus();
  }
};

function auctionEscape(value) {
  return String(value === null || value === undefined ? '' : value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function isAvatarUrl(value) {
  if (typeof value !== 'string') return false;
  const trimmed = value.trim();
  if (!trimmed.startsWith('https://') && !trimmed.startsWith('http://')) return false;
  try {
    const parsed = new URL(trimmed);
    return parsed.protocol === 'https:' || parsed.protocol === 'http:';
  } catch (_) {
    return false;
  }
}

function renderAvatarHtml(avatar, fallback = '👤', alt = 'Profile avatar') {
  const val = typeof avatar === 'string' ? avatar.trim() : '';
  const fb = fallback || '👤';
  if (isAvatarUrl(val)) {
    return `<img src="${auctionEscape(val)}" alt="${auctionEscape(alt)}" class="avatar-img" referrerpolicy="no-referrer" data-fallback="${auctionEscape(fb)}" onerror="this.replaceWith(document.createTextNode(this.dataset.fallback || '👤'))">`;
  }
  return auctionEscape(val || fb);
}

function setAvatarContent(el, avatar, fallback = '👤', alt = 'Profile avatar') {
  if (!el) return;
  const val = typeof avatar === 'string' ? avatar.trim() : '';
  const fb = fallback || '👤';
  if (isAvatarUrl(val)) {
    const img = document.createElement('img');
    img.src = val;
    img.alt = alt;
    img.className = 'avatar-img';
    img.referrerPolicy = 'no-referrer';
    img.addEventListener('error', () => {
      img.replaceWith(document.createTextNode(fb));
    }, { once: true });
    el.replaceChildren(img);
  } else {
    el.textContent = val || fb;
  }
}

function auctionMoney(value) {
  const amount = Number(value || 0);
  return '₹' + amount.toLocaleString('en-IN', { maximumFractionDigits: 0 });
}

function auctionDateTime(iso) {
  if (!iso) return '';
  const date = new Date(iso);
  if (isNaN(date.getTime())) return '';
  return date.toLocaleString('en-IN', {
    day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit'
  });
}

function auctionTimeLeft(iso) {
  if (!iso) return 'open until driver allotted';
  const ms = new Date(iso).getTime() - Date.now();
  if (isNaN(ms)) return 'open until driver allotted';
  if (ms <= 0) return 'closed';
  const mins = Math.floor(ms / 60000);
  const hours = Math.floor(mins / 60);
  const days = Math.floor(hours / 24);
  if (days > 0) return 'closes in ' + days + 'd ' + (hours % 24) + 'h';
  if (hours > 0) return 'closes in ' + hours + 'h ' + (mins % 60) + 'm';
  return 'closes in ' + Math.max(1, mins) + 'm';
}

async function renderBiddingList() {
  const container = document.getElementById('bidding-cards-stream');
  if (!container) return;

  container.innerHTML = '<div style="text-align:center; padding:26px; color:#94a3b8; font-size:12.5px;">Loading live auctions…</div>';

  try {
    const res = await fetch('/api/driver/auctions', { headers: { 'Accept': 'application/json' } });
    const data = await res.json().catch(() => ({}));

    if (!res.ok) {
      container.innerHTML = '<div style="text-align:center; padding:30px; color:#94a3b8;">Live auctions are available to driver partners only.</div>';
      return;
    }

    const auctions = Array.isArray(data.auctions) ? data.auctions : [];
    const recentAllotted = Array.isArray(data.recent_allotted) ? data.recent_allotted : [];
    const viewerRole = window.CURRENT_USER ? window.CURRENT_USER.role : null;
    const isAdminViewer = viewerRole === 'admin' || data.is_admin === true;

    state.bidding.availableTrips = auctions;
    state.bidding.recentAllotted = recentAllotted;
    state.bidding.canBid = data.can_bid !== false;
    state.bidding.isAdminViewer = isAdminViewer;

    const freshCount = auctions.filter(a => a.current_lowest === null || a.current_lowest === undefined).length;
    const activeBidsCount = auctions.filter(a => a.current_lowest !== null && a.current_lowest !== undefined).length;
    const myBidsCount = auctions.filter(a => Number(a.my_bids || 0) > 0).length
      + recentAllotted.filter(item => item.allotted_to_you).length;
    const allottedCount = recentAllotted.length;
    const allCount = auctions.length + allottedCount;

    const setCount = (id, count) => {
      const el = document.getElementById(id);
      if (el) el.textContent = '(' + count + ')';
    };
    setCount('bidding-count-all', allCount);
    setCount('bidding-count-fresh', freshCount);
    setCount('bidding-count-active', activeBidsCount);
    setCount('bidding-count-mine', myBidsCount);
    setCount('bidding-count-allotted', allottedCount);

    renderFilteredBiddingCards();
  } catch (err) {
    console.error('renderBiddingList', err);
    container.innerHTML = '<div style="text-align:center; padding:30px; color:#94a3b8;">Could not load live auctions. Check your connection, then press Refresh.</div>';
  }
}

function getAuctionPricingBounds(auction) {
  const hasLowest = auction.current_lowest !== null && auction.current_lowest !== undefined;
  const ceiling = hasLowest ? Number(auction.current_lowest) : Number(auction.start_amount || 0);
  const maxAllowed = hasLowest ? Math.max(1, Math.floor(ceiling - 1)) : Math.max(1, Math.floor(ceiling));
  const minFloor = Math.max(1, Math.floor(Number(auction.min_driver_price || 1)));
  const effectiveMax = Math.max(minFloor, maxAllowed);
  const suggestedBid = effectiveMax > minFloor + 100 ? Math.floor(effectiveMax - 100) : minFloor;
  return { hasLowest, ceiling, minFloor, effectiveMax, suggestedBid };
}

function getAuctionStatusBadgeHtml(auction) {
  const myBids = Number(auction.my_bids || 0);
  const bidCount = Number(auction.bid_count || 0);
  const hasLowest = auction.current_lowest !== null && auction.current_lowest !== undefined;
  if (auction.you_are_lowest) {
    return '<span class="admin-badge badge-success" style="font-size:10px;">Lowest Bid</span>';
  }
  if (myBids > 0) {
    return '<span class="admin-badge badge-danger" style="font-size:10px;">Outbid</span>';
  }
  if (hasLowest) {
    return '<span class="admin-badge badge-gold" style="font-size:10px;">Bid Placed (' + bidCount + ')</span>';
  }
  return '<span class="admin-badge badge-info" style="font-size:10px;">Fresh</span>';
}

function buildAuctionBidBoxHtml(auction, canBidNow, canBidRole, isAdminViewer) {
  const auctionId = Number(auction.id || 0);
  const { minFloor, effectiveMax, suggestedBid } = getAuctionPricingBounds(auction);
  const termsUrl = (window.PLATFORM_SETTINGS && window.PLATFORM_SETTINGS.terms_conditions_url) || '/terms-conditions';
  const myBids = Number(auction.my_bids || 0);
  const remainingBids = Number(auction.remaining_bids ?? 0);
  const action = myBids > 0 ? 'Confirm New Bid' : 'Submit Bid';

  if (canBidNow && remainingBids > 0 && auction.is_open !== false) {
    return '<div class="auction-bid-box">'
      + '<div class="auction-bid-box-head">'
      + '<span>I will accept this booking at price (<strong style="color:var(--text-main);">' + auctionMoney(minFloor) + ' – ' + auctionMoney(effectiveMax) + '</strong> &bull; <span style="color:var(--success); font-weight:600;">' + auctionMoney(minFloor) + ' wins immediately</span>)</span>'
      + '<span style="color:var(--text-muted);">' + remainingBids + ' bid' + (remainingBids === 1 ? '' : 's') + ' left</span>'
      + '</div>'
      + '<div class="auction-bid-input-row">'
      + '<input type="number" id="console-bid-input-' + auctionId + '" class="form-control" inputmode="numeric" min="' + minFloor + '" max="' + effectiveMax + '" step="1" placeholder="e.g. ' + suggestedBid + '" style="flex:1; min-width:140px; height:34px; font-size:13px; font-weight:700;" oninput="updateConsoleBidPreview(' + auctionId + ',\'' + auctionEscape(auction.pickup_city) + '\',\'' + auctionEscape(auction.drop_city) + '\')" onkeydown="if(event.key===\'Enter\'){event.preventDefault();submitConsoleAuctionBid(\'' + auctionEscape(auction.token) + '\',' + auctionId + ');}">'
      + '<button type="button" id="console-bid-btn-' + auctionId + '" class="btn btn-sm btn-primary" onclick="submitConsoleAuctionBid(\'' + auctionEscape(auction.token) + '\',' + auctionId + ')">'
      + '<span class="material-symbols-outlined" style="font-size:15px;">gavel</span>'
      + '<span>' + action + '</span>'
      + '</button>'
      + '</div>'
      + '<div id="console-bid-preview-' + auctionId + '" style="font-size:11.5px; color:var(--text-main); font-weight:600; background:var(--surface-card); border:1px dashed var(--outline); border-radius:6px; padding:6px 9px;">Enter your amount above: <em>"I will accept this booking (' + auctionEscape(auction.pickup_city) + ' &rarr; ' + auctionEscape(auction.drop_city) + ') at price ₹___."</em></div>'
      + '<label class="auction-bid-terms">'
      + '<input type="checkbox" id="console-bid-terms-' + auctionId + '" style="margin-top:2px; accent-color:var(--primary);">'
      + '<span>I agree to the <a href="' + auctionEscape(termsUrl) + '" target="_blank" rel="noopener" style="color:var(--primary); font-weight:600; text-decoration:underline;">Terms &amp; Conditions</a> and confirm I will accept and complete this booking at my quoted price if allotted.</span>'
      + '</label>'
      + '<div id="console-bid-msg-' + auctionId + '" class="auction-bid-feedback"></div>'
      + '</div>';
  }
  if (canBidRole && remainingBids === 0) {
    return '<div style="width:100%; font-size:11.5px; color:#92400e; background:#fffbeb; border:1px solid #fde68a; border-radius:8px; padding:8px 10px;">You have reached the bid limit for this auction.</div>';
  }
  if (isAdminViewer && !state.bidding.canBid) {
    return '<div style="width:100%; font-size:11.5px; color:#475569; background:var(--surface-base); border:1px solid var(--outline); border-radius:8px; padding:8px 10px;">Register at least one driver profile in the fleet to submit bids from Admin access.</div>';
  }
  return '';
}

function auctionMatchesSearch(item, q) {
  if (!q) return true;
  const hay = [
    item.booking_reference,
    item.pickup_city,
    item.drop_city,
    item.service_type,
    item.trip_type,
    item.departure_at ? auctionDateTime(item.departure_at) : ''
  ].join(' ').toLowerCase();
  return hay.includes(q);
}

function renderFilteredBiddingCards() {
  const container = document.getElementById('bidding-cards-stream');
  if (!container) return;

  const auctionsAll = Array.isArray(state.bidding.availableTrips) ? state.bidding.availableTrips : [];
  const recentAllottedAll = Array.isArray(state.bidding.recentAllotted) ? state.bidding.recentAllotted : [];
  const activeFilter = state.bidding.filter || 'all';
  const searchQuery = String(state.bidding.search || '').trim().toLowerCase();
  const viewMode = state.bidding.viewMode || 'table';
  const expandedId = state.bidding.expandedId;
  const viewerRole = window.CURRENT_USER ? window.CURRENT_USER.role : null;
  const isAdminViewer = Boolean(state.bidding.isAdminViewer);
  const canBidRole = viewerRole === 'driver' || isAdminViewer;
  const canBidNow = state.bidding.canBid !== false && canBidRole;

  document.querySelectorAll('[data-bid-view]').forEach(function (el) {
    el.classList.toggle('active', el.dataset.bidView === viewMode);
  });

  const verificationBanner = (!state.bidding.canBid && !isAdminViewer)
    ? '<div style="text-align:center; padding:12px 14px; margin-bottom:12px; color:#92400e; background:#fffbeb; border:1px solid #fde68a; border-radius:12px; font-size:12px;">Your driver profile is pending verification. Auctions are visible now; bidding unlocks once operations approves your profile.</div>'
    : '';

  let filteredAuctions = auctionsAll;
  let filteredAllotted = recentAllottedAll;

  if (activeFilter === 'fresh') {
    filteredAuctions = auctionsAll.filter(a => a.current_lowest === null || a.current_lowest === undefined);
    filteredAllotted = [];
  } else if (activeFilter === 'active_bids') {
    filteredAuctions = auctionsAll.filter(a => a.current_lowest !== null && a.current_lowest !== undefined);
    filteredAllotted = [];
  } else if (activeFilter === 'my_bids') {
    filteredAuctions = auctionsAll.filter(a => Number(a.my_bids || 0) > 0);
    filteredAllotted = recentAllottedAll.filter(item => item.allotted_to_you);
  } else if (activeFilter === 'allotted') {
    filteredAuctions = [];
    filteredAllotted = recentAllottedAll;
  }

  if (searchQuery) {
    filteredAuctions = filteredAuctions.filter(a => auctionMatchesSearch(a, searchQuery));
    filteredAllotted = filteredAllotted.filter(item => auctionMatchesSearch(item, searchQuery));
  }

  const totalVisible = filteredAuctions.length + filteredAllotted.length;
  const countLabel = document.getElementById('driver-auctions-visible-count');
  if (countLabel) {
    countLabel.textContent = searchQuery
      ? `Showing ${totalVisible} matching ${totalVisible === 1 ? 'auction' : 'auctions'}`
      : `Showing ${totalVisible} ${totalVisible === 1 ? 'auction' : 'auctions'}`;
  }

  if (!filteredAuctions.length && !filteredAllotted.length) {
    const emptyTitles = {
      all: 'No live outstation auctions are open right now',
      fresh: 'No fresh auctions without bids right now',
      active_bids: 'No open auctions with bids placed right now',
      my_bids: 'You have not placed any bids yet',
      allotted: 'No allotted auctions yet'
    };
    const emptyTitle = searchQuery ? 'No matching auctions found' : (emptyTitles[activeFilter] || emptyTitles.all);
    const emptySub = searchQuery
      ? 'Try clearing your search or switching back to All auctions.'
      : 'Open trips appear here so you can quote within the allowed floor and cap.';
    const resetBtn = (activeFilter !== 'all' || searchQuery)
      ? '<button type="button" class="btn btn-sm btn-primary" onclick="clearDriverAuctionSearch(); setDriverAuctionFilter(\'all\')"><span>Reset Search &amp; Filters</span></button>'
      : (isAdminViewer
        ? '<button type="button" class="btn btn-sm btn-primary" onclick="switchTab(\'admin\'); switchAdminSection(\'bookings\');"><span class="material-symbols-outlined" style="font-size:15px;">gavel</span><span>Open Auction in Admin Panel</span></button>'
        : '');

    container.innerHTML = verificationBanner
      + '<div class="driver-empty-card">'
      + '<span class="material-symbols-outlined" aria-hidden="true" style="font-size:34px; color:#cbd5e1; display:block; margin-bottom:6px;">gavel</span>'
      + '<div style="font-weight:700; font-size:14px; color:#334155;">' + auctionEscape(emptyTitle) + '</div>'
      + '<p style="font-size:12px; margin:6px auto 14px; max-width:440px; color:#64748b; line-height:1.5;">' + auctionEscape(emptySub) + '</p>'
      + '<div style="display:flex; justify-content:center; gap:8px; flex-wrap:wrap;">'
      + resetBtn
      + '<button type="button" class="btn btn-sm btn-outline" onclick="refreshDriverAuctions()">'
      + '<span class="material-symbols-outlined" aria-hidden="true" style="font-size:15px;">refresh</span>'
      + '<span>Refresh Auctions</span>'
      + '</button>'
      + '</div>'
      + '</div>';
    return;
  }

  if (viewMode === 'table') {
    const openRowsHtml = filteredAuctions.map(function (auction) {
      const auctionId = Number(auction.id || 0);
      const { hasLowest, minFloor, effectiveMax } = getAuctionPricingBounds(auction);
      const lowest = hasLowest ? auctionMoney(auction.current_lowest) : '—';
      const badge = getAuctionStatusBadgeHtml(auction);
      const distanceText = auction.distance_km ? (auction.distance_km + ' km') : 'On req';
      const departure = auction.departure_at ? auctionDateTime(auction.departure_at) : 'TBD';
      const myBids = Number(auction.my_bids || 0);
      const remainingBids = Number(auction.remaining_bids ?? 0);
      const myLatestVal = auction.my_latest_bid !== null && auction.my_latest_bid !== undefined
        ? auctionMoney(auction.my_latest_bid)
        : null;
      const isExpanded = expandedId === auctionId;
      const actionLabel = isExpanded ? 'Close' : (myBids > 0 ? 'Lower Bid' : 'Place Bid');
      const canPlaceHere = canBidNow && remainingBids > 0 && auction.is_open !== false;

      const mainRow = '<tr class="driver-auction-row">'
        + '<td data-col="booking">'
        + '<a href="' + auctionEscape(auction.bid_url) + '" class="booking-ref-link">' + auctionEscape(auction.booking_reference) + '</a>'
        + '<div class="cell-subtext">' + auctionEscape(auctionTimeLeft(auction.closes_at)) + '</div>'
        + '</td>'
        + '<td data-col="route">'
        + '<div class="cell-primary-text">' + auctionEscape(auction.pickup_city) + ' &rarr; ' + auctionEscape(auction.drop_city) + '</div>'
        + '<div class="cell-subtext">' + auctionEscape(distanceText) + ' &bull; ' + auctionEscape(departure) + '</div>'
        + '</td>'
        + '<td data-col="status">'
        + badge
        + (myLatestVal ? '<div class="cell-subtext">Your Bid: <strong>' + myLatestVal + '</strong></div>' : '')
        + '</td>'
        + '<td data-col="price">'
        + '<div class="cell-primary-text text-tabular" style="color:var(--success);">' + (hasLowest ? ('Lowest ' + lowest) : ('Cap ' + auctionMoney(auction.start_amount))) + '</div>'
        + '<div class="cell-subtext">Range ' + auctionMoney(minFloor) + ' – ' + auctionMoney(effectiveMax) + '</div>'
        + '</td>'
        + '<td data-col="actions" style="text-align:right; white-space:nowrap;">'
        + '<div class="admin-actions-compact">'
        + (canPlaceHere
          ? '<button type="button" class="btn btn-sm ' + (isExpanded ? 'btn-outline' : 'btn-primary') + ' driver-table-bid-btn" onclick="toggleAuctionBidDrawer(' + auctionId + ')">'
            + '<span class="material-symbols-outlined" aria-hidden="true" style="font-size:14px;">' + (isExpanded ? 'expand_less' : 'gavel') + '</span>'
            + '<span>' + actionLabel + '</span>'
            + '</button>'
          : '<span class="admin-badge badge-secondary" style="font-size:10px;">' + (remainingBids === 0 ? 'Limit Reached' : 'Pending KYC') + '</span>')
        + '<button type="button" class="btn-action-icon btn-action-view" onclick="openDriverAuctionDetails(' + auctionId + ')" aria-label="Quick view trip details for ' + auctionEscape(auction.booking_reference) + '" title="Trip Details">'
        + '<span class="material-symbols-outlined" aria-hidden="true">visibility</span>'
        + '</button>'
        + '<a class="btn-action-icon" style="background:#f8fafc; border-color:#e2e8f0; color:#475569; text-decoration:none;" href="' + auctionEscape(auction.bid_url) + '" aria-label="Open bid page for ' + auctionEscape(auction.booking_reference) + '" title="Open Bid Page">'
        + '<span class="material-symbols-outlined" aria-hidden="true">open_in_new</span>'
        + '</a>'
        + '</div>'
        + '</td>'
        + '</tr>';

      const drawerRow = isExpanded
        ? '<tr class="auction-bid-drawer-row"><td colspan="5">' + buildAuctionBidBoxHtml(auction, canBidNow, canBidRole, isAdminViewer) + '</td></tr>'
        : '';

      return mainRow + drawerRow;
    }).join('');

    const allottedRowsHtml = filteredAllotted.map(function (item) {
      const allottedBadge = item.allotted_to_you
        ? '<span class="admin-badge badge-success" style="font-size:10px;">Allotted to You</span>'
        : '<span class="admin-badge badge-gold" style="font-size:10px;">Allotted</span>';
      const dist = item.distance_km ? (item.distance_km + ' km') : 'On req';
      const dep = item.departure_at ? auctionDateTime(item.departure_at) : 'Scheduled';
      const payout = (item.allotted_to_you && item.winning_amount !== null && item.winning_amount !== undefined)
        ? auctionMoney(item.winning_amount)
        : '—';

      return '<tr class="driver-auction-row is-allotted" style="background:#f8fafc;">'
        + '<td data-col="booking"><span class="booking-ref-link">' + auctionEscape(item.booking_reference) + '</span><div class="cell-subtext">Driver allotted</div></td>'
        + '<td data-col="route"><div class="cell-primary-text">' + auctionEscape(item.pickup_city) + ' &rarr; ' + auctionEscape(item.drop_city) + '</div><div class="cell-subtext">' + auctionEscape(dist) + ' &bull; ' + auctionEscape(dep) + '</div></td>'
        + '<td data-col="status">' + allottedBadge + '</td>'
        + '<td data-col="price"><div class="cell-primary-text text-tabular" style="color:' + (item.allotted_to_you ? 'var(--success)' : '#64748b') + ';">' + payout + '</div><div class="cell-subtext">' + (item.allotted_to_you ? 'Your payout' : 'Closed') + '</div></td>'
        + '<td data-col="actions" style="text-align:right;"><span style="font-size:11px; color:var(--text-muted); font-weight:600;">Allotted</span></td>'
        + '</tr>';
    }).join('');

    container.innerHTML = verificationBanner
      + '<div class="auction-table-wrap admin-table-responsive driver-auctions-table-wrap">'
      + '<table class="admin-data-table admin-table-compact driver-auctions-table">'
      + '<thead><tr>'
      + '<th>BOOKING</th>'
      + '<th>ROUTE &amp; SCHEDULE</th>'
      + '<th>STATUS</th>'
      + '<th>LOWEST / RANGE</th>'
      + '<th style="text-align:right;">BID ACTION</th>'
      + '</tr></thead>'
      + '<tbody>' + openRowsHtml + allottedRowsHtml + '</tbody>'
      + '</table>'
      + '</div>';
    return;
  }

  // Rich Mobile-First Card View (default on < 768px, also available on desktop)
  const openCardsHtml = filteredAuctions.map(function (auction) {
    const auctionId = Number(auction.id || 0);
    const { hasLowest, ceiling, minFloor, effectiveMax } = getAuctionPricingBounds(auction);
    const lowest = hasLowest ? auctionMoney(auction.current_lowest) : '—';
    const badge = getAuctionStatusBadgeHtml(auction);
    const distanceText = auction.distance_km ? (auction.distance_km + ' km') : 'On request';
    const departure = auction.departure_at ? auctionDateTime(auction.departure_at) : 'TBD';
    const serviceLabel = [auction.service_type, auction.trip_type].filter(Boolean).map(v => String(v).toUpperCase()).join(' • ');
    const myBids = Number(auction.my_bids || 0);
    const remainingBids = Number(auction.remaining_bids ?? 0);
    const bidCount = Number(auction.bid_count || 0);
    const myLatestVal = auction.my_latest_bid !== null && auction.my_latest_bid !== undefined
      ? auctionMoney(auction.my_latest_bid)
      : null;

    const timeSub = auction.you_are_lowest
      ? ('you are leading • ' + auctionTimeLeft(auction.closes_at))
      : auctionTimeLeft(auction.closes_at);

    let priceHeadlineLeft = 'Cap ' + auctionMoney(auction.start_amount);
    let priceHeadlineRight = '<span class="driver-card-bid-pill is-fresh">0 Bids Yet</span>';

    if (auction.you_are_lowest && myLatestVal) {
      priceHeadlineLeft = 'Your Bid ' + myLatestVal;
      priceHeadlineRight = '<span class="driver-card-bid-pill is-lead">Cap ' + auctionMoney(auction.start_amount) + '</span>';
    } else if (hasLowest) {
      priceHeadlineLeft = 'Lowest ' + lowest;
      priceHeadlineRight = myBids > 0
        ? '<span class="driver-card-bid-pill is-outbid">Outbid • Cap ' + auctionMoney(auction.start_amount) + '</span>'
        : '<span class="driver-card-bid-pill">' + bidCount + ' ' + (bidCount === 1 ? 'Bid' : 'Bids') + ' • Cap ' + auctionMoney(auction.start_amount) + '</span>';
    }

    const canPlaceSheet = canBidNow && remainingBids > 0 && auction.is_open !== false;
    const ctaLabel = myBids > 0 ? 'Lower Bid' : 'Place Bid';
    const cardStateCls = auction.you_are_lowest ? 'is-leading' : (myBids > 0 ? 'is-outbid' : '');

    let primaryCtaHtml = '';
    if (canPlaceSheet) {
      primaryCtaHtml = '<button type="button" class="driver-card-bid-cta" onclick="openDriverAuctionSheet(' + auctionId + ')">'
        + '<span class="material-symbols-outlined" aria-hidden="true" style="font-size:16px;">gavel</span>'
        + '<span>' + ctaLabel + '</span>'
        + '</button>';
    } else if (canBidRole && remainingBids === 0) {
      primaryCtaHtml = '<button type="button" class="driver-card-bid-cta is-disabled" disabled>'
        + '<span class="material-symbols-outlined" aria-hidden="true" style="font-size:16px;">block</span>'
        + '<span>Bid Limit Reached</span>'
        + '</button>';
    } else {
      primaryCtaHtml = '<button type="button" class="driver-card-bid-cta is-disabled" onclick="showToast(\'Bidding unlocks once your driver profile is verified.\', \'info\')">'
        + '<span class="material-symbols-outlined" aria-hidden="true" style="font-size:16px;">verified_user</span>'
        + '<span>Verification Pending</span>'
        + '</button>';
    }

    return '<article class="auction-card auction-card-compact driver-mobile-auction-card ' + cardStateCls + '">'
      + '<div class="driver-card-top">'
      + '<div style="min-width:0;">'
      + '<div class="driver-card-id-row">'
      + '<span class="driver-card-ref text-tabular">' + auctionEscape(auction.booking_reference) + '</span>'
      + (serviceLabel ? '<span class="driver-card-service-chip">' + auctionEscape(serviceLabel) + '</span>' : '')
      + '</div>'
      + '<p class="driver-card-sub">' + auctionEscape(timeSub) + '</p>'
      + '</div>'
      + badge
      + '</div>'

      + '<div class="driver-card-route-block">'
      + '<h3 class="driver-card-route">' + auctionEscape(auction.pickup_city) + ' &rarr; ' + auctionEscape(auction.drop_city) + '</h3>'
      + '<div class="driver-card-meta-line">'
      + '<span class="driver-card-meta-item">'
      + '<span class="material-symbols-outlined" aria-hidden="true">schedule</span>'
      + '<span>' + auctionEscape(departure) + '</span>'
      + '</span>'
      + '<span class="driver-card-meta-sep" aria-hidden="true">&bull;</span>'
      + '<span class="driver-card-meta-item is-dist">'
      + '<span class="material-symbols-outlined" aria-hidden="true">route</span>'
      + '<span>' + auctionEscape(distanceText) + '</span>'
      + '</span>'
      + '</div>'
      + '</div>'

      + '<div class="driver-card-pricing-box">'
      + '<div class="driver-card-price-row">'
      + '<span class="driver-card-price-main text-tabular">' + priceHeadlineLeft + '</span>'
      + priceHeadlineRight
      + '</div>'
      + '<p class="driver-card-range-sub text-tabular">'
      + 'Range ' + auctionMoney(minFloor) + ' – ' + auctionMoney(effectiveMax)
      + (myLatestVal && !auction.you_are_lowest ? (' &bull; You: <strong>' + myLatestVal + '</strong>') : '')
      + (canPlaceSheet ? (' &bull; ' + remainingBids + ' left') : '')
      + '</p>'
      + '</div>'

      + '<div class="driver-card-actions">'
      + primaryCtaHtml
      + '<button type="button" class="driver-card-icon-btn is-eye" onclick="openDriverAuctionDetails(' + auctionId + ')" aria-label="Quick view details for ' + auctionEscape(auction.booking_reference) + '" title="Quick View">'
      + '<span class="material-symbols-outlined" aria-hidden="true">visibility</span>'
      + '</button>'
      + '<a class="driver-card-icon-btn is-link" href="' + auctionEscape(auction.bid_url) + '" aria-label="Open full bid page for ' + auctionEscape(auction.booking_reference) + '" title="Open Bid Page">'
      + '<span class="material-symbols-outlined" aria-hidden="true">open_in_new</span>'
      + '</a>'
      + '</div>'
      + '</article>';
  }).join('');

  const allottedCardsHtml = filteredAllotted.length
    ? '<div class="driver-allotted-section">'
    + '<div class="text-micro" style="color:var(--text-muted); margin-bottom:8px;">Allotted Trips</div>'
    + '<div class="driver-allotted-grid">'
    + filteredAllotted.map(function (item) {
      const allottedBadge = item.allotted_to_you
        ? '<span class="admin-badge badge-success" style="font-size:10px;">Allotted to You</span>'
        : '<span class="admin-badge badge-gold" style="font-size:10px;">Allotted</span>';
      const dist = item.distance_km ? item.distance_km + ' km' : 'On request';
      const dep = item.departure_at ? auctionDateTime(item.departure_at) : 'Scheduled';
      const payoutHtml = (item.allotted_to_you && item.winning_amount !== null && item.winning_amount !== undefined)
        ? '<div class="driver-card-pricing-box" style="padding:8px 10px;"><div class="driver-card-price-row"><span class="driver-card-price-main text-tabular">Your Payout ' + auctionMoney(item.winning_amount) + '</span><button type="button" class="btn btn-xs btn-primary" onclick="switchTab(\'driver-trips\')">Open Trip</button></div></div>'
        : '';

      return '<article class="auction-card auction-card--allotted auction-card-compact driver-mobile-auction-card">'
        + '<div class="driver-card-top">'
        + '<div><span class="driver-card-ref text-tabular">' + auctionEscape(item.booking_reference) + '</span><p class="driver-card-sub">Driver allotted</p></div>'
        + allottedBadge
        + '</div>'
        + '<div class="driver-card-route-block">'
        + '<h3 class="driver-card-route">' + auctionEscape(item.pickup_city) + ' &rarr; ' + auctionEscape(item.drop_city) + '</h3>'
        + '<div class="driver-card-meta-line"><span>' + auctionEscape(dist) + '</span><span aria-hidden="true">&bull;</span><span>' + auctionEscape(dep) + '</span></div>'
        + '</div>'
        + payoutHtml
        + '</article>';
    }).join('')
    + '</div>'
    + '</div>'
    : '';

  container.innerHTML = verificationBanner
    + '<div class="driver-cards-grid">' + openCardsHtml + '</div>'
    + allottedCardsHtml;
}

window.openDriverAuctionSheet = function (auctionId) {
  const list = Array.isArray(state.bidding?.availableTrips) ? state.bidding.availableTrips : [];
  const auction = list.find(a => Number(a.id) === Number(auctionId));
  const dialog = document.getElementById('driver-auction-sheet-dialog');
  if (!auction || !dialog) {
    if (auction && auction.bid_url) window.location.href = auction.bid_url;
    return;
  }

  initDriverAuctionSheetDialog();
  state.bidding.activeSheetAuctionId = Number(auction.id);

  const { hasLowest, minFloor, effectiveMax, suggestedBid } = getAuctionPricingBounds(auction);
  const remainingBids = Number(auction.remaining_bids ?? 0);
  const myBids = Number(auction.my_bids || 0);
  const distText = auction.distance_km ? `${auction.distance_km} km` : 'On request';
  const depText = auction.departure_at ? auctionDateTime(auction.departure_at) : 'TBD';
  const termsUrl = (window.PLATFORM_SETTINGS && window.PLATFORM_SETTINGS.terms_conditions_url) || '/terms-conditions';

  const setText = (id, text) => {
    const el = document.getElementById(id);
    if (el) el.textContent = text;
  };

  setText('driver-sheet-booking-ref', auction.booking_reference || '');
  setText('driver-sheet-bids-left', `${remainingBids} bid${remainingBids === 1 ? '' : 's'} left`);
  setText('driver-sheet-title', `${auction.pickup_city || '—'} → ${auction.drop_city || '—'}`);
  setText('driver-sheet-schedule', `${distText} • ${depText}`);
  setText('driver-sheet-min-price', auctionMoney(minFloor));
  setText('driver-sheet-current-lead', hasLowest ? auctionMoney(auction.current_lowest) : 'No bids');
  setText('driver-sheet-max-price', auctionMoney(effectiveMax));
  setText('driver-sheet-slider-min', auctionMoney(minFloor));
  setText('driver-sheet-slider-max', auctionMoney(effectiveMax));
  setText('driver-sheet-submit-label', myBids > 0 ? 'Confirm Lower Bid' : 'Submit Lower Bid');

  const termsLink = document.getElementById('driver-sheet-terms-link');
  if (termsLink) termsLink.href = termsUrl;

  const termsCheck = document.getElementById('driver-sheet-terms-checkbox');
  if (termsCheck) termsCheck.checked = false;

  const feedbackEl = document.getElementById('driver-sheet-feedback');
  if (feedbackEl) {
    feedbackEl.textContent = '';
    feedbackEl.className = 'auction-bid-feedback';
  }

  const input = document.getElementById('driver-sheet-bid-input');
  const slider = document.getElementById('driver-sheet-bid-slider');
  if (input) {
    input.min = String(minFloor);
    input.max = String(effectiveMax);
    input.value = String(suggestedBid);
  }
  if (slider) {
    slider.min = String(minFloor);
    slider.max = String(effectiveMax);
    slider.value = String(suggestedBid);
  }

  // Quick-step chips for fast one-handed tapping on mobile
  const quickBox = document.getElementById('driver-sheet-quick-steps');
  if (quickBox) {
    const span = effectiveMax - minFloor;
    const stepCandidates = [
      { label: 'Instant Win (' + auctionMoney(minFloor) + ')', val: minFloor, win: true },
      span >= 200 ? { label: '-₹100', val: Math.max(minFloor, effectiveMax - 100), win: false } : null,
      span >= 500 ? { label: '-₹250', val: Math.max(minFloor, effectiveMax - 250), win: false } : null,
      span >= 1000 ? { label: '-₹500', val: Math.max(minFloor, effectiveMax - 500), win: false } : null
    ].filter(Boolean);
    quickBox.innerHTML = stepCandidates.map(s =>
      `<button type="button" class="driver-sheet-quick-btn ${s.win ? 'is-win' : ''}" onclick="setDriverSheetQuickBid(${s.val})">${auctionEscape(s.label)}</button>`
    ).join('');
  }

  updateDriverSheetUi(suggestedBid, auction);

  if (typeof dialog.showModal === 'function') {
    if (!dialog.open) dialog.showModal();
  } else {
    dialog.setAttribute('open', '');
  }
};

window.closeDriverAuctionSheet = function () {
  const dialog = document.getElementById('driver-auction-sheet-dialog');
  if (!dialog) return;
  if (typeof dialog.close === 'function' && dialog.open) {
    dialog.close();
  } else {
    dialog.removeAttribute('open');
  }
};

function updateDriverSheetUi(amount, auction) {
  if (!auction) return;
  const { minFloor, effectiveMax } = getAuctionPricingBounds(auction);
  const num = Number(amount || 0);
  const badge = document.getElementById('driver-sheet-savings-badge');
  if (badge) {
    if (num >= minFloor && num <= effectiveMax) {
      if (num === minFloor) {
        badge.textContent = 'Instant-Win Floor!';
        badge.className = 'driver-sheet-savings-pill is-win';
      } else {
        badge.textContent = `${auctionMoney(effectiveMax - num)} below cap`;
        badge.className = 'driver-sheet-savings-pill';
      }
    } else if (num > effectiveMax) {
      badge.textContent = `Exceeds max (${auctionMoney(effectiveMax)})`;
      badge.className = 'driver-sheet-savings-pill is-warn';
    } else if (num > 0 && num < minFloor) {
      badge.textContent = `Below floor (${auctionMoney(minFloor)})`;
      badge.className = 'driver-sheet-savings-pill is-warn';
    } else {
      badge.textContent = `Range ${auctionMoney(minFloor)}–${auctionMoney(effectiveMax)}`;
      badge.className = 'driver-sheet-savings-pill';
    }
  }

  const preview = document.getElementById('driver-sheet-statement-preview');
  if (preview) {
    if (num > 0) {
      preview.innerHTML = 'I will accept this booking (<strong>' + auctionEscape(auction.pickup_city) + ' &rarr; ' + auctionEscape(auction.drop_city) + '</strong>) at price <strong style="color:var(--gold-dark);">' + auctionMoney(num) + '</strong>.';
    } else {
      preview.innerHTML = 'Enter your amount above: <em>"I will accept this booking (' + auctionEscape(auction.pickup_city) + ' &rarr; ' + auctionEscape(auction.drop_city) + ') at price ₹___."</em>';
    }
  }
}

window.syncDriverSheetBidFromSlider = function (val) {
  const list = Array.isArray(state.bidding?.availableTrips) ? state.bidding.availableTrips : [];
  const auction = list.find(a => Number(a.id) === Number(state.bidding.activeSheetAuctionId));
  const input = document.getElementById('driver-sheet-bid-input');
  if (input) input.value = String(val);
  updateDriverSheetUi(Number(val), auction);
};

window.syncDriverSheetBidFromInput = function (val) {
  const list = Array.isArray(state.bidding?.availableTrips) ? state.bidding.availableTrips : [];
  const auction = list.find(a => Number(a.id) === Number(state.bidding.activeSheetAuctionId));
  if (!auction) return;
  const { minFloor, effectiveMax } = getAuctionPricingBounds(auction);
  const numVal = Number(val);
  const slider = document.getElementById('driver-sheet-bid-slider');
  if (slider && numVal > 0) {
    slider.value = String(Math.min(effectiveMax, Math.max(minFloor, Math.round(numVal))));
  }
  updateDriverSheetUi(numVal, auction);
};

window.setDriverSheetQuickBid = function (val) {
  const input = document.getElementById('driver-sheet-bid-input');
  const slider = document.getElementById('driver-sheet-bid-slider');
  if (input) input.value = String(val);
  if (slider) slider.value = String(val);
  const list = Array.isArray(state.bidding?.availableTrips) ? state.bidding.availableTrips : [];
  const auction = list.find(a => Number(a.id) === Number(state.bidding.activeSheetAuctionId));
  updateDriverSheetUi(Number(val), auction);
};

window.submitDriverSheetBid = async function () {
  const list = Array.isArray(state.bidding?.availableTrips) ? state.bidding.availableTrips : [];
  const auction = list.find(a => Number(a.id) === Number(state.bidding.activeSheetAuctionId));
  if (!auction) return;

  const input = document.getElementById('driver-sheet-bid-input');
  const terms = document.getElementById('driver-sheet-terms-checkbox');
  const btn = document.getElementById('driver-sheet-submit-btn');
  const label = document.getElementById('driver-sheet-submit-label');
  const feedback = document.getElementById('driver-sheet-feedback');

  const showMsg = (text, ok) => {
    if (!feedback) return;
    feedback.textContent = text;
    feedback.className = 'auction-bid-feedback ' + (ok ? 'ok' : 'error');
  };

  const { minFloor, effectiveMax } = getAuctionPricingBounds(auction);
  const amount = Number(input ? input.value : 0);

  if (!amount || isNaN(amount) || amount < minFloor || amount > effectiveMax) {
    showMsg(`Enter a bid between ${auctionMoney(minFloor)} and ${auctionMoney(effectiveMax)}.`, false);
    if (input) input.focus();
    return;
  }

  if (terms && !terms.checked) {
    showMsg('Please agree to the Terms & Conditions before placing your bid.', false);
    terms.focus();
    return;
  }

  const origLabel = label ? label.textContent : 'Submit Lower Bid';
  if (btn) btn.disabled = true;
  if (label) label.textContent = 'Submitting…';

  try {
    const res = await fetch('/api/bidding/' + encodeURIComponent(auction.token) + '/bids', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json'
      },
      body: JSON.stringify({ amount: amount, agreed_terms: true })
    });
    const data = await res.json().catch(() => ({}));

    if (!res.ok || !data.success) {
      const errText = data.message || 'Could not place bid. Check the amount and try again.';
      showMsg(errText, false);
      if (typeof showToast === 'function') showToast(errText, 'warning');
      return;
    }

    if (typeof showToast === 'function') {
      showToast(data.message || 'Bid placed! You are currently the lowest bidder.', 'success');
    }
    window.closeDriverAuctionSheet();
    await renderBiddingList();
    if (data.instant_win) {
      if (typeof window.refreshDriverTripsList === 'function') window.refreshDriverTripsList();
      if (typeof window.refreshDriverPaymentHistory === 'function') window.refreshDriverPaymentHistory();
    }
  } catch (err) {
    console.error('submitDriverSheetBid', err);
    showMsg('Network error while placing bid. Please try again.', false);
  } finally {
    if (btn) btn.disabled = false;
    if (label) label.textContent = origLabel;
  }
};

window.updateConsoleBidPreview = function (auctionId, pickupCity, dropCity) {
  const input = document.getElementById('console-bid-input-' + auctionId);
  const preview = document.getElementById('console-bid-preview-' + auctionId);
  if (!preview) return;
  const val = Number(input ? input.value : 0);
  if (val > 0) {
    preview.innerHTML = 'I will accept this booking (<strong>' + auctionEscape(pickupCity) + ' &rarr; ' + auctionEscape(dropCity) + '</strong>) at price <strong style="color:var(--gold-dark);">' + auctionMoney(val) + '</strong>.';
  } else {
    preview.innerHTML = 'Enter your amount above: <em>"I will accept this booking (' + auctionEscape(pickupCity) + ' &rarr; ' + auctionEscape(dropCity) + ') at price ₹___."</em>';
  }
};

window.submitConsoleAuctionBid = async function (token, auctionId) {
  const input = document.getElementById('console-bid-input-' + auctionId);
  const terms = document.getElementById('console-bid-terms-' + auctionId);
  const btn = document.getElementById('console-bid-btn-' + auctionId);
  const msg = document.getElementById('console-bid-msg-' + auctionId);

  const showMsg = (text, ok) => {
    if (!msg) return;
    msg.textContent = text;
    msg.className = 'auction-bid-feedback ' + (ok ? 'ok' : 'error');
  };

  const amount = Number(input ? input.value : 0);
  if (!amount || amount < 1) {
    showMsg('Enter your bid amount in rupees.', false);
    if (input) input.focus();
    return;
  }

  if (terms && !terms.checked) {
    showMsg('Please agree to the Terms & Conditions before placing your bid.', false);
    terms.focus();
    return;
  }

  const origHtml = btn ? btn.innerHTML : '';
  if (btn) {
    btn.disabled = true;
    btn.textContent = 'Submitting…';
  }

  try {
    const res = await fetch('/api/bidding/' + encodeURIComponent(token) + '/bids', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json'
      },
      body: JSON.stringify({ amount: amount, agreed_terms: true })
    });
    const data = await res.json().catch(() => ({}));

    if (!res.ok || !data.success) {
      const errText = data.message || 'Could not place bid. Check the amount and try again.';
      showMsg(errText, false);
      if (typeof showToast === 'function') showToast(errText, 'warning');
      return;
    }

    if (typeof showToast === 'function') {
      showToast(data.message || 'Bid placed! You are currently the lowest bidder.', 'success');
    }
    await renderBiddingList();
  } catch (err) {
    console.error('submitConsoleAuctionBid', err);
    showMsg('Network error while placing bid. Please try again.', false);
  } finally {
    if (btn && document.body.contains(btn)) {
      btn.disabled = false;
      btn.innerHTML = origHtml;
    }
  }
};

function getPlatformSupportContact() {
  const settings = window.PLATFORM_SETTINGS || {};
  const phone = String(settings.legal_contact_helpline || settings.invoice_support_phone || '700 3434 088').trim() || '700 3434 088';
  const cleanDigits = phone.replace(/[^0-9+]/g, '') || '7003434088';
  const email = String(settings.legal_contact_email || 'support@intercitywheels.com').trim() || 'support@intercitywheels.com';
  return { phone, telHref: `tel:${cleanDigits}`, email };
}

function showDriverDetailsScreen(title, icon, rows, note, extraActionsHtml = '') {
  const modal = document.getElementById('driver-item-details-modal');
  const titleEl = document.getElementById('driver-details-title');
  const iconEl = document.getElementById('driver-details-icon');
  const bodyEl = document.getElementById('driver-details-body');
  if (!modal || !bodyEl) return;
  if (titleEl) titleEl.textContent = title || 'Details';
  if (iconEl) iconEl.textContent = icon || 'info';
  const rowsHtml = (rows || []).map(r =>
    '<div class="driver-details-row">'
    + '<span class="driver-details-label">' + auctionEscape(r.label) + '</span>'
    + '<span class="driver-details-value">' + auctionEscape(r.value) + '</span>'
    + '</div>'
  ).join('');
  const noteHtml = note
    ? '<div style="margin-top:10px; padding:10px 12px; background:#fffbeb; border:1px solid #fde68a; border-radius:8px; font-size:11.5px; color:#92400e;">' + auctionEscape(note) + '</div>'
    : '';
  const support = getPlatformSupportContact();
  const supportFooterHtml = `<div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-top:14px; padding-top:10px; border-top:1px solid #e2e8f0;">
    <div style="display:flex; gap:6px; flex-wrap:wrap;">
      ${extraActionsHtml || ''}
      <a href="${auctionEscape(support.telHref)}" class="btn btn-sm btn-outline" style="text-decoration:none;">
        <span class="material-symbols-outlined" style="font-size:15px;">support_agent</span>
        <span>Support: ${auctionEscape(support.phone)}</span>
      </a>
      <a href="mailto:${auctionEscape(support.email)}" class="btn btn-sm btn-outline" style="text-decoration:none;">
        <span class="material-symbols-outlined" style="font-size:15px;">mail</span>
        <span>Email</span>
      </a>
    </div>
    <button type="button" class="btn btn-sm btn-secondary" onclick="closeModal('driver-item-details-modal')">Close</button>
  </div>`;
  bodyEl.innerHTML = '<div class="driver-details-grid">' + rowsHtml + '</div>' + noteHtml + supportFooterHtml;
  modal.classList.add('active');
}

function openDriverVehicleDetails(v) {
  if (!v) return;
  const berths = Number(v.berth_capacity || 0) > 0 ? ', ' + v.berth_capacity + ' Berths' : '';
  showDriverDetailsScreen(v.vehicle_model || 'Vehicle Details', 'directions_car', [
    { label: 'Registration Plate', value: v.vehicle_plate || '—' },
    { label: 'Approval Status', value: v.status || 'Pending' },
    { label: 'Fleet Class', value: (v.fleet_category || '—').toUpperCase() },
    { label: 'Capacity', value: (v.seating_capacity || 0) + ' Seats' + berths },
    { label: 'Fuel Type', value: v.fuel_type || 'Diesel' },
    { label: 'Year', value: v.manufacturing_year || '—' },
    { label: 'RC Number', value: v.rc_number || '—' }
  ], v.admin_notes ? 'Admin Note: ' + v.admin_notes : '');
}

function computeDriverCollectDue(dt) {
  if (!dt || dt.driver_collected_at) return 0;
  if (dt.payment_mode === 'part_pay' && Number(dt.balance_amount || 0) > 0) {
    return Number(dt.balance_amount);
  }
  const collectStatuses = ['pay_on_pickup', 'driver_collect', 'upi_rejected', 'pending_upi_verification', 'awaiting_upi_utr'];
  if (dt.payment_collection_by === 'driver' || collectStatuses.includes(dt.payment_status)) {
    const bal = Number(dt.balance_amount || 0);
    return bal > 0 ? bal : Number(dt.total_amount || 0);
  }
  return 0;
}

function openDriverTripDetails(dt) {
  if (!dt) return;
  const due = computeDriverCollectDue(dt);
  const totalFare = Number(dt.total_amount || 0);
  const collected = dt.driver_collected_at ? Number(dt.driver_collected_amount || 0) : 0;
  const bidAmt = dt.assigned_bid?.bid_amount != null
    ? Number(dt.assigned_bid.bid_amount)
    : (dt.driver_payout_amount != null ? Number(dt.driver_payout_amount) : null);
  const payout = bidAmt != null ? bidAmt : Math.round(totalFare * 0.9);
  const platformPaid = dt.payment_status === 'paid'
    ? (collected > 0 ? Math.max(0, totalFare - collected) : totalFare)
    : (dt.payment_status === 'partial_paid' ? Number(dt.advance_amount || 0) : 0);
  const collectionText = dt.driver_collected_at
    ? `Collected ₹${collected.toLocaleString('en-IN')} on completion`
    : (due > 0
      ? `Collect ₹${due.toLocaleString('en-IN')} from passenger when drive completes`
      : 'Prepaid (Confirmed by Platform — Collect ₹0)');
  const unlockedStates = ['Driver Assigned', 'Confirmed', 'Started', 'Completed'];
  const canCallCustomer = unlockedStates.includes(dt.status) && dt.customer_phone;
  const custTel = canCallCustomer ? `tel:${String(dt.customer_phone).replace(/[^0-9+]/g, '') || dt.customer_phone}` : '';
  const extraCallBtn = canCallCustomer
    ? `<a href="${auctionEscape(custTel)}" class="btn btn-sm btn-primary" style="text-decoration:none;"><span class="material-symbols-outlined" style="font-size:15px;">call</span><span>Call Customer</span></a>`
    : '';
  showDriverDetailsScreen('Trip ' + (dt.booking_reference || ''), 'local_taxi', [
    { label: 'Status', value: dt.status || '—' },
    { label: 'Route', value: dt.route_summary || '—' },
    { label: 'Passenger', value: (dt.customer_name || '—') + (dt.customer_phone ? ' (' + dt.customer_phone + ')' : '') },
    { label: 'Pickup Location', value: dt.pickup_location || '—' },
    { label: 'Drop Location', value: dt.drop_location || '—' },
    { label: 'Total Fare', value: '₹' + totalFare.toLocaleString('en-IN') + ' (Tolls & taxes included)' },
    { label: bidAmt != null ? 'Your Winning Bid' : 'Standard Payout (90%)', value: '₹' + payout.toLocaleString('en-IN') },
    { label: 'Paid Online to Platform', value: '₹' + platformPaid.toLocaleString('en-IN') },
    { label: 'Payment Status', value: `${(dt.payment_mode || 'full_online').toUpperCase()} · ${(dt.payment_status || 'paid').replace(/_/g, ' ')}` },
    { label: 'Collection Duty', value: collectionText }
  ], due > 0 ? 'Take responsibility for collecting the due fare from the passenger before marking the drive completed.' : '', extraCallBtn);
}

function openDriverAuctionDetails(auctionId) {
  const list = (state && state.bidding && Array.isArray(state.bidding.availableTrips)) ? state.bidding.availableTrips : [];
  const a = list.find(item => Number(item.id) === Number(auctionId));
  if (!a) return;
  const { minFloor, effectiveMax } = getAuctionPricingBounds(a);
  const viewerRole = window.CURRENT_USER ? window.CURRENT_USER.role : null;
  const canBidNow = state.bidding.canBid !== false && (viewerRole === 'driver' || Boolean(state.bidding.isAdminViewer));
  const canPlace = canBidNow && Number(a.remaining_bids ?? 0) > 0 && a.is_open !== false;
  const placeBidBtn = canPlace
    ? `<button type="button" class="btn btn-sm btn-primary" onclick="closeModal('driver-item-details-modal'); openDriverAuctionSheet(${Number(a.id)});"><span class="material-symbols-outlined" style="font-size:15px;">gavel</span><span>${Number(a.my_bids || 0) > 0 ? 'Lower Bid' : 'Place Bid'}</span></button>`
    : '';
  showDriverDetailsScreen('Auction ' + (a.booking_reference || ''), 'gavel', [
    { label: 'Route', value: (a.pickup_city || '—') + ' → ' + (a.drop_city || '—') },
    { label: 'Trip Class', value: [a.service_type, a.trip_type].filter(Boolean).map(v => String(v).toUpperCase()).join(' • ') || 'Outstation Cab' },
    { label: 'Distance', value: a.distance_km ? a.distance_km + ' KM' : 'On request' },
    { label: 'Departure', value: a.departure_at ? auctionDateTime(a.departure_at) : 'TBD' },
    { label: 'Max Cap Price', value: auctionMoney(a.start_amount) },
    { label: 'Current Lowest', value: a.current_lowest != null ? auctionMoney(a.current_lowest) : 'No bids yet' },
    { label: 'Allowed Range', value: `${auctionMoney(minFloor)} – ${auctionMoney(effectiveMax)}` },
    { label: 'Closes', value: auctionTimeLeft(a.closes_at) }
  ], 'Privacy Lock: Passenger name, mobile and exact addresses unlock only if you win.', placeBidBtn);
}

// ==========================================
// 4. AdminLTE 3 Module & Dynamic Form Builder
// ==========================================
function initAdminModule() {
  const adminApp = document.getElementById('admin-lte-app');
  if (!adminApp) return;

  renderFormBuilderFields();
  if (typeof window.renderPricingPriceFields === 'function') {
    window.renderPricingPriceFields();
  }
  renderWorkflowStages();
}

// AdminLTE 3 Responsive Side Panel Toggle (Mobile Drawer & Desktop Collapse)
window.toggleAdminSidebar = function (forceState) {
  const app = document.getElementById('admin-lte-app');
  if (!app) return;
  if (window.innerWidth < 992) {
    if (typeof forceState === 'boolean') {
      app.classList.toggle('sidebar-open', forceState);
    } else {
      app.classList.toggle('sidebar-open');
    }
  } else {
    if (typeof forceState === 'boolean') {
      app.classList.toggle('sidebar-collapsed', !forceState);
    } else {
      app.classList.toggle('sidebar-collapsed');
    }
  }
};

window.toggleAdminNavGroup = function (groupKey, forceOpen = null) {
  const list = document.getElementById(`admin-subnav-${groupKey}`);
  const chevron = document.getElementById(`admin-chevron-${groupKey}`);
  if (!list) return;
  const isOpen = forceOpen !== null ? forceOpen : (list.style.display === 'none' || list.style.display === '');
  list.style.display = isOpen ? 'flex' : 'none';
  if (chevron) {
    chevron.style.transform = isOpen ? 'rotate(180deg)' : 'rotate(0deg)';
  }
};

// AdminLTE 3 Section Switcher
window.switchAdminSection = function (sectionId) {
  // 1. Update active nav link & auto-expand parent group
  document.querySelectorAll('.admin-nav-link').forEach(link => {
    const isMatch = link.dataset.section === sectionId;
    link.classList.toggle('active', isMatch);
    if (isMatch) {
      const parentGroup = link.closest('.admin-nav-group');
      if (parentGroup && parentGroup.dataset.navGroup) {
        window.toggleAdminNavGroup(parentGroup.dataset.navGroup, true);
      }
    }
  });

  // 2. Update active content section
  document.querySelectorAll('.admin-section').forEach(sec => {
    sec.classList.remove('active');
  });
  const target = document.getElementById(`admin-sec-${sectionId}`);
  if (target) {
    target.classList.add('active');
  }

  // 3. Update breadcrumb title
  const titles = {
    'dashboard': 'Dashboard',
    'form-builder': 'Dynamic Form Builder',
    'workflow': 'Trip Pipeline Stages',
    'pricing': 'Fares & Surcharges',
    'payouts': 'Driver Payout Approvals',
    'fleet': 'Drivers & Bidding Fleet',
    'car-types': 'Car Types & Fleet Setup',
    'bookings': 'Outstation Bookings & Dispatch Management',
    'users': 'Registered Users & Drivers Directory',
    'locations': 'Service Locations & Network Hubs',
    'cab-routes': 'Outstation Cab Routes & Highway Matrix',
    'booking-types': 'Booking Types & Packages Management',
    'bidding': 'Driver Bidding Marketplace',
    'berth-routes': 'Berth Routes & Sleeper Schedules',
    'berth-layouts': 'Vehicle Berth & Seat Customizer',
    'vehicles': 'Driver Vehicles & Fleet Approvals',
    'system': 'System & Platform Health',
    'coupons': 'Coupons & Promotions'
  };
  const crumbTitle = document.getElementById('admin-crumb-title');
  if (crumbTitle && titles[sectionId]) {
    crumbTitle.textContent = titles[sectionId];
  }

  // Lazily refresh the auction board or payout requests when opened.
  if (sectionId === 'bidding' && typeof window.renderAdminBiddings === 'function') {
    window.renderAdminBiddings();
  } else if (sectionId === 'payouts' && typeof window.loadAdminPayoutRequests === 'function') {
    window.loadAdminPayoutRequests();
  }

  // Load the coupon register the first time it is opened.
  if (sectionId === 'coupons' && typeof window.loadAdminCoupons === 'function') {
    window.loadAdminCoupons();
  }

  // 4. On mobile, automatically close sidebar after choosing item
  if (window.innerWidth < 992) {
    toggleAdminSidebar(false);
  }
};

// AdminLTE 3 Sidebar Navigation Live Search Filter
window.filterAdminMenu = function (query) {
  const q = (query || '').toLowerCase().trim();
  document.querySelectorAll('#admin-nav-list .admin-nav-item').forEach(item => {
    const text = item.textContent.toLowerCase();
    item.style.display = (!q || text.includes(q)) ? 'block' : 'none';
  });
  // Dynamically show/hide group headers based on visible items
  document.querySelectorAll('#admin-nav-list .admin-nav-header').forEach(header => {
    if (!q) {
      header.style.display = '';
      return;
    }
    let next = header.nextElementSibling;
    let hasVisible = false;
    while (next && !next.classList.contains('admin-nav-header')) {
      if (next.style.display !== 'none') {
        hasVisible = true;
        break;
      }
      next = next.nextElementSibling;
    }
    header.style.display = hasVisible ? '' : 'none';
  });
};

// Dynamic Field & Additional Price Field Modal Handlers
window.toggleDynamicFieldPriceMode = function () {
  const mode = document.getElementById('new-field-mode')?.value || 'input';
  const isPrice = mode === 'price';
  const inputOpts = document.getElementById('dynamic-field-input-options');
  const priceBox = document.getElementById('dynamic-field-pricing-box');
  const typeSelect = document.getElementById('new-field-type');
  const amtInput = document.getElementById('new-field-price-amount');
  if (inputOpts) inputOpts.style.display = isPrice ? 'none' : 'block';
  if (priceBox) priceBox.style.display = isPrice ? 'block' : 'none';
  if (typeSelect && isPrice) typeSelect.value = 'price';
  if (typeSelect && !isPrice && typeSelect.value === 'price') typeSelect.value = 'text';
  if (amtInput) amtInput.required = isPrice;
};

window.onDynamicFieldRouteTypeScopeChange = function () {
  const scope = document.getElementById('new-field-route-type-scope')?.value || 'all';
  const grp = document.getElementById('new-field-specific-route-group');
  const routeSelect = document.getElementById('new-field-route-fare-id');
  const isSpecific = scope === 'specific_route';
  if (grp) grp.style.display = isSpecific ? 'block' : 'none';
  if (routeSelect) routeSelect.required = isSpecific;
};

window.openAddDynamicFieldModal = function (priceModeDefault = false) {
  const modal = document.getElementById('add-dynamic-field-modal');
  const form = document.getElementById('add-dynamic-field-form');
  if (form) form.reset();
  const editIdEl = document.getElementById('edit-dynamic-field-id');
  if (editIdEl) editIdEl.value = '';
  const modeEl = document.getElementById('new-field-mode');
  if (modeEl) modeEl.value = priceModeDefault === true ? 'price' : 'input';
  const titleEl = document.getElementById('add-dynamic-field-modal-title');
  if (titleEl) titleEl.textContent = priceModeDefault === true ? 'Add Additional Price Field' : 'Add Dynamic Form Field';
  const submitLbl = document.getElementById('add-dynamic-field-submit-label');
  if (submitLbl) submitLbl.textContent = 'Create Field';
  window.toggleDynamicFieldPriceMode();
  window.onDynamicFieldRouteTypeScopeChange();
  if (modal) {
    modal.classList.add('active');
    setTimeout(() => {
      const input = document.getElementById('new-field-label');
      if (input) input.focus();
    }, 100);
  }
};

window.openEditDynamicFieldModal = function (idx) {
  const f = state.admin.customFields[idx];
  if (!f) return;
  const modal = document.getElementById('add-dynamic-field-modal');
  const editIdEl = document.getElementById('edit-dynamic-field-id');
  if (editIdEl) editIdEl.value = f.dbId ? String(f.dbId) : '';
  const modeEl = document.getElementById('new-field-mode');
  if (modeEl) modeEl.value = f.isPriceField ? 'price' : 'input';
  const lblEl = document.getElementById('new-field-label');
  if (lblEl) lblEl.value = f.label || '';
  const typeEl = document.getElementById('new-field-type');
  if (typeEl) typeEl.value = f.type || (f.isPriceField ? 'price' : 'text');
  const appEl = document.getElementById('new-field-applies');
  if (appEl) appEl.value = f.applies || 'all';
  const condEl = document.getElementById('new-field-condition');
  if (condEl) condEl.value = f.condition || 'All Bookings';
  const reqEl = document.getElementById('new-field-required');
  if (reqEl) reqEl.checked = Boolean(f.required);

  if (document.getElementById('new-field-price-amount')) document.getElementById('new-field-price-amount').value = f.priceAmount ?? '';
  if (document.getElementById('new-field-price-mode')) document.getElementById('new-field-price-mode').value = f.priceMode || 'flat';
  if (document.getElementById('new-field-charge-behavior')) document.getElementById('new-field-charge-behavior').value = f.chargeBehavior || 'auto';
  if (document.getElementById('new-field-booking-type-scope')) document.getElementById('new-field-booking-type-scope').value = f.bookingTypeScope || 'all';
  if (document.getElementById('new-field-route-type-scope')) document.getElementById('new-field-route-type-scope').value = f.routeTypeScope || 'all';
  if (document.getElementById('new-field-route-fare-id')) document.getElementById('new-field-route-fare-id').value = f.routeFareId ? String(f.routeFareId) : '';

  const titleEl = document.getElementById('add-dynamic-field-modal-title');
  if (titleEl) titleEl.textContent = f.isPriceField ? `Edit Price Field: ${f.label}` : `Edit Field: ${f.label}`;
  const submitLbl = document.getElementById('add-dynamic-field-submit-label');
  if (submitLbl) submitLbl.textContent = 'Update Field';

  window.toggleDynamicFieldPriceMode();
  window.onDynamicFieldRouteTypeScopeChange();
  if (modal) modal.classList.add('active');
};

window.closeAddDynamicFieldModal = function () {
  const modal = document.getElementById('add-dynamic-field-modal');
  if (modal) modal.classList.remove('active');
};

function mapDynamicFieldRecord(raw) {
  return {
    id: `db_${raw.id}`,
    dbId: raw.id,
    fieldKey: raw.field_key,
    label: raw.label,
    type: raw.field_type || 'text',
    applies: raw.applies_to || 'all',
    condition: raw.conditional_logic || 'All Bookings',
    required: Boolean(raw.is_required),
    isActive: raw.is_active !== false && raw.is_active !== 0,
    isPriceField: Boolean(raw.is_price_field),
    priceAmount: raw.price_amount != null ? Number(raw.price_amount) : 0,
    priceMode: raw.price_mode || 'flat',
    chargeBehavior: raw.charge_behavior || 'auto',
    bookingTypeScope: raw.booking_type_scope || 'all',
    routeTypeScope: raw.route_type_scope || 'all',
    routeFareId: raw.route_fare_id ? Number(raw.route_fare_id) : null,
    routeFare: raw.route_fare || null
  };
}

window.submitAddDynamicField = async function (e) {
  if (e) e.preventDefault();
  const labelInput = document.getElementById('new-field-label');
  const label = labelInput ? labelInput.value.trim() : '';
  if (!label) return;

  const editId = document.getElementById('edit-dynamic-field-id')?.value || '';
  const modeVal = document.getElementById('new-field-mode')?.value || 'input';
  const isPriceField = modeVal === 'price';
  const type = isPriceField ? 'price' : (document.getElementById('new-field-type')?.value || 'text');
  const applies = document.getElementById('new-field-applies')?.value || 'all';
  const condition = document.getElementById('new-field-condition')?.value || 'All Bookings';
  const required = document.getElementById('new-field-required')?.checked || false;

  const priceAmount = isPriceField ? (parseFloat(document.getElementById('new-field-price-amount')?.value || 0) || 0) : null;
  const priceMode = isPriceField ? (document.getElementById('new-field-price-mode')?.value || 'flat') : 'flat';
  const chargeBehavior = isPriceField ? (document.getElementById('new-field-charge-behavior')?.value || 'auto') : 'auto';
  const bookingTypeScope = isPriceField ? (document.getElementById('new-field-booking-type-scope')?.value || 'all') : 'all';
  const routeTypeScope = isPriceField ? (document.getElementById('new-field-route-type-scope')?.value || 'all') : 'all';
  const routeFareRaw = document.getElementById('new-field-route-fare-id')?.value || '';
  const routeFareId = (isPriceField && routeTypeScope === 'specific_route' && routeFareRaw) ? parseInt(routeFareRaw, 10) : null;

  const payload = {
    label,
    field_type: type,
    applies_to: applies,
    conditional_logic: condition,
    is_required: required,
    is_price_field: isPriceField,
    price_amount: priceAmount,
    price_mode: priceMode,
    charge_behavior: chargeBehavior,
    booking_type_scope: bookingTypeScope,
    route_type_scope: routeTypeScope,
    route_fare_id: routeFareId
  };

  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
  const url = editId ? `/api/admin/dynamic-fields/${editId}` : '/api/admin/dynamic-fields';
  const method = editId ? 'PUT' : 'POST';

  try {
    const res = await fetch(url, {
      method,
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken || ''
      },
      body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (res.ok && data && data.field) {
      const mapped = mapDynamicFieldRecord(data.field);
      const existingIdx = state.admin.customFields.findIndex(item => Number(item.dbId) === Number(mapped.dbId));
      if (existingIdx >= 0) {
        state.admin.customFields[existingIdx] = mapped;
      } else {
        state.admin.customFields.push(mapped);
      }
      renderFormBuilderFields();
      if (typeof window.renderPricingPriceFields === 'function') window.renderPricingPriceFields();
      if (typeof refreshCabQuote === 'function') refreshCabQuote();
      closeAddDynamicFieldModal();
      document.getElementById('add-dynamic-field-form')?.reset();
      showToast(`${isPriceField ? 'Price field' : 'Dynamic field'} "${label}" saved!`, 'success');
    } else {
      showToast((data && data.message) || 'Could not save dynamic field.', 'warning');
    }
  } catch (err) {
    console.error('submitAddDynamicField', err);
    showToast('Network error saving field.', 'danger');
  }
};

function renderFormBuilderFields() {
  const container = document.getElementById('admin-fields-list');
  const previewContainer = document.getElementById('admin-preview-fields-container');
  const badgeCount = document.getElementById('admin-badge-fields-count');
  const statCount = document.getElementById('admin-stat-custom-fields');

  const count = state.admin.customFields.length;
  if (badgeCount) badgeCount.textContent = count;
  if (statCount) statCount.textContent = `${count} Fields`;

  if (container) {
    if (count === 0) {
      container.innerHTML = `<div style="text-align:center; padding:24px; color:#94a3b8;">No custom dynamic fields configured. Click "Add Custom Field" to inject one.</div>`;
    } else {
      container.innerHTML = state.admin.customFields.map((field, idx) => {
        const priceBadge = field.isPriceField
          ? `<span class="admin-badge badge-gold">Price: ${field.priceMode === 'per_km' ? `₹${field.priceAmount}/km` : (field.priceMode === 'percentage' ? `${field.priceAmount}%` : `₹${field.priceAmount}`)} (${field.chargeBehavior === 'optional' ? 'Optional' : 'Auto'})</span>`
          : '';
        const scopeLine = field.isPriceField
          ? `<span style="font-size:10.5px; color:#475569;">Booking: <strong>${escapeHtml(field.bookingTypeScope || 'all')}</strong> &bull; Route: <strong>${escapeHtml(field.routeTypeScope || 'all')}${field.routeFare ? ` (${escapeHtml(field.routeFare.from_city)} → ${escapeHtml(field.routeFare.to_city)})` : ''}</strong></span>`
          : `<span class="builder-field-condition">Rule: ${escapeHtml(field.condition)}</span> <span style="font-size:10.5px; color:#64748b;">Scope: ${escapeHtml(field.applies || 'all')}</span>`;

        return `
        <div class="builder-field-card">
          <div class="builder-field-meta">
            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
              <span class="builder-field-title">${escapeHtml(field.label)}</span>
              ${field.required ? '<span class="admin-badge badge-primary">Required</span>' : ''}
              ${priceBadge}
              <span class="admin-badge ${field.isActive === false ? 'badge-danger' : 'badge-success'}" style="cursor:pointer;" onclick="toggleDynamicFieldStatus(${idx})">${field.isActive === false ? 'Inactive' : 'Active'}</span>
            </div>
            <div style="display:flex; gap:8px; margin-top:4px; align-items:center; flex-wrap:wrap;">
              <span class="builder-field-type">Type: <strong>${escapeHtml(field.type)}</strong></span>
              ${scopeLine}
            </div>
          </div>
          <div style="display:flex; gap:6px; align-items:center;">
            ${field.dbId ? `<button type="button" class="btn btn-sm btn-outline" onclick="openEditDynamicFieldModal(${idx})" title="Edit field"><span class="material-symbols-outlined" style="font-size:17px;">edit</span></button>` : ''}
            <button type="button" class="btn btn-sm btn-outline" style="color:#dc2626; border-color:#fecaca;" onclick="deleteAdminField(${idx})" title="Remove field">
              <span class="material-symbols-outlined" style="font-size:18px;">delete</span>
            </button>
          </div>
        </div>
      `;
      }).join('');
    }
  }

  if (previewContainer) {
    previewContainer.innerHTML = state.admin.customFields.map(field => `
      <div style="background:#ffffff; border:1px solid var(--outline); border-radius:var(--radius-xs); padding:10px;">
        <div style="font-size:11.5px; font-weight:700; color:#334155; margin-bottom:4px;">
          ${escapeHtml(field.label)} ${field.required ? '<span style="color:#ef4444;">*</span>' : ''}
        </div>
        ${field.isPriceField ? `
          <div style="font-size:12px; color:#92400e; font-weight:700;">
            ${field.priceMode === 'per_km' ? `₹${field.priceAmount}/km` : (field.priceMode === 'percentage' ? `${field.priceAmount}% of fare` : `₹${field.priceAmount} flat`)} &bull; ${field.chargeBehavior === 'optional' ? 'Optional checkbox' : 'Auto-added surcharge'}
          </div>
        ` : (field.type === 'checkbox' ? `
          <label style="display:flex; align-items:center; gap:6px; font-size:12px; color:#64748b; cursor:pointer;">
            <input type="checkbox" style="accent-color:var(--primary);">
            <span>Yes, include this requirement</span>
          </label>
        ` : `
          <input type="${field.type === 'number' ? 'number' : 'text'}" class="form-control" placeholder="Passenger enters ${escapeHtml(String(field.label || '').toLowerCase())}..." style="height:34px; font-size:12px;" disabled>
        `)}
        <div style="font-size:9.5px; color:#94a3b8; margin-top:4px;">Rule: ${escapeHtml(field.isPriceField ? `${field.bookingTypeScope || 'all'} / ${field.routeTypeScope || 'all'}` : field.condition)}</div>
      </div>
    `).join('');
  }

  if (typeof window.renderPricingPriceFields === 'function') {
    window.renderPricingPriceFields();
  }
}

window.renderPricingPriceFields = function () {
  const target = document.getElementById('admin-pricing-price-fields-list');
  if (!target) return;
  const priceFields = (state.admin.customFields || [])
    .map((f, idx) => ({ f, idx }))
    .filter(item => item.f.isPriceField);

  if (priceFields.length === 0) {
    target.innerHTML = `<div style="text-align:center; padding:22px; color:#64748b; background:#f8fafc; border:1px dashed #cbd5e1; border-radius:8px;">No Additional Price Fields configured yet. Click <strong>Add Additional Price Field</strong> above to create a flat, per-km, or percentage fee for a specific booking type or route.</div>`;
    return;
  }

  target.innerHTML = priceFields.map(({ f, idx }) => {
    const rateTxt = f.priceMode === 'per_km'
      ? `₹${f.priceAmount}/km`
      : (f.priceMode === 'percentage' ? `${f.priceAmount}%` : `₹${f.priceAmount} Flat`);
    const routeTxt = f.routeTypeScope === 'specific_route' && f.routeFare
      ? `Specific: ${f.routeFare.from_city} → ${f.routeFare.to_city}`
      : (f.routeTypeScope || 'all');

    return `
      <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; padding:12px 14px; border:1px solid #e2e8f0; border-radius:8px; margin-bottom:10px; background:#ffffff;">
        <div>
          <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
            <strong style="font-size:13.5px; color:#0f172a;">${escapeHtml(f.label)}</strong>
            <span class="admin-badge badge-gold">${rateTxt}</span>
            <span class="admin-badge ${f.chargeBehavior === 'optional' ? 'badge-info' : 'badge-primary'}">${f.chargeBehavior === 'optional' ? 'Optional Add-on' : 'Auto Surcharge'}</span>
            <span class="admin-badge ${f.isActive === false ? 'badge-danger' : 'badge-success'}" style="cursor:pointer;" onclick="toggleDynamicFieldStatus(${idx})">${f.isActive === false ? 'Inactive' : 'Active'}</span>
          </div>
          <div style="font-size:11.5px; color:#64748b; margin-top:4px;">
            Booking Type: <strong>${escapeHtml(f.bookingTypeScope || 'all')}</strong> &bull;
            Route Type: <strong>${escapeHtml(routeTxt)}</strong>
          </div>
        </div>
        <div style="display:flex; gap:6px;">
          <button type="button" class="btn btn-xs btn-outline" onclick="openEditDynamicFieldModal(${idx})">Edit</button>
          <button type="button" class="btn btn-xs btn-outline-danger" onclick="deleteAdminField(${idx})">Delete</button>
        </div>
      </div>
    `;
  }).join('');
};

window.toggleDynamicFieldStatus = async function (idx) {
  const field = state.admin.customFields[idx];
  if (!field || !field.dbId) return;
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
  try {
    const res = await fetch(`/api/admin/dynamic-fields/${field.dbId}/toggle`, {
      method: 'POST',
      headers: {
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken || ''
      }
    });
    const data = await res.json();
    if (res.ok && data.field) {
      state.admin.customFields[idx] = mapDynamicFieldRecord(data.field);
      renderFormBuilderFields();
      if (typeof refreshCabQuote === 'function') refreshCabQuote();
      showToast(`"${field.label}" status updated.`, 'success');
    }
  } catch (err) {
    console.error('toggleDynamicFieldStatus', err);
  }
};

window.deleteAdminField = function (idx) {
  const field = state.admin.customFields[idx];
  state.admin.customFields.splice(idx, 1);
  renderFormBuilderFields();
  showToast('Dynamic field removed.', 'info');

  if (field && field.dbId) {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
    fetch(`/api/admin/dynamic-fields/${field.dbId}`, {
      method: 'DELETE',
      headers: {
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken || ''
      }
    }).then(() => {
      if (typeof refreshCabQuote === 'function') refreshCabQuote();
    }).catch(() => { });
  }
};

function renderWorkflowStages() {
  const track = document.getElementById('admin-workflow-track');
  if (!track) return;

  track.innerHTML = state.admin.workflowStages.map((stage, idx) => `
    <div class="workflow-stage-pill ${idx === 1 ? 'active' : ''}">
      <span style="font-size: 18px; color: var(--primary);">0${idx + 1}</span>
      <div>
        <div style="font-size: 13px; font-weight: 700;">${stage.name}</div>
        <div style="font-size: 11px; color: #64748b; font-weight: 500;">${stage.desc}</div>
      </div>
    </div>
    ${idx < state.admin.workflowStages.length - 1 ? '<span class="material-symbols-outlined workflow-stage-arrow">arrow_forward</span>' : ''}
  `).join('');
}

// ==========================================
// 5. Payment Simulation & Boarding Pass Modal
// ==========================================
function openPaymentModal(sourceType) {
  const modal = document.getElementById('payment-modal');
  let amount = 0;
  let summary = '';

  if (sourceType === 'bus') {
    amount = state.schedules.selectedSeats.reduce((sum, s) => sum + s.price, 0);
    summary = `${state.schedules.selectedSeats.length} Bus Berths (${state.schedules.route})`;
  } else {
    // Charge exactly what the server quoted (P1-2). No local arithmetic.
    const serverQuote = state.cab.serverQuote && state.cab.serverQuote.quote;

    if (serverQuote) {
      amount = Number(serverQuote.total_amount) || 0;
    } else {
      const fleet = FLEET_TYPES[state.cab.selectedFleet];
      amount = Math.round(state.cab.distance * fleet.ratePerKm + (state.cab.includeTolls ? 400 : 0) - state.cab.discountAmount);
    }

    const fromName = CITY_DATABASE[state.cab.fromCity]?.name || state.cab.fromCity || 'Origin';
    const toName = CITY_DATABASE[state.cab.toCity]?.name || state.cab.toCity || 'Destination';
    summary = `Outstation Cab: ${fromName} → ${toName}`;
  }

  const cashBtn = document.getElementById('payment-modal-cash-btn');
  if (cashBtn) {
    const cashAllowed = String(window.PLATFORM_SETTINGS?.payment_show_cash ?? '1') === '1';
    cashBtn.style.display = cashAllowed ? 'flex' : 'none';
    cashBtn.hidden = !cashAllowed;
    cashBtn.disabled = !cashAllowed;
  }

  document.getElementById('payment-modal-amount').textContent = `₹${amount.toLocaleString('en-IN')}`;
  document.getElementById('payment-modal-desc').textContent = summary;
  modal.dataset.source = sourceType;
  modal.dataset.amount = amount;
  modal.classList.add('active');
}

window.confirmMockPayment = async function (method) {
  const modal = document.getElementById('payment-modal');
  modal.classList.remove('active');

  const source = modal.dataset.source;

  // The ticket must always reflect a real server-side booking (P0-7 / honesty).
  // Nothing is fabricated any more: no random reference, no random OTP.
  if (source === 'bus') {
    const route = state.schedules.route || '';
    const [routeFrom, routeTo] = route.split('→').map(part => (part || '').trim());

    const busPayload = {
      service_type: 'bus',
      from_city: routeFrom || 'Pune',
      to_city: routeTo || 'Goa',
      pickup_location: state.schedules.pickup || `${routeFrom || 'Pune'} Bus Terminal`,
      drop_location: state.schedules.dropoff || `${routeTo || 'Goa'} Bus Stand`,
      customer_name: (state.schedules.passengers[0]?.name) || window.CURRENT_USER?.name || 'Passenger',
      customer_phone: window.CURRENT_USER?.phone || '+91 98220 11920',
      customer_email: window.CURRENT_USER?.email || 'traveller@intercitywheels.com',
      selected_units: state.schedules.selectedSeats.map(s => s.id),
      coach_code: state.schedules.selectedSeats[0]?.coach || state.schedules.coachCode || null,
      passengers: state.schedules.passengers
    };

    let booked = null;

    if (typeof window.isUserLoggedInForPayment === 'function' && !window.isUserLoggedInForPayment()) {
      beginBookingLoginGate(busPayload);
      return;
    }

    try {
      const res = await fetch('/api/bookings', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json'
        },
        body: JSON.stringify(busPayload)
      });

      const data = await res.json();

      if (res.status === 401) {
        beginBookingLoginGate(busPayload);
        return;
      }

      if (res.ok && data.success && data.booking) {
        booked = data.booking;
      } else {
        showToast(data.message || 'Those berths could not be booked. Please pick again.', 'danger');
        return;
      }
    } catch (err) {
      console.warn('Bus booking API error:', err);
      showToast('We could not reach the booking service. No berths were booked.', 'danger');
      return;
    }

    const booking = {
      id: booked.booking_reference,
      type: 'Volvo AC Sleeper',
      route: booked.route_summary,
      date: 'Today, Scheduled',
      operator: state.schedules.operator || 'Intercity Sleeper',
      berths: (booked.selected_units || []).map(String),
      passengers: state.schedules.passengers.map(p => p.name || 'Passenger'),
      amount: Number(booked.total_amount),
      status: 'Requested',
      otp: String(booked.start_otp)
    };

    state.bookings.unshift(booking);
    showToast(`Payment of ₹${booking.amount.toLocaleString('en-IN')} via ${method} recorded. Reference ${booking.id}.`, 'success');

    // Same destination as cab bookings: the trip history, with this trip on top.
    switchTab('my-bookings');
    window.showBookingInHistory(booked);

    return;
  }

  // Cab bookings are created by the booking form; there is nothing to create
  // here, so never invent one.
  showToast('No pending booking to pay for. Please complete the booking form first.', 'warning');
};

function showTicketModal(booking) {
  const modal = document.getElementById('ticket-modal');
  document.getElementById('ticket-display-id').textContent = booking.id;
  document.getElementById('ticket-display-route').textContent = booking.route;
  document.getElementById('ticket-display-operator').textContent = booking.operator;
  document.getElementById('ticket-display-berths').textContent = (booking.berths || ['Private Cab']).join(', ');
  document.getElementById('ticket-display-amount').textContent = `₹${Number(booking.amount || 0).toLocaleString('en-IN')}`;
  document.getElementById('ticket-display-otp').textContent = booking.otp;

  const drv = booking.driver || null;
  const drvNameEl = document.getElementById('ticket-display-driver-name');
  const drvVehEl = document.getElementById('ticket-display-driver-vehicle');
  const custContactEl = document.getElementById('ticket-display-customer-contact');
  const callDrvBtn = document.getElementById('ticket-call-driver-btn');

  if (drv && drv.name) {
    if (drvNameEl) drvNameEl.textContent = `${drv.name}${drv.rating ? ` (★${drv.rating})` : ''}`;
    if (drvVehEl) drvVehEl.textContent = `${drv.vehicle_model || 'Cab'}${drv.vehicle_plate ? ` · ${drv.vehicle_plate}` : ''}${drv.phone ? ` · ${drv.phone}` : ''}`;
    if (callDrvBtn) {
      if (drv.phone) {
        const cleanDrvTel = String(drv.phone).replace(/[^0-9+]/g, '') || String(drv.phone);
        callDrvBtn.href = `tel:${cleanDrvTel}`;
        callDrvBtn.style.display = 'inline-flex';
        callDrvBtn.querySelector('span:last-child').textContent = `Call Driver (${drv.phone})`;
      } else {
        callDrvBtn.style.display = 'none';
      }
    }
  } else {
    if (drvNameEl) drvNameEl.textContent = 'Allotment in progress';
    if (drvVehEl) drvVehEl.textContent = 'Verified chauffeur details appear once allotted';
    if (callDrvBtn) callDrvBtn.style.display = 'none';
  }

  if (custContactEl) {
    const cname = booking.customer_name || (Array.isArray(booking.passengers) ? booking.passengers[0] : '') || '';
    const cphone = booking.customer_phone || '';
    custContactEl.textContent = (cname || cphone) ? `Passenger: ${cname}${cphone ? ` (${cphone})` : ''}` : '';
  }

  const support = getPlatformSupportContact();
  const callSupBtn = document.getElementById('ticket-call-support-btn');
  const mailSupBtn = document.getElementById('ticket-email-support-btn');
  if (callSupBtn) {
    callSupBtn.href = support.telHref;
    const lbl = callSupBtn.querySelector('span:last-child');
    if (lbl) lbl.textContent = `Call Support (${support.phone})`;
  }
  if (mailSupBtn) {
    mailSupBtn.href = `mailto:${support.email}?subject=${encodeURIComponent(`Support for Booking ${booking.id || ''}`)}`;
  }

  // Generate dynamic QR code pattern (SVG zero-dependency)
  const qrSvg = generateSvgQrCode(booking.id, booking.otp);
  document.getElementById('ticket-qr-box').innerHTML = qrSvg;

  modal.classList.add('active');
}

// Zero-dependency SVG QR code generator
function generateSvgQrCode(id, otp) {
  return `
    <svg width="140" height="140" viewBox="0 0 100 100" fill="#0f172a" xmlns="http://www.w3.org/2000/svg">
      <!-- Outer positioning boxes -->
      <rect x="5" y="5" width="26" height="26" fill="none" stroke="#d49b4c" stroke-width="5" rx="3"/>
      <rect x="11" y="11" width="14" height="14" fill="#d49b4c"/>
      <rect x="69" y="5" width="26" height="26" fill="none" stroke="#d49b4c" stroke-width="5" rx="3"/>
      <rect x="75" y="11" width="14" height="14" fill="#d49b4c"/>
      <rect x="5" y="69" width="26" height="26" fill="none" stroke="#d49b4c" stroke-width="5" rx="3"/>
      <rect x="11" y="75" width="14" height="14" fill="#d49b4c"/>
      
      <!-- Data modules -->
      <rect x="36" y="8" width="8" height="8" fill="#d49b4c"/>
      <rect x="48" y="12" width="6" height="6" fill="#0f172a"/>
      <rect x="36" y="24" width="6" height="6" fill="#0f172a"/>
      <rect x="46" y="32" width="8" height="8" fill="#d49b4c"/>
      <rect x="10" y="42" width="6" height="6" fill="#0f172a"/>
      <rect x="22" y="48" width="8" height="8" fill="#0f172a"/>
      <rect x="36" y="46" width="12" height="12" fill="#d49b4c"/>
      <rect x="58" y="44" width="8" height="8" fill="#0f172a"/>
      <rect x="72" y="38" width="6" height="6" fill="#0f172a"/>
      <rect x="84" y="48" width="6" height="6" fill="#0f172a"/>
      <rect x="42" y="64" width="8" height="8" fill="#0f172a"/>
      <rect x="54" y="60" width="8" height="8" fill="#8c5d1e"/>
      <rect x="68" y="68" width="10" height="10" fill="#d49b4c"/>
      <rect x="44" y="78" width="6" height="6" fill="#0f172a"/>
      <rect x="56" y="76" width="6" height="6" fill="#0f172a"/>
      <rect x="80" y="80" width="8" height="8" fill="#0f172a"/>
    </svg>
    <span style="font-size: 11px; font-weight: 700; color: #64748b; margin-top: 6px;">BOARDING PASS SCANNER</span>
  `;
}

// Modal Dismissers
window.closeModal = function (id) {
  const modal = document.getElementById(id);
  if (modal) modal.classList.remove('active');
};

// Close active modal on backdrop click (unless locked by data-static-backdrop="1")
document.addEventListener('click', function (e) {
  if (e.target && e.target.classList && e.target.classList.contains('modal-overlay')) {
    if (e.target.dataset && e.target.dataset.staticBackdrop === '1') return;
    e.target.classList.remove('active');
  }
});

// Close active modal on Escape key (unless locked by data-static-backdrop="1")
document.addEventListener('keydown', function (e) {
  if (e.key === 'Escape') {
    document.querySelectorAll('.modal-overlay.active').forEach(modal => {
      if (modal.dataset && modal.dataset.staticBackdrop === '1') return;
      modal.classList.remove('active');
    });
  }
});

// Toast Notifications Helper
function showToast(message, type = 'info') {
  const shelf = document.getElementById('toast-shelf');
  if (!shelf) return;

  const toast = document.createElement('div');
  toast.className = `toast-pill toast-${type}`;

  let icon = 'info';
  if (type === 'success') icon = 'check_circle';
  if (type === 'warning') icon = 'warning';
  if (type === 'gold') icon = 'stars';

  toast.innerHTML = `
    <span class="material-symbols-outlined" style="font-size: 18px; color: ${type === 'gold' ? '#f5d061' : 'inherit'};">${icon}</span>
    <span>${message}</span>
  `;

  shelf.appendChild(toast);

  setTimeout(() => {
    toast.style.opacity = '0';
    toast.style.transform = 'translateY(10px)';
    toast.style.transition = 'all 0.3s ease';
    setTimeout(() => toast.remove(), 300);
  }, 3500);
}
window.showToast = showToast;

// ==========================================
// Role-Based Authentication System
// ==========================================
const ROLE_CONFIGS = {
  customer: {
    title: 'Customer',
    email: 'customer@intercitywheels.com',
    icon: 'directions_car',
    desc: 'Customer Portal: Book sanitised outstation cabs and luxury sleeper bus berths.',
    btnLabel: 'Sign In as Customer',
    defaultTab: 'cabs'
  },
  driver: {
    title: 'Chauffeur Partner',
    email: 'driver@intercitywheels.com',
    icon: 'local_taxi',
    desc: 'Driver Partner Console: Review and bid on live intercity trip requests & track wallet payouts.',
    btnLabel: 'Sign In as Driver Partner',
    defaultTab: 'bidding'
  },
  admin: {
    title: 'Platform Admin',
    email: 'admin@intercitywheels.com',
    icon: 'shield_person',
    desc: 'Platform Administrator: Control pricing, fleet allot, live dispatch, and manage drivers.',
    btnLabel: 'Sign In as Administrator',
    defaultTab: 'admin'
  }
};

function syncCabRiderProfileEmail() {
  const emailInput = document.getElementById('cab-rider-email');
  const statusEl = document.getElementById('cab-rider-email-status');
  const user = window.CURRENT_USER;
  if (emailInput && emailInput.value.trim() === 'traveller@intercitywheels.com') {
    emailInput.value = '';
  }
  if (user && user.email) {
    if (statusEl) {
      const verified = Boolean(user.email_verified);
      statusEl.style.display = 'inline-flex';
      statusEl.className = `admin-badge ${verified ? 'badge-success' : 'badge-warning'}`;
      statusEl.textContent = verified ? '✓ Verified (Once)' : '⚠ Unverified in Profile';
    }
  }
}

function initAuth() {
  syncCabRiderProfileEmail();
  const urlParams = new URLSearchParams(window.location.search);
  const tabParam = urlParams.get('tab');
  const secParam = urlParams.get('section');
  const hashTab = window.location.hash ? window.location.hash.replace(/^#/, '') : '';

  // Auto-route based on active role (Desktop full admin panel by default for admin)
  if (window.CURRENT_USER) {
    if (window.CURRENT_USER.role === 'admin') {
      const adminAllowed = ['admin', 'cabs', 'schedules', 'bidding'];
      const targetTab = adminAllowed.includes(tabParam) ? tabParam : 'admin';
      if (targetTab === 'admin') {
        document.body.classList.add('role-admin-mode', 'admin-active-view');
      }
      switchTab(targetTab);
      if (targetTab === 'admin' && secParam && typeof switchAdminSection === 'function') {
        switchAdminSection(secParam);
      }
    } else if (window.CURRENT_USER.role === 'driver') {
      document.body.classList.add('role-driver-mode', 'driver-active-view');
      const driverAllowed = ['bidding', 'driver-trips', 'driver-wallet', 'driver-profile'];
      const targetTab = driverAllowed.includes(tabParam)
        ? tabParam
        : (driverAllowed.includes(hashTab) ? hashTab : 'bidding');
      switchTab(targetTab);
    } else if (!tabParam && hashTab === 'my-bookings') {
      switchTab('my-bookings');
    }
  } else if (!tabParam && hashTab === 'my-bookings') {
    switchTab('my-bookings');
  }

  // Dismiss user profile dropdown when clicking outside
  window.addEventListener('click', (e) => {
    const menu = document.getElementById('user-profile-menu');
    const shelf = document.getElementById('user-dropdown-shelf');
    if (shelf && menu && !menu.contains(e.target)) {
      shelf.style.display = 'none';
    }
  });
}

window.toggleUserMenu = function () {
  const shelf = document.getElementById('user-dropdown-shelf');
  if (shelf) {
    shelf.style.display = (shelf.style.display === 'none' || !shelf.style.display) ? 'block' : 'none';
  }
};

window.openLoginModal = function (role = 'customer', mode = 'signin') {
  if (typeof window.saveCheckoutDraftBeforeAuthIfActive === 'function') {
    window.saveCheckoutDraftBeforeAuthIfActive();
  }
  selectLoginRole(role);
  if (typeof switchAuthMode === 'function') {
    switchAuthMode(mode);
  }
  // Mobile OTP is retired in favor of Firebase ID & Credentials
  if (typeof switchSignInMethod === 'function') {
    switchSignInMethod('password');
  }
  const modal = document.getElementById('login-modal');
  if (modal) modal.classList.add('active');
};

window.switchAuthMode = function (mode) {
  const isSignIn = (mode === 'signin');
  const signinContainer = document.getElementById('auth-signin-container');
  const signupContainer = document.getElementById('auth-signup-container');
  const tabSignIn = document.getElementById('tab-btn-signin');
  const tabSignUp = document.getElementById('tab-btn-signup');
  const title = document.getElementById('auth-modal-title');
  const subtitle = document.getElementById('auth-modal-subtitle');

  if (signinContainer) signinContainer.style.display = isSignIn ? 'block' : 'none';
  if (signupContainer) signupContainer.style.display = isSignIn ? 'none' : 'block';

  if (tabSignIn) tabSignIn.classList.toggle('active', isSignIn);
  if (tabSignUp) tabSignUp.classList.toggle('active', !isSignIn);

  if (title) title.textContent = isSignIn ? 'Portal Sign In' : 'Create Account';
  if (subtitle) subtitle.textContent = isSignIn ? 'Select role & authenticate securely' : 'Sign up for Intercity Wheels cabs & outstation services';
};

window.switchSignInMethod = function (method) {
  const isOtp = (method === 'otp');
  const otpView = document.getElementById('signin-view-otp');
  const passView = document.getElementById('signin-view-password');
  const btnOtp = document.getElementById('method-btn-otp');
  const btnPass = document.getElementById('method-btn-password');

  if (otpView) otpView.style.display = isOtp ? 'block' : 'none';
  if (passView) passView.style.display = isOtp ? 'none' : 'block';

  if (btnOtp) btnOtp.classList.toggle('active', isOtp);
  if (btnPass) btnPass.classList.toggle('active', !isOtp);
};

window.lastReceivedOtp = '1234';

window.handleSendOtp = async function (event) {
  if (event) event.preventDefault();
  const phoneInput = document.getElementById('login-otp-phone');
  const roleInput = document.getElementById('login-role-input');
  const sendBtn = document.getElementById('btn-send-otp');
  const sendBtnText = document.getElementById('btn-send-otp-text');
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

  const phone = phoneInput ? phoneInput.value.trim() : '';
  const role = roleInput ? roleInput.value : 'customer';

  if (!phone || phone.length < 10) {
    showToast('Please enter a valid 10-digit mobile number.', 'warning');
    return;
  }

  if (sendBtn) {
    sendBtn.disabled = true;
    if (sendBtnText) sendBtnText.textContent = 'Sending OTP via Fast2SMS...';
  }

  try {
    const res = await fetch('/auth/send-otp', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify({ phone, role })
    });

    const data = await res.json();

    if (res.ok && data.success) {
      window.lastReceivedOtp = data.otp || '1234';

      // Update live preview OTP display on screen
      const otpDisplay = document.getElementById('otp-display-number');
      if (otpDisplay) otpDisplay.textContent = window.lastReceivedOtp;

      const gatewayLabel = document.getElementById('otp-status-gateway-label');
      if (gatewayLabel) {
        gatewayLabel.textContent = data.sms_sent
          ? 'Fast2SMS Gateway Active (SMS Dispatched)'
          : 'Fast2SMS Gateway (Demo Mode - Live OTP Shown Below)';
      }

      // Show toast with OTP notice
      showToast(data.message, 'info');

      // Reveal step 2 (verify OTP form)
      const reqForm = document.getElementById('otp-request-form');
      const verForm = document.getElementById('otp-verify-form');
      if (reqForm) reqForm.style.display = 'none';
      if (verForm) verForm.style.display = 'block';

      const otpInput = document.getElementById('login-otp-input');
      if (otpInput) {
        otpInput.value = '';
        otpInput.focus();
      }
    } else {
      showToast(data.message || 'Failed to send OTP.', 'warning');
    }
  } catch (err) {
    console.error('Send OTP error:', err);
    showToast('Network error while requesting OTP.', 'warning');
  } finally {
    if (sendBtn) {
      sendBtn.disabled = false;
      if (sendBtnText) sendBtnText.textContent = 'Send Verification OTP';
    }
  }
};

window.autoFillReceivedOtp = function () {
  const otpInput = document.getElementById('login-otp-input');
  const otpDisplay = document.getElementById('otp-display-number');
  const otpToUse = window.lastReceivedOtp || (otpDisplay ? otpDisplay.textContent.trim() : '1234');
  if (otpInput) {
    otpInput.value = otpToUse;
    showToast(`Auto-filled OTP: ${otpToUse}`, 'success');
    otpInput.focus();
  }
};

window.resetOtpStep = function () {
  const reqForm = document.getElementById('otp-request-form');
  const verForm = document.getElementById('otp-verify-form');
  if (reqForm) reqForm.style.display = 'block';
  if (verForm) verForm.style.display = 'none';
};

window.resendOtp = function () {
  showToast('Requesting fresh OTP...', 'info');
  handleSendOtp();
};

function buildSameOriginAuthUrl(rawTargetUrl) {
  if (typeof window.saveCheckoutDraftBeforeAuthIfActive === 'function') {
    window.saveCheckoutDraftBeforeAuthIfActive();
  }
  try {
    const parsed = new URL(rawTargetUrl || '/', window.location.origin);
    parsed.searchParams.set('auth', String(Date.now()));
    return `${window.location.origin}${parsed.pathname}${parsed.search}`;
  } catch (_) {
    return '/?auth=' + Date.now();
  }
}

window.handleVerifyOtp = async function (event) {
  if (event) event.preventDefault();
  const phoneInput = document.getElementById('login-otp-phone');
  const otpInput = document.getElementById('login-otp-input');
  const roleInput = document.getElementById('login-role-input');
  const verifyBtn = document.getElementById('btn-verify-otp');
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

  const phone = phoneInput ? phoneInput.value.trim() : '';
  const otp = otpInput ? otpInput.value.trim() : '';
  const role = roleInput ? roleInput.value : 'customer';

  if (!otp) {
    showToast('Please enter the verification OTP.', 'warning');
    return;
  }

  const origBtnHtml = verifyBtn ? verifyBtn.innerHTML : '';
  if (verifyBtn) {
    verifyBtn.disabled = true;
    verifyBtn.innerHTML = `<span class="material-symbols-outlined" style="animation:spin 1s linear infinite; font-size:18px;">sync</span> <span>Verifying OTP...</span>`;
  }

  try {
    const res = await fetch('/auth/verify-otp', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify({ phone, otp, role })
    });

    const data = await res.json();

    if (res.ok && data.success) {
      showToast(data.message, 'success');
      closeModal('login-modal');
      window.location.replace(buildSameOriginAuthUrl(data.redirect_url));
    } else {
      showToast(data.message || 'OTP verification failed.', 'danger');
      if (verifyBtn) {
        verifyBtn.disabled = false;
        verifyBtn.innerHTML = origBtnHtml;
      }
    }
  } catch (err) {
    console.error('Verify OTP error:', err);
    showToast('Network error during OTP verification.', 'warning');
    if (verifyBtn) {
      verifyBtn.disabled = false;
      verifyBtn.innerHTML = origBtnHtml;
    }
  }
};

window.selectSignupRole = function (role) {
  const isDriver = (role === 'driver');
  const roleInput = document.getElementById('signup-role-input');
  const btnCustomer = document.getElementById('signup-role-btn-customer');
  const btnDriver = document.getElementById('signup-role-btn-driver');
  const driverFields = document.getElementById('signup-driver-fields');
  const submitLabel = document.getElementById('signup-submit-label');

  if (roleInput) roleInput.value = role;
  if (btnCustomer) btnCustomer.classList.toggle('active', !isDriver);
  if (btnDriver) btnDriver.classList.toggle('active', isDriver);

  if (driverFields) driverFields.style.display = isDriver ? 'block' : 'none';
  if (submitLabel) submitLabel.textContent = isDriver ? 'Register as Driver Partner' : 'Create Customer Account';
};

window.handleFormRegister = async function (event) {
  if (event) event.preventDefault();
  const nameEl = document.getElementById('signup-name');
  const phoneEl = document.getElementById('signup-phone');
  const emailEl = document.getElementById('signup-email');
  const passwordEl = document.getElementById('signup-password');
  const roleEl = document.getElementById('signup-role-input');
  const vehModelEl = document.getElementById('signup-veh-model');
  const vehPlateEl = document.getElementById('signup-veh-plate');
  const submitBtn = document.getElementById('signup-submit-btn');
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

  const name = nameEl ? nameEl.value.trim() : '';
  const phone = phoneEl ? phoneEl.value.trim() : '';
  const email = emailEl ? emailEl.value.trim() : '';
  const password = passwordEl ? passwordEl.value : '';
  const role = roleEl ? roleEl.value : 'customer';
  const vehicle_model = vehModelEl ? vehModelEl.value.trim() : '';
  const vehicle_plate = vehPlateEl ? vehPlateEl.value.trim() : '';

  if (!name || !phone || !email || !password) {
    showToast('Please fill in all required registration fields.', 'warning');
    return;
  }

  const origBtnHtml = submitBtn ? submitBtn.innerHTML : '';
  if (submitBtn) {
    submitBtn.disabled = true;
    submitBtn.innerHTML = `<span class="material-symbols-outlined" style="animation:spin 1s linear infinite; font-size:18px;">sync</span> <span>Registering Account...</span>`;
  }

  try {
    const registerEndpoint = role === 'driver' ? '/driver/register' : '/register';
    const res = await fetch(registerEndpoint, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify({
        name,
        phone,
        email,
        password,
        role,
        vehicle_model,
        vehicle_plate
      })
    });

    const data = await res.json();

    if (res.ok && data.success) {
      showToast(data.message, 'success');
      closeModal('login-modal');
      window.location.replace(buildSameOriginAuthUrl(data.redirect_url));
    } else {
      const errorMsg = data.errors ? Object.values(data.errors).flat().join(' ') : (data.message || 'Registration failed.');
      showToast(errorMsg, 'warning');
      if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.innerHTML = origBtnHtml;
      }
    }
  } catch (err) {
    console.error('Registration error:', err);
    showToast('Network error during registration.', 'warning');
    if (submitBtn) {
      submitBtn.disabled = false;
      submitBtn.innerHTML = origBtnHtml;
    }
  }
};

window.selectLoginRole = function (role) {
  const cfg = ROLE_CONFIGS[role] || ROLE_CONFIGS.customer;

  // Update role pill active state
  document.querySelectorAll('.role-pill').forEach(btn => {
    btn.classList.toggle('active', btn.dataset.role === role);
  });

  // Update hidden input
  const roleInput = document.getElementById('login-role-input');
  if (roleInput) roleInput.value = role;

  // Update scope notice
  const scopeText = document.getElementById('role-scope-text');
  const scopeIcon = document.getElementById('role-scope-icon');
  if (scopeText) scopeText.textContent = cfg.desc;
  if (scopeIcon) scopeIcon.textContent = cfg.icon;

  // Preset demo credentials for that role only when demo mode is enabled
  const emailInput = document.getElementById('login-email');
  const passInput = document.getElementById('login-password');
  if (window.INTERCITY_CONFIG && window.INTERCITY_CONFIG.demo) {
    if (emailInput) emailInput.value = cfg.email;
    if (passInput) passInput.value = 'password123';
  } else {
    if (emailInput) emailInput.value = '';
    if (passInput) passInput.value = '';
  }

  // Update button label
  const btnLabel = document.getElementById('login-submit-label');
  if (btnLabel) btnLabel.textContent = cfg.btnLabel;
};

window.handleFormLogin = async function (event) {
  if (event) event.preventDefault();
  const emailEl = document.getElementById('login-email');
  const passwordEl = document.getElementById('login-password');
  const roleEl = document.getElementById('login-role-input');
  const rememberEl = document.getElementById('login-remember');
  const submitBtn = document.getElementById('login-submit-btn');
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

  const email = emailEl ? emailEl.value.trim() : '';
  const password = passwordEl ? passwordEl.value : '';
  const role = roleEl ? roleEl.value : 'customer';
  const remember = rememberEl ? rememberEl.checked : false;

  if (!email || !password) {
    showToast('Please enter both email and password.', 'warning');
    return;
  }

  const origBtnHtml = submitBtn ? submitBtn.innerHTML : '';
  if (submitBtn) {
    submitBtn.disabled = true;
    submitBtn.innerHTML = `<span class="material-symbols-outlined" style="animation:spin 1s linear infinite; font-size:18px;">sync</span> <span>Signing In & Loading...</span>`;
  }

  try {
    const res = await fetch('/login', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify({ email, password, role, remember })
    });

    const data = await res.json();

    if (res.ok && data.success) {
      showToast(data.message, 'success');
      closeModal('login-modal');
      window.location.replace(buildSameOriginAuthUrl(data.redirect_url));
    } else {
      showToast(data.message || 'Authentication failed. Please verify credentials.', 'warning');
      if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.innerHTML = origBtnHtml;
      }
    }
  } catch (err) {
    console.error('Login error:', err);
    // Fallback: submit standard HTML form to ensure login completes regardless
    const form = document.getElementById('role-login-form');
    if (form) {
      if (typeof window.saveCheckoutDraftBeforeAuthIfActive === 'function') {
        window.saveCheckoutDraftBeforeAuthIfActive();
      }
      form.submit();
    } else {
      showToast('Network error during authentication. Please retry.', 'warning');
      if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.innerHTML = origBtnHtml;
      }
    }
  }
};

window.quickDemoLogin = async function (role) {
  // Demo login does not exist in production; send the user to the real form.
  if (!(window.INTERCITY_CONFIG && window.INTERCITY_CONFIG.demo)) {
    openLoginModal('customer', 'signin');
    return;
  }

  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
  showToast(`Authenticating as ${role.toUpperCase()}...`, 'info');

  try {
    const res = await fetch('/login/quick-demo', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify({ role })
    });

    const data = await res.json();
    if (res.ok && data.success) {
      showToast(data.message, 'success');
      closeModal('login-modal');
      window.location.replace(buildSameOriginAuthUrl(data.redirect_url));
    } else {
      showToast(data.message || 'Demo login failed.', 'warning');
    }
  } catch (err) {
    console.error('Demo login error:', err);
    window.location.replace('/?auth=' + Date.now());
  }
};

/* ======================================================== */
/* BOOKING LOGIN GATE — sign-in required before confirming   */
/* ======================================================== */
const PENDING_BOOKING_KEY = 'intercityPendingBooking';
const PENDING_PAYMENT_DRAFT_KEY = 'intercityPendingPaymentDraft';

window.isUserLoggedInForPayment = function () {
  return Boolean((window.INTERCITY_AUTH && window.INTERCITY_AUTH.authenticated) || window.CURRENT_USER);
};

window.captureCurrentBookingDraft = function (targetStep = 0) {
  const selectedPayMode = document.querySelector('input[name="rental_pay_mode"]:checked')?.value
    || (window.PLATFORM_SETTINGS?.payment_default_option || 'full_online');

  const snapshotInput = (id) => {
    const el = document.getElementById(id);
    if (!el) return null;
    return {
      value: el.value ?? '',
      lat: el.dataset ? (el.dataset.lat ?? '') : '',
      lng: el.dataset ? (el.dataset.lng ?? '') : '',
    };
  };

  const snapRoute = typeof getEffectiveRouteSnapshot === 'function' ? getEffectiveRouteSnapshot() : null;
  const inputsSnapshot = {
    'rental-from-city': snapshotInput('rental-from-city'),
    'rental-to-city': snapshotInput('rental-to-city'),
    'rental-rt-from': snapshotInput('rental-rt-from'),
    'rental-rt-to': snapshotInput('rental-rt-to'),
    'rental-rt-pickup-date': snapshotInput('rental-rt-pickup-date'),
    'rental-rt-pickup-time': snapshotInput('rental-rt-pickup-time'),
    'rental-rt-return-date': snapshotInput('rental-rt-return-date'),
    'rental-rt-return-time': snapshotInput('rental-rt-return-time'),
    'rental-local-city': snapshotInput('rental-local-city'),
    'rental-local-package': snapshotInput('rental-local-package'),
    'rental-local-date': snapshotInput('rental-local-date'),
    'rental-local-time': snapshotInput('rental-local-time'),
    'rental-airport-name': snapshotInput('rental-airport-name'),
    'rental-airport-address': snapshotInput('rental-airport-address'),
    'rental-airport-flight': snapshotInput('rental-airport-flight'),
    'rental-airport-date': snapshotInput('rental-airport-date'),
    'rental-airport-time': snapshotInput('rental-airport-time'),
    'rental-pickup-date': snapshotInput('rental-pickup-date'),
    'rental-pickup-time': snapshotInput('rental-pickup-time'),
    'cab-pickup-date': snapshotInput('cab-pickup-date'),
    'cab-pickup-time': snapshotInput('cab-pickup-time'),
    'cab-return-date': snapshotInput('cab-return-date'),
    'cab-actual-km-input': snapshotInput('cab-actual-km-input'),
    'cab-coupon-input': snapshotInput('cab-coupon-input'),
  };

  if (snapRoute && isCabRouteLocked()) {
    const applyLockedCoords = (id, val, lat, lng) => {
      if (!inputsSnapshot[id]) inputsSnapshot[id] = { value: val || '', lat: '', lng: '' };
      if (val !== undefined && val !== null) inputsSnapshot[id].value = val;
      if (lat != null && Number.isFinite(Number(lat))) inputsSnapshot[id].lat = String(lat);
      if (lng != null && Number.isFinite(Number(lng))) inputsSnapshot[id].lng = String(lng);
    };
    if (snapRoute.tripType === 'roundtrip') {
      applyLockedCoords('rental-rt-from', snapRoute.fromText, snapRoute.fromLat, snapRoute.fromLng);
      applyLockedCoords('rental-rt-to', snapRoute.toText, snapRoute.toLat, snapRoute.toLng);
    } else if (snapRoute.tripType === 'local') {
      applyLockedCoords('rental-local-city', snapRoute.fromText, snapRoute.fromLat, snapRoute.fromLng);
    } else if (snapRoute.tripType === 'airport') {
      applyLockedCoords('rental-airport-address', snapRoute.airportAddress, snapRoute.airportDirection === 'drop' ? snapRoute.fromLat : snapRoute.toLat, snapRoute.airportDirection === 'drop' ? snapRoute.fromLng : snapRoute.toLng);
    } else {
      applyLockedCoords('rental-from-city', snapRoute.fromText, snapRoute.fromLat, snapRoute.fromLng);
      applyLockedCoords('rental-to-city', snapRoute.toText, snapRoute.toLat, snapRoute.toLng);
    }
  }

  const dynamicFields = {};
  document.querySelectorAll('.cab-dynamic-field').forEach(el => {
    if (el.dataset?.key) dynamicFields[el.dataset.key] = el.value ?? '';
  });

  const pickupEl = document.getElementById('cab-pickup-address');
  const dropEl = document.getElementById('cab-drop-address');

  return {
    targetStep: Number(targetStep) || 0,
    currentStep: Number(state.cab.currentStep || 1),
    payMode: selectedPayMode,
    tripType: (snapRoute && snapRoute.tripType) || state.cab.tripType || 'oneway',
    fromCity: (snapRoute && snapRoute.fromCity) || state.cab.fromCity || '',
    toCity: (snapRoute && snapRoute.toCity) || state.cab.toCity || '',
    selectedFleet: state.cab.selectedFleet || 'sedan',
    distance: Number((snapRoute && snapRoute.distance) || state.cab.distance || 0),
    travelTime: (snapRoute && snapRoute.travelTime) || state.cab.travelTime || '',
    tollEstimate: Number((snapRoute && snapRoute.tollEstimate) || state.cab.tollEstimate || 0),
    includeTolls: state.cab.includeTolls !== false,
    petFriendly: Boolean(state.cab.petFriendly),
    nightAllowance: Boolean(state.cab.nightAllowance),
    luggageCarrier: Boolean(state.cab.luggageCarrier),
    actualDistanceKm: state.cab.actualDistanceKm ?? null,
    selectedPriceFields: Array.isArray(state.cab.selectedPriceFields) ? [...state.cab.selectedPriceFields] : [],
    appliedCoupon: state.cab.appliedCoupon || null,
    lastAutoCouponCode: state.cab.lastAutoCouponCode || null,
    disableAutoCoupon: Boolean(state.cab.disableAutoCoupon),
    discountAmount: Number(state.cab.discountAmount || 0),
    partPayAgreed: Boolean(state.cab.partPayAgreed),
    serverQuote: state.cab.serverQuote || null,
    detectedPickup: state.cab.detectedPickup || null,
    routeLocked: Boolean(state.cab.routeLocked),
    locationRequestId: Number(state.cab.locationRequestId || 0),
    locationRequestToken: state.cab.locationRequestToken || '',
    lockedRoute: state.cab.lockedRoute ? Object.assign({}, state.cab.lockedRoute) : null,

    // Hero & route inputs (with GPS coordinates if chosen)
    inputs: inputsSnapshot,
    airportDirection: (snapRoute && snapRoute.airportDirection) || document.querySelector('input[name="airport_direction"]:checked')?.value || 'pickup',

    // Step 3 passenger & address fields
    customerName: document.getElementById('cab-rider-name')?.value || '',
    customerPhone: document.getElementById('cab-rider-phone')?.value || '',
    customerEmail: document.getElementById('cab-rider-email')?.value || '',
    passengersCount: document.getElementById('cab-rider-passengers')?.value || '',
    pickupLoc: pickupEl?.value || '',
    dropLoc: dropEl?.value || '',
    pickupAutoSynced: Boolean(pickupEl?.dataset?.autoSynced === '1'),
    dropAutoSynced: Boolean(dropEl?.dataset?.autoSynced === '1'),
    specialInstructions: document.getElementById('cab-special-instructions')?.value || '',
    saveToProfile: Boolean(document.getElementById('cab-save-to-profile')?.checked),
    saveToPassengers: Boolean(document.getElementById('cab-save-to-passengers')?.checked),
    termsAgree: Boolean(document.getElementById('rental-terms-agree')?.checked),
    dynamicFields,
    savedAt: Date.now(),
  };
};

window.saveCheckoutDraftBeforeAuthIfActive = function () {
  try {
    let existingTargetStep = 0;
    const prevRaw = sessionStorage.getItem(PENDING_PAYMENT_DRAFT_KEY);
    if (prevRaw) {
      try {
        const prevDraft = JSON.parse(prevRaw);
        existingTargetStep = Number(prevDraft?.targetStep || 0);
      } catch (_) { }
    }
    const stepNow = Number(state.cab.currentStep || 1);
    const hasRouteText = Boolean(
      isCabRouteLocked()
      || document.getElementById('rental-from-city')?.value?.trim()
      || document.getElementById('rental-rt-from')?.value?.trim()
      || document.getElementById('rental-local-city')?.value?.trim()
      || document.getElementById('rental-airport-address')?.value?.trim()
    );
    if (stepNow >= 2 || hasRouteText || isCabRouteLocked()) {
      sessionStorage.setItem(PENDING_PAYMENT_DRAFT_KEY, JSON.stringify(window.captureCurrentBookingDraft(existingTargetStep)));
    }
  } catch (_) { }
};

window.hasPendingPaymentDraft = function () {
  try {
    const raw = sessionStorage.getItem(PENDING_PAYMENT_DRAFT_KEY);
    if (!raw) return false;
    const draft = JSON.parse(raw);
    if (!draft || (draft.savedAt && (Date.now() - draft.savedAt) > 30 * 60 * 1000)) {
      return false;
    }
    return true;
  } catch (_) {
    return false;
  }
};

window.promptLoginBeforePayment = function (targetStep = 2) {
  try {
    sessionStorage.setItem(PENDING_PAYMENT_DRAFT_KEY, JSON.stringify(window.captureCurrentBookingDraft(targetStep)));
  } catch (err) {
    console.warn('Could not persist payment draft:', err);
  }

  const modal = document.getElementById('booking-login-gate-modal');
  if (modal) {
    modal.classList.add('active');
    return;
  }
  showToast('Please sign in before payment so your payment attempts can be tracked.', 'warning');
};

window.restorePendingPaymentDraft = async function () {
  if (!window.isUserLoggedInForPayment()) return;
  let raw = null;
  try {
    raw = sessionStorage.getItem(PENDING_PAYMENT_DRAFT_KEY);
  } catch (err) {
    return;
  }
  if (!raw) return;

  let draft = null;
  try {
    draft = JSON.parse(raw);
  } catch (err) {
    try { sessionStorage.removeItem(PENDING_PAYMENT_DRAFT_KEY); } catch (e) { }
    return;
  }
  if (!draft || (draft.savedAt && (Date.now() - draft.savedAt) > 30 * 60 * 1000)) {
    try { sessionStorage.removeItem(PENDING_PAYMENT_DRAFT_KEY); } catch (e) { }
    return;
  }

  // Temporarily allow programmatic restoration before re-locking route state
  state.cab.routeLocked = false;
  state.cab.lockedRoute = null;

  // 1. Restore all Hero & Step 1 route/date/package inputs (+ coordinates)
  if (draft.inputs && typeof draft.inputs === 'object') {
    Object.entries(draft.inputs).forEach(([id, meta]) => {
      const el = document.getElementById(id);
      if (!el || !meta || typeof meta !== 'object') return;
      if (meta.value !== undefined && meta.value !== null && meta.value !== '') {
        el.value = meta.value;
      }
      if (el.dataset) {
        if (meta.lat) el.dataset.lat = meta.lat;
        if (meta.lng) el.dataset.lng = meta.lng;
      }
    });
  }

  if (draft.airportDirection) {
    const dirRadio = document.querySelector(`input[name="airport_direction"][value="${draft.airportDirection}"]`);
    if (dirRadio) dirRadio.checked = true;
  }

  // 2. Restore state.cab selections, request ID, locked snapshot & add-on checkboxes
  state.cab.tripType = draft.tripType || 'oneway';
  state.cab.fromCity = draft.fromCity || '';
  state.cab.toCity = draft.toCity || '';
  if (draft.selectedFleet && FLEET_TYPES[draft.selectedFleet]) {
    state.cab.selectedFleet = draft.selectedFleet;
  }
  if (Number(draft.locationRequestId || 0) > 0) {
    cabLocationRequestSeq = Math.max(cabLocationRequestSeq, Number(draft.locationRequestId));
    state.cab.locationRequestId = cabLocationRequestSeq;
    state.cab.locationRequestToken = draft.locationRequestToken || `LOC-${cabLocationRequestSeq}`;
  } else {
    mintLocationRequestId('restore');
  }
  state.cab.includeTolls = draft.includeTolls !== false;
  state.cab.petFriendly = Boolean(draft.petFriendly);
  state.cab.nightAllowance = Boolean(draft.nightAllowance);
  state.cab.luggageCarrier = Boolean(draft.luggageCarrier);
  state.cab.actualDistanceKm = draft.actualDistanceKm ?? null;
  state.cab.selectedPriceFields = Array.isArray(draft.selectedPriceFields) ? [...draft.selectedPriceFields] : [];
  state.cab.appliedCoupon = draft.appliedCoupon || null;
  state.cab.lastAutoCouponCode = draft.lastAutoCouponCode || null;
  state.cab.disableAutoCoupon = Boolean(draft.disableAutoCoupon);
  state.cab.partPayAgreed = Boolean(draft.partPayAgreed);
  state.cab.detectedPickup = draft.detectedPickup || null;

  const setChk = (id, val) => { const el = document.getElementById(id); if (el) el.checked = Boolean(val); };
  setChk('addon-tolls', state.cab.includeTolls);
  setChk('addon-pet', state.cab.petFriendly);
  setChk('addon-night', state.cab.nightAllowance);
  setChk('addon-luggage', state.cab.luggageCarrier);
  setChk('cab-save-to-profile', draft.saveToProfile);
  if (typeof draft.saveToPassengers === 'boolean') setChk('cab-save-to-passengers', draft.saveToPassengers);
  if (typeof draft.termsAgree === 'boolean') setChk('rental-terms-agree', draft.termsAgree);

  // Sync legacy selects cleanly so handleCityChange never picks an arbitrary default city
  const syncLegacyOption = (id, cityVal) => {
    const sel = document.getElementById(id);
    if (!sel || !cityVal) return;
    const clean = String(cityVal).split(',')[0].trim().toLowerCase();
    let opt = Array.from(sel.options).find(o => o.value === clean);
    if (!opt) {
      opt = document.createElement('option');
      opt.value = clean;
      opt.textContent = String(cityVal).split(',')[0].trim();
      sel.appendChild(opt);
    }
    sel.value = clean;
  };
  syncLegacyOption('cab-from-city', draft.fromCity);
  syncLegacyOption('cab-to-city', draft.toCity);

  // 3. Activate the saved trip type tab UI without clobbering serverQuote
  const tripType = state.cab.tripType || 'oneway';
  document.querySelectorAll('.rental-type-tab').forEach(tab => {
    tab.classList.toggle('active', tab.dataset.type === tripType);
  });
  ['oneway', 'roundtrip', 'local', 'airport'].forEach(p => {
    const el = document.getElementById(`rental-form-${p}`);
    if (el) el.style.display = (p === tripType) ? 'block' : 'none';
  });
  if (tripType === 'roundtrip' && typeof calculateTripDuration === 'function') {
    calculateTripDuration();
  }
  if (typeof window.updateCabFareConditionsNote === 'function') {
    window.updateCabFareConditionsNote(tripType);
  }

  // Re-apply exact cached server quote & distance immediately so Step 3 shows real price right away
  if (draft.distance) state.cab.distance = Number(draft.distance);
  if (draft.travelTime) state.cab.travelTime = draft.travelTime;
  if (draft.tollEstimate) state.cab.tollEstimate = Number(draft.tollEstimate);
  if (draft.serverQuote) state.cab.serverQuote = draft.serverQuote;
  state.cab.discountAmount = Number(draft.discountAmount || 0);

  // 4. Restore Step 3 customer details, exact pickup/drop addresses & dynamic fields
  const setVal = (id, val) => {
    const el = document.getElementById(id);
    if (el && val !== undefined && val !== null && val !== '') el.value = val;
  };
  const restoreRiderDetails = () => {
    setVal('cab-rider-name', draft.customerName);
    setVal('cab-rider-phone', draft.customerPhone);
    setVal('cab-rider-email', draft.customerEmail);
    setVal('cab-rider-passengers', draft.passengersCount);
    setVal('cab-pickup-address', draft.pickupLoc);
    setVal('cab-drop-address', draft.dropLoc);
    setVal('cab-special-instructions', draft.specialInstructions);
    const pEl = document.getElementById('cab-pickup-address');
    const dEl = document.getElementById('cab-drop-address');
    if (pEl && pEl.dataset) {
      if (draft.pickupAutoSynced) pEl.dataset.autoSynced = '1';
      else delete pEl.dataset.autoSynced;
    }
    if (dEl && dEl.dataset) {
      if (draft.dropAutoSynced) dEl.dataset.autoSynced = '1';
      else delete dEl.dataset.autoSynced;
    }
  };
  restoreRiderDetails();

  if (draft.dynamicFields && typeof draft.dynamicFields === 'object') {
    document.querySelectorAll('.cab-dynamic-field').forEach(el => {
      const k = el.dataset?.key;
      if (k && Object.prototype.hasOwnProperty.call(draft.dynamicFields, k)) {
        el.value = draft.dynamicFields[k];
      }
    });
  }

  // Restore selected fleet summary image & title
  const fData = FLEET_TYPES[state.cab.selectedFleet] || FLEET_TYPES.suv;
  const imgEl = document.getElementById('summary-vehicle-img');
  if (imgEl && fData && fData.image) imgEl.src = fData.image;

  if (draft.payMode) {
    const modeRadio = document.querySelector(`input[name="rental_pay_mode"][value="${draft.payMode}"]`);
    if (modeRadio) modeRadio.checked = true;
  }

  const targetCabStep = Number(draft.targetStep || 0) > 0
    ? 3
    : Math.max(1, Number(draft.currentStep || 3));

  // Lock the restored route whenever location & fare were already selected (Step 2/3 or explicit lock)
  if (draft.routeLocked || targetCabStep >= 2) {
    if (draft.lockedRoute && typeof draft.lockedRoute === 'object') {
      state.cab.lockedRoute = Object.assign({}, draft.lockedRoute, {
        locationRequestId: Number(state.cab.locationRequestId),
        locationRequestToken: state.cab.locationRequestToken,
        quoteSnapshot: draft.serverQuote || draft.lockedRoute.quoteSnapshot || null
      });
      state.cab.routeLocked = true;
      restoreLockedRouteInputsFromState();
      applyCabRouteLockUi();
    } else {
      window.lockCabRoute({ mintNew: false, reason: 'restore_draft' });
    }
  }

  try { sessionStorage.removeItem(PENDING_PAYMENT_DRAFT_KEY); } catch (e) { }

  if (typeof switchTab === 'function') switchTab('cabs');
  if (typeof goToCabStep === 'function') goToCabStep(targetCabStep);
  restoreRiderDetails();
  if (typeof updateRouteRecapTexts === 'function') updateRouteRecapTexts();
  if (typeof updateTotalCabFare === 'function') updateTotalCabFare();

  // Re-fetch authoritative quote now that the user is signed in (preserves locked location points & rider details)
  if (typeof refreshCabQuote === 'function') {
    try {
      await refreshCabQuote();
    } catch (_) { }
  }

  if (draft.targetStep > 0 && typeof window.openCheckoutPaymentStepModal === 'function') {
    window.openCheckoutPaymentStepModal(draft.targetStep, true);
  }
};

window.beginBookingLoginGate = function (payload) {
  // Persist the trip so it survives the one-tap login page reload.
  try {
    sessionStorage.setItem(PENDING_BOOKING_KEY, JSON.stringify(payload));
  } catch (err) {
    console.warn('Could not persist pending booking:', err);
  }

  const modal = document.getElementById('booking-login-gate-modal');
  if (modal) {
    modal.classList.add('active');
    return;
  }

  showToast('Please sign in to confirm your booking.', 'warning');
};

window.oneTapBookingLogin = function () {
  // One tap only exists in demo mode. In production, use the real sign-in form.
  const demoEnabled = Boolean(window.INTERCITY_CONFIG && window.INTERCITY_CONFIG.demo);

  if (demoEnabled && typeof window.quickDemoLogin === 'function') {
    window.quickDemoLogin('customer');
    return;
  }

  closeModal('booking-login-gate-modal');
  openLoginModal('customer', 'signin');
};

window.resumePendingBooking = async function () {
  let raw = null;
  try {
    raw = sessionStorage.getItem(PENDING_BOOKING_KEY);
  } catch (err) {
    return;
  }

  if (!raw) { return; }
  if (!window.isUserLoggedInForPayment()) { return; }

  let payload;
  try {
    payload = JSON.parse(raw);
  } catch (err) {
    try { sessionStorage.removeItem(PENDING_BOOKING_KEY); } catch (e) { }
    return;
  }

  try { sessionStorage.removeItem(PENDING_BOOKING_KEY); } catch (e) { }

  showToast('Finishing your booking…', 'info');

  try {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const res = await fetch('/api/bookings', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify(payload)
    });

    const data = await res.json();

    if (res.ok && data.success && data.booking) {
      if (data.requires_razorpay && data.razorpay && typeof launchRazorpayCheckout === 'function') {
        try {
          await launchRazorpayCheckout(data.booking.booking_reference, data.razorpay);
        } catch (rzpErr) {
          showToast(rzpErr.message || 'Razorpay payment was cancelled. Retry anytime from My Trips.', 'warning');
        }
      }
      showToast(
        `Booking confirmed. Reference ${data.booking.booking_reference} (Ride OTP: ${data.booking.start_otp})`,
        'success'
      );
      setTimeout(function () {
        window.location.replace('/?booked=' + encodeURIComponent(data.booking.booking_reference));
      }, 1000);
    } else {
      showToast(data.message || 'Could not complete your pending booking.', 'danger');
    }
  } catch (err) {
    showToast('We could not reach the booking service. Your trip details are saved.', 'danger');
  }
};

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', function () { window.resumePendingBooking(); });
} else {
  window.resumePendingBooking();
}

/* ======================================================== */
/* ALTERNATE AUTHENTICATION: FIREBASE & CLERK               */
/* ======================================================== */
window.quickFillDemo = function (role) {
  if (typeof selectLoginRole === 'function') {
    selectLoginRole(role);
  }
};

window.getRoleFirebaseProfile = function (role, customEmail = '', customName = '') {
  if (customEmail && customEmail.includes('@') && !customEmail.includes('customer@intercitywheels.com') && !customEmail.includes('driver@intercitywheels.com') && !customEmail.includes('admin@intercitywheels.com')) {
    const rawName = customName || customEmail.split('@')[0];
    const cleanId = 'fb_' + rawName.toLowerCase().replace(/[^a-z0-9]/g, '_') + '_' + Math.floor(1000 + Math.random() * 9000);
    return {
      name: rawName.charAt(0).toUpperCase() + rawName.slice(1),
      email: customEmail,
      firebase_id: cleanId
    };
  }

  if (role === 'driver') {
    return {
      name: 'Rajesh Chauffeur',
      email: 'rajesh.driver@gmail.com',
      firebase_id: 'fb_driver_rajesh_9922'
    };
  } else if (role === 'admin') {
    return {
      name: 'Admin Supervisor',
      email: 'admin@intercitywheels.com',
      firebase_id: 'fb_admin_supervisor_1001'
    };
  }
  return {
    name: 'Priya Sharma',
    email: 'priya.customer@gmail.com',
    firebase_id: 'fb_cust_priya_sharma_9876'
  };
};

window.handleAlternateLogin = async function (provider = 'firebase') {
  let role = 'customer';
  let email = '';
  let name = '';
  let vehicleModel = '';
  let vehiclePlate = '';
  const isSignIn = document.getElementById('auth-signin-container')?.style.display !== 'none';
  if (isSignIn) {
    const roleInput = document.getElementById('login-role-input');
    if (roleInput && roleInput.value) role = roleInput.value;
    const emailInput = document.getElementById('login-email');
    if (emailInput && emailInput.value) email = emailInput.value.trim();
  } else {
    const signupRoleInput = document.getElementById('signup-role-input');
    if (signupRoleInput && signupRoleInput.value) role = signupRoleInput.value;
    const signupEmailInput = document.getElementById('signup-email');
    if (signupEmailInput && signupEmailInput.value) email = signupEmailInput.value.trim();
    const signupNameInput = document.getElementById('signup-name');
    if (signupNameInput && signupNameInput.value) name = signupNameInput.value.trim();
    const vehModelInput = document.getElementById('signup-veh-model');
    if (vehModelInput && vehModelInput.value) vehicleModel = vehModelInput.value.trim();
    const vehPlateInput = document.getElementById('signup-veh-plate');
    if (vehPlateInput && vehPlateInput.value) vehiclePlate = vehPlateInput.value.trim();
  }

  if (!window.ALTERNATE_AUTH_CONFIG) {
    try {
      const res = await fetch('/auth/alternate-config');
      const data = await res.json();
      if (data.success) {
        window.ALTERNATE_AUTH_CONFIG = data.config;
      }
    } catch (e) {
      console.warn('Could not load alternate auth config:', e);
    }
  }

  const altConfig = window.ALTERNATE_AUTH_CONFIG || {};

  if (provider === 'firebase') {
    if (altConfig.firebase && altConfig.firebase.is_configured) {
      return window.loginWithFirebaseLive(role);
    }
    if (!(window.INTERCITY_CONFIG && window.INTERCITY_CONFIG.demo)) {
      showToast('Google / Firebase sign-in is not configured.', 'warning');
      return;
    }
    // Seamless 1-click Firebase ID sign-in in offline/local mode:
    const profile = window.getRoleFirebaseProfile(role, email, name);
    showToast(`Signing in via Firebase ID as ${role.toUpperCase()}...`, 'info');
    return window.submitAlternateAuth({
      provider: 'firebase',
      role: role,
      name: profile.name,
      email: profile.email,
      firebase_id: profile.firebase_id,
      password: 'password123',
      vehicle_model: vehicleModel || (role === 'driver' ? 'Maruti Suzuki Ertiga' : null),
      vehicle_plate: vehiclePlate || (role === 'driver' ? 'WB 02 AB 9988' : null),
      avatar: role === 'driver' ? '👨🏽‍✈️' : (role === 'admin' ? '🛡️' : '👤')
    });
  } else if (provider === 'clerk') {
    if (altConfig.clerk && altConfig.clerk.is_configured) {
      return window.loginWithClerkLive(role);
    }
    const profile = window.getRoleFirebaseProfile(role, email, name);
    showToast(`Signing in via Clerk Auth as ${role.toUpperCase()}...`, 'info');
    return window.submitAlternateAuth({
      provider: 'clerk',
      role: role,
      name: profile.name,
      email: profile.email,
      clerk_user_id: 'user_clerk_' + (profile.firebase_id ? profile.firebase_id.replace('fb_', '') : Date.now()),
      password: 'password123',
      vehicle_model: vehicleModel || (role === 'driver' ? 'Maruti Suzuki Ertiga' : null),
      vehicle_plate: vehiclePlate || (role === 'driver' ? 'WB 02 AB 9988' : null),
      avatar: role === 'driver' ? '👨🏽‍✈️' : '👤'
    });
  }
};

window.openAlternateAuthModal = function (provider = 'firebase', role = 'customer') {
  const modal = document.getElementById('alternate-auth-modal');
  const title = document.getElementById('alt-modal-title');
  const subtitle = document.getElementById('alt-modal-subtitle');
  const brandIcon = document.getElementById('alt-modal-brand-icon');
  const providerName = document.getElementById('alt-provider-name');
  const roleName = document.getElementById('alt-role-name');
  const submitLabel = document.getElementById('alt-submit-label');
  const inputProvider = document.getElementById('alt-input-provider');
  const inputRole = document.getElementById('alt-input-role');
  const envTip = document.getElementById('alt-env-tip');

  if (inputProvider) inputProvider.value = provider;
  if (inputRole) inputRole.value = role;
  if (roleName) roleName.textContent = role.toUpperCase();

  const roleTitle = role.charAt(0).toUpperCase() + role.slice(1);
  const fbGroup = document.getElementById('alt-group-firebase-id');
  const fbIdInput = document.getElementById('alt-input-firebase-id');

  if (provider === 'firebase') {
    if (brandIcon) brandIcon.textContent = '🔥';
    if (title) title.textContent = 'Firebase ID & Google Sign-In';
    if (subtitle) subtitle.textContent = 'Authenticate with your Firebase User ID or Google account';
    if (providerName) providerName.textContent = 'Firebase ID / Google';
    if (submitLabel) submitLabel.textContent = `Sign In as ${roleTitle} via Firebase ID`;
    if (envTip) envTip.innerHTML = '💡 <strong>Live Firebase Setup:</strong> Set <code>FIREBASE_API_KEY</code> & <code>FIREBASE_PROJECT_ID</code> in <code>.env</code> to activate native Google popup.';
    if (fbGroup) fbGroup.style.display = 'block';
  } else {
    if (brandIcon) brandIcon.textContent = '⚡';
    if (title) title.textContent = 'Clerk Authentication';
    if (subtitle) subtitle.textContent = 'Fast Single Sign-On and multi-factor auth with Clerk';
    if (providerName) providerName.textContent = 'Clerk Auth';
    if (submitLabel) submitLabel.textContent = `Sign In as ${roleTitle} with Clerk`;
    if (envTip) envTip.innerHTML = '💡 <strong>Live Clerk Setup:</strong> Set <code>CLERK_PUBLISHABLE_KEY</code> & <code>CLERK_SECRET_KEY</code> in <code>.env</code> to activate live Clerk SSO.';
    if (fbGroup) fbGroup.style.display = 'none';
  }

  const nameInput = document.getElementById('alt-input-name');
  const emailInput = document.getElementById('alt-input-email');
  if (window.INTERCITY_CONFIG && window.INTERCITY_CONFIG.demo) {
    if (role === 'driver') {
      if (nameInput) nameInput.value = 'Rajesh Chauffeur';
      if (emailInput) emailInput.value = 'rajesh.driver@gmail.com';
      if (fbIdInput) fbIdInput.value = 'fb_driver_rajesh_9922';
    } else if (role === 'admin') {
      if (nameInput) nameInput.value = 'Admin Supervisor';
      if (emailInput) emailInput.value = 'admin@intercitywheels.com';
      if (fbIdInput) fbIdInput.value = 'fb_admin_supervisor_1001';
    } else {
      if (nameInput) nameInput.value = 'Priya Sharma';
      if (emailInput) emailInput.value = 'priya.customer@gmail.com';
      if (fbIdInput) fbIdInput.value = 'fb_cust_priya_sharma_9876';
    }
  } else {
    if (nameInput) nameInput.value = '';
    if (emailInput) emailInput.value = '';
    if (fbIdInput) fbIdInput.value = '';
  }

  closeModal('login-modal');

  if (modal) modal.classList.add('active');
};

window.selectAltDemoProfile = function (profileRole) {
  const nameInput = document.getElementById('alt-input-name');
  const emailInput = document.getElementById('alt-input-email');
  const fbIdInput = document.getElementById('alt-input-firebase-id');
  const roleInput = document.getElementById('alt-input-role');
  const roleName = document.getElementById('alt-role-name');

  if (profileRole === 'driver') {
    if (nameInput) nameInput.value = 'Rajesh Chauffeur';
    if (emailInput) emailInput.value = 'rajesh.driver@gmail.com';
    if (fbIdInput) fbIdInput.value = 'fb_driver_rajesh_9922';
    if (roleInput) roleInput.value = 'driver';
    if (roleName) roleName.textContent = 'DRIVER';
  } else {
    if (nameInput) nameInput.value = 'Priya Sharma';
    if (emailInput) emailInput.value = 'priya.customer@gmail.com';
    if (fbIdInput) fbIdInput.value = 'fb_cust_priya_sharma_9876';
    if (roleInput) roleInput.value = 'customer';
    if (roleName) roleName.textContent = 'CUSTOMER';
  }

  window.submitAlternateAuthForm();
};

window.submitAlternateAuthForm = async function (event) {
  if (event) event.preventDefault();

  const provider = document.getElementById('alt-input-provider')?.value || 'firebase';
  const role = document.getElementById('alt-input-role')?.value || 'customer';
  const name = document.getElementById('alt-input-name')?.value?.trim();
  const email = document.getElementById('alt-input-email')?.value?.trim();
  const firebaseId = document.getElementById('alt-input-firebase-id')?.value?.trim();
  const password = document.getElementById('alt-input-password')?.value?.trim() || 'password123';

  if (!email && !firebaseId) {
    showToast('Please provide an email address or Firebase ID.', 'warning');
    return;
  }

  await window.submitAlternateAuth({
    provider,
    role,
    name,
    email,
    firebase_id: firebaseId,
    password: password,
    avatar: role === 'driver' ? '👨🏽‍✈️' : '👤'
  });
};

window.submitAlternateAuth = async function (payload) {
  const submitBtn = document.getElementById('alt-submit-btn');
  const fbBtn = document.getElementById('btn-auth-firebase-google');
  const clerkBtn = document.getElementById('btn-auth-clerk');
  const signupFbBtn = document.getElementById('btn-signup-firebase-google');
  const signupClerkBtn = document.getElementById('btn-signup-clerk');
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

  const activeBtns = [submitBtn, fbBtn, clerkBtn, signupFbBtn, signupClerkBtn].filter(Boolean);
  const origContents = new Map();
  activeBtns.forEach(btn => {
    origContents.set(btn, btn.innerHTML);
    btn.disabled = true;
  });

  if (submitBtn) {
    submitBtn.innerHTML = '<span class="material-symbols-outlined spin" style="font-size:18px;">autorenew</span> Authenticating...';
  }
  if (fbBtn && payload.provider === 'firebase') {
    fbBtn.innerHTML = '<span class="material-symbols-outlined spin" style="font-size:16px;">autorenew</span> Authenticating Firebase ID...';
  }
  if (clerkBtn && payload.provider === 'clerk') {
    clerkBtn.innerHTML = '<span class="material-symbols-outlined spin" style="font-size:16px;">autorenew</span> Authenticating Clerk...';
  }

  try {
    const endpoint = payload.provider === 'firebase' ? '/auth/firebase-login' : '/auth/alternate-login';
    const res = await fetch(endpoint, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify(payload)
    });

    const data = await res.json();

    if (res.ok && data.success) {
      showToast(data.message || 'Signed in successfully!', 'success');
      closeModal('alternate-auth-modal');
      closeModal('login-modal');
      window.location.replace(buildSameOriginAuthUrl(data.redirect_url));
    } else {
      showToast(data.message || 'Alternate authentication failed.', 'warning');
      activeBtns.forEach(btn => {
        btn.disabled = false;
        btn.innerHTML = origContents.get(btn) || 'Try Again';
      });
    }
  } catch (err) {
    console.error('Alternate login error:', err);
    showToast('An error occurred during authentication. Please retry.', 'error');
    activeBtns.forEach(btn => {
      btn.disabled = false;
      btn.innerHTML = origContents.get(btn) || 'Try Again';
    });
  }
};

const FIREBASE_PENDING_ROLE_KEY = 'icw_firebase_pending_role';

function firebaseConfig() {
  return window.ALTERNATE_AUTH_CONFIG?.firebase || {};
}

/** Turn a Firebase SDK error into the console step that fixes it. */
function describeFirebaseAuthError(err) {
  const code = (err && err.code) || '';

  const known = {
    'auth/unauthorized-domain':
      'This domain is not authorised in the Firebase project. Open the app at http://localhost:8004 (localhost is pre-authorised), or add this host under Firebase → Authentication → Settings → Authorized domains.',
    'auth/operation-not-allowed':
      'Google sign-in is turned off for this Firebase project. Enable it under Authentication → Sign-in method → Google.',
    'auth/invalid-api-key':
      'The Firebase API key is missing or invalid. Check FIREBASE_API_KEY in .env.',
    'auth/app-not-authorized':
      'These Firebase keys are not authorised for this domain. Add the domain to the Firebase project.',
    'auth/unauthorized-continue-uri':
      'The return domain is not authorised for this Firebase project.',
    'auth/popup-blocked':
      'The browser blocked the sign-in window. Allow popups for this site and try again.',
    'auth/popup-closed-by-user':
      'The sign-in window was closed before Google finished signing you in.',
    'auth/cancelled-popup-request':
      'Another sign-in window is already open. Close it and try again.',
    'auth/network-request-failed':
      'Could not reach Google. Check the connection and try again.',
    'auth/account-exists-with-different-credential':
      'This email already uses a different sign-in method.',
    'auth/internal-error':
      'Google rejected the sign-in request. If its page mentioned redirect_uri_mismatch, the project is using an OAuth client that does not list https://<your-auth-domain>/__/auth/handler — add it in Google Cloud → Credentials, or clear the custom client in Firebase → Authentication → Google.'
  };

  if (known[code]) return known[code];

  if (code === 'auth/unknown' || code === '') {
    return 'Firebase sign-in failed. If the Google page mentioned redirect_uri_mismatch or access_denied, fix the Firebase project settings — see docs/FIREBASE.md.';
  }

  return (err && err.message) || 'Firebase sign-in failed. Please try again.';
}

/** Load the compat SDK and initialise the app once (deduplicated across concurrent callers). */
let firebaseReadyPromise = null;

async function ensureFirebase() {
  if (!firebaseReadyPromise) {
    firebaseReadyPromise = (async () => {
      if (typeof firebase === 'undefined') {
        await loadScript('https://www.gstatic.com/firebasejs/10.12.0/firebase-app-compat.js');
        await loadScript('https://www.gstatic.com/firebasejs/10.12.0/firebase-auth-compat.js');
      }

      const cfg = firebaseConfig();

      if (!cfg.is_configured) {
        throw new Error('Firebase is not configured on the server.');
      }

      if (!firebase.apps.length) {
        firebase.initializeApp(cfg);
      }

      return firebase;
    })().catch((err) => {
      firebaseReadyPromise = null;
      throw err;
    });
  }

  return firebaseReadyPromise;
}

/** Fetch the SDK while the page is idle so the popup opens inside the click. */
function warmFirebaseSdk() {
  const cfg = firebaseConfig();

  if (!cfg.is_configured || typeof firebase !== 'undefined') return;

  ensureFirebase().catch(() => {
    // The first click retries; nothing to report before the user acts.
  });
}

async function finishFirebaseSignIn(user, role) {
  const idToken = await user.getIdToken();

  await window.submitAlternateAuth({
    provider: 'firebase',
    id_token: idToken,
    uid: user.uid,
    email: user.email,
    name: user.displayName || (user.email || '').split('@')[0],
    photo_url: user.photoURL,
    role: role
  });
}

window.loginWithFirebaseLive = async function (role = 'customer') {
  showToast('Connecting with Google / Firebase...', 'info');

  try {
    await ensureFirebase();

    const provider = new firebase.auth.GoogleAuthProvider();
    provider.setCustomParameters({ prompt: 'select_account' });

    let result;

    try {
      result = await firebase.auth().signInWithPopup(provider);
    } catch (popupError) {
      // A blocked popup is recoverable: remember the role and redirect instead.
      if (popupError && popupError.code === 'auth/popup-blocked') {
        if (typeof window.saveCheckoutDraftBeforeAuthIfActive === 'function') {
          window.saveCheckoutDraftBeforeAuthIfActive();
        }
        sessionStorage.setItem(FIREBASE_PENDING_ROLE_KEY, role);
        showToast('Popup blocked — redirecting to Google...', 'info');
        await firebase.auth().signInWithRedirect(provider);

        return;
      }

      throw popupError;
    }

    await finishFirebaseSignIn(result.user, role);
  } catch (err) {
    console.error('Firebase live login error:', err);
    showToast(describeFirebaseAuthError(err), 'warning');
  }
};

/** Completes a sign-in that came back through signInWithRedirect. */
async function completeFirebaseRedirect() {
  if (!firebaseConfig().is_configured) return;

  try {
    await ensureFirebase();

    const result = await firebase.auth().getRedirectResult();

    if (!result || !result.user) return;

    const role = sessionStorage.getItem(FIREBASE_PENDING_ROLE_KEY) || 'customer';
    sessionStorage.removeItem(FIREBASE_PENDING_ROLE_KEY);

    await finishFirebaseSignIn(result.user, role);
  } catch (err) {
    console.error('Firebase redirect completion failed:', err);
    showToast(describeFirebaseAuthError(err), 'warning');
  }
}

// Warm the SDK when the page is idle: early enough that the first click still
// opens the popup inside the gesture, late enough not to compete with the
// first paint. The redirect return path must also run on every page load.
function bootstrapFirebase() {
  warmFirebaseSdk();
  completeFirebaseRedirect();
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', () => {
    if (typeof requestIdleCallback === 'function') {
      requestIdleCallback(bootstrapFirebase, { timeout: 3000 });
    } else {
      setTimeout(bootstrapFirebase, 1200);
    }
  });
} else if (typeof requestIdleCallback === 'function') {
  requestIdleCallback(bootstrapFirebase, { timeout: 3000 });
} else {
  bootstrapFirebase();
}

window.loginWithClerkLive = async function (role = 'customer') {
  showToast('Connecting with Clerk Auth...', 'info');
  try {
    const clerkConfig = window.ALTERNATE_AUTH_CONFIG?.clerk || {};
    if (typeof Clerk === 'undefined') {
      await loadScript('https://cdn.jsdelivr.net/npm/@clerk/clerk-js@latest/dist/clerk.browser.js');
    }

    const clerk = new window.Clerk(clerkConfig.publishableKey);
    await clerk.load();

    if (clerk.user) {
      await window.submitAlternateAuth({
        provider: 'clerk',
        clerk_user_id: clerk.user.id,
        email: clerk.user.primaryEmailAddress?.emailAddress,
        name: clerk.user.fullName || clerk.user.firstName,
        avatar: clerk.user.imageUrl,
        role: role
      });
    } else {
      clerk.openSignIn();
    }
  } catch (err) {
    console.error('Clerk live login error:', err);
    showToast(err.message || 'Clerk sign-in encountered an error.', 'warning');
  }
};

const pendingScriptLoads = new Map();

function loadScript(src) {
  if (pendingScriptLoads.has(src)) {
    return pendingScriptLoads.get(src);
  }

  const existing = document.querySelector(`script[src="${src}"]`);
  if (existing && existing.dataset.loaded === '1') {
    return Promise.resolve();
  }

  const promise = new Promise((resolve, reject) => {
    const script = existing || document.createElement('script');
    const onLoad = () => {
      script.dataset.loaded = '1';
      resolve();
    };
    const onError = (err) => {
      pendingScriptLoads.delete(src);
      reject(err);
    };

    script.addEventListener('load', onLoad, { once: true });
    script.addEventListener('error', onError, { once: true });

    if (!existing) {
      script.src = src;
      document.head.appendChild(script);
    }
  });

  pendingScriptLoads.set(src, promise);
  return promise;
}

window.performLogout = function () {
  // 1. Preferred Native Form Submission (100% reliable across all browsers & cache engines)
  const logoutForm = document.getElementById('logout-form');
  if (logoutForm) {
    showToast('Signing out...', 'info');
    logoutForm.submit();
    return;
  }

  // 2. Fetch API Fallback
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
  fetch('/logout', {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      'X-CSRF-TOKEN': csrfToken
    }
  }).finally(() => {
    window.location.replace('/?logout=' + Date.now());
  });
};

window.handleAdminOpsClick = function () {
  if (window.CURRENT_USER && window.CURRENT_USER.role === 'admin') {
    switchTab('admin');
  } else if (window.CURRENT_USER) {
    showToast(`Current account is ${window.CURRENT_USER.role.toUpperCase()}. Admin privileges required.`, 'warning');
    openLoginModal('admin');
  } else {
    showToast('Please sign in with your Administrator account.', 'info');
    openLoginModal('admin');
  }
};

/* ======================================================== */
/* ADMIN: COMPACT BOOKING MANAGEMENT & DISPATCH MODULE       */
/* ======================================================== */
window.currentViewingBookingId = null;

// Convert integer amount to Indian Rupees in words
function numberToWordsINR(num) {
  num = Math.round(Number(num) || 0);
  if (num === 0) return 'Rupees Zero Only';

  const a = ['', 'One ', 'Two ', 'Three ', 'Four ', 'Five ', 'Six ', 'Seven ', 'Eight ', 'Nine ', 'Ten ', 'Eleven ', 'Twelve ', 'Thirteen ', 'Fourteen ', 'Fifteen ', 'Sixteen ', 'Seventeen ', 'Eighteen ', 'Nineteen '];
  const b = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

  function inWords(n) {
    if (n < 20) return a[n];
    let digit = n % 10;
    return b[Math.floor(n / 10)] + (digit ? ' ' + a[digit] : ' ');
  }

  let str = '';
  let crore = Math.floor(num / 10000000);
  num %= 10000000;
  let lakh = Math.floor(num / 100000);
  num %= 100000;
  let thousand = Math.floor(num / 1000);
  num %= 1000;
  let hundred = Math.floor(num / 100);
  let rest = num % 100;

  if (crore) str += inWords(crore) + 'Crore ';
  if (lakh) str += inWords(lakh) + 'Lakh ';
  if (thousand) str += inWords(thousand) + 'Thousand ';
  if (hundred) str += inWords(hundred) + 'Hundred ';
  if (rest) str += (str ? 'and ' : '') + inWords(rest);

  return 'Rupees ' + str.trim() + ' Only';
}

// Client-side search & status filtering for compact bookings table
window.setBookingTripTypeFilter = function (tripType, btn) {
  const container = document.getElementById('admin-booking-trip-type-filters');
  if (container) {
    container.querySelectorAll('.admin-trip-type-btn').forEach(b => b.classList.remove('active'));
  }
  if (btn) {
    btn.classList.add('active');
  }
  handleBookingFilterChange();
};

window.handleBookingFilterChange = function () {
  const query = (document.getElementById('admin-booking-search-input')?.value || '').toLowerCase().trim();
  const statusFilter = document.getElementById('admin-booking-filter-status')?.value || 'all';
  const serviceFilter = document.getElementById('admin-booking-filter-service')?.value || 'all';
  const activeTripBtn = document.querySelector('#admin-booking-trip-type-filters .admin-trip-type-btn.active');
  const tripTypeFilter = (activeTripBtn?.dataset.tripType || 'all').toLowerCase();

  const rows = document.querySelectorAll('#admin-bookings-table-tbody tr[data-search]');
  let visibleCount = 0;

  rows.forEach(row => {
    const searchData = row.dataset.search || '';
    const rowStatus = row.dataset.status || '';
    const rowStatusLower = rowStatus.toLowerCase();
    const rowService = row.dataset.service || '';
    const rowTripType = (row.dataset.tripType || 'oneway').toLowerCase();

    const matchQuery = !query || searchData.includes(query);
    const matchStatus = (statusFilter === 'all')
      || (statusFilter === 'active'
        ? !['completed', 'cancelled'].includes(rowStatusLower)
        : rowStatusLower === statusFilter.toLowerCase());
    const matchService = (serviceFilter === 'all') || (rowService.toLowerCase() === serviceFilter.toLowerCase());
    const matchTripType = (tripTypeFilter === 'all') || (rowTripType === tripTypeFilter);

    if (matchQuery && matchStatus && matchService && matchTripType) {
      row.style.display = '';
      if (!row.classList.contains('table-col-filtered-out')) {
        visibleCount++;
      }
    } else {
      row.style.display = 'none';
    }
  });

  const countBadge = document.getElementById('admin-bookings-filter-count');
  if (countBadge) {
    countBadge.textContent = `${visibleCount} Bookings`;
  }

  const emptyRow = document.getElementById('admin-bookings-empty-row');
  if (emptyRow) {
    emptyRow.style.display = visibleCount === 0 ? '' : 'none';
  }

  if (typeof window.renderAdminTablePagination === 'function') {
    window.renderAdminTablePagination('admin-bookings', true);
  }
};

function bookingStatusQueuePriority(status) {
  const s = String(status || '').toLowerCase();
  if (s === 'requested') return 0;
  if (['bidding', 'confirmed', 'driver assigned', 'started'].includes(s)) return 1;
  if (s === 'cancelled') return 2;
  if (s === 'completed') return 3;
  return 4;
}

function bookingStatusRank(status) {
  const s = String(status || '').toLowerCase();
  if (s === 'requested') return 0;
  if (s === 'bidding') return 1;
  if (s === 'confirmed') return 2;
  if (s === 'driver assigned') return 3;
  if (s === 'started') return 4;
  if (s === 'cancelled') return 5;
  if (s === 'completed') return 6;
  return 7;
}

window.handleBookingSortChange = function (sortKey) {
  const tbody = document.getElementById('admin-bookings-table-tbody');
  if (!tbody) return;
  const rows = Array.from(tbody.querySelectorAll('tr[data-id]'));
  if (rows.length === 0) return;

  const key = sortKey || document.getElementById('admin-booking-sort-select')?.value || 'dispatch_default';

  rows.sort((a, b) => {
    const tsA = Number(a.dataset.createdTs || a.dataset.id || 0);
    const tsB = Number(b.dataset.createdTs || b.dataset.id || 0);
    const idA = Number(a.dataset.id || 0);
    const idB = Number(b.dataset.id || 0);
    const amtA = Number(a.dataset.amount || 0);
    const amtB = Number(b.dataset.amount || 0);
    const qA = bookingStatusQueuePriority(a.dataset.status);
    const qB = bookingStatusQueuePriority(b.dataset.status);
    const rA = Number(a.dataset.statusRank ?? bookingStatusRank(a.dataset.status));
    const rB = Number(b.dataset.statusRank ?? bookingStatusRank(b.dataset.status));

    switch (key) {
      case 'date_asc':
        return (tsA - tsB) || (idA - idB);
      case 'date_desc':
        return (tsB - tsA) || (idB - idA);
      case 'amount_asc':
        return (amtA - amtB) || (tsA - tsB) || (idA - idB);
      case 'amount_desc':
        return (amtB - amtA) || (tsA - tsB) || (idA - idB);
      case 'status_asc':
        return (rA - rB) || (tsA - tsB) || (idA - idB);
      case 'status_desc':
        return (rB - rA) || (tsA - tsB) || (idA - idB);
      case 'dispatch_default':
      default:
        return (qA - qB) || (tsA - tsB) || (idA - idB);
    }
  });

  rows.forEach((row, i) => {
    row.dataset.origIndex = String(i);
    tbody.appendChild(row);
  });

  const table = document.getElementById('admin-bookings-table');
  if (table) {
    table.querySelectorAll('thead th.table-th-sortable').forEach(th => {
      th.classList.remove('is-sorted-asc', 'is-sorted-desc');
      delete th.dataset.sortDir;
      const ind = th.querySelector('.table-sort-indicator');
      if (ind) ind.textContent = '⇅';
    });
  }

  if (typeof window.renderAdminTablePagination === 'function') {
    window.renderAdminTablePagination('admin-bookings', true);
  }
};

window.resetAdminBookingsFilters = function () {
  const searchEl = document.getElementById('admin-booking-search-input');
  const statusEl = document.getElementById('admin-booking-filter-status');
  const serviceEl = document.getElementById('admin-booking-filter-service');
  const sortEl = document.getElementById('admin-booking-sort-select');
  if (searchEl) searchEl.value = '';
  if (statusEl) statusEl.value = 'all';
  if (serviceEl) serviceEl.value = 'all';
  if (sortEl) sortEl.value = 'dispatch_default';

  const tripContainer = document.getElementById('admin-booking-trip-type-filters');
  if (tripContainer) {
    tripContainer.querySelectorAll('.admin-trip-type-btn').forEach(b => {
      b.classList.toggle('active', b.dataset.tripType === 'all');
    });
  }

  const table = document.getElementById('admin-bookings-table');
  if (table && typeof window.clearTableToolsForTable === 'function') {
    window.clearTableToolsForTable(table, false);
  }

  window.handleBookingSortChange('dispatch_default');
  window.handleBookingFilterChange();
};

// Extract normalized cab type for a booking
function getBookingCabType(b) {
  if (!b || b.service_type !== 'cab') return '';
  if (b.cab_type) return String(b.cab_type).toUpperCase();
  const unit = Array.isArray(b.selected_units) && b.selected_units[0] ? String(b.selected_units[0]).trim() : '';
  if (unit && unit.toLowerCase() !== 'admin assigned') {
    if (b.driver && unit === b.driver.vehicle_plate && b.driver.fleet_category) {
      return String(b.driver.fleet_category).toUpperCase();
    }
    return unit.toUpperCase();
  }
  if (b.driver && b.driver.fleet_category) {
    return String(b.driver.fleet_category).toUpperCase();
  }
  return '';
}

// Reload / Fetch all bookings from backend API
window.reloadAdminBookings = async function () {
  try {
    const res = await fetch('/api/admin/bookings');
    const data = await res.json();
    if (data.success && Array.isArray(data.bookings)) {
      renderAdminBookingsTable(data.bookings);
      showToast(`Updated ${data.bookings.length} bookings.`, 'info');
    }
  } catch (err) {
    console.error('Failed to reload bookings:', err);
    showToast('Failed to refresh bookings.', 'warning');
  }
};

// Dynamically render bookings table rows
function renderAdminBookingsTable(bookings) {
  const tbody = document.getElementById('admin-bookings-table-tbody');
  if (!tbody) return;

  const countBadge = document.getElementById('admin-badge-bookings-count');
  if (countBadge) countBadge.textContent = bookings.length;
  const filterCount = document.getElementById('admin-bookings-filter-count');
  if (filterCount) filterCount.textContent = `${bookings.length} Bookings`;

  if (bookings.length === 0) {
    tbody.innerHTML = `
      <tr id="admin-bookings-empty-row">
        <td colspan="8" style="text-align:center; padding:35px 20px; color:#94a3b8;">
          <span class="material-symbols-outlined" style="font-size:32px; color:#cbd5e1; display:block; margin-bottom:6px;">inbox</span>
          <span>No customer bookings found. Click "New Booking" to manually log an outstation trip.</span>
        </td>
      </tr>
    `;
    return;
  }

  tbody.innerHTML = bookings.map(b => {
    const createdDate = b.created_at ? new Date(b.created_at).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : 'Recent';
    const createdTs = b.created_at ? Math.floor(new Date(b.created_at).getTime() / 1000) : Number(b.id || 0);
    const statusRank = bookingStatusRank(b.status);
    const statusClass = b.status === 'Confirmed' ? 'badge-success' : (b.status === 'Driver Assigned' ? 'badge-gold' : (b.status === 'Started' ? 'badge-info' : (b.status === 'Completed' ? 'badge-primary' : 'badge-secondary')));
    const driverHtml = b.driver ? `
      <div class="driver-allotted-card">
        <a href="javascript:void(0)" onclick="openAdminDriverProfileModal(${b.driver.id})" class="cell-primary-text" style="color:var(--primary); text-decoration:underline;" title="View driver profile & trips">${b.driver.name}</a>
        <span class="driver-plate-pill">${b.driver.vehicle_plate}</span>
        <button type="button" class="btn-link-action" onclick="openAllotDriverModal(${b.id})" title="Change Driver">Change</button>
      </div>
    ` : `
      <button type="button" class="btn btn-xs btn-outline-gold" onclick="openAllotDriverModal(${b.id})">
        <span class="material-symbols-outlined" style="font-size:13px;">person_add</span>
        <span>Allot Driver</span>
      </button>
    `;

    const cabType = getBookingCabType(b);
    const cabTypeBadge = cabType
      ? `<span class="admin-badge badge-secondary" style="font-size:9.5px; padding:1px 5px;" title="Cab Type">${cabType}</span>`
      : '';
    const outOfRegionBadge = b.is_beyond_region
      ? `<span class="admin-badge badge-warning" style="font-size:9px; padding:1px 5px;" title="Beyond service region — availability not guaranteed">OUT OF REGION</span>`
      : '';
    const dueAmt = Number(b.balance_amount || 0) > 0 ? Number(b.balance_amount) : Number(b.total_amount || 0);
    let payLabel = 'Prepaid (Escrow)';
    if (b.payment_status === 'pending_availability') {
      payLabel = 'Unconfirmed / Out of Region';
    } else if (b.payment_status === 'pending_upi_verification') {
      payLabel = `UPI Pending Admin${b.upi_utr ? ' (UTR: ' + b.upi_utr + ')' : ''}`;
    } else if (b.payment_status === 'awaiting_upi_utr') {
      payLabel = 'Awaiting UPI UTR';
    } else if (b.payment_status === 'driver_collect') {
      payLabel = `Driver Collects ₹${dueAmt.toLocaleString('en-IN')}`;
    } else if (b.payment_status === 'upi_rejected') {
      payLabel = 'UTR Rejected · Driver Collects';
    } else if (b.payment_status === 'pay_on_pickup') {
      payLabel = `Pay Driver ₹${dueAmt.toLocaleString('en-IN')}`;
    } else if (b.payment_status === 'partial_paid') {
      payLabel = `Part Paid (Bal ₹${Number(b.balance_amount || 0).toLocaleString('en-IN')} Driver)`;
    } else if (b.payment_status === 'pending') {
      payLabel = 'Online Payment Pending';
    } else if (b.payment_mode === 'full_upi' || b.payment_gateway === 'upi_manual') {
      payLabel = b.driver_collected_at ? 'Collected by Driver' : `UPI Confirmed${b.upi_utr ? ' (' + b.upi_utr + ')' : ''}`;
    } else if (b.driver_collected_at) {
      payLabel = `Driver Collected ₹${Number(b.driver_collected_amount || 0).toLocaleString('en-IN')}`;
    }
    const warningStatuses = ['pending_availability', 'pending_upi_verification', 'awaiting_upi_utr', 'pending', 'driver_collect', 'pay_on_pickup', 'upi_rejected'];
    const payDotClass = b.status === 'Cancelled'
      ? 'bg-danger'
      : (warningStatuses.includes(b.payment_status) ? 'bg-warning' : 'bg-success');
    const searchStr = `${b.booking_reference} ${b.customer_name} ${b.customer_phone} ${b.route_summary} ${b.pickup_location} ${b.drop_location} ${cabType}`.toLowerCase();

    return `
      <tr id="booking-row-${b.id}" data-id="${b.id}" data-ref="${b.booking_reference}" data-status="${b.status}" data-status-rank="${statusRank}" data-created-ts="${createdTs}" data-amount="${Number(b.total_amount || 0)}" data-service="${b.service_type}" data-trip-type="${(b.trip_type || 'oneway').toLowerCase()}" data-search="${searchStr}">
        <td data-sort-value="${createdTs}">
          <a href="javascript:void(0)" onclick="openViewBookingModal(${b.id})" class="booking-ref-link" title="Click to inspect booking">
            ${b.booking_reference}
          </a>
          <div class="cell-subtext">${createdDate}</div>
        </td>
        <td>
          <a href="javascript:void(0)" onclick="openAdminBookingCustomerProfile(${b.id})" class="cell-primary-text" style="color:#0f172a; text-decoration:underline; text-decoration-color:#cbd5e1;" title="View customer profile & bookings">
            ${b.customer_name}
          </a>
          <div class="cell-subtext">
            <a href="tel:${b.customer_phone}" style="color:#64748b; text-decoration:none;">${b.customer_phone}</a>
          </div>
        </td>
        <td>
          <div style="display:flex; align-items:center; gap:4px; flex-wrap:wrap;">
            <span class="admin-badge ${b.service_type === 'cab' ? 'badge-primary' : 'badge-gold'}" style="font-size:9.5px; padding:1px 5px;">
              ${(b.service_type || 'CAB').toUpperCase()}
            </span>
            ${cabTypeBadge}
            ${outOfRegionBadge}
            <span class="cell-primary-text">${b.route_summary || ''}</span>
          </div>
          <div class="cell-subtext truncate-subtext" title="${b.pickup_location || ''} → ${b.drop_location || ''}">
            ${b.pickup_location || ''} → ${b.drop_location || ''}
          </div>
        </td>
        <td data-sort-value="${Number(b.total_amount || 0)}">
          <div class="cell-primary-text text-tabular" style="font-weight:800; color:#0f172a;">
            ₹${Number(b.total_amount).toLocaleString('en-IN')}
          </div>
          <div class="cell-subtext">
            <span class="status-indicator-dot ${payDotClass}"></span>
            <span>${payLabel}</span>
          </div>
        </td>
        <td id="booking-driver-cell-${b.id}">
          ${driverHtml}
        </td>
        <td>
          <span class="admin-otp-pill">${b.start_otp || '----'}</span>
        </td>
        <td data-sort-value="${statusRank}">
          <span class="admin-badge ${statusClass}" id="booking-status-badge-${b.id}">
            ${b.status}
          </span>
        </td>
        <td style="text-align:right;">
          <div class="admin-actions-compact">
            <button type="button" class="btn-action-icon btn-action-driver" onclick="openAllotDriverModal(${b.id})" title="Allot / Change Chauffeur">
              <span class="material-symbols-outlined">local_taxi</span>
            </button>
            <button type="button" class="btn-action-icon btn-action-view" onclick="openViewBookingModal(${b.id})" title="View Details & Payment Breakdown">
              <span class="material-symbols-outlined">visibility</span>
            </button>
            <button type="button" class="btn-action-icon btn-action-edit" onclick="openEditBookingModal(${b.id})" title="Edit Booking">
              <span class="material-symbols-outlined">edit</span>
            </button>
            <button type="button" class="btn-action-icon btn-action-invoice" onclick="openInvoiceModal(${b.id})" title="Generate Tax Invoice">
              <span class="material-symbols-outlined">receipt</span>
            </button>
            <button type="button" class="btn-action-icon" style="background:#f0f7ff; color:#1d4ed8; border:1px solid #bfdbfe;" onclick="openBiddingForBooking(${b.id})" title="Send to driver bidding (Configure & Preview)">
              <span class="material-symbols-outlined">gavel</span>
            </button>
            ${b.service_type === 'cab' && b.status !== 'Completed' && b.status !== 'Cancelled' ? `
            <button type="button" class="btn-action-icon" style="background:#f0fdf4; color:#15803d; border:1px solid #bbf7d0;" onclick="copyBookingBidInvitation(${b.id}, this)" title="Copy Formatted WhatsApp Bid Invitation">
              <span class="material-symbols-outlined">content_copy</span>
            </button>
            <button type="button" class="btn-action-icon" style="background:#ecfdf5; color:#047857; border:1px solid #6ee7b7;" onclick="shareBookingBidOnWhatsApp(${b.id}, this)" title="Share Bid Invitation on WhatsApp">
              <span class="material-symbols-outlined">share</span>
            </button>` : ''}
          </div>
        </td>
      </tr>
    `;
  }).join('');
  const activeSort = document.getElementById('admin-booking-sort-select')?.value || 'dispatch_default';
  if (activeSort !== 'dispatch_default') {
    window.handleBookingSortChange(activeSort);
  }
  const bookingsTable = document.getElementById('admin-bookings-table');
  if (bookingsTable && typeof window.reapplyTableEnhancements === 'function') {
    window.reapplyTableEnhancements(bookingsTable);
  }
  handleBookingFilterChange();
}

// 1. ALLOT CHAUFFEUR MODAL
window.openAllotDriverModal = async function (bookingId) {
  try {
    const res = await fetch(`/api/admin/bookings/${bookingId}`);
    const data = await res.json();
    if (!data.success || !data.booking) return;

    const b = data.booking;
    document.getElementById('allot-booking-id').value = b.id;
    document.getElementById('allot-info-ref').textContent = b.booking_reference;
    document.getElementById('allot-info-fare').textContent = `₹${Number(b.total_amount).toLocaleString('en-IN')}`;
    document.getElementById('allot-info-customer').textContent = `${b.customer_name} (${b.customer_phone})`;
    const cabType = getBookingCabType(b);
    document.getElementById('allot-info-route').textContent = `${(b.service_type || 'Cab').toUpperCase()}${cabType ? ` (${cabType})` : ''} • ${b.route_summary || ''}`;

    const select = document.getElementById('allot-driver-select');
    if (select) {
      select.value = b.assigned_driver_id || '';
      window.onAllotDriverSelectChange(select);
    }

    const modal = document.getElementById('admin-allot-driver-modal');
    if (modal) modal.classList.add('active');
  } catch (err) {
    console.error('Failed to open allot driver modal:', err);
    showToast('Failed to load booking details.', 'warning');
  }
};

window.onAllotDriverSelectChange = function (selectElem) {
  const preview = document.getElementById('allot-driver-preview');
  if (!preview) return;

  const selectedOpt = selectElem.options[selectElem.selectedIndex];
  if (!selectedOpt || !selectedOpt.value) {
    preview.style.display = 'none';
    return;
  }

  document.getElementById('allot-preview-name').textContent = selectedOpt.text.split('—')[0]?.trim() || '';
  document.getElementById('allot-preview-rating').textContent = `★${selectedOpt.dataset.rating || '4.90'}`;
  document.getElementById('allot-preview-vehicle').textContent = selectedOpt.dataset.vehicle || '';
  document.getElementById('allot-preview-plate').textContent = selectedOpt.dataset.plate || '';
  document.getElementById('allot-preview-phone').textContent = selectedOpt.dataset.phone || '';
  preview.style.display = 'block';
};

window.submitAllotDriver = async function (e) {
  if (e) e.preventDefault();
  const bookingId = document.getElementById('allot-booking-id').value;
  const driverId = document.getElementById('allot-driver-select').value;
  const status = document.getElementById('allot-status-select').value;

  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

  try {
    const res = await fetch(`/api/admin/bookings/${bookingId}/allot-driver`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify({ driver_id: driverId, status: status })
    });

    const data = await res.json();
    if (data.success && data.booking) {
      showToast(data.message || 'Driver allotted successfully!', 'success');
      closeModal('admin-allot-driver-modal');
      reloadAdminBookings();
    } else {
      showToast(data.message || 'Failed to allot driver.', 'warning');
    }
  } catch (err) {
    console.error('Allot driver error:', err);
    showToast('Network error while assigning driver.', 'warning');
  }
};

window.openAllotDriverFromView = function () {
  if (window.currentViewingBookingId) {
    closeModal('admin-view-booking-modal');
    openAllotDriverModal(window.currentViewingBookingId);
  }
};

// 2. VIEW DETAILS & PAYMENT MODAL
window.openViewBookingModal = async function (bookingId) {
  window.currentViewingBookingId = bookingId;
  try {
    const res = await fetch(`/api/admin/bookings/${bookingId}`);
    const data = await res.json();
    if (!data.success || !data.booking) return;

    const b = data.booking;
    document.getElementById('view-booking-ref-badge').textContent = b.booking_reference;
    document.getElementById('view-booking-route').textContent = b.route_summary || `${b.pickup_location} → ${b.drop_location}`;
    document.getElementById('view-booking-service-badge').textContent = (b.service_type || 'CAB').toUpperCase();
    const cabType = getBookingCabType(b);
    const cabTypeBadgeEl = document.getElementById('view-booking-cab-type');
    if (cabTypeBadgeEl) {
      if (cabType) {
        cabTypeBadgeEl.textContent = cabType;
        cabTypeBadgeEl.style.display = 'inline-block';
      } else {
        cabTypeBadgeEl.style.display = 'none';
      }
    }
    document.getElementById('view-booking-trip-type').textContent = (b.trip_type || 'ONE-WAY').toUpperCase();
    document.getElementById('view-booking-status-badge').textContent = (b.status || 'CONFIRMED').toUpperCase();
    document.getElementById('view-booking-otp').textContent = b.start_otp || '----';

    const travelDate = b.departure_time ? new Date(b.departure_time).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : (b.created_at ? new Date(b.created_at).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) : 'Scheduled');
    document.getElementById('view-booking-date').textContent = travelDate;

    // Customer & Who Booked
    document.getElementById('view-booking-customer-name').textContent = b.customer_name;
    document.getElementById('view-booking-customer-phone').textContent = b.customer_phone;
    document.getElementById('view-booking-customer-phone').href = `tel:${b.customer_phone}`;
    document.getElementById('view-booking-customer-email').textContent = b.customer_email || 'Not provided';
    document.getElementById('view-booking-pickup').textContent = b.pickup_location;
    document.getElementById('view-booking-drop').textContent = b.drop_location;

    const bookedByEl = document.getElementById('view-booking-booked-by-meta');
    if (bookedByEl) {
      bookedByEl.textContent = b.customer
        ? `Booked by Account: ${b.customer.name} (#USR-${String(b.customer.id).padStart(4, '0')} · ${String(b.customer.role || 'customer').toUpperCase()})`
        : 'Booked without account link (Guest / Admin entry)';
    }
    const profileLinkEl = document.getElementById('view-booking-profile-link');
    if (profileLinkEl) {
      profileLinkEl.onclick = () => {
        closeModal('admin-view-booking-modal');
        openAdminBookingCustomerProfile(b.id);
      };
    }
    const createdEl = document.getElementById('view-booking-created-at');
    if (createdEl) {
      createdEl.textContent = b.created_at
        ? new Date(b.created_at).toLocaleString('en-IN', { dateStyle: 'medium', timeStyle: 'short' })
        : '—';
    }
    const extraEl = document.getElementById('view-booking-extra-meta');
    if (extraEl) {
      const units = Array.isArray(b.selected_units) && b.selected_units.length ? b.selected_units.join(', ') : '';
      const paxCount = Array.isArray(b.passengers) ? b.passengers.length : 0;
      const parts = [];
      if (units) parts.push(`<strong>Units / Vehicle:</strong> ${escapeHtml(units)}`);
      if (paxCount > 0) parts.push(`<strong>Passengers:</strong> ${paxCount}`);
      extraEl.innerHTML = parts.join(' • ');
    }

    // Chauffeur & Allocation box
    const driverBox = document.getElementById('view-booking-driver-content');
    if (b.driver) {
      driverBox.innerHTML = `
        <div style="font-size:13px; font-weight:700; color:#0f172a;">
          <a href="javascript:void(0)" onclick="closeModal('admin-view-booking-modal'); openAdminDriverProfileModal(${b.driver.id});" style="color:var(--primary); text-decoration:underline;">${escapeHtml(b.driver.name)}</a>
        </div>
        <div style="font-size:12px; color:#15803d; margin-top:2px; font-weight:600;">
          ${escapeHtml(b.driver.vehicle_model)} • <span class="driver-plate-pill">${escapeHtml(b.driver.vehicle_plate)}</span>
        </div>
        <div style="font-size:11.5px; color:#475569; margin-top:2px;">
          Phone: <a href="tel:${escapeHtml(b.driver.phone)}" style="color:inherit; font-weight:600;">${escapeHtml(b.driver.phone)}</a> • ★${b.driver.rating || '4.90'}
        </div>
      `;
    } else {
      driverBox.innerHTML = `
        <div style="color:#d97706; font-size:12px; font-weight:600; padding:4px 0;">
          ⚠️ No chauffeur allotted yet.
        </div>
        <button type="button" class="btn btn-xs btn-outline-gold" style="margin-top:4px;" onclick="openAllotDriverFromView()">
          <span class="material-symbols-outlined" style="font-size:13px;">person_add</span>
          <span>Allot Chauffeur Now</span>
        </button>
      `;
    }

    const allocMetaEl = document.getElementById('view-booking-allocation-meta');
    if (allocMetaEl) {
      const allocLines = [];
      if (b.assigned_bid) {
        allocLines.push(`<div><strong>Allocation:</strong> Won via Driver Bidding (₹${Number(b.assigned_bid.bid_amount || b.driver_payout_amount || 0).toLocaleString('en-IN')})</div>`);
      } else if (b.driver) {
        allocLines.push(`<div><strong>Allocation:</strong> Admin Dispatch Allotment</div>`);
      } else {
        allocLines.push(`<div><strong>Allocation:</strong> Pending Dispatch</div>`);
      }
      if (b.upi_verifier || b.upi_verified_at) {
        const who = b.upi_verifier ? escapeHtml(b.upi_verifier.name) : 'Admin';
        const when = b.upi_verified_at ? new Date(b.upi_verified_at).toLocaleString('en-IN', { dateStyle: 'medium', timeStyle: 'short' }) : '';
        allocLines.push(`<div style="margin-top:2px;"><strong>UPI Verified:</strong> ${who}${when ? ` (${when})` : ''}</div>`);
      }
      if (b.driver_collected_at) {
        const colWhen = new Date(b.driver_collected_at).toLocaleString('en-IN', { dateStyle: 'medium', timeStyle: 'short' });
        allocLines.push(`<div style="margin-top:2px; color:#15803d;"><strong>Driver Collected:</strong> ₹${Number(b.driver_collected_amount || 0).toLocaleString('en-IN')} (${colWhen})</div>`);
      }
      allocMetaEl.innerHTML = allocLines.join('');
    }

    // Financial breakdown
    const distLine = document.getElementById('view-booking-distance-line');
    if (distLine) {
      const bKm = Number(b.booked_distance_km || 0);
      const aKm = Number(b.actual_distance_km || bKm);
      const xKm = Number(b.extra_km || 0);
      if (bKm > 0 || aKm > 0) {
        distLine.style.display = 'flex';
        const distTxt = document.getElementById('view-booking-distance-text');
        if (distTxt) distTxt.textContent = `${bKm} km booked / ${aKm} km run${xKm > 0 ? ` (+${xKm} extra km)` : ''}`;
      } else {
        distLine.style.display = 'none';
      }
    }
    document.getElementById('view-booking-base-fare').textContent = `₹${Number(b.base_fare || 0).toLocaleString('en-IN')}`;
    document.getElementById('view-booking-toll-fare').textContent = `₹${Number(b.toll_fare || 0).toLocaleString('en-IN')}`;
    const viewExtraRow = document.getElementById('view-booking-extra-km-row');
    if (viewExtraRow) {
      if (Number(b.extra_km_fare || 0) > 0) {
        viewExtraRow.style.display = 'flex';
        const lbl = document.getElementById('view-booking-extra-km-label');
        if (lbl) lbl.textContent = `Extra KM Charge (${b.extra_km || 0} km × ₹${b.extra_km_rate || 0}/km):`;
        document.getElementById('view-booking-extra-km-fare').textContent = `₹${Number(b.extra_km_fare).toLocaleString('en-IN')}`;
      } else {
        viewExtraRow.style.display = 'none';
      }
    }
    const viewRouteAddlRow = document.getElementById('view-booking-route-addl-row');
    if (viewRouteAddlRow) {
      if (Number(b.route_additional_fare || 0) > 0) {
        viewRouteAddlRow.style.display = 'flex';
        const lbl = document.getElementById('view-booking-route-addl-label');
        if (lbl && b.fare_breakdown && b.fare_breakdown.route_additional_label) {
          lbl.textContent = `${b.fare_breakdown.route_additional_label}:`;
        }
        document.getElementById('view-booking-route-addl-fare').textContent = `₹${Number(b.route_additional_fare).toLocaleString('en-IN')}`;
      } else {
        viewRouteAddlRow.style.display = 'none';
      }
    }
    const viewPriceFieldsRow = document.getElementById('view-booking-price-fields-row');
    if (viewPriceFieldsRow) {
      if (Number(b.custom_price_fields_fare || 0) > 0) {
        viewPriceFieldsRow.style.display = 'flex';
        document.getElementById('view-booking-price-fields-fare').textContent = `₹${Number(b.custom_price_fields_fare).toLocaleString('en-IN')}`;
      } else {
        viewPriceFieldsRow.style.display = 'none';
      }
    }
    document.getElementById('view-booking-addon-fare').textContent = `₹${Number(b.addon_fare || 0).toLocaleString('en-IN')}`;
    const discRow = document.getElementById('view-booking-discount-row');
    if (Number(b.discount_fare) > 0) {
      discRow.style.display = 'flex';
      document.getElementById('view-booking-discount-fare').textContent = `-₹${Number(b.discount_fare).toLocaleString('en-IN')}`;
    } else {
      discRow.style.display = 'none';
    }
    document.getElementById('view-booking-total-fare').textContent = `₹${Number(b.total_amount || 0).toLocaleString('en-IN')}`;
    const txnDisplay = b.razorpay_payment_id || (b.upi_utr ? `UTR: ${b.upi_utr}` : `TXN-${(b.booking_reference || '').replace('ICW-', 'ESC')}`);
    document.getElementById('view-booking-txnid').textContent = txnDisplay;

    const modeLabels = {
      full_online: b.payment_gateway === 'upi_manual'
        ? 'Full Payment (Manual UPI)'
        : (b.payment_gateway === 'razorpay' ? 'Full Payment (Razorpay Gateway)' : 'Full Payment'),
      part_pay: `Partial Payment (${Number(b.advance_percentage || 20)}% Adv${b.payment_gateway === 'upi_manual' ? ' via Manual UPI' : (b.payment_gateway === 'razorpay' ? ' via Razorpay' : '')} + Balance to Driver)`,
      full_upi: 'Direct UPI (Admin UTR / Driver Collect)',
      cash: 'Pay Cash / UPI to Chauffeur',
    };
    const modeEl = document.getElementById('view-booking-payment-mode');
    if (modeEl) modeEl.textContent = modeLabels[b.payment_mode] || 'Online Escrow (Prepaid)';

    const payBadge = document.getElementById('view-booking-payment-badge');
    if (payBadge) {
      const pStatus = b.payment_status || 'paid';
      const statusBadges = {
        paid: ['UPI / PAYMENT CONFIRMED', 'admin-badge badge-success'],
        partial_paid: ['PART ADVANCE PAID', 'admin-badge badge-info'],
        pending_upi_verification: ['UPI UTR PENDING ADMIN', 'admin-badge badge-warning'],
        awaiting_upi_utr: ['AWAITING UPI UTR', 'admin-badge badge-warning'],
        driver_collect: ['DRIVER TO COLLECT', 'admin-badge badge-gold'],
        pay_on_pickup: ['PAY DRIVER ON COMPLETION', 'admin-badge badge-gold'],
        upi_rejected: ['UTR REJECTED · DRIVER COLLECTS', 'admin-badge badge-danger'],
        pending: ['ONLINE PAYMENT PENDING', 'admin-badge badge-warning'],
        pending_availability: ['UNCONFIRMED / OUT OF REGION', 'admin-badge badge-warning'],
      };
      const [label, cls] = statusBadges[pStatus] || ['ESCROW VERIFIED', 'admin-badge badge-success'];
      payBadge.textContent = label;
      payBadge.className = cls;
    }

    const collEl = document.getElementById('view-booking-collection-by');
    if (collEl) {
      if (b.driver_collected_at) {
        collEl.textContent = `Driver Collected ₹${Number(b.driver_collected_amount || 0).toLocaleString('en-IN')}`;
      } else if (b.payment_collection_by === 'driver') {
        const due = Number(b.balance_amount || 0) > 0 ? Number(b.balance_amount) : Number(b.total_amount || 0);
        collEl.textContent = `Driver collects ₹${due.toLocaleString('en-IN')} on completion`;
      } else {
        collEl.textContent = b.upi_verified_at ? 'Platform (Admin Confirmed UTR)' : 'Platform';
      }
    }

    const noteEl = document.getElementById('view-booking-payment-note');
    if (noteEl) noteEl.textContent = b.payment_notes || '';

    const verifyBox = document.getElementById('view-booking-admin-verify-box');
    if (verifyBox) {
      const needsAdminAction = b.payment_mode === 'full_upi' || ['pending_upi_verification', 'awaiting_upi_utr', 'driver_collect', 'pay_on_pickup', 'pending'].includes(b.payment_status);
      verifyBox.style.display = (needsAdminAction && b.status !== 'Cancelled') ? 'block' : 'none';
      const utrIn = document.getElementById('view-verify-utr-input');
      const notesIn = document.getElementById('view-verify-notes-input');
      if (utrIn) utrIn.value = b.upi_utr || '';
      if (notesIn) notesIn.value = '';
    }

    const attemptsBox = document.getElementById('view-booking-attempts-box');
    const attemptsList = document.getElementById('view-booking-attempts-list');
    if (attemptsBox && attemptsList) {
      const attempts = Array.isArray(b.payment_attempts) ? b.payment_attempts : [];
      if (attempts.length > 0) {
        attemptsBox.style.display = 'block';
        attemptsList.innerHTML = attempts.map(a => {
          const st = String(a.status || 'initiated').toUpperCase();
          const stColor = a.status === 'verified' || a.status === 'collected_by_driver'
            ? '#15803d'
            : (a.status === 'rejected' || a.status === 'failed' ? '#b91c1c' : '#b45309');
          const ch = String(a.payment_channel || 'manual').replace(/_/g, ' ').toUpperCase();
          const refInfo = a.upi_utr ? `UTR: ${escapeHtml(a.upi_utr)}` : (a.gateway_payment_id ? `PayID: ${escapeHtml(a.gateway_payment_id)}` : (a.gateway_order_id ? `Order: ${escapeHtml(a.gateway_order_id)}` : ''));
          const who = a.user ? ` • ${escapeHtml(a.user.name || a.user.email || ('User #' + a.user.id))}` : '';
          const when = a.attempted_at ? new Date(a.attempted_at).toLocaleString('en-IN') : '';
          return `
            <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:8px; padding:6px 8px; background:#ffffff; border:1px solid #e2e8f0; border-radius:6px;">
              <div>
                <div style="font-weight:700; color:#0f172a;">₹${Number(a.amount || 0).toLocaleString('en-IN')} • ${escapeHtml(ch)}</div>
                <div style="font-size:10.5px; color:#64748b;">${refInfo}${who}${when ? ' • ' + escapeHtml(when) : ''}</div>
              </div>
              <span style="font-size:10px; font-weight:800; color:${stColor}; white-space:nowrap;">${escapeHtml(st)}</span>
            </div>
          `;
        }).join('');
      } else {
        attemptsBox.style.display = 'none';
        attemptsList.innerHTML = '';
      }
    }

    const modal = document.getElementById('admin-view-booking-modal');
    if (modal) modal.classList.add('active');
  } catch (err) {
    console.error('Failed to view booking:', err);
    showToast('Failed to load booking details.', 'warning');
  }
};

window.verifyAdminBookingPayment = async function (action) {
  const bookingId = window.currentViewingBookingId;
  if (!bookingId) return;

  const utr = document.getElementById('view-verify-utr-input')?.value?.trim().toUpperCase() || '';
  const notes = document.getElementById('view-verify-notes-input')?.value?.trim() || '';

  if (action === 'confirm_utr' && !utr) {
    showToast('Enter the customer\'s UPI UTR before confirming.', 'warning');
    document.getElementById('view-verify-utr-input')?.focus();
    return;
  }

  try {
    const res = await fetch(`/api/admin/bookings/${bookingId}/verify-payment`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': getAdminCsrfToken(),
      },
      body: JSON.stringify({
        action,
        upi_utr: utr || undefined,
        payment_notes: notes || undefined,
      }),
    });
    const data = await res.json();
    if (res.ok && data.success) {
      showToast(data.message || 'Payment updated!', 'success');
      if (typeof reloadAdminBookings === 'function') reloadAdminBookings();
      window.openViewBookingModal(bookingId);
    } else {
      showToast(data.message || 'Could not update payment verification.', 'danger');
    }
  } catch (err) {
    console.error('verifyAdminBookingPayment', err);
    showToast('Network error while verifying payment.', 'warning');
  }
};

// 3. EDIT BOOKING MODAL
window.openEditBookingModal = async function (bookingId) {
  try {
    const res = await fetch(`/api/admin/bookings/${bookingId}`);
    const data = await res.json();
    if (!data.success || !data.booking) return;

    const b = data.booking;
    document.getElementById('edit-booking-id').value = b.id;
    document.getElementById('edit-booking-ref-badge').textContent = b.booking_reference;

    document.getElementById('edit-customer-name').value = b.customer_name || '';
    document.getElementById('edit-customer-phone').value = b.customer_phone || '';
    document.getElementById('edit-customer-email').value = b.customer_email || '';
    document.getElementById('edit-service-type').value = b.service_type || 'cab';
    const editCabTypeEl = document.getElementById('edit-cab-type');
    if (editCabTypeEl) {
      editCabTypeEl.value = getBookingCabType(b).toLowerCase();
    }
    document.getElementById('edit-trip-type').value = b.trip_type || 'oneway';
    document.getElementById('edit-route-summary').value = b.route_summary || '';
    document.getElementById('edit-pickup-location').value = b.pickup_location || '';
    document.getElementById('edit-drop-location').value = b.drop_location || '';

    if (document.getElementById('edit-booked-km')) document.getElementById('edit-booked-km').value = Number(b.booked_distance_km || 0);
    if (document.getElementById('edit-actual-km')) document.getElementById('edit-actual-km').value = Number(b.actual_distance_km || b.booked_distance_km || 0);
    if (document.getElementById('edit-extra-km-rate')) document.getElementById('edit-extra-km-rate').value = Number(b.extra_km_rate || 0);
    if (document.getElementById('edit-extra-km-fare')) document.getElementById('edit-extra-km-fare').value = Math.round(b.extra_km_fare || 0);
    if (document.getElementById('edit-route-additional-fare')) document.getElementById('edit-route-additional-fare').value = Math.round(b.route_additional_fare || 0);
    if (document.getElementById('edit-custom-price-fields-fare')) document.getElementById('edit-custom-price-fields-fare').value = Math.round(b.custom_price_fields_fare || 0);

    document.getElementById('edit-base-fare').value = Math.round(b.base_fare || 0);
    document.getElementById('edit-toll-fare').value = Math.round(b.toll_fare || 0);
    document.getElementById('edit-addon-fare').value = Math.round(b.addon_fare || 0);
    document.getElementById('edit-discount-fare').value = Math.round(b.discount_fare || 0);
    recalcEditTotalFare();

    const editStatusEl = document.getElementById('edit-status');
    if (editStatusEl) {
      const rawStatus = String(b.status || 'Requested').trim();
      let matchedVal = null;
      for (let i = 0; i < editStatusEl.options.length; i++) {
        const opt = editStatusEl.options[i];
        if (opt.value.toLowerCase() === rawStatus.toLowerCase() ||
          opt.textContent.trim().toLowerCase() === rawStatus.toLowerCase() ||
          opt.value.toLowerCase().replace(/[^a-z]/g, '') === rawStatus.toLowerCase().replace(/[^a-z]/g, '')) {
          matchedVal = opt.value;
          break;
        }
      }
      if (matchedVal) {
        editStatusEl.value = matchedVal;
      } else {
        const opt = new Option(rawStatus, rawStatus, true, true);
        editStatusEl.add(opt);
        editStatusEl.value = rawStatus;
      }
    }
    document.getElementById('edit-start-otp').value = b.start_otp || '';
    document.getElementById('edit-driver-id').value = b.assigned_driver_id || '';

    const modal = document.getElementById('admin-edit-booking-modal');
    if (modal) modal.classList.add('active');
  } catch (err) {
    console.error('Failed to open edit modal:', err);
    showToast('Failed to load booking for editing.', 'warning');
  }
};

window.openEditBookingFromView = function () {
  if (window.currentViewingBookingId) {
    closeModal('admin-view-booking-modal');
    openEditBookingModal(window.currentViewingBookingId);
  }
};

window.recalcEditExtraKm = function () {
  const booked = Number(document.getElementById('edit-booked-km')?.value) || 0;
  const actual = Number(document.getElementById('edit-actual-km')?.value) || 0;
  const rate = Number(document.getElementById('edit-extra-km-rate')?.value) || 0;
  const extraKm = booked > 0 ? Math.max(0, actual - booked) : 0;
  const extraFareEl = document.getElementById('edit-extra-km-fare');
  if (extraFareEl && booked > 0) {
    extraFareEl.value = Math.round(extraKm * rate);
  }
  window.recalcEditTotalFare();
};

window.recalcEditTotalFare = function () {
  const base = Number(document.getElementById('edit-base-fare')?.value) || 0;
  const toll = Number(document.getElementById('edit-toll-fare')?.value) || 0;
  const extraKmFare = Number(document.getElementById('edit-extra-km-fare')?.value) || 0;
  const routeAddlFare = Number(document.getElementById('edit-route-additional-fare')?.value) || 0;
  const priceFieldsFare = Number(document.getElementById('edit-custom-price-fields-fare')?.value) || 0;
  const addon = Number(document.getElementById('edit-addon-fare')?.value) || 0;
  const discount = Number(document.getElementById('edit-discount-fare')?.value) || 0;
  const total = Math.max(0, Math.round(base + toll + extraKmFare + routeAddlFare + priceFieldsFare + addon - discount));

  const totalElem = document.getElementById('edit-computed-total');
  if (totalElem) totalElem.textContent = `₹${total.toLocaleString('en-IN')}`;
};

window.submitEditBooking = async function (e) {
  if (e) e.preventDefault();
  const id = document.getElementById('edit-booking-id').value;
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

  const payload = {
    customer_name: document.getElementById('edit-customer-name').value.trim(),
    customer_phone: document.getElementById('edit-customer-phone').value.trim(),
    customer_email: document.getElementById('edit-customer-email').value.trim() || null,
    service_type: document.getElementById('edit-service-type').value,
    cab_type: document.getElementById('edit-cab-type')?.value || null,
    trip_type: document.getElementById('edit-trip-type').value,
    route_summary: document.getElementById('edit-route-summary').value.trim(),
    pickup_location: document.getElementById('edit-pickup-location').value.trim(),
    drop_location: document.getElementById('edit-drop-location').value.trim(),
    booked_distance_km: Number(document.getElementById('edit-booked-km')?.value) || 0,
    actual_distance_km: Number(document.getElementById('edit-actual-km')?.value) || 0,
    extra_km_rate: Number(document.getElementById('edit-extra-km-rate')?.value) || 0,
    extra_km_fare: Number(document.getElementById('edit-extra-km-fare')?.value) || 0,
    route_additional_fare: Number(document.getElementById('edit-route-additional-fare')?.value) || 0,
    custom_price_fields_fare: Number(document.getElementById('edit-custom-price-fields-fare')?.value) || 0,
    base_fare: Number(document.getElementById('edit-base-fare').value) || 0,
    toll_fare: Number(document.getElementById('edit-toll-fare').value) || 0,
    addon_fare: Number(document.getElementById('edit-addon-fare').value) || 0,
    discount_fare: Number(document.getElementById('edit-discount-fare').value) || 0,
    status: document.getElementById('edit-status').value,
    start_otp: document.getElementById('edit-start-otp').value.trim(),
    assigned_driver_id: document.getElementById('edit-driver-id').value || null
  };

  try {
    const res = await fetch(`/api/admin/bookings/${id}`, {
      method: 'PUT',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify(payload)
    });

    const data = await res.json();
    if (data.success) {
      showToast('Booking updated successfully!', 'success');
      closeModal('admin-edit-booking-modal');
      reloadAdminBookings();
    } else {
      showToast(data.message || 'Failed to update booking.', 'warning');
    }
  } catch (err) {
    console.error('Failed to submit booking update:', err);
    showToast('Network error while saving changes.', 'warning');
  }
};

// 4. ADD MANUAL BOOKING MODAL
window.openAddBookingModal = function () {
  const form = document.getElementById('admin-add-booking-form');
  if (form) form.reset();
  autoSuggestAddFares();
  recalcAddTotalFare();
  const modal = document.getElementById('admin-add-booking-modal');
  if (modal) modal.classList.add('active');
};

window.autoSuggestAddFares = function () {
  const from = document.getElementById('add-from-city')?.value || 'Pune';
  const to = document.getElementById('add-to-city')?.value || 'Goa';

  let base = 6500;
  let toll = 480;

  if ((from === 'Pune' && to === 'Mumbai') || (from === 'Mumbai' && to === 'Pune')) {
    base = 2800;
    toll = 320;
  } else if ((from === 'Mumbai' && to === 'Goa') || (from === 'Goa' && to === 'Mumbai')) {
    base = 8500;
    toll = 650;
  } else if (to === 'Shirdi' || from === 'Shirdi') {
    base = 3800;
    toll = 280;
  } else if (to === 'Nashik' || from === 'Nashik') {
    base = 3400;
    toll = 240;
  }

  const baseInput = document.getElementById('add-base-fare');
  const tollInput = document.getElementById('add-toll-fare');
  if (baseInput) baseInput.value = base;
  if (tollInput) tollInput.value = toll;

  const cabTypeSelect = document.getElementById('add-cab-type');
  if (cabTypeSelect) {
    const tripType = document.getElementById('add-trip-type')?.value || 'oneway';
    const preferred = resolvePreferredCarTypeForBooking({
      tripType,
      fromCity: from,
      toCity: to,
      allowUnknown: true
    });
    if (preferred && [...cabTypeSelect.options].some(o => o.value === preferred)) {
      cabTypeSelect.value = preferred;
    } else if (!preferred) {
      cabTypeSelect.value = '';
    }
  }

  recalcAddTotalFare();
};

window.recalcAddTotalFare = function () {
  const base = Number(document.getElementById('add-base-fare')?.value) || 0;
  const toll = Number(document.getElementById('add-toll-fare')?.value) || 0;
  const addon = Number(document.getElementById('add-addon-fare')?.value) || 0;
  const discount = Number(document.getElementById('add-discount-fare')?.value) || 0;
  const total = Math.max(0, Math.round(base + toll + addon - discount));

  const totalElem = document.getElementById('add-computed-total');
  if (totalElem) totalElem.textContent = `₹${total.toLocaleString('en-IN')}`;
};

window.submitAddBooking = async function (e) {
  if (e) e.preventDefault();
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

  const payload = {
    customer_name: document.getElementById('add-customer-name').value.trim(),
    customer_phone: document.getElementById('add-customer-phone').value.trim(),
    customer_email: document.getElementById('add-customer-email').value.trim() || null,
    service_type: document.getElementById('add-service-type').value,
    cab_type: document.getElementById('add-cab-type')?.value || null,
    trip_type: document.getElementById('add-trip-type').value,
    from_city: document.getElementById('add-from-city').value,
    to_city: document.getElementById('add-to-city').value,
    pickup_location: document.getElementById('add-pickup-location').value.trim(),
    drop_location: document.getElementById('add-drop-location').value.trim(),
    base_fare: Number(document.getElementById('add-base-fare').value) || 0,
    toll_fare: Number(document.getElementById('add-toll-fare').value) || 0,
    addon_fare: Number(document.getElementById('add-addon-fare').value) || 0,
    discount_fare: Number(document.getElementById('add-discount-fare').value) || 0,
    assigned_driver_id: document.getElementById('add-driver-id').value || null
  };

  try {
    const res = await fetch('/api/admin/bookings', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify(payload)
    });

    const data = await res.json();
    if (data.success && data.booking) {
      showToast(`Booking ${data.booking.booking_reference} created!`, 'success');
      closeModal('admin-add-booking-modal');
      reloadAdminBookings();
    } else {
      showToast(data.message || 'Failed to create booking.', 'warning');
    }
  } catch (err) {
    console.error('Create booking error:', err);
    showToast('Network error while creating booking.', 'warning');
  }
};

// 5. PROFESSIONAL GST TAX INVOICE
function applyInvoiceTemplateToDom(inv) {
  const tpl = inv.template || {};
  const comp = inv.company || {};
  const paper = document.getElementById('invoice-printable-area');
  if (paper) {
    paper.setAttribute('data-invoice-style', tpl.style || window.PLATFORM_SETTINGS?.invoice_template_style || 'classic_gst');
    paper.style.setProperty('--inv-accent', tpl.accent_color || window.PLATFORM_SETTINGS?.invoice_accent_color || '#d49b4c');
  }

  const setTxt = (id, val) => {
    const el = document.getElementById(id);
    if (el && val !== undefined && val !== null) el.textContent = val;
  };

  setTxt('inv-brand-name', comp.brand_name || tpl.brand_name || 'INTERCITY WHEELS');
  setTxt('inv-company-legal', comp.name || 'IntercityWheels Mobility Services Pvt. Ltd.');
  setTxt('inv-company-address', comp.address ? `Regd. Office: ${comp.address}` : '');
  setTxt('inv-gstin', comp.gstin || '—');
  setTxt('inv-sac-code', comp.hsn_sac || '—');
  setTxt('inv-support-phone', comp.support_phone || '—');
  setTxt('inv-support-email', comp.support_email || '—');
  setTxt('inv-badge-title', tpl.title || 'TAX INVOICE');
  setTxt('inv-place-of-supply', tpl.place_of_supply || comp.place_of_supply || 'Maharashtra (27)');
  setTxt('inv-cgst-label', `CGST (${tpl.cgst_pct ?? 2.5}%):`);
  setTxt('inv-sgst-label', `SGST (${tpl.sgst_pct ?? 2.5}%):`);
  setTxt('inv-signatory-name', tpl.signatory_name || comp.name || 'IntercityWheels Mobility Services');
  setTxt('inv-signatory-label', tpl.signatory_label || 'Authorized Signatory');

  const stampBox = document.getElementById('inv-paid-stamp-box');
  if (stampBox) stampBox.style.display = (tpl.show_stamp === false) ? 'none' : 'inline-flex';
  const otpLine = document.getElementById('inv-otp-line');
  if (otpLine) otpLine.style.display = (tpl.show_otp === false) ? 'none' : '';

  const termsList = document.getElementById('inv-terms-list');
  if (termsList && Array.isArray(tpl.terms)) {
    termsList.innerHTML = tpl.terms.map(t => {
      const div = document.createElement('div');
      div.textContent = t;
      return div.outerHTML;
    }).join('');
  }
}

window.openInvoiceModal = async function (bookingId) {
  window.currentViewingBookingId = bookingId;
  try {
    const res = await fetch(`/api/admin/bookings/${bookingId}/invoice`);
    const data = await res.json();
    if (!data.success || !data.invoice) return;

    const inv = data.invoice;
    applyInvoiceTemplateToDom(inv);
    document.getElementById('inv-doc-number').textContent = inv.invoice_number;
    document.getElementById('inv-doc-date').textContent = inv.invoice_date;
    document.getElementById('inv-booking-ref').textContent = data.booking.booking_reference;

    // Customer
    document.getElementById('inv-customer-name').textContent = inv.customer.name;
    document.getElementById('inv-customer-phone').textContent = inv.customer.phone;
    document.getElementById('inv-customer-email').textContent = inv.customer.email;
    document.getElementById('inv-pickup-address').textContent = inv.customer.pickup_location;
    document.getElementById('inv-drop-address').textContent = inv.customer.drop_location;

    // Trip & Driver
    document.getElementById('inv-service-type').textContent = `${inv.customer.service_type} (${inv.customer.trip_type})`;
    document.getElementById('inv-route').textContent = inv.customer.route;
    document.getElementById('inv-travel-date').textContent = inv.customer.travel_date;

    if (inv.driver) {
      document.getElementById('inv-driver-name').textContent = `${inv.driver.name} (Ph: ${inv.driver.phone})`;
      document.getElementById('inv-vehicle-details').textContent = `${inv.driver.vehicle_model} (${inv.driver.vehicle_plate})`;
    } else {
      document.getElementById('inv-driver-name').textContent = 'Chauffeur Dispatched On Demand';
      document.getElementById('inv-vehicle-details').textContent = 'Commercial Transport Vehicle';
    }

    // Charges Table
    document.getElementById('inv-row-base').textContent = `₹${Number(inv.charges.base_fare).toFixed(2)}`;
    document.getElementById('inv-row-toll').textContent = `₹${Number(inv.charges.toll_fare).toFixed(2)}`;

    const invExtraKmRow = document.getElementById('inv-extra-km-row');
    if (invExtraKmRow) {
      if (Number(inv.charges.extra_km_fare || 0) > 0) {
        invExtraKmRow.style.display = '';
        const metaEl = document.getElementById('inv-extra-km-meta');
        if (metaEl) metaEl.textContent = `${inv.charges.extra_km || 0} extra km × ₹${inv.charges.extra_km_rate || 0}/km (Actual: ${inv.charges.actual_distance_km || 0} km vs Booked: ${inv.charges.booked_distance_km || 0} km)`;
        document.getElementById('inv-row-extra-km').textContent = `₹${Number(inv.charges.extra_km_fare).toFixed(2)}`;
      } else {
        invExtraKmRow.style.display = 'none';
      }
    }

    const invRouteAddlRow = document.getElementById('inv-route-addl-row');
    if (invRouteAddlRow) {
      if (Number(inv.charges.route_additional_fare || 0) > 0) {
        invRouteAddlRow.style.display = '';
        const tEl = document.getElementById('inv-route-addl-title');
        if (tEl && inv.charges.fare_breakdown && inv.charges.fare_breakdown.route_additional_label) {
          tEl.textContent = inv.charges.fare_breakdown.route_additional_label;
        }
        document.getElementById('inv-row-route-addl').textContent = `₹${Number(inv.charges.route_additional_fare).toFixed(2)}`;
      } else {
        invRouteAddlRow.style.display = 'none';
      }
    }

    const invPriceFieldsRow = document.getElementById('inv-price-fields-row');
    if (invPriceFieldsRow) {
      if (Number(inv.charges.custom_price_fields_fare || 0) > 0) {
        invPriceFieldsRow.style.display = '';
        document.getElementById('inv-row-price-fields').textContent = `₹${Number(inv.charges.custom_price_fields_fare).toFixed(2)}`;
      } else {
        invPriceFieldsRow.style.display = 'none';
      }
    }

    const addonRow = document.getElementById('inv-addon-row');
    if (Number(inv.charges.addon_fare) > 0) {
      addonRow.style.display = '';
      document.getElementById('inv-row-addon').textContent = `₹${Number(inv.charges.addon_fare).toFixed(2)}`;
    } else {
      addonRow.style.display = 'none';
    }

    const discountRow = document.getElementById('inv-discount-row');
    if (Number(inv.charges.discount_fare) > 0) {
      discountRow.style.display = '';
      document.getElementById('inv-row-discount').textContent = `-₹${Number(inv.charges.discount_fare).toFixed(2)}`;
    } else {
      discountRow.style.display = 'none';
    }

    // Tax Totals
    document.getElementById('inv-subtotal').textContent = `₹${Number(inv.charges.taxable_amount).toFixed(2)}`;
    document.getElementById('inv-cgst').textContent = `₹${Number(inv.charges.cgst).toFixed(2)}`;
    document.getElementById('inv-sgst').textContent = `₹${Number(inv.charges.sgst).toFixed(2)}`;
    document.getElementById('inv-grand-total').textContent = `₹${Number(inv.charges.total_amount).toLocaleString('en-IN')}.00`;
    document.getElementById('inv-amount-in-words').textContent = `(${numberToWordsINR(inv.charges.total_amount)})`;

    // Payment details
    document.getElementById('inv-paid-stamp-text').textContent = inv.payment.status || 'PAID IN FULL';
    document.getElementById('inv-payment-mode-text').textContent = inv.payment.method || 'Online Escrow (Prepaid)';
    document.getElementById('inv-txn-ref').textContent = inv.payment.transaction_ref;
    document.getElementById('inv-start-otp').textContent = inv.payment.start_otp || '----';

    const modal = document.getElementById('admin-invoice-modal');
    if (modal) modal.classList.add('active');
  } catch (err) {
    console.error('Invoice load error:', err);
    showToast('Failed to generate tax invoice.', 'warning');
  }
};

window.openInvoiceFromView = function () {
  if (window.currentViewingBookingId) {
    closeModal('admin-view-booking-modal');
    openInvoiceModal(window.currentViewingBookingId);
  }
};

window.printAdminInvoice = function () {
  window.print();
};

/* ======================================================== */
/* DRIVER / CHAUFFEUR TRIP VERIFICATION & WALLET LOGIC       */
/* ======================================================== */
function runDriverTripTransition(updateDomFn, direction) {
  if (typeof document === 'undefined' || !document.startViewTransition) {
    updateDomFn();
    return;
  }
  try {
    document.startViewTransition({
      update: updateDomFn,
      types: [direction === 'backward' ? 'backward' : 'forward'],
    });
  } catch (_) {
    updateDomFn();
  }
}

const getDriverLiveAnnouncer = (() => {
  let region = null;
  let timer = null;
  return (text) => {
    if (typeof document === 'undefined') return;
    if (!region) {
      region = document.createElement('div');
      region.setAttribute('aria-live', 'polite');
      region.className = 'visually-hidden';
      region.style.cssText = 'position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap;';
      document.body.append(region);
    }
    clearTimeout(timer);
    region.textContent = '';
    if (!text) return;
    timer = setTimeout(() => {
      region.textContent = text;
    }, 350);
  };
})();

function syncDriverOtpErrorState(inputEl, errorMessage = '', announce = false) {
  if (!inputEl) return;
  const errorId = inputEl.dataset?.error;
  const errEl = errorId ? document.getElementById(errorId) : null;
  const hasError = Boolean(errorMessage);
  const existingIds = (inputEl.getAttribute('aria-describedby') || '')
    .split(/\s+/)
    .filter((id) => id && id !== errorId);

  if (hasError) {
    inputEl.setAttribute('aria-invalid', 'true');
    inputEl.classList.add('user-invalid-fallback');
    if (errorId) existingIds.push(errorId);
    if (errEl) {
      errEl.textContent = errorMessage;
      errEl.classList.add('is-visible');
    }
    if (announce) getDriverLiveAnnouncer(`Ride Start OTP: ${errorMessage}`);
  } else {
    inputEl.setAttribute('aria-invalid', 'false');
    inputEl.classList.remove('user-invalid-fallback');
    if (errEl) errEl.classList.remove('is-visible');
    if (announce) getDriverLiveAnnouncer('');
  }

  if (existingIds.length) {
    inputEl.setAttribute('aria-describedby', existingIds.join(' '));
  } else {
    inputEl.removeAttribute('aria-describedby');
  }
}

window.handleDriverOtpInput = function (inputEl) {
  if (!inputEl) return;
  const digitsOnly = String(inputEl.value || '').replace(/\D+/g, '').slice(0, 4);
  if (inputEl.value !== digitsOnly) inputEl.value = digitsOnly;
  syncDriverOtpErrorState(inputEl, '', false);
};

window.openActiveDispatchTripInvoice = function () {
  const dt = window._activeDispatchTrip;
  if (dt && dt.id && typeof window.openInvoiceModal === 'function') {
    window.openInvoiceModal(dt.id);
  }
};

window.openDriverTripScreen = function (dt) {
  if (!dt) return;
  const queueEl = document.getElementById('driver-trips-queue-screen');
  const screenEl = document.getElementById('driver-trip-dispatch-screen');
  if (!queueEl || !screenEl) {
    if (typeof openDriverTripDetails === 'function') openDriverTripDetails(dt);
    return;
  }

  const wasQueueVisible = !queueEl.hidden && queueEl.style.display !== 'none';
  window._activeDispatchTrip = dt;
  const due = typeof computeDriverCollectDue === 'function' ? computeDriverCollectDue(dt) : 0;
  const totalFare = Number(dt.total_amount || 0);
  const collected = dt.driver_collected_at ? Number(dt.driver_collected_amount || 0) : 0;
  const platformPaid = dt.payment_status === 'paid'
    ? (collected > 0 ? Math.max(0, totalFare - collected) : totalFare)
    : (dt.payment_status === 'partial_paid' ? Number(dt.advance_amount || 0) : 0);
  const payout = dt.driver_payout_amount != null
    ? Number(dt.driver_payout_amount)
    : (dt.assigned_bid?.bid_amount != null ? Number(dt.assigned_bid.bid_amount) : Math.round(totalFare * 0.9));

  const setTxt = (id, val) => {
    const el = document.getElementById(id);
    if (el) el.textContent = val;
  };

  setTxt('dispatch-trip-ref', dt.booking_reference || '—');
  setTxt('dispatch-trip-route', dt.route_summary || '—');
  setTxt('dispatch-trip-payout', `₹${payout.toLocaleString('en-IN')}`);

  const whenStr = dt.departure_time
    ? new Date(dt.departure_time).toLocaleString('en-IN', { dateStyle: 'medium', timeStyle: 'short' })
    : (dt.trip_date ? `${dt.trip_date}${dt.trip_time ? ' · ' + dt.trip_time : ''}` : 'Scheduled Departure');
  setTxt('dispatch-trip-when', whenStr);
  setTxt('dispatch-trip-pickup', dt.pickup_location || '—');
  setTxt('dispatch-trip-drop', dt.drop_location || '—');
  setTxt('dispatch-trip-customer-name', dt.customer_name || 'Passenger');
  setTxt('dispatch-trip-customer-phone', dt.customer_phone || '—');
  setTxt('dispatch-fare-total', `₹${totalFare.toLocaleString('en-IN')}`);
  setTxt('dispatch-fare-online', `₹${platformPaid.toLocaleString('en-IN')}`);
  setTxt('dispatch-fare-due', dt.driver_collected_at ? '₹0 (Paid)' : `₹${Math.round(due).toLocaleString('en-IN')}`);

  const pickupMapBtn = document.getElementById('dispatch-map-pickup-btn');
  if (pickupMapBtn) {
    const pickupDest = dt.pickup_location || dt.route_summary || '';
    pickupMapBtn.href = pickupDest ? `https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(pickupDest)}` : '#';
    pickupMapBtn.style.display = pickupDest ? 'inline-flex' : 'none';
  }
  const routeMapBtn = document.getElementById('dispatch-map-route-btn');
  if (routeMapBtn) {
    if (dt.pickup_location && dt.drop_location) {
      routeMapBtn.href = `https://www.google.com/maps/dir/?api=1&origin=${encodeURIComponent(dt.pickup_location)}&destination=${encodeURIComponent(dt.drop_location)}`;
      routeMapBtn.style.display = 'inline-flex';
    } else {
      routeMapBtn.style.display = 'none';
    }
  }

  const callBtn = document.getElementById('dispatch-call-customer-btn');
  if (callBtn) {
    const tel = String(dt.customer_phone || '').replace(/[^0-9+]/g, '') || String(dt.customer_phone || '');
    callBtn.href = tel ? `tel:${tel}` : '#';
    callBtn.style.display = dt.customer_phone ? 'inline-flex' : 'none';
  }

  const colSummary = dt.driver_collected_at
    ? `Collected ₹${Math.round(collected).toLocaleString('en-IN')} from passenger on completion.`
    : (due > 0
      ? `Collection Duty: Collect ₹${Math.round(due).toLocaleString('en-IN')} from passenger on trip completion.`
      : 'Prepaid by passenger (Collect ₹0 on completion).');
  setTxt('dispatch-trip-collection-summary', colSummary);

  const badge = document.getElementById('dispatch-trip-status-badge');
  if (badge) {
    const st = dt.status || 'Driver Assigned';
    badge.textContent = st;
    badge.className = 'admin-badge ' + (st === 'Confirmed' ? 'badge-success' : (st === 'Started' ? 'badge-info' : (st === 'Completed' ? 'badge-primary' : 'badge-gold')));
  }

  // Update 3-step indicator via semantic classes
  const s1 = document.getElementById('dispatch-step-1');
  const s2 = document.getElementById('dispatch-step-2');
  const s3 = document.getElementById('dispatch-step-3');
  const isStarted = dt.status === 'Started';
  const isCompleted = dt.status === 'Completed';
  const setStepState = (el, stateName) => {
    if (!el) return;
    el.classList.remove('is-active', 'is-done', 'is-todo');
    el.classList.add(stateName === 'active' ? 'is-active' : (stateName === 'done' ? 'is-done' : 'is-todo'));
  };
  setStepState(s1, isStarted || isCompleted ? 'done' : 'active');
  setStepState(s2, isCompleted ? 'done' : (isStarted ? 'done' : 'active'));
  setStepState(s3, isCompleted ? 'done' : (isStarted ? 'active' : 'todo'));

  const otpCard = document.getElementById('dispatch-otp-card');
  const activeCard = document.getElementById('dispatch-active-card');
  const completedCard = document.getElementById('dispatch-completed-card');
  if (otpCard) otpCard.style.display = (!isStarted && !isCompleted) ? 'block' : 'none';
  if (activeCard) activeCard.style.display = isStarted ? 'block' : 'none';
  if (completedCard) completedCard.style.display = isCompleted ? 'block' : 'none';

  const otpInput = document.getElementById('driver-dispatch-otp-input');
  if (otpInput) {
    otpInput.value = '';
    syncDriverOtpErrorState(otpInput, '', false);
  }
  const otpSubmit = document.getElementById('driver-dispatch-otp-submit');
  if (otpSubmit) otpSubmit.disabled = false;

  if (isStarted) {
    window._dispatchBaseDue = due;
    const actualKmInput = document.getElementById('dispatch-actual-km-input');
    const actualKmBox = document.getElementById('dispatch-actual-km-box');
    if (actualKmInput && actualKmBox) {
      const bookedKm = Number(dt.booked_distance_km || (dt.fare_breakdown && dt.fare_breakdown.booked_distance_km) || 0);
      const curActual = Number(dt.actual_distance_km || bookedKm || 0);
      actualKmBox.style.display = bookedKm > 0 ? 'block' : 'none';
      actualKmInput.value = curActual > 0 ? String(curActual) : '';
      window.updateDispatchActualKmPreview();
    } else {
      setTxt('dispatch-active-collect-note', due > 0
        ? `Collect ₹${due.toLocaleString('en-IN')} from ${dt.customer_name || 'passenger'} before marking this trip completed.`
        : 'This ride is prepaid. Tap below once drop-off is complete to credit your wallet.');
    }
    const compBtn = document.getElementById('dispatch-complete-trip-btn');
    const compLbl = document.getElementById('dispatch-complete-trip-label');
    if (compLbl) compLbl.textContent = due > 0 ? `Collect ₹${due.toLocaleString('en-IN')} & Complete Trip` : 'Complete Trip & Settle';
    if (compBtn) {
      compBtn.disabled = false;
      compBtn.onclick = () => {
        const enteredKm = document.getElementById('dispatch-actual-km-input')?.value;
        const actKmParam = (enteredKm !== undefined && enteredKm !== '' && Number(enteredKm) >= 0) ? parseInt(enteredKm, 10) : null;
        completeDriverTrip(dt.id, window._dispatchEffectiveDue ?? due, dt.payment_status || '', actKmParam);
      };
    }
  }

  const swapDom = () => {
    queueEl.style.display = 'none';
    queueEl.hidden = true;
    screenEl.style.display = 'block';
    screenEl.hidden = false;
  };

  if (wasQueueVisible) {
    runDriverTripTransition(swapDom, 'forward');
    if (typeof window !== 'undefined' && window.innerWidth < 768) {
      window.scrollTo({ top: 0, behavior: 'smooth' });
    }
  } else {
    swapDom();
  }

  if (!isStarted && !isCompleted && otpInput) {
    window.setTimeout(() => otpInput.focus({ preventScroll: true }), 80);
  }
};

window.closeDriverTripScreen = function () {
  const queueEl = document.getElementById('driver-trips-queue-screen');
  const screenEl = document.getElementById('driver-trip-dispatch-screen');
  const swapDom = () => {
    if (screenEl) {
      screenEl.style.display = 'none';
      screenEl.hidden = true;
    }
    if (queueEl) {
      queueEl.style.display = 'block';
      queueEl.hidden = false;
    }
  };
  runDriverTripTransition(swapDom, 'backward');
  window._activeDispatchTrip = null;
};

window.submitDispatchStartOtp = function (e) {
  if (e && e.preventDefault) e.preventDefault();
  const dt = window._activeDispatchTrip;
  if (!dt || !dt.id) return;
  const otpInput = document.getElementById('driver-dispatch-otp-input');
  const otpVal = otpInput ? otpInput.value.trim() : '';
  if (!/^\d{4}$/.test(otpVal)) {
    const errText = 'Enter the 4-digit numeric Ride Start OTP from the passenger.';
    syncDriverOtpErrorState(otpInput, errText, true);
    showToast(errText, 'warning');
    if (otpInput) otpInput.focus();
    return;
  }
  syncDriverOtpErrorState(otpInput, '', false);
  window.verifyDriverStartOtp(dt.id, otpVal);
};

window.verifyDriverStartOtp = async function (bookingId, overrideOtp = null) {
  const inlineInput = document.getElementById(`driver-otp-input-${bookingId}`);
  const dispatchInput = document.getElementById('driver-dispatch-otp-input');
  const submitBtn = document.getElementById('driver-dispatch-otp-submit');
  const otp = overrideOtp !== null
    ? String(overrideOtp).trim()
    : (inlineInput ? inlineInput.value.trim() : (dispatchInput ? dispatchInput.value.trim() : ''));

  if (!otp || !/^\d{4}$/.test(otp)) {
    const msg = 'Please enter the 4-digit ride start OTP provided by the passenger.';
    if (dispatchInput) syncDriverOtpErrorState(dispatchInput, msg, true);
    showToast(msg, 'warning');
    if (inlineInput) inlineInput.focus();
    else if (dispatchInput) dispatchInput.focus();
    return;
  }

  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
  if (submitBtn) submitBtn.disabled = true;

  try {
    const res = await fetch(`/api/driver/trips/${bookingId}/verify-otp`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify({ otp })
    });

    const data = await res.json();
    if (res.ok && data.success) {
      if (dispatchInput) syncDriverOtpErrorState(dispatchInput, '', false);
      showToast(data.message || 'OTP verified! Trip has commenced.', 'success');
      const badge = document.getElementById(`driver-trip-status-badge-${bookingId}`);
      if (badge) {
        badge.className = 'admin-badge badge-info';
        badge.textContent = 'Started';
      }
      if (data.booking && window._activeDispatchTrip && Number(window._activeDispatchTrip.id) === Number(bookingId)) {
        window.openDriverTripScreen(data.booking);
      }
      if (typeof window.refreshDriverTripsList === 'function') {
        window.refreshDriverTripsList();
      }
    } else {
      const msg = data.message || 'Invalid OTP. Please check with the passenger.';
      showToast(msg, 'warning');
      if (dispatchInput && window._activeDispatchTrip && Number(window._activeDispatchTrip.id) === Number(bookingId)) {
        syncDriverOtpErrorState(dispatchInput, msg, true);
        dispatchInput.focus();
      }
    }
  } catch (err) {
    console.error('Verify OTP error:', err);
    showToast('Network error while verifying OTP.', 'warning');
  } finally {
    if (submitBtn) submitBtn.disabled = false;
  }
};

window.updateDispatchActualKmPreview = function () {
  const dt = window._activeDispatchTrip;
  if (!dt) return;
  const bookedKm = Number(dt.booked_distance_km || (dt.fare_breakdown && dt.fare_breakdown.booked_distance_km) || 0);
  const extraRate = Number(dt.extra_km_rate || (dt.fare_breakdown && dt.fare_breakdown.extra_km_rate) || 0);
  const oldExtraFare = Number(dt.extra_km_fare || 0);
  const baseDue = Number(window._dispatchBaseDue || 0);
  const rawActual = document.getElementById('dispatch-actual-km-input')?.value;
  const actualKm = rawActual !== '' && rawActual !== undefined ? Math.max(0, parseInt(rawActual, 10) || 0) : bookedKm;
  const extraKm = bookedKm > 0 ? Math.max(0, actualKm - bookedKm) : 0;
  const newExtraFare = Math.round(extraKm * extraRate);
  const delta = newExtraFare - oldExtraFare;
  const effectiveDue = Math.max(0, Math.round(baseDue + delta));
  window._dispatchEffectiveDue = effectiveDue;

  const prevEl = document.getElementById('dispatch-actual-km-preview');
  if (prevEl) {
    prevEl.innerHTML = extraKm > 0
      ? `Booked: ${bookedKm} km &bull; <strong style="color:#b45309;">+${extraKm} extra km × ₹${extraRate}/km = ₹${newExtraFare.toLocaleString('en-IN')}</strong>`
      : `Booked: ${bookedKm} km (₹${extraRate}/km after)`;
  }
  const noteEl = document.getElementById('dispatch-active-collect-note');
  if (noteEl) {
    noteEl.textContent = effectiveDue > 0
      ? `Collect ₹${effectiveDue.toLocaleString('en-IN')} from ${dt.customer_name || 'passenger'} before marking this trip completed.`
      : 'This ride is prepaid. Tap below once drop-off is complete to credit your wallet.';
  }
  const compLbl = document.getElementById('dispatch-complete-trip-label');
  if (compLbl) {
    compLbl.textContent = effectiveDue > 0 ? `Collect ₹${effectiveDue.toLocaleString('en-IN')} & Complete Trip` : 'Complete Trip & Settle';
  }
};

window.closeDriverCompleteDialog = function () {
  const dialog = document.getElementById('driver-trip-complete-dialog');
  if (dialog && dialog.open) dialog.close();
};

window.confirmDriverTripCompletionSheet = async function () {
  const payload = window._pendingCompleteTripPayload;
  if (!payload) return;
  const confirmBtn = document.getElementById('driver-complete-confirm-btn');
  if (confirmBtn) confirmBtn.disabled = true;
  try {
    await executeCompleteDriverTrip(payload.bookingId, payload.due, payload.actualDistanceKm);
    window.closeDriverCompleteDialog();
  } finally {
    if (confirmBtn) confirmBtn.disabled = false;
  }
};

window.completeDriverTrip = async function (bookingId, collectDue = 0, paymentStatus = '', actualDistanceKm = null) {
  const due = Number(collectDue || 0);
  const dialog = document.getElementById('driver-trip-complete-dialog');
  const dutyMsg = due > 0
    ? (paymentStatus === 'pending_upi_verification' || paymentStatus === 'awaiting_upi_utr'
      ? `Admin has NOT confirmed the customer's UPI UTR yet. Confirm you have collected ₹${due.toLocaleString('en-IN')} from the passenger (Cash/UPI) before completing.`
      : `Confirm you have collected ₹${due.toLocaleString('en-IN')} from the passenger before marking this ride completed.`)
    : 'Confirm passenger drop-off to complete this ride and credit your chauffeur wallet.';

  if (dialog && typeof dialog.showModal === 'function') {
    initDriverCompleteDialog();
    const dt = window._activeDispatchTrip;
    const setTxt = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
    setTxt('driver-complete-ref', dt?.booking_reference || `#${bookingId}`);
    setTxt('driver-complete-route', dt?.route_summary || 'Assigned Outstation Ride');
    setTxt('driver-complete-duty-title', due > 0 ? `Collection Duty: ₹${due.toLocaleString('en-IN')}` : 'Prepaid Ride • Collect ₹0');
    setTxt('driver-complete-duty-msg', dutyMsg);

    const box = document.getElementById('driver-complete-summary-box');
    if (box) box.classList.toggle('is-prepaid', due <= 0);

    const kmNoteEl = document.getElementById('driver-complete-km-note');
    if (kmNoteEl) {
      if (actualDistanceKm !== null && actualDistanceKm !== '' && !isNaN(Number(actualDistanceKm))) {
        kmNoteEl.textContent = `Odometer Total KM: ${parseInt(actualDistanceKm, 10)} km`;
        kmNoteEl.style.display = 'block';
      } else {
        kmNoteEl.style.display = 'none';
      }
    }
    setTxt('driver-complete-confirm-label', due > 0 ? `Collected ₹${due.toLocaleString('en-IN')} & Complete` : 'Confirm & Complete Trip');
    window._pendingCompleteTripPayload = { bookingId, due, actualDistanceKm };
    dialog.showModal();
    return;
  }

  if (!confirm(dutyMsg)) return;
  await executeCompleteDriverTrip(bookingId, due, actualDistanceKm);
};

async function executeCompleteDriverTrip(bookingId, due = 0, actualDistanceKm = null) {
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

  const reqBody = {
    collected_by_driver: due > 0,
    collected_amount: due > 0 ? due : 0,
  };
  if (actualDistanceKm !== null && actualDistanceKm !== '' && !isNaN(Number(actualDistanceKm))) {
    reqBody.actual_distance_km = parseInt(actualDistanceKm, 10);
  }

  try {
    const res = await fetch(`/api/driver/trips/${bookingId}/complete`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify(reqBody)
    });

    const data = await res.json();
    if (res.ok && data.success) {
      showToast(data.message || 'Trip completed! Payout settled.', 'success');
      if (data.booking && window._activeDispatchTrip && Number(window._activeDispatchTrip.id) === Number(bookingId)) {
        window.openDriverTripScreen(data.booking);
      }
      const badge = document.getElementById(`driver-trip-status-badge-${bookingId}`);
      if (badge) {
        badge.className = 'admin-badge badge-primary';
        badge.textContent = 'Completed';
      }
      if (data.wallet_balance !== undefined) {
        const walletEl = document.getElementById('driver-header-wallet-bal');
        const walletPanelEl = document.getElementById('driver-wallet-bal-display');
        const withdrawBtn = document.getElementById('driver-payout-withdraw-btn');
        const nextBal = Math.round(Number(data.wallet_balance) || 0);
        const nextFormatted = `₹${nextBal.toLocaleString('en-IN')}`;
        if (walletEl) walletEl.textContent = nextFormatted;
        if (walletPanelEl) walletPanelEl.textContent = nextFormatted;
        if (withdrawBtn) withdrawBtn.dataset.walletBalance = String(Number(data.wallet_balance) || 0);
      } else if (data.net_wallet_delta !== undefined) {
        const delta = Math.round(Number(data.net_wallet_delta) || 0);
        const walletEl = document.getElementById('driver-header-wallet-bal');
        const walletPanelEl = document.getElementById('driver-wallet-bal-display');
        const currentRaw = (walletEl || walletPanelEl)?.textContent || '0';
        const curVal = parseInt(currentRaw.replace(/[^0-9-]/g, ''), 10) || 0;
        const nextFormatted = `₹${(curVal + delta).toLocaleString('en-IN')}`;
        if (walletEl) walletEl.textContent = nextFormatted;
        if (walletPanelEl) walletPanelEl.textContent = nextFormatted;
      }
      if (typeof window.refreshDriverPaymentHistory === 'function') {
        window.refreshDriverPaymentHistory();
      }
      if (typeof window.refreshDriverTripsList === 'function') {
        window.refreshDriverTripsList();
      }
    } else {
      showToast(data.message || 'Failed to complete trip.', 'warning');
    }
  } catch (err) {
    console.error('Complete trip error:', err);
    showToast('Network error while completing trip.', 'warning');
  }
}

window.refreshDriverPaymentHistory = async function () {
  const tripBody = document.getElementById('driver-trip-payment-history-body');
  const ledgerBody = document.getElementById('driver-wallet-ledger-body');
  if (!tripBody && !ledgerBody) return;

  try {
    const res = await fetch('/api/driver/payment-history', { headers: { 'Accept': 'application/json' } });
    if (!res.ok) return;
    const data = await res.json();
    if (!data.success) return;

    const sum = data.summary || {};
    const bal = Number(sum.wallet_balance || 0);
    const balText = `₹${Math.round(bal).toLocaleString('en-IN')}`;
    const headerBal = document.getElementById('driver-header-wallet-bal');
    const panelBal = document.getElementById('driver-wallet-bal-display');
    const withdrawBtn = document.getElementById('driver-payout-withdraw-btn');
    if (headerBal) headerBal.textContent = balText;
    if (panelBal) panelBal.textContent = balText;
    if (withdrawBtn) withdrawBtn.dataset.walletBalance = String(bal);

    const dueAmt = Number(sum.company_due_amount ?? Math.max(0, -bal));
    const dueCard = document.getElementById('driver-company-due-card');
    const dueAmtDisplay = document.getElementById('driver-company-due-amount-display');
    const dueAmtInput = document.getElementById('driver-due-amount-input');
    if (dueCard) dueCard.style.display = dueAmt > 0 ? 'block' : 'none';
    if (dueAmtDisplay) dueAmtDisplay.textContent = `₹${Math.round(dueAmt).toLocaleString('en-IN')}`;
    if (dueAmtInput && dueAmt > 0 && !dueAmtInput.value) dueAmtInput.value = String(dueAmt);
    if (dueAmt > 0 && typeof window.updateDriverDueUpiLink === 'function') {
      window.updateDriverDueUpiLink();
    }

    const dueSection = document.getElementById('driver-due-settlements-section');
    const dueBody = document.getElementById('driver-due-settlements-body');
    const dueCountEl = document.getElementById('driver-due-settlements-count');
    const dueList = Array.isArray(data.due_settlements) ? data.due_settlements : [];
    if (dueSection) dueSection.style.display = dueList.length > 0 ? 'block' : 'none';
    if (dueCountEl) dueCountEl.textContent = `${dueList.length} records`;
    if (dueBody) {
      dueBody.innerHTML = dueList.map(ds => {
        let stBadge = '<span class="admin-badge badge-warning" style="font-size:10px;">PENDING VERIFICATION</span>';
        if (ds.status === 'paid') stBadge = '<span class="admin-badge badge-success" style="font-size:10px;">SETTLED &amp; CREDITED</span>';
        else if (ds.status === 'rejected') stBadge = '<span class="admin-badge badge-danger" style="font-size:10px;">REJECTED</span>';
        const refCode = ds.upi_utr || ds.razorpay_payment_id || '—';
        return `
            <tr>
              <th><div class="booking-ref-link">${escapeHtml(ds.settlement_reference || '')}</div><div class="cell-subtext">${escapeHtml(ds.submitted_at_label || '—')}</div></th>
              <td data-col-label="Channel & Ref"><div class="cell-primary-text">${ds.payment_channel === 'gateway' ? 'Payment Gateway' : 'Manual UPI'}</div><div class="cell-subtext" style="font-family:monospace;">${escapeHtml(refCode)}</div></td>
              <td data-col-label="Amount" class="text-tabular"><strong>₹${Number(ds.amount || 0).toLocaleString('en-IN')}</strong></td>
              <td data-col-label="Status">${stBadge}</td>
              <td data-col-label="Notes"><div class="cell-subtext">${escapeHtml(ds.admin_notes || 'Awaiting Admin verification')}</div></td>
            </tr>`;
      }).join('');
    }

    const colEl = document.getElementById('driver-wallet-collected-display');
    const earnEl = document.getElementById('driver-wallet-earnings-display');
    const tripsEl = document.getElementById('driver-wallet-trips-display');
    if (colEl) colEl.textContent = `₹${Math.round(Number(sum.total_driver_collected || 0)).toLocaleString('en-IN')}`;
    if (earnEl) earnEl.textContent = `₹${Math.round(Number(sum.total_driver_earnings || 0)).toLocaleString('en-IN')}`;
    if (tripsEl) tripsEl.textContent = `${Number(sum.trips_count || 0)} Trips`;

    const payoutProfile = data.payout_profile || {};
    const destSummaryEl = document.getElementById('driver-wallet-payout-dest-summary');
    if (destSummaryEl && payoutProfile.summary_label) {
      destSummaryEl.textContent = payoutProfile.summary_label;
    }

    const reqBody = document.getElementById('driver-payout-requests-body');
    const reqCountEl = document.getElementById('driver-payout-requests-count');
    const payoutReqs = Array.isArray(data.payout_requests) ? data.payout_requests : [];
    if (reqCountEl) reqCountEl.textContent = `${payoutReqs.length} requests`;
    if (reqBody) {
      if (payoutReqs.length === 0) {
        reqBody.innerHTML = '<tr><td colspan="5" style="text-align:center; padding:18px; color:var(--text-muted); font-size:12px;">No payout requests submitted yet. Save your UPI or Bank details in Profile and request a withdrawal above.</td></tr>';
      } else {
        reqBody.innerHTML = payoutReqs.map(pr => {
          let stBadge = '<span class="admin-badge badge-warning" style="font-size:10px;">PENDING ADMIN APPROVAL</span>';
          if (pr.status === 'paid') {
            stBadge = `<span class="admin-badge badge-success" style="font-size:10px;">PAID (${escapeHtml(String(pr.payout_mode || 'manual').toUpperCase())})</span>`;
          } else if (pr.status === 'rejected') {
            stBadge = '<span class="admin-badge badge-danger" style="font-size:10px;">REJECTED &amp; REFUNDED</span>';
          }
          const refHtml = pr.transaction_reference ? `<div class="cell-primary-text" style="font-family:monospace;">Ref: ${escapeHtml(pr.transaction_reference)}</div>` : '';
          const noteText = pr.admin_notes || (pr.status === 'pending' ? 'Deducted from wallet; awaiting Admin review.' : 'Processed');
          return `
            <tr>
              <th><div class="booking-ref-link">${escapeHtml(pr.payout_reference || '')}</div><div class="cell-subtext">${escapeHtml(pr.requested_at_label || '—')}</div></th>
              <td data-col-label="Destination"><div class="cell-primary-text">${escapeHtml(String(pr.payout_method || 'bank').toUpperCase())}</div><div class="cell-subtext">${escapeHtml(pr.destination_summary || '')}</div></td>
              <td data-col-label="Amount" class="text-tabular"><strong>₹${Number(pr.amount || 0).toLocaleString('en-IN')}</strong></td>
              <td data-col-label="Status & Mode">${stBadge}</td>
              <td data-col-label="Transaction Ref & Notes">${refHtml}<div class="cell-subtext">${escapeHtml(noteText)}</div></td>
            </tr>`;
        }).join('');
      }
    }

    const records = Array.isArray(data.trip_records) ? data.trip_records : [];
    const tripCountEl = document.getElementById('driver-trip-pay-count');
    if (tripCountEl) tripCountEl.textContent = `${records.length} trips`;

    if (tripBody) {
      if (records.length === 0) {
        tripBody.innerHTML = '<tr><td colspan="4" style="text-align:center; padding:22px; color:var(--text-muted); font-size:12px;">Trip-wise payment parts, bid amounts, and customer collections will appear here once trips are assigned or completed.</td></tr>';
      } else {
        tripBody.innerHTML = records.map(tr => {
          const bidHtml = tr.is_bid_won && tr.bidding_amount != null
            ? `<div style="margin-top:3px;"><span class="admin-badge badge-success" style="font-size:9.5px; padding:1px 6px;">Winning Bid: ₹${Number(tr.bidding_amount).toLocaleString('en-IN')}</span></div>`
            : `<div class="cell-subtext">Standard Payout (90%): ₹${Number(tr.driver_payout || 0).toLocaleString('en-IN')}</div>`;
          let partsHtml = `<span class="driver-part-chip"><span>Online to Platform</span><strong>₹${Number(tr.platform_received_amount || 0).toLocaleString('en-IN')}</strong></span>`;
          if (Number(tr.driver_collected_amount || 0) > 0) {
            partsHtml += `<span class="driver-part-chip is-collected"><span>Collected by You</span><strong>₹${Number(tr.driver_collected_amount).toLocaleString('en-IN')}</strong></span>`;
          } else if (Number(tr.pending_driver_collection || 0) > 0) {
            partsHtml += `<span class="driver-part-chip is-debit"><span>Due from Customer</span><strong>₹${Number(tr.pending_driver_collection).toLocaleString('en-IN')}</strong></span>`;
          }
          if (tr.status === 'Completed') {
            if (Number(tr.wallet_credited_part || 0) > 0) {
              partsHtml += `<span class="driver-part-chip is-credit"><span>Wallet Credited</span><strong>+₹${Number(tr.wallet_credited_part).toLocaleString('en-IN')}</strong></span>`;
            } else if (Number(tr.wallet_debited_part || 0) > 0) {
              partsHtml += `<span class="driver-part-chip is-debit"><span>Platform Margin Settled</span><strong>-₹${Number(tr.wallet_debited_part).toLocaleString('en-IN')}</strong></span>`;
            } else {
              partsHtml += `<span class="driver-part-chip"><span>Wallet Adjustment</span><strong>₹0 (Exact Match)</strong></span>`;
            }
            partsHtml += `<span class="driver-part-chip is-collected"><span>Total Part Received</span><strong>₹${Number(tr.total_received_by_driver || 0).toLocaleString('en-IN')}</strong></span>`;
          }
          return `
            <tr>
              <th>
                <div class="booking-ref-link">${escapeHtml(tr.booking_reference || '')}</div>
                <div class="cell-primary-text" style="font-size:12px;">${escapeHtml(tr.route_summary || '')}</div>
                <div class="cell-subtext">${escapeHtml(tr.payment_mode_label || '')} &bull; ${escapeHtml(tr.status || '')}</div>
              </th>
              <td data-col-label="Fare & Bid Amount" class="text-tabular">
                <div class="cell-primary-text">Fare: ₹${Number(tr.total_fare || 0).toLocaleString('en-IN')}</div>
                ${bidHtml}
              </td>
              <td data-col-label="Payment Parts Received">
                <div class="driver-part-pills">${partsHtml}</div>
              </td>
              <td data-col-label="Clarification" style="max-width:290px;">
                <div style="font-size:11.5px; color:#334155; line-height:1.45;">${escapeHtml(tr.clarification || '')}</div>
                ${tr.driver_collected_at_label ? `<div class="cell-subtext" style="margin-top:4px; color:#15803d;">Collected on ${escapeHtml(tr.driver_collected_at_label)}</div>` : ''}
              </td>
            </tr>`;
        }).join('');
      }
    }

    const txs = Array.isArray(data.transactions) ? data.transactions : [];
    const txCountEl = document.getElementById('driver-wallet-ledger-count');
    if (txCountEl) txCountEl.textContent = `${txs.length} latest entries`;

    if (ledgerBody) {
      if (txs.length === 0) {
        ledgerBody.innerHTML = '<tr><td colspan="5" style="text-align:center; padding:22px; color:var(--text-muted); font-size:12px;">Completed trip payouts, customer collection settlements, and bank withdrawals will appear here.</td></tr>';
      } else {
        ledgerBody.innerHTML = txs.map(wt => {
          const amt = Number(wt.amount || 0);
          const isZero = amt === 0;
          const isCredit = wt.type === 'credit';
          const badgeCls = isZero ? 'badge-info' : (isCredit ? 'badge-success' : 'badge-warning');
          const typeLabel = isZero ? 'SETTLED' : String(wt.type || '').toUpperCase();
          const amtColor = isZero ? '#0284c7' : (isCredit ? 'var(--success)' : 'var(--danger)');
          const amtText = isZero ? '₹0' : `${isCredit ? '+' : '-'}₹${amt.toLocaleString('en-IN')}`;
          const tb = wt.trip_breakdown;
          const tbLine = tb
            ? `<div class="cell-subtext" style="margin-top:3px; font-size:10.5px; color:#64748b;">${escapeHtml(tb.route_summary || '')} &bull; Fare: ₹${Number(tb.total_fare || 0).toLocaleString('en-IN')} &bull; ${tb.is_bid_won ? 'Your Bid' : 'Payout'}: ₹${Number(tb.driver_payout || 0).toLocaleString('en-IN')}${Number(tb.driver_collected_amount || 0) > 0 ? ` &bull; Collected: ₹${Number(tb.driver_collected_amount).toLocaleString('en-IN')}` : ''}</div>`
            : '';
          return `
            <tr>
              <th>
                <div class="cell-primary-text">${escapeHtml(wt.date_label || '—')}</div>
                <div class="cell-subtext">${escapeHtml(wt.time_label || '')}</div>
              </th>
              <td data-col-label="Transaction Record & Clarification">
                <div class="cell-primary-text">${escapeHtml(wt.reason_label || 'Transaction')}${wt.booking_reference ? ` &bull; <span class="booking-ref-link">${escapeHtml(wt.booking_reference)}</span>` : ''}</div>
                <div class="cell-subtext" style="color:#334155; margin-top:2px; line-height:1.4;">${escapeHtml(wt.description || 'Wallet settlement')}</div>
                ${tbLine}
              </td>
              <td data-col-label="Type"><span class="admin-badge ${badgeCls}" style="font-size:10px;">${typeLabel}</span></td>
              <td data-col-label="Amount" style="text-align:right;" class="text-tabular"><strong style="color:${amtColor};">${amtText}</strong></td>
              <td data-col-label="Balance After" style="text-align:right;" class="text-tabular"><span class="cell-primary-text">₹${Number(wt.balance_after || 0).toLocaleString('en-IN')}</span></td>
            </tr>`;
        }).join('');
      }
    }
  } catch (_) { }
};

window.submitDriverPayoutRequest = function (e) {
  if (e && e.preventDefault) e.preventDefault();
  const amtInput = document.getElementById('driver-withdraw-amount');
  const amount = Number(amtInput ? amtInput.value : 0);
  const method = document.querySelector('input[name="driver_withdraw_method"]:checked')?.value || 'upi';
  window.requestDriverPayout(amount, method);
};

window.toggleDriverDueChannel = function () {
  const channel = document.querySelector('input[name="driver_due_channel"]:checked')?.value || 'upi_manual';
  const upiBox = document.getElementById('driver-due-upi-box');
  if (upiBox) {
    upiBox.style.display = channel === 'upi_manual' ? 'grid' : 'none';
  }
  if (channel === 'upi_manual') {
    window.updateDriverDueUpiLink();
  }
};

window.updateDriverDueUpiLink = function () {
  const upiId = (window.PLATFORM_SETTINGS && window.PLATFORM_SETTINGS.upi_id) ? window.PLATFORM_SETTINGS.upi_id : 'intercitywheels@upi';
  const payee = (window.PLATFORM_SETTINGS && window.PLATFORM_SETTINGS.upi_payee_name) ? window.PLATFORM_SETTINGS.upi_payee_name : 'Intercity Wheels';
  const amt = Number(document.getElementById('driver-due-amount-input')?.value || 0);
  const uri = `upi://pay?pa=${encodeURIComponent(upiId)}&pn=${encodeURIComponent(payee)}&am=${amt > 0 ? amt.toFixed(2) : ''}&cu=INR`;
  const link = document.getElementById('driver-due-upi-deep-link');
  if (link) link.href = uri;
  const qrWrap = document.getElementById('driver-due-upi-qr');
  if (qrWrap && typeof window.QRCode === 'function') {
    qrWrap.innerHTML = '';
    try {
      new window.QRCode(qrWrap, { text: uri, width: 84, height: 84 });
    } catch (_) { }
  }
};

window.submitDriverDueSettlement = async function (e) {
  if (e && e.preventDefault) e.preventDefault();
  const amount = Number(document.getElementById('driver-due-amount-input')?.value || 0);
  const channel = document.querySelector('input[name="driver_due_channel"]:checked')?.value || 'upi_manual';
  const utrInput = document.getElementById('driver-due-upi-utr');
  const utr = utrInput ? utrInput.value.trim().toUpperCase() : '';

  if (!amount || amount < 1) {
    showToast('Please enter a valid settlement amount.', 'warning');
    return;
  }
  if (channel === 'upi_manual' && utr.length < 6) {
    showToast('Please enter your 12-digit UPI UTR / Reference ID.', 'warning');
    if (utrInput) utrInput.focus();
    return;
  }

  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
  try {
    const res = await fetch('/api/driver/wallet/due-settlement', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify({
        amount,
        payment_channel: channel,
        upi_utr: channel === 'upi_manual' ? utr : undefined,
      })
    });
    const data = await res.json();
    if (!res.ok || !data.success) {
      showToast(data.message || 'Could not submit company due payment.', 'warning');
      return;
    }

    if (channel === 'gateway' && data.razorpay_order && window.Razorpay) {
      const order = data.razorpay_order;
      const settlementId = data.settlement?.id;
      const rzp = new window.Razorpay({
        key: order.key_id,
        amount: order.amount_paise,
        currency: order.currency || 'INR',
        name: order.display_name || 'Intercity Wheels',
        description: `Company Due Settlement ${data.settlement?.settlement_reference || ''}`,
        order_id: order.order_id,
        handler: async function (rzpResp) {
          const vRes = await fetch(`/api/driver/wallet/due-settlement/${settlementId}/verify-gateway`, {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json',
              'X-CSRF-TOKEN': csrfToken
            },
            body: JSON.stringify(rzpResp)
          });
          const vData = await vRes.json();
          if (vRes.ok && vData.success) {
            showToast(vData.message || 'Company due settled!', 'success');
            if (typeof window.refreshDriverPaymentHistory === 'function') window.refreshDriverPaymentHistory();
          } else {
            showToast(vData.message || 'Payment verification failed.', 'warning');
          }
        }
      });
      rzp.open();
      return;
    }

    if (utrInput) utrInput.value = '';
    showToast(data.message || 'UTR submitted for Admin verification.', 'success');
    if (typeof window.refreshDriverPaymentHistory === 'function') window.refreshDriverPaymentHistory();
  } catch (err) {
    console.error('submitDriverDueSettlement', err);
    showToast('Network error while submitting due payment.', 'warning');
  }
};

window.requestDriverPayout = async function (balance, payoutMethod = null) {
  if (!balance || balance < 100) {
    showToast('Minimum withdrawal amount is ₹100 (or insufficient wallet balance).', 'warning');
    return;
  }

  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

  try {
    const bodyPayload = { amount: balance };
    if (payoutMethod) bodyPayload.payout_method = payoutMethod;

    const res = await fetch('/api/driver/wallet/withdraw', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify(bodyPayload)
    });

    const data = await res.json();
    if (res.ok && data.success) {
      showToast(data.message, 'success');
      if (typeof window.refreshDriverPaymentHistory === 'function') {
        window.refreshDriverPaymentHistory();
      }
    } else {
      showToast(data.message || 'Payout request failed.', 'warning');
    }
  } catch (err) {
    console.error('Payout request error:', err);
    showToast('Network error while requesting payout.', 'warning');
  }
};

window.applyDriverTripFilters = function () {
  const activeFilterBtn = document.querySelector('#driver-trips-status-filters [data-trip-filter].active');
  const key = activeFilterBtn?.dataset?.tripFilter || 'all';
  const searchInput = document.getElementById('driver-trip-search-input');
  const clearBtn = document.getElementById('driver-trip-search-clear');
  const query = String(searchInput?.value || '').toLowerCase().trim();
  if (clearBtn) clearBtn.hidden = query.length === 0;

  const rows = document.querySelectorAll('#driver-trips-table-body tr.driver-trip-row');
  let visible = 0;
  rows.forEach(function (row) {
    const bucket = row.dataset.tripBucket || '';
    const searchHay = (row.dataset.search || row.textContent || '').toLowerCase();
    const matchBucket = (key === 'all') || (bucket === key);
    const matchQuery = !query || searchHay.includes(query);
    const match = matchBucket && matchQuery;
    row.style.display = match ? '' : 'none';
    if (match) visible += 1;
  });

  const countEl = document.getElementById('driver-trips-visible-count');
  if (countEl) {
    countEl.textContent = `${visible} assigned ${visible === 1 ? 'trip' : 'trips'}`;
  }

  const emptyFilterRow = document.getElementById('driver-trips-filter-empty');
  if (emptyFilterRow) {
    emptyFilterRow.style.display = (rows.length > 0 && visible === 0) ? '' : 'none';
  }
};

window.setDriverTripFilter = function (filterKey) {
  const key = filterKey || 'all';
  document.querySelectorAll('#driver-trips-status-filters [data-trip-filter]').forEach(function (el) {
    el.classList.toggle('active', el.dataset.tripFilter === key);
  });
  window.applyDriverTripFilters();
};

window.setDriverTripSearch = function () {
  window.applyDriverTripFilters();
};

window.clearDriverTripSearch = function () {
  const input = document.getElementById('driver-trip-search-input');
  if (input) {
    input.value = '';
    input.focus();
  }
  window.applyDriverTripFilters();
};

window.resetDriverTripFilters = function () {
  const input = document.getElementById('driver-trip-search-input');
  if (input) input.value = '';
  window.setDriverTripFilter('all');
};

window.setDriverTripView = function (mode, clickedBtn) {
  const isCards = mode === 'cards';
  if (clickedBtn) window._driverTripViewExplicit = true;
  document.querySelectorAll('#tab-driver-trips [data-trip-view]').forEach(function (el) {
    el.classList.toggle('active', el.dataset.tripView === (isCards ? 'cards' : 'table'));
  });
  const wrap = document.getElementById('driver-trips-view-wrap');
  if (wrap) {
    wrap.classList.toggle('is-cards-mode', isCards);
  }
};

/* ======================================================== */
/* ADMIN: REGISTERED USERS & CHAUFFEUR DIRECTORY MODULE     */
/* ======================================================== */
window.currentViewingUserId = null;

// Filter users table by search query and role
window.handleUserFilterChange = function () {
  const query = (document.getElementById('admin-user-search-input')?.value || '').toLowerCase().trim();
  const roleFilter = document.getElementById('admin-user-filter-role')?.value || 'all';

  const rows = document.querySelectorAll('#admin-users-table-tbody tr[data-search]');
  let visibleCount = 0;

  rows.forEach(row => {
    const searchData = row.dataset.search || '';
    const rowRole = row.dataset.role || '';

    const matchQuery = !query || searchData.includes(query);
    const matchRole = (roleFilter === 'all') || (rowRole.toLowerCase() === roleFilter.toLowerCase());

    if (matchQuery && matchRole) {
      row.style.display = '';
      visibleCount++;
    } else {
      row.style.display = 'none';
    }
  });

  const countBadge = document.getElementById('admin-users-filter-count');
  if (countBadge) {
    countBadge.textContent = `${visibleCount} Accounts`;
  }

  const emptyRow = document.getElementById('admin-users-empty-row');
  if (emptyRow) {
    emptyRow.style.display = visibleCount === 0 ? '' : 'none';
  }

  if (typeof window.renderAdminTablePagination === 'function') {
    window.renderAdminTablePagination('admin-users', true);
  }
};

window.handleAdminFleetFilterChange = function () {
  const rawQuery = (document.getElementById('admin-fleet-search-input')?.value || '').toLowerCase().trim();
  const compactQuery = rawQuery.replace(/\s+/g, '');
  const catFilter = (document.getElementById('admin-fleet-filter-category')?.value || 'all').toLowerCase();

  const rows = document.querySelectorAll('#admin-fleet-directory-tbody tr[data-search]');
  let visibleCount = 0;

  rows.forEach(row => {
    const searchData = row.dataset.search || '';
    const rowCat = (row.dataset.category || '').toLowerCase();

    const matchQuery = !rawQuery
      || searchData.includes(rawQuery)
      || (compactQuery !== '' && searchData.includes(compactQuery));
    const matchCat = (catFilter === 'all') || (rowCat === catFilter);

    if (matchQuery && matchCat) {
      row.style.display = '';
      visibleCount += 1;
    } else {
      row.style.display = 'none';
    }
  });

  const countEl = document.getElementById('admin-fleet-filter-count');
  if (countEl) countEl.textContent = `${visibleCount} Chauffeurs`;

  const emptyRow = document.getElementById('admin-fleet-empty-row');
  if (emptyRow) emptyRow.style.display = visibleCount === 0 ? '' : 'none';

  if (typeof window.renderAdminTablePagination === 'function') {
    window.renderAdminTablePagination('admin-fleet', true);
  }
};

// Reload all users via API
window.reloadAdminUsers = async function () {
  try {
    const res = await fetch('/api/admin/users');
    const data = await res.json();
    if (data.success && Array.isArray(data.users)) {
      renderAdminUsersTable(data.users);
      showToast(`Updated ${data.users.length} registered accounts.`, 'info');
    }
  } catch (err) {
    console.error('Failed to reload users:', err);
    showToast('Failed to refresh users directory.', 'warning');
  }
};

// Render users table rows
function renderAdminUsersTable(users) {
  const tbody = document.getElementById('admin-users-table-tbody');
  if (!tbody) return;

  const countBadge = document.getElementById('admin-badge-users-count');
  if (countBadge) countBadge.textContent = users.length;
  const filterCount = document.getElementById('admin-users-filter-count');
  if (filterCount) filterCount.textContent = `${users.length} Accounts`;

  if (users.length === 0) {
    tbody.innerHTML = `
      <tr id="admin-users-empty-row">
        <td colspan="7" style="text-align:center; padding:35px 20px; color:#94a3b8;">
          <span class="material-symbols-outlined" style="font-size:32px; color:#cbd5e1; display:block; margin-bottom:6px;">group</span>
          <span>No registered users found. Click "New User / Driver" to register an account.</span>
        </td>
      </tr>
    `;
    return;
  }

  tbody.innerHTML = users.map(u => {
    const roleClass = u.role === 'admin' ? 'badge-gold' : (u.role === 'driver' ? 'badge-success' : 'badge-primary');
    const driverHtml = u.driver ? `
      <div class="driver-allotted-card">
        <span class="cell-primary-text">${u.driver.vehicle_model}</span>
        <div style="display:flex; gap:4px; align-items:center; margin-top:2px; flex-wrap:wrap;">
          <span class="driver-plate-pill">${u.driver.vehicle_plate}</span>
          ${u.driver.driving_licence_number ? `<span class="admin-badge badge-secondary" style="font-size:9.5px; font-family:monospace; padding:1px 5px;" title="Driving Licence Number">DL: ${auctionEscape(u.driver.driving_licence_number)}</span>` : ''}
          <span style="color:#f59e0b; font-weight:700; font-size:10px;">★${u.driver.rating || '4.90'}</span>
          <span style="color:#15803d; font-weight:700; font-size:10px;">₹${Number(u.driver.wallet_balance || 0).toLocaleString('en-IN')}</span>
        </div>
      </div>
    ` : (u.role === 'driver' ? '<span style="color:#d97706; font-size:11px;">Vehicle Pending</span>' : '<span style="color:#94a3b8; font-size:11px;">Standard Passenger</span>');

    const currentUserId = window.CURRENT_USER ? Number(window.CURRENT_USER.id) : null;
    const isSelfAdmin = currentUserId === Number(u.id) && u.role === 'admin';
    const searchStr = `${u.name} ${u.email} ${u.phone} ${u.role} ${u.driver ? u.driver.vehicle_plate + ' ' + u.driver.vehicle_model : ''}`.toLowerCase();

    return `
      <tr id="user-row-${u.id}" data-id="${u.id}" data-role="${u.role}" data-search="${auctionEscape(searchStr)}">
        <td>
          <div style="display:flex; align-items:center; gap:8px;">
            <span style="font-size:20px; width:30px; height:30px; border-radius:50%; background:#f1f5f9; display:inline-flex; align-items:center; justify-content:center; overflow:hidden; flex-shrink:0;">
              ${renderAvatarHtml(u.avatar, u.role === 'admin' ? '🛡️' : (u.role === 'driver' ? '👨🏽‍✈️' : '👤'), u.name || 'User')}
            </span>
            <div>
              <div class="cell-primary-text">${auctionEscape(u.name)}</div>
              <div class="cell-subtext">ID: #USR-${String(u.id).padStart(4, '0')}</div>
            </div>
          </div>
        </td>
        <td>
          <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
            <span class="admin-badge ${roleClass}">
              ${auctionEscape(String(u.role || '').toUpperCase())}
            </span>
            <select class="form-control" style="width:auto; min-width:110px; height:28px; padding:2px 6px; font-size:11px; font-weight:600;"
              aria-label="Change access level for ${auctionEscape(u.name)}"
              data-prev-role="${auctionEscape(u.role)}"
              onchange="changeUserRole(${Number(u.id)}, this.value, this)"
              ${isSelfAdmin ? 'disabled title="Cannot change your own active admin role"' : ''}>
              <option value="customer" ${u.role === 'customer' ? 'selected' : ''}>Customer</option>
              <option value="driver" ${u.role === 'driver' ? 'selected' : ''}>Driver</option>
              <option value="admin" ${u.role === 'admin' ? 'selected' : ''}>Admin</option>
            </select>
          </div>
        </td>
        <td>
          <div class="cell-primary-text" style="font-size:11.5px;">${u.email}</div>
          <div class="cell-subtext">
            <a href="tel:${u.phone}" style="color:#64748b; text-decoration:none;">${u.phone}</a>
          </div>
        </td>
        <td>
          ${driverHtml}
        </td>
        <td>
          <div class="cell-primary-text text-tabular">${u.trips_count || 0} Trips</div>
          <div class="cell-subtext">${u.role === 'driver' ? 'Completed Rides' : 'Bookings Logged'}</div>
        </td>
        <td>
          <div class="cell-subtext">${u.created_at || 'Recent'}</div>
        </td>
        <td style="text-align:right;">
          <div class="admin-actions-compact">
            <button type="button" class="btn-action-icon btn-action-view" onclick="openViewUserModal(${u.id})" title="View Profile & Trips">
              <span class="material-symbols-outlined">visibility</span>
            </button>
            <button type="button" class="btn-action-icon btn-action-edit" onclick="openEditUserModal(${u.id})" title="Edit Account">
              <span class="material-symbols-outlined">edit</span>
            </button>
            <button type="button" class="btn-action-icon btn-action-invoice" onclick="quickDemoLogin('${u.role}')" title="Switch to this Role Perspective">
              <span class="material-symbols-outlined">login</span>
            </button>
          </div>
        </td>
      </tr>
    `;
  }).join('');
}

// 1b. QUICK ROLE / PERMISSION SWITCHER
window.changeUserRole = async function (userId, newRole, selectEl) {
  const prevRole = selectEl ? (selectEl.dataset.prevRole || '') : '';
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

  if (selectEl) selectEl.disabled = true;

  try {
    const res = await fetch(`/api/admin/users/${userId}/role`, {
      method: 'PATCH',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify({ role: newRole })
    });

    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      if (selectEl) selectEl.dataset.prevRole = newRole;
      showToast(data.message || 'Access level updated.', 'success');
      reloadAdminUsers();
    } else {
      if (selectEl && prevRole) selectEl.value = prevRole;
      showToast(data.message || 'Could not update access level.', 'warning');
    }
  } catch (err) {
    console.error('Change user role error:', err);
    if (selectEl && prevRole) selectEl.value = prevRole;
    showToast('Network error while updating access level.', 'warning');
  } finally {
    if (selectEl) {
      const currentUserId = window.CURRENT_USER ? Number(window.CURRENT_USER.id) : null;
      const isSelfAdmin = currentUserId === Number(userId) && (selectEl.value === 'admin');
      selectEl.disabled = isSelfAdmin;
    }
  }
};

// 1. ADD USER / DRIVER MODAL
window.openAddUserModal = function () {
  const form = document.getElementById('admin-add-user-form');
  if (form) form.reset();
  toggleAddDriverFields('customer');
  const modal = document.getElementById('admin-add-user-modal');
  if (modal) modal.classList.add('active');
};

window.toggleAddDriverFields = function (role) {
  const group = document.getElementById('add-user-driver-fleet-group');
  if (group) {
    group.style.display = (role === 'driver') ? 'block' : 'none';
  }
};

window.submitAddUser = async function (e) {
  if (e) e.preventDefault();
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

  const payload = {
    name: document.getElementById('add-user-name').value.trim(),
    email: document.getElementById('add-user-email').value.trim(),
    phone: document.getElementById('add-user-phone').value.trim(),
    role: document.getElementById('add-user-role').value,
    password: document.getElementById('add-user-password').value || 'password123',
    vehicle_model: document.getElementById('add-driver-vehicle-model')?.value.trim() || null,
    vehicle_plate: document.getElementById('add-driver-vehicle-plate')?.value.trim() || null,
    fleet_category: document.getElementById('add-driver-category')?.value || null,
    driving_licence_number: document.getElementById('add-driver-licence')?.value.trim().toUpperCase() || null
  };

  try {
    const res = await fetch('/api/admin/users', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify(payload)
    });

    const data = await res.json();
    if (res.ok && data.success) {
      showToast(data.message, 'success');
      closeModal('admin-add-user-modal');
      reloadAdminUsers();
    } else {
      showToast(data.message || 'Failed to register account.', 'warning');
    }
  } catch (err) {
    console.error('Add user error:', err);
    showToast('Network error while registering account.', 'warning');
  }
};

// 2. EDIT USER MODAL
window.openEditUserModal = async function (userId) {
  window.currentViewingUserId = userId;
  try {
    const res = await fetch(`/api/admin/users/${userId}`);
    const data = await res.json();
    if (!data.success || !data.user) return;

    const u = data.user;
    document.getElementById('edit-user-id').value = u.id;
    document.getElementById('edit-user-name').value = u.name;
    document.getElementById('edit-user-email').value = u.email;
    document.getElementById('edit-user-phone').value = u.phone;
    document.getElementById('edit-user-role').value = u.role;
    document.getElementById('edit-user-password').value = '';
    const dlGroup = document.getElementById('edit-driver-licence-group');
    const dlInput = document.getElementById('edit-driver-licence');
    if (dlGroup) dlGroup.style.display = u.role === 'driver' ? 'block' : 'none';
    if (dlInput) dlInput.value = (data.driver && data.driver.driving_licence_number) ? data.driver.driving_licence_number : '';
    const editRoleEl = document.getElementById('edit-user-role');
    if (editRoleEl && !editRoleEl.dataset.dlHooked) {
      editRoleEl.dataset.dlHooked = '1';
      editRoleEl.addEventListener('change', () => {
        if (dlGroup) dlGroup.style.display = editRoleEl.value === 'driver' ? 'block' : 'none';
      });
    }

    const modal = document.getElementById('admin-edit-user-modal');
    if (modal) modal.classList.add('active');
  } catch (err) {
    console.error('Failed to open edit user modal:', err);
    showToast('Failed to load user details.', 'warning');
  }
};

window.submitEditUser = async function (e) {
  if (e) e.preventDefault();
  const userId = document.getElementById('edit-user-id').value;
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

  const payload = {
    name: document.getElementById('edit-user-name').value.trim(),
    email: document.getElementById('edit-user-email').value.trim(),
    phone: document.getElementById('edit-user-phone').value.trim(),
    role: document.getElementById('edit-user-role').value
  };
  if (payload.role === 'driver') {
    const dlVal = document.getElementById('edit-driver-licence')?.value.trim().toUpperCase() || '';
    payload.driving_licence_number = dlVal;
  }

  const pass = document.getElementById('edit-user-password').value;
  if (pass) payload.password = pass;

  try {
    const res = await fetch(`/api/admin/users/${userId}`, {
      method: 'PUT',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      },
      body: JSON.stringify(payload)
    });

    const data = await res.json();
    if (res.ok && data.success) {
      showToast(data.message, 'success');
      closeModal('admin-edit-user-modal');
      reloadAdminUsers();
    } else {
      showToast(data.message || 'Failed to update account.', 'warning');
    }
  } catch (err) {
    console.error('Edit user error:', err);
    showToast('Network error while updating account.', 'warning');
  }
};

window.deleteUserAccount = async function () {
  const userId = document.getElementById('edit-user-id').value;
  if (!confirm('Are you sure you want to permanently delete this account?')) return;

  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

  try {
    const res = await fetch(`/api/admin/users/${userId}`, {
      method: 'DELETE',
      headers: {
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken
      }
    });

    const data = await res.json();
    if (res.ok && data.success) {
      showToast(data.message, 'info');
      closeModal('admin-edit-user-modal');
      reloadAdminUsers();
    } else {
      showToast(data.message || 'Failed to delete account.', 'warning');
    }
  } catch (err) {
    console.error('Delete user error:', err);
    showToast('Network error while removing account.', 'warning');
  }
};

// 3. VIEW USER PROFILE MODAL
function renderAdminViewUserModalData(data) {
  if (!data || !data.success || !data.user) return;
  const u = data.user;
  window.currentViewingUserId = u.id || null;

  setAvatarContent(
    document.getElementById('view-user-avatar'),
    u.avatar,
    u.role === 'admin' ? '🛡️' : (u.role === 'driver' ? '👨🏽‍✈️' : '👤'),
    u.name || 'User'
  );
  document.getElementById('view-user-name').textContent = u.name || 'User';
  const roleStr = String(u.role || 'customer');
  document.getElementById('view-user-role-badge').textContent = roleStr.toUpperCase();
  document.getElementById('view-user-role-badge').className = `admin-badge ${roleStr === 'admin' ? 'badge-gold' : (roleStr === 'driver' ? 'badge-success' : 'badge-primary')}`;
  document.getElementById('view-user-email').textContent = u.email || '—';
  document.getElementById('view-user-phone').textContent = u.phone || '—';
  document.getElementById('view-user-phone').href = u.phone ? `tel:${u.phone}` : '#';

  const driverCard = document.getElementById('view-user-driver-card');
  if (data.driver) {
    driverCard.style.display = 'block';
    document.getElementById('view-user-driver-vehicle').textContent = data.driver.vehicle_model || '—';
    document.getElementById('view-user-driver-plate').textContent = data.driver.vehicle_plate || '—';
    const viewDlEl = document.getElementById('view-user-driver-licence');
    if (viewDlEl) viewDlEl.textContent = data.driver.driving_licence_number || 'Not added';
    document.getElementById('view-user-driver-wallet').textContent = `₹${Number(data.driver.wallet_balance || 0).toLocaleString('en-IN')}`;
    document.getElementById('view-user-driver-rating').textContent = `★${data.driver.rating || '4.90'}`;
  } else {
    driverCard.style.display = 'none';
  }

  const activityBox = document.getElementById('view-user-activity-content');
  if (Array.isArray(data.bookings) && data.bookings.length > 0) {
    activityBox.innerHTML = data.bookings.map(b => `
      <div onclick="closeModal('admin-view-user-modal'); openViewBookingModal(${b.id});" style="display:flex; justify-content:space-between; align-items:center; padding:7px 6px; border-bottom:1px solid #f1f5f9; cursor:pointer;" title="Click to manage booking ${b.booking_reference}">
        <div>
          <strong style="color:var(--primary); font-family:monospace; text-decoration:underline;">${b.booking_reference}</strong> &bull; ${b.route_summary}
        </div>
        <div>
          <span class="admin-badge badge-secondary" style="font-size:9.5px;">${b.status}</span> &bull; <strong>₹${Number(b.total_amount).toLocaleString('en-IN')}</strong>
        </div>
      </div>
    `).join('');
  } else {
    activityBox.innerHTML = `<em>No recent trip bookings logged yet.</em>`;
  }

  const modal = document.getElementById('admin-view-user-modal');
  if (modal) modal.classList.add('active');
}

window.openViewUserModal = async function (userId) {
  try {
    const res = await fetch(`/api/admin/users/${userId}`);
    const data = await res.json();
    renderAdminViewUserModalData(data);
  } catch (err) {
    console.error('Failed to view user details:', err);
    showToast('Failed to load user profile.', 'warning');
  }
};

window.openAdminBookingCustomerProfile = async function (bookingId) {
  try {
    const res = await fetch(`/api/admin/bookings/${bookingId}/customer-profile`);
    const data = await res.json();
    renderAdminViewUserModalData(data);
  } catch (err) {
    console.error('Failed to view customer profile:', err);
    showToast('Failed to load customer profile.', 'warning');
  }
};

window.openAdminDriverProfileModal = async function (driverId) {
  try {
    const res = await fetch(`/api/admin/drivers/${driverId}/profile`);
    const data = await res.json();
    renderAdminViewUserModalData(data);
  } catch (err) {
    console.error('Failed to view driver profile:', err);
    showToast('Failed to load driver profile.', 'warning');
  }
};

window.openEditUserFromView = function () {
  if (window.currentViewingUserId) {
    closeModal('admin-view-user-modal');
    openEditUserModal(window.currentViewingUserId);
  }
};

// ========================================================
// 1. SERVICE LOCATIONS MANAGEMENT (Admin)
// ========================================================
const getAdminCsrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

window.openAddLocationModal = function () {
  document.getElementById('admin-location-modal-title').textContent = 'Add Service Location';
  document.getElementById('admin-loc-id').value = '';
  document.getElementById('admin-loc-name').value = '';
  document.getElementById('admin-loc-state').value = '';
  document.getElementById('admin-loc-lat').value = '18.5204';
  document.getElementById('admin-loc-lng').value = '73.8567';
  document.getElementById('admin-loc-airport').value = '';
  document.getElementById('admin-loc-has-airport').checked = true;
  document.getElementById('admin-loc-active').checked = true;

  const modal = document.getElementById('admin-location-modal');
  if (modal) modal.classList.add('active');
};

window.openEditLocationModal = async function (id) {
  try {
    const res = await fetch(`/api/admin/locations/${id}`);
    const data = await res.json();
    if (!data.success || !data.location) return;

    const loc = data.location;
    document.getElementById('admin-location-modal-title').textContent = `Edit Location: ${loc.name}`;
    document.getElementById('admin-loc-id').value = loc.id;
    document.getElementById('admin-loc-name').value = loc.name;
    document.getElementById('admin-loc-state').value = loc.state;
    document.getElementById('admin-loc-lat').value = loc.latitude;
    document.getElementById('admin-loc-lng').value = loc.longitude;
    document.getElementById('admin-loc-airport').value = loc.airport_code || '';
    document.getElementById('admin-loc-has-airport').checked = Boolean(loc.has_airport_service);
    document.getElementById('admin-loc-active').checked = Boolean(loc.is_active);

    const modal = document.getElementById('admin-location-modal');
    if (modal) modal.classList.add('active');
  } catch (err) {
    console.error('Fetch location error:', err);
    showToast('Failed to load location details.', 'warning');
  }
};

window.saveAdminLocation = async function (e) {
  e.preventDefault();
  const id = document.getElementById('admin-loc-id').value;
  const isEdit = Boolean(id);

  const payload = {
    name: document.getElementById('admin-loc-name').value.trim(),
    state: document.getElementById('admin-loc-state').value.trim(),
    latitude: parseFloat(document.getElementById('admin-loc-lat').value),
    longitude: parseFloat(document.getElementById('admin-loc-lng').value),
    airport_code: document.getElementById('admin-loc-airport').value.trim().toUpperCase() || null,
    has_airport_service: document.getElementById('admin-loc-has-airport').checked,
    is_active: document.getElementById('admin-loc-active').checked,
  };

  const url = isEdit ? `/api/admin/locations/${id}` : '/api/admin/locations';
  const method = isEdit ? 'PUT' : 'POST';

  try {
    const res = await fetch(url, {
      method: method,
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': getAdminCsrfToken()
      },
      body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (res.ok && data.success) {
      showToast(data.message, 'success');
      closeModal('admin-location-modal');
      const loc = data.location;
      if (loc) {
        if (isEdit) {
          const row = document.getElementById(`admin-loc-row-${loc.id}`);
          if (row) {
            row.dataset.search = `${loc.name} ${loc.state} ${loc.airport_code || ''}`.toLowerCase();
            row.cells[0].innerHTML = `<strong>${loc.name}</strong>`;
            row.cells[1].textContent = loc.state;
            row.cells[2].textContent = `${loc.latitude}, ${loc.longitude}`;
            row.cells[3].innerHTML = loc.airport_code ? `<span class="admin-badge badge-primary">${loc.airport_code}</span>` : `<span style="color:#94a3b8; font-size:11px;">Standard</span>`;
            row.cells[4].innerHTML = loc.is_active ? `<span class="admin-badge badge-success" style="cursor:pointer;" onclick="toggleLocationStatus(${loc.id})" id="loc-status-badge-${loc.id}" title="Click to toggle">Active</span>` : `<span class="admin-badge badge-danger" style="cursor:pointer;" onclick="toggleLocationStatus(${loc.id})" id="loc-status-badge-${loc.id}" title="Click to toggle">Inactive</span>`;
          }
        } else {
          const tbody = document.getElementById('admin-locations-tbody');
          if (tbody) {
            const tr = document.createElement('tr');
            tr.id = `admin-loc-row-${loc.id}`;
            tr.dataset.search = `${loc.name} ${loc.state} ${loc.airport_code || ''}`.toLowerCase();
            tr.innerHTML = `
                <td><strong>${loc.name}</strong></td>
                <td>${loc.state}</td>
                <td style="font-family:monospace; font-size:11.5px; color:#475569;">${loc.latitude}, ${loc.longitude}</td>
                <td>${loc.airport_code ? `<span class="admin-badge badge-primary">${loc.airport_code}</span>` : `<span style="color:#94a3b8; font-size:11px;">Standard</span>`}</td>
                <td><span class="admin-badge ${loc.is_active ? 'badge-success' : 'badge-danger'}" style="cursor:pointer;" onclick="toggleLocationStatus(${loc.id})" id="loc-status-badge-${loc.id}" title="Click to toggle">${loc.is_active ? 'Active' : 'Inactive'}</span></td>
                <td style="text-align:right;">
                  <div class="admin-action-btn-group" style="justify-content:flex-end;">
                    <button type="button" class="admin-btn-action btn-action-edit" onclick="openEditLocationModal(${loc.id})" title="Edit Location">
                      <span class="material-symbols-outlined">edit</span>
                    </button>
                    <button type="button" class="admin-btn-action btn-action-delete" onclick="deleteLocation(${loc.id})" title="Delete Location">
                      <span class="material-symbols-outlined">delete</span>
                    </button>
                  </div>
                </td>
              `;
            tbody.prepend(tr);
          }
        }

        const totalLocs = document.querySelectorAll('#admin-locations-tbody tr[id^="admin-loc-row-"]').length;
        const locBadge = document.getElementById('admin-badge-locations-count');
        if (locBadge) locBadge.textContent = totalLocs;

        // Sync portal dropdowns and memory with updated/new locations
        await window.syncAllLocationDropdowns();
        if (typeof window.refreshDiscoveredLocations === 'function') {
          await window.refreshDiscoveredLocations();
        }
      }
    } else {
      showToast(data.message || 'Validation error while saving location.', 'danger');
    }
  } catch (err) {
    console.error('Save location error:', err);
    showToast('Network error while saving location.', 'warning');
  }
};

window.toggleLocationStatus = async function (id) {
  try {
    const res = await fetch(`/api/admin/locations/${id}/toggle`, {
      method: 'POST',
      headers: {
        'Accept': 'application/json',
        'X-CSRF-TOKEN': getAdminCsrfToken()
      }
    });
    const data = await res.json();
    if (data.success) {
      showToast(data.message, 'info');
      const badge = document.getElementById(`loc-status-badge-${id}`) || document.querySelector(`#admin-loc-row-${id} td:nth-child(5) .admin-badge`);
      if (badge && data.location) {
        const isActive = data.location.is_active;
        badge.className = `admin-badge ${isActive ? 'badge-success' : 'badge-danger'}`;
        badge.textContent = isActive ? 'Active' : 'Inactive';
      }
      await window.syncAllLocationDropdowns();
    }
  } catch (err) {
    showToast('Failed to toggle location status.', 'warning');
  }
};

window.deleteLocation = async function (id) {
  if (!confirm('Are you sure you want to delete this service location?')) return;
  try {
    const res = await fetch(`/api/admin/locations/${id}`, {
      method: 'DELETE',
      headers: {
        'Accept': 'application/json',
        'X-CSRF-TOKEN': getAdminCsrfToken()
      }
    });
    const data = await res.json();
    if (data.success) {
      showToast(data.message, 'success');
      const row = document.getElementById(`admin-loc-row-${id}`);
      if (row) row.remove();
      const totalLocs = document.querySelectorAll('#admin-locations-tbody tr[id^="admin-loc-row-"]').length;
      const locBadge = document.getElementById('admin-badge-locations-count');
      if (locBadge) locBadge.textContent = totalLocs;
      await window.syncAllLocationDropdowns();
      if (typeof window.refreshDiscoveredLocations === 'function') {
        await window.refreshDiscoveredLocations();
      }
    }
  } catch (err) {
    showToast('Failed to delete location.', 'warning');
  }
};

function escapeDiscoveredHtml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function updateDiscoveredPendingBadge(items) {
  const pendingBadge = document.getElementById('admin-badge-discovered-pending');
  if (!pendingBadge) return;
  const count = Array.isArray(items)
    ? items.filter(item => item.approval_status === 'pending').length
    : document.querySelectorAll('#admin-discovered-cities-tbody .admin-badge[data-status="pending"]').length;
  pendingBadge.textContent = count;
  pendingBadge.style.display = count > 0 ? 'inline-block' : 'none';
}

function renderDiscoveredCitiesTable(items) {
  const tbody = document.getElementById('admin-discovered-cities-tbody');
  if (!tbody) return;

  if (!Array.isArray(items) || items.length === 0) {
    tbody.innerHTML = '<tr id="admin-discovered-empty-row"><td colspan="6" style="text-align:center; padding:18px; color:#94a3b8;">No OpenStreetMap or out-of-region cities cached yet.</td></tr>';
    updateDiscoveredPendingBadge([]);
    return;
  }

  tbody.innerHTML = items.map(disc => {
    const status = disc.approval_status || 'cached';
    let badgeStyle = 'background:#e0f2fe; color:#0369a1;';
    let statusLabel = disc.is_beyond_region ? 'Beyond Region · Cached' : 'OSM Cached';
    if (status === 'pending') {
      badgeStyle = 'background:#fef3c7; color:#b45309;';
      statusLabel = 'Beyond Region · Pending Approval';
    } else if (status === 'approved') {
      badgeStyle = 'background:#dcfce7; color:#15803d;';
      statusLabel = 'Approved · In City List';
    } else if (status === 'dismissed') {
      badgeStyle = 'background:#f1f5f9; color:#64748b;';
      statusLabel = 'Dismissed';
    }

    const latStr = Number(disc.latitude || 0).toFixed(4);
    const lngStr = Number(disc.longitude || 0).toFixed(4);
    const hitsNum = Number(disc.hits || 0);
    const refHtml = disc.last_booking_reference
      ? `<span style="font-weight:600; color:#0f172a;">${escapeDiscoveredHtml(disc.last_booking_reference)}</span> · `
      : '';
    const subDisplay = disc.display_name && disc.display_name !== disc.name
      ? `<div style="font-size:11px; color:#64748b; max-width:240px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;" title="${escapeDiscoveredHtml(disc.display_name)}">${escapeDiscoveredHtml(disc.display_name)}</div>`
      : '';
    const actionsHtml = `<div class="admin-action-btn-group" style="justify-content:flex-end; gap:6px;">
      ${status !== 'approved'
        ? `<button type="button" class="btn btn-sm btn-primary" onclick="approveDiscoveredLocation(${disc.id}, this)" title="Approve & add to active Service Locations">
             <span class="material-symbols-outlined" style="font-size:15px;">add_location_alt</span>
             <span>Approve &amp; Add</span>
           </button>`
        : ''}
      <button type="button" class="btn btn-sm btn-outline" onclick="dismissDiscoveredLocation(${disc.id}, this)" title="Remove from OSM cache">
        <span>${status === 'pending' ? 'Dismiss' : 'Remove'}</span>
      </button>
    </div>`;

    return `
      <tr id="admin-discovered-row-${disc.id}">
        <td><strong>${escapeDiscoveredHtml(disc.name)}</strong>${subDisplay}</td>
        <td>${escapeDiscoveredHtml(disc.state || '—')}</td>
        <td style="font-family:monospace; font-size:11.5px; color:#475569;">${latStr}, ${lngStr}</td>
        <td><span class="admin-badge" id="discovered-status-badge-${disc.id}" data-status="${escapeDiscoveredHtml(status)}" style="${badgeStyle}">${statusLabel}</span></td>
        <td style="font-size:12px; color:#475569;">${refHtml}<span>${hitsNum} ${hitsNum === 1 ? 'hit' : 'hits'}</span></td>
        <td style="text-align:right;">${actionsHtml}</td>
      </tr>
    `;
  }).join('');

  updateDiscoveredPendingBadge(items);
}

window.refreshDiscoveredLocations = async function () {
  try {
    const res = await fetch('/api/admin/discovered-locations', {
      headers: { 'Accept': 'application/json' },
    });
    if (!res.ok) return;
    const data = await res.json();
    if (data && data.success) {
      renderDiscoveredCitiesTable(data.discovered_locations || []);
    }
  } catch (err) {
    console.warn('Failed to refresh discovered cities:', err);
  }
};

window.approveDiscoveredLocation = async function (id, btn) {
  if (btn) btn.disabled = true;
  try {
    const res = await fetch(`/api/admin/discovered-locations/${id}/approve`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': getAdminCsrfToken(),
      },
      body: JSON.stringify({ is_active: true }),
    });
    const data = await res.json();
    if (!res.ok || !data.success) {
      showToast(data?.message || 'Could not approve city.', 'danger');
      if (btn) btn.disabled = false;
      return;
    }

    showToast(data.message || 'City approved and added to active city list.', 'success');

    const loc = data.location;
    if (loc && !document.getElementById(`admin-loc-row-${loc.id}`)) {
      const tbody = document.getElementById('admin-locations-tbody');
      if (tbody) {
        const emptyRow = tbody.querySelector('td[colspan="6"]')?.closest('tr');
        if (emptyRow) emptyRow.remove();

        const tr = document.createElement('tr');
        tr.id = `admin-loc-row-${loc.id}`;
        tr.dataset.search = `${loc.name} ${loc.state || ''} ${loc.airport_code || ''}`.toLowerCase();
        tr.innerHTML = `
          <td><strong>${escapeDiscoveredHtml(loc.name)}</strong></td>
          <td>${escapeDiscoveredHtml(loc.state || 'India')}</td>
          <td style="font-family:monospace; font-size:11.5px; color:#475569;">${loc.latitude}, ${loc.longitude}</td>
          <td>${loc.airport_code ? `<span class="admin-badge badge-primary">${escapeDiscoveredHtml(loc.airport_code)}</span>` : `<span style="color:#94a3b8; font-size:11px;">Standard</span>`}</td>
          <td><span class="admin-badge ${loc.is_active ? 'badge-success' : 'badge-danger'}" style="cursor:pointer;" onclick="toggleLocationStatus(${loc.id})" id="loc-status-badge-${loc.id}" title="Click to toggle">${loc.is_active ? 'Active' : 'Inactive'}</span></td>
          <td style="text-align:right;">
            <div class="admin-action-btn-group" style="justify-content:flex-end;">
              <button type="button" class="admin-btn-action btn-action-edit" onclick="openEditLocationModal(${loc.id})" title="Edit Location"><span class="material-symbols-outlined">edit</span></button>
              <button type="button" class="admin-btn-action btn-action-delete" onclick="deleteLocation(${loc.id})" title="Delete Location"><span class="material-symbols-outlined">delete</span></button>
            </div>
          </td>
        `;
        tbody.prepend(tr);
      }
    }

    const totalLocs = document.querySelectorAll('#admin-locations-tbody tr[id^="admin-loc-row-"]').length;
    const locBadge = document.getElementById('admin-badge-locations-count');
    if (locBadge) locBadge.textContent = totalLocs;

    document.getElementById(`admin-discovered-row-${id}`)?.remove();
    locationSearchCache.clear();
    await window.syncAllLocationDropdowns();
    await window.refreshDiscoveredLocations();
  } catch (err) {
    console.error('Approve discovered city error:', err);
    showToast('Network error while approving city.', 'warning');
    if (btn) btn.disabled = false;
  }
};

window.dismissDiscoveredLocation = async function (id, btn) {
  if (btn) btn.disabled = true;
  try {
    const res = await fetch(`/api/admin/discovered-locations/${id}/dismiss`, {
      method: 'POST',
      headers: {
        'Accept': 'application/json',
        'X-CSRF-TOKEN': getAdminCsrfToken(),
      },
    });
    const data = await res.json();
    if (!res.ok || !data.success) {
      showToast(data?.message || 'Could not dismiss city.', 'danger');
      if (btn) btn.disabled = false;
      return;
    }
    showToast(data.message || 'Location removed from OSM cache.', 'info');
    document.getElementById(`admin-discovered-row-${id}`)?.remove();
    await window.refreshDiscoveredLocations();
  } catch (err) {
    console.error('Dismiss discovered city error:', err);
    showToast('Network error while dismissing city.', 'warning');
    if (btn) btn.disabled = false;
  }
};

// ========================================================
// 1B. OUTSTATION CAB ROUTES MANAGEMENT (Admin)
// ========================================================
window.setCabRouteCalcMode = function (mode, labelText) {
  const modeInput = document.getElementById('admin-cab-route-calc-mode');
  const statusEl = document.getElementById('admin-cab-route-calc-status');
  const apiBtn = document.getElementById('admin-cab-route-mode-api-btn');
  const manualBtn = document.getElementById('admin-cab-route-mode-manual-btn');

  if (modeInput) modeInput.value = mode;
  if (apiBtn && manualBtn) {
    if (mode === 'api') {
      apiBtn.classList.remove('btn-secondary');
      apiBtn.classList.add('btn-primary');
      manualBtn.classList.remove('btn-primary');
      manualBtn.classList.add('btn-secondary');
    } else {
      manualBtn.classList.remove('btn-secondary');
      manualBtn.classList.add('btn-primary');
      apiBtn.classList.remove('btn-primary');
      apiBtn.classList.add('btn-secondary');
    }
  }
  if (statusEl) {
    if (labelText) {
      statusEl.textContent = labelText;
    } else {
      statusEl.textContent = mode === 'api' ? 'Mode: Calculated via API' : 'Mode: Manual Entry';
    }
    statusEl.style.color = mode === 'api' ? '#0f766e' : '#64748b';
  }
};

window.onCabRouteEndpointInput = function () {
  ['admin-cab-route-from-lat', 'admin-cab-route-from-lng', 'admin-cab-route-to-lat', 'admin-cab-route-to-lng'].forEach((id) => {
    const el = document.getElementById(id);
    if (el) el.value = '';
  });
};

function estimateCabRouteTimeFromKm(km) {
  const numKm = Number(km || 0);
  if (!numKm || numKm <= 0) return '4h 30m';
  const totalMins = Math.max(30, Math.round((numKm / 48) * 60 / 5) * 5);
  const h = Math.floor(totalMins / 60);
  const m = totalMins % 60;
  return m > 0 ? `${h}h ${m}m` : `${h}h`;
}

function syncCabRoutePlaceholderRates() {
  ['hatchback', 'sedan', 'suv', 'innova', 'tempo', 'luxury'].forEach((key) => {
    const el = document.getElementById(`admin-cab-route-${key}-fare`);
    const fleet = FLEET_TYPES && FLEET_TYPES[key];
    if (el && fleet) {
      const base = Number(fleet.baseFareMin || 0);
      const rate = Number(fleet.ratePerKm || 0);
      el.placeholder = base > 0 ? `Auto (₹${base} + ₹${rate}/km)` : `Auto (₹${rate}/km)`;
    }
  });
}

window.swapQuickAddRouteCities = function () {
  const fromEl = document.getElementById('admin-bt-quick-from');
  const toEl = document.getElementById('admin-bt-quick-to');
  if (!fromEl || !toEl) return;
  const tmp = fromEl.value;
  fromEl.value = toEl.value;
  toEl.value = tmp;
};

window.quickCalculateAndOpenRouteModal = function () {
  const fromVal = document.getElementById('admin-bt-quick-from')?.value.trim() || '';
  const toVal = document.getElementById('admin-bt-quick-to')?.value.trim() || '';
  window.openAddCabRouteModal();
  if (fromVal) document.getElementById('admin-cab-route-from').value = fromVal;
  if (toVal) document.getElementById('admin-cab-route-to').value = toVal;
  if (fromVal && toVal) {
    window.calculateAdminCabRouteDistance();
  }
};

window.swapAdminCabRouteCities = function () {
  const fromEl = document.getElementById('admin-cab-route-from');
  const toEl = document.getElementById('admin-cab-route-to');
  if (!fromEl || !toEl) return;
  const tmpCity = fromEl.value;
  fromEl.value = toEl.value;
  toEl.value = tmpCity;

  const swapIds = [
    ['admin-cab-route-from-lat', 'admin-cab-route-to-lat'],
    ['admin-cab-route-from-lng', 'admin-cab-route-to-lng'],
  ];
  swapIds.forEach(([aId, bId]) => {
    const aEl = document.getElementById(aId);
    const bEl = document.getElementById(bId);
    if (aEl && bEl) {
      const t = aEl.value;
      aEl.value = bEl.value;
      bEl.value = t;
    }
  });
  window.scheduleAdminCabRouteFarePreview();
};

window.calculateAdminCabRoutePopupAll = async function () {
  const distEl = document.getElementById('admin-cab-route-dist');
  const timeEl = document.getElementById('admin-cab-route-time');
  const fromCity = document.getElementById('admin-cab-route-from')?.value.trim() || '';
  const toCity = document.getElementById('admin-cab-route-to')?.value.trim() || '';
  const distVal = parseFloat(distEl?.value || '');

  if ((!distVal || distVal < 1) && fromCity && toCity) {
    await window.calculateAdminCabRouteDistance();
    return;
  }

  if (distVal >= 1 && timeEl && (!timeEl.value.trim() || timeEl.dataset.manualTime !== '1')) {
    timeEl.value = estimateCabRouteTimeFromKm(distVal);
  }

  if (typeof window.refreshAdminCabRouteFarePreview === 'function') {
    await window.refreshAdminCabRouteFarePreview();
  }
};

window.autoFillCabRouteCarFaresFromKm = function () {
  const distKm = parseFloat(document.getElementById('admin-cab-route-dist')?.value || '');
  if (!distKm || isNaN(distKm) || distKm < 1) {
    showToast('Enter Distance (KM) or calculate via API first.', 'warning');
    return;
  }
  const toll = parseFloat(document.getElementById('admin-cab-route-toll')?.value || '0') || 0;
  ['hatchback', 'sedan', 'suv', 'innova', 'tempo', 'luxury'].forEach((key) => {
    const input = document.getElementById(`admin-cab-route-${key}-fare`);
    const fleet = FLEET_TYPES && FLEET_TYPES[key];
    if (input && fleet) {
      const suggested = Math.round(Number(fleet.baseFareMin || 0) + (distKm * Number(fleet.ratePerKm || 12.5)) + toll);
      input.value = suggested;
    }
  });
  showToast('Suggested car-type fares calculated from KM rates + toll.', 'info');
  window.refreshAdminCabRouteFarePreview();
};

window.clearCabRouteCarFareOverrides = function () {
  ['hatchback', 'sedan', 'suv', 'innova', 'tempo', 'luxury'].forEach((key) => {
    const input = document.getElementById(`admin-cab-route-${key}-fare`);
    if (input) input.value = '';
  });
  showToast('Custom overrides cleared — dynamic KM formula active.', 'info');
  window.refreshAdminCabRouteFarePreview();
};

window.submitCabRouteAndAddAnother = function () {
  const nextFlag = document.getElementById('admin-cab-route-save-next');
  if (nextFlag) nextFlag.value = '1';
  const form = document.getElementById('admin-cab-route-form');
  if (form) {
    if (typeof form.requestSubmit === 'function') {
      form.requestSubmit();
    } else {
      form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
    }
  }
};

window.onCabRouteManualMetricEdit = function (field) {
  const timeEl = document.getElementById('admin-cab-route-time');
  const distEl = document.getElementById('admin-cab-route-dist');
  if (field === 'time' && timeEl) {
    timeEl.dataset.manualTime = '1';
  }
  if (field === 'dist' && distEl && timeEl && timeEl.dataset.manualTime !== '1') {
    const km = parseFloat(distEl.value);
    if (km >= 1) {
      timeEl.value = estimateCabRouteTimeFromKm(km);
    }
  }
  const modeInput = document.getElementById('admin-cab-route-calc-mode');
  if (modeInput && modeInput.value === 'api') {
    window.setCabRouteCalcMode('manual', 'Mode: Manual Override (Edited)');
  }
  if (typeof window.scheduleAdminCabRouteFarePreview === 'function') {
    window.scheduleAdminCabRouteFarePreview();
  }
};

window.calculateAdminCabRouteDistance = async function () {
  const fromCity = document.getElementById('admin-cab-route-from')?.value.trim() || '';
  const toCity = document.getElementById('admin-cab-route-to')?.value.trim() || '';
  if (!fromCity || !toCity) {
    showToast('Enter both From City and To City before calculating KM via API.', 'warning');
    return;
  }

  const btn = document.getElementById('admin-cab-route-mode-api-btn');
  const statusEl = document.getElementById('admin-cab-route-calc-status');
  const originalHtml = btn ? btn.innerHTML : '';
  if (btn) {
    btn.disabled = true;
    btn.innerHTML = '<span class="material-symbols-outlined" style="font-size:14px;">hourglass_top</span><span>Calculating...</span>';
  }
  if (statusEl) {
    statusEl.textContent = 'Querying route API...';
    statusEl.style.color = '#0284c7';
  }

  try {
    const res = await fetch('/api/admin/cab-routes/calculate-distance', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': getAdminCsrfToken(),
      },
      body: JSON.stringify({
        from_city: fromCity,
        to_city: toCity,
      }),
    });
    const payload = await res.json();
    if (!res.ok || !payload.success || !payload.data) {
      window.setCabRouteCalcMode('manual', 'API unavailable — Enter KM manually');
      showToast(payload.message || 'Could not resolve distance via API. Enter KM manually.', 'warning');
      return;
    }

    const d = payload.data;
    document.getElementById('admin-cab-route-dist').value = d.distance_km;
    document.getElementById('admin-cab-route-time').value = d.estimated_time;
    document.getElementById('admin-cab-route-toll').value = Math.round(Number(d.base_toll || 0));

    if (d.from_lat != null) document.getElementById('admin-cab-route-from-lat').value = d.from_lat;
    if (d.from_lng != null) document.getElementById('admin-cab-route-from-lng').value = d.from_lng;
    if (d.to_lat != null) document.getElementById('admin-cab-route-to-lat').value = d.to_lat;
    if (d.to_lng != null) document.getElementById('admin-cab-route-to-lng').value = d.to_lng;

    const sourceLabel = String(d.source || '').includes('osrm_route')
      ? 'OSRM Road API'
      : (String(d.source || '').includes('osm_geocode') ? 'OSM Geocode + Estimate' : 'Location Matrix API');
    window.setCabRouteCalcMode('api', `Calculated via ${sourceLabel} (${d.distance_km} KM)`);
    showToast(`Distance calculated via ${sourceLabel}: ${d.distance_km} KM (${d.estimated_time})`, 'success');
    if (typeof window.refreshAdminCabRouteFarePreview === 'function') {
      window.refreshAdminCabRouteFarePreview();
    }
  } catch (err) {
    console.error('Calculate cab route distance error:', err);
    window.setCabRouteCalcMode('manual', 'API error — Enter KM manually');
    showToast('Failed to reach distance API. You can enter KM manually.', 'warning');
  } finally {
    if (btn) {
      btn.disabled = false;
      btn.innerHTML = originalHtml;
    }
  }
};

window.openAddCabRouteModal = function () {
  document.getElementById('admin-cab-route-modal-title').textContent = 'Add Outstation Cab Route';
  document.getElementById('admin-cab-route-id').value = '';
  const nextFlag = document.getElementById('admin-cab-route-save-next');
  if (nextFlag) nextFlag.value = '0';
  document.getElementById('admin-cab-route-from').value = '';
  document.getElementById('admin-cab-route-to').value = '';
  ['admin-cab-route-from-lat', 'admin-cab-route-from-lng', 'admin-cab-route-to-lat', 'admin-cab-route-to-lng'].forEach((id) => {
    const el = document.getElementById(id);
    if (el) el.value = '';
  });
  document.getElementById('admin-cab-route-dist').value = '';
  const timeEl = document.getElementById('admin-cab-route-time');
  if (timeEl) {
    timeEl.value = '4h 30m';
    timeEl.dataset.manualTime = '0';
  }
  document.getElementById('admin-cab-route-toll').value = '0';
  if (document.getElementById('admin-cab-route-additional-amount')) document.getElementById('admin-cab-route-additional-amount').value = '';
  if (document.getElementById('admin-cab-route-additional-label')) document.getElementById('admin-cab-route-additional-label').value = '';
  window.setCabRouteCalcMode('manual', 'Mode: Manual or Calculate via API');
  if (document.getElementById('admin-cab-route-schedule')) document.getElementById('admin-cab-route-schedule').value = '06:00 AM, 11:30 AM, 04:00 PM, 09:30 PM';
  if (document.getElementById('admin-cab-route-freq')) document.getElementById('admin-cab-route-freq').value = 'Daily Express';
  if (document.getElementById('admin-cab-route-hatchback-fare')) document.getElementById('admin-cab-route-hatchback-fare').value = '';
  if (document.getElementById('admin-cab-route-sedan-fare')) document.getElementById('admin-cab-route-sedan-fare').value = '';
  if (document.getElementById('admin-cab-route-suv-fare')) document.getElementById('admin-cab-route-suv-fare').value = '';
  if (document.getElementById('admin-cab-route-innova-fare')) document.getElementById('admin-cab-route-innova-fare').value = '';
  if (document.getElementById('admin-cab-route-tempo-fare')) document.getElementById('admin-cab-route-tempo-fare').value = '';
  if (document.getElementById('admin-cab-route-luxury-fare')) document.getElementById('admin-cab-route-luxury-fare').value = '';
  if (document.getElementById('admin-cab-route-roundtrip-discount')) document.getElementById('admin-cab-route-roundtrip-discount').value = '0';
  if (document.getElementById('admin-cab-route-default-car-type')) document.getElementById('admin-cab-route-default-car-type').value = '';
  document.getElementById('admin-cab-route-active').checked = true;

  syncCabRoutePlaceholderRates();

  const saveNextBtn = document.getElementById('admin-cab-route-save-next-btn');
  if (saveNextBtn) saveNextBtn.style.display = 'inline-flex';
  const delBtn = document.getElementById('admin-cab-route-delete-btn');
  if (delBtn) delBtn.style.display = 'none';

  window.renderAdminCabRouteFarePreview(null);

  const modal = document.getElementById('admin-cab-route-modal');
  if (modal) modal.classList.add('active');
};

let adminCabRoutePreviewTimer = null;
let adminCabRoutePreviewReqId = 0;

window.renderAdminCabRouteFarePreview = function (preview) {
  const bodyEl = document.getElementById('admin-cab-route-fare-preview-body');
  const statusEl = document.getElementById('admin-cab-route-preview-status');
  if (!bodyEl) return;

  if (!preview || !Array.isArray(preview.fleets) || preview.fleets.length === 0) {
    if (statusEl) {
      statusEl.textContent = 'Enter Distance (KM)';
      statusEl.style.background = '#e2e8f0';
      statusEl.style.color = '#475569';
    }
    bodyEl.innerHTML = '<span style="color:#64748b;">Enter highway distance (KM) or calculate via API to preview the exact fare the customer will see.</span>';
    return;
  }

  if (statusEl) {
    statusEl.textContent = `${preview.distance_km} KM One-Way / ${preview.roundtrip_distance_km} KM Round-Trip`;
    statusEl.style.background = '#e0f2fe';
    statusEl.style.color = '#0369a1';
  }

  const formatMoney = (val) => `₹${Math.round(Number(val || 0)).toLocaleString('en-IN')}`;
  const renderLegCell = (leg, isPreferred, isCustom) => {
    if (!leg) return '<span style="color:#94a3b8;">—</span>';
    const hasPromo = leg.discount_fare > 0 && leg.coupon && leg.coupon.applied;
    const totalHtml = `<strong style="font-size:13px; color:${isPreferred ? '#0369a1' : '#0f172a'};">${formatMoney(leg.total_amount)}</strong>`;
    const strikeHtml = hasPromo
      ? ` <span style="font-size:10.5px; color:#94a3b8; text-decoration:line-through;">${formatMoney(leg.subtotal)}</span>`
      : '';

    const parts = [];
    if (isCustom) {
      parts.push(`Override Base ${formatMoney(leg.base_fare)}`);
    } else if (Number(leg.fixed_base_fare || 0) > 0) {
      parts.push(`Base ${formatMoney(leg.fixed_base_fare)} + ₹${leg.rate_per_km}/km`);
    } else {
      parts.push(`₹${leg.rate_per_km}/km`);
    }
    if (Number(leg.route_additional_fare || 0) > 0) parts.push(`+Route Addl ${formatMoney(leg.route_additional_fare)}`);
    if (Number(leg.addon_fare || 0) > 0) parts.push(`+Allow ${formatMoney(leg.addon_fare)}`);
    if (Number(leg.custom_price_fields_fare || 0) > 0) parts.push(`+Fields ${formatMoney(leg.custom_price_fields_fare)}`);

    const promoBadge = hasPromo
      ? `<div style="margin-top:2px;"><span class="admin-badge badge-success" style="font-size:9.5px; padding:1px 6px;">-${formatMoney(leg.discount_fare)} (${escapeHtml(leg.coupon.code)})</span></div>`
      : '';

    return `
      <div>${totalHtml}${strikeHtml}</div>
      <div style="font-size:10px; color:#64748b; line-height:1.35;">${escapeHtml(parts.join(' • '))}</div>
      ${promoBadge}
    `;
  };

  const rowsHtml = preview.fleets.map(f => {
    const prefBadge = f.is_preferred
      ? ' <span class="admin-badge badge-info" style="font-size:9px; padding:1px 5px;">Preferred</span>'
      : '';
    const modeTag = f.has_custom_route_fare
      ? '<span style="font-size:9.5px; color:#0369a1; font-weight:700;">Custom Route Fare</span>'
      : `<span style="font-size:9.5px; color:#64748b;">KM Formula • ${f.seats} Seats</span>`;
    return `
      <tr style="${f.is_preferred ? 'background:#f0f9ff;' : ''}">
        <td style="padding:6px 8px; border-bottom:1px solid #e2e8f0; vertical-align:top;">
          <div style="font-weight:700; color:#0f172a;">${escapeHtml(f.name)}${prefBadge}</div>
          <div>${modeTag}</div>
        </td>
        <td style="padding:6px 8px; border-bottom:1px solid #e2e8f0; vertical-align:top;">
          ${renderLegCell(f.oneway, f.is_preferred, f.has_custom_route_fare)}
        </td>
        <td style="padding:6px 8px; border-bottom:1px solid #e2e8f0; vertical-align:top;">
          ${renderLegCell(f.roundtrip, f.is_preferred, f.has_custom_route_fare)}
        </td>
      </tr>
    `;
  }).join('');

  const summaryBits = [`Toll in Formula: ${formatMoney(preview.base_toll)}`];
  if (Number(preview.roundtrip_discount_pct || 0) > 0) summaryBits.push(`RT Disc: ${preview.roundtrip_discount_pct}%`);
  if (Number(preview.additional_amount || 0) > 0) {
    const lbl = preview.additional_amount_label ? `${preview.additional_amount_label}: ` : 'Route Additional: ';
    summaryBits.push(`${lbl}${formatMoney(preview.additional_amount)}`);
  }
  if (Number(preview.driver_day_allowance || 0) > 0) summaryBits.push(`Driver Allowance: ${formatMoney(preview.driver_day_allowance)}`);

  bodyEl.innerHTML = `
    <div style="overflow-x:auto; border:1px solid #e2e8f0; border-radius:6px; background:#fff;">
      <table style="width:100%; border-collapse:collapse; font-size:11.5px; text-align:left;">
        <thead>
          <tr style="background:#f1f5f9; color:#334155; font-size:10.5px; text-transform:uppercase; letter-spacing:0.03em;">
            <th style="padding:6px 8px; border-bottom:1px solid #e2e8f0;">Car Type</th>
            <th style="padding:6px 8px; border-bottom:1px solid #e2e8f0;">Customer One-Way</th>
            <th style="padding:6px 8px; border-bottom:1px solid #e2e8f0;">Customer Round-Trip</th>
          </tr>
        </thead>
        <tbody>${rowsHtml}</tbody>
      </table>
    </div>
    <div style="margin-top:6px; font-size:10.5px; color:#475569; display:flex; flex-wrap:wrap; gap:6px 12px;">
      ${summaryBits.map(b => `<span>• ${escapeHtml(b)}</span>`).join('')}
    </div>
  `;
};

window.refreshAdminCabRouteFarePreview = async function () {
  const distRaw = document.getElementById('admin-cab-route-dist')?.value;
  const distKm = parseFloat(distRaw);
  if (!distRaw || isNaN(distKm) || distKm < 1) {
    window.renderAdminCabRouteFarePreview(null);
    return;
  }

  const statusEl = document.getElementById('admin-cab-route-preview-status');
  if (statusEl) {
    statusEl.textContent = 'Calculating...';
    statusEl.style.background = '#fef3c7';
    statusEl.style.color = '#92400e';
  }

  const reqId = ++adminCabRoutePreviewReqId;
  const numOrNull = (id) => {
    const v = document.getElementById(id)?.value;
    return v !== undefined && v !== null && String(v).trim() !== '' ? parseFloat(v) : null;
  };

  try {
    const res = await fetch('/api/admin/cab-routes/preview-fares', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': getAdminCsrfToken(),
      },
      body: JSON.stringify({
        route_id: numOrNull('admin-cab-route-id'),
        from_city: document.getElementById('admin-cab-route-from')?.value.trim() || 'Origin',
        to_city: document.getElementById('admin-cab-route-to')?.value.trim() || 'Destination',
        distance_km: distKm,
        estimated_time: document.getElementById('admin-cab-route-time')?.value.trim() || '—',
        base_toll: numOrNull('admin-cab-route-toll') ?? 0,
        additional_amount: numOrNull('admin-cab-route-additional-amount') ?? 0,
        additional_amount_label: document.getElementById('admin-cab-route-additional-label')?.value.trim() || null,
        roundtrip_discount_pct: numOrNull('admin-cab-route-roundtrip-discount') ?? 0,
        hatchback_fare: numOrNull('admin-cab-route-hatchback-fare'),
        sedan_fare: numOrNull('admin-cab-route-sedan-fare'),
        suv_fare: numOrNull('admin-cab-route-suv-fare'),
        innova_fare: numOrNull('admin-cab-route-innova-fare'),
        tempo_fare: numOrNull('admin-cab-route-tempo-fare'),
        luxury_fare: numOrNull('admin-cab-route-luxury-fare'),
        default_car_type: document.getElementById('admin-cab-route-default-car-type')?.value || null,
      }),
    });
    const data = await res.json();
    if (reqId !== adminCabRoutePreviewReqId) return;
    if (res.ok && data.success && data.customer_fare_preview) {
      window.renderAdminCabRouteFarePreview(data.customer_fare_preview);
    }
  } catch (err) {
    console.warn('Preview cab route fares error:', err);
  }
};

window.scheduleAdminCabRouteFarePreview = function () {
  if (adminCabRoutePreviewTimer) clearTimeout(adminCabRoutePreviewTimer);
  adminCabRoutePreviewTimer = setTimeout(() => {
    window.refreshAdminCabRouteFarePreview();
  }, 180);
};

window.openEditCabRouteModal = async function (id) {
  try {
    const res = await fetch(`/api/admin/cab-routes/${id}`);
    const data = await res.json();
    if (!data.success || !data.route) return;

    const route = data.route;
    document.getElementById('admin-cab-route-modal-title').textContent = `Edit Cab Route: ${route.from_city} ➔ ${route.to_city}`;
    document.getElementById('admin-cab-route-id').value = route.id;
    document.getElementById('admin-cab-route-from').value = route.from_city;
    document.getElementById('admin-cab-route-to').value = route.to_city;
    if (document.getElementById('admin-cab-route-from-lat')) document.getElementById('admin-cab-route-from-lat').value = route.from_lat ?? '';
    if (document.getElementById('admin-cab-route-from-lng')) document.getElementById('admin-cab-route-from-lng').value = route.from_lng ?? '';
    if (document.getElementById('admin-cab-route-to-lat')) document.getElementById('admin-cab-route-to-lat').value = route.to_lat ?? '';
    if (document.getElementById('admin-cab-route-to-lng')) document.getElementById('admin-cab-route-to-lng').value = route.to_lng ?? '';
    document.getElementById('admin-cab-route-dist').value = route.distance_km;
    const editTimeEl = document.getElementById('admin-cab-route-time');
    if (editTimeEl) {
      editTimeEl.value = route.estimated_time;
      editTimeEl.dataset.manualTime = '1';
    }
    const nextFlag = document.getElementById('admin-cab-route-save-next');
    if (nextFlag) nextFlag.value = '0';
    const saveNextBtn = document.getElementById('admin-cab-route-save-next-btn');
    if (saveNextBtn) saveNextBtn.style.display = 'none';
    syncCabRoutePlaceholderRates();
    document.getElementById('admin-cab-route-toll').value = route.base_toll || 0;
    if (document.getElementById('admin-cab-route-additional-amount')) document.getElementById('admin-cab-route-additional-amount').value = route.additional_amount != null ? route.additional_amount : '';
    if (document.getElementById('admin-cab-route-additional-label')) document.getElementById('admin-cab-route-additional-label').value = route.additional_amount_label || '';
    window.setCabRouteCalcMode('manual', 'Mode: Saved / Manual (or Recalculate via API)');
    if (document.getElementById('admin-cab-route-schedule')) document.getElementById('admin-cab-route-schedule').value = route.departure_schedule || '';
    if (document.getElementById('admin-cab-route-freq')) document.getElementById('admin-cab-route-freq').value = route.schedule_frequency || 'Daily Express';
    if (document.getElementById('admin-cab-route-hatchback-fare')) document.getElementById('admin-cab-route-hatchback-fare').value = route.hatchback_fare || '';
    if (document.getElementById('admin-cab-route-sedan-fare')) document.getElementById('admin-cab-route-sedan-fare').value = route.sedan_fare || '';
    if (document.getElementById('admin-cab-route-suv-fare')) document.getElementById('admin-cab-route-suv-fare').value = route.suv_fare || '';
    if (document.getElementById('admin-cab-route-innova-fare')) document.getElementById('admin-cab-route-innova-fare').value = route.innova_fare || '';
    if (document.getElementById('admin-cab-route-tempo-fare')) document.getElementById('admin-cab-route-tempo-fare').value = route.tempo_fare || '';
    if (document.getElementById('admin-cab-route-luxury-fare')) document.getElementById('admin-cab-route-luxury-fare').value = route.luxury_fare || '';
    if (document.getElementById('admin-cab-route-roundtrip-discount')) document.getElementById('admin-cab-route-roundtrip-discount').value = route.roundtrip_discount_pct || 0;
    if (document.getElementById('admin-cab-route-default-car-type')) document.getElementById('admin-cab-route-default-car-type').value = (route.default_car_type || '').toLowerCase();
    document.getElementById('admin-cab-route-active').checked = Boolean(route.is_active);

    if (data.customer_fare_preview) {
      window.renderAdminCabRouteFarePreview(data.customer_fare_preview);
    } else {
      window.refreshAdminCabRouteFarePreview();
    }

    const delBtn = document.getElementById('admin-cab-route-delete-btn');
    if (delBtn) delBtn.style.display = 'inline-flex';

    const modal = document.getElementById('admin-cab-route-modal');
    if (modal) modal.classList.add('active');
  } catch (err) {
    console.error('Fetch cab route error:', err);
    showToast('Failed to load cab route details.', 'warning');
  }
};

window.saveCabRoute = async function (e) {
  e.preventDefault();
  const id = document.getElementById('admin-cab-route-id').value;
  const isEdit = Boolean(id);

  const fromLatVal = document.getElementById('admin-cab-route-from-lat')?.value;
  const fromLngVal = document.getElementById('admin-cab-route-from-lng')?.value;
  const toLatVal = document.getElementById('admin-cab-route-to-lat')?.value;
  const toLngVal = document.getElementById('admin-cab-route-to-lng')?.value;

  const payload = {
    from_city: document.getElementById('admin-cab-route-from').value.trim(),
    to_city: document.getElementById('admin-cab-route-to').value.trim(),
    distance_km: parseFloat(document.getElementById('admin-cab-route-dist').value),
    estimated_time: document.getElementById('admin-cab-route-time').value.trim(),
    base_toll: parseFloat(document.getElementById('admin-cab-route-toll').value) || 0,
    additional_amount: document.getElementById('admin-cab-route-additional-amount')?.value !== '' ? parseFloat(document.getElementById('admin-cab-route-additional-amount').value) : null,
    additional_amount_label: document.getElementById('admin-cab-route-additional-label')?.value.trim() || null,
    ...(fromLatVal !== '' && fromLngVal !== '' ? { from_lat: parseFloat(fromLatVal), from_lng: parseFloat(fromLngVal) } : {}),
    ...(toLatVal !== '' && toLngVal !== '' ? { to_lat: parseFloat(toLatVal), to_lng: parseFloat(toLngVal) } : {}),
    departure_schedule: document.getElementById('admin-cab-route-schedule')?.value.trim() || null,
    schedule_frequency: document.getElementById('admin-cab-route-freq')?.value || 'Daily Express',
    hatchback_fare: document.getElementById('admin-cab-route-hatchback-fare')?.value ? parseFloat(document.getElementById('admin-cab-route-hatchback-fare').value) : null,
    sedan_fare: document.getElementById('admin-cab-route-sedan-fare')?.value ? parseFloat(document.getElementById('admin-cab-route-sedan-fare').value) : null,
    suv_fare: document.getElementById('admin-cab-route-suv-fare')?.value ? parseFloat(document.getElementById('admin-cab-route-suv-fare').value) : null,
    innova_fare: document.getElementById('admin-cab-route-innova-fare')?.value ? parseFloat(document.getElementById('admin-cab-route-innova-fare').value) : null,
    tempo_fare: document.getElementById('admin-cab-route-tempo-fare')?.value ? parseFloat(document.getElementById('admin-cab-route-tempo-fare').value) : null,
    luxury_fare: document.getElementById('admin-cab-route-luxury-fare')?.value ? parseFloat(document.getElementById('admin-cab-route-luxury-fare').value) : null,
    roundtrip_discount_pct: document.getElementById('admin-cab-route-roundtrip-discount')?.value ? parseFloat(document.getElementById('admin-cab-route-roundtrip-discount').value) : 0,
    default_car_type: document.getElementById('admin-cab-route-default-car-type')?.value || null,
    is_active: document.getElementById('admin-cab-route-active').checked,
  };

  const url = isEdit ? `/api/admin/cab-routes/${id}` : '/api/admin/cab-routes';
  const method = isEdit ? 'PUT' : 'POST';

  try {
    const res = await fetch(url, {
      method: method,
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': getAdminCsrfToken()
      },
      body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (res.ok && data.success) {
      showToast(data.message, 'success');
      const saveAndAddAnother = !isEdit && document.getElementById('admin-cab-route-save-next')?.value === '1';
      if (saveAndAddAnother) {
        window.openAddCabRouteModal();
      } else {
        closeModal('admin-cab-route-modal');
      }
      const r = data.route;
      if (r) {
        if (Array.isArray(window.INITIAL_CAB_ROUTES)) {
          const idx = window.INITIAL_CAB_ROUTES.findIndex(item => item.id === r.id);
          if (idx >= 0) window.INITIAL_CAB_ROUTES[idx] = r;
          else window.INITIAL_CAB_ROUTES.unshift(r);
        }
        const nightRate = Number(window.PLATFORM_SETTINGS?.addon_night_allowance_rate ?? 400);
        const minKmPerDay = Number(window.PLATFORM_SETTINGS?.roundtrip_min_km_per_day ?? 250);
        const rtDisc = r.roundtrip_discount_pct > 0 ? `${r.roundtrip_discount_pct}% Return Disc.` : `${minKmPerDay} KM/Day Min`;
        const routeCarBadge = r.default_car_type ? `<div style="margin-top:3px;"><span class="admin-badge badge-secondary" style="font-size:9.5px; padding:1px 5px;" title="Specific Car Type">Car: ${String(r.default_car_type).toUpperCase()}</span></div>` : '';
        const rtCarCellHtml = r.default_car_type
          ? `<span class="admin-badge badge-secondary" style="font-size:10px; padding:2px 6px;">Car: ${String(r.default_car_type).toUpperCase()}</span>`
          : `<span style="font-size:11px; color:#94a3b8;">Any Car Type</span>`;
        const scheduleHtml = r.departure_schedule ? `<div style="font-size:11px; color:#0284c7; font-weight:600; margin-top:2px;">⏱️ ${r.departure_schedule} <span class="admin-badge badge-info" style="font-size:9px; padding:1px 5px;">${r.schedule_frequency || 'Daily Express'}</span></div>` : '<div style="font-size:11px; color:#64748b;">Daily Corridor &bull; On-Demand 24x7</div>';
        const fareScheduleHtml = window.buildRouteFareScheduleHtml(r, false);
        const rtFareScheduleHtml = window.buildRouteFareScheduleHtml(r, true);

        // Update helper for route row
        const updateRow = (row, isBt = false) => {
          if (!row) return;
          row.dataset.status = r.is_active ? 'active' : 'inactive';
          row.dataset.search = `${r.from_city} ${r.to_city}`.toLowerCase();
          row.cells[0].innerHTML = `
              <div style="font-weight:700; color:#0f172a; display:flex; align-items:center; gap:6px;">
                <span>${r.from_city}</span>
                <span style="color:var(--primary);">➔</span>
                <span>${r.to_city}</span>
              </div>
              ${scheduleHtml}
            `;
          row.cells[1].innerHTML = `<span class="admin-badge badge-primary" style="font-family:monospace; font-size:11.5px;">🛣️ ${r.distance_km} KM</span>`;
          row.cells[2].innerHTML = `<span style="font-size:11.5px; font-weight:600; color:#334155;">⏱️ ${r.estimated_time}</span>`;
          row.cells[3].innerHTML = `<strong style="color:#0f172a;">₹${Number(r.base_toll || 0).toLocaleString('en-IN')}</strong>`;
          row.cells[4].innerHTML = fareScheduleHtml;
          if (isBt) {
            row.cells[5].innerHTML = `<span style="font-size:11px; color:#16a34a; font-weight:600;">${rtDisc}</span>${routeCarBadge}`;
            row.cells[6].innerHTML = `<span class="admin-badge ${r.is_active ? 'badge-success' : 'badge-danger'}" style="cursor:pointer;" onclick="toggleCabRouteStatus(${r.id})" id="bt-cab-route-status-badge-${r.id}" title="Click to toggle status">${r.is_active ? 'Active' : 'Inactive'}</span>`;
          } else {
            row.cells[5].innerHTML = `<span class="admin-badge ${r.is_active ? 'badge-success' : 'badge-danger'}" style="cursor:pointer;" onclick="toggleCabRouteStatus(${r.id})" id="cab-route-status-badge-${r.id}" title="Click to toggle status">${r.is_active ? 'Active' : 'Inactive'}</span>`;
          }
        };

        const createRow = (tableId, prefix, isBt = false) => {
          const tbody = document.getElementById(tableId);
          if (!tbody) return;
          const tr = document.createElement('tr');
          tr.id = `${prefix}-${r.id}`;
          tr.dataset.status = r.is_active ? 'active' : 'inactive';
          tr.dataset.search = `${r.from_city} ${r.to_city}`.toLowerCase();
          tr.innerHTML = `
              <td>
                <div style="font-weight:700; color:#0f172a; display:flex; align-items:center; gap:6px;">
                  <span>${r.from_city}</span>
                  <span style="color:var(--primary);">➔</span>
                  <span>${r.to_city}</span>
                </div>
                ${scheduleHtml}
              </td>
              <td>
                <span class="admin-badge badge-primary" style="font-family:monospace; font-size:11.5px;">🛣️ ${r.distance_km} KM</span>
              </td>
              <td>
                <span style="font-size:11.5px; font-weight:600; color:#334155;">⏱️ ${r.estimated_time}</span>
              </td>
              <td>
                <strong style="color:#0f172a;">₹${Number(r.base_toll || 0).toLocaleString('en-IN')}</strong>
              </td>
              <td>
                ${fareScheduleHtml}
              </td>
              ${isBt ? `<td><span style="font-size:11px; color:#16a34a; font-weight:600;">${rtDisc}</span>${routeCarBadge}</td>` : ''}
              <td>
                <span class="admin-badge ${r.is_active ? 'badge-success' : 'badge-danger'}" style="cursor:pointer;" onclick="toggleCabRouteStatus(${r.id})" id="${isBt ? 'bt-' : ''}cab-route-status-badge-${r.id}" title="Click to toggle status">${r.is_active ? 'Active' : 'Inactive'}</span>
              </td>
              <td style="text-align:right;">
                <div class="admin-action-btn-group" style="justify-content:flex-end;">
                  <button type="button" class="admin-btn-action btn-action-edit" onclick="openEditCabRouteModal(${r.id})" title="Edit Route">
                    <span class="material-symbols-outlined">edit</span>
                  </button>
                  <button type="button" class="admin-btn-action btn-action-delete" onclick="deleteCabRoute(${r.id})" title="Delete Route">
                    <span class="material-symbols-outlined">delete</span>
                  </button>
                </div>
              </td>
            `;
          tbody.prepend(tr);
        };

        if (isEdit) {
          updateRow(document.getElementById(`admin-cab-route-row-${r.id}`), false);
          updateRow(document.getElementById(`admin-bt-cab-route-row-${r.id}`), true);
          const rtRow = document.getElementById(`admin-bt-rt-route-row-${r.id}`);
          if (rtRow) {
            rtRow.dataset.status = r.is_active ? 'active' : 'inactive';
            rtRow.dataset.search = `${r.from_city} ${r.to_city}`.toLowerCase();
            rtRow.cells[0].innerHTML = `<div style="font-weight:700; color:#0f172a; display:flex; align-items:center; gap:6px;"><span>${r.from_city}</span><span style="color:#16a34a;">⇄</span><span>${r.to_city}</span></div><div style="font-size:11px; color:#64748b;">Round-Trip &bull; Night Halt ₹${nightRate.toLocaleString('en-IN')}/night</div>`;
            rtRow.cells[1].innerHTML = `<span class="admin-badge badge-primary" style="font-family:monospace; font-size:11.5px;">🔁 ${r.distance_km * 2} KM</span><div style="font-size:10.5px; color:#64748b; margin-top:2px;">${minKmPerDay} KM/Day Min</div>`;
            rtRow.cells[2].innerHTML = `<span style="font-size:11.5px; color:#16a34a; font-weight:700;">${r.roundtrip_discount_pct > 0 ? `${r.roundtrip_discount_pct}% Return Disc.` : 'Standard (0% Disc.)'}</span>`;
            rtRow.cells[3].innerHTML = rtFareScheduleHtml;
            rtRow.cells[4].innerHTML = rtCarCellHtml;
            rtRow.cells[5].innerHTML = `<span class="admin-badge ${r.is_active ? 'badge-success' : 'badge-danger'}" style="cursor:pointer;" onclick="toggleCabRouteStatus(${r.id})" id="bt-rt-route-status-badge-${r.id}" title="Click to toggle status">${r.is_active ? 'Active' : 'Inactive'}</span>`;
          }
        } else {
          createRow('admin-cab-routes-tbody', 'admin-cab-route-row', false);
          createRow('admin-bt-routes-tbody', 'admin-bt-cab-route-row', true);
          const rtTbody = document.getElementById('admin-bt-roundtrip-routes-tbody');
          if (rtTbody) {
            const rtTr = document.createElement('tr');
            rtTr.id = `admin-bt-rt-route-row-${r.id}`;
            rtTr.dataset.routeId = r.id;
            rtTr.dataset.status = r.is_active ? 'active' : 'inactive';
            rtTr.dataset.search = `${r.from_city} ${r.to_city}`.toLowerCase();
            rtTr.innerHTML = `
              <td>
                <div style="font-weight:700; color:#0f172a; display:flex; align-items:center; gap:6px;">
                  <span>${r.from_city}</span><span style="color:#16a34a;">⇄</span><span>${r.to_city}</span>
                </div>
                <div style="font-size:11px; color:#64748b;">Round-Trip &bull; Night Halt ₹${nightRate.toLocaleString('en-IN')}/night</div>
              </td>
              <td>
                <span class="admin-badge badge-primary" style="font-family:monospace; font-size:11.5px;">🔁 ${r.distance_km * 2} KM</span>
                <div style="font-size:10.5px; color:#64748b; margin-top:2px;">${minKmPerDay} KM/Day Min</div>
              </td>
              <td><span style="font-size:11.5px; color:#16a34a; font-weight:700;">${r.roundtrip_discount_pct > 0 ? `${r.roundtrip_discount_pct}% Return Disc.` : 'Standard (0% Disc.)'}</span></td>
              <td>${rtFareScheduleHtml}</td>
              <td>${rtCarCellHtml}</td>
              <td><span class="admin-badge ${r.is_active ? 'badge-success' : 'badge-danger'}" style="cursor:pointer;" onclick="toggleCabRouteStatus(${r.id})" id="bt-rt-route-status-badge-${r.id}" title="Click to toggle status">${r.is_active ? 'Active' : 'Inactive'}</span></td>
              <td style="text-align:right;">
                <div class="admin-action-btn-group" style="justify-content:flex-end;">
                  <button type="button" class="admin-btn-action btn-action-edit" onclick="openEditCabRouteModal(${r.id})" title="Edit Route & Return Discount"><span class="material-symbols-outlined">edit</span></button>
                  <button type="button" class="admin-btn-action btn-action-delete" onclick="deleteCabRoute(${r.id})" title="Delete Route"><span class="material-symbols-outlined">delete</span></button>
                </div>
              </td>`;
            rtTbody.prepend(rtTr);
          }
        }

        const totalRoutes = document.querySelectorAll('#admin-cab-routes-tbody tr[id^="admin-cab-route-row-"]').length || document.querySelectorAll('#admin-bt-routes-tbody tr[id^="admin-bt-cab-route-row-"]').length;
        const filterCountEl = document.getElementById('admin-cab-routes-filter-count');
        if (filterCountEl) filterCountEl.textContent = `${totalRoutes} Routes`;
        const btFilterCountEl = document.getElementById('admin-bt-routes-filter-count');
        if (btFilterCountEl) btFilterCountEl.textContent = `${totalRoutes} Routes`;
        const rtFilterCountEl = document.getElementById('admin-bt-rt-routes-filter-count');
        if (rtFilterCountEl) rtFilterCountEl.textContent = `${totalRoutes} Routes`;
        const navBadge = document.getElementById('admin-badge-cab-routes-count');
        if (navBadge) navBadge.textContent = totalRoutes;
        const tabBadge = document.getElementById('admin-tab-count-outstation');
        if (tabBadge) tabBadge.textContent = totalRoutes;
        const rtTabBadge = document.getElementById('admin-tab-count-roundtrip');
        if (rtTabBadge) rtTabBadge.textContent = totalRoutes;
        const topPill = document.getElementById('admin-bt-total-routes-pill');
        if (topPill) topPill.textContent = `${totalRoutes} One-Way`;
        const rtTopPill = document.getElementById('admin-bt-total-roundtrip-pill');
        if (rtTopPill) rtTopPill.textContent = `${totalRoutes} Round-Trip`;

        // Update in-memory ROUTE_MATRIX for instant portal sync
        if (r && r.from_city && r.to_city) {
          const fKey = r.from_city.toLowerCase().trim();
          const tKey = r.to_city.toLowerCase().trim();
          ROUTE_MATRIX[`${fKey}-${tKey}`] = { dist: r.distance_km, time: r.estimated_time, toll: r.base_toll || 0 };
          ROUTE_MATRIX[`${tKey}-${fKey}`] = { dist: r.distance_km, time: r.estimated_time, toll: r.base_toll || 0 };
          updateRentalRouteStats();
        }
      }
    } else {
      showToast(data.message || 'Validation error while saving cab route.', 'danger');
    }
  } catch (err) {
    console.error('Save cab route error:', err);
    showToast('Network error while saving cab route.', 'warning');
  }
};

// ========================================================
// 1D. CAR TYPES & FLEET CATEGORIES MANAGEMENT (Admin)
// ========================================================
// Interactive image cropper & <= 30 KB compressor state for Car Types
const CAR_TYPE_MAX_IMAGE_BYTES = 30 * 1024;
const carTypeCropState = {
  img: null,
  zoom: 1,
  offsetX: 0,
  offsetY: 0,
  rotation: 0,
  aspect: '16:10',
  dragging: false,
  lastX: 0,
  lastY: 0,
  lastBlob: null,
  lastExt: 'webp',
  pendingUpload: false,
  listenersBound: false,
};

window.syncCarTypeImagePreview = function (metaText) {
  const url = document.getElementById('admin-car-type-image')?.value?.trim() || '';
  const prev = document.getElementById('admin-car-type-preview-img');
  const meta = document.getElementById('admin-car-type-img-meta');
  if (prev && url) prev.src = url;
  if (meta && typeof metaText === 'string') meta.textContent = metaText;
};

function bindCarTypeCanvasDrag() {
  const canvas = document.getElementById('car-type-crop-canvas');
  if (!canvas || carTypeCropState.listenersBound) return;
  carTypeCropState.listenersBound = true;

  const getPoint = (e) => {
    const t = e.touches && e.touches[0] ? e.touches[0] : e;
    return { x: t.clientX, y: t.clientY };
  };
  const onDown = (e) => {
    if (!carTypeCropState.img) return;
    carTypeCropState.dragging = true;
    const p = getPoint(e);
    carTypeCropState.lastX = p.x;
    carTypeCropState.lastY = p.y;
    canvas.style.cursor = 'grabbing';
  };
  const onMove = (e) => {
    if (!carTypeCropState.dragging || !carTypeCropState.img) return;
    const p = getPoint(e);
    carTypeCropState.offsetX += p.x - carTypeCropState.lastX;
    carTypeCropState.offsetY += p.y - carTypeCropState.lastY;
    carTypeCropState.lastX = p.x;
    carTypeCropState.lastY = p.y;
    renderCarTypeCropCanvas();
  };
  const onUp = () => {
    if (!carTypeCropState.dragging) return;
    carTypeCropState.dragging = false;
    canvas.style.cursor = 'grab';
    estimateCarTypeCompressedBlob();
  };

  canvas.addEventListener('mousedown', onDown);
  window.addEventListener('mousemove', onMove);
  window.addEventListener('mouseup', onUp);
  canvas.addEventListener('touchstart', onDown, { passive: true });
  window.addEventListener('touchmove', onMove, { passive: true });
  window.addEventListener('touchend', onUp);
}

function getCarTypeTargetDims(aspectKey) {
  if (aspectKey === '4:3') return { w: 360, h: 270 };
  if (aspectKey === '1:1') return { w: 300, h: 300 };
  return { w: 360, h: 225 };
}

function drawCarTypeToCanvas(canvas, img) {
  const ctx = canvas.getContext('2d');
  const cw = canvas.width;
  const ch = canvas.height;
  ctx.fillStyle = '#ffffff';
  ctx.fillRect(0, 0, cw, ch);

  const rotated = carTypeCropState.rotation % 180 !== 0;
  const iw = rotated ? img.height : img.width;
  const ih = rotated ? img.width : img.height;
  const baseScale = Math.max(cw / iw, ch / ih);
  const scale = baseScale * carTypeCropState.zoom;

  ctx.save();
  ctx.translate(cw / 2 + carTypeCropState.offsetX, ch / 2 + carTypeCropState.offsetY);
  ctx.rotate((carTypeCropState.rotation * Math.PI) / 180);
  ctx.scale(scale, scale);
  ctx.drawImage(img, -img.width / 2, -img.height / 2);
  ctx.restore();
}

function renderCarTypeCropCanvas() {
  const canvas = document.getElementById('car-type-crop-canvas');
  if (!canvas || !carTypeCropState.img) return;
  const dims = getCarTypeTargetDims(carTypeCropState.aspect);
  if (canvas.width !== dims.w || canvas.height !== dims.h) {
    canvas.width = dims.w;
    canvas.height = dims.h;
  }
  drawCarTypeToCanvas(canvas, carTypeCropState.img);
}

function canvasToBlobPromise(canvas, mime, quality) {
  return new Promise(resolve => canvas.toBlob(blob => resolve(blob), mime, quality));
}

async function compressCanvasUnder30Kb() {
  const sourceCanvas = document.getElementById('car-type-crop-canvas');
  if (!sourceCanvas || !carTypeCropState.img) return null;

  const scales = [1, 0.85, 0.72, 0.6];
  const mimes = ['image/webp', 'image/jpeg'];
  const qualities = [0.85, 0.72, 0.6, 0.48, 0.36, 0.25];

  for (const sc of scales) {
    const tmp = document.createElement('canvas');
    tmp.width = Math.max(120, Math.round(sourceCanvas.width * sc));
    tmp.height = Math.max(80, Math.round(sourceCanvas.height * sc));
    drawCarTypeToCanvas(tmp, carTypeCropState.img);

    for (const mime of mimes) {
      for (const q of qualities) {
        const blob = await canvasToBlobPromise(tmp, mime, q);
        if (blob && blob.type === mime && blob.size <= CAR_TYPE_MAX_IMAGE_BYTES) {
          return {
            blob,
            ext: mime === 'image/webp' ? 'webp' : 'jpg',
            width: tmp.width,
            height: tmp.height,
          };
        }
      }
    }
  }

  // Fallback smallest JPEG
  const fallbackBlob = await canvasToBlobPromise(sourceCanvas, 'image/jpeg', 0.2);
  return fallbackBlob
    ? { blob: fallbackBlob, ext: 'jpg', width: sourceCanvas.width, height: sourceCanvas.height }
    : null;
}

async function estimateCarTypeCompressedBlob() {
  const badge = document.getElementById('car-type-crop-size-badge');
  if (badge) badge.textContent = 'Compressing…';
  const res = await compressCanvasUnder30Kb();
  if (!res || !res.blob) return;
  carTypeCropState.lastBlob = res.blob;
  carTypeCropState.lastExt = res.ext;
  const kb = (res.blob.size / 1024).toFixed(1);
  if (badge) {
    badge.textContent = `${res.width}×${res.height} · ${kb} KB / 30 KB (${res.ext.toUpperCase()})`;
    badge.className = `admin-badge ${res.blob.size <= CAR_TYPE_MAX_IMAGE_BYTES ? 'badge-success' : 'badge-warning'}`;
  }
}

window.onCarTypeFileSelected = function (input) {
  const file = input?.files?.[0];
  if (!file) return;
  bindCarTypeCanvasDrag();

  const reader = new FileReader();
  reader.onload = () => {
    const img = new Image();
    img.onload = () => {
      carTypeCropState.img = img;
      carTypeCropState.zoom = 1;
      carTypeCropState.offsetX = 0;
      carTypeCropState.offsetY = 0;
      carTypeCropState.rotation = 0;
      carTypeCropState.pendingUpload = true;
      const zoomEl = document.getElementById('car-type-crop-zoom');
      if (zoomEl) zoomEl.value = '1';
      const box = document.getElementById('car-type-cropper-box');
      if (box) box.style.display = 'block';
      renderCarTypeCropCanvas();
      estimateCarTypeCompressedBlob();
    };
    img.src = reader.result;
  };
  reader.readAsDataURL(file);
};

window.updateCarTypeCropZoom = function (val) {
  carTypeCropState.zoom = parseFloat(val) || 1;
  renderCarTypeCropCanvas();
  estimateCarTypeCompressedBlob();
};

window.setCarTypeCropAspect = function (aspect) {
  carTypeCropState.aspect = aspect || '16:10';
  carTypeCropState.offsetX = 0;
  carTypeCropState.offsetY = 0;
  renderCarTypeCropCanvas();
  estimateCarTypeCompressedBlob();
};

window.rotateCarTypeCrop = function () {
  carTypeCropState.rotation = (carTypeCropState.rotation + 90) % 360;
  carTypeCropState.offsetX = 0;
  carTypeCropState.offsetY = 0;
  renderCarTypeCropCanvas();
  estimateCarTypeCompressedBlob();
};

window.resetCarTypeCropTransform = function () {
  carTypeCropState.zoom = 1;
  carTypeCropState.offsetX = 0;
  carTypeCropState.offsetY = 0;
  carTypeCropState.rotation = 0;
  const zoomEl = document.getElementById('car-type-crop-zoom');
  if (zoomEl) zoomEl.value = '1';
  renderCarTypeCropCanvas();
  estimateCarTypeCompressedBlob();
};

window.cancelCarTypeCropper = function () {
  const box = document.getElementById('car-type-cropper-box');
  if (box) box.style.display = 'none';
... [truncated for diff preview]