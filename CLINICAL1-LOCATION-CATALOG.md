# Clinic 1 shared location catalog

Fleet owns the location references. The entries below are naming candidates for review. Fleet will give Clinic 1 the approved reference, display label, zone, and allowed directions for each point. Keep Fleet facility IDs, source coordinates, addresses, and verification evidence in the Fleet operator copy.

## Candidate catalog and review template

Blank fields require confirmation from the facility owner and Fleet before the reference is shared. The internal labels identify the proposed point only. Verify the exact vehicle pickup or receiving point on site.

| Location reference | Fleet facility ID | Facility name | Exact pickup or receiving point | Address | Latitude | Longitude | Classification | Verification status |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| `DJNRMHS-ER-PICKUP` | | | | | | | Internal, `ER` | UNVERIFIED |
| `DJNRMHS-WARD-PICKUP` | | | | | | | Internal, `WARD` | UNVERIFIED |
| `DJNRMHS-MAIN-ENTRANCE` | | | | | | | Internal, `MAIN_ENTRANCE` | UNVERIFIED |
| `EXT-HOSP-{padded-facility-id}` | | | | | | | External hospital, `OUTSIDE` | UNVERIFIED |
| `EXT-LOC-{approved-location-id}` | | | | | | | Other external point, `OUTSIDE` | UNVERIFIED |

### Naming and transport rules

- Fleet accepts 1–64 ASCII characters, matching `^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$`. References are case-sensitive. The three proposed internal names fit this format.
- Use `EXT-HOSP-` followed by the positive Fleet facility ID in decimal, left-padded with zeros to at least three digits. Three digits is the proposed minimum width for a stable shared convention. Keep all digits for larger IDs. `EXT-LOC-` takes an approved identifier made up of letters, digits, underscores, or hyphens. Its suffix must be 1–56 characters. Replace all brace placeholders before sharing a reference.
- Every operational route has exactly one `OUTSIDE` endpoint. For a trip leaving the hospital, send the approved campus reference in `location_refs.origin` and the external reference in `location_refs.destination`. Reverse both references and both zones for an approved inbound trip. Fleet approves each direction separately. Internal moves and external-to-external trips remain ineligible.
- Use a distinct active Fleet facility record for each point used on a route. Verify the exact pickup or receiving point, the address, and its coordinates. External records also require city and province. Every point on the same physical campus uses the same `site_ref`. Fleet requires distinct facility IDs, site identities, and coordinate pairs across an operational route.
- An external address, including a non-hospital point, needs an approved Fleet facility record. A populated row in the database is only an inventory candidate. Fleet keeps unknown, incomplete, or unmapped references out of the allowlists.

### Send the two agreed references

Insert this object into the existing dispatch creation JSON after Fleet confirms both references and the direction. The submitted `pickup_zone` must match the origin mapping and `destination_zone` must match the destination mapping.

```json
{"location_refs":{"origin":"<approved-origin-reference>","destination":"<approved-destination-reference>"}}
```

Submit no addresses, coordinates, patient information, or internal transfers. Legacy receipts without `location_refs` continue to work for receipt-only intake. Fleet blocks operational reservation creation when the locations are missing, unknown, or ineligible. If a receipt was already submitted, an identical create retry must keep the original payload and key. Reconcile any location correction with Fleet.

## Fleet configuration templates

Use this shape after approval. The angle-bracket tokens represent approved values, and the two integer placeholders must become positive JSON numbers. Route values are JSON booleans. HostForge environment fields take the completed JSON object as the value, without the shell quotes shown here. Keep the current production settings in place during receipt-only rollout. For a new mapping, the empty value for each variable is `{}`.

```dotenv
CLINICAL1_EXTERNAL_LOCATIONS='{"DJNRMHS-ER-PICKUP":{"facility_id":<APPROVED_ER_FLEET_ID>,"zone":"ER","site_ref":"<APPROVED_CAMPUS_SITE_REF>"},"<APPROVED_EXTERNAL_REFERENCE>":{"facility_id":<APPROVED_EXTERNAL_FLEET_ID>,"zone":"OUTSIDE","site_ref":"<APPROVED_DISTINCT_EXTERNAL_SITE_REF>"}}'
CLINICAL1_VERIFIED_ZONES='{"ER":<APPROVED_ER_FLEET_ID>,"WARD":<APPROVED_WARD_FLEET_ID>,"MAIN_ENTRANCE":<APPROVED_MAIN_ENTRANCE_FLEET_ID>}'
CLINICAL1_VERIFIED_ROUTES='{"DJNRMHS-ER-PICKUP><APPROVED_EXTERNAL_REFERENCE>":true}'
CLINICAL1_VERIFIED_VEHICLES='{"<APPROVED_FLEET_VEHICLE_ID>":{"passenger_seats":<VERIFIED_PASSENGER_SEAT_COUNT>,"capabilities":["patient_transport"]}}'
```

- The key of an external-location entry is the exact reference. Its `zone` is one of `ER`, `WARD`, `MAIN_ENTRANCE`, or `OUTSIDE`. `facility_id` points to the approved record and `site_ref` is the nonblank physical site identifier. Fleet compares site identifiers without regard to case or surrounding whitespace.
- `CLINICAL1_VERIFIED_ZONES` is an optional on-site preview fallback for legacy receipts. Include only approved on-site zone IDs. Operational creation requires both explicit reference mappings and an exact `origin>destination` route key.
- The vehicle object key is the Fleet vehicle ID. Verify passenger seats apart from the driver’s seat, and verify qualifications and equipment against the intended use. `patient_transport` is required for every Clinic 1 trip. Add `stretcher_equipped`, `oxygen_equipment_available`, and `wheelchair_accessible` only when verified on that vehicle and recorded in Fleet. The vehicle must also satisfy Fleet capacity, readiness, and scheduling controls.

## Handoff to Clinic 1

Please continue receipt-only intake. Fleet is reviewing the proposed `DJNRMHS-ER-PICKUP`, `DJNRMHS-WARD-PICKUP`, `DJNRMHS-MAIN-ENTRANCE`, `EXT-HOSP-`, and `EXT-LOC-` references. We will send the approved references and directions after the pickup and receiving points are verified. Use the agreed values exactly in `location_refs.origin` and `location_refs.destination`, with exactly one `OUTSIDE` zone. Keep internal ward, room, and department transfers out of Fleet. [Full provider contract](CLINICAL1-PROVIDER-CONTRACT.md)
