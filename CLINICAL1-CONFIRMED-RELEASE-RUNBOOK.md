# Clinic 1 final provider contract release on HostForge

Deploy manually after approval. Record the serving revision, image digest, runtime configuration revision, and rollback control. Confirm that the candidate includes the approved code already serving on HostForge. Keep the existing application key, database, storage, secrets, trusted proxies, and approved Finance, Logistics, and Clinical 2 settings. Preserve any existing Finance receipt storage, encryption keys, and scanner configuration.

## Deploy with receipt-only settings

```dotenv
CLINICAL1_INTEGRATION_ENABLED=true
CLINICAL1_INBOUND_ENABLED=true
CLINICAL1_PREVIEW_ENABLED=true
CLINICAL1_RESERVATION_CREATION_ENABLED=false
CLINICAL1_STATUS_OUTBOX_ENABLED=false
CLINICAL1_STATUS_WEBHOOK_ENABLED=false
CLINICAL1_TRANSPORT_MILESTONES_ENABLED=false
CLINICAL1_CANCELLATION_ENABLED=false
CLINICAL1_LIFECYCLE_DELIVERY_APPROVED=false
CLINICAL1_BOARDING_DELIVERY_APPROVED=false
```

Do not start a Clinic 1 outbox runner. Preserve the existing keyring, webhook credentials, and other integration settings in HostForge. Leave existing mappings as configured and keep new mappings empty until verified and approved.

## Backup, migrate, and verify

