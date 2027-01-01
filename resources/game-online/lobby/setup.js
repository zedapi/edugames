import { choosePlural } from "../../js/lib/plural-choice.js";
import { createSetupSteps } from "../../js/lib/setup-steps.js";
import { createI18n } from "../i18n.js";
import { createConnection } from "../net/socket.js";
import { createRouting } from "../routing.js";
import { createQuestionDialog } from "../room/view.js";
import { SETUP_KEY, storageOf, usableName } from "../shared.js";

const OPPONENTS = ["human", "bot"];
const MODES = ["math", "subject"];
const OPERATIONS = ["+", "-", "*", "/", "compare"];
const DIGITS = [1, 2, 3];
const TIMES = [60, 180, 300, 600, 0];
const STEPS = ["opponent", "questions", "time"];
const OWN_ADDRESS_MS = 3000;

export const BOT_LEVELS = {
    easy: { accuracy: 65, reaction: 0, minDelayMs: 4000, maxDelayMs: 7000 },
    medium: { accuracy: 78, reaction: 10, minDelayMs: 2600, maxDelayMs: 4600 },
    hard: { accuracy: 90, reaction: 45, minDelayMs: 1700, maxDelayMs: 3100 },
};

export function reactionDelays(percent) {
    const maxDelayMs = Math.round(5000 - (percent / 100) * 4200);
    return { minDelayMs: Math.round(maxDelayMs * 0.45), maxDelayMs };
}

const oneOf = (value, list, fallback) => (list.includes(value) ? value : fallback);
const ownNumber = (value, min, max) => (Number.isInteger(value) && value >= min && value <= max ? value : null);

export function normalizeChoice(raw = {}) {
    const operations = Array.isArray(raw.operations) ? OPERATIONS.filter((value) => raw.operations.includes(value)) : [];
    return {
        opponent: oneOf(raw.opponent, OPPONENTS, "human"),
        level: oneOf(raw.level, Object.keys(BOT_LEVELS), "medium"),
        accuracy: ownNumber(raw.accuracy, 20, 100),
        reaction: ownNumber(raw.reaction, 0, 100),
        mode: oneOf(raw.mode, MODES, "math"),
        operations: operations.length ? operations : ["+"],
        digits: oneOf(raw.digits, DIGITS, 1),
        setId: ownNumber(raw.setId, 1, Number.MAX_SAFE_INTEGER) ?? 0,
        time: oneOf(raw.time, TIMES, 180),
        name: typeof raw.name === "string" ? raw.name.slice(0, 32) : "",
    };
}

export function readChoice(storage) {
    try {
        const stored = JSON.parse(storage.getItem(SETUP_KEY));
        return stored?.version === 1 ? normalizeChoice(stored) : null;
    } catch (_) {
        return null;
    }
}

export function writeChoice(storage, choice, chosenName = "") {
    const name = choice.name === chosenName ? "" : choice.name;
    try {
        storage.setItem(SETUP_KEY, JSON.stringify({ version: 1, ...choice, name }));
    } catch (_) {
        return false;
    }
    return true;
}

export function createPayload(choice, { botName = "", language = "", visibility = "" } = {}) {
    const payload = {
        mode: choice.mode,
        teamName: choice.name.trim(),
        timeLimitSec: choice.time,
        opponentType: choice.opponent,
        language,
    };
    if (visibility) {
        payload.visibility = choice.opponent === "bot" ? "private" : visibility;
    }
    if (choice.mode === "subject") {
        payload.subjectId = choice.setId;
    } else {
        payload.math = { operations: choice.operations.slice(), difficulty: String(choice.digits) };
    }
    if (choice.opponent === "bot") {
        payload.bot = { difficulty: choice.level, name: botName };
        if (choice.accuracy !== null) {
            payload.bot.accuracy = choice.accuracy / 100;
        }
        if (choice.reaction !== null) {
            Object.assign(payload.bot, reactionDelays(choice.reaction));
        }
    }
    return payload;
}

export function widensNumbers(choice, widened) {
    return widened.some((entry) => choice.operations.includes(entry.operation) && Number(entry.difficulty) === choice.digits);
}

