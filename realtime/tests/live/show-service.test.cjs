"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const { createShowPlayer } = require("../../live/show-player.cjs");
const { createTape } = require("../../live/tape.cjs");
const { ORDER, createService, createSite, show } = require("./support/show-host.cjs");

const PLAN = JSON.parse(fs.readFileSync(path.join(__dirname, "support/show/report.json"), "utf8")).plan;

async function onAir(options = {}) {
  const site = createSite(options);
  const service = createService(site, options);
  await service.open();
  await service.run(2500);
  return { site, service, clock: site.clock, programme: programmeOf(site) };
}

function programmeOf({ session }) {
  const { seed, points, cursor, first_frame_at: start } = session.show;
  return show.programme({ seed, points, cursor, locale: session.locale, left: session.ends_at - start });
}

const kinds = (service, from = 0) => new Set(service.sent.slice(from).map(({ kind }) => kind));
const inner = ({ v, generation, tick, revision, locale, ending, ...scene }) => scene;

test("before the first frame the page shows the opening at its first moment, then the clock runs from the whole second", async () => {
  const site = createSite();
  const service = createService(site);
  site.clock.setWall(777);
  await service.run(4000);
  const waiting = service.page.last;
  assert.deepEqual([waiting.v, waiting.scene, waiting.moment, waiting.length, waiting.ending], [2, "opening", 0, 90000, false]);
  assert.deepEqual([waiting.generation, waiting.revision, waiting.locale, waiting.tick], [1, 1, "uz", site.clock.now() % 2 ** 32]);
  assert.notEqual(waiting.table.next, null);
  assert.deepEqual(site.reports.at(-1).show, { plan: null });

  service.encoders[0].live();
  const first = site.clock.now();
  await service.run(3000);
  assert.notEqual(first % 1000, 0);
  assert.equal(site.session.show.first_frame_at, Math.floor(first / 1000) * 1000);
  assert.deepEqual([service.page.last.scene, service.page.last.moment], ["opening", site.clock.now() - Math.floor(first / 1000) * 1000]);
  assert.equal(service.logged("show_begun").length, 1);
  assert.equal(service.pages.at(-1), "/show/");
});

test("the plan is in every report until the order names it, and it has the form Laravel is tested with", async () => {
  const site = createSite();
  site.deaf = true;
  const service = createService(site);
  await service.open();
  await service.run(5000);
  const told = site.reports.filter(({ phase }) => phase === "live");
  assert.ok(told.length >= 3);
  const { plan } = told[0].show;
  assert.ok(told.every((report) => JSON.stringify(report.show.plan) === JSON.stringify(plan)));
  assert.deepEqual(Object.keys(plan), Object.keys(PLAN));
  assert.deepEqual(plan.matches[0].map((value) => typeof value), PLAN.matches[0].map((value) => typeof value));
  assert.equal(plan.version, show.version("uz"));
  for (const minutes of [45, 30, 15]) {
    const { seed, points, cursor } = ORDER.show;
    const long = show.programme({ seed, points, cursor, locale: "uz", left: minutes * 60000 });
    assert.ok(JSON.stringify({ plan: long.plan }).length <= 2048);
  }

  site.deaf = false;
  await service.run(5000);
  assert.equal(site.session.show.plan, plan.version);
  assert.deepEqual([site.reports.at(-1).phase, site.reports.at(-1).show], ["live", { plan: null }]);
  assert.equal(service.logged("show_begun").length, 1);
});

test("the programme follows the wall clock, scene by scene, and no answer is told before it is shown", async () => {
  const { service, clock, site, programme } = await onAir();
  const start = site.session.show.first_frame_at;
  await service.until(programme.cues[0].at - 200);
  const scenes = new Set();
  for (let step = 0; step < 700; step += 1) {
    await service.run(50);
    const state = service.page.last;
    assert.deepEqual(inner(state), programme.sceneAt(clock.now() - start));
    if (state.scene === "question") assert.deepEqual([state.question.correct, state.left.pick, state.right.right], [null, null, null]);
    scenes.add(state.scene);
  }
  assert.ok(scenes.has("question") && scenes.has("answer"));
  assert.deepEqual(kinds(service, -600), new Set(["show"]));
});

