import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const secureExportSource = readFileSync(new URL("../../public/assets/js/core/secure-export.js", import.meta.url), "utf8");
const reportsExportSource = readFileSync(new URL("../../public/assets/js/reports/reports-export.js", import.meta.url), "utf8");

const forbiddenStorage = new Proxy({}, {
    get() {
        throw new Error("Export code must not use browser storage.");
    },
});

function element(extra = {}) {
    const listeners = {};
    return {
        value: "",
        checked: false,
        hidden: false,
        required: false,
        disabled: false,
        placeholder: "",
        textContent: "",
        classList: {
            names: new Set(),
            add(name) { this.names.add(name); },
            remove(name) { this.names.delete(name); },
            contains(name) { return this.names.has(name); },
        },
        listeners,
        addEventListener(type, handler) { listeners[type] = handler; },
        focus() {},
        ...extra,
    };
}

/**
 * Load the real export scripts against a minimal DOM. Responses are queued per request;
 * no network is used.
 */
function loadExportScripts(responses) {
    const requests = [];
    const toasts = [];
    const pdfOptions = [];
    const documentListeners = {};
    const elements = {
        secureExportModal: element(),
        secureExportForm: element(),
        secureExportFormat: element(),
        secureExportCurrentPassword: element(),
        secureExportProtectedFile: element(),
        secureExportPasswordFields: element({ hidden: true }),
        secureExportFilePassword: element(),
        secureExportFilePasswordConfirmation: element(),
        secureExportCurrentPasswordError: element(),
        secureExportError: element(),
        confirmSecureExport: element(),
        secureExportProtectionHint: element(),
    };
    const buttons = {};

    class FakePdf {
        constructor(options) {
            pdfOptions.push(options);
            this.internal = { pageSize: { width: 297, height: 210 }, getNumberOfPages: () => 1 };
        }

        setFontSize() {}

        setTextColor() {}

        text() {}

        autoTable() {}

        save() {}
    }

    const window = {
        SECURE_EXPORT_ALLOWED: true,
        SECURE_EXPORT_AUTHORIZE_URL: "/reports/secure-export/authorize",
        SECURE_EXPORT_CSV_URL: "/reports/secure-export/csv",
        FleetRBAC: { hasPermission: (module, key) => module === "reports" && key === "canExport" },
        jspdf: { jsPDF: FakePdf },
        showToast: (message, type) => toasts.push({ message, type }),
        setTimeout: (callback) => callback === undefined ? 0 : 0,
        localStorage: forbiddenStorage,
        sessionStorage: forbiddenStorage,
        getActiveReportOutputModel: () => ({
            reportType: "overview",
            title: "Overview Report",
            generatedDate: "2026-12-10",
            generatedTime: "09:00",
            kpis: { totalVehicles: 3 },
            columns: [{ key: "metric", label: "Metric" }],
            rows: [{ metric: "Synthetic" }],
            filterSummary: [],
        }),
    };

    const document = {
        getElementById: (id) => elements[id] ?? null,
        querySelector: () => ({ getAttribute: () => "synthetic-csrf-token" }),
        querySelectorAll: () => [],
        addEventListener: (type, handler) => { documentListeners[type] = handler; },
        createElement: () => ({ click() {}, remove() {} }),
        body: { appendChild() {} },
    };

    const context = vm.createContext({
        window,
        document,
        console: { error() {} },
        URL,
        Date,
        Number,
        JSON,
        Error,
        WeakSet,
        Promise,
        setTimeout: () => 0,
        localStorage: forbiddenStorage,
        sessionStorage: forbiddenStorage,
        fetch: async (url, options) => {
            requests.push({ url, options, body: JSON.parse(options.body) });
            const next = responses.shift() ?? { status: 200, body: { authorized: true, expires_in: 300 } };
            if (next.networkError) {
                throw new TypeError("Failed to fetch");
            }
            return {
                ok: next.status >= 200 && next.status < 300,
                status: next.status,
                headers: { get: () => null },
                json: async () => next.body,
            };
        },
    });

    vm.runInContext(secureExportSource, context);
    vm.runInContext(reportsExportSource, context);
    window.getActiveReportOutputModel = context.window.getActiveReportOutputModel;
    context.getActiveReportOutputModel = window.getActiveReportOutputModel;
    context.showToast = window.showToast;

    function button(id, action) {
        buttons[id] = {
            id,
            click() {
                // A real click first runs the capture listener, then the page's own handler.
                let stopped = false;
                documentListeners.click({
                    target: { closest: () => buttons[id] },
                    preventDefault() {},
                    stopImmediatePropagation() { stopped = true; },
                });
                if (!stopped) action();
            },
        };
        return buttons[id];
    }

    const pdfButton = button("exportReportsPDF", () => vm.runInContext("exportReportsToPdf()", context));
    const printButton = button("printReports", () => {});

    async function settle() {
        for (let index = 0; index < 10; index += 1) {
            await Promise.resolve();
        }
    }

    async function submitModal() {
        await elements.secureExportForm.listeners.submit({ preventDefault() {} });
        await settle();
    }

    return { window, elements, requests, toasts, pdfOptions, pdfButton, printButton, submitModal, settle };
}

