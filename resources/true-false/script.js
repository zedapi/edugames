        import { motionAllowed } from "../js/game-background/motion.js";
        import { isCsrfMismatch, sendWithCsrfRetry } from "../js/lib/csrf-session.js";
        import * as homeCardRound from "../js/lib/home-cards-play.js";
        import { goHomeOrBack } from "../js/lib/home-nav.js";
        import { TRUE_FALSE_HEIGHT_CAPS, heightCappedSizes } from "../js/lib/image-sizes.js";
        import { bindPressFeedback } from "../js/lib/press-feedback.js";
        import { createResultWindow } from "../js/lib/result-window.js";
        import { bindFullscreenSwitch, createSettingsCard } from "../js/lib/settings-card.js";
        import { createStars } from "./effects.js";
        import { roundPoints } from "./score.js";

        const SWIPE_AIM = 50;
        const TYPING_PLACES = 'input, textarea, select, [contenteditable], dialog, [role="dialog"]';

        class ZoomController {
            constructor(config = {}) {
                this.storageKey = "edugames:true-false:zoom";
                this.minZoom = config.minZoom || 60;
                this.maxZoom = config.maxZoom || 150;
                this.zoomStep = config.zoomStep || 10;
                // Storage is user-writable and outlives a range change, so the
                // restored level is clamped rather than trusted.
                this.zoomLevel = Math.min(
                    this.maxZoom,
                    Math.max(this.minZoom, this.loadZoom() || config.initialZoom || 100),
                );
                this.onChange = typeof config.onChange === "function" ? config.onChange : null;

                this.labelElement =
                    config.labelElement || document.getElementById("zoomLabel");
                this.zoomInBtn = document.getElementById("zoomInBtn");
                this.zoomOutBtn = document.getElementById("zoomOutBtn");

                this.init();
            }

            init() {
                this.setupEventListeners();
                this.updateZoomDisplay();
            }

            loadZoom() {
                try {
                    const saved = localStorage.getItem(this.storageKey);
                    return saved ? parseInt(saved, 10) : null;
                } catch (e) {
                    return null;
                }
            }

            saveZoom() {
                try {
                    localStorage.setItem(this.storageKey, this.zoomLevel);
                } catch (e) {}
            }

            setupEventListeners() {
                if (this.zoomInBtn) {
                    this.zoomInBtn.addEventListener("click", () => this.handleZoomIn());
                }

                if (this.zoomOutBtn) {
                    this.zoomOutBtn.addEventListener("click", () => this.handleZoomOut());
                }
            }

            handleZoomIn() {
                if (this.zoomLevel < this.maxZoom) {
                    this.zoomLevel = Math.min(this.zoomLevel + this.zoomStep, this.maxZoom);
                    this.updateZoomDisplay();
                    this.saveZoom();
                }
            }

            handleZoomOut() {
                if (this.zoomLevel > this.minZoom) {
                    this.zoomLevel = Math.max(this.zoomLevel - this.zoomStep, this.minZoom);
                    this.updateZoomDisplay();
                    this.saveZoom();
                }
            }

            updateZoomDisplay() {
                const scale = this.zoomLevel / 100;

                // The stage is counter-sized against this factor, so the scaled
                // board keeps fitting the viewport at every zoom level.
                document.documentElement.style.setProperty("--tf-zoom", String(scale));

                if (this.labelElement) {
                    this.labelElement.textContent = `${this.zoomLevel}%`;
                }

                this.updateButtonStates();

                if (this.onChange) {
                    this.onChange();
                }
            }

            updateButtonStates() {
                const isMaxZoom = this.zoomLevel >= this.maxZoom;
                const isMinZoom = this.zoomLevel <= this.minZoom;

                if (this.zoomInBtn) {
                    this.zoomInBtn.disabled = isMaxZoom;
                    this.zoomInBtn.style.opacity = isMaxZoom ? "0.5" : "1";
                    this.zoomInBtn.style.cursor = isMaxZoom ? "not-allowed" : "pointer";
                }

                if (this.zoomOutBtn) {
                    this.zoomOutBtn.disabled = isMinZoom;
                    this.zoomOutBtn.style.opacity = isMinZoom ? "0.5" : "1";
                    this.zoomOutBtn.style.cursor = isMinZoom ? "not-allowed" : "pointer";
                }
            }
        }

        class YesOrNoGame {
            constructor() {
                this.currentRound = 0;
                this.correctAnswers = 0;
                this.streak = 0;
                this.stars = createStars();
                this.preloaded = null;
                this.isProcessing = false;
                this.round = 0;
                this.pendingTimeout = null;
                this.zoomController = null;
                this.startTime = null;
                this.timerInterval = null;
                this.elapsedTime = 0;
                this.dragStartX = 0;
                this.dragStartY = 0;
                this.dragCurrentX = 0;
                this.dragCurrentY = 0;
                this.isDragging = false;
                this.mayScroll = false;
                this.resizeTimer = null;
                this.fitFrame = 0;
                this.textObserver = typeof ResizeObserver === "function"
                    ? new ResizeObserver((entries) => this.refitCards(entries))
                    : null;
                this.formulaObserver = typeof MutationObserver === "function"
                    ? new MutationObserver((records) => this.refitCards(records))
                    : null;
                this.navbarObserver = null;
                this.stageObserver = null;

                const boot = window.__TRUE_FALSE__ || {};
                this.boot = boot;
                const i18n = boot.i18n || {};
                this.labels = {
                    answerTrue: i18n.answerTrue || "True",
                    answerFalse: i18n.answerFalse || "False",
                    questionAlt: i18n.questionAlt || "Question",
                    imageUnavailable: i18n.imageUnavailable || "Image unavailable",
                    verdictRight: i18n.verdictRight || "Your answer is right",
                    verdictWrong: i18n.verdictWrong || "Your answer is wrong",
                    checkFailed: i18n.checkFailed || "Check failed. Try again.",
                    checkStale: i18n.checkStale || "This page is out of date. Reload it.",
                    roundOver: i18n.roundOver || "Round complete",
                    noCorrect: i18n.noCorrect || "Unfortunately, no correct answers were given",
                    streak: i18n.streak || ":count in a row!",
                };
                const soundBase = (boot.soundBase || "/assets/true-false/sound").replace(/\/+$/, "");

                this.introSound = new Audio(soundBase + "/intro.mp3");
                this.introSound.volume = 0.6;
                this.introSound.preload = "auto";

                this.moverSound = new Audio(soundBase + "/mover.mp3");
                this.moverSound.volume = 0.5;
                this.moverSound.preload = "auto";

                this.puntosSound = new Audio(soundBase + "/puntos.mp3");
                this.puntosSound.volume = 0.6;
                this.puntosSound.preload = "auto";

                this.falloSound = new Audio(soundBase + "/fallo.mp3");
                this.falloSound.volume = 0.6;
                this.falloSound.preload = "auto";

                this.config = {
                    questions: Array.isArray(boot.questions) ? boot.questions : [],
                };

                this.questions = this.shuffleQuestions(this.config.questions);

                this.init();
            }

            shuffleQuestions(questions) {
                const shuffled = questions.slice();
                for (let i = shuffled.length - 1; i > 0; i -= 1) {
                    const j = Math.floor(Math.random() * (i + 1));
                    [shuffled[i], shuffled[j]] = [shuffled[j], shuffled[i]];
                }
                return shuffled;
            }

            init() {
                this.observeNavbarHeight();
                this.observeStageHeight();
                this.initializeZoom();
                this.initializeControls();
                this.disableCopyPaste();
                this.playIntroSound();
                this.startTimer();
                this.loadQuestion();
                this.startHomeCardRound();
                document.fonts?.ready.then(() => this.scheduleContentFit());
            }

            startHomeCardRound() {
                if (this.questions.length > 0) {
                    homeCardRound.start();
                }
            }

            disableCopyPaste() {
                document.addEventListener("copy", (e) => {
                    e.preventDefault();
                    return false;
                });

                document.addEventListener("cut", (e) => {
                    e.preventDefault();
                    return false;
                });

                document.addEventListener("paste", (e) => {
                    e.preventDefault();
                    return false;
                });

                document.addEventListener("contextmenu", (e) => {
                    e.preventDefault();
                    return false;
                });

                document.addEventListener("selectstart", (e) => {
                    e.preventDefault();
                    return false;
                });

                document.addEventListener("dragstart", (e) => {
                    e.preventDefault();
                    return false;
                });

                document.addEventListener("keydown", (e) => {
                    if (
                        e.ctrlKey &&
                        (e.key === "c" ||
                            e.key === "x" ||
                            e.key === "v" ||
                            e.key === "a" ||
                            e.key === "u" ||
                            e.key === "s")
                    ) {
                        e.preventDefault();
                        return false;
                    }
                    if (e.key === "F12" || (e.ctrlKey && e.shiftKey && e.key === "I")) {
                        e.preventDefault();
                        return false;
                    }
                });
            }

            playIntroSound() {
                try {
                    this.introSound.play().catch(() => {});
                } catch (err) {}
            }

            playMoverSound() {
                try {
                    this.moverSound.currentTime = 0;
                    this.moverSound.play().catch((err) => {});
                } catch (err) {}
            }

            playPuntosSound() {
                try {
                    this.puntosSound.currentTime = 0;
                    this.puntosSound.play().catch((err) => {});
                } catch (err) {}
            }

            playFalloSound() {
                try {
                    this.falloSound.currentTime = 0;
                    this.falloSound.play().catch((err) => {});
                } catch (err) {}
            }

            startTimer() {
                this.startTime = Date.now();
                this.elapsedTime = 0;
                this.updateTimer();
                this.timerInterval = setInterval(() => {
                    this.updateTimer();
                }, 1000);
            }

            updateTimer() {
                if (this.startTime) {
                    this.elapsedTime = Math.floor((Date.now() - this.startTime) / 1000);
                    const minutes = Math.floor(this.elapsedTime / 60);
                    const seconds = this.elapsedTime % 60;
                    this.setRing("timeDisc", ((this.elapsedTime % 60) / 60) * 100);
                    const timerValue = document.getElementById("timerValue");
                    if (timerValue) {
                        timerValue.textContent = `${String(minutes).padStart(2, "0")}:${String(seconds).padStart(2, "0")}`;
                    }
                }
            }

            stopTimer() {
                if (this.timerInterval) {
                    clearInterval(this.timerInterval);
                    this.timerInterval = null;
                }
            }

            formatTime(seconds) {
                const minutes = Math.floor(seconds / 60);
                const secs = seconds % 60;
                return `${String(minutes).padStart(2, "0")}:${String(secs).padStart(2, "0")}`;
            }

            initializeZoom() {
                this.zoomController = new ZoomController({
                    initialZoom: 100,
                    minZoom: 60,
                    maxZoom: 150,
                    zoomStep: 10,
                    labelElement: document.getElementById("zoomLabel"),
                    onChange: () => this.scheduleContentFit(),
                });
            }

            scheduleContentFit() {
                window.cancelAnimationFrame(this.fitFrame);
                this.fitFrame = window.requestAnimationFrame(() => {
                    this.fitVisibleCardContents();
                });
            }

            // The bar is page chrome outside the scaled stage, so its measured
            // height is what the stage must subtract to stay inside the viewport.
            observeNavbarHeight() {
                const navbar = document.querySelector(".game-play-topbar");
                if (!navbar) return;

                const publish = () => {
                    const height = Math.round(navbar.getBoundingClientRect().height);
                    if (height > 0) {
                        document.documentElement.style.setProperty("--tf-navbar-block", `${height}px`);
                    }
                    this.scheduleContentFit();
                };

                publish();

                if (typeof ResizeObserver === "function") {
                    this.navbarObserver = new ResizeObserver(publish);
                    this.navbarObserver.observe(navbar);
                }
            }

            observeStageHeight() {
                const stage = document.getElementById("cardStack");
                if (!stage || typeof ResizeObserver !== "function") return;

                this.stageObserver = new ResizeObserver(() => this.scheduleContentFit());
                this.stageObserver.observe(stage);
            }

            initializeControls() {
                const homeBtn = document.getElementById("homeBtn");
                if (homeBtn) {
                    homeBtn.addEventListener("click", () => {
                        goHomeOrBack(this.boot.homeUrl);
                    });
                }

                this.settingsCard = createSettingsCard({
                    cluster: document.getElementById("viewCluster"),
                    toggle: document.getElementById("viewSettingsBtn"),
                    panel: document.getElementById("viewControls"),
                    keepsOpen: ".answer-btn",
                });
                bindFullscreenSwitch(document.getElementById("fullscreenBtn"));
                bindPressFeedback(document.querySelector(".tf-board"), ".answer-btn");
                const yesBtn = document.getElementById("yesBtn");
                const noBtn = document.getElementById("noBtn");
                if (yesBtn) yesBtn.onclick = () => this.handleAnswer(true);
                if (noBtn) noBtn.onclick = () => this.handleAnswer(false);
                this.resultWindow = createResultWindow(document.getElementById("resultWindow"), { confetti: true });

                document.getElementById("replayBtn")?.addEventListener("click", () => this.resetGame());
                document.getElementById("toGamesBtn")?.addEventListener("click", () => window.location.assign(this.boot.hubUrl));

                document.querySelector("[data-check-status-reload]")
                    ?.addEventListener("click", () => window.location.reload());

                document.querySelector(".tf-board")?.addEventListener("keydown", (e) => {
                    if (e.repeat && (e.key === "Enter" || e.key === " ") && e.target.closest(".answer-btn")) e.preventDefault();
                });

                document.addEventListener("keydown", (e) => {
                    if (e.repeat || this.isProcessing) return;
                    if (e.ctrlKey || e.altKey || e.metaKey) return;
                    if (this.resultWindow?.isOpen) return;
                    if (e.target?.closest?.(TYPING_PLACES)) return;
                    if (this.settingsCard?.isOpen && document.getElementById("viewCluster")?.contains(e.target)) return;

                    if (e.key === "ArrowLeft" || e.key === "a" || e.key === "A") {
                        this.handleAnswer(false);
                    } else if (e.key === "ArrowRight" || e.key === "d" || e.key === "D") {
                        this.handleAnswer(true);
                    }
                });

                window.addEventListener("resize", () => {
                    window.clearTimeout(this.resizeTimer);
                    this.resizeTimer = window.setTimeout(() => {
                        this.fitVisibleCardContents();
                    }, 60);
                });
            }

            handleDragStart(e) {
                if (this.isProcessing) return;

                const touch = !e.type.includes("mouse");
                this.mayScroll = touch && e.target.closest(".question-content.is-scrollable") !== null;
                this.isDragging = true;
                const clientX = touch ? e.touches[0].clientX : e.clientX;
                const clientY = e.type.includes("mouse") ? e.clientY : e.touches[0].clientY;

                this.dragStartX = clientX;
                this.dragStartY = clientY;
                this.dragCurrentX = clientX;
                this.dragCurrentY = clientY;

                const questionCard = document.getElementById("questionCard");
                if (questionCard) {
                    questionCard.classList.add("dragging");
                    questionCard.style.transition = "none";
                    questionCard.classList.remove(
                        "is-answered",
                        "is-correct",
                        "is-wrong",
                        "swipe-left",
                        "swipe-right",
                    );
                }

                if (!this.mayScroll) {
                    this.playMoverSound();
                }
            }

            handleDragMove(e) {
                if (!this.isDragging || this.isProcessing) return;

                const clientX = e.type.includes("mouse") ? e.clientX : e.touches[0].clientX;
                const clientY = e.type.includes("mouse") ? e.clientY : e.touches[0].clientY;

                if (this.mayScroll) {
                    const moved = Math.abs(clientX - this.dragStartX) - Math.abs(clientY - this.dragStartY);

                    if (clientX === this.dragStartX && clientY === this.dragStartY) return;

                    if (moved <= 0) {
                        this.handleDragEnd(e);
                        return;
                    }

                    this.mayScroll = false;
                    this.playMoverSound();
                }

                e.preventDefault();

                this.dragCurrentX = clientX;
                this.dragCurrentY = clientY;

                const deltaX = this.dragCurrentX - this.dragStartX;
                const questionCard = document.getElementById("questionCard");

                if (questionCard) {
                    questionCard.style.transition = "none";
                    questionCard.style.translate = `${deltaX}px 0`;
                    questionCard.style.rotate = `${deltaX / 40}deg`;
                }

                this.aim(Math.abs(this.swipe()) > SWIPE_AIM ? deltaX > 0 : null);
            }

            swipe() {
                const deltaX = this.dragCurrentX - this.dragStartX;

                return Math.abs(deltaX) > Math.abs(this.dragCurrentY - this.dragStartY) ? deltaX : 0;
            }

            aim(choice) {
                document.getElementById("yesBtn")?.classList.toggle("is-aimed", choice === true);
                document.getElementById("noBtn")?.classList.toggle("is-aimed", choice === false);
            }

            returnCard(card) {
                card.style.transition = "translate 0.2s ease-out, rotate 0.2s ease-out";
                card.style.translate = "";
                card.style.rotate = "";
            }

            handleDragEnd(e) {
                if (!this.isDragging || this.isProcessing) return;

                this.isDragging = false;
                const deltaX = this.swipe();
                const questionCard = document.getElementById("questionCard");

                if (questionCard) {
                    questionCard.classList.remove("dragging");
                }

                this.aim(null);

                const threshold = 150;

                if (Math.abs(deltaX) > threshold) {
                    if (deltaX > 0) {
                        this.handleSwipe("right");
                    } else {
                        this.handleSwipe("left");
                    }
                } else if (questionCard) {
                    this.returnCard(questionCard);
                    setTimeout(() => {
                        if (questionCard && questionCard.style) {
                            questionCard.style.transition = "none";
                        }
                    }, 200);
                }
            }

            showVerdict(card, isCorrect) {
                const badge = document.createElement("span");
                const icon = document.querySelector(isCorrect ? "#yesBtn svg" : "#noBtn svg");
                const status = document.getElementById("answerVerdict");

                badge.className = "tf-verdict";
                badge.setAttribute("aria-hidden", "true");
                if (icon) badge.append(icon.cloneNode(true));
                card.append(badge);
                if (status) status.textContent = isCorrect ? this.labels.verdictRight : this.labels.verdictWrong;
            }

            handleSwipe(direction) {
                this.handleAnswer(direction === "right");
            }

            loadQuestion() {
                const total = this.questions.length;

                this.setRing("roundDisc", total > 0 ? (this.currentRound / total) * 100 : 0);

                if (this.currentRound >= total) {
                    this.endGame();
                    return;
                }

                const currentRoundEl = document.getElementById("currentRound");
                const totalRoundsEl = document.getElementById("totalRounds");

                if (currentRoundEl) {
                    currentRoundEl.textContent = this.currentRound + 1;
                }

                if (totalRoundsEl) {
                    totalRoundsEl.textContent = total;
                }

                const verdict = document.getElementById("answerVerdict");
                if (verdict) verdict.textContent = "";

                this.renderCards();
            }

            refitCards(changes) {
                window.requestAnimationFrame(() => {
                    new Set(changes.map(({ target }) => target.closest?.(".question-card")))
                        .forEach((card) => this.fitCardContent(card));
                });
            }

            fitVisibleCardContents() {
                document.querySelectorAll(".question-card").forEach((card) => {
                    this.fitCardContent(card);
                });
            }

            stageSize() {
                const stage = document.querySelector(".game-container");

                return {
                    width: stage?.clientWidth || window.innerWidth,
                    height: stage?.clientHeight || window.innerHeight,
                };
            }

            startFontSize(length, picture) {
                const stage = this.stageSize();
                let size = length < 22 ? 56 : length < 40 ? 46 : 38;

                if (stage.width < 820) size *= 0.72;
                else if (stage.width < 1100) size *= 0.86;
                else if (stage.width > 1500 && stage.height > 860) size *= 1.3;
                if (stage.height < 460) size *= 0.72;
                if (picture) size *= 0.78;

                return Math.round(size);
            }

            overflows(content) {
                return content.scrollHeight - content.clientHeight > 1 || content.scrollWidth - content.clientWidth > 1;
            }

            fitCardContent(card) {
                const content = card?.querySelector(".question-content");
                if (!content || !card.isConnected) return;

                const scrolled = content.scrollTop;
                content.classList.remove("is-scrollable");

                if (content.classList.contains("question-content--image")) {
                    this.fitPicture(card, content);
                } else {
                    this.fitText(card, content);
                }

                if (this.overflows(content)) {
                    content.classList.add("is-scrollable");
                }

                content.scrollTop = scrolled;
                this.placeUnderPlate(card);
            }

            fitText(card, content) {
                const minFontSize = window.innerWidth <= 480 ? 18 : window.innerWidth <= 768 ? 20 : 22;
                let fontSize = Math.max(minFontSize, this.startFontSize(Number(card.dataset.length), false));

                content.style.whiteSpace = "";
                content.style.fontSize = `${fontSize}px`;

                while (this.overflows(content) && fontSize > minFontSize) {
                    fontSize -= 1;
                    content.style.fontSize = `${fontSize}px`;
                }

                if (Number(card.dataset.length) < 22) {
                    this.fitOneLine(content, fontSize, Math.max(minFontSize, Math.ceil(fontSize * 0.75)));
                }
            }

            fitOneLine(content, startSize, minFontSize) {
                content.style.whiteSpace = "nowrap";

                for (let fontSize = startSize; fontSize >= minFontSize; fontSize -= 1) {
                    content.style.fontSize = `${fontSize}px`;
                    if (!this.overflows(content)) return;
                }

                content.style.whiteSpace = "";
                content.style.fontSize = `${startSize}px`;
            }

            pictureBox(card, content, image) {
                const naturalWidth = Number(card.dataset.width) || image.naturalWidth;
                const naturalHeight = Number(card.dataset.height) || image.naturalHeight;

                if (!(naturalWidth > 0) || !(naturalHeight > 0)) return null;

                const stack = document.getElementById("cardStack");
                const stage = this.stageSize();
                const padding = window.getComputedStyle(card.querySelector(".question-content-wrapper"));
                const room = stack.clientHeight - parseFloat(window.getComputedStyle(stack).paddingBottom)
                    - parseFloat(padding.paddingTop) - parseFloat(padding.paddingBottom);
                const width = Math.min(stack.clientWidth, stage.width > 1500 ? 1000 : 760)
                    - parseFloat(padding.paddingLeft) - parseFloat(padding.paddingRight);
                const ratio = naturalWidth / naturalHeight;
                const side = content.querySelector(".question-caption") !== null
                    && stage.width > 820 && (room < 390 || ratio < 0.83);

                content.classList.toggle("question-content--side", side);

                const beside = side ? width - parseFloat(window.getComputedStyle(content).columnGap) - 200 : width;
                const cap = TRUE_FALSE_HEIGHT_CAPS
                    .find(({ maxViewport }) => maxViewport === null || window.innerWidth <= maxViewport).height;
                const ideal = Math.max(1, Math.min(room, cap, (naturalWidth * 1.5) / ratio, beside / ratio));
                const small = window.innerWidth <= 640 || window.innerHeight < 480;
                const floor = Math.min(ideal, room < 250 ? 40 : small ? 56 : 96);

                return { ratio, ideal, floor, preferred: Math.max(floor, Math.min(ideal, room * 0.5)) };
            }

            fitPicture(card, content) {
                const image = content.querySelector("img");
                const caption = content.querySelector(".question-caption");
                const box = image ? this.pictureBox(card, content, image) : null;
                let height = box?.ideal ?? 0;

                const resize = (next) => {
                    if (!box) return;

                    height = next;
                    image.style.height = `${height.toFixed(2)}px`;
                    image.style.width = `${(height * box.ratio).toFixed(2)}px`;
                };
                const shrinkPicture = (least) => {
                    const over = content.scrollHeight - content.clientHeight;

                    if (box && over > 1 && height > least) {
                        resize(Math.max(least, height - over));
                    }
                };

                let fontSize = 0;
                let minFontSize = 0;

                if (caption) {
                    minFontSize = parseFloat(window.getComputedStyle(caption).getPropertyValue("--tf-caption-min"));
                    fontSize = Math.max(minFontSize, this.startFontSize(Number(card.dataset.length), true));
                    caption.style.fontSize = `${fontSize}px`;
                }

                resize(height);
                shrinkPicture(box?.preferred);

                while (caption && this.overflows(content) && fontSize > minFontSize) {
                    fontSize -= 1;
                    caption.style.fontSize = `${fontSize}px`;
                    resize(box?.ideal);
                    shrinkPicture(box?.preferred);
                }

                shrinkPicture(box?.floor);
            }

            placeUnderPlate(card) {
                const stack = document.getElementById("cardStack");
                const under = stack?.querySelector(".tf-under");
                if (!under) return;

                const bottom = card.offsetTop + card.offsetHeight;
                under.hidden = stack.clientHeight - bottom < 12;
                under.style.top = `${bottom - 40}px`;
                under.style.width = `${Math.min(400, card.offsetWidth * 0.84)}px`;
            }

            applySources(image, question) {
                const imageSizes = heightCappedSizes(question.content_width, question.content_height, TRUE_FALSE_HEIGHT_CAPS);

                if (question.content_srcset && imageSizes !== "") {
                    image.sizes = imageSizes;
                    image.srcset = question.content_srcset;
                }

                image.src = question.content;
            }

            preloadNext() {
                const next = this.questions[this.currentRound + 1];

                if (!next || next.type === "text" || next.image_unavailable || typeof Image !== "function") return;

                this.preloaded = new Image();
                this.applySources(this.preloaded, next);
            }

            unavailableNote() {
                const note = document.createElement("div");
                note.className = "question-image-unavailable";
                note.setAttribute("role", "status");
                note.textContent = this.labels.imageUnavailable || "";

                return note;
            }

            appendCaption(content, text) {
                if (!text) return;

                const caption = document.createElement("div");
                caption.className = "question-caption";
                if (window.QuizMathJax && window.QuizMathJax.renderRichText) {
                    window.QuizMathJax.renderRichText(caption, text, { displayAuto: false });
                } else {
                    caption.textContent = text;
                }
                content.appendChild(caption);
                this.textObserver?.observe(caption);
            }

            renderCards() {
                const cardStack = document.getElementById("cardStack");
                if (!cardStack) return;

                cardStack.innerHTML = "";
                this.textObserver?.disconnect();
                this.formulaObserver?.disconnect();

                const question = this.questions[this.currentRound];
                const card = document.createElement("div");
                card.className = "question-card";
                card.id = "questionCard";

                const contentWrapper = document.createElement("div");
                contentWrapper.className = "question-content-wrapper";

                const content = document.createElement("div");
                content.className = "question-content";

                const picture = question.type !== "text";
                card.classList.toggle("has-picture", picture);
                card.dataset.length = String(String((picture ? question.caption : question.content) ?? "").length);
                card.dataset.width = String((picture && question.content_width) || "");
                card.dataset.height = String((picture && question.content_height) || "");

                const fillContent = () => {
                    if (question.type === "text") {
                        if (window.QuizMathJax && window.QuizMathJax.renderRichText) {
                            window.QuizMathJax.renderRichText(content, question.content, { displayAuto: true });
                        } else {
                            content.textContent = question.content;
                        }
                    } else if (question.image_unavailable) {
                        content.classList.add("question-content--image");
                        content.appendChild(this.unavailableNote());
                        this.appendCaption(content, question.caption);
                    } else {
                        content.classList.add("question-content--image");
                        const img = document.createElement("img");
                        img.addEventListener("load", () => this.fitCardContent(card));
                        img.addEventListener("error", () => {
                            img.replaceWith(this.unavailableNote());
                            content.classList.remove("question-content--side");
                            this.fitCardContent(card);
                        });
                        this.applySources(img, question);
                        img.alt = this.labels.questionAlt;
                        content.appendChild(img);
                        this.appendCaption(content, question.caption);
                    }
                };

                fillContent();

                this.textObserver?.observe(content);
                this.formulaObserver?.observe(content, { childList: true, characterData: true, subtree: true });

                contentWrapper.appendChild(content);
                card.appendChild(contentWrapper);

                if (this.currentRound + 1 < this.questions.length) {
                    const under = document.createElement("div");
                    under.className = "tf-under";
                    under.setAttribute("aria-hidden", "true");
                    under.hidden = true;
                    cardStack.appendChild(under);
                }

                cardStack.appendChild(card);

                for (const [type, handler] of [
                    ["mousedown", "handleDragStart"],
                    ["mousemove", "handleDragMove"],
                    ["mouseup", "handleDragEnd"],
                    ["mouseleave", "handleDragEnd"],
                    ["touchstart", "handleDragStart"],
                    ["touchmove", "handleDragMove"],
                    ["touchend", "handleDragEnd"],
                    ["touchcancel", "handleDragEnd"],
                ]) {
                    card.addEventListener(type, (e) => this[handler](e), { passive: false });
                }

                this.preloadNext();

                requestAnimationFrame(() => {
                    this.fitVisibleCardContents();
                });
            }

            clearCheckStatus() {
                clearTimeout(this.checkStatusTimer);

                const el = document.getElementById("checkStatus");
                if (!el) return;

                el.hidden = true;
                (el.querySelector("[data-check-status-text]") || el).textContent = "";
            }

            announceCheckFailure(closed = false) {
                const el = document.getElementById("checkStatus");
                if (!el) return;

                const text = el.querySelector("[data-check-status-text]") || el;
                const reload = el.querySelector("[data-check-status-reload]");

                if (reload) reload.hidden = !closed;

                // The region has to be present and unhidden before its text
                // changes, or screen readers skip the announcement entirely.
                el.hidden = false;
                requestAnimationFrame(() => {
                    text.textContent = closed ? this.labels.checkStale : this.labels.checkFailed;
                });

                clearTimeout(this.checkStatusTimer);
                if (!closed) {
                    this.checkStatusTimer = setTimeout(() => {
                        el.hidden = true;
                    }, 2500);
                }
            }

            /**
             * The statement payload carries no answer, so the verdict comes from
             * the server. Returns null when the check could not be completed.
             */
            async gradeAnswer(question, userChoice) {
                const url = this.boot.checkUrl;
                const questionId = Number(question && question.id);

                if (!url || !Number.isFinite(questionId)) return null;

                try {
                    const { response, csrfMismatch } = await sendWithCsrfRetry(async (token) => {
                        const response = await fetch(url, {
                            method: "POST",
                            headers: {
                                "Content-Type": "application/json",
                                Accept: "application/json",
                                "X-CSRF-TOKEN":
                                    token || (document.querySelector('meta[name="csrf-token"]')?.content ?? ""),
                                "X-Requested-With": "XMLHttpRequest",
                            },
                            credentials: "same-origin",
                            cache: "no-store",
                            body: JSON.stringify({
                                question_id: questionId,
                                answer: userChoice,
                                ...(this.boot.statementDay ? { statement_day: this.boot.statementDay } : {}),
                            }),
                        });

                        return { response, csrfMismatch: isCsrfMismatch(response) };
                    });

                    if (csrfMismatch) return "closed";

                    if (response.status === 409) {
                        const refusal = await response.json().catch(() => null);

                        if (refusal?.code === "statement_day_closed") return "closed";

                        // 409 means this statement was already graded in the current pass.
                        // Freezing the card would strand the player, so the round advances
                        // without a verdict instead.
                        return "stale";
                    }

                    if (!response.ok) return null;

                    const payload = await response.json();

                    return Boolean(payload?.data?.correct);
                } catch {
                    return null;
                }
            }

            async restartPass() {
                const url = this.boot.restartUrl;

                if (!url) return;

                try {
                    await fetch(url, {
                        method: "POST",
                        headers: {
                            Accept: "application/json",
                            "X-CSRF-TOKEN":
                                document.querySelector('meta[name="csrf-token"]')?.content ?? "",
                            "X-Requested-With": "XMLHttpRequest",
                        },
                        credentials: "same-origin",
                        cache: "no-store",
                    });
                } catch {
                    // A failed restart only costs the player the stale-pass skip path.
                }
            }

            async handleAnswer(userAnswer) {
                if (this.isProcessing || !this.questions[this.currentRound]) return;

                this.isProcessing = true;
                this.isDragging = false;

                const round = this.round;
                const question = this.questions[this.currentRound];
                const userChoice = Boolean(userAnswer);

                const questionCard = document.getElementById("questionCard");
                const yesBtn = document.getElementById("yesBtn");
                const noBtn = document.getElementById("noBtn");

                if (!questionCard) {
                    this.isProcessing = false;

                    return;
                }

                // Started before the DOM work below so the round trip overlaps it.
                const verdict = this.gradeAnswer(question, userChoice);

                this.clearCheckStatus();

                const pressed = [yesBtn, noBtn].find((button) => button && button === document.activeElement && button.matches(":focus-visible"));
                const giveFocusBack = () => {
                    if (document.activeElement === document.body) pressed?.focus({ preventScroll: true });
                };

                if (yesBtn) yesBtn.disabled = true;
                if (noBtn) noBtn.disabled = true;

                // Grading is server-side, so nothing may move until it answers.
                // The chosen button carries the wait, otherwise the tap reads as
                // ignored for the whole round trip.
                const pendingBtn = userChoice ? yesBtn : noBtn;
                if (pendingBtn) pendingBtn.classList.add("is-pending");

                questionCard.style.transition = "none";
                questionCard.classList.remove("dragging");
                this.aim(null);

                const isCorrect = await verdict;

                if (pendingBtn) pendingBtn.classList.remove("is-pending");

                if (round !== this.round) {
                    return;
                }

                if (isCorrect === null || isCorrect === "closed") {
                    questionCard.classList.remove("is-answered", "is-correct", "is-wrong");
                    // A drag that reached the threshold left the card off-centre;
                    // without this the unresolved round keeps it there.
                    this.returnCard(questionCard);

                    if (yesBtn) yesBtn.disabled = false;
                    if (noBtn) noBtn.disabled = false;
                    giveFocusBack();

                    this.isProcessing = false;
                    this.announceCheckFailure(isCorrect === "closed");

                    return;
                }

                if (isCorrect === "stale") {
                    if (yesBtn) yesBtn.disabled = false;
                    if (noBtn) noBtn.disabled = false;
                    giveFocusBack();

                    this.streak = 0;
                    this.showStreak();
                    this.currentRound++;
                    this.isProcessing = false;
                    this.loadQuestion();

                    return;
                }

                pendingBtn?.classList.add("is-chosen");

                if (isCorrect) {
                    const before = this.points();
                    this.correctAnswers++;
                    this.streak++;
                    this.updateScore();
                    this.showGain(this.points() - before);
                    this.playPuntosSound();
                    if (pendingBtn && motionAllowed()) {
                        this.stars.burst(pendingBtn.querySelector(".answer-btn__disc") ?? pendingBtn);
                    }
                } else {
                    this.streak = 0;
                    this.playFalloSound();
                }

                this.showStreak();
                this.showVerdict(questionCard, isCorrect);

                // One class set drives the whole exit: the tint runs on the card's
                // overlay layer and the swipe on the card, both from CSS, so the
                // two paths stay identical apart from their colour.
                questionCard.classList.add(
                    isCorrect ? "is-correct" : "is-wrong",
                    userChoice ? "swipe-right" : "swipe-left",
                    "is-answered",
                );

                let settled = false;
                let fallbackTimer = 0;

                const settle = () => {
                    if (settled) return;
                    settled = true;

                    questionCard.removeEventListener("animationend", onAnimationEnd);
                    window.clearTimeout(fallbackTimer);

                    if (this.pendingTimeout === fallbackTimer) {
                        this.pendingTimeout = null;
                    }

                    if (round !== this.round) {
                        return;
                    }

                    this.currentRound++;
                    this.isProcessing = false;

                    if (yesBtn) yesBtn.disabled = false;
                    if (noBtn) noBtn.disabled = false;
                    pendingBtn?.classList.remove("is-chosen");
                    giveFocusBack();

                    this.loadQuestion();
                };

                const onAnimationEnd = (event) => {
                    if (event.target !== questionCard || event.animationName !== "tfSwipeOut") {
                        return;
                    }

                    settle();
                };

                questionCard.addEventListener("animationend", onAnimationEnd);
                // Fallback for a browser that never delivers the event; resetGame()
                // clears this handle, so a replay still cancels the round.
                fallbackTimer = window.setTimeout(settle, 1200);
                this.pendingTimeout = fallbackTimer;
            }

            points() {
                return roundPoints(this.correctAnswers, this.questions.length);
            }

            setRing(discId, percent) {
                document.getElementById(discId)?.style.setProperty("--o", String(100 - Math.max(0, Math.min(100, percent))));
            }

            updateScore() {
                const scoreValueMini = document.getElementById("scoreValueMini");
                if (scoreValueMini) {
                    scoreValueMini.textContent = String(this.points());
                }

                this.setRing("scoreDisc", this.points());
            }

            showGain(gain) {
                const disc = document.getElementById("scoreDisc");
                const chip = document.getElementById("scoreGain");
                if (!disc || !chip) return;

                chip.textContent = `+${gain}`;
                disc.classList.remove("pop");
                void disc.offsetWidth;
                disc.classList.add("pop");
            }

            showStreak() {
                const chip = document.getElementById("streakChip");
                if (!chip) return;

                const shown = this.streak >= 3;
                chip.hidden = !shown;
                chip.textContent = shown ? this.labels.streak.replace(":count", String(this.streak)) : "";
            }

            endGame() {
                homeCardRound.finish();
                this.stopTimer();
                const total = this.questions.length;
                setTimeout(() => {
                    const won = this.correctAnswers > 0;
                    const points = this.points();

                    this.settingsCard?.setOpen(false);
                    this.resultWindow?.open({
                        tone: won ? "won" : "lost",
                        title: this.labels.roundOver,
                        message: won ? "" : this.labels.noCorrect,
                        score: String(points),
                        confetti: points >= 60 && motionAllowed(),
                        facts: {
                            time: this.formatTime(this.elapsedTime),
                            correct: `${this.correctAnswers}/${total}`,
                        },
                    });
                }, 500);
            }

            async resetGame() {
                homeCardRound.stop();
                this.round += 1;
                if (this.pendingTimeout) {
                    clearTimeout(this.pendingTimeout);
                    this.pendingTimeout = null;
                }
                this.currentRound = 0;
                this.correctAnswers = 0;
                this.streak = 0;
                this.stars.clear();
                this.showStreak();
                this.aim(null);
                document.getElementById("scoreDisc")?.classList.remove("pop");
                document.getElementById("yesBtn")?.classList.remove("is-chosen");
                document.getElementById("noBtn")?.classList.remove("is-chosen");
                this.isProcessing = true;
                this.questions = this.shuffleQuestions(this.config.questions);
                this.stopTimer();

                this.resultWindow?.close();

                this.updateScore();

                // A replay is a new pass: without this the first already-answered
                // statement is refused and the board cannot advance.
                const round = this.round;
                await this.restartPass();

                if (round !== this.round) {
                    return;
                }

                this.isProcessing = false;
                this.startTimer();
                this.playIntroSound();
                this.loadQuestion();
                this.startHomeCardRound();
            }
        }

        document.addEventListener("DOMContentLoaded", () => {
            new YesOrNoGame();
        });
