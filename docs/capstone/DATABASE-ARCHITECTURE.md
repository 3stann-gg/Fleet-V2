# Database Architecture

[Back to index](README.md). The evidence labels are explained in the index.

## 1. Where Fleet-V2 data lives

```mermaid
flowchart LR
    GH[(GitHub repository<br/>source code only)] -->|image build| IMG[Docker image<br/>php:8.3-apache]
    IMG --> RT[HostForge runtime container<br/>Apache + schedule:work + ClamAV]
    RT -->|PDO| DB[(Fleet relational database<br/>engine and host PENDING)]
    RT --> FS[(Container filesystem<br/>storage/app/*)]
    RT -.HTTPS API only.-> EXT[External subsystems<br/>LOG1/LOG2, Clinical 1, Finance<br/>own databases, never queried directly]
    DB -.backup target PENDING.-> BK[(Backup storage<br/>PENDING)]
```

| Layer | What the repository shows | Label |
|---|---|---|
| Source code | Git repository. `.dockerignore` excludes `.env*`, `*.sqlite`, `*.sql`, keys and `.git`, so the image carries no database file and no environment secrets. | [RV] |
| Runtime | `Dockerfile` builds from `php:8.3-apache`. It installs `pdo_mysql`, intl, mbstring, bcmath, gd and zip, runs `composer install --no-dev` and `npm ci && npm run build`. supervisord starts `apache`, `laravel-scheduler` (`php artisan schedule:work`), `finance-freshclam` and `finance-clamd`. | [RV] |
| Hosting provider | HostForge appears as integration hostnames (`*.hostforgeplatforms.com`), and the existing Clinical 1 and Finance runbooks describe manual HostForge releases. That the Fleet container runs on HostForge comes from those runbooks; it is not repository-provable. | [RV] for the references, [PP] for the runtime |
| Database service | `config/database.php` defaults to `DB_CONNECTION=sqlite`, and so does `.env.example`. The production image installs only `pdo_mysql` explicitly. The existing Finance runbook gives MariaDB backup guidance. **The production engine, version, host, and whether it is managed are not recorded in the repository.** | [PP] |
| Database file | The **image** carries no database file: `.dockerignore` excludes `*.sqlite`, `*.db` and `*.sql` [RV]. The default SQLite path is `database/database.sqlite`, which is **inside the application directory**. It is used whenever `DB_CONNECTION=sqlite` (the default), and during local development a SQLite file may exist there [RV]. Whether production sets another connection, or a SQLite path on persistent storage, is **not verified** [PP]. If production ran on the default SQLite path, the database would live in the container's application directory and could be lost on redeploy. | [RV]; production [PP] |
| Persistent uploads | See section 4. The existing Finance runbook states that the receipt directory "currently resolves to the container overlay", which is not durable across container replacement. | [RV] for the statement, [PP] for the current state |
| External subsystem databases | LOG1/LOG2 (HIMS supply), Clinical 1 (patient access) and Finance own their databases. Fleet only exchanges HTTPS API messages with them and never connects to their databases. | [RV] |
| Backup storage | No backup job, script, cron entry or storage target exists in the repository. | [PP] |

**Do not infer a data-centre location** from domain names. The repository does not say where HostForge runs the database or the container.

## 2. Database configuration inventory (names only)

Values are never recorded in these documents.

| Variable | Used by | Repository default |
|---|---|---|
| `DB_CONNECTION` | `config/database.php` default connection | `sqlite` |
| `DB_URL` | all connections | none |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | mysql, mariadb, pgsql, sqlsrv | Laravel defaults; secrets must come from the HostForge environment |
| `DB_SOCKET`, `DB_CHARSET`, `DB_COLLATION` | mysql, mariadb | `utf8mb4` / `utf8mb4_unicode_ci` |
| `MYSQL_ATTR_SSL_CA` | mysql, mariadb PDO TLS CA option | unset (no TLS CA configured by default) |
| `DB_SSLMODE` | pgsql only | `prefer` |
| `DB_FOREIGN_KEYS` | sqlite | `true` |
| `MYSQL_CONCURRENCY_*` | `mysql_concurrency` test-only connection (`.env.mysql-concurrency.example`, `docker-compose.mysql-concurrency.yml` with `mysql:8.4` on tmpfs) | test only |
| `SESSION_DRIVER`, `SESSION_LIFETIME`, `SESSION_ENCRYPT`, `SESSION_SECURE_COOKIE` | `config/session.php` | `database`, `120`, `false`, unset |
| `CACHE_STORE` | `config/cache.php` | `database` |
| `QUEUE_CONNECTION` | `config/queue.php` | `database` |
| `FILESYSTEM_DISK` | `config/filesystems.php` | `local` |
| `PRIVATE_TRIP_PROOF_STORAGE` | trip proof storage driver | `local` |
| `UPLOADED_PHOTO_STORAGE` | driver, profile and ordinary trip-log photo storage (`database` or `public`) | `database` |
| `FINANCE_EXPENSE_RECEIPT_STORAGE_DRIVER`, `FINANCE_EXPENSE_RECEIPT_KEYS`, `FINANCE_EXPENSE_RECEIPT_KEY_VERSION` | Finance receipt storage and encryption keys | `local`, `{}`, empty |
| `APP_KEY` | Laravel encryption (sessions when encrypted, encrypted casts, signed URLs) | none |
| `APP_TIMEZONE` | `config/app.php` | `Asia/Manila` |

