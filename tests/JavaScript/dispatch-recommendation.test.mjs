import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const read = (file) => readFileSync(new URL(`../../public/assets/js/dispatch/${file}`, import.meta.url), "utf8");
const candidateScript = read("dispatch-candidate-vehicles.js");
const recommendationScript = read("dispatch-recommendation.js");

class FakeElement {
    constructor(tagName = "div", id = "") {
        this.tagName = tagName.toUpperCase();
        this.id = id;
        this.children = [];
        this.dataset = {};
        this.style = {};
        this.hidden = false;
        this.disabled = false;
        this.value = "";
        this.className = "";
        this.title = "";
        this.listeners = {};
        this._text = "";
        this.classList = { add: (name) => { this.className = `${this.className} ${name}`.trim(); } };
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

    insertCell() {
        return this.appendChild(new FakeElement("td"));
    }

    addEventListener(type, listener) {
        this.listeners[type] = listener;
    }

    click() {
        this.listeners.click?.();
    }

    scrollIntoView() {
        this.scrolled = true;
    }
}

const PANEL_IDS = [
    "dispatchRecommendation", "dispatchRecommendationScore", "dispatchRecommendationGenerate",
    "dispatchRecommendationRefresh", "dispatchRecommendationSelect", "dispatchRecommendationManual",
    "dispatchRecommendationLoading", "dispatchRecommendationMessage", "dispatchRecommendationResult",
    "dispatchRecommendationVehicle", "dispatchRecommendationDriver", "dispatchRecommendationEligible",
    "dispatchRecommendationGeneratedAt", "dispatchRecommendationTotal", "dispatchRecommendationFactors",
    "dispatchRecommendationAdvisories", "dispatchRecommendationAlternatives", "dispatchRecommendationNotice",
];
const FORM_IDS = [
    "dispatchReservation", "dispatchSelectedVehicleSummary", "dispatchSelectedVehicleId",
    "dispatchSelectedDriverId", "dispatchVehicle", "dispatchDriver", "dispatchCandidateComparison",
];

function createPage({ withPanel = true, fetch } = {}) {
    const elements = {};
    [...(withPanel ? PANEL_IDS : []), ...FORM_IDS].forEach((id) => {
        elements[id] = new FakeElement("div", id);
    });
    if (withPanel) {
        elements.dispatchRecommendationLoading.hidden = true;
        elements.dispatchRecommendationResult.hidden = true;
        elements.dispatchRecommendationRefresh.hidden = true;
        elements.dispatchRecommendationSelect.disabled = true;
    }
    elements.dispatchReservation.value = "7";
    const requests = [];
    const context = vm.createContext({
        console,
        Date,
        Number,
        String,
        Math,
        document: {
            readyState: "complete",
            getElementById: (id) => elements[id] ?? null,
            createElement: (tagName) => new FakeElement(tagName),
            querySelectorAll: () => [],
            addEventListener() {},
        },
        fetch: async (url, options = {}) => {
            requests.push({ url, method: options.method ?? "GET" });
            return fetch(url, options);
        },
    });
    vm.runInContext(candidateScript, context);
    vm.runInContext(recommendationScript, context);

    return { context, elements, requests, run: (code) => vm.runInContext(code, context) };
}

const jsonResponse = (status, body) => ({ ok: status >= 200 && status < 300, status, json: async () => body });

function factor(key, points, max, status = "scored", detail = `${key} detail`) {
    return { key, label: `${key} label`, points, max_points: max, status, detail };
}

function candidate(rank, vehicleId, driverId, score, extra = {}) {
    return {
        rank, vehicle_id: vehicleId, driver_id: driverId, vehicle_label: `Vehicle ${vehicleId}`,
        plate_number: `PLT-${vehicleId}`, driver_name: `Driver ${driverId}`, score, max_score: 60,
        factors: [factor("proximity", 0, 15, "unavailable", "No GPS position is recorded for this vehicle."), factor("energy", 8, 10)],
        data_gaps: ["proximity label"], advisories: ["Driver license is Expiring within 30 days."], ...extra,
    };
}

function recommendation(reservationId = 7, candidates = [candidate(1, 3, 4, 31), candidate(2, 5, 6, 20)]) {
    return {
        success: true, generated_at: "2026-10-22T08:00:00+08:00", reservation: { id: reservationId },
        evaluated_pair_count: 6, eligible_count: candidates.length, recommended: candidates[0] ?? null, candidates,
        message: candidates.length ? `Ranked ${candidates.length} eligible vehicle and driver pairs.` : "No vehicle and driver pair currently meets the mandatory dispatch requirements.",
        notice: "Rule-based recommendation. Not a probability.",
    };
}

function loadComparison(page, pairs) {
    page.context.__pairs = pairs;
    page.run(`dispatchCandidateState.set("dispatch", { reservation_id: 7, candidates: __pairs })`);
}

test("renders a ranked rule-based recommendation with breakdown, gaps and advisories", async () => {
    const page = createPage({ fetch: async () => jsonResponse(200, recommendation()) });

    await page.run("generateDispatchRecommendation()");
    const { elements } = page;

    assert.equal(page.requests.length, 1);
    assert.deepEqual(page.requests[0], { url: "/dispatch/recommendation/7", method: "GET" });
    assert.equal(elements.dispatchRecommendationResult.hidden, false);
    assert.equal(elements.dispatchRecommendationLoading.hidden, true);
    assert.equal(elements.dispatchRecommendationScore.textContent, "Suitability score 31/60");
    assert.equal(elements.dispatchRecommendationVehicle.textContent, "Vehicle 3 · PLT-3");
    assert.equal(elements.dispatchRecommendationDriver.textContent, "Driver 4");
    assert.equal(elements.dispatchRecommendationEligible.textContent, "2 of 6");
    assert.match(elements.dispatchRecommendationFactors.textContent, /Unavailable \(0\/15\)/);
    assert.match(elements.dispatchRecommendationFactors.textContent, /8\/10/);
    assert.match(elements.dispatchRecommendationAdvisories.textContent, /Missing or stale data: proximity label/);
    assert.match(elements.dispatchRecommendationAdvisories.textContent, /Expiring within 30 days/);
    assert.match(elements.dispatchRecommendationAlternatives.textContent, /#2 Vehicle 5 with Driver 6: 20\/60/);
    assert.equal(elements.dispatchRecommendationSelect.disabled, false);
    assert.doesNotMatch(recommendationScript, /innerHTML/);
    assert.doesNotMatch(recommendationScript, /\b(confidence|accuracy|machine learning|Gemini)\b/i);
});

test("shows an honest empty state and keeps selection disabled", async () => {
    const page = createPage({ fetch: async () => jsonResponse(200, recommendation(7, [])) });

    await page.run("generateDispatchRecommendation()");

    assert.equal(page.elements.dispatchRecommendationScore.textContent, "No eligible pair");
    assert.match(page.elements.dispatchRecommendationMessage.textContent, /No vehicle and driver pair/);
    assert.equal(page.elements.dispatchRecommendationSelect.disabled, true);
    assert.equal(page.run("selectRecommendedDispatchCandidate()"), false);
});

for (const [label, fetch] of [
    ["server error", async () => jsonResponse(500, { message: "Server failed." })],
    ["throttled", async () => jsonResponse(429, {})],
    ["disabled endpoint", async () => jsonResponse(404, {})],
    ["network failure", async () => { throw new Error("offline"); }],
]) {
    test(`reports a ${label} and leaves manual selection available`, async () => {
        const page = createPage({ fetch });

        assert.equal(await page.run("generateDispatchRecommendation()"), null);

        assert.match(page.elements.dispatchRecommendationMessage.textContent, /Manual selection is still available\.$/);
        assert.equal(page.elements.dispatchRecommendationMessage.dataset.state, "error");
        assert.equal(page.elements.dispatchRecommendationSelect.disabled, true);
        assert.equal(page.elements.dispatchRecommendationLoading.hidden, true);
        assert.equal(page.elements.dispatchRecommendationGenerate.disabled, false);
    });
}

test("ignores an older response that arrives after the reservation changed", async () => {
    const pending = {};
    const page = createPage({
        fetch: (url) => new Promise((resolve) => { pending[url] = resolve; }),
    });

    const first = page.run("generateDispatchRecommendation()");
    page.elements.dispatchReservation.value = "8";
    page.run("clearDispatchRecommendation()");
    const second = page.run("generateDispatchRecommendation()");

    pending["/dispatch/recommendation/8"](jsonResponse(200, recommendation(8, [candidate(1, 9, 10, 40)])));
    await second;
    pending["/dispatch/recommendation/7"](jsonResponse(200, recommendation(7)));
    assert.equal(await first, null);

    assert.equal(page.elements.dispatchRecommendationVehicle.textContent, "Vehicle 9 · PLT-9");
    assert.equal(page.run("dispatchRecommendationState.data.reservation.id"), 8);
});

test("prevents duplicate requests while one is in flight", async () => {
    let resolve;
    const page = createPage({ fetch: () => new Promise((done) => { resolve = done; }) });

    const first = page.run("generateDispatchRecommendation()");
    assert.equal(await page.run("generateDispatchRecommendation()"), null);
    assert.equal(page.elements.dispatchRecommendationGenerate.disabled, true);
    resolve(jsonResponse(200, recommendation()));
    await first;

    assert.equal(page.requests.length, 1);
});

test("selection fills the form through the candidate comparison and sends nothing", async () => {
    const page = createPage({ fetch: async () => jsonResponse(200, recommendation()) });
    await page.run("generateDispatchRecommendation()");
    loadComparison(page, [
        { vehicle_id: 3, driver_id: 4, vehicle_label: "Vehicle 3", driver_name: "Driver 4", pair_selectable: true, label: "Suitable", status: "suitable" },
        { vehicle_id: 5, driver_id: 6, vehicle_label: "Vehicle 5", driver_name: "Driver 6", pair_selectable: true, label: "Suitable", status: "suitable" },
    ]);

    assert.equal(page.run("selectRecommendedDispatchCandidate()"), true);

    assert.equal(page.elements.dispatchSelectedVehicleId.value, "3");
    assert.equal(page.elements.dispatchSelectedDriverId.value, "4");
    assert.equal(page.elements.dispatchVehicle.value, "Vehicle 3");
    assert.equal(page.requests.length, 1);
    assert.equal(page.requests.some((request) => request.method !== "GET"), false);
    assert.match(page.elements.dispatchRecommendationMessage.textContent, /every mandatory check runs again on submission/);
});

test("does not fall back to another pair when the recommended pair is no longer selectable", async () => {
    const page = createPage({ fetch: async () => jsonResponse(200, recommendation()) });
    await page.run("generateDispatchRecommendation()");
    loadComparison(page, [
        { vehicle_id: 3, driver_id: 4, pair_selectable: false },
        { vehicle_id: 5, driver_id: 6, vehicle_label: "Vehicle 5", driver_name: "Driver 6", pair_selectable: true, label: "Suitable", status: "suitable" },
    ]);

    assert.equal(page.run("selectRecommendedDispatchCandidate()"), false);

    assert.equal(page.elements.dispatchSelectedVehicleId.value, "");
    assert.equal(page.elements.dispatchSelectedDriverId.value, "");
    assert.match(page.elements.dispatchRecommendationMessage.textContent, /no longer selectable/);
});

test("refuses to select a stale recommendation or one for another reservation", async () => {
    const page = createPage({ fetch: async () => jsonResponse(200, recommendation()) });
    await page.run("generateDispatchRecommendation()");
    loadComparison(page, [{ vehicle_id: 3, driver_id: 4, pair_selectable: true, label: "Suitable", status: "suitable" }]);

    assert.equal(page.run("selectRecommendedDispatchCandidate(Date.now() + 6 * 60 * 1000)"), false);
    assert.equal(page.elements.dispatchRecommendationMessage.dataset.state, "stale");
    assert.equal(page.elements.dispatchSelectedVehicleId.value, "");

    page.elements.dispatchReservation.value = "8";
    assert.equal(page.run("selectRecommendedDispatchCandidate()"), false);
    assert.match(page.elements.dispatchRecommendationMessage.textContent, /reservation changed/);
});

test("does nothing when the feature is disabled and the panel is not rendered", async () => {
    const page = createPage({ withPanel: false, fetch: async () => jsonResponse(200, recommendation()) });

    assert.equal(await page.run("generateDispatchRecommendation()"), null);
    assert.equal(page.requests.length, 0);
});

test("manual pair selection still works without the recommendation", () => {
    const page = createPage({ withPanel: false, fetch: async () => jsonResponse(500, {}) });
    loadComparison(page, [
        { vehicle_id: 3, driver_id: 4, pair_selectable: false },
        { vehicle_id: 5, driver_id: 6, vehicle_label: "Vehicle 5", driver_name: "Driver 6", pair_selectable: true, label: "Suitable", status: "suitable" },
    ]);

    assert.equal(page.run("selectDispatchCandidatePair('dispatch', 3, 4)"), null);
    assert.equal(page.elements.dispatchSelectedVehicleId.value, "");
    assert.equal(page.run("selectDispatchCandidatePair('dispatch', 5, 6)?.vehicle_id"), 5);
    assert.equal(page.elements.dispatchSelectedDriverId.value, "6");
    assert.equal(page.requests.length, 0);
});

test("manual selection button points the dispatcher to the candidate comparison", () => {
    const page = createPage({ fetch: async () => jsonResponse(200, recommendation()) });

    page.elements.dispatchRecommendationManual.click();

    assert.equal(page.elements.dispatchCandidateComparison.scrolled, true);
    assert.match(page.elements.dispatchRecommendationMessage.textContent, /Select Pair/);
});

test("manual and recommended selection of a same-vehicle pair fill identical form values", async () => {
    const pairs = () => [
        { vehicle_id: 3, driver_id: 4, vehicle_label: "Vehicle 3", driver_name: "Driver 4", pair_selectable: true, label: "Suitable", status: "suitable" },
        { vehicle_id: 3, driver_id: 9, vehicle_label: "Vehicle 3", driver_name: "Driver 9", pair_selectable: true, label: "Suitable", status: "suitable" },
    ];
    const manual = createPage({ withPanel: false, fetch: async () => jsonResponse(500, {}) });
    loadComparison(manual, pairs());
    manual.run("selectDispatchCandidatePair('dispatch', 3, 9)");

    const recommended = createPage({ fetch: async () => jsonResponse(200, recommendation(7, [candidate(1, 3, 9, 40)])) });
    await recommended.run("generateDispatchRecommendation()");
    loadComparison(recommended, pairs());
    assert.equal(recommended.run("selectRecommendedDispatchCandidate()"), true);

    for (const page of [manual, recommended]) {
        assert.equal(page.elements.dispatchSelectedVehicleId.value, "3");
        assert.equal(page.elements.dispatchSelectedDriverId.value, "9");
        assert.equal(page.elements.dispatchDriver.value, "Driver 9");
        assert.equal(page.requests.some((request) => request.method !== "GET"), false);
    }
});
