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
| 2 | Dashboard analytics | Implemented; browser-verified on disposable MySQL (Phase 8B.1); production pending | `b0b60c8` (Phase 6B), `50662bf` (tracking 403) | `DashboardAnalyticsService`, `DashboardController::analytics`, `dashboard/index.blade.php`, `dashboard-analytics.js`, `dashboard.css` | `Phase6DashboardAnalyticsTest` (46), `dashboard-analytics.test.mjs` (12) [TV] | Production check; the period filter, custom range and role sections were browser-verified on synthetic data in Phase 8B.1. Phase 8B.1 also stops the Department Head dashboard requesting live tracking it may not read (R-34) | — |
| 3 | AI-based dispatching | Rule-based decision support implemented behind a flag. **Trained ML: not implemented / deferred.** | `1be96c8`, `5717590`, `907390d`, `f446835` | `DispatchRecommendationService`, `DispatchController::recommendation`, `dispatch-add.js` | `DispatchRecommendationTest`, `DriverEligibilityDispatchSafetyTest`, `DispatchDriverSelectionTest`, `dispatch-recommendation.test.mjs` [TV] | Browser check with the flag on in staging; TomTom traffic with a real key | Whether to enable the recommender; whether Phase 2B (dataset audit, then ML) proceeds; Gemini stays disconnected |
| 4 | Database location and architecture | Documented | Phase 7 (docs only) | `docs/capstone/*` | — | Engine and version, host, TLS, at-rest encryption, persistent storage, backups (all [PP]) | Backup RPO, RTO and retention |
| 5 | Reports (CSV/PDF) and PDF password protection | Account-password confirmation implemented and test-verified. Weak browser PDF encryption (RC4 40-bit, opened without the password; R-02) removed in Phase 8B.1. **Protected Reports & Analytics PDFs are now rendered on the server and encrypted with AES-256 (R6) by qpdf**, verified before download; other module PDFs are unprotected only | `fb615b8`, `627727d`, `5a28afe` | `SecureReportExportController`, `SecureReportPdfRenderer`, `ProtectedPdfEncryptionService`, `SecureReportExportRequest`, `secure-export.js`, `bootstrap/app.php`, `Dockerfile` | `ReportExportSecurityTest`, `SecureReportExportTest`, `ProtectedReportPdfExportTest` (real-qpdf acceptance runs when `FLEET_TEST_QPDF_BINARY` is set), `secure-export.test.mjs` [TV]; downloaded file checked with qpdf, an independent R6 check and Chrome [RV] | Container image with qpdf not built here (R-36) | Who may export (currently dispatcher and maintenance only); confirm qpdf in the HostForge image |
| 6 | Vehicle types: EV, gasoline, diesel, hybrid | Pre-existing, extended in Phase 5 | `cec077c` | `Vehicle`, `FuelLogController`, `ChargingLogController`, `VehicleOdometerService` | `Phase5FuelOdometerIntegrityTest`, `Priority4APhase1Test`, powertrain tests [TV] | Browser check | — |
| 7 | Driver's license and DL codes | Pre-existing, hardened in Phase 1B | `1be96c8` | `DriverLicenseCompatibilityService`, `ReservationAssignmentEligibilityService`, `DispatchAssignmentService` | `DriverEligibilityDispatchSafetyTest`, `DriverLicenseCompatibilityTest` [TV] | MySQL locking for conflicts | Experience, medical fitness and workload rules (not modelled) |
| 8 | NCAP / traffic violations | Internal violation records pre-existing; **NCAP-specific handling not implemented**; no government integration | — | `TrafficViolationController`, `traffic_violations` | `TrafficViolationManagementTest` [TV] | — | Whether an NCAP notice type is required |
| 9 | Fuel efficiency | Implemented and test-verified | `cec077c`, `8af8aea` | `FuelEfficiencyService`, `FuelLogController`, `fuel_logs.fill_type`, odometer provenance | `Phase5FuelOdometerIntegrityTest`, `Phase6FuelEditDateTest` [TV] | Browser check; legacy rows stay "estimated" | Odometer correction workflow (see risks) |
| 10 | Brand-new vs second-hand maintenance | Implemented and test-verified | `91113d3` | `VehicleMaintenancePlanningService`, `MaintenancePlanDueCalculator`, `vehicle_maintenance_plans` | `MaintenancePlanningTest`, `PreventiveMaintenanceIntervalDueDateTest`, `maintenance-planning.test.mjs` [TV] | Browser check; MySQL migration; manufacturer intervals must be entered per vehicle | Intervals require a recorded basis; there is no universal default |
| 11 | Brand-new vs second-hand registration | Implemented and test-verified | `41eca8e` | `VehicleRegistrationService`, `VehicleController`, registration columns | `VehicleRegistrationComplianceTest`, `Priority4APhase2Test`, `vehicle-registration.test.mjs` [TV] | Browser check; data entry for legacy vehicles | Plate policy (`requirePlateNumber`); whether identifier uniqueness needs a DB index |
| 12 | Potential increase of fuel cost | Implemented and test-verified | `cec077c` | `FuelPriceAnalyticsService`, `FuelCostProjectionService`, `FuelBudgetImpactService` | `Phase5FuelPriceProjectionTest`, `fuel-projection.test.mjs` [TV] | Browser check; Finance budget comparison with the flag on | Finance fuel budget category (`FLEET_FUEL_BUDGET_CATEGORY`) |
| 13 | Driver-to-vehicle ratio | Pre-existing; Phase 6 excludes archived records | `b0b60c8` | `DashboardController` | `DashboardDriverVehicleRatioTest`, `Phase6DashboardAnalyticsTest` [TV] | — | Whether an availability-based ratio is preferred |
| 14 | Weekly / monthly preventive maintenance | Implemented; scheduler runtime pending | `91113d3` | `PreventiveMaintenanceRecurrenceCalculator`, `SendMaintenanceReminders`, `routes/console.php` | `MaintenancePlanningTest`, recurrence tests [TV] | Production scheduler running (see the checklist) | — |
| 15 | Driver selection criteria | Implemented for license, DL code, transmission, capability and conflicts; revalidated at dispatch. Phase 8B.1: the reassignment review shows the same checks per pair and disables ineligible pairs (R-35) | `1be96c8`, `f446835`, `6bea87d` | Eligibility and dispatch services | As in rows 3 and 7 [TV] | — | Experience, performance, medical and workload rules |
| — | Test isolation (baseline) | Implemented and test-verified | `776c734`, `4d4e8ee` | `tests/TestEnvironmentGuard.php`, `tests/bootstrap.php`, `phpunit.xml` | `TestEnvironmentSafetyTest` [TV] | — | — |
| — | Fuel edit date fix | Implemented and test-verified | `8af8aea` | `FuelLogController` | `Phase6FuelEditDateTest` (13) [TV] | — | — |
| — | Client-safe server errors (Phase 8B.1) | Implemented and test-verified; browser-verified with `APP_DEBUG=false` | `b89ff8e` | `App\Support\ClientSafeError`, controller catch blocks | `ClientSafeErrorResponseTest` [TV] | Production log review | — |
| — | Candidate comparison query count (Phase 8B.1) | Implemented and test-verified; measured on disposable MySQL | `7ae1407` | `DispatchSuitabilityService`, `DispatchController` | `ComparePairsQueryCountTest` [TV] | — | — |
| — | MySQL race coverage (Phase 8B.1) | Test-verified on disposable MySQL | `4df9d1d` | `tests/MySqlConcurrency/Phase8BusinessConcurrencyTest.php` | business suite 17/17 | Production engine | — |
| — | Docker image and container verification (Phase 8B.2) | Verified locally (R-36 closed for local verification); production pending | — | `Dockerfile`, `docker/*` | Real-qpdf acceptance in the image, 27/27 | HostForge build and deployed container | — |
| — | Protected PDF work-folder race (Phase 8B.2) | Implemented and test-verified; container-verified (R-41) | Phase 8B.2 (uncommitted) | `SecureReportPdfRenderer`, `ProtectedPdfEncryptionService` | `ProtectedReportPdfExportTest` [TV] | — | — |
| — | Insurance expiry round trip (Phase 8B.2) | Implemented and test-verified; browser-verified (R-40) | Phase 8B.2 (uncommitted) | `Vehicle` (`insurance_expiry` cast) | `VehicleRegistrationComplianceTest` [TV] | — | — |

