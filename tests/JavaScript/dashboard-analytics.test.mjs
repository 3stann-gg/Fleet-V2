import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const source = readFileSync(new URL("../../public/assets/js/dashboard/dashboard-analytics.js", import.meta.url), "utf8");
const dashboardSource = readFileSync(new URL("../../public/assets/js/dashboard/dashboard.js", import.meta.url), "utf8");

function loadAnalytics() {
    const context = vm.createContext({ window: {}, document: {}, URLSearchParams, AbortController, console });
    vm.runInContext(source, context);

    return context.window;
}

function deferred() {
    let resolve;
    const promise = new Promise((done) => { resolve = done; });

    return { promise, resolve };
}

function jsonResponse(status, body) {
    return { ok: status >= 200 && status < 300, status, json: async () => body };
}

const payload = {
    generated_at: "2026-12-11T10:00:00+08:00",
    period: { preset: "7d", start_date: "2026-12-05", end_date: "2026-12-11", days: 7, granularity: "day", timezone: "Asia/Manila" },
    visible_sections: ["operations"],
    sections: {
        operations: {
            current: { pending_reservations: 2, open_emergency_requests: 0, ongoing_dispatches: 1 },
            reservations_created: {
                total: 1,
                by_status: [{ key: "Pending", label: "Pending", count: 1 }],
                by_request_type: [{ key: "staff_transport", label: "Staff Transport", count: 1 }],
                trend: [
                    { bucket: "2026-12-10", start_date: "2026-12-10", end_date: "2026-12-10", label: "Dec 10", count: 0 },
                    { bucket: "2026-12-11", start_date: "2026-12-11", end_date: "2026-12-11", label: "Dec 11", count: 1 },
                ],
            },
            reservations_scheduled: { total: 0 },
            dispatches: { total: 0, by_status: [{ key: "Completed", label: "Completed", count: 0 }], trend: [] },
            trips_completed: { total: 0, completed_without_timestamp: 0, coverage_note: null },
        },
    },
    links: { reservations: "/reservation", dispatch: "/dispatch", cost_analysis: null },
};

test("sends only the preset, and custom dates only with the custom preset", () => {
    const { buildDashboardAnalyticsParameters } = loadAnalytics();

    const preset = buildDashboardAnalyticsParameters({ preset: "90d", start_date: "2026-01-01", end_date: "2026-01-02" });
    assert.equal(preset.toString(), "preset=90d");

    const custom = buildDashboardAnalyticsParameters({ preset: "custom", start_date: " 2026-11-01 ", end_date: "2026-11-30" });
    assert.equal(custom.get("start_date"), "2026-11-01");
    assert.equal(custom.get("end_date"), "2026-11-30");

    assert.equal(buildDashboardAnalyticsParameters({ preset: "<script>" }).get("preset"), "30d");
});

test("rejects incomplete or reversed custom ranges before any request", () => {
    const { validateDashboardAnalyticsPeriod } = loadAnalytics();

    assert.equal(validateDashboardAnalyticsPeriod({ preset: "7d" }), null);
    assert.match(validateDashboardAnalyticsPeriod({ preset: "custom", start_date: "", end_date: "2026-12-01" }), /start date and an end date/);
    assert.match(validateDashboardAnalyticsPeriod({ preset: "custom", start_date: "2026-12-10", end_date: "2026-12-01" }), /on or after/);
    assert.equal(validateDashboardAnalyticsPeriod({ preset: "custom", start_date: "2026-12-01", end_date: "2026-12-01" }), null);
});

test("escapes labels and shows an honest empty state instead of zero bars", () => {
    const { renderAnalyticsBars } = loadAnalytics();

    const html = renderAnalyticsBars([{ key: "x", label: "<img src=x onerror=alert(1)>", count: 3 }], { title: "Vehicle <b>status</b>", unit: "vehicles" });
    assert.ok(html.includes("&lt;img src=x onerror=alert(1)&gt;"));
    assert.ok(html.includes("Vehicle &lt;b&gt;status&lt;/b&gt;"));
    assert.ok(!html.includes("<img"));
    assert.ok(html.includes("Total 3 vehicles"));

    const empty = renderAnalyticsBars([{ key: "Available", label: "Available", count: 0 }], { title: "Vehicle status", emptyText: "No vehicles recorded." });
    assert.ok(empty.includes('data-empty="true"'));
    assert.ok(empty.includes("No vehicles recorded."));
    assert.ok(!empty.includes("dash-an-bar-row"));
});

