/* ==========================================
   Dashboard analytics: period selection and charts.
   Every figure is calculated and authorized on the server (GET /dashboard/analytics). This file only
   collects the period, requests the data and renders escaped values. Sections the server omits for
   the user's role are not rendered.
========================================== */

const DASHBOARD_ANALYTICS_PRESETS = ["7d", "30d", "90d", "month", "custom"];

function analyticsEscape(value) {
    return String(value ?? "")
        .replaceAll("&", "&amp;")
        .replaceAll("<", "&lt;")
        .replaceAll(">", "&gt;")
        .replaceAll('"', "&quot;")
        .replaceAll("'", "&#039;");
}

function analyticsCount(value) {
    if (value === null || value === undefined || value === "") return "N/A";

    return Number(value).toLocaleString("en-PH", { maximumFractionDigits: 0 });
}

function analyticsDecimal(value, suffix = "") {
    if (value === null || value === undefined || value === "") return "N/A";

    return `${Number(value).toLocaleString("en-PH", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}${suffix}`;
}

function analyticsMoney(value) {
    if (value === null || value === undefined || value === "") return "N/A";

    return `₱${Number(value).toLocaleString("en-PH", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

/**
 * Query parameters for a period selection. Custom dates are sent only with the custom preset.
 */
function buildDashboardAnalyticsParameters(values = {}) {
    const preset = DASHBOARD_ANALYTICS_PRESETS.includes(values.preset) ? values.preset : "30d";
    const parameters = new URLSearchParams({ preset });

    if (preset === "custom") {
        parameters.set("start_date", String(values.start_date ?? "").trim());
        parameters.set("end_date", String(values.end_date ?? "").trim());
    }

    return parameters;
}

/**
 * Client-side check for an obviously invalid custom range, so no request is sent for it. The server
 * repeats every check (format, order, future dates, maximum length).
 */
function validateDashboardAnalyticsPeriod(values = {}) {
    if (values.preset !== "custom") return null;

    const pattern = /^\d{4}-\d{2}-\d{2}$/;
    const start = String(values.start_date ?? "").trim();
    const end = String(values.end_date ?? "").trim();

    if (!pattern.test(start) || !pattern.test(end)) return "Choose both a start date and an end date.";
    if (end < start) return "The end date must be on or after the start date.";

    return null;
}

/** Horizontal bar chart for a distribution (one bar per category). */
function renderAnalyticsBars(rows, options = {}) {
    const items = Array.isArray(rows) ? rows : [];
    const unit = options.unit || "records";
    const total = items.reduce((sum, row) => sum + Number(row.count || 0), 0);
    const title = `<figcaption class="dash-an-chart-title">${analyticsEscape(options.title || "")}<span class="dash-an-unit">${analyticsEscape(unit)}</span></figcaption>`;

    if (items.length === 0 || total === 0) {
        return `<figure class="dash-an-chart" data-empty="true">${title}<p class="dash-an-empty">${analyticsEscape(options.emptyText || "No records for this selection.")}</p></figure>`;
    }

    const maximum = Math.max(...items.map((row) => Number(row.count || 0)), 1);
    const bars = items.map((row) => {
        const count = Number(row.count || 0);
        const width = count > 0 ? Math.max(2, Math.round((count / maximum) * 100)) : 0;

        return `<li class="dash-an-bar-row"><span class="dash-an-bar-label">${analyticsEscape(row.label ?? row.key ?? "Not recorded")}</span>`
            + `<span class="dash-an-bar-track" aria-hidden="true"><span class="dash-an-bar" style="width: ${width}%"></span></span>`
            + `<span class="dash-an-bar-value">${analyticsCount(count)}</span></li>`;
    }).join("");
    const largest = items.reduce((best, row) => (Number(row.count || 0) > Number(best.count || 0) ? row : best), items[0]);

    return `<figure class="dash-an-chart">${title}<ul class="dash-an-bars">${bars}</ul>`
        + `<p class="dash-an-summary">Total ${analyticsCount(total)} ${analyticsEscape(unit)}; largest: ${analyticsEscape(largest.label ?? largest.key ?? "Not recorded")} (${analyticsCount(largest.count)}).</p></figure>`;
}

/** Column chart for a time series of counts. Zero buckets are real recorded zeros. */
function renderAnalyticsTrend(rows, options = {}) {
    const items = Array.isArray(rows) ? rows : [];
    const unit = options.unit || "records";
    const total = items.reduce((sum, row) => sum + Number(row.count || 0), 0);
    const title = `<figcaption class="dash-an-chart-title">${analyticsEscape(options.title || "")}<span class="dash-an-unit">${analyticsEscape(unit)} per ${analyticsEscape(options.granularity || "day")}</span></figcaption>`;

    if (items.length === 0 || total === 0) {
        return `<figure class="dash-an-chart" data-empty="true">${title}<p class="dash-an-empty">${analyticsEscape(options.emptyText || "No records in this period.")}</p></figure>`;
    }

    const maximum = Math.max(...items.map((row) => Number(row.count || 0)), 1);
    const columns = items.map((row) => {
        const count = Number(row.count || 0);
        const height = count > 0 ? Math.max(4, Math.round((count / maximum) * 100)) : 0;
        const label = `${row.label}: ${analyticsCount(count)} ${unit}`;

        return `<span class="dash-an-column" style="--col-h: ${height}%" title="${analyticsEscape(label)}"></span>`;
    }).join("");
    const rowsHtml = items.map((row) => `<tr><th scope="row">${analyticsEscape(row.label)}</th><td>${analyticsCount(row.count)}</td></tr>`).join("");
    const first = items[0];
    const last = items[items.length - 1];

    return `<figure class="dash-an-chart">${title}`
        + `<div class="dash-an-columns" aria-hidden="true">${columns}</div>`
        + `<div class="dash-an-axis" aria-hidden="true"><span>${analyticsEscape(first.label)}</span><span>${analyticsEscape(last.label)}</span></div>`
        + `<p class="dash-an-summary">Total ${analyticsCount(total)} ${analyticsEscape(unit)} from ${analyticsEscape(first.start_date)} to ${analyticsEscape(last.end_date)}; highest ${analyticsEscape(options.granularity || "day")}: ${analyticsCount(maximum)}.</p>`
        + `<table class="visually-hidden"><caption>${analyticsEscape(options.title || "")}</caption><thead><tr><th scope="col">Period</th><th scope="col">${analyticsEscape(unit)}</th></tr></thead><tbody>${rowsHtml}</tbody></table>`
        + `</figure>`;
}

function analyticsStat(label, value, note = "") {
    return `<div class="dash-an-stat"><span class="dash-an-stat-label">${analyticsEscape(label)}</span><strong>${value}</strong>${note ? `<small>${analyticsEscape(note)}</small>` : ""}</div>`;
}

function analyticsLink(url, label) {
    const safe = typeof url === "string" && (/^\/(?!\/)/.test(url) || /^https?:\/\//.test(url));
    if (!safe) return "";

    return `<a class="dash-an-link" href="${analyticsEscape(url)}">${analyticsEscape(label)}</a>`;
}

function analyticsSectionHeader(title, kindLabel) {
    return `<header class="dash-an-section-header"><h3>${analyticsEscape(title)}</h3><span class="dash-an-kind">${analyticsEscape(kindLabel)}</span></header>`;
}

/** Section A: current summary (vehicles, drivers, open work). */
function renderAnalyticsCurrent(data) {
    const { fleet, drivers, operations } = data.sections || {};
    const links = data.links || {};
    const parts = [];

    if (operations) {
        parts.push(`<div class="dash-an-stats">`
            + analyticsStat("Pending reservations", analyticsCount(operations.current.pending_reservations))
            + analyticsStat("Open emergency requests", analyticsCount(operations.current.open_emergency_requests))
            + analyticsStat("Ongoing dispatches", analyticsCount(operations.current.ongoing_dispatches), "Assigned, en route or arrived")
            + `</div>`);
    }
    if (fleet) {
        parts.push(`<div class="dash-an-stats">`
            + analyticsStat("Vehicles", analyticsCount(fleet.total), "Non-archived")
            + analyticsStat("Ready now", analyticsCount(fleet.ready), "Available and ready")
            + `</div>`);
        parts.push(`<div class="dash-an-grid">`
            + renderAnalyticsBars(fleet.by_status, { title: "Vehicle status", unit: "vehicles", emptyText: "No vehicles recorded." })
            + renderAnalyticsBars(fleet.by_type, { title: "Vehicle type", unit: "vehicles", emptyText: "No vehicles recorded." })
            + renderAnalyticsBars(fleet.by_powertrain, { title: "Powertrain", unit: "vehicles", emptyText: "No vehicles recorded." })
            + `</div>`);
    }
    if (drivers) {
        const ratio = drivers.ratio || {};
        parts.push(`<div class="dash-an-stats">`
            + analyticsStat("Drivers", analyticsCount(drivers.total), "Non-archived")
            + analyticsStat("Active drivers", analyticsCount(drivers.active), "Available or on duty")
            + analyticsStat("On an ongoing dispatch", analyticsCount(drivers.assigned_to_ongoing_dispatch))
            + analyticsStat("Drivers per vehicle", ratio.value === null || ratio.value === undefined ? "N/A" : analyticsDecimal(ratio.value), `${analyticsCount(ratio.numerator)} active drivers ÷ ${analyticsCount(ratio.denominator)} active vehicles`)
            + `</div><p class="dash-an-note">${analyticsEscape(ratio.limitation || "")}</p>`);
    }
    if (parts.length === 0) return "";

    return `${analyticsSectionHeader("Current summary", "Now — not affected by the period")}${parts.join("")}`
        + `<p class="dash-an-links">${analyticsLink(links.vehicles, "Open vehicles")}${analyticsLink(links.dispatch, "Open dispatch")}</p>`;
}

/** Section B: reservation and dispatch activity in the selected period. */
function renderAnalyticsTrends(data) {
    const operations = data.sections?.operations;
    if (!operations) return "";

    const granularity = data.period?.granularity || "day";
    const created = operations.reservations_created || {};
    const dispatches = operations.dispatches || {};
    const completed = operations.trips_completed || {};
    const links = data.links || {};

    return `${analyticsSectionHeader("Activity trends", "Selected period")}`
        + `<div class="dash-an-stats">`
        + analyticsStat("Reservations created", analyticsCount(created.total), "By creation date")
        + analyticsStat("Reservations scheduled", analyticsCount(operations.reservations_scheduled?.total), "By schedule date")
        + analyticsStat("Dispatches", analyticsCount(dispatches.total), "By dispatch date")
        + analyticsStat("Trips completed", analyticsCount(completed.total), "By recorded completion time")
        + `</div>`
        + (completed.coverage_note ? `<p class="dash-an-note">${analyticsEscape(completed.coverage_note)}</p>` : "")
        + `<div class="dash-an-grid dash-an-grid--wide">`
        + renderAnalyticsTrend(created.trend, { title: "Reservation volume", unit: "reservations", granularity })
        + renderAnalyticsTrend(dispatches.trend, { title: "Dispatch activity", unit: "dispatches", granularity })
        + `</div><div class="dash-an-grid">`
        + renderAnalyticsBars(created.by_status, { title: "Reservations by current status", unit: "reservations", emptyText: "No reservations created in this period." })
        + renderAnalyticsBars(dispatches.by_status, { title: "Dispatches by current trip status", unit: "dispatches", emptyText: "No dispatches dated in this period." })
        + renderAnalyticsBars(created.by_request_type, { title: "Request type", unit: "reservations", emptyText: "No reservations created in this period." })
        + `</div><p class="dash-an-links">${analyticsLink(links.reservations, "Open reservations")}${analyticsLink(links.dispatch, "Open dispatch")}</p>`;
}

/** Section C: maintenance planning and registration compliance (current). */
function renderAnalyticsMaintenance(data) {
    const { maintenance, compliance } = data.sections || {};
    const links = data.links || {};
    const parts = [];

    if (maintenance) {
        parts.push(`<div class="dash-an-stats">`
            + analyticsStat("Vehicles in maintenance", analyticsCount(maintenance.vehicles_in_maintenance))
            + analyticsStat("Open work orders", analyticsCount(maintenance.open_work_orders), "Scheduled or in progress")
            + analyticsStat("Completed work orders", analyticsCount(maintenance.work_orders_completed_in_period?.count), "In the selected period")
            + analyticsStat("Vehicles without an active plan", analyticsCount(maintenance.vehicles_without_active_plan))
            + analyticsStat("Brand-new, no first-service plan", analyticsCount(maintenance.brand_new_without_first_service_plan))
            + analyticsStat("Second-hand, intake inspection advised", analyticsCount(maintenance.second_hand_intake_recommended))
            + `</div><div class="dash-an-grid">`
            + renderAnalyticsBars(maintenance.vehicles_by_state, { title: "Vehicles by most urgent plan state", unit: "vehicles", emptyText: "No active maintenance plans." })
            + renderAnalyticsBars(maintenance.plans_by_state, { title: "Active plans by state", unit: "plans", emptyText: "No active maintenance plans." })
            + `</div><p class="dash-an-note">${analyticsEscape(maintenance.basis)}</p>`);
    }
    if (compliance) {
        parts.push(`<div class="dash-an-grid">`
            + renderAnalyticsBars(compliance.registration, { title: "Registration", unit: "vehicles", emptyText: "No vehicles recorded." })
            + renderAnalyticsBars(compliance.insurance, { title: "Insurance", unit: "vehicles", emptyText: "No vehicles recorded." })
            + renderAnalyticsBars(compliance.ownership_transfer?.by_state, { title: "Ownership transfer (second-hand)", unit: "vehicles", emptyText: "No second-hand vehicles recorded." })
            + `</div><p class="dash-an-note">${analyticsEscape(compliance.basis)}</p>`);
    }
    if (parts.length === 0) return "";

    return `${analyticsSectionHeader("Maintenance and compliance", "Now — maintenance completions use the period")}${parts.join("")}`
        + `<p class="dash-an-links">${analyticsLink(links.maintenance, "Open maintenance")}${analyticsLink(links.vehicles, "Open vehicle records")}</p>`;
}

/**
 * Monthly recorded price per fuel type (volume-weighted ₱/L). Months without a transaction for a
 * fuel type show N/A, never zero.
 */
function renderAnalyticsPriceTrend(types) {
    const series = (Array.isArray(types) ? types : []).filter((type) => (type.monthly || []).length > 0);
    if (series.length === 0) {
        return `<p class="dash-an-empty">No recorded fuel prices in this period.</p>`;
    }

    const months = [...new Set(series.flatMap((type) => type.monthly.map((month) => month.month)))].sort();
    const head = series.map((type) => `<th scope="col">${analyticsEscape(type.fuel_type)} (₱/L)</th>`).join("");
    const body = months.map((month) => {
        const cells = series.map((type) => {
            const entry = type.monthly.find((row) => row.month === month);
            const price = entry?.volume_weighted_average_price;

            return `<td>${price === null || price === undefined ? "N/A" : analyticsDecimal(price)}</td>`;
        }).join("");

        return `<tr><th scope="row">${analyticsEscape(month)}</th>${cells}</tr>`;
    }).join("");

    return `<div class="dash-an-table-wrap"><table class="dash-an-table"><caption>Recorded price trend by month (volume-weighted average of Fleet transactions)</caption>`
        + `<thead><tr><th scope="col">Month</th>${head}</tr></thead><tbody>${body}</tbody></table></div>`;
}

/** Section D: recorded fuel and charging transactions (cost-analysis roles only). */
function renderAnalyticsFuel(data) {
    const fuel = data.sections?.fuel;
    if (!fuel) return "";

    const links = data.links || {};
    const types = Array.isArray(fuel.fuel_types) ? fuel.fuel_types : [];
    const rows = types.map((type) => `<tr><th scope="row">${analyticsEscape(type.fuel_type)}</th>`
        + `<td>${analyticsCount(type.record_count)}</td><td>${analyticsDecimal(type.total_liters, " L")}</td>`
        + `<td>${analyticsMoney(type.total_expenditure)}</td><td>${type.latest_price === null || type.latest_price === undefined ? "N/A" : `${analyticsMoney(type.latest_price)}/L`}</td>`
        + `<td>${type.volume_weighted_average_price === null || type.volume_weighted_average_price === undefined ? "N/A" : `${analyticsMoney(type.volume_weighted_average_price)}/L`}</td></tr>`).join("");
    const priceRows = types.flatMap((type) => (type.monthly || []).map((month) => ({
        key: `${type.fuel_type}-${month.month}`,
        label: `${type.fuel_type} ${month.month}`,
        count: Number(month.total_expenditure || 0),
    })));
    const efficiency = fuel.efficiency || {};

    return `${analyticsSectionHeader("Fuel and energy", "Selected period — recorded transactions")}`
        + `<div class="dash-an-stats">`
        + analyticsStat("Fuel purchased", analyticsDecimal(fuel.fuel?.total_liters, " L"), `${analyticsCount(fuel.fuel?.record_count)} transactions`)
        + analyticsStat("Fuel expenditure", analyticsMoney(fuel.fuel?.total_expenditure))
        + analyticsStat("Charging energy", analyticsDecimal(fuel.charging?.total_kwh, " kWh"))
        + analyticsStat("Charging cost", analyticsMoney(fuel.charging?.total_cost))
        + analyticsStat("Estimated efficiency", efficiency.estimated_km_per_liter === null || efficiency.estimated_km_per_liter === undefined ? "N/A" : analyticsDecimal(efficiency.estimated_km_per_liter, " km/L"), `${analyticsCount(efficiency.estimated_interval_count)} intervals`)
        + analyticsStat("Measured efficiency", efficiency.measured_km_per_liter === null || efficiency.measured_km_per_liter === undefined ? "N/A" : analyticsDecimal(efficiency.measured_km_per_liter, " km/L"), `${analyticsCount(efficiency.measured_interval_count)} full-to-full intervals`)
        + `</div>`
        + `<div class="dash-an-table-wrap"><table class="dash-an-table"><caption>Recorded fuel by type (prices are recorded transaction prices)</caption>`
        + `<thead><tr><th scope="col">Fuel type</th><th scope="col">Transactions</th><th scope="col">Litres</th><th scope="col">Expenditure</th><th scope="col">Latest price</th><th scope="col">Volume-weighted average</th></tr></thead>`
        + `<tbody>${rows || `<tr><td colspan="6">No fuel types configured.</td></tr>`}</tbody></table></div>`
        + renderAnalyticsPriceTrend(types)
        + `<div class="dash-an-grid">`
        + renderAnalyticsBars(priceRows.map((row) => ({ ...row, count: Math.round(row.count) })), { title: "Fuel expenditure by type and month", unit: "pesos (rounded)", emptyText: "No fuel transactions in this period." })
        + `</div>`
        + `<p class="dash-an-note">${analyticsEscape(fuel.source)} ${analyticsEscape(fuel.units_note)} ${analyticsEscape(efficiency.note)}</p>`
        + `<p class="dash-an-note">${analyticsEscape(fuel.projection_note)} Finance budget figures, where available, are shown in Cost Analysis.</p>`
        + `<p class="dash-an-links">${analyticsLink(links.cost_analysis, "Open Cost Analysis")}${analyticsLink(links.fuel, "Open fuel records")}</p>`;
}

function renderDashboardAnalytics(data) {
    return {
        current: renderAnalyticsCurrent(data),
        trends: renderAnalyticsTrends(data),
        maintenance: renderAnalyticsMaintenance(data),
        fuel: renderAnalyticsFuel(data),
    };
}

function describeAnalyticsPeriod(period) {
    if (!period) return "";

    return `${period.start_date} to ${period.end_date} (${period.days} day${period.days === 1 ? "" : "s"}, ${period.timezone})`;
}

/**
 * Request controller. Only the newest request may update the page: a response that arrives after a
 * newer request was started is discarded, and an identical request already in flight is reused.
 */
function createDashboardAnalyticsController(options = {}) {
    const fetchImpl = options.fetch;
    const endpoint = options.endpoint || "/dashboard/analytics";
    const onState = typeof options.onState === "function" ? options.onState : () => {};
    let sequence = 0;
    let inFlight = null;
    let abortController = null;

    async function load(values) {
        const invalid = validateDashboardAnalyticsPeriod(values);
        if (invalid) {
            onState({ status: "invalid", message: invalid });

            return null;
        }

        const query = buildDashboardAnalyticsParameters(values).toString();
        if (inFlight && inFlight.query === query) return inFlight.promise;

        if (abortController) abortController.abort();
        abortController = typeof AbortController === "function" ? new AbortController() : null;
        const id = ++sequence;
        onState({ status: "loading", query });

        const promise = (async () => {
            try {
                const response = await fetchImpl(`${endpoint}?${query}`, {
                    headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
                    credentials: "same-origin",
                    signal: abortController?.signal,
                });
                const data = await response.json().catch(() => ({}));
                if (id !== sequence) return null;
                if (!response.ok) {
                    const messages = Object.values(data.errors || {}).flat();
                    onState({ status: response.status === 422 ? "invalid" : "error", message: messages[0] || data.message || "Unable to load dashboard analytics." });

                    return null;
                }
                onState({ status: "success", data, query });

                return data;
            } catch (error) {
                if (id !== sequence || error?.name === "AbortError") return null;
                onState({ status: "error", message: "Unable to load dashboard analytics. Check your connection and retry." });

                return null;
            } finally {
                if (inFlight && inFlight.id === id) inFlight = null;
            }
        })();
        inFlight = { id, query, promise };

        return promise;
    }

    return { load, get sequence() { return sequence; } };
}

function initDashboardAnalytics() {
    const root = document.getElementById?.("dashboardAnalytics");
    if (!root || root.dataset.analyticsBound === "true") return;
    root.dataset.analyticsBound = "true";

    const preset = document.getElementById("dashboardAnalyticsPeriod");
    const start = document.getElementById("dashboardAnalyticsStart");
    const end = document.getElementById("dashboardAnalyticsEnd");
    const customFields = document.getElementById("dashboardAnalyticsCustom");
    const apply = document.getElementById("dashboardAnalyticsApply");
    const retry = document.getElementById("dashboardAnalyticsRetry");
    const status = document.getElementById("dashboardAnalyticsStatus");
    const updated = document.getElementById("dashboardAnalyticsUpdated");
    const periodLabel = document.getElementById("dashboardAnalyticsPeriodLabel");
    const targets = {
        current: document.getElementById("dashboardAnalyticsCurrent"),
        trends: document.getElementById("dashboardAnalyticsTrends"),
        maintenance: document.getElementById("dashboardAnalyticsMaintenance"),
        fuel: document.getElementById("dashboardAnalyticsFuel"),
    };
    let lastValues = null;

    const values = () => ({ preset: preset?.value || "30d", start_date: start?.value || "", end_date: end?.value || "" });
    const controller = createDashboardAnalyticsController({
        fetch: window.fetch.bind(window),
        endpoint: root.dataset.endpoint,
        onState(state) {
            root.dataset.state = state.status;
            root.setAttribute("aria-busy", state.status === "loading" ? "true" : "false");
            if (apply) apply.disabled = state.status === "loading";
            if (retry) retry.hidden = state.status !== "error";
            if (status) {
                status.textContent = state.status === "loading" ? "Loading analytics…" : state.message || "";
                status.dataset.tone = state.status;
            }
            if (state.status !== "success") return;

            const html = renderDashboardAnalytics(state.data);
            Object.entries(targets).forEach(([key, element]) => {
                if (!element) return;
                element.innerHTML = html[key];
                element.hidden = html[key] === "";
            });
            if (periodLabel) periodLabel.textContent = describeAnalyticsPeriod(state.data.period);
            if (updated) {
                const generated = new Date(state.data.generated_at);
                updated.textContent = Number.isNaN(generated.getTime()) ? "" : `Last updated ${generated.toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" })}`;
            }
        },
    });
    const run = () => {
        lastValues = values();
        controller.load(lastValues);
    };

    preset?.addEventListener("change", () => {
        const custom = preset.value === "custom";
        if (customFields) customFields.hidden = !custom;
        if (!custom) run();
    });
    apply?.addEventListener("click", (event) => {
        event.preventDefault();
        run();
    });
    retry?.addEventListener("click", (event) => {
        event.preventDefault();
        controller.load(lastValues || values());
    });

    run();
}

if (typeof document !== "undefined" && document.readyState === "loading") {
    document.addEventListener?.("DOMContentLoaded", initDashboardAnalytics);
} else if (typeof document !== "undefined") {
    initDashboardAnalytics();
}

window.buildDashboardAnalyticsParameters = buildDashboardAnalyticsParameters;
window.validateDashboardAnalyticsPeriod = validateDashboardAnalyticsPeriod;
window.renderAnalyticsBars = renderAnalyticsBars;
window.renderAnalyticsTrend = renderAnalyticsTrend;
window.renderDashboardAnalytics = renderDashboardAnalytics;
window.renderAnalyticsPriceTrend = renderAnalyticsPriceTrend;
window.createDashboardAnalyticsController = createDashboardAnalyticsController;
window.describeAnalyticsPeriod = describeAnalyticsPeriod;
