# Capstone Corrections Traceability Matrix

[Back to index](README.md)

The correction topics come from the panel summary of corrections and the earlier repository audit. **The panel's exact wording is not stored in the repository and is not quoted or invented here.** Each row describes the correction topic in neutral terms.

## Status categories

| Status | Meaning |
|---|---|
| **Implemented and test-verified** | Code is in this branch and automated tests pass |
| **Implemented; runtime verification pending** | Code and tests exist, but browser, MySQL or production checks remain |
| **Pre-existing** | It was already on `ad3f634` and was not changed by the capstone phases, except where noted |
| **Documented** | Answered by the Phase 7 documentation; production facts are pending |
| **Not implemented / deferred** | Intentionally not built yet |
| **Owner decision required** | Needs a policy decision before more work |

## Matrix

| # | Correction topic | Status | Commits | Main files | Tests | Remaining verification | Owner decision |
|---|---|---|---|---|---|---|---|
| 1 | Role naming and access control | Pre-existing (enforced). Naming is mapped, not renamed. | — | `config/fleet_rbac.php`, `FleetModuleAccess`, `app/Policies/*` | `FinalRbacSecurityTest`, `FinalRbacRevisionTest`, RBAC tests [TV] | None for enforcement | Whether the literal panel role names ("Staff", "Other Officer") must appear; the mapping is below |
| 2 | Dashboard analytics | Implemented; runtime verification pending | `b0b60c8` (Phase 6B) | `DashboardAnalyticsService`, `DashboardController::analytics`, `dashboard/index.blade.php`, `dashboard-analytics.js`, `dashboard.css` | `Phase6DashboardAnalyticsTest` (46), `dashboard-analytics.test.mjs` (12) [TV] | Browser check of the charts and period filter on real-sized data; MySQL date-function behaviour | — |
| 3 | AI-based dispatching | Rule-based decision support implemented behind a flag. **Trained ML: not implemented / deferred.** | `1be96c8`, `5717590`, `907390d`, `f446835` | `DispatchRecommendationService`, `DispatchController::recommendation`, `dispatch-add.js` | `DispatchRecommendationTest`, `DriverEligibilityDispatchSafetyTest`, `DispatchDriverSelectionTest`, `dispatch-recommendation.test.mjs` [TV] | Browser check with the flag on in staging; TomTom traffic with a real key | Whether to enable the recommender; whether Phase 2B (dataset audit, then ML) proceeds; Gemini stays disconnected |
| 4 | Database location and architecture | Documented | Phase 7 (docs only) | `docs/capstone/*` | — | Engine and version, host, TLS, at-rest encryption, persistent storage, backups (all [PP]) | Backup RPO, RTO and retention |
| 5 | Reports (CSV/PDF) and PDF password protection | Implemented and test-verified (Phase 1A hardening) | `fb615b8` | `SecureReportExportController`, `SecureReportExportRequest`, `secure-export.js`, `bootstrap/app.php` | `ReportExportSecurityTest`, `SecureReportExportTest`, `secure-export.test.mjs` [TV] | Manual check that a protected PDF opens only with its password; strength of the jsPDF cipher; `/reports/data` is still readable by every `reports.view` role | Who may export (currently dispatcher and maintenance only); server-side PDF (would need a dependency) |
| 6 | Vehicle types: EV, gasoline, diesel, hybrid | Pre-existing, extended in Phase 5 | `cec077c` | `Vehicle`, `FuelLogController`, `ChargingLogController`, `VehicleOdometerService` | `Phase5FuelOdometerIntegrityTest`, `Priority4APhase1Test`, powertrain tests [TV] | Browser check | — |
| 7 | Driver's license and DL codes | Pre-existing, hardened in Phase 1B | `1be96c8` | `DriverLicenseCompatibilityService`, `ReservationAssignmentEligibilityService`, `DispatchAssignmentService` | `DriverEligibilityDispatchSafetyTest`, `DriverLicenseCompatibilityTest` [TV] | MySQL locking for conflicts | Experience, medical fitness and workload rules (not modelled) |
| 8 | NCAP / traffic violations | Internal violation records pre-existing; **NCAP-specific handling not implemented**; no government integration | — | `TrafficViolationController`, `traffic_violations` | `TrafficViolationManagementTest` [TV] | — | Whether an NCAP notice type is required |
| 9 | Fuel efficiency | Implemented and test-verified | `cec077c`, `8af8aea` | `FuelEfficiencyService`, `FuelLogController`, `fuel_logs.fill_type`, odometer provenance | `Phase5FuelOdometerIntegrityTest`, `Phase6FuelEditDateTest` [TV] | Browser check; legacy rows stay "estimated" | Odometer correction workflow (see risks) |
| 10 | Brand-new vs second-hand maintenance | Implemented and test-verified | `91113d3` | `VehicleMaintenancePlanningService`, `MaintenancePlanDueCalculator`, `vehicle_maintenance_plans` | `MaintenancePlanningTest`, `PreventiveMaintenanceIntervalDueDateTest`, `maintenance-planning.test.mjs` [TV] | Browser check; MySQL migration; manufacturer intervals must be entered per vehicle | Intervals require a recorded basis; there is no universal default |
| 11 | Brand-new vs second-hand registration | Implemented and test-verified | `41eca8e` | `VehicleRegistrationService`, `VehicleController`, registration columns | `VehicleRegistrationComplianceTest`, `Priority4APhase2Test`, `vehicle-registration.test.mjs` [TV] | Browser check; data entry for legacy vehicles | Plate policy (`requirePlateNumber`); whether identifier uniqueness needs a DB index |
| 12 | Potential increase of fuel cost | Implemented and test-verified | `cec077c` | `FuelPriceAnalyticsService`, `FuelCostProjectionService`, `FuelBudgetImpactService` | `Phase5FuelPriceProjectionTest`, `fuel-projection.test.mjs` [TV] | Browser check; Finance budget comparison with the flag on | Finance fuel budget category (`FLEET_FUEL_BUDGET_CATEGORY`) |
| 13 | Driver-to-vehicle ratio | Pre-existing; Phase 6 excludes archived records | `b0b60c8` | `DashboardController` | `DashboardDriverVehicleRatioTest`, `Phase6DashboardAnalyticsTest` [TV] | — | Whether an availability-based ratio is preferred |
| 14 | Weekly / monthly preventive maintenance | Implemented; scheduler runtime pending | `91113d3` | `PreventiveMaintenanceRecurrenceCalculator`, `SendMaintenanceReminders`, `routes/console.php` | `MaintenancePlanningTest`, recurrence tests [TV] | Production scheduler running (see the checklist) | — |
| 15 | Driver selection criteria | Implemented for license, DL code, transmission, capability and conflicts; revalidated at dispatch | `1be96c8`, `f446835` | Eligibility and dispatch services | As in rows 3 and 7 [TV] | — | Experience, performance, medical and workload rules |
| — | Test isolation (baseline) | Implemented and test-verified | `776c734`, `4d4e8ee` | `tests/TestEnvironmentGuard.php`, `tests/bootstrap.php`, `phpunit.xml` | `TestEnvironmentSafetyTest` [TV] | — | — |
| — | Fuel edit date fix | Implemented and test-verified | `8af8aea` | `FuelLogController` | `Phase6FuelEditDateTest` (13) [TV] | — | — |

