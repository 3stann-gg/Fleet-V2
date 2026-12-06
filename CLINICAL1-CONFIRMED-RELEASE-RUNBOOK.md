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
```

Do not start an outbox runner. Keep the new external-location mapping empty until review. Preserve the existing keyring, webhook credentials, and other integration settings in HostForge.

## Backup, migrate, and verify

1. Confirm the production database identity and engine with the DBA. Take a consistent encrypted managed backup or point-in-time restore checkpoint. Record its identity, retention, and restore evidence. Verify restore on an isolated target. If the DBA requires a logical backup, use the [existing backup commands](CLINICAL1-PRODUCTION-RUNBOOK.md#backup-before-schema-changes).
2. Build and pin the approved release in HostForge. Run the following in the new image's one-off release task with the confirmed production database and the flags above. Keep the previous image serving while this additive migration runs, where supported.

```sh
set -eu
php artisan config:clear --no-interaction
php artisan migrate:status --no-interaction
php artisan migrate --path=database/migrations/2026_12_05_153737_add_clinical1_lifecycle_to_dispatch_receipts_table.php --force --no-interaction
php artisan migrate:status --no-interaction
php artisan config:cache --no-interaction
php artisan route:cache --no-interaction
php artisan route:list --path=clinical1 --no-interaction
```

3. Confirm the deployed receipt, link, and outbox migrations are already marked as run, then verify the new migration. Promote the pinned image manually. Rebuild both Laravel caches in the serving runtime if the release task had a separate filesystem.
4. Verify HTTPS and the health check, authorized receipt preview, unchanged receipt acknowledgement and retry behavior through an approved synthetic test, and ordinary Fleet, Finance, and Logistics workflows. Confirm provider cancellation still returns 409 and operational actions stay disabled.

The new migration adds seven nullable lifecycle columns and a driver-alert flag defaulting to false. Existing receipts, links, and outbox events remain in place.

## Roll back or disable

For a flags-off rollout with no new payload or lifecycle data, manually restore the recorded previous image and its receipt-only configuration, refresh both caches, and retain the columns. Never use the migration down step as an application rollback.

If any provider used `location_refs`, coordinate a legacy-payload switch before downgrading. The previous receiver rejects the extension. If lifecycle operations have run, stop new operational intake and outbound processing, keep receipt intake and preview available on the current image, and reconcile all active trips and pending safe stops first. The prior image cannot enforce recorded boarding or cancellation guards. Prefer a forward fix after activation. Turning off milestone creation leaves the existing driver safe-stop action available for a cancellation already pending. If provider cancellation is disabled, reconcile the resulting acknowledgement with Clinic 1 manually.

## Verify location and vehicle records before activation

The structures below are schematic. Substitute only the IDs and counts approved by the operator. Values for `facility_id` and `passenger_seats` are positive JSON integers. Vehicle IDs are JSON object keys.

```dotenv
CLINICAL1_EXTERNAL_LOCATIONS='{"<clinic-point>":{"facility_id":<integer>,"zone":"ER","site_ref":"<clinic-site>"},"<external-point>":{"facility_id":<integer>,"zone":"OUTSIDE","site_ref":"<external-site>"}}'
CLINICAL1_VERIFIED_ROUTES='{"<clinic-point>><external-point>":true}'
CLINICAL1_VERIFIED_VEHICLES='{"<vehicle-id>":{"passenger_seats":<integer>,"capabilities":["patient_transport","stretcher_equipped","oxygen_equipment_available","wheelchair_accessible"]}}'
```

Approve each physical location and direction separately. A route key is the complete origin reference, one `>` delimiter, and the complete destination reference. Separate records must correspond to genuinely distinct physical sites. Verify the address, coordinates, and pickup or handoff point. Use an active existing hospital record where appropriate. Register a verified off-site point before giving the provider its reference. The vehicle capability list is illustrative. Record only verified capabilities, confirm actual seating, and update the matching Fleet vehicle capability record as well. [Read-only mapping lookups and Fleet capability workflow](CLINICAL1-OPERATIONAL-RELEASE-RUNBOOK.md#prepare-approved-operational-mappings)

Do not enable operational flags until hospital operations and privacy approval, verified location and vehicle records, provider changes, the notification and safe-stop process, exact lifecycle definitions, and outbound approval are complete. [Provider integration contract](CLINICAL1-PROVIDER-CONTRACT.md)
