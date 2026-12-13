/* ==========================================
   Vehicle Odometer Correction (R-13)
   Four-eyes request / approve / reject panel in the View Vehicle modal.
   The server enforces every rule; this panel only reflects what it returns.
========================================== */

(function () {
    function csrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
    }

    function km(value) {
        const number = Number(value);

        return Number.isFinite(number)
            ? `${number.toLocaleString(undefined, { maximumFractionDigits: 2 })} km`
            : "Not available";
    }

    function when(value) {
        if (!value) {
            return "";
        }

        const date = new Date(value);

        return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleString();
    }

    function element(tag, options = {}, children = []) {
        const node = document.createElement(tag);

        if (options.className) {
            node.className = options.className;
        }

        if (options.text !== undefined) {
            node.textContent = options.text;
        }

        Object.entries(options.attrs || {}).forEach(([name, value]) => node.setAttribute(name, value));
        children.filter(Boolean).forEach((child) => node.appendChild(child));

        return node;
    }

    function line(label, value) {
        return element("p", { className: "odometer-correction-line" }, [
            element("strong", { text: `${label}: ` }),
            document.createTextNode(value || "Not provided"),
        ]);
    }

    async function send(url, payload) {
        const response = await fetch(url, {
            method: "POST",
            headers: {
                Accept: "application/json",
                "Content-Type": "application/json",
                "X-CSRF-TOKEN": csrfToken(),
            },
            body: JSON.stringify(payload),
        });
        const data = await response.json().catch(() => ({}));

        if (!response.ok || data.success === false) {
            throw new Error(data.message || "Unable to save the odometer correction.");
        }

        return data;
    }

    function applyResult(modal, vehicleId, data) {
        const state = data.odometer_state || null;
        const mileage = modal.querySelector("#viewMileage");
        const status = modal.querySelector("#viewMileageStatus");

        if (state && mileage) {
            mileage.textContent = state.reading_km == null ? state.label : km(state.reading_km);
        }

        if (state && status) {
            status.textContent = [state.label, state.source_label, state.gap].filter(Boolean).join(" · ");
        }

        renderView(modal, data.odometer_correction, vehicleId);
        window.showToast?.(data.message, "success");

        if (typeof loadVehicles === "function") {
            loadVehicles();
        }
    }

    function run(button, task) {
        button.disabled = true;

        return task()
            .catch((error) => window.showToast?.(error.message, "error"))
            .finally(() => {
                button.disabled = false;
            });
    }

    function pendingSection(modal, vehicleId, pending) {
        const section = element("div", { className: "odometer-correction-pending" }, [
            element("p", { className: "odometer-correction-title", text: "Pending correction" }),
            line("Requested change", `${km(pending.current_reading_km)} → ${km(pending.corrected_reading_km)}`),
            line("Reason", pending.reason),
            line("Evidence", pending.evidence_reference),
            line("Requested by", [pending.requested_by, when(pending.requested_at)].filter(Boolean).join(" · ")),
        ]);

        if (!pending.can_review) {
            section.appendChild(element("small", {
                className: "form-hint",
                text: pending.review_blocked_reason || "Waiting for approval by a Fleet Manager who did not request it.",
            }));

            return section;
        }

        const note = element("textarea", {
            attrs: { rows: "2", maxlength: "1000", placeholder: "Review note (required to reject)", "aria-label": "Review note" },
        });
        const approve = element("button", { className: "btn-primary", text: "Approve and apply", attrs: { type: "button" } });
        const reject = element("button", { className: "btn-outline", text: "Reject", attrs: { type: "button" } });

        approve.addEventListener("click", () => run(approve, async () => {
            const data = await send(`/fleet/odometer-corrections/${pending.id}/approve`, { review_note: note.value });
            applyResult(modal, vehicleId, data);
        }));
        reject.addEventListener("click", () => run(reject, async () => {
            const data = await send(`/fleet/odometer-corrections/${pending.id}/reject`, { review_note: note.value });
            applyResult(modal, vehicleId, data);
        }));

        section.append(note, element("div", { className: "odometer-correction-actions" }, [reject, approve]));

        return section;
    }

    function requestSection(modal, vehicleId) {
        const toggle = element("button", { className: "btn-outline", text: "Request odometer correction", attrs: { type: "button" } });
        const reading = element("input", { attrs: { type: "number", min: "0", step: "0.01", "aria-label": "Corrected reading (km)" } });
        const reason = element("textarea", {
            attrs: { rows: "2", maxlength: "1000", "aria-label": "Reason", placeholder: "Why the current reading is wrong (at least 10 characters)" },
        });
        const evidence = element("input", {
            attrs: { type: "text", maxlength: "255", "aria-label": "Evidence reference", placeholder: "Evidence reference, e.g. dashboard photo or service record (optional)" },
        });
        const submit = element("button", { className: "btn-primary", text: "Submit for approval", attrs: { type: "button" } });
        const form = element("div", { className: "odometer-correction-form" }, [
            element("label", { text: "Corrected reading (km)" }), reading,
            element("label", { text: "Reason" }), reason,
            element("label", { text: "Evidence reference" }), evidence,
            element("small", { className: "form-hint", text: "A different Fleet Manager must approve. Past fuel, trip and maintenance records are not changed." }),
            element("div", { className: "odometer-correction-actions" }, [submit]),
        ]);

        form.hidden = true;
        toggle.addEventListener("click", () => {
            form.hidden = !form.hidden;
        });
        submit.addEventListener("click", () => run(submit, async () => {
            const data = await send(`/fleet/${vehicleId}/odometer-corrections`, {
                corrected_reading_km: reading.value,
                reason: reason.value,
                evidence_reference: evidence.value,
            });
            applyResult(modal, vehicleId, data);
        }));

        return element("div", {}, [toggle, form]);
    }

    function historySection(history) {
        if (!history.length) {
            return null;
        }

        return element("details", { className: "odometer-correction-history" }, [
            element("summary", { text: `Correction history (${history.length})` }),
            ...history.map((item) => element("p", {
                className: "odometer-correction-line",
                text: `${item.status_label}: ${km(item.current_reading_km)} → ${km(item.corrected_reading_km)}`
                    + ` · requested by ${item.requested_by || "unknown"}`
                    + (item.reviewed_by ? ` · reviewed by ${item.reviewed_by} ${when(item.reviewed_at)}` : "")
                    + (item.review_note ? ` · note: ${item.review_note}` : ""),
            })),
        ]);
    }

    function renderView(modal, correction, vehicleId) {
        const container = modal?.querySelector("#viewOdometerCorrection");

        if (!container) {
            return;
        }

        container.replaceChildren();

        if (!correction) {
            container.hidden = true;

            return;
        }

        const parts = [
            correction.pending ? pendingSection(modal, vehicleId, correction.pending) : null,
            !correction.pending && correction.can_request ? requestSection(modal, vehicleId) : null,
            historySection(correction.history || []),
        ].filter(Boolean);

        container.hidden = parts.length === 0;
        container.append(element("label", { text: "Odometer Correction" }), ...parts);
    }

    window.VehicleOdometerCorrection = { renderView };
})();
