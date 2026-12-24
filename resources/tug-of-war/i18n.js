import { guestGate } from "../js/lib/guest-gate.js";
import { SETTINGS_STORAGE_KEY } from "./storage-keys.js";

const translations = window.__TUG_I18N__ || {};
const demoStrings = window.__TUG_DEMO_I18N__ || {};

function normalizeSettings(input) {
  const src = input && typeof input === "object" ? input : {};
  const out = {};

  if (typeof src.lang === "string" && translations[src.lang]) {
    out.lang = src.lang;
  }

  const zoom = Number(src.zoomPercent);
  if (Number.isFinite(zoom)) out.zoomPercent = Math.round(zoom);

  const boardZoom = Number(src.boardZoomPercent);
  if (Number.isFinite(boardZoom)) out.boardZoomPercent = Math.round(boardZoom);

  const volume = Number(src.volumePercent);
  if (Number.isFinite(volume)) out.volumePercent = Math.round(volume);

  if (typeof src.isMuted === "boolean") {
    out.isMuted = src.isMuted;
  } else if (src.isMuted === "1" || src.isMuted === 1) {
    out.isMuted = true;
  } else if (src.isMuted === "0" || src.isMuted === 0) {
    out.isMuted = false;
  }

  if (typeof src.selectedAudioId === "string" && src.selectedAudioId.trim()) {
    out.selectedAudioId = src.selectedAudioId.trim();
  }

  return out;
}

function readSettingsRaw() {
  try {
    const raw = localStorage.getItem(SETTINGS_STORAGE_KEY) || "";
    if (!raw) return {};
    return normalizeSettings(JSON.parse(raw));
  } catch (_) {
    return {};
  }
}

function writeSettingsRaw(next) {
  try {
    localStorage.setItem(
      SETTINGS_STORAGE_KEY,
      JSON.stringify(normalizeSettings(next)),
    );
  } catch (_) {
    // ignore
  }
}

const GameSettingsStore = {
  storageKey: SETTINGS_STORAGE_KEY,
  read() {
    return readSettingsRaw();
  },
  get(name, fallback) {
    const data = readSettingsRaw();
    return Object.prototype.hasOwnProperty.call(data, name)
      ? data[name]
      : fallback;
  },
  update(patch) {
    const current = readSettingsRaw();
    const next = normalizeSettings({ ...current, ...(patch || {}) });
    writeSettingsRaw(next);
    return next;
  },
};

window.__TUG_GAME_SETTINGS__ = GameSettingsStore;

function questionsFollowPageLanguage() {
  const config = window.__GAME_CONFIG__ || {};
  return Boolean(config.demoSlug) && config.mode !== "math";
}

class I18n {
  constructor() {
    this.pageLang = this.readPageLang();
    this.currentLang = this.resolveInitialLang();
    this.init();
  }

  readPageLang() {
    return String(document.documentElement.getAttribute("lang") || "")
      .trim()
      .toLowerCase()
      .split("-")[0];
  }

  resolveInitialLang() {
    const docLang = String(document.documentElement.getAttribute("lang") || "")
      .trim()
      .toLowerCase()
      .split("-")[0];
    if (questionsFollowPageLanguage() && translations[docLang]) return docLang;

    const stored = GameSettingsStore.get("lang", "");
    if (stored && translations[stored]) return stored;

    if (translations[docLang]) return docLang;

    return "uz";
  }

  init() {
    this.setupLanguageButtons();
    this.updateLanguage(this.currentLang);
  }

  setupLanguageButtons() {
    this.langButtons = Array.from(document.querySelectorAll(".lang-btn"));
    this.langSelector = document.getElementById("languageSelector");
    this.langToggle = document.getElementById("langToggle");
    this.langToggleFlag = document.getElementById("langToggleFlag");
    this.langToggleText = document.getElementById("langToggleText");
    this.langMenu = document.getElementById("langMenu");

    this.langButtons.forEach((btn) => {
      btn.addEventListener("click", () => {
        const lang = btn.getAttribute("data-lang");
        this.closeLangMenu();
        this.selectLanguage(lang);
      });
    });

    if (this.langToggle) {
      this.langToggle.addEventListener("click", (event) => {
        event.stopPropagation();
        this.toggleLangMenu();
      });
    }

    window.addEventListener("resize", () => {
      if (this.langSelector?.classList.contains("open")) {
        this.syncLangMenuPlacement();
      }
    });

    window.addEventListener("orientationchange", () => {
      if (this.langSelector?.classList.contains("open")) {
        this.syncLangMenuPlacement();
      }
    });

    document.addEventListener("click", (event) => {
      if (!this.langSelector) return;
      if (!this.langSelector.contains(event.target)) {
        this.closeLangMenu();
      }
    });

    document.addEventListener("keydown", (event) => {
      if (event.key === "Escape") {
        this.closeLangMenu();
      }
    });

    this.updateToggleDisplay(this.currentLang);
  }

