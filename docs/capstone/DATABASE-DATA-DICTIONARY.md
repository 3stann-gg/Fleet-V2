# Database Data Dictionary

[Back to index](README.md)

**Scope:** the core operational tables and every field added or changed by the capstone corrections (Phases 3, 4 and 5). Types come from the migration source. Validation names the enforcing class. Everything in this document is repository verified [RV] unless it is labelled otherwise.

## Sensitivity scale

| Level | Meaning |
|---|---|
| **S0 Public-internal** | Operational data that any authenticated module user may see |
| **S1 Internal** | Operational data restricted by role (RBAC module or policy) |
| **S2 Confidential** | Personal or document identifiers; hidden or masked by default |
| **S3 Secret** | Credentials and hashes; never displayed, exported or logged |

## 1. `users`

| Field | Type | Null | Key | Purpose / units | Sensitivity | Validation and handling |
|---|---|---|---|---|---|---|
| `id` | bigint | no | PK | Identity | S0 | |
| `email` | string | no | UK | Login identifier | S2 | Unique; looked up case-insensitively (`LOWER(email) = ?`) during password recovery |
| `password` | string | no | | bcrypt hash (`'hashed'` cast; `BCRYPT_ROUNDS`) | S3 | `#[Hidden]` on the model; never serialized |
| `remember_token` | string | yes | | Remember-me token | S3 | Hidden |
| `role` | string | yes | | One of `it_admin`, `fleet_manager`, `dispatcher`, `maintenance`, `department_head`, `driver` (`config/fleet_rbac.php`) | S1 | The retired `finance` role is rejected by `RejectRetiredFinanceAccounts` |
| `status` | string | no | | `active` / `inactive` (default `active`) | S1 | Inactive users are skipped by reminders and refused for exports |
| `employee_id` | string | yes | UK | HR identifier | S2 | |
| `first_name` … `office_location`, `mobile_number` | string | yes | | Profile | S2 | |
| `profile_photo` | string | yes | | Path on the public disk | S1 | |
| `last_login_at`, `two_factor_verified_at` | datetime | yes | | Security timestamps | S1 | |

Related: `authentication_codes` stores **hashed** one-time codes (`Hash::make`) with `expires_at`, a resend limit of 2 and a 30 s cooldown (`AuthenticationCodeService`) [RV].

## 2. `drivers`

| Field | Type | Null | Key | Purpose | Sensitivity | Validation |
|---|---|---|---|---|---|---|
| `driver_number` | string | yes | UK | Fleet driver ID | S1 | |
| `license_number` | string | no | UK | Driver's license number | S2 | Unique |
| `license_class` | string | no | | Non-professional / Professional | S1 | Professional required for ambulances (`DriverLicenseCompatibilityService`) |
| `license_expiry` | date | yes | | Expiry date | S1 | Checked against the trip date at reservation and at dispatch (Phase 1B) [TV] |
| `clutch_authorization` | string | yes | | MT/AT authorization | S1 | Transmission compatibility check |
| `status` | string | no | | Available / On Duty / … | S0 | |
| `experience` | int | yes | | Years (stored; not used in eligibility) | S1 | |
| `user_id` | bigint | yes | FK, UK | Linked login | S1 | users, set null |
| `assigned_vehicle_id` | bigint | yes | FK | Assigned vehicle | S0 | vehicles, set null |
| `contact_number`, `email`, `address`, `emergency_contact` | string / text | mixed | | Personal contact | S2 | |
| `photo` | string | yes | | Public-disk path | S1 | |
| `archived_at`, `archived_by` | datetime / FK | yes | | Soft archive | S1 | |

Child tables: `driver_license_codes` (`driver_id` + `code` unique), `driver_vehicle_qualifications` (`driver_id` + `vehicle_type` unique).

## 3. `vehicles`

### 3.1 Pre-existing fields

