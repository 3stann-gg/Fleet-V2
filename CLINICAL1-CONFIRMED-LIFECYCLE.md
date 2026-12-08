# Clinic 1 external transport and lifecycle handoff

The [final provider contract](CLINICAL1-PROVIDER-CONTRACT.md) defines the current milestones, cancellation responses, and delivery gates. This document records the earlier release decisions.

The provider contract describes vehicle transport to or from a site outside the requesting hospital campus. Internal ward, room, and department moves stay with Clinic 1. The patient is represented by the existing opaque reference.

## Proposed provider request

Keep the existing authentication, endpoint, UUID acknowledgement, stable idempotency key, and all current fields on `POST /api/v1/integrations/clinical1/dispatch-requests`. Add the optional `location_refs` object. The values below are synthetic references.

```json
{
  "request_ref": "6a1c8999-a3a9-4e3a-a965-3c410e976527",
  "priority": "ROUTINE",
  "pickup_zone": "ER",
  "destination_zone": "OUTSIDE",
  "needs": {"wheelchair": true},
  "passenger_count": 2,
  "location_refs": {
    "origin": "approved-er-pickup-point",
    "destination": "approved-external-destination"
  }
}
```

Exactly one zone must be `OUTSIDE` to create a Fleet reservation. An inbound pickup reverses the origin and destination and their zones. Both references must be from the approved location catalog and match their submitted zones. Each reference is 1?64 ASCII characters, beginning with a letter or number and continuing with letters, numbers, underscores, or hyphens. Keep references, zone codes, and needs stable on retry. Omit `location_refs` for legacy receipt-only integration. Existing keys and responses continue to work. An unrecognized reference, missing directional information, or internal transfer can be receipted for review, with reservation creation blocked. The provider should suppress internal requests before transmission.

Fleet owns `CLINICAL1_EXTERNAL_LOCATIONS`, a JSON object keyed by reference. Each value has an integer `facility_id`, a matching `zone` such as `ER` or `OUTSIDE`, and a stable `site_ref` for the actual campus or site. `CLINICAL1_VERIFIED_ROUTES` maps a directional `origin>destination` reference pair to the JSON literal `true`. Fleet requires distinct verified sites, distinct active records and endpoints, a complete verified address, and coordinates. External records must include the locality and region fields. Review geography and the actual pickup point before approving the map. The old zone-to-facility map still supports legacy preview.

For an external hospital, use its verified active Fleet Hospital Facility record. An external address without an existing facility record must be reviewed and registered by Fleet as a verified point before the provider uses its reference. Obtain the street and building or entrance, locality, applicable region and postal code, and country, plus verified coordinates through the approved address workflow. The transport API accepts only the opaque approved reference. Patient names, photos, diagnoses, free-text addresses, and coordinates belong outside this contract.

## Cancellation request and acknowledgement

The audited provider revision is `04dd28d7da075d088d717d6760dad5adf91049f9`, which matched the Clinic 1 GitHub default head during review. It sends `{"request_ref":"<opaque reference>"}` to `POST /api/v1/integrations/clinical1/dispatch-requests/{external_id}/cancel`. It currently marks its own request cancelled before Fleet acknowledges it and treats any successful response as final. The legacy body is enough for an unassigned transport. Propose this compatible body for assigned or dispatched transport:

```json
{"request_ref":"6a1c8999-a3a9-4e3a-a965-3c410e976527","reason_code":"REQUEST_WITHDRAWN"}
```

Use the receipt UUID in the URL and the exact original opaque provider request reference in the body. Agree on the reason catalog before activation. The proposed accepted codes are `REQUEST_WITHDRAWN`, `PATIENT_UNAVAILABLE`, `DUPLICATE_REQUEST`, and `OTHER_OPERATIONAL_REASON`. Fleet requires a code after assignment even if the vehicle has not moved. Free text is excluded.

