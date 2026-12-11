# HostForge Deployment Runbook (capstone corrections release)

[Back to index](README.md)

**Status:** This is a prepared procedure. **Nothing in it was executed in Phase 7.** It does not authorize a deployment. Every step that changes state needs explicit approval from the release owner.

## What the repository says about deployment

| Fact | Evidence | Label |
|---|---|---|
| The image is built from the tracked `Dockerfile` (`php:8.3-apache-trixie` with `qpdf` for protected PDFs, Composer without dev dependencies, `npm ci && npm run build`) | `Dockerfile` | [RV] |
| The container starts supervisord with Apache, `schedule:work` and ClamAV | `docker/supervisord.conf` | [RV] |
| **The entrypoint does not run migrations.** Migrations are a separate, deliberate step. | `docker/fleet-entrypoint.sh` | [RV] |
| **No deployment workflow exists in the repository.** `.github/workflows/ci.yml` only runs tests on pull requests to `main`. | `.github/workflows` | [RV] |
| Earlier runbooks describe **manual** HostForge releases: build the approved commit, record the image digest, run migrations as an authorized one-off task, keep the previous digest for rollback. The existing runbooks name `https://fleet.djnrmhs.com` as the Fleet service. | `CLINICAL1-PRODUCTION-RUNBOOK.md`, `CLINICAL1-CONFIRMED-RELEASE-RUNBOOK.md` | [RV] (documentation) |
| Whether HostForge auto-deploys on a Git push or webhook is **not known**. Do not assume it does or does not. | — | [PP] |

If auto-deploy turns out to be enabled for the branch HostForge tracks, merging to that branch **is** the deployment. In that case, every pre-deployment step below must be finished before the merge.

## Stage 1: Pre-deployment

