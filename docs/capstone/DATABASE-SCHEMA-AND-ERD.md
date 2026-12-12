# Database Schema and ERD

[Back to index](README.md)

## How this schema was obtained

All 101 migrations in `database/migrations` were run against a **disposable SQLite file** outside the repository, with no `.env`, array cache and session, and the sync queue. The resulting catalogue (columns, foreign keys, unique indexes) is the basis for this document [RV].

The run produced **56 tables**. Column types shown are the portable Laravel types. Exact MySQL or MariaDB types, such as `decimal(12,2)`, `varchar(20)` and `bigint unsigned`, come from the migration source. Applying the migrations on MySQL or MariaDB has to be checked separately (see [section 5](#5-mysql--mariadb-verification-checklist-isolated-environment-only)) [PP].

External subsystem databases (LOG1/LOG2, Clinical 1, Finance) are **separate systems**. Fleet never queries them; it stores only references such as `delivery_id`, `asn_number`, `external_id` and `provider_reference`.

**Clinical 2** is uncommitted work preserved in the original workspace. It is **not** part of this branch and adds no tables here.

## 1. High-level ERD

```mermaid
erDiagram
    USERS ||--o| DRIVERS : "may be"
    USERS ||--o{ RESERVATIONS : requests
    VEHICLES ||--o{ RESERVATIONS : "assigned to"
    DRIVERS ||--o{ RESERVATIONS : "assigned to"
    HOSPITAL_FACILITIES ||--o{ RESERVATIONS : "pickup / destination"
    RESERVATIONS ||--o| ROUTE_PLANS : "planned by"
    ROUTE_PLANS ||--o{ ROUTE_STOPS : has
    RESERVATIONS ||--o{ DISPATCH : "fulfilled by"
    DISPATCH ||--o{ TRIP_LOGS : records
    DISPATCH ||--o{ DISPATCH_REASSIGNMENTS : "may change"
    VEHICLES ||--o{ FUEL_LOGS : refuels
    VEHICLES ||--o{ CHARGING_LOGS : charges
    VEHICLES ||--o{ MAINTENANCES : serviced
    VEHICLES ||--o{ VEHICLE_MAINTENANCE_PLANS : "planned by"
    FUEL_LOGS ||--o| FINANCE_EXPENSES : "submitted as"
    RESERVATIONS ||--o| CLINICAL1_RESERVATION_LINKS : "linked from"
    RESERVATIONS ||--o| LOG1_DELIVERY_RESERVATIONS : "linked from"
    RESERVATIONS ||--o| SUPPLIER_PICKUP_RESERVATIONS : "linked from"
    USERS ||--o{ FLEET_NOTIFICATIONS : receives
    USERS ||--o{ AUDIT_LOGS : "acts in"
```

## 2. Detailed technical ERD by domain

### 2.1 People, vehicles and qualifications

```mermaid
erDiagram
    users {
        bigint id PK
        string email UK
        string employee_id UK
        string password "bcrypt hash"
        string role
        string status
        datetime last_login_at
    }
    drivers {
        bigint id PK
        string driver_number UK
        string license_number UK
        date license_expiry
        string license_class
        string clutch_authorization
        bigint user_id FK,UK "users, set null"
        bigint assigned_vehicle_id FK "vehicles, set null"
        bigint archived_by FK "users, set null"
    }
    driver_license_codes {
        bigint id PK
        bigint driver_id FK "cascade"
        string code "UK with driver_id"
    }
    driver_vehicle_qualifications {
        bigint id PK
        bigint driver_id FK
        string vehicle_type "UK with driver_id"
    }
    vehicles {
        bigint id PK
        string plate_number UK
        string vehicle_type
        string powertrain_type
        string fuel_type
        decimal current_odometer
        string odometer_status
        string vehicle_condition
        date registration_expiry
        string registration_record_status
        bigint registration_reviewed_by FK "users, set null"
        bigint archived_by FK "users, set null"
    }
    vehicle_capabilities {
        bigint id PK
        string slug UK
    }
    vehicle_capability_vehicle {
        bigint vehicle_id FK "cascade"
        bigint vehicle_capability_id FK "cascade"
    }
    users ||--o| drivers : "user_id"
    drivers ||--o{ driver_license_codes : ""
    drivers ||--o{ driver_vehicle_qualifications : ""
    vehicles ||--o{ drivers : "assigned_vehicle_id"
    vehicles ||--o{ vehicle_capability_vehicle : ""
    vehicle_capabilities ||--o{ vehicle_capability_vehicle : ""
```

### 2.2 Reservations, routing and dispatch

```mermaid
erDiagram
    reservations {
        bigint id PK
        string reservation_number UK
        string request_type
        string priority
        string status
        date schedule_date
        time schedule_time
        bigint requested_by FK "users, set null"
        bigint vehicle_id FK "set null"
        bigint driver_id FK "set null"
        bigint pickup_hospital_id FK "set null"
        bigint destination_hospital_id FK "set null"
    }
    reservation_required_capabilities {
        bigint reservation_id FK "cascade"
        bigint vehicle_capability_id FK "cascade"
    }
    route_plans {
        bigint id PK
        string route_number UK
        bigint reservation_id FK,UK "cascade"
        string status
        decimal estimated_distance
        int estimated_time
        int estimate_revision
    }
    route_stops {
        bigint id PK
        bigint route_plan_id FK "cascade"
        int stop_order "UK with route_plan_id"
    }
    route_estimate_provenances {
        bigint id PK
        bigint reservation_id FK "restrict"
        bigint route_plan_id FK "restrict"
        string calculation_uuid UK
        bigint accepted_by_user_id FK "set null"
    }
    internal_route_estimate_attestations {
        bigint id PK
        bigint route_estimate_provenance_id FK,UK "restrict"
        bigint route_plan_id FK "restrict"
        bigint attested_by_user_id FK "set null"
    }
    dispatch {
        bigint id PK
        string dispatch_number UK
        bigint reservation_id FK "cascade"
        string trip_status
        datetime accepted_at
        datetime started_at
        datetime arrived_at
        datetime completed_at
    }
    dispatch_reassignments {
        bigint id PK
        bigint dispatch_id FK "cascade"
        bigint requested_by FK "users, restrict"
        bigint reviewed_by FK "set null"
        bigint new_vehicle_id FK "set null"
        bigint new_driver_id FK "set null"
    }
    trip_logs {
        bigint id PK
        bigint dispatch_id FK "cascade"
        decimal start_odometer
        decimal end_odometer
        decimal distance
        bigint submitted_by FK "set null"
    }
    pre_trip_checklists {
        bigint id PK
        bigint dispatch_id FK,UK "cascade"
        bigint vehicle_id FK "cascade"
    }
    post_trip_checklists {
        bigint id PK
        bigint dispatch_id FK,UK "cascade"
        bigint vehicle_id FK "cascade"
    }
    vehicle_locations {
        bigint id PK
        bigint vehicle_id FK "cascade"
        bigint dispatch_id FK "set null"
    }
    reservations ||--o{ reservation_required_capabilities : ""
    reservations ||--o| route_plans : ""
    route_plans ||--o{ route_stops : ""
    route_plans ||--o{ route_estimate_provenances : ""
    route_estimate_provenances ||--o| internal_route_estimate_attestations : ""
    reservations ||--o{ dispatch : ""
    dispatch ||--o{ dispatch_reassignments : ""
    dispatch ||--o{ trip_logs : ""
    dispatch ||--o| pre_trip_checklists : ""
    dispatch ||--o| post_trip_checklists : ""
    dispatch ||--o{ vehicle_locations : ""
```

### 2.3 Fuel, energy and maintenance

```mermaid
erDiagram
    vehicles ||--o{ fuel_logs : ""
    vehicles ||--o{ charging_logs : ""
    vehicles ||--o{ maintenances : ""
    vehicles ||--o{ vehicle_maintenance_plans : ""
    vehicle_maintenance_plans ||--o{ maintenances : "vehicle_maintenance_plan_id"
    maintenances ||--o| vehicle_maintenance_plans : "last_completed_maintenance_id"
    fuel_logs {
        bigint id PK
        string fuel_number UK
        bigint vehicle_id FK "cascade"
        bigint driver_id FK "cascade"
        decimal fuel_amount "liters"
        string fill_type "full, partial, NULL legacy"
        decimal cost_per_liter "PHP"
        decimal cost "PHP, server computed"
        decimal odometer "km"
        date date
    }
    charging_logs {
        bigint id PK
        bigint vehicle_id FK "cascade"
        bigint driver_id FK "set null"
        decimal energy_added_kwh
        decimal charging_cost
    }
    maintenances {
        bigint id PK
        string maintenance_number UK
        bigint vehicle_id FK "cascade"
        bigint vehicle_maintenance_plan_id FK "set null"
        string status
        date maintenance_date
        date completion_date
        date next_schedule
    }
    vehicle_maintenance_plans {
        bigint id PK
        bigint vehicle_id FK "cascade"
        string plan_type
        string status
        int time_interval_value
        string time_interval_unit
        int mileage_interval_km
        bigint last_completed_maintenance_id FK "set null"
    }
```

### 2.4 Finance expense (append-only history)

```mermaid
erDiagram
    fuel_logs ||--o| finance_expenses : "source_fuel_log_id UK"
    finance_expenses ||--o{ finance_expense_evidence_versions : "version UK"
    finance_expenses ||--o{ finance_expense_events : "provider_sequence UK"
    finance_expenses ||--o{ finance_expense_operations : "revision+kind UK"
    finance_expenses ||--o{ finance_expense_requests : ""
    finance_expense_evidence_versions ||--o{ finance_expense_receipt_objects : "encrypted chunks"
    finance_expenses ||--o{ finance_expense_receipt_claims : ""
```

Every Finance foreign key uses `restrict`, so a parent row cannot be deleted while history references it [RV]. Append-only behaviour is described in [DATABASE-SECURITY-AND-BACKUP.md](DATABASE-SECURITY-AND-BACKUP.md#a6-finance-immutability).

### 2.5 Integration link tables

```mermaid
erDiagram
    reservations ||--o| clinical1_reservation_links : "reservation_id UK, restrict"
    clinical1_dispatch_receipts ||--o| clinical1_reservation_links : "receipt_id, restrict"
    clinical1_dispatch_receipts ||--o{ clinical1_status_outbox : "receipt_id+status UK"
    reservations ||--o| log1_delivery_reservations : "reservation_id UK, restrict"
    reservations ||--o| supplier_pickup_reservations : "reservation_id UK, restrict"
```

## 3. Table catalogue (56 tables)

| Domain | Tables |
|---|---|
| Identity and access | `users`, `authentication_codes`, `password_reset_tokens`, `sessions` |
| Fleet assets | `vehicles`, `vehicle_capabilities`, `vehicle_capability_vehicle`, `vehicle_locations`, `vehicle_maintenance_plans` |
| Drivers | `drivers`, `driver_license_codes`, `driver_vehicle_qualifications`, `traffic_violations` |
| Operations | `reservations`, `reservation_number_sequences`, `reservation_required_capabilities`, `hospital_facilities`, `transport_requests`, `route_plans`, `route_stops`, `route_estimate_provenances`, `internal_route_estimate_attestations`, `dispatch`, `dispatch_reassignments`, `trip_logs`, `pre_trip_checklists`, `post_trip_checklists`, `sanitation_logs`, `private_trip_proofs` |
| Energy and maintenance | `fuel_logs`, `charging_logs`, `maintenances` |
| Cost | `cost_budgets`, `cost_budget_histories` |
| Finance integration | `finance_expenses`, `finance_expense_evidence_versions`, `finance_expense_events`, `finance_expense_operations`, `finance_expense_requests`, `finance_expense_receipt_objects`, `finance_expense_receipt_claims`, `finance_expense_sync_checkpoints` |
| Clinical 1 integration | `clinical1_dispatch_receipts`, `clinical1_reservation_links`, `clinical1_status_outbox` |
| LOG1 / LOG2 integration | `log1_delivery_reservations`, `supplier_pickup_reservations` |
| Platform | `audit_logs`, `fleet_notifications`, `fleet_settings`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `migrations` |

Note: `App\Models\Shipment` maps to a `shipments` table that **no Fleet migration creates**. It is read only by the legacy "Medical Supply Delivery with numeric shipment" path in `ReservationController`, and the test for that path creates the table itself. This is recorded as risk R-21 in [RELEASE-READINESS-RISKS.md](RELEASE-READINESS-RISKS.md) [RV].

## 4. Migration inventory: `ad3f634` (original main baseline) → `b0b60c8`

`git diff --name-status ad3f634 b0b60c8 -- database/` lists exactly five added migrations, and no migration was modified or deleted [RV].

| # | File | Phase / commit | Table | Added | FKs and indexes | Nullability and existing rows | Rollback (`down`) | Data loss on rollback |
|---|---|---|---|---|---|---|---|---|
| 1 | `2026_12_11_043704_add_maintenance_intake_fields_to_vehicles_table.php` | Phase 3 / `91113d3` | `vehicles` | `acquisition_odometer` decimal(12,2), `maintenance_history_status` string(20), `last_verified_service_date` date, `last_verified_service_odometer` decimal(12,2), `known_maintenance_issues` text | none | All nullable and nothing is backfilled; existing vehicles read as "not recorded" | Drops the 5 columns | **Yes**: any intake data entered is lost |
| 2 | `2026_12_11_043705_create_vehicle_maintenance_plans_table.php` | Phase 3 / `91113d3` | new `vehicle_maintenance_plans` | 19 columns (see data dictionary) | `vehicle_id` → vehicles (cascade); `last_completed_maintenance_id` → maintenances (null on delete); `created_by` and `updated_by` → users (null on delete); index (`vehicle_id`, `status`) | New table; no plan is created for existing vehicles | `dropIfExists` | **Yes**: all plans are lost. Roll back #3 first (the migrator does this automatically, newest first). |
| 3 | `2026_12_11_043706_add_vehicle_maintenance_plan_id_to_maintenances_table.php` | Phase 3 / `91113d3` | `maintenances` | `vehicle_maintenance_plan_id` | FK → vehicle_maintenance_plans (null on delete) | Nullable; existing work orders keep NULL and behave as before | `dropConstrainedForeignId` | **Yes**: the plan-to-work-order link is lost |
| 4 | `2026_12_11_051020_add_registration_records_to_vehicles_table.php` | Phase 4 / `41eca8e` | `vehicles` | `conduction_sticker_number`, `mv_file_number`, `engine_number`, `chassis_number` (string 50); `registration_record_status` (20); `registration_date` date; `certificate_of_registration_number`, `official_receipt_number` (50); `registration_reviewed_at` timestamp; `registration_reviewed_by`; `insurance_policy_number` (100); `ownership_transfer_status` (20); `ownership_transfer_completed_at` date | FK `registration_reviewed_by` → users (null on delete). **No unique index**: identifier uniqueness is enforced by application validation, because legacy values were never captured. | All nullable and nothing is backfilled; legacy vehicles read as "Not Recorded" | Drops the FK and then 13 columns | **Yes**: all registration records entered are lost |
| 5 | `2026_12_11_054010_add_odometer_provenance_and_fill_type.php` | Phase 5 / `cec077c` | `vehicles`, `fuel_logs` | `vehicles.odometer_status` (20), `odometer_source` (30), `odometer_recorded_at` timestamp; `fuel_logs.fill_type` (10) | none | All nullable. `current_odometer` stays NOT NULL. A NULL status on an existing vehicle means "stored before provenance existed"; a NULL `fill_type` means the fill state is unknown. | Drops `fill_type`, then the 3 vehicle columns | **Yes**: provenance and fill state are lost |

Ordering dependencies: #2 depends on `vehicles`, `maintenances` and `users`; #3 depends on #2. The timestamps sort them correctly [RV].

**Phases with no schema change:** 0B (`776c734`, `4d4e8ee`), 1A (`fb615b8`), 1B (`1be96c8`), 2A (`5717590`), 2A.1 (`907390d`, `f446835`), 6 Part A (`8af8aea`) and 6 Part B (`b0b60c8`) [RV].

All five migrations are **additive**: they add nullable columns and a new table, and they do not rename, change or drop existing columns. Existing records therefore stay valid without backfilling [RV]. They were applied successfully in the disposable SQLite run, and the full test suite uses them [TV].

Rolling back in production is **not recommended** once staff have entered data. Restore from a backup taken before the migration instead (see the restore runbook) [PO].

## 5. MySQL / MariaDB verification checklist (isolated environment only)

Run this only against a **disposable** MySQL or MariaDB instance whose major version matches production. The production version is [PP]. **Never run it against production.**

1. Start a disposable database. The repository's `docker-compose.mysql-concurrency.yml` (`mysql:8.4`, tmpfs, `127.0.0.1` only) is one option. Use MariaDB instead if production is MariaDB.
2. Restore a sanitized copy of the production schema at its current migration batch, **or** run `migrate` from empty and check the result.
3. Run `php artisan migrate --pretend` and review the SQL for the five migrations above.
4. Run `php artisan migrate --force` against the disposable database and record the time each migration takes. `ALTER TABLE vehicles` adds 17 columns across migrations #1, #4 and #5; on large tables it may rebuild the table and take metadata locks.
5. Confirm the column types: `decimal(12,2)`, the `varchar` lengths, `timestamp NULL`, and `bigint unsigned` FKs with the right `ON DELETE` actions (`SHOW CREATE TABLE`).
6. Confirm the existing rows are unchanged (row counts, checksums of the pre-existing columns).
7. Run `php artisan migrate:rollback --step=5` on the disposable database, which rolls back the five newest migrations. Confirm `dropConstrainedForeignId` works on MySQL or MariaDB, then migrate forward again.
8. Run the MySQL concurrency test group (`tests/MySqlConcurrency/*` with `phpunit.mysql-concurrency.xml`) against the disposable database.
9. Record the results. SQLite results do **not** satisfy this checklist.