test("the page accepts every state it is given, from the first frame to the end", async () => {
  const { isValidState } = await import("../../live/stage/show/show-state.js");
  for (const minutes of [15, 30, 45]) {
    const site = createSite({ minutes });
    const service = createService(site);
    await service.run(300);
    const states = [service.page.last];
    service.encoders[0].live();
    while (site.session) {
      await service.run(700, 700);
      const state = service.broadcast.stageState();
      if (state.v === 2) states.push(state);
    }
    assert.ok(states.length > 500);
    assert.deepEqual(new Set(states.map(({ scene }) => scene)).size, 7);
    assert.equal(states.find((state) => !isValidState(state)), undefined);
  }
  const { service, site } = await onAir();
  site.change({ desired: "off" });
  await service.run(1100);
  assert.deepEqual([service.page.last.ending, isValidState(service.page.last)], [true, true]);
});

test("an effect starts with the first frame that has reached its moment, each once and in order", async () => {
  const { service, site, programme } = await onAir();
  const start = site.session.show.first_frame_at;
  await service.until(programme.cues[0].at - 200);
  await service.run(40000);
  const passed = programme.cues.filter(({ at }) => start + at <= site.clock.now());
  assert.ok(passed.length > 4);
  assert.deepEqual(service.effects.map(({ name }) => name), passed.map(({ name }) => name));
  service.effects.forEach(({ at }, index) => {
    const late = at - start - passed[index].at;
    assert.ok(late >= 0 && late <= 100, String(late));
  });
});

test("the end of the closing ends the broadcast as done, without a break picture or an end scene", async () => {
  const { service, site, programme } = await onAir();
  await service.until(programme.endsAt - 2000);
  const from = service.sent.length;
  await service.run(1900);
  assert.equal(service.encoders[0].finished, null);
  await service.run(3000);
  assert.deepEqual(service.encoders[0].finished, { drain: true });
  assert.deepEqual([kinds(service, from), service.page.last.ending], [new Set(["show"]), false]);
  const last = site.reports.findLast(({ phase }) => phase === "ended");
  assert.deepEqual([last.reason, last.show], ["show_done", { plan: null }]);
  assert.deepEqual(site.counted, [programme.plan.champion]);
});

test("one report comes by itself as soon as the final has ended", async () => {
  for (const shift of [0, 700, 1300]) {
    const { service, site, programme } = await onAir();
    await service.run(shift);
    const over = programme.plan.final_second * 1000;
    await service.until(over - 100);
    assert.deepEqual(site.counted, []);
    await service.run(200);
    assert.deepEqual(site.counted, [programme.plan.champion]);
  }
});

test("a service that starts again in any phase goes on with the same programme and crowns one champion", async () => {
  const { site, programme } = await onAir({ minutes: 45 });
  const { final_second: final } = programme.plan;
  const starts = [100000, 300000, 1200000, final * 1000 + 1000, programme.endsAt - 20000];
  for (const at of starts) {
    const service = createService(site);
    const start = site.session.show.first_frame_at;
    const wide = start + at - site.clock.now();
    assert.ok(wide > 0);
    site.clock.pass(wide);
    await service.open();
    await service.run(2500);
    assert.deepEqual(inner(service.page.last), programme.sceneAt(site.clock.now() - start), String(at));
    assert.equal(site.reports.at(-1).show.plan, null);
    assert.ok(service.effects.every((effect) => programme.cues.some((cue) => Math.abs(start + cue.at - effect.at) <= 250)));
  }
  assert.deepEqual(site.counted, [programme.plan.champion]);
  site.clock.pass(20000);
  const late = createService(site);
  await late.run(3000);
  assert.deepEqual([late.encoders.length, site.reports.findLast(({ phase }) => phase === "ended").reason], [0, "show_done"]);
});

test("a service that dies before the final has ended and comes back in the closing has the result counted", async () => {
  const { site, programme } = await onAir();
  site.clock.pass(site.session.show.first_frame_at + programme.plan.final_second * 1000 + 20000 - site.clock.now());
  assert.deepEqual(site.counted, []);
  const service = createService(site);
  await service.open();
  assert.deepEqual([service.page.last.scene, service.page.last.closing.champion], ["closing", programme.plan.champion]);
  assert.deepEqual(site.counted, [programme.plan.champion]);
});

test("another version than the stored one shows the farewell for ten seconds and ends without a champion", async () => {
  const { site } = await onAir();
  site.learn({ plan: "1-0123456789ab" });
  site.clock.pass(400000);
  const service = createService(site);
  await service.run(3000);
  assert.deepEqual([service.page.last.scene, service.page.last.moment, service.page.last.closing.champion], ["closing", 0, null]);
  const reported = site.reports.length;
  service.encoders[0].live();
  await service.run(9000);
  assert.deepEqual([service.page.last.length, service.encoders[0].finished, service.page.last.ending], [10000, null, false]);
  assert.ok(service.page.last.moment > 8000);
  await service.run(3000);
  assert.deepEqual(service.encoders[0].finished, { drain: true });
  const told = site.reports.slice(reported);
  assert.ok(told.every((report) => !report.show || report.show.plan === null));
  assert.equal(told.findLast(({ phase }) => phase === "ended").reason, "show_done");
  assert.deepEqual([service.effects, service.logged("show_version").length, service.logged("show_begun").length], [[], 1, 0]);
});

