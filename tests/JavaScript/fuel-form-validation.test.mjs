import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const source = readFileSync(new URL("../../public/assets/js/fuel/fuel-modal.js", import.meta.url), "utf8");

function field(id, value = "") {
    return {
        id,
        value,
        dataset: {},
        required: false,
        errors: [],
        classList: { add() {}, remove() {} },
        parentElement: null,
        appendChild(child) {
            this.errors.push(child);
        },
        focus() {},
        addEventListener() {},
    };
}

/**
 * Validates the real Add Fuel form rules for a role without driver access: the vehicle's
 * driver ID is never sent to that role.
 */
function validateAddForm({ driverName, driverId = "", recordedByServer = false }) {
    const fields = {
        fuelNumber: field("fuelNumber", "FUEL-2026-12001"),
        fuelRefuelDate: field("fuelRefuelDate", "2026-12-12"),
        fuelVehicle: field("fuelVehicle", "1"),
        fuelDriver: field("fuelDriver", driverName),
        fuelDriverId: field("fuelDriverId", driverId),
        fuelType: field("fuelType", "Diesel"),
        fuelQuantity: field("fuelQuantity", "20.5"),
        fuelCostPerLiter: field("fuelCostPerLiter", "61.40"),
        fuelTotalCost: field("fuelTotalCost", "1258.70"),
        fuelOdometer: field("fuelOdometer", "12620"),
        fuelStation: field("fuelStation", ""),
        fuelReceipt: field("fuelReceipt", ""),
    };
    if (recordedByServer) {
        fields.fuelDriverId.dataset.assignedDriverRecordedByServer = "true";
    }
    const context = vm.createContext({
        console,
        window: { FleetRBAC: { getRole: () => "maintenance" } },
        document: {
            addEventListener() {},
            getElementById: (id) => fields[id] ?? null,
            createElement: () => ({ setAttribute() {}, style: {}, textContent: "" }),
        },
    });
    vm.runInContext(source, context);
    const form = { id: "fuelForm", querySelector: (selector) => fields[selector.slice(1)] ?? null, querySelectorAll: () => [] };

    return { valid: context.validateFuelForm(form), driverErrors: fields.fuelDriver.errors.map((error) => error.textContent) };
}

test("accepts a vehicle whose assigned driver the server records", () => {
    const result = validateAddForm({ driverName: "Assigned driver (recorded automatically)", recordedByServer: true });

    assert.equal(result.valid, true);
    assert.deepEqual(result.driverErrors, []);
});

test("still refuses a vehicle with no assigned driver", () => {
    const result = validateAddForm({ driverName: "No assigned driver" });

    assert.equal(result.valid, false);
    assert.deepEqual(result.driverErrors, ["The selected vehicle must have an assigned driver."]);
});

test("still accepts a driver ID chosen by a role with driver access", () => {
    assert.equal(validateAddForm({ driverName: "Synthetic Driver", driverId: "3" }).valid, true);
});
