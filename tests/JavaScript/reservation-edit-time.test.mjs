import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const source = readFileSync(new URL("../../public/assets/js/reservation/reservation-edit.js", import.meta.url), "utf8");

for (const time of ["09:15:00", "09:15"]) {
    test(`edit reservation eligible assignments sends HH:mm from ${time}`, async () => {
        const requests = [];
        const fields = {
            editReservationVehicle: { dataset: {}, addEventListener() {} },
            editReservationDriver: {},
            editReservationDate: { value: "2026-11-20" },
            editReservationTime: { value: time },
        };
        const context = vm.createContext({
            window: {},
            document: { getElementById: id => fields[id], addEventListener() {} },
            URLSearchParams,
            fetch: async path => {
                requests.push(new URL(path, "https://fleet.example.invalid"));
                return { ok: true, json: async () => ({ vehicles: [] }) };
            },
        });
        vm.runInContext(source, context);
        await vm.runInContext("loadEditReservationOptions()", context);

        assert.equal(requests.length, 1);
        assert.equal(requests[0].pathname, "/reservation/eligible-assignments");
        assert.equal(requests[0].searchParams.get("schedule_time"), "09:15");
    });
}
