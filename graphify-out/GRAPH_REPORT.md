# Graph Report - app  (2026-12-01)

## Corpus Check
- 81 files · ~63,182 words
- Verdict: corpus is large enough that graph structure adds value.

## Summary
- 838 nodes · 2326 edges · 32 communities (16 shown, 16 thin omitted)
- Extraction: 91% EXTRACTED · 9% INFERRED · 0% AMBIGUOUS · INFERRED: 204 edges (avg confidence: 0.85)
- Token cost: 0 input · 0 output

## Community Hubs (Navigation)
- Community 0
- Community 1
- Community 2
- Community 3
- Community 4
- Community 5
- Community 6
- Community 7
- Community 8
- Community 9
- Community 10
- Community 11
- Community 12
- Community 13
- Community 14
- Community 15
- Community 16
- Community 17
- Community 18
- Community 19
- Community 20
- Community 21
- Community 22
- Community 23
- Community 24
- Community 25
- Community 26
- Community 27
- Community 28
- Community 29
- Community 30

## God Nodes (most connected - your core abstractions)
1. `Booking` - 60 edges
2. `BiddingSession` - 57 edges
3. `NotificationService` - 52 edges
4. `Controller` - 50 edges
5. `FareCalculatorService` - 49 edges
6. `Driver` - 45 edges
7. `User` - 43 edges
8. `BiddingService` - 40 edges
9. `BookingWorkflow` - 35 edges
10. `PlatformSetting` - 34 edges

## Surprising Connections (you probably didn't know these)
- `{closure#2}()` --references--> `DriverDueSettlement`  [EXTRACTED]
  Services/DriverPaymentHistoryService.php → Models/DriverDueSettlement.php
- `{closure#4}()` --calls--> `BiddingException`  [EXTRACTED]
  Services/BiddingService.php → Exceptions/BiddingException.php
- `BookingAdminController` --references--> `BiddingService`  [EXTRACTED]
  Http/Controllers/Admin/BookingAdminController.php → Services/BiddingService.php
- `BookingAdminController` --references--> `NotificationService`  [EXTRACTED]
  Http/Controllers/Admin/BookingAdminController.php → Services/NotificationService.php
- `DriverDueSettlementAdminController` --references--> `NotificationService`  [EXTRACTED]
  Http/Controllers/Admin/DriverDueSettlementAdminController.php → Services/NotificationService.php

## Import Cycles
- None detected.

## Communities (32 total, 16 thin omitted)

### Community 0 - "Community 0"
Cohesion: 0.00
Nodes (13): BiddingException, BiddingAdminController, {closure#1}(), BiddingController, {closure#2}(), {closure#3}(), BiddingPageController, BiddingSession (+5 more)

### Community 1 - "Community 1"
Cohesion: 0.00
Nodes (6): {closure#2}(), PlatformSettingAdminController, EmailLog, PlatformSetting, PlatformAlertNotification, NotificationService

### Community 2 - "Community 2"
Cohesion: 0.00
Nodes (8): LocationSearchController, GeoPlaceCache, GeoRouteCache, GeoCacheService, LocationDetectionService, LocationSearchCacheService, {closure#4}(), OsmGeoService

### Community 3 - "Community 3"
Cohesion: 0.00
Nodes (18): BerthUnavailable, DistanceUnresolvable, InvalidBookingTransition, BookingAdminController, {closure#2}(), {closure#4}(), {closure#2}(), {closure#3}() (+10 more)

### Community 4 - "Community 4"
Cohesion: 0.00
Nodes (5): CabRouteAdminController, {closure#2}(), RouteCalculationController, FareCalculatorService, RegionalLocationService

### Community 5 - "Community 5"
Cohesion: 0.00
Nodes (4): AuthController, AlternateAuthService, Fast2SmsService, OtpService

### Community 6 - "Community 6"
Cohesion: 0.00
Nodes (12): {closure#3}(), {closure#4}(), {closure#5}(), Booking, Driver, WalletTransaction, {closure#10}(), {closure#11}() (+4 more)

### Community 7 - "Community 7"
Cohesion: 0.00
Nodes (4): {closure#3}(), {closure#4}(), UserAdminController, User

### Community 8 - "Community 8"
Cohesion: 0.00
Nodes (6): {closure#1}(), {closure#2}(), CouponAdminController, EnsureDemoMode, EnsureUserRole, Coupon

### Community 9 - "Community 9"
Cohesion: 0.00
Nodes (6): AirportHub, CustomerTraveller, DynamicFormField, LocalPackage, SeatLayout, WorkflowStage

### Community 10 - "Community 10"
Cohesion: 0.00
Nodes (3): CustomerProfileController, {closure#1}(), NotificationController

### Community 11 - "Community 11"
Cohesion: 0.00
Nodes (6): {closure#1}(), {closure#2}(), DriverPayoutAdminController, DriverPayoutRequest, {closure#1}(), DriverPayoutGatewayService

### Community 15 - "Community 15"
Cohesion: 0.00
Nodes (3): HomeController, DriverVehicle, RouteFare

### Community 18 - "Community 18"
Cohesion: 0.00
Nodes (3): SeatLayoutAdminController, WorkflowConfigController, Controller

### Community 19 - "Community 19"
Cohesion: 0.00
Nodes (4): {closure#1}(), {closure#2}(), DriverDueSettlementAdminController, DriverDueSettlement

### Community 24 - "Community 24"
Cohesion: 0.00
Nodes (3): {closure#1}(), LocationSearchRequest, ServiceLocation

## Knowledge Gaps
- **16 thin communities (<3 nodes) omitted from report** — run `graphify query` to explore isolated nodes.