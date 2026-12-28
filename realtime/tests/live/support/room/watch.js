"use strict";

const handed = window.__LIVE_BROADCAST__;
delete window.__LIVE_BROADCAST__;
const root = document.documentElement;
const audio = new AudioContext();
const gain = audio.createGain();
const tone = audio.createOscillator();
tone.frequency.value = 1000;
gain.gain.value = 0;
tone.connect(gain).connect(audio.destination);
tone.start();

const tell = (body) => fetch("/fixture/seen", { method: "POST", body: JSON.stringify(body) });
const outcome = (work) => Promise.resolve().then(work).then(() => "allowed", () => "refused");
tell({ version: handed && handed.version, caption: handed && handed.caption, audio: audio.state });
document.addEventListener("live:caption", (event) => tell({ caption: event.detail }));

const actions = {
  scene: (value) => {
    root.dataset.liveScene = value;
  },
  color: (value) => {
    document.getElementById("ground").style.background = value;
  },
  leave: (value) => {
    location.href = value;
  },
  busy: (value) => {
    for (const until = Date.now() + value; Date.now() < until; );
  },
  mute: () => audio.suspend(),
  video(value) {
    const film = document.createElement("video");
    Object.assign(film, { src: value, loop: true, muted: true, autoplay: true });
    film.className = "film";
    document.body.insertBefore(film, document.getElementById("flash"));
    film.onplaying = () => tell({ video: film.videoWidth });
  },
  async probe(value) {
    const got = {};
    for (const target of value) got[target] = await outcome(() => fetch(target, { mode: "no-cors" }));
    got.microphone = await outcome(() => navigator.mediaDevices.getUserMedia({ audio: true }));
    got.notifications = await Notification.requestPermission();
    got.window = await outcome(() => {
      if (!window.open("/fixture/other", "_blank")) throw new Error("no window");
    });
    got.storage = JSON.stringify({ ...localStorage, ...sessionStorage }) + location.href + document.cookie;
    tell({ probe: got });
  },
};

const stream = new EventSource("/fixture/stream?ticket=" + encodeURIComponent(handed ? handed.ticket : ""));
stream.onmessage = (event) => {
  const message = JSON.parse(event.data);
  if (message.beat) root.dataset.liveBeat = Date.now();
  if (message.closed) root.dataset.liveClosed = message.closed;
  Object.keys(actions).forEach((name) => name in message && actions[name](message[name]));
};
stream.onerror = () => {
  stream.close();
  root.dataset.liveClosed = root.dataset.liveClosed || "lost";
};

const flash = document.getElementById("flash");
const runner = document.getElementById("runner");
let lit = false;
(function paint() {
  const on = Date.now() % 1000 < 200;
  if (on !== lit) {
    lit = on;
    flash.style.background = on ? "#fff" : "#000";
    gain.gain.setValueAtTime(on ? 0.5 : 0, audio.currentTime);
  }
  runner.style.left = (Date.now() / 3) % 1700 + "px";
  requestAnimationFrame(paint);
})();