## Role naming map (row 1)

| System role | Label | Closest panel term |
|---|---|---|
| `it_admin` | IT Admin | Super Admin. It deliberately cannot change operational data. |
| `fleet_manager` | Fleet Manager | Admin |
| `dispatcher` | Dispatcher | Staff / Other Officer |
| `maintenance` | Maintenance | Staff / Other Officer |
| `department_head` | Department Head | Other Officer |
| `driver` | Driver | Driver |

## Commit index (`ad3f634..b0b60c8`)

| Phase | Commit | Subject |
|---|---|---|
| 0B | `776c734` | test: harden test isolation for capstone corrections baseline |
| 0B | `4d4e8ee` | test: restrict temporary SQLite exception to fresh empty files |
| 1A | `fb615b8` | feat(reports): harden secure export authorization and audit accuracy |
| 1B | `1be96c8` | feat(dispatch): revalidate driver eligibility at dispatch time |
| 2A | `5717590` | feat(dispatch): restore rule-based dispatch recommendation behind a flag |
| 2A.1 | `907390d` | fix(dispatch): retire legacy recommendation writes and correct vehicle-type scoring |
| 2A.1 | `f446835` | test(dispatch): prove same-vehicle driver replacement is validated and persisted |
| 3 | `91113d3` | feat(maintenance): acquisition-aware preventive plans, combined due tracking and scheduled reminders |
| 4 | `41eca8e` | feat(vehicles): internal registration records, compliance assessment and renewal reminders |
| 5 | `cec077c` | feat(fuel): odometer integrity, fuel analytics and cost projection |
| 6A | `8af8aea` | fix(fuel): reject future transaction dates when editing fuel records |
| 6B | `b0b60c8` | feat(dashboard): role-scoped analytics with period filters and charts |
