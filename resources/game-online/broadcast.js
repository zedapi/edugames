import { MUSIC_PERCENT, createBroadcastSound, createFade } from "./broadcast-sound.js";

const RESULT_MS = 8000;
const CAPTION_LENGTH = 60;
const SOUND_HEARD_MS = 500;
const RUNNING = ["active", "paused"];
const BEFORE_START = ["waiting", "ready"];

export function takeBroadcastOrder() {
  const order = window.__LIVE_BROADCAST__;
  Reflect.deleteProperty(window, "__LIVE_BROADCAST__");

  if (order?.version !== 2 || typeof order.ticket !== "string" || order.ticket === "") {
    return null;
  }

  return { ticket: order.ticket, caption: order.caption, sound: order.sound };
}

function keepLight() {
  const root = document.documentElement;
  const lighten = () => {
    if (root.classList.contains("dark")) root.classList.remove("dark");
    if (root.style.colorScheme !== "light") root.style.colorScheme = "light";
    document.body.classList.remove("dark", "bg-gray-900");
  };

  lighten();
  new MutationObserver(lighten).observe(root, { attributeFilter: ["class", "style"] });
}

function showCaption(topbar, text) {
  const caption = document.createElement("p");
  caption.className = "live-caption";
  topbar.append(caption);

  const write = (value) => {
    const plain = String(value ?? "").replace(/\s+/g, " ").trim();
    caption.textContent = Array.from(plain).slice(0, CAPTION_LENGTH).join("");
    caption.hidden = caption.textContent === "";
  };

  write(text);
  document.addEventListener("live:caption", (event) => write(event.detail));
}

function followSound(first, sound, setMusic) {
  const marks = document.documentElement.dataset;
  const music = createFade((share) => setMusic(MUSIC_PERCENT * share));
  let latest = -1;
  let timer = 0;

  const obey = (order, change, delay) => {
    const { revision = 0, music: hasMusic = true, effects = true } = order ?? {};
    if (revision <= latest) return;
    latest = revision;
    music[change](hasMusic ? 1 : 0);
    sound.allow(effects);
    window.clearTimeout(timer);
    timer = window.setTimeout(() => {
      marks.liveSound = [revision, Number(hasMusic), Number(effects)].join(":");
    }, delay);
  };

  obey(first, "set", 0);
  document.addEventListener("live:sound", (event) => obey(event.detail, "to", SOUND_HEARD_MS));
}

export function createBroadcast({ caption, topbar, soundBaseUrl, soundOrder, setMusic }) {
  const marks = document.documentElement.dataset;
  const sound = createBroadcastSound(soundBaseUrl);
  const heard = new Set();
  let status = "";
  let guestHere = false;
  let resultTimer = 0;

  const showScene = (scene) => {
    window.clearTimeout(resultTimer);
    marks.liveScene = String(scene);
  };

  const endMatch = (winner) => {
    const seen = RUNNING.includes(status);
    status = "finished";

    if (!seen) {
      showScene(0);
      return;
    }

    showScene(2);
    resultTimer = window.setTimeout(() => showScene(0), RESULT_MS);
    if (winner) sound.playWinner(RESULT_MS);
  };

  marks.liveBroadcast = "1";
  keepLight();
  showCaption(topbar, caption);
  followSound(soundOrder, sound, setMusic);

  return {
    applyState(room, winner) {
      const before = status;
      const now = String(room.status);
      const guestBefore = guestHere;
      guestHere = !!room.players?.guest?.connected;

      if (now === "finished") {
        if (before !== "finished") endMatch(winner);
        return;
      }

      status = now;

      if (before === "" || (now === "active" && !RUNNING.includes(before))) {
        showScene(1);
      }

      if (before !== "" && now === "active" && before !== "active") {
        if (before !== "paused") heard.clear();
        sound.stop();
        sound.play("intro");
      }

      if (before !== "" && BEFORE_START.includes(now) && guestHere && !guestBefore) {
        sound.play("join");
      }
    },

    endMatch(winner) {
      if (status !== "finished" && status !== "") endMatch(winner);
    },

    answered({ side, seq, isCorrect } = {}) {
      const key = `${side}:${seq}`;
      if (!RUNNING.includes(status) || heard.has(key)) return;
      heard.add(key);
      sound.play(isCorrect ? "puntos" : "fallo");
    },

    beat() {
      if (status !== "") marks.liveBeat = String(Date.now());
    },

    close(reason) {
      if (marks.liveClosed !== undefined) return;
      marks.liveClosed = String(reason || "lost");
      sound.stop();
    },
  };
}
