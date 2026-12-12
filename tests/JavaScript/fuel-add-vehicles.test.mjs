import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const source = readFileSync(new URL("../../public/assets/js/fuel/fuel-add.js", import.meta.url), "utf8");

function element(id) {
    return {
        id,
        value: "",
        placeholder: "",
        disabled: false,
        innerHTML: "",
        dataset: {},
        options: [],
        appendChild(child) {
            this.options.push(child);
        },
    };
}

function loadFuelAdd(vehicles, role = "maintenance") {
    const elements = Object.fromEntries(
        ["fuelVehicle", "fuelPlate", "fuelDriver", "fuelDriverId", "fuelType", "fuelCurrentFuel", "fuelTankCapacity", "fuelOdometer"]
            .map((id) => [id, element(id)]),
    );
    const context = vm.createContext({
        console,
        window: { FleetRBAC: { getRole: () => role } },
        document: {
            getElementById: (id) => elements[id] ?? null,
            createElement: () => ({ value: "", textContent: "" }),
            addEventListener() {},
            querySelector: () => null,
        },
        fetch: async () => ({ ok: true, json: async () => ({ vehicles }) }),
        showToast() {},
    });
    vm.runInContext(source, context);

    return { context, elements };
}

const assignedForMaintenance = {
    id: 7, brand: "Fuel", model: "Entry", vehicle_type: "Service Vehicle", powertrain_type: "diesel",
    fuel_type: "Diesel", plate_number: "MFE-1001", current_fuel: 10, tank_capacity: 100, current_odometer: 1000,
    has_assigned_driver: true, drivers: [],
};
const unassigned = { ...assignedForMaintenance, id: 8, plate_number: "MFE-1002", has_assigned_driver: false };
const electric = { ...assignedForMaintenance, id: 9, powertrain_type: "electric", fuel_type: "Electric" };

test("lists a vehicle with an assigned driver even when no driver details are sent", async () => {
    const { context, elements } = loadFuelAdd([assignedForMaintenance, unassigned, electric]);

    await vm.runInContext("loadFuelVehicles()", context);

    assert.deepEqual(elements.fuelVehicle.options.map((option) => String(option.value)), ["7"]);
});

test("shows that the assigned driver is recorded automatically without naming them", () => {
    const { context, elements } = loadFuelAdd([]);
    context.vehicle = assignedForMaintenance;

    vm.runInContext("populateFuelVehicleDetails(vehicle)", context);

    assert.equal(elements.fuelDriver.value, "Assigned driver (recorded automatically)");
    assert.equal(elements.fuelDriverId.value, "");
    assert.equal(elements.fuelDriverId.dataset.assignedDriverRecordedByServer, "true");
    assert.equal(elements.fuelPlate.value, "MFE-1001");

    context.vehicle = unassigned;
    vm.runInContext("populateFuelVehicleDetails(vehicle)", context);

    assert.equal(elements.fuelDriver.value, "No assigned driver");
    assert.equal(elements.fuelDriverId.dataset.assignedDriverRecordedByServer, undefined);
});

test("still fills the named driver for roles that receive driver details", () => {
    const { context, elements } = loadFuelAdd([]);
    context.vehicle = { ...assignedForMaintenance, drivers: [{ id: 3, first_name: "Ana", last_name: "Cruz" }] };

    vm.runInContext("populateFuelVehicleDetails(vehicle)", context);

    assert.equal(elements.fuelDriver.value, "Ana Cruz");
    assert.equal(String(elements.fuelDriverId.value), "3");
    assert.equal(elements.fuelDriverId.dataset.assignedDriverRecordedByServer, undefined);
});
