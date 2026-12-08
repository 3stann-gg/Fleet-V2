import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const source = readFileSync(new URL("../../public/assets/js/fuel/finance-expense.js", import.meta.url), "utf8");

function openExpensePanel() {
    const requests = [];
    const feedback = { textContent: "" };
    let submit;
    const panel = {
        querySelector: () => feedback,
        addEventListener: (_type, listener) => { submit = listener; },
        replaceChildren() {},
    };

    class ExpenseForm {
        constructor(action, receipt) {
            this.action = action;
            this.receipt = receipt;
            this.isConnected = true;
        }

        querySelector() {
            return this.receipt;
        }
    }

    vm.runInNewContext(source, {
        document: { getElementById: () => ({ querySelector: () => panel }) },
        MutationObserver: class { observe() {} },
        HTMLFormElement: ExpenseForm,
        FormData: class {},
        fetch: async (url, options) => {
            requests.push([url, options.method]);
            return { ok: true, json: async () => ({ message: "Evidence validated locally." }) };
        },
    });

    return {
        requests,
        feedback,
        submit: (action, receipt = null) => submit({
            target: new ExpenseForm(action, receipt),
            submitter: { disabled: false },
            preventDefault() {},
        }),
    };
}

test("Finance validation and status actions submit without a receipt file input", async () => {
    const expense = openExpensePanel();

    for (const action of ["/fuel-records/1/finance-expense/validate", "/fuel-records/1/finance-expense/operation/refresh"]) {
        await expense.submit(action);
        assert.deepEqual(expense.requests.at(-1), [action, "POST"]);
    }
});

test("Finance evidence preparation still blocks oversized receipt files", async () => {
    const expense = openExpensePanel();
    const receipt = { files: [{ size: 101 }], dataset: { receiptMaxBytes: "100" }, focus() {} };

    await expense.submit("/fuel-records/1/finance-expense", receipt);

    assert.deepEqual(expense.requests, []);
    assert.equal(expense.feedback.textContent, "Choose a receipt no larger than 100 bytes.");
});
