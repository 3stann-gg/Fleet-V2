# Clinic 1 provider contract

Production remains receipt-only. Fleet audited the provider?s GitHub main at `38ce42740b4d438480e9adfc7a5df17728ad6bae`. The provider already preserves cancellation intent while recovering the Fleet UUID, reads successful cancellation response bodies, and permits the `ARRIVED ? CANCELLED` status callback for an existing pending cancellation. Its outgoing request still omits `location_refs` and `reason_code`. The delivery job marks a successful HTTP 202 attempt sent, so a durable follow-up is still needed. Its receiver requires a `status` field and has no boarding endpoint. Confirm the revision deployed at the provider before integration testing. [Routes](https://github.com/kairveb/patientcare/blob/38ce42740b4d438480e9adfc7a5df17728ad6bae/routes/api.php) ? [Transport service](https://github.com/kairveb/patientcare/blob/38ce42740b4d438480e9adfc7a5df17728ad6bae/app/Services/TransportRequestService.php) ? [Outbox job](https://github.com/kairveb/patientcare/blob/38ce42740b4d438480e9adfc7a5df17728ad6bae/app/Jobs/DeliverIntegrationOutbox.php) ? [Webhook controller](https://github.com/kairveb/patientcare/blob/38ce42740b4d438480e9adfc7a5df17728ad6bae/app/Http/Controllers/Api/V1/IntegrationWebhookController.php)

## Transport creation

Send `POST /api/v1/integrations/clinical1/dispatch-requests` with the Fleet-issued Bearer credential, `Accept: application/json`, `Content-Type: application/json`, and one stable `Idempotency-Key` matching `^[A-Za-z0-9._:-]{1,191}$`. The JSON body is at most 4096 bytes and accepts only the fields below. The required fields are `request_ref` (opaque exact string, at most 191 characters, without control characters), `priority` (`EMERGENCY`, `URGENT`, `ROUTINE`), both zones (`ER`, `WARD`, `MAIN_ENTRANCE`, `OUTSIDE`), and integer `passenger_count` (1?20). Optional `needs` accepts booleans for `stretcher_required`, `oxygen_support`, and `wheelchair`. Optional `location_refs` requires both strings when present.

```json
{
  "request_ref": "edb706eb-774d-40ef-88a4-775b8c500001",
  "priority": "ROUTINE",
  "pickup_zone": "ER",
  "destination_zone": "OUTSIDE",
  "needs": {"wheelchair": true},
  "passenger_count": 2,
  "location_refs": {"origin": "SYN-clinic-er-pickup", "destination": "SYN-external-hospital-entry"}
}
```

HTTP 201 on first receipt and HTTP 200 for an identical retry both return this body with the same UUID.

```json
{"external_id":"b86e8074-6a47-4387-92cf-123456789001","status":"REQUESTED"}
```

A changed payload for the same key or an existing reference with a different key returns HTTP 409. Do not submit patient identities, diagnoses, free text, addresses, or coordinates. Fleet receives emergency requests but routes operational handling through the approved manual escalation procedure.

## 1. Which location references does Fleet support?

Fleet owns the shared catalog. Each case-sensitive reference must match `^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$` (1?64 ASCII characters, beginning with a letter or digit). `origin` identifies the actual pickup point and `destination` identifies the receiving point. Use distinct agreed references. Exactly one of the zones must be `OUTSIDE` and the sites must be physically distinct. Approve every direction separately. For an approved non-hospital pickup, for example, use the synthetic pair `SYN-external-approved-pickup ? SYN-clinic-main-entrance` and the zones `OUTSIDE ? MAIN_ENTRANCE`.

Configure `CLINICAL1_EXTERNAL_LOCATIONS` as a JSON object keyed by reference. Each value has a matching `zone`, a positive integer `facility_id`, and a nonblank opaque `site_ref`. Verify active facility records, name, address and coordinates for both points. For `OUTSIDE`, also verify city and province. A hospital receiving point and a non-hospital address each require their own approved record. Add the exact `origin>destination` key with JSON `true` to `CLINICAL1_VERIFIED_ROUTES`. `CLINICAL1_VERIFIED_ZONES` maps reviewed on-site zone names to positive integer facility IDs for legacy preview. A legacy zone mapping alone cannot establish an operational route. Unknown references, missing refs, internal trips, and invalid mappings can be receipted with valid syntax and remain blocked for reservation creation. [Operator mapping instructions](CLINICAL1-CONFIRMED-RELEASE-RUNBOOK.md#verify-location-and-vehicle-records-before-activation)

## 2. Which cancellation reasons are allowed?

`REQUEST_WITHDRAWN`, `PATIENT_UNAVAILABLE`, `DUPLICATE_REQUEST`, and `OTHER_OPERATIONAL_REASON`. Send an enum value only.

## 3. What cancellation JSON does Fleet accept and return?

Send `POST /api/v1/integrations/clinical1/dispatch-requests/{external_id}/cancel` with the same authentication and JSON headers as create. Use the original opaque `request_ref` exactly. The JSON body is at most 1024 bytes and accepts only the keys illustrated below. Keep the provider?s own cancellation operation identity and payload stable on retries. Fleet deduplicates cancellation by receipt and reference.

```json
{"request_ref":"edb706eb-774d-40ef-88a4-775b8c500001"}
```

```json
{"request_ref":"edb706eb-774d-40ef-88a4-775b8c500001","reason_code":"REQUEST_WITHDRAWN"}
```

HTTP 200 is final. `driver_notification` is `not_required` before assignment or `queued` when Fleet persisted an in-app alert.

```json
{"external_id":"b86e8074-6a47-4387-92cf-123456789001","status":"CANCELLED","driver_notification":"not_required"}
```

HTTP 202 means safe stop is pending. Unread or queued alerts do not establish that a driver has seen them.

```json
{"external_id":"b86e8074-6a47-4387-92cf-123456789001","status":"CANCELLATION_PENDING","driver_notification":"queued"}
```

HTTP 409 carries a stable code and disposition. Section 7 has both response examples. A missing required reason returns HTTP 422 with the following JSON when application debug is off.

```json
{"message":"A supported cancellation reason code is required."}
```

Malformed or unsupported fields return HTTP 422 with `{"message":"Invalid Clinic 1 cancellation request."}`. An unknown receipt returns HTTP 404. A temporary database failure returns HTTP 503.

## 4. How does HTTP 202 become final?

Retry the same cancellation endpoint with the same UUID, reference, and body. Treat only the matching `200 CANCELLED` as final. Fleet holds the vehicle and driver until the original assigned driver confirms a safe stop, including when new milestone actions are disabled. Fleet blocks boarding while cancellation is pending. It releases resources and finalizes cancellation in one transaction. No final cancellation webhook is sent. The provider status receiver?s pending-only `ARRIVED ? CANCELLED` branch does not replace HTTP reconciliation.

Proposed provider polling cadence for joint approval is 30 seconds, 2 minutes, 5 minutes, then every 5 minutes for 30 minutes total. Escalate at the agreed cutoff or immediately when a safe stop, driver contact, or delivery acknowledgement is uncertain. Keep the case open and retain the current transport state until reconciled. Respect `Retry-After` on HTTP 429. Fleet does not expire or automatically finalize the pending safe stop.

## 5. How will Fleet report boarding?

Fleet records only explicit boarding confirmation. The durable event is proposed for `POST /api/v1/integrations/vrds/webhooks/transport-events`. It uses the same signing scheme as status callbacks and must have its own provider-side verified route and ability. Persist the event idempotently against the known receipt, record the boarding time, and disable cancellation in the provider interface. Preserve Fleet?s authoritative response if a cancellation was already pending when the event arrived.

```json
{"event_id":"f26a568d-691a-4945-876e-123456789002","external_id":"b86e8074-6a47-4387-92cf-123456789001","event_type":"PATIENT_BOARDED","boarded_at":"2026-12-06T01:02:03+00:00"}
```

The proposed acknowledgement is HTTP 200 for the initial event and identical retries.

```json
{"success":true,"data":{"event_type":"PATIENT_BOARDED","event_id":"f26a568d-691a-4945-876e-123456789002"},"request_id":"synthetic-provider-request"}
```

Fleet enforces the boarding restriction immediately. `CLINICAL1_LIFECYCLE_DELIVERY_APPROVED` and `CLINICAL1_BOARDING_DELIVERY_APPROVED` must be enabled together. If only one is true, Fleet sends no status event and blocks new Clinic 1 assignments, dispatches and trip starts, while active trips, safe stops and cancellation stay available. A captured boarding event holds `COMPLETED` until it is acknowledged, or until a failed delivery attempt is reconciled with verified provider evidence. An untried boarding event cannot be reconciled. The existing status endpoint has no boarding schema. Agree and test the proposed endpoint before enabling any operational delivery.

## 6. When is the reason required?

| Fleet state | Cancellation with the gate enabled |
| --- | --- |
| Receipt only, pending or approved reservation with no assignment or dispatch | Reason optional. Eligible cancellation returns 200. |
| Driver or vehicle assigned or a pending/assigned dispatch exists | Reason required. Fleet must persist the original driver?s notification before acknowledging 200. Otherwise manual review is required. |
| En route to pickup or arrived at pickup before boarding | Reason required. Even an acknowledged pickup `ARRIVED` is eligible. Expect 202 and a driver-confirmed safe stop. |
| Boarded, travelling to the destination, or completed | 409 `BLOCKED`. Fleet preserves the active or final transport. |

## 7. How does Fleet distinguish a block from manual review?

HTTP 409 `BLOCKED`

```json
{"code":"PATIENT_BOARDED","disposition":"BLOCKED","message":"Cancellation is unavailable after boarding or completion.","external_id":"b86e8074-6a47-4387-92cf-123456789001"}
```

HTTP 409 `REVIEW_REQUIRED`

```json
{"code":"WEBHOOK_DELIVERY_UNCERTAIN","disposition":"REVIEW_REQUIRED","message":"An in-flight or unconfirmed callback requires manual cancellation reconciliation.","external_id":"b86e8074-6a47-4387-92cf-123456789001"}
```

| Code | Disposition | Meaning |
| --- | --- | --- |
| `CANCELLATION_DISABLED` | `BLOCKED` | Use the approved manual process. |
| `REQUEST_IDENTITY_CONFLICT` | `BLOCKED` | The original reference does not match. |
| `PATIENT_BOARDED` | `BLOCKED` | Boarding is recorded. |
| `TRANSPORT_COMPLETED` | `BLOCKED` | Transport is complete. |
| `TRANSPORT_CHANGED` | `REVIEW_REQUIRED` | Concurrent changes prevented Fleet from resolving current linkage. Retry the original request. |
| `ARCHIVED_TRANSPORT` | `REVIEW_REQUIRED` | Dispatcher must review the archived record. |
| `TRANSPORT_STATE_CONFLICT` | `REVIEW_REQUIRED` | Dispatcher must reconcile the Fleet state. |
| `SAFE_STOP_WORKFLOW_REQUIRED` | `REVIEW_REQUIRED` | New en-route cancellation requires the approved safe-stop workflow. |
| `WEBHOOK_DELIVERY_UNCERTAIN` | `REVIEW_REQUIRED` | Resolve an in-flight claim or an unacknowledged attempted callback. |
| `DRIVER_NOTIFICATION_UNAVAILABLE` | `REVIEW_REQUIRED` | Fleet could not persist the original driver?s alert. Escalate to the dispatcher. |

The UUID is included for conflicts that confirm the authenticated receipt/reference match. The disabled, identity-conflict, and unresolved concurrent-change responses omit it. Keep the provider transport state intact on 409. Display the safe message and use the code and disposition for application logic.

## 8. How should retries work?

Retry the original create body and `Idempotency-Key` after transport errors or lost acknowledgements. Identical retries return the existing UUID. A retry never creates a reservation. Retry a cancellation with the same UUID, reference, and body. A pending retry returns 202 until safe stop, then returns 200 consistently. Correct a 422 before retrying. Follow the manual review path for unresolved 409s. Never generate a new request reference to recover a lost response.

## 9. What if creation or a callback is in flight?

If the original create may have reached Fleet, persist cancellation intent locally, reconcile create using the original body, reference, and key, and cancel against the recovered UUID. If an outbound `DISPATCHED` or `ARRIVED` claim wins the race with cancellation, Fleet returns 409 while acknowledgement is uncertain. Resolve the same signed event through retry or verified reconciliation. Retry cancellation after resolution. If cancellation wins, Fleet prevents later claims and boarding. An acknowledged pickup arrival by itself does not block cancellation.

## Status callbacks and signing

Fleet queues `ACCEPTED` on explicit approval, `DISPATCHED` on confirmed departure towards pickup, `ARRIVED` on confirmed arrival at pickup, and `COMPLETED` only after separately confirmed safe delivery at the external destination. Assignment, boarding and destination arrival have no status callback. Each event is recorded with its source transaction and requires its durable predecessor. Historical trips with missing confirmation or events require operator review. Fleet holds a persisted legacy departure event for review if there is no explicit pickup-departure confirmation.

```json
{"event_id":"f26a568d-691a-4945-876e-123456789001","external_id":"b86e8074-6a47-4387-92cf-123456789001","status":"ARRIVED"}
```

The three keys are required for every status Fleet queues. Substitute `ACCEPTED`, `DISPATCHED`, `ARRIVED`, or `COMPLETED` as applicable. Each event has a distinct stable UUID. Fleet expects HTTP 200 with `{"success":true,"data":{"status":"ARRIVED"},"request_id":"synthetic-provider-request"}` for the shown callback. The status in the acknowledgement must exactly match.

Send to `https://patientaccess.djnrmhs.com/api/v1/integrations/vrds/webhooks/dispatch-status` with `X-Partner-Code: vrds`, `X-Integration-Key`, `X-Webhook-Timestamp` (Unix seconds), `X-Webhook-Signature`, `Content-Type: application/json`, and `Accept: application/json`. The signature is lowercase hexadecimal HMAC-SHA256 over the timestamp, a literal `.`, and the exact stored JSON bytes, using the signing secret. Send no `Authorization` header. Fleet requires HTTPS and rejects redirects. Verify the signature before parsing and deduplicate by event UUID. Preserve the payload and event UUID on retry and sign again with a fresh timestamp.

Fleet retries connection errors, 408, 429, and 5xx at 30, 120, 600, and 1800 seconds, up to five attempts. Permanent failures and exhausted attempts hold later events for the receipt. Use `php artisan clinical1:deliver-status --inspect --no-interaction` to inspect failed events and `php artisan clinical1:deliver-status --diagnose --no-interaction` to list flag conflicts and the reason each undelivered event is held. The command exits non-zero when the approvals conflict. Reconcile only with evidence of the exact provider acknowledgement using `--reconcile-acknowledged=<event-uuid> --confirmed-status=<status-or-BOARDING> --evidence-ref=<opaque-change-reference>`. Pending or cancelled receipts remain protected. There is no scheduled delivery in this release.

## Copy-paste handoff for the Clinic 1 developer

Please keep the live connection receipt-only at `https://fleet.djnrmhs.com/api/v1/integrations/clinical1`. Fleet will provide the approved location catalog. Send the exact case-sensitive `location_refs.origin` and `location_refs.destination`, with exactly one `OUTSIDE` zone. Use one stable request reference and idempotency key on create and every create retry. If the create acknowledgement is lost, retain cancellation intent, recover the Fleet UUID with an identical create retry, then submit cancellation against that UUID.

Send `reason_code` when a driver or vehicle is assigned or a dispatch exists. The values are `REQUEST_WITHDRAWN`, `PATIENT_UNAVAILABLE`, `DUPLICATE_REQUEST`, and `OTHER_OPERATIONAL_REASON`. Only HTTP 200 `CANCELLED` is final. Persist HTTP 202 `CANCELLATION_PENDING` and retry the same request until resolved. Read the 409 `code` and `disposition`, preserve the current transport state, and send review cases to the dispatcher. After `ARRIVED`, cancellation remains available until boarding.

Please review a separate signed `/api/v1/integrations/vrds/webhooks/transport-events` receiver for `PATIENT_BOARDED`. It should persist the event UUID and timestamp once, return the same 200 acknowledgement on replays, and disable cancellation in your UI. Fleet will enforce the same rule independently. We should jointly test the four signed transport statuses, the proposed boarding event, pending safe stop and retry behavior, and the exact payloads above before asking hospital operations and privacy teams for activation approval.

## Activation prerequisites

Confirm the deployed provider revision, agree on boarding and polling, verify the exception and safe-stop workflows with the dispatch team, obtain hospital operations and privacy approval, approve both directional facility records and qualifying vehicle capability records, and jointly verify successful and failed deliveries in isolation. Production continues to use the [receipt-only settings and HostForge runbook](CLINICAL1-CONFIRMED-RELEASE-RUNBOOK.md).
