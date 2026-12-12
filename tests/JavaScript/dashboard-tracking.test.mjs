import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const source = readFileSync(new URL("../../public/assets/js/dashboard/dashboard.js", import.meta.url), "utf8");

/**
 * Load the real dashboard script against a minimal DOM with a ready map, then load
 * vehicle markers once. No network is used.
 */
async function loadMarkersAs(dashboardPermissions) {
    const requests = [];
    const inertElement = new Proxy({}, { get: () => () => null });
    const context = vm.createContext({
        console: { error() {}, warn() {}, log() {} },
        setTimeout: () => 0,
        clearTimeout() {},
        setInterval: () => 0,
        clearInterval() {},
        window: { FLEET_RBAC: { dashboard: dashboardPermissions }, addEventListener() {}, setTimeout: () => 0 },
        document: {
            hidden: false,
            documentElement: { dataset: {} },
            readyState: "loading",
            addEventListener() {},
            getElementById: () => null,
            querySelector: () => null,
            querySelectorAll: () => [],
            createElement: () => inertElement,
        },
        fetch: async (url) => {
            requests.push(String(url));
            return { ok: true, status: 200, json: async () => ({ vehicles: [] }) };
        },
    });

    vm.runInContext(source, context);
    context.window.FLEET_RBAC = { dashboard: dashboardPermissions };
    vm.runInContext(
        "L = { layerGroup: () => ({ addTo() { return this; }, clearLayers() {} }), marker: () => ({}) };" +
            "dashboardFleetMap = { addLayer() {}, hasLayer() { return false; } };",
        context,
    );
    await vm.runInContext("loadDashboardVehicleMarkers()", context);

    return requests;
}

test("a role without tracking access never requests live vehicle positions", async () => {
    const requests = await loadMarkersAs({ role: "department_head", canViewVehicleTracking: false });

    assert.deepEqual(requests, []);
});

test("a dashboard without the tracking flag fails closed", async () => {
    const requests = await loadMarkersAs({ role: "department_head" });

    assert.deepEqual(requests, []);
});

test("a role with tracking access still loads live vehicle positions", async () => {
    const requests = await loadMarkersAs({ role: "fleet_manager", canViewVehicleTracking: true });

    assert.deepEqual(requests, ["/tracking/vehicles"]);
});
