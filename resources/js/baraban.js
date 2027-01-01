import { renderRich } from "./lib/render-rich.js";
import { goHomeOrBack } from "./lib/home-nav.js";
import { isCsrfMismatch, sendWithCsrfRetry, watchCsrfTokenIdleRefresh } from "./lib/csrf-session.js";
import { bindPressFeedback } from "./lib/press-feedback.js";
import { bindHoldGuard } from "./lib/hold-guard.js";
import { bindFullscreenSwitch, createSettingsCard } from "./lib/settings-card.js";
import "../css/guest-gate.css";
import "./lib/play-record.js";
import * as homeCardRound from "./lib/home-cards-play.js";
import "./game-background/index.js";

const config = window.__BARABAN__ ?? null;

if (!config) {
    throw new Error("Baraban config is missing.");
}

const colors = [
    "#465fff",
    "#fb923c",
    "#10b981",
    "#f43f5e",
    "#14b8a6",
    "#8b5cf6",
    "#2563eb",
    "#eab308",
    "#ec4899",
    "#22c55e",
];

const groupPalettes = [
    {
        accent: "#2563eb",
        accentRgb: "37 99 235",
    },
    {
        accent: "#ef4444",
        accentRgb: "239 68 68",
    },
    {
        accent: "#10b981",
        accentRgb: "16 185 129",
    },
    {
        accent: "#f59e0b",
        accentRgb: "245 158 11",
    },
    {
        accent: "#8b5cf6",
        accentRgb: "139 92 246",
    },
    {
        accent: "#06b6d4",
        accentRgb: "6 182 212",
    },
];

const AUTO_LAUNCH_STORAGE_KEY = "edugames:baraban:autostart";
const ZOOM_STORAGE_KEY = "edugames:baraban:zoom";
const WHEEL_SOURCE_STORAGE_KEY = "edugames:baraban:wheel-source";

const PRESS_CONTROLS = "#spinButton, .baraban-option, #submitQuestionAnswerBtn";

const ANSWER_ARM_MS = 600;

const WHEEL_SOURCES = ["questions", "students"];
const DEFAULT_WHEEL_SOURCE = "questions";

const zoomConfig = {
    minPercent: 60,
    maxPercent: 150,
    // Fullscreen gives the board far more room than a windowed tab, so its
    // ceiling is a separate number: sharing one would make "max zoom" mean the
    // same crop in both states.
    fullscreenMaxPercent: 220,
    stepPercent: 10,
    defaultPercent: 100,
};

const QUESTION_MODE_EFFECTS = [
    {
        type: "spin_again",
        minQuestions: 2,
        immediate: true,
        fallbackLabel: "Spin again",
        fallbackDescription: "Bonus: no question is used. Close this result and spin again.",
    },
    {
        type: "double_points",
        minQuestions: 3,
        scoreEffect: true,
        fallbackLabel: "Double",
        fallbackDescription: "Bonus: a correct answer counts as two correct answers.",
    },
    {
        type: "shield",
        minQuestions: 3,
        scoreEffect: true,
        fallbackLabel: "Shield",
        fallbackDescription: "Bonus: a wrong answer does not add a wrong count.",
    },
    {
        type: "risk_double",
        minQuestions: 4,
        scoreEffect: true,
        fallbackLabel: "Risk",
        fallbackDescription: "Risk: a correct answer counts double, but a wrong answer also counts double.",
    },
    {
        type: "no_points",
        minQuestions: 4,
        scoreEffect: true,
        fallbackLabel: "No points",
        fallbackDescription: "Trap: answer the question, but the counters do not change.",
    },
    {
        type: "keep_question",
        minQuestions: 5,
        scoreEffect: true,
        fallbackLabel: "Question returns",
        fallbackDescription: "Bonus: if the answer is wrong, the question returns to the wheel.",
    },
    {
        type: "lucky_plus",
        minQuestions: 5,
        scoreEffect: true,
        fallbackLabel: "Lucky +1",
        fallbackDescription: "Bonus: a correct answer counts double, while a wrong answer counts normally.",
    },
    {
        type: "quiet_round",
        minQuestions: 6,
        scoreEffect: true,
        fallbackLabel: "Quiet round",
        fallbackDescription: "Neutral: answer normally, but result sounds are muted.",
    },
    {
        type: "teacher_choice",
        minQuestions: 6,
        scoreEffect: true,
        fallbackLabel: "Teacher choice",
        fallbackDescription: "Neutral: the teacher may open a question or close this result and spin again.",
    },
    {
        type: "penalty",
        minQuestions: 6,
        scoreEffect: true,
        fallbackLabel: "Hard penalty",
        fallbackDescription: "Penalty: a wrong answer counts as two wrong answers.",
    },
];

watchCsrfTokenIdleRefresh();

function $(id) {
    return document.getElementById(id);
}

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content ?? "";
}

function normalizeText(value) {
    return String(value ?? "").trim();
}

function clamp(value, min, max) {
    return Math.min(max, Math.max(min, value));
}

/**
 * Mirrors GameContentService::normalizeComparableAnswer() exactly. PHP trims
 * " \t\n\r\0\x0B" and its \s (no /u UCP flag) is ASCII-only, so the character
 * classes here are spelled out rather than using JS's Unicode-aware \s.
 */