  selectLanguage(lang) {
    if (!translations[lang]) return;

    if (questionsFollowPageLanguage()) {
      const page = window.__GAME_CONFIG__?.localeUrls?.[lang]?.page;
      if (!page || lang === this.currentLang) return;

      GameSettingsStore.update({ lang });
      this.replaceAddress(page);
    } else {
      GameSettingsStore.update({ lang });
    }

    this.updateLanguage(lang);
  }

  replaceAddress(page) {
    const { history, location } = window;

    try {
      history.replaceState(
        history.state,
        "",
        page + location.search + location.hash,
      );
    } catch (_) {
      return;
    }
  }

  toggleLangMenu() {
    if (!this.langSelector || !this.langToggle) return;
    if (this.langSelector.classList.contains("open")) {
      this.closeLangMenu();
      return;
    }

    this.syncLangMenuPlacement();
    if (this.langMenu) this.langMenu.inert = false;
    this.langSelector.classList.add("open");
    this.langToggle.setAttribute("aria-expanded", "true");
    window.requestAnimationFrame(() => this.syncLangMenuPlacement());
  }

  closeLangMenu() {
    if (!this.langSelector || !this.langToggle) return;
    const hadFocus = Boolean(this.langMenu?.contains(document.activeElement));
    this.langSelector.classList.remove("open");
    this.langToggle.setAttribute("aria-expanded", "false");
    if (hadFocus) this.langToggle.focus({ preventScroll: true });
    if (this.langMenu) this.langMenu.inert = true;
  }

  syncLangMenuPlacement() {
    if (!this.langSelector || !this.langToggle || !this.langMenu) return;

    const viewportMargin = 12;
    const gap = 8;
    const toggleRect = this.langToggle.getBoundingClientRect();
    const menuWidth = Math.max(this.langMenu.offsetWidth, 156);
    const menuHeight = Math.max(this.langMenu.offsetHeight, 0);

    const maxViewportLeft = Math.max(
      viewportMargin,
      window.innerWidth - menuWidth - viewportMargin,
    );
    const viewportLeft = Math.min(
      Math.max(toggleRect.left, viewportMargin),
      maxViewportLeft,
    );
    const relativeLeft = Math.round(viewportLeft - toggleRect.left);

    this.langMenu.style.setProperty("--lang-menu-left", `${relativeLeft}px`);

    const spaceAbove = toggleRect.top - viewportMargin;
    const spaceBelow = window.innerHeight - toggleRect.bottom - viewportMargin;
    const placement =
      spaceAbove >= menuHeight + gap || spaceAbove >= spaceBelow
        ? "up"
        : "down";

    this.langSelector.dataset.placement = placement;
  }

  updateToggleDisplay(lang) {
    if (!this.langToggleFlag) return;

    const button =
      this.langButtons?.find((btn) => btn.getAttribute("data-lang") === lang) ||
      null;

    if (!button) {
      const fallback = (lang || "").toUpperCase();
      if (this.langToggleText) {
        this.langToggleText.textContent = fallback;
      }
      if (this.langToggle) {
        this.langToggle.setAttribute("aria-label", fallback);
        this.langToggle.setAttribute("title", fallback);
      }
      return;
    }

    const shortText = button.getAttribute("data-short");
    const labelText =
      shortText ||
      button.querySelector("span")?.textContent ||
      (lang || "").toUpperCase();

    if (this.langToggleText) {
      this.langToggleText.textContent = labelText.trim();
    }

    const accessibleLabel =
      button.querySelector("span")?.textContent?.trim() || labelText.trim();
    if (this.langToggle) {
      this.langToggle.setAttribute("aria-label", accessibleLabel);
      this.langToggle.setAttribute("title", accessibleLabel);
    }

    const img = button.querySelector("img");
    if (img) {
      this.langToggleFlag.src = img.src;
      this.langToggleFlag.alt = img.alt || lang;
    }
  }