| Field | Type | Null | Purpose / units | Sensitivity |
|---|---|---|---|---|
| `plate_number` | string, UK | yes | Plate; required or optional through the `requirePlateNumber` setting | S0 |
| `vehicle_type`, `brand`, `model`, `capacity` | string / int | mixed | Description; capacity in persons | S0 |
| `powertrain_type` | string | yes | `Vehicle::POWERTRAIN_LABELS` keys | S0 |
| `fuel_type` | string | no | Liquid fuel family | S0 |
| `tank_capacity`, `current_fuel` | decimal | yes / no (default 0) | Liters | S0 |
| `current_odometer` | decimal | no (default 0) | km; **NOT NULL kept for compatibility** | S0 |
| `battery_capacity_kwh`, `battery_level_percent`, `estimated_range_km`, `battery_health_percent` | decimal | yes | kWh, %, km, % | S0 |
| `status` | string | no (default `Available`) | Available / On Trip / Maintenance / Out of Service | S0 |
| `readiness_status` | string | yes | Operational readiness | S0 |
| `vehicle_condition` | string | yes | `brand_new` / `second_hand` | S0 |
| `acquisition_date`, `purchase_date` | date | yes | Acquisition | S1 |
| `insurance_expiry`, `registration_expiry` | date | yes | Compliance dates; registration expiry is allowed for every vehicle type since Phase 4 | S1 |
| `lto_vehicle_category`, `transmission_type`, `engine_displacement_cc` | string / int | yes | Licensing compatibility | S0 |

### 3.2 Phase 3 intake fields (migration `043704`)

| Field | Type | Null | Purpose / units | Validation |
|---|---|---|---|---|
| `acquisition_odometer` | decimal(12,2) | yes | km at acquisition | Cannot exceed the current recorded odometer (`VehicleMaintenancePlanningService`); used as the plan anchor |
| `maintenance_history_status` | string(20) | yes | `verified`, `partial`, `unavailable` | `Vehicle::MAINTENANCE_HISTORY_STATUSES`; second-hand vehicles only |
| `last_verified_service_date` | date | yes | Last documented service | `Y-m-d`, not after today; required when history is `verified`; prohibited when `unavailable` or brand-new |
| `last_verified_service_odometer` | decimal(12,2) | yes | km | Cannot exceed the current recorded odometer |
| `known_maintenance_issues` | text | yes | Free text from intake | Second-hand only; max 2,000 characters |

### 3.3 Phase 4 registration fields (migration `051020`)

| Field | Type | Null | Purpose | Sensitivity | Validation |
|---|---|---|---|---|---|
| `conduction_sticker_number` | string(50) | yes | Brand-new vehicle without a plate | **S2** | `VehicleRegistrationService`: uppercase alphanumeric with spaces, `-` and `/`; uniqueness checked by the application (no DB unique index) |
| `mv_file_number`, `engine_number`, `chassis_number` | string(50) | yes | Document identifiers | **S2** | Same as above |
| `certificate_of_registration_number`, `official_receipt_number` | string(50) | yes | CR / OR numbers | **S2** | Same as above |
| `insurance_policy_number` | string(100) | yes | Insurance policy | **S2** | Same as above |
| `registration_record_status` | string(20) | yes | `pending`, `recorded`, `reviewed`. **None of these means LTO-verified.** | S1 | |
| `registration_date` | date | yes | Registration date | S1 | |
| `registration_reviewed_at`, `registration_reviewed_by` | timestamp / FK users | yes | Internal reviewer | S1 | Set when the status is `reviewed` |
| `ownership_transfer_status` | string(20) | yes | `pending`, `in_progress`, `completed` (second-hand vehicles) | S1 | |
| `ownership_transfer_completed_at` | date | yes | Transfer date | S1 | |

The seven S2 identifiers are listed in `Vehicle::REGISTRATION_IDENTIFIER_FIELDS` and `Vehicle::$hidden`. They never appear in default JSON (dispatch, reservation, report and integration payloads), and they are masked for users without vehicle update permission [RV] [TV].

