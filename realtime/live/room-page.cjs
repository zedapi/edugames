"use strict";

const { createBrowserPipe } = require("./browser-pipe.cjs");

const DENIED = ["microphone", "camera", "notifications", "display-capture", "geolocation", "midi", "clipboard-read"];
const REQUIRED = ["microphone", "camera", "notifications"];
const WORLD = "live-strip";
const START_ATTEMPTS = 50;
const NAVIGATE_MS = 15000;
const BLANK = "about:blank";

function stripScript({ origin, frameCode, roomStrip, generation, choice }) {
  return [
    "(function () {",
    '"use strict";',
    "if (window.top !== window || location.origin !== " + JSON.stringify(origin) + ") return;",
    "const LIVE_STRIP = " + JSON.stringify({ generation, choice }) + ";",
    frameCode.replace(/^export /gm, ""),
    roomStrip,
    "})();",
  ].join("\n");
}

function handOver({ origin, ticket, caption, sound }) {
  const value = JSON.stringify({ version: 2, ticket, caption: caption || "", sound });
  return "if (window.top === window && location.origin === " + JSON.stringify(origin) + ") window.__LIVE_BROADCAST__ = " + value + ";";
}

function samePlace(left, right) {
  if (!URL.canParse(left)) return false;
  const [one, other] = [new URL(left), new URL(right)];
  return one.origin === other.origin && one.pathname === other.pathname;
}

function createRoomPage(options) {
  const { child, onFault, onReady } = options;
  let page = null;
  let session = null;
  let address = null;
  let arrived = false;
  let opened = null;
  let landed = null;
  let scripts = [];
  let turn = 0;

  const pipe = createBrowserPipe({ input: child.stdio[3], output: child.stdio[4], onEvent, onBroken: () => onFault("crashed") });
  const call = (method, params, limit) => pipe.send(method, params, session, limit);
  const quiet = (work) => work.catch(() => {});

  function onEvent({ method, params, sessionId }) {
    if (method === "Target.targetCreated" || method === "Target.targetInfoChanged") {
      const { type, targetId } = params.targetInfo;
      if (page && type === "page" && targetId !== page) quiet(pipe.send("Target.closeTarget", { targetId }));
      return;
    }
    if (method === "Target.targetCrashed" && params.targetId === page) onFault("crashed");
    if (method === "Target.targetDestroyed" && params.targetId === page) onFault("crashed");
    if (sessionId !== session) return;
    if (method === "Inspector.targetCrashed") onFault("crashed");
    if (method === "Page.javascriptDialogOpening") quiet(call("Page.handleJavaScriptDialog", { accept: false }));
    if (method === "Page.frameNavigated" && !params.frame.parentId) landed = params.frame.loaderId;
    if (method === "Page.frameNavigated" && !params.frame.parentId && address) {
      if (samePlace(params.frame.url, address)) arrived = true;
      else if (arrived || params.frame.url !== BLANK) onFault("left");
    }
  }

  async function findPage() {
    for (let left = START_ATTEMPTS; left > 0; left -= 1) {
      const { targetInfos } = await pipe.send("Target.getTargets");
      const found = targetInfos.find((target) => target.type === "page");
      if (found) return found.targetId;
      await new Promise((resolve) => setTimeout(resolve, 100));
    }
    throw new Error("browser_silent");
  }

  async function prepare() {
    page = await findPage();
    session = (await pipe.send("Target.attachToTarget", { targetId: page, flatten: true })).sessionId;
    for (const name of DENIED) {
      const denied = pipe.send("Browser.setPermission", { permission: { name }, setting: "denied" });
      await (REQUIRED.includes(name) ? denied : quiet(denied));
    }
    await pipe.send("Browser.setDownloadBehavior", { behavior: "deny" });
    await pipe.send("Target.setDiscoverTargets", { discover: true });
    await call("Inspector.enable");
    await call("Page.enable");
  }

  async function clear() {
    const old = scripts;
    scripts = [];
    for (const identifier of old) await quiet(call("Page.removeScriptToEvaluateOnNewDocument", { identifier }));
  }

  async function add(mine, source, worldName) {
    if (mine !== turn) return;
    const { identifier } = await call("Page.addScriptToEvaluateOnNewDocument", { source, worldName });
    scripts.push(identifier);
  }

  const announce = (name, detail) =>
    call("Runtime.evaluate", {
      expression: "document.dispatchEvent(new CustomEvent(" + JSON.stringify(name) + ", { detail: " + JSON.stringify(detail) + " }))",
    });

  async function readMark(name) {
    if (!opened || opened !== landed) return "";
    const { result } = await call("Runtime.evaluate", {
      expression: "document.documentElement.getAttribute(" + JSON.stringify(name) + ') || ""',
      returnByValue: true,
    });
    return typeof result.value === "string" ? result.value : "";
  }

  prepare().then(onReady, () => onFault("crashed"));

  return {
    async open(wish) {
      turn += 1;
      const mine = turn;
      address = null;
      arrived = false;
      opened = null;
      await quiet(call("Page.stopLoading"));
      await clear();
      await add(mine, stripScript(wish), WORLD);
      await add(mine, handOver(wish));
      if (mine !== turn) return;
      address = wish.address;
      const { errorText, loaderId } = await call("Page.navigate", { url: wish.address }, NAVIGATE_MS);
      if (mine !== turn) return;
      if (errorText) throw new Error("page_refused");
      opened = loaderId;
      await clear();
    },
    async leave() {
      turn += 1;
      const mine = turn;
      address = null;
      arrived = false;
      opened = null;
      await clear();
      if (mine === turn) await call("Page.navigate", { url: BLANK });
    },
    caption: (text) => announce("live:caption", text || ""),
    sound: (order) => announce("live:sound", order),
    closedReason: () => readMark("data-live-closed"),
    soundMark: () => readMark("data-live-sound"),
    dispose: pipe.close,
  };
}

module.exports = { createRoomPage, stripScript, handOver };
