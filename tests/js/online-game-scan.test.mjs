import { test } from "node:test";
import assert from "node:assert/strict";

import { addressFromScan } from "../../resources/game-online/lobby/scan.js";

const site = { origin: "https://edugames.uz", roomUrl: (code) => `https://edugames.uz/uz/games/online/${code}` };

test("a code, a room address, an invitation and an old link of this site are followed", () => {
    assert.equal(addressFromScan("627 248", site), "https://edugames.uz/uz/games/online/627248");
    for (const address of [
        "https://edugames.uz/uz/games/online/627248?m=math",
        "https://edugames.uz/de/games/online/invite/abcdef123456",
        "https://edugames.uz/uz/games/online?invite=abcdef123456",
        "https://edugames.uz/game-online?code=627248",
    ]) {
        assert.equal(addressFromScan(address, site), address);
    }
});

test("another site, another page and plain text are not followed", () => {
    for (const value of [
        "https://evil.example/uz/games/online/627248",
        "https://edugames.uz/uz/games/online/watch?token=abc",
        "https://edugames.uz/logout",
        "javascript:alert(1)",
        "salom",
        "",
    ]) {
        assert.equal(addressFromScan(value, site), "");
    }
});
