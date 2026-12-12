# Database Security, Backup and Recovery

[Back to index](README.md)

## Part A: Security controls

### A1. Authentication and credentials

| Control | Implementation | Label |
|---|---|---|
| Password storage | `User` casts `password` as `'hashed'` (bcrypt, `BCRYPT_ROUNDS`, default 12 in `.env.example`). `password` and `remember_token` are `#[Hidden]`. | [RV] |
| One-time codes (2FA, password recovery) | `AuthenticationCodeService` stores `Hash::make($code)` with `expires_at`, allows 2 resends and enforces a 30 s cooldown | [RV] |
| Session security | `FleetSessionSecurity` invalidates the session and regenerates the CSRF token after 300 s idle. The Laravel session lifetime is 120 min. Cookies are `http_only`, `same_site=lax`, and `secure` when `SESSION_SECURE_COOKIE` is set. | [RV] [TV] |
| Retired accounts | `RejectRetiredFinanceAccounts` is appended to the `web` group | [RV] [TV] |
| Re-authentication for exports | `SecureReportExportController` checks the current password, locks after 5 failures for 60 s, keeps a 300 s confirmation bound to the confirming user and session, and never flashes `export_password*` into the session | [RV] [TV] |
| Secrets location | Database credentials, API keys and receipt keys come only from environment variables. `.dockerignore` excludes `.env*`; no `.env` is committed. | [RV] |

### A2. Authorization

| Layer | Implementation | Label |
|---|---|---|
| Module RBAC | `config/fleet_rbac.php` defines access (none, view, limited, full) for 6 roles × 11 modules. The `fleet.module:{module}` route middleware (`FleetModuleAccess`) returns 403. | [RV] [TV] |
| Permission gates | `User::hasPermission()`, for example `reports.export` (dispatcher and maintenance only) and `cost_analysis.view` (fleet_manager, maintenance, it_admin) | [RV] [TV] |
| Object authorization | 13 policies (`app/Policies`) called through `authorize()` in controllers | [RV] |
| Data scoping | Driver and department-head queries are narrowed in the controllers and services (`DashboardAnalyticsService` mirrors `DashboardController`); scopes with no access use an empty predicate (`whereRaw('1 = 0')`) | [RV] [TV] |
| Client-side checks | The JS RBAC checks only affect the interface. The server is authoritative. | [RV] |

### A3. Input handling and SQL safety

| Control | Implementation | Label |
|---|---|---|
| Validation | Form requests and controller validators on every write path | [RV] |
| ORM and query builder | Eloquent and the query builder use PDO prepared statements with bound parameters | [RV] |
| Mass assignment | 33 of 38 models declare `$fillable`. `User` uses the `#[Fillable]` attribute. `RouteEstimateProvenance` and `InternalRouteEstimateAttestation` use `$guarded = ['*']`. Append-only Finance records inherit from `ImmutableFinanceExpenseRecord`. `Shipment` and `TransportRequest` have no fillable list; neither is mass-assigned from a request. No model uses `$guarded = []`. | [RV] |
| CSRF | Every `web` route uses Laravel's CSRF middleware. API integration routes (`routes/api.php`) are stateless and authenticated by keys. | [RV] |
| CSV formula injection | `SecureReportExportController` neutralises cell values that start with `=`, `+`, `-`, `@`, tab or carriage return (`/^[=+\-@\t\r]/`) before `SecureReportCsvExportService` streams them | [RV] [TV] |

#### Raw SQL inventory

These call sites were reviewed with `grep` for `whereRaw`, `orWhereRaw`, `selectRaw`, `orderByRaw`, `havingRaw`, `groupByRaw`, `DB::raw`, `DB::statement`, `DB::select` and `->prepare(`.

