# Integration Architecture

[Back to index](README.md)

Everything in this document comes from the repository [RV]. No live integration request was made in Phase 7. Every integration flag **defaults to `false`**, and `phpunit.xml` and CI force the flags off.

```mermaid
flowchart LR
    subgraph Fleet[Fleet-V2]
      API[routes/api.php<br/>key-authenticated]
      SVC[Integration clients<br/>HTTPS only]
      DB[(Fleet DB<br/>link tables)]
    end
    LOG[HIMS Supply<br/>LOG1 deliveries / LOG2 supplier pickups] -- GET transport-status --> API
    SVC -- GET shipments, deliveries, supplier pickups --> LOG
    C1[Clinical 1<br/>patient access] -- POST dispatch-requests / cancel --> API
    SVC -- POST signed status webhooks --> C1
    SVC -- GET budgets; POST/PUT expenses --> FIN[Finance FMS]
    FIN -- GET signed evidence URL --> API
    SVC -- GET calculateRoute --> TT[TomTom Routing API]
    API --- DB
    SVC --- DB
```

## 1. Integration matrix

| | LOG1 (medical supply delivery) | LOG2 (supplier pickup) | Clinical 1 (VRDS patient transport) | Finance (budget + fuel expense) |
|---|---|---|---|---|
| **Purpose** | Book Fleet transport for HIMS supply deliveries | Book Fleet pickups at suppliers (ASN) | Receive patient-transport dispatch requests | Read the Fleet budget; submit fuel expenses with receipts |
| **System of record** | HIMS supply owns the delivery; Fleet owns the reservation and dispatch | HIMS owns the ASN; Fleet owns the transport | Clinical 1 owns the request; Fleet owns the dispatch | Finance owns the budget and posting; Fleet owns the fuel log |
| **Direction** | Fleet pulls deliveries and shipments; LOG1 pulls transport status from Fleet | Fleet polls supplier pickups; LOG2 pulls transport status | Clinical 1 pushes requests; Fleet pushes status webhooks | Fleet pulls budgets and pushes expenses; Finance pulls the evidence file |
| **Fleet → external endpoints** | `GET {LOG1_API_BASE_URL}/shipments`, `/shipments/{id}`, `/fleet/deliveries`. Origins pinned in `Log1DeliveryBooking`: production `supply.djnrmhs.com`, staging `supply-staging-hims2.hostforgeplatforms.com`. | `GET {LOG1_API_BASE_URL}/fleet/supplier-pickups`, `/fleet/supplier-pickups/{asn}` | `POST https://patientaccess.djnrmhs.com/api/v1/integrations/vrds/webhooks/dispatch-status` and `/transport-events` | `GET {FINANCE_API_BASE_URL}/api/v1/integrations/fleet/budgets`. Expense calls go to `https://hospital-fms-hospital-fms.hostforgeplatforms.com/api/v1/integrations/fleet/expenses`: `POST` submit, `PUT /{id}` correct, `POST /{id}/cancel`, `GET` status. |
| **External → Fleet endpoints** | `GET /api/v1/integrations/shipments/{shipmentId}/transport-status`, `GET /api/v1/integrations/deliveries/{deliveryId}/transport-status` (scope `transport:read`) | `GET /api/v1/integrations/supplier-pickups/{asn}/transport-status` (scope `supplier-pickups:read`, module `log2`) | `POST /api/v1/integrations/clinical1/dispatch-requests`, `POST …/{externalId}/cancel` (UUID) | `GET /api/v1/integrations/finance/evidence/{opaqueId}` (UUID, signed URL with expiry) |
| **Fleet authentication (outbound)** | `X-API-Key` (`LOG1_OUTBOUND_API_KEY`) | Same client and key | `X-Integration-Key`, `X-Webhook-Timestamp`, `X-Webhook-Signature` = HMAC-SHA256(`timestamp.body`); redirects disabled | `X-API-Key` (`FINANCE_OUTBOUND_API_KEY`, `FINANCE_EXPENSE_OUTBOUND_API_KEY`); HTTPS base URL validated against an allowlisted host |
| **External authentication (inbound)** | `X-API-Key` checked against the `LOG1_INBOUND_KEYS` digest map with `hash_equals`; per-key expiry and scopes; HTTPS required through trusted proxies (`LOG1_INBOUND_TRUSTED_PROXIES`) | Same, with `LOG2_SUPPLIER_PICKUP_INBOUND_KEYS` | `AuthenticateInboundRequest`: `Authorization: Bearer clinical1_<key-id>.<secret>`; SHA-256 digest compared with `hash_equals` against `CLINICAL1_INBOUND_KEYS`; expiry; HTTPS through trusted proxies (`CLINICAL1_INBOUND_TRUSTED_PROXIES`) | Laravel signed relative URL (`expires`, 64-hex `signature`), TTL `FINANCE_EXPENSE_EVIDENCE_URL_TTL_MINUTES` (30) |
| **Flags (default false)** | `LOG1_INTEGRATION_ENABLED`, `LOG1_DELIVERY_BOOKING_ENABLED` | `LOG2_SUPPLIER_PICKUPS_ENABLED`, `…_BOOKING_ENABLED`, `…_STATUS_ENABLED`, `…_POLLING_ENABLED` | `CLINICAL1_INTEGRATION_ENABLED` plus 9 sub-flags: inbound, preview, reservation creation, cancellation, status outbox, status webhook, transport milestones, lifecycle delivery approved, boarding delivery approved | `FINANCE_INTEGRATION_ENABLED`, `FINANCE_BUDGET_READ_ENABLED`, `FINANCE_EXPENSE_WRITE_ENABLED`, plus the `FINANCE_EXPENSE_*` preparation, status, auto-sync and evidence flags |
| **Read / write** | Fleet only reads LOG1; LOG1 only reads Fleet status | Same | Clinical 1 writes Fleet receipts; Fleet writes webhooks | Budget is read-only; expense calls are writes to Finance |
| **Status synchronization** | Status is derived from the reservation and dispatch lifecycle timestamps (`IntegrationTransportStatusController`) | Same, plus `log2:supplier-pickups:poll` (scheduled, `onOneServer`, gated) | `clinical1_status_outbox` with ordered events; `clinical1:deliver-status` | `finance_expense_events` (provider sequence); `finance_expense_sync_checkpoints` |
| **Idempotency** | `log1_delivery_reservations` (`source`, `delivery_id`, `intent_digest`; `reservation_id` unique) | `supplier_pickup_reservations` (`delivery_key` unique, `reservation_id` unique) | `clinical1_dispatch_receipts`: unique `external_id`, `idempotency_digest`, `reference_digest`; outbox `event_id` unique | `finance_expenses.fleet_transaction_id` unique; operations unique on (`expense`, `revision`, `kind`); requests unique |
| **Privacy** | Status responses contain no driver or patient personal data. Registration identifiers are hidden from serialization. | Same | Receipts store digests, zone and location references, needs and passenger count; no patient name column | Receipts are scanned by ClamAV and stored privately (optionally AES-256-GCM in the database); the evidence URL is short-lived |
| **Failure behaviour** | Request budgets (`HimsRequestBudget`), bounded timeouts, typed `Log1ApiException`; the UI degrades | Poller back-off through the due interval | Retryable vs permanent webhook failures (`StatusWebhookFailure`) | `FinanceRequestBudget` (attempt counter and retry-after in the cache); error codes; Fleet operations continue |
| **Known limitations** | Disabled in production unless enabled by the owner; live behaviour not verified in Phase 7 | Same | Webhook delivery is kept disabled by the earlier runbooks until lifecycle ownership is complete | `FLEET_FUEL_BUDGET_CATEGORY` must be agreed with Finance; live behaviour not verified |