- `200 {"external_id":"<Fleet UUID>","status":"CANCELLED","driver_notification":"not_required"}` confirms cancellation without an assigned driver. An assigned cancellation returns `"queued"` when Fleet stored the in-app alert.
- `202 {"external_id":"<Fleet UUID>","status":"CANCELLATION_PENDING","driver_notification":"queued"}` means the vehicle was en route and Fleet is waiting for the assigned driver to confirm a safe stop. Keep the provider request pending and retry using the same receipt UUID, reference, and reason. An identical retry returns the current acknowledgement, and repeats after cancellation return the same final result.
- `409` leaves Fleet operations unchanged or requires manual reconciliation. Treat this as a conflict, especially after boarding, completion, or an already reported pickup arrival. `422` means the request or required reason is invalid. Preserve operational state on all non-final responses.

Update the provider outbox so its local cancellation becomes final only after `200 CANCELLED`. It must understand `202` and route conflicts to an operator. The current provider status transition table must also allow cancellation after pickup arrival and before boarding if that state is to be supported once pickup arrival delivery starts.

Fleet records an unread in-app alert for the original assigned driver in the cancellation transaction. Driver access persists after the assignment is cleared. If the alert cannot be queued, the cancellation is blocked for dispatcher escalation. A queued alert is neither confirmed delivery nor a confirmed stop. An en-route vehicle keeps its assignment and readiness state until the original assigned driver confirms safe stop. Superseded undelivered outbox rows are retained for reconciliation. The cancellation acknowledgement is authoritative for this provider-originated operation, with no duplicate cancellation webhook.

## Fleet actions and provider statuses

- `REQUESTED` acknowledges receipt. `ACCEPTED` follows explicit approval of the linked Fleet reservation.
- Fleet's existing `En Route` means its trip-start action has been recorded. It does not establish which leg started. Hold `DISPATCHED` until both teams agree on its exact milestone.
- Use **Clinic 1 milestones** on the authorized dispatch screen or link from the Fleet receipt preview. Staff and the assigned driver can explicitly confirm actual arrival at pickup. Boarding is a second action, available only after pickup arrival and before cancellation. The assigned driver can confirm a safe stop after a pending cancellation. Each action writes a timestamp or disposition and an audit event.
- `ARRIVED` means pickup arrival only. A durable pickup event requires explicit confirmation plus a previously acknowledged `DISPATCHED` event. Fleet still uses its existing destination-arrival status internally and requires boarding before linked destination arrival or completion.
- Hold `COMPLETED` delivery until the provider confirms whether it requires destination arrival, completed handoff, and any additional proof. Patient boarding and safe stop are internal actions. They introduce no provider webhook statuses.

## Production preparation

The new settings `CLINICAL1_TRANSPORT_MILESTONES_ENABLED`, `CLINICAL1_CANCELLATION_ENABLED`, and `CLINICAL1_LIFECYCLE_DELIVERY_APPROVED` default to false. Keep reservation creation, outbox capture, and webhook delivery off until approvals. Intake and preview retain their deployed settings. The new additive migration is `2026_12_05_153737_add_clinical1_lifecycle_to_dispatch_receipts_table.php`. Apply it only in an approved rollout. Keep the lifecycle columns and records when rolling back application code.

Production vehicle IDs 1, 2, and 3 were reported with no recorded capabilities. A Fleet user with `vehicles.update` must physically verify each candidate, then open **Fleet ? Edit Vehicle ? Capabilities**. Select only the verified capabilities, save **Update Vehicle**, and confirm them under **View Vehicle**. The recognized capabilities are **Patient Transport**, **Stretcher Equipped**, **Oxygen Equipment Available**, and **Wheelchair Accessible**. Record independently verified passenger seating and matching capability slugs in `CLINICAL1_VERIFIED_VEHICLES` using the existing operational runbook. Readiness and capacity alone do not establish suitability.

Operational activation requires hospital operational and privacy approval, verified location and vehicle records, the provider's directional reference and cancellation changes, the precise `DISPATCHED` and `COMPLETED` milestones, agreed pickup-to-cancel transitions, approved in-app alert and safe-stop procedures, and approval of webhook credentials and delivery. No live provider endpoint is needed for these development checks.
