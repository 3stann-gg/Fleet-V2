import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const source = readFileSync(new URL("../../public/assets/js/dashboard/dashboard.js", import.meta.url), "utf8");

/**
 * Loads the real dashboard script with a captured 10-second timer and a scripted fetch, so each
 * live tick can be run by hand. No network or real timer is used.
 */
function loadDashboard({ permissions = {}, respond }) {
    const requests = [];
    const elements = {};
    const timers = [];
    const inertElement = new Proxy({}, { get: () => () => null });
    const element = (id) => (elements[id] ??= { id, textContent: "unchanged", innerHTML: "", dataset: {}, classList: { toggle() {}, add() {}, remove() {} }, setAttribute() {}, querySelectorAll: () => [] });
    const document = {
        hidden: false,
        documentElement: { dataset: {} },
        readyState: "loading",
        addEventListener() {},
        getElementById: (id) => (id.startsWith("dashboardReady") ? element(id) : null),
        querySelector: () => null,
        querySelectorAll: () => [],
        createElement: () => inertElement,
    };
    const context = vm.createContext({
        console: { error() {}, warn() {}, log() {} },
        setTimeout: () => 0,
        clearTimeout() {},
        document,
        window: {
            FLEET_RBAC: { dashboard: permissions },
            addEventListener() {},
            setTimeout: () => 0,
            setInterval: (callback, ms) => {
                timers.push({ callback, ms });
                return timers.length;
            },
        },
        fetch: (url) => {
            requests.push(String(url));
            return respond(String(url), requests.length);
        },
    });
    vm.runInContext(source, context);
    vm.runInContext(
        "L = { layerGroup: () => ({ addTo() { return this; }, clearLayers() {} }), marker: () => ({}) };" +
            "dashboardFleetMap = { addLayer() {}, hasLayer() { return false; } };" +
            "startDashboardLiveUpdates();",
        context,
    );

    return { requests, elements, timers, document, tick: () => timers[0].callback() };
}

const ok = (body) => Promise.resolve({ ok: true, status: 200, json: async () => body });

test("polls every 10 seconds and starts only one timer", () => {
    const page = loadDashboard({ respond: () => ok({}) });

    assert.equal(page.timers.length, 1);
    assert.equal(page.timers[0].ms, 10000);
});

test("never starts a second refresh while one is still in flight", async () => {
    let release;
    const pending = new Promise((resolve) => { release = resolve; });
    const page = loadDashboard({ respond: () => pending });

    const first = page.tick();
    await page.tick();
    await page.tick();
    assert.deepEqual(page.requests, ["/dashboard/data"]);

    release({ ok: true, status: 200, json: async () => ({ ready_vehicles: 4 }) });
    await first;
    await page.tick();
    assert.deepEqual(page.requests, ["/dashboard/data", "/dashboard/data"]);
});

test("does not poll while the tab is hidden", async () => {
    const page = loadDashboard({ respond: () => ok({}) });
    page.document.hidden = true;

    await page.tick();

    assert.deepEqual(page.requests, []);
});

test("keeps the last values on a failed refresh and recovers on the next tick", async () => {
    const page = loadDashboard({
        respond: (url, count) => (count === 1
            ? Promise.reject(new TypeError("network down"))
            : count === 2
                ? Promise.resolve({ ok: false, status: 500, json: async () => ({ message: "Server error" }) })
                : ok({ ready_vehicles: 7 })),
    });

    await page.tick();
    await page.tick();
    assert.equal(page.elements.dashboardReadyVehicles?.textContent ?? "unchanged", "unchanged");

    await page.tick();
    assert.equal(page.elements.dashboardReadyVehicles.textContent, "7");
});

test("a role without tracking access refreshes only the dashboard data, never positions or analytics", async () => {
    const page = loadDashboard({ permissions: { canViewVehicleTracking: false }, respond: () => ok({ vehicles: [] }) });

    await page.tick();
    await page.tick();

    assert.deepEqual(page.requests, ["/dashboard/data", "/dashboard/data"]);
    assert.ok(page.requests.every((url) => !url.includes("analytics")));
});

test("a role with tracking access refreshes positions alongside the dashboard data", async () => {
    const page = loadDashboard({ permissions: { canViewVehicleTracking: true }, respond: () => ok({ vehicles: [] }) });

    await page.tick();

    assert.deepEqual([...page.requests].sort(), ["/dashboard/data", "/tracking/vehicles"]);
});
