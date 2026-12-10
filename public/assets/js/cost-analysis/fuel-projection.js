/* ==========================================
   Fuel price monitoring and scenario projection.
   All figures are calculated on the server; this file only collects inputs and renders results.
========================================== */

function fuelEscape(value) {
    return String(value ?? "")
        .replaceAll("&", "&amp;")
        .replaceAll("<", "&lt;")
        .replaceAll(">", "&gt;")
        .replaceAll('"', "&quot;")
        .replaceAll("'", "&#039;");
}

function fuelMoney(value) {
    if (value === null || value === undefined || value === "") return "N/A";

    return `₱${Number(value).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

function fuelNumber(value) {
    if (value === null || value === undefined || value === "") return "N/A";

    return Number(value).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function fuelDateValue(date) {
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}-${String(date.getDate()).padStart(2, "0")}`;
}

/**
 * Projection query parameters. Optional inputs are sent only for the source that uses them, so the
 * server never receives an unused assumption.
 */
function buildFuelProjectionParameters(values, filterParameters = {}) {
    const parameters = new URLSearchParams();
    const required = ["fuel_type", "baseline_source", "consumption_source", "increase_type", "increase_value", "months"];

    required.forEach((key) => parameters.set(key, String(values[key] ?? "").trim()));
    if (values.baseline_source === "manual") parameters.set("baseline_price", String(values.baseline_price ?? "").trim());
    if (values.consumption_source === "manual") {
        parameters.set("monthly_liters", String(values.monthly_liters ?? "").trim());
    } else {
        parameters.set("lookback_months", String(values.lookback_months ?? "3"));
    }
    if (values.include_budget) parameters.set("include_budget", "1");
    Object.entries(filterParameters).forEach(([key, value]) => {
        if (value !== null && value !== undefined && value !== "") parameters.set(key, String(value));
    });

    return parameters;
}

function renderFuelPriceRows(data) {
    return (data?.fuel_types || [])
        .map((row) => {
            const change = row.price_change === null || row.price_change === undefined
                ? "N/A"
                : `${row.price_change > 0 ? "+" : ""}${fuelMoney(row.price_change)}${row.price_change_percent === null ? "" : ` (${row.price_change_percent > 0 ? "+" : ""}${fuelNumber(row.price_change_percent)}%)`}`;

            return `<tr>
                <th scope="row">${fuelEscape(row.fuel_type)}</th>
                <td>${fuelEscape(row.record_count)}${row.reason ? `<br><small>${fuelEscape(row.reason)}</small>` : ""}</td>
                <td>${fuelMoney(row.latest_price)}${row.latest_price_date ? `<br><small>${fuelEscape(row.latest_price_date)}</small>` : ""}</td>
                <td>${fuelMoney(row.simple_average_price)}</td>
                <td>${fuelMoney(row.volume_weighted_average_price)}</td>
                <td>${fuelMoney(row.minimum_price)} / ${fuelMoney(row.maximum_price)}</td>
                <td>${fuelEscape(change)}</td>
                <td>${fuelNumber(row.total_liters)} L</td>
                <td>${fuelMoney(row.total_expenditure)}</td>
            </tr>`;
        })
        .join("");
}

function describeFuelBudgetImpact(impact) {
    if (!impact || impact.state === "not_requested") return "";
    if (impact.state !== "conditional") {
        return `<p class="fuel-budget-unavailable"><strong>Finance budget comparison unavailable.</strong> ${fuelEscape(impact.reason)}</p>`;
    }

    return `<div class="fuel-budget-impact">
        <p><strong>Finance budget comparison (conditional).</strong> ${fuelEscape(impact.reason)}</p>
        <ul>
            <li>Budget: ${fuelEscape(impact.budget?.category)} ${fuelEscape(impact.budget?.fiscal_year)} (as of ${fuelEscape(impact.budget?.as_of)})</li>
            <li>Finance available budget: ${fuelMoney(impact.budget?.available)}</li>
            <li>Available after baseline projection: ${fuelMoney(impact.available_after_baseline)}</li>
            <li>Available after scenario projection: ${fuelMoney(impact.available_after_scenario)}</li>
            <li>Scenario shortfall: ${fuelMoney(impact.scenario_shortfall)}</li>
        </ul>
    </div>`;
}

