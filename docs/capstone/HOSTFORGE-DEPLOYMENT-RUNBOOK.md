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

    **Work-path hygiene (Phase 8B.3, R-39):**
    - Prefer a private, per-container **tmpfs** for `FLEET_SECURE_PDF_WORK_PATH`, so a plaintext source never reaches persistent storage. Keep it readable only by the web user. The application creates folders `0700` and files `0600`.
    - The work path must be a real directory, not a symlink. The cleanup command refuses a linked work path.
    - The scheduler runs `fleet:secure-pdf:prune-orphans` hourly at minute 17 on **every** container. Work folders are per container, so it deliberately does not use `onOneServer`. It removes only request folders left by a worker that was killed during an export, and only after `secure_exports.protected_pdf.orphan_after_minutes` (default 60; never below the safe minimum: three qpdf timeouts plus 5 minutes, and at least 10 minutes).
    - A non-zero exit means an unsafe work path or a deletion failure, and is logged with counts only. Check it after the first scheduled run with `php artisan fleet:secure-pdf:prune-orphans --dry-run`.
13. **Announce a maintenance window.** The `ALTER TABLE vehicles` statements may lock the table briefly on MySQL/MariaDB.
14. **Dependencies (Phase 8B.3, R-37 and R-31).**
    - **Composer:** the approved Set A (production) and Set B (development) lockfile updates are applied in separate commits. `composer.json` constraints are unchanged. `composer audit` reports 0 advisories with and without `--no-dev` on the date of verification. That reflects only known advisories; it is not a claim that the packages are secure. Re-run `composer audit --locked` on the release candidate.
    - **Browser CDN files:** jsPDF 4.2.1, jspdf-autotable 5.0.9, SheetJS xlsx 0.20.3 (from `cdn.sheetjs.com`), Bootstrap 5.3.7, Leaflet 1.9.4 and Phosphor icons 2.1.2 are pinned to exact versions with `sha384` SRI and `crossorigin="anonymous"`. `tests/Feature/CdnAssetIntegrityTest.php` fails if a tag loses its pin or hash. The Breeze guest layout's `fonts.bunny.net` stylesheet has no SRI because its CSS varies by browser.
    - **npm:** `package-lock.json` is unchanged, and `npm audit` reports 0.
    - Do not run a blanket `composer update` or `npm audit fix --force`.
15. **Local image verification is not production evidence.** Phase 8B.2 built the tracked Dockerfile and ran it offline on a local machine (R-36). Record the digest of the image that HostForge builds, not the local one.
16. **Maintenance catalog permission (R-42).**
    - The release adds one permission, `settings.maintenance_catalog.update`, held only by Fleet Manager. No role holds `settings.update`.
    - Permissions are read from `config/fleet_rbac.php`. There is no permission table, seeder or data migration, so existing users, roles and settings are not touched.
    - The only synchronization step is rebuilding the configuration cache on **every** serving container (Stage 2, step 3). A container that keeps an old `config:cache` keeps the old permission set and refuses the new endpoint with 403.
    - Do not run `db:seed` or any other seeder in production for this change.
17. **Release candidate (Phase 8C).** Deploy only the reviewed merge of `feat/capstone-corrections` into `main` (branch `release/capstone-corrections-rc`, once approved and committed). Clinical 2 and the Central Admin account integration are **not part of this release**; keep their flags unset or false.
    - **Migrations:** 101 in total, of which 5 are new relative to `main`. All five are additive: new nullable columns and one new table, with no drops, renames or data rewrites. Run `php artisan migrate:status` first and expect exactly those 5 pending. The LOG1 trigger prerequisite (step 11) still applies to a database that has not yet run the LOG1 identity migration.
    - **Settings record (R-50):** no migration or data change. Before release, record which `fleet_settings` id is the latest. After release, the narrow settings saves keep updating that record. Only an installation with no settings record creates one, at id 1.
    - **Settings data check (R-49), read-only:** run `SELECT JSON_KEYS(settings) FROM fleet_settings ORDER BY id DESC LIMIT 1;` and confirm that only operational sections appear (general, regional, vehicles, reservations, dispatch, drivers, maintenance, fuel, routes, costAnalysis, notifications, dataManagement). Any other key must be reviewed before release, because every signed-in user can read this document.
    - **Image contents (R-51):** build from a clean checkout. `.dockerignore` keeps environment files, keys, SQL and dump files, `database/audits`, evidence, secrets folders and browser profiles out of the build context. Still, do not build from a workspace that contains production data.
    - **Configuration cache:** as for R-42, rebuild `config:cache` on **every** serving container. Do not run any seeder.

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
8. **Maintenance catalog (R-42).** Before Maintenance can create work orders, a Fleet Manager must have at least one active technician or workshop. Signed in as Fleet Manager, open Settings, then Maintenance, and check the service types and technicians or workshops. Existing entries stay as they were: the release never adds, renames or removes one. On an installation with no technician or workshop, add the real ones the hospital uses. Never add a placeholder. Then confirm that the Maintenance add form lists them. Each change is recorded in the audit log under Settings.

## Rollback

1. Redeploy the **recorded previous image digest** with its configuration.
2. **Do not run `migrate:rollback`** in production. The five migrations are additive and nullable, so code that does not know them should ignore the new columns and table. **Confirm this for the actual previous release** before relying on it, because production may run an older revision than `ad3f634` [PP]. Rolling back would delete registration, intake, plan and odometer-provenance data that staff have entered.
3. **Odometer provenance after rollback.** A release from before Phase 5 updates `current_odometer` without its provenance columns. Before re-deploying this release, review vehicles whose odometer changed during the rollback window (see R-33).
4. If data corruption occurred, follow the restore runbook in [DATABASE-SECURITY-AND-BACKUP.md](DATABASE-SECURITY-AND-BACKUP.md#part-c-restore-and-disaster-recovery-runbook). Never restore over production without verifying first.
