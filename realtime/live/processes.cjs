"use strict";

const { WIDTH, HEIGHT } = require("./frame-code.cjs");

const SIZE = WIDTH + "x" + HEIGHT;
const SCREEN = WIDTH + 1 + "x" + (HEIGHT + 1) + "x24";
const FPS = "30";
const COLOR = ["-color_range", "tv", "-colorspace", "bt709", "-color_primaries", "bt709", "-color_trc", "bt709"];
const ROOM_AGENT =
  "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/156.0.0.0 Safari/537.36 EduGamesLiveBot/2";
const TO_VIDEO = "scale=in_range=pc:out_range=tv:out_color_matrix=bt709,format=yuv420p";

function childEnv(extra) {
  return { PATH: "/usr/local/bin:/usr/bin:/bin", LANG: "C.UTF-8", ...extra };
}

function xvfbArgs(options) {
  return [
    options.display,
    "-screen",
    "0",
    SCREEN,
    "-nolisten",
    "tcp",
    "-nolisten",
    "local",
    "-auth",
    options.authFile,
    "-displayfd",
    "3",
  ];
}

function chromiumArgs(options) {
  const args = [
    "--kiosk",
    "--app=http://127.0.0.1:" + options.stagePort + (options.page || "/"),
    "--user-data-dir=" + options.profileDir,
    "--window-position=0,0",
    "--window-size=" + WIDTH + "," + HEIGHT,
    "--force-device-scale-factor=1",
    "--force-color-profile=srgb",
    "--hide-scrollbars",
    "--mute-audio",
    "--no-first-run",
    "--no-default-browser-check",
    "--no-pings",
    "--no-proxy-server",
    "--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1",
    "--disable-features=Translate,MediaRouter,OptimizationHints,AutofillServerCommunication",
    "--disable-background-networking",
    "--disable-background-timer-throttling",
    "--disable-backgrounding-occluded-windows",
    "--disable-renderer-backgrounding",
    "--disable-breakpad",
    "--disable-component-update",
    "--disable-default-apps",
    "--disable-domain-reliability",
    "--disable-extensions",
    "--disable-gpu",
    "--disable-infobars",
    "--disable-session-crashed-bubble",
    "--disable-sync",
    "--password-store=basic",
    "--use-mock-keychain",
  ];
  return options.noSandbox ? args.concat("--no-sandbox", "--test-type") : args;
}

function roomChromiumArgs(options) {
  const { host, port, hosts } = options;
  const rules = ["MAP " + host + ":" + port + " 127.0.0.1:" + port, "MAP * ~NOTFOUND", ...hosts.map((name) => "EXCLUDE " + name)];
  const changed = { "--app": null, "--mute-audio": null, "--kiosk": ["--kiosk", "about:blank"], "--host-resolver-rules": null };
  return chromiumArgs({ ...options, stagePort: 0 })
    .flatMap((value) => {
      const name = value.split("=")[0];
      if (!(name in changed)) return [value];
      return changed[name] || [];
    })
    .concat(
      "--host-resolver-rules=" + rules.join(", "),
      "--remote-debugging-pipe",
      "--autoplay-policy=no-user-gesture-required",
      "--user-agent=" + ROOM_AGENT,
      "--disable-quic",
      "--deny-permission-prompts",
      "--force-webrtc-ip-handling-policy=disable_non_proxied_udp",
    );
}

function pulseArgs(socket) {
  return [
    "-n",
    "--daemonize=no",
    "--use-pid-file=no",
    "--exit-idle-time=-1",
    "--disallow-module-loading=yes",
    "--disallow-exit=yes",
    "--disable-shm=yes",
    "--realtime=no",
    "--high-priority=no",
    "--log-target=stderr",
    "--log-level=error",
    "-L",
    "module-null-sink sink_name=live format=s16le rate=44100 channels=2",
    "-L",
    "module-native-protocol-unix auth-cookie-enabled=0 socket=" + socket,
  ];
}

function recorderArgs() {
  return ["--raw", "--device=live.monitor", "--format=s16le", "--rate=44100", "--channels=2", "--latency-msec=20"];
}

function captureArgs(options) {
  return [
    "-nostdin",
    "-hide_banner",
    "-filter_threads",
    "1",
    "-loglevel",
    "error",
    "-f",
    "x11grab",
    "-framerate",
    FPS,
    "-video_size",
    SIZE,
    "-draw_mouse",
    "0",
    "-i",
    options.display + ".0",
    "-vf",
    TO_VIDEO,
    "-pix_fmt",
    "yuv420p",
    "-f",
    "rawvideo",
    "pipe:1",
  ];
}

