import { copyText } from "../../js/lib/copy-link.js";
import { trapDialogFocus } from "../../js/lib/modal-focus.js";
import { bindFullscreenSwitch, createSettingsCard, setSwitch } from "../../js/lib/settings-card.js";
import { loadModule } from "../net/load-module.js";
import { inLocale } from "../routing.js";
import { storageOf } from "../shared.js";

const COPIED_MS = 2000;
const RUNNING = ["active", "paused"];
const LINK_MARGIN_MS = 5000;
const OFFER_KEY = "edugames:online-tug:full-screen";
const OFFER_SCREENS = ["(pointer: coarse)", "(min-width: 1900px)"];

export function rowsFor(state, { fullScreen = false, languages = 0 } = {}) {
    const plays = !!state.mySide;
    return {
        sound: true,
        full_screen: fullScreen,
        music: true,
        language: languages > 1,
        voice: plays && state.voiceAllowed,
        watch: plays && RUNNING.includes(state.status),
        report: plays && state.visibility === "public",
    };
}

export function watchUrl(base, token, origin) {
    const url = new URL(base, origin);
    url.searchParams.set("token", token);
    return url.toString();
}

export function createFullScreenOffer({ target, storage = storageOf("localStorage"), matches = (query) => window.matchMedia(query).matches }) {
    const page = target.ownerDocument;
    let offered = false;

    function asked() {
        try {
            return storage.getItem(OFFER_KEY) === "asked";
        } catch (_) {
            return true;
        }
    }

    function remember() {
        try {
            storage.setItem(OFFER_KEY, "asked");
        } catch (_) {
            return false;
        }
        return true;
    }

    return {
        wanted() {
            const suits = page.fullscreenEnabled && !page.fullscreenElement && OFFER_SCREENS.some(matches);
            offered = offered || (suits && !asked());
            return offered && suits;
        },
        passed() {
            if (offered) {
                offered = false;
                remember();
            }
        },
        accept() {
            offered = false;
            remember();
            target.requestFullscreen({ navigationUI: "hide" }).catch(() => {});
        },
    };
}

export function createReport({ frame, t, actions, announce, openOverlay }) {
    const layer = frame.querySelector("[data-report-dialog]");
    const panel = layer?.querySelector("[data-report-panel]");
    const send = layer?.querySelector("[data-report-send]");
    let release = null;

    function close() {
        if (!release) {
            return;
        }
        layer.hidden = true;
        release();
        release = null;
        const page = frame.ownerDocument;
        const here = page?.activeElement;
        if (here && (here === page.body || !here.checkVisibility())) {
            const place = ["[data-result-main]", "[data-menu]"].map((name) => frame.querySelector(name)).find((node) => node?.checkVisibility());
            place?.focus({ preventScroll: true });
        }
    }

    function open() {
        if (!layer || release) {
            return;
        }
        layer.hidden = false;
        const untrap = trapDialogFocus(panel, { onEscape: close, initialFocus: "input:checked" });
        const unguard = openOverlay?.(close);
        release = () => {
            untrap();
            unguard?.();
        };
    }

    const press = (event) => {
        if (event.target.closest("[data-report-open]")) {
            open();
        }
    };

    frame.addEventListener("click", press);
    layer?.querySelectorAll("[data-report-close]").forEach((node) => node.addEventListener("click", close));
    layer?.addEventListener("submit", async (event) => {
        event.preventDefault();
        send.disabled = true;
        const answer = await actions.report(new FormData(layer).get("reason"));
        send.disabled = false;
        if (answer.ok) {
            close();
            announce.note(t("screens.settings.report_done"));
        }
    });

    return {
        close,
        destroy() {
            close();
            frame.removeEventListener("click", press);
        },
    };
}