test("renders every trend bucket in order, including recorded zeros, with an accessible table", () => {
    const { renderAnalyticsTrend } = loadAnalytics();
    const rows = payload.sections.operations.reservations_created.trend;

    const html = renderAnalyticsTrend(rows, { title: "Reservation volume", unit: "reservations", granularity: "day" });
    assert.equal((html.match(/class="dash-an-column"/g) || []).length, 2);
    assert.ok(html.indexOf("Dec 10") < html.indexOf("Dec 11"));
    assert.ok(html.includes("<tr><th scope=\"row\">Dec 10</th><td>0</td></tr>"));
    assert.ok(html.includes("Total 1 reservations from 2026-12-10 to 2026-12-11"));

    const empty = renderAnalyticsTrend([], { title: "Dispatch activity", unit: "dispatches" });
    assert.ok(empty.includes("No records in this period."));
    assert.ok(!empty.includes("dash-an-column"));
});

test("renders only the sections the server returned for the role", () => {
    const { renderDashboardAnalytics } = loadAnalytics();
    const html = renderDashboardAnalytics(payload);

    assert.ok(html.current.includes("Pending reservations"));
    assert.ok(!html.current.includes("Drivers per vehicle"));
    assert.ok(html.trends.includes("Reservation volume"));
    assert.equal(html.maintenance, "");
    assert.equal(html.fuel, "");
    assert.ok(html.trends.includes('href="/reservation"'));
});

test("keeps litres and kWh apart, shows missing prices as N/A and never renders Finance figures", () => {
    const { renderDashboardAnalytics, renderAnalyticsPriceTrend } = loadAnalytics();
    const html = renderDashboardAnalytics({
        ...payload,
        sections: {
            fuel: {
                source: "Fleet-recorded fuel transaction prices.",
                units_note: "Litres and kWh are reported separately.",
                projection_note: "Fuel cost scenarios are in Cost Analysis.",
                fuel_types: [
                    { fuel_type: "Gasoline", record_count: 2, total_liters: 30, total_expenditure: 1850, latest_price: 65, volume_weighted_average_price: 61.67, monthly: [{ month: "2026-12", volume_weighted_average_price: 61.67, total_expenditure: 1850 }] },
                    { fuel_type: "Diesel", record_count: 0, total_liters: 0, total_expenditure: 0, latest_price: null, volume_weighted_average_price: null, monthly: [] },
                ],
                fuel: { total_liters: 30, total_expenditure: 1850, record_count: 2 },
                charging: { total_kwh: 40, total_cost: 400 },
                efficiency: { estimated_km_per_liter: null, estimated_interval_count: 0, measured_km_per_liter: null, measured_interval_count: 0, note: "" },
            },
        },
        links: { cost_analysis: "/cost-analysis" },
    }).fuel;

    assert.ok(html.includes("30.00 L"));
    assert.ok(html.includes("40.00 kWh"));
    assert.ok(!html.includes("70.00"));
    assert.ok(html.includes("<td>N/A</td>"));
    assert.ok(!/allocated|remaining budget|committed/i.test(html));
    assert.ok(html.includes('href="/cost-analysis"'));

    const prices = renderAnalyticsPriceTrend([
        { fuel_type: "Gasoline", monthly: [{ month: "2026-11", volume_weighted_average_price: 60 }, { month: "2026-12", volume_weighted_average_price: 62 }] },
        { fuel_type: "Diesel", monthly: [{ month: "2026-12", volume_weighted_average_price: 55 }] },
    ]);
    assert.ok(prices.includes("<tr><th scope=\"row\">2026-11</th><td>60.00</td><td>N/A</td></tr>"));
    assert.ok(renderAnalyticsPriceTrend([]).includes("No recorded fuel prices"));
});

