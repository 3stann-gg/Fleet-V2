/*
|--------------------------------------------------------------------------
| Maintenance Planning (acquisition-aware preventive maintenance)
|--------------------------------------------------------------------------
|
| Brand-new vehicles: first-service plan anchored on the recorded acquisition.
| Second-hand vehicles: intake assessment, then a periodic plan anchored on
| the last verified service. Intervals are entered by authorized personnel
| with their source; no manufacturer default is shown or assumed.
| Server-side policy enforces every permission; checks here are UX only.
|
*/

const PLANNING_STATE_CLASSES = {
    overdue: "danger",
    due: "danger",
    upcoming: "warning",
    unconfirmed: "warning",
    not_configured: "muted",
    not_yet_due: "success",
    completed: "success",
    retired: "muted",
};

function planningPlanTypeOptions(condition) {
    if (condition === "brand_new") {
        return ["first_service", "periodic"];
    }

    if (condition === "second_hand") {
        return ["periodic"];
    }

    return [];
}

function planningWorkflow(summary) {
    if (summary?.condition === "brand_new") {
        return {
            key: "brand_new",
            title: "Brand-new vehicle: first-service workflow",
            steps: [
                "Record the actual acquisition odometer (it is never assumed to be zero).",
                "Configure the first-service interval from the manufacturer documentation or an authorized assessment.",
                "Link the first-service work order to the plan and record the actual service date and odometer on completion.",
                "Configure a periodic plan for later services.",
            ],
        };
    }

    if (summary?.condition === "second_hand") {
        return {
            key: "second_hand",
            title: "Second-hand vehicle: intake workflow",
            steps: [
                "Record the acquisition odometer and the availability of previous maintenance history.",
                "Record the last verified service only when it is supported by records.",
                "When history is not verified, an intake inspection is recommended (advisory only).",
                "Configure the periodic plan from the authorized assessment.",
            ],
        };
    }

    return {
        key: "unknown",
        title: "Acquisition condition not recorded",
        steps: [
            "Record whether the vehicle is brand-new or second-hand in Vehicle Management before planning.",
        ],
    };
}

function planningNumberOrNull(value) {
    if (value === null || value === undefined) {
        return null;
    }

    const text = String(value).trim();

    if (text === "") {
        return null;
    }

    const number = Number(text);

    return Number.isFinite(number) ? number : text;
}

function planningTextOrNull(value) {
    const text = String(value ?? "").trim();

    return text === "" ? null : text;
}

function buildPlanPayload(values) {
    const unit = planningTextOrNull(values.time_interval_unit);
    const timeValue = planningNumberOrNull(values.time_interval_value);

    return {
        plan_type: values.plan_type,
        time_interval_value: timeValue,
        time_interval_unit: timeValue === null ? null : unit,
        preserve_month_end: unit === "months" && timeValue !== null && values.preserve_month_end === true,
        mileage_interval_km: planningNumberOrNull(values.mileage_interval_km),
        basis_source: planningTextOrNull(values.basis_source),
        basis_reference: planningTextOrNull(values.basis_reference),
        anchor_date: values.plan_type === "first_service" ? null : planningTextOrNull(values.anchor_date),
        anchor_odometer: values.plan_type === "first_service" ? null : planningNumberOrNull(values.anchor_odometer),
        change_reason: planningTextOrNull(values.change_reason),
    };
}

function buildIntakePayload(values, condition) {
    const payload = {
        acquisition_odometer: planningNumberOrNull(values.acquisition_odometer),
        change_reason: planningTextOrNull(values.change_reason),
    };

    if (condition !== "second_hand") {
        return payload;
    }

    const history = planningTextOrNull(values.maintenance_history_status);
    const unavailable = history === "unavailable";

    return {
        ...payload,
        maintenance_history_status: history,
        last_verified_service_date: unavailable ? null : planningTextOrNull(values.last_verified_service_date),
        last_verified_service_odometer: unavailable ? null : planningNumberOrNull(values.last_verified_service_odometer),
        known_maintenance_issues: planningTextOrNull(values.known_maintenance_issues),
    };
}

function planningFormatKm(value) {
    return `${Number(value).toLocaleString("en-US", { maximumFractionDigits: 0 })} km`;
}

