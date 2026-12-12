import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const store = readFileSync(new URL("../../public/assets/js/settings/settings-store.js", import.meta.url), "utf8");
const settings = readFileSync(new URL("../../public/assets/js/settings/settings.js", import.meta.url), "utf8");
const maintenanceAdd = readFileSync(new URL("../../public/assets/js/maintenance/maintenance-add.js", import.meta.url), "utf8");
const CATALOG_URL = "https://fleet.test/settings/maintenance-catalog";

function escapeHtml(value) {
    return String(value).replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;");
}

function element(id, dataset = {}) {
    return {
        id,
        dataset,
        rows: [],
        hidden: false,
        textContent: "",
        set innerHTML(value) {
            this.rows = [];
            this._html = value;
        },
        get innerHTML() {
            return this._html ?? "";
        },
        appendChild(child) {
            this.rows.push(child);
        },
        addEventListener() {},
    };
}

function createDocument(elements) {
    return {
        readyState: "loading",
        addEventListener() {},
        getElementById: (id) => elements[id] ?? null,
        querySelector: (selector) => (selector === 'meta[name="csrf-token"]' ? { getAttribute: () => "csrf-token-value" } : null),
        createElement: () => {
            let html = "";
            return {
                set textContent(value) {
                    html = escapeHtml(value);
                },
                set innerHTML(value) {
                    html = value;
                },
                get innerHTML() {
                    return html;
                },
                appendChild() {},
            };
        },
        documentElement: { dataset: {}, setAttribute() {}, classList: { add() {}, remove() {}, toggle() {} } },
    };
}

/** Loads the real Settings scripts with a fake page; withUrl mirrors a holder of the new permission. */
function loadSettings({ withUrl = true, response }) {
    const dataset = withUrl ? { updateUrl: CATALOG_URL } : {};
    const elements = {
        maintenanceServiceTypesTableBody: element("maintenanceServiceTypesTableBody", { ...dataset }),
        maintenanceProvidersTableBody: element("maintenanceProvidersTableBody", { ...dataset }),
        settingsLastSaved: element("settingsLastSaved"),
    };
    const requests = [];
    const toasts = [];
    const context = vm.createContext({
        console: { ...console, error() {} },
        window: {},
        localStorage: { getItem: () => null, setItem() {}, removeItem() {} },
        document: createDocument(elements),
        showToast: (message, type) => toasts.push({ message, type }),
        fetch: async (url, options) => {
            requests.push({ url, method: options.method, headers: options.headers, body: JSON.parse(options.body) });
            return { ok: response.ok, json: async () => response.body };
        },
    });
    vm.runInContext(store, context);
    vm.runInContext(settings, context);
    vm.runInContext("initialSettingsLoad = Promise.resolve(null);", context);

    return { context, elements, requests, toasts, run: (code) => vm.runInContext(code, context) };
}

const serverCatalog = {
    serviceTypes: [
        { id: "preventive_maintenance", name: "Preventive Maintenance", defaultCost: 0, active: true },
        { id: "service_aircon", name: "Aircon Service", defaultCost: 1500, active: true },
    ],
    providers: [{ id: "provider_north", name: "North Workshop", type: "Workshop", contractType: "Contractual", active: true }],
};

test("sends exactly one whitelisted entry to the catalog endpoint and shows what the server stored", async () => {
    const page = loadSettings({ response: { ok: true, body: { settings: { maintenance: serverCatalog }, updated_at: "2026-12-14T01:00:00Z" } } });

    const saved = await page.run(`saveMaintenanceCatalogEntry("providers", {
        id: "provider_north", name: "North Workshop", type: "Workshop", contractType: "Contractual",
        active: true, display: "Forged", legacyNote: "x"
    }, "Technician / workshop added.")`);

    assert.equal(saved, true);
    assert.equal(page.requests.length, 1);
    assert.equal(page.requests[0].url, CATALOG_URL);
    assert.equal(page.requests[0].method, "PUT");
    assert.equal(page.requests[0].headers["X-CSRF-TOKEN"], "csrf-token-value");
    assert.deepEqual(page.requests[0].body, {
        settings: {
            maintenance: {
                providers: [{ id: "provider_north", name: "North Workshop", type: "Workshop", contractType: "Contractual", active: true }],
            },
        },
    });
    assert.deepEqual(JSON.parse(page.run("JSON.stringify(maintenanceServiceTypes.map((item) => item.name))")), ["Preventive Maintenance", "Aircon Service"]);
    assert.deepEqual(JSON.parse(page.run("JSON.stringify(maintenanceProviders.map((item) => item.id))")), ["provider_north"]);
    assert.equal(page.elements.maintenanceProvidersTableBody.rows.length, 1);
    assert.deepEqual(page.toasts, [{ message: "Technician / workshop added.", type: "success" }]);
});