Existing detailed runbooks: `CLINICAL1-*.md` and `FINANCE-EXPENSE-RELEASE-RUNBOOK.md` at the repository root, and the Finance sections of `README.md`.

## 2. Clinical 2 status

Clinical 2 (biohazard transport preview) exists **only as uncommitted work in the original workspace** (`Fleet-System-main`, branch `fix/integration-https-proxy`). It is **not included** in the capstone corrections or in the Phase 8C release candidate. No runtime coverage of Clinical 2 is claimed.

**Phase 8C read-only inventory** (nothing was copied, staged or modified in the original workspace)
- **Scope:** a read-only preview of a provider's transport requests. It sends `X-API-Key`, caps responses at 64 KiB, makes at most 2 attempts, keeps a request budget of 30 per minute and a per-user page limit of 12 per minute, and sits behind `reservations.clinical2_transport.view` for Fleet Manager and Dispatcher. All `CLINICAL2_*` flags default to false, and `approved_origins` is empty. The provider contract is still provisional.
- **New files absent from `main` (22):**
  - `Clinical2IntegrationException`
  - `Clinical2TransportPreviewController`
  - `Clinical2HttpClient`, `Clinical2RequestBudget` and `Clinical2TransportRequestClient`
  - `Support/Clinical2TransportRequest`
  - the `reservation/clinical2-transport` view
  - `docs/integrations/clinical2/*` (8 files)
  - 4 browser test helpers and fixtures
  - `tests/Clinical2Fixture.php`, `Clinical2HttpClientTest` and `Clinical2TransportPreviewTest`