  updateLanguage(lang) {
    if (!translations[lang]) return;

    this.currentLang = lang;
    if (!questionsFollowPageLanguage()) GameSettingsStore.update({ lang });
    document.documentElement.setAttribute("lang", lang);

    (this.langButtons || document.querySelectorAll(".lang-btn")).forEach((btn) => {
      const isActive = btn.getAttribute("data-lang") === lang;
      btn.classList.toggle("active", isActive);
      btn.setAttribute("aria-selected", isActive ? "true" : "false");
    });

    this.updateToggleDisplay(lang);
    this.translatePage();

    document.dispatchEvent(
      new CustomEvent("languageChanged", { detail: { lang: this.currentLang } }),
    );
  }

  translatePage() {
    const t = translations[this.currentLang];
    const demo = demoStrings[this.currentLang] || {};
    const isMathMode = window.__GAME_CONFIG__?.mode === "math";

    const elements = {
      modalTitle: t.modalTitle,
      setupHeaderSubtitle: t.setupStepsAria,

      stepPrimary: t.stepTime,
      stepSecondary: isMathMode ? t.stepOperations : t.stepTeams,
      stepTertiary: t.stepDigits,
      stepTeams: t.stepTeams,
      timeSelectLabel: t.timeSelectLabel,
      time1Text: t.time1Text,
      time3Text: t.time3Text,
      time5Text: t.time5Text,
      time10Text: t.time10Text,
      timeInfiniteText: t.timeInfiniteText,
      operationLabel: t.operationLabel,
      operationHint: t.operationHint,
      opAddText: t.opAddText,
      opSubText: t.opSubText,
      opMulText: t.opMulText,
      opDivText: t.opDivText,
      opCompareText: t.opCompareText,
      digitSelectLabel: t.digitSelectLabel,
      digitSelectHint: t.digitSelectHint,
      digit1Range: t.digit1Range,
      digit2Range: t.digit2Range,
      digit3Range: t.digit3Range,
      digit1Text: t.digit1Text,
      digit2Text: t.digit2Text,
      digit3Text: t.digit3Text,

      team1Label: t.team1Label,
      team2Label: t.team2Label,
      team1LabelMath: t.team1Label,
      team2LabelMath: t.team2Label,

      startBtnText: t.startBtnText,
      backBtnText: t.backBtnText,
      nextBtnText: t.nextBtnText,
      playAgainText: t.playAgainText,
      settingsBtnText: t.settingsBtnText,
      winnerGameOverLabel: t.gameOverLabel,
      copyGameLinkText: t.copyGameLinkText,
      telegramActionText: t.telegramAria,

      winnerMessage: t.winnerMessage,
      winnerSaveNoticeText: t.resultSaveFailed,
      winnerSavePendingText: t.resultSaving,
      winnerSaveEarlierText: t.resultEarlierFailed,
      correctAnswersLabel: t.correctAnswersLabel,
      timeLabel: t.timeLabel,

      demoAboutTitle: demo.demoAboutTitle,
      demoAboutLead: demo.demoAboutLead,
      demoAboutMeta: demo.demoAboutMeta,
      demoAboutSamples: demo.demoAboutSamples,
    };

    Object.keys(elements).forEach((key) => {
      const el = document.getElementById(key);
      if (el && typeof elements[key] === "string") el.textContent = elements[key];
    });

    const setAttr = (id, attr, value) => {
      const el = document.getElementById(id);
      if (el) el.setAttribute(attr, value);
    };

    setAttr("homeBtn", "aria-label", t.homeAria);
    setAttr("homeBtn", "title", t.homeAria);
    setAttr("setupStepper", "aria-label", t.setupStepsAria);
    setAttr("leftQuizKeypad", "aria-label", t.answerOptionsAria);
    setAttr("rightQuizKeypad", "aria-label", t.answerOptionsAria);
    setAttr("leftMathKeypad", "aria-label", t.answerOptionsAria);
    setAttr("rightMathKeypad", "aria-label", t.answerOptionsAria);
    setAttr("leftCompareKeypad", "aria-label", t.answerOptionsAria);
    setAttr("rightCompareKeypad", "aria-label", t.answerOptionsAria);
    setAttr("viewControls", "aria-label", t.viewControlsAria);
    setAttr("audioControlsGroup", "aria-label", t.soundControlsAria);
    setAttr("zoomControlsGroup", "aria-label", t.zoomControlsAria);
    setAttr("viewSettingsBtn", "aria-label", t.viewSettings);
    setAttr("viewSettingsBtn", "title", t.viewSettings);

    setAttr("audioToggleBtn", "aria-label", t.muteSound);
    setAttr("audioToggleBtn", "title", t.muteSound);
    setAttr("volumeDownBtn", "aria-label", t.volumeDown);
    setAttr("volumeDownBtn", "title", t.volumeDown);
    setAttr("volumeUpBtn", "aria-label", t.volumeUp);
    setAttr("volumeUpBtn", "title", t.volumeUp);
    setAttr("zoomOutBtn", "aria-label", t.zoomOut);
    setAttr("zoomOutBtn", "title", t.zoomOut);
    setAttr("zoomInBtn", "aria-label", t.zoomIn);
    setAttr("zoomInBtn", "title", t.zoomIn);
    setAttr("fullscreenBtn", "aria-label", t.fullscreen);
    setAttr("fullscreenBtn", "title", t.fullscreen);
    setAttr("openSettingsBtn", "aria-label", t.settingsBtnText);
    setAttr("openSettingsBtn", "title", t.settingsBtnText);
    setAttr("copyGameLinkBtn", "aria-label", t.copyGameLinkText);
    setAttr("copyGameLinkBtn", "title", t.copyGameLinkText);
    setAttr("telegramActionBtn", "aria-label", t.telegramAria);
    setAttr("telegramActionBtn", "title", t.telegramAria);
    ["leftResultChip", "rightResultChip"].forEach((id) => {
      setAttr(id, "aria-label", t.winnerStatus);
      setAttr(id, "title", t.winnerStatus);
    });

    ["teamLeftName", "teamRightName", "teamLeftNameMath", "teamRightNameMath"].forEach((id) => {
      const input = document.getElementById(id);
      if (input) {
        input.placeholder = t.teamPlaceholder;
      }
    });

    const syncQuestionPlaceholder = (id) => {
      const el = document.getElementById(id);
      if (!el) return;
      const current = (el.textContent || "").trim();
      const known = Object.values(translations)
        .map((dict) => dict.questionPlaceholder)
        .concat("");
      if (known.includes(current)) {
        el.textContent = t.questionPlaceholder;
      }
    };

    syncQuestionPlaceholder("leftProblemText");
    syncQuestionPlaceholder("rightProblemText");

    if (!questionsFollowPageLanguage()) return;

    this.syncRenderedSamples();
    if (demo.page) this.translateServerTexts(demo.page);
  }

