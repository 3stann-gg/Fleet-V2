# Production Verification Checklist (owner-executed)

[Back to index](README.md)

These commands are for the **system owner** to run inside the production Fleet container, through whatever console HostForge provides. **None of them were run in Phase 7.**

## Rules

- **Never paste secrets** into chat, tickets or documents. Record only the outputs listed in the "record" column.
- **Never run** `php artisan config:show` without a key filter, `env`, `printenv`, `cat .env`, `php artisan db:show` (it prints the host, port and username), or anything that prints `DB_URL`, passwords, `APP_KEY` or API keys.
- The "Opens DB?" column says which commands open a database connection. All the commands in section 1 are **read-only**.
- Commands in section 3 change state and are **NOT AUTHORIZED** without a separate, explicit approval.

## 1. Read-only checks

| # | Check | Command | Opens DB? | Record |
|---|---|---|---|---|
| 1 | Running release | Read the serving image digest or revision in the HostForge console. The image contains no `.git` (excluded by `.dockerignore`), so `git` cannot be used inside the container. | no | Image digest, build date |
| 2 | PHP version | `php -v` | no | Version line |
| 3 | PHP extensions | `php -m` | no | Whether `pdo_mysql`, `pdo_sqlite`, `intl`, `mbstring`, `bcmath`, `gd` and `zip` are present |
| 4 | Laravel version | `php artisan --version` | no | Version |
| 5 | Environment, debug, timezone, drivers | `php artisan about --only=environment,drivers` | no | `Environment` must be `production` and `Debug Mode` must be OFF. Also record the timezone and the database, cache, session and queue **driver names** only. |
| 6 | Timezone and clock | `php artisan tinker --execute 'echo config("app.timezone")." ".now()->toIso8601String();'` | no | Must be `Asia/Manila` and the correct time |
| 7 | Database engine and version | `php artisan tinker --execute 'echo DB::connection()->getDriverName()." ".DB::connection()->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION);'` | **yes**, read-only | Driver name and server version (for example `mysql 8.x` or a MariaDB version) |
| 8 | Connectivity and migration ledger | `php artisan migrate:status --no-interaction` | **yes**, read-only | Count of Ran and Pending; the last batch number; whether the five capstone migrations are present |
| 9 | Database TLS in use (MySQL/MariaDB) | `php artisan tinker --execute 'echo json_encode(DB::select("SHOW SESSION STATUS LIKE \"Ssl_cipher\""));'` | **yes**, read-only | An empty `Value` means the connection is not encrypted |
| 10 | Scheduler definitions | `php artisan schedule:list` | no | `fleet:maintenance-reminders` daily at 06:00 Asia/Manila; `log2:supplier-pickups:poll` |
| 11 | Scheduler process running | `supervisorctl status laravel-scheduler` (socket `/run/fleet-supervisor.sock`) | no | `RUNNING` and its uptime |
| 12 | Feature flags (booleans only) | `php artisan tinker --execute 'echo json_encode(["recommendations"=>config("services.dispatch_recommendations"),"provenance"=>config("services.route_estimates"),"log1"=>config("services.log1.enabled"),"log1_booking"=>config("services.log1.delivery_booking_enabled"),"log2"=>config("services.log2.supplier_pickups.enabled"),"log2_polling"=>config("services.log2.supplier_pickups.polling_enabled"),"finance"=>config("services.finance.enabled"),"finance_budget"=>config("services.finance.budget_read_enabled"),"finance_expense"=>config("services.finance.expense_write_enabled"),"clinical1"=>config("clinical1.enabled")]);'` | no | true or false values only. This prints **no** keys or URLs. |
| 13 | Cache store shared | Answered by #5 (cache driver). If several containers run, all must use the same database or Redis cache. | no | Driver name and number of containers |
| 14 | Persistent storage | `df -h /var/www/html/storage` and `mount \| grep /var/www/html/storage` | no | Whether `storage/` is a mounted volume or the container overlay |
| 15 | Health | `curl -fsS -o /dev/null -w '%{http_code}' https://<fleet-host>/up` (from outside) | no | `200` |