function cardArgs(source) {
  return [
    "-nostdin",
    "-hide_banner",
    "-filter_threads",
    "1",
    "-loglevel",
    "error",
    "-i",
    source,
    "-frames:v",
    "1",
    "-vf",
    TO_VIDEO,
    "-pix_fmt",
    "yuv420p",
    "-f",
    "rawvideo",
    "pipe:1",
  ];
}

function trackArgs(source, sides = "c0=c0|c1=c0") {
  return [
    "-nostdin",
    "-hide_banner",
    "-filter_threads",
    "1",
    "-loglevel",
    "error",
    "-i",
    source,
    "-af",
    "pan=stereo|" + sides,
    "-ar",
    "44100",
    "-f",
    "s16le",
    "pipe:1",
  ];
}

function encoderArgs(options) {
  const input = ["-f", "rawvideo", "-pix_fmt", "yuv420p", "-s", SIZE, "-r", FPS, ...COLOR, "-i", "pipe:0"];
  const sound = ["-probesize", "32", "-analyzeduration", "0", "-f", "s16le", "-ar", "44100", "-ac", "2", "-i", "pipe:4"];
  const video = [
    "-c:v",
    "libx264",
    "-preset",
    "veryfast",
    "-threads",
    "1",
    "-tune",
    "zerolatency",
    "-profile:v",
    "high",
    "-pix_fmt",
    "yuv420p",
    "-b:v",
    "8M",
    "-maxrate",
    "8M",
    "-bufsize",
    "8M",
    "-nal-hrd",
    "cbr",
    "-g",
    "60",
    "-keyint_min",
    "60",
    "-sc_threshold",
    "0",
    "-bf",
    "0",
    ...COLOR,
  ];
  const audio = ["-c:a", "aac", "-b:a", "128k", "-ar", "44100", "-ac", "2"];
  const network = options.port
    ? ["-fpre", options.presetFile, "-rtmp_tcurl", options.tcUrl, "-f", "flv", "rtmp://127.0.0.1:" + options.port + options.app]
    : ["-f", "flv", options.file];

  return [
    "-nostdin",
    "-hide_banner",
    "-filter_threads",
    "1",
    "-y",
    "-loglevel",
    "warning",
    "-nostats",
    "-stats_period",
    "1",
    "-progress",
    "pipe:3",
    ...input,
    ...sound,
    "-map",
    "0:v",
    "-map",
    "1:a",
    ...video,
    ...audio,
    "-shortest",
    "-flvflags",
    "no_duration_filesize",
    ...network,
  ];
}

function previewArgs(file) {
  return [
    "-nostdin",
    "-hide_banner",
    "-filter_threads",
    "1",
    "-y",
    "-loglevel",
    "error",
    "-threads",
    "1",
    "-f",
    "rawvideo",
    "-pix_fmt",
    "yuv420p",
    "-s",
    SIZE,
    ...COLOR,
    "-i",
    "pipe:0",
    "-frames:v",
    "1",
    "-threads",
    "1",
    "-vf",
    "scale=640:-2:in_range=tv:out_range=pc,format=yuvj420p",
    "-q:v",
    "5",
    "-f",
    "image2",
    "-update",
    "1",
    "-atomic_writing",
    "1",
    file,
  ];
}

function xauthority(display, cookie) {
  const field = (bytes) => {
    const length = Buffer.alloc(2);
    length.writeUInt16BE(bytes.length);
    return Buffer.concat([length, bytes]);
  };
  return Buffer.concat([
    Buffer.from([0xff, 0xff]),
    field(Buffer.alloc(0)),
    field(Buffer.from(display.slice(1))),
    field(Buffer.from("MIT-MAGIC-COOKIE-1")),
    field(cookie),
  ]);
}

function signalGroup(child, signal) {
  if (!child.pid || child.exitCode !== null || child.signalCode !== null) return;
  try {
    process.kill(-child.pid, signal);
  } catch (_) {
    child.kill(signal);
  }
}

module.exports = {
  childEnv,
  xvfbArgs,
  chromiumArgs,
  roomChromiumArgs,
  pulseArgs,
  recorderArgs,
  captureArgs,
  cardArgs,
  trackArgs,
  encoderArgs,
  previewArgs,
  xauthority,
  signalGroup,
};
