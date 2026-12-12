import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const script = readFileSync(new URL("../../public/assets/js/vehicle/vehicle-registration.js", import.meta.url), "utf8");
const addScript = readFileSync(new URL("../../public/assets/js/vehicle/vehicle-add.js", import.meta.url), "utf8");
const editScript = readFileSync(new URL("../../public/assets/js/vehicle/vehicle-edit.js", import.meta.url), "utf8");

class FakeElement {
    constructor(tagName = "div", attributes = []) {
        this.tagName = tagName.toUpperCase();
        this.attributes = new Set(attributes);
        this.children = [];
        this.parent = null;
        this.dataset = {};
        this.listeners = {};
        this.value = "";
        this.hidden = false;
        this.disabled = false;
        this.textContent = "";
        this.id = "";
    }

    appendChild(child) {
        child.parent = this;
        this.children.push(child);
        return child;
    }

    hasAttribute(name) {
        return this.attributes.has(name);
    }

    addEventListener(type, listener) {
        this.listeners[type] = listener;
    }

    descendants(found = []) {
        this.children.forEach((child) => {
            found.push(child);
            child.descendants(found);
        });
        return found;
    }

    closest(selector) {
        let node = this;
        while (node) {
            if (selector === "form" && node.tagName === "FORM") return node;
            node = node.parent;
        }
        return null;
    }

    querySelectorAll(selector) {
        const all = this.descendants();
        const isInput = (element) => ["INPUT", "SELECT", "TEXTAREA"].includes(element.tagName);

        if (selector === "input, select, textarea") return all.filter(isInput);
        if (selector.startsWith("[data-registration-section] input")) {
            return all.filter((element) => isInput(element) && element.parent?.hasAttribute("data-registration-section"));
        }

        const attribute = selector.match(/^\[([^\]]+)\]$/)?.[1];
        return attribute ? all.filter((element) => element.hasAttribute(attribute)) : [];
    }

    querySelector(selector) {
        const id = selector.startsWith("#") ? selector.slice(1) : null;
        return this.descendants().find((element) => element.id === id) || null;
    }
}

const REGISTRATION_INPUTS = [
    ["ConductionSticker", "input"],
    ["MvFileNumber", "input"],
    ["EngineNumber", "input", ["data-registration-engine-field"]],
    ["ChassisNumber", "input"],
    ["RegistrationRecordStatus", "select"],
    ["RegistrationDate", "input"],
    ["RegistrationExpiry", "input"],
    ["CrNumber", "input"],
    ["OrNumber", "input"],
    ["InsuranceExpiry", "input"],
    ["InsurancePolicyNumber", "input"],
    ["OwnershipTransferStatus", "select", ["data-second-hand-field"]],
    ["OwnershipTransferCompletedAt", "input", ["data-second-hand-field", "data-transfer-completed-field"]],
    ["RegistrationChangeReason", "input"],
];

function loadRegistration(prefix = "editVehicle") {
    const elements = {};
    const form = new FakeElement("form");
    const register = (element, id) => {
        element.id = id;
        elements[id] = element;
        return element;
    };

    const plain = form.appendChild(new FakeElement("div"));
    plain.appendChild(register(new FakeElement("select"), `${prefix}Condition`));
    plain.appendChild(register(new FakeElement("select"), `${prefix}Powertrain`));
    plain.appendChild(register(new FakeElement("select"), `${prefix}Type`));

    const hintWrapper = form.appendChild(new FakeElement("div", ["data-registration-section"]));
    hintWrapper.appendChild(register(new FakeElement("small"), `${prefix}RegistrationWorkflowHint`));

    REGISTRATION_INPUTS.forEach(([suffix, tag, attributes = []]) => {
        const wrapper = form.appendChild(new FakeElement("div", ["data-registration-section", ...attributes]));
        wrapper.appendChild(register(new FakeElement(tag), `${prefix}${suffix}`));
    });

    const document = {
        getElementById: (id) => elements[id] || null,
        addEventListener: () => {},
    };
    const context = { window: {}, document, console };
    vm.createContext(context);
    vm.runInContext(script, context);

    const set = (suffix, value) => {
        elements[`${prefix}${suffix}`].value = value;
    };

    return { api: context.window.VehicleRegistrationFields, elements, form, set, el: (suffix) => elements[`${prefix}${suffix}`] };
}

