import { goHomeOrBack } from "../js/lib/home-nav.js";
import { trapDialogFocus } from "../js/lib/modal-focus.js";

const ZOOM_KEY = "edugames:odd-one-out:zoom";
const ZOOM_MIN = 60;
const ZOOM_MAX = 150;
const ZOOM_STEP = 10;
const ADVANCE_DELAY_MS = 1300;
const FAILURE_VISIBLE_MS = 2500;

const byId = (id) => document.getElementById(id);

const formatTime = (seconds) => {
    const minutes = Math.floor(seconds / 60);

    return `${String(minutes).padStart(2, "0")}:${String(seconds % 60).padStart(2, "0")}`;
};

class ViewControls {
    constructor(homeUrl) {
        this.homeUrl = homeUrl;
        this.zoomLevel = this.loadZoom();
        this.zoomInBtn = byId("zoomInBtn");
        this.zoomOutBtn = byId("zoomOutBtn");
        this.labelElement = byId("zoomLabel");

        this.bindCluster();
        this.bindZoom();
        this.bindFullscreen();
        this.applyZoom();
    }

    loadZoom() {
        try {
            const saved = parseInt(localStorage.getItem(ZOOM_KEY) || "", 10);

            return Number.isFinite(saved) ? Math.min(ZOOM_MAX, Math.max(ZOOM_MIN, saved)) : 100;
        } catch {
            return 100;
        }
    }

    saveZoom() {
        try {
            localStorage.setItem(ZOOM_KEY, String(this.zoomLevel));
        } catch {
            return;
        }
    }

    bindCluster() {
        const cluster = byId("viewCluster");
        const settingsBtn = byId("viewSettingsBtn");
        const panel = byId("viewControls");
        const homeBtn = byId("homeBtn");

        if (homeBtn) {
            homeBtn.addEventListener("click", () => goHomeOrBack(this.homeUrl));
        }

        if (!cluster || !settingsBtn || !panel) return;

        let isOpen = false;
        let hideTimer = null;

        const setOpen = (open) => {
            isOpen = open;
            window.clearTimeout(hideTimer);
            settingsBtn.setAttribute("aria-expanded", open ? "true" : "false");
            panel.setAttribute("aria-hidden", open ? "false" : "true");

            if (open) {
                panel.hidden = false;
                window.requestAnimationFrame(() => {
                    window.requestAnimationFrame(() => {
                        if (!isOpen) return;
                        cluster.classList.add("is-open");
                        cluster.classList.remove("is-collapsed");
                    });
                });

                return;
            }

            cluster.classList.remove("is-open");
            cluster.classList.add("is-collapsed");
            hideTimer = window.setTimeout(() => {
                if (!isOpen) panel.hidden = true;
            }, 320);
        };

        settingsBtn.addEventListener("click", (event) => {
            event.stopPropagation();
            setOpen(!isOpen);
        });

        document.addEventListener("click", (event) => {
            if (isOpen && !cluster.contains(event.target)) setOpen(false);
        });

        document.addEventListener("keydown", (event) => {
            if (isOpen && event.key === "Escape") setOpen(false);
        });
    }

    bindZoom() {
        if (this.zoomInBtn) {
            this.zoomInBtn.addEventListener("click", () => this.stepZoom(ZOOM_STEP));
        }

        if (this.zoomOutBtn) {
            this.zoomOutBtn.addEventListener("click", () => this.stepZoom(-ZOOM_STEP));
        }
    }

    stepZoom(delta) {
        this.zoomLevel = Math.min(ZOOM_MAX, Math.max(ZOOM_MIN, this.zoomLevel + delta));
        this.applyZoom();
        this.saveZoom();
    }

