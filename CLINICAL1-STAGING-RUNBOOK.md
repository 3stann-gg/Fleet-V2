# Clinic 1 staging runbook

Use an approved, isolated Fleet staging site and database with the matching Clinic 1 staging partner. All examples use synthetic references and placeholder hosts. Keep outbound delivery off throughout this exercise.

## Revisions and operational review

- Clinic 1 GitHub HEAD was rechecked at `04dd28d7da075d088d717d6760dad5adf91049f9`. The previously audited create, cancel, signing, and response contracts still apply. Fleet GitHub HEAD was `2e06cf0958d64dcfe4f1f7f8039b1b3d0ece4087`. The foundation under review was `9570a91fb78bd2ad5992b7f3fdbaef35f86a642c`. Finance and Clinical 2 use independent routes, permission names, and config namespaces. Shared Reservations routing and RBAC additions can be integrated together. This phase adds only a `clinical1_` migration and shares the existing reservation create field validator.
- A zone is verified only when an approved mapping points to an active Fleet facility with a name and address. `ER`, `WARD`, and `MAIN_ENTRANCE` are the possible on-site codes. Confirm whether on-site transfers need a vehicle. `OUTSIDE` always requires a complete, verified address through an approved workflow. Unrecognized zones have no schedulable mapping.
- Fleet checks passenger count, explicit seating verification and recorded capacity, and the same ready, available vehicle’s roster verification and capability attachments. `patient_transport` is the base capability. The supported needs map to `stretcher_equipped`, `oxygen_equipment_available`, and `wheelchair_accessible`. Equipment and seating evidence must account for the actual transport configuration. The preview confirms recorded evidence for review. Assignment, availability at the requested time, crew qualifications, and clinical suitability require their owners’ checks.
- The internal review foundation validates a persisted Clinic 1 receipt with a proposed Fleet schedule and priority, using a receipt-specific patient-name rule. The current blocker is operational and privacy approval for using this workflow. Keep the provider priority on the receipt.
- A durable link retains the original provider request reference and Fleet UUID via the receipt foreign key. It records the reservation, reviewer, and timestamp, with uniqueness on both ends and restrictive deletion. Existing links block a second reservation even when the linked reservation is archived. The preview shows a reservation reference only when the viewer has access through the Fleet reservation policy. The integration has no reservation or link write route.

## URLs and credential owners

| Direction | URL and credentials |
| --- | --- |
| Clinic 1 → Fleet | Set the approved Fleet VRDS base URL to `https://fleet-staging.example.invalid/api/v1/integrations/clinical1`. Clinic 1 appends `/dispatch-requests` or `/dispatch-requests/{external_id}/cancel`. Fleet provides the dedicated Bearer value to Clinic 1 through the approved secret channel. Clinic 1 stores it as the VRDS outbound token (`INTEGRATION_VRDS_OUTBOUND_TOKEN` during initialization, or the persisted partner rotation command for an existing deployment). |
| Fleet → Clinic 1 | Obtain the approved provider origin `https://clinic-staging.example.invalid`. The endpoint is `/api/v1/integrations/vrds/webhooks/dispatch-status`. Clinic 1 provides the `vrds` integration API key and distinct HMAC signing secret, confirms the `dispatch-status` ability and active partner, and confirms the clock tolerance. Keep all outbound values unset for the receipt exercise. |
| Fleet preview | Open `/reservation/clinical1-transport` and select a row’s **View Details**. Use a Fleet dispatcher or manager with `reservations.clinical1_transport.view` and Reservations module access. |

### Fleet environment

Start with the three receipt and preview flags set to `false`. After approval, migration verification, and key provisioning, use this receipt-only configuration on the isolated instance. The three switches and a valid keyring entry are the minimum Clinic 1 configuration. Leave the trusted proxy list empty for direct HTTPS. For preview-only access, set `CLINICAL1_INBOUND_ENABLED=false`.

