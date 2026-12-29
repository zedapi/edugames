import { CODE_PATTERN, SETUP_KEY, returnRefusal, usableName } from "../shared.js";
import { matchLine } from "./invite.js";
import { inMatch } from "../room/view.js";

const OTHER_CODE = ["room_not_found", "room_code_invalid", "invite_invalid", "invite_closed"];
const FULL = ["room_full", "match_in_progress"];
const AWAY = ["offline", "timeout", "server_error", "rate_limited"];
const SIGNED_OUT = ["sign_in_required", "unauthorized"];
const OVER_THE_ROOM = ["replaced", "updating", "session_ended"];

const WATCH_REFUSALS = {
    watch_invalid: "screens.watch.expired",
    room_not_found: "screens.watch.expired",
    watch_own_match: "errors.watch_own_match",
    kicked: "closed.kicked",
};

export function joinCard(state, { signedIn = false, viewer = false } = {}) {
    const card = cardOf(state, signedIn, viewer);
    if (signedIn || card.primary?.run !== "new") {
        return card;
    }
    return { ...card, primary: undefined, secondary: card.primary, codeField: true, visitor: "screens.join.visitor_create" };
}

function cardOf(state, signedIn, viewer) {
    const offer = state.offer;
    const fresh = viewer ? { label: "screens.watch.entry", run: "entry" } : { label: "screens.join.new_game", run: "new" };
    if (state.screen === "closed") {
        const known = ["wait_timeout", "host_left", "kicked", "server_restart"];
        return { kind: "message", title: `closed.${known.includes(state.closed?.code) ? state.closed.code : "host_left"}`, primary: fresh };
    }
    if (state.screen === "replaced") {
        return { kind: "message", title: "screens.join.replaced", primary: { label: "screens.join.continue_here", run: "take-back" } };
    }
    if (state.screen === "updating") {
        return { kind: "message", title: "screens.join.updating" };
    }
    if (state.screen === "session_ended") {
        return {
            kind: "message",
            title: "screens.match.session_ended",
            note: "screens.match.session_ended_text",
            primary: { label: "screens.match.reload", run: "reload" },
        };
    }
    if (state.screen === "checking") {
        return { kind: "wait" };
    }

    const code = state.refusal?.error_code || "";
    if (viewer && WATCH_REFUSALS[code]) {
        const title = WATCH_REFUSALS[code];
        return { kind: "message", title, note: title === "screens.watch.expired" ? "screens.watch.expired_text" : "", primary: fresh };
    }
    if (!code || (state.screen === "join" && offer) || (code === "not_in_room" && offer)) {
        if (!offer) {
            return { kind: "wait" };
        }
        if (offer.visibility === "public" && !signedIn) {
            return { kind: "message", offer, title: "screens.join.public_sign_in", primary: { label: "screens.join.sign_in", run: "sign-in" } };
        }
        return { kind: "form", offer, error: code === "not_in_room" ? "" : code };
    }
    if (code === "same_account") {
        const title = offer?.ownSeat === "guest" ? "screens.join.own_seat" : "screens.join.same_account";
        return { kind: "message", title, primary: { label: "screens.join.return", run: "take-back" } };
    }
    if (code === "already_in_room") {
        const open = state.refusal.params?.status === "open";
        const back = { label: open ? "screens.join.return_open" : "screens.join.return", run: "go-room" };
        return open
            ? { kind: "message", title: "screens.dialogs.switch_title", primary: { label: "screens.join.join_anyway", run: "join-leaving" }, secondary: back }
            : { kind: "message", title: "errors.already_in_room", primary: back };
    }
    if (OTHER_CODE.includes(code)) {
        const title = code.startsWith("invite_") ? `errors.${code}` : "errors.room_not_found";
        return { kind: "message", title, codeField: true };
    }
    if (FULL.includes(code)) {
        return { kind: "message", title: "errors.room_full", primary: fresh };
    }
    if (code === "room_finished") {
        return { kind: "message", title: "errors.room_finished", primary: fresh };
    }
    if (SIGNED_OUT.includes(code)) {
        const title = code === "unauthorized" ? "errors.unauthorized" : "screens.join.public_sign_in";
        return { kind: "message", title, primary: { label: "screens.join.sign_in", run: "sign-in" } };
    }
    if (AWAY.includes(code)) {
        return { kind: "message", title: "screens.join.server_away", primary: { label: "screens.join.retry", run: "retry" } };
    }
    return { kind: "message", title: "errors.server_error", refusal: state.refusal, primary: fresh };
}

function rememberedName() {
    try {
        return String(JSON.parse(window.localStorage.getItem(SETUP_KEY))?.name || "").slice(0, 32);
    } catch (_) {
        return "";
    }
}

