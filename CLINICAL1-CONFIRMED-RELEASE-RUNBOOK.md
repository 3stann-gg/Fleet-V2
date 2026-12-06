# Clinic 1 confirmed rules release on HostForge

Deploy manually after approval. Keep the existing application key, database, storage, secrets, trusted proxies, and Finance and Logistics configuration. Pin the approved image and record the currently serving image digest.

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

Do not start an outbox runner. Keep the new external-location mapping empty until review. Preserve the existing keyring, webhook credentials, and other integration settings in HostForge.

## Backup, migrate, and verify

1. Confirm the production database identity and engine with the DBA. Take a consistent encrypted managed backup or point-in-time restore checkpoint. Record its identity, retention, and restore evidence. Verify restore on an isolated target. If the DBA requires a logical backup, use the [existing backup commands](CLINICAL1-PRODUCTION-RUNBOOK.md#backup-before-schema-changes).
2. Check the serving revision and the migration ledger independently. An image containing PR #37 does not prove its migration ran. Build and pin the approved final release in HostForge. Run the commands in a one-off task using that image and the confirmed production database. Apply only the outstanding Clinic 1 ledger entries, in this order. Keep the previous image serving while the additive changes run if the platform supports it.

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

3. Verify all five entries are marked as run and verify the columns and existing row counts with the DBA. If unrelated prerequisites are pending or the ledger disagrees with the schema, pause for operator review. Promote the pinned image manually. Rebuild both Laravel caches in the serving runtime if the one-off task had a separate filesystem.
4. Verify HTTPS and the health check, authorized receipt preview, unchanged receipt acknowledgement and retry behavior through an approved synthetic test, and ordinary Fleet, Finance, and Logistics workflows. Confirm provider cancellation still returns 409 and operational actions stay disabled.

PR #37 adds seven nullable lifecycle columns and a driver-alert flag defaulting to false. The final migration adds nullable `pickup_departed_at`, `destination_departed_at`, and `safe_delivered_at`. Both preserve existing receipts, links, and outbox events. No historical milestone or status is inferred. Review any previously active trip that lacks explicit evidence before resuming operations.

## Roll back or disable

For a flags-off rollout with no new payload or lifecycle data, manually restore the recorded previous image and its receipt-only configuration, refresh both caches, and retain the columns. Never use the migration down step as an application rollback.

If the rollback image predates PR #37 and any provider used `location_refs`, coordinate a legacy-payload switch before downgrading. The older receiver rejects that extension. If lifecycle operations have run, stop new operational intake and outbound processing, keep receipt intake and preview available on the current image, and reconcile all active trips and pending safe stops first. The prior image cannot enforce recorded boarding or cancellation guards. Prefer a forward fix after activation. Turning off milestone creation leaves the existing driver safe-stop action available for a cancellation already pending. If provider cancellation is disabled, reconcile the resulting acknowledgement with Clinic 1 manually.

## Verify location and vehicle records before activation

The structures below are schematic. Substitute only the IDs and counts approved by the operator. Values for `facility_id` and `passenger_seats` are positive JSON integers. Vehicle IDs are JSON object keys.

```dotenv
CLINICAL1_EXTERNAL_LOCATIONS='{"<clinic-point>":{"facility_id":<integer>,"zone":"ER","site_ref":"<clinic-site>"},"<external-point>":{"facility_id":<integer>,"zone":"OUTSIDE","site_ref":"<external-site>"}}'
CLINICAL1_VERIFIED_ROUTES='{"<clinic-point>><external-point>":true}'
CLINICAL1_VERIFIED_VEHICLES='{"<vehicle-id>":{"passenger_seats":<integer>,"capabilities":["patient_transport","stretcher_equipped","oxygen_equipment_available","wheelchair_accessible"]}}'
```

Approve each physical location and direction separately. A route key is the complete origin reference, one `>` delimiter, and the complete destination reference. Separate records must correspond to genuinely distinct physical sites. Verify the address, coordinates, and pickup or handoff point. Use an active existing hospital record where appropriate. Register a verified off-site point before giving the provider its reference. For vehicle IDs 1, 2, and 3, the earlier inventory showed capacity 4, operational readiness, and no recorded capabilities. Treat each as unverified. Inspect usable passenger seats with the required equipment installed and exclude the driver?s seat. Obtain explicit approval for the vehicle?s patient transport use, verify stretcher restraints and loading, approved oxygen equipment and mounting, and wheelchair access and securement as applicable. Record only observed and approved capabilities in the Fleet vehicle record and the same ID in the verified vehicle JSON. Keep that vehicle out of the allowlist until inspection and approval are complete. [Read-only mapping lookups and Fleet capability workflow](CLINICAL1-OPERATIONAL-RELEASE-RUNBOOK.md#prepare-approved-operational-mappings)

Do not enable operational flags until hospital operations and privacy approval, verified location and vehicle records, provider changes, the notification and safe-stop process, exact lifecycle definitions, and outbound approval are complete. [Provider integration contract](CLINICAL1-PROVIDER-CONTRACT.md)
