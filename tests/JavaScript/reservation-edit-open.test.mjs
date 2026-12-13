import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const source = readFileSync(new URL("../../public/assets/js/reservation/reservation-edit.js", import.meta.url), "utf8");

function field(extra = {}) {
    return { dataset: {}, value: "", disabled: false, closest: () => ({ hidden: false }), ...extra };
}

for (const role of ["dispatcher", "department_head"]) {
    test(`non-emergency edit setup does not throw for ${role}`, () => {
        const form = field({ dataset: { emergencyActive: "true", clinical1ReferenceBased: "true" } });
        const fields = {
            editReservationForm: form,
            editReservationType: field({ value: "patient_transfer" }),
            editReservationDate: field({ value: "2026-12-15" }),
            editReservationTime: field({ value: "10:00" }),
            editReservationPriority: field({ value: "routine" }),
            editReservationStatus: field({ value: "Approved" }),
            editReservationNumber: field(),
            editReservationVehicle: field(),
            editReservationDriver: field(),
        };
        const context = vm.createContext({
            window: { FleetRBAC: { getRole: () => role, hasPermission: () => true } },
            document: { getElementById: id => fields[id] ?? null, addEventListener() {} },
            isEmergencyReservationRequestType: () => false,
            reservationFormatDate: date => date.toISOString().slice(0, 10),
        });
        vm.runInContext(source, context);

        assert.doesNotThrow(() => vm.runInContext(
            "applyEditReservationEmergencyBehavior({ allowSameDay: true, maxAdvanceDays: 30 })",
            context,
        ));
        assert.equal(form.dataset.emergencyActive, undefined);
        assert.equal(form.dataset.clinical1ReferenceBased, "true");
        assert.equal(fields.editReservationStatus.disabled, true);
    });
}

test("clinical 1 reference flag is read from the row inside the edit form setup", () => {
    const setup = source.slice(source.indexOf("populateEditReservationForm = (row) => {"));
    assert.match(setup, /form\.dataset\.clinical1ReferenceBased = getRowData\(row, "clinical1ReferenceBased"\)/);
    assert.ok(
        setup.indexOf("form.dataset.clinical1ReferenceBased = getRowData")
            < setup.indexOf('form.dataset.clinical1ReferenceBased === "true"'),
        "the flag must be set before the request type lock reads it",
    );
});