export function createJoinView({ root, t, actions, config, routing, i18n, announce }) {
    const find = (selector) => root.querySelector(selector);
    const form = find("[data-join-form]");
    const codeForm = find("[data-join-code]");
    const field = find("#onlineJoinName");
    const codeField = find("#onlineJoinCode");
    const submit = form.querySelector("button");
    const primary = find("[data-join-primary]");
    const secondary = find("[data-join-secondary]");
    const heading = find("[data-join-title]");
    const codeSubmit = codeForm.querySelector("button");
    let state = null;
    let card = { kind: "wait" };
    let busy = false;
    let localError = "";

    field.value = String(config.chosenName || rememberedName());

    function text(selector, value) {
        const node = find(selector);
        node.hidden = !value;
        node.textContent = value || "";
    }

    function button(node, action) {
        node.hidden = !action;
        node.textContent = action ? t(action.label) : "";
        node.dataset.run = action?.run || "";
        node.disabled = busy;
    }

    function draw() {
        const shownForm = card.kind === "form";
        find("[data-join-wait]").hidden = card.kind !== "wait";
        const offer = card.offer;
        const named = shownForm ? t("screens.join.title", { name: offer.hostName }) : card.title ? t(card.title) : "";
        text("[data-join-title]", card.refusal ? i18n.refusalText(card.refusal) : named);
        text("[data-join-match]", offer && shownForm ? matchLine(offer, t) : "");
        text("[data-join-note]", shownForm && offer.hostAway ? t("screens.lobby.host_away") : card.note ? t(card.note) : "");
        form.hidden = !shownForm;
        codeForm.hidden = !card.codeField;
        codeSubmit.classList.toggle("og-button--solid", !card.primary);
        codeSubmit.classList.toggle("og-button--outline", !!card.primary);
        text("[data-join-visitor]", card.visitor ? t(card.visitor) : "");
        const failure = localError || (shownForm && card.error ? i18n.refusalText(state.refusal) : "");
        text("[data-join-error]", failure);
        field.setAttribute("aria-invalid", String(!!failure));
        submit.disabled = busy;
        button(primary, card.primary);
        button(secondary, card.secondary);
    }

    async function sit(options) {
        if (busy) {
            return;
        }
        const name = field.value.trim();
        if (!usableName(name)) {
            localError = t("errors.name_too_short");
            draw();
            field.focus();
            return;
        }
        busy = true;
        localError = "";
        draw();
        await (routing.screen === "invite" ? actions.takeInvite(name, options) : actions.join(name, options));
        busy = false;
        draw();
    }

    async function run(name) {
        if (name === "new") {
            await actions.newGame();
        } else if (name === "entry") {
            actions.toEntry();
        } else if (name === "take-back") {
            busy = true;
            draw();
            const answer = await actions.takeSeatBack();
            busy = false;
            draw();
            if (!answer.ok && state.screen === "replaced") {
                announce.note(i18n.refusalText(returnRefusal(answer)));
            }
        } else if (name === "join-leaving") {
            sit({ leaveOpenRoom: true });
        } else if (name === "go-room") {
            window.location.assign(routing.roomUrl(state.refusal.params.code));
        } else if (name === "sign-in") {
            window.location.assign(routing.signInUrl(state.offer?.code || routing.code));
        } else if (name === "reload") {
            actions.reload();
        } else if (name === "retry") {
            actions.retry();
        }
    }

    form.addEventListener("submit", (event) => {
        event.preventDefault();
        sit({});
    });
    field.addEventListener("input", () => {
        localError = "";
        find("[data-join-error]").hidden = true;
        field.removeAttribute("aria-invalid");
    });
    codeForm.addEventListener("submit", (event) => {
        event.preventDefault();
        const code = codeField.value.replace(/[\s\p{Pd}]+/gu, "");
        if (!CODE_PATTERN.test(code)) {
            text("[data-join-code-error]", t("errors.room_code_invalid"));
            codeField.focus();
            return;
        }
        window.location.assign(routing.roomUrl(code));
    });
    codeField.addEventListener("input", () => text("[data-join-code-error]", ""));
    primary.addEventListener("click", () => run(primary.dataset.run));
    secondary.addEventListener("click", () => run(secondary.dataset.run));
    find("[data-join-back]").addEventListener("click", (event) => {
        event.preventDefault();
        actions.toEntry();
    });

    return {
        screens: ["checking", "join", "refused", "closed", ...OVER_THE_ROOM],
        shows: (next) => ["checking", "join", "refused", "closed"].includes(next.screen) || (OVER_THE_ROOM.includes(next.screen) && !inMatch(next)),
        render(next, previous) {
            state = next;
            const before = card.kind;
            const said = heading.textContent;
            const active = root.ownerDocument?.activeElement;
            const held = active && root.contains(active) ? active : null;
            card = joinCard(state, { signedIn: config.isAuthenticated, viewer: routing.screen === "watch" });
            if (previous && previous.screen !== state.screen) {
                localError = "";
            }
            draw();
            if (card.kind === "form" && before !== "form" && !root.hidden) {
                field.focus({ preventScroll: true });
            }
            if (card.kind === "message" && !root.hidden && heading.textContent !== said) {
                announce.polite(heading.textContent);
                const dropped = held ? held.disabled || !held.checkVisibility() : ["lobby", "join"].includes(previous?.screen) && root.ownerDocument?.activeElement === root.ownerDocument?.body;
                if (dropped || previous?.screen === "lobby" || (state.screen === "closed" && previous && previous.screen !== "closed")) {
                    heading.focus({ preventScroll: true });
                }
            }
        },
        destroy() {},
    };
}
