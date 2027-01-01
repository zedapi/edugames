import { applyGateResponse, guestGate, isQuotaRefusal, readGateState } from "../js/lib/guest-gate.js";
import * as homeCardRound from "../js/lib/home-cards-play.js";
import { goHomeOrBack } from "../js/lib/home-nav.js";
import {
  buildArithmeticPrompt,
  buildComparePrompt,
  createPromptHistory,
  digitRange,
} from "../js/lib/math-prompts.js";
import { copyText } from "../js/lib/copy-link.js";
import { bindPressFeedback } from "../js/lib/press-feedback.js";
import { createResultWindow, ignoreEarlyPresses } from "../js/lib/result-window.js";
import { bindFullscreenSwitch, createSettingsCard } from "../js/lib/settings-card.js";
import {
  RESULT_OUTBOX_STORAGE_KEY,
  SETTINGS_STORAGE_KEY,
} from "./storage-keys.js";

const MIN_TARGET_CSS_PX = 24;
const ANSWER_CONTROLS = ".quiz-btn, .key-btn, .compare-btn";
const RESULT_GUARD_MS = 600;
const SIDEWAYS_PHONE_QUERY =
  "(orientation: landscape) and (min-width: 480px) and (max-height: 500px) and (min-aspect-ratio: 7/5)";
const SIDEWAYS_FONT = { min: 12, option: 20, question: 20 };
const TIGHT_OPTION_FONT = { min: 9, readable: 14, max: 16 };
const LARGE_OPTION_FONT = { min: 9, readable: 16, max: 20 };
const FINGER_TARGET_PX = 48;
const UPRIGHT_TABLET_QUERY =
  "(orientation: portrait) and (min-width: 481px) and (max-width: 1024px)";
const PICTURE_RATIO = 8 / 5;
const PICTURE_SHARE_FOR_TEXT = 0.8;
const PICTURE_PHONE = {
  minHeight: 64,
  row: 44,
  tightRow: 36,
  question: { min: 11, readable: 13, max: 16 },
  leastBesideReadable: 46,
  pairs: { readable: 16, max: 24 },
  column: { forced: 9, min: 12, readable: 14, max: 24 },
};
const PICTURE_TABLET = {
  minHeight: 80,
  row: 56,
  tightRow: 56,
  question: { min: 16, max: null },
  pairs: { readable: 16, max: 28 },
  column: { forced: 12, min: 16, readable: 20, max: 24 },
};
const PICTURE_TABLET_LOW_ROWS = { ...PICTURE_TABLET, minHeight: 64, row: 44, tightRow: 44 };
const PICTURE_TABLET_SMALL_TEXT = { ...PICTURE_TABLET_LOW_ROWS, question: { min: 14, max: null } };
const PICTURE_TABLET_TIGHT = { ...PICTURE_TABLET_SMALL_TEXT, row: 36, tightRow: 36 };
const PICTURE_TABLET_STEPS = [
  PICTURE_TABLET,
  PICTURE_TABLET_LOW_ROWS,
  PICTURE_TABLET_SMALL_TEXT,
  PICTURE_TABLET_TIGHT,
  { ...PICTURE_TABLET_TIGHT, minHeight: 48 },
];
const SIDEWAYS_KEYPAD_PROPS = [
  "--quiz-option-font",
  "--quiz-option-min-font",
  "--quiz-option-gap",
  "--quiz-option-pad-x",
  "--quiz-option-pad-y",
  "--quiz-option-badge",
  "--quiz-option-badge-font",
];
const CALCULATION = /^(?=.*\d)[\p{N} .,+\-−–*×xх·⋅:÷/=?()[\]{}<>≤≥≠%]+$/u;
const BEFORE_SPACED_OPERATOR = /([\p{N})\]}?%xх]) (?=[+\-−–*×·⋅:÷=<>≤≥≠]|[xх] )/gu;
const BEFORE_OPERATOR = /([\p{N})\]}?%xх])(?=[+\-−–*×·⋅:÷=<>≤≥≠])/gu;
const isOneNumber = (before, after) =>
  (/(^|\D)\d{1,3}$/.test(before) && /^\d{3}(?!\d)/.test(after)) ||
  (/(^|[^\d/])\d+$/.test(before) && /^\d+\/\d/.test(after));

const i18n = window.i18n || {
  t(key) {
    return key;
  },
  getCountdown(value) {
    return String(value);
  },
};

class TugOfWarGame {
  constructor() {
    this.config = {
      step: 50,
      winLimit: 300,
      infiniteScoreDifference: 6,
      timeLimitOptions: [60, 180, 300, 600, 0],
      defaultTimeLimit: 60,
      countdownStart: 3,
      teamNameMinLength: 3,
      teamNameMaxLength: 20,
      maxInputLength: 8,
      recentPromptMemory: 8,

      optionsPerQuestion: 4,

      questionsTimeoutMs: 12000,

      settingsStorageKey: SETTINGS_STORAGE_KEY,

      zoom: {
        settingsField: "boardZoomPercent",
        minPercent: 60,
        maxPercent: 140,
        stepPercent: 10,
        defaultPercent: 100,
      },

      audio: {
        volumeField: "volumePercent",
        muteField: "isMuted",
        minPercent: 0,
        maxPercent: 100,
        stepPercent: 10,
        defaultPercent: 80,
      },

      feedbackSounds: {
        correct: "/assets/tug-of-war/true.mp3",
        wrong: "/assets/tug-of-war/false.mp3",
      },
    };

    this.recentPrompts = createPromptHistory(this.config.recentPromptMemory);

    this.state = {
      position: 0,
      isActive: false,

      leftTeamName: "",
      rightTeamName: "",
      customTeamNames: { left: false, right: false },
      setupStep: 0,
      mode: this.getGameMode(),
      selectedOperations: new Set(["+"]),
      digitLevel: 1,
      mathAnswers: { left: null, right: null },
      mathInputValues: { left: "", right: "" },
      promptKinds: { left: "quiz", right: "quiz" },

      scores: { left: 0, right: 0 },
      locks: { left: false, right: false },

      correctHash: { left: "", right: "" },

      startTime: null,
      elapsedTime: 0,
      timeLimitMs: this.config.defaultTimeLimit * 1000,
      timeUp: false,
      gameEnded: false,
      lastResult: null,

      fitScale: 1,
      zoomPercent: this.getSavedZoomPercent(),
      effectiveZoomPercent: this.getSavedZoomPercent(),
      zoomMinPercent: this.config.zoom.minPercent,
      zoomMaxPercent: this.config.zoom.maxPercent,
      zoomRenderCeilingPercent: this.config.zoom.maxPercent,
      volumePercent: this.getSavedVolumePercent(),
      volumeMinPercent: this.config.audio.minPercent,
      volumeMaxPercent: this.config.audio.maxPercent,
      isMuted: this.getSavedMuteState(),
      musicActive: false,
      pendingAutoStartZoom: false,

      questionsLoaded: false,

      devtoolsDetected: false,

      playToken: String(window.__GAME_CONFIG__?.playToken || ""),
      roundToken: "",
      roundResultSubmitted: false,
    };

    this.quizDatabase = [];
    this.questionsPlayed = false;
    this.questionsLoad = null;
    this.questionsRefresh = null;
    this.questionsAwaited = false;

    this.questionOrder = {
      left: [],
      right: [],
      leftIndex: 0,
      rightIndex: 0,
    };

    this.pictureRatios = new Map();
    this.heldRatios = {};
    this.elements = {};
    this.timerInterval = null;
    this.countdownInterval = null;
    this.countdownTimeout = null;
    this.countdownReadyTimeout = null;
    this.viewControlsHideTimer = null;
    this.viewportRefreshTimer = null;
    this.feedbackAudios = {};
    this.scoreGainTimers = {};
    this.setupReturnFocus = null;
    this.isStarting = false;
    this.winVideoToken = 0;

    this.init();
  }

  init() {
    this.cacheElements();
    this.setupModeUi();
    this.setupSetupWizard();
    this.setupTeamNameInputs();
    this.setupEventListeners();
    this.refitWhenFormulasRender();
    if (this.isSecurityEnabled()) {
      this.setupSecurityMeasures();
      this.disableCopyPaste();
    } else {
      this.enableNativeSelection();
    }
    this.setupViewControls();
    this.setupResultOutbox();
    this.refreshI18nUi();
    this.showSetupDialog({ captureFocus: false });

    if (this.elements.startGameBtn) {
      this.elements.startGameBtn.disabled = true;
    }

    const questionsLoader = this.isMathMode()
      ? Promise.resolve(true)
      : this.loadQuestions();

    questionsLoader
      .catch(() => {})
      .finally(() => {
        if (this.elements.startGameBtn) {
          this.elements.startGameBtn.disabled = false;
        }

        this.resetGame();
        this.fitBoardToViewport();
        this.autoFitAllProblemTexts();
      });
  }

  cacheElements() {
    this.elements = {
      startScreen: document.getElementById("startScreen"),
      startGameBtn: document.getElementById("startGameBtn"),
      countdown: document.getElementById("countdown"),
      startModalContent: document.querySelector("#startScreen .modal-content"),

      homeBtn: document.getElementById("homeBtn"),
      resultHomeBtn: document.getElementById("resultHomeBtn"),
      viewSettingsBtn: document.getElementById("viewSettingsBtn"),
      viewControlsPanel: document.getElementById("viewControlsPanel"),

      setupSteps: document.getElementById("setupSteps"),
      setupStatusHint: document.getElementById("setupStatusHint"),
      setupBackBtn: document.getElementById("setupBackBtn"),
      setupNextBtn: document.getElementById("setupNextBtn"),
      setupStepItems: Array.from(
        document.querySelectorAll(".setup-stepper .stepper-item"),
      ),
      setupStepLines: Array.from(
        document.querySelectorAll(".setup-stepper .stepper-line"),
      ),
      setupStepSections: Array.from(
        document.querySelectorAll(".setup-step"),
      ),
      setupModePanels: Array.from(
        document.querySelectorAll(".setup-mode-panel"),
      ),
      timeButtons: Array.from(document.querySelectorAll(".time-btn")),
      operationButtons: Array.from(document.querySelectorAll(".operation-btn")),
      digitButtons: Array.from(document.querySelectorAll(".digit-btn")),

      teamLeftName: document.getElementById("teamLeftName"),
      teamRightName: document.getElementById("teamRightName"),
      teamLeftNameMath: document.getElementById("teamLeftNameMath"),
      teamRightNameMath: document.getElementById("teamRightNameMath"),

      leftTeamHeader: document.getElementById("leftTeamHeader"),
      rightTeamHeader: document.getElementById("rightTeamHeader"),
      leftResultChip: document.getElementById("leftResultChip"),
      rightResultChip: document.getElementById("rightResultChip"),
      leftResultText: document.getElementById("leftResultText"),
      rightResultText: document.getElementById("rightResultText"),

      leftProblemBox: document.getElementById("leftProblem"),
      rightProblemBox: document.getElementById("rightProblem"),
      leftProblemText: document.getElementById("leftProblemText"),
      rightProblemText: document.getElementById("rightProblemText"),
      leftProblemImage: document.getElementById("leftProblemImage"),
      rightProblemImage: document.getElementById("rightProblemImage"),
      leftProblemImageUnavailable: document.getElementById("leftProblemImageUnavailable"),
      rightProblemImageUnavailable: document.getElementById("rightProblemImageUnavailable"),
      leftQuizKeypad: document.getElementById("leftQuizKeypad"),
      rightQuizKeypad: document.getElementById("rightQuizKeypad"),
      leftMathAnswerDisplay: document.getElementById("leftMathAnswerDisplay"),
      rightMathAnswerDisplay: document.getElementById("rightMathAnswerDisplay"),
      leftMathKeypad: document.getElementById("leftMathKeypad"),
      rightMathKeypad: document.getElementById("rightMathKeypad"),
      leftCompareKeypad: document.getElementById("leftCompareKeypad"),
      rightCompareKeypad: document.getElementById("rightCompareKeypad"),
      leftPanelResult: document.getElementById("leftPanelResult"),
      rightPanelResult: document.getElementById("rightPanelResult"),
      leftPanelResultTeam: document.getElementById("leftPanelResultTeam"),
      rightPanelResultTeam: document.getElementById("rightPanelResultTeam"),
      leftPanelResultStatus: document.getElementById("leftPanelResultStatus"),
      rightPanelResultStatus: document.getElementById("rightPanelResultStatus"),

      leftScore: document.getElementById("leftScore"),
      rightScore: document.getElementById("rightScore"),

      ropeContainer: document.getElementById("ropeContainer"),
      ropeVideo: document.getElementById("ropeVideo"),
      winVideoWrap: document.getElementById("win-video"),
      blueWinVideo: document.getElementById("blueWinVideo"),
      redWinVideo: document.getElementById("redWinVideo"),

      winnerSaveNotice: document.getElementById("winnerSaveNotice"),
      playAgainBtn: document.getElementById("playAgainBtn"),
      openSettingsBtn: document.getElementById("openSettingsBtn"),
      copyGameLinkBtn: document.getElementById("copyGameLinkBtn"),
      copyGameLinkText: document.getElementById("copyGameLinkText"),

      gameTimer: document.getElementById("gameTimer"),
      timerDisplay: document.querySelector(".timer-display"),

      backgroundMusic: document.getElementById("backgroundMusic"),

      gameShell: document.querySelector(".game-shell"),
      gameStage: document.getElementById("gameStage"),
      gameBoard: document.getElementById("gameBoard"),

      viewControls: document.getElementById("viewControls"),
      audioToggleBtn: document.getElementById("audioToggleBtn"),
      volumeDownBtn: document.getElementById("volumeDownBtn"),
      volumeUpBtn: document.getElementById("volumeUpBtn"),
      volumeLabel: document.getElementById("volumeLabel"),
      zoomOutBtn: document.getElementById("zoomOutBtn"),
      zoomInBtn: document.getElementById("zoomInBtn"),
      zoomLabel: document.getElementById("zoomLabel"),
      fullscreenBtn: document.getElementById("fullscreenBtn"),
    };
    this.resultWindow = createResultWindow(
      document.getElementById("winnerDisplay"),
      { pressGuardMs: RESULT_GUARD_MS },
    );
    const gate = document.querySelector("[data-guest-gate]");
    if (gate) {
      ignoreEarlyPresses(
        gate,
        () => performance.now() - (this.guestGateOpenedAt ?? -Infinity),
        RESULT_GUARD_MS,
      );
    }
  }

  getGameMode() {
    return window.__GAME_CONFIG__?.mode === "math" ? "math" : "quiz";
  }

  isMathMode() {
    return this.state.mode === "math";
  }

  getSetupStepCount() {
    return this.isMathMode() ? 4 : 2;
  }

  getOperationsStep() {
    return 1;
  }

  setupModeUi() {
    const body = document.body;
    if (body) {
      body.dataset.gameMode = this.state.mode;
    }

    (this.elements.setupModePanels || []).forEach((panel) => {
      const panelMode = String(panel.dataset.mode || "").trim();
      const visible = panelMode === "all" || panelMode === this.state.mode;
      panel.hidden = !visible;
    });
  }

  setSetupStatusMessage(message = "", tone = "warning", { reveal = true } = {}) {
    const hint = this.elements.setupStatusHint;
    if (!hint) return;

    const text = String(message || "").trim();
    hint.hidden = text === "";
    hint.textContent = text;
    hint.dataset.tone = tone;

    if (text && reveal) window.requestAnimationFrame(() => hint.scrollIntoView({ block: "nearest" }));
  }

  setPromptType(side, kind) {
    const problemBox = this.elements[`${side}ProblemBox`];
    if (!problemBox) return;

    problemBox.dataset.promptType = String(kind || "");
  }

  markQuestionLanguage(node, shown) {
    const lang = i18n.questionLang();
    if (!node || !lang) return;

    if (shown) node.setAttribute("lang", lang);
    else node.removeAttribute("lang");
  }

  setProblemImageState(side, hasImage) {
    const problemBox = this.elements[`${side}ProblemBox`];
    if (!problemBox) return;

    problemBox.dataset.hasImage = hasImage ? "true" : "false";
  }

  isSecurityEnabled() {
    return window.__GAME_CONFIG__?.securityEnabled !== false;
  }

  enableNativeSelection() {
    document.onselectstart = null;
    if (document.body) {
      document.body.style.userSelect = "text";
      document.body.style.webkitUserSelect = "text";
      document.body.style.mozUserSelect = "text";
      document.body.style.msUserSelect = "text";
    }
  }

  setupEventListeners() {
    this.elements.startGameBtn?.addEventListener("click", () =>
      this.startGame(),
    );
    this.elements.playAgainBtn?.addEventListener("click", () =>
      this.replayGame(),
    );
    this.elements.openSettingsBtn?.addEventListener("click", () =>
      this.openSettings(),
    );
    document.querySelector(".demo-about")?.addEventListener("toggle", (event) => {
      if (event.target.open) event.target.scrollIntoView({ block: "nearest" });
    });
    this.elements.copyGameLinkBtn?.addEventListener("click", () =>
      this.copyGameLink(),
    );

    [this.elements.homeBtn, this.elements.resultHomeBtn].forEach((button) => {
      button?.addEventListener("click", () => {
        goHomeOrBack(window.__GAME_CONFIG__?.homeUrl);
      });
    });

    document.querySelectorAll(".key-btn").forEach((btn) => {
      const side = btn.getAttribute("data-side");
      const value = btn.getAttribute("data-value");
      const action = btn.getAttribute("data-action");

      btn.addEventListener("click", () => {
        if (!side) return;

        if (action === "clear") {
          this.clearMathInput(side);
        } else if (action === "submit") {
          this.checkMathAnswer(side);
        } else if (value) {
          this.pressMathKey(side, value);
        }
      });

      this.bindTouchActivation(btn);
    });

    document.querySelectorAll(".compare-btn").forEach((btn) => {
      const side = btn.getAttribute("data-side");
      const value = btn.getAttribute("data-compare");

      btn.addEventListener("click", () => {
        if (!side || !value) return;
        this.checkCompareAnswer(side, value);
      });

      this.bindTouchActivation(btn);
    });

    bindPressFeedback(this.elements.gameBoard, ANSWER_CONTROLS);

    const onViewportChange = () => this.scheduleViewportRefresh();
    window.addEventListener("resize", onViewportChange);
    window.addEventListener("resize", () => this.keepTypedTeamNameInView());
    window.addEventListener("orientationchange", onViewportChange);

    // The cookie banner widens --gvc-reserve from JS, which changes the shell's
    // padding without firing resize, so the fit would stay stale without this.
    if (this.elements.gameShell && typeof ResizeObserver === "function") {
      this.shellResizeObserver = new ResizeObserver(onViewportChange);
      this.shellResizeObserver.observe(this.elements.gameShell);
    }

    document.addEventListener("languageChanged", () => {
      this.refreshI18nUi();
      if (i18n.questionLang()) this.setSetupStatusMessage("");
    });
  }

  // Touch devices fire `touchend` even when the finger slid off the button, so
  // the press is only accepted when it started on this button and was released
  // while still inside it.
  bindTouchActivation(btn) {
    let touchStarted = false;

    btn.addEventListener(
      "touchstart",
      () => {
        touchStarted = true;
      },
      { passive: true },
    );

    btn.addEventListener("touchcancel", () => {
      touchStarted = false;
    });

    btn.addEventListener("touchend", (event) => {
      const started = touchStarted;
      touchStarted = false;

      event.preventDefault();

      if (!started) return;
      if (!this.isTouchInsideElement(event, btn)) return;

      btn.click();
    });
  }

