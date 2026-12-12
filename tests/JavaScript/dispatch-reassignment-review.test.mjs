import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const script = readFileSync(
    new URL("../../public/assets/js/dispatch/dispatch-reassignment-review.js", import.meta.url),
    "utf8",
);
const modalMarkup = readFileSync(
    new URL("../../resources/views/components/dispatch/reassignment-review-modal.blade.php", import.meta.url),
    "utf8",
);

class FakeElement {
    constructor(tagName = "div", id = "") {
        this.tagName = tagName.toUpperCase();
        this.id = id;
        this.children = [];
        this.dataset = {};
        this.hidden = false;
        this.disabled = false;
        this.value = "";
        this.className = "";
        this.textContent = "";
        this.listeners = {};
        this.attributes = {};
        this._html = "";
        const classes = new Set();
        this.classList = {
            add: (...names) => names.forEach((name) => classes.add(name)),
            remove: (...names) => names.forEach((name) => classes.delete(name)),
            contains: (name) => classes.has(name),
        };
    }

    get innerHTML() {
        return this._html;
    }

    set innerHTML(value) {
        this._html = String(value);
        this.children = [];

        if (this.tagName === "SELECT") {
            const placeholder = new FakeElement("option");
            placeholder.value = "";
            placeholder.textContent = this._html.replace(/<[^>]+>/g, "").trim();
            this.children.push(placeholder);
            this.value = "";
        }
    }

    get options() {
        return this.children;
    }

    get selectedOptions() {
        const selected = this.children.find((option) => option.value === this.value);

        return selected ? [selected] : [];
    }

    appendChild(child) {
        this.children.push(child);
        return child;
    }

    replaceChildren(...children) {
        this.children = [...children];
    }

    setAttribute(name, value) {
        this.attributes[name] = String(value);
    }

    addEventListener(type, listener) {
        this.listeners[type] = listener;
    }

    async dispatch(type, event = {}) {
        await this.listeners[type]?.({ target: this, ...event });
    }
}

const jsonResponse = (status, payload) => ({
    ok: status >= 200 && status < 300,
    status,
    json: async () => payload,
});

const DISPATCH = {
    id: 7,
    dispatch_number: "DSP-0007",
    trip_status: "Pending",
    reservation: {
        reservation_number: "RSV-0042",
        vehicle_id: 11,
        driver_id: 21,
        vehicle: { id: 11, brand: "Toyota", model: "Hiace", vehicle_type: "Service Vehicle" },
        driver: { id: 21, first_name: "Current", last_name: "Driver" },
    },
    reassignments: [{ id: 5, status: "Requested", reason: "Driver unwell" }],
};

function createPage({ pairs = [], approveStatus = 200 } = {}) {
    const elements = new Map();
    const documentListeners = {};
    const requests = [];
    const toasts = [];
    const modalCalls = [];

    const getElementById = (id) => {
        if (!elements.has(id)) {
            elements.set(id, new FakeElement(id === "reviewNewDriver" ? "select" : "div", id));
        }

        return elements.get(id);
    };

    const fetch = async (url, options = {}) => {
        requests.push({ url, options });

        if (url === "/dispatch/7") {
            return jsonResponse(200, { dispatch: DISPATCH });
        }

        if (url === "/dispatch/reassignments/5/available-pairs") {
            return jsonResponse(200, { current_vehicle_id: 11, current_driver_id: 21, pairs });
        }

        if (url === "/dispatch/reassignments/5/approve") {
            return jsonResponse(approveStatus, { message: approveStatus === 200 ? "Approved." : "Pair is no longer eligible." });
        }

        return jsonResponse(404, { message: "Not found." });
    };

    const context = {
        document: {
            getElementById,
            createElement: (tag) => new FakeElement(tag),
            querySelector: () => ({ getAttribute: () => "csrf-test-token" }),
            addEventListener: (type, listener) => {
                documentListeners[type] = listener;
            },
        },
        window: {
            showToast: (message, type) => toasts.push({ message, type }),
            location: { reload: () => modalCalls.push("reload") },
        },
        bootstrap: {
            Modal: {
                getOrCreateInstance: () => ({
                    show: () => modalCalls.push("show"),
                    hide: () => modalCalls.push("hide"),
                }),
            },
        },
        fetch,
        setTimeout: () => 0,
        console: { error: () => {}, warn: () => {} },
    };

    vm.createContext(context);
    vm.runInContext(script, context);

    const openReview = async () => {
        const button = { dataset: { id: "5", dispatchId: "7" } };
        await documentListeners.click({ target: { closest: () => button } });
        await new Promise((resolve) => setImmediate(resolve));
    };

    return { el: getElementById, requests, toasts, modalCalls, openReview };
}

const PAIRS = [
    { vehicle_id: 12, vehicle_label: "Van 12", driver_id: 22, driver_name: "Ana Reyes", pair_selectable: true },
    { vehicle_id: 11, vehicle_label: "Van 11", driver_id: 21, driver_name: "Current Driver", pair_selectable: true },
    { vehicle_id: 12, vehicle_label: "Van 12", driver_id: 22, driver_name: "Ana Reyes", pair_selectable: true },
    { vehicle_id: 13, vehicle_label: "SUV 13", driver_id: 23, driver_name: "Ben Cruz", pair_selectable: true },
];

