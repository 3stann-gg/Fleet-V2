/* ==========================================
   HIMS Fleet - Rule-based Dispatch Recommendation
   Decision support only: selecting a recommendation fills the
   dispatch form through the candidate comparison and never
   creates a dispatch or saves an assignment.
========================================== */

const DISPATCH_RECOMMENDATION_STALE_MS = 5 * 60 * 1000;

const dispatchRecommendationState = {
    token: 0,
    inFlight: false,
    reservationId: null,
    data: null,
    receivedAt: null,
};

function dispatchRecommendationElement(id) {
    return document.getElementById(id);
}

function setDispatchRecommendationText(id, text) {
    const element = dispatchRecommendationElement(id);
    if (element) {
        element.textContent = text;
    }
}

function setDispatchRecommendationMessage(text, state = "") {
    const element = dispatchRecommendationElement("dispatchRecommendationMessage");
    if (!element) {
        return;
    }
    element.textContent = text || "";
    element.dataset.state = state;
}

function setDispatchRecommendationBusy(isBusy) {
    const loading = dispatchRecommendationElement("dispatchRecommendationLoading");
    if (loading) {
        loading.hidden = !isBusy;
    }
    ["dispatchRecommendationGenerate", "dispatchRecommendationRefresh"].forEach((id) => {
        const button = dispatchRecommendationElement(id);
        if (button) {
            button.disabled = isBusy;
        }
    });
}

function setDispatchRecommendationSelectable(isSelectable) {
    const button = dispatchRecommendationElement("dispatchRecommendationSelect");
    if (button) {
        button.disabled = !isSelectable;
    }
}

function dispatchRecommendationIsStale(nowMs = Date.now()) {
    const receivedAt = dispatchRecommendationState.receivedAt;
    return receivedAt === null || nowMs - receivedAt > DISPATCH_RECOMMENDATION_STALE_MS;
}

function appendDispatchRecommendationItem(list, text) {
    const item = document.createElement("li");
    item.textContent = text;
    list.appendChild(item);
}

function formatDispatchRecommendationTime(value) {
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? "Unknown" : date.toLocaleString();
}

function dispatchRecommendationFactorValue(factor) {
    if (factor.status === "unavailable") {
        return `Unavailable (0/${factor.max_points})`;
    }
    if (factor.status === "disabled") {
        return `Not enabled (0/${factor.max_points})`;
    }
    return `${factor.points}/${factor.max_points}`;
}

function renderDispatchRecommendationFactors(factors) {
    const list = dispatchRecommendationElement("dispatchRecommendationFactors");
    if (!list) {
        return;
    }
    list.replaceChildren();
    (factors || []).forEach((factor) => {
        const row = document.createElement("div");
        row.className = "dispatch-ai-score-row";
        row.dataset.factor = factor.key;
        row.dataset.status = factor.status;

        const label = document.createElement("div");
        label.className = "dispatch-ai-score-row-label";
        const title = document.createElement("strong");
        title.textContent = factor.label;
        const detail = document.createElement("small");
        detail.textContent = factor.detail;
        label.append(title, detail);

        const value = document.createElement("span");
        value.className = "dispatch-ai-score-row-value";
        value.textContent = dispatchRecommendationFactorValue(factor);

        const track = document.createElement("div");
        track.className = "dispatch-ai-score-track";
        const fill = document.createElement("div");
        fill.className = "dispatch-ai-score-fill";
        const ratio = factor.max_points > 0 ? factor.points / factor.max_points : 0;
        fill.style.width = `${Math.round(Math.max(0, Math.min(1, ratio)) * 100)}%`;
        track.appendChild(fill);

        row.append(label, value, track);
        list.appendChild(row);
    });
}

function clearDispatchRecommendation() {
    dispatchRecommendationState.token += 1;
    dispatchRecommendationState.inFlight = false;
    dispatchRecommendationState.reservationId = null;
    dispatchRecommendationState.data = null;
    dispatchRecommendationState.receivedAt = null;

    const result = dispatchRecommendationElement("dispatchRecommendationResult");
    if (result) {
        result.hidden = true;
    }
    const refresh = dispatchRecommendationElement("dispatchRecommendationRefresh");
    if (refresh) {
        refresh.hidden = true;
    }
    setDispatchRecommendationBusy(false);
    setDispatchRecommendationSelectable(false);
    setDispatchRecommendationMessage("");
    setDispatchRecommendationText("dispatchRecommendationScore", "—");
}

