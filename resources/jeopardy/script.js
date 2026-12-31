import * as homeCardRound from "../js/lib/home-cards-play.js";
import { goHomeOrBack } from "../js/lib/home-nav.js";
import { pruneNamespacedKeys, stampedPayload } from "../js/lib/game-storage.js";
import { bindPressFeedback } from "../js/lib/press-feedback.js";
import { createResultWindow } from "../js/lib/result-window.js";
import { bindFullscreenSwitch, createSettingsCard } from "../js/lib/settings-card.js";

const SCORE_ARM_MS = 600;

const SIDEWAYS_PHONE_QUERY =
  "(orientation: landscape) and (min-width: 480px) and (max-height: 500px) and (min-aspect-ratio: 7/5)";

(function () {
  const boot = window.ZAKOVAT_GAME || {};
  const questionsSeed = Array.isArray(boot.questions) ? boot.questions : [];
  const username = String(boot.username || "");
  const subjectSlug = String(boot.subjectSlug || "");
  const homeUrl = String(boot.homeUrl || "/game");
  const labels = boot.labels || {};
  const soundBaseUrl = normalizeSoundBaseUrl(
    boot.soundBaseUrl || "/assets/quiz/sound",
  );
  const storageKey = ["edugames:jeopardy:state", username, subjectSlug]
    .filter(Boolean)
    .join(":");

  const LIMITS = {
    maxCategories: Math.round(clamp(Number(boot.maxCategories || 8), 1, 8)),
    maxRows: Math.round(clamp(Number(boot.maxRows || 8), 1, 8)),
    pointStep: Math.max(1, Math.round(Number(boot.pointStep || 100))),
    maxTeams: Math.max(2, Math.round(Number(boot.maxTeams || 6))),
  };

  const refs = {
    teamList: document.getElementById("teamList"),
    bottomDock: document.querySelector(".zk-team-stage"),
    settingsTeamList: document.getElementById("settingsTeamList"),
    addTeamBtn: document.getElementById("addTeamBtn"),
    resetBtn: document.getElementById("resetBtn"),
    settingsBtn: document.getElementById("settingsBtn"),
    settingsModal: document.getElementById("settingsModal"),
    settingsCloseBtn: document.getElementById("settingsCloseBtn"),
    viewControls: document.getElementById("viewControls"),
    viewControlsPanel: document.getElementById("viewControlsPanel"),
    viewSettingsBtn: document.getElementById("viewSettingsBtn"),
    deductWrong: document.getElementById("deductWrong"),
    enableTimer: document.getElementById("enableTimer"),
    timerSeconds: document.getElementById("timerSeconds"),
    statsQuestions: document.getElementById("statsQuestions"),
    statsAnswered: document.getElementById("statsAnswered"),
    statsRemaining: document.getElementById("statsRemaining"),
    statsPoints: document.getElementById("statsPoints"),
    chipAnswered: document.getElementById("chipAnswered"),
    activeTeamName: document.getElementById("activeTeamName"),
    questionGrid: document.getElementById("questionGrid"),
    homeBtn: document.getElementById("homeBtn"),
    fullscreenBtn: document.getElementById("fullscreenBtn"),
    questionModal: document.getElementById("questionModal"),
    modalQuestionIndex: document.getElementById("modalQuestionIndex"),
    modalQuestionPoints: document.getElementById("modalQuestionPoints"),
    modalQuestionTitle: document.getElementById("modalQuestionTitle"),
    modalQuestionContent: document.getElementById("modalQuestionContent"),
    modalCaption: document.getElementById("modalCaption"),
    revealAnswerBtn: document.getElementById("revealAnswerBtn"),
    answerBlock: document.getElementById("answerBlock"),
    modalAnswerText: document.getElementById("modalAnswerText"),
    markCorrectBtn: document.getElementById("markCorrectBtn"),
    markWrongBtn: document.getElementById("markWrongBtn"),
    modalTimer: document.getElementById("modalTimer"),
    modalTimerValue: document.getElementById("modalTimerValue"),
    finishRanking: document.getElementById("finishRanking"),
    playAgainBtn: document.getElementById("playAgainBtn"),
    toGamesBtn: document.getElementById("toGamesBtn"),
    confirmModal: document.getElementById("confirmModal"),
    confirmTitle: document.getElementById("confirmTitle"),
    confirmMessage: document.getElementById("confirmMessage"),
    confirmOkBtn: document.getElementById("confirmOkBtn"),
    confirmCancelBtn: document.getElementById("confirmCancelBtn"),
  };

  const state = createInitialState();
  const soundFx = createSoundFx();
  const settingsCard = createSettingsCard({
    cluster: refs.viewControls,
    toggle: refs.viewSettingsBtn,
    panel: refs.viewControlsPanel,
  });
  const resultWindow = createResultWindow(
    document.getElementById("finishModal"),
    { confetti: true },
  );
  let timerInterval = null;
  let timerLeft = 0;
  let timerDeadline = 0;
  let countdownLastSecond = null;
  let confirmResolver = null;
  let introRetryTimeout = null;
  let homeCardRoundBegun = false;
  const modalReturnFocus = new WeakMap();

  function focusableElements(modal) {
    if (!(modal instanceof HTMLElement)) return [];
    const dialog = modal.querySelector('[role="dialog"]');
    if (!(dialog instanceof HTMLElement)) return [];

    return Array.from(dialog.querySelectorAll(
      'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
    )).filter((element) => element instanceof HTMLElement && !element.closest('[hidden], [inert]'));
  }

  function beginModalFocus(modal, preferredTarget = null) {
    if (!(modal instanceof HTMLElement)) return;
    modalReturnFocus.set(modal, document.activeElement instanceof HTMLElement ? document.activeElement : null);

    requestAnimationFrame(() => {
      const dialog = modal.querySelector('[role="dialog"]');
      const target = preferredTarget instanceof HTMLElement
        ? preferredTarget
        : focusableElements(modal)[0] || dialog;
      target?.focus?.({ preventScroll: true });
    });
  }

  function restoreModalFocus(modal) {
    const target = modalReturnFocus.get(modal);
    modalReturnFocus.delete(modal);

    if (target instanceof HTMLElement && document.contains(target) && !target.closest('[hidden], [inert]')) {
      requestAnimationFrame(() => target.focus({ preventScroll: true }));
    }
  }

  function topOpenModal() {
    return [refs.confirmModal, refs.questionModal, refs.settingsModal]
      .find((modal) => modal instanceof HTMLElement && !modal.hidden) || null;
  }

  function trapModalFocus(event, modal) {
    const dialog = modal?.querySelector('[role="dialog"]');
    if (!(dialog instanceof HTMLElement)) return;

    const focusable = focusableElements(modal);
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

  function normalizeSoundBaseUrl(value) {
    return String(value || "/assets/quiz/sound")
      .trim()
      .replace(/\/+$/, "");
  }

  function toSnakeCase(value) {
    return String(value || "")
      .replace(/([a-z0-9])([A-Z])/g, "$1_$2")
      .replace(/[-\s]+/g, "_")
      .toLowerCase();
  }

  function applyReplacements(template, replacements) {
    const source = String(template || "");
    if (!replacements || typeof replacements !== "object") {
      return source;
    }

    return Object.entries(replacements).reduce((message, entry) => {
      const replacementKey = String(entry[0] || "");
      if (!replacementKey) {
        return message;
      }

      return message.replaceAll(`:${replacementKey}`, String(entry[1] ?? ""));
    }, source);
  }

  function text(key, fallback, replacements) {
    const directKey = String(key || "");
    const snakeKey = toSnakeCase(directKey);
    const value = Object.prototype.hasOwnProperty.call(labels, directKey)
      ? labels[directKey]
      : (Object.prototype.hasOwnProperty.call(labels, snakeKey)
          ? labels[snakeKey]
          : null);

    if (typeof value === "string" && value.trim() !== "") {
      return applyReplacements(value, replacements);
    }

    return applyReplacements(String(fallback || ""), replacements);
  }

  function defaultTeamName(index) {
    return `${text("teamDefault", "Team")} ${index + 1}`;
  }

  function createSoundFx() {
    function makeClip(fileName, volume) {
      try {
        const clip = new Audio(`${soundBaseUrl}/${fileName}`);
        clip.preload = "none";
        clip.volume = volume;
        return clip;
      } catch (_) {
        return null;
      }
    }

    return {
      introPlayed: false,
      introAttempts: 0,
      maxIntroAttempts: 4,
      clips: {
        intro: makeClip("intro.mp3", 0.6),
        countdown: makeClip("countdown.mp3", 0.74),
        censor: makeClip("censor.mp3", 0.72),
        join: makeClip("join.mp3", 0.7),
        puntos: makeClip("puntos.mp3", 0.65),
        fallo: makeClip("fallo.mp3", 0.65),
        winner: makeClip("winner.mp3", 0.72),
      },
    };
  }

  function createInitialState() {
    const normalized = normalizeQuestions(questionsSeed);
    const board = buildBoard(normalized);
    return {
      teams: [
        { name: defaultTeamName(0), score: 0 },
        { name: defaultTeamName(1), score: 0 },
      ],
      activeTeamIndex: 0,
      settings: {
        deductWrong: false,
        // A new game times every question by default; the drawer still turns it off.
        timerEnabled: true,
        timerSeconds: 30,
      },
      questions: board.questions,
      board,
      openedQuestionId: null,
      answerRevealed: false,
      scoreArmedAt: 0,
    };
  }

  function normalizeQuestions(list) {
    return list.map((item, index) => {
      const rawId = Number(item && item.id);
      const id = Number.isFinite(rawId) && rawId > 0 ? rawId : index + 1;
      const points = normalizePoints(item && item.points, index);
      const type = item && item.type === "image" ? "image" : "text";
      const category = normalizeCategory(item && item.category);
      const content = String((item && item.content) || "").trim();
      const caption = String((item && item.caption) || "").trim();
      const answer = String((item && item.answer) || "").trim();
      return {
        id,
        order: index + 1,
        category,
        points,
        type,
        content,
        imageUrl: String((item && item.imageUrl) || "").trim(),
        imageUnavailable: Boolean(item && item.imageUnavailable),
        caption,
        answer,
        used: false,
      };
    });
  }

  function normalizePoints(rawPoints, fallbackIndex) {
    const number = Number(rawPoints);
    if (Number.isFinite(number)) {
      const level = clamp(
        Math.round(number / LIMITS.pointStep),
        1,
        LIMITS.maxRows,
      );
      return level * LIMITS.pointStep;
    }
    const fallbackLevel = clamp(
      (fallbackIndex % LIMITS.maxRows) + 1,
      1,
      LIMITS.maxRows,
    );
    return fallbackLevel * LIMITS.pointStep;
  }

  function normalizeCategory(rawCategory) {
    const value = String(rawCategory || "")
      .trim()
      .replace(/\s+/g, " ");
    return value || text("generalCategory", "General");
  }

  function buildBoard(questions) {
    const categories = [];
    const seen = new Set();
    questions.forEach((question) => {
      if (categories.length >= LIMITS.maxCategories) return;
      if (seen.has(question.category)) return;
      seen.add(question.category);
      categories.push(question.category);
    });

    const allowedCategories = new Set(categories);
    const slotMap = new Map();
    const boardQuestions = [];
    const overflow = [];

    questions.forEach((question) => {
      if (!allowedCategories.has(question.category)) {
        overflow.push(question.id);
        return;
      }
      const level = clamp(
        Math.round(question.points / LIMITS.pointStep),
        1,
        LIMITS.maxRows,
      );
      const points = level * LIMITS.pointStep;
      question.points = points;
      const key = slotKey(question.category, points);
      if (!slotMap.has(key)) {
        slotMap.set(key, question);
        boardQuestions.push(question);
      } else {
        overflow.push(question.id);
      }
    });

    return {
      questions: boardQuestions,
      categories,
      maxLevel: LIMITS.maxRows,
      slotMap,
      overflow,
    };
  }

  function slotKey(category, points) {
    return `${category}__${points}`;
  }

  function hydrateFromStorage() {
    if (!storageKey) return;
    try {
      const raw = localStorage.getItem(storageKey);
      if (!raw) return;
      const parsed = JSON.parse(raw);
      if (parsed && Array.isArray(parsed.teams) && parsed.teams.length) {
        state.teams = parsed.teams
          .slice(0, LIMITS.maxTeams)
          .map((team, idx) => ({
            name: String((team && team.name) || defaultTeamName(idx)).slice(0, 42),
            score: Number.isFinite(Number(team && team.score))
              ? Number(team.score)
              : 0,
          }));
      }
      if (parsed && Number.isInteger(parsed.activeTeamIndex)) {
        state.activeTeamIndex = clamp(
          parsed.activeTeamIndex,
          0,
          Math.max(0, state.teams.length - 1),
        );
      }
      if (parsed && parsed.settings) {
        const settings = parsed.settings;
        state.settings.deductWrong = Boolean(settings.deductWrong);
        // Only an explicit stored choice overrides the timer default.
        state.settings.timerEnabled =
          typeof settings.timerEnabled === "boolean"
            ? settings.timerEnabled
            : state.settings.timerEnabled;
        state.settings.timerSeconds = clamp(
          Number(settings.timerSeconds) || 30,
          5,
          300,
        );
      }
      if (parsed && Array.isArray(parsed.usedIds)) {
        const used = new Set(parsed.usedIds.map((v) => Number(v)));
        state.questions.forEach((question) => {
          question.used = used.has(question.id);
        });
      }
    } catch (_) {}
  }

  function persist() {
    if (!storageKey) return;
    try {
      const payload = {
        teams: state.teams.map((team) => ({
          name: team.name,
          score: team.score,
        })),
        activeTeamIndex: state.activeTeamIndex,
        settings: {
          deductWrong: state.settings.deductWrong,
          timerEnabled: state.settings.timerEnabled,
          timerSeconds: state.settings.timerSeconds,
        },
        usedIds: state.questions.filter((q) => q.used).map((q) => q.id),
      };
      localStorage.setItem(storageKey, JSON.stringify(stampedPayload(payload)));
      pruneNamespacedKeys("edugames:jeopardy:state:", 5, storageKey);
    } catch (_) {}
  }

  function init() {
    hydrateFromStorage();
    bindEvents();
    syncSettingsUI();
    renderAll();
    requestIntroSound();
    window.addEventListener("load", requestIntroSound, { once: true });
    document.addEventListener("visibilitychange", () => {
      if (document.hidden) return;
      requestIntroSound();
    });
    updateDockSpace();
    window.setTimeout(updateDockSpace, 120);
    if (document.fonts && document.fonts.ready) {
      document.fonts.ready
        .then(updateDockSpace)
        .then(showActiveTeam)
        .catch(() => {});
    }
    // no-op in production: overflow slots are silently ignored
  }

  function requestIntroSound() {
    if (soundFx.introPlayed) return;
    if (soundFx.introAttempts >= soundFx.maxIntroAttempts) {
      return;
    }

    soundFx.introAttempts += 1;
    const playback = playSoundEffect("intro");
    if (playback && typeof playback.then === "function") {
      playback
        .then(() => {
          soundFx.introPlayed = true;
          if (introRetryTimeout) {
            window.clearTimeout(introRetryTimeout);
            introRetryTimeout = null;
          }
        })
        .catch(() => {
          queueIntroRetry();
        });
      return;
    }

    soundFx.introPlayed = true;
  }

  function queueIntroRetry() {
    if (soundFx.introPlayed) return;
    if (soundFx.introAttempts >= soundFx.maxIntroAttempts) return;
    if (introRetryTimeout) return;
    introRetryTimeout = window.setTimeout(() => {
      introRetryTimeout = null;
      requestIntroSound();
    }, 1200);
  }

  function warmSoundFxClips() {
    Object.keys(soundFx.clips).forEach((kind) => {
      const clip = soundFx.clips[kind];
      if (!clip || clip.readyState >= 2 || clip.networkState === 2) return;
      clip.preload = "auto";
      if (
        clip.networkState !== HTMLMediaElement.NETWORK_EMPTY &&
        clip.networkState !== HTMLMediaElement.NETWORK_NO_SOURCE
      ) {
        return;
      }
      try {
        clip.load();
      } catch (_) {}
    });
  }

  function playSoundEffect(kind) {
    const clip = soundFx.clips[kind];
    if (!clip) return null;
    try {
      clip.pause();
      clip.currentTime = 0;
      const playback = clip.play();
      if (playback && typeof playback.catch === "function") {
        playback.catch(() => {});
      }
      return playback || null;
    } catch (_) {}
    return null;
  }

  function stopSoundEffect(kind, reset = true) {
    const clip = soundFx.clips[kind];
    if (!clip) return;
    try {
      clip.pause();
      if (reset) {
        clip.currentTime = 0;
      }
    } catch (_) {}
  }

  function bindEvents() {
    if (refs.addTeamBtn) refs.addTeamBtn.addEventListener("click", addTeam);
    if (refs.resetBtn)
      refs.resetBtn.addEventListener("click", resetGameWithConfirm);
    if (refs.settingsBtn)
      refs.settingsBtn.addEventListener("click", toggleSettingsModal);
    document.querySelectorAll("[data-close-settings]").forEach((element) => {
      element.addEventListener("click", closeSettingsModal);
    });
    if (refs.deductWrong) {
      refs.deductWrong.addEventListener("change", function () {
        state.settings.deductWrong = this.checked;
        persist();
      });
    }
    if (refs.enableTimer) {
      refs.enableTimer.addEventListener("change", function () {
        state.settings.timerEnabled = this.checked;
        syncSettingsUI();
        persist();
      });
    }
    if (refs.timerSeconds) {
      refs.timerSeconds.addEventListener("change", function () {
        const value = clamp(Number(this.value) || 30, 5, 300);
        this.value = String(value);
        state.settings.timerSeconds = value;
        persist();
      });
    }
    if (refs.homeBtn)
      refs.homeBtn.addEventListener("click", () => goHomeOrBack(homeUrl));
    if (refs.toGamesBtn)
      refs.toGamesBtn.addEventListener("click", () =>
        window.location.assign(homeUrl),
      );
    bindFullscreenSwitch(refs.fullscreenBtn);
    bindPressFeedback(refs.questionGrid, "button.zk-value-cell");
    bindPressFeedback(refs.questionModal, "#markCorrectBtn, #markWrongBtn");
    if (refs.revealAnswerBtn)
      refs.revealAnswerBtn.addEventListener("click", revealAnswer);
    if (refs.markCorrectBtn)
      refs.markCorrectBtn.addEventListener("click", (event) => {
        if (!keyPressTooSoon(event)) markResult(true);
      });
    if (refs.markWrongBtn)
      refs.markWrongBtn.addEventListener("click", (event) => {
        if (!keyPressTooSoon(event)) markResult(false);
      });
    document.querySelectorAll("[data-close-modal]").forEach((element) => {
      element.addEventListener("click", closeQuestionModal);
    });
    if (refs.playAgainBtn) {
      refs.playAgainBtn.addEventListener("click", () => {
        hideFinishModal();
        resetGame(false);
      });
    }
    if (refs.confirmCancelBtn)
      refs.confirmCancelBtn.addEventListener("click", () =>
        closeConfirm(false),
      );
    if (refs.confirmOkBtn)
      refs.confirmOkBtn.addEventListener("click", () => closeConfirm(true));
    document.addEventListener("keydown", (event) => {
      const activeModal = topOpenModal();
      if (event.key === "Tab" && activeModal) {
        trapModalFocus(event, activeModal);
        return;
      }

      if (event.key === "Enter" && event.repeat && event.target instanceof HTMLButtonElement) {
        event.preventDefault();
        return;
      }

      if (event.key !== "Escape") return;
      if (refs.confirmModal && !refs.confirmModal.hidden) {
        closeConfirm(false);
        return;
      }
      if (refs.settingsModal && !refs.settingsModal.hidden) {
        closeSettingsModal();
        return;
      }
      closeQuestionModal();
    });
    window.addEventListener("resize", updateDockSpace);
    window.addEventListener("orientationchange", updateDockSpace);
    window.addEventListener("load", updateDockSpace);
    if (refs.teamList && window.ResizeObserver)
      new ResizeObserver(showActiveTeam).observe(refs.teamList);
  }

  function toggleSettingsModal() {
    if (!refs.settingsModal) return;
    if (refs.settingsModal.hidden) {
      settingsCard.setOpen(false);
      beginModalFocus(refs.settingsModal, refs.settingsCloseBtn);
      refs.settingsModal.hidden = false;
      refs.settingsBtn?.setAttribute("aria-expanded", "true");
      document.body.style.overflow = "hidden";
    } else {
      closeSettingsModal();
    }
  }

  function closeSettingsModal() {
    if (!refs.settingsModal || refs.settingsModal.hidden) return;
    refs.settingsModal.hidden = true;
    refs.settingsBtn?.setAttribute("aria-expanded", "false");
    if (
      (!refs.questionModal || refs.questionModal.hidden) &&
      (!refs.confirmModal || refs.confirmModal.hidden) &&
      !resultWindow?.isOpen
    ) {
      document.body.style.overflow = "";
    }
    if (resultWindow?.isOpen) resultWindow.update(finalResult());
    restoreModalFocus(refs.settingsModal);
  }

  function syncSettingsUI() {
    if (refs.deductWrong) refs.deductWrong.checked = state.settings.deductWrong;
    if (refs.enableTimer)
      refs.enableTimer.checked = state.settings.timerEnabled;
    if (refs.timerSeconds) {
      refs.timerSeconds.value = String(state.settings.timerSeconds);
      refs.timerSeconds.disabled = !state.settings.timerEnabled;
    }
  }

  function renderAll() {
    renderTeams();
    renderSettingsTeams();
    renderBoard();
    renderStats();
    updateActiveTeamBadge();
    updateDockSpace();
    persist();
  }

  function updateDockSpace() {
    document.documentElement.style.setProperty("--zk-dock-space", "0px");
  }

  function scrollNearest(frame, target, covered = 0) {
    const outer = frame.getBoundingClientRect();
    const inner = target.getBoundingClientRect();
    const left = outer.left + frame.clientLeft;
    const top = outer.top + frame.clientTop;
    const nearest = (start, end, from, to) =>
      start < from || end - start > to - from
        ? start - from
        : Math.max(0, end - to);

    frame.scrollLeft += nearest(inner.left, inner.right, left, left + frame.clientWidth);
    frame.scrollTop += nearest(inner.top, inner.bottom, top, top + frame.clientHeight - covered);
  }

  function showActiveTeam() {
    const card = refs.teamList?.querySelector(".zk-team-card.active");
    if (card) scrollNearest(refs.teamList, card);
  }

  function questionCard() {
    return refs.questionModal?.querySelector('[role="dialog"]');
  }

  function showAnswer() {
    const card = questionCard();
    if (!card || !window.matchMedia?.(SIDEWAYS_PHONE_QUERY).matches) return;
    scrollNearest(card, refs.answerBlock, refs.markCorrectBtn.parentElement.offsetHeight);
  }

  function renderTeams() {
    if (!refs.teamList) return;
    refs.teamList.innerHTML = "";
    const teamCount = Math.max(1, state.teams.length);
    refs.teamList.style.setProperty("--zk-team-count", String(teamCount));
    refs.teamList.style.setProperty(
      "--zk-team-scale",
      String(getTeamScale(teamCount)),
    );

    state.teams.forEach((team, index) => {
      const isActive = index === state.activeTeamIndex;
      const card = document.createElement("div");
      card.className =
        "zk-team-item zk-team-card" + (isActive ? " active" : "");
      card.dataset.index = String(index);
      const nameSize = getTeamNameFontSize(team.name, teamCount);
      const scoreSize = getTeamScoreFontSize(team.score, teamCount);
      card.innerHTML = `
        <div class="zk-team-head">
          <div class="zk-team-name" style="--zk-team-name-size:${nameSize}px" title="${escapeHtml(team.name)}">${escapeHtml(team.name)}</div>
          ${isActive ? `<span class="zk-team-active-flag">${escapeHtml(text("activeFlag", "Turn"))}</span>` : ""}
        </div>
        <div class="zk-team-body">
          <div class="zk-team-score" style="--zk-team-score-size:${scoreSize}px">${formatScore(team.score)}</div>
          <div class="zk-team-tools">
            <button class="zk-team-op plus" type="button" data-action="plus" data-index="${index}" title="+${LIMITS.pointStep}" aria-label="+${LIMITS.pointStep}">+</button>
            <button class="zk-team-op minus" type="button" data-action="minus" data-index="${index}" title="-${LIMITS.pointStep}" aria-label="-${LIMITS.pointStep}">-</button>
          </div>
        </div>
      `;
      refs.teamList.appendChild(card);
    });

    refs.teamList.querySelectorAll(".zk-team-card").forEach((card) => {
      card.addEventListener("click", () => {
        const idx = Number(card.dataset.index);
        if (!Number.isInteger(idx) || idx < 0 || idx >= state.teams.length)
          return;
        state.activeTeamIndex = idx;
        renderAll();
      });
    });

    refs.teamList.querySelectorAll(".zk-team-op").forEach((button) => {
      button.addEventListener("click", () => {
        if (typeof button.closest === "function") {
          const card = button.closest(".zk-team-card");
          if (card) {
            const cardIdx = Number(card.dataset.index);
            if (
              Number.isInteger(cardIdx) &&
              cardIdx >= 0 &&
              cardIdx < state.teams.length
            ) {
              state.activeTeamIndex = cardIdx;
            }
          }
        }
        const idx = Number(button.dataset.index);
        const action = String(button.dataset.action || "");
        if (!Number.isInteger(idx) || idx < 0 || idx >= state.teams.length)
          return;

        if (action === "minus") {
          state.teams[idx].score -= LIMITS.pointStep;
        } else if (action === "plus") {
          state.teams[idx].score += LIMITS.pointStep;
        }

        renderAll();
      });
    });

    showActiveTeam();

    if (refs.addTeamBtn) {
      const full = state.teams.length >= LIMITS.maxTeams;
      refs.addTeamBtn.disabled = full;
      refs.addTeamBtn.title = full
        ? text("addTeamLimit", `Maximum ${LIMITS.maxTeams} teams are allowed.`, { count: LIMITS.maxTeams })
        : text("addTeam", "Add team");
    }
  }

  function getTeamScale(teamCount) {
    if (teamCount >= 10) return 0.68;
    if (teamCount >= 9) return 0.74;
    if (teamCount >= 8) return 0.8;
    if (teamCount >= 7) return 0.86;
    if (teamCount >= 6) return 0.92;
    return 1;
  }

  function getTeamNameFontSize(name, teamCount) {
    const cleaned = String(name || "").trim();
    const length = cleaned.length;
    const base =
      teamCount >= 10 ? 17 : teamCount >= 8 ? 20 : teamCount >= 6 ? 24 : 30;
    const adjusted = base - Math.max(0, length - 8) * 0.6;
    return clamp(Math.round(adjusted), 11, base);
  }

  function getTeamScoreFontSize(score, teamCount) {
    const scoreLength = formatScore(score).length;
    const base =
      teamCount >= 10 ? 26 : teamCount >= 8 ? 30 : teamCount >= 6 ? 33 : 38;
    const adjusted = base - Math.max(0, scoreLength - 3) * 2.3;
    return clamp(Math.round(adjusted), 16, base);
  }

  function highlightActiveSettingsTeam(activeIndex) {
    if (!refs.settingsTeamList) return;
    refs.settingsTeamList
      .querySelectorAll(".zk-settings-team-row")
      .forEach((row, rowIndex) => {
        row.classList.toggle("active", rowIndex === activeIndex);
      });
  }

  function renderSettingsTeams() {
    if (!refs.settingsTeamList) return;
    refs.settingsTeamList.innerHTML = "";

    const setActiveTeamFromSettings = (idx) => {
      if (!Number.isInteger(idx) || idx < 0 || idx >= state.teams.length)
        return;
      if (state.activeTeamIndex === idx) return;
      state.activeTeamIndex = idx;
      renderTeams();
      highlightActiveSettingsTeam(idx);
      updateActiveTeamBadge();
      persist();
    };

    state.teams.forEach((team, index) => {
      const row = document.createElement("div");
      row.className =
        "zk-settings-team-row" +
        (index === state.activeTeamIndex ? " active" : "");
      row.dataset.index = String(index);
      row.innerHTML = `
        <input
          class="zk-settings-team-name ym-disable-keys"
          type="text"
          value="${escapeHtml(team.name)}"
          data-index="${index}"
          maxlength="42"
        />
        <div class="zk-settings-team-side">
          <div class="zk-settings-team-score-wrap">
            <strong class="zk-settings-team-score">${formatScore(team.score)}</strong>
          </div>
          <div class="zk-settings-team-actions">
            <button
              type="button"
              class="zk-settings-team-btn zk-settings-team-btn-icon danger"
              data-action="remove"
              data-index="${index}"
              title="${escapeHtml(text("removeTeamTitle", "Remove team"))}"
              aria-label="${escapeHtml(text("removeTeamTitle", "Remove team"))}"
              ${state.teams.length <= 1 ? "disabled" : ""}
            >
              <svg viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true"><path d="M5 7.25h14M9.75 4.75h4.5M7.5 7.25l.7 11a2 2 0 0 0 2 1.9h3.6a2 2 0 0 0 2-1.9l.7-11" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
          </div>
        </div>
      `;
      refs.settingsTeamList.appendChild(row);
    });

    refs.settingsTeamList
      .querySelectorAll(".zk-settings-team-row")
      .forEach((row) => {
        row.addEventListener("click", (event) => {
          const target = event.target;
          if (
            target &&
            typeof target.closest === "function" &&
            target.closest(".zk-settings-team-btn")
          )
            return;
          const idx = Number(row.dataset.index);
          setActiveTeamFromSettings(idx);
        });
      });

    refs.settingsTeamList
      .querySelectorAll(".zk-settings-team-name")
      .forEach((input) => {
        input.addEventListener("input", (event) => {
          const idx = Number(event.currentTarget.dataset.index);
          if (!Number.isInteger(idx) || idx < 0 || idx >= state.teams.length)
            return;
          state.activeTeamIndex = idx;
          state.teams[idx].name = String(
            event.currentTarget.value || defaultTeamName(idx),
          ).slice(0, 42);
          renderTeams();
          highlightActiveSettingsTeam(idx);
          updateActiveTeamBadge();
          persist();
        });
        input.addEventListener("focus", (event) => {
          const idx = Number(event.currentTarget.dataset.index);
          setActiveTeamFromSettings(idx);
        });
      });

    refs.settingsTeamList
      .querySelectorAll(".zk-settings-team-btn")
      .forEach((button) => {
        button.addEventListener("click", async () => {
          const idx = Number(button.dataset.index);
          const action = String(button.dataset.action || "");
          if (!Number.isInteger(idx) || idx < 0 || idx >= state.teams.length)
            return;

          if (action === "remove") {
            if (state.teams.length <= 1) return;
            const teamName = state.teams[idx].name || defaultTeamName(idx);
            const ok = await askConfirm(
              text("removeTeamTitle", "Remove team"),
              text("removeTeamMessage", `Delete "${teamName}" from this game?`, { name: teamName }),
            );
            if (!ok) return;

            state.teams.splice(idx, 1);
            if (state.activeTeamIndex > idx) {
              state.activeTeamIndex -= 1;
            } else if (state.activeTeamIndex >= state.teams.length) {
              state.activeTeamIndex = Math.max(0, state.teams.length - 1);
            }
            renderAll();
          }
        });
      });
  }

  function renderBoard() {
    if (!refs.questionGrid) return;
    refs.questionGrid.innerHTML = "";

    const categories = state.board.categories;
    const maxLevel = state.board.maxLevel;

    if (!categories.length) {
      const empty = document.createElement("div");
      empty.className = "zk-board-empty";
      empty.textContent = text("noQuestions", "No questions found.");
      refs.questionGrid.appendChild(empty);
      return;
    }

    refs.questionGrid.style.setProperty("--zk-cols", String(categories.length));
    refs.questionGrid.style.setProperty("--zk-rows", String(maxLevel));

    categories.forEach((category) => {
      const header = document.createElement("div");
      header.className = "zk-category-cell";
      header.title = category;
      const name = document.createElement("span");
      name.className = "zk-category-name";
      name.textContent = category;
      header.appendChild(name);
      refs.questionGrid.appendChild(header);
    });

    for (let level = 1; level <= maxLevel; level += 1) {
      const points = level * LIMITS.pointStep;
      categories.forEach((category) => {
        const key = slotKey(category, points);
        const question = state.board.slotMap.get(key) || null;
        if (!question) {
          const empty = document.createElement("div");
          empty.className = "zk-value-cell empty";
          empty.textContent = "";
          refs.questionGrid.appendChild(empty);
          return;
        }

        const cell = document.createElement("button");
        cell.type = "button";
        cell.className = "zk-value-cell" + (question.used ? " used" : "");
        cell.dataset.level = String(level);

        if (question.used) {
          cell.textContent = "";
          cell.disabled = true;
          cell.setAttribute("aria-hidden", "true");
          cell.tabIndex = -1;
        } else {
          cell.textContent = String(points);
          cell.addEventListener("click", () => openQuestion(question.id));
        }

        refs.questionGrid.appendChild(cell);
      });
    }
  }

  function renderStats() {
    const totalQuestions = state.questions.length;
    const answered = state.questions.filter((q) => q.used).length;
    const remaining = Math.max(0, totalQuestions - answered);
    const totalPoints = state.questions.reduce(
      (sum, question) => sum + question.points,
      0,
    );

    if (refs.statsQuestions)
      refs.statsQuestions.textContent = String(totalQuestions);
    if (refs.statsAnswered) refs.statsAnswered.textContent = String(answered);
    if (refs.statsRemaining)
      refs.statsRemaining.textContent = String(remaining);
    if (refs.statsPoints) refs.statsPoints.textContent = String(totalPoints);
    if (refs.chipAnswered) refs.chipAnswered.textContent = String(answered);
  }

  function updateActiveTeamBadge() {
    const team = state.teams[state.activeTeamIndex];
    if (refs.activeTeamName)
      refs.activeTeamName.textContent = team ? team.name : "-";
  }

  function addTeam() {
    if (state.teams.length >= LIMITS.maxTeams) return;
    state.teams.push({ name: defaultTeamName(state.teams.length), score: 0 });
    state.activeTeamIndex = state.teams.length - 1;
    renderAll();
  }

  async function resetGameWithConfirm() {
    const ok = await askConfirm(
      text("reset", "Restart game"),
      text("resetMessage", "Restart the game? Scores and opened questions will be reset."),
    );
    if (!ok) return;
    resetGame(true);
  }

  function resetGame(closeFinish) {
    homeCardRound.stop();
    homeCardRoundBegun = false;
    stopTimer();
    state.questions.forEach((question) => {
      question.used = false;
    });
    state.teams.forEach((team) => {
      team.score = 0;
    });
    state.activeTeamIndex = 0;
    state.openedQuestionId = null;
    state.answerRevealed = false;
    closeQuestionModal();
    if (closeFinish) hideFinishModal();
    renderAll();
  }

  function findQuestionById(id) {
    return state.questions.find((item) => item.id === id) || null;
  }

  function openQuestion(questionId) {
    const question = findQuestionById(questionId);
    if (!question || question.used || !refs.questionModal) return;
    warmSoundFxClips();
    state.openedQuestionId = question.id;
    state.answerRevealed = false;
    fillModal(question);

    if (!homeCardRoundBegun) {
      homeCardRoundBegun = true;
      homeCardRound.start();
    }

    beginModalFocus(refs.questionModal, refs.revealAnswerBtn);
    refs.questionModal.hidden = false;
    questionCard()?.scrollTo?.(0, 0);
    document.body.style.overflow = "hidden";
    playSoundEffect("join");

    if (state.settings.timerEnabled) startTimer(state.settings.timerSeconds);
    else {
      stopTimer();
      toggleTimer(false);
    }
  }

  function closeQuestionModal() {
    if (!refs.questionModal || refs.questionModal.hidden) return;
    stopTimer();
    setTimerExpired(false);
    refs.questionModal.hidden = true;
    if (
      (!refs.settingsModal || refs.settingsModal.hidden) &&
      (!refs.confirmModal || refs.confirmModal.hidden)
    ) {
      document.body.style.overflow = "";
    }
    state.openedQuestionId = null;
    restoreModalFocus(refs.questionModal);
    state.answerRevealed = false;
  }

  function fillModal(question) {
    setTimerExpired(false);
    if (refs.modalQuestionIndex)
      refs.modalQuestionIndex.textContent = question.category;
    if (refs.modalQuestionPoints)
      refs.modalQuestionPoints.textContent = `${question.points} ${text("pointsSuffix", "points")}`;
    if (refs.modalQuestionTitle) refs.modalQuestionTitle.textContent = text("questionTitle", "Question");

    if (refs.modalQuestionContent) {
      refs.modalQuestionContent.innerHTML = "";
      if (question.type === "image" && (question.imageUrl || question.content)) {
        refs.modalQuestionContent.style.removeProperty("--zk-question-size");
        const image = document.createElement("img");
        image.src = question.imageUrl || question.content;
        image.alt = text("questionImageAlt", "Question image");
        refs.modalQuestionContent.appendChild(image);
      } else if (question.imageUnavailable) {
        refs.modalQuestionContent.style.removeProperty("--zk-question-size");
        const note = document.createElement("p");
        note.className = "zk-question-image-unavailable";
        note.setAttribute("role", "status");
        note.textContent = text("imageUnavailable", "The image is unavailable.");
        refs.modalQuestionContent.appendChild(note);
      } else {
        refs.modalQuestionContent.style.setProperty(
          "--zk-question-size",
          `${getQuestionFontSize(question.content)}px`,
        );
        renderTextWithMath(
          refs.modalQuestionContent,
          question.content || text("questionMissing", "Question is missing."),
          { displayAuto: true },
        );
      }
    }
    if (refs.modalCaption) {
      const caption = String(question.caption || "").trim();
      refs.modalCaption.hidden = caption === "";
      if (caption === "") {
        refs.modalCaption.textContent = "";
      } else {
        renderTextWithMath(refs.modalCaption, caption, { display: false });
      }
      refs.modalCaption.style.setProperty(
        "--zk-caption-size",
        `${getCaptionFontSize(caption)}px`,
      );
    }
    if (refs.answerBlock) refs.answerBlock.hidden = true;
    if (refs.modalAnswerText) {
      refs.modalAnswerText.style.setProperty(
        "--zk-answer-size",
        `${getAnswerFontSize(question.answer)}px`,
      );
      renderTextWithMath(
        refs.modalAnswerText,
        question.answer || text("answerMissing", "Answer is missing."),
        { displayAuto: true },
      );
    }
    if (refs.revealAnswerBtn) {
      refs.revealAnswerBtn.disabled = false;
      refs.revealAnswerBtn.hidden = false;
    }
    if (refs.markCorrectBtn) {
      refs.markCorrectBtn.disabled = true;
      refs.markCorrectBtn.hidden = true;
    }
    if (refs.markWrongBtn) {
      refs.markWrongBtn.disabled = true;
      refs.markWrongBtn.hidden = true;
    }
  }

  function revealAnswer() {
    const question = findQuestionById(state.openedQuestionId);
    if (!question) return;
    stopTimer();
    toggleTimer(false);
    state.answerRevealed = true;
    state.scoreArmedAt = performance.now() + SCORE_ARM_MS;
    if (refs.answerBlock) refs.answerBlock.hidden = false;
    if (refs.revealAnswerBtn) {
      refs.revealAnswerBtn.disabled = true;
      refs.revealAnswerBtn.hidden = true;
    }
    if (refs.markCorrectBtn) {
      refs.markCorrectBtn.hidden = false;
      refs.markCorrectBtn.disabled = false;
    }
    if (refs.markWrongBtn) {
      refs.markWrongBtn.hidden = false;
      refs.markWrongBtn.disabled = false;
    }
    showAnswer();
    refs.markCorrectBtn?.focus({ preventScroll: true });
  }

  function boardCells() {
    return Array.from(refs.questionGrid?.querySelectorAll(".zk-value-cell") || []);
  }

  function focusNextOpenCell(position) {
    const cells = boardCells();
    [...cells.slice(position + 1), ...cells.slice(0, position + 1)]
      .find((cell) => cell.matches("button:not([disabled])"))
      ?.focus();
  }

  function keyPressTooSoon(event) {
    return event?.detail === 0 && performance.now() < state.scoreArmedAt;
  }

  function markResult(correct) {
    const question = findQuestionById(state.openedQuestionId);
    if (!question || question.used || !state.answerRevealed) return;

    const team = state.teams[state.activeTeamIndex];
    if (team) {
      if (correct) team.score += question.points;
      else if (state.settings.deductWrong) team.score -= question.points;
    }
    playSoundEffect(correct ? "puntos" : "fallo");

    question.used = true;
    const position = boardCells().indexOf(modalReturnFocus.get(refs.questionModal));
    closeQuestionModal();
    if (state.teams.length > 1) {
      state.activeTeamIndex = (state.activeTeamIndex + 1) % state.teams.length;
    }
    renderAll();
    focusNextOpenCell(position);

    if (
      state.questions.length > 0 &&
      state.questions.every((item) => item.used)
    ) {
      showFinishModal();
    }
  }

  function startTimer(seconds) {
    stopTimer();
    timerLeft = clamp(Number(seconds) || 30, 5, 300);
    timerDeadline = Date.now() + timerLeft * 1000;
    countdownLastSecond = null;
    setTimerExpired(false);
    toggleTimer(true);
    updateTimerText();
    playCountdownTickIfNeeded();
    timerInterval = window.setInterval(() => {
      timerLeft = Math.max(0, Math.ceil((timerDeadline - Date.now()) / 1000));
      updateTimerText();
      if (timerLeft <= 0) {
        stopTimer();
        setTimerExpired(true);
        playSoundEffect("censor");
        return;
      }
      playCountdownTickIfNeeded();
    }, 250);
  }

  function stopTimer() {
    if (timerInterval) {
      window.clearInterval(timerInterval);
      timerInterval = null;
    }
    stopSoundEffect("countdown");
    countdownLastSecond = null;
  }

  function toggleTimer(visible) {
    if (!refs.modalTimer) return;
    refs.modalTimer.hidden = !visible;
  }

  function updateTimerText() {
    if (refs.modalTimerValue) {
      refs.modalTimerValue.textContent = String(Math.max(0, timerLeft));
      return;
    }
    if (!refs.modalTimer) return;
    const value = refs.modalTimer.querySelector("span");
    if (value) value.textContent = String(Math.max(0, timerLeft));
  }

  function setTimerExpired(expired) {
    if (!refs.modalTimer) return;
    refs.modalTimer.classList.toggle("is-expired", Boolean(expired));
  }

  function playCountdownTickIfNeeded() {
    const second = Math.max(0, Math.floor(Number(timerLeft) || 0));
    if (second <= 0 || second > 10) return;
    if (countdownLastSecond === second) return;
    countdownLastSecond = second;
    playSoundEffect("countdown");
  }

  function finalResult() {
    const ranked = [...state.teams].sort((a, b) => b.score - a.score);
    const leaders = ranked.filter((team) => team.score === ranked[0].score);
    const won = ranked.length > 1 && leaders.length === 1;

    if (refs.finishRanking) {
      refs.finishRanking.innerHTML = "";
      ranked.forEach((team) => {
        const place = ranked.findIndex((other) => other.score === team.score) + 1;
        const row = document.createElement("li");
        row.className = "zk-place" + (won && place === 1 ? " zk-place--winner" : "");
        row.innerHTML = `
          <span class="zk-place__number">${place}</span>
          <span class="zk-place__name">${escapeHtml(team.name)}</span>
          <span class="zk-place__score">${formatScore(team.score)}</span>
        `;
        refs.finishRanking.appendChild(row);
      });
    }

    return {
      tone: won ? "won" : "finished",
      title: won || ranked.length === 1 ? ranked[0].name : text("draw", "Draw"),
      score: formatScore(ranked[0].score),
    };
  }

  function showFinishModal() {
    if (!resultWindow) return;
    homeCardRound.finish();
    settingsCard.setOpen(false);
    resultWindow.open(finalResult());
    playSoundEffect("winner");
  }

  function hideFinishModal() {
    if (!resultWindow?.isOpen) return;
    resultWindow.close();
    if (topOpenModal()) document.body.style.overflow = "hidden";
  }

  function askConfirm(title, message) {
    if (!refs.confirmModal || !refs.confirmTitle || !refs.confirmMessage) {
      return Promise.resolve(window.confirm(message || title));
    }
    refs.confirmTitle.textContent = String(title || text("confirmTitle", "Confirm action"));
    refs.confirmMessage.textContent = String(message || "");
    beginModalFocus(refs.confirmModal, refs.confirmCancelBtn);
    refs.confirmModal.hidden = false;
    document.body.style.overflow = "hidden";
    return new Promise((resolve) => {
      confirmResolver = resolve;
    });
  }

  function closeConfirm(result) {
    if (!refs.confirmModal || refs.confirmModal.hidden) return;
    refs.confirmModal.hidden = true;
    if (
      (!refs.questionModal || refs.questionModal.hidden) &&
      (!refs.settingsModal || refs.settingsModal.hidden)
    ) {
      document.body.style.overflow = "";
    }
    restoreModalFocus(refs.confirmModal);
    if (confirmResolver) {
      const resolver = confirmResolver;
      confirmResolver = null;
      resolver(Boolean(result));
    }
  }

  function renderTextWithMath(container, value, options = {}) {
    if (!container) return;
    if (
      window.QuizMathJax &&
      typeof window.QuizMathJax.renderRichText === "function"
    ) {
      window.QuizMathJax.renderRichText(container, value, {
        ...options,
        inlineClass: "zk-formula-inline",
        blockClass: "zk-formula-block",
        flowClass: "zk-rich-text",
      });
    }
  }

  function formatScore(value) {
    const number = Number(value) || 0;
    return number.toLocaleString("uz-UZ");
  }

  function getCaptionFontSize(text) {
    const length = String(text || "").trim().length;
    if (length <= 0) return 26;
    if (length > 180) return 18;
    if (length > 130) return 20;
    if (length > 90) return 22;
    if (length > 55) return 24;
    if (length > 28) return 26;
    return 30;
  }

  function getQuestionFontSize(text) {
    const length = String(text || "").trim().replace(/\s+/g, " ").length;
    if (length > 360) return 22;
    if (length > 260) return 24;
    if (length > 190) return 27;
    if (length > 130) return 31;
    if (length > 80) return 36;
    return 42;
  }

  function getAnswerFontSize(text) {
    const length = String(text || "").trim().replace(/\s+/g, " ").length;
    if (length > 260) return 16;
    if (length > 180) return 18;
    if (length > 110) return 20;
    return 24;
  }

  function clamp(value, min, max) {
    return Math.min(max, Math.max(min, value));
  }

  function escapeHtml(text) {
    return String(text)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  init();
})();