test("sends registration expiry for every vehicle type, not only motorcycles", () => {
    assert.doesNotMatch(addScript, /=== "Motorcycle"\) \{[^}]*registration_expiry/s);
    assert.doesNotMatch(editScript, /=== "Motorcycle"\) \{[^}]*registration_expiry/s);
    assert.match(addScript, /VehicleRegistrationFields\?\.collect\("vehicle"\)/);
    assert.match(editScript, /VehicleRegistrationFields\?\.collect\("editVehicle"\)/);

    const { api, set } = loadRegistration();
    set("Type", "Ambulance");
    set("Condition", "brand_new");
    set("Powertrain", "diesel");
    set("RegistrationExpiry", "2027-05-31");

    assert.equal(api.collect("editVehicle").registration_expiry, "2027-05-31");
});

test("collects a brand-new record with normalized identifiers and no transfer fields", () => {
    const { api, set } = loadRegistration();
    set("Condition", "brand_new");
    set("Powertrain", "diesel");
    set("ConductionSticker", " cs-123 ");
    set("MvFileNumber", "mv-9");
    set("EngineNumber", "eng-1");
    set("RegistrationRecordStatus", "pending");
    set("OwnershipTransferStatus", "pending");

    const payload = api.collect("editVehicle");

    assert.equal(payload.conduction_sticker_number, "CS-123");
    assert.equal(payload.mv_file_number, "MV-9");
    assert.equal(payload.engine_number, "ENG-1");
    assert.equal(payload.registration_record_status, "pending");
    assert.equal(payload.chassis_number, null);
    assert.equal("ownership_transfer_status" in payload, false);
    assert.equal("ownership_transfer_completed_at" in payload, false);
    assert.equal("registration_change_reason" in payload, false);
});

test("shows transfer tracking only for second-hand vehicles and the completion date only once completed", () => {
    const { api, set, el } = loadRegistration();
    const transferWrapper = el("OwnershipTransferStatus").parent;
    const completedWrapper = el("OwnershipTransferCompletedAt").parent;

    set("Condition", "brand_new");
    api.apply("editVehicle");
    assert.equal(transferWrapper.hidden, true);
    assert.equal(el("OwnershipTransferStatus").disabled, true);
    assert.match(el("RegistrationWorkflowHint").textContent, /Brand-new vehicle: record the conduction sticker/);

    set("Condition", "second_hand");
    set("OwnershipTransferStatus", "pending");
    set("OwnershipTransferCompletedAt", "2026-10-01");
    api.apply("editVehicle");
    assert.equal(transferWrapper.hidden, false);
    assert.equal(completedWrapper.hidden, true);
    assert.match(el("RegistrationWorkflowHint").textContent, /Second-hand vehicle: record the existing OR\/CR/);
    assert.match(el("RegistrationWorkflowHint").textContent, /Previous-owner details are not collected/);

    let payload = api.collect("editVehicle");
    assert.equal(payload.ownership_transfer_status, "pending");
    assert.equal(payload.ownership_transfer_completed_at, null);

    set("OwnershipTransferStatus", "completed");
    api.apply("editVehicle");
    assert.equal(completedWrapper.hidden, false);
    payload = api.collect("editVehicle");
    assert.equal(payload.ownership_transfer_completed_at, "2026-10-01");
});

test("hides and omits the engine number for battery-electric vehicles", () => {
    const { api, set, el } = loadRegistration();
    set("Condition", "brand_new");
    set("Powertrain", "electric");
    set("EngineNumber", "ENG-OLD");
    api.apply("editVehicle");

    assert.equal(el("EngineNumber").parent.hidden, true);
    assert.equal(el("EngineNumber").disabled, true);
    assert.equal("engine_number" in api.collect("editVehicle"), false);
});