test("does not render links with unsafe schemes", () => {
    const { renderDashboardAnalytics } = loadAnalytics();
    const html = renderDashboardAnalytics({ ...payload, links: { reservations: "javascript:alert(1)", dispatch: "//evil.example/x" } });

    assert.ok(!html.trends.includes("javascript:"));
    assert.ok(!html.trends.includes("evil.example"));
});

test("discards a stale response that arrives after a newer request", async () => {
    const { createDashboardAnalyticsController } = loadAnalytics();
    const first = deferred();
    const second = deferred();
    const pending = [first, second];
    const states = [];
    const controller = createDashboardAnalyticsController({
        fetch: () => pending.shift().promise,
        onState: (state) => states.push(state),
    });

    const older = controller.load({ preset: "7d" });
    const newer = controller.load({ preset: "30d" });
    second.resolve(jsonResponse(200, { ...payload, period: { ...payload.period, preset: "30d" } }));
    await newer;
    first.resolve(jsonResponse(200, { ...payload, period: { ...payload.period, preset: "7d" } }));
    assert.equal(await older, null);

    const successes = states.filter((state) => state.status === "success");
    assert.equal(successes.length, 1);
    assert.equal(successes[0].data.period.preset, "30d");
});

test("reuses an identical request already in flight instead of sending a duplicate", async () => {
    const { createDashboardAnalyticsController } = loadAnalytics();
    let calls = 0;
    const controller = createDashboardAnalyticsController({
        fetch: async () => { calls += 1; return jsonResponse(200, payload); },
    });

    const [a, b] = await Promise.all([controller.load({ preset: "7d" }), controller.load({ preset: "7d" })]);
    assert.equal(calls, 1);
    assert.equal(a, b);

    await controller.load({ preset: "7d" });
    assert.equal(calls, 2);
});

test("reports loading, validation and failure states without sending invalid ranges", async () => {
    const { createDashboardAnalyticsController } = loadAnalytics();
    const states = [];
    let calls = 0;
    const responses = [
        jsonResponse(422, { message: "invalid", errors: { end_date: ["The date range cannot exceed 366 days."] } }),
        jsonResponse(500, { message: "Server Error" }),
    ];
    const controller = createDashboardAnalyticsController({
        fetch: async () => { calls += 1; return responses.shift(); },
        onState: (state) => states.push(state),
    });

    await controller.load({ preset: "custom", start_date: "2026-12-10", end_date: "2026-12-01" });
    assert.equal(calls, 0);
    assert.equal(states.at(-1).status, "invalid");

    await controller.load({ preset: "custom", start_date: "2025-01-01", end_date: "2026-12-01" });
    assert.deepEqual(states.slice(-2).map((state) => state.status), ["loading", "invalid"]);
    assert.match(states.at(-1).message, /366 days/);

    await controller.load({ preset: "90d" });
    assert.equal(states.at(-1).status, "error");
    assert.equal(states.at(-1).message, "Server Error");

    const offline = createDashboardAnalyticsController({
        fetch: async () => { throw new TypeError("Failed to fetch"); },
        onState: (state) => states.push(state),
    });
    await offline.load({ preset: "7d" });
    assert.equal(states.at(-1).status, "error");
    assert.match(states.at(-1).message, /retry/);
});

test("describes the selected period with its timezone", () => {
    const { describeAnalyticsPeriod } = loadAnalytics();

    assert.equal(describeAnalyticsPeriod(payload.period), "2026-12-05 to 2026-12-11 (7 days, Asia/Manila)");
    assert.equal(describeAnalyticsPeriod(null), "");
});

test("keeps the existing dashboard features and removes the toast-only period control", () => {
    assert.ok(!dashboardSource.includes("initDashboardChartControls"));
    assert.ok(!dashboardSource.includes("Open Reports for detailed analytics"));
    for (const name of ["renderDashboardWeeklyActivity", "loadDashboardLiveData", "initDashboardFleetMap", "startDashboardLiveUpdates", "initDashboardVehicleStatus"]) {
        assert.ok(dashboardSource.includes(`function ${name}(`) || dashboardSource.includes(`async function ${name}(`), name);
    }
});
