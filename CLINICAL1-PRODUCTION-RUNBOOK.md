# Clinic 1 production release runbook

Use this runbook only after the Fleet release owner approves the flags-off production rollout. The target is the existing Fleet service at `https://fleet.djnrmhs.com` and its approved production database. The commands belong to that service’s release shell or one-off migration task. This branch keeps the existing Dockerfile, Apache configuration, scheduler, and hosting settings.

## Approval and ingress checks

1. Identify the live Fleet service, the running revision or image digest, its rollback control, and the exact database name, engine, and version from the hosting and database control planes. Confirm the running build has no separately approved Finance, Logistics, or Clinical 2 changes missing from this candidate. Hold the rollout if the current revision cannot be reconciled.
2. Record the current image digest, runtime configuration revision, and backup reference in the approved change record. Keep the production application key, storage, database, and all existing integration settings. Add the four Clinic 1 flags set to `false` through the approved secret configuration process.
3. Verify the real ingress forwards `Authorization`, `Idempotency-Key`, and `X-Request-ID` to Apache without redirecting the canonical path. At TLS termination, replace `X-Forwarded-Proto` with exactly `https`, identify the immediate peer Apache sees, and allowlist its exact IP or narrow CIDR in `CLINICAL1_INBOUND_TRUSTED_PROXIES`. Keep Apache accessible only from trusted ingress. With direct HTTPS, leave that list empty. Keep header values and request bodies out of shared logs.

The public TLS handshake was verified without an HTTP request. The tracked `.htaccess` preserves `Authorization` when it reaches Apache, and Laravel validates `Idempotency-Key`. `X-Request-ID` is a transport header and is not persisted by the receipt controller. Confirm header presence at both sides of the hosting proxy through approved ingress configuration or a redacted operator probe. `/up` and a disabled receiver’s `404` do not prove header forwarding.

## Backup before schema changes

Prefer the platform’s encrypted, consistent backup or point-in-time restore checkpoint. Record its UTC time, identity, database target, retention, and restore evidence. Verify restore to an isolated, access-controlled target before approval. Coordinate with the DBA so no concurrent schema changes occur during the backup or this migration.

For a DBA-approved logical backup on MySQL with InnoDB, use the production backup account and an approved encrypted destination. `$FLEET_DB_HOST`, `$FLEET_BACKUP_USER`, `$FLEET_DB_CA`, `$FLEET_DB_NAME`, and `$APPROVED_ENCRYPTED_BACKUP_DIR` come from the DBA. The client prompts for the password. Use the hosted platform’s supported equivalent when the engine or backup policy differs.

```sh
set -eu
umask 077
backup_file="$APPROVED_ENCRYPTED_BACKUP_DIR/fleet-pre-clinical1-$(date -u +%Y%m%dT%H%M%SZ).sql"
mysqldump --host="$FLEET_DB_HOST" --user="$FLEET_BACKUP_USER" --password \
  --ssl-mode=VERIFY_IDENTITY --ssl-ca="$FLEET_DB_CA" \
  --single-transaction --quick --no-tablespaces --set-gtid-purged=OFF \
  --routines --events --triggers --result-file="$backup_file" "$FLEET_DB_NAME"
test -s "$backup_file"
sha256sum "$backup_file" > "$backup_file.sha256"
```

Confirm the dump completed, verify the checksum, and keep the dump and checksum in the restricted backup system. The logical dump does not replace the managed PITR checkpoint. Do not transfer production backups to the developer workstation. [MySQL backup options](https://dev.mysql.com/doc/refman/8.4/en/mysqldump.html)

## Build and apply the two migrations

Use the existing hosting build for the approved checkout. If the operator builds the image directly, the equivalent command with the tracked Dockerfile is below. The image must complete its Composer and Vite steps on the production builder. Record the immutable registry or platform digest after the approved build is published. The inspection command below reports the local image ID.

```sh
set -eu
release_sha=$(git rev-parse HEAD)
docker build --pull --tag "fleet:clinical1-${release_sha}" .
docker image inspect --format='{{.Id}}' "fleet:clinical1-${release_sha}"
```

Once the backup and target database are verified, run the following once in the **new release task** with the existing production runtime configuration. Keep the previous image serving while the additive migrations run, where the platform allows. Each command must succeed before continuing. If a migration fails, inspect the migration ledger and database schema before retrying.

```sh
set -eu
php artisan config:clear --no-interaction
php artisan migrate:status --no-interaction
php artisan migrate --path=database/migrations/2026_12_05_051538_create_clinical1_dispatch_receipts_table.php --force --no-interaction
php artisan migrate --path=database/migrations/2026_12_05_053526_create_clinical1_reservation_links_table.php --force --no-interaction
php artisan migrate:status --no-interaction
php artisan config:cache --no-interaction
php artisan route:cache --no-interaction
php artisan route:list --path=clinical1 --no-interaction
```

The first migration creates `clinical1_dispatch_receipts` with unique external UUID, idempotency digest, and request-reference digest. The second creates `clinical1_reservation_links` with restrictive foreign keys and a one-to-one link. These migrations leave the existing reservation tables and records in place.

Promote the approved image through the existing hosting release control and confirm the runtime uses the approved environment. If the migration ran in a throwaway task, run `php artisan config:cache --no-interaction` and `php artisan route:cache --no-interaction` in the actual new runtime or its existing startup cache step. Reload using the platform’s normal rollout control. Keep cache files access-controlled and verify only sanitized settings.

```dotenv
CLINICAL1_INTEGRATION_ENABLED=false
CLINICAL1_INBOUND_ENABLED=false
CLINICAL1_PREVIEW_ENABLED=false
CLINICAL1_STATUS_WEBHOOK_ENABLED=false
```

## Verify before any receipt activation

- Verify `/up`, ordinary Fleet reservation and approved integration health, and both migration rows on the approved database. With flags off, the Clinic 1 receiver returns `404` and the preview is hidden for authorized staff. Keep the provider’s routing and outbox mode unchanged.
- After separate approval, enable only master, inbound, and preview. Preserve `CLINICAL1_STATUS_WEBHOOK_ENABLED=false`. Check the canonical HTTPS path with the approved synthetic workflow. Expect `201 REQUESTED`, `200` with the same external UUID on identical replay, and `409` for cancellation. Verify one receipt and no new reservations, assignments, dispatches, trips, or reservation links. Use the existing [Clinic 1 smoke procedure](CLINICAL1-STAGING-RUNBOOK.md#synthetic-receipt-smoke-test) only after production test approval.
- Keep webhook delivery disabled until durable delivery, lifecycle ownership, and operational authorization are complete.

## Roll back application code

1. Set all four Clinic 1 flags to `false` in the production runtime and coordinate holding Clinic 1 outbox sends. Refresh the runtime config and reload it through the existing release control. If the candidate is unhealthy, apply the flags to the previous release during rollback.
2. Redeploy the recorded previous image digest or revision with its approved configuration. Rebuild that release’s caches, verify `/up`, and confirm ordinary reservation, Finance, and Logistics behavior. Verify preservation of any approved Clinical 2 behavior on the deployed baseline.
3. Retain both additive tables and their data. Application rollback does not run `migrate:rollback`. Dropping the inbox would destroy receipt and idempotency history. Database restore requires a distinct DBA recovery decision and authorization.