1. **Reconcile branches.** `feat/capstone-corrections` is local, not pushed, and is based on `ad3f634`. The original workspace holds uncommitted Clinical 2 work. The owner decides how both reach `main`. Phase 7 does not decide this.
2. **Approve the candidate commit.** Record the exact SHA.
3. **Green CI on the candidate:** full Pest suite, JS tests, `npm run build`, and Pint.
4. **MySQL/MariaDB verification.** Complete the isolated checklist in [DATABASE-SCHEMA-AND-ERD.md](DATABASE-SCHEMA-AND-ERD.md#5-mysql--mariadb-verification-checklist-isolated-environment-only).
5. **Browser verification** of the corrected screens (dashboard analytics, maintenance plans, registration, fuel projection, dispatch recommendation when enabled) in a staging environment with synthetic data.
6. **Confirm production facts** with the owner, using [PRODUCTION-VERIFICATION-CHECKLIST.md](PRODUCTION-VERIFICATION-CHECKLIST.md): engine and version, persistent storage, scheduler running, cache store.
7. **Record the rollback point:** the current image digest or revision, the runtime configuration revision, and `migrate:status`.
8. **Take a fresh backup** of the database and uploaded files, and record its checksum and location (see [DATABASE-SECURITY-AND-BACKUP.md](DATABASE-SECURITY-AND-BACKUP.md#part-b-backup-strategy)).
9. **Confirm the flag plan.** These flags stay **off** by default unless separately approved:
   - `FLEET_DISPATCH_RECOMMENDATIONS_ENABLED`
   - `FLEET_DISPATCH_RECOMMENDATION_TRAFFIC_ENABLED`
   - `FLEET_ROUTE_PLANNED_*`
   - `FLEET_ROUTE_PROVENANCE_RECORDING_ENABLED`
   - every `LOG1_*`, `LOG2_*`, `CLINICAL1_*`, `FINANCE_*` and `FINANCE_EXPENSE_*` flag

   **Keep existing production values unchanged.**
10. **Optional new setting:** `FLEET_MAINTENANCE_REMINDER_TIME`. It defaults to `06:00` (Asia/Manila) when unset.
11. **LOG1 trigger prerequisite.** The LOG1 identity migration creates two `BEFORE` triggers. If the production server has binary logging on, creating them needs `SUPER` or `log_bin_trust_function_creators`. The database administrator chooses the method before the release. Do not grant `SUPER` or change the global variable without DBA approval (see R-32).
12. **Protected PDF prerequisite.** Password-protected report PDFs need the `qpdf` binary (installed by the Dockerfile). Without it they fail closed: users get "could not be created" and no file. Optional settings: `FLEET_QPDF_BINARY` (default `qpdf`) and `FLEET_SECURE_PDF_WORK_PATH` (default `storage/framework/secure-pdf`, must be writable by the web user). Composer now installs `dompdf/dompdf`.
13. **Announce a maintenance window.** The `ALTER TABLE vehicles` statements may lock the table briefly on MySQL/MariaDB.
14. **Dependency decision.** The approved lockfile has open Composer advisories (R-37). The owner decides on the proposed minimal upgrade set, which was tested only as a dry run, before the release. Do not run a blanket `composer update` or `npm audit fix --force`.
15. **Local image verification is not production evidence.** Phase 8B.2 built the tracked Dockerfile and ran it offline on a local machine (R-36). Record the digest of the image that HostForge builds, not the local one.

## Stage 2: Deployment (manual, owner-executed)

1. Build the approved SHA with the tracked Dockerfile in the existing HostForge build, and record the **immutable image digest**.
2. In **one authorized release task** using that image and the verified production database:

   ```sh
   php artisan migrate:status --no-interaction
   php artisan migrate --force --no-interaction   # applies the five additive migrations listed in DATABASE-SCHEMA-AND-ERD.md section 4
   php artisan migrate:status --no-interaction
   ```

   All five pending entries must show as run. If the ledger disagrees with the schema, **stop** and review with the database administrator.
3. Rebuild the framework caches for the new release. Run them in **every container that serves traffic** (for example at container start), not only in a one-off release task: a cache written inside a separate task container never reaches the serving containers. The entrypoint does not build these caches (Phase 8B.2, R-44). Whether HostForge runs them is [PP].

   ```sh
   php artisan config:cache && php artisan route:cache && php artisan view:cache
   ```

4. Promote the new image or revision so that it serves traffic.
5. Restart the container processes so that supervisord's `laravel-scheduler` loads the new code. `schedule:work` keeps running old code until it is restarted.

## Stage 3: Post-deployment

1. `GET /up` returns 200.
2. Run the read-only checks in [PRODUCTION-VERIFICATION-CHECKLIST.md](PRODUCTION-VERIFICATION-CHECKLIST.md): release, migration status, scheduler listing, flags.
3. Smoke-test with an authorized account: login, dashboard and analytics period switch, vehicle list, a maintenance plan view, fuel page, reports page. Do not create real operational records for testing unless the owner approves.
4. Confirm `fleet:maintenance-reminders` appears in `schedule:list` with its next run at 06:00 Asia/Manila. After the next scheduled run, check that in-app notifications appeared for the authorized roles. Do not trigger the command by hand in production unless approved.
5. Confirm `qpdf --version` inside the running container. If an authorized user exports a protected PDF, confirm it asks for the password when opened. A "Protected PDF encryption failed" log entry means qpdf is missing or failing.
6. Watch the application logs for errors during the first hours. A 500 response shows the user only an incident reference; search the log for that reference (`Unexpected request failure.`). The log never contains the exception message, SQL or bound values.
7. Confirm the integrations are unchanged: LOG1/LOG2 status endpoints, Clinical 1 flags and Finance flags are exactly as before.

## Rollback

1. Redeploy the **recorded previous image digest** with its configuration.
2. **Do not run `migrate:rollback`** in production. The five migrations are additive and nullable, so code that does not know them should ignore the new columns and table. **Confirm this for the actual previous release** before relying on it, because production may run an older revision than `ad3f634` [PP]. Rolling back would delete registration, intake, plan and odometer-provenance data that staff have entered.
3. **Odometer provenance after rollback.** A release from before Phase 5 updates `current_odometer` without its provenance columns. Before re-deploying this release, review vehicles whose odometer changed during the rollback window (see R-33).
4. If data corruption occurred, follow the restore runbook in [DATABASE-SECURITY-AND-BACKUP.md](DATABASE-SECURITY-AND-BACKUP.md#part-c-restore-and-disaster-recovery-runbook). Never restore over production without verifying first.