function describePlanEvaluation(evaluation) {
    const lines = [];
    const time = evaluation.time || {};
    const mileage = evaluation.mileage || {};

    if (time.configured) {
        lines.push(
            time.next_date
                ? `Calendar: every ${time.interval}; next ${time.next_date} (${time.label}).`
                : `Calendar: every ${time.interval}; ${time.label}.`,
        );
    }

    if (mileage.configured) {
        if (mileage.next_odometer !== null && mileage.km_remaining !== null) {
            lines.push(
                `Mileage: every ${planningFormatKm(mileage.interval_km)}; next at ${planningFormatKm(mileage.next_odometer)}; ` +
                    `${mileage.km_remaining < 0 ? `${planningFormatKm(Math.abs(mileage.km_remaining))} past threshold` : `${planningFormatKm(mileage.km_remaining)} remaining`} (${mileage.label}).`,
            );
        } else {
            lines.push(`Mileage: every ${planningFormatKm(mileage.interval_km)}; ${mileage.label}.`);
        }
    }

    (evaluation.information_gaps || []).forEach((gap) => lines.push(gap));
    lines.push(`Basis: ${evaluation.basis?.source_label || "Not recorded"} — ${evaluation.basis?.reference || ""}`.trim());

    return lines;
}

function planningElement(tag, text, className) {
    const element = document.createElement(tag);

    if (text !== undefined && text !== null) {
        element.textContent = text;
    }

    if (className) {
        element.className = className;
    }

    return element;
}

function planningBadge(state, label) {
    return planningElement("span", label, `planning-badge planning-badge-${PLANNING_STATE_CLASSES[state] || "muted"}`);
}

function renderPlanningSummary(container, summary, options = {}) {
    const workflow = planningWorkflow(summary);
    const section = planningElement("div", null, `planning-summary planning-workflow-${workflow.key}`);
    section.dataset.workflow = workflow.key;

    const heading = planningElement("div", null, "planning-summary-heading");
    heading.append(planningElement("h3", workflow.title), planningBadge(summary.state, summary.label));
    section.appendChild(heading);

    const steps = planningElement("ol", null, "planning-steps");
    workflow.steps.forEach((step) => steps.appendChild(planningElement("li", step)));
    section.appendChild(steps);

    const facts = planningElement("dl", null, "planning-facts");
    const fact = (label, value) => {
        facts.append(planningElement("dt", label), planningElement("dd", value ?? "Not recorded"));
    };
    fact("Acquisition date", summary.acquisition?.date);
    fact("Acquisition odometer", summary.acquisition?.odometer === null ? null : planningFormatKm(summary.acquisition.odometer));
    fact("Current odometer", summary.current_odometer === null ? null : planningFormatKm(summary.current_odometer));

    if (workflow.key === "second_hand") {
        fact("Previous history", summary.intake?.history_status_label);
        fact("Last verified service", summary.intake?.last_verified_service_date);
        fact(
            "Last verified service odometer",
            summary.intake?.last_verified_service_odometer === null ? null : planningFormatKm(summary.intake.last_verified_service_odometer),
        );
        fact("Known issues", summary.intake?.known_issues);
    }

    section.appendChild(facts);

    if ((summary.advisories || []).length > 0) {
        const advisories = planningElement("ul", null, "planning-advisories");
        summary.advisories.forEach((advisory) => {
            const item = planningElement("li", advisory.message);
            item.dataset.code = advisory.code;
            advisories.appendChild(item);
        });
        section.appendChild(advisories);
    }

    const plans = planningElement("div", null, "planning-plans");
    [...(summary.plans || []), ...(summary.history || [])].forEach((evaluation) => {
        const card = planningElement("div", null, "planning-plan");
        card.dataset.planId = String(evaluation.plan_id);
        const title = planningElement("div", null, "planning-plan-title");
        title.append(planningElement("strong", `${evaluation.plan_type_label} #${evaluation.plan_id}`), planningBadge(evaluation.state, evaluation.label));
        card.appendChild(title);
        describePlanEvaluation(evaluation).forEach((line) => card.appendChild(planningElement("p", line)));

        if (options.canManage && evaluation.status === "active") {
            const actions = planningElement("div", null, "planning-plan-actions");
            const edit = planningElement("button", "Change interval / reschedule", "btn-secondary");
            edit.type = "button";
            edit.addEventListener("click", () => options.onEdit?.(evaluation));
            const retire = planningElement("button", "Retire plan", "btn-secondary");
            retire.type = "button";
            retire.addEventListener("click", () => options.onRetire?.(evaluation));
            actions.append(edit, retire);
            card.appendChild(actions);
        }

        plans.appendChild(card);
    });

    if (plans.children.length === 0) {
        plans.appendChild(planningElement("p", "No maintenance plan is configured. No due date is calculated.", "planning-empty"));
    }

    section.appendChild(plans);
    container.replaceChildren(section);

    return section;
}

async function planningRequest(url, method = "GET", body = null) {
    const response = await fetch(url, {
        method,
        headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            "X-CSRF-TOKEN": document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "",
        },
        body: body === null ? undefined : JSON.stringify(body),
    });
    const data = await response.json().catch(() => ({}));

    if (!response.ok || data.success === false) {
        const errors = Object.values(data.errors || {}).flat();
        throw new Error(errors[0] || data.message || "The maintenance planning request failed.");
    }

    return data;
}