  syncRenderedSamples() {
    ["demoAboutMeta", "demoAboutSamplesBlock"].forEach((id) => {
      const el = document.getElementById(id);
      if (el) el.hidden = this.currentLang !== this.pageLang;
    });
  }

  translateServerTexts(page) {
    const setText = (selector, value) => {
      document.querySelectorAll(selector).forEach((el) => {
        el.textContent = value;
      });
    };
    const setAttr = (selector, attr, value) => {
      document.querySelectorAll(selector).forEach((el) => {
        el.setAttribute(attr, value);
      });
    };

    document.title = page.title;
    setText(".game-play-topbar h1", page.heading);
    setAttr(".game-play-topbar__brand", "href", page.brandUrl);
    setText(
      "#leftProblemImageUnavailable, #rightProblemImageUnavailable",
      page.imageUnavailable,
    );

    const { title, options } = page.background;
    setAttr(
      "[data-game-bg-toggle], [data-game-bg-panel], .game-bg-swatches, .view-group--background",
      "aria-label",
      title,
    );
    setAttr("[data-game-bg-toggle]", "title", title);
    setText(".game-bg-panel__title", title);

    Object.keys(options).forEach((id) => {
      const swatch = `[data-game-bg-value="${id}"]`;
      setAttr(swatch, "title", options[id]);
      setText(`${swatch} .game-bg-swatch__label`, options[id]);
    });

    guestGate()?.localize(page.guestGate);
  }

  t(key) {
    return translations[this.currentLang]?.[key] || key;
  }

  getCountdown(num) {
    return translations[this.currentLang]?.countdown?.[num] || String(num);
  }
}

window.i18n = new I18n();
