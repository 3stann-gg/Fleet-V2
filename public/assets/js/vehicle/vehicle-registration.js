/* ==========================================
   Vehicle Registration & Insurance Records
   Shared by the add, edit and view vehicle modals.
   Internal Fleet records only: nothing here is an LTO verification.
========================================== */

(function () {
    const IDENTIFIER_FIELDS = {
        conduction_sticker_number: "ConductionSticker",
        mv_file_number: "MvFileNumber",
        engine_number: "EngineNumber",
        chassis_number: "ChassisNumber",
        certificate_of_registration_number: "CrNumber",
        official_receipt_number: "OrNumber",
        insurance_policy_number: "InsurancePolicyNumber",
    };

    const DATE_FIELDS = {
        registration_date: "RegistrationDate",
        registration_expiry: "RegistrationExpiry",
    };

    const WORKFLOW_HINTS = {
        brand_new:
            "Brand-new vehicle: record the conduction sticker until the permanent plate is issued, then the MV file, CR/OR references and registration dates once the documents are received. Leave anything not yet issued as Pending documentation.",
        second_hand:
            "Second-hand vehicle: record the existing OR/CR references and registration dates from the documents received, and track the ownership transfer to the hospital. Previous-owner details are not collected here.",
    };

    function field(prefix, suffix) {
        return document.getElementById(`${prefix}${suffix}`);
    }

    function value(prefix, suffix) {
        const input = field(prefix, suffix);
        if (!input) return undefined;
        const text = String(input.value ?? "").trim();
        return text === "" ? null : text;
    }

    function setValue(prefix, suffix, next) {
        const input = field(prefix, suffix);
        if (!input) return;
        const text = next == null ? "" : String(next);
        input.value = /^\d{4}-\d{2}-\d{2}/.test(text) ? text.slice(0, 10) : text;
    }

    function form(prefix) {
        return field(prefix, "Condition")?.closest?.("form") || null;
    }

    function toggle(wrapper, visible) {
        wrapper.hidden = !visible;
        wrapper.querySelectorAll("input, select, textarea").forEach((input) => {
            if (input.dataset.registrationLocked !== "true") {
                input.disabled = !visible;
            }
        });
    }

    /**
     * Show the workflow guidance and fields that apply to the selected condition and powertrain.
     */
    function apply(prefix) {
        const root = form(prefix);
        if (!root) return;

        const condition = field(prefix, "Condition")?.value || "";
        const isElectric = field(prefix, "Powertrain")?.value === "electric";
        const transferStatus = field(prefix, "OwnershipTransferStatus")?.value || "";

        root.querySelectorAll("[data-registration-engine-field]").forEach((wrapper) => toggle(wrapper, !isElectric));
        root.querySelectorAll("[data-second-hand-field]").forEach((wrapper) => {
            const visible = condition === "second_hand"
                && (!wrapper.hasAttribute("data-transfer-completed-field") || transferStatus === "completed");
            toggle(wrapper, visible);
        });

        const hint = field(prefix, "RegistrationWorkflowHint");
        if (hint) {
            hint.textContent = WORKFLOW_HINTS[condition]
                || "Select the vehicle condition to see which registration details to record.";
        }
    }

    function init(prefix) {
        const root = form(prefix);
        if (!root) return;

        if (root.dataset.registrationFieldsInitialized !== "true") {
            ["Condition", "Powertrain", "OwnershipTransferStatus"].forEach((suffix) => {
                field(prefix, suffix)?.addEventListener("change", () => apply(prefix));
            });
            root.dataset.registrationFieldsInitialized = "true";
        }

        apply(prefix);
    }

    /**
     * Registration payload for the add or edit request. Fields that do not apply to the selected
     * condition or powertrain are left out so stored history is never cleared by a hidden field.
     */
    function collect(prefix) {
        const condition = field(prefix, "Condition")?.value || "";
        const isElectric = field(prefix, "Powertrain")?.value === "electric";
        const payload = {};

        Object.entries(IDENTIFIER_FIELDS).forEach(([key, suffix]) => {
            if (key === "engine_number" && isElectric) return;
            const next = value(prefix, suffix);
            if (next !== undefined) payload[key] = next === null ? null : next.toUpperCase();
        });

        Object.entries(DATE_FIELDS).forEach(([key, suffix]) => {
            const next = value(prefix, suffix);
            if (next !== undefined) payload[key] = next;
        });

        const recordStatus = value(prefix, "RegistrationRecordStatus");
        if (recordStatus !== undefined) payload.registration_record_status = recordStatus;

        const insuranceExpiry = value(prefix, "InsuranceExpiry");
        if (insuranceExpiry !== undefined) payload.insurance_expiry = insuranceExpiry;

        if (condition === "second_hand") {
            const transferStatus = value(prefix, "OwnershipTransferStatus");
            payload.ownership_transfer_status = transferStatus ?? null;
            payload.ownership_transfer_completed_at = transferStatus === "completed"
                ? value(prefix, "OwnershipTransferCompletedAt") ?? null
                : null;
        }

        const reason = value(prefix, "RegistrationChangeReason");
        if (reason) payload.registration_change_reason = reason;

        return payload;
    }

    /**
     * Fill the edit form. Identifiers come from the server's registration presentation, never from
     * the vehicle list payload; masked identifiers are never written into inputs.
     */
    function populate(prefix, vehicle, registration) {
        const identifiers = registration?.identifiers_masked ? {} : (registration?.identifiers || {});

        Object.entries(IDENTIFIER_FIELDS).forEach(([key, suffix]) => setValue(prefix, suffix, identifiers[key]));
        setValue(prefix, "RegistrationDate", registration?.registration_date ?? vehicle?.registration_date);
        setValue(prefix, "RegistrationExpiry", vehicle?.registration_expiry);
        setValue(prefix, "InsuranceExpiry", vehicle?.insurance_expiry);
        setValue(prefix, "RegistrationRecordStatus", registration?.registration_record_status ?? vehicle?.registration_record_status);
        setValue(prefix, "OwnershipTransferStatus", registration?.ownership_transfer_status ?? vehicle?.ownership_transfer_status);
        setValue(prefix, "OwnershipTransferCompletedAt", registration?.ownership_transfer_completed_at ?? vehicle?.ownership_transfer_completed_at);
        setValue(prefix, "RegistrationChangeReason", "");

        apply(prefix);
    }

    /**
     * Lock or unlock every registration input for the current role. Locked inputs stay disabled
     * even when the condition or powertrain toggles their visibility.
     */
    function setAccess(prefix, enabled) {
        const root = form(prefix);
        if (!root) return;

        root.querySelectorAll("[data-registration-section] input, [data-registration-section] select").forEach((input) => {
            input.dataset.registrationLocked = enabled ? "false" : "true";
            input.disabled = !enabled;
        });

        if (enabled) apply(prefix);
    }

    function setText(modal, id, text, fallback = "Not recorded") {
        const element = modal?.querySelector?.(`#${id}`) || document.getElementById(id);
        if (element) element.textContent = text == null || text === "" ? fallback : String(text);
    }

    /**
     * Render the shared compliance assessment in the vehicle details modal.
     */
    function renderView(modal, registration) {
        const assessment = registration?.assessment || {};
        const identifiers = registration?.identifiers || {};
        const reg = assessment.registration || {};
        const insurance = assessment.insurance || {};
        const transfer = assessment.ownership_transfer || {};

        const regDays = reg.days_remaining == null ? "" : ` (${reg.days_remaining} day${Math.abs(reg.days_remaining) === 1 ? "" : "s"})`;
        const insuranceDays = insurance.days_remaining == null ? "" : ` (${insurance.days_remaining} day${Math.abs(insurance.days_remaining) === 1 ? "" : "s"})`;

        setText(modal, "viewRegistrationStatus", reg.label ? `${reg.label}${regDays}` : null, "Not Recorded");
        setText(modal, "viewRegistrationRecord", reg.record_status_label, "Not recorded");
        setText(modal, "viewRegistrationDate", registration?.registration_date);
        setText(modal, "viewInsuranceStatus", insurance.label ? `${insurance.label}${insuranceDays}` : null, "Not Recorded");
        setText(modal, "viewVehicleIdentification", assessment.identification?.label, "No identifier recorded");
        setText(modal, "viewConductionSticker", identifiers.conduction_sticker_number);
        setText(modal, "viewMvFileNumber", identifiers.mv_file_number);
        setText(modal, "viewEngineNumber", identifiers.engine_number);
        setText(modal, "viewChassisNumber", identifiers.chassis_number);
        setText(modal, "viewCrNumber", identifiers.certificate_of_registration_number);
        setText(modal, "viewOrNumber", identifiers.official_receipt_number);
        setText(modal, "viewInsurancePolicyNumber", identifiers.insurance_policy_number);
        setText(
            modal,
            "viewOwnershipTransfer",
            transfer.completed_at ? `${transfer.label} on ${transfer.completed_at}` : transfer.label,
            "Not Applicable",
        );
        setText(
            modal,
            "viewRegistrationGaps",
            (assessment.information_gaps || []).join(" "),
            "No registration information gaps recorded.",
        );
        setText(modal, "viewRegistrationBasis", assessment.basis, "");
    }

    window.VehicleRegistrationFields = { apply, init, collect, populate, setAccess, renderView };

    document.addEventListener("DOMContentLoaded", () => {
        init("vehicle");
        init("editVehicle");
    });
})();
