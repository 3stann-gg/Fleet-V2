# Clinic 1 patient transport integration

For Phase 3A operational mapping, the Phase 4A status client, and staging instructions, see the [staging runbook](CLINICAL1-STAGING-RUNBOOK.md).

## Phase 1 audit

| Source reviewed | Revision |
| --- | --- |
| Fleet worktree base, `fix/integration-https-proxy` | `eba1daa834cae6281084dfb9a9e80ceeddc59aac` |
| Fleet GitHub HEAD observed during the audit. Its diff from the worktree base contains the Finance changes | `2e06cf0958d64dcfe4f1f7f8039b1b3d0ece4087` |
| Clinic 1 Patient Care `HEAD` inspected from a Git clone | `04dd28d7da075d088d717d6760dad5adf91049f9` |

Fleet reservations, dispatch assignment, and trip logs have separate controllers, authorization, and lifecycle rules. LOG1 and LOG2 expose authenticated status reads. Clinical 2’s working changes use an outbound read client and preview. Finance’s working changes use an outbound budget client. The Clinic 1 receiver uses its own API, key configuration, inbox, and preview permission. The worktree branches from the checked-out Fleet commit to keep the ongoing Finance and Clinical 2 changes isolated.

Fleet’s pre-trip checklist records stretcher, wheelchair, and oxygen checks. Those fields do not establish verified vehicle capabilities. Route codes are not confirmed pickup or drop-off locations. The preview flags requests between on-site codes as possible internal transfers and flags `OUTSIDE` as incomplete. Staff use existing manual dispatch and emergency escalation procedures.

## Clinic 1 to Fleet

Clinic 1’s `HttpPartnerClient` appends relative paths to the VRDS partner base URL, sends JSON with `Accept: application/json` and `Content-Type: application/json`, and sets `Authorization: Bearer <token>`, `Idempotency-Key`, and `X-Request-ID`. Its connection and total request timeouts are 5 and 15 seconds.

- `POST /dispatch-requests` sends `request_ref`, `priority`, `pickup_zone`, `destination_zone`, `needs`, and `passenger_count`. The provider generates a partner-specific opaque UUID for `request_ref`. Priorities are `EMERGENCY`, `URGENT`, and `ROUTINE`. Zones are `ER`, `WARD`, `MAIN_ENTRANCE`, and `OUTSIDE`. `needs` contains any of the boolean `stretcher_required`, `oxygen_support`, and `wheelchair` flags, or an empty JSON array. The source input allows 1–20 passengers and defaults a missing or null count to 1 before transmission.
- Create success is a 2xx with top-level `external_id` and `status`. The outbox requires a nonblank string `external_id` and stores it unchanged on the transport row. It recognizes `REQUESTED` and `ACCEPTED` after uppercasing and falls back to `ACCEPTED` for missing or unrecognized statuses. Fleet always returns an explicit `REQUESTED` for receipt.
- `POST /dispatch-requests/{external_id}/cancel` URL-encodes the stored external ID and sends only `request_ref`. Clinic 1 records the local cancellation first and queues it when it has an external ID. If local cancellation happened before the create was sent, the job can stop without sending it. If the create response arrives after local cancellation, the job queues a cancellation with the returned ID. The cancellation client treats any 2xx as delivery and does not interpret its body.
- The queue reuses its persisted SHA-256 idempotency key derived from partner ID, entity type, entity ID, and version, with version 1 as the default. Each attempt has a fresh UUID request ID. Failed deliveries start at a 30-second retry delay, double to a one-hour cap, and dead-letter at 8 attempts by default. Laravel validation exceptions inside the job dead-letter immediately. HTTP errors including 4xx follow the normal retry path. A malformed 2xx create response is also retried.