### 3.4 Phase 5 odometer provenance (migration `054010`)

| Field | Type | Null | Values | Meaning |
|---|---|---|---|---|
| `odometer_status` | string(20) | yes | `confirmed`, `unknown`, NULL | NULL on a pre-existing vehicle means the value was stored before provenance existed. A legacy 0 km reads as "Unconfirmed", never as verified. |
| `odometer_source` | string(30) | yes | `vehicle_record`, `vehicle_update`, `fuel_log`, `charging_log`, `trip_log`, `post_trip_checklist`, `maintenance_completion` | The write path that set the reading (`VehicleOdometerService::SOURCES`) |
| `odometer_recorded_at` | timestamp | yes | | When the reading was recorded |

Derived display states (computed, **not stored**): `verified_zero`, `recorded`, `legacy_recorded`, `unconfirmed`, `unknown`.

## 4. `vehicle_maintenance_plans` (Phase 3)

| Field | Type | Null | Purpose | Validation |
|---|---|---|---|---|
| `vehicle_id` | FK vehicles (cascade) | no | Vehicle | |
| `plan_type` | string(20) | no | `first_service` / `periodic` | |
| `status` | string(20) | no (default `active`) | `active`, `completed`, `retired` | |
| `vehicle_condition` | string(20) | yes | Condition snapshot at creation | |
| `time_interval_value` + `time_interval_unit` | smallint unsigned / string(10) | yes | Interval in `weeks` (≤104) or `months` (≤60) | `MAX_TIME_INTERVAL` |
| `preserve_month_end` | boolean | no (default false) | Keep month-end anchoring | |
| `mileage_interval_km` | int unsigned | yes | km (≤200,000) | `MAX_MILEAGE_INTERVAL_KM` |
| `basis_source` | string(40) | no | `manufacturer_manual`, `manufacturer_dealer`, `authorized_personnel` | Required, so every interval has a documented basis |
| `basis_reference` | string(255) | no | Manual section, dealer note or assessor | |
| `anchor_date`, `anchor_odometer` | date / decimal(12,2) | yes | Last service or acquisition anchor | |
| `last_completed_maintenance_id` | FK maintenances (null on delete) | yes | Completion link | |
| `completed_at` | timestamp | yes | Plan completion | |
| `created_by`, `updated_by` | FK users (null on delete) | yes | Accountability | |

At least one of the time or mileage intervals is required. The due date is whichever comes first, date or mileage (`MaintenancePlanDueCalculator`) [RV] [TV].

## 5. `maintenances`

| Field | Type | Null | Purpose |
|---|---|---|---|
| `maintenance_number` | string, UK | no | Work-order number |
| `vehicle_id` | FK (cascade) | no | Vehicle |
| `vehicle_maintenance_plan_id` | FK (null on delete), Phase 3 | yes | The plan this work order fulfils; legacy rows have NULL |
| `maintenance_type`, `request_type`, `priority`, `status` | string | no | Classification and workflow |
| `maintenance_date`, `completion_date`, `next_schedule` | date | mixed | Scheduling |
| `recurrence_frequency`, `recurrence_interval`, `recurrence_preserve_month_end` | string / int / bool | mixed | Weekly or monthly preventive recurrence |
| `odometer` | int | yes | km at service |
| `cost` | decimal (default 0) | no | PHP |
| `technician`, `parts_used`, `notes`, `description` | string / text | mixed | Detail (S1) |

## 6. `reservations` and `dispatch` (lifecycle)

