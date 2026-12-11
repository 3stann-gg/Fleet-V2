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
