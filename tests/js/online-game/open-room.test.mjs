import { test } from "node:test";
import assert from "node:assert/strict";
import { createOpenRoom } from "../../../resources/game-online/open-room.js";
import { createStorage } from "./fakes.mjs";

test("U-10: the open room is written, read until its end and removed", () => {
    let time = 1000;
    const open = createOpenRoom({ storage: createStorage(), now: () => time });
    assert.equal(open.read(), null);
    open.write({ code: "627248", endsAt: 5000 });
    assert.deepEqual(open.read(), { code: "627248", endsAt: 5000 });
    open.clear("111111");
    assert.equal(open.read().code, "627248");
    open.clear("627248");
    assert.equal(open.read(), null);
    open.write({ code: "627248", endsAt: 5000 });
    time = 5000;
    assert.equal(open.read(), null);
    open.write({ code: "627248" });
    assert.deepEqual(open.read(), { code: "627248", endsAt: null });
});

test("U-10: blocked storage is silent", () => {
    const fail = () => {
        throw new Error("blocked");
    };
    const open = createOpenRoom({ storage: { getItem: fail, setItem: fail, removeItem: fail } });
    assert.equal(open.read(), null);
    assert.equal(open.write({ code: "627248" }), false);
    assert.equal(open.clear(), false);
});