test("an order that names another version in the middle of a match brings the farewell without a sound", async () => {
  const { service, site, programme } = await onAir();
  await service.until(programme.cues[2].at - 3000);
  const heard = service.effects.length;
  site.learn({ plan: "1-0123456789ab" });
  const start = site.session.show.first_frame_at;
  await service.run(9000);
  assert.ok(programme.cues.filter(({ at }) => at > programme.cues[1].at && start + at < site.clock.now()).length > 0);
  assert.deepEqual([service.page.last.scene, service.page.last.closing.champion, service.effects.length], ["closing", null, heard]);
  await service.run(5000);
  assert.equal(site.reports.findLast(({ phase }) => phase === "ended").reason, "show_done");
});

test("a page that dies in a match costs its effects and nothing of the programme", async () => {
  const { service, site, programme } = await onAir();
  const [, first, second, third] = programme.cues;
  await service.until(first.at - 500);
  service.page.alive = false;
  const heard = service.effects.length;
  await service.run(second.at - first.at + 1500);
  assert.equal(service.sent.at(-1).kind, "card");
  service.page.alive = true;
  await service.run(1500);
  assert.deepEqual(inner(service.page.last), programme.sceneAt(site.clock.now() - site.session.show.first_frame_at));
  assert.equal(service.effects.length, heard);
  await service.until(third.at + 200);
  assert.deepEqual(service.effects.slice(heard).map(({ name }) => name), [third.name]);
});

test("a stop in the opening shows the farewell with the closing code, and no effect", async () => {
  const { service, site } = await onAir();
  site.change({ desired: "off" });
  await service.run(1100);
  const { scene, ending, closing } = service.page.last;
  assert.deepEqual([scene, ending, closing.champion, closing.month.length], ["closing", true, null, 8]);
  assert.equal(service.sent.at(-1).kind, "show");
  assert.equal(service.encoders[0].finished, null);
  await service.run(5000);
  assert.ok(service.encoders[0].finished);
  assert.deepEqual([service.effects, site.reports.findLast(({ phase }) => phase === "ended").reason], [[], "stopped"]);
});

test("a stop before the first frame needs no programme", async () => {
  const site = createSite();
  const service = createService(site);
  await service.run(300);
  site.change({ desired: "off" });
  await service.run(1100);
  assert.deepEqual([service.page.last.scene, service.page.last.ending], ["closing", true]);
  await service.run(5000);
  assert.equal(site.reports.findLast(({ phase }) => phase === "ended").reason, "stopped");
});

test("a stop at a match plays no more effects, and the end of the time leaves the champion on the picture", async () => {
  const stopped = await onAir();
  await stopped.service.until(stopped.programme.cues[1].at - 1000);
  const heard = stopped.service.effects.length;
  stopped.site.change({ desired: "off" });
  await stopped.service.run(4000);
  assert.deepEqual([stopped.service.page.last.scene, stopped.service.effects.length], ["closing", heard]);

  const { service, site, programme } = await onAir();
  await service.until(programme.endsAt - 30000);
  site.session = { ...site.session, ends_at: site.clock.now() + 1000 };
  await service.run(4000);
  const { scene, ending, closing } = service.page.last;
  assert.deepEqual([scene, ending, closing.champion], ["closing", true, programme.plan.champion]);
  assert.equal(service.sent.at(-1).kind, "show");
  await service.run(4000);
  assert.equal(site.reports.findLast(({ phase }) => phase === "ended").reason, "ends_at");
});

test("a broadcast too short for a match ends as done exactly at the end of its time", async () => {
  const site = createSite({ minutes: 1 });
  const service = createService(site);
  await service.open();
  const ends = site.session.ends_at;
  await service.run(ends - site.clock.now() - 200);
  assert.deepEqual([service.page.last.scene, service.page.last.closing.champion], ["closing", null]);
  await service.run(1500);
  assert.equal(site.reports.findLast(({ phase }) => phase === "ended").reason, "show_done");
  assert.deepEqual([service.effects, site.counted], [[], []]);
});

