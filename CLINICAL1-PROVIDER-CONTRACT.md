# Clinic 1 provider contract

This contract is for joint review. The live integration remains in receipt-only mode. The provider audit used revision `04dd28d7da075d088d717d6760dad5adf91049f9`.

## Request external transport

Send `POST /api/v1/integrations/clinical1/dispatch-requests` with the existing Fleet Bearer credential, `Content-Type: application/json`, and one stable `Idempotency-Key`. The initial acknowledgement is HTTP 201 with `{"external_id":"<Fleet UUID>","status":"REQUESTED"}`. An identical retry returns the same JSON with HTTP 200.

The optional `location_refs` object has exactly two required strings, `origin` and `destination`. Each is 1?64 ASCII characters and matches `^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$`. Values are case-sensitive, distinct references from the Fleet-approved location catalog. Fleet resolves them to verified sites and facilities. Exactly one zone must be `OUTSIDE` before Fleet can create a reservation. Both references and the direction must be approved. Legacy clients may omit `location_refs` and still receive receipts. Omission, an unverified location, or an internal move keeps reservation creation blocked.

Synthetic outbound transfer:

```json
{
  "request_ref": "edb706eb-774d-40ef-88a4-775b8c500001",
  "priority": "ROUTINE",
  "pickup_zone": "ER",
  "destination_zone": "OUTSIDE",
  "needs": {"wheelchair": true},
  "passenger_count": 2,
  "location_refs": {"origin": "clinic-er-pickup", "destination": "external-hospital-entry"}
}
```

Synthetic inbound pickup:

```json
{
  "request_ref": "edb706eb-774d-40ef-88a4-775b8c500002",
  "priority": "URGENT",
  "pickup_zone": "OUTSIDE",
  "destination_zone": "MAIN_ENTRANCE",
  "needs": {},
  "passenger_count": 1,
  "location_refs": {"origin": "external-approved-pickup", "destination": "clinic-main-entrance"}
}
```

Omit patient names, diagnoses, photographs, addresses, and coordinates. Do not reuse an idempotency key if meaningful request fields change.

## Cancel before boarding

Send `POST /api/v1/integrations/clinical1/dispatch-requests/{external_id}/cancel` with the Fleet receipt UUID and the existing inbound authentication. The body requires the original `request_ref` exactly. The only optional field is `reason_code`, which becomes required once a vehicle or driver is assigned or a dispatch exists.

```json
{"request_ref":"edb706eb-774d-40ef-88a4-775b8c500001"}
```

```json
{"request_ref":"edb706eb-774d-40ef-88a4-775b8c500001","reason_code":"REQUEST_WITHDRAWN"}
```

Accepted reason codes are `REQUEST_WITHDRAWN`, `PATIENT_UNAVAILABLE`, `DUPLICATE_REQUEST`, and `OTHER_OPERATIONAL_REASON`. Free text and other fields are rejected.

| HTTP status | JSON response | Provider action |
| --- | --- | --- |
| 200 | `{"external_id":"<Fleet UUID>","status":"CANCELLED","driver_notification":"not_required"}` or the same response with `"queued"` | Finalize local cancellation. Subsequent identical retries return the same final acknowledgement. |
| 202 | `{"external_id":"<Fleet UUID>","status":"CANCELLATION_PENDING","driver_notification":"queued"}` | Keep cancellation pending. Retry the same UUID, reference, and body. Fleet retains the vehicle, driver, and dispatch until the original driver confirms safe stop. |
| 409 | `{"message":"<Fleet conflict explanation>"}` | Preserve the transport state and reconcile with Fleet. This covers disabled cancellation, mismatch, boarding or completion, unavailable driver alert, and uncertain or already reported pickup arrival. |
| 422 | `{"message":"<Fleet validation explanation>"}` | Correct the body or missing reason. Retain the current disposition. |

`queued` means Fleet persisted an in-app notification. Driver acknowledgement and safe stop are separate. The HTTP cancellation acknowledgement is authoritative for provider-originated cancellation. Fleet preserves superseded outbox rows for reconciliation and does not send a duplicate cancellation webhook.

## Required provider changes

The audited provider sends only `request_ref`, sets its own request to cancelled before Fleet responds, treats any 2xx as success, and ignores the response body. Update it to send the reason when required, retain `202` as pending, finalize only on `200 CANCELLED`, and surface `409` for manual reconciliation. Use the same UUID and body when polling an unresolved cancellation.

`REQUESTED` acknowledges receipt. `ACCEPTED` means explicit Fleet approval. `ARRIVED` means actual arrival at pickup and depends on an acknowledged `DISPATCHED` predecessor. Agree on the exact source milestones for `DISPATCHED` and `COMPLETED` before delivery. The current provider status contract only permits completion after `ARRIVED`. Extend that contract to accept a Fleet-confirmed cancellation after pickup arrival and before boarding, while prohibiting it after boarding. Until both teams approve that change, Fleet returns 409 when pickup arrival has been reported or may have reached the provider.