function renderDispatchRecommendation(data) {
    const recommended = data.recommended || null;
    const result = dispatchRecommendationElement("dispatchRecommendationResult");
    if (result) {
        result.hidden = false;
    }
    const refresh = dispatchRecommendationElement("dispatchRecommendationRefresh");
    if (refresh) {
        refresh.hidden = false;
    }

    setDispatchRecommendationText(
        "dispatchRecommendationEligible",
        `${data.eligible_count ?? 0} of ${data.evaluated_pair_count ?? 0}`,
    );
    setDispatchRecommendationText(
        "dispatchRecommendationGeneratedAt",
        formatDispatchRecommendationTime(data.generated_at),
    );
    setDispatchRecommendationText("dispatchRecommendationNotice", data.notice || "");

    const advisories = dispatchRecommendationElement("dispatchRecommendationAdvisories");
    const alternatives = dispatchRecommendationElement("dispatchRecommendationAlternatives");
    advisories?.replaceChildren();
    alternatives?.replaceChildren();

    if (!recommended) {
        setDispatchRecommendationText("dispatchRecommendationScore", "No eligible pair");
        setDispatchRecommendationText("dispatchRecommendationVehicle", "—");
        setDispatchRecommendationText("dispatchRecommendationDriver", "—");
        setDispatchRecommendationText("dispatchRecommendationTotal", "—");
        renderDispatchRecommendationFactors([]);
        setDispatchRecommendationSelectable(false);
        setDispatchRecommendationMessage(
            data.message || "No vehicle and driver pair currently meets the mandatory dispatch requirements.",
            "empty",
        );
        return;
    }

    const score = `${recommended.score}/${recommended.max_score}`;
    setDispatchRecommendationText("dispatchRecommendationScore", `Suitability score ${score}`);
    setDispatchRecommendationText("dispatchRecommendationTotal", score);
    setDispatchRecommendationText(
        "dispatchRecommendationVehicle",
        [recommended.vehicle_label, recommended.plate_number].filter(Boolean).join(" · ") || "—",
    );
    setDispatchRecommendationText("dispatchRecommendationDriver", recommended.driver_name || "—");
    renderDispatchRecommendationFactors(recommended.factors);

    if (advisories) {
        (recommended.data_gaps || []).forEach((gap) =>
            appendDispatchRecommendationItem(advisories, `Missing or stale data: ${gap}`),
        );
        (recommended.advisories || []).forEach((advisory) =>
            appendDispatchRecommendationItem(advisories, advisory),
        );
        if (advisories.children.length === 0) {
            appendDispatchRecommendationItem(advisories, "No advisories or missing data for this pair.");
        }
    }

    if (alternatives) {
        const others = (data.candidates || []).slice(1, 5);
        others.forEach((candidate) =>
            appendDispatchRecommendationItem(
                alternatives,
                `#${candidate.rank} ${candidate.vehicle_label} with ${candidate.driver_name}: ${candidate.score}/${candidate.max_score}`,
            ),
        );
        if (others.length === 0) {
            appendDispatchRecommendationItem(alternatives, "No other eligible pairs.");
        }
    }

    setDispatchRecommendationSelectable(true);
    setDispatchRecommendationMessage(data.message || "");
}

