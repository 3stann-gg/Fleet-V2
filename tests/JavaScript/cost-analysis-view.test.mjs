import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const source = readFileSync(new URL("../../public/assets/js/cost-analysis/cost-pipeline.js", import.meta.url), "utf8");
const initSource = readFileSync(new URL("../../public/assets/js/cost-analysis/cost-init.js", import.meta.url), "utf8");

function loadCostPipeline(loadCostAnalysisSources) {
    const viewSelect = { value: "overview" };
    const sections = ["overview", "budget"].map(view => ({
        dataset: { costView: view },
        hidden: view !== "overview",
        setAttribute() {},
    }));
    const context = vm.createContext({
        document: {
            getElementById: id => id === "costAnalysisView" ? viewSelect : null,
            querySelectorAll: () => sections,
        },
        console: { error() {} },
        loadCostAnalysisSources,
        queueMicrotask,
    });
    vm.runInContext(source, context);
    return { viewSelect, budgetView: sections[1], refresh: context.refreshCostAnalysis };
}

test("Budget Analysis stays visible when local cost data fails to load", async () => {
    const error = new Error("Cost data unavailable");
    const { viewSelect, budgetView, refresh } = loadCostPipeline(async () => { throw error; });
    viewSelect.value = "budget";

    await assert.rejects(refresh({ reason: "filter" }), error);

    assert.equal(budgetView.hidden, false);
});

test("selecting Budget Analysis during a refresh reveals it and queues the filter update", async () => {
    const initialLoad = Promise.withResolvers();
    const error = new Error("Cost data unavailable");
    let loads = 0;
    const { viewSelect, budgetView, refresh } = loadCostPipeline(() => {
        loads++;
        return loads === 1 ? initialLoad.promise : Promise.reject(error);
    });

    const initialRefresh = refresh();
    viewSelect.value = "budget";
    await refresh({ reason: "filter" });

    assert.equal(budgetView.hidden, false);
    assert.equal(loads, 1);

    const rejected = assert.rejects(initialRefresh, error);
    initialLoad.reject(error);
    await rejected;
    assert.equal(loads, 2);
    assert.equal(budgetView.hidden, false);
});

test("Budget Analysis can open while local Budget Management is initializing", async () => {
    const budgetStarted = Promise.withResolvers();
    const budgetLoad = Promise.withResolvers();
    const viewSelect = new EventTarget();
    viewSelect.value = "overview";
    const fields = { costAnalysisPage: {}, costAnalysisView: viewSelect };
    const shownViews = [];
    const context = vm.createContext({
        window: {},
        document: {
            getElementById: id => fields[id],
            addEventListener() {},
        },
        fetch: async () => ({ ok: true, json: async () => ({}) }),
        initCostBudgetControls: () => {
            budgetStarted.resolve();
            return budgetLoad.promise;
        },
        showCostAnalysisView: view => shownViews.push(view),
    });
    vm.runInContext(initSource, context);

    const initialization = context.initCostAnalysisPage();
    await budgetStarted.promise;
    viewSelect.value = "budget";
    viewSelect.dispatchEvent(new Event("change"));

    assert.deepEqual(shownViews, ["overview", "budget"]);
    budgetLoad.resolve();
    await initialization;
});
