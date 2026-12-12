import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const script = readFileSync(new URL("../../public/assets/js/maintenance/maintenance-planning.js", import.meta.url), "utf8");

class FakeElement {
    constructor(tagName = "div") {
        this.tagName = tagName.toUpperCase();
        this.children = [];
        this.dataset = {};
        this.className = "";
        this.value = "";
        this.type = "";
        this.listeners = {};
        this._text = "";
    }

    get textContent() {
        return this._text + this.children.map((child) => child.textContent).join("");
    }

    set textContent(value) {
        this._text = String(value ?? "");
        this.children = [];
    }

    appendChild(child) {
        this.children.push(child);
        return child;
    }

    append(...children) {
        children.forEach((child) => this.appendChild(child));
    }

    replaceChildren(...children) {
        this.children = [...children];
        this._text = "";
    }

    addEventListener(type, listener) {
        this.listeners[type] = listener;
    }

    findAll(predicate, found = []) {
        this.children.forEach((child) => {
            if (predicate(child)) {
                found.push(child);
            }
            child.findAll(predicate, found);
        });
        return found;
    }
}

function loadPlanning() {
    const requests = [];
    const context = {
        console,
        window: { FLEET_RBAC: { maintenance: {} } },
        document: {
            createElement: (tag) => new FakeElement(tag),
            getElementById: () => null,
            querySelector: () => null,
        },
        fetch: async (url, options = {}) => {
            requests.push({ url, method: options.method || "GET" });
            return { ok: true, json: async () => ({ success: true }) };
        },
    };
    vm.createContext(context);
    vm.runInContext(script, context);

    return { context, requests };
}

function evaluation(overrides = {}) {
    return {
        plan_id: 7,
        plan_type: "periodic",
        plan_type_label: "Periodic preventive service",
        status: "active",
        state: "overdue",
        label: "Overdue",
        time: { configured: true, state: "not_yet_due", label: "Not Yet Due", interval: "6 months", next_date: "2027-03-01", days_remaining: 130 },
        mileage: { configured: true, state: "overdue", label: "Overdue", interval_km: 5000, next_odometer: 6000, current_odometer: 6200, km_remaining: -200 },
        information_gaps: [],
        basis: { source: "manufacturer_manual", source_label: "Manufacturer owner or service manual", reference: "Manual table 3" },
        anchor: { date: "2026-09-01", odometer: 1000 },
        ...overrides,
    };
}

function summary(overrides = {}) {
    return {
        condition: "brand_new",
        condition_label: "Brand-new",
        acquisition: { date: "2026-09-01", odometer: null },
        current_odometer: 1200,
        intake: { history_status: null, history_status_label: "Not recorded", last_verified_service_date: null, last_verified_service_odometer: null, known_issues: null },
        state: "not_configured",
        label: "Not Configured",
        plans: [],
        history: [],
        advisories: [{ code: "first_service_not_configured", message: "No first-service plan is configured." }],
        ...overrides,
    };
}

test("brand-new and second-hand vehicles get distinct plan types and workflows", () => {
    const { context } = loadPlanning();

    assert.deepEqual([...context.planningPlanTypeOptions("brand_new")], ["first_service", "periodic"]);
    assert.deepEqual([...context.planningPlanTypeOptions("second_hand")], ["periodic"]);
    assert.deepEqual([...context.planningPlanTypeOptions(null)], []);
    assert.equal(context.planningWorkflow({ condition: "brand_new" }).key, "brand_new");
    assert.equal(context.planningWorkflow({ condition: "second_hand" }).key, "second_hand");
    assert.match(context.planningWorkflow({ condition: null }).title, /not recorded/i);
});

test("plan payload keeps blank intervals null and never adds a default interval", () => {
    const { context } = loadPlanning();
    const payload = context.buildPlanPayload({
        plan_type: "periodic",
        time_interval_value: "",
        time_interval_unit: "months",
        preserve_month_end: true,
        mileage_interval_km: " 5000 ",
        basis_source: "manufacturer_manual",
        basis_reference: " Manual table 3 ",
        anchor_date: "",
        anchor_odometer: "",
        change_reason: "",
    });

    assert.equal(payload.time_interval_value, null);
    assert.equal(payload.time_interval_unit, null);
    assert.equal(payload.preserve_month_end, false);
    assert.equal(payload.mileage_interval_km, 5000);
    assert.equal(payload.basis_reference, "Manual table 3");
    assert.equal(payload.anchor_date, null);
    assert.equal(payload.anchor_odometer, null);
});

