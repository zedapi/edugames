import rightAnswerUrl from "./sound/puntos.mp3?url";

export const MUSIC_PERCENT = 16;

const LEVELS = { intro: 0.21, join: 0.46, puntos: 0.36, fallo: 0.25, winner: 0.22 };
const OWN_FILES = { puntos: rightAnswerUrl };
const FADE_MS = 1500;
const FADE_STEP_MS = 50;

export function createBroadcastSound(baseUrl) {
  const playing = new Set();
  const ready = {};
  let fadeTimer = 0;

  const prepare = (name) => {
    const player = new Audio(OWN_FILES[name] ?? `${baseUrl}/${name}.mp3`);
    player.preload = "auto";
    player.volume = LEVELS[name];
    ready[name] = player;
  };

  const play = (name) => {
    const player = ready[name];
    prepare(name);
    playing.add(player);
    player.addEventListener("ended", () => playing.delete(player), { once: true });
    player.play().catch(() => playing.delete(player));

    return player;
  };

  Object.keys(LEVELS).forEach(prepare);

  return {
    play,

    playWinner(lengthMs) {
      const player = play("winner");
      const endsAt = performance.now() + lengthMs - 2 * FADE_STEP_MS;

      window.clearInterval(fadeTimer);
      fadeTimer = window.setInterval(() => {
        const left = endsAt - performance.now();

        if (left > 0) {
          player.volume = LEVELS.winner * Math.min(1, left / FADE_MS);
          return;
        }

        window.clearInterval(fadeTimer);
        player.pause();
        playing.delete(player);
      }, FADE_STEP_MS);
    },

    stop() {
      window.clearInterval(fadeTimer);
      playing.forEach((player) => player.pause());
      playing.clear();
    },
  };
}
