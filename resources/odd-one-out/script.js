import * as homeCardRound from "../js/lib/home-cards-play.js";
import { goHomeOrBack } from "../js/lib/home-nav.js";
import { trapDialogFocus } from "../js/lib/modal-focus.js";
import { playClip } from "../free-games/shared/sound.js";

const ZOOM_KEY = "edugames:odd-one-out:zoom";
const SOUND_KEY = "edugames:odd-one-out:sound";
const SOUND_FILES = { intro: "intro.mp3", correct: "puntos.mp3", wrong: "fallo.mp3", gameOver: "game_over.mp3" };
const SOUND_VOLUME = 0.6;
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
        this.misses = [];
        this.saving = false;
        this.saved = false;
        this.iconTemplates = new Map(
            [...document.querySelectorAll("[data-icon-template]")]
                .map((template) => [template.dataset.iconTemplate, template]),
        );

        this.soundEnabled = this.readSoundPreference();
        this.sounds = this.createSounds();
        this.liveClips = new Set();
        this.bindSoundToggle();

        byId("replayBtn")?.addEventListener("click", () => window.location.reload());
        document.querySelector("[data-rank-form]")?.addEventListener("submit", (event) => {
            event.preventDefault();
            this.saveResult();
        });

        if (this.questions.length === 0) {
            this.renderEmpty();

            return;
        }

        this.startTimer();
        this.renderQuestion(false);
        homeCardRound.start();
        this.playSound("intro");
    }

    readSoundPreference() {
        try {
            return localStorage.getItem(SOUND_KEY) !== "off";
        } catch {
            return true;
        }
    }

    createSounds() {
        const base = String(this.boot.soundBase || "/assets/odd-one-out/sound").replace(/\/+$/, "");

        return Object.fromEntries(
            Object.entries(SOUND_FILES).map(([name, file]) => {
                const audio = new Audio(`${base}/${file}`);
                audio.preload = this.soundEnabled && name !== "gameOver" ? "auto" : "none";
                audio.volume = SOUND_VOLUME;

                return [name, audio];
            }),
        );
    }

    playSound(name) {
        if (!this.soundEnabled) return;

        const audio = this.sounds[name];

        if (name !== "intro") {
            this.trackClip(playClip(audio));

            return;
        }

        const played = audio?.play();

        if (!played || typeof played.catch !== "function") return;

        played.catch(() => {
            const retry = () => {
                window.removeEventListener("click", retry);
                window.removeEventListener("keyup", retry);

                if (this.soundEnabled && this.index === 0 && !this.locked) this.trackClip(playClip(audio));
            };

            window.addEventListener("click", retry, { once: true });
            window.addEventListener("keyup", retry, { once: true });
        });
    }

    trackClip(clip) {
        if (!clip) return;

        this.liveClips.add(clip);
        clip.addEventListener("ended", () => this.liveClips.delete(clip), { once: true });
    }

    bindSoundToggle() {
        const button = byId("soundBtn");
        if (!button) return;

        this.applySoundState(button);

        button.addEventListener("click", () => {
            this.soundEnabled = !this.soundEnabled;

            try {
                localStorage.setItem(SOUND_KEY, this.soundEnabled ? "on" : "off");
            } catch {}

            if (!this.soundEnabled) {
                Object.values(this.sounds).forEach((audio) => audio.pause());
                this.liveClips.forEach((clip) => clip.pause());
                this.liveClips.clear();
            }

            this.applySoundState(button);
        });
    }

    applySoundState(button) {
        const label = this.soundEnabled ? this.labels.soundOn || "" : this.labels.soundOff || "";

        button.dataset.soundState = this.soundEnabled ? "on" : "off";
        button.setAttribute("aria-pressed", this.soundEnabled ? "true" : "false");
        button.setAttribute("aria-label", label);
        button.setAttribute("title", label);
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

    applyServerDuration(duration) {
        if (!Number.isFinite(duration) || duration <= 0) return;

        this.elapsed = duration;
        byId("timerValue").textContent = formatTime(duration);
        byId("finalTime").textContent = formatTime(duration);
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
        const pictureCard = Boolean(question.imageUrl)
            || question.imageUnavailable === true
            || question.options.some((option) => Boolean(option.imageUrl) || option.imageUnavailable === true);
        const card = document.createElement("section");
        card.className = pictureCard ? "oo-card oo-card--images" : "oo-card";

        const badge = document.createElement("span");
        badge.className = "oo-card__badge";
        badge.setAttribute("aria-hidden", "true");
        badge.appendChild(this.icon("question"));
        card.appendChild(badge);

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
            image.addEventListener("error", () => {
                const note = document.createElement("div");
                note.className = "oo-image-unavailable";
                note.setAttribute("role", "status");
                note.textContent = this.labels.imageUnavailable || "";
                image.replaceWith(note);
            });
            card.appendChild(image);
        } else if (question.imageUnavailable) {
            const note = document.createElement("div");
            note.className = "oo-image-unavailable";
            note.setAttribute("role", "status");
            note.textContent = this.labels.imageUnavailable || "";
            card.appendChild(note);
        }

        const grid = document.createElement("div");
        grid.className = pictureCard ? "oo-grid oo-grid--images" : "oo-grid";
        grid.setAttribute("role", "group");
        grid.setAttribute("aria-labelledby", prompt.id);

        this.items = new Map();

        question.options.forEach((option, position) => {
            const button = document.createElement("button");
            button.type = "button";
            button.className = "oo-item";

            const badge = document.createElement("span");
            badge.className = "oo-item__badge";
            badge.setAttribute("aria-hidden", "true");
            badge.textContent = String(position + 1);
            button.appendChild(badge);

            const hasImage = Boolean(option.imageUrl) || option.imageUnavailable === true;
            const hasText = String(option.text || "") !== "";

            if (hasImage) {
                button.classList.add("oo-item--with-image");
            }

            if (!hasText) {
                button.setAttribute("aria-label", this.itemName(question, option, option.imageUnavailable === true));
            }

            const mark = document.createElement("span");
            mark.className = "oo-item__mark";
            mark.setAttribute("aria-hidden", "true");

            if (option.imageUrl) {
                const image = document.createElement("img");
                image.className = "oo-item__image";
                image.src = option.imageUrl;
                image.alt = "";
                image.loading = "lazy";
                image.addEventListener("error", () => {
                    const note = document.createElement("span");
                    note.className = "oo-image-unavailable";
                    note.textContent = this.labels.imageUnavailable || "";
                    image.replaceWith(note);

                    if (!hasText) {
                        button.setAttribute("aria-label", this.itemName(question, option, true));
                    }
                });
                button.appendChild(image);
            } else if (option.imageUnavailable === true) {
                const note = document.createElement("span");
                note.className = "oo-image-unavailable";
                note.textContent = this.labels.imageUnavailable || "";
                button.appendChild(note);
            }

            if (hasText || !hasImage) {
                const text = document.createElement("span");
                text.className = "oo-item__text";
                text.textContent = option.text;
                button.appendChild(text);
            }

            button.appendChild(mark);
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

    optionName(question, option) {
        if (!option) {
            return "";
        }

        if (String(option.text || "") !== "") {
            return option.text;
        }

        const position = question.options.findIndex((candidate) => candidate.id === option.id) + 1;

        return String(this.labels.optionPosition || "").replace(":number", String(position));
    }

    itemName(question, option, unavailable) {
        const name = this.optionName(question, option);

        return unavailable && this.labels.imageUnavailable ? `${name}. ${this.labels.imageUnavailable}` : name;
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

            if (response.status === 409) return { alreadyGraded: true };

            if (!response.ok) return null;

            const payload = await response.json();
            const correctOptionId = Number(payload?.data?.correct_option_id);

            if (typeof payload?.data?.correct !== "boolean" || !Number.isFinite(correctOptionId)) return null;

            return { correct: payload.data.correct, correctOptionId, duration: Number(payload.data.duration) };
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

        if (verdict.alreadyGraded) {
            byId("verdictStatus").textContent = "";
        } else {
            this.playSound(verdict.correct ? "correct" : "wrong");
            this.markItem(verdict.correctOptionId, true);

            if (!verdict.correct) {
                const oddOption = question.options.find((candidate) => candidate.id === verdict.correctOptionId);
                this.markItem(option.id, false);
                this.misses.push({
                    prompt: question.prompt,
                    picked: this.optionName(question, option),
                    pickedImage: option.imageUrl || "",
                    odd: this.optionName(question, oddOption),
                    oddImage: oddOption?.imageUrl || "",
                });
            } else {
                this.score += 1;
                byId("scoreValueMini").textContent = String(this.score);
            }

            byId("verdictStatus").textContent = verdict.correct ? this.labels.correct || "" : this.labels.wrong || "";
        }

        const isLast = this.index >= this.questions.length - 1;

        if (isLast) {
            this.stopTimer();
            this.applyServerDuration(verdict.duration);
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

    renderReview() {
        const list = document.querySelector("[data-review-list]");
        const empty = document.querySelector("[data-review-empty]");
        if (!list || !empty) return;

        const rows = this.misses.map((miss, position) => {
            const item = document.createElement("li");
            item.className = "oo-review__item";

            const odd = document.createElement("p");
            odd.className = "oo-review__line oo-review__line--odd";
            odd.append(this.labelled(this.labels.reviewOdd, miss.odd, miss.oddImage));

            const picked = document.createElement("p");
            picked.className = "oo-review__line oo-review__line--picked";
            picked.append(this.labelled(this.labels.reviewPicked, miss.picked, miss.pickedImage));

            if (position === 0 || this.misses[position - 1].prompt !== miss.prompt) {
                const prompt = document.createElement("p");
                prompt.className = "oo-review__prompt";
                prompt.textContent = miss.prompt;
                item.append(prompt);
            }

            item.append(odd, picked);

            return item;
        });

        list.replaceChildren(...rows);
        list.hidden = rows.length === 0;
        empty.hidden = rows.length !== 0;
    }

    labelled(label, value, imageUrl = "") {
        const fragment = document.createDocumentFragment();
        const name = document.createElement("span");
        name.className = "oo-review__label";
        name.textContent = `${label}: `;
        const text = document.createElement("strong");
        text.textContent = value;

        if (imageUrl) {
            const image = document.createElement("img");
            image.className = "oo-review__image";
            image.src = imageUrl;
            image.alt = "";
            fragment.append(name, image, text);

            return fragment;
        }

        fragment.append(name, text);

        return fragment;
    }

    setRankStatus(message) {
        const status = document.querySelector("[data-rank-status]");
        if (status) status.textContent = message;
    }

    closeForm() {
        const form = document.querySelector("[data-rank-form]");
        if (!form) return;

        form.hidden = true;
        document.querySelector("[data-rank-status]")?.focus({ preventScroll: true });
    }

    async saveResult() {
        if (this.saving || this.saved) return;

        const input = document.querySelector("[data-rank-form] input[name='username']");
        const submit = document.querySelector("[data-rank-submit]");
        const username = (input?.value ?? "").trim();

        if (!this.boot.signedIn && username === "") {
            this.setRankStatus(this.labels.nameRequired || "");
            input?.focus();

            return;
        }

        this.saving = true;
        if (submit) submit.disabled = true;
        this.setRankStatus("");

        try {
            const response = await fetch(this.boot.resultUrl, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-CSRF-TOKEN": document.querySelector('meta[name="csrf-token"]')?.content ?? "",
                    "X-Requested-With": "XMLHttpRequest",
                },
                credentials: "same-origin",
                cache: "no-store",
                body: JSON.stringify({ username }),
            });
            const payload = await response.json().catch(() => null);

            if (response.ok && payload?.data) {
                this.applySaved(payload.data);

                return;
            }

            this.setRankStatus(this.failureMessage(response.status, payload));
        } catch {
            this.setRankStatus(this.labels.saveFailed || "");
        }

        this.saving = false;
        if (submit) submit.disabled = false;
    }

    failureMessage(status, payload) {
        if (status === 409) {
            this.saved = true;
            this.closeForm();

            return this.labels.alreadySaved || "";
        }

        if (status === 429) return this.labels.saveWait || "";
        if (status === 422 && typeof payload?.error === "string" && payload.error !== "") return this.labels.nameRefused || this.labels.saveFailed || "";

        return this.labels.saveFailed || "";
    }

    applySaved(data) {
        this.saved = true;
        this.saving = false;
        this.closeForm();
        this.applyServerDuration(Number(data.duration));

        if (data.ranked !== true) {
            this.setRankStatus(this.unrankedMessage(data.reason));

            return;
        }

        this.setRankStatus(data.updated ? this.labels.saved || "" : this.labels.keptBest || "");
        this.renderBoard(Array.isArray(data.rankings) ? data.rankings : [], data.personal_best ?? null);
    }

    unrankedMessage(reason) {
        if (reason === "no_correct_answer") return this.labels.reasonNoCorrect || "";
        if (reason === "too_fast" || reason === "answers_too_close") return this.labels.reasonTooFast || "";

        return this.labels.reasonNotRanked || "";
    }

    displayName(name) {
        return /^user-\d+$/i.test(name) ? this.labels.anonymous || "" : name;
    }

    renderBoard(rows, best) {
        const host = document.querySelector("[data-rank-board]");
        const bestNote = document.querySelector("[data-rank-best]");
        if (!host) return;

        const isOwn = (row) => best !== null && row.username === best.username && row.score === best.score && row.time === best.time;
        const table = document.createElement("table");
        table.className = "oo-table";

        const head = table.createTHead().insertRow();
        [this.labels.rank, this.labels.player, this.labels.scoreLabel, this.labels.timeLabel].forEach((label, column) => {
            const cell = document.createElement("th");
            cell.scope = "col";
            cell.className = column >= 2 ? "oo-table__num" : "";
            cell.textContent = label || "";
            head.appendChild(cell);
        });

        const body = table.createTBody();

        rows.forEach((row) => {
            const tr = body.insertRow();
            const own = isOwn(row);

            if (own) {
                tr.className = "is-own";
                tr.setAttribute("aria-current", "true");
            }

            const rank = tr.insertCell();
            rank.className = "oo-table__rank";
            rank.textContent = String(row.rank);

            const player = tr.insertCell();
            const name = document.createElement("span");
            name.className = "oo-table__name";
            name.textContent = this.displayName(String(row.username));
            player.appendChild(name);

            if (own) {
                const badge = document.createElement("span");
                badge.className = "oo-table__badge";
                badge.textContent = this.labels.you || "";
                player.appendChild(badge);
            }

            const score = tr.insertCell();
            score.className = "oo-table__num";
            score.textContent = String(row.score);

            const time = tr.insertCell();
            time.className = "oo-table__num";
            time.textContent = formatTime(Number(row.time) || 0);
        });

        host.replaceChildren(table);
        host.hidden = rows.length === 0;

        if (bestNote && best !== null) {
            const text = (this.labels.bestLine || "")
                .replace(":score", String(best.score))
                .replace(":time", formatTime(Number(best.time) || 0));
            bestNote.querySelector("span").textContent = text;
            bestNote.hidden = false;
        }
    }

    showResult() {
        const layer = byId("resultLayer");
        const dialog = byId("resultDialog");
        if (!layer || !dialog) return;

        homeCardRound.finish();
        byId("finalScore").textContent = `${this.score}/${this.questions.length}`;
        byId("finalTime").textContent = formatTime(this.elapsed);
        this.renderReview();

        document.querySelectorAll(".game-play-topbar, #stageWrapper, #viewCluster").forEach((node) => {
            node.inert = true;
        });

        layer.hidden = false;
        this.playSound("gameOver");
        trapDialogFocus(dialog, { initialFocus: "[data-initial-focus]" });
    }
}

document.addEventListener("DOMContentLoaded", () => {
    const boot = window.__ODD_ONE_OUT__ || {};

    new ViewControls(boot.homeUrl);
    new OddOneOutGame(boot);
});