test("first-service payload never sends a manual anchor", () => {
    const { context } = loadPlanning();
    const payload = context.buildPlanPayload({
        plan_type: "first_service",
        time_interval_value: "3",
        time_interval_unit: "weeks",
        preserve_month_end: true,
        mileage_interval_km: "",
        basis_source: "manufacturer_dealer",
        basis_reference: "Dealer delivery sheet",
        anchor_date: "2026-01-01",
        anchor_odometer: "0",
    });

    assert.equal(payload.time_interval_value, 3);
    assert.equal(payload.time_interval_unit, "weeks");
    assert.equal(payload.preserve_month_end, false);
    assert.equal(payload.anchor_date, null);
    assert.equal(payload.anchor_odometer, null);
});

test("intake payload sends second-hand fields only for second-hand vehicles and drops records when history is unavailable", () => {
    const { context } = loadPlanning();
    const values = {
        acquisition_odometer: "",
        maintenance_history_status: "unavailable",
        last_verified_service_date: "2026-08-01",
        last_verified_service_odometer: "40000",
        known_maintenance_issues: "Brake noise",
    };

    const brandNew = context.buildIntakePayload(values, "brand_new");
    const secondHand = context.buildIntakePayload(values, "second_hand");

    assert.deepEqual(Object.keys(brandNew).sort(), ["acquisition_odometer", "change_reason"]);
    assert.equal(brandNew.acquisition_odometer, null);
    assert.equal(secondHand.maintenance_history_status, "unavailable");
    assert.equal(secondHand.last_verified_service_date, null);
    assert.equal(secondHand.last_verified_service_odometer, null);
    assert.equal(secondHand.known_maintenance_issues, "Brake noise");
});

test("plan description shows both thresholds, unconfirmed gaps and the recorded basis", () => {
    const { context } = loadPlanning();
    const lines = context.describePlanEvaluation(evaluation());
    const unconfirmed = context.describePlanEvaluation(evaluation({
        state: "unconfirmed",
        label: "Information Unconfirmed",
        mileage: { configured: true, state: "unconfirmed", label: "Information Unconfirmed", interval_km: 5000, next_odometer: null, km_remaining: null },
        information_gaps: ["The service anchor odometer is not recorded."],
    }));

    assert.ok(lines.some((line) => line.includes("next 2027-03-01")));
    assert.ok(lines.some((line) => line.includes("200 km past threshold")));
    assert.ok(lines.some((line) => line.includes("Manual table 3")));
    assert.ok(unconfirmed.some((line) => line.includes("Information Unconfirmed")));
    assert.ok(unconfirmed.includes("The service anchor odometer is not recorded."));
    assert.ok(!unconfirmed.some((line) => line.includes("remaining")));
});

test("summary rendering distinguishes workflows and hides management actions without permission", () => {
    const { context } = loadPlanning();
    const container = new FakeElement("div");
    const edited = [];

    const brandNew = context.renderPlanningSummary(container, summary());
    assert.equal(brandNew.dataset.workflow, "brand_new");
    assert.match(container.textContent, /No maintenance plan is configured/);
    assert.match(container.textContent, /Acquisition odometerNot recorded/);
    assert.ok(!/Previous history/.test(container.textContent));

    const secondHand = context.renderPlanningSummary(
        container,
        summary({ condition: "second_hand", state: "overdue", label: "Overdue", plans: [evaluation()] }),
        { canManage: false },
    );
    assert.equal(secondHand.dataset.workflow, "second_hand");
    assert.match(container.textContent, /Previous history/);
    assert.equal(container.findAll((element) => element.tagName === "BUTTON").length, 0);

    context.renderPlanningSummary(container, summary({ plans: [evaluation()] }), { canManage: true, onEdit: (item) => edited.push(item.plan_id) });
    const buttons = container.findAll((element) => element.tagName === "BUTTON");
    assert.deepEqual(buttons.map((button) => button.textContent), ["Change interval / reschedule", "Retire plan"]);
    buttons[0].listeners.click();
    assert.deepEqual(edited, [7]);
});

test("plan link options list only active plans returned by the server", () => {
    const { context, requests } = loadPlanning();
    const select = new FakeElement("select");

    context.populateMaintenancePlanLink(select, summary({ plans: [evaluation()] }));
    assert.deepEqual(select.children.map((option) => option.value), ["", "7"]);
    assert.equal(select.value, "");

    context.populateMaintenancePlanLink(select, null);
    assert.deepEqual(select.children.map((option) => option.value), [""]);
    assert.equal(requests.length, 0);
});