Notes:

- Check #12 uses `config("clinical1.enabled")`. If that key name differs in the deployed release, read the boolean keys from `config/clinical1.php` instead. Never print the whole array: it contains keys.
- `config("services.dispatch_recommendations")` and `config("services.route_estimates")` contain booleans only [RV].

## 2. Questions the owner must answer (with evidence)

1. Which database engine and version run in production, and is it managed by HostForge or self-run? (#7)
2. Is the database reachable only from the Fleet container (private network)? Is TLS used? (#9)
3. Is encryption at rest enabled for the database storage? This is answered from the HostForge or provider settings.
4. Is `storage/` on a persistent volume? (#14)
5. Does HostForge back up the database? How often, for how long, where, and has a restore ever been tested?
6. Does HostForge auto-deploy on Git push?
7. Is the scheduler process running? (#11)

## 3. State-changing commands: NOT AUTHORIZED

These are listed so that they are recognized and **not run** during verification.

| Command | Why it is not authorized |
|---|---|
| `php artisan migrate --force` | Changes the schema. Only as part of an approved release (see the deployment runbook). |
| `php artisan migrate:rollback` / `migrate:fresh` / `db:wipe` | Destroys data |
| `php artisan fleet:maintenance-reminders` | Creates real notifications for real users |
| `php artisan log2:supplier-pickups:poll`, `php artisan clinical1:deliver-status` | Make live external integration calls |
| `php artisan schedule:run` | Runs every due task, including the two above |
| `php artisan config:cache` / `optimize` / `cache:clear` | Changes runtime state; release task only |
| Any database dump or restore | Needs an approved backup or restore procedure |

## 4. Scheduler and notification verification plan

### What the repository defines [RV]

| Item | Definition |
|---|---|
| Command | `fleet:maintenance-reminders` (`App\Console\Commands\SendMaintenanceReminders`) |
| Schedule | `dailyAt(config('fleet_health.maintenance.reminder_time'))`. The default is `06:00`, overridable with `FLEET_MAINTENANCE_REMINDER_TIME`, in `config('app.timezone')` (Asia/Manila). |
| Overlap protection | `->withoutOverlapping()`, `->onOneServer()`, and the command implements `Isolatable`. All three use the cache lock store, which is the `database` driver by default (`cache_locks`). |
| Process | supervisord `[program:laravel-scheduler]` runs `php artisan schedule:work` as `www-data` |
| Maintenance recipients | Active users (not `inactive`, not retired Finance accounts) whose role can view the Maintenance module: `fleet_manager`, `dispatcher`, `maintenance`, `it_admin` |
| Registration and insurance recipients | Active users who can manage vehicle records and view the Vehicles module (`VehicleComplianceNotificationService::canReceive`) |
| What is created | In-app `fleet_notifications` rows only. **No email or SMS is sent.** |
| Deduplication | Event keys such as `maintenance_due` and `maintenance_plan_due`, plus the unique indexes (`user_id`, `event_key`) and (`user_id`, `active_event_key`). Repeated runs update the same notification instead of creating a duplicate. |
| Reminder thresholds | Registration and insurance: 60, 30 and 7 days, and expired (`config/fleet_health.php`) |

Automated tests cover the command, its deduplication and its recipients on SQLite [TV]. **That the production scheduler is running is not proven** [PP].

### Verification steps (owner)

1. #10 shows `fleet:maintenance-reminders` with its next due time at 06:00 Asia/Manila.
2. #11 shows `laravel-scheduler` as `RUNNING`.
3. #5 shows a cache driver that is shared by every container (database by default).
4. After the next 06:00 run, an authorized maintenance user sees the expected reminders, and running again the next day does not duplicate them. Check this in the application UI. **Do not** trigger the command by hand.
5. If several containers exist, confirm that only one run happened (`onOneServer`): there is one set of notifications per user and event.
6. Record the result. Until then, treat the scheduler as "configured, not yet proven operational".
