import assert from "node:assert/strict";
import test from "node:test";
import { formatWib, wibStamp } from "../resources/js/time.ts";

test("WIB uses the Jakarta date across midnight in both languages", () => {
    for (const en of [false, true]) {
        assert.equal(formatWib("2026-12-31T16:59:59Z", en, "clock"), "23:59");
        const midnight = "2026-12-31T17:00:00+00:00";
        assert.equal(formatWib(midnight, en, "clock"), "00:00");
        assert.equal(formatWib(midnight, en, "date"), "1 Jan 2027");
        assert.equal(
            wibStamp(midnight, en),
            wibStamp("2027-01-01T00:00:00+07:00", en),
        );
        assert.match(wibStamp(Date.parse(midnight), en), /00[.:]00[.:]00 WIB$/);
        assert.equal(wibStamp("invalid", en), "—");
    }
});