export function createSettings({ root, frame, t, actions, clock, config, i18n, announce, connection, sound, openOverlay }) {
    const find = (selector) => root.querySelector(selector);
    const cluster = find("[data-menu-cluster]");
    const toggle = find("[data-menu]");
    const panel = cluster.querySelector(".view-controls-panel");
    const row = (name) => cluster.querySelector(`[data-row="${name}"]`);
    const label = (name) => row(name).querySelector(".game-settings__label");
    const choices = (name) => cluster.querySelector(`[data-choices="${name}"]`);
    const languages = choices("language");
    const voiceNote = find("[data-voice-note]");
    const speaker = find("[data-sound]");
    const mute = find("[data-mute]");
    const tracks = [...cluster.querySelectorAll("[data-track]")];
    const steps = [...cluster.querySelectorAll("[data-by]")];
    const locales = config.localeOptions || [];
    let state = null;
    let voice = null;
    let voiceLoading = null;
    let voiceWanted = false;
    let voiceLost = false;
    let link = null;
    let copied = null;
    let unguard = null;
    let blocked = false;

    const say = (key) => t(`screens.settings.${key}`);
    const shares = !!navigator.share;
    const wordOf = (name) => say(name === "watch" && shares ? "watch_share" : name);

    const card = createSettingsCard({
        cluster,
        toggle,
        panel,
        keepsOpen: "[data-answer], [data-sound]",
        onOpenChange(open) {
            unguard?.();
            unguard = open ? openOverlay?.(() => card.setOpen(false)) : null;
            if (open) {
                watchLink();
            }
        },
    });

    async function watchLink() {
        if (!state || !rowsFor(state).watch) {
            return "";
        }
        const address = (token) => watchUrl(inLocale(config.watchPageUrl, i18n.locale()), token, window.location.href);
        if (link?.matchId === state.matchId && clock.remaining(link.expiresAt) > LINK_MARGIN_MS) {
            return address(link.token);
        }
        const { matchId } = state;
        const answer = await connection.request("room:watch:create", {});
        if (!answer.ok) {
            return "";
        }
        link = { matchId, expiresAt: answer.expiresAt, token: answer.token };
        return address(link.token);
    }

    async function shared(url) {
        try {
            await navigator.share({ title: t("screens.watch.title"), url });
            return true;
        } catch (error) {
            return error?.name === "AbortError";
        }
    }

    async function passWatchLink() {
        const url = await watchLink();
        if (url && shares && (await shared(url))) {
            return;
        }
        const done = !!url && (await copyText(url));
        const text = say(done ? "watch_copied" : "watch_failed");
        clearTimeout(copied);
        label("watch").textContent = text;
        announce.polite(text);
        copied = setTimeout(() => {
            label("watch").textContent = wordOf("watch");
        }, COPIED_MS);
    }

    const running = () => RUNNING.includes(state.status) && !state.closed && !state.replaced;

    function voiceNow() {
        if (voice) {
            return voice.state();
        }
        if (voiceWanted) {
            return { status: "busy" };
        }
        return { status: voiceLost ? "failed" : "off" };
    }

    function drawVoice() {
        const now = voiceNow();
        setSwitch(row("voice"), now.enabled || now.status === "busy");
        voiceNote.hidden = row("voice").hidden || now.status === "off";
        voiceNote.textContent = now.status === "failed" && now.error ? t(`errors.${now.error}`) : say(`voice_${now.status}`);
    }

    async function loadVoice() {
        const { createVoice } = await loadModule(() => import("./voice.js"));
        voice = createVoice({ connection, mySide: () => state.mySide, audioElement: new Audio(), onChange: drawVoice });
        connection.on("voice:presence", voice.presence);
        connection.on("voice:signal", voice.signal);
        voice.roomChanged(state);
        if (voiceWanted && running()) {
            await voice.toggle();
        }
    }

    async function pressVoice() {
        if (voice) {
            await voice.toggle();
            drawVoice();
            return;
        }
        voiceWanted = !voiceWanted;
        voiceLost = false;
        drawVoice();
        voiceLoading ??= loadVoice()
            .catch(() => {
                voiceLost = voiceWanted;
                voiceWanted = false;
            })
            .finally(() => {
                voiceLoading = null;
                drawVoice();
            });
    }

    function drawSound() {
        const now = sound.state();
        speaker.setAttribute("aria-pressed", String(!now.muted));
        mute.dataset.audioState = now.muted ? "off" : "on";
        mute.setAttribute("aria-pressed", String(now.muted));
        row("sound").querySelector(".view-label").textContent = `${now.music}%`;
        steps.forEach((button) => {
            button.setAttribute("aria-disabled", String(Number(button.dataset.by) < 0 ? now.music <= 0 : now.music >= 100));
        });
        tracks.forEach((track) => track.setAttribute("aria-checked", String(track.dataset.track === now.track)));
        if (now.blocked && !blocked) {
            announce.note(t("screens.match.sound_blocked"));
        }
        blocked = now.blocked;
    }

    function unfold(name, open) {
        choices(name).hidden = !open;
        row(name).setAttribute("aria-expanded", String(open));
    }

    function step(by) {
        const music = Math.min(100, Math.max(0, sound.state().music + by));
        sound.set(by > 0 ? { music, muted: false } : { music });
    }

    function drawLanguages() {
        languages.replaceChildren(
            ...locales.map(({ code, label: name }) => {
                const button = document.createElement("button");
                button.type = "button";
                button.className = "og-choice";
                button.lang = code;
                button.textContent = name;
                button.setAttribute("role", "radio");
                button.setAttribute("aria-checked", String(code === i18n.locale()));
                button.addEventListener("click", async () => {
                    await actions.setLocale(code);
                    languages.querySelector('[aria-checked="true"]')?.focus({ preventScroll: true });
                });
                return button;
            }),
        );
    }

    function drawWords() {
        cluster.querySelectorAll("[data-row]").forEach((node) => {
            node.querySelector(".game-settings__label").textContent = wordOf(node.dataset.row);
            if (node.getAttribute("role") === "group") {
                node.setAttribute("aria-label", say(node.dataset.row));
            }
        });
        panel.querySelector(".game-settings__title").textContent = say("title");
        ["aria-label", "title"].forEach((name) => panel.querySelector("[data-settings-close]").setAttribute(name, say("close")));
        drawLanguages();
        drawSound();
    }

    steps.forEach((button) => button.addEventListener("click", () => step(Number(button.dataset.by))));
    [speaker, mute].forEach((button) => button.addEventListener("click", () => sound.set({ muted: !sound.state().muted })));
    tracks.forEach((track) => track.addEventListener("click", () => sound.set({ track: track.dataset.track })));
    ["music", "language"].forEach((name) => row(name).addEventListener("click", () => unfold(name, choices(name).hidden)));
    row("voice").addEventListener("click", pressVoice);
    row("watch").addEventListener("click", passWatchLink);
    row("report").addEventListener("click", () => card.setOpen(false));
    bindFullscreenSwitch(row("full_screen"), { target: frame });
    const forget = sound.onChange(drawSound);

    return {
        close: () => card.setOpen(false),
        render(next, previous) {
            state = next;
            if (!previous) {
                drawWords();
            }
            const rows = rowsFor(state, { fullScreen: !row("full_screen").hidden, languages: locales.length });
            Object.entries(rows).forEach(([name, shown]) => {
                row(name).hidden = !shown;
            });
            voiceWanted = voiceWanted && running();
            voice?.roomChanged(state);
            drawVoice();
        },
        destroy() {
            clearTimeout(copied);
            card.setOpen(false);
            forget();
            voiceWanted = false;
            voice?.destroy();
        },
    };
}
