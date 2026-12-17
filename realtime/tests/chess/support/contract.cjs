"use strict";

const fs = require("node:fs");
const path = require("node:path");

const contract = JSON.parse(fs.readFileSync(path.resolve(__dirname, "../../../../tests/Fixtures/chess/contract.json"), "utf8"));

module.exports = { contract };