test("sends a service type with only its id, name, default cost and status", () => {
    const page = loadSettings({ response: { ok: true, body: {} } });

    assert.deepEqual(
        JSON.parse(page.run(`JSON.stringify(maintenanceCatalogEntryPayload("serviceTypes", { id: "service_aircon", name: "Aircon Service", defaultCost: "1500", active: false, category: "Inspection" }))`)),
        { id: "service_aircon", name: "Aircon Service", defaultCost: 1500, active: false },
    );
});

test("sends nothing for a user without the catalog permission", async () => {
    const page = loadSettings({ withUrl: false, response: { ok: true, body: {} } });

    const saved = await page.run(`saveMaintenanceCatalogEntry("providers", { id: "provider_north", name: "North Workshop" }, "saved")`);

    assert.equal(saved, false);
    assert.equal(page.requests.length, 0);
    assert.equal(page.toasts.length, 0);
});

test("keeps the stored catalog and reports the server's reason when a save is refused", async () => {
    const page = loadSettings({ response: { ok: false, body: { message: "That technician or workshop already exists." } } });
    page.run(`maintenanceProviders = [{ id: "provider_north", name: "North Workshop", type: "Workshop", contractType: "Contractual", active: true }];`);

    const saved = await page.run(`saveMaintenanceCatalogEntry("providers", { id: "provider_new", name: "north workshop", type: "Workshop", contractType: "Contractual", active: true }, "saved")`);

    assert.equal(saved, false);
    assert.deepEqual(JSON.parse(page.run("JSON.stringify(maintenanceProviders.map((item) => item.id))")), ["provider_north"]);
    assert.deepEqual(page.toasts, [{ message: "That technician or workshop already exists.", type: "error" }]);
});

test("locks the deactivate control for service types that rules need, and escapes stored names in attributes", () => {
    const page = loadSettings({ response: { ok: true, body: {} } });
    page.run(`maintenanceServiceTypes = [
        { id: "preventive_maintenance", name: "Preventive Maintenance", defaultCost: 0, active: true },
        { id: "tire_service", name: "Tire Service", defaultCost: 0, active: true },
        { id: "service_quote", name: 'Quote " onmouseover="x', defaultCost: 0, active: true }
    ]; renderMaintenanceServiceTypes();`);

    const [preventive, tire, quoted] = page.elements.maintenanceServiceTypesTableBody.rows.map((row) => row.innerHTML);
    assert.match(preventive, /title="Stays active[^"]*"\s+disabled/);
    assert.doesNotMatch(tire, /disabled/);
    assert.match(quoted, /aria-label="Deactivate Quote &quot; onmouseover=&quot;x"/);
    assert.doesNotMatch(quoted, /onmouseover="x"/);
    assert.equal(page.run(`maintenanceServiceTypeIsRuleBound(" oil change ")`), true);
    assert.equal(page.run(`maintenanceServiceTypeIsRuleBound("Aircon Service")`), false);
    assert.equal(page.run(`maintenanceServiceTypeMustStayActive("Inspection")`), true);
    assert.equal(page.run(`maintenanceServiceTypeMustStayActive("Oil Change")`), false);
});

test("a fresh installation offers the built-in service types, no invented provider, and explains what to configure", async () => {
    const elements = {
        maintenanceServiceType: { value: "", innerHTML: "", options: [], appendChild(option) { this.options.push(option); } },
        maintenanceTechnician: { value: "", innerHTML: "", options: [], appendChild(option) { this.options.push(option); } },
        maintenanceCatalogNotice: { hidden: true },
    };
    const context = vm.createContext({
        console: { ...console, error() {} },
        window: {},
        document: {
            readyState: "loading",
            addEventListener() {},
            getElementById: (id) => elements[id] ?? null,
            createElement: () => ({ dataset: {} }),
        },
        fetch: async () => ({ ok: true, json: async () => ({ settings: null }) }),
    });
    vm.runInContext(maintenanceAdd, context);

    const loaded = JSON.parse(JSON.stringify(await vm.runInContext("window.getMaintenanceModuleSettings()", context)));
    assert.deepEqual(
        loaded.serviceTypes.map((service) => [service.id, service.name]),
        [
            ["preventive_maintenance", "Preventive Maintenance"],
            ["corrective_repair", "Corrective Repair"],
            ["inspection", "Inspection"],
            ["oil_change", "Oil Change"],
            ["tire_service", "Tire Service"],
            ["brake_service", "Brake Service"],
            ["engine_service", "Engine Service"],
            ["other", "Other"],
        ],
    );
    assert.equal(loaded.providers.length, 0);

    context.loaded = loaded;
    vm.runInContext("applyMaintenanceAddSettings(loaded)", context);
    assert.equal(elements.maintenanceTechnician.options.length, 0);
    assert.equal(elements.maintenanceCatalogNotice.hidden, false);

    context.configured = { ...loaded, providers: [{ id: "provider_north", name: "North Workshop", type: "Workshop", contractType: "Contractual" }] };
    vm.runInContext("applyMaintenanceAddSettings(configured)", context);
    assert.equal(elements.maintenanceTechnician.options.at(-1).textContent, "North Workshop — Workshop — Contractual");
    assert.equal(elements.maintenanceCatalogNotice.hidden, true);
});
