# Clinic 1 operational release on HostForge

This is a manual HostForge release. Preserve the production Fleet image, storage, credentials, database, application key, and approved Finance and Logistics configuration. Record the running image digest and confirm the database target before making changes.

## Preserve receipt-only service

Keep the current receipt flags and leave the operational flags off for the initial rollout.

```dotenv
CLINICAL1_INTEGRATION_ENABLED=true
CLINICAL1_INBOUND_ENABLED=true
CLINICAL1_PREVIEW_ENABLED=true
CLINICAL1_STATUS_WEBHOOK_ENABLED=false
CLINICAL1_RESERVATION_CREATION_ENABLED=false
CLINICAL1_STATUS_OUTBOX_ENABLED=false
```

Keep the current inbound keyring, trusted proxies, and webhook credentials in the HostForge secret configuration. This release adds no scheduler entry. It uses the existing Dockerfile. The receiver continues to acknowledge receipts as `REQUESTED` and rejects provider cancellation with `409`.

## Prepare approved operational mappings

The JSON below is schematic. Replace the angle-bracket placeholders with approved positive integer IDs and a verified passenger seat count before entering any value. Keep each setting at `'{}'` until its contents are approved.

```dotenv
CLINICAL1_VERIFIED_ZONES='{"ER":<facility_id>,"WARD":<facility_id>,"MAIN_ENTRANCE":<facility_id>}'
CLINICAL1_VERIFIED_ROUTES='{"ER>WARD":true}'
CLINICAL1_VERIFIED_VEHICLES='{"<vehicle_id>":{"passenger_seats":<verified_seat_count>,"capabilities":["patient_transport","stretcher_equipped","oxygen_equipment_available","wheelchair_accessible"]}}'
```

- Map only confirmed zones. Use each directional `PICKUP>DESTINATION` key only after clinical and Fleet staff confirm that it requires a vehicle. The two facilities must be distinct, active records with names and complete addresses. Their verified coordinates are required for approval and route planning. Reverse directions require their own approval. Route planning binds the stored coordinates and permits no intermediate stops.
- `OUTSIDE` stays blocked. Before adding an off-site flow, agree on the minimum address fields, the verified address and coordinates, who may enter and validate that information, and how the record will stay within the agreed privacy boundary. A free-text reservation edit does not approve an off-site mapping.
- The vehicle roster records explicitly verified physical passenger seats and capabilities. Enter only the capabilities actually verified for that vehicle. Fleet also requires a matching vehicle capability record and sufficient vehicle capacity. Driver qualification, licenses, availability, readiness, and schedule conflicts are checked at the ordinary Fleet assignment and dispatch gates. A trip start also requires acceptance and a passing checklist for the assigned driver and vehicle.
- Reservation creation requires an active user with the Reservations module, `reservations.clinical1_transport.view`, and `reservations.create`. The default dispatcher has those permissions. The default Fleet Manager can preview and approve using the existing permissions. Creation leaves the reservation pending and unassigned. Emergency requests continue through the approved manual procedure.

In the approved HostForge release shell, the operator can list mapping candidates with read-only queries. Confirm the results against the operational facility and equipment records. These commands read no receipt, patient, dispatch, or user records.

```sh
php artisan tinker --no-interaction --execute 'dump(App\Models\HospitalFacility::query()->where("status", true)->whereNotNull("latitude")->whereNotNull("longitude")->orderBy("id")->get(["id", "name", "type", "city", "province"])->toArray());'
php artisan tinker --no-interaction --execute 'dump(App\Models\Vehicle::query()->whereNull("archived_at")->where("status", "Available")->with("capabilities:id,slug")->orderBy("id")->get(["id", "capacity", "status", "readiness_status"])->map(fn ($vehicle) => ["id" => $vehicle->id, "capacity" => $vehicle->capacity, "ready" => $vehicle->isOperationallyReady(), "capabilities" => $vehicle->capabilities->pluck("slug")->all()])->all());'
```

## Back up, migrate, and deploy