  isTouchInsideElement(event, el) {
    const touch = Array.from(event.changedTouches || []).find(({ target }) =>
      el?.contains(target),
    );
    if (!touch) return true;

    const rect = el.getBoundingClientRect();

    return (
      touch.clientX >= rect.left &&
      touch.clientX <= rect.right &&
      touch.clientY >= rect.top &&
      touch.clientY <= rect.bottom
    );
  }

  keepTypedTeamNameInView() {
    if (document.activeElement?.matches("#startScreen .team-box input")) {
      document.activeElement.scrollIntoView({ block: "nearest" });
    }
  }

  scheduleViewportRefresh() {
    if (this.viewportRefreshTimer) {
      window.clearTimeout(this.viewportRefreshTimer);
    }

    this.viewportRefreshTimer = window.setTimeout(() => {
      this.viewportRefreshTimer = null;
      this.refreshViewportLayout();
    }, 120);
  }

  refreshViewportLayout() {
    this.heldRatios = {};
    this.fitBoardToViewport();
    this.autoFitAllProblemTexts();
    this.autoFitAllOptionTexts();
    if (!this.state.gameEnded) this.updateRopePosition();
    this.syncViewControlsMode();
  }

  refreshI18nUi() {
    this.setupModeUi();
    this.updateVolumeControls();
    this.updateZoomControls();

    if (!this.state.customTeamNames.left) {
      const leftDefault = this.getTeamDefaultName("left");
      this.state.leftTeamName = leftDefault;
      if (this.elements.leftTeamHeader) this.elements.leftTeamHeader.textContent = leftDefault;
    }

    if (!this.state.customTeamNames.right) {
      const rightDefault = this.getTeamDefaultName("right");
      this.state.rightTeamName = rightDefault;
      if (this.elements.rightTeamHeader) this.elements.rightTeamHeader.textContent = rightDefault;
    }

    this.syncInputsFromConfiguredTeams();
    this.updateMathAnswerDisplays();

    if (this.state.gameEnded && this.state.lastResult) {
      this.renderGameOverQuestionPanels(this.state.lastResult);
      this.resultWindow?.update(this.resultSummary(this.state.lastResult));
    }
  }

  /*
   * While typing, the value is only capped in length: trimming or rewriting it
   * on every keystroke swallowed spaces and refilled the field with the default
   * name the moment it was cleared, so a name could never be fully erased.
   * Trimming and the 3-20 character rule are applied on blur and on start.
   */
  setupTeamNameInputs() {
    const entries = this.getAllTeamInputs();

    entries.forEach(([side, input]) => {
      if (!input) return;

      input.addEventListener("input", () => {
        const typed = this.limitTeamNameLength(input.value);
        if (input.value !== typed) {
          input.value = typed;
        }

        const clean = this.sanitizeTeamName(typed);
        this.state.customTeamNames[side] = this.isCustomTeamInput(side, clean);
        this.state[`${side}TeamName`] = clean || this.getTeamDefaultName(side);
        this.applyConfiguredTeamsToUi();
        this.setSetupStatusMessage("");
      });

      input.addEventListener("blur", () => {
        const clean = this.sanitizeTeamName(input.value);
        if (input.value !== clean) {
          input.value = clean;
        }
      });
    });

    this.syncInputsFromConfiguredTeams();
  }

  limitTeamNameLength(value) {
    return String(value ?? "")
      .replace(/[\r\n\t]+/g, " ")
      .slice(0, this.config.teamNameMaxLength);
  }

  /*
   * An empty field keeps the default team name, but a name the teacher started
   * typing has to be a usable label — anything under the minimum is rejected
   * instead of silently shipping a one-letter team.
   */
  validateTeamNameInputs() {
    const activeInputs = this.getActiveTeamInputs();

    const invalid = ["left", "right"].some((side) => {
      const value = this.sanitizeTeamName(activeInputs[side]?.value);
      return value !== "" && value.length < this.config.teamNameMinLength;
    });

    if (!invalid) {
      this.setSetupStatusMessage("");
      return true;
    }

    this.setSetupStatusMessage(i18n.t("teamNameLengthHint"), "warning");

    return false;
  }

  getAllTeamInputs() {
    return [
      ["left", this.elements.teamLeftName],
      ["right", this.elements.teamRightName],
      ["left", this.elements.teamLeftNameMath],
      ["right", this.elements.teamRightNameMath],
    ];
  }

  getActiveTeamInputs() {
    if (this.isMathMode()) {
      return {
        left: this.elements.teamLeftNameMath,
        right: this.elements.teamRightNameMath,
      };
    }

    return {
      left: this.elements.teamLeftName,
      right: this.elements.teamRightName,
    };
  }

  getTeamDefaultName(side) {
    return side === "left" ? i18n.t("leftTeamDefault") : i18n.t("rightTeamDefault");
  }

  sanitizeTeamName(value) {
    return String(value || "")
      .trim()
      .slice(0, this.config.teamNameMaxLength);
  }

  isCustomTeamInput(side, value) {
    const clean = this.sanitizeTeamName(value);
    if (clean === "") return false;
    return clean !== this.getTeamDefaultName(side);
  }

  setupSetupWizard() {
    const steps = this.elements.setupStepSections;
    if (!steps || !steps.length) return;

    this.elements.setupBackBtn?.addEventListener("click", () =>
      this.goSetupStep(-1),
    );
    this.elements.setupNextBtn?.addEventListener("click", () =>
      this.goSetupStep(1),
    );

    if (this.elements.timeButtons?.length) {
      this.elements.timeButtons.forEach((btn) => {
        btn.addEventListener("click", () => this.selectTimeButton(btn));
      });

      const activeTimeButton =
        this.elements.timeButtons.find((btn) =>
          btn.classList.contains("active"),
        ) || this.elements.timeButtons[0];

      if (activeTimeButton) {
        this.selectTimeButton(activeTimeButton);
      }
    }

    if (this.elements.operationButtons?.length) {
      this.elements.operationButtons.forEach((btn) => {
        btn.addEventListener("click", () => this.toggleOperation(btn));
      });

      this.syncOperationButtonStates();
    }

    if (this.elements.digitButtons?.length) {
      this.elements.digitButtons.forEach((btn) => {
        btn.addEventListener("click", () => this.selectDigitButton(btn));
      });

      const activeDigitButton =
        this.elements.digitButtons.find((btn) => btn.classList.contains("active")) ||
        this.elements.digitButtons[0];

      if (activeDigitButton) {
        this.selectDigitButton(activeDigitButton);
      }
    }

    this.setActiveSetupStep(0);
  }

  setActiveSetupStep(stepIndex) {
    const steps = this.elements.setupStepSections || [];
    if (!steps.length) return;

    const maxStep = this.getSetupStepCount() - 1;
    const clampedStep = this.clamp(stepIndex, 0, maxStep);

    steps.forEach((step) => {
      const stepNumber = Number(step.dataset.step);
      const isVisible = stepNumber <= maxStep;
      step.hidden = !isVisible;
      step.classList.toggle("active", isVisible && stepNumber === clampedStep);
    });

    (this.elements.setupStepItems || []).forEach((item) => {
      const stepNumber = Number(item.dataset.step);
      const isVisible = stepNumber <= maxStep;
      item.hidden = !isVisible;
      item.classList.toggle("active", isVisible && stepNumber === clampedStep);
      item.classList.toggle("done", isVisible && stepNumber < clampedStep);
      item.setAttribute(
        "aria-current",
        isVisible && stepNumber === clampedStep ? "step" : "false",
      );
    });

    (this.elements.setupStepLines || []).forEach((line) => {
      const lineStep = Number(line.dataset.step);
      const isVisible = lineStep <= maxStep;
      line.hidden = !isVisible;
      line.classList.toggle("done", isVisible && lineStep <= clampedStep);
    });

    this.state.setupStep = clampedStep;

    if (this.elements.setupBackBtn) {
      this.elements.setupBackBtn.disabled = clampedStep === 0;
    }

    if (this.elements.setupNextBtn) {
      this.elements.setupNextBtn.style.display =
        clampedStep >= maxStep ? "none" : "inline-flex";
    }

    if (this.elements.startGameBtn) {
      this.elements.startGameBtn.style.display =
        clampedStep >= maxStep ? "inline-flex" : "none";
    }

    this.updateSetupNavState();
    this.fitBoardToViewport();
  }

  goSetupStep(delta) {
    if (
      this.isMathMode() &&
      delta > 0 &&
      this.state.setupStep === this.getOperationsStep() &&
      this.state.selectedOperations.size === 0
    ) {
      this.pulseOperationButtons();
      return;
    }

    const previousStep = this.state.setupStep;
    this.setActiveSetupStep(previousStep + delta);

    if (this.state.setupStep !== previousStep) {
      this.focusActiveSetupStep();
    }
  }

  focusActiveSetupStep() {
    const section = (this.elements.setupStepSections || []).find(
      (step) => Number(step.dataset.step) === this.state.setupStep,
    );
    if (!section) return;

    const target = section.querySelector(
      'button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled])',
    );

    if (target instanceof HTMLElement && !target.closest("[hidden]")) {
      target.focus();
    }
  }

  selectTimeButton(btn) {
    if (!btn) return;
    const seconds = parseInt(btn.getAttribute("data-time") || "", 10);
    if (!Number.isFinite(seconds) || seconds < 0) return;

    (this.elements.timeButtons || []).forEach((button) => {
      button.classList.toggle("active", button === btn);
      button.setAttribute("aria-pressed", button === btn ? "true" : "false");
    });

    this.state.timeLimitMs = seconds * 1000;
    this.updateTimerDisplay(true);
  }

  toggleOperation(btn) {
    if (!btn) return;

    const operation = String(btn.getAttribute("data-op") || "").trim();
    if (!operation) return;

    if (this.state.selectedOperations.has(operation)) {
      this.state.selectedOperations.delete(operation);
    } else {
      this.state.selectedOperations.add(operation);
    }

    this.syncOperationButtonStates();
    this.updateSetupNavState();
  }

  syncOperationButtonStates() {
    (this.elements.operationButtons || []).forEach((button) => {
      const operation = String(button.getAttribute("data-op") || "").trim();
      const isSelected = this.state.selectedOperations.has(operation);
      button.classList.toggle("active", isSelected);
      button.setAttribute("aria-pressed", isSelected ? "true" : "false");
    });
  }

  selectDigitButton(btn) {
    if (!btn) return;

    const nextDigit = parseInt(btn.getAttribute("data-digit") || "", 10);
    if (!Number.isFinite(nextDigit) || nextDigit < 1) return;

    (this.elements.digitButtons || []).forEach((button) => {
      button.classList.toggle("active", button === btn);
      button.setAttribute("aria-pressed", button === btn ? "true" : "false");
    });

    this.state.digitLevel = nextDigit;
    this.updateSetupNavState();
  }

  syncTimeSelectionFromUi() {
    const buttons = this.elements.timeButtons || [];
    if (!buttons.length) return;

    const active =
      buttons.find((btn) => btn.classList.contains("active")) || buttons[0];
    if (active) {
      this.selectTimeButton(active);
    }
  }

  updateSetupNavState() {
    if (!this.elements.setupNextBtn) return;

    if (this.isMathMode()) {
      this.elements.setupNextBtn.disabled =
        this.state.setupStep === this.getOperationsStep() &&
        this.state.selectedOperations.size === 0;
      return;
    }

    this.elements.setupNextBtn.disabled = false;
  }

  pulseOperationButtons() {
    (this.elements.operationButtons || []).forEach((btn) => {
      btn.classList.add("shake");
      window.setTimeout(() => btn.classList.remove("shake"), 350);
    });
  }

  openQuestionsRequest() {
    return {
      controller:
        typeof AbortController !== "undefined" ? new AbortController() : null,
    };
  }

  loadQuestions() {
    const load = this.openQuestionsRequest();
    this.questionsLoad = load;
    load.settled = this.settleQuestionsLoad(load);

    return load.settled;
  }

  async settleQuestionsLoad(load) {
    try {
      const questions = await this.fetchQuestions(load.controller);
      this.useQuestions(questions);

      return true;
    } catch (err) {
      return false;
    } finally {
      if (this.questionsLoad === load) this.questionsLoad = null;
    }
  }

  async waitForQuestionsLoad() {
    while (this.questionsLoad) {
      await this.questionsLoad.settled;
    }
  }

  useQuestions(questions) {
    this.quizDatabase = questions;
    this.state.questionsLoaded = true;
    this.questionsPlayed = false;
    this.resetQuestionOrders();
  }