test("effects missed while hidden are never played late, and the programme has gone on", async () => {
  const { service, site, programme } = await onAir();
  const [, first, second, third, next] = programme.cues;
  await service.until(first.at - 300);
  const heard = service.effects.length;
  site.change({ hidden: true });
  await service.until(third.at + 700);
  assert.ok(second.at < third.at);
  assert.equal(service.sent.at(-1).kind, "card");
  site.change({ hidden: false });
  await service.run(1500);
  assert.deepEqual([service.sent.at(-1).kind, service.effects.length], ["show", heard]);
  assert.deepEqual(inner(service.page.last), programme.sceneAt(site.clock.now() - site.session.show.first_frame_at));
  await service.until(next.at + 200);
  assert.deepEqual(service.effects.slice(heard).map(({ name }) => name), [next.name]);
});

test("a frame 250 ms after the moment still brings the effect, one a millisecond later does not", async () => {
  for (const [late, played] of [[250, 1], [251, 0]]) {
    const { service, site, programme } = await onAir();
    const cue = programme.cues[1];
    await service.until(cue.at - 2000);
    service.page.alive = false;
    const heard = service.effects.length;
    site.clock.pass(site.session.show.first_frame_at + cue.at + late - site.clock.now() - 50);
    service.page.alive = true;
    await service.run(50);
    await service.run(400);
    assert.equal(service.effects.length - heard, played, String(late));
  }
});

test("the moments of the effects are found across the overflow of the tick", async () => {
  const site = createSite();
  const { seed, points, cursor } = site.session.show;
  const programme = show.programme({ seed, points, cursor, locale: "uz", left: 15 * 60000 });
  const wrap = 2 ** 32 - (site.clock.now() % 2 ** 32);
  const forward = wrap - programme.cues[1].at - 1000;
  site.clock.setWall(forward);
  site.session.ends_at += forward;
  const service = createService(site);
  await service.open();
  await service.run(2500);
  const own = programmeOf(site);
  const start = site.session.show.first_frame_at;
  await service.until(own.cues[0].at - 200);
  await service.run(20000);
  const passed = own.cues.filter(({ at }) => start + at <= site.clock.now());
  assert.ok(start % 2 ** 32 > site.clock.now() % 2 ** 32 && passed.length >= 3);
  assert.deepEqual(service.effects.map(({ name }) => name), passed.map(({ name }) => name));
});

test("a clock set back by a second or two repeats no effect and takes back no answer", async () => {
  const { service, site, programme } = await onAir();
  const start = site.session.show.first_frame_at;
  await service.until(programme.cues[1].at + 300);
  const heard = service.effects.length;
  assert.deepEqual([service.page.last.scene, heard], ["answer", 1]);
  site.clock.setWall(-1500);
  const seen = new Set();
  for (let step = 0; step < 30; step += 1) {
    await service.run(50);
    seen.add(service.page.last.scene);
  }
  assert.deepEqual([seen, service.effects.length], [new Set(["answer"]), heard]);
  await service.until(programme.cues[2].at + 200);
  assert.deepEqual(inner(service.page.last), programme.sceneAt(site.clock.now() - start));
  assert.deepEqual([service.effects.length, service.effects.at(-1).name], [heard + 1, programme.cues[2].name]);
  assert.equal(service.logged("show_begun").length, 1);
});

test("a clock set back by more than five seconds takes the programme back with it", async () => {
  const { service, site, programme } = await onAir();
  const start = site.session.show.first_frame_at;
  await service.until(programme.cues[2].at + 300);
  const heard = service.effects.length;
  site.clock.setWall(-8000);
  await service.run(100);
  assert.deepEqual(inner(service.page.last), programme.sceneAt(site.clock.now() - start));
  await service.until(programme.cues[2].at + 200);
  assert.deepEqual([service.page.last.scene, service.effects.length], ["answer", heard]);
});

test("the scene of a session that is over is not given to the next one", () => {
  const { clock, session } = createSite();
  const player = createShowPlayer({ show, now: clock.now, log: { event() {} } });
  const state = { sessionId: 7, scene: "show", locale: "uz", endsAt: session.ends_at, firstFrameAt: clock.now(), show: session.show };
  player.follow(state);
  assert.equal(player.scene(7, clock.now()).scene, "opening");
  assert.equal(player.scene(8, clock.now()), null);
  player.follow({ ...state, sessionId: 8 });
  assert.deepEqual([player.scene(7, clock.now()), player.scene(8, clock.now()).scene], [null, "opening"]);
});