function normalizeComparableAnswer(value) {
    const trimmed = String(value ?? "").replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, "");

    return trimmed
        .replace(/[ \t\n\r\f\x0B]+/g, " ")
        .replace(/[`‘’ʻʼ]/g, "'")
        .toLowerCase();
}

/**
 * SHA-256 of `${salt}:${value}`, matching the server's hash('sha256', ...).
 * crypto.subtle needs a secure context, so a plain-JS digest backs it up for
 * http:// dev hosts.
 */
async function hashAnswer(salt, value) {
    const input = `${salt}:${value}`;

    if (window.crypto?.subtle) {
        try {
            const bytes = new TextEncoder().encode(input);
            const digest = await window.crypto.subtle.digest("SHA-256", bytes);

            return Array.from(new Uint8Array(digest))
                .map((byte) => byte.toString(16).padStart(2, "0"))
                .join("");
        } catch (error) {
            // Fall through to the software digest.
        }
    }

    return sha256Fallback(input);
}

const SHA256_K = new Uint32Array([
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
    0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
    0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
    0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
    0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
    0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
]);

function sha256Fallback(text) {
    const bytes = new TextEncoder().encode(text);
    const bitLength = bytes.length * 8;
    const blockCount = Math.ceil((bytes.length + 9) / 64);
    const padded = new Uint8Array(blockCount * 64);
    padded.set(bytes);
    padded[bytes.length] = 0x80;

    const view = new DataView(padded.buffer);
    view.setUint32(padded.length - 4, bitLength >>> 0, false);
    view.setUint32(padded.length - 8, Math.floor(bitLength / 4294967296), false);

    const h = new Uint32Array([
        0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19,
    ]);
    const w = new Uint32Array(64);
    const rotr = (value, bits) => (value >>> bits) | (value << (32 - bits));

    for (let block = 0; block < blockCount; block += 1) {
        const offset = block * 64;

        for (let index = 0; index < 16; index += 1) {
            w[index] = view.getUint32(offset + index * 4, false);
        }

        for (let index = 16; index < 64; index += 1) {
            const s0 = rotr(w[index - 15], 7) ^ rotr(w[index - 15], 18) ^ (w[index - 15] >>> 3);
            const s1 = rotr(w[index - 2], 17) ^ rotr(w[index - 2], 19) ^ (w[index - 2] >>> 10);
            w[index] = (w[index - 16] + s0 + w[index - 7] + s1) >>> 0;
        }

        let [a, b, c, d, e, f, g, hh] = h;

        for (let index = 0; index < 64; index += 1) {
            const s1 = rotr(e, 6) ^ rotr(e, 11) ^ rotr(e, 25);
            const ch = (e & f) ^ (~e & g);
            const temp1 = (hh + s1 + ch + SHA256_K[index] + w[index]) >>> 0;
            const s0 = rotr(a, 2) ^ rotr(a, 13) ^ rotr(a, 22);
            const maj = (a & b) ^ (a & c) ^ (b & c);
            const temp2 = (s0 + maj) >>> 0;

            hh = g;
            g = f;
            f = e;
            e = (d + temp1) >>> 0;
            d = c;
            c = b;
            b = a;
            a = (temp1 + temp2) >>> 0;
        }

        h[0] = (h[0] + a) >>> 0;
        h[1] = (h[1] + b) >>> 0;
        h[2] = (h[2] + c) >>> 0;
        h[3] = (h[3] + d) >>> 0;
        h[4] = (h[4] + e) >>> 0;
        h[5] = (h[5] + f) >>> 0;
        h[6] = (h[6] + g) >>> 0;
        h[7] = (h[7] + hh) >>> 0;
    }

    return Array.from(h)
        .map((value) => value.toString(16).padStart(8, "0"))
        .join("");
}

function readSavedZoomPercent() {
    try {
        const stored = Number.parseInt(String(localStorage.getItem(ZOOM_STORAGE_KEY)), 10);

        if (!Number.isFinite(stored)) {
            return zoomConfig.defaultPercent;
        }

        return clamp(stored, zoomConfig.minPercent, zoomConfig.maxPercent);
    } catch (error) {
        return zoomConfig.defaultPercent;
    }
}

function writeSavedZoomPercent(percent) {
    try {
        localStorage.setItem(ZOOM_STORAGE_KEY, String(percent));
    } catch (error) {
        // Ignore zoom storage errors.
    }
}

function readSavedWheelSource() {
    try {
        const stored = String(localStorage.getItem(WHEEL_SOURCE_STORAGE_KEY) ?? "");

        return WHEEL_SOURCES.includes(stored) ? stored : DEFAULT_WHEEL_SOURCE;
    } catch (error) {
        return DEFAULT_WHEEL_SOURCE;
    }
}

function writeSavedWheelSource(source) {
    try {
        localStorage.setItem(WHEEL_SOURCE_STORAGE_KEY, source);
    } catch (error) {
        // Ignore wheel source storage errors.
    }
}

function interpolate(template, replacements = {}) {
    let result = String(template ?? "");

    Object.entries(replacements).forEach(([key, value]) => {
        result = result.replaceAll(`:${key}`, String(value ?? ""));
    });

    return result;
}

function setButtonLabel(button, label) {
    if (!(button instanceof HTMLElement)) {
        return;
    }

    const textNode = button.querySelector("span:not(.sr-only)");

    if (textNode) {
        textNode.textContent = label;
        return;
    }

    button.textContent = label;
}

function shuffle(items) {
    const cloned = [...items];

    for (let index = cloned.length - 1; index > 0; index -= 1) {
        const swapIndex = Math.floor(Math.random() * (index + 1));
        [cloned[index], cloned[swapIndex]] = [cloned[swapIndex], cloned[index]];
    }

    return cloned;
}

function splitStudentLines(value) {
    const unique = [];
    const seen = new Set();

    String(value ?? "")
        .split(/\r?\n/)
        .map((line) => normalizeText(line))
        .filter(Boolean)
        .forEach((name) => {
            const key = name.toLocaleLowerCase();

            if (seen.has(key)) {
                return;
            }

            seen.add(key);
            unique.push(name);
        });

    return unique;
}

function jsonHeaders() {
    return {
        Accept: "application/json",
        "Content-Type": "application/json",
        "X-CSRF-TOKEN": csrfToken(),
        "X-Requested-With": "XMLHttpRequest",
    };
}

const REQUEST_TIMEOUT_MS = 15000;

function fetchWithTimeout(url, options = {}) {
    const controller = new AbortController();
    const timeoutId = window.setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);

    return fetch(url, {
        ...options,
        signal: options.signal ?? controller.signal,
    }).finally(() => window.clearTimeout(timeoutId));
}

async function request(url, options = {}) {
    const response = await fetchWithTimeout(url, {
        credentials: "same-origin",
        ...options,
        headers: {
            ...jsonHeaders(),
            ...(options.headers ?? {}),
        },
    });

    const payload = await response.json().catch(() => ({}));

    if (!response.ok) {
        const firstError = payload?.errors
            ? Object.values(payload.errors)?.[0]?.[0]
            : null;
        const firstErrorMessage = firstError && typeof firstError === "object"
            ? firstError.message
            : firstError;
        const error = new Error(firstErrorMessage || payload?.message || `HTTP ${response.status}`);
        error.status = response.status;
        error.payload = payload;
        error.validation = payload?.errors ?? null;
        throw error;
    }

    return payload;
}

function delay(ms) {
    return new Promise((resolve) => {
        window.setTimeout(resolve, ms);
    });
}

class Wheel {
    constructor(canvas) {
        if (!(canvas instanceof HTMLCanvasElement)) {
            throw new Error("Wheel canvas is missing.");
        }

        this.canvas = canvas;
        this.ctx = canvas.getContext("2d");
        this.names = [];
        this.rotation = 0;
        this.isSpinning = false;
        this.winnerIndex = -1;
        this.spinAnimation = null;
        this.activeSpinToken = null;

        this.resize = this.resize.bind(this);
        this._lastSize = 0;
        this._lastBacking = 0;
        this._renderScale = 1;
        this._boardScale = 1;

        window.addEventListener("resize", this.resize, { passive: true });

        // Follow the responsive container (tab switch, orientation, reflow), not
        // only window resize. The size guard in resize() prevents feedback loops.
        if (typeof ResizeObserver !== "undefined" && this.canvas.parentElement) {
            this.resizeObserver = new ResizeObserver(() => this.resize());
            this.resizeObserver.observe(this.canvas.parentElement);
        }

        this.resize();
    }

    /**
     * The board scale is supplied by the fit routine rather than measured: the
     * stage transition means a rect read straight after a zoom would report the
     * mid-animation scale and leave the canvas under-rendered.
     */
    setBoardScale(scale) {
        this._boardScale = Number.isFinite(scale) && scale > 0 ? scale : 1;
        this.resize();
    }

    resize() {
        // CSS sizes the canvas to the wheel shell's design size; only the backing
        // store is managed here. The board is rendered through a transform:scale(),
        // so the on-screen size is the layout size times the board scale -- fold
        // that into the pixel ratio to keep the wheel crisp at any zoom level.
        const size = this.canvas.clientWidth;

        // Skip while the wheel is hidden/unlaid-out, so a resize never restarts
        // the spin animation or blurs the canvas needlessly.
        if (size < 8) {
            return;
        }

        const renderScale = (window.devicePixelRatio || 1) * this._boardScale;
        const backing = Math.round(size * renderScale);

        if (size === this._lastSize && backing === this._lastBacking) {
            return;
        }

        this._lastSize = size;
        this._lastBacking = backing;
        this._renderScale = renderScale;

        this.canvas.width = backing;
        this.canvas.height = backing;
        this.ctx?.setTransform(renderScale, 0, 0, renderScale, 0, 0);
        this.draw();
    }

    setNames(names) {
        this.activeSpinToken = null;
        this.spinAnimation?.cancel();
        this.spinAnimation = null;
        this.isSpinning = false;
        this.names = Array.isArray(names) ? names.filter(Boolean) : [];
        this.winnerIndex = -1;
        this.rotation = 0;
        this.canvas.style.transform = "rotate(0deg)";
        this.canvas.style.transition = "none";
        this.draw();
    }

    fitSegmentLabel(text, maxWidth) {
        const value = String(text || "").replace(/\s+/g, " ").trim();

        if (this.ctx.measureText(value).width <= maxWidth) {
            return value;
        }

        for (let length = Math.min(22, value.length - 1); length >= 4; length -= 1) {
            const candidate = `${value.slice(0, length).trim()}...`;

            if (this.ctx.measureText(candidate).width <= maxWidth) {
                return candidate;
            }
        }

        return `${value.slice(0, 3).trim()}...`;
    }

    draw() {
        if (!this.ctx) {
            return;
        }

        const ctx = this.ctx;
        const width = this.canvas.width / this._renderScale;
        const height = this.canvas.height / this._renderScale;
        const centerX = width / 2;
        const centerY = height / 2;
        const radius = Math.min(centerX, centerY) - 12;

        ctx.clearRect(0, 0, width, height);

        if (this.names.length === 0) {
            ctx.beginPath();
            ctx.arc(centerX, centerY, radius, 0, Math.PI * 2);
            ctx.fillStyle = "#f2f4f7";
            ctx.fill();
            ctx.lineWidth = 8;
            ctx.strokeStyle = "#ffffff";
            ctx.stroke();
            return;
        }

        const segmentAngle = (Math.PI * 2) / this.names.length;
        const startOffset = -Math.PI / 2;

        this.names.forEach((name, index) => {
            const start = startOffset + index * segmentAngle;
            const end = start + segmentAngle;

            ctx.beginPath();
            ctx.moveTo(centerX, centerY);
            ctx.arc(centerX, centerY, radius, start, end);
            ctx.closePath();
            ctx.fillStyle = colors[index % colors.length];
            ctx.fill();

            ctx.lineWidth = 3;
            ctx.strokeStyle = "#ffffff";
            ctx.stroke();

            ctx.save();
            ctx.translate(centerX, centerY);
            ctx.rotate(start + segmentAngle / 2);
            ctx.textAlign = "right";
            ctx.textBaseline = "middle";
            ctx.fillStyle = "#ffffff";
            ctx.font = `800 ${Math.max(14, width * 0.032)}px sans-serif`;
            ctx.shadowColor = "transparent";
            ctx.shadowBlur = 0;

            const angle = ((start + segmentAngle / 2) % (Math.PI * 2) + Math.PI * 2) % (Math.PI * 2);
            const flipped = angle > Math.PI / 2 && angle < Math.PI * 1.5;
            const textX = radius - 34;
            const maxTextWidth = Math.max(48, Math.min(radius * 0.54, segmentAngle * radius * 0.72));
            const label = this.fitSegmentLabel(name, maxTextWidth);

            if (flipped) {
                ctx.rotate(Math.PI);
                ctx.textAlign = "left";
                ctx.fillText(label, -textX, 0);
            } else {
                ctx.fillText(label, textX, 0);
            }

            ctx.restore();
        });

        // Hub sized to sit just outside the compact play button at the centre.
        ctx.beginPath();
        ctx.arc(centerX, centerY, width * 0.082, 0, Math.PI * 2);
        ctx.fillStyle = "#ffffff";
        ctx.fill();
        ctx.lineWidth = 6;
        ctx.strokeStyle = "#465fff";
        ctx.stroke();
    }

    spin(onComplete) {
        if (this.isSpinning || this.names.length < 1) {
            return false;
        }

        this.spinAnimation?.cancel();
        this.isSpinning = true;
        const spinToken = Symbol("baraban-spin");
        this.activeSpinToken = spinToken;
        const fullRotations = 7 + Math.floor(Math.random() * 2);
        const randomAngle = Math.random() * 360;
        const totalRotation = this.rotation + fullRotations * 360 + randomAngle;
        const startRotation = this.rotation;
        // Runs just past assets/baraban/spin.mp3 (~3.7s) so the sound is never cut.
        const duration = 4000;
        const easing = "cubic-bezier(0.16, 0.84, 0.2, 1)";

        const finalizeSpin = () => {
            if (this.activeSpinToken !== spinToken) {
                return;
            }

            this.activeSpinToken = null;
            this.isSpinning = false;
            this.rotation = totalRotation;
            this.canvas.style.transform = `rotate(${totalRotation}deg)`;
            this.canvas.style.transition = "none";
            this.spinAnimation?.cancel();
            this.spinAnimation = null;

            const segment = 360 / this.names.length;
            const normalized = (360 - (((this.rotation % 360) + 360) % 360)) % 360;
            this.winnerIndex = Math.floor(normalized / segment) % this.names.length;

            onComplete?.({
                index: this.winnerIndex,
                name: this.names[this.winnerIndex],
            });
        };

        if (typeof this.canvas.animate === "function") {
            this.canvas.style.transition = "none";
            this.canvas.style.transform = `rotate(${startRotation}deg)`;

            const animation = this.canvas.animate(
                [
                    { transform: `rotate(${startRotation}deg)` },
                    { transform: `rotate(${totalRotation}deg)` },
                ],
                {
                    duration,
                    easing,
                    fill: "forwards",
                },
            );

            this.spinAnimation = animation;
            animation.finished
                .then(() => {
                    finalizeSpin();
                })
                .catch(() => {
                    if (this.activeSpinToken === spinToken) {
                        this.activeSpinToken = null;
                        this.spinAnimation = null;
                        this.isSpinning = false;
                    }
                });
        } else {
            this.rotation = totalRotation;
            this.canvas.style.transition = `transform ${duration}ms ${easing}`;
            this.canvas.style.transform = `rotate(${totalRotation}deg)`;

            window.setTimeout(() => {
                finalizeSpin();
            }, duration + 100);
        }

        return true;
    }
}

class BarabanApp {
    constructor(appConfig) {
        this.config = appConfig;
        this.i18n = appConfig.i18n ?? {};
        this.state = {
            rosters: [],
            activeRosterUuid: "",
            activeStudents: [],
            questions: [],
            answerSalt: "",
            questionQueue: [],
            wheelEntries: [],
            consumedQuestionIds: new Set(),
            knownAnswers: new Map(),
            currentQuestion: null,
            currentQuestionSource: null,
            currentWheelEntry: null,
            currentRoundEffect: null,
            currentWinner: "",
            currentWinnerIndex: -1,
            currentWinnerRemoved: false,
            editingRosterUuid: "",
            groups: [],
            correctAnswersCount: 0,
            wrongAnswersCount: 0,
            selectedOptionId: "",
            answerResolved: false,
            answerPending: false,
            answerResult: null,
            answerEffectMessage: "",
            questionLoadState: "loading",
            wheelSource: readSavedWheelSource(),
            zoomPercent: readSavedZoomPercent(),
            zoomMinPercent: zoomConfig.minPercent,
            zoomMaxPercent: zoomConfig.maxPercent,
            languageMenuOpen: false,
            busy: {
                questions: false,
                rosters: false,
                rosterSave: false,
                rosterDelete: false,
                groups: false,
            },
            pendingFullscreenOnSpin: false,
            pendingAutoStartZoom: false,
            autoStartZoomActive: false,
            homeCardRoundStarted: false,
        };

        this.elements = {
            app: $("barabanApp"),
            shell: $("barabanShell"),
            stage: $("barabanStage"),
            board: $("barabanBoard"),
            wheelCanvas: $("wheelCanvas"),
            wheelShell: document.querySelector(".baraban-wheel-shell"),
            wheelEmptyState: $("wheelEmptyState"),
            reshuffleQuestionsBtn: $("reshuffleQuestionsBtn"),
            introSound: $("introSound"),
            spinSound: $("spinSound"),
            correctSound: $("correctSound"),
            incorrectSound: $("incorrectSound"),
            activeRosterName: $("activeRosterName"),
            remainingStudentsCount: $("remainingStudentsCount"),
            questionQueueCount: $("questionQueueCount"),
            rosterSelect: $("rosterSelect"),
            rosterManageBtn: $("rosterManageBtn"),
            spinButton: $("spinButton"),
            answerDock: $("answerDock"),
            groupCountSelect: $("groupCountSelect"),
            divideGroupsBtn: $("divideGroupsBtn"),
            shuffleGroupsBtn: $("shuffleGroupsBtn"),
            groupsPanel: $("groupsPanel"),
            groupsPanelTitle: $("groupsPanelTitle"),
            groupsPanelBody: $("groupsPanelBody"),
            groupsPanelHint: $("groupsPanelHint"),
            groupsResult: $("groupsResult"),
            sourceSwitch: document.querySelector(".baraban-source-switch"),
            sourceOptions: Array.from(document.querySelectorAll("[data-wheel-source]")),
            tabWheelBtn: $("tabWheelBtn"),
            tabGroupsBtn: $("tabGroupsBtn"),
            tabWheelPanel: $("tabWheelPanel"),
            rosterModal: $("rosterModal"),
            closeRosterModalBtn: $("closeRosterModalBtn"),
            rosterLibrary: $("rosterLibrary"),
            rosterLibraryPanel: $("rosterLibraryPanel"),
            newRosterBtn: $("newRosterBtn"),
            rosterForm: $("rosterForm"),
            rosterUuidInput: $("rosterUuidInput"),
            rosterNameInput: $("rosterNameInput"),
            rosterStudentsInput: $("rosterStudentsInput"),
            saveRosterBtn: $("saveRosterBtn"),
            winnerModal: $("winnerModal"),
            closeWinnerModalBtn: $("closeWinnerModalBtn"),
            winnerModalName: $("winnerModalName"),
            winnerModalTitle: $("winnerModalTitle"),
            winnerModalStudentIcon: $("winnerModalStudentIcon"),
            winnerModalQuestionIcon: $("winnerModalQuestionIcon"),
            winnerCardLabel: $("winnerCardLabel"),
            winnerCardStudentIcon: $("winnerCardStudentIcon"),
            winnerCardQuestionIcon: $("winnerCardQuestionIcon"),
            questionModalStudentIcon: $("questionModalStudentIcon"),
            questionModalQuestionIcon: $("questionModalQuestionIcon"),
            winnerModalDescription: $("winnerModalDescription"),
            openQuestionBtn: $("openQuestionBtn"),
            removeWinnerModalBtn: $("removeWinnerModalBtn"),
            questionModal: $("questionModal"),
            closeQuestionModalBtn: $("closeQuestionModalBtn"),
            questionStudentName: $("questionStudentName"),
            questionCard: $("questionCard"),
            questionProgress: $("questionProgress"),
            questionNumberLabel: $("questionNumberLabel"),
            questionNumberText: $("questionNumberText"),
            questionEffectIcon: $("questionEffectIcon"),
            questionPrompt: $("questionPrompt"),
            questionImage: $("questionImage"),
            questionImageUnavailable: $("questionImageUnavailable"),
            questionOptions: $("questionOptions"),
            questionAnswerPanel: $("questionAnswerPanel"),
            questionAnswerInput: $("questionAnswerInput"),
            submitQuestionAnswerBtn: $("submitQuestionAnswerBtn"),
            questionCheckingOverlay: $("questionCheckingOverlay"),
            questionFeedback: $("questionFeedback"),
            questionFeedbackText: document.querySelector("[data-question-feedback-text]"),
            continueQuestionBtn: $("continueQuestionBtn"),
            confirmModal: $("confirmModal"),
            closeConfirmModalBtn: $("closeConfirmModalBtn"),
            confirmTitle: $("confirmTitle"),
            confirmMessage: $("confirmMessage"),
            confirmCancelBtn: $("confirmCancelBtn"),
            confirmSubmitBtn: $("confirmSubmitBtn"),
            toastContainer: $("toastContainer"),
            viewControls: $("viewControls"),
            viewSettingsBtn: $("viewSettingsBtn"),
            viewControlsPanel: $("viewControlsPanel"),
            homeBtn: $("homeBtn"),
            zoomOutBtn: $("zoomOutBtn"),
            zoomInBtn: $("zoomInBtn"),
            zoomLabel: $("zoomLabel"),
            fullscreenBtn: $("fullscreenBtn"),
            languageMenuBtn: $("languageMenuBtn"),
            languageMenu: $("languageMenu"),
            about: $("barabanAbout"),
            correctAnswerCounts: Array.from(document.querySelectorAll("[data-correct-count]")),
            wrongAnswerCounts: Array.from(document.querySelectorAll("[data-wrong-count]")),
            usedQuestionCounts: Array.from(document.querySelectorAll("[data-used-count]")),
            totalQuestionCounts: Array.from(document.querySelectorAll("[data-total-count]")),
        };

        this.modalStack = [];
        this.restoreTargets = new WeakMap();
        this.closeWatchers = new Map();
        this.rosterViewport = null;
        this.pendingConfirmResolver = null;
        this.boardFitFrame = null;
        this.optionsQuestion = null;
        this.answerArmedAt = 0;
        this.wheel = new Wheel(this.elements.wheelCanvas);
        this.soundFx = {
            userActivated: false,
            clips: {
                intro: this.elements.introSound,
                spin: this.elements.spinSound,
                correct: this.elements.correctSound,
                incorrect: this.elements.incorrectSound,
            },
        };
    }

    async init() {
        this.bindAudioUnlock();
        this.bindEvents();
        this.fitBoardToViewport();
        this.renderGroups([]);
        this.renderQuestion();
        this.renderGroupsPanel();
        this.renderViewControls();

        await Promise.all([this.loadQuestions(), this.loadRosters()]);
        this.syncRosterSelection(this.state.activeRosterUuid);
        this.renderAll();
        this.fitBoardToViewport();
        await this.maybeAutoLaunch();
    }

    bindEvents() {
        document.addEventListener("keydown", (event) => {
            const topModal = this.modalStack.at(-1);

            if (event.key === "Tab" && topModal) {
                this.trapModalFocus(event, topModal);
                return;
            }

            if (event.key !== "Escape") {
                return;
            }

            if (topModal) {
                event.preventDefault();
                this.dismissModal(topModal);
                return;
            }

            if (this.state.languageMenuOpen) {
                this.setLanguageMenuOpen(false);
            }

            if (this.elements.about?.open) {
                event.preventDefault();
                this.closeAbout();
                this.elements.about.querySelector("summary")?.focus();
            }
        });

        document.addEventListener("click", (event) => {
            if (!this.elements.about?.contains(event.target)) {
                this.closeAbout();
            }

            if (
                this.state.languageMenuOpen
                && this.elements.languageMenu
                && this.elements.languageMenuBtn
                && !this.elements.languageMenu.contains(event.target)
                && !this.elements.languageMenuBtn.contains(event.target)
            ) {
                this.setLanguageMenuOpen(false);
            }
        });

        const onFullscreenChange = () => {
            this.scheduleBoardFit();
            this.scheduleAutoStartZoom();
        };

        document.addEventListener("fullscreenchange", onFullscreenChange);
        document.addEventListener("webkitfullscreenchange", onFullscreenChange);

        window.addEventListener("resize", () => {
            this.scheduleBoardFit();
        }, { passive: true });

        // The board's intrinsic size also changes with breakpoints and font load,
        // which a window resize alone does not always cover.
        if (typeof ResizeObserver !== "undefined" && this.elements.shell) {
            this.boardResizeObserver = new ResizeObserver(() => {
                this.scheduleBoardFit();
            });
            this.boardResizeObserver.observe(this.elements.shell);
        }

        this.elements.rosterSelect?.addEventListener("change", (event) => {
            this.syncRosterSelection(event.target.value);
        });

        this.elements.rosterManageBtn?.addEventListener("click", () => {
            this.openRosterModal(this.state.activeRosterUuid);
        });

        this.elements.closeRosterModalBtn?.addEventListener("click", () => {
            this.closeModal(this.elements.rosterModal);
        });

        this.elements.newRosterBtn?.addEventListener("click", () => {
            this.fillRosterForm();
            this.elements.rosterNameInput?.focus();
        });

        this.elements.rosterForm?.addEventListener("submit", async (event) => {
            event.preventDefault();
            await this.saveRoster();
        });

        this.elements.spinButton?.addEventListener("click", () => {
            this.handleSpin();
        });

        this.elements.divideGroupsBtn?.addEventListener("click", async () => {
            await this.divideGroups();
        });

        this.elements.shuffleGroupsBtn?.addEventListener("click", async () => {
            await this.divideGroups(true);
        });

        this.elements.sourceOptions?.forEach((option) => {
            option.addEventListener("click", () => {
                this.setWheelSource(option.dataset.wheelSource);
            });
        });

        this.elements.reshuffleQuestionsBtn?.addEventListener("click", () => {
            this.reshuffleQuestions();
        });

        this.elements.tabWheelBtn?.addEventListener("click", () => {
            this.switchTab("wheel");
        });

        this.elements.tabGroupsBtn?.addEventListener("click", () => {
            this.switchTab("groups");
        });

        this.elements.closeWinnerModalBtn?.addEventListener("click", () => {
            this.closeWinnerModal();
        });

        this.elements.openQuestionBtn?.addEventListener("click", () => {
            this.openQuestionForWinner();
        });

        this.elements.removeWinnerModalBtn?.addEventListener("click", async () => {
            await this.confirmRemoveCurrentWinner();
        });

        this.elements.closeQuestionModalBtn?.addEventListener("click", () => {
            this.closeQuestionModal();
        });

        this.elements.submitQuestionAnswerBtn?.addEventListener("click", async () => {
            await this.answerQuestion();
        });

        this.elements.questionAnswerInput?.addEventListener("keydown", async (event) => {
            if (event.key !== "Enter") {
                return;
            }

            event.preventDefault();

            if (event.repeat) {
                return;
            }

            await this.answerQuestion();
        });

        this.elements.questionAnswerInput?.addEventListener("input", () => {
            if (this.state.currentQuestion && this.isOpenQuestion(this.state.currentQuestion)) {
                this.renderQuestion();
            }
        });

        this.elements.continueQuestionBtn?.addEventListener("click", () => {
            this.closeQuestionModal();
        });

        this.elements.closeConfirmModalBtn?.addEventListener("click", () => {
            this.resolveConfirm(false);
        });

        this.elements.confirmCancelBtn?.addEventListener("click", () => {
            this.resolveConfirm(false);
        });

        this.elements.confirmSubmitBtn?.addEventListener("click", () => {
            this.resolveConfirm(true);
        });

        this.elements.homeBtn?.addEventListener("click", () => {
            goHomeOrBack(this.config.homeUrl || this.config.hubUrl);
        });

        this.settingsCard = createSettingsCard({
            cluster: this.elements.viewControls,
            toggle: this.elements.viewSettingsBtn,
            panel: this.elements.viewControlsPanel,
            onOpenChange: (open) => {
                if (open) {
                    this.setLanguageMenuOpen(false);
                    this.closeAbout();
                }
            },
        });
        bindFullscreenSwitch(this.elements.fullscreenBtn);
        bindPressFeedback(this.elements.app, PRESS_CONTROLS);
        bindHoldGuard(this.elements.questionModal);

        this.elements.zoomOutBtn?.addEventListener("click", () => {
            this.changeZoom(-zoomConfig.stepPercent);
        });

        this.elements.zoomInBtn?.addEventListener("click", () => {
            this.changeZoom(zoomConfig.stepPercent);
        });

        this.elements.zoomLabel?.addEventListener("dblclick", () => {
            this.setZoom(zoomConfig.defaultPercent);
        });

        this.elements.languageMenuBtn?.addEventListener("click", (event) => {
            event.preventDefault();
            event.stopPropagation();
            this.setLanguageMenuOpen(!this.state.languageMenuOpen);
        });

        this.elements.languageMenu?.addEventListener("click", (event) => {
            const option = event.target.closest("[data-locale]");

            if (option) {
                void this.changeLanguage(option);
            }
        });

        this.elements.about?.addEventListener("toggle", () => {
            if (!this.elements.about.open) {
                return;
            }

            this.setLanguageMenuOpen(false);
            this.closeSettingsCard();
            this.renderAboutPrompts();
        });

        this.elements.about?.querySelector(".game-settings__close")?.addEventListener("click", () => {
            this.closeAbout();
            this.elements.about.querySelector("summary")?.focus();
        });
    }

    closeAbout() {
        this.elements.about?.removeAttribute("open");
    }

    renderAboutPrompts() {
        if (this.aboutPromptsRendered) {
            return;
        }

        this.aboutPromptsRendered = true;
        this.elements.about.querySelectorAll("li").forEach((item) => {
            renderRich(item, item.textContent, { displayAuto: true });
        });
    }

    async changeLanguage(option) {
        this.setLanguageMenuOpen(false);

        if (option.getAttribute("aria-current") === "true") {
            this.elements.languageMenuBtn?.focus();
            return;
        }

        this.elements.board?.setAttribute("inert", "");
        this.elements.viewControls?.setAttribute("inert", "");
        this.elements.languageMenuBtn?.setAttribute("aria-busy", "true");

        try {
            await sendWithCsrfRetry(async (csrf) => {
                const response = await fetchWithTimeout(this.config.localeUrl, {
                    method: "PATCH",
                    credentials: "same-origin",
                    headers: csrf === "" ? jsonHeaders() : { ...jsonHeaders(), "X-CSRF-TOKEN": csrf },
                    body: JSON.stringify({ locale: option.dataset.locale }),
                });
                const payload = await response.json().catch(() => ({}));

                return { csrfMismatch: !response.ok && isCsrfMismatch(response, payload) };
            });
        } catch (error) {
        } finally {
            window.location.reload();
        }
    }

    isBusy(...keys) {
        return keys.some((key) => Boolean(this.state.busy?.[key]));
    }

    setBusy(key, value) {
        if (!this.state.busy || !(key in this.state.busy)) {
            return;
        }

        this.state.busy[key] = Boolean(value);
        this.renderAll();
    }

    firstFocusable(container) {
        if (!(container instanceof HTMLElement)) {
            return null;
        }

        return container.querySelector(
            'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
        );
    }

    focusableElements(container) {
        if (!(container instanceof HTMLElement)) {
            return [];
        }

        return Array.from(container.querySelectorAll(
            'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
        )).filter((element) => element instanceof HTMLElement && !element.closest('[hidden], [inert]'));
    }

    trapModalFocus(event, modal) {
        const dialog = modal?.querySelector('.baraban-modal__dialog');

        if (!(dialog instanceof HTMLElement)) {
            return;
        }

        const focusable = this.focusableElements(dialog);

        if (focusable.length === 0) {
            event.preventDefault();
            dialog.focus({ preventScroll: true });
            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        const active = document.activeElement;

        if (event.shiftKey && (active === first || !dialog.contains(active))) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && (active === last || !dialog.contains(active))) {
            event.preventDefault();
            first.focus();
        }
    }

    openModal(target, options = {}) {
        const element = typeof target === "string" ? $(target) : target;

        if (!(element instanceof HTMLElement)) {
            return;
        }

        this.closeSettingsCard();
        this.closeAbout();

        const { focusTarget = null, restoreTarget = null } = options;
        const currentTop = this.modalStack.at(-1);
        const dialog = element.querySelector(".baraban-modal__dialog");

        if (currentTop && currentTop !== element) {
            currentTop.querySelector(".baraban-modal__dialog")?.setAttribute("inert", "");
        }

        const fallbackRestoreTarget = document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;

        this.restoreTargets.set(
            element,
            restoreTarget instanceof HTMLElement ? restoreTarget : fallbackRestoreTarget,
        );

        element.hidden = false;
        element.classList.remove("is-hidden");
        dialog?.removeAttribute("inert");

        if (!this.modalStack.includes(element)) {
            this.modalStack.push(element);
        }

        this.elements.board?.setAttribute("inert", "");
        this.elements.viewControls?.setAttribute("inert", "");
        document.body.classList.add("baraban-modal-open");
        this.watchModalClose(element);

        if (element === this.elements.rosterModal) {
            this.trackRosterViewport();
        }

        const focusElement = focusTarget instanceof HTMLElement
            ? focusTarget
            : this.firstFocusable(dialog || element) || dialog;

        if (focusElement instanceof HTMLElement) {
            window.requestAnimationFrame(() => {
                focusElement.focus({ preventScroll: true });
            });
        }
    }

    closeModal(target, { restoreFocus = true } = {}) {
        const element = typeof target === "string" ? $(target) : target;

        if (!(element instanceof HTMLElement) || element.hidden) {
            return;
        }

        element.hidden = true;
        element.classList.add("is-hidden");
        this.unwatchModalClose(element);

        if (element === this.elements.rosterModal) {
            this.untrackRosterViewport();
        }

        this.modalStack = this.modalStack.filter((modal) => modal !== element);

        const nextTop = this.modalStack.at(-1);

        if (nextTop) {
            nextTop.querySelector(".baraban-modal__dialog")?.removeAttribute("inert");
        } else {
            this.elements.board?.removeAttribute("inert");
            this.elements.viewControls?.removeAttribute("inert");
            document.body.classList.remove("baraban-modal-open");
        }

        if (!restoreFocus) {
            return;
        }

        const restoreTarget = this.restoreTargets.get(element);
        const targetIsVisible = restoreTarget instanceof HTMLElement
            && document.contains(restoreTarget)
            && !restoreTarget.closest("[hidden]");

        const nextFocusTarget = targetIsVisible
            ? restoreTarget
            : this.firstFocusable(nextTop);

        if (nextFocusTarget instanceof HTMLElement) {
            window.requestAnimationFrame(() => {
                nextFocusTarget.focus({ preventScroll: true });
            });
        }
    }

    trackRosterViewport() {
        const viewport = window.visualViewport;

        if (!viewport || this.rosterViewport) {
            return;
        }

        const tracker = { frame: 0, height: 0 };

        const apply = () => {
            tracker.frame = 0;

            const style = this.elements.app?.style;
            const layoutHeight = document.documentElement.clientHeight;

            if (!style) {
                return;
            }

            if (viewport.scale > 1.01 || viewport.height >= layoutHeight - 1) {
                style.removeProperty("--baraban-vvh");
                style.removeProperty("--baraban-vv-top");
                tracker.height = 0;

                return;
            }

            style.setProperty("--baraban-vvh", `${Math.round(viewport.height)}px`);
            style.setProperty("--baraban-vv-top", `${Math.round(viewport.offsetTop)}px`);

            if (tracker.height === viewport.height) {
                return;
            }

            tracker.height = viewport.height;

            const active = document.activeElement;

            if (active instanceof HTMLElement && active.matches("input, textarea, select") && this.elements.rosterModal?.contains(active)) {
                active.scrollIntoView({ block: "nearest" });
            }
        };

        tracker.sync = () => {
            if (!tracker.frame) {
                tracker.frame = window.requestAnimationFrame(apply);
            }
        };

        viewport.addEventListener("resize", tracker.sync);
        viewport.addEventListener("scroll", tracker.sync);
        this.rosterViewport = tracker;
        tracker.sync();
    }

    untrackRosterViewport() {
        const tracker = this.rosterViewport;

        if (!tracker) {
            return;
        }

        window.visualViewport?.removeEventListener("resize", tracker.sync);
        window.visualViewport?.removeEventListener("scroll", tracker.sync);
        window.cancelAnimationFrame(tracker.frame);
        this.rosterViewport = null;
        this.elements.app?.style.removeProperty("--baraban-vvh");
        this.elements.app?.style.removeProperty("--baraban-vv-top");
    }

    dismissModal(modal) {
        if (modal === this.elements.confirmModal) {
            this.resolveConfirm(false);
        } else if (modal === this.elements.questionModal) {
            this.closeQuestionModal();
        } else if (modal === this.elements.winnerModal) {
            this.closeWinnerModal();
        } else {
            this.closeModal(modal);
        }
    }

    watchModalClose(modal) {
        if (typeof window.CloseWatcher !== "function" || this.closeWatchers.has(modal)) {
            return;
        }

        const watcher = new window.CloseWatcher();

        watcher.addEventListener("close", () => {
            if (this.closeWatchers.get(modal) !== watcher) {
                return;
            }

            this.closeWatchers.delete(modal);
            this.dismissModal(modal);

            if (!modal.hidden) {
                this.watchModalClose(modal);
            }
        });

        this.closeWatchers.set(modal, watcher);
    }

    unwatchModalClose(modal) {
        const watcher = this.closeWatchers.get(modal);

        if (!watcher) {
            return;
        }

        this.closeWatchers.delete(modal);
        watcher.destroy();
    }

    setLanguageMenuOpen(isOpen) {
        this.state.languageMenuOpen = Boolean(isOpen);

        if (this.state.languageMenuOpen) {
            this.closeSettingsCard();
            this.closeAbout();
        }

        this.renderViewControls();
    }

    closeSettingsCard() {
        if (this.settingsCard?.isOpen) {
            this.settingsCard.setOpen(false);
        }
    }

    changeZoom(deltaPercent) {
        this.setZoom(this.state.zoomPercent + deltaPercent);
    }

    setZoom(percent) {
        const wasAutoStartZoom = this.state.autoStartZoomActive;
        this.cancelAutoStartZoom();

        const next = clamp(
            Number.parseInt(String(percent), 10) || zoomConfig.defaultPercent,
            this.state.zoomMinPercent,
            this.state.zoomMaxPercent,
        );

        if (next === this.state.zoomPercent) {
            // The autostart zoom is deliberately not stored, so an explicit
            // gesture that lands on the same value still has to claim it.
            if (wasAutoStartZoom) {
                writeSavedZoomPercent(next);
            }

            this.updateZoomControls();
            return;
        }

        this.state.zoomPercent = next;
        // The fullscreen ceiling is higher than the windowed one, so a value only
        // reachable in fullscreen must not become the stored windowed preference.
        writeSavedZoomPercent(Math.min(next, zoomConfig.maxPercent));
        this.fitBoardToViewport();
    }

    /**
     * Scales the whole board (logo, tabs, tally, wheel and groups view) to the
     * space the shell offers, then applies the user's zoom on top of that fit.
     * The dynamic max keeps zoom-in from ever overflowing the shell.
     */
    fitBoardToViewport() {
        const stage = this.elements.stage;
        const board = this.elements.board;
        const shell = this.elements.shell;

        if (!stage || !board || !shell) {
            return;
        }

        // Phones run the fluid flow layout (--baraban-flow in baraban.css): the
        // board grows with its content and the shell scrolls, so scaling it would
        // reintroduce exactly the clipping that layout removes.
        if (window.getComputedStyle(board).getPropertyValue("--baraban-flow").trim() === "1") {
            stage.style.setProperty("--game-scale", "1");
            stage.style.marginBottom = "0px";
            this.wheel?.setBoardScale(1);

            return;
        }

        // offsetWidth/offsetHeight and clientWidth/clientHeight report untransformed
        // layout boxes, so the intrinsic size can be read without first resetting
        // --game-scale -- which would restart the stage transition on every fit.
        const shellStyle = window.getComputedStyle(shell);
        const padX = Number.parseFloat(shellStyle.paddingLeft || "0")
            + Number.parseFloat(shellStyle.paddingRight || "0");
        const padY = Number.parseFloat(shellStyle.paddingTop || "0")
            + Number.parseFloat(shellStyle.paddingBottom || "0");

        const availW = Math.max(0, shell.clientWidth - padX);
        const availH = Math.max(0, shell.clientHeight - padY);
        const baseW = board.offsetWidth || 1;
        const baseH = board.offsetHeight || 1;

        const maxFitScale = Math.min(availW / baseW, availH / baseH);
        const fitScale = Math.min(maxFitScale, 1);

        const boardMaxPercent = Math.floor((maxFitScale / Math.max(fitScale, 0.0001)) * 100 + 0.0001);
        const ceilingPercent = this.fullscreenElement()
            ? zoomConfig.fullscreenMaxPercent
            : zoomConfig.maxPercent;

        this.state.zoomMaxPercent = clamp(
            Math.min(ceilingPercent, boardMaxPercent),
            zoomConfig.minPercent,
            ceilingPercent,
        );

        const clampedZoom = clamp(this.state.zoomPercent, this.state.zoomMinPercent, this.state.zoomMaxPercent);

        // This runs on every resize frame: persist only when the value really moved.
        // While the autostart zoom is in effect the shown value is a session
        // override, so clamping it (on leaving fullscreen) must not overwrite the
        // teacher's stored preference.
        if (clampedZoom !== this.state.zoomPercent) {
            this.state.zoomPercent = clampedZoom;

            if (!this.state.autoStartZoomActive) {
                writeSavedZoomPercent(clampedZoom);
            }
        }

        const finalScale = fitScale * (this.state.zoomPercent / 100);
        stage.style.setProperty("--game-scale", finalScale.toFixed(4));

        // A scaled element keeps its unscaled layout box, which would leave the
        // shell centring the design height instead of what is actually drawn.
        // Trimming the difference makes the board's visual box the layout box.
        stage.style.marginBottom = `${Math.round(baseH * (finalScale - 1))}px`;

        this.updateZoomControls();

        // The transform does not change layout, so the wheel's ResizeObserver will
        // not fire: re-render the canvas backing store against the new scale.
        this.wheel?.setBoardScale(finalScale);
    }

    scheduleBoardFit() {
        if (this.boardFitFrame) {
            return;
        }

        this.boardFitFrame = window.requestAnimationFrame(() => {
            this.boardFitFrame = null;
            this.fitBoardToViewport();
        });
    }

    updateZoomControls() {
        if (this.elements.zoomLabel) {
            this.elements.zoomLabel.textContent = `${this.state.zoomPercent}%`;
        }

        if (this.elements.zoomOutBtn) {
            this.elements.zoomOutBtn.disabled = this.state.zoomPercent <= this.state.zoomMinPercent;
        }

        if (this.elements.zoomInBtn) {
            this.elements.zoomInBtn.disabled = this.state.zoomPercent >= this.state.zoomMaxPercent;
        }
    }

    fullscreenElement() {
        return document.fullscreenElement || document.webkitFullscreenElement || null;
    }

    async enterFullscreen() {
        try {
            const root = document.documentElement;

            if (!this.fullscreenElement()) {
                if (typeof root.requestFullscreen === "function") {
                    await root.requestFullscreen();
                } else if (typeof root.webkitRequestFullscreen === "function") {
                    await root.webkitRequestFullscreen();
                } else {
                    throw new Error("Fullscreen is not supported.");
                }
            }

            return true;
        } catch (error) {
            return false;
        }
    }

    bindAudioUnlock() {
        ["pointerdown", "touchstart", "keydown"].forEach((eventName) => {
            window.addEventListener(eventName, () => {
                this.markAudioUserActivated();
            }, { once: true, passive: eventName !== "keydown" });
        });
    }

    markAudioUserActivated() {
        if (!this.soundFx) {
            return;
        }

        this.soundFx.userActivated = true;
    }

    getSoundClip(kind) {
        const clip = this.soundFx?.clips?.[kind];
        return clip instanceof HTMLAudioElement ? clip : null;
    }

    playSoundEffect(kind, { loop = false, requireActivation = false, overlap = false } = {}) {
        const baseClip = this.getSoundClip(kind);

        if (!baseClip) {
            return Promise.resolve(false);
        }

        if (requireActivation && !this.soundFx?.userActivated) {
            return Promise.resolve(false);
        }

        const clip = overlap ? baseClip.cloneNode() : baseClip;

        try {
            clip.volume = baseClip.volume;
            if (!overlap) {
                clip.pause();
                clip.currentTime = 0;
            }
            clip.loop = loop;
        } catch (error) {
            // Ignore audio reset errors.
        }

        const playback = clip.play();

        if (playback && typeof playback.then === "function") {
            return playback.then(() => true).catch(() => false);
        }

        return Promise.resolve(true);
    }

    stopSoundEffect(kind, { reset = true } = {}) {
        const clip = this.getSoundClip(kind);

        if (!clip) {
            return;
        }

        try {
            clip.pause();
            if (reset) {
                clip.currentTime = 0;
            }
            clip.loop = false;
        } catch (error) {
            // Ignore audio stop errors.
        }
    }

    /**
     * Entering fullscreen grows the shell, which is what raises the dynamic
     * zoom ceiling in fitBoardToViewport(). Maxing the zoom before that reflow
     * lands would clamp to the windowed ceiling, so the fit is re-read after two
     * frames, with a timeout backstop and the fullscreenchange hook behind it.
     */
    scheduleAutoStartZoom() {
        if (!this.state.pendingAutoStartZoom) {
            return;
        }

        window.requestAnimationFrame(() => {
            window.requestAnimationFrame(() => this.applyPendingAutoStartZoom());
        });

        window.setTimeout(() => this.applyPendingAutoStartZoom(), 220);
    }

    applyPendingAutoStartZoom() {
        if (!this.state.pendingAutoStartZoom) {
            return;
        }

        this.state.pendingAutoStartZoom = false;
        this.state.autoStartZoomActive = true;

        this.fitBoardToViewport();
        this.state.zoomPercent = this.state.zoomMaxPercent;
        this.fitBoardToViewport();
    }

    cancelAutoStartZoom() {
        this.state.pendingAutoStartZoom = false;
        this.state.autoStartZoomActive = false;
    }

    consumeAutoLaunchIntent() {
        try {
            const value = sessionStorage.getItem(AUTO_LAUNCH_STORAGE_KEY);
            sessionStorage.removeItem(AUTO_LAUNCH_STORAGE_KEY);
            return value === "1";
        } catch (error) {
            return false;
        }
    }

    async maybeAutoLaunch() {
        if (!this.consumeAutoLaunchIntent()) {
            return;
        }

        this.state.pendingAutoStartZoom = true;

        const fullscreenStarted = await this.enterFullscreen();

        // Fullscreen is granted only during a user gesture, and the hub click does
        // not survive the navigation, so a refused request is handed to the first
        // spin instead. The board meanwhile fills the viewport at maximum zoom.
        this.state.pendingFullscreenOnSpin = !fullscreenStarted;
        this.scheduleAutoStartZoom();

        await this.playSoundEffect("intro");
    }

    enterFullscreenOnGesture() {
        if (!this.state.pendingFullscreenOnSpin) {
            return;
        }

        this.state.pendingFullscreenOnSpin = false;

        if (this.fullscreenElement()) {
            return;
        }

        this.enterFullscreen();
        this.state.pendingAutoStartZoom = true;
        this.scheduleAutoStartZoom();
    }

    renderViewControls() {
        this.updateZoomControls();

        if (this.elements.languageMenuBtn) {
            this.elements.languageMenuBtn.setAttribute("aria-expanded", this.state.languageMenuOpen ? "true" : "false");
        }

        if (this.elements.languageMenu) {
            this.elements.languageMenu.classList.toggle("is-hidden", !this.state.languageMenuOpen);
            this.elements.languageMenu.classList.toggle("is-open", this.state.languageMenuOpen);
            this.elements.languageMenu.setAttribute("aria-hidden", this.state.languageMenuOpen ? "false" : "true");
        }
    }

    normalizeQuestion(question, index = 0) {
        if (!question || typeof question !== "object") {
            return null;
        }

        const type = normalizeText(question.type || question.format || "single_choice") || "single_choice";
        const prompt = normalizeText(question.prompt || question.question);
        const promptImageUrl = normalizeText(question.imageUrl || question.questionImage);

        if (!prompt && !promptImageUrl) {
            return null;
        }

        const normalized = {
            id: normalizeText(question.id) || `question-${index + 1}`,
            type,
            prompt,
            imageUrl: promptImageUrl,
            imageUnavailable: Boolean(question.imageUnavailable),
            answerHashes: Array.isArray(question.answer_hashes)
                ? question.answer_hashes.map((hash) => normalizeText(hash)).filter(Boolean)
                : [],
            gradeToken: normalizeText(question.grade_token),
            revision: normalizeText(question.revision),
        };

        if (normalized.answerHashes.length === 0 && normalized.gradeToken === "") {
            return null;
        }

        if (type !== "open") {
            const options = Array.isArray(question.options)
                ? question.options
                    .map((option, index) => {
                        if (option && typeof option === "object") {
                            return {
                                id: normalizeText(option.id) || `option-${index + 1}`,
                                text: normalizeText(option.text),
                                imageUrl: normalizeText(option.imageUrl || option.optionImage),
                                media: normalizeText(option.media),
                            };
                        }

                        return {
                            id: `option-${index + 1}`,
                            text: normalizeText(option),
                            imageUrl: "",
                        };
                    })
                    .filter((option) => option.text || option.imageUrl)
                : [];

            if (options.length < 2) {
                return null;
            }

            normalized.options = options;
        }

        return normalized;
    }

    questionType(question) {
        return normalizeText(question?.type || question?.format || "single_choice") || "single_choice";
    }

    isOpenQuestion(question) {
        return this.questionType(question) === "open";
    }

    prepareQuestionForPlay(question) {
        if (!question || typeof question !== "object") {
            return null;
        }

        const prepared = {
            ...question,
            imageUrl: normalizeText(question.imageUrl),
        };

        if (this.isOpenQuestion(question)) {
            return prepared;
        }

        const options = Array.isArray(question.options)
            ? shuffle(question.options.map((option) => ({
                ...option,
                id: normalizeText(option.id),
                text: normalizeText(option.text),
                imageUrl: normalizeText(option.imageUrl),
            })))
            : [];

        prepared.options = options.map((option, index) => ({
            ...option,
            key: String.fromCharCode(65 + index),
        }));

        return prepared;
    }

    async fetchQuestions() {
        const response = await fetchWithTimeout(this.config.questionsUrl, {
            credentials: "same-origin",
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
        });

        const payload = await response.json().catch(() => null);
        const questions = Array.isArray(payload?.questions)
            ? payload.questions
            : Array.isArray(payload)
                ? payload
                : [];

        if (!response.ok || !Array.isArray(questions)) {
            throw new Error(this.i18n.question_error);
        }

        const answerSalt = normalizeText(payload?.answer_salt);

        if (questions.length > 0 && answerSalt === "") {
            throw new Error(this.i18n.question_error);
        }

        return {
            questions: questions
                .map((question, index) => this.normalizeQuestion(question, index))
                .filter(Boolean)
                .map((question, index) => ({ ...question, number: index + 1 })),
            answerSalt,
        };
    }

    async loadQuestions() {
        this.state.questionLoadState = "loading";
        this.setBusy("questions", true);

        try {
            const { questions, answerSalt } = await this.fetchQuestions();

            this.state.answerSalt = answerSalt;
            this.state.questions = questions;
            this.state.consumedQuestionIds = new Set();
            this.state.knownAnswers = new Map();
            this.state.questionLoadState = "ready";
            this.resetQuestions();
        } catch (error) {
            this.state.questions = [];
            this.state.answerSalt = "";
            this.state.questionQueue = [];
            this.state.wheelEntries = [];
            this.state.consumedQuestionIds = new Set();
            this.state.knownAnswers = new Map();
            this.state.questionLoadState = "error";
            this.wheel.setNames([]);
            this.clearQuestionState();
        } finally {
            this.setBusy("questions", false);
        }
    }

    async renewAnswerKeys() {
        const { questions: fresh } = await this.fetchQuestions();
        const sameLength = fresh.length === this.state.questions.length;
        const taken = new Set();
        const unchanged = new Map();

        this.state.questions.forEach((question) => {
            const next = question.revision
                ? fresh.find((candidate) => !taken.has(candidate) && candidate.revision === question.revision)
                : undefined;

            if (next) {
                taken.add(next);
                unchanged.set(question, next);
            }
        });

        this.state.questions.forEach((question, index) => {
            if (this.isOpenQuestion(question)) {
                return;
            }

            const next = unchanged.get(question) ?? (sameLength
                ? [fresh[index]].find((candidate) => !taken.has(candidate))
                : fresh.find((candidate) => question.prompt && !taken.has(candidate) && candidate.type === question.type && candidate.prompt === question.prompt));

            if (!next?.gradeToken) {
                return;
            }

            taken.add(next);
            this.renewQuestion(question, next);
        });
    }

    renewQuestion(question, next) {
        const options = question.options ?? [];
        const unused = [...(next.options ?? [])];
        const optionIds = new Map();
        const imageUrls = new Map();
        const fits = Boolean(question.revision)
            && question.revision === next.revision
            && question.type === next.type
            && question.prompt === next.prompt
            && options.length === unused.length
            && options.every((option) => {
                const match = unused.findIndex((candidate) => candidate.text === option.text
                    && candidate.media === option.media
                    && (!option.imageUrl || Boolean(option.media)));

                if (match === -1) {
                    return false;
                }

                const [renewed] = unused.splice(match, 1);

                optionIds.set(option.id, renewed.id);
                imageUrls.set(option.id, renewed.imageUrl);

                return true;
            });
        const current = this.state.currentQuestion;
        const isCurrent = current?.id === question.id;

        this.state.knownAnswers.delete(question.id);

        if (!fits) {
            Object.assign(question, next, { id: question.id, number: question.number });

            if (isCurrent) {
                this.elements.questionImage?.removeAttribute("src");
                this.state.currentQuestion = this.prepareQuestionForPlay(question);
            }

            return;
        }

        (isCurrent ? [question, current] : [question]).forEach((target) => {
            target.gradeToken = next.gradeToken;
            target.imageUrl = next.imageUrl;
            target.options?.forEach((option) => {
                option.imageUrl = imageUrls.get(option.id);
                option.id = optionIds.get(option.id);
            });
        });

        if (isCurrent) {
            this.state.selectedOptionId = optionIds.get(this.state.selectedOptionId) ?? this.state.selectedOptionId;
        }
    }

    resetQuestions() {
        this.state.questionQueue = this.state.questions.length > 0
            ? shuffle(this.state.questions.filter((question) => !this.state.consumedQuestionIds.has(question.id)))
            : [];
        this.clearQuestionState();
        this.refreshWheelEntries();
        this.renderAll();
    }

    isQuestionPoolExhausted() {
        return this.isQuestionWheelMode()
            && this.state.questionLoadState === "ready"
            && this.state.questions.length > 0
            && this.availableQuestions().length === 0;
    }

    /**
     * Choice answers are graded by one-use server tokens, so putting the answered
     * questions back on the wheel means asking for a fresh bundle: replaying a
     * spent token grades every second answer as wrong. The answer tally belongs
     * to the class, not to the pool, so it survives.
     */
    async reshuffleQuestions() {
        if (this.wheel.isSpinning || this.isBusy("questions") || !this.isQuestionPoolExhausted()) {
            return;
        }

        this.clearRoundState();
        await this.loadQuestions();
    }

    async loadRosters(preferredUuid = "") {
        if (!this.config.rostersIndexUrl) {
            this.state.rosters = [];
            this.renderRosterLibrary();
            return;
        }

        this.setBusy("rosters", true);

        try {
            const payload = await request(this.config.rostersIndexUrl, {
                method: "GET",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                },
            });

            this.state.rosters = Array.isArray(payload?.data) ? payload.data : [];
            this.renderRosterLibrary();

            const nextUuid = preferredUuid
                || this.state.activeRosterUuid
                || this.state.rosters[0]?.uuid
                || "";

            this.syncRosterSelection(nextUuid);
        } catch (error) {
            this.state.rosters = [];
            this.syncRosterSelection("");
            this.renderRosterLibrary();
            this.toast(error.message || this.i18n.roster_load_failed, "danger");
        } finally {
            this.setBusy("rosters", false);
        }
    }

    syncRosterSelection(uuid) {
        const normalizedUuid = normalizeText(uuid);
        const roster = this.state.rosters.find((item) => item.uuid === normalizedUuid) ?? null;

        this.state.activeRosterUuid = roster?.uuid ?? "";

        if (this.elements.rosterSelect) {
            this.elements.rosterSelect.innerHTML = "";

            const placeholder = document.createElement("option");
            placeholder.value = "";
            placeholder.textContent = this.i18n.select_roster;
            placeholder.selected = !this.state.activeRosterUuid;
            this.elements.rosterSelect.appendChild(placeholder);

            this.state.rosters.forEach((item) => {
                const option = document.createElement("option");
                option.value = item.uuid;
                option.textContent = `${item.name} (${item.student_count})`;
                option.selected = item.uuid === this.state.activeRosterUuid;
                this.elements.rosterSelect.appendChild(option);
            });
        }

        this.resetActiveRoster();
        this.renderRosterLibrary();
    }

    currentRoster() {
        return this.state.rosters.find((item) => item.uuid === this.state.activeRosterUuid) ?? null;
    }

    resetAnswerCounts() {
        this.state.correctAnswersCount = 0;
        this.state.wrongAnswersCount = 0;
    }

    setHeadingMode(studentIcon, questionIcon, isQuestionMode) {
        studentIcon?.toggleAttribute("hidden", isQuestionMode);
        questionIcon?.toggleAttribute("hidden", !isQuestionMode);
    }

    isQuestionWheelMode() {
        return this.state.wheelSource !== "students" || this.state.activeStudents.length === 0;
    }

    canUseStudentSource() {
        return this.state.activeStudents.length > 0;
    }

    setWheelSource(source) {
        const next = WHEEL_SOURCES.includes(source) ? source : DEFAULT_WHEEL_SOURCE;

        if (next === "students" && !this.canUseStudentSource()) {
            this.renderSourceSwitch();
            return;
        }

        if (next === this.state.wheelSource) {
            this.renderSourceSwitch();
            return;
        }

        this.state.wheelSource = next;
        writeSavedWheelSource(next);

        // Switching the wheel's content is a fresh round: nothing consumed, no
        // pending winner and no open result dialog may survive it.
        this.state.consumedQuestionIds = new Set();
        this.resetAnswerCounts();
        this.clearRoundState();
        this.closeModal(this.elements.winnerModal, { restoreFocus: false });
        this.closeModal(this.elements.questionModal, { restoreFocus: false });
        this.resetQuestions();
    }

    renderSourceSwitch() {
        const canUseStudents = this.canUseStudentSource();
        const locked = this.i18n.wheel_source_students_locked || "";

        (this.elements.sourceOptions || []).forEach((option) => {
            const source = option.dataset.wheelSource;
            const isActive = source === this.state.wheelSource;
            const isDisabled = source === "students" && !canUseStudents;

            option.classList.toggle("is-active", isActive && !isDisabled);
            option.setAttribute("aria-selected", isActive && !isDisabled ? "true" : "false");
            option.disabled = isDisabled;

            if (isDisabled) {
                option.setAttribute("title", locked);
            } else {
                option.removeAttribute("title");
            }
        });
    }

    availableQuestions() {
        return this.state.questions.filter((question) => !this.state.consumedQuestionIds.has(question.id));
    }

    questionNumberLabel(number) {
        return interpolate(this.i18n.question_number || "Question :number", { number });
    }

    effectDefinition(type) {
        return QUESTION_MODE_EFFECTS.find((effect) => effect.type === type) ?? null;
    }

    effectLabel(effect) {
        return this.i18n[`effect_${effect.type}`] || effect.fallbackLabel || effect.type;
    }

    effectDescription(effect) {
        return this.i18n[`effect_${effect.type}_description`] || effect.fallbackDescription || this.i18n.winner_description || "";
    }

    eligibleQuestionModeEffects(questionCount) {
        if (questionCount < 2) {
            return [];
        }

        const eligible = QUESTION_MODE_EFFECTS.filter((effect) => questionCount >= effect.minQuestions);
        const maxEffects = questionCount === 2
            ? 1
            : questionCount <= 5
                ? 2
                : Math.min(4, Math.max(2, Math.floor(questionCount * 0.45)));
        const rotation = this.state.consumedQuestionIds.size % eligible.length;

        return eligible
            .slice(rotation)
            .concat(eligible.slice(0, rotation))
            .slice(0, maxEffects);
    }

    buildQuestionWheelEntries() {
        if (this.state.questionLoadState !== "ready") {
            return [];
        }

        const questions = this.availableQuestions();
        const entries = questions.map((question) => ({
            type: "question",
            label: this.questionNumberLabel(question.number),
            questionId: question.id,
            question,
        }));

        this.eligibleQuestionModeEffects(questions.length).forEach((effect) => {
            entries.push({
                type: effect.type,
                label: this.effectLabel(effect),
            });
        });

        return entries;
    }

    refreshWheelEntries() {
        this.state.wheelEntries = this.isQuestionWheelMode()
            ? this.buildQuestionWheelEntries()
            : this.state.activeStudents.map((name, index) => ({
                type: "student",
                label: name,
                studentIndex: index,
            }));

        this.wheel.setNames(this.state.wheelEntries.map((entry) => entry.label));
    }

    randomAvailableQuestion() {
        const questions = this.availableQuestions();

        if (questions.length === 0) {
            return null;
        }

        return questions[Math.floor(Math.random() * questions.length)] ?? null;
    }

    clearGroups() {
        this.state.groups = [];
        this.renderGroups([]);
    }

    resetActiveRoster() {
        const roster = this.currentRoster();

        this.state.activeStudents = roster
            ? roster.students.map((student) => student.name).filter(Boolean)
            : [];

        // A roster that lost its students (deleted, emptied, or never selected)
        // must not leave the wheel pointing at an unusable source.
        if (this.state.wheelSource === "students" && !this.canUseStudentSource()) {
            this.state.wheelSource = DEFAULT_WHEEL_SOURCE;
            writeSavedWheelSource(DEFAULT_WHEEL_SOURCE);
        }

        this.resetAnswerCounts();
        this.clearGroups();
        this.clearRoundState();
        this.refreshWheelEntries();
        this.closeModal(this.elements.winnerModal, { restoreFocus: false });
        this.closeModal(this.elements.questionModal, { restoreFocus: false });
        this.renderAll();
    }

    clearQuestionState() {
        this.state.currentQuestion = null;
        this.state.currentQuestionSource = null;
        this.state.selectedOptionId = "";
        this.state.answerResolved = false;
        this.state.answerResult = null;
        this.state.answerEffectMessage = "";
        if (this.elements.questionAnswerInput) {
            this.elements.questionAnswerInput.value = "";
        }
        this.renderQuestion();
    }

    clearRoundState() {
        this.state.currentWinner = "";
        this.state.currentWinnerIndex = -1;
        this.state.currentWinnerRemoved = false;
        this.state.currentWheelEntry = null;
        this.state.currentRoundEffect = null;
        this.clearQuestionState();
    }

    fillRosterForm(roster = null) {
        this.state.editingRosterUuid = roster?.uuid ?? "";

        if (this.elements.rosterUuidInput) {
            this.elements.rosterUuidInput.value = roster?.uuid ?? "";
        }

        if (this.elements.rosterNameInput) {
            this.elements.rosterNameInput.value = roster?.name ?? "";
        }

        if (this.elements.rosterStudentsInput) {
            this.elements.rosterStudentsInput.value = roster?.students?.map((student) => student.name).join("\n") ?? "";
        }

        this.renderRosterLibrary();
        this.renderAll();
    }

    isCoarsePointer() {
        return window.matchMedia?.("(pointer: coarse)").matches ?? false;
    }

    openRosterModal(uuid = "") {
        const roster = this.state.rosters.find((item) => item.uuid === uuid) ?? null;
        this.fillRosterForm(roster);
        this.openModal(this.elements.rosterModal, {
            focusTarget: this.isCoarsePointer()
                ? this.elements.rosterModal?.querySelector(".baraban-modal__dialog")
                : this.elements.rosterNameInput,
            restoreTarget: this.elements.rosterManageBtn,
        });
    }

    renderRosterLibrary() {
        if (!this.elements.rosterLibrary) {
            return;
        }

        this.elements.rosterLibrary.innerHTML = "";
        this.elements.rosterLibraryPanel?.classList.toggle("is-empty", this.state.rosters.length === 0);

        if (this.state.rosters.length === 0) {
            const empty = document.createElement("div");
            empty.className = "baraban-groups-grid is-empty";
            empty.textContent = this.i18n.roster_library_empty || this.i18n.empty_wheel_hint;
            this.elements.rosterLibrary.appendChild(empty);
            return;
        }

        this.state.rosters.forEach((roster) => {
            const item = document.createElement("div");
            item.className = "baraban-roster-item";

            const isActive = this.state.activeRosterUuid === roster.uuid;
            const isEditing = this.state.editingRosterUuid === roster.uuid;
            item.classList.toggle("is-active", isActive);
            item.classList.toggle("is-editing", isEditing);

            const button = document.createElement("button");
            button.type = "button";
            button.className = "baraban-roster-item__select";
            button.setAttribute("aria-pressed", isActive ? "true" : "false");
            button.title = this.i18n.use_roster || roster.name;

            const titleRow = document.createElement("div");
            titleRow.className = "baraban-roster-item__titlerow";

            const title = document.createElement("strong");
            title.textContent = roster.name;
            titleRow.append(title);

            if (isActive) {
                const badge = document.createElement("span");
                badge.className = "baraban-roster-item__badge";
                badge.textContent = this.i18n.roster_active_badge || "";
                titleRow.append(badge);
            }

            const description = document.createElement("span");
            description.textContent = `${roster.student_count} ${(this.i18n.roster_students || "").toLowerCase()}`;

            button.append(titleRow, description);
            button.addEventListener("click", () => this.syncRosterSelection(roster.uuid));

            const editButton = document.createElement("button");
            editButton.type = "button";
            editButton.className = "baraban-icon-btn baraban-roster-item__edit";
            editButton.setAttribute("aria-label", this.i18n.edit_roster);
            editButton.setAttribute("title", this.i18n.edit_roster);
            editButton.innerHTML = `
                <svg viewBox="0 0 24 24" aria-hidden="true">
                    <path d="M5 19h4L19 9a2 2 0 0 0-3-3L6 16v3Z" />
                    <path d="M14 6.5l3 3" />
                </svg>
                <span class="sr-only">${this.i18n.edit_roster}</span>
            `;
            editButton.disabled = this.isBusy("rosters", "rosterSave", "rosterDelete");
            editButton.addEventListener("click", (event) => {
                event.preventDefault();
                event.stopPropagation();
                this.fillRosterForm(roster);
            });

            const deleteButton = document.createElement("button");
            deleteButton.type = "button";
            deleteButton.className = "baraban-icon-btn baraban-roster-item__delete";
            deleteButton.setAttribute("aria-label", this.i18n.delete_roster);
            deleteButton.setAttribute("title", this.i18n.delete_roster);
            deleteButton.innerHTML = `
                <svg viewBox="0 0 24 24" aria-hidden="true">
                    <path d="M8 7h8" />
                    <path d="M10 11v5" />
                    <path d="M14 11v5" />
                    <path d="M5 7h14" />
                    <path d="M7 7v11a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2V7" />
                    <path d="M9 7V5a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2" />
                </svg>
                <span class="sr-only">${this.i18n.delete_roster}</span>
            `;
            deleteButton.disabled = this.isBusy("rosters", "rosterSave", "rosterDelete");
            deleteButton.addEventListener("click", async (event) => {
                event.preventDefault();
                event.stopPropagation();
                await this.deleteRoster(roster.uuid);
            });

            item.append(button, editButton, deleteButton);
            this.elements.rosterLibrary.appendChild(item);
        });
    }

    async saveRoster() {
        if (this.isBusy("rosterSave", "rosterDelete", "rosters")) {
            return;
        }

        const rosterUuid = normalizeText(this.elements.rosterUuidInput?.value);
        const name = normalizeText(this.elements.rosterNameInput?.value);
        const students = splitStudentLines(this.elements.rosterStudentsInput?.value);

        if (!name) {
            this.toast(this.i18n.roster_name_required, "danger");
            this.elements.rosterNameInput?.focus();
            return;
        }

        if (students.length === 0) {
            this.toast(this.i18n.students_required, "danger");
            this.elements.rosterStudentsInput?.focus();
            return;
        }

        const url = rosterUuid
            ? this.config.rosterUpdateUrlTemplate.replace("__ROSTER__", rosterUuid)
            : this.config.rostersStoreUrl;
        const method = rosterUuid ? "PUT" : "POST";

        this.setBusy("rosterSave", true);

        try {
            const payload = await request(url, {
                method,
                body: JSON.stringify({
                    name,
                    students: students.map((student) => ({ name: student })),
                }),
            });

            this.toast(payload?.message || this.i18n.roster_saved, "success");
            this.closeModal(this.elements.rosterModal);
            await this.loadRosters(payload?.data?.uuid || rosterUuid);
        } catch (error) {
            this.toast(error.message || this.i18n.roster_save_failed, "danger");
        } finally {
            this.setBusy("rosterSave", false);
        }
    }

    async deleteRoster(uuid) {
        if (this.isBusy("rosterSave", "rosterDelete", "rosters")) {
            return;
        }

        const rosterUuid = normalizeText(uuid);

        if (!rosterUuid) {
            return;
        }

        const roster = this.state.rosters.find((item) => item.uuid === rosterUuid) ?? null;
        const confirmed = await this.confirmAction({
            title: this.i18n.delete_roster_title || this.i18n.delete_roster,
            message: interpolate(
                this.i18n.delete_roster_description || this.i18n.delete_roster_confirm,
                { name: roster?.name || "" },
            ),
            confirmLabel: this.i18n.delete_roster,
        });

        if (!confirmed) {
            return;
        }

        this.setBusy("rosterDelete", true);

        try {
            const payload = await request(this.config.rosterDeleteUrlTemplate.replace("__ROSTER__", rosterUuid), {
                method: "DELETE",
            });

            this.toast(payload?.message || this.i18n.roster_deleted, "success");
            this.fillRosterForm();
            this.closeModal(this.elements.rosterModal, { restoreFocus: false });
            await this.loadRosters("");
        } catch (error) {
            this.toast(error.message || this.i18n.roster_delete_failed, "danger");
        } finally {
            this.setBusy("rosterDelete", false);
        }
    }

    questionAvailabilityMessage() {
        if (this.state.questionLoadState === "loading") {
            return this.i18n.question_loading;
        }

        if (this.state.questionLoadState === "error") {
            return this.i18n.question_error;
        }

        if (this.state.questions.length === 0) {
            return this.i18n.question_set_empty || this.i18n.question_empty;
        }

        if (this.availableQuestions().length === 0) {
            return this.i18n.no_questions_available || this.i18n.question_empty;
        }

        const effect = this.effectDefinition(this.state.currentWheelEntry?.type);

        if (effect) {
            return this.effectDescription(effect);
        }

        if (this.state.currentWinnerRemoved) {
            return this.i18n.winner_removed_description || this.i18n.winner_description;
        }

        return this.i18n.winner_description;
    }

    currentAnswerIsCorrect() {
        return Boolean(this.state.answerResolved && this.state.answerResult?.correct);
    }

    switchTab(target) {
        const isGroups = target === "groups";
        this.state.activeTab = isGroups ? "groups" : "wheel";

        if (this.elements.tabWheelPanel) {
            this.elements.tabWheelPanel.hidden = isGroups;
            this.elements.tabWheelPanel.classList.toggle("is-active", !isGroups);
        }

        if (this.elements.groupsPanel) {
            this.elements.groupsPanel.hidden = !isGroups;
            this.elements.groupsPanel.classList.toggle("is-active", isGroups);
        }

        if (this.elements.tabWheelBtn) {
            this.elements.tabWheelBtn.classList.toggle("is-active", !isGroups);
            this.elements.tabWheelBtn.setAttribute("aria-selected", isGroups ? "false" : "true");
        }

        if (this.elements.tabGroupsBtn) {
            this.elements.tabGroupsBtn.classList.toggle("is-active", isGroups);
            this.elements.tabGroupsBtn.setAttribute("aria-selected", isGroups ? "true" : "false");
        }

        if (this.elements.sourceSwitch) {
            this.elements.sourceSwitch.hidden = isGroups;
        }

        // The answer tally belongs to the wheel round, not to grouping.
        if (this.elements.answerDock) {
            this.elements.answerDock.hidden = isGroups;
        }

        // Grouping gets a wider canvas so more group columns fit before scrolling.
        this.elements.board?.classList.toggle("is-groups", isGroups);

        this.scheduleBoardFit();
    }

    renderGroupsPanel() {
        if (this.elements.groupsPanelBody) {
            this.elements.groupsPanelBody.hidden = false;
        }
    }

    renderCounts() {
        const isQuestionMode = this.isQuestionWheelMode();
        const studentCount = this.state.activeStudents.length;
        const questionCount = isQuestionMode ? this.availableQuestions().length : this.state.questionQueue.length;
        const remainingQuestionCount = this.state.questions.filter(
            (question) => !this.state.consumedQuestionIds.has(question.id),
        ).length;
        const usedQuestionCount = this.state.questions.length - remainingQuestionCount;
        const currentQuestionId = this.state.currentQuestion?.id;
        const activeQuestionPosition = clamp(
            usedQuestionCount + (currentQuestionId && !this.state.consumedQuestionIds.has(currentQuestionId) ? 1 : 0),
            0,
            this.state.questions.length,
        );
        const hasWinner = this.state.currentWinner !== "";
        const hasGroups = this.state.groups.length > 0;
        const rosterBusy = this.isBusy("rosters", "rosterSave", "rosterDelete");
        const groupsBusy = this.isBusy("groups");
        const disableSpin = (isQuestionMode ? this.state.wheelEntries.length < 1 : studentCount < 2)
            || this.wheel.isSpinning
            || rosterBusy
            // Question loading only blocks the question wheel; picking a student
            // does not depend on the question set.
            || (isQuestionMode && this.state.questionLoadState === "loading");

        this.renderSourceSwitch();

        // Grouping needs a roster to divide; without one the tab has nothing to
        // show, so it stays locked instead of opening an empty panel.
        if (this.elements.tabGroupsBtn) {
            const groupsLocked = studentCount < 1;

            this.elements.tabGroupsBtn.disabled = groupsLocked || rosterBusy;
            this.elements.tabGroupsBtn.title = groupsLocked ? (this.i18n.tab_groups_locked || "") : "";

            if (groupsLocked && this.state.activeTab === "groups") {
                this.switchTab("wheel");
            }
        }

        if (this.elements.activeRosterName) {
            this.elements.activeRosterName.textContent = this.currentRoster()?.name || this.i18n.active_roster_none;
        }

        if (this.elements.remainingStudentsCount) {
            this.elements.remainingStudentsCount.textContent = String(studentCount);
        }

        if (this.elements.questionQueueCount) {
            this.elements.questionQueueCount.textContent = String(questionCount);
        }

        if (this.elements.rosterSelect) {
            this.elements.rosterSelect.disabled = rosterBusy || this.wheel.isSpinning;
        }

        if (this.elements.rosterManageBtn) {
            this.elements.rosterManageBtn.disabled = rosterBusy;
        }

        if (this.elements.newRosterBtn) {
            this.elements.newRosterBtn.disabled = rosterBusy;
        }

        if (this.elements.saveRosterBtn) {
            this.elements.saveRosterBtn.disabled = rosterBusy;
        }

        if (this.elements.spinButton) {
            this.elements.spinButton.hidden = isQuestionMode
                ? this.state.wheelEntries.length === 0
                : studentCount === 0;
            this.elements.spinButton.disabled = disableSpin;
        }

        this.syncGroupCountOptions(studentCount);

        if (this.elements.groupCountSelect) {
            this.elements.groupCountSelect.disabled = isQuestionMode || studentCount < 2 || groupsBusy || this.wheel.isSpinning;
        }

        if (this.elements.divideGroupsBtn) {
            this.elements.divideGroupsBtn.disabled = isQuestionMode || studentCount < 2 || groupsBusy || this.wheel.isSpinning;
        }

        if (this.elements.shuffleGroupsBtn) {
            this.elements.shuffleGroupsBtn.hidden = !hasGroups;
            this.elements.shuffleGroupsBtn.disabled = isQuestionMode || studentCount < 2 || groupsBusy || this.wheel.isSpinning;
        }

        if (this.elements.openQuestionBtn) {
            const entry = this.state.currentWheelEntry;
            const canUseEffect = entry?.type === "spin_again";
            this.elements.openQuestionBtn.disabled = !(
                this.state.currentWinner
                && (
                    canUseEffect
                    || (this.state.questionLoadState === "ready" && this.availableQuestions().length > 0)
                )
            );
        }

        if (this.elements.removeWinnerModalBtn) {
            this.elements.removeWinnerModalBtn.hidden = isQuestionMode || !hasWinner || this.state.currentWinnerRemoved;
            this.elements.removeWinnerModalBtn.disabled = isQuestionMode || !hasWinner || this.state.currentWinnerRemoved || rosterBusy || this.wheel.isSpinning;
        }

        if (this.elements.questionProgress) {
            this.elements.questionProgress.textContent = interpolate(
                this.i18n.question_progress_count || ":used / :total",
                { used: activeQuestionPosition, total: this.state.questions.length },
            );
        }

        this.renderQuestionLabel(isQuestionMode);

        this.elements.correctAnswerCounts?.forEach((node) => {
            node.textContent = String(this.state.correctAnswersCount);
        });

        this.elements.wrongAnswerCounts?.forEach((node) => {
            node.textContent = String(this.state.wrongAnswersCount);
        });

        this.elements.usedQuestionCounts?.forEach((node) => {
            node.textContent = String(usedQuestionCount);
        });

        this.elements.totalQuestionCounts?.forEach((node) => {
            node.textContent = String(this.state.questions.length);
        });

        this.updateWheelEmptyState();
    }

    renderQuestionLabel(isQuestionMode) {
        const label = this.elements.questionNumberLabel;

        if (!label) {
            return;
        }

        const question = this.state.currentQuestion;
        const effect = isQuestionMode ? this.effectDefinition(this.state.currentRoundEffect) : null;
        const text = !question
            ? ""
            : effect
                ? this.effectLabel(effect)
                : isQuestionMode
                    ? ""
                    : this.questionNumberLabel(question.number);

        label.hidden = text === "";
        label.classList.toggle("is-effect", Boolean(effect));
        this.elements.questionEffectIcon?.toggleAttribute("hidden", !effect);

        if (this.elements.questionNumberText) {
            this.elements.questionNumberText.textContent = text;
        }
    }

    /**
     * Widens the board canvas to the columns the groups actually need, capped by
     * what the viewport can show. Beyond that the result grid scrolls instead of
     * squeezing the cards.
     */
    syncGroupsBoardWidth(groupCount) {
        if (!this.elements.board) {
            return;
        }

        const columnWidth = 240;
        const gap = 12;
        const chrome = 44;
        const fitsOnScreen = Math.floor((window.innerWidth - chrome + gap) / (columnWidth + gap));
        const columns = clamp(Math.min(groupCount || 2, fitsOnScreen), 2, 5);
        const width = columns * columnWidth + (columns - 1) * gap + chrome;

        this.elements.board.style.setProperty("--baraban-groups-width", `${width}px`);
    }

    /**
     * The roster caps how many groups make sense (a group needs at least one
     * student), so only the reachable counts are offered rather than a fixed
     * 2-10 list. The dataset guard keeps the current pick across re-renders.
     */
    syncGroupCountOptions(studentCount) {
        const select = this.elements.groupCountSelect;

        if (!select) {
            return;
        }

        const maxGroups = Math.min(10, Math.max(0, studentCount));

        if (maxGroups < 2) {
            if (select.dataset.maxGroups !== "0") {
                select.innerHTML = "";
                select.dataset.maxGroups = "0";
            }

            return;
        }

        const previous = Number.parseInt(select.value || "", 10) || 2;

        if (select.dataset.maxGroups !== String(maxGroups)) {
            select.innerHTML = "";

            for (let count = 2; count <= maxGroups; count += 1) {
                const option = document.createElement("option");
                option.value = String(count);
                option.textContent = String(count);
                select.appendChild(option);
            }

            select.dataset.maxGroups = String(maxGroups);
        }

        select.value = String(clamp(previous, 2, maxGroups));
    }

    updateWheelEmptyState() {
        if (!this.elements.wheelEmptyState) {
            return;
        }

        const isQuestionMode = this.isQuestionWheelMode();
        const isEmpty = this.state.wheelEntries.length === 0;
        const title = this.elements.wheelEmptyState.querySelector("strong");
        const hint = this.elements.wheelEmptyState.querySelector("p");

        if (title) {
            title.textContent = isQuestionMode
                ? (this.i18n.question_mode_empty_title || this.i18n.empty_wheel_title)
                : this.i18n.empty_wheel_title;
        }

        if (hint) {
            hint.textContent = isQuestionMode
                ? this.questionAvailabilityMessage()
                : this.i18n.empty_wheel_hint;
        }

        if (this.elements.reshuffleQuestionsBtn) {
            this.elements.reshuffleQuestionsBtn.hidden = !this.isQuestionPoolExhausted();
        }

        this.elements.wheelEmptyState.hidden = !isEmpty;
        this.elements.wheelEmptyState.classList.toggle("is-hidden", !isEmpty);
        this.elements.wheelEmptyState.setAttribute("aria-hidden", isEmpty ? "false" : "true");
    }

    renderWinner() {
        const hasWinner = this.state.currentWinner !== "";
        const isQuestionMode = this.isQuestionWheelMode();

        if (this.elements.winnerModalName) {
            this.elements.winnerModalName.textContent = hasWinner ? this.state.currentWinner : "-";
        }

        // Without a roster the wheel holds questions, so the modal announces a
        // question, not a student.
        if (this.elements.winnerModalTitle) {
            this.elements.winnerModalTitle.textContent = isQuestionMode
                ? (this.i18n.winner_title_question || this.i18n.winner_title)
                : this.i18n.winner_title;
        }

        if (this.elements.winnerCardLabel) {
            this.elements.winnerCardLabel.textContent = isQuestionMode
                ? (this.i18n.winner_card_label_question || this.i18n.winner_card_label)
                : this.i18n.winner_card_label;
        }

        this.setHeadingMode(
            this.elements.winnerModalStudentIcon,
            this.elements.winnerModalQuestionIcon,
            isQuestionMode,
        );

        this.setHeadingMode(
            this.elements.winnerCardStudentIcon,
            this.elements.winnerCardQuestionIcon,
            isQuestionMode,
        );

        if (this.elements.openQuestionBtn) {
            const effect = this.effectDefinition(this.state.currentWheelEntry?.type);
            const label = effect?.immediate
                ? (this.i18n[`effect_${effect.type}_action`] || this.effectLabel(effect))
                : (this.i18n.question_open || "");

            setButtonLabel(this.elements.openQuestionBtn, label);
        }

        // Only surface the description when it carries a warning: the default
        // copy just repeats what the two buttons below it already say.
        if (this.elements.winnerModalDescription) {
            const message = hasWinner
                ? this.questionAvailabilityMessage()
                : ((isQuestionMode
                    ? this.i18n.question_waiting_question
                    : this.i18n.question_waiting) || "");
            const isDefault = message === this.i18n.winner_description;

            this.elements.winnerModalDescription.textContent = message;
            this.elements.winnerModalDescription.hidden = isDefault || message === "";
        }
    }

    createOptionButton(question, option) {
        const button = document.createElement("button");
        button.type = "button";
        button.addEventListener("click", async (event) => {
            if (event.detail === 0 && performance.now() < this.answerArmedAt) {
                return;
            }

            await this.answerQuestion(option.id);
        });

        const key = document.createElement("span");
        key.className = "baraban-option__key";
        key.textContent = option.key ?? "";

        const body = document.createElement("span");
        body.className = "baraban-option__body";

        if (option.imageUrl) {
            const image = document.createElement("img");
            image.className = "baraban-option__image";
            image.src = option.imageUrl;
            image.alt = option.text || question.prompt || "";
            body.appendChild(image);
        }

        const text = document.createElement("span");
        text.className = "baraban-option__text";
        renderRich(text, option.text ?? "", { displayAuto: true });

        body.appendChild(text);
        button.append(key, body);

        return button;
    }

    renderQuestion() {
        const question = this.state.currentQuestion;
        const isOpen = this.isOpenQuestion(question);
        const correctOptionIds = new Set(
            Array.isArray(this.state.answerResult?.correctOptionIds)
                ? this.state.answerResult.correctOptionIds.map((id) => normalizeText(id)).filter(Boolean)
                : [],
        );
        const isPending = this.state.answerPending;

        if (this.elements.questionCard) {
            this.elements.questionCard.setAttribute("aria-busy", isPending ? "true" : "false");
            this.elements.questionCard.classList.toggle("is-checking", isPending);
        }

        if (this.elements.closeQuestionModalBtn) {
            this.elements.closeQuestionModalBtn.disabled = isPending;
        }

        if (this.elements.questionCheckingOverlay) {
            this.elements.questionCheckingOverlay.hidden = !isPending;
        }

        if (this.elements.questionStudentName) {
            // Without a roster the wheel holds questions, so `currentWinner` is a
            // question label, not a student. Feeding it to "Question for :name"
            // would read "Question for Question 6".
            const isQuestionMode = this.isQuestionWheelMode();
            const waiting = isQuestionMode
                ? (this.i18n.question_waiting_question || this.i18n.question_waiting)
                : this.i18n.question_waiting;

            this.elements.questionStudentName.textContent = isQuestionMode && question
                ? this.questionNumberLabel(question.number)
                : this.state.currentWinner
                    ? isQuestionMode
                        ? this.state.currentWinner
                        : interpolate(this.i18n.question_for_student, { name: this.state.currentWinner })
                    : waiting;

            this.setHeadingMode(
                this.elements.questionModalStudentIcon,
                this.elements.questionModalQuestionIcon,
                isQuestionMode,
            );
        }

        if (!question) {
            if (this.elements.questionPrompt) {
                this.elements.questionPrompt.hidden = false;
                this.elements.questionPrompt.textContent = this.questionAvailabilityMessage();
            }

            if (this.elements.questionImage) {
                this.elements.questionImage.hidden = true;
                this.elements.questionImage.removeAttribute("src");
            }

            if (this.elements.questionOptions) {
                this.elements.questionOptions.innerHTML = "";
            }

            if (this.elements.questionAnswerPanel) {
                this.elements.questionAnswerPanel.hidden = true;
            }

            if (this.elements.questionAnswerInput) {
                this.elements.questionAnswerInput.value = "";
                this.elements.questionAnswerInput.disabled = true;
            }

            if (this.elements.submitQuestionAnswerBtn) {
                this.elements.submitQuestionAnswerBtn.disabled = true;
            }

            if (this.elements.questionFeedback) {
                this.elements.questionFeedback.hidden = true;
                this.elements.questionFeedback.className = "baraban-question-feedback";
            }

            if (this.elements.questionFeedbackText) {
                this.elements.questionFeedbackText.textContent = "";
            }

            if (this.elements.continueQuestionBtn) {
                this.elements.continueQuestionBtn.hidden = true;
                this.elements.continueQuestionBtn.disabled = true;
                this.elements.continueQuestionBtn.classList.remove("baraban-btn--success");
                this.elements.continueQuestionBtn.classList.add("baraban-btn--danger");
            }

            return;
        }

        if (this.elements.questionPrompt) {
            this.elements.questionPrompt.hidden = !question.prompt;
            renderRich(this.elements.questionPrompt, question.prompt, { displayAuto: true });
        }

        if (this.elements.questionImage && question.imageUrl) {
            this.elements.questionImage.src = question.imageUrl;
            this.elements.questionImage.alt = question.prompt || this.i18n.question_modal_title || "";
            this.elements.questionImage.hidden = false;
        } else if (this.elements.questionImage) {
            this.elements.questionImage.hidden = true;
            this.elements.questionImage.alt = "";
            this.elements.questionImage.removeAttribute("src");
        }

        if (this.elements.questionImageUnavailable) {
            this.elements.questionImageUnavailable.hidden = !question.imageUnavailable;
        }

        if (this.elements.questionOptions) {
            const options = !isOpen && Array.isArray(question.options) ? question.options : [];
            const drawn = this.optionsQuestion === question
                && this.elements.questionOptions.childElementCount === options.length;

            this.elements.questionOptions.hidden = isOpen;

            if (!drawn) {
                this.optionsQuestion = question;
                this.elements.questionOptions.replaceChildren(
                    ...options.map((option) => this.createOptionButton(question, option)),
                );
            }

            if (!isOpen) {
                options.forEach((option, optionIndex) => {
                    const button = this.elements.questionOptions.children[optionIndex];
                    button.className = "baraban-option";
                    button.querySelector(".baraban-option__mark")?.remove();

                    if (options.length > 2 && options.length % 2 === 1 && optionIndex === options.length - 1) {
                        button.classList.add("baraban-option--full");
                    }

                    const answerResolved = this.state.answerResolved;
                    const isSelected = this.state.selectedOptionId === option.id;
                    const isCorrectAnswer = this.currentAnswerIsCorrect();
                    const isRevealedCorrect = answerResolved && correctOptionIds.has(option.id);

                    if (isPending && isSelected) {
                        button.classList.add("is-selected");
                    } else if (answerResolved && isSelected && isCorrectAnswer) {
                        button.classList.add("is-correct");
                    } else if (answerResolved && isSelected) {
                        button.classList.add("is-wrong", "shake");
                    } else if (isRevealedCorrect) {
                        button.classList.add("is-revealed-correct");
                    } else if (answerResolved) {
                        button.classList.add("is-muted");
                    }

                    button.disabled = isPending || answerResolved;

                    const markState = button.classList.contains("is-correct") || button.classList.contains("is-revealed-correct")
                        ? "correct"
                        : (button.classList.contains("is-wrong") ? "wrong" : "");

                    if (markState) {
                        const mark = document.createElement("span");
                        mark.className = `baraban-option__mark baraban-option__mark--${markState}`;
                        mark.innerHTML = markState === "correct"
                            ? `<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 13 4 4L19 7" /></svg>`
                            : `<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12" /><path d="M18 6 6 18" /></svg>`;
                        button.appendChild(mark);
                    }
                });
            }
        }

        if (this.elements.questionAnswerPanel) {
            this.elements.questionAnswerPanel.hidden = !isOpen;
        }

        if (this.elements.questionAnswerInput) {
            this.elements.questionAnswerInput.disabled = !isOpen || isPending || this.state.answerResolved;
            if (!isOpen) {
                this.elements.questionAnswerInput.value = "";
            }
        }

        if (this.elements.submitQuestionAnswerBtn) {
            const answerText = normalizeText(this.elements.questionAnswerInput?.value);
            this.elements.submitQuestionAnswerBtn.hidden = !isOpen;
            this.elements.submitQuestionAnswerBtn.disabled = !isOpen
                || isPending
                || this.state.answerResolved
                || answerText === "";
        }

        if (this.elements.questionFeedback) {
            if (!this.state.answerResolved || isPending) {
                this.elements.questionFeedback.hidden = true;
                this.elements.questionFeedback.className = "baraban-question-feedback";

                if (this.elements.questionFeedbackText) {
                    this.elements.questionFeedbackText.textContent = "";
                }
            } else {
                const isCorrect = this.currentAnswerIsCorrect();
                const prefix = isCorrect
                    ? this.i18n.question_feedback_correct
                    : this.i18n.question_feedback_wrong;
                const effectMessage = normalizeText(this.state.answerEffectMessage);

                this.elements.questionFeedback.hidden = false;
                this.elements.questionFeedback.className = `baraban-question-feedback ${isCorrect ? "is-correct" : "is-wrong"}`;

                if (this.elements.questionFeedbackText) {
                    this.elements.questionFeedbackText.textContent = effectMessage
                        ? `${prefix}. ${effectMessage}`
                        : prefix;
                }
            }
        }

        if (this.elements.continueQuestionBtn) {
            const isCorrect = this.currentAnswerIsCorrect();

            this.elements.continueQuestionBtn.hidden = !this.state.answerResolved || isPending;
            this.elements.continueQuestionBtn.disabled = !this.state.answerResolved || isPending;
            this.elements.continueQuestionBtn.classList.toggle("baraban-btn--success", isCorrect);
            this.elements.continueQuestionBtn.classList.toggle("baraban-btn--danger", !isCorrect);
        }
    }

    async handleSpin() {
        if (this.wheel.isSpinning || this.isBusy("rosters", "rosterSave", "rosterDelete", "groups")) {
            return;
        }

        this.markAudioUserActivated();
        this.enterFullscreenOnGesture();

        if (this.isQuestionWheelMode()) {
            this.refreshWheelEntries();

            if (this.state.questionLoadState !== "ready" || this.state.wheelEntries.length === 0) {
                this.toast(this.questionAvailabilityMessage(), "danger");
                return;
            }
        } else if (this.state.activeStudents.length < 2) {
            this.toast(this.i18n.not_enough_students, "danger");
            return;
        }

        this.stopSoundEffect("intro");
        this.playSoundEffect("spin", { overlap: true });

        const started = this.wheel.spin(({ index, name }) => {
            const entry = this.state.wheelEntries[index] ?? {
                type: "student",
                label: name,
                studentIndex: index,
            };

            this.state.currentWinner = name;
            this.state.currentWinnerIndex = index;
            this.state.currentWheelEntry = entry;
            this.state.currentRoundEffect = null;
            this.state.currentWinnerRemoved = false;
            this.clearQuestionState();
            this.renderAll();
            this.openModal(this.elements.winnerModal, {
                focusTarget: this.elements.openQuestionBtn,
                restoreTarget: this.elements.spinButton,
            });
        });

        if (!started) {
            return;
        }

        if (!this.state.homeCardRoundStarted) {
            this.state.homeCardRoundStarted = true;
            homeCardRound.start();
        }

        this.renderAll();
    }

    async openQuestionForWinner() {
        if (!this.state.currentWinner) {
            this.toast(this.i18n.question_waiting, "danger");
            return;
        }

        const entry = this.state.currentWheelEntry;
        const effect = this.effectDefinition(entry?.type);

        if (effect?.immediate) {
            this.toast(this.i18n.effect_spin_again_toast || this.i18n.effect_spin_again, "success");
            this.closeModal(this.elements.winnerModal);
            this.clearRoundState();
            this.renderAll();
            return;
        }

        if (this.state.questionLoadState !== "ready" || this.availableQuestions().length === 0) {
            this.toast(this.questionAvailabilityMessage(), "danger");
            return;
        }

        if (this.isQuestionWheelMode()) {
            if (entry?.type === "question") {
                this.state.currentQuestionSource = entry.question ?? this.state.questions.find((question) => question.id === entry.questionId) ?? null;
            } else {
                this.state.currentQuestionSource = this.randomAvailableQuestion();
                this.state.currentRoundEffect = effect?.scoreEffect ? effect.type : null;
            }
        } else {
            this.state.currentQuestionSource = this.state.questionQueue.shift() ?? null;
        }

        this.state.currentQuestion = this.prepareQuestionForPlay(this.state.currentQuestionSource);
        this.state.selectedOptionId = "";
        this.state.answerResolved = false;
        this.state.answerResult = null;
        if (this.elements.questionAnswerInput) {
            this.elements.questionAnswerInput.value = "";
        }
        this.renderQuestion();
        this.renderCounts();
        this.closeModal(this.elements.winnerModal, { restoreFocus: false });
        this.openModal(this.elements.questionModal, {
            focusTarget: !this.isOpenQuestion(this.state.currentQuestion)
                ? this.elements.closeQuestionModalBtn
                : this.isCoarsePointer()
                    ? this.elements.questionModal?.querySelector(".baraban-modal__dialog")
                    : this.elements.questionAnswerInput,
            restoreTarget: this.elements.spinButton,
        });
    }

    closeWinnerModal() {
        this.closeModal(this.elements.winnerModal);
        this.clearRoundState();
        this.renderAll();
    }

    closeQuestionModal() {
        if (this.state.answerPending) {
            return;
        }

        if (!this.isQuestionWheelMode() && this.state.currentQuestionSource && !this.state.answerResolved) {
            this.state.questionQueue.unshift(this.state.currentQuestionSource);
        }

        this.closeModal(this.elements.questionModal);
        this.clearRoundState();
        this.renderAll();
    }

    /**
     * Grades against the salted digests shipped with the question, so the answer
     * lands instantly and no round trip is needed. For choice questions every
     * option is hashed: that both grades the pick and reveals the right one.
     */
    async resolveAnswer(question, { isOpen, selectedOption, answerText }) {
        if (isOpen) {
            // Open answers stay local: the candidate space is free text, so a
            // salted digest confirms a guess without revealing the answer.
            const digest = await hashAnswer(
                this.state.answerSalt,
                normalizeComparableAnswer(answerText),
            );

            return {
                correct: new Set(question.answerHashes ?? []).has(digest),
                correctOptionIds: [],
            };
        }

        return this.gradeChoiceAnswer(question, selectedOption);
    }

    /**
     * Choice questions are graded by the server: their candidate set is small and
     * fully visible, so no client-checkable key can exist without leaking. A refused
     * grade is not a grade, so a recycled session or a dropped request is reported as
     * refused instead of scored as a wrong pick.
     */
    async gradeChoiceAnswer(question, selectedOption) {
        const known = this.state.knownAnswers.get(question.id);

        if (known) {
            return { correct: known.includes(selectedOption?.id ?? ""), correctOptionIds: known };
        }

        if (!question.gradeToken || !this.config.answerUrl) {
            return { refused: true };
        }

        const spentToken = question.gradeToken;
        const send = () => sendWithCsrfRetry((csrf) => this.postChoiceAnswer(question.gradeToken, selectedOption?.id ?? "", csrf));
        let graded = await send();

        if (graded.payload === null && graded.expired) {
            try {
                await this.renewAnswerKeys();
            } catch (error) {
                return { refused: true };
            }

            if (question.gradeToken === spentToken) {
                const current = this.state.currentQuestion;

                return current !== question && current?.id === question.id
                    ? { refreshed: true }
                    : { refused: true };
            }

            graded = await send();
        }

        if (graded.payload === null) {
            return { refused: true };
        }

        const correctOptionIds = Array.isArray(graded.payload.correct_option_ids)
            ? graded.payload.correct_option_ids.map((id) => normalizeText(id)).filter(Boolean)
            : [];

        if (correctOptionIds.length > 0) {
            this.state.knownAnswers.set(question.id, correctOptionIds);
        }

        return {
            correct: Boolean(graded.payload.correct),
            correctOptionIds,
        };
    }

    async postChoiceAnswer(gradeToken, optionId, csrf = "") {
        try {
            const response = await fetch(this.config.answerUrl, {
                method: "POST",
                credentials: "same-origin",
                headers: csrf === "" ? jsonHeaders() : { ...jsonHeaders(), "X-CSRF-TOKEN": csrf },
                body: JSON.stringify({ grade_token: gradeToken, option_id: optionId }),
            });

            const payload = await response.json().catch(() => ({}));

            if (!response.ok || !payload?.success) {
                return { payload: null, csrfMismatch: isCsrfMismatch(response, payload), expired: response.status === 409 };
            }

            return { payload, csrfMismatch: false };
        } catch (error) {
            return { payload: null, csrfMismatch: false };
        }
    }

    effectResultMessage(effectType, isCorrect) {
        if (!effectType) {
            return "";
        }

        const outcome = isCorrect ? "correct" : "wrong";

        return this.i18n[`effect_${effectType}_result_${outcome}`] || "";
    }

    scoreQuestionAnswer(isCorrect) {
        const effect = this.state.currentRoundEffect;
        const result = {
            correctDelta: isCorrect ? 1 : 0,
            wrongDelta: isCorrect ? 0 : 1,
            consumeQuestion: true,
            muteResultSound: false,
            message: this.effectResultMessage(effect, isCorrect),
        };

        if (effect === "double_points" && isCorrect) {
            result.correctDelta = 2;
        }

        if (effect === "penalty" && !isCorrect) {
            result.wrongDelta = 2;
        }

        if (effect === "shield" && !isCorrect) {
            result.wrongDelta = 0;
        }

        if (effect === "risk_double") {
            result.correctDelta = isCorrect ? 2 : 0;
            result.wrongDelta = isCorrect ? 0 : 2;
        }

        if (effect === "no_points") {
            result.correctDelta = 0;
            result.wrongDelta = 0;
        }

        if (effect === "keep_question" && !isCorrect) {
            result.consumeQuestion = false;
        }

        if (effect === "lucky_plus" && isCorrect) {
            result.correctDelta = 2;
        }

        if (effect === "quiet_round") {
            result.muteResultSound = true;
        }

        return result;
    }

    async answerQuestion(optionId = "") {
        const question = this.state.currentQuestion;

        if (!question || this.state.answerResolved || this.state.answerPending) {
            return;
        }

        this.markAudioUserActivated();

        const isOpen = this.isOpenQuestion(question);
        const selectedOption = !isOpen
            ? (question.options ?? []).find((option) => option.id === optionId)
            : null;
        const answerText = normalizeText(this.elements.questionAnswerInput?.value);

        if (!isOpen && !selectedOption) {
            return;
        }

        if (isOpen && answerText === "") {
            this.elements.questionAnswerInput?.focus();
            return;
        }

        const focusInside = this.elements.questionModal?.contains(document.activeElement);

        this.state.selectedOptionId = selectedOption?.id ?? "";
        this.state.answerPending = true;
        this.renderQuestion();

        try {
            const result = await this.resolveAnswer(question, { isOpen, selectedOption, answerText });

            if (result.refused || result.refreshed) {
                this.state.selectedOptionId = "";
                this.state.answerResult = null;

                if (result.refreshed) {
                    this.toast(this.i18n.question_updated, "info");
                } else {
                    this.toast(this.i18n.answer_check_failed, "danger");
                }

                return;
            }

            if (this.state.currentQuestion !== question) {
                return;
            }

            this.state.answerResolved = true;
            this.state.answerResult = result;
            const scoring = this.scoreQuestionAnswer(this.currentAnswerIsCorrect());
            this.state.answerEffectMessage = scoring.message;

            if (scoring.consumeQuestion) {
                this.state.consumedQuestionIds.add(question.id);
            }

            this.state.correctAnswersCount += scoring.correctDelta;
            this.state.wrongAnswersCount += scoring.wrongDelta;

            if (this.currentAnswerIsCorrect()) {
                if (!scoring.muteResultSound) {
                    this.playSoundEffect("correct");
                }
            } else {
                if (!scoring.muteResultSound) {
                    this.playSoundEffect("incorrect");
                }
            }

            if (this.isQuestionWheelMode()) {
                this.refreshWheelEntries();
            }
        } catch (error) {
            this.state.selectedOptionId = "";
            this.state.answerResult = null;
            this.toast(this.i18n.question_error, "danger");
        } finally {
            this.state.answerPending = false;
            this.renderQuestion();
            this.renderCounts();

            if (focusInside && !this.state.answerResolved) {
                this.focusAnswer();
            }
        }
    }

    focusAnswer() {
        this.answerArmedAt = performance.now() + ANSWER_ARM_MS;

        const answer = this.isOpenQuestion(this.state.currentQuestion)
            ? this.elements.questionAnswerInput
            : this.elements.questionOptions?.firstElementChild;

        answer?.focus();
    }

    async confirmRemoveCurrentWinner() {
        if (this.isQuestionWheelMode()) {
            return;
        }

        if (!this.state.currentWinner || this.state.currentWinnerRemoved) {
            return;
        }

        const confirmed = await this.confirmAction({
            title: this.i18n.remove_student_title || this.i18n.remove_from_round,
            message: interpolate(
                this.i18n.remove_student_description || this.i18n.remove_from_round,
                { name: this.state.currentWinner },
            ),
            confirmLabel: this.i18n.remove_from_round,
        });

        if (!confirmed) {
            return;
        }

        if (this.state.currentWinnerIndex >= 0 && this.state.currentWinnerIndex < this.state.activeStudents.length) {
            this.state.activeStudents.splice(this.state.currentWinnerIndex, 1);
        } else {
            const fallbackIndex = this.state.activeStudents.findIndex((student) => student === this.state.currentWinner);
            if (fallbackIndex >= 0) {
                this.state.activeStudents.splice(fallbackIndex, 1);
            }
        }

        this.state.currentWinnerIndex = -1;
        this.state.currentWinnerRemoved = true;
        this.clearGroups();
        this.refreshWheelEntries();
        this.renderAll();
        this.toast(this.i18n.student_removed_from_wheel || this.i18n.remove_from_round, "success");

        if (this.elements.openQuestionBtn) {
            window.requestAnimationFrame(() => {
                this.elements.openQuestionBtn.focus({ preventScroll: true });
            });
        }
    }

    async divideGroups(forceShuffle = false) {
        if (this.isBusy("groups")) {
            return;
        }

        if (this.state.activeStudents.length < 2) {
            this.toast(this.i18n.not_enough_students, "danger");
            return;
        }

        const groupsCount = clamp(
            Number.parseInt(this.elements.groupCountSelect?.value || "2", 10),
            2,
            Math.min(10, this.state.activeStudents.length),
        );
        const currentRoster = this.currentRoster();

        this.setBusy("groups", true);

        try {
            if (
                currentRoster
                && currentRoster.student_count === this.state.activeStudents.length
                && !forceShuffle
            ) {
                try {
                    const payload = await request(
                        this.config.rosterDivideUrlTemplate.replace("__ROSTER__", currentRoster.uuid),
                        {
                            method: "POST",
                            body: JSON.stringify({ groups_count: groupsCount }),
                        },
                    );

                    this.renderGroups(payload?.data?.groups ?? []);
                    return;
                } catch (error) {
                    this.toast(error.message, "danger");
                    return;
                }
            }

            this.renderGroups(this.divideLocally(this.state.activeStudents, groupsCount));
        } finally {
            this.setBusy("groups", false);
        }
    }

    divideLocally(students, groupsCount) {
        const shuffledStudents = shuffle(students);
        const groups = [];
        const baseSize = Math.floor(shuffledStudents.length / groupsCount);
        const remainder = shuffledStudents.length % groupsCount;
        let cursor = 0;

        for (let index = 0; index < groupsCount; index += 1) {
            const size = baseSize + (index < remainder ? 1 : 0);
            const chunk = shuffledStudents.slice(cursor, cursor + size);
            cursor += size;
            groups.push({
                index: index + 1,
                students: chunk,
            });
        }

        return groups;
    }

    renderGroups(groups) {
        this.state.groups = groups;

        if (groups.length > 0) {
            this.switchTab("groups");
        }

        if (this.elements.groupsPanelTitle) {
            const defaultTitle = this.elements.groupsPanelTitle.dataset.defaultTitle || this.i18n.group_title;
            const resultTitle = this.elements.groupsPanelTitle.dataset.resultTitle || this.i18n.groups_result;

            this.elements.groupsPanelTitle.textContent = groups.length > 0
                ? resultTitle
                : defaultTitle;
        }

        if (!this.elements.groupsResult) {
            return;
        }

        this.elements.groupsResult.innerHTML = "";
        this.elements.groupsResult.classList.toggle("is-empty", groups.length === 0);
        this.elements.groupsResult.hidden = groups.length === 0;

        if (this.elements.groupsPanelHint) {
            this.elements.groupsPanelHint.hidden = groups.length > 0;
        }

        this.syncGroupsBoardWidth(groups.length);

        // Deferred to the next frame, so it measures the rendered result grid.
        this.scheduleBoardFit();

        if (groups.length === 0) {
            return;
        }

        const normalizedGroups = groups.map((group) => ({
            group,
            students: Array.isArray(group.students)
                ? group.students.map((student) => normalizeText(student.name ?? student)).filter(Boolean)
                : [],
        }));
        const maxStudents = Math.max(1, ...normalizedGroups.map(({ students }) => students.length));

        normalizedGroups.forEach(({ group, students }, index) => {
            const palette = groupPalettes[index % groupPalettes.length];
            const card = document.createElement("section");
            card.className = "baraban-group-card";
            card.style.setProperty("--group-accent", palette.accent);
            card.style.setProperty("--group-accent-rgb", palette.accentRgb);

            const titleRow = document.createElement("div");
            titleRow.className = "baraban-group-card__title";

            const titleLabel = document.createElement("div");
            titleLabel.className = "baraban-group-card__label";

            const titleIcon = document.createElement("span");
            titleIcon.className = "baraban-group-card__icon";
            titleIcon.setAttribute("aria-hidden", "true");
            titleIcon.innerHTML = `
                <svg viewBox="0 0 24 24" aria-hidden="true">
                    <path d="M7 9a3 3 0 1 1 0-6 3 3 0 0 1 0 6Zm10 2a3 3 0 1 1 0-6 3 3 0 0 1 0 6ZM7 21v-3a4 4 0 0 1 4-4h1a4 4 0 0 1 4 4v3M3 21v-1a4 4 0 0 1 4-4" />
                </svg>
            `;

            const title = document.createElement("h3");
            title.textContent = interpolate(this.i18n.group_label, {
                number: String(group.index ?? 1),
            });

            const count = document.createElement("span");

            count.textContent = String(students.length);

            const list = document.createElement("ul");
            list.setAttribute("aria-label", title.textContent);

            for (let rowIndex = 0; rowIndex < maxStudents; rowIndex += 1) {
                const item = document.createElement("li");
                const student = students[rowIndex];

                if (student) {
                    item.textContent = student;
                } else {
                    item.classList.add("is-placeholder");
                    item.setAttribute("aria-hidden", "true");
                    item.innerHTML = "&nbsp;";
                }

                list.appendChild(item);
            }

            titleLabel.append(titleIcon, title);
            titleRow.append(titleLabel, count);
            card.append(titleRow, list);
            this.elements.groupsResult.appendChild(card);
        });
    }

    async confirmAction({ title, message, confirmLabel }) {
        if (!this.elements.confirmModal) {
            return false;
        }

        if (this.pendingConfirmResolver) {
            this.pendingConfirmResolver(false);
            this.pendingConfirmResolver = null;
        }

        if (this.elements.confirmTitle) {
            this.elements.confirmTitle.textContent = title;
        }

        if (this.elements.confirmMessage) {
            this.elements.confirmMessage.textContent = message;
        }

        if (this.elements.confirmSubmitBtn) {
            setButtonLabel(this.elements.confirmSubmitBtn, confirmLabel || this.i18n.confirm_action);
        }

        this.openModal(this.elements.confirmModal, {
            focusTarget: this.elements.confirmCancelBtn,
        });

        return new Promise((resolve) => {
            this.pendingConfirmResolver = resolve;
        });
    }

    resolveConfirm(result) {
        if (this.pendingConfirmResolver) {
            const resolver = this.pendingConfirmResolver;
            this.pendingConfirmResolver = null;
            this.closeModal(this.elements.confirmModal);
            resolver(result);
            return;
        }

        this.closeModal(this.elements.confirmModal);
    }

    renderAll() {
        this.renderWinner();
        this.renderQuestion();
        this.renderCounts();
        this.renderGroupsPanel();
        this.renderViewControls();
    }

    toast(message, type = "info") {
        const text = normalizeText(message);

        if (!text || !this.elements.toastContainer) {
            return;
        }

        const toast = document.createElement("div");
        toast.className = `baraban-toast baraban-toast--${type}`;
        toast.textContent = text;
        this.elements.toastContainer.appendChild(toast);

        window.setTimeout(() => {
            toast.remove();
        }, 3200);
    }
}

document.addEventListener("DOMContentLoaded", async () => {
    const app = new BarabanApp(config);
    await app.init();
});
