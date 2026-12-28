import rightAnswerUrl from "./sound/puntos.mp3?url";

export const MUSIC_PERCENT = 16;

const LEVELS = { intro: 0.21, join: 0.46, puntos: 0.36, fallo: 0.25, winner: 0.22 };
const OWN_FILES = { puntos: rightAnswerUrl };
const FADE_MS = 1500;
const FADE_STEP_MS = 50;
const SWITCH_MS = 300;

export function createFade(apply) {
  let value = 1;
  let timer = 0;

  const set = (next) => {
    window.clearInterval(timer);
    value = next;
    apply(value);
  };

  return {
    set,

    to(target) {
      const [from, at] = [value, performance.now()];

      window.clearInterval(timer);
      timer = window.setInterval(() => {
        const change = (performance.now() - at) / SWITCH_MS;

        if (change >= Math.abs(target - from)) set(target);
        else apply((value = target > from ? from + change : from - change));
      }, FADE_STEP_MS);
    },
  };
}

export function createBroadcastSound(baseUrl) {
  const playing = new Map();
  const ready = {};
  let fadeTimer = 0;
  let allowed = true;
  let share = 1;

  const prepare = (name) => {
    const player = new Audio(OWN_FILES[name] ?? `${baseUrl}/${name}.mp3`);
    player.preload = "auto";
    player.volume = LEVELS[name];
    ready[name] = player;
  };

  const setLevel = (player, level) => {
    playing.set(player, level);
    player.volume = level * share;
  };

  const play = (name) => {
    if (!allowed) return null;
    const player = ready[name];
    prepare(name);
    setLevel(player, LEVELS[name]);
    player.addEventListener("ended", () => playing.delete(player), { once: true });
    player.play().catch(() => playing.delete(player));

    return player;
  };

  const stop = () => {
    window.clearInterval(fadeTimer);
    playing.forEach((level, player) => player.pause());
    playing.clear();
  };

  const fade = createFade((value) => {
    share = value;
    playing.forEach((level, player) => setLevel(player, level));
    if (share === 0) stop();
  });

  Object.keys(LEVELS).forEach(prepare);

  return {
    play,
    stop,

    allow(value) {
      allowed = value;
      fade[playing.size === 0 ? "set" : "to"](allowed ? 1 : 0);
    },

    playWinner(lengthMs) {
      const player = play("winner");
      if (!player) return;
      const endsAt = performance.now() + lengthMs - 2 * FADE_STEP_MS;

      window.clearInterval(fadeTimer);
      fadeTimer = window.setInterval(() => {
        const left = endsAt - performance.now();

        if (left > 0) {
          setLevel(player, LEVELS.winner * Math.min(1, left / FADE_MS));
          return;
        }

        window.clearInterval(fadeTimer);
        player.pause();
        playing.delete(player);
      }, FADE_STEP_MS);
    },
  };
}
