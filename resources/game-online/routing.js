import { CODE_PATTERN } from "./shared.js";

export const NOTICE_KEY = "online_game_notice";

const INVITE_PATTERN = /^[A-Za-z0-9_-]{8,80}$/;

export function readAddress(config = {}) {
    const code = CODE_PATTERN.test(String(config.roomCode || "")) ? String(config.roomCode) : "";
    const inviteToken = INVITE_PATTERN.test(String(config.inviteToken || "")) ? String(config.inviteToken) : "";
    const watchToken = String(config.watchToken || "").replace(/[^A-Za-z0-9_-]/g, "").slice(0, 96);
    let screen = "entry";
    if (config.screen === "create") {
        screen = "create";
    } else if (config.screen === "room" && code) {
        screen = "room";
    } else if (config.screen === "invite" && inviteToken) {
        screen = "invite";
    } else if (config.screen === "watch") {
        screen = "watch";
    }
    return { screen, code, inviteToken, watchToken };
}

export function inLocale(url, locale) {
    const address = String(url || "");
    return locale ? address.replace(/^((?:https?:\/\/[^/]+)?)\/[a-z]{2}(?=\/|\?|$)/, `$1/${locale}`) : address;
}

export function createRouting({ config, history, location, storage = null }) {
    let locale = "";
    const localised = (url) => inLocale(url, locale);
    const replace = (url) => history.replaceState(history.state, "", url);
    const roomUrl = (code) => localised(config.roomUrlTemplate).replace("__CODE__", encodeURIComponent(code));

    return {
        ...readAddress(config),
        roomUrl,
        entryUrl: () => localised(config.entryUrl),
        createUrl: () => localised(config.createUrl),
        inviteUrl: (token) => localised(config.inviteUrlTemplate).replace("__TOKEN__", token),
        goToRoom(code) {
            if (CODE_PATTERN.test(String(code))) {
                replace(roomUrl(code));
            }
        },
        dropShareMark() {
            const query = new URLSearchParams(location.search);
            if (!query.has("m")) {
                return;
            }
            query.delete("m");
            const rest = query.toString();
            replace(`${location.pathname}${rest ? `?${rest}` : ""}${location.hash || ""}`);
        },
        setLocale(next) {
            locale = String(next);
            replace(localised(`${location.pathname}${location.search}${location.hash || ""}`));
        },
        signInUrl(code) {
            const url = new URL(localised(config.loginUrl), "http://page.invalid");
            if (CODE_PATTERN.test(String(code))) {
                url.searchParams.set("path", new URL(roomUrl(code), url).pathname);
            }
            return url.host === "page.invalid" ? `${url.pathname}${url.search}` : url.toString();
        },
        stashNotice(code) {
            try {
                storage.setItem(NOTICE_KEY, String(code));
                return true;
            } catch (_) {
                return false;
            }
        },
        takeNotice() {
            try {
                const code = String(storage.getItem(NOTICE_KEY) || "");
                storage.removeItem(NOTICE_KEY);
                return /^[a-z_]+$/.test(code) ? code : "";
            } catch (_) {
                return "";
            }
        },
    };
}

export function createBackGuard({ history, view, ask, closeDialog, toEntry, url = () => undefined }) {
    let armed = false;
    let asking = false;

    function arm() {
        if (!armed) {
            armed = true;
            history.pushState({ onlineGameGuard: true }, "", url());
        }
    }

    function handlePopState() {
        armed = false;
        const current = view();
        if (current === "dialog") {
            arm();
            asking = false;
            closeDialog();
        } else if (current === "lobby" || current === "match") {
            arm();
            asking = true;
            ask();
        } else if (current === "result") {
            toEntry();
        } else {
            history.back();
        }
    }

    return {
        arm,
        handlePopState,
        stay() {
            asking = false;
            arm();
        },
        asking: () => asking,
    };
}
