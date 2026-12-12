import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const script = readFileSync(new URL("../../public/assets/js/maintenance/maintenance-export.js", import.meta.url), "utf8");

const TEXT = {
    ".maintenance-number": "MNT-0001",
    ".maintenance-vehicle": "AMB-01",
    ".maintenance-service-type": "Oil Change",
    ".maintenance-technician": "Bay 2",
    ".maintenance-scheduled-date": "2026-12-01",
    ".maintenance-completion-date": "2026-12-02",
    ".maintenance-priority": "High",
    ".status-badge": "Completed",
};

function maintenanceRow(dataset) {
    return {
        classList: { contains: () => false },
        dataset,
        querySelector: (selector) => (selector in TEXT ? { textContent: TEXT[selector] } : null),
    };
}

/**
 * Runs the real Excel export against one table row with a recording XLSX stub. No browser or download.
 */
function exportToExcel(rows) {
    const written = [];
    const toasts = [];
    const context = vm.createContext({
        console: { error() {}, warn() {}, log() {} },
        showToast: (message, type) => toasts.push({ message, type }),
        document: {
            addEventListener() {},
            getElementById: (id) => (id === "maintenanceTableBody" ? { querySelectorAll: () => rows } : null),
        },
        window: {},
    });
    context.window.XLSX = {
        utils: {
            book_new: () => ({ sheets: [] }),
            aoa_to_sheet: (data) => ({ data }),
            book_append_sheet: (book, sheet, name) => book.sheets.push({ name, sheet }),
        },
        writeFile: (book, filename) => written.push({ book, filename }),
    };
    vm.runInContext(script, context);
    vm.runInContext("exportMaintenanceToExcel()", context);

    return { written, toasts };
}

test("exports maintenance records to Excel with every value under its own header", () => {
    const { written, toasts } = exportToExcel([
        maintenanceRow({ cost: "1500.5", odometer: "42000", description: "Engine oil", partsUsed: "Filter", notes: "Checked" }),
    ]);

    assert.equal(written.length, 1);
    assert.match(written[0].filename, /^Maintenance_Records_\d{4}-\d{2}-\d{2}\.xlsx$/);
    const [headers, row] = written[0].book.sheets[0].sheet.data;
    assert.equal(row.length, headers.length);
    const byHeader = Object.fromEntries(headers.map((header, index) => [header, row[index]]));
    assert.equal(byHeader["Maintenance No."], "MNT-0001");
    assert.match(byHeader.Cost, /^PHP 1,500\.50$/);
    assert.equal(byHeader.Status, "Completed");
    assert.equal(byHeader.Odometer, "42000");
    assert.equal(byHeader.Description, "Engine oil");
    assert.equal(byHeader["Parts Used"], "Filter");
    assert.equal(byHeader.Notes, "Checked");
    assert.deepEqual(toasts.map((toast) => toast.type), ["success"]);
});

test("exports a record without a recorded cost as PHP 0.00", () => {
    const { written } = exportToExcel([maintenanceRow({})]);
    const [headers, row] = written[0].book.sheets[0].sheet.data;

    assert.equal(row[headers.indexOf("Cost")], "PHP 0.00");
    assert.equal(row[headers.indexOf("Notes")], "");
});