**Phase 8B.2 note.** Rows 2, 3, 9, 10, 11, 12 and 15 were browser-verified on the local container with synthetic data (see R-01). Their remaining verification is now staging and production only. Row 5 adds R-38: module-page PDFs are unprotected and some include confidential fields. Row 3 is unchanged: the recommendation is rule-based, and **trained ML remains not implemented**.

## Role naming map (row 1)

| System role | Label | Closest panel term |
|---|---|---|
| `it_admin` | IT Admin | Super Admin. It deliberately cannot change operational data. |
| `fleet_manager` | Fleet Manager | Admin |
| `dispatcher` | Dispatcher | Staff / Other Officer |
| `maintenance` | Maintenance | Staff / Other Officer |
| `department_head` | Department Head | Other Officer |
| `driver` | Driver | Driver |

## Commit index (`ad3f634..4df9d1d`, plus the Phase 8B.1 docs commit that adds this table)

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
| 7 | `5d37c79` | docs(capstone): database architecture, security, backup and deployment documentation |
| 8A | `de975aa` | fix(security): lock Finance source fuel records, minimize report data, recheck dispatch documents |
| 8A | `f698e4f` | fix(reservations): fail safely when the legacy shipments table is absent |
| 8A | `395cbd7` | docs(capstone): Phase 8A risk reconciliation and corrected claims |
| 8B | `89b6d67` | test(mysql): scope the test guard for disposable MySQL suites |
| 8B.1 | `b89ff8e` | fix(security): return client-safe errors with incident references instead of raw exception text |
| 8B.1 | `627727d` | feat(reports): server-side AES-256 password-protected PDFs with dompdf and qpdf |
| 8B.1 | `5a28afe` | fix(reports): never save a refused CSV export response as the report file |
| 8B.1 | `6bea87d` | fix(dispatch): show real eligibility for reassignment pairs and disable ineligible ones |
| 8B.1 | `50662bf` | fix(dashboard): request live tracking only for roles that may read it |
| 8B.1 | `7ae1407` | perf(dispatch): load active maintenance plans once for candidate comparison |
| 8B.1 | `4df9d1d` | test(mysql): add Phase 8 odometer, plan, reminder and Finance race coverage |