```dotenv
CLINICAL1_INTEGRATION_ENABLED=true
CLINICAL1_INBOUND_ENABLED=true
CLINICAL1_PREVIEW_ENABLED=true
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
$clinic1Keyring = @{ clinical1_staging_v1 = @{ digest = $clinic1Digest; expires_at = $clinic1Expiry; revoked = $false } } | ConvertTo-Json -Depth 4 -Compress
```

Use the approved lifetime in place of the seven-day example. Use the generated JSON in `$clinic1Keyring` as the value of `CLINICAL1_INBOUND_KEYS`. Fleet stores the digest of the encoded secret alone, while Clinic 1 receives the complete `<key-id>.<encoded-secret>` bearer. Use separate keys for local and staging. For a preissued staging value, assign it from the vault or use the masked prompt below. To rotate, publish a second digest with a distinct `clinical1_` ID, refresh Fleet configuration on every instance, switch the provider’s persisted token, verify the new token with a synthetic staging request, then revoke or remove the prior key and refresh configuration again.

```powershell
$clinic1Secure = Read-Host 'Fleet-issued staging Bearer value, without Bearer prefix' -AsSecureString
$clinic1Bearer = [PSCredential]::new('clinic1', $clinic1Secure).GetNetworkCredential().Password
```

### Migrate, verify, and roll back

For a new local checkout, start from `.env.example` in the isolated checkout and set the following local values. The port, schema, account, and mail sink below belong to the disposable instance. Generate an app key in the new local checkout if it has none using `php artisan key:generate --no-interaction`. Reuse the existing app key in staging.

```dotenv
APP_ENV=local
APP_DEBUG=false
APP_URL=https://fleet-clinic1.test
DB_CONNECTION=mysql
DB_URL=
DB_HOST=127.0.0.1
DB_PORT=33087
DB_DATABASE=fleet_phase5_test
DB_USERNAME=<DISPOSABLE_MYSQL_ACCOUNT>
DB_PASSWORD=<DISPOSABLE_MYSQL_PASSWORD>
SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=127.0.0.1
MAIL_PORT=<LOCAL_SMTP_SINK_PORT>
```

Point Fleet explicitly at the isolated MySQL database and confirm its host, schema, and account before running migrations. On a brand-new disposable database, run `php artisan migrate --no-interaction` once to create the baseline and both Clinic 1 tables. For an existing staging baseline, apply the inbox before the link table as below. Rebuild cached configuration after each flag or key change and reload the processes serving web requests.

```powershell
php artisan migrate:status --no-interaction
php artisan migrate --path=database/migrations/2026_12_05_051538_create_clinical1_dispatch_receipts_table.php --no-interaction
php artisan migrate --path=database/migrations/2026_12_05_053526_create_clinical1_reservation_links_table.php --no-interaction
php artisan config:clear --no-interaction
php artisan config:cache --no-interaction
php artisan route:list --path=clinical1 --no-interaction
```

For emergency disable, set `CLINICAL1_INTEGRATION_ENABLED=false`, `CLINICAL1_INBOUND_ENABLED=false`, `CLINICAL1_PREVIEW_ENABLED=false` and `CLINICAL1_STATUS_WEBHOOK_ENABLED=false`, rebuild config, and reload the serving processes. Verify the inbound receiver returns `404` and the preview disappears and rejects direct access. Disable and revert application code with the tables retained if either contains data. A link table with recorded associations refuses rollback. On a verified empty disposable database, the two migrations can be reverted in reverse order after confirming the migration batches. Use `migrate:rollback --path=<exact-migration> --batch=<verified-batch> --pretend` to check scope before the approved rollback.

```powershell
php artisan config:clear --no-interaction
php artisan config:cache --no-interaction
# Only for an approved rollback of verified empty disposable tables.
$linkBatch = [int](Read-Host 'Verified link migration batch')
$receiptBatch = [int](Read-Host 'Verified inbox migration batch')
if ($linkBatch -lt 1 -or $receiptBatch -lt 1) { throw 'Both verified migration batch numbers are required' }
$linkPath = 'database/migrations/2026_12_05_053526_create_clinical1_reservation_links_table.php'
$receiptPath = 'database/migrations/2026_12_05_051538_create_clinical1_dispatch_receipts_table.php'
php artisan migrate:rollback "--path=$linkPath" "--batch=$linkBatch" --pretend --no-interaction
php artisan migrate:rollback "--path=$receiptPath" "--batch=$receiptBatch" --pretend --no-interaction
# After verifying both previews, run the same commands without --pretend, link first.
```