1. Confirm the production database identity and engine with the DBA. Take a consistent encrypted managed backup or point-in-time restore checkpoint. Record its identity, retention, and restore evidence. Verify restore on an isolated target. If the DBA requires a logical backup, use the [existing backup commands](CLINICAL1-PRODUCTION-RUNBOOK.md#backup-before-schema-changes).
2. Build the approved SHA with the tracked Dockerfile in the existing HostForge build and record the immutable image digest. Check the serving revision and migration ledger independently. An image containing PR #37 does not prove its migration ran. This candidate includes approved Finance Expense changes through PR #41. If their migrations are pending, use the approved Finance procedure before promoting this image. [Finance release procedure](FINANCE-EXPENSE-RELEASE-RUNBOOK.md#migration-backups-and-rollback)
3. In one authorized release task using the pinned image and the verified production database, run the commands below. Apply pending Clinic 1 entries in order and keep the previous image serving if HostForge supports it.

```sh
set -eu
php artisan config:clear --no-interaction
php artisan migrate:status --no-interaction
# If any of these receipt or operational foundation migrations are still pending, run the pending commands in order.
php artisan migrate --path=database/migrations/2026_12_05_051538_create_clinical1_dispatch_receipts_table.php --force --no-interaction
php artisan migrate --path=database/migrations/2026_12_05_053526_create_clinical1_reservation_links_table.php --force --no-interaction
php artisan migrate --path=database/migrations/2026_12_05_144407_create_clinical1_status_outbox_table.php --force --no-interaction
# Before PR #37 migration only.
php artisan migrate --path=database/migrations/2026_12_05_153737_add_clinical1_lifecycle_to_dispatch_receipts_table.php --force --no-interaction
# Both production baselines.
php artisan migrate --path=database/migrations/2026_12_06_222020_add_clinical1_confirmed_departures_and_delivery_to_receipts.php --force --no-interaction
php artisan migrate:status --no-interaction
php artisan config:cache --no-interaction
php artisan route:cache --no-interaction
php artisan route:list --path=clinical1 --no-interaction
```

4. Verify all five entries are marked as run and check the columns and existing row counts with the DBA. If the ledger disagrees with the schema, pause for operator review. Promote the pinned image manually. Refresh both Laravel caches on each serving replica if the one-off task had a separate filesystem.
5. Verify HTTPS, the health check, and forwarding of `Authorization`, `Idempotency-Key`, and `X-Request-ID` without logging header values. Using an approved synthetic request, verify a 201 receipt, a 200 identical retry with the same UUID, and visibility in the authorized preview. Verify zero reservations, assignments, dispatches, trips, or outbox events for that receipt. Confirm cancellation returns `409 CANCELLATION_DISABLED`. Smoke-test existing Fleet and approved integrations using their established procedures. [Ingress checks](CLINICAL1-PRODUCTION-RUNBOOK.md#approval-and-ingress-checks)

PR #37 adds seven nullable lifecycle columns and a driver-alert flag defaulting to false. The final migration adds nullable `pickup_departed_at`, `destination_departed_at`, and `safe_delivered_at`. Both preserve existing receipts, links, and outbox events. No historical milestone or status is inferred. Review any previously active trip that lacks explicit evidence before resuming operations.

## Roll back or disable

For a flags-off rollout with no new payload or lifecycle data, manually restore the recorded previous image and its receipt-only configuration, refresh both caches, and retain the columns. Never use the migration down step as an application rollback.

If the rollback image predates PR #37 and any provider used `location_refs`, coordinate a legacy-payload switch before downgrading. The older receiver rejects that extension. If lifecycle operations have run, stop new operational intake and outbound processing, keep receipt intake and preview available on the current image, and reconcile all active trips and pending safe stops first. The prior image cannot enforce recorded boarding or cancellation guards. Prefer a forward fix after activation. Turning off milestone creation leaves the existing driver safe-stop action available for a cancellation already pending. If provider cancellation is disabled, reconcile the resulting acknowledgement with Clinic 1 manually.

## Export candidate facility records

Run this from a DBA-approved operator machine with the MySQL client, the verified database endpoint and CA, and an existing account limited to reading facility records. Set the variables from the approved connection details and choose an existing restricted export directory outside the repository. The client prompts for the password. Each output line is one JSON row. The export includes inactive and incomplete rows for review. Keep the raw export inside Fleet.

```sh
set -eu
umask 077
: "${FLEET_DB_HOST:?Set the verified database hostname}"
: "${FLEET_DB_NAME:?Set the approved Fleet database name}"
: "${FLEET_DB_CA:?Set the approved database CA file}"
: "${FLEET_CATALOG_READONLY_USER:?Set the facility export account}"
: "${FLEET_CATALOG_EXPORT_DIR:?Set the restricted export directory}"
output=$(mktemp "$FLEET_CATALOG_EXPORT_DIR/clinic1-location-candidates.XXXXXX.ndjson")
if mysql --host="$FLEET_DB_HOST" --port="${FLEET_DB_PORT:-3306}" \
    --user="$FLEET_CATALOG_READONLY_USER" --password \
    --ssl-mode=VERIFY_IDENTITY --ssl-ca="$FLEET_DB_CA" --database="$FLEET_DB_NAME" \
    --batch --raw --skip-column-names --default-character-set=utf8mb4 >"$output" <<'SQL'
START TRANSACTION READ ONLY;
SELECT JSON_OBJECT(
    'location_reference', NULL,
    'facility_id', id,
    'facility_name', name,
    'exact_pickup_or_receiving_point', NULL,
    'address', address,
    'city', city,
    'province', province,
    'latitude', latitude,
    'longitude', longitude,
    'classification', NULL,
    'verification_status', 'UNVERIFIED',
    'fleet_facility_active', status
)
FROM hospital_facilities
ORDER BY id;
COMMIT;
SQL
then
    printf 'Candidate catalog saved to %s\n' "$output"
else
    rm -f -- "$output"
    exit 1
fi
```

## Verify location and vehicle records before activation

Physically verify the exact pickup and receiving points. Confirm the address, coordinates, site identity, zone, and each allowed direction. Treat vehicles 1, 2, and 3 as unverified for patient transport. Inspect usable passenger seats with the required equipment installed and exclude the driver's seat. Obtain explicit approval for patient transport and verify stretcher restraints and loading, approved oxygen equipment and mounting, and wheelchair access and securement as applicable. Record verified capabilities both in Fleet and in the vehicle allowlist. [Candidate catalog and exact configuration formats](CLINICAL1-LOCATION-CATALOG.md)

Do not enable operational flags until hospital operations and privacy approval, verified location and vehicle records, provider changes, the notification and safe-stop process, exact lifecycle definitions, and outbound approval are complete. [Provider integration contract](CLINICAL1-PROVIDER-CONTRACT.md)
