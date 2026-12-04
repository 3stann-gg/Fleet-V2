# Clinic 1 staging runbook

Use an approved, isolated Fleet staging site and database with the matching Clinic 1 staging partner. All examples use synthetic references and placeholder hosts. Keep outbound delivery off throughout this exercise.

## Revisions and operational review

- Clinic 1 GitHub HEAD was rechecked at `04dd28d7da075d088d717d6760dad5adf91049f9`. The previously audited create, cancel, signing, and response contracts still apply. Fleet GitHub HEAD was `2e06cf0958d64dcfe4f1f7f8039b1b3d0ece4087`. The foundation under review was `9570a91fb78bd2ad5992b7f3fdbaef35f86a642c`. Finance and Clinical 2 use independent routes, permission names, and config namespaces. Shared Reservations routing and RBAC additions can be integrated together. This phase adds only a `clinical1_` migration and shares the existing reservation create field validator.
- A zone is verified only when an approved mapping points to an active Fleet facility with a name and address. `ER`, `WARD`, and `MAIN_ENTRANCE` are the possible on-site codes. Confirm whether on-site transfers need a vehicle. `OUTSIDE` always requires a complete, verified address through an approved workflow. Unrecognized zones have no schedulable mapping.
- Fleet checks passenger count, explicit seating verification and recorded capacity, and the same ready, available vehicle’s roster verification and capability attachments. `patient_transport` is the base capability. The supported needs map to `stretcher_equipped`, `oxygen_equipment_available`, and `wheelchair_accessible`. Equipment and seating evidence must account for the actual transport configuration. The preview confirms recorded evidence for review. Assignment, availability at the requested time, crew qualifications, and clinical suitability require their owners’ checks.
- A future reviewer would use the normal Fleet reservation creation policy and workflow. The read-only mapping reuses Fleet’s `patient_transfer` validation and flags the missing schedule, Fleet-reviewed priority, and required patient name. Agree on a privacy-preserving method for meeting or changing the reservation requirement. Keep the provider priority on the receipt. A future authorized transaction should re-check blockers under the receipt lock, create through the normal reservation workflow, write the 1:1 link and Fleet audit event, and roll both back on failure.
- A durable link retains the original provider request reference and Fleet UUID via the receipt foreign key. It records the reservation, reviewer, and timestamp, with uniqueness on both ends and restrictive deletion. Existing links block a second reservation even when the linked reservation is archived. The preview shows a reservation reference only when the viewer has access through the Fleet reservation policy. The integration has no reservation or link write route.

## URLs and credential owners

| Direction | URL and credentials |
| --- | --- |
| Clinic 1 → Fleet | Set the approved Fleet VRDS base URL to `https://fleet-staging.example.invalid/api/v1/integrations/clinical1`. Clinic 1 appends `/dispatch-requests` or `/dispatch-requests/{external_id}/cancel`. Fleet provides the dedicated Bearer value to Clinic 1 through the approved secret channel. Clinic 1 stores it as the VRDS outbound token (`INTEGRATION_VRDS_OUTBOUND_TOKEN` during initialization, or the persisted partner rotation command for an existing deployment). |
| Fleet → Clinic 1 | Obtain the approved provider origin `https://clinic-staging.example.invalid`. The endpoint is `/api/v1/integrations/vrds/webhooks/dispatch-status`. Clinic 1 provides the `vrds` integration API key and distinct HMAC signing secret, confirms the `dispatch-status` ability and active partner, and confirms the clock tolerance. Keep all outbound values unset for the receipt exercise. |
| Fleet preview | Open `/reservation/clinical1-transport` and select a row’s **View Details**. Use a Fleet dispatcher or manager with `reservations.clinical1_transport.view` and Reservations module access. |

### Fleet environment

Stage these settings with all flags off. Set the three receipt and preview flags to `true` only after staging approval, migration verification, and key provisioning. Set only `CLINICAL1_PREVIEW_ENABLED=true` with the master switch if the exercise is preview-only.