function populateMaintenancePlanLink(select, summary) {
    if (!select) {
        return;
    }

    const placeholder = planningElement("option", "Not linked to a plan");
    placeholder.value = "";
    const options = [placeholder];

    (summary?.plans || []).forEach((evaluation) => {
        const option = planningElement("option", `${evaluation.plan_type_label} #${evaluation.plan_id} (${evaluation.label})`);
        option.value = String(evaluation.plan_id);
        options.push(option);
    });

    select.replaceChildren(...options);
    select.value = "";
}

function initMaintenancePlanning() {
    const permissions = window.FLEET_RBAC?.maintenance || {};
    const canManage = permissions.canUpdate === true;
    const modal = document.getElementById("maintenancePlanningModal");
    const vehicleSelect = document.getElementById("planningVehicle");
    const summaryContainer = document.getElementById("planningSummary");
    const message = document.getElementById("planningMessage");
    const planForm = document.getElementById("planningPlanForm");
    const intakeForm = document.getElementById("planningIntakeForm");
    let currentSummary = null;
    let editingPlanId = null;

    const linkSelect = document.getElementById("maintenancePlanLink");
    document.getElementById("maintenanceVehicle")?.addEventListener("change", async (event) => {
        populateMaintenancePlanLink(linkSelect, null);

        if (!event.target.value) {
            return;
        }

        try {
            const data = await planningRequest(`/maintenance/planning/vehicles/${encodeURIComponent(event.target.value)}`);
            populateMaintenancePlanLink(linkSelect, data.planning);
        } catch (error) {
            populateMaintenancePlanLink(linkSelect, null);
        }
    });

    if (!modal || !vehicleSelect || !summaryContainer) {
        return;
    }

    const showMessage = (text, isError = false) => {
        if (message) {
            message.textContent = text;
            message.className = isError ? "planning-message planning-message-error" : "planning-message";
        }
    };

    const field = (id) => document.getElementById(id);

    const resetPlanForm = () => {
        editingPlanId = null;
        planForm?.reset();
        if (field("planningPlanType")) {
            field("planningPlanType").disabled = false;
        }
        if (field("planningPlanReasonGroup")) {
            field("planningPlanReasonGroup").hidden = true;
        }
        if (field("planningPlanSubmit")) {
            field("planningPlanSubmit").textContent = "Save plan";
        }
    };

    const syncForms = () => {
        const condition = currentSummary?.condition ?? null;
        const typeSelect = field("planningPlanType");

        if (typeSelect && editingPlanId === null) {
            const allowed = planningPlanTypeOptions(condition);
            [...typeSelect.options].forEach((option) => {
                option.hidden = option.value !== "" && !allowed.includes(option.value);
                option.disabled = option.hidden;
            });
            if (!allowed.includes(typeSelect.value)) {
                typeSelect.value = allowed[0] || "";
            }
        }

        const isFirstService = typeSelect?.value === "first_service";
        if (field("planningAnchorGroup")) {
            field("planningAnchorGroup").hidden = isFirstService;
        }

        const secondHand = condition === "second_hand";
        if (field("planningSecondHandFields")) {
            field("planningSecondHandFields").hidden = !secondHand;
        }
        if (planForm) {
            planForm.hidden = !canManage || condition === null;
        }
        if (intakeForm) {
            intakeForm.hidden = !canManage || condition === null;
        }

        const unavailable = field("planningHistoryStatus")?.value === "unavailable";
        if (field("planningLastServiceGroup")) {
            field("planningLastServiceGroup").hidden = !secondHand || unavailable;
        }
        if (field("planningMonthEndGroup")) {
            field("planningMonthEndGroup").hidden = field("planningTimeUnit")?.value !== "months";
        }
    };

    const loadSummary = async () => {
        if (!vehicleSelect.value) {
            summaryContainer.replaceChildren();
            currentSummary = null;
            syncForms();
            return;
        }

        const data = await planningRequest(`/maintenance/planning/vehicles/${encodeURIComponent(vehicleSelect.value)}`);
        applySummary(data.planning);
    };

    const applySummary = (summary) => {
        currentSummary = summary;
        renderPlanningSummary(summaryContainer, summary, {
            canManage,
            onEdit: (evaluation) => {
                editingPlanId = evaluation.plan_id;
                field("planningPlanType").value = evaluation.plan_type;
                field("planningPlanType").disabled = true;
                field("planningTimeValue").value = evaluation.time.configured ? evaluation.time.interval.split(" ")[0] : "";
                field("planningTimeUnit").value = evaluation.time.configured ? evaluation.time.interval.split(" ")[1] : "";
                field("planningMileage").value = evaluation.mileage.interval_km ?? "";
                field("planningBasisSource").value = evaluation.basis.source;
                field("planningBasisReference").value = evaluation.basis.reference;
                field("planningAnchorDate").value = evaluation.anchor.date ?? "";
                field("planningAnchorOdometer").value = evaluation.anchor.odometer ?? "";
                field("planningPlanReasonGroup").hidden = false;
                field("planningPlanSubmit").textContent = "Save changes";
                syncForms();
            },
            onRetire: async (evaluation) => {
                const reason = window.prompt(`Reason for retiring ${evaluation.plan_type_label} #${evaluation.plan_id}:`);
                if (!reason) {
                    return;
                }
                try {
                    const data = await planningRequest(`/maintenance/planning/plans/${evaluation.plan_id}/retire`, "POST", { change_reason: reason });
                    applySummary(data.planning);
                    showMessage(data.message);
                } catch (error) {
                    showMessage(error.message, true);
                }
            },
        });

        if (intakeForm) {
            field("planningAcquisitionOdometer").value = summary.acquisition?.odometer ?? "";
            field("planningHistoryStatus").value = summary.intake?.history_status ?? "";
            field("planningLastServiceDate").value = summary.intake?.last_verified_service_date ?? "";
            field("planningLastServiceOdometer").value = summary.intake?.last_verified_service_odometer ?? "";
            field("planningKnownIssues").value = summary.intake?.known_issues ?? "";
        }

        syncForms();
    };

    const openModal = async () => {
        modal.classList.add("show");
        showMessage("");

        try {
            const data = await planningRequest("/maintenance/planning/vehicles");
            const placeholder = planningElement("option", "Select vehicle");
            placeholder.value = "";
            vehicleSelect.replaceChildren(
                placeholder,
                ...data.vehicles.map((vehicle) => {
                    const option = planningElement(
                        "option",
                        `${vehicle.name}${vehicle.plate_number ? ` (${vehicle.plate_number})` : ""} — ${vehicle.planning.condition_label} · ${vehicle.planning.label}`,
                    );
                    option.value = String(vehicle.id);
                    return option;
                }),
            );
            summaryContainer.replaceChildren();
            currentSummary = null;
            resetPlanForm();
            syncForms();
        } catch (error) {
            showMessage(error.message, true);
        }
    };

    document.getElementById("maintenancePlanningBtn")?.addEventListener("click", openModal);
    document.getElementById("closeMaintenancePlanningModal")?.addEventListener("click", () => modal.classList.remove("show"));
    vehicleSelect.addEventListener("change", () => {
        resetPlanForm();
        loadSummary().catch((error) => showMessage(error.message, true));
    });
    ["planningPlanType", "planningTimeUnit", "planningHistoryStatus"].forEach((id) => field(id)?.addEventListener("change", syncForms));

    planForm?.addEventListener("submit", async (event) => {
        event.preventDefault();
        const payload = buildPlanPayload({
            plan_type: field("planningPlanType").value,
            time_interval_value: field("planningTimeValue").value,
            time_interval_unit: field("planningTimeUnit").value,
            preserve_month_end: field("planningMonthEnd")?.checked === true,
            mileage_interval_km: field("planningMileage").value,
            basis_source: field("planningBasisSource").value,
            basis_reference: field("planningBasisReference").value,
            anchor_date: field("planningAnchorDate").value,
            anchor_odometer: field("planningAnchorOdometer").value,
            change_reason: field("planningPlanReason")?.value,
        });

        try {
            const data = editingPlanId === null
                ? await planningRequest(`/maintenance/planning/vehicles/${encodeURIComponent(vehicleSelect.value)}/plans`, "POST", payload)
                : await planningRequest(`/maintenance/planning/plans/${editingPlanId}`, "PUT", payload);
            resetPlanForm();
            applySummary(data.planning);
            showMessage(data.message);
        } catch (error) {
            showMessage(error.message, true);
        }
    });

    intakeForm?.addEventListener("submit", async (event) => {
        event.preventDefault();
        const payload = buildIntakePayload(
            {
                acquisition_odometer: field("planningAcquisitionOdometer").value,
                maintenance_history_status: field("planningHistoryStatus").value,
                last_verified_service_date: field("planningLastServiceDate").value,
                last_verified_service_odometer: field("planningLastServiceOdometer").value,
                known_maintenance_issues: field("planningKnownIssues").value,
                change_reason: field("planningIntakeReason").value,
            },
            currentSummary?.condition ?? null,
        );

        try {
            const data = await planningRequest(`/maintenance/planning/vehicles/${encodeURIComponent(vehicleSelect.value)}/intake`, "PUT", payload);
            field("planningIntakeReason").value = "";
            applySummary(data.planning);
            showMessage(data.message);
        } catch (error) {
            showMessage(error.message, true);
        }
    });
}

if (typeof document !== "undefined" && typeof document.addEventListener === "function") {
    document.addEventListener("DOMContentLoaded", initMaintenancePlanning);
}