    applyZoom() {
        document.documentElement.style.setProperty("--oo-zoom", String(this.zoomLevel / 100));

        if (this.labelElement) {
            this.labelElement.textContent = `${this.zoomLevel}%`;
        }

        if (this.zoomInBtn) this.zoomInBtn.disabled = this.zoomLevel >= ZOOM_MAX;
        if (this.zoomOutBtn) this.zoomOutBtn.disabled = this.zoomLevel <= ZOOM_MIN;
    }

    bindFullscreen() {
        const button = byId("fullscreenBtn");
        if (!button) return;

        const sync = () => {
            button.dataset.fullscreenState = document.fullscreenElement ? "exit" : "enter";
        };

        document.addEventListener("fullscreenchange", sync);
        sync();

        button.addEventListener("click", () => {
            if (!document.fullscreenElement) {
                document.documentElement.requestFullscreen().catch(() => {});

                return;
            }

            if (document.exitFullscreen) {
                document.exitFullscreen().catch(() => {});
            }
        });
    }
}

class OddOneOutGame {
    constructor(boot) {
        this.boot = boot;
        this.labels = boot.i18n || {};
        this.questions = Array.isArray(boot.questions) ? boot.questions : [];
        this.stage = byId("questionStage");
        this.index = 0;
        this.score = 0;
        this.locked = false;
        this.items = new Map();
        this.startedAt = 0;
        this.elapsed = 0;
        this.timerInterval = null;
        this.statusTimer = null;
        this.iconTemplates = new Map(
            [...document.querySelectorAll("[data-icon-template]")]
                .map((template) => [template.dataset.iconTemplate, template]),
        );

        byId("replayBtn")?.addEventListener("click", () => window.location.reload());

        if (this.questions.length === 0) {
            this.renderEmpty();

            return;
        }

        this.startTimer();
        this.renderQuestion(false);
    }

    icon(name) {
        const template = this.iconTemplates.get(name);

        return template ? template.content.cloneNode(true) : document.createDocumentFragment();
    }

    startTimer() {
        this.startedAt = Date.now();
        this.timerInterval = window.setInterval(() => {
            byId("timerValue").textContent = formatTime(this.secondsSinceStart());
        }, 1000);
    }

    secondsSinceStart() {
        return Math.floor((Date.now() - this.startedAt) / 1000);
    }

    stopTimer() {
        window.clearInterval(this.timerInterval);
        this.timerInterval = null;
        this.elapsed = this.secondsSinceStart();
        byId("timerValue").textContent = formatTime(this.elapsed);
    }

    renderEmpty() {
        const note = document.createElement("p");
        note.className = "oo-empty";
        note.setAttribute("role", "status");
        note.textContent = this.labels.empty || "";
        this.stage.replaceChildren(note);
    }

    renderQuestion(moveFocus) {
        const question = this.questions[this.index];
        const card = document.createElement("section");
        card.className = "oo-card";

        const prompt = document.createElement("h2");
        prompt.className = "oo-prompt";
        prompt.id = "questionPrompt";
        prompt.tabIndex = -1;
        prompt.textContent = question.prompt;
        card.appendChild(prompt);

        if (question.imageUrl) {
            const image = document.createElement("img");
            image.className = "oo-image";
            image.src = question.imageUrl;
            image.alt = this.labels.questionAlt || "";
            card.appendChild(image);
        } else if (question.imageUnavailable) {
            const note = document.createElement("div");
            note.className = "oo-image-unavailable";
            note.setAttribute("role", "status");
            note.textContent = this.labels.imageUnavailable || "";
            card.appendChild(note);
        }

        const grid = document.createElement("div");
        grid.className = "oo-grid";
        grid.setAttribute("role", "group");
        grid.setAttribute("aria-labelledby", prompt.id);

        this.items = new Map();

        question.options.forEach((option) => {
            const button = document.createElement("button");
            button.type = "button";
            button.className = "oo-item";

            const text = document.createElement("span");
            text.className = "oo-item__text";
            text.textContent = option.text;

            const mark = document.createElement("span");
            mark.className = "oo-item__mark";
            mark.setAttribute("aria-hidden", "true");

            button.append(text, mark);
            button.addEventListener("click", () => this.pick(question, option, button));
            grid.appendChild(button);
            this.items.set(option.id, button);
        });

        card.appendChild(grid);
        this.stage.replaceChildren(card);
        byId("currentRound").textContent = String(this.index + 1);
        byId("verdictStatus").textContent = "";

        if (moveFocus) {
            prompt.focus({ preventScroll: true });
        }
    }

