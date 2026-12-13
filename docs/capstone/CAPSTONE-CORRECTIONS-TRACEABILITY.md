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
| 4 | Database location and architecture | Documented. **Phase 8D:** production is MariaDB 11.8.8 with the Laravel `mysql` driver (owner-reported), verified on a disposable MariaDB 11.8.8; upload storage is database-backed (R-22 closed) | Phase 7 (docs only); `e98bf64`, `23a4b99` | `docs/capstone/*` | — | Host, TLS, at-rest encryption and backups [PP] (R-06, R-24) | Backup RPO, RTO and retention |
| 5 | Reports (CSV/PDF) and PDF password protection | Account-password confirmation implemented and test-verified. Weak browser PDF encryption (RC4 40-bit, opened without the password; R-02) removed in Phase 8B.1. **Protected Reports & Analytics PDFs are now rendered on the server and encrypted with AES-256 (R6) by qpdf**, verified before download; other module PDFs are unprotected only | `fb615b8`, `627727d`, `5a28afe` | `SecureReportExportController`, `SecureReportPdfRenderer`, `ProtectedPdfEncryptionService`, `SecureReportExportRequest`, `secure-export.js`, `bootstrap/app.php`, `Dockerfile` | `ReportExportSecurityTest`, `SecureReportExportTest`, `ProtectedReportPdfExportTest` (real-qpdf acceptance runs when `FLEET_TEST_QPDF_BINARY` is set), `secure-export.test.mjs` [TV]; downloaded file checked with qpdf, an independent R6 check and Chrome [RV] | Container image with qpdf not built here (R-36) | Who may export (currently dispatcher and maintenance only); confirm qpdf in the HostForge image |
| 6 | Vehicle types: EV, gasoline, diesel, hybrid | Pre-existing, extended in Phase 5 | `cec077c` | `Vehicle`, `FuelLogController`, `ChargingLogController`, `VehicleOdometerService` | `Phase5FuelOdometerIntegrityTest`, `Priority4APhase1Test`, powertrain tests [TV] | Browser check | — |
| 7 | Driver's license and DL codes | Pre-existing, hardened in Phase 1B | `1be96c8` | `DriverLicenseCompatibilityService`, `ReservationAssignmentEligibilityService`, `DispatchAssignmentService` | `DriverEligibilityDispatchSafetyTest`, `DriverLicenseCompatibilityTest` [TV] | MySQL locking for conflicts | Experience, medical fitness and workload rules (not modelled) |
| 8 | NCAP / traffic violations | Internal violation records pre-existing; **NCAP-specific handling not implemented**; no government integration | — | `TrafficViolationController`, `traffic_violations` | `TrafficViolationManagementTest` [TV] | — | Whether an NCAP notice type is required |
| 9 | Fuel efficiency | Implemented and test-verified | `cec077c`, `8af8aea` | `FuelEfficiencyService`, `FuelLogController`, `fuel_logs.fill_type`, odometer provenance | `Phase5FuelOdometerIntegrityTest`, `Phase6FuelEditDateTest` [TV] | Browser check; legacy rows stay "estimated" | Odometer correction workflow (see risks) |
| 10 | Brand-new vs second-hand maintenance | Implemented and test-verified | `91113d3` | `VehicleMaintenancePlanningService`, `MaintenancePlanDueCalculator`, `vehicle_maintenance_plans` | `MaintenancePlanningTest`, `PreventiveMaintenanceIntervalDueDateTest`, `maintenance-planning.test.mjs` [TV] | Browser check; MySQL migration; manufacturer intervals must be entered per vehicle | Intervals require a recorded basis; there is no universal default |
| 11 | Brand-new vs second-hand registration | Implemented and test-verified | `41eca8e` | `VehicleRegistrationService`, `VehicleController`, registration columns | `VehicleRegistrationComplianceTest`, `Priority4APhase2Test`, `vehicle-registration.test.mjs` [TV] | Browser check; data entry for legacy vehicles | Plate policy (`requirePlateNumber`); whether identifier uniqueness needs a DB index |
| 12 | Potential increase of fuel cost | Implemented and test-verified | `cec077c` | `FuelPriceAnalyticsService`, `FuelCostProjectionService`, `FuelBudgetImpactService` | `Phase5FuelPriceProjectionTest`, `fuel-projection.test.mjs` [TV] | Browser check; Finance budget comparison with the flag on | Finance fuel budget category (`FLEET_FUEL_BUDGET_CATEGORY`) |
| 13 | Driver-to-vehicle ratio | Pre-existing; Phase 6 excludes archived records | `b0b60c8` | `DashboardController` | `DashboardDriverVehicleRatioTest`, `Phase6DashboardAnalyticsTest` [TV] | — | Whether an availability-based ratio is preferred |
| 14 | Weekly / monthly preventive maintenance | Implemented; scheduler runtime pending | `91113d3` | `PreventiveMaintenanceRecurrenceCalculator`, `SendMaintenanceReminders`, `routes/console.php` | `MaintenancePlanningTest`, recurrence tests [TV] | `laravel-scheduler` is RUNNING in production (owner-reported); a completed reminder run is not yet evidenced (R-04) | — |
| 15 | Driver selection criteria | Implemented for license, DL code, transmission, capability and conflicts; revalidated at dispatch. Phase 8B.1: the reassignment review shows the same checks per pair and disables ineligible pairs (R-35) | `1be96c8`, `f446835`, `6bea87d` | Eligibility and dispatch services | As in rows 3 and 7 [TV] | — | Experience, performance, medical and workload rules |
| — | Test isolation (baseline) | Implemented and test-verified | `776c734`, `4d4e8ee` | `tests/TestEnvironmentGuard.php`, `tests/bootstrap.php`, `phpunit.xml` | `TestEnvironmentSafetyTest` [TV] | — | — |
| — | Fuel edit date fix | Implemented and test-verified | `8af8aea` | `FuelLogController` | `Phase6FuelEditDateTest` (13) [TV] | — | — |
| — | Client-safe server errors (Phase 8B.1) | Implemented and test-verified; browser-verified with `APP_DEBUG=false` | `b89ff8e` | `App\Support\ClientSafeError`, controller catch blocks | `ClientSafeErrorResponseTest` [TV] | Production log review | — |
| — | Candidate comparison query count (Phase 8B.1) | Implemented and test-verified; measured on disposable MySQL | `7ae1407` | `DispatchSuitabilityService`, `DispatchController` | `ComparePairsQueryCountTest` [TV] | — | — |
| — | MySQL race coverage (Phase 8B.1) | Test-verified on disposable MySQL | `4df9d1d` | `tests/MySqlConcurrency/Phase8BusinessConcurrencyTest.php` | business suite 17/17 | Production engine | — |
| — | Docker image and container verification (Phase 8B.2) | Verified locally (R-36 closed for local verification); production pending | — | `Dockerfile`, `docker/*` | Real-qpdf acceptance in the image, 27/27 | HostForge build and deployed container | — |
| — | Protected PDF work-folder race (Phase 8B.2) | Implemented and test-verified; container-verified (R-41) | `31b62f4` | `SecureReportPdfRenderer`, `ProtectedPdfEncryptionService` | `ProtectedReportPdfExportTest` [TV] | — | — |
| — | Insurance expiry round trip (Phase 8B.2) | Implemented and test-verified; browser-verified (R-40) | `33b81c6` | `Vehicle` (`insurance_expiry` cast) | `VehicleRegistrationComplianceTest` [TV] | — | — |
| — | Dependency security, Composer (Phase 8B.3, R-37) | Lockfile updated; `composer audit` 0 with and without `--no-dev`; full suite green | `952fbec` (Set A), `bda9243` (Set B) | `composer.lock` only (`composer.json` unchanged) | Full Pest suite, JS tests, MySQL suites, container build [TV] | Re-run `composer audit --locked` on the release candidate | — |
| — | CDN libraries pinned with SRI (Phase 8B.3, R-31, R-37) | Implemented and test-verified; browser-verified on the local container | `007046a` | Blade views (jsPDF 4.2.1, autotable 5.0.9, xlsx 0.20.3, Bootstrap 5.3.7, Leaflet 1.9.4, Phosphor 2.1.2) | `CdnAssetIntegrityTest` [TV]; module exports in the browser | — | — |
| — | Confidential module exports (Phase 8B.3, R-38) | Implemented and test-verified; browser-verified. Reservation, Dispatch and Driver exports are unavailable and refused by the server; the Reports & Analytics protected reports exclude patient details | `4bc03aa` | `SecureReportExportController`, `ReportController`, `SecureReportCsvExportService`, `secure-export.js`, `reports-data.js`, three module views | `SecureReportExportTest`, `Phase8ReportDataMinimizationTest`, `secure-export.test.mjs` [TV] | — | — |
| — | Protected PDF orphan cleanup (Phase 8B.3, R-39) | Implemented and test-verified; verified on Linux in a network-less container with real qpdf | `344add7` | `ProtectedPdfWorkFolderCleaner`, `fleet:secure-pdf:prune-orphans`, `routes/console.php`, `ProtectedPdfEncryptionService` | `ProtectedPdfWorkFolderCleanupTest` [TV] | Scheduler and work path on the deployed container | — |
| — | Maintenance fuel entry and driver data minimization (Phase 8B.3, R-43, R-46) | Implemented and test-verified; browser-verified (Maintenance recorded a fuel entry) | `4da6a1c` | `FuelLogController`, `ChargingLogController`, `VehicleController`, `fuel-add.js`, `fuel-modal.js` | `MaintenanceFuelEntryTest`, `fuel-add-vehicles.test.mjs`, `fuel-form-validation.test.mjs` [TV] | — | — |
| — | Maintenance Excel export (Phase 8B.3, R-47) | Implemented and test-verified; browser-verified | `779a307` | `maintenance-export.js` | `maintenance-export.test.mjs` [TV] | — | — |
| — | Dashboard auto-refresh (Phase 8B.3) | Test-verified and browser-verified; no code change | `a54589a` | `dashboard.js` | `dashboard-live-refresh.test.mjs` [TV] | — | — |
| — | MySQL harness encryption key preflight (Phase 8B.3, R-45) | Implemented and test-verified | `33db601` | `HarnessSafetyPolicy`, `tests/MySqlConcurrency/bin/run.php`, harness README | `MySqlConcurrencyHarnessSafetyTest` [TV] | — | — |
| — | Maintenance catalog configuration (R-42) | Implemented and test-verified; browser-verified end to end on a fresh synthetic installation. Fleet Manager maintains service types and technicians or workshops from Settings; Maintenance uses the active entries | `0f36e7d` | `settings.maintenance_catalog.update` (Fleet Manager only), `PUT /settings/maintenance-catalog`, `MaintenanceCatalogService`, `SettingsController`, Settings view and `settings.js`, Maintenance add form | `MaintenanceCatalogSettingsTest`, `FinalRbacRevisionTest`, `settings-maintenance-catalog.test.mjs` [TV] | `config:cache` on every serving container; Fleet Manager configures the production catalog | — |
| — | Settings data exposure review (Phase 8C, R-49) | Reviewed: no confidential fields; test-verified for all six roles and checked on the image; no code change | `28b6870` | `SettingsController::show` | `SettingsDataExposureTest` [TV] | — | — |
| — | First-ever settings save race (Phase 8C, R-50) | Implemented; reproduced, then verified on disposable MySQL and test-verified on SQLite; no migration; **Phase 8D:** 8/8 races per driver on disposable MariaDB 11.8.8 | `5ae5d0d` | `FleetSetting::lockCurrentForUpdate`, `SettingsController`, `MaintenanceCatalogService` | `FleetSettingFirstSaveTest` [TV], `Phase8BusinessConcurrencyTest` (MySQL) [TV] | — | — |
| — | Docker build context exclusions (Phase 8C, R-51) | Implemented; verified with a probe build and in the final image | `9643d13` | `.dockerignore` | — | — | — |
| — | MariaDB compatibility (Phase 8D, R-52, R-53) | Implemented and test-verified; verified on disposable MariaDB 11.8.8 under both Laravel drivers | `e98bf64` (PR #49) | `RouteEstimateProvenanceReadinessService`, `MySqlDeadlockRetryService` | `RouteEstimateProvenanceReadinessServiceTest`, `MySqlDeadlockRetryServiceTest` [TV] | Concurrent route saves on MariaDB (R-54) | — |
| — | Durable photo storage (Phase 8D, R-22) | Implemented and test-verified. New driver, profile and ordinary trip-log photos are stored in the database and served through authorized routes; no migration | `23a4b99` (PR #50) | `UploadedPhotoStorage`, `DriverController`, `ProfileController`, `TripLogController` | `UploadedPhotoStorageTest` [TV] | Production upload and view after deployment | — |

**Phase 8B.2 note.** Rows 2, 3, 9, 10, 11, 12 and 15 were browser-verified on the local container with synthetic data (see R-01). Their remaining verification is now staging and production only. Row 5 adds R-38: module-page PDFs are unprotected and some include confidential fields. Row 3 is unchanged: the recommendation is rule-based, and **trained ML remains not implemented**.

**Phase 8B.3 note.** Row 5: R-38 is resolved by making the Reservation, Dispatch and Driver module exports unavailable, with a server-side refusal. Reports & Analytics offers password-protected Reservations, Trips and Driver Performance reports without patient names or contact numbers. Authorized viewers can still read, and copy or photograph, records shown on screen. The settings permission for maintenance catalogs (R-42) is still an owner decision and blocks the related Settings workflow. All Phase 8B.3 verification is local and synthetic; it is not production evidence.

**R-42 note.** The maintenance catalog row closes R-42. Fleet Manager holds the single new permission `settings.maintenance_catalog.update`; no role holds `settings.update`, and no other assignment changed. The catalog endpoint saves one service type or one technician/workshop at a time and never deletes an entry. Work orders keep the names they were recorded with, so deactivating or renaming an entry does not change history. A fresh installation has the eight built-in service types and no technician or workshop until the Fleet Manager adds one.

**Phase 8C note.** The candidate `release/capstone-corrections-rc` merges `feat/capstone-corrections` (`0f36e7d`) into `main` (`ad3f634`). There were no conflicts, and the merge is not yet committed. `main` had no new development. Clinical 2 and the Central Admin account integration are **not included** (see `INTEGRATION-ARCHITECTURE.md`). Row 3 is unchanged: the dispatch recommendation is rule-based, and **trained ML remains not implemented**.

**Phase 8D note.** PR #46 merged the candidate into `main` as `1a395b5` (2026-12-12), so the Phase 8C commits are now on `main`; the Commits column above shows them. `main` is now `e98bf64`. Production runs MariaDB 11.8.8 with the Laravel `mysql` driver (owner-reported). The corrections were verified on a disposable MariaDB 11.8.8, and the two MariaDB-only defects found were fixed in PR #49. Upload storage is database-backed (PR #50). Full PHP suite on `e98bf64`: 4,450 tests, 4,443 passed, 7 skipped, 0 failures. Open items are listed in [RELEASE-READINESS-RISKS.md](RELEASE-READINESS-RISKS.md#phase-8d-reconciliation-production-preflight-mariadb-and-merged-main). Rows 3, 8 and 15 are unchanged: trained ML, NCAP-specific handling, and experience, medical and workload rules are not implemented.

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

### Commits after `4df9d1d` (to `0f36e7d`)

| Phase | Commit | Subject |
|---|---|---|
| 8B.1 | `9f26e7c` | docs(capstone): Phase 8B and 8B.1 risk, runbook and traceability updates |
| 8B.2 | `31b62f4` | fix(reports): tolerate concurrent creation of the protected PDF work folder |
| 8B.2 | `33b81c6` | fix(vehicles): serve insurance expiry as a calendar date so edits keep it |
| 8B.2 | `17da454` | docs(capstone): Phase 8B.2 container, dependency and browser verification results |
| 8B.3 | `952fbec` | fix(deps): update production packages with security advisories (Set A) |
| 8B.3 | `bda9243` | chore(deps): update development packages with security advisories (Set B) |
| 8B.3 | `4bc03aa` | fix(exports): refuse unprotected Reservation, Dispatch and Driver exports (R-38) |
| 8B.3 | `007046a` | fix(frontend): pin CDN libraries to reviewed versions with SRI (Set C) |
| 8B.3 | `344add7` | fix(reports): remove protected PDF work folders left by killed workers (R-39) |
| 8B.3 | `4da6a1c` | fix(fuel): let Maintenance record fuel and stop leaking driver records (R-43, R-46) |
| 8B.3 | `779a307` | fix(maintenance): make the Excel export work and align its columns (R-47) |
| 8B.3 | `33db601` | test(mysql): require a throwaway APP_KEY before business concurrency runs (R-45) |
| 8B.3 | `a54589a` | test(dashboard): cover the live refresh loop |
| 8B.3 | `83cdce6` | docs(capstone): Phase 8B.3 dependency, confidentiality and cleanup results |
| R-42 | `0f36e7d` | feat(settings): let Fleet Manager manage the maintenance catalog (R-42) |

### Commits after `0f36e7d` (to `e98bf64`)

| Phase | Commit | Subject |
|---|---|---|
| 8C | `5ae5d0d` | fix(settings): keep one settings record when first saves race (R-50) |
| 8C | `28b6870` | test(settings): cover settings data returned to each role (R-49) |
| 8C | `9643d13` | chore(docker): exclude dataset audits, dumps and profiles from the build context (R-51) |
| 8C | `1a395b5` | Merge pull request #46 (release candidate into `main`) |
| 8D | `23a4b99` | fix(storage): keep driver, profile and trip-log photos across redeploys (#50) |
| 8D | `e98bf64` | fix: MariaDB 11.8 compatibility for route provenance readiness and maintenance races (#49) |

PR #47 (dispatcher reservation edit) and PR #48 (Clinical 1 approvals) are also on `main` but are not capstone corrections.
