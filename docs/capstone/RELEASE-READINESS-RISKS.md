# Release Readiness Risk Register

[Back to index](README.md)

**Severity:** Critical, High, Medium, Low.
**Blocking:** the risk must be closed before a production release of the capstone corrections.

**Owner roles:**
- **Release owner:** the system owner who approves releases
- **Ops:** HostForge account holder or database administrator
- **Dev:** the development team
- **Adviser:** capstone adviser or panel

| ID | Risk | Severity | Blocking | Remediation | Owner | Phase |
|---|---|---|---|---|---|---|
| R-01 | **Browser verification not done** for the corrected screens: dashboard analytics, maintenance planning, registration, fuel projection, dispatch recommendation | High | Yes | Scripted browser walkthrough on staging with synthetic data; record screenshots | Dev | Phase 8 |
| R-02 | **PDF password protection is client-side** (jsPDF), its cipher strength is unverified, and on-screen and `/reports/data` content is not protected | Medium | No (disclosed) | State the limitation; test-open a protected PDF manually; optionally adopt server-side PDF with AES (new dependency, needs approval) | Dev / Adviser | Phase 8 or later |
| R-03 | **MySQL/MariaDB behaviour unverified** for the five new migrations (types, FK actions, `ALTER TABLE` locking time) and for dispatch and fuel row locking | High | Yes | Run the isolated checklist in [DATABASE-SCHEMA-AND-ERD.md](DATABASE-SCHEMA-AND-ERD.md#5-mysql--mariadb-verification-checklist-isolated-environment-only) and the MySQL concurrency test configurations | Dev | Phase 8 |
| R-04 | **Scheduler runtime not proven**: `schedule:work` under supervisord, shared cache lock store | High | Yes, for the reminder feature | Checklist items #10–#11 and the plan in [PRODUCTION-VERIFICATION-CHECKLIST.md](PRODUCTION-VERIFICATION-CHECKLIST.md#4-scheduler-and-notification-verification-plan) | Release owner / Ops | Pre-release |
| R-05 | **Production database engine, version, host and network exposure unknown** | High | Yes | Checklist items #5, #7, #9 and owner questions 1–3 | Ops | Pre-release |
| R-06 | **Backups and restores not evidenced** | Critical | Yes | Confirm the HostForge backups or adopt the proposed policy; perform and record one restore test into an isolated database | Ops / Release owner | Pre-release |
| R-07 | **Main-branch reconciliation**: `feat/capstone-corrections` is local, unpushed and based on `ad3f634`; `main` may have moved | High | Yes | Fetch, compare and rebase or merge with review; rerun the full suite | Release owner / Dev | Phase 8 |
| R-08 | **Clinical 2 is uncommitted** in the original workspace and overlaps routes, RBAC, services, provider and phpunit | High | Yes, for any release that includes Clinical 2 | Separate reconciliation branch and review; do not mix it with the capstone release | Release owner / Dev | Separate |
| R-09 | **Registration records are internal, not LTO-verified**; legacy vehicles show "Not Recorded" until staff enter data | Medium | No | Data-entry plan for existing vehicles; keep the "internal record" wording | Release owner | Operations |
| R-10 | **Plate policy**: `requirePlateNumber` setting vs brand-new vehicles with a conduction sticker | Low | No | Owner confirms the setting value | Release owner | Operations |
| R-11 | **Identifier uniqueness enforced by the application only** (no DB unique index, because legacy values are unknown); concurrent entries could race | Medium | No | After legacy data is cleaned, consider unique indexes (a migration, needs approval) | Dev | Phase 8+ |
| R-12 | **Finance fuel budget category** (`FLEET_FUEL_BUDGET_CATEGORY`) not agreed with Finance; budget comparison falls back or is unavailable | Medium | No | Agree the category code with Finance before enabling the budget read | Release owner / Finance | Pre-enable |
| R-13 | **No odometer correction workflow**: readings are forward-only, so a mistyped high reading blocks later entries | Medium | No | Design an audited correction flow with a reason and approver | Dev / Adviser | Phase 8 |
| R-14 | **Report data minimization**: `/reports/data` serves every `reports.view` role; PDF and print are generated client-side from it | Medium | No | Gate the PDF and print payload on `reports.export` plus confirmation; trim fields | Dev | Phase 8 |
| R-15 | **Recommendation performance** on large fleets (every eligible pair evaluated; up to 3 TomTom calls) | Low | No (flag off) | Load-test with realistic data before enabling | Dev | Before enabling |
| R-16 | **Dataset readiness unverified**: `database/audits/dispatch_dataset_readiness_audit.sql` was prepared, not executed | Medium | Blocks Phase 2B only | Owner-approved read-only run against a **copy** of production | Release owner | Phase 2B.1 |
| R-17 | **No trained ML model**; risk of over-claiming "AI" in the defense | High (messaging) | No | Use "rule-based decision support"; present ML as future work | Dev / Adviser | Defense |
| R-18 | **Gemini disconnected**; service class remains in the code | Low | No | Keep disconnected or remove after approval | Dev | Later |
| R-19 | **Test isolation limits**: the default suite uses SQLite `:memory:`, mocks HTTP, and does not cover browsers or MySQL concurrency | Medium | No | Pair with R-01 and R-03 | Dev | Phase 8 |
| R-20 | **Dockerfile installs only `pdo_mysql`** while the configuration defaults to SQLite | Medium | No, if production sets `DB_CONNECTION` | Confirm via checklist #5 and #7; document the required `DB_CONNECTION` | Ops | Pre-release |
| R-21 | **`shipments` table not created by any Fleet migration**; the legacy numeric-shipment "Medical Supply Delivery" path reads it through `App\Models\Shipment` | Low | No | Confirm whether production has this table; retire or document the legacy path | Dev / Ops | Phase 8 |
| R-22 | **Uploads may be on the container overlay** (the existing Finance runbook says receipts are); photos, trip proofs and receipts could be lost on redeploy | High | Yes | Checklist #14; mount a persistent volume or switch receipts and trip proofs to database storage | Ops | Pre-release |
| R-23 | **Audit log and Finance append-only rules are enforced by the application only**; a database administrator or raw SQL could change them | Medium | No | Restrict DB privileges; optionally add DB triggers or an external log sink | Ops / Dev | Later |
| R-24 | **Transport and at-rest encryption unverified**; `MYSQL_ATTR_SSL_CA` and `SESSION_ENCRYPT` are off by default | Medium | No (private network) / Yes (public DB) | Checklist #9; owner question 3 | Ops | Pre-release |
| R-25 | **Fuel edits after a Finance expense is prepared or submitted** were not traced in Phase 7; `FuelLogController::update` has no Finance-state guard | Medium | No (Finance flags off) | Trace and test before enabling Finance expense write | Dev | Phase 8 |
| R-26 | **`trustProxies(at: '*')`** trusts forwarded headers from any source, which is safe only if the platform proxy overwrites them | Low | No | Confirm the HostForge proxy behaviour; integration endpoints already use their own trusted proxy lists | Ops | Pre-release |
| R-27 | **Interpolated column names in `DashboardAnalyticsService`**: safe today because the callers pass constants | Low | No | Keep this as a code-review rule; never pass request input | Dev | Ongoing |

## Phase 8A reconciliation

Phase 8A checked each risk against the code. The table below **supersedes** the "Blocking" and "Phase" columns above where they differ.

**Classifications:**
- **Remediated:** confirmed and fixed in Phase 8A.
- **Release-blocking:** confirmed, and must be closed before release.
- **Runtime:** requires runtime verification.
- **Policy:** requires an owner or hospital policy decision.
- **Optional:** an optional improvement.
- **N/A:** not applicable, with evidence.

| ID | Phase 8A classification | Evidence and note |
|---|---|---|
| R-01 | Runtime | No browser was run in Phase 8A. This is a Phase 8B item. |
| R-02 | Runtime | jsPDF 2.5.1 from a CDN without SRI. Encryption is requested; the algorithm was not verified. Phase 8B inspects a synthetic PDF. |
| R-03 | Runtime | The MySQL concurrency configurations exist but were not run (Phase 8B). |
| R-04 | Runtime | Scheduler entries `withoutOverlapping()`/`onOneServer()` [RV]. The running process is unproven. |
| R-05 | Runtime | The production engine is not recorded in the repository. |
| R-06 | Runtime; release-blocking | No backup evidence exists. A disposable restore test is planned for Phase 8B. |
| R-07 | Release-blocking | The branch is local and unpushed. No fetch was made in Phase 8A, by instruction. |
| R-08 | Release-blocking (Clinical 2 releases only) | Clinical 2 is still uncommitted in the original workspace, and was not imported. |
| R-09 | Policy | Legacy data-entry plan. |
| R-10 | Policy | `requirePlateNumber` value. |
| R-11 | Optional | Registration identifiers are normalized (trimmed, whitespace collapsed, upper-cased) and checked with `Rule::unique` against all vehicles, archived included. There is no DB index, so it is race-prone. `plate_number`, `license_number` and the generated numbers already have DB unique indexes; plate numbers are not case-normalized. Proposal only. |
| R-12 | Policy | Finance category code. |
| R-13 | Policy | The correction workflow needs an approved procedure. Phase 8A found no silent backward movement: every write path goes through `VehicleOdometerService::record`. |
| R-14 | **Remediated** | Personal, contact, receipt and payment fields were serialized to every report role, including through nested relations. They are now removed (`Phase8ReportDataMinimizationTest`). PDF/print still use `reports.view` data by design. |
| R-15 | Optional; runtime | The live candidate comparison (`GET /dispatch/candidate-vehicles/{reservation}`) is **not** flag-gated. It evaluates every vehicle×driver pair: in SQLite with synthetic data, 400 pairs gave 415 queries and a 2.4 MB response. The recommendation endpoint returns at most 10 pairs and makes at most 3 TomTom calls. Load-test on MySQL with a realistic fleet size. |
| R-16 | Policy | The audit SQL was preserved, not executed. |
| R-17 | Policy (messaging) | No trained model. The recommendation is described as rule-based. |
| R-18 | Optional | `GeminiDispatchExplanationService` is not referenced by any route, controller or view. |
| R-19 | Runtime | Same as R-01 and R-03. |
| R-20 | Runtime | Confirm the production `DB_CONNECTION`. See the corrected database-file row in [DATABASE-ARCHITECTURE.md](DATABASE-ARCHITECTURE.md). |
| R-21 | **Remediated** | The table is not an active dependency of any current flow. LOG1 deliveries use `log1_delivery_reservations`, and the UI shipment list is a stub. On a fresh schema the legacy path returned the raw SQL error (and an "Undefined array key" error with no shipment). It now returns a safe 422 message; the legacy path still works where a `shipments` table exists. No table was created. |
| R-22 | Runtime; release-blocking | Upload persistence. |
| R-23 | Optional | Database privileges or triggers. |
| R-24 | Runtime | TLS and at-rest encryption. |
| R-25 | **Remediated** | `FuelLogController::update` let unit price, cost, date, time, station, receipt, payment method and notes change after Finance received the expense, or while a write was in flight. Vehicle, driver, litres, odometer and fuel type were not editable; deletion was already impossible; retries never sent a different payload. Edits are now refused in those states (`Phase8FinanceSourceImmutabilityTest`, 11 states). |
| R-26 | Runtime | HostForge proxy behaviour. |
| R-27 | Optional | Code-review rule. |
| R-28 | **Remediated (new)** | Driver acceptance and trip start for non-Clinical 1 dispatches did not re-check expired registration or insurance. Dispatch creation did. Now they do; an unrecorded expiry stays non-blocking (`Phase8DispatchDocumentRevalidationTest`). |
| R-29 | Optional (new) | 24 controller `catch (\Exception $e)` blocks return `$e->getMessage()` to the browser, so an unexpected database error could reveal SQL text. Only the shipments case was fixed in Phase 8A. A general fix changes error handling widely and needs review. |
| R-30 | Policy (new) | Whether `REJECTED`, `CANCELLED` or `REVERSED` Finance expenses release their fuel record for editing. Currently locked. |
| R-31 | Optional (new) | CDN scripts (jsPDF, autotable, xlsx) have no SRI hash, and `xlsx` is loaded unpinned. Pinning and SRI would be a frontend change, with no new dependency. |
## Phase 8B and 8B.1 reconciliation

Phase 8B ran runtime checks against a **disposable** MySQL 8.4.13 container (synthetic data, 127.0.0.1 only) and an isolated headless browser. Phase 8B.1 remediated what it found. **Nothing here was verified against HostForge or production**; every production item remains unverified. MariaDB was not tested.

| ID | Phase 8B / 8B.1 classification | Evidence and note |
|---|---|---|
| R-01 | Runtime (partly verified) | Browser-verified on the disposable stack: dashboard analytics presets, custom range (including a rejected reversed range) and per-role sections; dashboard tracking requests per role; the secure-export modal; the reassignment review modal; the masked server error. **Not browser-verified in Phase 8B.1:** maintenance first-service and second-hand intake screens, registration and ownership-transfer screens, fuel projection interactions, and the recommendation selection flow (covered by PHP and JS tests only). |
| R-02 | **Remediated for Reports & Analytics; runtime-verified locally** | Phase 8B showed that the jsPDF 2.5.1 "protected" PDF used RC4 40-bit (V1/R2) and that qpdf opened it without the password. Phase 8B.1 first made protected PDF fail closed, then (after approval) replaced it: Reports & Analytics PDFs that need a file password are rendered on the server with dompdf 3.1.6 from the same rows as the CSV export and encrypted by qpdf with AES-256 (PDF 2.0, R6). The password reaches qpdf only on standard input; the result is re-checked (needs a password, opens with exactly the chosen one, R6, AESv3) before it is returned; any failure returns 503 and no file. A downloaded file was checked with qpdf 12.4.3, an independent R6 key check and Chrome's PDF viewer. Module-page PDFs are still created in the browser and can no longer be password-protected (the option is disabled there). On-screen and `/reports/data` content is not encrypted. Production needs qpdf in the image (Dockerfile updated; image build not run here). |
| R-03 | Runtime (disposable MySQL verified) | Migrations, backup and restore, and the guarded concurrency suites passed on disposable MySQL 8.4.13. Phase 8B.1 adds four bounded races (odometer readings, plan-linked completion, overlapping reminder runs, Finance submission against a fuel edit); the business suite passes 17/17. Production engine and MariaDB remain unverified. |
| R-15 | **Remediated (performance)** | The candidate comparison issued one maintenance-plan query per vehicle–driver pair (914 queries at 30×30). Active plans are now loaded once with the vehicles: 15 queries at 5×5, 20×20 and 30×30, with byte-identical normalized output. Weights, ordering, eligibility and the response contract are unchanged. |
| R-25 | **Remediated and concurrency-tested** | The fuel edit and the Finance submission lock `fuel_logs` then `finance_expenses` in the same order. On MySQL, an edit sent while the submission holds the locks waits, then is rejected with 422 and changes nothing. |
| R-29 | **Remediated** | Controller catch blocks that returned `$e->getMessage()` now use `App\Support\ClientSafeError`. Validation, authorization, HTTP and deliberate domain messages from application code are kept. Any other failure returns a generic message, HTTP 500 and a reference. The log records the reference, exception type, codes, route and origin, but never the message, SQL or bindings. Verified in the browser with `APP_DEBUG=false` using a MySQL `SIGNAL` trigger. |
| R-36 | Medium (new) | Protected PDFs depend on the `qpdf` binary in the runtime image. Without it they fail closed (503, no file). The Dockerfile now pins `php:8.3-apache-trixie` and installs `qpdf`; the image build and an in-container export were not run in Phase 8B.1. |
| R-31 | Optional (proposal) | Dependency review in the Phase 8B.1 report: pin `xlsx` and `@phosphor-icons/web`, add SRI to pinned CDN files or self-host, review the jsPDF advisories. No file was changed or downloaded. |
| R-32 | **Release prerequisite (new)** | The LOG1 identity migration (`2026_12_01_141130_add_log1_delivery_identity_to_reservations_table`) creates two `BEFORE` triggers on `log1_delivery_reservations`. With binary logging on, MySQL refuses trigger creation for an account without `SUPER` unless `log_bin_trust_function_creators` is enabled. Phase 8B enabled it **only on the disposable container**. For production, the database administrator decides how the triggers are created. Do not grant `SUPER` or set the global variable without DBA approval. |
| R-33 | Runtime (new) | **Stale odometer provenance after a code rollback.** Releases before Phase 5 write `current_odometer` without `odometer_status`, `odometer_source` or `odometer_recorded_at`. If production rolls back to such a release and later re-deploys, those columns can describe an older reading than `current_odometer`, which affects the "dated before the latest reading" check. After any such rollback, review the provenance of vehicles changed during the rollback window before re-deploying. |
| R-34 | **Remediated (new)** | The Department Head dashboard requested `/tracking/vehicles` (refused with 403) on load and every 10 seconds. The dashboard now receives `canViewVehicleTracking` from the same `vehicles.view` gate and skips the request. Permissions are unchanged; the endpoint still returns 403. |
| R-35 | **Remediated (new)** | The reassignment review listed vehicle–driver pairs as "Qualified" without the licence, registration, insurance, conflict or qualification checks that approval applies. Pairs now come from the same suitability and eligibility services; ineligible pairs are shown disabled with the reason, and approval still revalidates on the server. |
