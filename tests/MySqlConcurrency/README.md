# Disposable MySQL concurrency suite

This suite is separate from the normal SQLite configuration. It must never use the application's normal `.env`, MySQL credentials, or database.

## One-time local environment file

Copy `.env.mysql-concurrency.example` to `.env.mysql-concurrency`. The target file is ignored by Git. Generate a new UUIDv4 every time the disposable container is rebuilt and generate independent random application and root passwords. Never reuse application, development, or production credentials.

```powershell
Copy-Item .env.mysql-concurrency.example .env.mysql-concurrency
[guid]::NewGuid().ToString()
[Convert]::ToBase64String([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
```

Place the generated values in `MYSQL_CONCURRENCY_INSTANCE_ID`, `MYSQL_CONCURRENCY_PASSWORD`, and `MYSQL_CONCURRENCY_ROOT_PASSWORD`. Do not commit the resulting file.

## Safety model

The harness fails closed unless all of these conditions are verified:

- `APP_ENV` is exactly `testing` and the explicit opt-in is `1`.
- The connection is exactly `127.0.0.1:33087`, database `fleet_concurrency_test`, and account `fleet_concurrency@%`.
- `DB_URL` is empty and the dedicated connection has no URL fallback.
- The server matches `MYSQL_CONCURRENCY_ENGINE`: MySQL reports version 8; MariaDB reports 11.8 with `innodb_snapshot_isolation` ON. Both must report InnoDB, the expected server identity (`@@server_uuid` on MySQL, `@@server_uid` on MariaDB), and an independent connection ID. A MySQL run never accepts a MariaDB server, and the reverse.
- The read-only sentinel lives in the separate `fleet_concurrency_guard_test` schema and contains the externally generated instance UUID and current MySQL server UUID. The test account receives only `SELECT` on that sentinel table.
- No active, mandatory, automatically activated, global, cross-schema, administrative, proxy, or grant-option privileges exist.
- Every migrated base table uses InnoDB.
- One MySQL advisory lock covers preparation and smoke-test execution. Direct dedicated-suite execution is refused.

The Compose service binds only to localhost and stores MySQL data in container `tmpfs`. Rebuilding the container requires a new instance UUID because the previous sentinel identifies a different disposable instance.

## Guarded setup and smoke test

After Docker Desktop is running:

```powershell
docker compose --env-file .env.mysql-concurrency -f docker-compose.mysql-concurrency.yml config
docker compose --env-file .env.mysql-concurrency -f docker-compose.mysql-concurrency.yml up -d --wait
php tests/MySqlConcurrency/bin/run.php --prepare-and-smoke
```

The launcher holds the instance-bound advisory lock from before schema preparation until the four smoke tests finish. Preparation checks lock ownership before every destructive statement. The dedicated PHPUnit configuration cannot be invoked directly because its bootstrap requires proof that the launcher still owns that lock.

Preparation without smoke tests remains explicitly guarded:

```powershell
php tests/MySqlConcurrency/bin/prepare.php --rebuild-disposable-test-schema
```

Stop and destroy the disposable service when finished:

```powershell
docker compose --env-file .env.mysql-concurrency -f docker-compose.mysql-concurrency.yml down --volumes --remove-orphans
```

Generate a new instance UUID before the next container initialization.

## MariaDB mode (production engine)

Production runs MariaDB 11.8 through the Laravel `mysql` driver with `innodb_snapshot_isolation` ON. To run every mode against that engine instead of MySQL 8.4, set `MYSQL_CONCURRENCY_ENGINE=mariadb` in `.env.mysql-concurrency` and use the MariaDB Compose file. It has the same endpoint, account, sentinel and tmpfs storage. Run only one of the two services at a time, because both bind `127.0.0.1:33087`.

```powershell
docker compose --env-file .env.mysql-concurrency -f docker-compose.mariadb-concurrency.yml up -d --wait
php tests/MySqlConcurrency/bin/run.php --prepare-and-smoke
docker compose --env-file .env.mysql-concurrency -f docker-compose.mariadb-concurrency.yml down --volumes --remove-orphans
```

The engine changes only what the two servers really do differently:

- A `FOR UPDATE NOWAIT` conflict is error 3572 on MySQL and error 1205 on MariaDB. Route provenance row-lock evidence expects the configured engine's code.
- MariaDB drops the audit-failure CHECK constraint with `DROP CONSTRAINT`, not MySQL's `DROP CHECK`.
- Under snapshot isolation, a transaction that locks a row another transaction committed after its snapshot fails with error 1020. The application's bounded retry (`MySqlDeadlockRetryService`) reruns it. MariaDB runs therefore accept a repeated first lock (`vehicles>vehicles>maintenances`) and a repeated authority attempt for the same vehicle, within the three-attempt bound. Every attempt must still take its locks in the approved order, and the business outcome must be the same as on MySQL.

The disposable MySQL service runs with `--disable-log-bin`. With a binary log, MySQL refuses `CREATE TRIGGER` (error 1419) from the non-SUPER test account, which the LOG 1 identity migration needs.

## Worker cleanup and current scope

The process runner tracks only workers it starts. On Windows it creates a new process group and uses `taskkill /T /F` for a timed-out worker PID, then verifies the direct process stopped. On other platforms workers must remain single-level because descendant cleanup is not guaranteed without a platform-specific process supervisor.

