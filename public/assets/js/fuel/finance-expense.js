(() => {
    const modal = document.getElementById("viewFuelModal");
    const panel = modal?.querySelector("[data-finance-expense-url]");
    if (!panel) return;

    let activeLoad;
    let selectedFuelId;

    async function load(fuelId) {
        activeLoad?.abort();
        selectedFuelId = fuelId;
        panel.replaceChildren();
        panel.hidden = !fuelId;
        if (!fuelId) return;

        const controller = new AbortController();
        activeLoad = controller;
        panel.textContent = "Loading Finance expense…";
        try {
            const url = panel.dataset.financeExpenseUrl.replace("FUEL_RECORD_ID", encodeURIComponent(fuelId));
            const response = await fetch(url, {
                headers: { Accept: "text/html" },
                redirect: "error",
                cache: "no-store",
                signal: controller.signal,
            });
            if (activeLoad !== controller) return;
            if (response.status === 403) {
                panel.hidden = true;
                panel.replaceChildren();
                return;
            }
            if (!response.ok) throw new Error("Load failed");
            const markup = await response.text();
            if (activeLoad === controller) panel.innerHTML = markup;
        } catch {
            if (activeLoad === controller && !controller.signal.aborted) {
                panel.textContent = "Finance expense details are unavailable.";
            }
        }
    }

    new MutationObserver(() => {
        const fuelId = modal.dataset.fuelId;
        if (fuelId !== selectedFuelId) load(fuelId);
    }).observe(modal, { attributes: true, attributeFilter: ["data-fuel-id"] });

    panel.addEventListener("submit", async (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;

        event.preventDefault();
        const fuelId = selectedFuelId;
        const feedback = panel.querySelector("[data-expense-feedback]");
        const button = event.submitter;
        if (!button || button.disabled || !feedback) return;
        const receipt = form.querySelector("[data-receipt-max-bytes]");
        if (receipt && receipt.files[0]?.size > Number(receipt.dataset.receiptMaxBytes)) {
            feedback.textContent = `Choose a receipt no larger than ${Number(receipt.dataset.receiptMaxBytes).toLocaleString()} bytes.`;
            receipt.focus();
            return;
        }
        button.disabled = true;
        feedback.textContent = form.action.includes("/operation/") ? "Contacting Finance…" : "Saving…";

        try {
            const response = await fetch(form.action, {
                method: "POST",
                headers: { Accept: "application/json" },
                redirect: "error",
                body: new FormData(form),
            });
            const result = await response.json();
            if (selectedFuelId !== fuelId || !form.isConnected) return;
            if (!response.ok) {
                feedback.textContent = Object.values(result.errors ?? {}).flat().join(" ")
                    || result.message || "The expense could not be saved.";
                return;
            }
            await load(fuelId);
            const updatedFeedback = panel.querySelector("[data-expense-feedback]");
            if (updatedFeedback) updatedFeedback.textContent = result.message;
        } catch {
            feedback.textContent = "The expense could not be saved.";
        } finally {
            button.disabled = false;
        }
    });
})();