  async fetchQuestions(controller) {
    // A hanging network must surface the existing retry path instead of waiting
    // forever, so the request is aborted after a bounded timeout.
    const timeoutId = controller
      ? window.setTimeout(
          () => controller.abort(),
          this.config.questionsTimeoutMs,
        )
      : null;

    try {
      const sourceUrl =
        window.__GAME_CONFIG__?.questionsUrl || "questions.json";
      const res = await fetch(sourceUrl, {
        cache: "no-store",
        credentials: "same-origin",
        headers: {
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
        signal: controller ? controller.signal : undefined,
      });
      if (!res.ok) throw new Error(`HTTP ${res.status}`);
      const data = await res.json();

      const sanitized = this.sanitizeQuestions(data);
      if (sanitized.length === 0) throw new Error("Empty questions list");

      return sanitized;
    } finally {
      if (timeoutId) window.clearTimeout(timeoutId);
    }
  }

  async refreshQuestions() {
    this.abortQuestionsRefresh();

    const refresh = this.openQuestionsRequest();
    this.questionsRefresh = refresh;

    try {
      const questions = await this.fetchQuestions(refresh.controller);
      if (this.questionsRefresh !== refresh) return;

      this.useQuestions(questions);
    } catch (err) {
      return;
    }
  }

  abortQuestionsRefresh() {
    this.questionsRefresh?.controller?.abort();
    this.questionsRefresh = null;
  }

  sanitizeQuestions(data) {
    if (!Array.isArray(data)) return [];

    const out = [];

    for (const item of data) {
      const question = (item?.question ?? "").toString().trim();
      const hashes = Array.isArray(item?.h)
        ? item.h.map((hash) => (hash ?? "").toString().trim()).filter(Boolean)
        : [(item?.h ?? "").toString().trim()].filter(Boolean);

      let optionsRaw = Array.isArray(item?.options) ? item.options : [];
      optionsRaw = optionsRaw
        .map((o) => (o ?? "").toString().trim())
        .filter(Boolean);

      const imageUrl =
        typeof item?.imageUrl === "string" ? item.imageUrl.trim() : "";

      if (
        (!question && !imageUrl) ||
        hashes.length === 0 ||
        optionsRaw.length === 0
      ) {
        continue;
      }

      const seen = new Set();
      const uniqueOptions = [];
      for (const o of optionsRaw) {
        if (seen.has(o)) continue;
        seen.add(o);
        uniqueOptions.push(o);
      }

      const entry = {
        question,
        h: hashes.length === 1 ? hashes[0] : hashes,
        options: uniqueOptions,
      };

      if (imageUrl) {
        entry.imageUrl = imageUrl;
      } else if (item?.imageUnavailable === true) {
        entry.imageUnavailable = true;
      }

      out.push(entry);
    }

    return out;
  }

  resetQuestionOrders() {
    this.questionOrder.left = [];
    this.questionOrder.right = [];
    this.questionOrder.leftIndex = 0;
    this.questionOrder.rightIndex = 0;

    if (this.quizDatabase.length) {
      this.prepareQuestionOrder("left");
      this.prepareQuestionOrder("right");
    }

    if (this.isStarting) {
      this.preloadNextPicture("left");
      this.preloadNextPicture("right");
    }
  }

  preloadNextPicture(side) {
    if (this.isMathMode()) return;
    if (this.questionOrder[`${side}Index`] >= this.questionOrder[side].length) {
      this.prepareQuestionOrder(side);
    }

    const next = this.quizDatabase[this.questionOrder[side][this.questionOrder[`${side}Index`]]];
    const url = next?.imageUrl;
    if (!url || this.pictureRatios.has(url)) return;

    const image = new Image();
    this.pictureRatios.set(url, null);
    image.addEventListener("load", () => {
      if (image.naturalHeight) this.pictureRatios.set(url, image.naturalWidth / image.naturalHeight);
    });
    image.src = url;
  }

  pictureRatio(side, image) {
    const loaded = image.complete && image.naturalHeight && image.currentSrc === image.src;
    this.heldRatios[side] ??=
      (loaded ? image.naturalWidth / image.naturalHeight : this.pictureRatios.get(image.getAttribute("src"))) ||
      PICTURE_RATIO;

    return this.heldRatios[side];
  }

  prepareQuestionOrder(side) {
    const n = this.quizDatabase.length;
    if (!n) return;

    const indices = Array.from({ length: n }, (_, i) => i);
    this.shuffleArray(indices);

    this.questionOrder[side] = indices;
    this.questionOrder[`${side}Index`] = 0;
  }

  getNextQuestion(side) {
    const n = this.quizDatabase.length;
    if (!n) return null;

    const keyIndex = `${side}Index`;

    if (
      !Array.isArray(this.questionOrder[side]) ||
      this.questionOrder[side].length !== n
    ) {
      this.prepareQuestionOrder(side);
    }

    if (this.questionOrder[keyIndex] >= this.questionOrder[side].length) {
      this.prepareQuestionOrder(side);
    }

    const idx = this.questionOrder[side][this.questionOrder[keyIndex]];
    this.questionOrder[keyIndex] += 1;

    return this.quizDatabase[idx] || null;
  }

  buildAnswerOptions(quiz) {
    const options = Array.isArray(quiz?.options) ? [...quiz.options] : [];

    const uniq = Array.from(new Set(options));
    const limit = this.config.optionsPerQuestion;

    if (uniq.length <= limit) {
      return this.shuffleArray(uniq);
    }

    // More options than slots: keep the correct answer(s) first so trimming the
    // list can never drop the only right choice.
    const correctHashes = Array.isArray(quiz?.h)
      ? quiz.h.map((hash) => String(hash ?? ""))
      : [String(quiz?.h ?? "")];

    const correct = [];
    const incorrect = [];

    for (const option of uniq) {
      if (correctHashes.includes(this.fastHash(option))) {
        correct.push(option);
      } else {
        incorrect.push(option);
      }
    }

    this.shuffleArray(correct);
    this.shuffleArray(incorrect);

    const selected = correct.slice(0, limit);
    for (const option of incorrect) {
      if (selected.length >= limit) break;
      selected.push(option);
    }

    return this.shuffleArray(selected);
  }

  getSettingsStore() {
    return window.__TUG_GAME_SETTINGS__ || null;
  }

  readSettings() {
    const store = this.getSettingsStore();
    if (store && typeof store.read === "function") {
      return store.read() || {};
    }

    try {
      const raw = localStorage.getItem(this.config.settingsStorageKey) || "";
      if (!raw) return {};
      const parsed = JSON.parse(raw);
      return parsed && typeof parsed === "object" ? parsed : {};
    } catch (_) {
      return {};
    }
  }

  writeSettingsPatch(patch) {
    const store = this.getSettingsStore();
    if (store && typeof store.update === "function") {
      return store.update(patch || {});
    }

    const current = this.readSettings();
    const next = { ...current, ...(patch || {}) };
    try {
      localStorage.setItem(this.config.settingsStorageKey, JSON.stringify(next));
    } catch (_) {
      // ignore
    }
    return next;
  }

  getSavedZoomPercent() {
    const settings = this.readSettings();
    const num = Number(settings[this.config.zoom.settingsField]);
    if (!Number.isFinite(num)) return this.config.zoom.defaultPercent;
    return this.clamp(
      num,
      this.config.zoom.minPercent,
      this.config.zoom.maxPercent,
    );
  }

  getSavedVolumePercent() {
    const settings = this.readSettings();
    const num = Number(settings[this.config.audio.volumeField]);
    if (!Number.isFinite(num)) return this.config.audio.defaultPercent;
    return this.clamp(
      num,
      this.config.audio.minPercent,
      this.config.audio.maxPercent,
    );
  }

  getSavedMuteState() {
    const settings = this.readSettings();
    return !!settings[this.config.audio.muteField];
  }

  setupViewControls() {
    const fromMusicDrawer = (event) =>
      event.composedPath().some((node) => node.classList?.contains("tug-audio-drawer"));

    this.settingsCard = createSettingsCard({
      cluster: this.elements.viewControls,
      toggle: this.elements.viewSettingsBtn,
      panel: this.elements.viewControlsPanel,
      keepsOpen: ANSWER_CONTROLS,
      holdsOpen: (event) =>
        event.type === "keydown"
          ? document.body.classList.contains("tug-audio-drawer-open")
          : fromMusicDrawer(event),
      onOpenChange: (open) => {
        if (open) i18n.closeLangMenu?.();
      },
    });
    this.elements.audioToggleBtn?.addEventListener("click", () =>
      this.toggleMute(),
    );
    this.elements.volumeDownBtn?.addEventListener("click", () =>
      this.changeVolume(-this.config.audio.stepPercent),
    );
    this.elements.volumeUpBtn?.addEventListener("click", () =>
      this.changeVolume(this.config.audio.stepPercent),
    );

    this.elements.zoomOutBtn?.addEventListener("click", () =>
      this.changeZoom(-this.config.zoom.stepPercent),
    );
    this.elements.zoomInBtn?.addEventListener("click", () =>
      this.changeZoom(this.config.zoom.stepPercent),
    );

    this.elements.zoomLabel?.addEventListener("dblclick", () =>
      this.setZoom(this.config.zoom.defaultPercent),
    );

    bindFullscreenSwitch(this.elements.fullscreenBtn, {
      onChange: () => this.applyPendingAutoStartZoom(),
    });

    document.getElementById("langToggle")?.addEventListener("click", () => {
      if (this.settingsCard.isOpen) this.setViewControlsOpen(false);
    });

    document.addEventListener("keydown", (event) => {
      if (event.key === "Tab" && this.isSetupDialogOpen() && !this.isGuestGateOpen()) {
        this.trapSetupDialogFocus(event);
      }
    });

    this.syncBackgroundMusicSettings();
    this.updateVolumeControls();
    this.updateZoomControls();
    this.syncViewControlsMode();
  }

  isGuestGateOpen() {
    return document.body.classList.contains("guest-gate-open");
  }

  isSetupDialogOpen() {
    return Boolean(
      this.elements.startScreen &&
      window.getComputedStyle(this.elements.startScreen).display !== "none",
    );
  }

  setupDialogFocusableElements() {
    if (!this.elements.startModalContent) return [];

    return Array.from(
      this.elements.startModalContent.querySelectorAll(
        'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])',
      ),
    ).filter(
      (element) =>
        !element.closest("[hidden], [inert], details:not([open]) > :not(summary)") &&
        element.getClientRects().length > 0,
    );
  }

  setupDialogLanguageElements() {
    const selector = document.getElementById("languageSelector");
    if (!selector) return [];

    return Array.from(
      selector.querySelectorAll(
        selector.classList.contains("open") ? "#langToggle, .lang-btn" : "#langToggle",
      ),
    );
  }

  trapSetupDialogFocus(event) {
    const focusable = this.setupDialogFocusableElements();
    const dialog = this.elements.startModalContent;

    if (!dialog || focusable.length === 0) {
      event.preventDefault();
      dialog?.focus();
      return;
    }

    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    const active = document.activeElement;
    const flags = [
      ...this.setupDialogLanguageElements(),
      ...document.querySelectorAll("#cookieConsentBanner:not([hidden]) :is(a, button)"),
    ];
    const flagIndex = flags.indexOf(active);

    if (flagIndex !== -1) {
      event.preventDefault();
      (flags[flagIndex + (event.shiftKey ? -1 : 1)] || (event.shiftKey ? last : first)).focus();
      return;
    }

    if (event.shiftKey && (active === first || active === dialog || !dialog.contains(active))) {
      event.preventDefault();
      (flags[flags.length - 1] || last).focus();
      return;
    }

    if (!event.shiftKey && (active === last || !dialog.contains(active))) {
      event.preventDefault();
      (active === last && flags[0] ? flags[0] : first).focus();
    }
  }

  showSetupDialog({ captureFocus = true } = {}) {
    const screen = this.elements.startScreen;
    if (!screen) return;

    if (captureFocus) {
      this.setupReturnFocus = document.activeElement instanceof HTMLElement
        ? document.activeElement
        : null;
    }

    screen.removeAttribute("inert");
    screen.setAttribute("aria-hidden", "false");
    screen.style.display = "flex";
    document.body.classList.add("tug-modal-open");
    window.edugamesCookieConsent?.place("over", this.elements.startModalContent);

    window.requestAnimationFrame(() => {
      if (this.isGuestGateOpen()) return;

      const first = this.setupDialogFocusableElements()[0];
      (first || this.elements.startModalContent)?.focus({ preventScroll: true });
    });
  }

  hideSetupDialog({ restoreFocus = false } = {}) {
    const screen = this.elements.startScreen;
    if (!screen) return;

    if (document.activeElement instanceof HTMLElement && screen.contains(document.activeElement)) {
      document.activeElement.blur();
    }

    screen.style.display = "none";
    screen.setAttribute("aria-hidden", "true");
    screen.setAttribute("inert", "");
    document.body.classList.remove("tug-modal-open");
    window.edugamesCookieConsent?.place("away");

    if (restoreFocus && this.setupReturnFocus instanceof HTMLElement && document.contains(this.setupReturnFocus)) {
      this.setupReturnFocus.focus();
    }

    this.setupReturnFocus = null;
  }

  isCompactViewControlsMode() {
    if (window.matchMedia) {
      return (
        window.matchMedia("(max-width: 1180px)").matches ||
        window.matchMedia("(hover: none) and (pointer: coarse)").matches
      );
    }
    return window.innerWidth <= 1180;
  }

  syncViewControlsMode() {
    const viewControls = this.elements.viewControls;
    const settingsBtn = this.elements.viewSettingsBtn;
    if (!viewControls || !settingsBtn) return;

    viewControls.classList.toggle(
      "is-compact-layout",
      this.isCompactViewControlsMode(),
    );
  }

  setViewControlsOpen(open) {
    this.settingsCard?.setOpen(open);
  }

  async enterFullscreenIfAvailable() {
    if (!document.fullscreenElement && document.documentElement?.requestFullscreen) {
      try {
        await document.documentElement.requestFullscreen();
      } catch (_) {}
    }
  }

  changeVolume(deltaPercent) {
    const next = this.state.volumePercent + deltaPercent;
    this.setVolume(next, { unmute: true });
  }

  setVolume(percent, options = {}) {
    const { unmute = false } = options;
    const next = this.clamp(
      percent,
      this.state.volumeMinPercent,
      this.state.volumeMaxPercent,
    );

    this.state.volumePercent = next;

    if (next <= 0) {
      this.state.isMuted = true;
    } else if (unmute) {
      this.state.isMuted = false;
    }

    this.persistAudioSettings();
    this.syncBackgroundMusicSettings();
    this.updateVolumeControls();

    if (this.state.musicActive) {
      this.playBackgroundMusic();
      this.warmUpFeedbackAudio();
    }
  }

  toggleMute() {
    const willMute = !this.state.isMuted;
    this.state.isMuted = willMute;

    if (!willMute && this.state.volumePercent <= 0) {
      this.state.volumePercent = this.config.audio.defaultPercent;
    }

    this.persistAudioSettings();
    this.syncBackgroundMusicSettings();
    this.updateVolumeControls();

    if (this.state.musicActive) {
      this.playBackgroundMusic();
      this.warmUpFeedbackAudio();
    }
  }

  persistAudioSettings() {
    this.writeSettingsPatch({
      [this.config.audio.volumeField]: this.state.volumePercent,
      [this.config.audio.muteField]: this.state.isMuted,
    });
  }

  syncBackgroundMusicSettings() {
    const bg = this.elements.backgroundMusic;
    if (!bg) return;

    bg.volume = this.clamp(this.state.volumePercent, 0, 100) / 100;
    bg.muted = this.state.isMuted;
  }

  playBackgroundMusic(options = {}) {
    const bg = this.elements.backgroundMusic;
    if (!bg || this.state.isMuted) return;

    this.warmMedia(bg);

    try {
      if (options.restart) bg.currentTime = 0;
      bg.play().catch(() => {});
    } catch (_) {}
  }

  pauseBackgroundMusic() {
    this.state.musicActive = false;
    this.elements.backgroundMusic?.pause();
  }

  getFeedbackSoundSrc(type) {
    const configured = window.__GAME_CONFIG__?.feedbackSounds?.[type];
    const fallback = this.config.feedbackSounds[type];

    return String(configured || fallback || "").trim();
  }

  getFeedbackAudio(type) {
    const src = this.getFeedbackSoundSrc(type);
    if (!src || typeof Audio === "undefined") return null;

    if (
      !this.feedbackAudios[type] ||
      this.feedbackAudios[type].getAttribute("src") !== src
    ) {
      const audio = new Audio();
      audio.setAttribute("src", src);
      audio.preload = "auto";
      this.feedbackAudios[type] = audio;
    }

    return this.feedbackAudios[type];
  }

  // Create the feedback audio up front so the first answer does not wait for the
  // sound file to be fetched.
  warmUpFeedbackAudio() {
    if (this.state.isMuted || this.state.volumePercent <= 0) return;

    ["correct", "wrong"].forEach((type) => this.getFeedbackAudio(type));
  }

  playFeedbackSound(type) {
    if (this.state.isMuted || this.state.volumePercent <= 0) return;

    const audio = this.getFeedbackAudio(type);
    if (!audio) return;

    try {
      audio.pause();
      audio.currentTime = 0;
      audio.volume = this.clamp(this.state.volumePercent, 0, 100) / 100;
      audio.muted = false;
      audio.play().catch(() => {});
    } catch (_) {}
  }

  updateVolumeControls() {
    const effectivePercent = this.state.isMuted ? 0 : this.state.volumePercent;
    const labelMute = i18n.t("muteSound");
    const labelUnmute = i18n.t("unmuteSound");
    const labelVolDown = i18n.t("volumeDown");
    const labelVolUp = i18n.t("volumeUp");

    if (this.elements.volumeLabel) {
      this.elements.volumeLabel.textContent = `${effectivePercent}%`;
    }

    const toggleBtn = this.elements.audioToggleBtn;
    if (toggleBtn) {
      toggleBtn.dataset.audioState = effectivePercent <= 0 ? "off" : "on";
      toggleBtn.classList.toggle("is-active", effectivePercent <= 0);
      const toggleLabel = effectivePercent <= 0 ? labelUnmute : labelMute;
      toggleBtn.setAttribute("aria-label", toggleLabel);
      toggleBtn.setAttribute("title", toggleLabel);
      toggleBtn.setAttribute(
        "aria-pressed",
        effectivePercent <= 0 ? "true" : "false",
      );
    }

    if (this.elements.volumeDownBtn) {
      this.elements.volumeDownBtn.disabled = this.state.volumePercent <= this.state.volumeMinPercent;
      this.elements.volumeDownBtn.setAttribute("aria-label", labelVolDown);
      this.elements.volumeDownBtn.setAttribute("title", labelVolDown);
    }

    if (this.elements.volumeUpBtn) {
      this.elements.volumeUpBtn.disabled = this.state.volumePercent >= this.state.volumeMaxPercent;
      this.elements.volumeUpBtn.setAttribute("aria-label", labelVolUp);
      this.elements.volumeUpBtn.setAttribute("title", labelVolUp);
    }
  }

  changeZoom(deltaPercent) {
    // A step starts from the number on screen, as the derived floor requires.
    // While the render ceiling is holding the board below the stored choice, a
    // step down starts from that stored choice instead, so a teacher's 140 walks
    // down one step at a time rather than collapsing to the capped display.
    const base =
      deltaPercent < 0 &&
      this.state.effectiveZoomPercent < this.state.zoomPercent
        ? this.state.zoomPercent
        : this.state.effectiveZoomPercent;

    this.setZoom(base + deltaPercent);
  }

  setZoom(percent) {
    // The write is clamped to the configured range and the render to the
    // derived floor: a step the floor absorbs still stores what the teacher
    // asked for, so no number the target-size math produced is ever saved.
    const stored = this.clamp(
      percent,
      this.config.zoom.minPercent,
      this.state.zoomMaxPercent,
    );
    const next = this.renderZoomPercent(stored);

    if (
      stored === this.state.zoomPercent &&
      next === this.state.effectiveZoomPercent
    ) {
      this.updateZoomControls();
      return;
    }

    this.state.zoomPercent = stored;
    this.state.effectiveZoomPercent = next;
    this.writeSettingsPatch({ [this.config.zoom.settingsField]: stored });

    this.fitBoardToViewport();
    this.autoFitAllProblemTexts();
    this.autoFitAllOptionTexts();
  }

  updateZoomControls() {
    if (this.elements.zoomLabel) {
      this.elements.zoomLabel.textContent = `${this.state.effectiveZoomPercent}%`;
    }

    if (this.elements.zoomOutBtn) {
      this.elements.zoomOutBtn.disabled =
        this.state.zoomPercent <= this.config.zoom.minPercent ||
        (this.state.effectiveZoomPercent <= this.state.zoomMinPercent &&
          this.state.zoomPercent <= this.state.zoomMinPercent);
    }

    if (this.elements.zoomInBtn) {
      const atCeiling =
        this.state.effectiveZoomPercent >= this.state.zoomRenderCeilingPercent;

      this.elements.zoomInBtn.disabled =
        atCeiling ||
        this.state.effectiveZoomPercent >= this.state.zoomMaxPercent;

      const label =
        atCeiling &&
        this.state.zoomRenderCeilingPercent < this.state.zoomMaxPercent
          ? i18n.t("zoomAtFit")
          : i18n.t("zoomIn");

      this.elements.zoomInBtn.setAttribute("aria-label", label);
      this.elements.zoomInBtn.setAttribute("title", label);
    }
  }

  // The shell clips what the fit already scaled up, so a percentage above the
  // fit paints board nobody can reach. The ceiling is rendered, never stored:
  // `setZoom` and the fit both persist against `zoomMaxPercent`.
  renderZoomPercent(storedPercent) {
    return Math.min(
      Math.max(storedPercent, this.state.zoomMinPercent),
      this.state.zoomRenderCeilingPercent,
    );
  }

  deriveZoomRenderCeilingPercent(fitScale, availW, availH, baseW, baseH) {
    if (!(fitScale > 0)) return this.config.zoom.maxPercent;

    const headroom = Math.min(
      availW / (baseW * fitScale),
      availH / (baseH * fitScale),
    );

    if (!Number.isFinite(headroom) || !(headroom > 0)) {
      return this.config.zoom.maxPercent;
    }

    return this.clamp(
      Math.floor(headroom * 100),
      100,
      this.config.zoom.maxPercent,
    );
  }

  disableCopyPaste() {
    document.addEventListener("copy", (e) => e.preventDefault());
    document.addEventListener("cut", (e) => e.preventDefault());
    document.addEventListener("paste", (e) => e.preventDefault());

    document.addEventListener("selectstart", (e) => {
      if (e.target.tagName !== "INPUT") {
        e.preventDefault();
      }
    });

    document.onselectstart = function () {
      return false;
    };

    document.body.style.userSelect = "none";
    document.body.style.webkitUserSelect = "none";
    document.body.style.mozUserSelect = "none";
    document.body.style.msUserSelect = "none";
  }

  setupSecurityMeasures() {
    document.addEventListener("edugames:security-violation", (event) => {
      this.onDevToolsDetected(event.detail?.reason || "global");
    });

    document.addEventListener("contextmenu", (e) => e.preventDefault());

    document.addEventListener(
      "keydown",
      (e) => {
        const key = String(e.key || "").toLowerCase();
        const isF12 = e.key === "F12";
        const isInspectCombo =
          (e.ctrlKey && e.shiftKey && (key === "i" || key === "j" || key === "c")) ||
          (e.metaKey && e.altKey && key === "i");
        const isViewSource =
          (e.ctrlKey && (key === "u" || key === "s")) ||
          (e.metaKey && key === "u");

        // View-source / save shortcuts are blocked but must not pause the game:
        // only genuine devtools combos trigger the warning.
        if (isF12 || isInspectCombo) {
          e.preventDefault();
          e.stopPropagation();
          this.onDevToolsDetected("shortcut");
          return false;
        }

        if (isViewSource) {
          e.preventDefault();
          e.stopPropagation();
          return false;
        }
      },
      true,
    );
  }

  onDevToolsDetected(reason = "unknown") {
    if (this.state.devtoolsDetected) return;
    this.state.devtoolsDetected = true;

    const wasActive = this.state.isActive && !this.state.gameEnded;
    const pausedAt = Date.now();

    if (wasActive) {
      homeCardRound.pause();
      this.state.isActive = false;
      this.updateSideEnabledStates();
    }

    this.pauseBackgroundMusic();

    const msg =
      i18n.t("devToolsWarning") || "Developer tools detected! Game paused.";

    if (this.elements.countdown) {
      this.elements.countdown.style.display = "flex";
      this.elements.countdown.classList.remove("go");
      this.elements.countdown.textContent = msg;
    }
    this.setSetupStatusMessage(msg, "danger");

    setTimeout(() => {
      this.state.devtoolsDetected = false;

      // The pause must be recoverable: resume the round and shift the start time
      // by the paused span so the elapsed time is not double-counted.
      if (wasActive && !this.state.gameEnded) {
        if (this.state.startTime) {
          this.state.startTime += Date.now() - pausedAt;
        }

        this.state.isActive = true;
        homeCardRound.resume();
        this.updateSideEnabledStates();
        this.updateTimerDisplay();

        this.state.musicActive = true;
        this.syncBackgroundMusicSettings();
        this.playBackgroundMusic();
      }

      const countdownEl = this.elements.countdown;
      if (countdownEl && countdownEl.textContent === msg) {
        countdownEl.textContent = "";
        countdownEl.style.display = "none";
      }

      this.setSetupStatusMessage("");
    }, 1500);
  }

  async startGame() {
    // Guarded: the awaits below let a second click start a parallel countdown.
    if (this.isStarting) return;
    if (!this.validateTeamNameInputs()) return;
    this.isStarting = true;
    const attempt = (this.startAttempt = (this.startAttempt || 0) + 1);
    if (this.elements.startGameBtn) this.elements.startGameBtn.disabled = true;

    try {
      this.setSetupStatusMessage("");
      this.state.pendingAutoStartZoom = true;

      // Requested inside the click task so the transient user activation is
      // still valid; the countdown must not wait for the promise to settle.
      const fullscreenRequest = this.enterFullscreenIfAvailable();
      this.scheduleAutoStartZoom();

      this.syncTimeSelectionFromUi();
      this.syncTeamNamesFromInputs();

      if (this.guestGateBlocked()) return;

      this.prepareRound();
      this.startCountdown();

      if (!(await this.ensureQuestionsReady())) {
        this.state.pendingAutoStartZoom = false;
        this.abortCountdown(i18n.t("questionsLoadError"));
        return;
      }

      await fullscreenRequest;

      await this.trackStartedRound();
    } finally {
      if (attempt === this.startAttempt) this.releaseStartButtons();
    }
  }

  resetGame() {
    this.confettiTimers?.forEach((timer) => clearTimeout(timer));
    this.confettiTimers = [];
    homeCardRound.stop();
    this.setSetupStatusMessage("");
    this.state.position = 0;
    this.state.isActive = false;
    this.state.scores = { left: 0, right: 0 };
    this.state.locks = { left: false, right: false };
    this.state.correctHash = { left: "", right: "" };
    this.state.mathAnswers = { left: null, right: null };
    this.state.mathInputValues = { left: "", right: "" };
    this.state.promptKinds = { left: "quiz", right: "quiz" };

    this.state.startTime = null;
    this.state.elapsedTime = 0;
    this.state.timeUp = false;
    this.state.gameEnded = false;
    this.state.lastResult = null;
    this.state.roundToken = "";
    this.state.roundResultSubmitted = false;
    this.roundStart = null;

    this.resetQuestionOrders();

    if (this.elements.leftQuizKeypad)
      this.elements.leftQuizKeypad.innerHTML = "";
    if (this.elements.rightQuizKeypad)
      this.elements.rightQuizKeypad.innerHTML = "";
    if (this.elements.leftQuizKeypad) {
      this.elements.leftQuizKeypad.dataset.optionCount = "0";
    }
    if (this.elements.rightQuizKeypad) {
      this.elements.rightQuizKeypad.dataset.optionCount = "0";
    }

    ["left", "right"].forEach((side) => {
      this.setPromptType(side, "");
      const answerDisplay = this.elements[`${side}MathAnswerDisplay`];
      const mathKeypad = this.elements[`${side}MathKeypad`];
      const compareKeypad = this.elements[`${side}CompareKeypad`];

      if (answerDisplay) {
        answerDisplay.hidden = true;
        answerDisplay.classList.remove("correct", "wrong", "shake");
      }

      if (mathKeypad) {
        mathKeypad.hidden = true;
      }

      if (compareKeypad) {
        compareKeypad.hidden = true;
        compareKeypad
          .querySelectorAll(".compare-btn")
          .forEach((btn) => btn.classList.remove("correct", "wrong", "shake"));
      }
    });

    this.elements.leftProblemBox?.classList.remove(
      "correct",
      "wrong",
      "is-game-over",
    );
    this.elements.rightProblemBox?.classList.remove(
      "correct",
      "wrong",
      "is-game-over",
    );

    this.leavePicturePanel("left");
    this.leavePicturePanel("right");

    this.markQuestionLanguage(this.elements.leftProblemText, false);
    this.markQuestionLanguage(this.elements.rightProblemText, false);

    if (this.elements.leftProblemText) {
      this.elements.leftProblemText.textContent = i18n.t("questionPlaceholder");
    }
    if (this.elements.rightProblemText) {
      this.elements.rightProblemText.textContent = i18n.t("questionPlaceholder");
    }

    if (this.elements.leftProblemImage) {
      this.elements.leftProblemImage.src = "";
      this.elements.leftProblemImage.alt = "";
      this.elements.leftProblemImage.style.display = "none";
    }
    if (this.elements.rightProblemImage) {
      this.elements.rightProblemImage.src = "";
      this.elements.rightProblemImage.alt = "";
      this.elements.rightProblemImage.style.display = "none";
    }

    this.updateMathAnswerDisplays();
    this.clearScoreResultChips();
    this.clearPanelResults();

    this.updateScores();
    this.updateRopePosition();
    this.updateTimerDisplay(true);
    this.updateSideEnabledStates();
    this.applyConfiguredTeamsToUi();

    if (this.timerInterval) {
      clearInterval(this.timerInterval);
      this.timerInterval = null;
    }

    this.clearCountdownTimers();

    document.querySelectorAll(".confetti").forEach((c) => c.remove());
  }

  async ensureQuestionsReady() {
    if (this.isMathMode()) {
      return true;
    }

    this.questionsAwaited = true;

    try {
      await this.waitForQuestionsLoad();

      if (!this.quizDatabase.length) {
        this.loadQuestions();
        await this.waitForQuestionsLoad();
      }

      if (!this.quizDatabase.length) {
        this.setSetupStatusMessage(i18n.t("questionsLoadError"), "warning");
        return false;
      }

      if (
        window.__GAME_CONFIG__?.freshQuestionsEachRound === true &&
        this.questionsPlayed &&
        !this.state.isActive
      ) {
        this.refreshQuestions();
      }

      this.setSetupStatusMessage("");
      return true;
    } finally {
      this.questionsAwaited = false;
    }
  }

  syncTeamNamesFromInputs() {
    const activeInputs = this.getActiveTeamInputs();
    const leftName = this.sanitizeTeamName(activeInputs.left?.value);
    const rightName = this.sanitizeTeamName(activeInputs.right?.value);

    this.state.customTeamNames.left = this.isCustomTeamInput("left", leftName);
    this.state.customTeamNames.right = this.isCustomTeamInput("right", rightName);
    this.state.leftTeamName = leftName || this.getTeamDefaultName("left");
    this.state.rightTeamName = rightName || this.getTeamDefaultName("right");

    this.syncInputsFromConfiguredTeams();
    this.applyConfiguredTeamsToUi();
  }

  /*
   * On game over both panels drop the question row and the keypad, and the body
   * of each panel announces the same thing: the winning team (or the draw). The
   * result belongs in the panel body, never in the question row above it.
   */
  renderGameOverQuestionPanels(result) {
    const { winnerSide, isDraw, isNoAction } = result || {};
    const isSharedDraw = Boolean(isDraw || isNoAction);
    const winnerName = isSharedDraw
      ? ""
      : String(this.state[`${winnerSide}TeamName`] || "");
    const status = isSharedDraw ? i18n.t("drawStatus") : i18n.t("winnerStatus");

    ["left", "right"].forEach((side) => {
      const problemBox = this.elements[`${side}ProblemBox`];
      const problemText = this.elements[`${side}ProblemText`];
      const problemImage = this.elements[`${side}ProblemImage`];
      const panelResult = this.elements[`${side}PanelResult`];
      const panelResultTeam = this.elements[`${side}PanelResultTeam`];
      const panelResultStatus = this.elements[`${side}PanelResultStatus`];

      problemBox?.classList.remove("correct", "wrong");
      problemBox?.classList.add("is-game-over");
      this.leavePicturePanel(side);

      if (problemText) {
        this.markQuestionLanguage(problemText, false);
        problemText.textContent = "";
      }

      if (problemImage) {
        problemImage.src = "";
        problemImage.alt = "";
        problemImage.style.display = "none";
      }

      [
        this.elements[`${side}QuizKeypad`],
        this.elements[`${side}MathAnswerDisplay`],
        this.elements[`${side}MathKeypad`],
        this.elements[`${side}CompareKeypad`],
      ].forEach((node) => {
        if (node) {
          node.hidden = true;
        }
      });

      if (this.elements[`${side}QuizKeypad`]) {
        this.elements[`${side}QuizKeypad`].innerHTML = "";
      }

      if (panelResultTeam) {
        panelResultTeam.textContent = winnerName;
      }

      if (panelResultStatus) {
        panelResultStatus.textContent = status;
      }

      if (panelResult) {
        panelResult.dataset.winner = isSharedDraw ? "draw" : winnerSide;
        panelResult.hidden = false;
      }
    });

    this.renderScoreResultChips(result);
  }

  renderScoreResultChips(result) {
    const { winnerSide, isDraw, isNoAction } = result || {};
    const hasWinner = !isDraw && !isNoAction && (winnerSide === "left" || winnerSide === "right");

    ["left", "right"].forEach((side) => {
      const chip = this.elements[`${side}ResultChip`];
      const text = this.elements[`${side}ResultText`];
      if (!chip) return;

      const isWinner = hasWinner && winnerSide === side;
      chip.hidden = !isWinner;

      if (text) {
        text.textContent = isWinner ? i18n.t("winnerStatus") : "";
      }
    });
  }

  clearPanelResults() {
    ["left", "right"].forEach((side) => {
      const panelResult = this.elements[`${side}PanelResult`];
      const panelResultTeam = this.elements[`${side}PanelResultTeam`];
      const panelResultStatus = this.elements[`${side}PanelResultStatus`];

      if (panelResult) {
        panelResult.hidden = true;
        delete panelResult.dataset.winner;
      }
      if (panelResultTeam) panelResultTeam.textContent = "";
      if (panelResultStatus) panelResultStatus.textContent = "";
    });
  }

  clearScoreResultChips() {
    ["left", "right"].forEach((side) => {
      const chip = this.elements[`${side}ResultChip`];
      const text = this.elements[`${side}ResultText`];

      if (chip) chip.hidden = true;
      if (text) text.textContent = "";
    });
  }

  syncInputsFromConfiguredTeams() {
    this.getAllTeamInputs().forEach(([side, input]) => {
      if (!input) return;

      input.value = this.state.customTeamNames[side]
        ? this.sanitizeTeamName(this.state[`${side}TeamName`])
        : this.getTeamDefaultName(side);
    });
  }

  applyConfiguredTeamsToUi() {
    if (this.elements.leftTeamHeader) {
      this.elements.leftTeamHeader.textContent = this.state.leftTeamName;
    }
    if (this.elements.rightTeamHeader) {
      this.elements.rightTeamHeader.textContent = this.state.rightTeamName;
    }
  }

  hideWinnerDisplay() {
    this.resultWindow?.close();

    if (this.guestGateTimer) {
      window.clearTimeout(this.guestGateTimer);
      this.guestGateTimer = null;
      this.flushGuestGate();
    }

    if (this.elements.gameBoard) {
      this.elements.gameBoard.removeAttribute("inert");
    }

    document.body.classList.remove("is-tug-game-over", "is-tug-result-open");

    this.resetCopyGameLinkFeedback();
  }

  resetCopyGameLinkFeedback() {
    window.clearTimeout(this.copyLinkFeedbackTimer);
    this.copyLinkFeedbackTimer = null;

    if (this.elements.copyGameLinkBtn) {
      this.elements.copyGameLinkBtn.classList.remove("is-copied");
    }
    if (this.elements.copyGameLinkText) {
      this.elements.copyGameLinkText.textContent = i18n.t("copyGameLinkText");
    }
  }

  async copyGameLink() {
    if (!(await copyText(window.location.href))) {
      return;
    }

    if (this.elements.copyGameLinkBtn) {
      this.elements.copyGameLinkBtn.classList.add("is-copied");
    }
    if (this.elements.copyGameLinkText) {
      this.elements.copyGameLinkText.textContent = i18n.t("copyGameLinkCopied");
    }

    window.clearTimeout(this.copyLinkFeedbackTimer);
    this.copyLinkFeedbackTimer = window.setTimeout(() => {
      this.resetCopyGameLinkFeedback();
    }, 1800);
  }

  prepareRound() {
    this.hideSetupDialog();

    this.clearResultSaveNotice();

    this.recentPrompts.reset();
    this.hideWinnerDisplay();
    this.elements.gameBoard?.focus?.({ preventScroll: true });
    this.hideWinVideos();
    this.showRopeVideo();
    this.warmUpFeedbackAudio();
    this.playRopeVideo();
    this.resetGame();
  }

  async replayGame() {
    if (this.isStarting) return;
    this.isStarting = true;
    const attempt = (this.startAttempt = (this.startAttempt || 0) + 1);
    if (this.elements.playAgainBtn) this.elements.playAgainBtn.disabled = true;

    try {
      const fullscreenRequest = this.enterFullscreenIfAvailable();

      if (this.guestGateBlocked()) return;

      this.prepareRound();
      this.startCountdown();

      if (!(await this.ensureQuestionsReady())) {
        this.abortCountdown(i18n.t("questionsLoadError"));
        return;
      }

      await fullscreenRequest;

      await this.trackStartedRound();
    } finally {
      if (attempt === this.startAttempt) this.releaseStartButtons();
    }
  }

  async trackStartedRound() {
    const tracked = this.beginRoundTracking();
    const round = this.roundStart;

    this.releaseStartButtonsOnceActive();
    await tracked;

    if (this.roundStart === round && this.roundQuotaRefused) {
      this.abortCountdown();
    }
  }

  releaseStartButtonsOnceActive() {
    if (this.roundStart && this.state.startTime) this.releaseStartButtons();
  }

  releaseStartButtons() {
    this.isStarting = false;
    [this.elements.startGameBtn, this.elements.playAgainBtn].forEach((button) => {
      if (button) button.disabled = false;
    });
  }

  openSettings() {
    this.hideWinnerDisplay();
    this.hideWinVideos();
    this.showRopeVideo();
    this.resetGame();
    this.syncInputsFromConfiguredTeams();
    this.setActiveSetupStep(0);
    this.pauseBackgroundMusic();

    this.showSetupDialog();

    this.fitBoardToViewport();
  }

  startCountdown() {
    // The first number must be on screen in the paint that follows the click,
    // so it is written before the ticker starts and the ticker resumes at the
    // next value.
    let count = this.config.countdownStart - 1;

    this.clearCountdownTimers();

    if (this.elements.countdown) {
      this.elements.countdown.style.display = "flex";
      this.elements.countdown.classList.remove("go");
      this.elements.countdown.textContent = i18n.getCountdown(
        this.config.countdownStart,
      );
    }

    this.state.musicActive = true;
    this.syncBackgroundMusicSettings();
    this.playBackgroundMusic({ restart: true });

    this.countdownInterval = setInterval(() => {
      if (!this.elements.countdown) return;

      if (count > 0) {
        this.elements.countdown.textContent = i18n.getCountdown(count);
        count--;
        return;
      }

      this.elements.countdown.textContent = i18n.getCountdown("go");
      this.elements.countdown.classList.add("go");
      clearInterval(this.countdownInterval);
      this.countdownInterval = null;

      this.countdownTimeout = setTimeout(() => {
        this.countdownTimeout = null;
        this.activateRoundWhenReady();
      }, 800);
    }, 1000);
  }

  activateRoundWhenReady() {
    if (
      !this.isMathMode() &&
      (this.questionsAwaited || !this.state.questionsLoaded)
    ) {
      this.countdownReadyTimeout = setTimeout(
        () => this.activateRoundWhenReady(),
        100,
      );
      return;
    }

    this.countdownReadyTimeout = null;

    if (this.elements.countdown)
      this.elements.countdown.style.display = "none";

    this.abortQuestionsRefresh();
    this.questionsPlayed = true;

    this.state.isActive = true;
    this.state.startTime = Date.now();
    homeCardRound.start({ until: this.roundStart ?? this.nextRoundStart() });
    this.releaseStartButtonsOnceActive();
    this.updateSideEnabledStates();

    this.startTimer();
    this.generateRoundPrompt("left");
    this.generateRoundPrompt("right");
  }

  nextRoundStart() {
    return new Promise((resolve) => {
      this.onRoundStart = resolve;
    });
  }

  abortCountdown(message = "") {
    homeCardRound.stop();
    this.hideWinnerDisplay();
    this.hideWinVideos();
    this.showRopeVideo();
    this.clearCountdownTimers();

    if (this.timerInterval) {
      clearInterval(this.timerInterval);
      this.timerInterval = null;
    }

    if (this.elements.countdown) {
      this.elements.countdown.textContent = "";
      this.elements.countdown.classList.remove("go");
      this.elements.countdown.style.display = "none";
    }

    this.pauseBackgroundMusic();
    this.state.isActive = false;
    this.state.startTime = null;
    this.updateSideEnabledStates();
    this.showSetupDialog();
    this.setSetupStatusMessage(message, "warning");
  }

  clearCountdownTimers() {
    if (this.countdownInterval) {
      clearInterval(this.countdownInterval);
      this.countdownInterval = null;
    }

    if (this.countdownTimeout) {
      clearTimeout(this.countdownTimeout);
      this.countdownTimeout = null;
    }

    if (this.countdownReadyTimeout) {
      clearTimeout(this.countdownReadyTimeout);
      this.countdownReadyTimeout = null;
    }
  }

  startTimer() {
    // Never leak a previous ticker: only the last id is tracked on `this`.
    if (this.timerInterval) {
      clearInterval(this.timerInterval);
      this.timerInterval = null;
    }

    this.timerInterval = setInterval(() => {
      if (this.state.isActive && this.state.startTime) {
        this.state.elapsedTime = Date.now() - this.state.startTime;
        this.updateTimerDisplay();

        if (
          this.state.timeLimitMs > 0 &&
          this.state.elapsedTime >= this.state.timeLimitMs
        ) {
          this.state.timeUp = true;
          this.endGame("time");
        }
      }
    }, 100);
  }

  formatTime(ms) {
    const safeMs = Math.max(0, Math.floor(ms || 0));
    const totalSeconds = Math.floor(safeMs / 1000);
    const minutes = Math.floor(totalSeconds / 60);
    const seconds = totalSeconds % 60;
    return `${String(minutes).padStart(2, "0")}:${String(seconds).padStart(
      2,
      "0",
    )}`;
  }

  updateTimerDisplay(forceZero = false) {
    const elapsed = forceZero ? 0 : this.state.elapsedTime;
    let displayMs = elapsed;
    let remainingSeconds = null;

    if (this.state.timeLimitMs > 0) {
      const remainingMs = Math.max(0, this.state.timeLimitMs - elapsed);
      displayMs = remainingMs;
      remainingSeconds = Math.ceil(remainingMs / 1000);
    }

    const timeStr = this.formatTime(displayMs);

    if (this.elements.gameTimer && this.elements.gameTimer.textContent !== timeStr) {
      this.elements.gameTimer.textContent = timeStr;
    }

    const timerDisplay = this.elements.timerDisplay;
    if (timerDisplay) {
      if (remainingSeconds === null) {
        timerDisplay.classList.remove("warning", "critical");
      } else {
        const isCritical = remainingSeconds <= 10;
        timerDisplay.classList.toggle(
          "warning",
          !isCritical && remainingSeconds <= 30,
        );
        timerDisplay.classList.toggle("critical", isCritical);
      }
    }
  }

  shuffleArray(array) {
    for (let i = array.length - 1; i > 0; i--) {
      const j = Math.floor(Math.random() * (i + 1));
      [array[i], array[j]] = [array[j], array[i]];
    }
    return array;
  }

  fastHash(text) {
    let hash = 5381;
    const s = String(text ?? "");
    for (let i = 0; i < s.length; i++) {
      hash = (hash << 5) + hash + s.charCodeAt(i);
    }
    return (hash >>> 0).toString(36);
  }

  normalizeMathExpression(value) {
    return String(value || "")
      .replace(/^`+/, "")
      .replace(/`+$/, "")
      .replace(/^\s*\\\(/, "")
      .replace(/\\\)\s*$/, "")
      .trim()
      .replace(/\\frac\s*\{([^{}]+)\}\s*\{([^{}]+)\}/g, "($1)/($2)")
      .replace(/\\sqrt\s*\{([^{}]+)\}/g, "sqrt($1)")
      .replace(/\\sum_\{([^{}]+)\}\^\{([^{}]+)\}/g, "sum_($1)^($2)")
      .replace(/\\sum\b/g, "sum")
      .replace(/\\pi\b/g, "pi")
      .replace(/\\times\b/g, "xx")
      .replace(/\\div\b/g, "/")
      .replace(/[\u00D7\u2715\u2716]/g, " xx ")
      .replace(/[\u00F7]/g, "/")
      .replace(/\s{2,}/g, " ");
  }

  normalizeMathText(value) {
    return String(value || "").replace(/\\\((.+?)\\\)/g, "`$1`");
  }

  hasRenderableText(node) {
    if (!node) return false;
    return String(node.textContent || "").trim() !== "";
  }

  appendLineBreakIfNeeded(container) {
    if (!container || !container.lastChild) return;
    const last = container.lastChild;
    if (last.nodeType === 1 && last.tagName === "BR") return;
    container.appendChild(document.createElement("br"));
  }

  renderTextWithMath(container, value, options = {}) {
    if (!container) return;
    // Convert legacy \(...\) LaTeX delimiters to backticks first, then defer to
    // the shared renderer (math segmentation + newline -> <br>). This fixes the
    // former blob bug where plain multi-line text lost its line breaks.
    const source = this.normalizeMathText(value);

    if (
      window.QuizMathJax &&
      typeof window.QuizMathJax.renderRichText === "function"
    ) {
      window.QuizMathJax.renderRichText(container, source, {
        ...options,
        inlineClass: "quiz-formula-inline",
        blockClass: "quiz-formula-block",
        flowClass: "quiz-rich-text",
      });
    }
  }

  markCalculation(textEl, value) {
    const text = String(value ?? "").replace(/[\t\u00a0\u202f ]+/g, " ").trim();
    const isCalculation = CALCULATION.test(text);

    textEl.classList.toggle("is-calculation", isCalculation);
    if (!isCalculation) return;

    const steps = text
      .replace(/\d (?=\d)/g, (gap, at) =>
        isOneNumber(text.slice(0, at + 1), text.slice(at + 2)) ? gap : `${gap}\n`,
      )
      .replace(/, /g, ", \n")
      .replace(BEFORE_SPACED_OPERATOR, "$1 \n")
      .replace(BEFORE_OPERATOR, "$1\n")
      .split("\n");

    textEl.firstElementChild?.replaceChildren(
      ...steps.flatMap((step, index) => {
        const part = document.createElement("span");
        part.textContent = step.trim();
        if (index === steps.length - 1) return [part];

        return [part, step.endsWith(" ") ? " " : document.createElement("wbr")];
      }),
    );
  }

  resetQuestionWrap(textEl) {
    textEl.classList.remove("is-force-wrap");
    textEl.classList.toggle("is-one-line", textEl.classList.contains("is-calculation"));
  }

  fitCalculation(textEl, leastPx, search) {
    const oneLinePx = search();
    if (oneLinePx >= leastPx || !textEl.classList.contains("is-one-line")) return oneLinePx;

    textEl.classList.remove("is-one-line");
    const brokenPx = search();
    if (oneLinePx === null || brokenPx > oneLinePx) return brokenPx;

    textEl.classList.add("is-one-line");

    return oneLinePx;
  }

  generateRoundPrompt(side) {
    if (this.isMathMode()) {
      this.generateMathPrompt(side);
      return;
    }

    this.generateQuiz(side);
  }

  getDigitRange() {
    return digitRange(this.state.digitLevel);
  }

  getRandomMathOperation() {
    const operations = Array.from(this.state.selectedOperations || []);
    if (!operations.length) {
      return "+";
    }

    return operations[Math.floor(Math.random() * operations.length)] || "+";
  }

  randomInt(min, max) {
    const safeMin = Math.min(min, max);
    const safeMax = Math.max(min, max);
    return Math.floor(Math.random() * (safeMax - safeMin + 1)) + safeMin;
  }

  buildFreshPrompt(operation) {
    const range = this.getDigitRange();

    return this.recentPrompts.pick(() =>
      operation === "compare"
        ? buildComparePrompt(range)
        : buildArithmeticPrompt(operation, range),
    );
  }

  showInputMode(side, kind) {
    const quizKeypad = this.elements[`${side}QuizKeypad`];
    const answerDisplay = this.elements[`${side}MathAnswerDisplay`];
    const mathKeypad = this.elements[`${side}MathKeypad`];
    const compareKeypad = this.elements[`${side}CompareKeypad`];

    if (quizKeypad) {
      quizKeypad.hidden = kind !== "quiz";
    }

    if (answerDisplay) {
      answerDisplay.hidden = kind !== "math";
    }

    if (mathKeypad) {
      mathKeypad.hidden = kind !== "math";
    }

    if (compareKeypad) {
      compareKeypad.hidden = kind !== "compare";
      compareKeypad
        .querySelectorAll(".compare-btn")
        .forEach((btn) => btn.classList.remove("correct", "wrong", "shake"));
    }
  }

  updateMathAnswerDisplays() {
    ["left", "right"].forEach((side) => {
      const display = this.elements[`${side}MathAnswerDisplay`];
      if (!display) return;

      const value = String(this.state.mathInputValues[side] || "");
      const isEmpty = value === "";

      display.textContent = isEmpty ? i18n.t("answerPlaceholder") : value;
      display.classList.toggle("is-empty", isEmpty);
    });
  }

  generateMathPrompt(side) {
    if (!this.canGenerateNextPrompt()) return;

    const prompt = this.buildFreshPrompt(this.getRandomMathOperation());
    const problemTextEl = this.elements[`${side}ProblemText`];
    const problemImage = this.elements[`${side}ProblemImage`];

    this.state.mathAnswers[side] = String(prompt.answer);
    this.state.mathInputValues[side] = "";
    this.state.promptKinds[side] = prompt.kind;
    this.setPromptType(side, prompt.kind);

    if (problemImage) {
      problemImage.src = "";
      problemImage.alt = "";
      problemImage.style.display = "none";
    }

    this.setProblemImageState(side, false);

    if (problemTextEl) {
      this.renderTextWithMath(problemTextEl, prompt.prompt, { displayAuto: true });
      this.markCalculation(problemTextEl, prompt.prompt);
    }

    this.showInputMode(side, prompt.kind);
    this.updateMathAnswerDisplays();
    this.autoFitProblemText(side);
    this.updateSideEnabledStates();
    this.refreshZoomFloor();
  }

  pressMathKey(side, value) {
    if (!this.state.isActive || this.state.locks[side]) return;
    if (this.state.promptKinds[side] !== "math") return;

    const current = String(this.state.mathInputValues[side] || "");
    if (current.length >= this.config.maxInputLength) return;

    this.state.mathInputValues[side] = current + value;
    this.updateMathAnswerDisplays();
  }

  clearMathInput(side) {
    if (!this.state.isActive || this.state.locks[side]) return;
    if (this.state.promptKinds[side] !== "math") return;

    this.state.mathInputValues[side] = "";
    this.updateMathAnswerDisplays();
  }

  finalizeCorrectAnswer(side, cleanup, delay = 800) {
    const problemBox = this.elements[`${side}ProblemBox`];
    problemBox?.classList.add("correct");
    this.playFeedbackSound("correct");

    this.state.scores[side] += 1;
    if (side === "left") this.state.position -= this.config.step;
    else this.state.position += this.config.step;

    this.updateScores({ animate: true });
    this.updateRopePosition();
    this.checkWin();

    window.setTimeout(() => {
      cleanup?.();
      problemBox?.classList.remove("correct", "wrong");

      this.state.locks[side] = false;
      this.updateSideEnabledStates();

      if (this.canGenerateNextPrompt()) {
        this.generateRoundPrompt(side);
      }
    }, delay);
  }

  // A devtools pause temporarily clears `isActive`; the next prompt must still be
  // prepared so the side does not resume on an already answered question.
  canGenerateNextPrompt() {
    if (this.state.gameEnded) return false;

    return this.state.isActive || this.state.devtoolsDetected;
  }

  finalizeWrongAnswer(side, cleanup, delay = 1000) {
    const problemBox = this.elements[`${side}ProblemBox`];
    problemBox?.classList.add("wrong");
    this.playFeedbackSound("wrong");

    // A wrong answer moves nothing: the rope and the score are the same
    // quantity, the difference in correct answers, so a team can never be
    // announced the winner while the scoreboard shows it behind.
    // Owner decision 2026-10-31.
    window.setTimeout(() => {
      cleanup?.();
      problemBox?.classList.remove("correct", "wrong");

      this.state.locks[side] = false;
      this.updateSideEnabledStates();

      if (this.canGenerateNextPrompt()) {
        this.generateRoundPrompt(side);
      }
    }, delay);
  }

  checkMathAnswer(side) {
    if (!this.state.isActive || this.state.locks[side]) return;
    if (this.state.promptKinds[side] !== "math") return;

    this.state.locks[side] = true;
    this.updateSideEnabledStates();

    const answerDisplay = this.elements[`${side}MathAnswerDisplay`];
    const userAnswer = String(this.state.mathInputValues[side] || "");
    const correctAnswer = String(this.state.mathAnswers[side] || "");
    const isCorrect = userAnswer !== "" && userAnswer === correctAnswer;

    if (isCorrect) {
      this.finalizeCorrectAnswer(side, () => {
        if (answerDisplay) {
          answerDisplay.classList.remove("wrong", "shake");
        }
        this.state.mathInputValues[side] = "";
        this.updateMathAnswerDisplays();
      });
      return;
    }

    if (answerDisplay) {
      answerDisplay.classList.add("wrong", "shake");
    }

    this.finalizeWrongAnswer(side, () => {
      if (answerDisplay) {
        answerDisplay.classList.remove("wrong", "shake");
      }
      this.state.mathInputValues[side] = "";
      this.updateMathAnswerDisplays();
    });
  }

  checkCompareAnswer(side, selectedValue) {
    if (!this.state.isActive || this.state.locks[side]) return;
    if (this.state.promptKinds[side] !== "compare") return;

    this.state.locks[side] = true;
    this.updateSideEnabledStates();

    const compareKeypad = this.elements[`${side}CompareKeypad`];
    const selectedBtn = compareKeypad?.querySelector(
      `.compare-btn[data-compare="${selectedValue}"]`,
    );
    const correctAnswer = String(this.state.mathAnswers[side] || "");
    const isCorrect = selectedValue === correctAnswer;

    if (isCorrect) {
      selectedBtn?.classList.add("correct");
      this.finalizeCorrectAnswer(side, () => {
        compareKeypad?.querySelectorAll(".compare-btn").forEach((btn) => {
          btn.classList.remove("correct", "wrong", "shake");
        });
      }, 700);
      return;
    }

    selectedBtn?.classList.add("wrong", "shake");
    compareKeypad?.querySelectorAll(".compare-btn").forEach((btn) => {
      if (btn.getAttribute("data-compare") === correctAnswer) {
        btn.classList.add("correct");
      }
    });

    this.finalizeWrongAnswer(side, () => {
      compareKeypad?.querySelectorAll(".compare-btn").forEach((btn) => {
        btn.classList.remove("correct", "wrong", "shake");
      });
    }, 850);
  }

  generateQuiz(side) {
    if (!this.canGenerateNextPrompt()) return;

    const problemTextEl = this.elements[`${side}ProblemText`];
    const keypadEl = this.elements[`${side}QuizKeypad`];

    if (!problemTextEl || !keypadEl) return;

    const quiz = this.getNextQuestion(side);
    if (!quiz) {
      this.setPromptType(side, "quiz");
      this.markQuestionLanguage(problemTextEl, false);
      this.renderTextWithMath(problemTextEl, i18n.t("questionsMissing"));
      this.markCalculation(problemTextEl, "");
      keypadEl.innerHTML = "";
      return;
    }

    this.state.correctHash[side] = quiz.h;
    this.state.promptKinds[side] = "quiz";
    this.setPromptType(side, "quiz");
    this.showInputMode(side, "quiz");

    const imgEl = this.elements[`${side}ProblemImage`];
    if (imgEl) {
      if (quiz.imageUrl) {
        imgEl.src = quiz.imageUrl;
        imgEl.alt = quiz.question || "";
        this.markQuestionLanguage(imgEl, true);
        imgEl.style.display = "block";
      } else {
        imgEl.src = "";
        imgEl.alt = "";
        imgEl.style.display = "none";
      }
    }

    this.setProblemImageState(side, Boolean(quiz.imageUrl));
    delete this.heldRatios[side];
    this.preloadNextPicture(side);

    const unavailableEl = this.elements[`${side}ProblemImageUnavailable`];
    if (unavailableEl) {
      // The sentence itself is rendered by the page in the viewer's locale; only its visibility
      // is decided here.
      unavailableEl.hidden = !(quiz.imageUnavailable === true && !quiz.imageUrl);
    }

    this.renderTextWithMath(problemTextEl, quiz.question, { displayAuto: true });
    this.markCalculation(problemTextEl, quiz.question);
    this.markQuestionLanguage(problemTextEl, true);
    const problemBox = this.elements[`${side}ProblemBox`];
    if (problemBox) problemBox.scrollTop = 0;
    const expectsPicturePanel = this.hasPicturePanel(side);
    this.autoFitProblemText(side);

    const options = this.buildAnswerOptions(quiz);

    keypadEl.innerHTML = "";
    keypadEl.dataset.optionCount = String(options.length || 0);

    options.forEach((option) => {
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "quiz-btn";
      this.markQuestionLanguage(btn, true);
      btn.dataset.answerHash = this.fastHash(option);
      const label = document.createElement("span");
      label.className = "quiz-btn-text";
      btn.appendChild(label);
      this.renderTextWithMath(label, option, { displayAuto: true });
      btn.setAttribute("data-side", side);

      btn.addEventListener("click", () =>
        this.checkQuizAnswer(side, option, btn),
      );
      this.bindTouchActivation(btn);

      keypadEl.appendChild(btn);
    });

    if (expectsPicturePanel && !this.hasPicturePanel(side)) this.autoFitProblemText(side);
    this.autoFitOptionTexts(side);
    window.setTimeout(() => {
      this.autoFitProblemText(side);
      this.autoFitOptionTexts(side);
    }, 180);
    window.setTimeout(() => {
      this.autoFitProblemText(side);
      this.autoFitOptionTexts(side);
    }, 700);

    this.updateSideEnabledStates();
    this.refreshZoomFloor();
  }

  checkQuizAnswer(side, selectedOption, selectedBtn) {
    if (!this.state.isActive) return;
    if (this.state.locks[side]) return;

    this.state.locks[side] = true;
    this.updateSideEnabledStates();

    const keypadEl = this.elements[`${side}QuizKeypad`];
    const problemBox = this.elements[`${side}ProblemBox`];

    keypadEl?.querySelectorAll(".quiz-btn").forEach((b) => (b.disabled = true));

    const selectedHash = this.fastHash(selectedOption);
    const correctHashes = Array.isArray(this.state.correctHash[side])
      ? this.state.correctHash[side].map((hash) => String(hash ?? ""))
      : [String(this.state.correctHash[side] ?? "")];
    const isCorrect = correctHashes.includes(selectedHash);

    if (isCorrect) {
      selectedBtn?.classList.add("correct");
      this.finalizeCorrectAnswer(side, () => {
        keypadEl?.querySelectorAll(".quiz-btn").forEach((btn) => {
          btn.classList.remove("correct", "wrong", "shake");
        });
      });

      return;
    }

    selectedBtn?.classList.add("wrong", "shake");
    keypadEl?.querySelectorAll(".quiz-btn").forEach((btn) => {
      if (correctHashes.includes(String(btn.dataset.answerHash || ""))) {
        btn.classList.add("correct");
      }
    });
    this.finalizeWrongAnswer(side, () => {
      keypadEl?.querySelectorAll(".quiz-btn").forEach((btn) => {
        btn.classList.remove("correct", "wrong", "shake");
      });
    });
  }

  updateSideEnabledStates() {
    ["left", "right"].forEach((side) => {
      const enabled = this.state.isActive && !this.state.locks[side];
      const keypadEl = this.elements[`${side}QuizKeypad`];
      const mathKeypad = this.elements[`${side}MathKeypad`];
      const compareKeypad = this.elements[`${side}CompareKeypad`];

      keypadEl?.querySelectorAll(".quiz-btn").forEach((btn) => {
        btn.disabled = !enabled;
      });

      mathKeypad?.querySelectorAll(".key-btn").forEach((btn) => {
        btn.disabled = !enabled || this.state.promptKinds[side] !== "math";
      });

      compareKeypad?.querySelectorAll(".compare-btn").forEach((btn) => {
        btn.disabled = !enabled || this.state.promptKinds[side] !== "compare";
      });
    });
  }

  updateScores({ animate = false } = {}) {
    ["left", "right"].forEach((side) => {
      const el = this.elements[`${side}Score`];
      if (!el) return;

      const next = String(this.state.scores[side]);
      const previous = Number(el.dataset.score || "0");
      const gained = animate && this.state.scores[side] > previous;

      el.dataset.score = next;
      el.textContent = next;

      if (gained) {
        this.playScoreGain(el);
      }
    });
  }

  // The floating "+1" is a pseudo-element so it stays out of the score's text
  // content, which the live region reads on every change.
  playScoreGain(el) {
    el.classList.remove("is-bumped");
    // Restart the animation on a repeat score: without a reflow the class is
    // re-added inside the same frame and the keyframes never replay.
    void el.offsetWidth;
    el.classList.add("is-bumped");

    window.clearTimeout(this.scoreGainTimers[el.id]);
    this.scoreGainTimers[el.id] = window.setTimeout(() => {
      el.classList.remove("is-bumped");
    }, 900);
  }

  updateRopePosition() {
    // Deliberately larger than the --arena-pull-travel reserve the stylesheet
    // leaves beside the video: the reserve sizes the video, the travel is what
    // a teacher reads as movement, and the deepest pull therefore slides the
    // video past the card edge, where .arena's overflow: hidden clips it.
    // Owner decision 2026-10-31. Keep the two independent.
    const arena = this.elements.ropeContainer?.parentElement;
    const arenaWidth = arena?.clientWidth ?? 0;
    const travel = Math.min(130, Math.max(22, arenaWidth * 0.136));
    const maxOffset = arenaWidth > 0 ? Math.max(8, travel) : 16;

    const winLimit = this.config.winLimit || 1;
    const ratio = Math.max(-1, Math.min(1, this.state.position / winLimit));
    const clamped = ratio * maxOffset;

    if (this.elements.ropeContainer) {
      this.elements.ropeContainer.style.transform = `translate(calc(-50% + ${clamped}px), -50%)`;
    }
  }

  checkWin() {
    if (this.state.gameEnded) return;

    if (
      this.state.timeLimitMs <= 0 &&
      Math.abs(this.state.scores.left - this.state.scores.right) >=
        this.config.infiniteScoreDifference
    ) {
      this.endGame("score");
      return;
    }

    // position moves by whole steps; the slack is defensive only.
    if (Math.abs(this.state.position) >= this.config.winLimit - 1e-6) {
      this.endGame("rope");
      return;
    }
  }

  endGame(reason = "rope") {
    if (this.state.gameEnded) return;
    this.state.gameEnded = true;
    this.state.isActive = false;
    this.updateSideEnabledStates();

    // stop timer
    if (this.timerInterval) {
      clearInterval(this.timerInterval);
      this.timerInterval = null;
    }

    let winnerSide = null;
    let isDraw = false;
    let isNoAction = false;

    if (reason === "time") {
      if (this.state.scores.left === 0 && this.state.scores.right === 0) {
        isNoAction = true;
      } else if (this.state.scores.left === this.state.scores.right) {
        isDraw = true;
      } else {
        winnerSide =
          this.state.scores.left > this.state.scores.right ? "left" : "right";
      }
    } else if (reason === "score") {
      winnerSide =
        this.state.scores.left >= this.state.scores.right ? "left" : "right";
    } else {
      winnerSide = this.state.position < 0 ? "left" : "right";
    }

    const elapsedMs =
      this.state.timeLimitMs > 0
        ? Math.min(this.state.elapsedTime, this.state.timeLimitMs)
        : this.state.elapsedTime;

    const result = { winnerSide, isDraw, isNoAction, elapsedMs };
    this.state.lastResult = result;

    if (isNoAction) {
      homeCardRound.stop();
    } else {
      homeCardRound.finish(
        reason === "time" ? { roundMs: this.state.timeLimitMs } : {},
      );
    }

    this.reachGoal("game_finish");
    this.renderGameOverQuestionPanels(result);

    if (this.elements.ropeContainer) {
      this.elements.ropeContainer.style.transform = "translate(-50%, -50%)";
    }

    const hasWinner = !isDraw && !isNoAction;

    if (hasWinner) {
      this.showWinVideo(winnerSide);
    } else {
      this.hideWinVideos();
      this.showRopeVideo();
    }

    this.renderResultSaveNotice();

    document.body.classList.add("is-tug-game-over");

    if (this.elements.gameBoard) {
      this.elements.gameBoard.setAttribute("inert", "");
    }

    if (hasWinner) {
      this.submitCompletedRound(result, reason);
    }

    if (hasWinner && !this.prefersReducedMotion()) {
      this.triggerConfetti();
    }

    this.openResultWindow(result);
  }

  openResultWindow(result) {
    this.setViewControlsOpen(false);
    i18n.closeLangMenu?.();
    document.body.classList.add("is-tug-result-open");
    this.resultWindow?.open(this.resultSummary(result));
    if (!result.winnerSide || this.prefersReducedMotion()) this.pauseFilms();
    this.guestGateTimer = window.setTimeout(() => {
      this.guestGateTimer = null;
      this.flushGuestGate();
    }, RESULT_GUARD_MS);
  }

  prefersReducedMotion() {
    return (
      window.matchMedia?.("(prefers-reduced-motion: reduce)").matches ?? false
    );
  }

  getCsrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta?.getAttribute("content") || "";
  }