- **Clinical 2 changes inside 8 tracked files:**
  - `.env.example` flags
  - an `AppServiceProvider` HTTP client binding and rate limiter
  - one RBAC permission
  - a `clinical2` block in `config/services.php`
  - `phpunit.xml` flags forced off
  - a preview button in `reservation/index`
  - two `routes/web.php` routes
  - a refactor of one LOG1 browser test onto the shared helper
- **Stale Finance files in that workspace (must not be imported):**
  - Ten Finance files are identical to `main`.
  - `FinanceRequestBudget.php` is **older** than `main`, which added a scope.
  - The Finance parts of `.env.example`, `config/services.php` and `phpunit.xml` are older than `main`.

**Selective import proposal (needs separate approval; not started)**
1. Start a new branch from the committed candidate.
2. Copy only the 22 Clinical 2 files.
3. Apply only the Clinical 2 changes in the 8 tracked files, by hand.
4. Reject every Finance file and Finance change from that workspace.
5. Run the Clinical 2 feature and browser tests and the full suite.
6. Keep every flag off until the provider confirms the contract.

## 2A. Central Admin account integration status

**Not included in this release candidate.** Another session's work exists only locally. It lives in branch `release/central-admin-accounts-phase2b`, in worktree `Fleet-admin-release`: three commits on `ad3f634`, not pushed. A further uncommitted worktree, `Fleet-admin-accounts`, is also present. Phase 8C only read them.

**Design.** Fleet records a request. An Admin reviews and approves it. An authenticated callback creates one inactive dispatcher or maintenance user. The user activates the account through a link, then signs in with the existing login and e-mail two-factor code.

**Status.** That work's own release document reports **"Phase 3A blocked: provider corrections still required"**. The open issues are:
- pagination that follows off-origin links forwards the key;
- manual recovery loses approval correlation;
- retries are not immutable;
- role and department fallbacks are missing;
- ownership of the Core HR push is unconfirmed.

**Trial merge.** A trial merge against the candidate, written to the object store only with no ref or worktree changed, produced **one conflict**, in `bootstrap/app.php`. It is resolved by keeping both `dontFlash` lists (`activation_token`, plus `export_password` and `export_password_confirmation`) and both sets of exception callbacks. The branch also adds one migration (`admin_account_requests`) and touches the API routes, the login request, two-factor authentication and the LOG1 key middleware. Those parts need their own review and regression run.

**Owner decision.** Import the Admin integration only after the provider corrections, under separate approval.

## 3. Shared tables at integration boundaries

| Table | Touched by |
|---|---|
| `reservations`, `dispatch` | Fleet UI, LOG1/LOG2 booking and status, Clinical 1 creation and lifecycle |
| `route_plans` | Fleet UI, LOG2 confirmed pickup coordinates, Clinical 1 verified routes |
| `fuel_logs` | Fleet UI, Finance expense preparation (`source_fuel_log_id`) |
| `vehicles`, `drivers` | Fleet UI, Clinical 1 cancellation release |

Phases 1–6 kept these contracts: no status value, route name or API path was renamed. The LOG1, LOG2, Clinical 1 and Finance test suites pass in the baseline [TV].

## 4. External providers

| Provider | Use | Configuration | Notes |
|---|---|---|---|
| TomTom Routing | `TomTomRoutingService::calculateRoute` calls `https://api.tomtom.com/routing/1/calculateRoute/{locations}/json` with traffic and best-order options | `TOMTOM_API_KEY` | Server-side; rate-limited per user (`route-traffic` limiter); returns 502 on provider failure. Usage quota and pricing tier [PP]. |
| Browser routing fallback | `route-pipeline.js` uses public OSRM and Nominatim demo servers | none | Not production-grade; a known limitation |
| Gemini | `GeminiDispatchExplanationService` (text explanation only) | `GEMINI_API_KEY`, `GEMINI_MODEL` | **Disconnected**: no route or controller calls it |
| Google Maps | `config('services.google_maps.key')` | `GOOGLE_MAPS_API_KEY` | Configuration only; not analysed further here |

## 5. HTTPS and proxy trust

Laravel trusts `X-Forwarded-*` from any proxy (`bootstrap/app.php`, `trustProxies(at: '*')`). Integration middleware additionally checks the forwarded protocol against the per-integration trusted proxy lists, and can verify an `X-Fleet-HTTPS-Probe` header that matches `INTEGRATION_HTTPS_PROBE`. These checks were hardened in earlier work and were **not weakened** by the capstone phases [RV] [TV].