test("populates the edit form without writing masked identifiers into inputs", () => {
    const { api, el } = loadRegistration();
    const vehicle = {
        registration_expiry: "2027-01-31T00:00:00.000000Z",
        insurance_expiry: "2027-02-28",
        vehicle_condition: "second_hand",
    };

    api.populate("editVehicle", vehicle, {
        identifiers_masked: false,
        identifiers: { mv_file_number: "MV-1", chassis_number: "CH-1" },
        registration_date: "2026-01-31",
        registration_record_status: "recorded",
        ownership_transfer_status: "in_progress",
    });

    assert.equal(el("MvFileNumber").value, "MV-1");
    assert.equal(el("RegistrationExpiry").value, "2027-01-31");
    assert.equal(el("RegistrationRecordStatus").value, "recorded");
    assert.equal(el("OwnershipTransferStatus").value, "in_progress");

    api.populate("editVehicle", vehicle, {
        identifiers_masked: true,
        identifiers: { mv_file_number: "••••MV-1" },
    });

    assert.equal(el("MvFileNumber").value, "");
});

test("keeps registration inputs locked for roles that cannot maintain registration records", () => {
    const { api, set, el } = loadRegistration();
    set("Condition", "second_hand");

    api.setAccess("editVehicle", false);
    api.apply("editVehicle");

    assert.equal(el("MvFileNumber").disabled, true);
    assert.equal(el("OwnershipTransferStatus").disabled, true);
    assert.equal(el("RegistrationChangeReason").disabled, true);

    api.setAccess("editVehicle", true);
    assert.equal(el("MvFileNumber").disabled, false);
    assert.equal(el("OwnershipTransferStatus").disabled, false);
});

test("includes a correction reason only when one is entered", () => {
    const { api, set } = loadRegistration();
    set("Condition", "brand_new");
    set("RegistrationChangeReason", "  Typo in MV file  ");

    assert.equal(api.collect("editVehicle").registration_change_reason, "Typo in MV file");
});

test("renders the compliance assessment honestly in the details view", () => {
    const { api } = loadRegistration();
    const modal = new FakeElement("div");
    const ids = [
        "viewRegistrationStatus", "viewRegistrationRecord", "viewRegistrationDate", "viewInsuranceStatus",
        "viewVehicleIdentification", "viewConductionSticker", "viewMvFileNumber", "viewEngineNumber",
        "viewChassisNumber", "viewCrNumber", "viewOrNumber", "viewInsurancePolicyNumber",
        "viewOwnershipTransfer", "viewRegistrationGaps", "viewRegistrationBasis",
    ];
    const nodes = Object.fromEntries(ids.map((id) => {
        const node = modal.appendChild(new FakeElement("p"));
        node.id = id;
        return [id, node];
    }));

    api.renderView(modal, {
        identifiers_masked: true,
        identifiers: { mv_file_number: "••••T123", engine_number: null },
        registration_date: null,
        assessment: {
            registration: { label: "Expiring Soon", days_remaining: 20, record_status_label: "Recorded from documents" },
            insurance: { label: "Not Recorded", days_remaining: null },
            ownership_transfer: { label: "Transfer completed", completed_at: "2026-10-01" },
            identification: { label: "Temporary identifier only" },
            information_gaps: ["Insurance expiry is not recorded."],
            basis: "Assessed from internally recorded Fleet dates and references. Not verified with the LTO or the insurer.",
        },
    });

    assert.equal(nodes.viewRegistrationStatus.textContent, "Expiring Soon (20 days)");
    assert.equal(nodes.viewInsuranceStatus.textContent, "Not Recorded");
    assert.equal(nodes.viewMvFileNumber.textContent, "••••T123");
    assert.equal(nodes.viewEngineNumber.textContent, "Not recorded");
    assert.equal(nodes.viewRegistrationDate.textContent, "Not recorded");
    assert.equal(nodes.viewOwnershipTransfer.textContent, "Transfer completed on 2026-10-01");
    assert.equal(nodes.viewRegistrationGaps.textContent, "Insurance expiry is not recorded.");
    assert.match(nodes.viewRegistrationBasis.textContent, /Not verified with the LTO/);
    assert.doesNotMatch(JSON.stringify(ids.map((id) => nodes[id].textContent)), /Verified by LTO/i);
});