### Synthetic receipt smoke test

Use Windows PowerShell 5.1 or PowerShell 7. For Laragon, create a separate HTTPS virtual host, for example `fleet-clinic1.test`, with the isolated checkout’s `public` directory as its document root. Trust the local certificate through Laragon Auto SSL. Use the disposable MySQL database, a local mail sink for synthetic 2FA, and synthetic Fleet accounts. For staging, replace the placeholder with the approved staging origin and load its separate bearer. Keep the same body and idempotency key for the retry. [Laragon Auto SSL](https://laragon.org/docs/auto-ssl)

```powershell
$fleetOrigin = 'https://fleet-clinic1.test'
# For staging, use the following line instead. Replace the placeholder before a staging test.
# $fleetOrigin = 'https://fleet-staging.example.invalid'
$fleetClinic1 = "$fleetOrigin/api/v1/integrations/clinical1"

function Invoke-Clinic1Post {
    param([string]$Uri, [hashtable]$RequestHeaders, [string]$Json)
    try {
        $response = Invoke-WebRequest -UseBasicParsing -Uri $Uri -Method Post -ContentType 'application/json' -Headers $RequestHeaders -Body $Json -MaximumRedirection 0 -ErrorAction Stop
        return [pscustomobject]@{ StatusCode = [int]$response.StatusCode; Content = $response.Content }
    } catch {
        $response = $_.Exception.Response
        if ($null -eq $response) { throw 'Clinic 1 request failed before an HTTP response. Check the isolated host and certificate.' }
        $content = $_.ErrorDetails.Message
        if ([string]::IsNullOrWhiteSpace($content) -and $response -is [Net.HttpWebResponse]) {
            $reader = [IO.StreamReader]::new($response.GetResponseStream())
            try { $content = $reader.ReadToEnd() } finally { $reader.Dispose() }
        }
        return [pscustomobject]@{ StatusCode = [int]$response.StatusCode; Content = $content }
    }
}

$receiptRef = 'synthetic-' + [Guid]::NewGuid().ToString()
$receiptPayload = @{ request_ref = $receiptRef; priority = 'ROUTINE'; pickup_zone = 'ER'; destination_zone = 'OUTSIDE'; needs = @(); passenger_count = 1 } | ConvertTo-Json -Compress
$headers = @{ Authorization = ('Bearer ' + $clinic1Bearer); Accept = 'application/json'; 'Idempotency-Key' = [Guid]::NewGuid().ToString(); 'X-Request-ID' = [Guid]::NewGuid().ToString() }
$create = Invoke-Clinic1Post "$fleetClinic1/dispatch-requests" $headers $receiptPayload
$receipt = $create.Content | ConvertFrom-Json
if ($create.StatusCode -ne 201 -or [string]::IsNullOrWhiteSpace($receipt.external_id) -or $receipt.status -ne 'REQUESTED') { throw 'Unexpected create response' }
$headers['X-Request-ID'] = [Guid]::NewGuid().ToString()
$retry = Invoke-Clinic1Post "$fleetClinic1/dispatch-requests" $headers $receiptPayload
$retryReceipt = $retry.Content | ConvertFrom-Json
if ($retry.StatusCode -ne 200 -or $retryReceipt.external_id -ne $receipt.external_id -or $retryReceipt.status -ne 'REQUESTED') { throw 'Unexpected retry response' }
$cancelPayload = @{ request_ref = $receiptRef } | ConvertTo-Json -Compress
$cancelHeaders = $headers.Clone()
$cancelHeaders['Idempotency-Key'] = [Guid]::NewGuid().ToString()
$cancel = Invoke-Clinic1Post "$fleetClinic1/dispatch-requests/$($receipt.external_id)/cancel" $cancelHeaders $cancelPayload
if ($cancel.StatusCode -ne 409) { throw 'Unexpected cancel response' }
Remove-Variable clinic1Bearer, clinic1Secret, clinic1Secure, clinic1Bytes, headers, cancelHeaders -ErrorAction SilentlyContinue
```

Expected create and retry body is `{"external_id":"<FLEET_UUID>","status":"REQUESTED"}`. Cancellation returns `409` with a message that processing is blocked. In additional synthetic tests, missing/invalid bearer returns `401`, changed content with the same key returns `409`, an unsupported zone or unknown field returns `422`, non-JSON returns `415`, HTTP transport returns `400`, oversized body returns `413`, rate limiting returns `429` with `Retry-After`, and a temporary receiver failure returns `503`. Disabled inbound flags return `404`.

Sign in as a permitted Fleet user and verify the UUID, provider priority, `REQUESTED` receipt, received time, outside-address blocker, and no linked reservation for the synthetic request. Repeat with an account lacking the dedicated permission and verify the link is absent and direct access is blocked. Vendor-facing and operator-facing statuses must describe the receipt only.

### Local HTTP evidence

Phase 5A exercised real Laravel routes over loopback HTTPS using Laragon's PHP 8.3 and disposable MySQL 8.4.3. The test used an in-memory local mail sink for real Fleet password and 2FA sign-in with synthetic accounts. The certificate was trusted only by the smoke-test client.

| Case | Result |
| --- | --- |
| Integration and preview off | API and direct preview `404`, sidebar entry hidden. |
| TLS and credentials | Plain HTTP `400`. Missing, incorrect, expired, or revoked bearer `401`. Clinic 1 and LOG1/LOG2 credentials were rejected by each other's routes with `401`. |
| Valid receipt and replay | `needs: []` with provider priority `EMERGENCY` returned `201` with `REQUESTED`. Replay returned `200` with the same UUID and status. |
| Conflicting reuse and cancellation | `409` for a changed payload using the same key and `409` for cancellation. |
| Fleet preview | Signed-out request `302` to login. Dispatcher list/detail both `200`. A signed-in IT administrator without the preview permission received `403` on both. |
| Disposable database | One durable receipt. Zero linked reservations, reservations, vehicle/driver assignments, dispatches, or trip records. The instance was shut down after the exercise. |

### Clinic 1 developer handoff

Use these values only in the approved isolated Clinic 1 staging deployment. `INTEGRATION_MODE=live` permits real partner HTTP in that staging environment. Confirm other partners are in mock mode before changing the global setting. VRDS must be active and its own persisted mode set to `live` for the synthetic HTTP exercise.

```dotenv
INTEGRATION_MODE=live
INTEGRATION_VRDS_BASE_URL=https://fleet-staging.example.invalid/api/v1/integrations/clinical1
INTEGRATION_VRDS_OUTBOUND_TOKEN=<FLEET_ISSUED_KEY_ID_AND_SECRET>
```

These settings initialize the provider's partner record. For an existing record, use the provider's `integrations:partner-url vrds <approved-https-base-url> --actor-id=<staging-super-admin-id>` command and `integrations:partner-mode vrds live --actor-id=<staging-super-admin-id>`. Supply the token to the provider process through its secret manager using `INTEGRATION_VRDS_OUTBOUND_TOKEN`. Rotate it with `integrations:partner-rotate vrds --type=outbound-token --actor-id=<staging-super-admin-id> --from-env=INTEGRATION_VRDS_OUTBOUND_TOKEN --no-interaction`. The actor must be an active staging super-admin. The webhook API key and signing secret are unnecessary for inbound Fleet receipts.

Send `POST /dispatch-requests` with a synthetic opaque transfer reference, one of the provider priority and zone codes, a JSON integer passenger count from 1 to 20, and only the three supported boolean needs. An empty JSON array is supported. Set `Authorization: Bearer <token>`, JSON headers, a stable `Idempotency-Key`, and a fresh `X-Request-ID` on every attempt. Treat Fleet's nonblank `external_id` and explicit `REQUESTED` as receipt acknowledgement, with `201` on creation or `200` on replay. `POST /dispatch-requests/{external_id}/cancel` currently returns `409` and enters the provider's normal non-2xx retry path.

The audited provider currently defaults missing or unfamiliar create-response statuses to `ACCEPTED`. The provider developer should fail closed on an ambiguous acknowledgement, keep the local request pending, preserve the same outbox key on retries, and reconcile the existing receipt before advancing clinical or dispatch state. Fleet explicitly returns `REQUESTED` on every receipt response. [Audited provider delivery job](https://github.com/kairveb/patientcare/blob/04dd28d7da075d088d717d6760dad5adf91049f9/app/Jobs/DeliverIntegrationOutbox.php)

## Reference-based reservation foundation

Fleet's existing database migration permits a null `reservations.patient_name`. Manual create and edit still enforce the current patient-transfer name rule. The Clinic 1 internal validator uses the existing shared create rules and a persisted receipt, fixes the request type to `patient_transfer`, and requires the patient-name field to be absent. The provider's exact opaque reference and Fleet UUID stay in the inbox. The existing restrictive one-to-one link is the source of provenance and retains the authorized reviewer and timestamp. Normal reservation forms have no path to set that link or select the alternate validation.

The internal reviewer preflight requires an active Fleet user with Reservations access, Clinic 1 preview permission, and the existing reservation creation policy. The proposal accepts a date, time, and Fleet priority. It validates Fleet's scheduling window, a future start time, receipt status, verified endpoint mappings, seating and capability evidence, and existing linkage. Proposed addresses, identities, status overrides, and assignments are outside the proposal. An `OUTSIDE` endpoint stays blocked until Fleet has a complete address from an approved workflow. The internal-transfer and operational/privacy approval blockers stay in force even when the other checks pass.

| Dependency | Behavior and activation gate |
| --- | --- |
| Reservation forms and controllers | Manual fields and policies keep their current behavior. Future edits to linked records need their own authorized reference-based flow. |
| Dispatch and route planning | Existing lists and print/export paths can use the Fleet reservation number. The manual dispatch form also requires a patient name for patient transfer. Before activation, scope any exception to server-derived linked provenance and the authorized dispatch flow. |
| Driver views and trips | Driver access is scoped to assigned records. The linked null-name fixture exposes the existing Fleet reservation number in trip data while keeping the provider reference and receipt UUID private. |
| Reports, exports, notifications | Existing report data and CSV use the Fleet number and requester fallback. Trip reporting uses trip and dispatch identifiers. Reservation notifications use the Fleet reservation number. Keep the opaque provider reference in the restricted preview. |
| Clinical 2 | Uses its own outbound read client, reference format, preview routes, and permissions. It has no reservation creation path in the active working copy. |

The recommended design reuses the existing request type and dedicated link. A separate reservation type would require new validation, form, dispatch, and reporting branches. Storing the provider reference in `patient_name` or notes would expose it through unrelated patient-labelled screens, exports, and logs. The future write path should run under a receipt row lock, re-check all blockers and authorization, create the reservation and unique link in one transaction, and record the action in Fleet's audit trail. There is no exposed approval route or write action in this phase.

## Parallel integration merge order

Reconcile Finance with the target branch first so its budget visibility fix lands once. Review and merge Clinical 2's read-only integration next, then merge Clinic 1 after resolving shared configuration and Reservations presentation together. Inspect `.env.example`, `config/fleet_rbac.php`, `routes/web.php`, and the reservation navigation when integrating the branches. Keep the distinct Clinic 1 and Clinical 2 routes, permission names, key ownership, and namespace. Finance and Clinical 2 also share `config/services.php`, `AppServiceProvider`, and test configuration in the active working tree. Clinic 1 uses `config/clinical1.php` and a private linkage table. This change introduces no migration or route.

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