const INELIGIBLE_PAIRS = [
    { vehicle_id: 12, vehicle_label: "Van 12", driver_id: 22, driver_name: "Ana Reyes", pair_selectable: true, pair_label: "Suitable", unavailable_reasons: [] },
    {
        vehicle_id: 12, vehicle_label: "Van 12", driver_id: 24, driver_name: "Expired Licence", pair_selectable: false,
        pair_label: "Not Eligible", unavailable_reasons: ["Driver's license is expired."],
        driver_advisory: { label: "Not Eligible", state: "blocking" },
    },
    { vehicle_id: 14, vehicle_label: "Van 14", driver_id: 25, driver_name: "Old Registration", unavailable_reasons: ["Registration has expired."] },
];

test("review loads only dispatch details and server-validated available pairs", async () => {
    const page = createPage({ pairs: PAIRS });
    await page.openReview();

    assert.deepEqual(page.requests.map((request) => request.url).sort(), [
        "/dispatch/7",
        "/dispatch/reassignments/5/available-pairs",
    ]);
    assert.ok(page.requests.every((request) => (request.options.method || "GET") === "GET"));
    assert.equal(page.el("reviewReason").value, "Driver unwell");
    assert.equal(page.el("reviewDispatchNumber").value, "DSP-0007");
    assert.equal(page.el("reviewPairsLoading").hidden, true);
});

test("replacement options exclude the current driver and duplicates and carry no AI labels", async () => {
    const page = createPage({ pairs: PAIRS });
    await page.openReview();
    const select = page.el("reviewNewDriver");
    const options = select.options.slice(1);

    assert.deepEqual(
        options.map((option) => [option.dataset.vehicleId, option.dataset.driverId, option.textContent]),
        [["12", "22", "Van 12 - Ana Reyes"], ["13", "23", "SUV 13 - Ben Cruz"]],
    );
    assert.ok(options.every((option) => option.dataset.recommended === undefined));
    assert.equal(select.value, "", "no pair is selected automatically");
    assert.equal(page.el("btnApproveReassignment").disabled, true);
});

test("approval sends only the pair the dispatcher selected after confirmation", async () => {
    const page = createPage({ pairs: PAIRS });
    await page.openReview();
    const select = page.el("reviewNewDriver");
    const approve = page.el("btnApproveReassignment");

    select.value = "23";
    await select.dispatch("change");
    assert.equal(approve.disabled, false);

    await approve.dispatch("click");
    assert.equal(page.el("dispatchActionConfirmModal").classList.contains("show"), true);
    assert.equal(page.requests.some((request) => request.url.endsWith("/approve")), false);

    await page.el("dispatchActionConfirmConfirm").dispatch("click");
    const approval = page.requests.find((request) => request.url === "/dispatch/reassignments/5/approve");

    assert.equal(approval.options.method, "POST");
    assert.equal(approval.options.headers["X-CSRF-TOKEN"], "csrf-test-token");
    assert.deepEqual(JSON.parse(approval.options.body), { new_vehicle_id: 13, new_driver_id: 23 });
    assert.ok(page.modalCalls.includes("hide"));
});

test("a server rejection of the selected pair is shown and keeps the review open", async () => {
    const page = createPage({ pairs: PAIRS, approveStatus: 422 });
    await page.openReview();
    const select = page.el("reviewNewDriver");

    select.value = "22";
    await select.dispatch("change");
    await page.el("btnApproveReassignment").dispatch("click");
    await page.el("dispatchActionConfirmConfirm").dispatch("click");

    assert.deepEqual(page.toasts.at(-1), { message: "Pair is no longer eligible.", type: "error" });
    assert.equal(page.modalCalls.includes("hide"), false);
    assert.equal(page.el("btnApproveReassignment").disabled, false);
});

test("ineligible pairs are shown disabled with their reason and cannot be approved", async () => {
    const page = createPage({ pairs: INELIGIBLE_PAIRS });
    await page.openReview();
    const select = page.el("reviewNewDriver");
    const options = select.options.slice(1);

    assert.equal(options.length, 3);
    assert.equal(options[0].disabled, false);
    assert.equal(options[0].textContent, "Van 12 - Ana Reyes");
    assert.equal(options[1].disabled, true);
    assert.equal(options[1].dataset.vehicleId, undefined);
    assert.match(options[1].textContent, /Not eligible: Driver's license is expired\./);
    assert.ok(!options[1].textContent.includes("Qualified"));
    assert.equal(options[2].disabled, true, "a pair without an explicit server approval is never selectable");
    assert.match(options[2].textContent, /Not eligible: Registration has expired\./);

    select.value = "";
    await select.dispatch("change");
    assert.equal(page.el("btnApproveReassignment").disabled, true);
});

test("only ineligible pairs show that no eligible combination exists", async () => {
    const page = createPage({ pairs: INELIGIBLE_PAIRS.slice(1) });
    await page.openReview();

    assert.match(page.el("reviewNewDriver").options[0].textContent, /No eligible vehicle and driver combination/);
    assert.equal(page.el("btnApproveReassignment").disabled, true);
});

test("no eligible pair leaves approval disabled", async () => {
    const page = createPage({ pairs: [] });
    await page.openReview();

    assert.match(page.el("reviewNewDriver").options[0].textContent, /No available vehicle and driver combination/);
    assert.equal(page.el("btnApproveReassignment").disabled, true);
});

test("the reassignment script and modal contain no recommendation or Gemini code paths", () => {
    for (const source of [script, modalMarkup]) {
        assert.doesNotMatch(source, /recommend/i);
        assert.doesNotMatch(source, /gemini/i);
        assert.doesNotMatch(source, /reviewAi/);
        assert.doesNotMatch(source, /\bAI\b/);
    }

    assert.match(modalMarkup, /id="reviewNewDriver"/);
    assert.match(modalMarkup, /id="reviewReason"/);
    assert.match(modalMarkup, /id="btnApproveReassignment"/);
    assert.match(modalMarkup, /id="btnRejectReassignment"/);
});