```dotenv
CLINICAL1_INTEGRATION_ENABLED=false
CLINICAL1_INBOUND_ENABLED=false
CLINICAL1_PREVIEW_ENABLED=false
CLINICAL1_INBOUND_KEYS='{"clinical1_staging_v1":{"digest":"<SHA256_OF_ENCODED_SECRET>","expires_at":0,"revoked":false}}'
CLINICAL1_INBOUND_TRUSTED_PROXIES=
CLINICAL1_VERIFIED_ZONES='{}'
CLINICAL1_VERIFIED_VEHICLES='{}'
CLINICAL1_STATUS_WEBHOOK_ENABLED=false
CLINICAL1_API_BASE_URL=
CLINICAL1_WEBHOOK_API_KEY=
CLINICAL1_WEBHOOK_SIGNING_SECRET=
```

Replace `0` with the approved future Unix expiry. If a reverse proxy terminates TLS, provide its verified direct peer IP/CIDR and configure it to replace `X-Forwarded-Proto`. Use a shared atomic cache for Fleet’s route limits. Keep verification mappings empty until approved. Format examples below use synthetic Fleet IDs.

```dotenv
CLINICAL1_VERIFIED_ZONES='{"ER":101,"WARD":102,"MAIN_ENTRANCE":103}'
CLINICAL1_VERIFIED_VEHICLES='{"201":{"passenger_seats":2,"capabilities":["patient_transport","wheelchair_accessible"]}}'
```

Generate the inbound secret in the approved vault. If using a trusted PowerShell session, the following creates an in-memory token and digest without printing either. Use the vault to store and transfer `$clinic1Bearer`. Write `$clinic1Digest` to the Fleet keyring. Avoid shell transcripts, verbose HTTP traces, and command-line arguments carrying credentials.

```powershell
$clinic1Bytes = New-Object byte[] 32
$clinic1Random = [Security.Cryptography.RandomNumberGenerator]::Create()
$clinic1Random.GetBytes($clinic1Bytes)
$clinic1Random.Dispose()
$clinic1Secret = [BitConverter]::ToString($clinic1Bytes).Replace('-', '').ToLowerInvariant()
$clinic1Bearer = 'clinical1_staging_v1.' + $clinic1Secret
$clinic1Hasher = [Security.Cryptography.SHA256]::Create()
$clinic1Digest = [BitConverter]::ToString($clinic1Hasher.ComputeHash([Text.Encoding]::UTF8.GetBytes($clinic1Secret))).Replace('-', '').ToLowerInvariant()
$clinic1Hasher.Dispose()
$clinic1Expiry = [DateTimeOffset]::UtcNow.AddDays(7).ToUnixTimeSeconds()
```

Use the approved lifetime in place of the seven-day example. To rotate, publish a second digest with a distinct `clinical1_` ID, refresh Fleet configuration on every instance, switch the provider’s persisted token, verify the new token with a synthetic staging request, then revoke or remove the prior key and refresh configuration again.

### Migrate, verify, and roll back

Point Fleet explicitly at the isolated staging database. Confirm a backup and the status of both migrations. Apply the inbox before the link table. Rebuild cached configuration after each flag or key change and reload workers serving web requests per the staging deployment procedure.

```powershell
php artisan migrate:status --no-interaction
php artisan migrate --path=database/migrations/2026_12_05_051538_create_clinical1_dispatch_receipts_table.php --no-interaction
php artisan migrate --path=database/migrations/2026_12_05_053526_create_clinical1_reservation_links_table.php --no-interaction
php artisan config:cache --no-interaction
php artisan route:list --path=clinical1 --no-interaction
```