async function generateDispatchRecommendation() {
    if (!dispatchRecommendationElement("dispatchRecommendation")) {
        return null;
    }

    const reservationId = String(dispatchRecommendationElement("dispatchReservation")?.value || "");
    if (!reservationId) {
        setDispatchRecommendationMessage("Select a reservation first.", "error");
        return null;
    }
    if (dispatchRecommendationState.inFlight && dispatchRecommendationState.reservationId === reservationId) {
        return null;
    }

    const token = ++dispatchRecommendationState.token;
    dispatchRecommendationState.inFlight = true;
    dispatchRecommendationState.reservationId = reservationId;
    dispatchRecommendationState.data = null;
    dispatchRecommendationState.receivedAt = null;
    setDispatchRecommendationSelectable(false);
    setDispatchRecommendationMessage("");
    setDispatchRecommendationBusy(true);

    try {
        const response = await fetch(`/dispatch/recommendation/${encodeURIComponent(reservationId)}`, {
            headers: { Accept: "application/json" },
            credentials: "same-origin",
        });
        let data = null;
        try {
            data = await response.json();
        } catch {
            data = null;
        }
        if (token !== dispatchRecommendationState.token) {
            return null;
        }
        if (!response.ok || data?.success !== true) {
            const message =
                response.status === 429
                    ? "Too many recommendation requests. Wait a minute, then refresh."
                    : response.status === 404
                      ? "Dispatch recommendations are not available."
                      : data?.message || "Unable to generate a dispatch recommendation.";
            setDispatchRecommendationMessage(`${message} Manual selection is still available.`, "error");
            return null;
        }

        dispatchRecommendationState.data = data;
        dispatchRecommendationState.receivedAt = Date.now();
        renderDispatchRecommendation(data);
        return data;
    } catch {
        if (token !== dispatchRecommendationState.token) {
            return null;
        }
        setDispatchRecommendationMessage(
            "Unable to generate a dispatch recommendation. Manual selection is still available.",
            "error",
        );
        return null;
    } finally {
        if (token === dispatchRecommendationState.token) {
            dispatchRecommendationState.inFlight = false;
            setDispatchRecommendationBusy(false);
        }
    }
}

function selectRecommendedDispatchCandidate(nowMs = Date.now()) {
    const data = dispatchRecommendationState.data;
    const recommended = data?.recommended;
    if (!recommended) {
        return false;
    }

    const reservationId = String(dispatchRecommendationElement("dispatchReservation")?.value || "");
    if (reservationId !== String(data.reservation?.id)) {
        setDispatchRecommendationSelectable(false);
        setDispatchRecommendationMessage("The selected reservation changed. Generate a new recommendation.", "error");
        return false;
    }
    if (dispatchRecommendationIsStale(nowMs)) {
        setDispatchRecommendationSelectable(false);
        setDispatchRecommendationMessage(
            "This recommendation is more than 5 minutes old. Refresh it before selecting.",
            "stale",
        );
        return false;
    }

    const candidate =
        typeof selectDispatchCandidatePair === "function"
            ? selectDispatchCandidatePair("dispatch", recommended.vehicle_id, recommended.driver_id)
            : null;
    if (!candidate) {
        setDispatchRecommendationMessage(
            "The recommended pair is no longer selectable in the candidate comparison. Refresh the candidates and the recommendation, or choose a pair manually.",
            "error",
        );
        return false;
    }

    setDispatchRecommendationMessage(
        "Recommended pair filled into the form. Review it, then submit the dispatch; every mandatory check runs again on submission.",
    );
    return true;
}

function showDispatchManualSelection() {
    const comparison = dispatchRecommendationElement("dispatchCandidateComparison");
    comparison?.scrollIntoView?.({ behavior: "smooth", block: "start" });
    setDispatchRecommendationMessage("Choose a pair with Select Pair in the candidate comparison.");
}

function bindDispatchRecommendation() {
    const panel = dispatchRecommendationElement("dispatchRecommendation");
    if (!panel || panel.dataset.bound === "true") {
        return;
    }
    panel.dataset.bound = "true";

    dispatchRecommendationElement("dispatchRecommendationGenerate")?.addEventListener("click", () => {
        void generateDispatchRecommendation();
    });
    dispatchRecommendationElement("dispatchRecommendationRefresh")?.addEventListener("click", () => {
        void generateDispatchRecommendation();
    });
    dispatchRecommendationElement("dispatchRecommendationSelect")?.addEventListener("click", () => {
        selectRecommendedDispatchCandidate();
    });
    dispatchRecommendationElement("dispatchRecommendationManual")?.addEventListener("click", showDispatchManualSelection);
}

if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", bindDispatchRecommendation);
} else {
    bindDispatchRecommendation();
}
