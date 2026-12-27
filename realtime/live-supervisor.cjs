"use strict";

const path = require("path");
const dotenv = require("dotenv");
const { startSupervisor } = require("./live/supervisor.cjs");

const envPath = process.env.LIVE_ENV_FILE || path.resolve(process.cwd(), ".env");
dotenv.config({ path: envPath, quiet: true });

startSupervisor({ env: process.env })
  .then((supervisor) => {
    const stop = () => supervisor.stop().then(() => process.exit(0));
    const crash = (error) => {
      supervisor.log.event("crashed", { error: String(error && error.stack) });
      process.exit(1);
    };
    process.on("exit", supervisor.kill);
    process.on("SIGTERM", stop);
    process.on("SIGINT", stop);
    process.on("uncaughtException", crash);
    process.on("unhandledRejection", crash);
  })
  .catch((error) => {
    process.stderr.write("live supervisor refused to start: " + (error.code || error.message) + "\n");
    process.exit(1);
  });