For emergency disable, set `CLINICAL1_INTEGRATION_ENABLED=false`, `CLINICAL1_INBOUND_ENABLED=false`, `CLINICAL1_PREVIEW_ENABLED=false` and `CLINICAL1_STATUS_WEBHOOK_ENABLED=false`, rebuild config, and reload the serving processes. Verify the inbound receiver returns `404` and the preview disappears and rejects direct access. Disable and revert application code with the tables retained if either contains data. A link table with recorded associations refuses rollback. On a verified empty disposable database, the two migrations can be reverted in reverse order after confirming the migration batches. Use `migrate:rollback --path=<exact-migration> --batch=<verified-batch> --pretend` to check scope before the approved rollback.

### Synthetic receipt smoke test

Use PowerShell 7 in the isolated test session. Replace the placeholder with the approved staging host and use the bearer from the prior step or vault. Keep the same request body and idempotency key for the retry.

```powershell
$fleetClinic1 = 'https://fleet-staging.example.invalid/api/v1/integrations/clinical1'
$receiptRef = 'synthetic-' + [Guid]::NewGuid().ToString()
$receiptPayload = @{ request_ref = $receiptRef; priority = 'ROUTINE'; pickup_zone = 'ER'; destination_zone = 'OUTSIDE'; needs = @(); passenger_count = 1 } | ConvertTo-Json -Compress
$headers = @{ Authorization = ('Bearer ' + $clinic1Bearer); Accept = 'application/json'; 'Idempotency-Key' = [Guid]::NewGuid().ToString(); 'X-Request-ID' = [Guid]::NewGuid().ToString() }
$create = Invoke-WebRequest -Uri "$fleetClinic1/dispatch-requests" -Method Post -ContentType 'application/json' -Headers $headers -Body $receiptPayload -SkipHttpErrorCheck
$receipt = $create.Content | ConvertFrom-Json
if ($create.StatusCode -ne 201 -or [string]::IsNullOrWhiteSpace($receipt.external_id) -or $receipt.status -ne 'REQUESTED') { throw 'Unexpected create response' }
$headers['X-Request-ID'] = [Guid]::NewGuid().ToString()
$retry = Invoke-WebRequest -Uri "$fleetClinic1/dispatch-requests" -Method Post -ContentType 'application/json' -Headers $headers -Body $receiptPayload -SkipHttpErrorCheck
$retryReceipt = $retry.Content | ConvertFrom-Json
if ($retry.StatusCode -ne 200 -or $retryReceipt.external_id -ne $receipt.external_id -or $retryReceipt.status -ne 'REQUESTED') { throw 'Unexpected retry response' }
$cancelPayload = @{ request_ref = $receiptRef } | ConvertTo-Json -Compress
$cancelHeaders = $headers.Clone()
$cancelHeaders['Idempotency-Key'] = [Guid]::NewGuid().ToString()
$cancel = Invoke-WebRequest -Uri "$fleetClinic1/dispatch-requests/$($receipt.external_id)/cancel" -Method Post -ContentType 'application/json' -Headers $cancelHeaders -Body $cancelPayload -SkipHttpErrorCheck
if ($cancel.StatusCode -ne 409) { throw 'Unexpected cancel response' }
```

Expected create and retry body is `{"external_id":"<FLEET_UUID>","status":"REQUESTED"}`. Cancellation returns `409` with a message that processing is blocked. In additional synthetic tests, missing/invalid bearer returns `401`, changed content with the same key returns `409`, an unsupported zone or unknown field returns `422`, non-JSON returns `415`, HTTP transport returns `400`, oversized body returns `413`, rate limiting returns `429` with `Retry-After`, and a temporary receiver failure returns `503`. Disabled inbound flags return `404`.

Sign in as a permitted Fleet user and verify the UUID, provider priority, `REQUESTED` receipt, received time, outside-address blocker, and no linked reservation for the synthetic request. Repeat with an account lacking the dedicated permission and verify the link is absent and direct access is blocked. Vendor-facing and operator-facing statuses must describe the receipt only.

## Cancellation decisions pending

