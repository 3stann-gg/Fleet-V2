import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const source = readFileSync(new URL("../../public/assets/js/cost-analysis/fuel-projection.js", import.meta.url), "utf8");

function loadFuelProjection() {
    const context = vm.createContext({ window: {}, document: {}, URLSearchParams, console });
    vm.runInContext(source, context);

    return context.window;
}

test("sends only the assumptions that the chosen sources use", () => {
    const { buildFuelProjectionParameters } = loadFuelProjection();
    const parameters = buildFuelProjectionParameters({
        fuel_type: "Diesel",
        baseline_source: "latest_recorded",
        baseline_price: "99",
        consumption_source: "historical",
        monthly_liters: "500",
        lookback_months: "6",
        increase_type: "per_liter",
        increase_value: " 2.50 ",
        months: "3",
        include_budget: false,
    }, { vehicle_id: 7, vehicle_type: "", powertrain_type: null });

    assert.equal(parameters.get("increase_value"), "2.50");
    assert.equal(parameters.get("lookback_months"), "6");
    assert.equal(parameters.get("vehicle_id"), "7");
    assert.equal(parameters.has("baseline_price"), false);
    assert.equal(parameters.has("monthly_liters"), false);
    assert.equal(parameters.has("include_budget"), false);
    assert.equal(parameters.has("vehicle_type"), false);
});

test("sends manual assumptions and the budget request only when chosen", () => {
    const { buildFuelProjectionParameters } = loadFuelProjection();
    const parameters = buildFuelProjectionParameters({
        fuel_type: "Gasoline",
        baseline_source: "manual",
        baseline_price: "61.45",
        consumption_source: "manual",
        monthly_liters: "120",
        increase_type: "percent",
        increase_value: "10",
        months: "12",
        include_budget: true,
    });

    assert.equal(parameters.get("baseline_price"), "61.45");
    assert.equal(parameters.get("monthly_liters"), "120");
    assert.equal(parameters.get("include_budget"), "1");
    assert.equal(parameters.has("lookback_months"), false);
});

test("escapes recorded values in the price table and shows missing values as N/A, not zero", () => {
    const { renderFuelPriceRows } = loadFuelProjection();
    const html = renderFuelPriceRows({
        fuel_types: [
            { fuel_type: "<img src=x onerror=alert(1)>", record_count: 0, reason: "<b>none</b>", latest_price: null, simple_average_price: null, volume_weighted_average_price: null, minimum_price: null, maximum_price: null, price_change: null, total_liters: 0, total_expenditure: 0 },
        ],
    });

    assert.ok(html.includes("&lt;img src=x onerror=alert(1)&gt;"));
    assert.ok(html.includes("&lt;b&gt;none&lt;/b&gt;"));
    assert.ok(!html.includes("<img"));
    assert.ok(html.includes("<td>N/A</td>"));
});

test("labels projected values separately from actual recorded expenses", () => {
    const { renderFuelProjection } = loadFuelProjection();
    const html = renderFuelProjection({
        status: "available",
        baseline: { price: "60.00", label: "User-defined baseline price (assumption)" },
        consumption: { monthly_liters: "100.00", label: "User-defined monthly consumption (assumption)" },
        assumption: { label: "User-defined price change of PHP 5.00 per litre" },
        projected_unit_price: "65.00",
        historical_actual: { label: "Actual recorded expense (not projected)", total_expenditure: 1000, total_liters: 20, record_count: 2, start_date: "2026-09-01", end_date: "2026-11-30" },
        selected: { months: 3 },
        periods: [{ months: 3, start_date: "2027-01-01", end_date: "2027-03-31", expected_liters: "300.00", baseline_projected_expense: "18000.00", scenario_projected_expense: "19500.00", additional_projected_expense: "1500.00", percent_cost_change: "8.33" }],
        budget_impact: { state: "not_requested", reason: "" },
        limitations: ["It is not a forecast, an AI prediction or a guaranteed future price."],
    });

    assert.ok(html.includes("Projected values (scenario, not actual expenses)"));
    assert.ok(html.includes("Actual recorded expense (not projected)"));
    assert.ok(html.includes("User-defined baseline price (assumption)"));
    assert.ok(html.includes("8.33%"));
    assert.ok(!html.includes("Finance budget"));
});

test("shows an unavailable budget comparison instead of a zero budget", () => {
    const { describeFuelBudgetImpact, renderFuelProjection } = loadFuelProjection();

    assert.equal(describeFuelBudgetImpact({ state: "not_requested" }), "");
    const unavailable = describeFuelBudgetImpact({ state: "disabled", reason: "Finance budget data is not available (disabled)." });
    assert.ok(unavailable.includes("Finance budget comparison unavailable."));
    assert.ok(!unavailable.includes("₱0.00"));

    const conditional = describeFuelBudgetImpact({ state: "conditional", reason: "Conditional", budget: { category: "Fuel", fiscal_year: 2027, available: "19500.0000", as_of: "2026-12-10" }, available_after_baseline: "1500.00", available_after_scenario: "0.00", scenario_shortfall: "0.00" });
    assert.ok(conditional.includes("Finance budget comparison (conditional)."));

    const projection = renderFuelProjection({ status: "unavailable", reason: "No recorded Diesel price exists; a baseline price is not assumed.", limitations: [] });
    assert.ok(projection.includes("Projection unavailable."));
    assert.ok(projection.includes("a baseline price is not assumed"));
});