`MySqlEnvironmentTest.php` contains the live environment smoke tests. `MaintenanceNotificationConcurrencyTest.php` contains the ten baseline business scenarios. Run either suite only through its explicit guarded mode.

## Business mode needs a throwaway encryption key

`--business-only` workers make real controller requests, which encrypt and sign data, so they need `APP_KEY`. The launcher refuses to start business mode unless `APP_KEY` is in the process environment as `base64:` followed by 32 random bytes. Without that check, the five worker-based tests failed with "No application encryption key has been specified".

Generate a new key for each run in the same shell session, and remove it afterwards:

```powershell
$env:APP_KEY = 'base64:' + [Convert]::ToBase64String([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
php tests/MySqlConcurrency/bin/run.php --business-only
Remove-Item Env:APP_KEY
```

Never copy a key from an application `.env` file or any shared environment. The harness never reads an `.env` file for this key and never prints it. The other modes do not need it: route provenance runs generate their own process-only key.

## Future occurrence index-transition tests

The occurrence suite models the future schema in which
`UNIQUE(user_id, event_key)` has been removed while
`UNIQUE(user_id, active_event_key)` remains authoritative. It is intentionally
separate from smoke and baseline business tests:

```powershell
php tests/MySqlConcurrency/bin/run.php --prepare-and-occurrence
```

This is a destructive command for the disposable `fleet_concurrency_test`
schema only. The guarded runner acquires the instance-specific advisory lock,
rebuilds the schema, verifies the exact baseline index contract and an empty
notification table, drops only the exact legacy index, and verifies the exact
active-only contract before starting the occurrence child process. The child
enables only `FLEET_NOTIFICATION_OCCURRENCES_ENABLED`; reconciliation, scheduled
recovery, and historical reconciliation remain disabled.

MySQL index DDL commits implicitly, so the runner does not claim transaction
rollback protection. Its `finally`-style coordinator always performs a full
guarded disposable-schema rebuild and verifies that the legacy baseline index
contract has been restored. A cleanup failure is reported alongside any test
failure and must be treated as a hard failure. If the process or machine is
interrupted before cleanup finishes, do not use `--smoke-only` or
`--business-only`; those modes reject an active-only schema. Recover with the
guarded baseline preparation command after confirming the endpoint, database,
sentinel, account, privileges, and advisory-lock safeguards:

```powershell
php tests/MySqlConcurrency/bin/run.php --prepare-only
```

The occurrence scenarios persist and inspect real notification history in the
disposable schema. Scenario 9 previously exposed a production source-authority
coordination defect. After the maintenance occurrence authority guard was
implemented, the guarded MySQL 8.4 test verified reconciliation completing
before stale creation, rejection as `source_rejected` / `schedule_changed`, and
zero unresolved obsolete notifications. Additional overlapping Maintenance
concurrency scenarios remain pending and must not be treated as verified by
this result. A nonzero suite result remains evidence of a production locking or
design gap, not permission to weaken or skip an assertion.

## Stage 4 route estimate provenance concurrency

The dedicated route suite must be separately authorized before execution:

```powershell
php tests/MySqlConcurrency/bin/run.php --prepare-and-route-provenance
```

This command destructively rebuilds only the guarded disposable schema. It
does not start Docker. The existing exact endpoint, account, instance sentinel,
privilege, InnoDB and parent advisory-lock checks remain mandatory. Both
notification unique indexes remain installed; this mode never performs the
occurrence index transition. Ordinary smoke/business runs do not discover this
suite. Test fixtures are synthetic and remain in the disposable schema for
inspection; a subsequent authorized guarded preparation rebuilds them.

The launcher supplies a fresh, process-only encryption key shared by its
workers. Environment feature gates remain OFF. Only dedicated test code may
temporarily enable the five Stage 4 capabilities after database, schema and
live parent-lock checks. No routing providers are called. Workers use real
controller requests, authorization and production transaction code; these are
controller concurrency tests, not browser authentication/CSRF coverage.

Independent PHP processes and control connections synchronize at the actual
route row-lock query. Ordered cases also use a third session's `FOR UPDATE
NOWAIT` probe: MySQL error 3572 must confirm an incompatible route lock before
the holder proceeds. This proves a held row lock, not independently observed
InnoDB waiter metadata. Simultaneous cases align both lock attempts without
assuming which process wins. All barriers and workers have bounded timeouts.

Prepared scenarios cover competing planned Saves, an explicitly ordered stale
loser, rollback after the audit INSERT, current-history supersession, both
manual/planned orders, archive/restore against existing verified history and
duplicate calculation UUIDs across different routes. Assertions inspect
committed route, stop, revision, provenance, reservation and audit state.
MySQL failures are captured without SQL bindings or record contents; only the
exact duplicate calculation index violation may be an expected unique
conflict. Deadlocks, lock timeouts, unrelated constraints, malformed responses
and worker failures fail the suite. No deadlock retry guarantee is claimed.

After interruption, preserve diagnostics and verify that all owned workers
have stopped before another separately authorized guarded run. Do not use a
normal application database for recovery. The runner releases its advisory
lock in `finally` and rechecks both baseline notification indexes. A passing
SQLite safety regression validates harness logic only; live MySQL outcomes
remain NOT VERIFIED until this dedicated mode actually executes successfully.
