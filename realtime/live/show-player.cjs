"use strict";

const LATE_MS = 250;
const SET_BACK_MS = 5000;
const HALF_TICK = 2 ** 31;

const wholeSecond = (ms) => Math.floor(ms / 1000) * 1000;

function createShowPlayer({ show, now, log }) {
  let session = null;
  let input = null;
  let programme = null;
  let begunAt = null;
  let reached = 0;
  let nextCue = 0;
  let finalTold = false;
  let farewell = null;
  let farewellAt = null;
  let ending = false;

  function reset(sessionId) {
    session = sessionId;
    input = null;
    programme = null;
    begunAt = null;
    farewell = null;
    farewellAt = null;
    ending = false;
  }

  function elapsed(at) {
    if (begunAt === null) return 0;
    const passed = at - begunAt;
    if (passed > reached || reached - passed > SET_BACK_MS) reached = passed;
    return reached;
  }

  function leave({ locale, show: order }) {
    farewell = show.farewell({ locale, points: order.points });
  }

  function compute({ locale, endsAt, show: order }, start) {
    const wanted = locale + ":" + start;
    if (input === wanted) return;
    input = wanted;
    const { seed, points, cursor } = order;
    programme = show.programme({ seed, points, cursor, locale, left: endsAt - (start ?? now()) });
    begunAt = start;
    reached = 0;
    nextCue = 0;
    finalTold = false;
    if (start === null) return;
    const { format, rounds, plan } = programme;
    log.event("show_begun", { session, format, rounds, version: plan.version, behind_ms: now() - start });
  }

  function follow(state) {
    if (state.sessionId !== session) reset(state.sessionId);
    if (state.scene === "end") {
      if (ending) return;
      ending = true;
      if (programme && programme.sceneAt(elapsed(now())).scene === "closing") return;
      if (!farewell) leave(state);
      farewellAt = farewellAt ?? now();
      return;
    }
    const { first_frame_at: stored, plan } = state.show;
    if (plan !== null && plan !== show.version(state.locale)) {
      if (!farewell) {
        log.event("show_version", { session, stored: plan, own: show.version(state.locale) });
        leave(state);
      }
      if (state.firstFrameAt !== null) farewellAt = farewellAt ?? now();
      return;
    }
    const first = stored ?? state.firstFrameAt;
    compute(state, first === null ? null : wholeSecond(first));
  }

  return {
    follow,
    endsAt() {
      if (farewell) return farewellAt === null ? null : farewellAt + farewell.length;
      return begunAt === null ? null : begunAt + programme.endsAt;
    },
    scene(sessionId, at) {
      if (sessionId !== session || !(farewell || programme)) return null;
      if (!farewell) return { ...programme.sceneAt(elapsed(at)), ending };
      const moment = farewellAt === null ? 0 : Math.min(farewell.length, Math.max(0, at - farewellAt));
      return { ...farewell, moment, ending };
    },
    plan({ sessionId, show: order }) {
      const known = sessionId === session && begunAt !== null && order.plan === null;
      return known ? programme.plan : null;
    },
    finalPassed() {
      if (finalTold || farewell || begunAt === null || programme.plan.final_second === null) return false;
      finalTold = now() >= begunAt + programme.plan.final_second * 1000;
      return finalTold;
    },
    effectsAt(tick) {
      const names = [];
      if (farewell || begunAt === null) return names;
      for (; nextCue < programme.cues.length; nextCue += 1) {
        const { at, name } = programme.cues[nextCue];
        const late = (tick - begunAt - at) >>> 0;
        if (late >= HALF_TICK) break;
        if (late <= LATE_MS) names.push(name);
      }
      return names;
    },
  };
}

module.exports = { LATE_MS, SET_BACK_MS, createShowPlayer };