| Table.field | Type | Purpose |
|---|---|---|
| `reservations.reservation_number` | string, UK | Allocated by `ReservationNumberAllocator` (row-locked sequence) |
| `reservations.request_type`, `priority`, `status` | string | `Reservation::REQUEST_TYPE_LABELS` (+ legacy), priority labels, status (default `Pending`) |
| `reservations.patient_name`, `contact_number`, `notes` | string / text | **S2** patient and contact data |
| `reservations.schedule_date`, `schedule_time` | date / time | Planned trip (Asia/Manila) |
| `reservations.vehicle_id`, `driver_id` | FK (set null) | Assignment |
| `reservations.pickup_hospital_id`, `destination_hospital_id` | FK hospital_facilities | Facility catalogue |
| `reservations.shipment_id`, `log1_delivery_identity` | int / string | LOG1 references (no FK; the record is external) |
| `dispatch.dispatch_number` | string, UK | |
| `dispatch.trip_status` | string | Dispatch lifecycle |
| `dispatch.dispatch_date`, `departure_time`, `arrival_time` | date / time | Planned times |
| `dispatch.accepted_at`, `started_at`, `arrived_at`, `completed_at` | datetime | Lifecycle timestamps; the source for the LOG1/LOG2/Clinical 1 status APIs |
| `dispatch.accepted_by` | FK users (set null) | Accepting driver user |

## 7. Route estimate fields

| Table.field | Type | Purpose |
|---|---|---|
| `route_plans.estimated_distance` | decimal | km (provider estimate) |
| `route_plans.estimated_time` | int | minutes (provider estimate) |
| `route_plans.optimization_strategy`, `optimization_score` | string / decimal | Strategy label and client score (estimate) |
| `route_plans.estimate_revision` | int | Increments when the estimate changes |
| `route_plans.origin_*` / `destination_*` latitude and longitude | decimal | Coordinates |
| `route_plans.supplier_coordinates_confirmed` | bool | LOG2 pickup coordinates were confirmed |
| `route_estimate_provenances.*` | 34 columns | Records which provider call produced an accepted estimate (UUID, request digests, accepted by). Guarded (`$guarded = ['*']`), so it is written only by `RouteEstimateProvenanceService`. |

All route figures are **provider estimates**, not measured travel.

## 8. `fuel_logs` and `charging_logs`

| Field | Type | Null | Units | Notes |
|---|---|---|---|---|
| `fuel_logs.fuel_number` | string, UK | no | | |
| `fuel_logs.fuel_amount` | decimal | no | liters | Must not exceed tank capacity |
| `fuel_logs.fill_type` | string(10), Phase 5 | yes | `full` / `partial` / NULL (legacy, unknown) | Only full-to-full intervals produce measured km/L |
| `fuel_logs.cost_per_liter` | decimal | no | PHP/L | Entered per transaction |
| `fuel_logs.cost` | decimal | no | PHP | Computed on the server with decimal half-up rounding (`FuelLog`) |
| `fuel_logs.odometer` | decimal | yes | km | Rollback rejected; provenance updates the vehicle |
| `fuel_logs.date` | date | no | | Not after Manila today; on edit, an unchanged stored date is allowed (Phase 6A) [TV] |
| `fuel_logs.fuel_type` | string | no | | Must match the vehicle's fuel family |
| `fuel_logs.receipt_number`, `fuel_station`, `payment_method` | string | yes | | S1 |
| `charging_logs.energy_added_kwh`, `battery_before_percent`, `battery_after_percent`, `charging_cost` | decimal | no | kWh, %, PHP | |

Fuel logs cannot be deleted (`FuelLogPolicy::delete`) [RV].

## 9. Finance immutability fields

| Table | Key fields | Mutability |
|---|---|---|
| `finance_expenses` | `source_fuel_log_id` (UK), `fleet_transaction_id` (UK), `accepted_revision`, `delivery_state`, `review_state`, `posting_state`, `payment_state` … | Mutable **state** row, updated under `lockForUpdate` by `FinanceExpenseWorkflow` |
| `finance_expense_evidence_versions` | `version` (UK per expense), `details`, `source_digest`, `receipt_sha256`, `scan_state` | **Append-only** |
| `finance_expense_events` | `provider_sequence` (UK per expense), `type`, `result_code`, `wire_digest` | **Append-only** |
| `finance_expense_requests` | 4-column unique | **Append-only** |
| `finance_expense_receipt_objects` | AES-256-GCM chunks | Written by the storage driver |

