document.addEventListener("DOMContentLoaded", () => {
    const baseUrl = window.TRAFFIC_VIOLATION_ROUTES?.base || "/traffic-violations";
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    const formModal = document.getElementById("trafficViolationFormModal");
    const recordForm = document.getElementById("trafficViolationForm");
    const filterForm = document.getElementById("trafficViolationFilterForm");
    const archiveModal = document.getElementById("trafficViolationArchiveModal");
    const archiveForm = document.getElementById("trafficViolationArchiveForm");
    const modalOpeners = new WeakMap();

    if (filterForm && filterForm.dataset.autoFilterInitialized !== "true") {
        filterForm.dataset.autoFilterInitialized = "true";

        const searchInput = document.getElementById("trafficViolationSearch");
        const refreshButton = document.getElementById("refreshTrafficViolations");
        const automaticFilterNames = [
            "violation_type",
            "responsibility",
            "status",
            "payment_status",
            "date_from",
            "date_to",
            "show_archived",
        ];
        let searchDebounceTimer;
        let isFilterSubmitting = false;
        let lastSubmittedSearch = searchInput?.value ?? "";

        function submitFilters() {
            window.clearTimeout(searchDebounceTimer);

            if (isFilterSubmitting) return;

            if (typeof filterForm.requestSubmit === "function") {
                filterForm.requestSubmit();
                return;
            }

            isFilterSubmitting = true;
            filterForm.submit();
        }

        filterForm.addEventListener("submit", (event) => {
            window.clearTimeout(searchDebounceTimer);

            if (isFilterSubmitting) {
                event.preventDefault();
                return;
            }

            isFilterSubmitting = true;
        });

        searchInput?.addEventListener("input", () => {
            window.clearTimeout(searchDebounceTimer);
            const currentSearch = searchInput.value;

            if (currentSearch === lastSubmittedSearch) return;

            searchDebounceTimer = window.setTimeout(() => {
                lastSubmittedSearch = currentSearch;
                submitFilters();
            }, 450);
        });

        automaticFilterNames.forEach((name) => {
            filterForm.elements.namedItem(name)?.addEventListener("change", submitFilters);
        });

        refreshButton?.addEventListener("click", () => {
            if (refreshButton.disabled) return;

            refreshButton.disabled = true;
            refreshButton.setAttribute("aria-busy", "true");
            window.location.reload();
        });
    }

    function openModal(modal, focusTarget) {
        if (!modal) return;
        const scrollableBody = modal.querySelector(".modal-body");
        if (scrollableBody) scrollableBody.scrollTop = 0;
        modal.classList.add("show");
        document.body.style.overflow = "hidden";
        if (focusTarget) {
            modalOpeners.set(modal, document.activeElement);
            focusTarget.focus();
        }
    }

    function closeModal(modal) {
        if (!modal) return;
        modal.classList.remove("show");
        if (!document.querySelector(".modal-overlay.show")) document.body.style.overflow = "";
        modalOpeners.get(modal)?.focus();
        modalOpeners.delete(modal);
    }

    document.querySelectorAll("[data-close-modal]").forEach((button) => {
        button.addEventListener("click", () => closeModal(button.closest(".modal-overlay")));
    });
    document.querySelectorAll(".modal-overlay").forEach((modal) => {
        modal.addEventListener("click", (event) => {
            if (event.target === modal) closeModal(modal);
        });
    });
    document.addEventListener("keydown", (event) => {
        if (event.key === "Escape") document.querySelectorAll(".modal-overlay.show").forEach(closeModal);
    });

    async function request(url, options = {}) {
        const response = await fetch(url, {
            ...options,
            credentials: "same-origin",
            headers: {
                Accept: "application/json",
                "Content-Type": "application/json",
                "X-CSRF-TOKEN": csrf,
                ...(options.headers || {}),
            },
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            const validation = data.errors ? Object.values(data.errors).flat().join(" ") : "";
            throw new Error(validation || data.message || "Unable to complete the request.");
        }
        return data;
    }

    function formPayload(form) {
        const payload = {};
        new FormData(form).forEach((value, key) => {
            payload[key] = typeof value === "string" && value.trim() === "" ? null : value;
        });
        return payload;
    }

    function value(value) {
        return value === null || value === undefined || value === "" ? "Not recorded" : value;
    }

    function setFormValues(form, record, prefix = "") {
        if (!form) return;
        form.querySelectorAll("[name]").forEach((field) => {
            const key = field.name;
            let fieldValue = record[key] ?? "";
            if (key === "violation_time" && typeof fieldValue === "string") fieldValue = fieldValue.slice(0, 5);
            field.value = fieldValue;
        });
        if (prefix) document.getElementById(prefix).value = record.id;
    }

    function displayError(elementId, error) {
        const element = document.getElementById(elementId);
        if (!element) return;
        element.textContent = error.message;
        element.hidden = false;
    }

    function clearError(elementId) {
        const element = document.getElementById(elementId);
        if (element) element.hidden = true;
    }

    document.getElementById("addTrafficViolationBtn")?.addEventListener("click", () => {
        recordForm.reset();
        document.getElementById("trafficViolationId").value = "";
        document.getElementById("trafficViolationFormTitle").textContent = "Add Traffic Violation";
        document.getElementById("violation_date").value = new Date().toISOString().slice(0, 10);
        clearError("trafficViolationFormError");
        updateDispatchContext();
        updateSelectionContext();
        openModal(formModal);
    });

    const dispatchSelect = document.getElementById("dispatch_id");
    const driverSelect = document.getElementById("driver_id");
    const vehicleSelect = document.getElementById("vehicle_id");

    function updateDispatchContext() {
        if (!dispatchSelect) return;
        const selected = dispatchSelect.selectedOptions[0];
        const warning = document.getElementById("dispatchMismatchWarning");
        const tripInput = document.getElementById("trip_log_id");
        const reservationInput = document.getElementById("reservation_id");
        tripInput.value = selected?.dataset.trip || "";
        reservationInput.value = selected?.dataset.reservation || "";
        const mismatches = [];
        if (selected?.value && driverSelect?.value && selected.dataset.driver && driverSelect.value !== selected.dataset.driver) mismatches.push("driver");
        if (selected?.value && vehicleSelect?.value && selected.dataset.vehicle && vehicleSelect.value !== selected.dataset.vehicle) mismatches.push("vehicle");
        if (warning) {
            warning.hidden = mismatches.length === 0;
            warning.textContent = mismatches.length
                ? `Warning: the selected ${mismatches.join(" and ")} differs from the related dispatch. Your selections will not be overwritten.`
                : "";
        }
    }

    function updateSelectionContext() {
        const driverContext = document.getElementById("driverContext");
        const vehicleContext = document.getElementById("vehicleContext");
        if (driverContext) driverContext.textContent = driverSelect?.selectedOptions[0]?.dataset.context || "";
        if (vehicleContext) vehicleContext.textContent = vehicleSelect?.selectedOptions[0]?.dataset.context || "";
    }

    [dispatchSelect, driverSelect, vehicleSelect].forEach((field) => field?.addEventListener("change", () => {
        updateDispatchContext();
        updateSelectionContext();
    }));

    recordForm?.addEventListener("submit", async (event) => {
        event.preventDefault();
        clearError("trafficViolationFormError");
        const id = document.getElementById("trafficViolationId").value;
        try {
            const data = await request(id ? `${baseUrl}/${id}` : baseUrl, {
                method: id ? "PUT" : "POST",
                body: JSON.stringify(formPayload(recordForm)),
            });
            window.showToast?.(data.message, "success");
            window.location.reload();
        } catch (error) {
            displayError("trafficViolationFormError", error);
        }
    });

    document.querySelectorAll(".traffic-action").forEach((button) => {
        button.addEventListener("click", async () => {
            const { action, id } = button.dataset;
            try {
                if (action === "archive" || action === "restore") {
                    if (!archiveForm || archiveForm.dataset.saving === "true") return;
                    const label = action === "archive" ? "Archive" : "Restore";
                    archiveForm.reset();
                    archiveForm.dataset.action = action;
                    archiveForm.dataset.recordId = id;
                    document.getElementById("trafficViolationArchiveTitle").textContent = `${label} Traffic Violation`;
                    document.getElementById("trafficViolationArchiveSubmit").textContent = label;
                    clearError("trafficViolationArchiveError");
                    openModal(archiveModal, document.getElementById("trafficViolationArchiveReason"));
                    return;
                }

                const { traffic_violation: record, review_statuses: reviewStatuses = [] } = await request(`${baseUrl}/${id}`);
                if (action === "view") {
                    const details = document.getElementById("trafficViolationDetails");
                    const driverName = record.driver ? `${record.driver.first_name} ${record.driver.last_name}` : "Not identified";
                    const sections = [
                        {
                            title: "Citation",
                            rows: {
                                "Citation Number": value(record.citation_number),
                                Date: value(record.violation_date),
                                Time: value(record.violation_time),
                                "Issuing Agency": value(record.issuing_agency),
                                Location: value(record.location),
                                Violation: value(record.violation_type_label),
                                Description: value(record.description),
                            },
                        },
                        {
                            title: "Driver / Vehicle",
                            rows: {
                                Vehicle: value(record.vehicle?.plate_number),
                                Driver: driverName,
                            },
                        },
                        {
                            title: "Dispatch / Trip Context",
                            rows: {
                                Dispatch: value(record.dispatch?.dispatch_number),
                            },
                        },
                        {
                            title: "Responsibility & Status",
                            rows: {
                                Responsibility: value(record.responsibility_label),
                                Status: value(record.status_label),
                                "Responsibility Notes": value(record.responsibility_notes),
                            },
                        },
                    ];
                    if (Object.hasOwn(record, "fine_amount")) {
                        sections.push({
                            title: "Fine & Payment",
                            rows: {
                                "Fine Amount": record.fine_amount === null ? "Not recorded" : `₱${Number(record.fine_amount).toLocaleString(undefined, { minimumFractionDigits: 2 })}`,
                                "Due Date": value(record.due_date),
                                "Payment Status": value(record.payment_status_label),
                                "Payment Date": value(record.payment_date),
                                "Payment Reference": value(record.payment_reference),
                                "Settlement Notes": value(record.settlement_notes),
                            },
                        });
                    }
                    sections.push({
                        title: "Additional Notes",
                        rows: { Notes: value(record.notes) },
                    });
                    details.replaceChildren(...sections.map((section) => {
                        const group = document.createElement("section");
                        group.className = "traffic-detail-section";
                        const heading = document.createElement("h3");
                        heading.textContent = section.title;
                        const list = document.createElement("dl");
                        list.className = "traffic-detail-grid";
                        Object.entries(section.rows).forEach(([label, detail]) => {
                            const wrapper = document.createElement("div");
                            wrapper.className = "traffic-detail-item";
                            if (["Description", "Responsibility Notes", "Settlement Notes", "Notes"].includes(label)) {
                                wrapper.classList.add("traffic-span-2");
                            }
                            const term = document.createElement("dt");
                            const description = document.createElement("dd");
                            term.textContent = label;
                            description.textContent = detail;
                            wrapper.append(term, description);
                            list.appendChild(wrapper);
                        });
                        group.append(heading, list);
                        return group;
                    }));
                    openModal(document.getElementById("viewTrafficViolationModal"));
                } else if (action === "edit") {
                    recordForm.reset();
                    setFormValues(recordForm, record, "trafficViolationId");
                    document.getElementById("trafficViolationFormTitle").textContent = "Edit Traffic Violation";
                    updateDispatchContext();
                    updateSelectionContext();
                    openModal(formModal);
                } else if (action === "review") {
                    const form = document.getElementById("reviewTrafficViolationForm");
                    const status = document.getElementById("reviewStatus");
                    for (const option of status.options) {
                        option.disabled = !reviewStatuses.includes(option.value);
                    }
                    setFormValues(form, record, "reviewViolationId");
                    openModal(document.getElementById("reviewTrafficViolationModal"), document.getElementById("reviewResponsibility"));
                } else if (action === "settlement") {
                    const form = document.getElementById("settlementTrafficViolationForm");
                    setFormValues(form, record, "settlementViolationId");
                    openModal(document.getElementById("settlementTrafficViolationModal"));
                }
            } catch (error) {
                window.showToast?.(error.message, "error");
            }
        });
    });

    archiveForm?.addEventListener("submit", async (event) => {
        event.preventDefault();
        if (archiveForm.dataset.saving === "true") return;
        const { action, recordId } = archiveForm.dataset;
        if (!["archive", "restore"].includes(action) || !recordId) return;
        const submit = document.getElementById("trafficViolationArchiveSubmit");
        archiveForm.dataset.saving = "true";
        submit.disabled = true;
        clearError("trafficViolationArchiveError");
        try {
            const data = await request(`${baseUrl}/${recordId}/${action}`, {
                method: "POST",
                body: JSON.stringify(formPayload(archiveForm)),
            });
            window.showToast?.(data.message, "success");
            window.location.reload();
        } catch (error) {
            displayError("trafficViolationArchiveError", error);
            delete archiveForm.dataset.saving;
            submit.disabled = false;
        }
    });

    document.getElementById("reviewTrafficViolationForm")?.addEventListener("submit", async (event) => {
        event.preventDefault();
        clearError("reviewTrafficViolationError");
        try {
            const id = document.getElementById("reviewViolationId").value;
            const data = await request(`${baseUrl}/${id}/review`, { method: "PUT", body: JSON.stringify(formPayload(event.currentTarget)) });
            window.showToast?.(data.message, "success");
            window.location.reload();
        } catch (error) { displayError("reviewTrafficViolationError", error); }
    });

    document.getElementById("settlementTrafficViolationForm")?.addEventListener("submit", async (event) => {
        event.preventDefault();
        clearError("settlementTrafficViolationError");
        try {
            const id = document.getElementById("settlementViolationId").value;
            const data = await request(`${baseUrl}/${id}/settlement`, { method: "PUT", body: JSON.stringify(formPayload(event.currentTarget)) });
            window.showToast?.(data.message, "success");
            window.location.reload();
        } catch (error) { displayError("settlementTrafficViolationError", error); }
    });
});