1. Record the current image digest. Take an encrypted, consistent production database backup or point-in-time restore checkpoint and verify restore in an isolated target. Use the existing [production backup commands](CLINICAL1-PRODUCTION-RUNBOOK.md#backup-before-schema-changes).
2. Build and pin the approved release on HostForge. Keep the current image serving while the new image runs the one-off migration task against the confirmed production target. The migration adds only `clinical1_status_outbox`. Existing receipt and reservation link migrations should already be marked as run.
3. Set the six flags above in the new runtime. Run these commands from the new image. Stop on failure.

```sh
set -eu
php artisan config:clear --no-interaction
php artisan migrate:status --no-interaction
php artisan migrate --path=database/migrations/2026_12_05_144407_create_clinical1_status_outbox_table.php --force --no-interaction
php artisan migrate:status --no-interaction
php artisan config:cache --no-interaction
php artisan route:cache --no-interaction
php artisan route:list --path=clinical1 --no-interaction
```

Confirm the two existing Clinic 1 migrations and the new outbox migration are marked as run. Promote the pinned image manually. If the migration task had a separate filesystem, rebuild configuration and route caches in the new serving runtime. Verify HTTPS, `/up`, the authorized preview, the disabled creation action, and ordinary Fleet workflows. Verify header forwarding through reviewed ingress configuration or an approved redacted probe. Keep request bodies, credentials, and dynamic patient transport URLs out of shared logs.

## Local release verification

The release was prepared from GitHub main at `fd22e0e555d048b29562091aa3f4feff379e692b`. The operational feature and release hardening are local. The source branch and other integration worktrees were left intact.

| Check | Result |
| --- | --- |
| Full Fleet Pest suite on disposable SQLite | 3,636 passed, 18,317 assertions |
| Clinic 1 focus | 79 passed, 582 assertions |
| Finance and Logistics | 159 Finance and 326 Logistics tests passed |
| Upgrade from the deployed receipt-only baseline | MySQL 8.4.3 preserved schema and synthetic data across 45 existing tables. The new outbox was empty. |
| Disposable MySQL concurrency | Six passed, including duplicate creation and cancellation races |
| JavaScript and LOG1 browser | 22 JavaScript tests and the LOG1 browser regression passed |
| Release checks | Vite, Composer platform checks, Pint, route and configuration caching, and git diff --check passed |

GitHub Actions did not run for this unpublished candidate. The [latest recorded hosted run](https://github.com/3stann-gg/Fleet-V2/actions/runs/47485623773) stopped before starting a runner because of the repository account billing lock. Recheck GitHub rules at publication. If local verification is authorized again, record the actual hosted state and these local results on the PR. Any mandatory repository checks or approvals still apply.

## Status capture and delivery after separate approval

Enable outbox capture before the first approved operational transition. Enable reservation creation only after operational and privacy approval. Keep outbound delivery disabled until both teams approve the exact event definitions and delivery cutover. Fleet sends `ACCEPTED` only on actual linked reservation approval and `DISPATCHED` only on actual trip start. The sender holds `ARRIVED`, `COMPLETED`, and `CANCELLED`. A transition missed while capture was off is a reconciliation case. It must not be inferred or recreated from current Fleet status.

Verify that the existing `CLINICAL1_API_BASE_URL` is `https://patientaccess.djnrmhs.com` in production. Keep the existing key and signing secret outside Git and shell arguments. With active capture and separately authorized webhook delivery, use the bounded command below through the approved runner. Each invocation processes up to 20 attempts. The first four retry delays are 30, 120, 600, and 1,800 seconds. The fifth unsuccessful attempt needs operator review. A later event for the same receipt waits for acknowledgement of its predecessor.

```sh
php artisan clinical1:deliver-status --diagnose --no-interaction
php artisan clinical1:deliver-status --no-interaction
php artisan clinical1:deliver-status --inspect --no-interaction
```

Run the diagnosis first. It prints only on/off switches and credential presence, never values. It exits non-zero and delivery stays blocked unless lifecycle and boarding delivery approvals are enabled together. Enabling the approval switches does not prove the provider supports the boarding receiver; that requires joint test evidence.

Use the inspection command while delivery is paused. For unresolved failure, have the provider verify the event UUID and status against their records. Record the confirmation and operator identity in the approved change record. If Clinic 1 confirms it acknowledged that exact event, an authorized Fleet operator can record it locally while capture is enabled. This command sends no webhook.

```sh
php artisan clinical1:deliver-status --reconcile-acknowledged="EVENT_UUID" --confirmed-status="ACCEPTED" --evidence-ref="APPROVED_CHANGE_REFERENCE" --no-interaction
```

Use `DISPATCHED` for a verified dispatch acknowledgement. Let retryable events retry naturally with the same UUID and body. Permanent failures, exhausted retries, ambiguous acknowledgements, and missing predecessors require joint reconciliation. Preserve the original outbox records and event identity. There is no operator force-resend command for a dead-letter record.

## Emergency disable and rollback

Stop any manually configured outbox runner, set `CLINICAL1_STATUS_WEBHOOK_ENABLED=false`, `CLINICAL1_STATUS_OUTBOX_ENABLED=false`, and `CLINICAL1_RESERVATION_CREATION_ENABLED=false`, refresh runtime caches, and reload through HostForge. Preserve intake and preview. Reconcile any in-flight acknowledgement before resuming delivery. Already active trips remain under Fleet staff control.

For application rollback, redeploy the recorded receipt-only image digest with the current receipt configuration. Keep the additive outbox table and all existing receipt and reservation data. Application rollback does not run `migrate:rollback`. Verify HTTPS, preview, receipt acknowledgement behavior, and existing Fleet integrations after rollback.