Strict mode is enabled for the mysql and mariadb connections, which is the Laravel default (`'strict' => true`) [RV]. Whether production actually uses those connections is [PP].

## 3. Cache, session, queue and scheduler

| Concern | Repository configuration | Consequence | Label |
|---|---|---|---|
| Sessions | `database` driver, table `sessions`, lifetime 120 minutes, `http_only` true, `same_site=lax`, `secure` from `SESSION_SECURE_COOKIE`. `FleetSessionSecurity` also logs users out after 300 s idle. | Sessions live in the Fleet database, so a restore also restores sessions; invalidate them after a restore. | [RV] |
| Cache | `database` driver (`cache`, `cache_locks`) | `withoutOverlapping()` and `onOneServer()` locks for scheduled commands use `cache_locks`. All containers must share one cache store, or `onOneServer` provides no protection. | [RV]; shared store [PP] |
| Queue | `database` driver (`jobs`, `job_batches`, `failed_jobs`) | No class in `app/` implements `ShouldQueue`, and supervisord runs no queue worker. The queue tables exist but are not used by application code. | [RV] |
| Scheduler | `routes/console.php`: `fleet:maintenance-reminders` daily at `FLEET_MAINTENANCE_REMINDER_TIME` (default `06:00`) in the app timezone, with `withoutOverlapping()` and `onOneServer()`. The command implements `Isolatable`. Also `log2:supplier-pickups:poll` every 1–2 minutes when due, with `onOneServer()`, gated by LOG2 flags. supervisord runs `php artisan schedule:work`. | Whether the scheduler process is actually running in production is not proven. | [RV]; runtime [PP] |

## 4. File storage

| Data | Disk or storage | Location | Visibility | Label |
|---|---|---|---|---|
| Driver photos, profile photos, ordinary (non-LOG1/LOG2) trip proofs | The `private_trip_proofs` database table (base64, `db:` paths) by default, or the `public` disk when `UPLOADED_PHOTO_STORAGE=public` (`UploadedPhotoStorage`) | The database, or `storage/app/public` | Private; served by `drivers.photo`, `profile.photo` (owner only) and `trip-logs.proof` after authorization | [RV] |
| LOG1/LOG2 trip proofs (logbook, arrival, delivery photos) | `local` disk by default, or the `private_trip_proofs` database table (base64) when `PRIVATE_TRIP_PROOF_STORAGE` selects database storage (`PrivateTripProofStorage`, `db:` paths) | `storage/app/private`, or the database | Private; served by authorized controllers | [RV] |
| Finance fuel receipts | `finance_receipts` disk (`storage/app/finance-receipts`, mode 0700), or the `finance_expense_receipt_objects` database table when `FINANCE_EXPENSE_RECEIPT_STORAGE_DRIVER` selects database storage (`DatabaseFinanceExpenseReceiptStorage`) | Container filesystem or database | Private; database chunks are encrypted with application-level AES-256-GCM using the versioned key map `FINANCE_EXPENSE_RECEIPT_KEYS` | [RV] |
| Generated CSV reports | Streamed response (`SecureReportCsvExportService`) | Not stored on the server | Download only | [RV] |
| Generated PDF reports | Built in the user's browser with jsPDF | Not stored on the server | Download only | [RV] |

Any file on the container filesystem is lost when the container is replaced, unless HostForge mounts a persistent volume at `storage/`. Whether such a volume exists is [PP].

## 5. Data flows

### 5.1 Reservation → route plan → dispatch → trip

```mermaid
sequenceDiagram
    participant U as Requester / Dispatcher
    participant R as ReservationController
    participant E as ReservationAssignmentEligibilityService
    participant RP as RoutePlanController (TomTom)
    participant D as DispatchController + DispatchAssignmentService
    participant T as TripLog / checklists
    U->>R: create reservation (reservations, reservation_required_capabilities)
    R->>R: ReservationNumberAllocator (reservation_number_sequences, row lock)
    U->>R: approve with vehicle + driver
    R->>E: license, DL code, transmission, capability, conflict checks (422 on failure)
    U->>RP: optimize route (route_plans, route_stops, route_estimate_provenances*)
    U->>D: dispatch (requires route plan "Ready For Dispatch")
    D->>E: revalidate driver eligibility at dispatch time (Phase 1B)
    D->>D: DB::transaction + lockForUpdate (dispatch, vehicles, drivers)
    U->>T: pre-trip checklist, trip log, post-trip checklist (trip_logs, *_trip_checklists, vehicle_locations)
```