## 6. Dispatch decision support and route optimization

### 6.1 What Fleet uses to choose a vehicle and driver

```mermaid
flowchart TD
    A[Approved reservation] --> B{Deterministic eligibility<br/>ReservationAssignmentEligibilityService}
    B -- fails --> X[422: pair rejected]
    B -- passes --> C{Route plan Ready For Dispatch?}
    C -- no --> Y[Dispatch blocked]
    C -- yes --> D[Optional: rule-based recommendation<br/>flag FLEET_DISPATCH_RECOMMENDATIONS_ENABLED]
    D --> E[Dispatcher chooses manually]
    E --> F{Revalidate at dispatch time<br/>Phase 1B}
    F -- fails --> X
    F -- passes --> G[Dispatch created + audit log]
```

| Layer | What it does | Label |
|---|---|---|
| **Deterministic eligibility** (always on) | Driver available, license valid for the trip date, DL code matches the vehicle category, transmission (MT/AT) authorization, Professional license for ambulances, vehicle capabilities, vehicle-type qualification, schedule conflicts. Failures return HTTP 422. | [RV] [TV] |
| **Dispatch-time revalidation** (Phase 1B) | The same checks run again when the dispatch is created, even if the pair has not changed | [RV] [TV] |
| **Rule-based recommender** (Phase 2A/2A.1) | `DispatchRecommendationService` (`rule-based-v2`). It ranks only pairs that already pass eligibility. Endpoint `GET /dispatch/recommendation/{reservation}` returns **404 unless the flag is on**, requires the `create` and `viewCandidateComparison` dispatch policies plus `view` on the reservation, is rate-limited to 10 per minute per user, and is audit-logged. It returns at most 10 candidates. | [RV] [TV] |
| **Manual decision** | The recommendation is advisory. The dispatcher selects the pair, and that pair is revalidated. | [RV] [TV] |

### 6.2 Scoring (maximum 60 points)

| Factor | Max | Basis |
|---|---|---|
| Distance to pickup | 15 | Straight-line distance from GPS no older than 120 s to the pickup; 15 at 0 km down to 0 at ≥20 km |
| Current reservation assignment | 10 | 5 if the vehicle matches, 5 if the driver matches |
| Traffic-aware ETA | 15 | TomTom ETA (≤10) and delay ratio (≤5). **Only when `FLEET_DISPATCH_RECOMMENDATION_TRAFFIC_ENABLED` is on.** At most 3 TomTom requests, 5 s timeout. |
| Energy level | 10 | Fuel or battery %: 10 at ≥75, 8 at ≥50, 6 at ≥35, 3 at ≥20, otherwise 0 |
| Vehicle type for request | 5 | Patient or emergency: ambulance 5, others 3 (emergency 2). Non-patient: ambulance 3, others 5. |
| Maintenance outlook | 5 | 5 when not due, 3 when due soon |

With traffic disabled, the traffic factor reports `disabled` and contributes 0, so the **highest reachable score is 45 of 60**. Missing data (no fresh GPS, no pickup coordinates, unknown energy level) gives 0 points for that factor, with an explanation, instead of an error [RV] [TV].

### 6.3 What this is not

| Claim | Status |
|---|---|
| Trained machine-learning model | **Not implemented.** No dataset, training, model artifact or metrics exist. |
| Phase 2B.1 dataset readiness | The audit query `database/audits/dispatch_dataset_readiness_audit.sql` is prepared but **not executed**, so the dataset is unverified |
| Phase 2B.2 model training | **Deferred**; not started |
| Gemini | **Disconnected**; it does not choose and is not called |
| Autonomous dispatch | No. A human always makes the decision. |

Use "**rule-based decision support**", not "AI-trained", when describing this to the panel.

### 6.4 Route optimization

- `RoutePlanController` calls TomTom with traffic-aware routing and best-order waypoints. `RouteComparisonService` compares the result with the fixed-order route, using "estimated, not verified" wording [RV] [TV].
- A dispatch requires a route plan in `Ready For Dispatch` [RV] [TV].
- Planned-departure, proof, apply and save flows (`FLEET_ROUTE_PLANNED_*`) and provenance recording (`FLEET_ROUTE_PROVENANCE_RECORDING_ENABLED`) are disabled by default [RV].
- **Provider limits:** no alternative routes are requested. TomTom quota and availability are [PP]. The browser fallback relies on public demo servers.