| Pattern | Location | Input reaching the SQL text | Assessment |
|---|---|---|---|
| `whereRaw('1 = 0')` | many controllers and services | none (constant) | Safe: an explicit "no access" predicate |
| `whereRaw('LOWER(email) = ?', [$email])` | `Auth/ForgotPasswordController` (3) | bound parameter | Safe |
| `whereRaw("UPPER(REPLACE(...receipt_number...)) = ?", [$receipt])` | `FinanceExpenseEligibility` | bound parameter | Safe |
| `orderByRaw('CASE WHEN reservations.id = ? ...', [$id])` | `Api/IntegrationTransportStatusController` | bound parameter | Safe |
| `orWhereRaw('DATE(maintenances.completion_date) >= DATE(vehicles.acquisition_date)')` | `DashboardAnalyticsService` | none (column names) | Safe |
| `selectRaw("{$column} ...")`, `groupByRaw("DATE({$column})")` | `DashboardAnalyticsService::distribution()` / `trend()` | **interpolated column name** | Safe today: the callers pass only hard-coded column names. This is a code-review rule to keep: never pass request input. |
| `selectRaw("{$reservationTable}.vehicle_id, SUM({$tripTable}.distance) ...")` | `EnergyAnalyticsService` | interpolated table names from model `getTable()` | Safe: model constants |
| `selectRaw('driver_id, SUM(energy_added_kwh) ...')`, `havingRaw('COUNT(*) > 1')`, `selectRaw('1')` | `DriverPerformanceController`, `FleetNotificationSchemaReadinessService`, `Clinical1/StatusOutbox`, `IntegrationTransportStatusController` | none | Safe |
| `$pdo->prepare('insert into '.self::TABLE ...)` | `DatabaseFinanceExpenseReceiptStorage` | class constant table name, bound values | Safe |
| `->prepare(...)` in `FinanceExpenseController`, `FinanceExpenseFoundation`, `PrepareFinanceExpenseRequest` | — | — | Not SQL: these are `FinanceExpensePolicy::prepare()` and workflow method calls |

No raw SQL path was found that places request input into the SQL text [RV]. This is a static review; it was not penetration-tested.

### A4. Encryption: what is and is not in place

These are **different** protections, and they must not be confused.

| Protection | Status | Label |
|---|---|---|
| **HTTPS to users** | Terminated in front of the container (reverse proxy). Laravel trusts `X-Forwarded-*` from any proxy (`trustProxies(at: '*')`). Integration endpoints check `X-Forwarded-Proto` against configured trusted proxies, with an optional `INTEGRATION_HTTPS_PROBE`. | [RV] code; [PP] that the production certificate is enforced |
| **HTTPS to integrations** | Outbound clients require `https://` base URLs and allowlisted hosts (Finance, LOG1, Clinical 1); redirects are disabled for the Clinical 1 webhook | [RV] [TV] |
| **Database transport encryption (TLS)** | Supported for MySQL/MariaDB only when `MYSQL_ATTR_SSL_CA` is set, and it is not set by default. Whether the production DB connection uses TLS is unknown. | [PP] |
| **Database encryption at rest** | Not controlled by the application. It depends on the HostForge database or storage. **Not verified.** | [PP] |
| **Application-level field encryption** | Finance receipts in database storage are encrypted with AES-256-GCM chunks and versioned keys (`FINANCE_EXPENSE_RECEIPT_KEYS`, kept separate from `APP_KEY`). Other columns, including vehicle registration identifiers, are stored in plain text and protected by access control and masking. | [RV] |
| **Session encryption** | `SESSION_ENCRYPT` defaults to `false`. Session data is in the `sessions` table. | [RV] |
| **Password hashing** | bcrypt (one-way). This is not encryption. | [RV] |
| **PDF password protection** | Optional. Applied in the **browser** by jsPDF 2.5.1 (loaded from `cdn.jsdelivr.net`, version-pinned, **without a Subresource Integrity hash**) through `encryption.userPassword` (`public/assets/js/core/secure-export.js`). The password is held in page memory for at most 5 s and consumed by the next PDF only. Encryption is requested, but the algorithm and key length written into the file were **not verified** in Phase 8A: jsPDF's built-in handler is commonly documented as the legacy PDF Standard Security Handler (RC4, 40-bit), which is weak. Phase 8B must inspect the `/Encrypt` dictionary of a synthetic PDF. It is not server-side encryption, and it does not protect the data on the screen or the `/reports/data` response. | [RV]; algorithm and strength [PP] |
| **CSV** | Never password-protected; streamed with `no-store` headers | [RV] |

### A5. Audit logging

- `AuditLogService::log()` and `logSystem()` record the actor (a snapshot that survives user deletion), the module, the action, the target, old and new values with passwords removed, the IP address, the user agent, the method and the path [RV].
- Call sites cover authentication, user accounts, vehicles (including registration review), drivers, reservations, dispatch, route plans, maintenance and plans, fuel, charging, checklists, sanitation, traffic violations, settings, cost budgets, secure exports, Clinical 1 and the LOG1/LOG2 bookings [RV].
- Dispatch recommendation generation is audit-logged with the candidate counts and the top vehicle [RV].
- Audit logs are visible only to `fleet_manager` and `it_admin` (`audit_logs` module) [RV].
- Audit rows are not cryptographically chained. A database administrator could change them [RV]. This limitation is listed in the risk register.