Append-only rows are enforced by `ImmutableFinanceExpenseRecord`: the model's `updating` and `deleting` events throw `LogicException`. All Finance FKs are `restrict`.

## 10. `audit_logs`

| Field | Purpose |
|---|---|
| `user_id` (FK, set null), `user_name`, `user_email`, `user_role` | Actor snapshot; survives user deletion |
| `module`, `action`, `description` | What happened |
| `auditable_type`, `auditable_id` | Target record |
| `old_values`, `new_values` | Before and after. `AuditLogService::sanitize` removes `password`, `password_confirmation`, `current_password`, `export_password` and `export_password_confirmation`. |
| `ip_address`, `user_agent`, `request_method`, `request_path` | Request context (S2) |

## 11. Computed values (not stored)

These values are calculated when they are requested and are **never written** to the database.

| Value | Source | Method |
|---|---|---|
| Estimated km/L per fuel log | `FuelEfficiencyService` | Distance since the previous valid same-vehicle log ÷ liters; marked as an estimate |
| Measured km/L (full-to-full) | `FuelEfficiencyService`, `EnergyAnalyticsService` (`measured_fuel_efficiency_km_per_liter`) | Only between consecutive `full` fills with confirmed odometers |
| 30-day period comparison | `FuelPeriodComparisonService` | Previous vs current complete 30-day windows |
| Fuel price trend, projection, budget impact | `FuelPriceAnalyticsService`, `FuelCostProjectionService`, `FuelBudgetImpactService` | Weighted average PHP/L, scenario projection, comparison with the Finance budget (if enabled) or the local `cost_budgets` |
| Maintenance due state | `MaintenancePlanDueCalculator`, `MaintenanceScheduleResolver` | Whichever comes first, date or km |
| Registration/insurance compliance state | `VehicleRegistrationService` | Not Recorded / Pending / Valid / Expiring Soon / Expired, with 60/30/7-day windows (`config/fleet_health.php`) |
| Odometer display state | `VehicleOdometerService::STATE_LABELS` | From the value, status and source |
| Driver-to-vehicle ratio | `DashboardController` | Active drivers ÷ active vehicles; null when there are no vehicles |
| Dispatch suitability score | `DispatchRecommendationService` | 0–60 points; see [INTEGRATION-ARCHITECTURE.md](INTEGRATION-ARCHITECTURE.md#6-dispatch-decision-support-and-route-optimization) |

### Phase 6 dashboard metric dictionary

Source: `DashboardAnalyticsService`, at `GET /dashboard/analytics`.

| Section | Metrics | Basis |
|---|---|---|
| `fleet` | total, ready, `by_status`, `by_type`, `by_powertrain` | Current, non-archived vehicles. **Not** affected by the selected period. |
| `drivers` | `by_status`, ratio | Current, non-archived drivers |
| `operations` | pending reservations, open emergency requests, ongoing dispatches, reservations by status and request type with trend, dispatches by status with trend | Records in the selected period (day/week/month buckets) |
| `maintenance` | work orders by status, completions, plan due states, second-hand intake inspection completion | Period and current |
| `compliance` | registration and insurance states | Current |
| `fuel` | liters, cost, estimated and measured km/L, trend | Period. Visible only with the `cost_analysis.view` permission. |

Section visibility (`DashboardAnalyticsService::visibility()`): fleet and compliance need Vehicles module access and a non-driver role; drivers need fleet_manager, dispatcher or it_admin; operations need the Reservations and Dispatch modules; maintenance needs the Maintenance module; fuel needs `cost_analysis.view` [RV] [TV].