test("an effect without its file costs that sound and nothing of the broadcast", async () => {
  const played = [];
  const clip = Buffer.alloc(5880, 1);
  const tape = { mix: (sound, wish, cut, clips) => played.push(...clips), heard: () => null };
  const { service, programme } = await onAir({ tape, clips: { right: clip, wrong: clip } });
  await service.until(programme.cues[0].at + 200);
  assert.deepEqual([programme.cues[0].name, played], ["start", []]);
  await service.until(programme.cues[1].at + 200);
  assert.deepEqual([played, service.encoders[0].gone], [[clip], undefined]);
});

test("a site out of reach gives the break picture while the programme goes on, and the plan arrives later", async () => {
  const site = createSite();
  const service = createService(site);
  await service.run(200);
  site.down = true;
  service.encoders[0].live();
  await service.run(8000);
  assert.deepEqual([service.sent.at(-1).kind, service.page.last.scene], ["card", "opening"]);
  assert.ok(service.page.last.moment > 7000);
  site.down = false;
  await service.run(4000);
  const programme = programmeOf(site);
  assert.equal(service.sent.at(-1).kind, "show");
  assert.deepEqual([site.session.show.plan, site.plan], [programme.plan.version, programme.plan]);
  assert.deepEqual(inner(service.page.last), programme.sceneAt(site.clock.now() - site.session.show.first_frame_at));
});

test("an encoder that starts again in the middle keeps the first frame and the programme", async () => {
  const { service, site, programme } = await onAir();
  const start = site.session.show.first_frame_at;
  await service.until(programme.cues[2].at + 1000);
  service.encoders[0].leave("output_closed");
  await service.run(2500);
  assert.equal(service.encoders.length, 2);
  service.encoders[1].live();
  await service.run(2500);
  assert.deepEqual(inner(service.page.last), programme.sceneAt(site.clock.now() - start));
  assert.equal(Math.floor(site.reports.at(-1).first_frame_at / 1000) * 1000, start);
  assert.equal(service.logged("show_begun").length, 1);
});

test("a first frame that the order knows better than the service moves the programme to it", async () => {
  const site = createSite();
  site.deaf = true;
  const service = createService(site);
  await service.open();
  await service.run(1000);
  const start = Math.floor(site.clock.now() / 1000) * 1000 - 100000;
  site.learn({ first_frame_at: start });
  await service.run(1500);
  assert.deepEqual(inner(service.page.last), programmeOf(site).sceneAt(site.clock.now() - start));
  assert.deepEqual(site.reports.at(-1).show.plan, programmeOf(site).plan);
});

test("a sound command changes no picture, and the sound in force is what the tape plays", async () => {
  const tape = createTape({ track: Buffer.alloc(44100 * 4, 0x10) });
  const { service, site } = await onAir({ tape, clips: {} });
  await service.run(1000);
  assert.deepEqual(site.reports.at(-1).sound, { music: true, effects: true });
  const from = service.sent.length;
  const order = site.change({ sound: { music: false, effects: true } });
  const reply = service.broadcast.control(order);
  await service.run(100);
  assert.deepEqual([(await reply).status, (await reply).body.shown, (await reply).body.revision, (await reply).body.sound], [200, "game", 2, null]);
  await service.run(3000);
  assert.deepEqual([site.reports.at(-1).revision, site.reports.at(-1).sound], [2, { music: false, effects: true }]);
  assert.deepEqual([kinds(service, from), service.page.last.revision], [new Set(["show"]), 1]);

  const hidden = service.broadcast.control(site.change({ hidden: true }));
  await service.run(100);
  assert.deepEqual([(await hidden).body.shown, (await hidden).body.sound], ["card", null]);
  assert.equal(service.sent.at(-1).kind, "card");
});

test("a programme that cannot be computed ends this broadcast and not the service", async () => {
  const site = createSite();
  const broken = { ...show, programme: () => { throw new Error("no questions left"); } };
  const service = createService(site, { show: broken });
  await service.run(3000);
  const { phase, reason } = site.reports.findLast(({ session_id: id }) => id === ORDER.id);
  assert.deepEqual([phase, reason, service.encoders.length], ["failed", "source_unsupported", 0]);
  assert.equal(service.logged("show_failed").length, 1);
});

test("a show in a language without questions is refused without an encoder", async () => {
  const site = createSite();
  const service = createService(site, { show: { ...show, locales: () => ["en"] } });
  await service.run(1000);
  const { phase, reason } = site.reports.findLast(({ session_id: id }) => id === ORDER.id);
  assert.deepEqual([phase, reason, service.encoders.length], ["failed", "source_unsupported", 0]);
});