### A5a. Report data minimization (Phase 8A)

- `/reports/data` feeds the on-screen reports, browser PDF/print and the server CSV. It requires `reports.view`; exports additionally require `reports.export` and a password confirmation. The two permissions stay separate [RV] [TV].
- `ReportController` removes fields no report uses from every serialized record and nested relation: driver licence number, contact number, email, address, emergency contact, notes, photo and linked user id; reservation contact number and notes; fuel receipt number, payment method and notes [RV] [TV] (`Phase8ReportDataMinimizationTest`).
- Reports still contain operational identifiers the reports display: plate numbers, driver names, patient names on reservation reports (roles that may see reservations only), costs and odometer readings [RV].
- Fleet Manager, IT Admin and Dispatcher see all departments; Maintenance sees vehicles, maintenance and fuel only. `department_head` has no `reports.view`, so the department-scoped branch is not reachable [RV].

### A6. Finance immutability

- `finance_expense_evidence_versions`, `finance_expense_events` and `finance_expense_requests` extend `ImmutableFinanceExpenseRecord`. Its Eloquent `updating` and `deleting` hooks throw `LogicException('Finance expense history is append-only.')` [RV].
- All Finance foreign keys are `restrict` [RV].
- **Source fuel record (Phase 8A).** A fuel record that is the source of a Finance expense cannot be edited while a Finance write is `ready`, `dispatching` or `reconciliation_required`, or while Finance holds an accepted revision it has not `RETURNED` (`FinanceExpense::locksSourceFuelLog`, checked in `FuelLogController::update` under the fuel-record and expense row locks). Edits stay possible before the first submission, after Finance returns the expense, and after Finance definitively refused the first write; the `source_changed` eligibility check then requires a new evidence version [RV] [TV] (`Phase8FinanceSourceImmutabilityTest`). Fuel records cannot be deleted at all [RV] [TV].
- A retry always sends the operation's frozen payload; if the source changed, the send is blocked instead of sending different data [RV].
- Whether a `REJECTED`, `CANCELLED` or `REVERSED` expense should release its fuel record for editing is an **owner and Finance policy decision**; it is currently kept locked [PO].
- **Limitation:** immutability is enforced in the application only. There are no database triggers, so raw SQL or a database administrator can still modify the rows [RV].

### A7. Integration authentication

See [INTEGRATION-ARCHITECTURE.md](INTEGRATION-ARCHITECTURE.md). In summary:

- Inbound LOG1/LOG2 requests use `X-API-Key` and Clinical 1 requests use `Authorization: Bearer`. Secrets are compared as SHA-256 digests with `hash_equals`, with per-key expiry, scopes (LOG1/LOG2) and HTTPS enforcement through trusted proxies [RV] [TV].
- Outbound calls use per-system API keys from the environment. The Clinical 1 status webhook adds an HMAC-SHA256 signature over `timestamp.body` [RV].

## Part B: Backup strategy

**No backup job, script or storage target exists in the repository.** Every item below is a **[PO] Proposed operational policy** unless it is marked otherwise. The repository does not show that daily or any other backups currently exist [PP].

### B1. What must be backed up

| Asset | Contents | Why it matters | Proposed method [PO] |
|---|---|---|---|
| **Fleet database** | All 56 tables, including the sessions, cache, audit, Finance history and integration link tables | System of record | Logical dump with a consistent snapshot. For MySQL/MariaDB that is `--single-transaction`, and `--hex-blob` for the base64/encrypted rows, as the existing Finance runbook describes. Or a provider snapshot if HostForge offers one [PP]. |
| **Uploaded files** | `storage/app/public` (photos), `storage/app/private` (trip proofs), `storage/app/finance-receipts` | Evidence not stored in the database | File-level copy taken at the same time as the database backup, if a persistent volume exists [PP] |
| **Source and configuration** | Git repository, Dockerfile, `docker/*` | Rebuild the image | Git remote plus a recorded image digest per release |
| **Keys and secrets** | `APP_KEY`, `FINANCE_EXPENSE_RECEIPT_KEYS`, DB credentials, integration keys | Without `APP_KEY` and the receipt keys, encrypted data and sessions cannot be read | Stored in a separate secret manager or offline vault, **never in the same location as the database backups** |
| **External subsystems** | LOG1/LOG2, Clinical 1 and Finance databases | Owned by those teams | Out of Fleet's scope; each owner keeps their own backups |