function renderFuelProjection(data) {
    const limitations = (data?.limitations || []).map((text) => `<li>${fuelEscape(text)}</li>`).join("");
    const actual = data?.historical_actual;
    const actualHtml = actual
        ? `<p><strong>${fuelEscape(actual.label)}:</strong> ${fuelMoney(actual.total_expenditure)} for ${fuelNumber(actual.total_liters)} L (${fuelEscape(actual.record_count)} records, ${fuelEscape(actual.start_date)} to ${fuelEscape(actual.end_date)})</p>`
        : "";

    if (data?.status !== "available") {
        return `<p class="fuel-projection-unavailable"><strong>Projection unavailable.</strong> ${fuelEscape(data?.reason)}</p>${actualHtml}<ul class="fuel-projection-limitations">${limitations}</ul>`;
    }

    const selected = data.selected;
    const periods = (data.periods || [])
        .map((period) => `<tr${period.months === selected.months ? ' class="table-active"' : ""}>
            <th scope="row">${fuelEscape(period.months)} mo (${fuelEscape(period.start_date)} to ${fuelEscape(period.end_date)})</th>
            <td>${fuelNumber(period.expected_liters)} L</td>
            <td>${fuelMoney(period.baseline_projected_expense)}</td>
            <td>${fuelMoney(period.scenario_projected_expense)}</td>
            <td>${fuelMoney(period.additional_projected_expense)}</td>
            <td>${period.percent_cost_change === null ? "N/A" : `${fuelNumber(period.percent_cost_change)}%`}</td>
        </tr>`)
        .join("");

    return `<div class="fuel-projection-assumptions">
            <p><strong>Baseline:</strong> ${fuelMoney(data.baseline.price)} / L. ${fuelEscape(data.baseline.label)}</p>
            <p><strong>Consumption:</strong> ${fuelNumber(data.consumption.monthly_liters)} L / month. ${fuelEscape(data.consumption.label)}</p>
            <p><strong>Assumption:</strong> ${fuelEscape(data.assumption.label)}. Projected price ${fuelMoney(data.projected_unit_price)} / L.</p>
        </div>
        ${actualHtml}
        <table class="table table-sm fuel-projection-periods">
            <caption>Projected values (scenario, not actual expenses)</caption>
            <thead><tr><th scope="col">Period</th><th scope="col">Expected litres</th><th scope="col">Baseline projected</th><th scope="col">Scenario projected</th><th scope="col">Additional</th><th scope="col">Change</th></tr></thead>
            <tbody>${periods}</tbody>
        </table>
        ${describeFuelBudgetImpact(data.budget_impact)}
        <ul class="fuel-projection-limitations">${limitations}</ul>`;
}

function fuelFilterParameters(filters, sources) {
    const selectedVehicle = (sources?.vehicles || []).find(
        (vehicle) => typeof getCostVehicleLabel === "function" && getCostVehicleLabel(vehicle) === filters?.vehicle,
    );

    return {
        vehicle_id: selectedVehicle?.id ?? "",
        vehicle_type: filters?.vehicleType && filters.vehicleType !== "all" ? filters.vehicleType : "",
        powertrain_type: filters?.powertrain && filters.powertrain !== "all" ? filters.powertrain : "",
    };
}

let fuelLastFilterParameters = {};

async function loadFuelPriceMonitoring(range, filters, sources) {
    const status = document.getElementById("fuelPriceStatus");
    const table = document.getElementById("fuelPriceTable");
    if (!status || !table) return null;

    fuelLastFilterParameters = fuelFilterParameters(filters, sources);
    const parameters = new URLSearchParams({ start_date: fuelDateValue(range.start), end_date: fuelDateValue(range.end) });
    Object.entries(fuelLastFilterParameters).forEach(([key, value]) => {
        if (value !== "") parameters.set(key, String(value));
    });

    try {
        const response = await fetch(`/cost-analysis/fuel-prices?${parameters}`, { headers: { Accept: "application/json" }, credentials: "same-origin" });
        const data = await response.json();
        if (!response.ok) throw new Error(data.message || "Unable to load fuel prices.");

        table.querySelector("tbody").innerHTML = renderFuelPriceRows(data);
        table.hidden = false;
        status.textContent = data.source;

        return data;
    } catch (error) {
        table.hidden = true;
        status.textContent = error.message || "Unable to load fuel prices.";

        return null;
    }
}

async function runFuelProjection() {
    const form = document.getElementById("fuelProjectionForm");
    const result = document.getElementById("fuelProjectionResult");
    if (!form || !result) return;

    const values = {};
    form.querySelectorAll("input, select").forEach((field) => {
        values[field.name] = field.type === "checkbox" ? field.checked : field.value;
    });

    result.textContent = "Calculating…";
    try {
        const response = await fetch(`/cost-analysis/fuel-projection?${buildFuelProjectionParameters(values, fuelLastFilterParameters)}`, {
            headers: { Accept: "application/json" },
            credentials: "same-origin",
        });
        const data = await response.json();
        if (!response.ok) {
            const messages = Object.values(data.errors || {}).flat();
            throw new Error(messages.length ? messages.join(" ") : data.message || "Unable to calculate the scenario.");
        }
        result.innerHTML = renderFuelProjection(data);
    } catch (error) {
        result.innerHTML = `<p class="fuel-projection-unavailable">${fuelEscape(error.message)}</p>`;
    }
}

document.getElementById?.("fuelProjectionRun")?.addEventListener("click", runFuelProjection);

window.loadFuelPriceMonitoring = loadFuelPriceMonitoring;
window.buildFuelProjectionParameters = buildFuelProjectionParameters;
window.renderFuelPriceRows = renderFuelPriceRows;
window.renderFuelProjection = renderFuelProjection;
window.describeFuelBudgetImpact = describeFuelBudgetImpact;
