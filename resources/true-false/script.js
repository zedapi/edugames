        import { isCsrfMismatch, sendWithCsrfRetry } from "../js/lib/csrf-session.js";
        import * as homeCardRound from "../js/lib/home-cards-play.js";
        import { goHomeOrBack } from "../js/lib/home-nav.js";
        import { TRUE_FALSE_HEIGHT_CAPS, heightCappedSizes } from "../js/lib/image-sizes.js";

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
                const fullscreenBtn = document.getElementById("fullscreenBtn");
                const cluster = document.getElementById("viewCluster");
                const settingsBtn = document.getElementById("viewSettingsBtn");
                const panel = document.getElementById("viewControls");

                if (cluster && settingsBtn && panel) {
                    let isOpen = false;
                    let hideTimer = null;

                    const setOpen = (open) => {
                        isOpen = open;
                        window.clearTimeout(hideTimer);
                        settingsBtn.setAttribute("aria-expanded", open ? "true" : "false");
                        panel.setAttribute("aria-hidden", open ? "false" : "true");

                        if (open) {
                            panel.hidden = false;
                            /* The first frame latches the collapsed styles, so the reveal animates. */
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

                document.addEventListener("fullscreenchange", () => this.syncFullscreenButton());
                this.syncFullscreenButton();

                if (this.zoomInBtn) {
                    this.zoomInBtn.addEventListener("click", () => this.handleZoomIn());
                }

                if (this.zoomOutBtn) {
                    this.zoomOutBtn.addEventListener("click", () => this.handleZoomOut());
                }

                if (fullscreenBtn) {
                    fullscreenBtn.addEventListener("click", () => this.toggleFullscreen());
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

            syncFullscreenButton() {
                const button = document.getElementById("fullscreenBtn");
                if (!button) return;

                button.dataset.fullscreenState = document.fullscreenElement ? "exit" : "enter";
            }

            toggleFullscreen() {
                if (!document.fullscreenElement) {
                    document.documentElement.requestFullscreen().catch(() => {});

                    return;
                }

                if (document.exitFullscreen) {
                    document.exitFullscreen().catch(() => {});
                }
            }

        }

        class YesOrNoGame {
            constructor() {
                this.currentRound = 0;
                this.score = 0;
                this.correctAnswers = 0;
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
                    ? new ResizeObserver((entries) => window.requestAnimationFrame(() => {
                        entries.forEach(({ target }) => this.fitCardContent(target.closest(".question-card")));
                    }))
                    : null;
                this.navbarObserver = null;
                this.stageObserver = null;
                this.iconTemplates = new Map(
                    [...document.querySelectorAll("[data-icon-template]")]
                        .map((template) => [template.dataset.iconTemplate, template]),
                );

                const boot = window.__TRUE_FALSE__ || {};
                this.boot = boot;
                const i18n = boot.i18n || {};
                this.labels = {
                    answerTrue: i18n.answerTrue || "True",
                    answerFalse: i18n.answerFalse || "False",
                    questionAlt: i18n.questionAlt || "Question",
                    imageUnavailable: i18n.imageUnavailable || "Image unavailable",
                    checkFailed: i18n.checkFailed || "Check failed. Try again.",
                    checkStale: i18n.checkStale || "This page is out of date. Reload it.",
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
                    pointsPerCorrect: 10000,
                    questions: Array.isArray(boot.questions) ? boot.questions : [],
                };

                this.questions = this.shuffleQuestions(this.config.questions);

                this.init();
            }

            icon(name) {
                const template = this.iconTemplates.get(name);

                return template ? template.content.cloneNode(true) : document.createDocumentFragment();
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
                const replayBtn = document.getElementById("replayBtn");

                if (homeBtn) {
                    homeBtn.addEventListener("click", () => {
                        goHomeOrBack(this.boot.homeUrl);
                    });
                }

                if (replayBtn) {
                    replayBtn.addEventListener("click", () => this.resetGame());
                }

                const gameOverReplayBtn = document.getElementById("gameOverReplayBtn");
                if (gameOverReplayBtn) {
                    gameOverReplayBtn.addEventListener("click", () => this.resetGame());
                }

                document.querySelector("[data-check-status-reload]")
                    ?.addEventListener("click", () => window.location.reload());

                document.addEventListener("keydown", (e) => {
                    if (this.isProcessing) return;
                    const overlay = document.getElementById("overlay");
                    if (overlay && overlay.classList.contains("active")) return;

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

                if (e.target.closest(".button-container")) {
                    return;
                }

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
                const deltaY = this.dragCurrentY - this.dragStartY;
                const rotation = deltaX / 15;

                const questionCard = document.getElementById("questionCard");
                const leftIndicator = document.getElementById("swipeIndicatorLeft");
                const rightIndicator = document.getElementById("swipeIndicatorRight");

                if (questionCard) {
                    questionCard.style.transition = "none";
                    questionCard.style.transform = `translate(-50%, -50%) translateX(${deltaX}px) translateY(${deltaY}px) rotate(${rotation}deg)`;
                }

                if (leftIndicator && rightIndicator) {
                    const swipeThreshold = 50;

                    if (deltaX < -swipeThreshold) {
                        leftIndicator.style.opacity = Math.min(Math.abs(deltaX) / 150, 1);
                        rightIndicator.style.opacity = 0;
                    } else if (deltaX > swipeThreshold) {
                        rightIndicator.style.opacity = Math.min(deltaX / 150, 1);
                        leftIndicator.style.opacity = 0;
                    } else {
                        leftIndicator.style.opacity = 0;
                        rightIndicator.style.opacity = 0;
                    }
                }
            }

            handleDragEnd(e) {
                if (!this.isDragging || this.isProcessing) return;

                this.isDragging = false;
                const deltaX = this.dragCurrentX - this.dragStartX;
                const questionCard = document.getElementById("questionCard");
                const leftIndicator = document.getElementById("swipeIndicatorLeft");
                const rightIndicator = document.getElementById("swipeIndicatorRight");

                if (questionCard) {
                    questionCard.classList.remove("dragging");
                }

                const threshold = 150;

                if (Math.abs(deltaX) > threshold) {
                    if (deltaX > 0) {
                        this.handleSwipe("right");
                    } else {
                        this.handleSwipe("left");
                    }
                } else {
                    if (leftIndicator) leftIndicator.style.opacity = 0;
                    if (rightIndicator) rightIndicator.style.opacity = 0;

                    if (questionCard) {
                        questionCard.style.transition = "transform 0.2s ease-out";
                        questionCard.style.transform = "translate(-50%, -50%)";
                        setTimeout(() => {
                            if (questionCard && questionCard.style) {
                                questionCard.style.transition = "none";
                            }
                        }, 200);
                    }
                }
            }

            handleSwipe(direction) {
                this.handleAnswer(direction === "right");
            }

            loadQuestion() {
                if (this.currentRound >= this.questions.length) {
                    if (this.correctAnswers === 0) {
                        this.gameOver();
                    } else {
                        this.endGame();
                    }
                    return;
                }

                const currentRoundEl = document.getElementById("currentRound");
                const totalRoundsEl = document.getElementById("totalRounds");

                if (currentRoundEl) {
                    currentRoundEl.textContent = this.currentRound + 1;
                }

                if (totalRoundsEl) {
                    totalRoundsEl.textContent = this.questions.length;
                }

                this.renderCards();
            }

            fitVisibleCardContents() {
                document.querySelectorAll(".question-card").forEach((card) => {
                    this.fitCardContent(card);
                });
            }

            fitCardContent(card) {
                if (!card) return;

                const wrapper = card.querySelector(".question-content-wrapper");
                const content = card.querySelector(".question-content");
                if (!wrapper || !content) return;

                content.classList.remove("is-scrollable");

                if (content.classList.contains("question-content--image")) {
                    this.fitCaption(content);
                    return;
                }

                content.style.fontSize = "";

                const { paddingTop, paddingBottom } = window.getComputedStyle(wrapper);
                const room = wrapper.clientHeight - Math.abs(parseFloat(paddingTop) - parseFloat(paddingBottom));
                const minFontSize = window.innerWidth <= 480 ? 18 : window.innerWidth <= 768 ? 20 : 22;
                let fontSize = parseFloat(window.getComputedStyle(content).fontSize);

                while (
                    (content.scrollHeight > room || content.scrollWidth > wrapper.clientWidth) &&
                    fontSize > minFontSize
                ) {
                    fontSize -= 1;
                    content.style.fontSize = `${fontSize}px`;
                }

                if (content.scrollHeight > room || content.scrollWidth > wrapper.clientWidth) {
                    content.classList.add("is-scrollable");
                }
            }

            fitCaption(content) {
                const caption = content.querySelector(".question-caption");
                if (!caption) return;

                caption.style.fontSize = "";
                const styles = window.getComputedStyle(caption);
                const minFontSize = parseFloat(styles.getPropertyValue("--tf-caption-min"));
                let fontSize = parseFloat(styles.fontSize);

                while (content.scrollHeight > content.clientHeight && fontSize > minFontSize) {
                    fontSize -= 1;
                    caption.style.fontSize = `${fontSize}px`;
                }

                if (content.scrollHeight > content.clientHeight) {
                    content.classList.add("is-scrollable");
                }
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

                for (let i = 0; i < 3; i++) {
                    const questionIndex = this.currentRound + i;
                    if (questionIndex >= this.questions.length) break;

                    const question = this.questions[questionIndex];
                    const card = document.createElement("div");
                    card.className = "question-card";
                    card.setAttribute("data-index", i);
                    card.id = i === 0 ? "questionCard" : `questionCard${i}`;

                    const leftIndicator = document.createElement("div");
                    leftIndicator.className = "swipe-indicator left";
                    leftIndicator.id =
                        i === 0 ? "swipeIndicatorLeft" : `swipeIndicatorLeft${i}`;
                    const leftLabel = document.createElement("span");
                    leftLabel.textContent = this.labels.answerFalse;
                    leftIndicator.append(this.icon("x"), leftLabel);

                    const rightIndicator = document.createElement("div");
                    rightIndicator.className = "swipe-indicator right";
                    rightIndicator.id =
                        i === 0 ? "swipeIndicatorRight" : `swipeIndicatorRight${i}`;
                    const rightLabel = document.createElement("span");
                    rightLabel.textContent = this.labels.answerTrue;
                    rightIndicator.append(this.icon("check"), rightLabel);

                    const contentWrapper = document.createElement("div");
                    contentWrapper.className = "question-content-wrapper";

                    const content = document.createElement("div");
                    content.className = "question-content";

                    if (question.type === "text") {
                        if (window.QuizMathJax && window.QuizMathJax.renderRichText) {
                            window.QuizMathJax.renderRichText(content, question.content, { displayAuto: true });
                        } else {
                            content.textContent = question.content;
                        }
                        this.textObserver?.observe(content);
                    } else if (question.image_unavailable) {
                        content.classList.add("question-content--image");
                        content.appendChild(this.unavailableNote());
                        this.appendCaption(content, question.caption);
                    } else {
                        content.classList.add("question-content--image");
                        const img = document.createElement("img");
                        const imageSizes = heightCappedSizes(question.content_width, question.content_height, TRUE_FALSE_HEIGHT_CAPS);
                        if (question.content_srcset && imageSizes !== "") {
                            img.srcset = question.content_srcset;
                            img.sizes = imageSizes;
                        }
                        img.addEventListener("error", () => {
                            img.replaceWith(this.unavailableNote());
                            this.fitCardContent(card);
                        });
                        img.src = question.content;
                        img.alt = this.labels.questionAlt;
                        content.appendChild(img);
                        this.appendCaption(content, question.caption);
                    }

                    contentWrapper.appendChild(content);

                    const buttonContainer = document.createElement("div");
                    buttonContainer.className = "button-container";

                    const noButton = document.createElement("button");
                    noButton.className = "answer-btn no-btn";
                    noButton.id = i === 0 ? "noBtn" : `noBtn${i}`;
                    noButton.append(this.icon("x"));
                    noButton.setAttribute("aria-label", this.labels.answerFalse);
                    if (i === 0) {
                        noButton.onclick = () => this.handleAnswer(false);
                    }

                    const yesButton = document.createElement("button");
                    yesButton.className = "answer-btn yes-btn";
                    yesButton.id = i === 0 ? "yesBtn" : `yesBtn${i}`;
                    yesButton.append(this.icon("check"));
                    yesButton.setAttribute("aria-label", this.labels.answerTrue);
                    if (i === 0) {
                        yesButton.onclick = () => this.handleAnswer(true);
                    }

                    buttonContainer.appendChild(noButton);
                    buttonContainer.appendChild(yesButton);

                    card.appendChild(leftIndicator);
                    card.appendChild(rightIndicator);
                    card.appendChild(contentWrapper);
                    card.appendChild(buttonContainer);

                    cardStack.appendChild(card);

                    if (i === 0) {
                        card.addEventListener("mousedown", (e) => this.handleDragStart(e), {
                            passive: false,
                        });
                        card.addEventListener("mousemove", (e) => this.handleDragMove(e), {
                            passive: false,
                        });
                        card.addEventListener("mouseup", (e) => this.handleDragEnd(e), {
                            passive: false,
                        });
                        card.addEventListener("mouseleave", (e) => this.handleDragEnd(e), {
                            passive: false,
                        });
                        card.addEventListener("touchstart", (e) => this.handleDragStart(e), {
                            passive: false,
                        });
                        card.addEventListener("touchmove", (e) => this.handleDragMove(e), {
                            passive: false,
                        });
                        card.addEventListener("touchend", (e) => this.handleDragEnd(e), {
                            passive: false,
                        });
                        card.addEventListener("touchcancel", (e) => this.handleDragEnd(e), {
                            passive: false,
                        });
                    }
                }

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
                if (this.isProcessing) return;

                this.isProcessing = true;
                this.isDragging = false;

                const round = this.round;
                const question = this.questions[this.currentRound];
                const userChoice = Boolean(userAnswer);

                const questionCard = document.getElementById("questionCard");
                const yesBtn = document.getElementById("yesBtn");
                const noBtn = document.getElementById("noBtn");
                const leftIndicator = document.getElementById("swipeIndicatorLeft");
                const rightIndicator = document.getElementById("swipeIndicatorRight");

                if (!questionCard) {
                    this.isProcessing = false;

                    return;
                }

                // Started before the DOM work below so the round trip overlaps it.
                const verdict = this.gradeAnswer(question, userChoice);

                this.clearCheckStatus();

                if (yesBtn) yesBtn.disabled = true;
                if (noBtn) noBtn.disabled = true;

                // Grading is server-side, so nothing may move until it answers.
                // The chosen button carries the wait, otherwise the tap reads as
                // ignored for the whole round trip.
                const pendingBtn = userChoice ? yesBtn : noBtn;
                if (pendingBtn) pendingBtn.classList.add("is-pending");

                questionCard.style.transition = "none";
                questionCard.classList.remove("dragging");

                if (leftIndicator) leftIndicator.style.opacity = 0;
                if (rightIndicator) rightIndicator.style.opacity = 0;

                if (yesBtn) yesBtn.classList.remove("active");
                if (noBtn) noBtn.classList.remove("active");

                const cardStack = document.getElementById("cardStack");
                if (cardStack) {
                    cardStack.classList.add("answering");
                }

                const isCorrect = await verdict;

                if (pendingBtn) pendingBtn.classList.remove("is-pending");

                if (round !== this.round) {
                    return;
                }

                if (isCorrect === null || isCorrect === "closed") {
                    questionCard.classList.remove("is-answered", "is-correct", "is-wrong");
                    // A drag that reached the threshold left the card off-centre;
                    // without this the unresolved round keeps it there.
                    questionCard.style.transition = "transform 0.2s ease-out";
                    questionCard.style.transform = "translate(-50%, -50%)";

                    if (cardStack) cardStack.classList.remove("answering");
                    if (yesBtn) yesBtn.disabled = false;
                    if (noBtn) noBtn.disabled = false;

                    this.isProcessing = false;
                    this.announceCheckFailure(isCorrect === "closed");

                    return;
                }

                if (isCorrect === "stale") {
                    questionCard.classList.remove("is-answered", "is-correct", "is-wrong");

                    if (cardStack) cardStack.classList.remove("answering");
                    if (yesBtn) {
                        yesBtn.disabled = false;
                        yesBtn.classList.remove("active");
                    }
                    if (noBtn) {
                        noBtn.disabled = false;
                        noBtn.classList.remove("active");
                    }

                    this.currentRound++;
                    this.isProcessing = false;
                    this.loadQuestion();

                    return;
                }

                if (isCorrect) {
                    this.score += this.config.pointsPerCorrect;
                    this.correctAnswers++;
                    this.updateScore();
                    this.playPuntosSound();
                } else {
                    this.playFalloSound();
                }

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

                    if (yesBtn) {
                        yesBtn.disabled = false;
                        yesBtn.classList.remove("active");
                    }
                    if (noBtn) {
                        noBtn.disabled = false;
                        noBtn.classList.remove("active");
                    }

                    if (cardStack) {
                        cardStack.classList.remove("answering");
                    }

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

            updateScore() {
                const scoreValueMini = document.getElementById("scoreValueMini");
                if (scoreValueMini) {
                    scoreValueMini.textContent = this.score.toLocaleString();
                }
            }

            endGame() {
                homeCardRound.finish();
                this.stopTimer();
                setTimeout(() => {
                    document.getElementById("finalScore").textContent =
                        this.score.toLocaleString();
                    const finalTimeEl = document.getElementById("finalTime");
                    if (finalTimeEl) {
                        finalTimeEl.textContent = this.formatTime(this.elapsedTime);
                    }
                    const overlay = document.getElementById("overlay");
                    const winModal = document.getElementById("winModal");
                    overlay.classList.add("active");
                    winModal.classList.add("active");
                    this.createConfetti();
                }, 500);
            }

            gameOver() {
                homeCardRound.finish();
                this.stopTimer();
                setTimeout(() => {
                    const gameOverTimeEl = document.getElementById("gameOverTime");
                    if (gameOverTimeEl) {
                        gameOverTimeEl.textContent = this.formatTime(this.elapsedTime);
                    }
                    const overlay = document.getElementById("overlay");
                    const gameOverModal = document.getElementById("gameOverModal");
                    overlay.classList.add("active");
                    gameOverModal.classList.add("active");
                }, 500);
            }

            createConfetti() {
                const confettiContainer = document.getElementById("confetti");
                if (!confettiContainer) return;

                confettiContainer.innerHTML = "";

                const colors = [
                    "#7cb342",
                    "#558b2f",
                    "#c5e1a5",
                    "#4caf50",
                    "#8bc34a",
                    "#ffeb3b",
                    "#ff9800",
                    "#f44336",
                    "#2196f3",
                ];
                const confettiCount = 50;

                for (let i = 0; i < confettiCount; i++) {
                    const confetti = document.createElement("div");
                    confetti.className = "confetti-piece";
                    confetti.style.left = Math.random() * 100 + "%";
                    confetti.style.backgroundColor =
                        colors[Math.floor(Math.random() * colors.length)];
                    confetti.style.animationDelay = Math.random() * 3 + "s";
                    confetti.style.animationDuration = Math.random() * 3 + 2 + "s";
                    confettiContainer.appendChild(confetti);
                }
            }

            async resetGame() {
                homeCardRound.stop();
                this.round += 1;
                if (this.pendingTimeout) {
                    clearTimeout(this.pendingTimeout);
                    this.pendingTimeout = null;
                }
                this.currentRound = 0;
                this.score = 0;
                this.correctAnswers = 0;
                this.isProcessing = false;
                this.questions = this.shuffleQuestions(this.config.questions);
                this.stopTimer();

                const overlay = document.getElementById("overlay");
                const winModal = document.getElementById("winModal");
                const gameOverModal = document.getElementById("gameOverModal");

                overlay.classList.remove("active");
                winModal.classList.remove("active");
                gameOverModal.classList.remove("active");

                this.updateScore();

                // A replay is a new pass: without this the first already-answered
                // statement is refused and the board cannot advance.
                const round = this.round;
                await this.restartPass();

                if (round !== this.round) {
                    return;
                }

                this.startTimer();
                this.playIntroSound();
                this.loadQuestion();
                this.startHomeCardRound();
            }
        }

        document.addEventListener("DOMContentLoaded", () => {
            new YesOrNoGame();
        });