| Situation | Phase 3A behavior and required agreement |
| --- | --- |
| Received and unaccepted | Fleet returns `409` and keeps the receipt. Agree on a receipt-only withdrawal and acknowledgement that stops unnecessary retries. |
| Approved reservation | Fleet returns `409`. Confirm who can reverse the approval and whether the provider needs an acknowledgement before showing cancellation as final. |
| Assigned vehicle or driver | Fleet returns `409`. Fleet’s existing manual dispatch cancellation updates the reservation and releases operational resources. Agree on responsibility for crew notification and release. |
| Dispatched or active trip | Fleet returns `409`. Dispatch staff retain operational control. Agree on escalation and a safe handoff before any automation is considered. Fleet currently supports manual cancellation from `En Route`, while `Arrived` proceeds to completion. |
| Completed trip | Fleet returns `409`. Both workflows treat completion as terminal for cancellation. Route corrections through the owner’s reconciliation process. |
| Repeated cancellation | Fleet returns `409` on each authorized attempt within rate limits. The provider retries non-2xx outbox deliveries, so agree which receipt, conflict, and final codes end its retries. |
| Cancellation racing with create or acceptance | Fleet returns `409`. Clinic 1 records local cancellation first and can enqueue cancellation when a create response arrives later. Agree on a single serialization point around the linked request and reconcile concurrent accept and cancel identities before allowing writes. |

## Webhook foundation and next phases

The client sends a stable JSON body containing `event_id`, `external_id`, and `status`, plus `vehicle_ref` or `eta_at` when supplied. It signs the exact transmitted bytes using lowercase hex HMAC-SHA256 of `<Unix seconds>.<raw JSON bytes>`. Headers are `X-Partner-Code: vrds`, `X-Integration-Key`, `X-Webhook-Timestamp`, and `X-Webhook-Signature`, with JSON content negotiation. Fleet uses the signed body event ID alone and omits `X-Event-Id`. Clinic 1’s default clock tolerance is ±300 seconds. Synchronize clocks and refresh the timestamp and signature on every later attempt while preserving the same immutable event ID and body.

The client requires a configured HTTPS origin, uses five-second connection and 15-second total timeouts, rejects redirects, validates the provider’s `200` acknowledgement and echoed status, and reports safe failure information. Network connection failures and HTTP `408`, `429`, or `5xx` are marked retryable for a future orchestrator. Hold and reconcile an invalid acknowledgement or permanent error. The client performs a single attempt per invocation. The supported transitions are `REQUESTED → ACCEPTED → DISPATCHED → ARRIVED → COMPLETED`, with cancellation from `REQUESTED`, `ACCEPTED`, or `DISPATCHED`. The client permits these contract transitions from an explicit prior status. The caller must establish that status from durable evidence before any activation.

- **Phase 3B** requires approved facility/vehicle verification data, a privacy-preserving reservation workflow, agreed manual reviewers, handling of internal and external transport, and cancellation ownership.
- **Phase 4B** requires signed event identity confirmation, status authority and Fleet lifecycle mapping, plus a durable outbox tied transactionally to confirmed lifecycle events. Store the immutable event UUID and serialized intent, serialize deliveries per receipt, respect `429` retry guidance, set bounded retry and dead-letter rules, and reconcile ambiguous acknowledgements. This phase includes no worker, scheduler, outbox producer, or delivery route.
- **End-to-end** receipt testing can proceed when the staging Fleet origin, TLS/proxy settings, active Clinic 1 staging partner, and dedicated inbound bearer are confirmed. End-to-end webhook testing additionally requires provider-issued API key and signing secret for staging and agreement on event identity and allowed transitions.

## Guarded MySQL verification

After configuring the existing disposable MySQL harness, prepare its empty guarded schema and run the Clinic 1 test mode. The runner checks the dedicated instance, grants and guard row, takes an exclusive advisory lock, and then starts separate workers against the verified disposable database.

```powershell
php tests/MySqlConcurrency/bin/run.php --prepare-only
php tests/MySqlConcurrency/bin/run.php --clinical1-only
```

See the [source audit](CLINICAL1-INTEGRATION.md) for exact provider references and the [disposable harness instructions](tests/MySqlConcurrency/README.md) for isolation and setup.