  async postJson(url, payload, { keepalive = false } = {}) {
    return fetch(url, {
      method: "POST",
      credentials: "same-origin",
      keepalive,
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        "X-CSRF-TOKEN": this.getCsrfToken(),
        "X-Requested-With": "XMLHttpRequest",
      },
      body: JSON.stringify(payload || {}),
    });
  }

  async getJson(url) {
    return fetch(url, {
      method: "GET",
      credentials: "same-origin",
      cache: "no-store",
      headers: {
        Accept: "application/json",
        "X-Requested-With": "XMLHttpRequest",
      },
    });
  }

  async isRefusedPlayToken(response) {
    if (response?.status !== 403) return false;

    const payload = await response.clone().json().catch(() => null);

    return String(payload?.error || "") === "Invalid play token";
  }

  async refreshPlayToken(
    url = String(window.__GAME_CONFIG__?.playTokenUrl || "").trim(),
  ) {
    if (!url) return "";

    try {
      let response = await this.getJson(url);

      if (response.status === 405) {
        response = await this.postJson(url, {});
      }

      if (!response.ok) return "";

      const payload = await response.json();
      const nextPlayToken = String(payload?.play_token || "").trim();

      if (nextPlayToken === "") return "";

      if (url === String(window.__GAME_CONFIG__?.playTokenUrl || "").trim()) {
        this.state.playToken = nextPlayToken;
      }

      const csrfToken = String(payload?.csrf_token || "").trim();

      if (csrfToken !== "") {
        document
          .querySelector('meta[name="csrf-token"]')
          ?.setAttribute("content", csrfToken);
      }

      return nextPlayToken;
    } catch (_) {
      return "";
    }
  }

  async classifyRoundResponse(response, isCurrent = () => true) {
    if (!response) return "retry";
    if (response.ok) return "ok";

    if (response.status === 419 || (await this.isRefusedPlayToken(response))) {
      return "refresh";
    }

    if (response.status === 429) return "cooldown";

    if (response.status === 408 || response.status >= 500) {
      return "retry";
    }

    if (response.status === 403) {
      const body = await response.clone().json().catch(() => null);

      if (isQuotaRefusal(response.status, body)) {
        if (isCurrent()) applyGateResponse(response.status, body);

        return "quota";
      }
    }

    return "final";
  }

  withRetryMarker(url) {
    return `${url}${url.includes("?") ? "&" : "?"}retry=1`;
  }

  monotonicNow() {
    return globalThis.performance?.now?.() ?? Date.now();
  }

  wallNow() {
    return Date.now();
  }

  roundTtlMs() {
    const seconds = Number(window.__GAME_CONFIG__?.roundTtlSeconds);

    return (Number.isFinite(seconds) && seconds > 0 ? seconds : 7200) * 1000;
  }

  retryWaiters() {
    this.resultRetryWaiters ??= new Set();

    return this.resultRetryWaiters;
  }

  retryDelay(attempt, outcome = "retry") {
    const delays = [3000, 10000, 30000, 60000, 120000, 300000];
    const delay =
      outcome === "cooldown"
        ? delays[0]
        : delays[Math.min(Math.max(attempt, 1), delays.length) - 1];

    return Math.round(delay * (0.75 + Math.random() * 0.5));
  }

  sleep(delay) {
    return new Promise((resolve) => {
      setTimeout(resolve, delay);
    });
  }

  waitForRetry(attempt, outcome = "retry") {
    const delay = this.retryDelay(attempt, outcome);

    return new Promise((resolve) => {
      const waiters = this.retryWaiters();
      const done = () => {
        waiters.delete(done);
        resolve();
      };

      waiters.add(done);
      setTimeout(done, delay);
    });
  }

  wakeRetries() {
    [...this.retryWaiters()].forEach((done) => done());
  }

  async requestRoundStart(url, isCurrent) {
    const firstAt = this.wallNow();
    let refreshes = 0;

    for (let attempt = 0; ; attempt += 1) {
      let response = null;

      try {
        response = await this.postJson(
          attempt === 0 ? url : this.withRetryMarker(url),
          { play_token: String(this.state.playToken || "").trim() },
        );
      } catch (_) {
        response = null;
      }

      const outcome = await this.classifyRoundResponse(response, isCurrent);

      if (outcome === "ok") {
        const body = await response.json().catch(() => null);
        const nextPlayToken = String(body?.play_token || "").trim();

        if (isCurrent()) {
          if (nextPlayToken !== "") {
            this.state.playToken = nextPlayToken;
          }

          this.pendingGuestGate = readGateState(body);
        }

        return body || {};
      }

      if (outcome === "quota") {
        if (isCurrent()) this.roundQuotaRefused = true;

        return null;
      }

      if (outcome === "final") return null;

      if (outcome === "refresh") {
        // A token the server just issued and refused twice means the session
        // cookie is not being stored, so every further attempt is refused too.
        if (refreshes >= 2) {
          if (isCurrent()) this.roundStartBlocked = true;

          return null;
        }

        refreshes += 1;

        if (await this.refreshPlayToken()) continue;
      }

      if (!isCurrent() || this.wallNow() - firstAt >= this.roundTtlMs()) {
        return null;
      }

      await this.waitForRetry(attempt + 1, outcome);
    }
  }

  reachGoal(goal) {
    window.edugamesGoal?.(goal);
  }

  guestGateBlocked() {
    const gate = guestGate();

    if (!gate?.blocked) return false;

    gate.apply(gate.state);

    return true;
  }

  flushGuestGate() {
    const pending = this.pendingGuestGate;

    this.pendingGuestGate = null;

    if (pending) {
      this.guestGateOpenedAt = performance.now();
      guestGate()?.apply(pending);
    }
  }

  beginRoundTracking() {
    this.state.roundToken = "";
    this.state.roundResultSubmitted = false;
    this.roundStartBlocked = false;
    this.roundQuotaRefused = false;
    this.reachGoal("game_start");

    const url = String(window.__GAME_CONFIG__?.startRoundUrl || "").trim();
    let roundStart = null;

    roundStart = (
      url
        ? this.requestRoundStart(url, () => this.roundStart === roundStart)
        : Promise.resolve(null)
    ).then((body) => {
      roundStart.settled = true;

      return {
        token: String(body?.round_token || "").trim(),
        startedAt: this.monotonicNow(),
        startedWallAt: this.wallNow(),
      };
    });

    this.roundStart = roundStart;
    this.onRoundStart?.(roundStart);

    return roundStart.then(({ token }) => {
      if (this.roundStart === roundStart) {
        this.state.roundToken = token;
      }

      return token !== "";
    });
  }

  async submitCompletedRound(result, reason) {
    if (this.state.roundResultSubmitted) return false;

    const winner = result?.winnerSide;
    const url = String(window.__GAME_CONFIG__?.submitResultUrl || "").trim();
    const roundStart = this.roundStart;

    if (!url || (winner !== "left" && winner !== "right")) {
      return false;
    }

    if (!roundStart) {
      this.setResultSaveNotice("failed");

      return false;
    }

    this.state.roundResultSubmitted = true;

    const submittedAt = this.monotonicNow();
    const elapsedMs = Math.max(0, Number(result?.elapsedMs || 0));
    const entry = {
      id: this.newOutboxId(),
      url,
      viewer: this.outboxViewer(),
      playToken: String(this.state.playToken || "").trim(),
      roundToken: "",
      payload: {
        winner,
        reason: String(reason || "rope"),
        elapsed_ms: 0,
        left_score: Math.max(0, Number(this.state.scores.left || 0)),
        right_score: Math.max(0, Number(this.state.scores.right || 0)),
        mode: String(this.state.mode || ""),
      },
      startedWallAt: 0,
      createdAt: this.wallNow(),
      attempts: 0,
      restarted: false,
    };

    this.resultRounds().set(entry.id, roundStart);
    this.outboxWaiting().add(entry.id);
    this.putOutboxEntry(entry);

    if (!roundStart.settled) {
      this.setResultSaveNotice("pending");
    }

    const started = await roundStart;

    this.outboxWaiting().delete(entry.id);

    if (started.token !== "" && this.outboxEntries().has(entry.id)) {
      entry.roundToken = started.token;
      entry.startedWallAt = started.startedWallAt;
      entry.playToken = String(this.state.playToken || "").trim() || entry.playToken;
      entry.payload.elapsed_ms = Math.round(
        Math.min(elapsedMs, Math.max(0, submittedAt - started.startedAt)),
      );
      this.storeOutboxEntry(entry);
    }

    return this.deliverResult(entry.id);
  }

  newOutboxId() {
    const bytes = new Uint8Array(20);

    if (globalThis.crypto?.getRandomValues) {
      globalThis.crypto.getRandomValues(bytes);
    } else {
      bytes.forEach((_, index) => {
        bytes[index] = Math.floor(Math.random() * 256);
      });
    }

    return Array.from(bytes, (byte) => byte.toString(16).padStart(2, "0")).join("");
  }

  resultRounds() {
    this.resultRoundStarts ??= new Map();

    return this.resultRoundStarts;
  }

  outboxEntries() {
    this.resultOutbox ??= new Map();

    return this.resultOutbox;
  }

  outboxWaiting() {
    this.resultOutboxWaiting ??= new Set();

    return this.resultOutboxWaiting;
  }

  outboxDeliveries() {
    this.resultDeliveries ??= new Map();

    return this.resultDeliveries;
  }

  outboxKey(id) {
    return `${RESULT_OUTBOX_STORAGE_KEY}:${id}`;
  }

  outboxCeiling(entry) {
    return (entry.startedWallAt || entry.createdAt) + this.roundTtlMs() + 1800000;
  }

  readStoredOutbox() {
    const stored = {};

    try {
      const storage = window.localStorage;
      const prefix = `${RESULT_OUTBOX_STORAGE_KEY}:`;

      for (let index = 0; index < (storage?.length || 0); index += 1) {
        const key = storage.key(index);

        if (typeof key !== "string" || !key.startsWith(prefix)) continue;

        try {
          stored[key.slice(prefix.length)] = JSON.parse(storage.getItem(key) || "null");
        } catch (_) {
          stored[key.slice(prefix.length)] = null;
        }
      }
    } catch (_) {}

    return stored;
  }

  storeOutboxEntry(entry) {
    try {
      window.localStorage.setItem(this.outboxKey(entry.id), JSON.stringify(entry));
      entry.persisted = true;
    } catch (_) {}
  }

  settledElsewhere(entry) {
    if (!entry.persisted) return false;

    try {
      return window.localStorage.getItem(this.outboxKey(entry.id)) === null;
    } catch (_) {
      return false;
    }
  }

  dropStoredOutboxEntry(id) {
    try {
      window.localStorage?.removeItem(this.outboxKey(id));
    } catch (_) {}
  }

  putOutboxEntry(entry) {
    this.outboxEntries().set(entry.id, entry);
    this.storeOutboxEntry(entry);
  }

  outboxViewer() {
    return String(window.__GAME_CONFIG__?.resultViewer || "").trim();
  }

  outboxResultPath(url) {
    try {
      const origin = window.location.origin;
      const parsed = new URL(String(url || ""), origin);

      if (
        parsed.origin !== origin ||
        parsed.search !== "" ||
        parsed.hash !== "" ||
        !/^\/[a-z]{2}\/games\/tug-of-war\/[a-z0-9-]{1,64}\/results$/.test(parsed.pathname)
      ) {
        return "";
      }

      return `${origin}${parsed.pathname}`;
    } catch (_) {
      return "";
    }
  }

  outboxPlayTokenUrl(entry) {
    return entry.url.replace(/\/results$/, "/play-token");
  }

  outboxStartUrl(entry) {
    return entry.url.replace(/\/results$/, "/rounds");
  }

  sanitizeOutboxEntry(id, entry) {
    const payload = entry?.payload;
    const isCount = (value, max) =>
      Number.isInteger(value) && value >= 0 && value <= max;
    const isToken = (value) =>
      typeof value === "string" && /^[A-Za-z0-9]{16,128}$/.test(value);
    const url = this.outboxResultPath(entry?.url);
    const now = this.wallNow();
    const createdAt = Number(entry?.createdAt);
    const startedWallAt = Number(entry?.startedWallAt || 0);
    const roundToken = entry?.roundToken === "" ? "" : entry?.roundToken;

    if (
      !url ||
      !isToken(id) ||
      entry?.id !== id ||
      !isToken(entry?.playToken) ||
      (roundToken !== "" && !isToken(roundToken)) ||
      typeof entry?.viewer !== "string" ||
      entry.viewer === "" ||
      !Number.isFinite(createdAt) ||
      !Number.isFinite(startedWallAt) ||
      !payload ||
      typeof payload !== "object" ||
      !["left", "right"].includes(payload.winner) ||
      !["rope", "score", "time"].includes(payload.reason) ||
      !isCount(payload.elapsed_ms, 7200000) ||
      !isCount(payload.left_score, 10000) ||
      !isCount(payload.right_score, 10000) ||
      typeof payload.mode !== "string" ||
      payload.mode.length > 32
    ) {
      return null;
    }

    return {
      id,
      url,
      viewer: entry.viewer,
      playToken: entry.playToken,
      roundToken,
      payload: {
        winner: payload.winner,
        reason: payload.reason,
        elapsed_ms: payload.elapsed_ms,
        left_score: payload.left_score,
        right_score: payload.right_score,
        mode: payload.mode,
      },
      startedWallAt: Math.min(Math.max(0, startedWallAt), now),
      createdAt: Math.min(createdAt, now),
      attempts: Math.min(Math.max(1, Math.floor(Number(entry.attempts) || 0)), 1000),
      restarted: entry.restarted === true,
      lastAttemptAt: 0,
      persisted: true,
    };
  }

  outboxViewers() {
    const previous = window.__GAME_CONFIG__?.previousResultViewers;

    return [
      this.outboxViewer(),
      ...(Array.isArray(previous) ? previous.map((viewer) => String(viewer || "").trim()) : []),
    ].filter((viewer) => viewer !== "");
  }

  loadStoredOutbox() {
    const viewers = this.outboxViewers();

    Object.entries(this.readStoredOutbox()).forEach(([id, stored]) => {
      if (this.outboxEntries().has(id)) return;

      const entry = this.sanitizeOutboxEntry(id, stored);

      if (!entry) {
        this.dropStoredOutboxEntry(id);

        return;
      }

      if (viewers.includes(entry.viewer)) {
        this.outboxEntries().set(id, entry);
      }
    });
  }

  deliverResult(id) {
    if (this.outboxWaiting().has(id)) return Promise.resolve(null);

    const inFlight = this.outboxDeliveries().get(id);

    if (inFlight) {
      this.wakeRetries();

      return inFlight;
    }

    const locks = globalThis.navigator?.locks;
    const run = () => this.runResultDelivery(id);
    const delivery = (
      locks?.request
        ? locks.request(this.outboxKey(id), { ifAvailable: true }, (lock) =>
            lock ? run() : null,
          )
        : run()
    ).finally(() => {
      this.outboxDeliveries().delete(id);
    });

    this.outboxDeliveries().set(id, delivery);

    return delivery;
  }

  async runResultDelivery(id) {
    let refreshed = false;

    for (;;) {
      const entry = this.outboxEntries().get(id);

      if (!entry) return true;

      const spacing = 3000 - (this.wallNow() - (entry.lastAttemptAt || 0));

      if (!refreshed && spacing > 0 && entry.lastAttemptAt) {
        await this.sleep(spacing);
        continue;
      }

      if (this.settledElsewhere(entry)) {
        this.outboxEntries().delete(id);
        this.reportResultState(id, "saved");
        this.resultRounds().delete(id);

        return true;
      }

      const pastCeiling = this.wallNow() >= this.outboxCeiling(entry);
      const outcome = entry.roundToken
        ? await this.sendSerialized(entry)
        : await this.startOutboxRound(entry);

      if (!this.outboxEntries().has(id)) return true;

      if (outcome === "ok") {
        if (entry.roundToken && entry.sent) {
          this.settleResult(id, true);

          return true;
        }

        refreshed = false;
        continue;
      }

      if (outcome === "final") {
        if (entry.roundToken && !entry.restarted) {
          entry.roundToken = "";
          entry.restarted = true;
          this.storeOutboxEntry(entry);
          refreshed = false;
          continue;
        }

        this.settleResult(id, false);

        return false;
      }

      if (outcome === "refresh" && !refreshed) {
        refreshed = true;

        if (await this.refreshOutboxToken(entry)) continue;
      }

      if (pastCeiling) {
        this.settleResult(id, false);

        return false;
      }

      this.reportResultState(id, "pending");
      await this.waitForRetry(entry.attempts, outcome);
      refreshed = false;
    }
  }

  async startOutboxRound(entry) {
    entry.attempts += 1;
    entry.lastAttemptAt = this.wallNow();
    this.storeOutboxEntry(entry);

    let response = null;

    try {
      response = await this.postJson(this.withRetryMarker(this.outboxStartUrl(entry)), {
        play_token: this.outboxPlayToken(entry),
      });
    } catch (_) {
      response = null;
    }

    const round = this.resultRounds().get(entry.id);
    const outcome = await this.classifyRoundResponse(
      response,
      () => !round || round === this.roundStart,
    );

    if (outcome !== "ok") return outcome;

    const body = await response.json().catch(() => null);
    const roundToken = String(body?.round_token || "").trim();

    if (!/^[A-Za-z0-9]{16,128}$/.test(roundToken)) return "retry";

    entry.roundToken = roundToken;
    entry.startedWallAt = this.wallNow();
    entry.payload.elapsed_ms = 0;
    entry.lastAttemptAt = 0;
    this.rememberOutboxPlayToken(entry, body);
    this.storeOutboxEntry(entry);

    return "ok";
  }

  outboxPlayToken(entry) {
    const here =
      entry.url === String(window.__GAME_CONFIG__?.submitResultUrl || "").trim();

    return (here && String(this.state.playToken || "").trim()) || entry.playToken;
  }

  rememberOutboxPlayToken(entry, body) {
    const nextPlayToken = String(body?.play_token || "").trim();

    if (nextPlayToken === "") return;

    entry.playToken = nextPlayToken;

    if (entry.url === String(window.__GAME_CONFIG__?.submitResultUrl || "").trim()) {
      this.state.playToken = nextPlayToken;
    }
  }

  async sendSerialized(entry) {
    const locks = (this.resultUrlLocks ??= new Map());
    const previous = locks.get(entry.url) || Promise.resolve();
    let release = () => {};
    const mine = new Promise((resolve) => {
      release = resolve;
    });
    const tail = previous.then(() => mine);

    locks.set(entry.url, tail);
    await previous;

    let outcome = "retry";

    try {
      outcome = await this.sendOutboxEntry(entry);
    } finally {
      if (outcome === "ok") {
        setTimeout(release, 2200);
      } else {
        release();
      }

      tail.then(() => {
        if (locks.get(entry.url) === tail) locks.delete(entry.url);
      });
    }

    return outcome;
  }

  async sendOutboxEntry(entry, { keepalive = false } = {}) {
    const url = entry.attempts > 0 ? this.withRetryMarker(entry.url) : entry.url;

    entry.attempts += 1;
    entry.lastAttemptAt = this.wallNow();
    this.storeOutboxEntry(entry);

    let response = null;

    try {
      response = await this.postJson(
        url,
        {
          ...entry.payload,
          round_token: entry.roundToken,
          play_token: this.outboxPlayToken(entry),
        },
        { keepalive },
      );
    } catch (_) {
      response = null;
    }

    const outcome = await this.classifyRoundResponse(response);

    if (outcome === "ok") {
      entry.sent = true;
      this.rememberOutboxPlayToken(entry, await response.json().catch(() => null));
    }

    return outcome;
  }

  async refreshOutboxToken(entry) {
    const token = await this.refreshPlayToken(this.outboxPlayTokenUrl(entry));

    if (!token) return false;

    entry.playToken = token;
    this.storeOutboxEntry(entry);

    return true;
  }

  settleResult(id, saved) {
    const roundStart = this.resultRounds().get(id);
    const current = Boolean(roundStart) && roundStart === this.roundStart;

    this.outboxEntries().delete(id);
    this.dropStoredOutboxEntry(id);
    this.resultRounds().delete(id);

    if (saved) {
      if (current) this.setResultSaveNotice("hidden");
    } else if (current) {
      this.setResultSaveNotice("failed");
    } else {
      this.reportEarlierResultFailure();
    }
  }

  reportResultState(id, state) {
    const roundStart = this.resultRounds().get(id);

    if (roundStart && roundStart === this.roundStart) {
      this.setResultSaveNotice(state === "saved" ? "hidden" : state);
    }
  }

  reportEarlierResultFailure() {
    this.earlierResultFailed = true;
    this.renderResultSaveNotice();
    this.setSetupStatusMessage?.(i18n.t("resultEarlierFailed"), "warning", { reveal: false });
  }

  flushResultOutbox() {
    this.loadStoredOutbox();
    this.wakeRetries();

    [...this.outboxEntries().keys()].forEach((id) => {
      this.deliverResult(id);
    });
  }

  sendResultOutboxOnExit() {
    this.outboxEntries().forEach((entry, id) => {
      if (!entry.roundToken || this.outboxWaiting().has(id)) return;

      this.sendOutboxEntry(entry, { keepalive: true }).then((outcome) => {
        if (outcome === "ok" && this.outboxEntries().has(id)) {
          this.settleResult(id, true);
        }
      });
    });
  }

  setupResultOutbox() {
    if (this.resultOutboxReady) return;
    this.resultOutboxReady = true;

    window.addEventListener?.("online", () => this.flushResultOutbox());
    window.addEventListener?.("pageshow", () => this.flushResultOutbox());
    window.addEventListener?.("pagehide", () => this.sendResultOutboxOnExit());
    document.addEventListener?.("visibilitychange", () => {
      if (document.visibilityState === "hidden") {
        this.sendResultOutboxOnExit();
      } else {
        this.flushResultOutbox();
      }
    });

    this.flushResultOutbox();
  }

  clearResultSaveNotice() {
    if (this.state?.gameEnded) {
      this.earlierResultFailed = false;
    }

    this.setResultSaveNotice("hidden");
  }

  setResultSaveNotice(state) {
    this.resultNoticeState = state;
    this.renderResultSaveNotice();
  }

  renderResultSaveNotice() {
    const notice = this.elements?.winnerSaveNotice;

    if (!notice) return;

    const own = this.resultNoticeState || "hidden";
    const state =
      own === "failed"
        ? "failed"
        : this.earlierResultFailed
          ? "earlier"
          : own === "pending"
            ? "pending"
            : "hidden";

    if (state === "hidden") {
      notice.hidden = true;

      return;
    }

    const selector = {
      pending: "[data-save-pending-text]",
      failed: "[data-save-notice-text]",
      earlier: "[data-save-earlier-text]",
    }[state];
    const key = {
      pending: "resultSaving",
      failed: this.roundStartBlocked ? "resultSaveBlocked" : "resultSaveFailed",
      earlier: "resultEarlierFailed",
    }[state];
    const text = notice.querySelector(selector);

    if (text) {
      text.textContent = i18n.t(key);
    }

    notice.dataset.state = state;
    notice.hidden = false;
  }

  resultSummary({ winnerSide, isDraw, isNoAction }) {
    const hasWinner = !isDraw && !isNoAction;
    const message = isNoAction
      ? "noActionMessage"
      : isDraw
        ? "drawMessage"
        : "winnerMessage";

    return {
      tone: hasWinner ? "won" : "finished",
      eyebrow: i18n.t("gameOverLabel"),
      title: hasWinner
        ? this.state[`${winnerSide}TeamName`]
        : i18n.t("drawTitle"),
      message: i18n.t(message),
      teams: ["left", "right"].map((side) => ({
        name: this.state[`${side}TeamName`],
        score: this.state.scores[side] ?? 0,
      })),
    };
  }

  hideRopeVideo() {
    if (this.elements.ropeVideo) {
      this.elements.ropeVideo.style.display = "none";
      try {
        this.elements.ropeVideo.pause();
      } catch (_) {}
    }
  }

  showRopeVideo() {
    if (this.elements.ropeVideo) {
      this.elements.ropeVideo.style.display = "block";
      try {
        this.elements.ropeVideo.pause();
        this.elements.ropeVideo.currentTime = 0;
      } catch (_) {}
    }
  }

  playRopeVideo() {
    const video = this.elements.ropeVideo;
    if (!video || this.prefersReducedMotion()) return;

    if ((!video.hasAttribute("src") || video.error) && video.dataset.src) {
      video.preload = "auto";
      video.src = video.dataset.src;
    }

    try {
      video.play().catch(() => {});
    } catch (_) {}
  }

  warmMedia(...elements) {
    elements.forEach((media) => {
      if (!media || media.readyState >= 2 || media.networkState === 2) return;
      media.preload = "auto";
      if (
        media.networkState !== HTMLMediaElement.NETWORK_EMPTY &&
        media.networkState !== HTMLMediaElement.NETWORK_NO_SOURCE
      ) {
        return;
      }
      try {
        media.load();
      } catch (_) {}
    });
  }

  pauseFilms() {
    [
      this.elements.ropeVideo,
      this.elements.blueWinVideo,
      this.elements.redWinVideo,
    ].forEach((video) => {
      try {
        video?.pause();
      } catch (_) {}
    });
  }

  hideWinVideos() {
    this.winVideoToken += 1;

    if (this.elements.winVideoWrap)
      this.elements.winVideoWrap.style.display = "none";

    if (this.elements.blueWinVideo) {
      this.elements.blueWinVideo.style.display = "none";
      try {
        this.elements.blueWinVideo.pause();
      } catch (_) {}
    }

    if (this.elements.redWinVideo) {
      this.elements.redWinVideo.style.display = "none";
      try {
        this.elements.redWinVideo.pause();
      } catch (_) {}
    }
  }

  showWinVideo(winnerSide) {
    const blue = this.elements.blueWinVideo;
    const red = this.elements.redWinVideo;
    const video = winnerSide === "left" ? blue : red;
    const other = winnerSide === "left" ? red : blue;

    if (other) other.style.display = "none";

    if (!video) {
      this.hideRopeVideo();
      return;
    }

    this.warmMedia(video);
    this.winVideoToken += 1;
    const token = this.winVideoToken;

    const reveal = () => {
      if (token !== this.winVideoToken) return;

      this.hideRopeVideo();

      if (this.elements.winVideoWrap)
        this.elements.winVideoWrap.style.display = "block";

      video.style.display = "block";
      try {
        video.currentTime = 0;
        if (!this.prefersReducedMotion()) video.play().catch(() => {});
      } catch (_) {}
    };

    if (video.readyState >= 2) {
      reveal();
      return;
    }

    video.addEventListener("canplay", reveal, { once: true });
  }

  triggerConfetti() {
    const colors = ["#0088cc", "#e74c3c", "#f39c12", "#2ecc71", "#9b59b6"];
    const count = 50;
    const arena = document.querySelector(".arena");

    if (!arena) return;

    this.confettiTimers = [];

    for (let i = 0; i < count; i++) {
      this.confettiTimers.push(setTimeout(() => {
        const confetti = document.createElement("div");
        confetti.className = "confetti";
        confetti.style.left = `${Math.random() * 100}%`;
        confetti.style.backgroundColor =
          colors[Math.floor(Math.random() * colors.length)];
        confetti.style.animationDuration = `${Math.random() * 2 + 2}s`;
        confetti.style.animationDelay = `${Math.random() * 0.5}s`;

        arena.appendChild(confetti);

        setTimeout(() => confetti.remove(), 4200);
      }, i * 30));
    }
  }

  autoFitAllProblemTexts() {
    this.autoFitProblemText("left");
    this.autoFitProblemText("right");
  }

  autoFitAllOptionTexts() {
    this.autoFitOptionTexts("left");
    this.autoFitOptionTexts("right");
  }

  autoFitOptionTexts(side) {
    const keypadEl = this.elements[`${side}QuizKeypad`];
    if (!keypadEl) return;

    const buttons = Array.from(keypadEl.querySelectorAll(".quiz-btn"));
    if (!buttons.length) return;

    keypadEl.removeAttribute("data-wide");

    if (this.fitPicturePanel(side, keypadEl, buttons)) return;

    if (this.isSidewaysPhone()) {
      this.fitSidewaysPanel(side, keypadEl, buttons);
      return;
    }

    keypadEl.removeAttribute("data-tight");
    keypadEl.dataset.layout = this.resolveQuizOptionLayout(keypadEl, buttons);

    const { whole, smallest, isDense } = this.fitOptionLabels(keypadEl, buttons);

    if (!this.isUprightPhone()) {
      const { readable, max } = LARGE_OPTION_FONT;
      if (!whole || smallest < (isDense ? max : readable)) {
        this.fitLargeOptions(keypadEl, buttons);
      }
      return;
    }

    if (whole && smallest >= TIGHT_OPTION_FONT.readable) return;

    keypadEl.setAttribute("data-tight", "");
    this.fitOptionLabels(keypadEl, buttons, TIGHT_OPTION_FONT);
  }

  fitLargeOptions(keypadEl, buttons) {
    if (keypadEl.querySelector(".quiz-formula-inline, .quiz-formula-block")) return;

    const { layout } = keypadEl.dataset;

    for (const room of [null, "badge", "bare"]) {
      if (room) keypadEl.dataset.wide = room;

      const { whole, smallest } = this.fitLargeLayout(keypadEl, buttons, layout);
      if (whole && smallest >= LARGE_OPTION_FONT.readable) return;
    }
  }

  fitLargeLayout(keypadEl, buttons, layout) {
    const fit = (name) => {
      keypadEl.dataset.layout = name;

      return this.fitOptionLabels(keypadEl, buttons, LARGE_OPTION_FONT);
    };

    keypadEl.dataset.layout = layout;
    if (this.countGridTracks(window.getComputedStyle(keypadEl).gridTemplateColumns) === 1) return fit(layout);

    keypadEl.dataset.layout = "stack";
    if (buttons[0].offsetHeight < FINGER_TARGET_PX) return fit(layout);

    const column = fit("stack");
    if (column.whole && column.smallest >= LARGE_OPTION_FONT.readable) return column;

    const grid = fit(layout);
    if (!column.whole || (grid.whole && grid.smallest >= column.smallest)) return grid;

    return fit("stack");
  }

  fitOptionLabels(keypadEl, buttons, font = null) {
    const metrics = this.getQuizOptionMetrics(keypadEl, buttons);
    keypadEl.style.setProperty("--quiz-option-font", `${metrics.fontPx}px`);
    keypadEl.style.setProperty("--quiz-option-min-font", `${metrics.minFontPx}px`);
    keypadEl.style.setProperty("--quiz-option-gap", `${metrics.innerGapPx}px`);
    keypadEl.style.setProperty("--quiz-option-pad-x", `${metrics.padXPx}px`);
    keypadEl.style.setProperty("--quiz-option-pad-y", `${metrics.padYPx}px`);
    keypadEl.style.setProperty("--quiz-option-badge", `${metrics.badgePx}px`);
    keypadEl.style.setProperty("--quiz-option-badge-font", `${metrics.badgeFontPx}px`);

    const minPx = font?.min ?? metrics.minFontPx;
    const growTo = font && Math.max(metrics.fontPx, font.max);
    let smallest = Infinity;
    let whole = keypadEl.scrollHeight <= keypadEl.clientHeight + 1;

    buttons.forEach((btn) => {
      btn.classList.toggle("quiz-btn--compact", metrics.isCompact);
      btn.classList.toggle("quiz-btn--dense", metrics.isDense);
      const label = btn.querySelector(".quiz-btn-text") || btn;
      this.fitTextToBox(label, btn, minPx, growTo);
      const px = parseFloat(label.style.fontSize) || metrics.fontPx;
      smallest = Math.min(smallest, px);
      whole &&= !label.classList.contains("is-force-wrap");
    });

    return { whole, smallest, isDense: metrics.isDense };
  }

  refitWhenFormulasRender() {
    if (typeof window.MutationObserver !== "function") return;

    ["left", "right"].forEach((side) => {
      let frame = 0;
      const observer = new window.MutationObserver((changes) => {
        const typeset = changes.some(({ target }) =>
          target.closest?.(".quiz-formula-inline, .quiz-formula-block"),
        );
        if (!typeset || frame || !this.isSidewaysPhone()) return;

        frame = window.requestAnimationFrame(() => {
          frame = 0;
          this.autoFitProblemText(side);
          this.autoFitOptionTexts(side);
        });
      });

      [this.elements[`${side}ProblemText`], this.elements[`${side}QuizKeypad`]]
        .filter(Boolean)
        .forEach((node) => observer.observe(node, { childList: true, subtree: true }));
    });
  }

  isUprightPhone() {
    return window.matchMedia?.("(max-width: 480px)").matches ?? false;
  }

  isSidewaysPhone() {
    return window.matchMedia?.(SIDEWAYS_PHONE_QUERY).matches ?? false;
  }

  isUprightTablet() {
    return window.matchMedia?.(UPRIGHT_TABLET_QUERY).matches ?? false;
  }

  hasPicturePanel(side) {
    const boxEl = this.elements[`${side}ProblemBox`];
    const image = this.elements[`${side}ProblemImage`];

    return (
      boxEl?.dataset.hasImage === "true" &&
      Boolean(image?.getAttribute("src")) &&
      !this.isMathMode() &&
      (this.isUprightPhone() || this.isUprightTablet()) &&
      !this.isSidewaysPhone() &&
      !this.hasFormula(side)
    );
  }

  hasFormula(side) {
    return [this.elements[`${side}ProblemText`], this.elements[`${side}QuizKeypad`]].some((node) =>
      node?.querySelector(".quiz-formula-inline, .quiz-formula-block"),
    );
  }

  leavePicturePanel(side) {
    const boxEl = this.elements[`${side}ProblemBox`];
    const keypadEl = this.elements[`${side}QuizKeypad`];
    if (boxEl?.dataset.picture === undefined) return;

    delete boxEl.dataset.picture;
    boxEl.style.removeProperty("--picture-height");
    if (!keypadEl) return;

    keypadEl.style.removeProperty("--quiz-row-min");
    if (keypadEl.dataset.layout === "pairs") delete keypadEl.dataset.layout;
  }

  fitPicturePanel(side, keypadEl, buttons) {
    if (!this.hasPicturePanel(side)) {
      this.leavePicturePanel(side);
      return false;
    }

    const boxEl = this.elements[`${side}ProblemBox`];
    const scrolled = [boxEl.scrollTop, keypadEl.scrollTop];
    boxEl.dataset.picture = "";
    SIDEWAYS_KEYPAD_PROPS.forEach((name) => keypadEl.style.removeProperty(name));
    buttons.forEach((btn) => btn.classList.remove("quiz-btn--compact", "quiz-btn--dense"));

    if (!boxEl.offsetHeight) return true;

    const steps = this.isUprightPhone() ? [PICTURE_PHONE] : PICTURE_TABLET_STEPS;
    if (steps.some((sizes) => this.tryPicturePanel(side, keypadEl, buttons, sizes))) return true;

    this.leavePicturePanel(side);
    this.fitPlainProblemText(side);
    [boxEl.scrollTop, keypadEl.scrollTop] = scrolled;

    return false;
  }

  tryPicturePanel(side, keypadEl, buttons, sizes) {
    const boxEl = this.elements[`${side}ProblemBox`];
    const textEl = this.elements[`${side}ProblemText`];
    const image = this.elements[`${side}ProblemImage`];
    const labels = buttons.map((btn) => btn.querySelector(".quiz-btn-text") || btn);

    keypadEl.style.removeProperty("--quiz-row-min");
    labels.forEach((label) => label.classList.remove("is-force-wrap"));
    keypadEl.dataset.layout = "pairs";
    const { row, tightRow, pairs, column } = sizes;
    textEl.style.fontSize = "";
    const question = {
      min: sizes.question.min,
      max: sizes.question.max ?? Math.floor(parseFloat(window.getComputedStyle(textEl).fontSize)),
    };
    const boxStyle = window.getComputedStyle(boxEl);
    const keypadStyle = window.getComputedStyle(keypadEl);
    const buttonStyle = window.getComputedStyle(buttons[0]);
    const sum = (style, ...names) =>
      names.reduce((total, name) => total + (parseFloat(style[name]) || 0), 0);
    const chrome = sum(buttonStyle, "paddingTop", "paddingBottom", "borderTopWidth", "borderBottomWidth");
    const rowGap = sum(keypadStyle, "rowGap");
    const keypadPad = sum(keypadStyle, "paddingTop", "paddingBottom");
    const width = boxEl.clientWidth - sum(boxStyle, "paddingLeft", "paddingRight");
    const ratio = this.pictureRatio(side, image);
    const natural = Math.floor(width / ratio);
    const wanted = Math.min(natural, Math.floor(width / PICTURE_RATIO));
    const least = Math.min(natural, sizes.minHeight);
    const available =
      boxEl.parentElement.clientHeight -
      sum(boxStyle, "marginTop", "marginBottom", "paddingTop", "paddingBottom", "rowGap");

    const heightOf = (element) => Math.ceil(parseFloat(window.getComputedStyle(element).height));
    const textTooWide = () => textEl.scrollWidth > textEl.clientWidth + 1;
    this.resetQuestionWrap(textEl);
    textEl.style.fontSize = `${Math.max(question.min, TIGHT_OPTION_FONT.readable)}px`;
    if (textTooWide()) textEl.classList.remove("is-one-line");
    const roomBesideQuestion = (px) => {
      textEl.classList.remove("is-force-wrap");
      textEl.style.fontSize = `${px}px`;
      if (px === question.min && textTooWide()) {
        textEl.classList.add("is-force-wrap");
      }

      return available - heightOf(textEl);
    };
    const fitsRow = (label, rowPx, maxLines) => {
      const lineHeight = parseFloat(window.getComputedStyle(label).lineHeight);

      return (
        heightOf(label) + chrome <= rowPx &&
        label.scrollWidth <= label.clientWidth + 1 &&
        (!maxLines || heightOf(label) <= maxLines * lineHeight + 1)
      );
    };
    const fitLabels = (minPx, maxPx, rowPx, maxLines = 0) =>
      this.largestFontPx(minPx, maxPx, (px) => {
        labels.forEach((label) => {
          label.style.fontSize = `${px}px`;
        });

        return labels.every((label) => fitsRow(label, rowPx, maxLines));
      });

    let rows = 2;
    let rowMin = row;
    let font = buttons.length === 4 ? fitLabels(pairs.readable, pairs.readable, row, 2) : null;
    const isColumn = !font;

    if (isColumn) {
      keypadEl.dataset.layout = "stack";
      rows = buttons.length;

      const room = roomBesideQuestion(question.min) - keypadPad - (rows - 1) * rowGap;
      const rowMax = Math.floor((room - least) / rows);
      const rowBesideWanted = Math.floor((room - wanted) / rows);

      const keepsPicture =
        rowBesideWanted >= row && fitLabels(column.min, column.readable, rowBesideWanted);
      let rowAt = rowMax < row ? Math.max(tightRow, rowMax) : rowMax;
      if (keepsPicture) rowAt = rowBesideWanted;

      font =
        fitLabels(column.min, column.readable, rowAt) ??
        fitLabels(column.forced, column.min, rowAt);
      if (!font) {
        labels.forEach((label) => {
          label.classList.toggle("is-force-wrap", !fitsRow(label, rowAt));
        });
        font = fitLabels(column.forced, column.min, rowAt) ?? column.forced;
      }

      rowMin = Math.max(
        Math.min(row, rowAt),
        ...labels.map((label) => heightOf(label) + chrome),
      );
    }

    const keypadHeight = rows * rowMin + (rows - 1) * rowGap + keypadPad;
    const largestQuestion = (height, minPx = question.min) =>
      this.largestFontPx(
        minPx,
        question.max,
        (px) => roomBesideQuestion(px) - keypadHeight >= height && !textTooWide(),
      );
    const shared = Math.max(least, wanted * PICTURE_SHARE_FOR_TEXT);
    const leastBesideReadable = Math.min(least, sizes.leastBesideReadable ?? least);
    const readablePx =
      sizes.question.readable &&
      [wanted, shared, least, leastBesideReadable].reduce(
        (found, height) => found ?? largestQuestion(height, sizes.question.readable),
        null,
      );
    const questionPx =
      readablePx || (largestQuestion(wanted) ?? largestQuestion(shared) ?? question.min);
    const room = roomBesideQuestion(questionPx) - keypadHeight;

    const lowest = readablePx ? leastBesideReadable : least;
    const height = Math.min(natural, Math.max(lowest, room));
    boxEl.style.setProperty("--picture-height", `${height}px`);
    keypadEl.style.setProperty("--quiz-row-min", `${rowMin}px`);
    const excess = boxEl.scrollHeight - boxEl.clientHeight;
    if (excess > 0 && height - excess >= lowest) {
      boxEl.style.setProperty("--picture-height", `${height - excess}px`);
    }

    const rowPx = Math.min(...buttons.map((btn) => btn.offsetHeight));
    const cap = isColumn ? column.max : pairs.max;
    const grown = (font >= column.min && fitLabels(font, cap, rowPx)) || font;
    labels.forEach((label) => {
      label.style.fontSize = `${grown}px`;
    });

    return (
      boxEl.scrollHeight <= boxEl.clientHeight &&
      keypadEl.scrollHeight <= keypadEl.clientHeight + 1 &&
      keypadEl.offsetTop + keypadEl.offsetHeight <= boxEl.parentElement.clientHeight + 1 &&
      buttons.every((btn, index) => fitsRow(labels[index], btn.offsetHeight))
    );
  }

  fitSidewaysPanel(side, keypadEl, buttons) {
    SIDEWAYS_KEYPAD_PROPS.forEach((name) => keypadEl.style.removeProperty(name));

    const labels = buttons.map((btn) => btn.querySelector(".quiz-btn-text") || btn);
    const tryLayout = (layout, tight = false) => {
      keypadEl.dataset.layout = layout;
      keypadEl.toggleAttribute("data-tight", tight);
      const questionPx = this.fitSidewaysQuestion(side);

      return { layout, tight, questionPx, optionPx: this.fitSidewaysLabels(labels, buttons) };
    };
    const whole = ({ questionPx, optionPx }) => questionPx && optionPx;
    const tried = (buttons.length === 4 ? ["grid", "stack"] : ["stack"]).map((layout) => tryLayout(layout));
    let best = tried
      .filter(whole)
      .sort((left, right) => right.optionPx - left.optionPx)[0];

    if (!best) {
      const tight = tryLayout("stack", true);
      best = tight.questionPx ? tight : tried[0];
    }

    keypadEl.dataset.layout = best.layout;
    keypadEl.toggleAttribute("data-tight", best.tight);
    if (!this.fitSidewaysQuestion(side)) this.autoFitProblemText(side);

    if (this.fitSidewaysLabels(labels, buttons)) return;

    labels.forEach((label, index) => {
      label.classList.toggle(
        "is-force-wrap",
        !this.textFits(label, buttons[index]),
      );
    });
    this.fitSidewaysLabels(labels, buttons, 9);
  }

  fitSidewaysQuestion(side) {
    const textEl = this.elements[`${side}ProblemText`];
    const boxEl = this.elements[`${side}ProblemBox`];
    if (!textEl || !boxEl) return SIDEWAYS_FONT.min;

    this.resetQuestionWrap(textEl);

    const px = this.fitCalculation(textEl, TIGHT_OPTION_FONT.readable, () =>
      this.largestFontPx(SIDEWAYS_FONT.min, SIDEWAYS_FONT.question, (size) => {
        textEl.style.fontSize = `${size}px`;

        return this.textFits(textEl, boxEl);
      }),
    );
    if (px) textEl.style.fontSize = `${px}px`;

    return px;
  }

  fitSidewaysLabels(labels, buttons, minPx = SIDEWAYS_FONT.min) {
    const wholeWords = minPx === SIDEWAYS_FONT.min;
    if (wholeWords) {
      labels.forEach((label) => label.classList.remove("is-force-wrap"));
    }

    return this.largestFontPx(minPx, wholeWords ? SIDEWAYS_FONT.option : minPx + 3, (px) => {
      labels.forEach((label) => {
        label.style.fontSize = `${px}px`;
      });

      return labels.every((label, index) => this.textFits(label, buttons[index]));
    });
  }

  largestFontPx(minPx, maxPx, fits) {
    for (let px = maxPx; px > minPx; px -= 1) {
      if (fits(px)) return px;
    }

    return fits(minPx) ? minPx : null;
  }

  resolveQuizOptionLayout(keypadEl, buttons) {
    const rect = keypadEl.getBoundingClientRect();
    const width = Math.max(1, rect.width || keypadEl.clientWidth || 1);
    const optionCount = buttons.length;
    const maxTextLength = Math.max(
      0,
      ...buttons.map((btn) =>
        String(btn.querySelector(".quiz-btn-text")?.textContent || btn.textContent || "")
          .replace(/\s+/g, " ")
          .trim().length,
      ),
    );
    const coarsePointer = window.matchMedia?.("(pointer: coarse)").matches ?? false;
    const compactViewport = window.matchMedia?.("(max-width: 640px)").matches ?? window.innerWidth <= 640;

    if (optionCount <= 3) return "stack";
    if (compactViewport || width < 220) return "stack";
    if (coarsePointer && width < 280) return "stack";
    if (maxTextLength >= 12 && width < 340) return "stack";

    return "grid";
  }

  getQuizOptionMetrics(keypadEl, buttons) {
    const rect = keypadEl.getBoundingClientRect();
    const styles = window.getComputedStyle(keypadEl);
    const columns = this.countGridTracks(styles.gridTemplateColumns);
    const rows = Math.max(1, Math.ceil(buttons.length / Math.max(columns, 1)));
    const gapX = parseFloat(styles.columnGap || styles.gap || "0") || 0;
    const gapY = parseFloat(styles.rowGap || styles.gap || "0") || 0;
    const width = Math.max(1, rect.width || keypadEl.clientWidth || 1);
    const height = Math.max(1, rect.height || keypadEl.clientHeight || 1);
    const cellWidth = Math.max(
      96,
      (width - gapX * Math.max(columns - 1, 0)) / Math.max(columns, 1),
    );
    const cellHeight = Math.max(
      54,
      (height - gapY * Math.max(rows - 1, 0)) / Math.max(rows, 1),
    );

    const textLengths = buttons.map((btn) =>
      String(btn.querySelector(".quiz-btn-text")?.textContent || btn.textContent || "")
        .replace(/\s+/g, " ")
        .trim().length,
    );
    const maxLength = Math.max(8, ...textLengths);
    const avgLength = Math.max(
      6,
      textLengths.reduce((sum, len) => sum + len, 0) / Math.max(textLengths.length, 1),
    );
    const density = maxLength * 0.62 + avgLength * 0.38;
    const coarsePointer = window.matchMedia?.("(pointer: coarse)").matches ?? false;
    const isCompact = cellWidth < 152 || cellHeight < 74;
    const isDense = density > 18 || cellWidth < 136;

    // The ceiling follows the cell, not a fixed pixel cap: a short option in a
    // tall button reads at full size, and the width term still pulls long text
    // back down before the binary fit has to wrap it.
    const fontCeiling = coarsePointer ? 24 : 28;
    const fontPx = Math.floor(
      this.clamp(
        Math.min(
          cellHeight * (columns > 1 ? 0.32 : 0.38),
          cellWidth / Math.max(density * 0.5, 5.4),
          fontCeiling,
        ),
        isDense ? 10 : 11,
        fontCeiling,
      ),
    );
    const minFontPx = Math.floor(
      this.clamp(
        fontPx * (isDense ? 0.8 : 0.84),
        9,
        isCompact ? 13 : 15,
      ),
    );
    const badgePx = Math.round(
      this.clamp(
        Math.min(
          cellHeight * 0.42,
          cellWidth * (columns > 1 ? 0.24 : 0.18),
        ),
        24,
        36,
      ),
    );
    const badgeFontPx = Math.round(this.clamp(badgePx * 0.42, 11, 15));
    const padXPx = Math.round(this.clamp(cellWidth * 0.08, 8, 14));
    const padYPx = Math.round(this.clamp(cellHeight * 0.16, 7, 12));
    const innerGapPx = Math.round(
      this.clamp(Math.min(cellWidth, cellHeight) * 0.075, 6, 12),
    );

    return {
      fontPx,
      minFontPx,
      badgePx,
      badgeFontPx,
      padXPx,
      padYPx,
      innerGapPx,
      isCompact,
      isDense,
    };
  }

  countGridTracks(value) {
    const source = String(value || "").trim();
    if (!source || source === "none") return 1;

    let depth = 0;
    let token = "";
    let count = 0;

    for (const char of source) {
      if (char === "(") depth += 1;
      if (char === ")") depth = Math.max(0, depth - 1);

      if (/\s/.test(char) && depth === 0) {
        if (token.trim()) {
          count += 1;
          token = "";
        }
        continue;
      }

      token += char;
    }

    if (token.trim()) {
      count += 1;
    }

    return Math.max(1, count);
  }

  /*
   * A text-only question owns the whole card, so it is allowed to grow past the
   * CSS base size until the wrapped block fills the box; a question that shares
   * the card with an image keeps the CSS size as its ceiling.
   */
  autoFitProblemText(side) {
    const textEl = this.elements[`${side}ProblemText`];
    const boxEl = this.elements[`${side}ProblemBox`];
    if (!textEl || !boxEl) return;

    if (this.hasPicturePanel(side)) return;
    this.leavePicturePanel(side);
    this.fitPlainProblemText(side);
  }

  fitPlainProblemText(side) {
    const textEl = this.elements[`${side}ProblemText`];
    const boxEl = this.elements[`${side}ProblemBox`];

    if (this.isMathMode()) {
      this.fitTextToBox(textEl, boxEl, 11);
      return;
    }

    const hasImage = boxEl.dataset.hasImage === "true";
    const boxHeight = boxEl.clientHeight || 0;
    const growTo = hasImage
      ? null
      : Math.round(this.clamp(boxHeight * 0.38, 16, 44));

    this.fitTextToBox(textEl, boxEl, 10, growTo);
  }

  /*
   * Words wrap whole by default, so the size is chosen so the longest word
   * still fits on a line. Only when even the smallest size cannot hold it is
   * mid-word breaking switched on, which keeps normal labels readable.
   */
  fitTextToBox(textEl, boxEl, minPx = 12, growToPx = null) {
    textEl.style.fontSize = "";
    this.resetQuestionWrap(textEl);

    const basePx = Math.floor(parseFloat(getComputedStyle(textEl).fontSize) || 16);
    const maxPx = Math.max(minPx, Math.floor(growToPx ?? basePx));

    if (maxPx <= basePx && this.textFits(textEl, boxEl)) return;

    const search = () => {
      let low = minPx;
      let high = maxPx;
      let best = null;

      while (low <= high) {
        const mid = Math.floor((low + high) / 2);
        textEl.style.fontSize = `${mid}px`;

        if (this.textFits(textEl, boxEl)) {
          best = mid;
          low = mid + 1;
        } else {
          high = mid - 1;
        }
      }

      return best;
    };

    const { readable } = this.isUprightPhone() ? TIGHT_OPTION_FONT : LARGE_OPTION_FONT;
    let best = this.fitCalculation(textEl, readable, search);

    if (best === null) {
      textEl.classList.add("is-force-wrap");
      best = search() ?? minPx;
    }

    textEl.style.fontSize = `${best}px`;
  }

  textFits(textEl, boxEl) {
    const boxHeight = boxEl.clientHeight || 0;
    const boxWidth = boxEl.clientWidth || 0;
    const boxFitsHeight = boxEl.scrollHeight <= boxHeight + 1;
    const boxFitsWidth = boxEl.scrollWidth <= boxWidth + 1;
    const textFitsWidth =
      textEl.clientWidth === 0 || textEl.scrollWidth <= textEl.clientWidth + 1;

    return boxFitsHeight && boxFitsWidth && textFitsWidth;
  }

  fitBoardToViewport() {
    const stage = this.elements.gameStage;
    const board = this.elements.gameBoard;
    const shell = this.elements.gameShell;

    if (!stage || !board || !shell) return;

    stage.style.setProperty("--game-scale", "1");

    const cs = window.getComputedStyle(shell);
    const padX =
      parseFloat(cs.paddingLeft || "0") + parseFloat(cs.paddingRight || "0");
    const padY =
      parseFloat(cs.paddingTop || "0") + parseFloat(cs.paddingBottom || "0");

    const availW = Math.max(0, shell.clientWidth - padX);
    const availH = Math.max(0, shell.clientHeight - padY);

    const baseW = board.offsetWidth || 1;
    const baseH = board.offsetHeight || 1;

    const fitScale = Math.min(availW / baseW, availH / baseH, 3);

    this.state.fitScale = fitScale;
    this.state.zoomMinPercent = this.deriveZoomFloorPercent(fitScale);

    this.state.zoomMaxPercent = this.config.zoom.maxPercent;
    this.state.zoomRenderCeilingPercent = this.deriveZoomRenderCeilingPercent(
      fitScale,
      availW,
      availH,
      baseW,
      baseH,
    );

    const clampedZoomPercent = this.clamp(
      this.state.zoomPercent,
      this.config.zoom.minPercent,
      this.state.zoomMaxPercent,
    );

    // This runs on every resize frame: persist only when the value really moved.
    if (clampedZoomPercent !== this.state.zoomPercent) {
      this.state.zoomPercent = clampedZoomPercent;
      this.writeSettingsPatch({
        [this.config.zoom.settingsField]: clampedZoomPercent,
      });
    }

    // Neither the floor nor the ceiling reaches the teacher's stored choice:
    // both are rendered only, so no number the fit derived is ever saved.
    this.state.effectiveZoomPercent = this.renderZoomPercent(
      this.state.zoomPercent,
    );

    const finalScale = fitScale * (this.state.effectiveZoomPercent / 100);

    stage.style.setProperty("--game-scale", finalScale.toFixed(4));

    if (this.elements.startModalContent) {
      this.elements.startModalContent.style.setProperty(
        "--modal-scale",
        (this.state.effectiveZoomPercent / 100).toFixed(4),
      );
    }

    this.updateZoomControls();
  }

  smallestTargetCssSize() {
    const stage = this.elements.gameStage;
    const board = this.elements.gameBoard;

    if (!stage || !board) return 0;

    // A transform does not change layout, so the rendered box divided by the
    // board's own scale is the target's CSS size at whatever zoom is applied.
    const base = board.offsetWidth || 0;
    const scale = base > 0 ? board.getBoundingClientRect().width / base : 0;

    if (!(scale > 0)) return 0;

    let smallest = 0;

    stage
      .querySelectorAll(".quiz-btn, .key-btn, .compare-btn")
      .forEach((target) => {
        if (target.offsetParent === null) return;

        const rect = target.getBoundingClientRect();
        const side = Math.min(rect.width, rect.height) / scale;

        if (side <= 0) return;
        if (smallest === 0 || side < smallest) smallest = side;
      });

    return smallest;
  }

  deriveZoomFloorPercent(fitScale) {
    const cssSize = this.smallestTargetCssSize();

    if (!(cssSize > 0) || !(fitScale > 0)) return this.config.zoom.minPercent;

    return this.clamp(
      Math.ceil((MIN_TARGET_CSS_PX / (cssSize * fitScale)) * 100),
      this.config.zoom.minPercent,
      100,
    );
  }

  refreshZoomFloor() {
    const floor = this.deriveZoomFloorPercent(this.state.fitScale || 0);

    if (floor === this.state.zoomMinPercent) return;

    this.fitBoardToViewport();
  }

  scheduleAutoStartZoom() {
    window.requestAnimationFrame(() => {
      window.requestAnimationFrame(() => this.applyPendingAutoStartZoom());
    });

    window.setTimeout(() => this.applyPendingAutoStartZoom(), 220);
  }

  applyPendingAutoStartZoom() {
    if (!this.state.pendingAutoStartZoom) return;

    this.state.pendingAutoStartZoom = false;

    this.fitBoardToViewport();
    this.autoFitAllProblemTexts();
    this.autoFitAllOptionTexts();
  }

  clamp(v, min, max) {
    return Math.max(min, Math.min(max, v));
  }
}

document.addEventListener("DOMContentLoaded", () => {
  new TugOfWarGame();
});