    setItemsDisabled(disabled) {
        this.items.forEach((button) => {
            button.disabled = disabled;
        });
    }

    markItem(optionId, correct) {
        const button = this.items.get(optionId);
        if (!button) return;

        button.classList.add(correct ? "is-correct" : "is-wrong");
        button.querySelector(".oo-item__mark")?.appendChild(this.icon(correct ? "check" : "x"));
    }

    async check(questionId, optionId) {
        try {
            const response = await fetch(this.boot.checkUrl, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-CSRF-TOKEN": document.querySelector('meta[name="csrf-token"]')?.content ?? "",
                    "X-Requested-With": "XMLHttpRequest",
                },
                credentials: "same-origin",
                cache: "no-store",
                body: JSON.stringify({ question_id: questionId, option_id: optionId }),
            });

            if (!response.ok) return null;

            const payload = await response.json();
            const correctOptionId = Number(payload?.data?.correct_option_id);

            if (typeof payload?.data?.correct !== "boolean" || !Number.isFinite(correctOptionId)) return null;

            return { correct: payload.data.correct, correctOptionId };
        } catch {
            return null;
        }
    }

    announceCheckFailure() {
        const region = byId("checkStatus");
        if (!region) return;

        const text = region.querySelector("[data-check-status-text]") || region;

        region.hidden = false;
        window.requestAnimationFrame(() => {
            text.textContent = this.labels.checkFailed || "";
        });

        window.clearTimeout(this.statusTimer);
        this.statusTimer = window.setTimeout(() => {
            region.hidden = true;
        }, FAILURE_VISIBLE_MS);
    }

    async pick(question, option, button) {
        if (this.locked) return;

        this.locked = true;
        this.setItemsDisabled(true);
        button.classList.add("is-pending");

        const verdict = await this.check(question.id, option.id);

        button.classList.remove("is-pending");

        if (verdict === null) {
            this.locked = false;
            this.setItemsDisabled(false);
            this.announceCheckFailure();

            return;
        }

        this.markItem(verdict.correctOptionId, true);

        if (!verdict.correct) {
            this.markItem(option.id, false);
        } else {
            this.score += 1;
            byId("scoreValueMini").textContent = String(this.score);
        }

        byId("verdictStatus").textContent = verdict.correct ? this.labels.correct || "" : this.labels.wrong || "";

        const isLast = this.index >= this.questions.length - 1;

        if (isLast) {
            this.stopTimer();
        }

        window.setTimeout(() => {
            if (isLast) {
                this.showResult();

                return;
            }

            this.index += 1;
            this.locked = false;
            this.renderQuestion(true);
        }, ADVANCE_DELAY_MS);
    }

    showResult() {
        const layer = byId("resultLayer");
        const dialog = byId("resultDialog");
        if (!layer || !dialog) return;

        byId("finalScore").textContent = `${this.score}/${this.questions.length}`;
        byId("finalTime").textContent = formatTime(this.elapsed);

        document.querySelectorAll(".game-play-topbar, #stageWrapper, #viewCluster").forEach((node) => {
            node.inert = true;
        });

        layer.hidden = false;
        trapDialogFocus(dialog, { initialFocus: "[data-initial-focus]" });
    }
}

document.addEventListener("DOMContentLoaded", () => {
    const boot = window.__ODD_ONE_OUT__ || {};

    new ViewControls(boot.homeUrl);
    new OddOneOutGame(boot);
});
