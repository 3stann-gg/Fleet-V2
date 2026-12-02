import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const scripts = ["reservation-table.js", "reservation-view.js"].map(file =>
    readFileSync(new URL("../../public/assets/js/reservation/" + file, import.meta.url), "utf8"));

for (const status of ["Pending", "Approved", "Scheduled", "Completed", "Rejected", "Cancelled", null]) {
    test(`reservation details renders ${status ?? "a missing status"}`, { timeout: 2000 }, async () => {
        const statusElement = { textContent: "", className: "" };
        const competingStatus = { textContent: "", className: "" };
        const modal = {
            dataset: {},
            addEventListener() {},
            querySelector: selector => selector.includes("[data-reservation-detail-status]") ? statusElement : null,
        };
        const editButton = { addEventListener() {} };
        const fields = { viewReservationModal: modal, viewReservationStatusSummary: competingStatus,
            editReservationFromViewBtn: editButton };
        const reservation = { id: 6, request_type: "medical_supply_delivery", status };
        const opened = Promise.withResolvers();
        const context = vm.createContext({
            URLSearchParams,
            document: { getElementById: id => fields[id], addEventListener() {}, body: { addEventListener() {} } },
            window: {
                location: { search: "?view_reservation=6" },
                FleetRBAC: { getRole: () => "dispatcher", hasPermission: () => true },
                showToast: message => opened.reject(new Error(message)),
            },
            fetch: async url => {
                assert.equal(url, "/reservation/6");
                return { ok: true, json: async () => ({ reservation }) };
            },
            openReservationModal: opened.resolve,
        });
        for (const script of scripts) vm.runInContext(script, context);
        vm.runInContext("initViewReservationModal()", context);
        assert.equal(await opened.promise, modal);
        assert.equal(statusElement.textContent, status ?? "Not provided");
        assert.equal(statusElement.className, `status-badge ${status?.toLowerCase() ?? "out"}`);
        assert.equal(competingStatus.textContent, "");
        assert.equal(editButton.disabled, status !== "Pending");
    });
}