\* `route_estimate_provenances` and `internal_route_estimate_attestations` are written only when their flags are enabled.

| Aspect | Detail | Label |
|---|---|---|
| Tables | `reservations`, `reservation_number_sequences`, `reservation_required_capabilities`, `route_plans`, `route_stops`, `route_estimate_provenances`, `internal_route_estimate_attestations`, `dispatch`, `dispatch_reassignments`, `trip_logs`, `pre_trip_checklists`, `post_trip_checklists`, `vehicle_locations`, `vehicles`, `drivers`, `audit_logs` | [RV] |
| Authorization | `fleet.module:reservations` / `dispatch` route middleware; `ReservationPolicy`, `DispatchPolicy` and `RoutePlanPolicy` via `authorize()` | [RV] [TV] |
| Write points | `ReservationController`, `RoutePlanController`, `DispatchController`, `TripLogController`, `PreTripChecklistController`, `PostTripChecklistController` | [RV] |
| Transactions | `DispatchController` has 9 `DB::transaction` blocks and 20 `lockForUpdate` calls; `ReservationController` has 5 and 2; `DispatchAssignmentService` has 4 locks | [RV] |
| External boundaries | TomTom routing (server-side, key `TOMTOM_API_KEY`); LOG1/LOG2/Clinical 1 status APIs read the same tables | [RV] |

### 5.2 Maintenance

| Aspect | Detail | Label |
|---|---|---|
| Tables | `maintenances`, `vehicle_maintenance_plans`, `vehicles` (intake fields), `fleet_notifications`, `audit_logs` | [RV] |
| Services | `MaintenanceController`, `VehicleMaintenancePlanningService`, `MaintenancePlanDueCalculator`, `PreventiveMaintenanceRecurrenceCalculator`, `MaintenanceScheduleResolver`, `MaintenancePlanNotificationService`, `fleet:maintenance-reminders` | [RV] |
| Authorization | `fleet.module:maintenance`, `MaintenancePolicy`, `VehicleMaintenancePlanPolicy` | [RV] [TV] |
| Transactions | `MaintenanceController` has 4 transactions and 6 locks; `VehicleMaintenancePlanningService` has 4 and 8 | [RV] |

### 5.3 Vehicle registration and compliance

| Aspect | Detail | Label |
|---|---|---|
| Tables | `vehicles` (registration and insurance columns), `fleet_notifications`, `audit_logs` | [RV] |
| Services | `VehicleController`, `VehicleRegistrationService` (validation, masking, audit), `VehicleComplianceNotificationService` | [RV] |
| Authorization | Identifiers are hidden from default serialization (`Vehicle::$hidden`) and shown masked to users without vehicle update permission. Reminders go only to users who can manage vehicle records. | [RV] [TV] |
| External boundary | None. Records are internal Fleet data, **not LTO-verified**. | [RV] |

### 5.4 Fuel and energy

| Aspect | Detail | Label |
|---|---|---|
| Tables | `fuel_logs`, `charging_logs`, `vehicles` (odometer provenance, fuel, battery), `cost_budgets`, `finance_expense_*` | [RV] |
| Services | `FuelLogController`, `ChargingLogController`, `VehicleOdometerService`, `FuelEfficiencyService`, `FuelPeriodComparisonService`, `FuelPriceAnalyticsService`, `FuelCostProjectionService`, `FuelBudgetImpactService`, `EnergyAnalyticsService` | [RV] |
| Transactions | `FuelLogController` has 2 transactions and 3 locks (vehicle row and fuel log row) | [RV] |
| External boundaries | Finance budget read (`GET /api/v1/integrations/fleet/budgets`) and Finance expense submission; both are disabled by default | [RV] |
| Deletion | Fuel transactions cannot be deleted (`FuelLogPolicy::delete`) | [RV] [TV] |

### 5.5 Dashboard and reports

| Aspect | Detail | Label |
|---|---|---|
| Reads | `DashboardController` and `DashboardAnalyticsService` (`GET /dashboard/analytics`, `throttle:60,1`, `no-store, private`). They run a fixed set of 42 aggregate queries, scoped by role through `canViewModule` and `cost_analysis.view`. | [RV] [TV] |
| Reports | `ReportController` (`/reports/data`, behind `fleet.module:reports`), `SecureReportExportController` (password confirmation, rate limit, audit) and `SecureReportCsvExportService` (server-streamed CSV; formula neutralisation in the controller) | [RV] [TV] |
| Writes | Reports write only `audit_logs` entries | [RV] |