### B2. Proposed policy (to be adopted by the owner) [PO]

| Item | Proposal |
|---|---|
| Frequency | Choose it from an agreed **RPO**, for example "at most N hours of data loss". The owner sets the value; this document does not invent one. |
| Retention | Several daily, weekly and monthly generations, sized by the owner |
| Encryption | Encrypt backup files at rest with a key held separately from the backup store |
| Access | Only named operators; read access is logged |
| Off-site | At least one copy outside the HostForge account or region |
| Integrity | Record a checksum (SHA-256) for every backup; test-restore regularly |
| Monitoring | Alert on a failed or missing backup |
| Before releases | Take a fresh backup **immediately before** running migrations |

### B3. Credential-safe backup example (for an operator, not to be run by this project)

**NOT AUTHORIZED in this phase.** This example shows how an operator could avoid exposing passwords. It must not be run against production without the owner's decision.

```sh
# Credentials come from a protected option file (mode 600) that is never committed,
# never echoed and never passed on the command line or stored in shell history.
umask 077
mariadb-dump --defaults-extra-file=/secure/path/fleet-backup.cnf \
  --single-transaction --quick --routines --triggers --hex-blob \
  "$FLEET_DB_NAME" | gzip > "fleet-$(date -u +%Y%m%dT%H%M%SZ).sql.gz"
sha256sum fleet-*.sql.gz > fleet-backup.sha256
```

Use `mysqldump` when the engine is MySQL. The engine is [PP]. Do not put `-p<password>` on the command line.

## Part C: Restore and disaster-recovery runbook

**RPO** (Recovery Point Objective) is how much recent data the hospital can afford to lose. **RTO** (Recovery Time Objective) is how long Fleet may be unavailable. The owner must define both; they are **not** defined in the repository [PP].

**Never restore over production blindly.** Restore into an isolated environment first, verify it, then decide.

- **Prefer an application rollback.** Most failed releases are fixed by redeploying the previous compatible image, not by restoring data. Before relying on that, confirm the previous release works with the current schema [PP].
- **A restore loses newer data.** Every transaction recorded after the backup point (reservations, dispatches, fuel, Finance states, integration receipts) is lost or must be re-entered and reconciled.
- **Approval.** Any production restore needs incident-specific approval from the release owner. It is never a routine step [PO].
- **Keep assets separate.** The database, uploaded files and keys are restored from their own backups and verified separately. Credentials are never written into tickets, logs or chat.

1. **Declare the incident.** Record the time, the symptoms and the decision-maker. Stop changes: no deployments.
2. **Assess.** Decide whether this is data corruption, accidental deletion, infrastructure loss or a security incident. For a security incident, preserve the evidence first.
3. **Choose the restore point.** Pick the newest verified backup taken before the incident, and confirm its checksum.
4. **Prepare an isolated target.** Use a new, empty database (never the production database) with the same engine and major version.
5. **Restore the database** into the isolated target using credentials from a protected option file.
6. **Restore the files** (photos, trip proofs, receipts) from the matching file backup.
7. **Restore the keys.** Supply the original `APP_KEY` and the receipt key map from the secret vault. Without them, encrypted receipts cannot be read.
8. **Verify** with the read-only checks in [PRODUCTION-VERIFICATION-CHECKLIST.md](PRODUCTION-VERIFICATION-CHECKLIST.md): `migrate:status` matches the release, row counts are reasonable, the latest reservations, dispatches and fuel logs are present, the audit log continues, and a sample of Finance receipts decrypts.
9. **Decide on cut-over.** The owner decides whether to switch the application to the restored database or copy back specific records only. Record the data-loss window (actual RPO).
10. **Reconcile integrations.** Compare in-flight LOG1/LOG2 deliveries, Clinical 1 receipts and outbox, and Finance expense states with the external systems. External systems may hold newer states than the restored Fleet data.
11. **Invalidate sessions and caches.** Clear `sessions`, `cache` and `cache_locks` after cut-over so that restored sessions and locks are not reused.
12. **Post-incident review.** Record the root cause, actual RPO and RTO, and improvements. Schedule the next restore test.

### Optional demonstration (safe)

For the capstone defense, demonstrate backup and restore with a **separate disposable database filled with synthetic data**, for example a local SQLite file or a throwaway MySQL container created from migrations and seeders. Never use production data or credentials for the demonstration [PO].