Provider source at the audited revision. [Routes](https://github.com/kairveb/patientcare/blob/04dd28d7da075d088d717d6760dad5adf91049f9/routes/api.php) · [Configuration](https://github.com/kairveb/patientcare/blob/04dd28d7da075d088d717d6760dad5adf91049f9/config/integrations.php) · [Transport service](https://github.com/kairveb/patientcare/blob/04dd28d7da075d088d717d6760dad5adf91049f9/app/Services/TransportRequestService.php) · [Payload factory](https://github.com/kairveb/patientcare/blob/04dd28d7da075d088d717d6760dad5adf91049f9/app/Services/IntegrationPayloadFactory.php) · [HTTP client](https://github.com/kairveb/patientcare/blob/04dd28d7da075d088d717d6760dad5adf91049f9/app/Services/HttpPartnerClient.php) · [Outbox service](https://github.com/kairveb/patientcare/blob/04dd28d7da075d088d717d6760dad5adf91049f9/app/Services/IntegrationOutboxService.php) · [Delivery job](https://github.com/kairveb/patientcare/blob/04dd28d7da075d088d717d6760dad5adf91049f9/app/Jobs/DeliverIntegrationOutbox.php)

## Fleet receipt and preview

Set the provider’s VRDS base URL to the approved Fleet HTTPS origin plus `/api/v1/integrations/clinical1` when an isolated staging test has been approved.

| Method and Fleet path | Behavior |
| --- | --- |
| `POST /api/v1/integrations/clinical1/dispatch-requests` | `201` with `{"external_id":"<Fleet UUID>","status":"REQUESTED"}`. Identical retries return `200` and the same JSON. |
| `POST /api/v1/integrations/clinical1/dispatch-requests/{external_id}/cancel` | For a valid Fleet UUID, authenticated requests return `409` with no state change. |
| `GET /reservation/clinical1-transport` | Paginated review list for Fleet managers and dispatchers with `reservations.clinical1_transport.view`. |
| `GET /reservation/clinical1-transport/{external_id}` | Detail view with provider priority, zones, needs, passenger count, status, received time, and manual review context. |

Fleet allows a nonblank opaque reference of up to 191 characters without control characters, retains its exact case and whitespace, and hashes its exact bytes for uniqueness. The request body is a JSON object, limited to 4 KiB. The receiver accepts an omitted `needs`, `[]`, or `{}` as an empty needs collection. Named needs must be JSON booleans and passenger count must be a JSON integer. Unsupported zones, unknown fields at either level, query parameters, and invalid bodies or headers are rejected. Fleet uses only allowlisted operational data and generated metadata in its dedicated inbox. It stores digests of the idempotency key, reference, and canonical payload for comparison. `X-Request-ID` is accepted as a tracing header from the provider and is not persisted or used for deduplication.

`Idempotency-Key` accepts 1–191 characters from letters, digits, dots, underscores, colons, and hyphens. Use the same key and reference on retries. Reusing either with a different key, reference, or payload returns `409`. Field order has no effect. A unique index for each identity and a transactional insert make the database decide concurrent winners. API errors include `404` when disabled, `400` for insecure transport, `401` for missing or invalid credentials, `413` for oversized bodies, `415` for non-JSON requests, `422` for invalid input, `429` with `Retry-After` for rate limits, and `503` for temporary storage or authentication-service failures. A receipt leaves every reservation, vehicle assignment, dispatch, and trip under its existing workflow.

### Fleet configuration and credential exchange

| Variable | Default and use |
| --- | --- |
| `CLINICAL1_INTEGRATION_ENABLED` | `false`. Master switch for inbound and preview. |
| `CLINICAL1_INBOUND_ENABLED` | `false`. Enables the inbound routes when the master switch is on. |
| `CLINICAL1_PREVIEW_ENABLED` | `false`. Enables the permission-gated preview when the master switch is on. |
| `CLINICAL1_INBOUND_KEYS` | `{}`. JSON keyring indexed by key ID. Each entry contains lowercase SHA-256 `digest`, integer Unix `expires_at`, and boolean `revoked`. |
| `CLINICAL1_INBOUND_TRUSTED_PROXIES` | Empty. For TLS termination, list explicit IPs or non-wildcard CIDRs of Fleet’s direct peers. They must replace forwarded scheme headers. Direct HTTPS also works. |
| `CLINICAL1_VERIFIED_ZONES`, `CLINICAL1_VERIFIED_VEHICLES` | `{}`. Approved facility mappings and vehicle verification for read-only review. |
| `CLINICAL1_STATUS_WEBHOOK_ENABLED` | `false`. Gates the standalone status client. |
| `CLINICAL1_API_BASE_URL`, `CLINICAL1_WEBHOOK_API_KEY`, `CLINICAL1_WEBHOOK_SIGNING_SECRET` | Empty. Provider HTTPS origin, webhook API key, and distinct HMAC signing secret. |

Generate a fresh 32-byte random secret in an approved secret manager and encode it as lowercase hex or unpadded base64url. Pick an ID with the `clinical1_` prefix and a 1–54 character suffix of letters, digits, underscores, or hyphens. Store the lowercase SHA-256 digest of the **encoded secret alone** in the Fleet keyring, with an approved expiration and `revoked: false`. Exchange `<key-id>.<encoded-secret>` through the approved secret-sharing channel. Clinic 1 stores it as the VRDS outbound token. The audited provider initializes it from `INTEGRATION_VRDS_OUTBOUND_TOKEN` during partner setup and supports updating the persisted token via its partner rotation command. Keep credentials out of the repo, shell arguments, application logs, and tickets.

To rotate, add the replacement digest under a new ID, refresh Fleet’s cached configuration across instances, and switch the provider’s persisted token. After the provider confirms the switch, mark the previous key revoked or remove it, then refresh config again. For immediate shutdown, disable inbound or the master switch and refresh config. Use a shared atomic cache across Fleet instances for the rate limits of 30 failed/unauthenticated requests per minute per direct peer and 60 authenticated requests per minute across the integration.

## Fleet to Clinic 1 status webhook

The provider exposes `POST /api/v1/integrations/vrds/webhooks/dispatch-status` with a 30-request-per-minute route limit. The VRDS partner must be active and authorized for `dispatch-status`. Send these headers with the JSON request.

- `X-Partner-Code: vrds` and `X-Integration-Key` containing the provider-issued webhook API key. The provider compares it against its stored password hash.
- `X-Webhook-Timestamp` containing decimal Unix epoch seconds. The default absolute clock tolerance is 300 seconds, configurable by `INTEGRATION_WEBHOOK_TOLERANCE_SECONDS`.
- `X-Webhook-Signature` containing the 64-character hex HMAC-SHA256 of the timestamp header text, a literal dot, and the exact transmitted raw body bytes, using the provider-configured signing secret. The server normalizes signature hex case. Sign the exact serialized JSON that gets sent. There is no JSON canonicalization step.
- Bearer authorization and authenticated user sessions are rejected. A JSON body `event_id` remains required even when an `X-Event-Id` header is present.

Body fields are `event_id` and `external_id` (required strings of up to 191 characters, with additional byte-length checks), `status` (required string up to 20 characters, uppercased by the service), `vehicle_ref` (optional nullable string up to 191 characters), and `eta_at` (optional nullable date). A successful response has `success: true`, `data.status`, and a provider-generated `request_id`.

The provider uses a unique partner and event-ID pair to replay the original recorded status and body, then adds the current request ID. Event deduplication prefers `X-Event-Id` when present and otherwise uses the signed body’s `event_id`. It does not compare payloads for duplicate event IDs. For Phase 3, coordinate a signed-body event identity with the provider and preserve the same event ID across retries. An unknown `external_id` returns `404`; an unsupported status returns `422`; a forbidden transition returns `409`. Repeating the current status is allowed and can update vehicle or ETA details.

Allowed lifecycle progression is `REQUESTED → ACCEPTED → DISPATCHED → ARRIVED → COMPLETED`. The provider also permits `CANCELLED` from `REQUESTED`, `ACCEPTED`, and `DISPATCHED`. `COMPLETED` and `CANCELLED` are terminal. The Phase 4A client has no delivery trigger, worker, or scheduler.

Provider source at the audited revision. [Signature middleware](https://github.com/kairveb/patientcare/blob/04dd28d7da075d088d717d6760dad5adf91049f9/app/Http/Middleware/VerifyIntegrationWebhookSignature.php) · [Webhook controller](https://github.com/kairveb/patientcare/blob/04dd28d7da075d088d717d6760dad5adf91049f9/app/Http/Controllers/Api/V1/IntegrationWebhookController.php) · [VRDS integration tests](https://github.com/kairveb/patientcare/blob/04dd28d7da075d088d717d6760dad5adf91049f9/tests/Feature/VRDSTransportIntegrationTest.php)

## Phase 3 gates

1. Confirm a non-production HTTPS endpoint, VRDS live-mode configuration within the provider’s staging environment, partner activity, test credentials, and synthetic end-to-end delivery with a retry returning the original Fleet external ID.
2. Agree on the provider’s expected cancellation acknowledgement and retry behavior. Define ownership and handling before assignment, after assignment, and during a trip, including how provider cancellations are reconciled with Fleet’s manual process.
3. Confirm zone mapping, outside address handling, unsupported or internal transfers, and the source of verified vehicle and operator capabilities. Keep clinical priority and emergency escalation with the existing owners.
4. Confirm webhook credentials and exact status ownership, the first emitted transition, timestamp clocks, event identity, replay semantics, and staging lifecycle tests. Agree on inbox retention and access review before enabling any live traffic.
