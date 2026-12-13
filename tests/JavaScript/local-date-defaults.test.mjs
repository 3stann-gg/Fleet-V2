import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";

const LOCAL_TODAY = "new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10)";
const UTC_TODAY = "new Date().toISOString().slice(0, 10)";

const forms = [
    "../../public/assets/js/fuel/fuel-modal.js",
    "../../public/assets/js/fuel/charging.js",
    "../../public/assets/js/traffic-violations/traffic-violations.js",
];

/** Evaluates the default-date expression at a fixed instant in the given time zone. */
function defaultDateAt(isoInstant, timeZone) {
    const originalZone = process.env.TZ;
    const RealDate = Date;
    const fixed = new RealDate(isoInstant).getTime();

    process.env.TZ = timeZone;
    globalThis.Date = class extends RealDate {
        constructor(...args) {
            super(...(args.length ? args : [fixed]));
        }

        static now() {
            return fixed;
        }
    };

    try {
        return new Function(`return ${LOCAL_TODAY};`)();
    } finally {
        globalThis.Date = RealDate;
        process.env.TZ = originalZone;
    }
}

test("defaults to the Manila calendar date during the early-morning hours", () => {
    assert.equal(defaultDateAt("2026-12-13T17:30:00Z", "Asia/Manila"), "2026-12-14");
    assert.equal(defaultDateAt("2026-12-13T23:59:00Z", "Asia/Manila"), "2026-12-14");
    assert.equal(defaultDateAt("2026-12-14T15:59:00Z", "Asia/Manila"), "2026-12-14");
    assert.equal(defaultDateAt("2026-12-14T16:00:00Z", "Asia/Manila"), "2026-12-15");
});

test("fills the fuel, charging and traffic violation dates with the local date, not the UTC date", () => {
    for (const form of forms) {
        const source = readFileSync(new URL(form, import.meta.url), "utf8");

        assert.ok(source.includes(LOCAL_TODAY), `${form} must default to the local date`);
        assert.ok(!source.includes(UTC_TODAY), `${form} must not default to the UTC date`);
    }
});