test("a protected report PDF passes the separate file password to jsPDF exactly once", async () => {
    const page = loadExportScripts([{ status: 200, body: { authorized: true, expires_in: 300 } }]);

    page.pdfButton.click();
    assert.ok(page.elements.secureExportModal.classList.contains("show"));

    page.elements.secureExportCurrentPassword.value = "account-password";
    page.elements.secureExportProtectedFile.checked = true;
    page.elements.secureExportFilePassword.value = "file-password-123";
    page.elements.secureExportFilePasswordConfirmation.value = "file-password-123";
    await page.submitModal();

    assert.equal(page.requests.length, 1);
    assert.equal(page.requests[0].url, "/reports/secure-export/authorize");
    assert.equal(page.requests[0].options.method, "POST");
    assert.ok(!page.requests[0].url.includes("password"));
    assert.equal(page.requests[0].body.format, "pdf");
    assert.equal(page.requests[0].body.report_type, "overview");
    assert.equal(page.requests[0].body.protected_file, true);

    assert.equal(page.pdfOptions.length, 1);
    assert.equal(page.pdfOptions[0].encryption.userPassword, "file-password-123");
    assert.deepEqual({ ...page.window.consumeSecurePdfEncryption() }, {});
    assert.equal(page.elements.secureExportCurrentPassword.value, "");
    assert.equal(page.elements.secureExportFilePassword.value, "");
});

test("a later PDF in the confirmation window still offers file protection with an optional account password", async () => {
    const page = loadExportScripts([
        { status: 200, body: { authorized: true, expires_in: 300 } },
        { status: 200, body: { authorized: true, expires_in: 300 } },
    ]);

    page.pdfButton.click();
    page.elements.secureExportCurrentPassword.value = "account-password";
    await page.submitModal();
    assert.equal(page.pdfOptions.length, 1);
    assert.equal(page.pdfOptions[0].encryption, undefined);

    page.pdfButton.click();
    assert.ok(page.elements.secureExportModal.classList.contains("show"));
    assert.equal(page.elements.secureExportCurrentPassword.required, false);

    page.elements.secureExportProtectedFile.checked = true;
    page.elements.secureExportFilePassword.value = "second-file-password";
    page.elements.secureExportFilePasswordConfirmation.value = "second-file-password";
    await page.submitModal();

    assert.equal(page.requests[1].body.current_password, null);
    assert.equal(page.pdfOptions[1].encryption.userPassword, "second-file-password");
});

test("rapid repeated print clicks send a single authorization request", async () => {
    const page = loadExportScripts([
        { status: 200, body: { authorized: true, expires_in: 300 } },
        { status: 200, body: { authorized: true, expires_in: 300 } },
    ]);

    page.printButton.click();
    page.elements.secureExportCurrentPassword.value = "account-password";
    await page.submitModal();
    assert.equal(page.requests.length, 1);

    page.printButton.click();
    page.printButton.click();
    await page.settle();

    assert.equal(page.requests.length, 2);
});

test("an expired confirmation reopens the dialog with an explanation", async () => {
    const page = loadExportScripts([
        { status: 200, body: { authorized: true, expires_in: 300 } },
        { status: 422, body: { message: "Password confirmation failed.", errors: { current_password: ["Password confirmation failed."] } } },
    ]);

    page.printButton.click();
    page.elements.secureExportCurrentPassword.value = "account-password";
    await page.submitModal();
    assert.ok(!page.elements.secureExportModal.classList.contains("show"));

    page.printButton.click();
    await page.settle();

    assert.ok(page.elements.secureExportModal.classList.contains("show"));
    assert.match(page.elements.secureExportError.textContent, /expired/);
});

test("authorization, rate limit and network failures show clear messages", async () => {
    const forbidden = loadExportScripts([{ status: 403, body: { message: "This action is unauthorized." } }]);
    forbidden.printButton.click();
    forbidden.elements.secureExportCurrentPassword.value = "account-password";
    await forbidden.submitModal();
    assert.equal(forbidden.elements.secureExportError.textContent, "You are not authorized to export this report.");

    const limited = loadExportScripts([{ status: 429, body: { message: "Too many attempts." } }]);
    limited.printButton.click();
    limited.elements.secureExportCurrentPassword.value = "wrong";
    await limited.submitModal();
    assert.match(limited.elements.secureExportError.textContent, /Too many failed password attempts/);

    const offline = loadExportScripts([{ networkError: true }]);
    offline.printButton.click();
    offline.elements.secureExportCurrentPassword.value = "account-password";
    await offline.submitModal();
    assert.match(offline.elements.secureExportError.textContent, /Unable to reach the server/);
});