async function addressIsGone(address) {
    const controller = new AbortController();
    const limit = setTimeout(() => controller.abort(), OWN_ADDRESS_MS);
    try {
        const { status } = await fetch(address, {
            method: "HEAD",
            mode: "same-origin",
            credentials: "same-origin",
            cache: "no-store",
            redirect: "manual",
            signal: controller.signal,
        });
        return status === 404 || status === 410;
    } catch (_) {
        return false;
    } finally {
        clearTimeout(limit);
    }
}

function createDeparture(location, entryUrl) {
    let leaving = false;
    return async () => {
        if (leaving) {
            return;
        }
        leaving = true;
        if (await addressIsGone(location.href)) {
            location.replace(entryUrl);
        } else {
            location.reload();
        }
    };
}

export function mountSetup({
    root,
    config,
    preferred = "",
    storage = storageOf("localStorage"),
    location = window.location,
    connection = createConnection({
        url: config.socketUrl,
        path: config.socketPath,
        token: config.authToken,
        tokenRefreshUrl: config.tokenRefreshUrl,
        csrfToken: config.csrfToken,
        onlineTarget: window,
        storage: storageOf("sessionStorage"),
        goToEntry: createDeparture(location, config.entryUrl),
    }),
}) {
    const find = (selector) => root.querySelector(selector);
    const i18n = createI18n({ messages: config.messages, locale: config.currentLocale, loadUrlTemplate: config.translationsUrlTemplate });
    const routing = createRouting({ config, history: window.history, location, storage: storageOf("sessionStorage") });
    const dialog = createQuestionDialog(document.querySelector("[data-dialog]"));
    const t = (key, params) => i18n.t(`screens.setup.${key}`, params);
    const decimal = config.currentLocale === "en" ? "." : ",";
    const seconds = (ms) => String(Math.round(ms / 100) / 10).replace(".", decimal);

    const stored = readChoice(storage);
    const choice = stored ?? normalizeChoice();
    choice.name = String(config.chosenName || choice.name);
    if (preferred === "bot") {
        choice.opponent = "bot";
    }

    let sets = [];
    let widened = [];
    let setsState = "loading";
    let visibility = config.publicRoomsEnabled ? "private" : "";
    let busy = false;

    const nameField = find("#onlineSetupName");
    const createButton = find("[data-create-room]");
    const nextButton = find("[data-setup-next]");
    const advanced = find("[data-advanced]");
    const advancedToggle = find("[data-advanced-toggle]");
    const accuracy = find("[data-accuracy]");
    const reaction = find("[data-reaction]");
    const list = find("[data-sets-list]");
    const search = find("[data-sets-search]");

    const steps = createSetupSteps(find(".setup-steps"), {
        path: STEPS,
        alert: find("[data-setup-alert]"),
        onStep: () => render(),
    });

    function problem(step) {
        if (step === "opponent") {
            return usableName(choice.name) ? "" : i18n.t("errors.name_too_short");
        }
        if (choice.mode === "math") {
            return step === "questions" && !choice.operations.length ? t("pick_operation") : "";
        }
        return !choice.setId && setsState === "ready" ? i18n.t("errors.set_required") : "";
    }

    function check(name, value) {
        root.querySelectorAll(`input[name="${name}"]`).forEach((input) => {
            input.checked = Array.isArray(value) ? value.includes(input.value) : input.value === String(value);
        });
    }

    function summary() {
        const questions = choice.mode === "math"
            ? [...choice.operations.map((value) => find(`[data-op-name="${CSS.escape(value)}"]`).textContent), find(`[data-digits-name="${choice.digits}"]`).textContent].join(", ")
            : sets.find((set) => set.id === choice.setId)?.name ?? t("mode_set");
        const opponent = choice.opponent === "bot"
            ? t("summary_bot", { level: find(`[data-level-name="${choice.level}"]`).textContent })
            : t("summary_friend");
        return [opponent, questions, t(`time_${choice.time}`)].join(" · ");
    }

    function renderBot() {
        const level = BOT_LEVELS[choice.level];
        const delays = choice.reaction === null ? level : reactionDelays(choice.reaction);
        accuracy.value = String(choice.accuracy ?? level.accuracy);
        reaction.value = String(choice.reaction ?? level.reaction);
        find("[data-accuracy-value]").textContent = `${accuracy.value}%`;
        find("[data-reaction-value]").textContent = t("delay", {
            min: seconds(delays.minDelayMs),
            max: seconds(delays.maxDelayMs),
        });
    }

    function renderSets() {
        root.querySelectorAll("[data-sets-state]").forEach((node) => {
            node.hidden = node.dataset.setsState !== setsState;
        });
        const wanted = search.value.trim().toLocaleLowerCase();
        let shown = 0;
        list.querySelectorAll(".og-set").forEach((row) => {
            row.hidden = !row.querySelector(".og-set__name").textContent.toLocaleLowerCase().includes(wanted);
            shown += row.hidden ? 0 : 1;
        });
        find("[data-sets-none]").hidden = shown > 0;
    }

    function fillSets() {
        const template = find("[data-set-row]");
        list.replaceChildren(
            ...sets.map((set) => {
                const row = template.content.firstElementChild.cloneNode(true);
                const input = row.querySelector("input");
                input.value = String(set.id);
                input.disabled = set.questionCount < 2;
                row.querySelector(".og-set__name").textContent = set.name;
                row.querySelector(".og-set__count").textContent = choosePlural(t(input.disabled ? "set_small" : "set_count", { count: set.questionCount }), set.questionCount, config.currentLocale);
                return row;
            }),
        );
    }

    function render() {
        const bot = choice.opponent === "bot";
        check("og-opponent", choice.opponent);
        check("og-level", choice.level);
        check("og-mode", choice.mode);
        check("og-op", choice.operations);
        check("og-digits", choice.digits);
        check("og-time", choice.time);
        check("og-set", choice.setId);
        check("og-visibility", visibility);
        root.querySelectorAll("[data-bot]").forEach((node) => {
            node.hidden = !bot;
        });
        renderBot();
        find("[data-math]").hidden = choice.mode !== "math";
        find("[data-widened]").hidden = !widensNumbers(choice, widened);
        find("[data-sets]").hidden = choice.mode !== "subject";
        renderSets();
        const visibilityField = find("[data-visibility]");
        if (visibilityField) {
            visibilityField.hidden = bot;
            find("[data-public-hint]").hidden = visibility !== "public";
        }
        find("[data-create-label]").textContent = t(busy ? "creating" : bot ? "start" : "create");
        const note = find("[data-setup-summary]");
        note.textContent = summary();
        if (steps?.current) {
            const unchosen = choice.mode === "subject" && !choice.setId && steps.current !== "opponent";
            steps.refuse(problem(steps.current));
            nextButton.disabled ||= unchosen;
            createButton.disabled ||= unchosen || busy;
        }
    }

    function show(step, message) {
        steps.go(step, { focus: false });
        steps.say(message);
    }

    async function loadSets() {
        setsState = "loading";
        renderSets();
        const connected = await connection.connect();
        const answer = connected.ok ? await connection.request("host:subjects:list", {}) : connected;
        if (!answer.ok) {
            setsState = "failed";
            renderSets();
            return;
        }
        sets = Array.isArray(answer.subjects) ? answer.subjects : [];
        widened = Array.isArray(answer.mathWidened) ? answer.mathWidened : [];
        setsState = sets.length ? "ready" : "empty";
        if (!sets.some((set) => set.id === choice.setId && set.questionCount >= 2)) {
            const lost = choice.setId > 0 && choice.mode === "subject" && steps.current === "time";
            choice.setId = 0;
            if (lost) {
                steps.go("questions", { focus: false });
            }
        }
        fillSets();
        render();
    }

    connection.onStatus((status) => {
        if (status === "online" && setsState === "failed") {
            loadSets();
        }
    });

    async function sendRoom(payload) {
        const connected = await connection.connect();
        return connected.ok ? connection.createRoom(payload) : connected;
    }

    async function alreadyElsewhere(answer, payload) {
        const code = String(answer.params?.code || "");
        if (!code) {
            return answer;
        }
        const open = answer.params.status === "open";
        const key = open ? "switch" : "busy";
        const yes = await dialog.ask({
            title: i18n.t(`screens.dialogs.${key}_title`),
            text: i18n.t(`screens.dialogs.${key}_text`),
            confirm: i18n.t(`screens.dialogs.${key}_yes`),
            cancel: i18n.t("screens.dialogs.stay"),
        });
        if (!yes) {
            return null;
        }
        if (open) {
            return sendRoom({ ...payload, leaveOpenRoom: true });
        }
        location.assign(routing.roomUrl(code));
        return null;
    }

    function settle(answer) {
        const code = String(answer.error_code || "");
        if (["unauthorized", "sign_in_required", "replaced"].includes(code)) {
            location.assign(config.loginUrl);
        } else if (code === "offline" || code === "timeout") {
            steps.say(t("offline"));
        } else if (code.startsWith("name_")) {
            show("opponent", i18n.refusalText(answer));
            nameField.focus();
        } else if (code.startsWith("set_")) {
            show("questions", i18n.refusalText(answer));
        } else {
            steps.say(i18n.refusalText(answer));
        }
    }

    async function create() {
        if (busy) {
            return;
        }
        choice.name = nameField.value;
        const step = STEPS.find((key) => problem(key));
        if (step) {
            show(step, problem(step));
            if (step === "opponent") {
                nameField.focus();
            }
            return;
        }
        if (choice.mode === "subject" && !choice.setId) {
            show("questions", i18n.t("errors.set_required"));
            return;
        }

        busy = true;
        steps.say("");
        createButton.disabled = true;
        render();
        writeChoice(storage, choice, config.chosenName);
        const payload = createPayload(choice, {
            botName: t("bot_name", { level: find(`[data-level-name="${choice.level}"]`).textContent }),
            language: config.currentLocale,
            visibility,
        });
        let answer = await sendRoom(payload);
        if (answer.error_code === "already_in_room") {
            answer = await alreadyElsewhere(answer, payload);
        }
        if (answer?.ok) {
            if (answer.visibilityChanged) {
                routing.stashNotice("listed_full");
            }
            location.assign(routing.roomUrl(answer.code));
            return;
        }
        busy = false;
        createButton.disabled = false;
        render();
        if (answer) {
            settle(answer);
        }
    }

    root.addEventListener("change", (event) => {
        const { name, value, checked, type } = event.target;
        if (type !== "radio" && type !== "checkbox") {
            return;
        }
        if (name === "og-op") {
            choice.operations = OPERATIONS.filter((operation) => (operation === value ? checked : choice.operations.includes(operation)));
        } else if (name === "og-visibility") {
            visibility = value;
        } else if (name === "og-level") {
            Object.assign(choice, { level: value, accuracy: null, reaction: null });
        } else {
            const field = { "og-opponent": "opponent", "og-mode": "mode", "og-digits": "digits", "og-time": "time", "og-set": "setId" }[name];
            choice[field] = field === "opponent" || field === "mode" ? value : Number(value);
        }
        render();
    });
    nameField.addEventListener("input", () => {
        choice.name = nameField.value;
        render();
    });
    search.addEventListener("input", renderSets);
    accuracy.addEventListener("input", () => {
        choice.accuracy = Number(accuracy.value);
        renderBot();
    });
    reaction.addEventListener("input", () => {
        choice.reaction = Number(reaction.value);
        renderBot();
    });
    advancedToggle.addEventListener("click", () => {
        advanced.hidden = !advanced.hidden;
        advancedToggle.setAttribute("aria-expanded", String(!advanced.hidden));
    });
    find("[data-sets-retry]").addEventListener("click", loadSets);
    createButton.addEventListener("click", create);
    window.addEventListener("pageshow", (event) => {
        if (event.persisted) {
            busy = false;
            createButton.disabled = false;
            render();
        }
    });

    nameField.value = choice.name;
    render();
    steps.go(stored ? "time" : "opponent", { focus: false });
    return loadSets();
}
