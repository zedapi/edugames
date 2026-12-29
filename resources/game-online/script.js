import { bindPressFeedback } from "../js/lib/press-feedback.js";
import { createResultWindow } from "../js/lib/result-window.js";
import { bindFullscreenSwitch, createSettingsCard } from "../js/lib/settings-card.js";
import { createBroadcast } from "./broadcast.js";
import { takeBroadcastOrder } from "./broadcast-order.js";
import { fitBroadcastQuestion } from "./broadcast-fit.js";

(function () {
  "use strict";

  var broadcastOrder = takeBroadcastOrder();
  var cfg = window.__GAME_ONLINE__ || {};
  if (!cfg) return;
  if (!cfg.spectatorMode) broadcastOrder = null;
  var broadcast = null;
  var BAD_WORDS_ENDPOINT = String(
    cfg.badWordsUrl || "/api/free-games/bad-words",
  ).trim();
  var VIEW_SETTINGS_KEY = "edugames:game-online:view-settings";
  var ROOM_SESSION_KEY = "edugames:game-online:room-session";
  var MATH_OPERATIONS = ["+", "-", "*", "/", "compare"];
  var MATH_DIFFICULTIES = ["1", "2", "3"];
  var badWordsList = null;
  var badWordsLoading = null;
  var RESULT_GUARD_MS = 600;
  var CARD_GAP = 8;
  var CARD_EDGE = 12;
  var settingsCard = null;
  var settingsOpenedByPage = false;
  var winnerWindow = null;
  var rematchPending = false;
  var translations =
    cfg.translations && typeof cfg.translations === "object"
      ? cfg.translations
      : {};
  var resolveDisplayedWinner =
    typeof window.resolveGameOnlineWinner === "function"
      ? window.resolveGameOnlineWinner
      : function (serverWinner, hostScore, guestScore, finishReason) {
          var winner = String(serverWinner || "");
          if (winner === "host" || winner === "guest" || winner === "draw") {
            return winner;
          }
          if (finishReason === "unfinished") return "";
          var host = Number(hostScore || 0);
          var guest = Number(guestScore || 0);
          if (host === guest) return "draw";
          return host > guest ? "host" : "guest";
        };

  var TOKEN_ROTATION_LEAD_MS = 60000;
  var TOKEN_ROTATION_MAX_RETRIES = 5;

  var state = {
    socket: null,
    token: String(cfg.authToken || ""),
    spectatorMode: !!cfg.spectatorMode,
    pendingWatchToken: String(cfg.watchToken || "").trim(),
    pendingWatchMeta: null,
    joiningWatch: false,
    pendingShareCode: "",
    resolvingShareCode: false,
    selectedTime: 60,
    createMode: "math",
    selectedMathOperations: ["+"],
    selectedMathDifficulty: "1",
    opponentType: "human",
    botDifficulty: "medium",
    botAccuracyPercent: 75,
    botReactionPercent: 50,
    botAdvancedOpen: false,
    authenticated: !!cfg.isAuthenticated,
    youSide: "",
    lastKnownSide: "",
    roomCode: "",
    roomState: null,
    lastRoomStatus: "",
    fullscreenGestureHandler: null,
    currentQuestion: null,
    spectatorPinnedSide: "",
    spectatorAutoSide: "",
    spectatorQuestionsBySide: {
      host: null,
      guest: null,
    },
    spectatorFeedbackHoldUntil: 0,
    awaitingAnswer: false,
    pendingQuestion: null,
    answerRevealUntil: 0,
    answerRevealTimer: null,
    questionExhausted: false,
    questionSyncTimer: null,
    syncInFlight: false,
    lastSyncAt: 0,
    roomStateSeq: 0,
    creatingRoom: false,
    joiningRoom: false,
    resumePending: false,
    closingFinishedRoom: false,
    redirectingToMain: false,
    originFallbackTried: false,
    sessionExpiredNotified: false,
    tokenRotationTimer: null,
    tokenRotationFailures: 0,
    refusedReconnectTimer: null,
    refusedReconnectCount: 0,
    pendingInviteToken: String(cfg.inviteToken || "").trim(),
    pendingInviteMeta: null,
    inviteData: null,
    inviteTickTimer: null,
    inviteRefreshTimer: null,
    viewControlsPosition: null,
    viewControlsDrag: null,
    viewControlsCollapsed: true,
    roomWaitCountdownTimer: null,
    qrScannerStream: null,
    qrScannerTimer: null,
    qrScannerRunning: false,
    qrScannerBusy: false,
    qrScannerMode: "",
    qrScannerDetector: null,
    qrScannerGeneration: 0,
    qrFrameCanvas: null,
    qrFrameCtx: null,
    zoomPercent: 90,
    zoomPreferredPercent: 90,
    zoomMinPercent: 60,
    zoomMaxPercent: 130,
    zoomAbsoluteMaxPercent: 130,
    zoomStepPercent: 5,
    zoomChosen: false,
    fittedWindow: "",
    fittedSideways: false,
    matchQuestionShown: false,
    fittedPhase: "",
    volumePercent: 50,
    volumeMinPercent: 0,
    volumeMaxPercent: 100,
    volumeStepPercent: 10,
    isMuted: false,
    selectedMusicTrackId: "",
    winnerSide: "",
    lastFinishedSignature: "",
    lastGuestJoinCueKey: "",
    voiceEnabled: false,
    peerVoiceEnabled: false,
    voiceBusy: false,
    voiceSupported:
      !!window.RTCPeerConnection &&
      !!window.MediaStream &&
      !!navigator.mediaDevices &&
      typeof navigator.mediaDevices.getUserMedia === "function" &&
      !!window.isSecureContext,
    voicePc: null,
    voiceLocalStream: null,
    voiceRemoteStream: null,
    voiceMakingOffer: false,
    voiceHasRemoteDescription: false,
    bootBlocked: !!String(cfg.bootError || "").trim(),
    layoutSyncFrame: 0,
    createVisibility: "private",
    hostSubjects: [],
    hostSubjectsLoaded: false,
    hostSubjectsGated: null,
    lobbyEntries: new Map(),
    lobbyNodes: new Map(),
    lobbyLanguages: new Set(),
    lobbyFilters: { mode: "", timeLimitSec: null, language: "" },
    lobbySubscribed: false,
    lobbySubscribing: false,
    lobbyPaging: false,
    lobbyLoaded: false,
    lobbyError: false,
    lobbyErrorText: "",
    lobbyCursor: "",
    lobbyTotal: 0,
    lobbyVisibleCount: 0,
    lobbyRenderedAuth: null,
    lobbyTickTimer: null,
  };

  var PUBLIC_ROOMS_ENABLED = !!cfg.publicRoomsEnabled;
  var LOBBY_EXPIRING_MS = 60000;
  var LOBBY_TICK_MS = 5000;
  // One value for every lobby ack: an unregistered handler on the Node side
  // never replies, so without it the section would hold its loading block.
  var LOBBY_ACK_TIMEOUT_MS = 8000;
  var publicRoomsCopy =
    cfg.publicRooms && typeof cfg.publicRooms === "object" ? cfg.publicRooms : {};

  var els = {
    connectionPill: document.getElementById("connectionPill"),
    lobbyShell: document.getElementById("lobbyShell"),
    roomShell: document.getElementById("roomShell"),
    roomStage: document.getElementById("roomStage"),
    roomTopbar: document.getElementById("roomTopbar"),
    roomCodeBox: document.getElementById("roomCodeBox"),
    scoreboard: document.getElementById("scoreboard"),
    openCreateModal: document.getElementById("openCreateModal"),
    openJoinModal: document.getElementById("openJoinModal"),
    createModal: document.getElementById("createModal"),
    joinModal: document.getElementById("joinModal"),
    closeCreateModal: document.getElementById("closeCreateModal"),
    closeJoinModal: document.getElementById("closeJoinModal"),
    cancelCreateModal: document.getElementById("cancelCreateModal"),
    cancelJoinModal: document.getElementById("cancelJoinModal"),
    alertBox: document.getElementById("alertBox"),
    joinAlertBox: document.getElementById("joinAlertBox"),
    hostAuthNote: document.getElementById("hostAuthNote"),
    loginLink: document.getElementById("loginLink"),
    hostTeamInput: document.getElementById("hostTeamInput"),
    guestTeamInput: document.getElementById("guestTeamInput"),
    joinCodeInput: document.getElementById("joinCodeInput"),
    openQrScannerBtn: document.getElementById("openQrScannerBtn"),
    closeQrScannerBtn: document.getElementById("closeQrScannerBtn"),
    qrScanPanel: document.getElementById("qrScanPanel"),
    qrScannerVideo: document.getElementById("qrScannerVideo"),
    qrScannerStatus: document.getElementById("qrScannerStatus"),
    modeButtons: document.getElementById("modeButtons"),
    opponentButtons: document.getElementById("opponentButtons"),
    botSettingsField: document.getElementById("botSettingsField"),
    botDifficultyButtons: document.getElementById("botDifficultyButtons"),
    botAdvancedToggle: document.getElementById("botAdvancedToggle"),
    botAdvancedPanel: document.getElementById("botAdvancedPanel"),
    botAccuracyRange: document.getElementById("botAccuracyRange"),
    botAccuracyValue: document.getElementById("botAccuracyValue"),
    botReactionRange: document.getElementById("botReactionRange"),
    botReactionValue: document.getElementById("botReactionValue"),
    subjectField: document.getElementById("subjectField"),
    mathOperationsField: document.getElementById("mathOperationsField"),
    mathDifficultyField: document.getElementById("mathDifficultyField"),
    mathOperationButtons: document.getElementById("mathOperationButtons"),
    mathDifficultyButtons: document.getElementById("mathDifficultyButtons"),
    subjectSelect: document.getElementById("subjectSelect"),
    timeButtons: document.getElementById("timeButtons"),
    createRoomBtn: document.getElementById("createRoomBtn"),
    joinRoomBtn: document.getElementById("joinRoomBtn"),
    roomActions: document.getElementById("roomActions"),
    startBtn: document.getElementById("startBtn"),
    resumeBtn: document.getElementById("resumeBtn"),
    leaveBtn: document.getElementById("leaveBtn"),
    reportBtn: document.getElementById("reportBtn"),
    winnerReportBtn: document.getElementById("winnerReportBtn"),
    reportModal: document.getElementById("reportModal"),
    closeReportModal: document.getElementById("closeReportModal"),
    cancelReportBtn: document.getElementById("cancelReportBtn"),
    confirmReportBtn: document.getElementById("confirmReportBtn"),
    reportReasonList: document.getElementById("reportReasonList"),
    copyCodeBtn: document.getElementById("copyCodeBtn"),
    qrCodeBtn: document.getElementById("qrCodeBtn"),
    shareInviteBtn: document.getElementById("shareInviteBtn"),
    spectatorLinkBtn: document.getElementById("spectatorLinkBtn"),
    spectatorCountValue: document.getElementById("spectatorCountValue"),
    spectatorBadge: document.getElementById("spectatorBadge"),
    arenaStatusText: document.getElementById("arenaStatusText"),
    arenaBoard: document.getElementById("arenaBoard"),
    arenaIdleLayer: document.getElementById("arenaIdleLayer"),
    arenaIdleLabel: document.getElementById("arenaIdleLabel"),
    arenaMainVideo: document.getElementById("arenaMainVideo"),
    winVideoWrap: document.getElementById("win-video"),
    blueWinVideo: document.getElementById("blueWinVideo"),
    redWinVideo: document.getElementById("redWinVideo"),
    hostTeamName: document.getElementById("hostTeamName"),
    guestTeamName: document.getElementById("guestTeamName"),
    guestRoleLabel: document.getElementById("guestRoleLabel"),
    guestAvatar: document.getElementById("guestAvatar"),
    hostScore: document.getElementById("hostScore"),
    guestScore: document.getElementById("guestScore"),
    hostConn: document.getElementById("hostConn"),
    guestConn: document.getElementById("guestConn"),
    hostCard: document.getElementById("hostCard"),
    guestCard: document.getElementById("guestCard"),
    hostAnswerPill: document.getElementById("hostAnswerPill"),
    guestAnswerPill: document.getElementById("guestAnswerPill"),
    spectatorFollowControls: document.getElementById("spectatorFollowControls"),
    followAutoBtn: document.getElementById("followAutoBtn"),
    followHostBtn: document.getElementById("followHostBtn"),
    followGuestBtn: document.getElementById("followGuestBtn"),
    spectatorFeedbackRow: document.getElementById("spectatorFeedbackRow"),
    spectatorFeedbackTag: document.getElementById("spectatorFeedbackTag"),
    roomCodeValue: document.getElementById("roomCodeValue"),
    timeValue: document.getElementById("timeValue"),
    stateValue: document.getElementById("stateValue"),
    subjectName: document.getElementById("subjectName"),
    resultText: document.getElementById("resultText"),
    questionText: document.getElementById("questionText"),
    questionImage: document.getElementById("questionImage"),
    questionImageUnavailable: document.getElementById("questionImageUnavailable"),
    questionBody: document.getElementById("questionBody"),
    questionCard: document.getElementById("questionCard"),
    waitingState: document.getElementById("waitingState"),
    waitingText: document.getElementById("waitingText"),
    answersGrid: document.getElementById("answersGrid"),
    inviteQrModal: document.getElementById("inviteQrModal"),
    closeInviteQrModal: document.getElementById("closeInviteQrModal"),
    leaveConfirmModal: document.getElementById("leaveConfirmModal"),
    confirmLeaveBtn: document.getElementById("confirmLeaveBtn"),
    cancelLeaveBtn: document.getElementById("cancelLeaveBtn"),
    closeLeaveConfirmModal: document.getElementById("closeLeaveConfirmModal"),
    inviteQrCanvas: document.getElementById("inviteQrCanvas"),
    inviteQrExpire: document.getElementById("inviteQrExpire"),
    inviteLinkInput: document.getElementById("inviteLinkInput"),
    copyInviteLinkBtn: document.getElementById("copyInviteLinkBtn"),
    winnerModal: document.getElementById("winnerModal"),
    winnerRematchBtn: document.getElementById("winnerRematchBtn"),
    winnerCloseBtn: document.getElementById("winnerCloseBtn"),
    voiceControls: document.getElementById("voiceControls"),
    voiceToggleBtn: document.getElementById("voiceToggleBtn"),
    voiceStatusText: document.getElementById("voiceStatusText"),
    voiceRemoteAudio: document.getElementById("voiceRemoteAudio"),
    backgroundMusic: document.getElementById("backgroundMusic"),
    viewControls: document.getElementById("viewControls"),
    viewControlsPanel: document.getElementById("viewControlsPanel"),
    viewCollapseBtn: document.getElementById("viewCollapseBtn"),
    viewDragHandle: document.getElementById("viewDragHandle"),
    viewResetPositionBtn: document.getElementById("viewResetPositionBtn"),
    audioToggleBtn: document.getElementById("audioToggleBtn"),
    volumeDownBtn: document.getElementById("volumeDownBtn"),
    volumeUpBtn: document.getElementById("volumeUpBtn"),
    volumeLabel: document.getElementById("volumeLabel"),
    musicMenuBtn: document.getElementById("musicMenuBtn"),
    musicMenu: document.getElementById("musicMenu"),
    zoomOutBtn: document.getElementById("zoomOutBtn"),
    zoomInBtn: document.getElementById("zoomInBtn"),
    zoomLabel: document.getElementById("zoomLabel"),
    fullscreenBtn: document.getElementById("fullscreenBtn"),
    languageMenuBtn: document.getElementById("languageMenuBtn"),
    languageMenu: document.getElementById("languageMenu"),
    publicRoomsSection: document.getElementById("publicRoomsSection"),
    publicRoomsFilters: document.getElementById("publicRoomsFilters"),
    publicRoomsList: document.getElementById("publicRoomsList"),
    publicRoomsCount: document.getElementById("publicRoomsCount"),
    publicRoomsCountText: document.getElementById("publicRoomsCountText"),
    publicRoomsGuestNote: document.querySelector(
      "[data-public-rooms-guest-note]",
    ),
    publicRoomsOfflineText: document.querySelector(
      "[data-public-rooms-offline-text]",
    ),
    publicRoomsMore: document.getElementById("publicRoomsMore"),
    publicRoomsMoreBtn: document.getElementById("publicRoomsMoreBtn"),
    publicRoomsCreateBtn: document.getElementById("publicRoomsCreateBtn"),
    publicRoomsClearFiltersBtn: document.getElementById(
      "publicRoomsClearFiltersBtn",
    ),
    publicRoomCardTemplate: document.getElementById("publicRoomCardTemplate"),
    publicRoomWaitingNote: document.getElementById("publicRoomWaitingNote"),
    roomVisibilityField: document.getElementById("roomVisibilityField"),
    roomVisibilityButtons: document.getElementById("roomVisibilityButtons"),
    roomVisibilityVoiceHint: document.getElementById("roomVisibilityVoiceHint"),
    roomVisibilityBotHint: document.getElementById("roomVisibilityBotHint"),
    roomVisibilitySetNote: document.getElementById("roomVisibilitySetNote"),
  };

  var soundFx = createSoundFx();

  function interpolateText(text, replacements) {
    var message = String(text || "");
    if (!replacements || typeof replacements !== "object") {
      return message;
    }
    return message.replace(/:([A-Za-z0-9_]+)/g, function (match, key) {
      if (!Object.prototype.hasOwnProperty.call(replacements, key)) {
        return match;
      }
      return String(replacements[key]);
    });
  }

  function translateText(text, replacements) {
    var source = String(text || "");
    var aliasMap = {
      Finished: "Yakunlandi",
      "Select a question set.": "To'plamni tanlang.",
      "Your question set was not found": "Siz yaratgan savollar to'plami topilmadi",
    };
    var lookup = Object.prototype.hasOwnProperty.call(translations, source)
      ? source
      : aliasMap[source] || source;
    var translated = Object.prototype.hasOwnProperty.call(translations, lookup)
      ? String(translations[lookup] || "")
      : source;
    return interpolateText(translated, replacements);
  }

  function iconNode(name) {
    var template = document.querySelector(
      '[data-icon-template="' + name + '"]',
    );
    var source =
      template && template.content ? template.content.firstElementChild : null;
    return source ? source.cloneNode(true) : null;
  }

  function setIconOnly(el, name) {
    if (!el || el.getAttribute("data-icon-name") === name) return;
    el.setAttribute("data-icon-name", name);
    el.textContent = "";
    var icon = iconNode(name);
    if (icon) el.appendChild(icon);
  }

  function normalizeSoundBaseUrl(value) {
    var base = String(value || "").trim();
    if (!base) {
      base = "/assets/game-online/sound";
    }
    return base.replace(/\/+$/, "");
  }

  function createSoundFx() {
    var baseUrl = normalizeSoundBaseUrl(cfg.soundBaseUrl);

    function makeClip(fileName, volume) {
      try {
        var clip = new Audio(baseUrl + "/" + fileName);
        clip.preload = "none";
        clip.volume = volume;
        return clip;
      } catch (_) {
        return null;
      }
    }

    return {
      userActivated: false,
      clips: {
        intro: makeClip("intro.mp3", 0.6),
        join: makeClip("join.mp3", 0.7),
        puntos: makeClip("puntos.mp3", 0.65),
        fallo: makeClip("fallo.mp3", 0.65),
        winner: makeClip("winner.mp3", 0.72),
        gameOver: makeClip("game_over.mp3", 0.72),
      },
    };
  }

  function soundFxClipList() {
    if (!soundFx || !soundFx.clips) return [];
    return Object.keys(soundFx.clips).map(function (key) {
      return soundFx.clips[key];
    });
  }

  function clamp(value, min, max) {
    var num = Number(value);
    if (!Number.isFinite(num)) return min;
    return Math.min(max, Math.max(min, num));
  }

  function readLocalStorageObject(key) {
    var safeKey = String(key || "").trim();
    if (!safeKey) return null;

    try {
      var raw = localStorage.getItem(safeKey);
      if (!raw) return null;

      var parsed = JSON.parse(raw);
      if (parsed && typeof parsed === "object") {
        return parsed;
      }
    } catch (_) {}

    return null;
  }

  function readViewSettings() {
    return readLocalStorageObject(VIEW_SETTINGS_KEY) || {};
  }

  function writeViewSettingsPatch(patch) {
    if (broadcast || !patch || typeof patch !== "object") return;
    try {
      var current = readViewSettings();
      Object.keys(patch).forEach(function (key) {
        current[key] = patch[key];
      });
      localStorage.setItem(VIEW_SETTINGS_KEY, JSON.stringify(current));
    } catch (_) {}
  }

  function readRoomSession() {
    return readLocalStorageObject(ROOM_SESSION_KEY);
  }

  function writeRoomSession(payload) {
    if (!payload || typeof payload !== "object") return;
    try {
      localStorage.setItem(ROOM_SESSION_KEY, JSON.stringify(payload));
    } catch (_) {}
  }

  function clearRoomSession() {
    try {
      localStorage.removeItem(ROOM_SESSION_KEY);
    } catch (_) {}
  }

  function persistRoomSession() {
    if (state.spectatorMode) {
      if (state.pendingWatchToken) {
        writeRoomSession({
          mode: "spectator",
          watchToken: state.pendingWatchToken,
          updatedAt: Date.now(),
        });
      }
      return;
    }

    if (!state.roomCode || !getYouSide()) {
      clearRoomSession();
      return;
    }

    writeRoomSession({
      mode: "player",
      roomCode: state.roomCode,
      side: getYouSide(),
      updatedAt: Date.now(),
    });
  }

  function restoreRoomSession() {
    var saved = readRoomSession();
    if (!saved) return;
    if (Date.now() - Number(saved.updatedAt || 0) > 1000 * 60 * 60 * 3) {
      clearRoomSession();
      return;
    }

    if (state.spectatorMode) {
      if (!state.pendingWatchToken && saved.mode === "spectator") {
        state.pendingWatchToken = String(saved.watchToken || "").trim();
      }
      return;
    }

    if (saved.mode !== "player") return;
    var savedCode = String(saved.roomCode || "")
      .replace(/[^0-9]/g, "")
      .slice(0, 6);
    if (!savedCode) return;
    state.roomCode = savedCode;
    state.lastKnownSide = normalizeSide(saved.side);
  }

  function getInlineMenuEntries() {
    return [
      { btn: els.musicMenuBtn, menu: els.musicMenu, id: "music" },
      { btn: els.languageMenuBtn, menu: els.languageMenu, id: "language" },
    ];
  }

  function getInlineMenuEntryById(menuId) {
    var safeId = String(menuId || "");
    if (!safeId) return null;
    var entries = getInlineMenuEntries();
    for (var i = 0; i < entries.length; i += 1) {
      if (entries[i] && entries[i].id === safeId) {
        return entries[i];
      }
    }
    return null;
  }

  function syncInlineMenuPlacement(entry) {
    if (!entry || !entry.btn || !entry.menu || entry.id === "music") return;
    if (entry.menu.classList.contains("hidden")) return;

    var viewportWidth = Number(window.innerWidth || 0);
    var viewportHeight = Number(window.innerHeight || 0);
    if (viewportWidth <= 0 || viewportHeight <= 0) return;

    var parent = entry.menu.offsetParent || entry.btn.parentElement;
    if (!parent) return;

    var margin = 12;
    var gap = 10;
    var parentRect = parent.getBoundingClientRect();
    var btnRect = entry.btn.getBoundingClientRect();
    var menuWidth = Math.max(
      Math.round(entry.menu.offsetWidth || 0),
      Math.round(entry.menu.scrollWidth || 0),
      176,
    );
    var menuHeight = Math.max(
      Math.round(entry.menu.offsetHeight || 0),
      Math.round(entry.menu.scrollHeight || 0),
      0,
    );

    // Prefer opening upward; flip downward only when the menu would clear the
    // top margin and there is more room below the button than above it.
    var placeDown =
      btnRect.top < menuHeight + gap + margin &&
      viewportHeight - btnRect.bottom > btnRect.top;

    var desiredTop = placeDown
      ? Math.round(btnRect.bottom + gap)
      : Math.round(btnRect.top - menuHeight - gap);
    var desiredLeft = Math.round(btnRect.left);

    // Clamp the desired VIEWPORT rect so the full menu stays on screen.
    var maxLeft = Math.max(margin, viewportWidth - menuWidth - margin);
    var maxTop = Math.max(margin, viewportHeight - menuHeight - margin);
    desiredLeft = Math.min(Math.max(desiredLeft, margin), maxLeft);
    desiredTop = Math.min(Math.max(desiredTop, margin), maxTop);

    // Convert the viewport rect into offset-parent-relative coordinates so the
    // absolutely positioned menu lands where we measured it.
    entry.menu.style.left = String(Math.round(desiredLeft - parentRect.left)) + "px";
    entry.menu.style.top = String(Math.round(desiredTop - parentRect.top)) + "px";
    entry.menu.style.right = "auto";
    entry.menu.style.bottom = "auto";
    entry.menu.dataset.placement = placeDown ? "down" : "up";
  }

  function syncInlineMenusPlacement() {
    getInlineMenuEntries().forEach(function (entry) {
      syncInlineMenuPlacement(entry);
    });
  }

  function setInlineMenuState(entry, open) {
    if (!entry || !entry.menu || !entry.btn) return;
    var isOpen = !!open;
    if (!isOpen && entry.menu.contains(document.activeElement)) {
      entry.btn.focus({ preventScroll: true });
    }
    entry.menu.classList.toggle("hidden", !isOpen);
    entry.btn.classList.toggle("is-active", isOpen);
    entry.btn.setAttribute("aria-expanded", isOpen ? "true" : "false");
    entry.menu.setAttribute("aria-hidden", isOpen ? "false" : "true");
    if (!isOpen) return;
    if (entry.id === "language") {
      settingsCard?.setOpen(false);
    } else {
      entry.menu.scrollIntoView({ block: "nearest" });
    }
    syncInlineMenuPlacement(entry);
    if (typeof window.requestAnimationFrame === "function") {
      window.requestAnimationFrame(function () {
        syncInlineMenuPlacement(entry);
      });
    }
    var firstItem = entry.menu.querySelector("[role^='menuitem']");
    if (firstItem && typeof firstItem.focus === "function") {
      try {
        firstItem.focus({ preventScroll: true });
      } catch (_) {
        firstItem.focus();
      }
    }
  }

  function closeInlineMenus(exceptId) {
    getInlineMenuEntries().forEach(function (entry) {
      var open = exceptId && exceptId === entry.id;
      setInlineMenuState(entry, open);
    });
  }

  function toggleInlineMenu(menuId) {
    var entry = getInlineMenuEntryById(menuId);
    if (!entry || !entry.menu) return;
    var shouldOpen = entry.menu.classList.contains("hidden");
    closeInlineMenus(shouldOpen ? menuId : "");
  }

  function isInlineMenuInteractionTarget(target) {
    if (!(target instanceof Element)) return false;
    if (els.viewControlsPanel && els.viewControlsPanel.contains(target)) return true;
    return getInlineMenuEntries().some(function (entry) {
      if (!entry) return false;
      var insideButton =
        entry.btn &&
        typeof entry.btn.contains === "function" &&
        entry.btn.contains(target);
      var insideMenu =
        entry.menu &&
        typeof entry.menu.contains === "function" &&
        entry.menu.contains(target);
      return insideButton || insideMenu;
    });
  }

  function buildTranslationsUrl(localeCode) {
    var template = String(cfg.translationsUrlTemplate || "");
    if (!template || template.indexOf("__LOCALE__") === -1) {
      return "";
    }
    return template.replace("__LOCALE__", encodeURIComponent(localeCode));
  }

  function pickTranslationMessage(messages, path) {
    var node = messages;
    var parts = String(path || "").split(".");
    for (var i = 0; i < parts.length; i += 1) {
      if (
        !node ||
        typeof node !== "object" ||
        !Object.prototype.hasOwnProperty.call(node, parts[i])
      ) {
        return null;
      }
      node = node[parts[i]];
    }
    return typeof node === "string" ? node : null;
  }

  function setTranslatedText(el, value) {
    if (el && typeof value === "string") {
      el.textContent = value;
    }
  }

  function setTranslatedButtonText(el, value) {
    if (!el || typeof value !== "string") return;
    var lastText = null;
    for (var i = el.childNodes.length - 1; i >= 0; i -= 1) {
      if (el.childNodes[i].nodeType === 3) {
        lastText = el.childNodes[i];
        break;
      }
    }
    if (lastText) {
      lastText.nodeValue = " " + value;
    } else {
      el.appendChild(document.createTextNode(" " + value));
    }
  }

  function translateViewControls(messages) {
    [
      ["#viewControlsPanelTitle", "shell.settings_title"],
      ["#soundRowLabel", "shell.sound"],
      ["#sizeRowLabel", "shell.size"],
      ["#fullscreenRowLabel", "shell.fullscreen"],
      ["#resetRowLabel", "view.reset_position"],
      ['[data-music-track="classic"] span', "music.track_classic"],
      ['[data-music-track="dynamic"] span', "music.track_dynamic"],
      ["#winnerRematchBtn span", "winner.rematch"],
      ["#winnerCloseBtn span", "winner.close"],
      ["#winnerReportBtn span", "public_rooms.report"],
      ["#reportBtn span", "public_rooms.report"],
      ["#report-modal-title", "public_rooms.report_title"],
      ["#reportReasonList legend", "public_rooms.report_title"],
      ["#reportModal .leave-confirm-text", "public_rooms.report_body"],
      ["#cancelReportBtn", "public_rooms.report_cancel"],
    ].forEach(function (pair) {
      setTranslatedText(
        document.querySelector(pair[0]),
        pickTranslationMessage(messages, pair[1]),
      );
    });
    [
      [els.viewCollapseBtn, "view.toggle_panel"],
      [els.viewDragHandle, "view.drag"],
      [els.reportBtn, "public_rooms.report"],
      [document.getElementById("viewControlsPanelClose"), "shell.settings_close"],
      [els.volumeDownBtn, "shell.volume_down"],
      [els.volumeUpBtn, "shell.volume_up"],
      [els.zoomOutBtn, "shell.zoom_out"],
      [els.zoomInBtn, "shell.zoom_in"],
    ].forEach(function (pair) {
      var value = pickTranslationMessage(messages, pair[1]);
      if (!pair[0] || value === null) return;
      pair[0].setAttribute("aria-label", value);
      pair[0].title = value;
    });
    setTranslatedButtonText(
      els.confirmReportBtn,
      pickTranslationMessage(messages, "public_rooms.report_submit"),
    );
    document.querySelectorAll('input[name="reportReason"]').forEach(function (input) {
      setTranslatedText(
        input.nextElementSibling,
        pickTranslationMessage(
          messages,
          "public_rooms.report_reasons." + input.value,
        ),
      );
    });
    state.gameOverText =
      pickTranslationMessage(messages, "shell.result_over") || state.gameOverText;
  }

  function applyStaticTranslations(messages) {
    if (!messages || typeof messages !== "object") return;

    setTranslatedText(
      document.querySelector("#roomCodeBox .room-code-label"),
      pickTranslationMessage(messages, "room.pin"),
    );
    setTranslatedText(
      document.querySelector(".sb-host .sb-role"),
      pickTranslationMessage(messages, "room.owner_role"),
    );
    setTranslatedText(
      document.querySelector(".sb-guest .sb-role"),
      pickTranslationMessage(messages, "room.guest_role"),
    );
    setTranslatedText(
      document.querySelector("#leaveBtn span"),
      pickTranslationMessage(messages, "room.leave"),
    );
    setTranslatedButtonText(
      els.startBtn,
      pickTranslationMessage(messages, "room.start"),
    );
    setTranslatedButtonText(
      els.resumeBtn,
      pickTranslationMessage(messages, "room.resume"),
    );
    if (els.lobbyShell && !els.lobbyShell.classList.contains("hidden")) {
      var spectator = !!cfg.spectatorMode;
      var createCard = els.lobbyShell.querySelector('[data-online-lobby-card="create"]');
      var joinCard = els.lobbyShell.querySelector('[data-online-lobby-card="join"]');
      var heading = els.lobbyShell.querySelector(".dashboard-page-copy");
      setTranslatedText(
        createCard ? createCard.querySelector('[data-online-lobby-title="create"]') : null,
        pickTranslationMessage(messages, "lobby.create_title"),
      );
      setTranslatedText(
        createCard ? createCard.querySelector('[data-online-lobby-description="create"]') : null,
        pickTranslationMessage(messages, "lobby.create_subtitle"),
      );
      setTranslatedText(
        joinCard ? joinCard.querySelector('[data-online-lobby-title="join"]') : null,
        pickTranslationMessage(messages, "lobby.join_title"),
      );
      setTranslatedText(
        joinCard ? joinCard.querySelector('[data-online-lobby-description="join"]') : null,
        pickTranslationMessage(messages, "lobby.join_subtitle"),
      );
      setTranslatedText(
        createCard ? createCard.querySelector('[data-online-lobby-cta="create"]') : null,
        pickTranslationMessage(messages, "lobby.create_cta"),
      );
      setTranslatedText(
        joinCard ? joinCard.querySelector('[data-online-lobby-cta="join"]') : null,
        pickTranslationMessage(messages, "lobby.join_cta"),
      );
      if (heading) {
        setTranslatedText(
          heading.querySelector("h1"),
          pickTranslationMessage(
            messages,
            spectator ? "lobby.spectator_title" : "lobby.player_title",
          ),
        );
        setTranslatedText(
          heading.querySelector("p"),
          pickTranslationMessage(
            messages,
            spectator ? "lobby.spectator_subtitle" : "lobby.player_subtitle",
          ),
        );
      }
    }

    translateViewControls(messages);
    updateMusicControls();
    updateVolumeControls();
  }

  function reapplyArenaStatusText() {
    var room = state.roomState;
    if (!room) return;
    var side = getYouSide();
    if (room.status === "active") {
      setArenaStatus(
        side === "spectator"
          ? "Live tomosha: o'yin davom etmoqda"
          : "To'g'ri javobni toping va arqonni o'z tomoningizga torting",
      );
    } else if (room.status === "paused") {
      setArenaStatus(
        side === "spectator"
          ? "Pauza: o'yinchilar qayta ulanmoqda"
          : "Pauza: ulanish tiklanmoqda",
      );
    } else if (room.status === "finished") {
      setArenaStatus("Yakunlandi");
    } else {
      setArenaStatus(getArenaWaitingText(room));
    }
  }

  function refreshLiveTranslations() {
    if (!state.roomState) return;
    updateScoreboard(state.roomState);
    updateWinnerActions(state.roomState);
    if (winnerWindow?.isOpen) {
      winnerWindow.update(winnerSummary(state.winnerSide, state.roomState));
    }
    updateRoomActions();
    syncArenaIdleState();
    reapplyArenaStatusText();
  }

  function updateLanguageButtonState(option) {
    if (!(option instanceof Element)) return;
    if (els.languageMenuBtn) {
      var optionImg = option.querySelector(".view-inline-flag img");
      var btnImg = els.languageMenuBtn.querySelector(".view-lang-flag img");
      if (optionImg && btnImg) {
        btnImg.src = optionImg.src;
        var altText = String(optionImg.getAttribute("alt") || "");
        if (altText) {
          btnImg.alt = altText;
          els.languageMenuBtn.title = altText;
        }
      }
    }
    if (els.languageMenu) {
      Array.from(
        els.languageMenu.querySelectorAll(".view-inline-option--locale"),
      ).forEach(function (node) {
        node.classList.toggle("is-active", node === option);
      });
    }
  }

  function switchLanguageInPlace(option) {
    if (!(option instanceof Element)) return;
    var code = String(option.getAttribute("data-lang-code") || "").trim();
    var href = String(option.getAttribute("href") || "");
    var url = buildTranslationsUrl(code);

    function fallbackNavigate() {
      if (href) {
        window.location.href = href;
      }
    }

    if (!code || !url) {
      fallbackNavigate();
      return;
    }

    fetch(url, {
      method: "GET",
      headers: {
        Accept: "application/json",
        "X-Requested-With": "XMLHttpRequest",
      },
      credentials: "same-origin",
    })
      .then(function (response) {
        if (!response.ok) {
          throw new Error("bad-status");
        }
        return response.json();
      })
      .then(function (payload) {
        if (
          !payload ||
          payload.ok !== true ||
          !payload.messages ||
          typeof payload.messages !== "object"
        ) {
          throw new Error("bad-payload");
        }
        var messages = payload.messages;
        var jsMap =
          messages.js && typeof messages.js === "object" ? messages.js : {};
        translations = jsMap;
        cfg.translations = jsMap;
        cfg.currentLocale = code;
        applyStaticTranslations(messages);
        refreshLiveTranslations();
        updateLanguageButtonState(option);
        document.documentElement.lang = code;
        if (
          href &&
          window.history &&
          typeof window.history.replaceState === "function"
        ) {
          try {
            window.history.replaceState({}, "", href);
          } catch (_) {}
        }
        closeInlineMenus("");
      })
      .catch(function () {
        fallbackNavigate();
      });
  }

  function loadViewSettings() {
    var settings = readViewSettings();
    var zoomSetting = Number(settings.zoomPercent);
    var volumeSetting = Number(settings.volumePercent);
    var hasZoomSetting = Number.isFinite(zoomSetting);
    var hasVolumeSetting = Number.isFinite(volumeSetting);

    state.zoomPercent = clamp(
      hasZoomSetting ? zoomSetting : 90,
      state.zoomMinPercent,
      state.zoomAbsoluteMaxPercent,
    );
    state.zoomPreferredPercent = state.zoomPercent;
    state.volumePercent = clamp(
      hasVolumeSetting ? volumeSetting : 50,
      state.volumeMinPercent,
      state.volumeMaxPercent,
    );
    state.isMuted = !!settings.isMuted;
    state.viewControlsCollapsed = settings.viewControlsCollapsed !== false;
    state.selectedMusicTrackId = String(
      settings.selectedMusicTrackId || "",
    ).trim();

    var savedPosition = settings.viewControlsPosition;
    if (
      savedPosition &&
      typeof savedPosition === "object" &&
      Number.isFinite(Number(savedPosition.x)) &&
      Number.isFinite(Number(savedPosition.y))
    ) {
      state.viewControlsPosition = {
        x: Math.round(Number(savedPosition.x)),
        y: Math.round(Number(savedPosition.y)),
      };
    } else {
      state.viewControlsPosition = null;
    }
  }

  function measureRoomStage() {
    var feedbackRow =
      getYouSide() === "spectator" ? els.spectatorFeedbackRow : null;
    var addRow = !!feedbackRow && feedbackRow.classList.contains("hidden");
    var scroller = addRow ? getRoomScroller() : null;
    if (scroller) scroller.style.overflowAnchor = "none";
    if (addRow) {
      els.spectatorFeedbackTag.textContent = "\u00a0";
      feedbackRow.classList.remove("hidden");
    }
    var size = {
      width: els.roomStage.offsetWidth || 0,
      height: els.roomStage.offsetHeight || 0,
    };
    if (addRow) {
      els.spectatorFeedbackTag.textContent = "";
      feedbackRow.classList.add("hidden");
    }
    if (scroller) scroller.style.overflowAnchor = "";
    return size;
  }

  function isSidewaysPhone() {
    return window.matchMedia("(orientation: landscape) and (max-height: 500px)")
      .matches;
  }

  function measureDockSpace() {
    if (!els.viewControls) return 0;
    var bottom = state.viewControlsPosition
      ? 12
      : parseFloat(window.getComputedStyle(els.viewControls).bottom) || 12;
    return Math.ceil(els.viewControls.offsetHeight + bottom + 4);
  }

  function isPinched() {
    return !!window.visualViewport && window.visualViewport.scale > 1.0005;
  }

  function getWindowSize() {
    var viewport = window.visualViewport;
    if (!viewport) {
      return { width: window.innerWidth, height: window.innerHeight };
    }
    if (!isPinched()) return { width: viewport.width, height: viewport.height };
    return {
      width: Math.round(viewport.width * viewport.scale),
      height: Math.round(viewport.height * viewport.scale),
    };
  }

  function calculateRoomZoomCap() {
    if (!els.roomStage || !els.roomShell) return state.zoomAbsoluteMaxPercent;

    var stageSize = measureRoomStage();
    var baseWidth = stageSize.width;
    var baseHeight = stageSize.height;
    if (!baseWidth || !baseHeight) return state.zoomAbsoluteMaxPercent;

    var windowSize = getWindowSize();
    var viewportWidth = windowSize.width;
    var viewportHeight = windowSize.height;
    var shellStyles = window.getComputedStyle(els.roomShell);
    var availableWidth = Math.max(
      1,
      Math.min(
        els.roomShell.clientWidth -
          parseFloat(shellStyles.paddingLeft || "0") -
          parseFloat(shellStyles.paddingRight || "0"),
        viewportWidth - 24,
      ),
    );
    var shellTop = Math.max(0, els.roomShell.getBoundingClientRect().top);
    var takenHeight =
      window.innerHeight > window.innerWidth
        ? parseFloat(shellStyles.paddingTop || "0") +
          parseFloat(shellStyles.paddingBottom || "0")
        : 16;
    var availableHeight = Math.max(1, viewportHeight - shellTop - takenHeight);
    var fitScale = Math.min(
      availableWidth / baseWidth,
      isSidewaysPhone() ? 1 : availableHeight / baseHeight,
      state.zoomAbsoluteMaxPercent / 100,
    );

    var cap = Math.max(1, Math.floor(fitScale * 100));
    // On phones, never auto-fit above 100%: overflow-x: clip on .room-shell
    // would otherwise crop the right edge of an up-scaled stage.
    if (isMobileViewport()) {
      cap = Math.min(cap, 100);
    }
    return cap;
  }

  function applyRoomZoom() {
    state.zoomMaxPercent = calculateRoomZoomCap();
    var effectiveMin = Math.min(state.zoomMinPercent, state.zoomMaxPercent);
    state.zoomPercent = clamp(
      state.zoomPreferredPercent,
      effectiveMin,
      state.zoomMaxPercent,
    );
    var zoomScale = state.zoomPercent / 100;
    var target = els.roomStage || document.documentElement;
    target.style.setProperty(
      "--room-stage-scale",
      zoomScale.toFixed(4),
    );
  }

  function updateZoomControls() {
    if (els.zoomLabel) {
      els.zoomLabel.textContent = String(Math.round(state.zoomPercent)) + "%";
    }
    if (els.zoomOutBtn) {
      els.zoomOutBtn.disabled =
        state.zoomPercent <= Math.min(state.zoomMinPercent, state.zoomMaxPercent);
    }
    if (els.zoomInBtn) {
      els.zoomInBtn.disabled = state.zoomPercent >= state.zoomMaxPercent;
    }
  }

  function setZoom(percent) {
    var effectiveMin = Math.min(state.zoomMinPercent, state.zoomMaxPercent);
    var next = clamp(percent, effectiveMin, state.zoomMaxPercent);
    state.zoomPreferredPercent = next;
    state.zoomChosen = next < state.zoomMaxPercent;
    applyRoomZoom();
    updateZoomControls();
    writeViewSettingsPatch({ zoomPercent: state.zoomPercent });
  }

  function changeZoom(deltaPercent) {
    setZoom(state.zoomPercent + Number(deltaPercent || 0));
  }

  function fitRoomZoomToViewport() {
    if (state.zoomChosen) {
      state.zoomMaxPercent = calculateRoomZoomCap();
      updateZoomControls();
      return;
    }
    state.zoomPreferredPercent = calculateRoomZoomCap();
    applyRoomZoom();
    updateZoomControls();
    writeViewSettingsPatch({ zoomPercent: state.zoomPercent });
  }

  function isRoomShown() {
    return !!els.roomShell && !els.roomShell.classList.contains("hidden");
  }

  function fitRoomToWindow() {
    autoSizeQuestionContent();
    if (!isRoomShown()) return;
    syncRoomLayoutMetrics();
    fitRoomZoomToViewport();
  }

  function fitRoomToPhase() {
    var status = state.roomState ? state.roomState.status : "";
    var phase = [status, hasGuest(), state.questionExhausted].join();
    if (broadcast || state.fittedPhase === phase) {
      autoSizeQuestionContent();
      return;
    }
    state.fittedPhase = phase;
    fitRoomToWindow();
  }

  function rememberWindow() {
    state.fittedWindow = describeWindow();
    state.fittedSideways = isSidewaysPhone();
  }

  function refitRoomToNewWindow() {
    var turned = state.fittedSideways !== isSidewaysPhone();
    state.zoomChosen = false;
    rememberWindow();
    fitRoomToWindow();
    finishRoomTransitions();
    fitRoomToWindow();
    if (turned) placeRoomInWindow();
  }

  function getRoomScroller() {
    return document.fullscreenElement || els.roomShell.closest(".app-shell-main");
  }

  function placeRoomInWindow() {
    if (!isRoomShown()) return;
    if (state.matchQuestionShown && isSidewaysPhone()) {
      showQuestionCard();
      return;
    }
    var scroller = getRoomScroller();
    if (scroller) scroller.scrollTop = 0;
  }

  function showQuestionCard() {
    if (!els.questionCard || !isSidewaysPhone()) return;
    els.questionCard.scrollIntoView({ block: "start" });
    var scroller = getRoomScroller();
    var covered =
      els.answersGrid.getBoundingClientRect().bottom + 8 - window.innerHeight;
    var spare = els.questionText.getBoundingClientRect().top - 8;
    if (scroller && covered > 0 && spare > 0) {
      scroller.scrollTop += Math.min(covered, spare);
    }
  }

  function finishRoomTransitions() {
    if (!els.roomStage || typeof els.roomStage.getAnimations !== "function") return;
    els.roomStage.getAnimations({ subtree: true }).forEach(function (animation) {
      if (animation.transitionProperty) animation.finish();
    });
  }

  function describeWindow() {
    return isMobileViewport()
      ? window.innerWidth + (isSidewaysPhone() ? " sideways" : "")
      : window.innerWidth + "x" + window.innerHeight;
  }

  function scheduleRoomFitZoom() {
    window.requestAnimationFrame(function () {
      window.requestAnimationFrame(fitRoomZoomToViewport);
    });
  }

  function getFullscreenTarget() {
    return els.roomShell || els.roomStage || document.documentElement;
  }

  async function requestFullscreenForTarget(target) {
    if (!target || typeof target.requestFullscreen !== "function") return;
    try {
      await target.requestFullscreen({ navigationUI: "hide" });
      return;
    } catch (_) {}
    try {
      await target.requestFullscreen();
    } catch (_) {}
  }

  async function requestAutoFullscreen() {
    if (document.fullscreenElement) return;
    closeInlineMenus("");
    try {
      await requestFullscreenForTarget(getFullscreenTarget());
    } catch (_) {}
    scheduleRoomFitZoom();
  }

  // The host enters fullscreen inside their "start" click, but a guest reaches
  // the active game through a server broadcast with no user gesture, so the
  // browser rejects the fullscreen request. Arm a one-shot handler that enters
  // fullscreen (and refits to the larger viewport) on the player's first tap.
  function armPlayerFullscreenGesture() {
    if (document.fullscreenElement) return;
    if (state.fullscreenGestureHandler) return;
    var handler = function () {
      disarmPlayerFullscreenGesture();
      requestAutoFullscreen();
    };
    state.fullscreenGestureHandler = handler;
    document.addEventListener("click", handler);
    document.addEventListener("keydown", handler, true);
  }

  function disarmPlayerFullscreenGesture() {
    var handler = state.fullscreenGestureHandler;
    if (!handler) return;
    state.fullscreenGestureHandler = null;
    document.removeEventListener("click", handler);
    document.removeEventListener("keydown", handler, true);
  }

  function readPixelValue(value) {
    var num = parseFloat(String(value || "").replace("px", "").trim());
    return Number.isFinite(num) ? num : 0;
  }

  function getSafeAreaInsets() {
    if (!document.body) {
      return { top: 0, right: 0, bottom: 0, left: 0 };
    }

    var probe = document.createElement("div");
    probe.style.position = "fixed";
    probe.style.left = "0";
    probe.style.top = "0";
    probe.style.visibility = "hidden";
    probe.style.pointerEvents = "none";
    probe.style.paddingTop = "env(safe-area-inset-top)";
    probe.style.paddingRight = "env(safe-area-inset-right)";
    probe.style.paddingBottom = "env(safe-area-inset-bottom)";
    probe.style.paddingLeft = "env(safe-area-inset-left)";
    document.body.appendChild(probe);

    var styles = window.getComputedStyle(probe);
    var out = {
      top: readPixelValue(styles.paddingTop),
      right: readPixelValue(styles.paddingRight),
      bottom: readPixelValue(styles.paddingBottom),
      left: readPixelValue(styles.paddingLeft),
    };
    probe.remove();
    return out;
  }

  function getViewControlsViewportMetrics() {
    if (window.visualViewport) {
      return {
        left: Number(window.visualViewport.offsetLeft || 0),
        top: Number(window.visualViewport.offsetTop || 0),
        width: Number(window.visualViewport.width || window.innerWidth || 0),
        height: Number(window.visualViewport.height || window.innerHeight || 0),
      };
    }
    return {
      left: 0,
      top: 0,
      width: Number(window.innerWidth || 0),
      height: Number(window.innerHeight || 0),
    };
  }

  function getVisibleMobileBottomNavHeight() {
    var nav = document.querySelector(".mobile-bottom-nav");
    if (!nav) return 0;
    var styles = window.getComputedStyle(nav);
    if (!styles || styles.display === "none" || styles.visibility === "hidden") {
      return 0;
    }
    var rect = nav.getBoundingClientRect();
    if (!Number.isFinite(rect.height) || rect.height <= 0) return 0;
    return Math.round(rect.height);
  }

  function getViewControlsBounds(controlsWidth, controlsHeight) {
    var metrics = getViewControlsViewportMetrics();
    var safe = getSafeAreaInsets();
    var navHeight = getVisibleMobileBottomNavHeight();
    var edgeGap = 8;

    var minLeft = Math.round(metrics.left + safe.left + edgeGap);
    var maxLeft = Math.round(
      metrics.left + metrics.width - safe.right - edgeGap - controlsWidth,
    );
    if (maxLeft < minLeft) maxLeft = minLeft;

    var minTop = Math.round(metrics.top + safe.top + edgeGap);
    var maxTop = Math.round(
      metrics.top +
        metrics.height -
        safe.bottom -
        navHeight -
        edgeGap -
        controlsHeight,
    );
    if (maxTop < minTop) maxTop = minTop;

    return {
      minLeft: minLeft,
      maxLeft: maxLeft,
      minTop: minTop,
      maxTop: maxTop,
    };
  }

  function clampViewControlsPosition(x, y, bounds) {
    var bx = Number(x);
    var by = Number(y);
    if (!Number.isFinite(bx)) bx = bounds.minLeft;
    if (!Number.isFinite(by)) by = bounds.minTop;
    return {
      x: Math.round(Math.max(bounds.minLeft, Math.min(bx, bounds.maxLeft))),
      y: Math.round(Math.max(bounds.minTop, Math.min(by, bounds.maxTop))),
    };
  }

  function applyViewControlsPosition(x, y) {
    if (!els.viewControls) return;
    els.viewControls.style.left = String(Math.round(x)) + "px";
    els.viewControls.style.top = String(Math.round(y)) + "px";
    els.viewControls.style.right = "auto";
    els.viewControls.style.bottom = "auto";
    placeSettingsCard();
  }

  function placeSettingsCard() {
    var panel = els.viewControlsPanel;
    if (!panel || !settingsCard?.isOpen) return;

    ["left", "top", "bottom", "max-height"].forEach(function (name) {
      panel.style.removeProperty(name);
    });
    if (isMobileViewport() || winnerWindow?.isOpen) return;

    var bar = els.viewControls.getBoundingClientRect();
    var width = panel.offsetWidth;
    var needed = panel.scrollHeight + panel.offsetHeight - panel.clientHeight;
    var viewWidth = document.documentElement.clientWidth;
    var viewHeight = window.innerHeight;
    var above = bar.top - CARD_GAP - CARD_EDGE;
    var below = viewHeight - bar.bottom - CARD_GAP - CARD_EDGE;
    var room = Math.max(above, below);
    var left = clamp(bar.left, CARD_EDGE, Math.max(CARD_EDGE, viewWidth - CARD_EDGE - width));
    var bottom = viewHeight - bar.top + CARD_GAP;

    if (needed > room) {
      var after = bar.right + CARD_GAP;
      var before = bar.left - CARD_GAP - width;
      var fitsAfter = after + width <= viewWidth - CARD_EDGE;

      if (fitsAfter || before >= CARD_EDGE) {
        left = fitsAfter ? after : before;
        bottom = clamp(
          viewHeight - bar.bottom,
          CARD_EDGE,
          Math.max(CARD_EDGE, viewHeight - CARD_EDGE - needed),
        );
        above = viewHeight - CARD_EDGE - bottom;
        room = above;
      }
    }

    var opensUp = needed <= above || room === above;
    panel.style.left = String(Math.round(left)) + "px";
    panel.style.top = opensUp ? "auto" : String(Math.round(bar.bottom + CARD_GAP)) + "px";
    panel.style.bottom = opensUp ? String(Math.round(bottom)) + "px" : "auto";
    panel.style.maxHeight = String(Math.max(0, Math.floor(opensUp ? above : below))) + "px";
  }

  function clearViewControlsInlinePosition() {
    if (!els.viewControls) return;
    els.viewControls.style.removeProperty("left");
    els.viewControls.style.removeProperty("top");
    els.viewControls.style.removeProperty("right");
    els.viewControls.style.removeProperty("bottom");
    placeSettingsCard();
  }

  function isViewControlsWithinViewport(x, y, width, height) {
    var metrics = getViewControlsViewportMetrics();
    var right = metrics.left + metrics.width;
    var bottom = metrics.top + metrics.height;
    return (
      x + width > metrics.left &&
      x < right &&
      y + height > metrics.top &&
      y < bottom
    );
  }

  function isMobileViewport() {
    if (typeof window.matchMedia === "function") {
      return window.matchMedia("(max-width: 767.98px)").matches;
    }
    return window.innerWidth <= 768;
  }

  function saveViewControlsPosition(position) {
    if (!position) return;
    writeViewSettingsPatch({
      viewControlsPosition: {
        x: Math.round(Number(position.x || 0)),
        y: Math.round(Number(position.y || 0)),
      },
    });
  }

  function resetViewControlsPosition() {
    state.viewControlsPosition = null;
    writeViewSettingsPatch({ viewControlsPosition: null });
    updateViewControlsAnchor();
  }

  function updateViewControlsAnchor() {
    if (!els.viewControls) return;
    if (els.viewControls.classList.contains("hidden")) return;

    if (isMobileViewport() || winnerWindow?.isOpen) {
      clearViewControlsInlinePosition();
      return;
    }

    var controlsWidth = Math.round(els.viewControls.offsetWidth || 0);
    var controlsHeight = Math.round(els.viewControls.offsetHeight || 0);
    if (controlsWidth <= 0 || controlsHeight <= 0) return;

    var bounds = getViewControlsBounds(controlsWidth, controlsHeight);

    if (state.viewControlsDrag && state.viewControlsDrag.active) {
      state.viewControlsDrag.bounds = bounds;
      return;
    }

    if (
      state.viewControlsPosition &&
      Number.isFinite(Number(state.viewControlsPosition.x)) &&
      Number.isFinite(Number(state.viewControlsPosition.y))
    ) {
      var clampedSaved = clampViewControlsPosition(
        state.viewControlsPosition.x,
        state.viewControlsPosition.y,
        bounds,
      );
      if (
        isViewControlsWithinViewport(
          clampedSaved.x,
          clampedSaved.y,
          controlsWidth,
          controlsHeight,
        )
      ) {
        state.viewControlsPosition = clampedSaved;
        applyViewControlsPosition(clampedSaved.x, clampedSaved.y);
        return;
      }
    }

    clearViewControlsInlinePosition();
  }

  function syncTopbarDensity() {
    if (!els.roomTopbar) return;
    var width = Math.round(els.roomTopbar.offsetWidth || 0);
    var density = "wide";

    if (width <= 0) {
      els.roomTopbar.dataset.density = density;
      return;
    }

    if (width < 560) {
      density = "stacked";
    } else if (width < 860) {
      density = "compact";
    } else if (width >= 1800) {
      density = "ultra";
    }

    els.roomTopbar.dataset.density = density;
  }

  function syncScoreboardDensity() {
    if (!els.scoreboard) return;
    var width = Math.round(els.scoreboard.offsetWidth || 0);
    var density = "standard";
    if (width < 560) {
      density = "stacked";
    } else if (width >= 1680) {
      density = "ultra";
    }
    els.scoreboard.dataset.density = density;
  }

  function getArenaIdleLabel(room) {
    if (!room) {
      return "Raqib kutilmoqda";
    }

    var status = String(room.status || "");
    if (status === "paused") {
      return getYouSide() === "spectator"
        ? "Pauza: o'yinchilar qayta ulanmoqda"
        : "Pauza: ulanish tiklanmoqda";
    }
    if (status === "active" && !state.currentQuestion) {
      return "Keyingi savol tayyorlanmoqda";
    }
    return getArenaWaitingText(room);
  }

  function shouldPauseArenaVideo(room) {
    if (!room) return true;
    var status = String(room.status || "");
    if (status === "finished") return false;
    if (status === "waiting" || status === "ready" || status === "paused") {
      return true;
    }
    return status !== "active" || !state.currentQuestion;
  }

  function syncArenaIdleState() {
    var room = state.roomState;
    var idle = shouldPauseArenaVideo(room);

    if (els.arenaBoard) {
      els.arenaBoard.classList.toggle("is-idle", idle);
    }
    if (els.arenaIdleLayer) {
      els.arenaIdleLayer.classList.toggle("hidden", !idle);
    }
    if (els.arenaStatusText) {
      els.arenaStatusText.classList.toggle("hidden", idle);
    }
    if (els.arenaIdleLabel) {
      els.arenaIdleLabel.textContent = idle
        ? translateText(getArenaIdleLabel(room))
        : "";
    }
    if (!els.arenaMainVideo || els.arenaMainVideo.classList.contains("hidden")) {
      return;
    }

    if (!els.roomShell || els.roomShell.classList.contains("hidden")) {
      try {
        els.arenaMainVideo.pause();
      } catch (_) {}
      return;
    }

    try {
      if (idle) {
        els.arenaMainVideo.pause();
      } else {
        els.arenaMainVideo.play().catch(function () {});
      }
    } catch (_) {}
  }

  function syncRoomLayoutMetrics() {
    var root = document.documentElement;
    if (!root) return;

    syncTopbarDensity();
    syncScoreboardDensity();
    syncArenaIdleState();

    if (!els.roomShell || els.roomShell.classList.contains("hidden")) {
      root.style.removeProperty("--match-panels-height-dynamic");
      return;
    }

    var metrics = getWindowSize();
    var safe = getSafeAreaInsets();
    var topbarHeight = Math.round(els.roomTopbar ? els.roomTopbar.offsetHeight || 0 : 0);
    var scoreboardHeight = Math.round(
      els.scoreboard ? els.scoreboard.offsetHeight || 0 : 0,
    );
    var actionsHeight =
      els.roomActions && !els.roomActions.classList.contains("hidden")
        ? Math.round(els.roomActions.offsetHeight || 0)
        : 0;
    var controlsReserve =
      els.viewControls && !els.viewControls.classList.contains("hidden")
        ? Math.round(els.viewControls.offsetHeight || 0) + 28
        : 0;
    var viewportWidth = Number(metrics.width || window.innerWidth || 0);
    var viewportHeight = Number(metrics.height || window.innerHeight || 0);
    var shellRect = els.roomShell.getBoundingClientRect();
    var shellTopOffset = Math.max(
      0,
      Math.round(shellRect.top || 0) - safe.top,
    );
    var visibleShellHeight = Math.max(
      0,
      viewportHeight - shellTopOffset - safe.bottom,
    );
    var minHeight =
      viewportWidth < 576
        ? 240
        : viewportWidth < 768
          ? 260
          : viewportWidth < 1200
            ? 300
            : 360;
    var maxHeight =
      viewportWidth >= 2560
        ? 880
        : viewportWidth >= 1920
          ? 780
          : viewportWidth >= 1280
            ? 680
            : 620;
    var baseGaps = viewportWidth < 768 ? 30 : 46;
    var availableHeight =
      visibleShellHeight -
      topbarHeight -
      scoreboardHeight -
      actionsHeight -
      controlsReserve -
      baseGaps;
    var resolvedHeight = Math.round(
      Math.max(minHeight, Math.min(availableHeight, maxHeight)),
    );

    root.style.setProperty(
      "--match-panels-height-dynamic",
      String(resolvedHeight) + "px",
    );
    if (!broadcast && !winnerWindow?.isOpen) {
      root.style.setProperty("--room-dock-space", measureDockSpace() + "px");
    }
  }

  function scheduleRoomLayoutSync() {
    var run = function () {
      state.layoutSyncFrame = 0;
      syncRoomLayoutMetrics();
      syncInlineMenusPlacement();
    };

    if (state.layoutSyncFrame && typeof window.cancelAnimationFrame === "function") {
      window.cancelAnimationFrame(state.layoutSyncFrame);
    }

    if (typeof window.requestAnimationFrame === "function") {
      state.layoutSyncFrame = window.requestAnimationFrame(run);
      return;
    }

    setTimeout(run, 0);
  }

  function getMusicTracks() {
    return Array.isArray(cfg.musicTracks) ? cfg.musicTracks : [];
  }

  function normalizeMusicTrackId(trackId) {
    var wanted = String(trackId || "").trim();
    var tracks = getMusicTracks();
    var fallback = tracks[0] ? String(tracks[0].id || "").trim() : "";
    if (!wanted) return fallback;
    var found = tracks.some(function (track) {
      return String(track && track.id ? track.id : "").trim() === wanted;
    });
    return found ? wanted : fallback;
  }

  function getSelectedMusicTrack() {
    var wanted = normalizeMusicTrackId(state.selectedMusicTrackId);
    var tracks = getMusicTracks();
    var found = tracks.find(function (track) {
      return String(track && track.id ? track.id : "").trim() === wanted;
    });
    return found || null;
  }

  function setSettingsOpen(open) {
    if (!settingsCard || settingsCard.isOpen === open) return;
    settingsOpenedByPage = true;
    settingsCard.setOpen(open);
    settingsOpenedByPage = false;
  }

  function rememberSettingsOpen(open) {
    if (settingsOpenedByPage) return;
    state.viewControlsCollapsed = !open;
    writeViewSettingsPatch({
      viewControlsCollapsed: state.viewControlsCollapsed,
    });
  }

  function updateMusicControls() {
    var selected = getSelectedMusicTrack();
    var selectedId = String(selected && selected.id ? selected.id : "").trim();
    setTranslatedText(
      document.getElementById("musicRowLabel"),
      translateText("Musiqa"),
    );
    if (els.musicMenu) {
      Array.from(
        els.musicMenu.querySelectorAll("[data-music-track]"),
      ).forEach(function (node) {
        node.setAttribute(
          "aria-checked",
          String(String(node.dataset.musicTrack || "") === selectedId),
        );
      });
    }
  }

  function setMusicTrack(trackId) {
    state.selectedMusicTrackId = normalizeMusicTrackId(trackId);
    writeViewSettingsPatch({
      selectedMusicTrackId: state.selectedMusicTrackId,
    });
    syncBackgroundMusicSettings();
    updateMusicControls();
    ensureBackgroundMusicPlayback();
  }

  function syncBackgroundMusicSettings() {
    var bg = els.backgroundMusic;
    if (!bg) return;
    var selected = getSelectedMusicTrack();
    var selectedSrc = selected && selected.src ? String(selected.src).trim() : "";
    if (selectedSrc && bg.getAttribute("src") !== selectedSrc) {
      // O-50/O-58: an explicit load() ignores preload="none", so the swap alone
      // leaves the fetch to the first real play.
      bg.setAttribute("src", selectedSrc);
    }
    bg.volume = clamp(state.volumePercent, 0, 100) / 100;
    bg.muted = !!state.isMuted;
  }

  function updateVolumeControls() {
    var effectivePercent = state.isMuted ? 0 : state.volumePercent;
    if (els.volumeLabel) {
      els.volumeLabel.textContent = String(Math.round(effectivePercent)) + "%";
    }
    if (els.audioToggleBtn) {
      els.audioToggleBtn.dataset.audioState =
        effectivePercent <= 0 ? "off" : "on";
      els.audioToggleBtn.classList.toggle("is-active", effectivePercent <= 0);
      els.audioToggleBtn.setAttribute(
        "aria-label",
        translateText(effectivePercent <= 0 ? "Ovoz yoqish" : "Ovozni o'chirish"),
      );
      els.audioToggleBtn.title = translateText(
        effectivePercent <= 0 ? "Ovoz yoqish" : "Ovozni o'chirish",
      );
    }
    if (els.volumeDownBtn) {
      els.volumeDownBtn.disabled = state.volumePercent <= state.volumeMinPercent;
    }
    if (els.volumeUpBtn) {
      els.volumeUpBtn.disabled = state.volumePercent >= state.volumeMaxPercent;
    }
  }

  function setVolume(percent, options) {
    var opts = options || {};
    state.volumePercent = clamp(percent, state.volumeMinPercent, state.volumeMaxPercent);
    if (state.volumePercent <= 0) {
      state.isMuted = true;
    } else if (opts.unmute) {
      state.isMuted = false;
    }
    writeViewSettingsPatch({
      volumePercent: state.volumePercent,
      isMuted: state.isMuted,
    });
    syncBackgroundMusicSettings();
    updateVolumeControls();
    ensureBackgroundMusicPlayback();
  }

  function changeVolume(deltaPercent) {
    setVolume(state.volumePercent + Number(deltaPercent || 0), { unmute: true });
  }

  function toggleMute() {
    state.isMuted = !state.isMuted;
    if (!state.isMuted && state.volumePercent <= 0) {
      state.volumePercent = 50;
    }
    writeViewSettingsPatch({
      volumePercent: state.volumePercent,
      isMuted: state.isMuted,
    });
    syncBackgroundMusicSettings();
    updateVolumeControls();
    ensureBackgroundMusicPlayback();
  }

  function ensureBackgroundMusicPlayback() {
    var bg = els.backgroundMusic;
    if (!bg) return;
    syncBackgroundMusicSettings();
    if (!soundFx.userActivated) return;
    if (state.isMuted) {
      try {
        bg.pause();
      } catch (_) {}
      return;
    }
    if (!state.roomState || state.roomState.status !== "active") {
      try {
        bg.pause();
      } catch (_) {}
      return;
    }
    try {
      var playback = bg.play();
      if (playback && typeof playback.catch === "function") {
        playback.catch(function () {});
      }
    } catch (_) {}
  }

  function pauseBackgroundMusic(resetTime) {
    var bg = els.backgroundMusic;
    if (!bg) return;
    try {
      bg.pause();
      if (resetTime) {
        bg.currentTime = 0;
      }
    } catch (_) {}
  }

  function setupViewControlsDrag() {
    if (!els.viewControls || !els.viewDragHandle) return;

    if (!state.viewControlsDrag || typeof state.viewControlsDrag !== "object") {
      state.viewControlsDrag = {};
    }
    state.viewControlsDrag.active = false;
    state.viewControlsDrag.pointerId = null;
    state.viewControlsDrag.offsetX = 0;
    state.viewControlsDrag.offsetY = 0;
    state.viewControlsDrag.bounds = null;

    function finishDrag(event) {
      var drag = state.viewControlsDrag;
      if (!drag || !drag.active) return;
      if (
        event &&
        event.pointerId != null &&
        drag.pointerId != null &&
        event.pointerId !== drag.pointerId
      ) {
        return;
      }

      drag.active = false;
      drag.pointerId = null;
      drag.bounds = null;
      els.viewControls.classList.remove("is-dragging");

      try {
        if (event && event.pointerId != null) {
          els.viewDragHandle.releasePointerCapture(event.pointerId);
        }
      } catch (_) {}

      if (state.viewControlsPosition) {
        saveViewControlsPosition(state.viewControlsPosition);
      }
    }

    function handleDragMove(event) {
      var drag = state.viewControlsDrag;
      if (!drag || !drag.active) return;
      if (event.pointerId !== drag.pointerId) return;

      event.preventDefault();

      var vvLeft = 0;
      var vvTop = 0;
      if (window.visualViewport) {
        vvLeft = Number(window.visualViewport.offsetLeft || 0);
        vvTop = Number(window.visualViewport.offsetTop || 0);
      }

      var bounds = drag.bounds;
      if (!bounds) {
        var widthNow = Math.round(els.viewControls.offsetWidth || 0);
        var heightNow = Math.round(els.viewControls.offsetHeight || 0);
        bounds = getViewControlsBounds(widthNow, heightNow);
        drag.bounds = bounds;
      }

      var rawX = vvLeft + event.clientX - drag.offsetX;
      var rawY = vvTop + event.clientY - drag.offsetY;
      var next = clampViewControlsPosition(rawX, rawY, bounds);

      state.viewControlsPosition = next;
      applyViewControlsPosition(next.x, next.y);
    }

    els.viewDragHandle.addEventListener("pointerdown", function (event) {
      if (isMobileViewport()) return;
      if (
        event.pointerType !== "touch" &&
        event.pointerType !== "pen" &&
        event.button !== 0
      ) {
        return;
      }
      if (!els.viewControls || els.viewControls.classList.contains("hidden")) return;

      event.preventDefault();

      var rect = els.viewControls.getBoundingClientRect();
      var width = Math.round(rect.width || els.viewControls.offsetWidth || 0);
      var height = Math.round(rect.height || els.viewControls.offsetHeight || 0);

      if (width <= 0 || height <= 0) return;

      var vvLeft = 0;
      var vvTop = 0;
      if (window.visualViewport) {
        vvLeft = Number(window.visualViewport.offsetLeft || 0);
        vvTop = Number(window.visualViewport.offsetTop || 0);
      }

      state.viewControlsPosition = {
        x: Math.round(vvLeft + rect.left),
        y: Math.round(vvTop + rect.top),
      };

      state.viewControlsDrag.active = true;
      state.viewControlsDrag.pointerId = event.pointerId;
      state.viewControlsDrag.offsetX = event.clientX - rect.left;
      state.viewControlsDrag.offsetY = event.clientY - rect.top;
      state.viewControlsDrag.bounds = getViewControlsBounds(width, height);

      els.viewControls.classList.add("is-dragging");

      try {
        els.viewDragHandle.setPointerCapture(event.pointerId);
      } catch (_) {}
    });

    els.viewDragHandle.addEventListener("pointermove", handleDragMove);
    els.viewDragHandle.addEventListener("pointerup", finishDrag);
    els.viewDragHandle.addEventListener("pointercancel", finishDrag);
    els.viewDragHandle.addEventListener("lostpointercapture", finishDrag);

    if (els.viewResetPositionBtn) {
      els.viewResetPositionBtn.addEventListener("click", function () {
        resetViewControlsPosition();
      });
    }
  }

  function setupViewControls() {
    loadViewSettings();
    state.selectedMusicTrackId = normalizeMusicTrackId(state.selectedMusicTrackId);
    applyRoomZoom();
    syncBackgroundMusicSettings();
    updateZoomControls();
    updateVolumeControls();
    updateMusicControls();
    settingsCard = createSettingsCard({
      cluster: els.viewControls,
      toggle: els.viewCollapseBtn,
      panel: els.viewControlsPanel,
      keepsOpen: ".answer-btn",
      holdsOpen: function (event) {
        return event.type === "keydown" &&
          (Boolean(topOpenModal()) || !els.musicMenu.classList.contains("hidden"));
      },
      onOpenChange: function (open) {
        rememberSettingsOpen(open);
        if (open) {
          closeInlineMenus("");
        } else {
          setInlineMenuState(getInlineMenuEntryById("music"), false);
        }
        placeSettingsCard();
      },
    });
    winnerWindow = createResultWindow(els.winnerModal, {
      confetti: true,
      pressGuardMs: RESULT_GUARD_MS,
      layerAbove: function () {
        return Boolean(topOpenModal()) ||
          Boolean(els.viewControls.querySelector('[aria-expanded="true"]'));
      },
    });
    bindFullscreenSwitch(els.fullscreenBtn, { target: getFullscreenTarget() });
    bindPressFeedback(els.answersGrid, ".answer-btn");
    setupViewControlsDrag();
    updateViewControlsAnchor();
    scheduleRoomLayoutSync();

    if (els.audioToggleBtn) {
      els.audioToggleBtn.addEventListener("click", function () {
        markAudioUserActivated();
        toggleMute();
      });
    }
    if (els.volumeDownBtn) {
      els.volumeDownBtn.addEventListener("click", function () {
        markAudioUserActivated();
        changeVolume(-state.volumeStepPercent);
      });
    }
    if (els.volumeUpBtn) {
      els.volumeUpBtn.addEventListener("click", function () {
        markAudioUserActivated();
        changeVolume(state.volumeStepPercent);
      });
    }
    if (els.zoomOutBtn) {
      els.zoomOutBtn.addEventListener("click", function () {
        changeZoom(-state.zoomStepPercent);
      });
    }
    if (els.zoomInBtn) {
      els.zoomInBtn.addEventListener("click", function () {
        changeZoom(state.zoomStepPercent);
      });
    }
    if (els.zoomLabel) {
      els.zoomLabel.addEventListener("dblclick", function () {
        setZoom(90);
      });
    }
    if (els.musicMenuBtn) {
      els.musicMenuBtn.addEventListener("pointerdown", function (event) {
        event.stopPropagation();
      });
      els.musicMenuBtn.addEventListener("click", function (event) {
        event.preventDefault();
        event.stopPropagation();
        toggleInlineMenu("music");
      });
      els.musicMenuBtn.addEventListener("keydown", function (event) {
        if (
          event.key !== "Enter" &&
          event.key !== " " &&
          event.key !== "ArrowDown" &&
          event.key !== "ArrowUp"
        ) {
          return;
        }
        event.preventDefault();
        event.stopPropagation();
        toggleInlineMenu("music");
      });
    }
    if (els.musicMenu) {
      els.musicMenu.addEventListener("click", function (event) {
        event.stopPropagation();
        var btn = event.target.closest("[data-music-track]");
        if (!btn) return;
        markAudioUserActivated();
        setMusicTrack(btn.dataset.musicTrack || "");
        closeInlineMenus("");
      });
    }
    if (els.languageMenuBtn) {
      els.languageMenuBtn.addEventListener("pointerdown", function (event) {
        event.stopPropagation();
      });
      els.languageMenuBtn.addEventListener("click", function (event) {
        event.preventDefault();
        event.stopPropagation();
        toggleInlineMenu("language");
      });
      els.languageMenuBtn.addEventListener("keydown", function (event) {
        if (
          event.key !== "Enter" &&
          event.key !== " " &&
          event.key !== "ArrowDown" &&
          event.key !== "ArrowUp"
        ) {
          return;
        }
        event.preventDefault();
        event.stopPropagation();
        toggleInlineMenu("language");
      });
    }
    if (els.languageMenu) {
      els.languageMenu.addEventListener("click", function (event) {
        event.stopPropagation();
        if (!(event.target instanceof Element)) return;
        var localeLink = event.target.closest(".view-inline-option--locale");
        if (!localeLink) return;
        event.preventDefault();
        switchLanguageInPlace(localeLink);
      });
    }
    if (els.viewControls) {
      els.viewControls.addEventListener("click", function (event) {
        if (isInlineMenuInteractionTarget(event.target)) return;
        closeInlineMenus("");
      });
    }
    document.addEventListener("click", function (event) {
      if (isInlineMenuInteractionTarget(event.target)) return;
      closeInlineMenus("");
    });
    document.addEventListener("keydown", function (event) {
      var activeModal = topOpenModal();
      if (event.key === "Tab" && activeModal) {
        trapModalFocus(event, activeModal);
        return;
      }

      if (event.key === "Escape") {
        if (activeModal) {
          event.preventDefault();
          closeModal(activeModal);
          return;
        }
        closeInlineMenus("");
      }
    });
    document.addEventListener("fullscreenchange", function () {
      refitRoomToNewWindow();
      scheduleRoomFitZoom();
      placeRoomInWindow();
      updateViewControlsAnchor();
      scheduleRoomLayoutSync();
    });
    rememberWindow();
    var handleViewportChange = function () {
      if (!isPinched()) {
        if (state.fittedWindow !== describeWindow()) {
          refitRoomToNewWindow();
        } else if (!state.zoomChosen) {
          fitRoomToWindow();
        }
      }
      updateViewControlsAnchor();
      syncInlineMenusPlacement();
      scheduleRoomLayoutSync();
    };
    if (els.questionImage) {
      els.questionImage.addEventListener("load", fitRoomToWindow);
      els.questionImage.addEventListener("error", function () {
        if (!els.questionImage.hasAttribute("src")) return;
        els.questionImage.classList.add("hidden");
        if (els.questionImageUnavailable) {
          els.questionImageUnavailable.classList.remove("hidden");
        }
        fitRoomToWindow();
      });
    }
    window.addEventListener("resize", handleViewportChange);
    window.addEventListener("orientationchange", handleViewportChange);
    if (window.visualViewport) {
      window.visualViewport.addEventListener("resize", handleViewportChange);
      window.visualViewport.addEventListener("scroll", handleViewportChange);
    }
  }

  function markAudioUserActivated() {
    if (!soundFx) return;
    soundFx.userActivated = true;
    ensureBackgroundMusicPlayback();
  }

  function warmSoundFxClips() {
    warmMedia(soundFxClipList());
  }

  function bindAudioUnlock() {
    if (els.roomShell) {
      ["pointerdown", "touchstart", "keydown"].forEach(function (eventName) {
        els.roomShell.addEventListener(eventName, warmSoundFxClips, {
          once: true,
          passive: true,
        });
      });
    }

    ["pointerdown", "touchstart", "keydown"].forEach(function (eventName) {
      window.addEventListener(
        eventName,
        function () {
          markAudioUserActivated();
        },
        { once: true, passive: true },
      );
    });
  }

  function playSoundEffect(kind) {
    if (broadcast || !soundFx || !soundFx.clips) return;
    var clip = soundFx.clips[kind];
    if (!clip) return;

    if (!soundFx.userActivated && kind === "intro") return;

    try {
      clip.pause();
      clip.currentTime = 0;
      var playback = clip.play();
      if (playback && typeof playback.catch === "function") {
        playback.catch(function () {});
      }
    } catch (_) {}
  }

  function playMatchEndSound(winnerSide) {
    var winner = String(winnerSide || "");
    var side = getYouSide();
    if (!side) return;
    if (winner === "draw") {
      if (side === "host" || side === "guest") {
        playSoundEffect("winner");
      }
      return;
    }
    if (winner !== "host" && winner !== "guest") return;

    if (winner === side) {
      playSoundEffect("winner");
      return;
    }
    playSoundEffect("gameOver");
  }

  function sanitizeName(value, fallback) {
    var clean = String(value || "")
      .replace(/[^\p{L}\p{N} ._-]+/gu, "")
      .replace(/\s+/g, " ")
      .trim();
    return (clean || fallback).slice(0, 32);
  }

  function normalizeForFilter(value) {
    var raw = String(value || "").toLowerCase();
    var spaced = raw.replace(/[^\p{L}\p{N}]+/gu, " ").replace(/\s+/g, " ").trim();
    if (!spaced) {
      return {
        spaced: "",
        compact: "",
        tokens: [],
      };
    }
    return {
      spaced: spaced,
      compact: spaced.replace(/ /g, ""),
      tokens: spaced.split(" "),
    };
  }

  function extractBadWords(payload) {
    if (!Array.isArray(payload)) return [];
    return payload
      .map(function (item) {
        if (item && typeof item === "object") return String(item.word || "");
        return String(item || "");
      })
      .map(function (word) {
        return word.trim();
      })
      .filter(Boolean);
  }

  function loadBadWords() {
    if (Array.isArray(badWordsList)) {
      return Promise.resolve(badWordsList);
    }
    if (badWordsLoading) {
      return badWordsLoading;
    }
    badWordsLoading = fetch(BAD_WORDS_ENDPOINT, {
      cache: "no-store",
      credentials: "same-origin",
    })
      .then(function (res) {
        return res && res.ok ? res.json() : null;
      })
      .then(function (data) {
        badWordsList = extractBadWords(data);
        return badWordsList;
      })
      .catch(function () {
        badWordsList = [];
        return badWordsList;
      })
      .finally(function () {
        badWordsLoading = null;
      });
    return badWordsLoading;
  }

  function containsBadWord(name) {
    if (!Array.isArray(badWordsList) || badWordsList.length === 0) return false;
    var normalized = normalizeForFilter(name);
    if (!normalized.compact) return false;

    var i;
    for (i = 0; i < badWordsList.length; i += 1) {
      var bad = normalizeForFilter(badWordsList[i]);
      if (!bad.compact) continue;
      if (bad.compact.length <= 2) {
        if (normalized.tokens.indexOf(bad.compact) !== -1) return true;
        continue;
      }
      if (normalized.compact.indexOf(bad.compact) !== -1) return true;
      if (bad.spaced && normalized.spaced.indexOf(bad.spaced) !== -1) return true;
    }

    return false;
  }

  function isNameAllowed(name) {
    if (!name) return false;
    if (!Array.isArray(badWordsList)) return true;
    return !containsBadWord(name);
  }

  async function validatePlayerName(name, target) {
    try {
      await loadBadWords();
    } catch (_) {}
    if (!isNameAllowed(name)) {
      showAlert("error", "Foydalanuvchi nomi mos emas.", target);
      return false;
    }
    return true;
  }

  function normalizeCreateMode(mode) {
    return String(mode || "").toLowerCase() === "math" ? "math" : "subject";
  }

  function normalizeMathOperations(list) {
    var input = Array.isArray(list) ? list : [];
    var normalized = [];
    var seen = new Set();
    input.forEach(function (op) {
      var value = String(op || "").trim();
      if (MATH_OPERATIONS.indexOf(value) === -1) return;
      if (seen.has(value)) return;
      seen.add(value);
      normalized.push(value);
    });
    return normalized;
  }

  function normalizeMathDifficulty(level) {
    var safe = String(level || "").toLowerCase().trim();
    return MATH_DIFFICULTIES.indexOf(safe) >= 0 ? safe : "1";
  }

  function getMathOperationsFromUi() {
    if (!els.mathOperationButtons) {
      return normalizeMathOperations(state.selectedMathOperations);
    }
    var buttons = Array.from(
      els.mathOperationButtons.querySelectorAll(".operation-btn[data-op]"),
    );
    var selected = buttons
      .filter(function (btn) {
        return btn.classList.contains("active");
      })
      .map(function (btn) {
        return String(btn.dataset.op || "");
      });
    var normalized = normalizeMathOperations(selected);
    state.selectedMathOperations = normalized.slice();
    return normalized;
  }

  function getMathDifficultyFromUi() {
    var activeBtn = null;
    if (els.mathDifficultyButtons) {
      activeBtn = els.mathDifficultyButtons.querySelector(
        "button[data-level].active",
      );
    }
    var level = activeBtn
      ? String(activeBtn.dataset.level || "")
      : state.selectedMathDifficulty;
    level = normalizeMathDifficulty(level);
    state.selectedMathDifficulty = level;
    return level;
  }

  function syncMathButtonsFromState() {
    if (els.mathOperationButtons) {
      var activeOps = normalizeMathOperations(state.selectedMathOperations);
      if (!activeOps.length) {
        activeOps = ["+"];
      }
      state.selectedMathOperations = activeOps.slice();
      var opSet = new Set(activeOps);
      Array.from(
        els.mathOperationButtons.querySelectorAll(".operation-btn[data-op]"),
      ).forEach(function (btn) {
        var op = String(btn.dataset.op || "");
        btn.classList.toggle("active", opSet.has(op));
      });
    }

    if (els.mathDifficultyButtons) {
      var level = normalizeMathDifficulty(state.selectedMathDifficulty);
      state.selectedMathDifficulty = level;
      Array.from(
        els.mathDifficultyButtons.querySelectorAll("button[data-level]"),
      ).forEach(function (btn) {
        var value = String(btn.dataset.level || "");
        btn.classList.toggle("active", value === level);
      });
    }
  }

  function applyCreateModeUi() {
    state.createMode = normalizeCreateMode(state.createMode);
    var isMath = state.createMode === "math";

    if (els.modeButtons) {
      Array.from(els.modeButtons.querySelectorAll("button[data-mode]")).forEach(
        function (btn) {
          var mode = normalizeCreateMode(btn.dataset.mode);
          btn.classList.toggle("active", mode === state.createMode);
        },
      );
    }

    if (els.subjectField) {
      els.subjectField.classList.toggle("hidden", isMath);
    }
    if (els.mathOperationsField) {
      els.mathOperationsField.classList.toggle("hidden", !isMath);
    }
    if (els.mathDifficultyField) {
      els.mathDifficultyField.classList.toggle("hidden", !isMath);
    }
    applyVisibilityUi();
  }

  function setCreateMode(mode) {
    state.createMode = normalizeCreateMode(mode);
    applyCreateModeUi();
    if (state.createMode === "subject") {
      requestHostSubjects();
    }
  }

  var BOT_DIFFICULTIES = ["easy", "medium", "hard"];
  var BOT_DIFFICULTY_LABEL_KEYS = {
    easy: "Oson",
    medium: "O'rta",
    hard: "Qiyin",
  };
  // UI slider defaults per preset so the manual-override controls always open in
  // sync with the chosen difficulty (accuracy %, reaction 0=slow..100=fast).
  var BOT_PRESET_UI = {
    easy: { accuracy: 55, reaction: 25 },
    medium: { accuracy: 75, reaction: 50 },
    hard: { accuracy: 90, reaction: 80 },
  };

  function normalizeOpponentType(value) {
    return String(value || "").toLowerCase() === "bot" ? "bot" : "human";
  }

  function normalizeBotDifficulty(value) {
    var text = String(value || "").toLowerCase().trim();
    return BOT_DIFFICULTIES.indexOf(text) >= 0 ? text : "medium";
  }

  function botReactionLabel(percent) {
    var p = clamp(percent, 0, 100);
    if (p <= 33) return translateText("Sekin");
    if (p >= 67) return translateText("Tez");
    return translateText("O'rtacha");
  }

  // Maps the reaction slider (0=slow..100=fast) to a server delay window in ms.
  function botReactionToDelays(percent) {
    var p = clamp(percent, 0, 100);
    var maxDelay = Math.round(5000 - (p / 100) * 4200); // 5000ms .. 800ms
    var minDelay = Math.round(maxDelay * 0.45);
    return { minDelayMs: minDelay, maxDelayMs: maxDelay };
  }

  function applyOpponentUi() {
    state.opponentType = normalizeOpponentType(state.opponentType);
    var isBot = state.opponentType === "bot";
    if (els.opponentButtons) {
      Array.from(
        els.opponentButtons.querySelectorAll("button[data-opponent]"),
      ).forEach(function (btn) {
        btn.classList.toggle(
          "active",
          normalizeOpponentType(btn.dataset.opponent) === state.opponentType,
        );
      });
    }
    if (els.botSettingsField) {
      els.botSettingsField.classList.toggle("hidden", !isBot);
    }
    applyVisibilityUi();
  }

  function applyBotUi() {
    state.botDifficulty = normalizeBotDifficulty(state.botDifficulty);
    if (els.botDifficultyButtons) {
      Array.from(
        els.botDifficultyButtons.querySelectorAll("button[data-bot-diff]"),
      ).forEach(function (btn) {
        btn.classList.toggle(
          "active",
          normalizeBotDifficulty(btn.dataset.botDiff) === state.botDifficulty,
        );
      });
    }
    if (els.botAdvancedPanel) {
      els.botAdvancedPanel.classList.toggle("hidden", !state.botAdvancedOpen);
    }
    if (els.botAdvancedToggle) {
      els.botAdvancedToggle.setAttribute(
        "aria-expanded",
        state.botAdvancedOpen ? "true" : "false",
      );
      els.botAdvancedToggle.classList.toggle("is-open", state.botAdvancedOpen);
    }
    if (els.botAccuracyRange) {
      els.botAccuracyRange.value = String(state.botAccuracyPercent);
    }
    if (els.botAccuracyValue) {
      els.botAccuracyValue.textContent =
        String(Math.round(state.botAccuracyPercent)) + "%";
    }
    if (els.botReactionRange) {
      els.botReactionRange.value = String(state.botReactionPercent);
    }
    if (els.botReactionValue) {
      els.botReactionValue.textContent = botReactionLabel(
        state.botReactionPercent,
      );
    }
  }

  function setOpponentType(type) {
    state.opponentType = normalizeOpponentType(type);
    applyOpponentUi();
  }

  function setBotDifficulty(diff) {
    state.botDifficulty = normalizeBotDifficulty(diff);
    var preset = BOT_PRESET_UI[state.botDifficulty] || BOT_PRESET_UI.medium;
    state.botAccuracyPercent = preset.accuracy;
    state.botReactionPercent = preset.reaction;
    applyBotUi();
  }

  function buildBotPayload() {
    var diff = normalizeBotDifficulty(state.botDifficulty);
    var diffLabel = translateText(BOT_DIFFICULTY_LABEL_KEYS[diff] || "O'rta");
    var payload = {
      difficulty: diff,
      name: translateText("Bot") + " (" + diffLabel + ")",
    };
    // Only send manual overrides when the advanced panel was opened; otherwise
    // the server applies the pure difficulty preset.
    if (state.botAdvancedOpen) {
      payload.accuracy = clamp(state.botAccuracyPercent, 20, 100) / 100;
      var delays = botReactionToDelays(state.botReactionPercent);
      payload.minDelayMs = delays.minDelayMs;
      payload.maxDelayMs = delays.maxDelayMs;
    }
    return payload;
  }

  function inviteRoomMode() {
    var mode = String(
      (state.roomState && state.roomState.mode) || "",
    ).toLowerCase();
    return mode === "math" || mode === "subject" ? mode : "";
  }

  function buildInviteUrl(token) {
    var safeToken = String(token || "").replace(/[^A-Za-z0-9_-]/g, "").slice(0, 80);
    if (!safeToken) return "";
    var base = String(cfg.mainUrl || "/game/online").trim() || "/game/online";
    var mode = inviteRoomMode();
    try {
      var u = new URL(base, window.location.origin);
      u.searchParams.set("invite", safeToken);
      if (mode) u.searchParams.set("m", mode);
      return u.toString();
    } catch (_) {
      var sep = base.indexOf("?") >= 0 ? "&" : "?";
      return (
        window.location.origin +
        base +
        sep +
        "invite=" +
        encodeURIComponent(safeToken) +
        (mode ? "&m=" + mode : "")
      );
    }
  }

  function buildRoomShareUrl(code) {
    var safeCode = String(code || "").replace(/[^0-9]/g, "").slice(0, 6);
    if (safeCode.length !== 6) return "";
    var base = String(cfg.mainUrl || "/game/online").trim() || "/game/online";
    var mode = inviteRoomMode();
    try {
      var u = new URL(base, window.location.origin);
      u.searchParams.set("code", safeCode);
      if (mode) u.searchParams.set("m", mode);
      return u.toString();
    } catch (_) {
      var sep = base.indexOf("?") >= 0 ? "&" : "?";
      return (
        window.location.origin +
        base +
        sep +
        "code=" +
        encodeURIComponent(safeCode) +
        (mode ? "&m=" + mode : "")
      );
    }
  }

  function buildWatchUrl(token) {
    var safeToken = String(token || "").replace(/[^A-Za-z0-9_-]/g, "").slice(0, 96);
    if (!safeToken) return "";
    var base = String(cfg.watchPageUrl || "").trim();
    if (!base) {
      base = String(cfg.mainUrl || "/game/online").trim() || "/game/online";
      base = base.replace(/\/+$/, "") + "/watch";
    }
    try {
      var u = new URL(base, window.location.origin);
      u.searchParams.set("token", safeToken);
      return u.toString();
    } catch (_) {
      var sep = base.indexOf("?") >= 0 ? "&" : "?";
      return window.location.origin + base + sep + "token=" + encodeURIComponent(safeToken);
    }
  }

  function clearInviteTimers() {
    if (state.inviteTickTimer) {
      clearInterval(state.inviteTickTimer);
      state.inviteTickTimer = null;
    }
    if (state.inviteRefreshTimer) {
      clearTimeout(state.inviteRefreshTimer);
      state.inviteRefreshTimer = null;
    }
  }

  function setJoinCodeLock(locked, code) {
    if (!els.joinCodeInput) return;
    if (locked) {
      els.joinCodeInput.value = String(code || "").replace(/[^0-9]/g, "").slice(0, 6);
      els.joinCodeInput.readOnly = true;
      els.joinCodeInput.classList.add("is-readonly");
    } else {
      els.joinCodeInput.readOnly = false;
      els.joinCodeInput.classList.remove("is-readonly");
      if (!state.roomCode) {
        els.joinCodeInput.value = "";
      }
    }
    if (els.openQrScannerBtn) {
      els.openQrScannerBtn.classList.toggle("hidden", !!locked);
    }
    if (locked) closeQrScannerPanel();
  }

  function setQrScannerStatus(text, kind) {
    if (!els.qrScannerStatus) return;
    els.qrScannerStatus.textContent = translateText(text);
    els.qrScannerStatus.classList.toggle("is-error", kind === "error");
    els.qrScannerStatus.classList.toggle("is-success", kind === "success");
  }

  async function getCameraPermissionState() {
    if (!navigator.permissions || typeof navigator.permissions.query !== "function") {
      return "unknown";
    }

    try {
      var status = await navigator.permissions.query({ name: "camera" });
      return status && status.state ? String(status.state) : "unknown";
    } catch (_) {
      return "unknown";
    }
  }

  function ensureJsQrLibraryLoaded() {
    return Promise.resolve(typeof window.jsQR === "function");
  }

  async function createQrDecodeEngine() {
    if (typeof window.BarcodeDetector === "function") {
      var detector = null;
      try {
        detector = new window.BarcodeDetector({ formats: ["qr_code"] });
      } catch (_) {
        try {
          detector = new window.BarcodeDetector();
        } catch (_) {}
      }
      if (detector) {
        return { mode: "barcode-detector", detector: detector };
      }
    }

    var jsQrReady = await ensureJsQrLibraryLoaded();
    if (jsQrReady && typeof window.jsQR === "function") {
      return { mode: "jsqr", detector: null };
    }

    return null;
  }

  function decodeQrWithJsQr() {
    if (typeof window.jsQR !== "function") return "";
    if (!els.qrScannerVideo) return "";

    var videoWidth = Number(els.qrScannerVideo.videoWidth || 0);
    var videoHeight = Number(els.qrScannerVideo.videoHeight || 0);
    if (videoWidth < 2 || videoHeight < 2) return "";

    if (!state.qrFrameCanvas) {
      state.qrFrameCanvas = document.createElement("canvas");
    }
    if (
      state.qrFrameCanvas.width !== videoWidth ||
      state.qrFrameCanvas.height !== videoHeight
    ) {
      state.qrFrameCanvas.width = videoWidth;
      state.qrFrameCanvas.height = videoHeight;
      state.qrFrameCtx = null;
    }
    if (!state.qrFrameCtx && state.qrFrameCanvas) {
      try {
        state.qrFrameCtx = state.qrFrameCanvas.getContext("2d", {
          willReadFrequently: true,
        });
      } catch (_) {
        state.qrFrameCtx = state.qrFrameCanvas.getContext("2d");
      }
    }
    if (!state.qrFrameCtx) return "";

    state.qrFrameCtx.drawImage(els.qrScannerVideo, 0, 0, videoWidth, videoHeight);
    var imageData = state.qrFrameCtx.getImageData(0, 0, videoWidth, videoHeight);
    var result = window.jsQR(imageData.data, videoWidth, videoHeight, {
      inversionAttempts: "attemptBoth",
    });
    return result && result.data ? String(result.data) : "";
  }

  async function requestQrCameraStream() {
    var tries = [
      {
        audio: false,
        video: {
          facingMode: { ideal: "environment" },
          width: { ideal: 1280 },
          height: { ideal: 720 },
        },
      },
      {
        audio: false,
        video: {
          facingMode: "environment",
        },
      },
      { audio: false, video: true },
    ];

    var lastError = null;
    var i;
    for (i = 0; i < tries.length; i += 1) {
      try {
        return await navigator.mediaDevices.getUserMedia(tries[i]);
      } catch (err) {
        lastError = err;
      }
    }
    throw lastError || new Error("getUserMedia failed");
  }

  function getCameraStartErrorText(err) {
    var name = String(err && err.name ? err.name : "");

    if (
      name === "NotAllowedError" ||
      name === "SecurityError" ||
      name === "PermissionDeniedError"
    ) {
      return "Kamera ruxsati rad etildi. Manzil panelidagi sayt belgisi (i/sliders) orqali Site settings -> Camera -> Allow qiling va qayta urinib ko'ring.";
    }

    if (name === "NotFoundError" || name === "DevicesNotFoundError") {
      return "Kamera qurilmasi topilmadi.";
    }

    if (name === "NotReadableError" || name === "TrackStartError") {
      return "Kamera band. Boshqa ilovani yoping va qayta urinib ko'ring.";
    }

    if (name === "OverconstrainedError") {
      return "Mos kamera parametrlari topilmadi.";
    }

    return "Kamera ochilmadi. Qayta urinib ko'ring.";
  }

  function stopMediaStreamTracks(stream) {
    if (!stream || typeof stream.getTracks !== "function") return;
    stream.getTracks().forEach(function (track) {
      try {
        track.stop();
      } catch (_) {}
    });
  }

  function closeQrScannerPanel() {
    state.qrScannerGeneration += 1;
    state.qrScannerRunning = false;
    state.qrScannerBusy = false;
    state.qrScannerMode = "";
    state.qrScannerDetector = null;
    state.qrFrameCanvas = null;
    state.qrFrameCtx = null;

    if (state.qrScannerTimer) {
      clearTimeout(state.qrScannerTimer);
      state.qrScannerTimer = null;
    }

    stopMediaStreamTracks(state.qrScannerStream);
    state.qrScannerStream = null;

    if (els.qrScannerVideo) {
      try {
        els.qrScannerVideo.pause();
      } catch (_) {}
      try {
        els.qrScannerVideo.srcObject = null;
      } catch (_) {}
    }

    if (els.qrScanPanel) {
      els.qrScanPanel.classList.add("hidden");
    }
  }

  function parseScannedPayload(rawText) {
    var raw = String(rawText || "").trim();
    if (!raw) return null;

    function cleanInviteToken(value) {
      return String(value || "").replace(/[^A-Za-z0-9_-]/g, "").slice(0, 80);
    }

    try {
      var parsed = new URL(raw, window.location.origin);
      var invite = cleanInviteToken(parsed.searchParams.get("invite"));
      if (invite) {
        return { kind: "invite", token: invite };
      }
      var codeFromQuery = String(parsed.searchParams.get("code") || "")
        .replace(/[^0-9]/g, "")
        .slice(0, 6);
      if (codeFromQuery.length === 6) {
        return { kind: "code", code: codeFromQuery };
      }
    } catch (_) {}

    var inviteMatch = raw.match(/(?:\?|&)invite=([A-Za-z0-9_-]{6,80})/i);
    if (inviteMatch && inviteMatch[1]) {
      var inviteToken = cleanInviteToken(inviteMatch[1]);
      if (inviteToken) {
        return { kind: "invite", token: inviteToken };
      }
    }

    if (/^[0-9]{6}$/.test(raw)) {
      return { kind: "code", code: raw };
    }
    var codeMatch = raw.match(/(?:^|[^0-9])([0-9]{6})(?:[^0-9]|$)/);
    if (codeMatch && codeMatch[1]) {
      return { kind: "code", code: String(codeMatch[1]) };
    }

    return null;
  }

  function applyScannedJoinData(parsed) {
    if (!parsed) return;

    if (parsed.kind === "invite" && parsed.token) {
      state.pendingInviteMeta = null;
      state.pendingInviteToken = String(parsed.token);
      setJoinCodeLock(false, "");
      showAlert("success", "Taklif havolasi topildi. Tekshirilmoqda...", els.joinAlertBox);
      resolvePendingInviteToken();
      return;
    }

    if (parsed.kind === "code" && parsed.code) {
      state.pendingInviteMeta = null;
      state.pendingInviteToken = "";
      setJoinCodeLock(false, "");
      if (els.joinCodeInput) {
        els.joinCodeInput.value = String(parsed.code || "").replace(/[^0-9]/g, "").slice(0, 6);
      }
      showAlert("success", "Room kodi skaner qilindi.", els.joinAlertBox);
      if (els.guestTeamInput) {
        try {
          els.guestTeamInput.focus();
        } catch (_) {}
      }
    }
  }

  async function runQrScannerTick() {
    if (!state.qrScannerRunning) return;
    if (state.qrScannerBusy) return;
    if (!els.qrScannerVideo) return;
    if (!state.qrScannerMode) return;
    if (els.qrScannerVideo.readyState < 2) return;

    state.qrScannerBusy = true;
    try {
      var raw = "";
      if (state.qrScannerMode === "barcode-detector" && state.qrScannerDetector) {
        var barcodes = await state.qrScannerDetector.detect(els.qrScannerVideo);
        if (Array.isArray(barcodes) && barcodes.length) {
          var i;
          for (i = 0; i < barcodes.length; i += 1) {
            if (barcodes[i] && barcodes[i].rawValue) {
              raw = String(barcodes[i].rawValue);
              break;
            }
          }
        }
      } else if (state.qrScannerMode === "jsqr") {
        raw = decodeQrWithJsQr();
      }
      if (!raw) return;

      var parsed = parseScannedPayload(raw);
      if (!parsed) {
        setQrScannerStatus("QR topildi, lekin format mos emas.", "error");
        return;
      }

      setQrScannerStatus("QR topildi.", "success");
      closeQrScannerPanel();
      applyScannedJoinData(parsed);
    } catch (_) {
      // ignore frame-level decode errors
    } finally {
      state.qrScannerBusy = false;
    }
  }

  function scheduleQrScannerTick() {
    if (!state.qrScannerRunning) return;
    if (state.qrScannerTimer) {
      clearTimeout(state.qrScannerTimer);
    }
    state.qrScannerTimer = setTimeout(function () {
      runQrScannerTick()
        .catch(function () {})
        .then(function () {
          scheduleQrScannerTick();
        });
    }, 220);
  }

  async function startQrScanner() {
    if (state.qrScannerRunning) return;
    if (!els.qrScanPanel || !els.qrScannerVideo) return;

    var generation = state.qrScannerGeneration;

    els.qrScanPanel.classList.remove("hidden");

    if (
      !window.isSecureContext ||
      !navigator.mediaDevices ||
      typeof navigator.mediaDevices.getUserMedia !== "function"
    ) {
      setQrScannerStatus("Kamera uchun HTTPS va zamonaviy brauzer kerak.", "error");
      showAlert("error", "Kamera bu qurilmada ishlamaydi.", els.joinAlertBox);
      return;
    }

    var permissionState = await getCameraPermissionState();
    if (state.qrScannerGeneration !== generation) return;
    if (permissionState === "denied") {
      setQrScannerStatus(
        "Kamera ruxsati bloklangan. Sayt sozlamasida Camera -> Allow qiling.",
        "error",
      );
      showAlert(
        "error",
        "Kamera ruxsati bloklangan. Manzil panelidagi sayt belgisi (i/sliders) orqali Camera -> Allow qiling.",
        els.joinAlertBox,
      );
      return;
    }

    setQrScannerStatus("Brauzer ruxsat so'rovini chiqarsa, 'Allow' ni bosing.");

    try {
      var stream = await requestQrCameraStream();
      var engine = await createQrDecodeEngine();

      if (state.qrScannerGeneration !== generation) {
        stopMediaStreamTracks(stream);
        return;
      }

      if (!engine) {
        stopMediaStreamTracks(stream);
        setQrScannerStatus(
          "Bu brauzerda QR avtomatik aniqlash qo'llanmaydi. Kodni qo'lda kiriting.",
          "error",
        );
        showAlert(
          "error",
          "iPhone brauzerida QR decode cheklangan bo'lishi mumkin. Kodni qo'lda kiriting yoki Safari/yangiroq brauzerni sinab ko'ring.",
          els.joinAlertBox,
        );
        closeQrScannerPanel();
        return;
      }

      state.qrScannerMode = engine.mode;
      state.qrScannerDetector = engine.detector || null;
      state.qrScannerStream = stream;
      state.qrScannerRunning = true;
      state.qrScannerBusy = false;

      els.qrScannerVideo.srcObject = stream;
      try {
        await els.qrScannerVideo.play();
      } catch (_) {}

      if (engine.mode === "jsqr") {
        setQrScannerStatus("iPhone rejimi: QR kodni kameraga yaqinroq tuting.");
      } else {
        setQrScannerStatus("QR kodni kamera oldida ushlab turing.");
      }
      scheduleQrScannerTick();
    } catch (err) {
      var errorText = getCameraStartErrorText(err);
      setQrScannerStatus(errorText, "error");
      showAlert("error", errorText, els.joinAlertBox);
    }
  }

  function renderInviteQr(url) {
    if (!els.inviteQrCanvas) return;
    var canvas = els.inviteQrCanvas;

    function drawUnavailable() {
      var failCtx = canvas.getContext("2d");
      if (!failCtx) return;
      failCtx.clearRect(0, 0, canvas.width, canvas.height);
      failCtx.fillStyle = "#f1f5f9";
      failCtx.fillRect(0, 0, canvas.width, canvas.height);
      failCtx.fillStyle = "#475569";
      failCtx.font = "600 14px Inter, sans-serif";
      failCtx.textAlign = "center";
      failCtx.fillText(
        translateText("QR yuklanmadi"),
        canvas.width / 2,
        canvas.height / 2,
      );
    }

    function tryRenderWithConstructor(targetUrl) {
      if (typeof window.QRCode !== "function") return false;
      var ctx = canvas.getContext("2d");
      if (!ctx) return false;

      var holder = document.createElement("div");
      holder.style.cssText =
        "position:fixed;left:-9999px;top:-9999px;width:240px;height:240px;overflow:hidden;";
      document.body.appendChild(holder);

      try {
        var opts = {
          text: String(targetUrl || ""),
          width: 240,
          height: 240,
          colorDark: "#0f172a",
          colorLight: "#ffffff",
        };
        if (window.QRCode.CorrectLevel && window.QRCode.CorrectLevel.M != null) {
          opts.correctLevel = window.QRCode.CorrectLevel.M;
        }
        new window.QRCode(holder, opts);
      } catch (_) {
        holder.remove();
        return false;
      }

      var sourceCanvas = holder.querySelector("canvas");
      if (sourceCanvas) {
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(sourceCanvas, 0, 0, canvas.width, canvas.height);
        holder.remove();
        return true;
      }

      var sourceImg = holder.querySelector("img");
      if (sourceImg && sourceImg.src) {
        var img = new Image();
        img.onload = function () {
          try {
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
          } catch (_) {}
          holder.remove();
        };
        img.onerror = function () {
          holder.remove();
          drawUnavailable();
        };
        img.src = sourceImg.src;
        return true;
      }

      holder.remove();
      return false;
    }

    function tryRenderNow(targetUrl) {
      if (window.QRCode && typeof window.QRCode.toCanvas === "function") {
        window.QRCode.toCanvas(
          canvas,
          String(targetUrl || ""),
          {
            width: 240,
            margin: 1,
            color: { dark: "#0f172a", light: "#ffffff" },
            errorCorrectionLevel: "M",
          },
          function (err) {
            if (err) {
              if (!tryRenderWithConstructor(targetUrl)) {
                drawUnavailable();
              }
            }
          },
        );
        return true;
      }
      return tryRenderWithConstructor(targetUrl);
    }

    function ensureQrLibraryLoaded() {
      return Promise.resolve(!!window.QRCode);
    }

    if (tryRenderNow(url)) return;
    ensureQrLibraryLoaded().then(function (ok) {
      if (!ok || !tryRenderNow(url)) {
        drawUnavailable();
      }
    });
    return;
  }

  function updateInviteCountdown() {
    if (!els.inviteQrExpire) return;
    if (!state.inviteData || !state.inviteData.url) {
      els.inviteQrExpire.textContent = translateText(
        "QR kodni yaratish uchun tugmani bosing.",
      );
      return;
    }
    if (state.inviteData.oneTime) {
      els.inviteQrExpire.textContent = translateText(
        "Bu bir martalik havola room yopilguncha yoki foydalanguncha ishlaydi.",
      );
      return;
    }
    if (!state.inviteData.expiresAt) {
      els.inviteQrExpire.textContent = translateText("Taklif havolasi tayyor.");
      return;
    }
    var remainMs = Math.max(0, Number(state.inviteData.expiresAt) - Date.now());
    var sec = Math.ceil(remainMs / 1000);
    if (sec <= 0) {
      els.inviteQrExpire.textContent = translateText(
        "Havola muddati tugadi. QR ni qayta oching.",
      );
      return;
    }
    els.inviteQrExpire.textContent = translateText(
      "Havola :seconds soniya amal qiladi (1 marta).",
      { seconds: sec },
    );
  }

  function setInviteData(invitePayload) {
    clearInviteTimers();
    state.inviteData = invitePayload || null;

    if (els.inviteLinkInput) {
      els.inviteLinkInput.value =
        state.inviteData && state.inviteData.url ? state.inviteData.url : "";
    }

    if (state.inviteData && state.inviteData.url) {
      renderInviteQr(state.inviteData.url);
      updateInviteCountdown();
      if (!state.inviteData.oneTime) {
        state.inviteTickTimer = setInterval(updateInviteCountdown, 1000);
      }
    } else {
      updateInviteCountdown();
    }
  }

  function clearInviteData() {
    clearInviteTimers();
    state.inviteData = null;
    if (els.inviteLinkInput) els.inviteLinkInput.value = "";
    updateInviteCountdown();
  }

  function canHostCreateInvite() {
    var room = state.roomState;
    if (!room || !state.roomCode) return false;
    if (getYouSide() !== "host") return false;
    if (room.status !== "waiting" && room.status !== "ready") return false;
    var guest = room.players && room.players.guest ? room.players.guest : null;
    if (guest && guest.connected) return false;
    return true;
  }

  function canPlayerCreateWatchLink() {
    var room = state.roomState;
    if (!room || !state.roomCode) return false;
    if (!isPlayerSide(getYouSide())) return false;
    return room.status !== "finished";
  }

  function canUseRoomCodeTools() {
    var room = state.roomState;
    if (!room || !state.roomCode) return false;
    if (!isPlayerSide(getYouSide())) return false;
    return room.status === "waiting" || room.status === "ready";
  }

  function updateInviteButtons() {
    var canInvite = canHostCreateInvite();
    var canCopy = canUseRoomCodeTools();
    var canWatch = canPlayerCreateWatchLink();
    if (els.qrCodeBtn) els.qrCodeBtn.disabled = !canInvite;
    if (els.shareInviteBtn) els.shareInviteBtn.disabled = !canInvite;
    if (els.spectatorLinkBtn) els.spectatorLinkBtn.disabled = !canWatch;
    if (els.spectatorLinkBtn && !canWatch) {
      els.spectatorLinkBtn.classList.remove("copied");
      setIconOnly(els.spectatorLinkBtn, "eye");
    }
    if (els.copyCodeBtn) {
      els.copyCodeBtn.disabled = !canCopy;
      if (!canCopy) {
        els.copyCodeBtn.classList.remove("copied");
      }
    }
  }

  function requestInviteToken(forceOpenModal) {
    if (!state.socket || !state.socket.connected || !canHostCreateInvite()) {
      if (forceOpenModal) showAlert("error", "Hozircha havola yaratib bo'lmaydi.");
      return;
    }

    state.socket.emit("room:invite:create", {}, function (res) {
      if (!res || !res.ok || !res.token) {
        if (forceOpenModal) showAlert("error", "Taklif havolasi yaratilmagan.");
        return;
      }
      var inviteUrl = buildInviteUrl(res.token);
      setInviteData({
        token: String(res.token),
        code: String(res.code || state.roomCode || ""),
        expiresAt: Number(res.expiresAt || 0),
        oneTime: !!res.oneTime,
        url: inviteUrl,
      });
      if (forceOpenModal) {
        openModal(els.inviteQrModal);
      }
    });
  }

  function syncInviteLifecycle() {
    updateInviteButtons();
    if (!canHostCreateInvite()) {
      clearInviteData();
      if (els.inviteQrModal && !els.inviteQrModal.classList.contains("hidden")) {
        closeModal(els.inviteQrModal);
      }
      return;
    }
    if (
      state.inviteData &&
      state.inviteData.expiresAt &&
      Number(state.inviteData.expiresAt) <= Date.now()
    ) {
      clearInviteData();
    }
  }

  async function copyInviteLink() {
    var link = state.inviteData && state.inviteData.url ? state.inviteData.url : "";
    if (!link) {
      showAlert("error", "Avval QR kodni yarating.");
      return;
    }
    try {
      await navigator.clipboard.writeText(link);
      if (els.copyInviteLinkBtn) {
        els.copyInviteLinkBtn.classList.add("copied");
        setIconOnly(els.copyInviteLinkBtn, "check");
        setTimeout(function () {
          if (!els.copyInviteLinkBtn) return;
          els.copyInviteLinkBtn.classList.remove("copied");
          setIconOnly(els.copyInviteLinkBtn, "copy");
        }, 1800);
      }
    } catch (_) {
      showAlert("error", "Havola nusxalanmadi.");
    }
  }

  async function shareInviteLink() {
    if (!canHostCreateInvite()) {
      showAlert("error", "Hozircha ulashib bo'lmaydi.");
      return;
    }
    var shareUrl = buildRoomShareUrl(state.roomCode);
    if (!shareUrl) {
      showAlert("error", "Room kodi topilmadi.");
      return;
    }
    try {
      if (navigator.share) {
        await navigator.share({
          title: translateText("Online arqon tortish"),
          text: translateText("Roomga qo'shiling"),
          url: shareUrl,
        });
      } else {
        await navigator.clipboard.writeText(shareUrl);
      }
    } catch (_) {}
  }

  function requestWatchToken(onDone) {
    var done = typeof onDone === "function" ? onDone : function () {};
    if (!state.socket || !state.socket.connected || !canPlayerCreateWatchLink()) {
      done(null, "Tomosha havolasi yaratib bo'lmaydi.");
      return;
    }

    state.socket.emit("room:watch:create", {}, function (res) {
      if (!res || !res.ok || !res.token) {
        done(null, (res && res.error) || "Tomosha havolasi yaratilmagan.");
        return;
      }
      var watchUrl = buildWatchUrl(res.token);
      state.pendingWatchMeta = {
        token: String(res.token || ""),
        code: String(res.code || state.roomCode || ""),
        expiresAt: Number(res.expiresAt || 0),
        url: watchUrl,
      };
      done(state.pendingWatchMeta, "");
    });
  }

  async function shareWatchLink() {
    requestWatchToken(async function (watchMeta, errorText) {
      if (!watchMeta || !watchMeta.url) {
        showAlert("error", errorText || "Tomosha havolasi yaratilmagan.");
        return;
      }

      var shared = false;
      try {
        if (navigator.share) {
          await navigator.share({
            title: translateText("Online o'yinni tomosha qilish"),
            text: translateText("Live o'yinni tomosha qiling"),
            url: watchMeta.url,
          });
          shared = true;
        }
      } catch (_) {}

      if (!shared) {
        try {
          await navigator.clipboard.writeText(watchMeta.url);
          shared = true;
        } catch (_) {}
      }

      if (!shared) {
        showAlert("error", "Tomosha havolasi nusxalanmadi.");
        return;
      }

      if (els.spectatorLinkBtn) {
        els.spectatorLinkBtn.classList.add("copied");
        setIconOnly(els.spectatorLinkBtn, "check");
        setTimeout(function () {
          if (!els.spectatorLinkBtn) return;
          els.spectatorLinkBtn.classList.remove("copied");
          setIconOnly(els.spectatorLinkBtn, "eye");
        }, 1800);
      }
      showAlert("success", "Tomosha havolasi tayyor.");
    });
  }

  function consumeInviteParamFromUrl() {
    try {
      var nextUrl = new URL(window.location.href);
      if (!nextUrl.searchParams.has("invite")) return false;
      nextUrl.searchParams.delete("invite");
      nextUrl.searchParams.delete("m");
      var clean = nextUrl.pathname + nextUrl.search + nextUrl.hash;
      window.history.replaceState({}, "", clean);
      return true;
    } catch (_) {
      return false;
    }
  }

  function consumeShareCodeParamFromUrl() {
    try {
      var nextUrl = new URL(window.location.href);
      var changed = false;
      if (nextUrl.searchParams.has("code")) {
        nextUrl.searchParams.delete("code");
        changed = true;
      }
      if (nextUrl.searchParams.has("room")) {
        nextUrl.searchParams.delete("room");
        changed = true;
      }
      if (changed) nextUrl.searchParams.delete("m");
      if (!changed) return false;
      var clean = nextUrl.pathname + nextUrl.search + nextUrl.hash;
      window.history.replaceState({}, "", clean);
      return true;
    } catch (_) {
      return false;
    }
  }

  function resolvePendingWatchToken() {
    if (!state.spectatorMode) return;
    if (!state.socket || !state.socket.connected) return;
    if (state.joiningWatch) return;

    var token = String(state.pendingWatchToken || "").replace(/[^A-Za-z0-9_-]/g, "").slice(0, 96);
    if (!token) {
      redirectToMainWithFlashError("Tomosha tokeni topilmadi.");
      return;
    }

    state.joiningWatch = true;
    state.socket.emit("room:watch:join", { token: token }, function (res) {
      state.joiningWatch = false;
      if (!res || !res.ok || !res.code) {
        var errorText =
          (res && res.error) || "Tomosha havolasi yaroqsiz yoki muddati tugagan.";
        redirectToMainWithFlashError(errorText);
        return;
      }

      setYouSide("spectator");
      setRoomCode(res.code || "");
      handleRoomState(res.state || null);
      renderQuestion(null);
      showRoom();
      showAlert("", "");
    });
  }

  function resolvePendingInviteToken() {
    var token = String(state.pendingInviteToken || "").trim();
    if (!token) return;
    if (!state.socket || !state.socket.connected) return;

    state.socket.emit("invite:resolve", { token: token }, function (res) {
      var hadInviteParam = false;
      try {
        hadInviteParam = new URL(window.location.href).searchParams.has("invite");
      } catch (_) {}

      if (!res || !res.ok || !res.code) {
        state.pendingInviteToken = "";
        state.pendingInviteMeta = null;
        setJoinCodeLock(false, "");
        consumeInviteParamFromUrl();
        if (hadInviteParam) {
          redirectToMain(cfg.mainUrl || "/game/online");
          return;
        }
        showAlert(
          "error",
          "Taklif havolasi yaroqsiz yoki muddati tugagan.",
          els.joinAlertBox,
        );
        return;
      }

      state.pendingInviteMeta = {
        token: String(res.token || token),
        code: String(res.code || ""),
        expiresAt: Number(res.expiresAt || 0),
      };
      state.pendingInviteToken = "";
      consumeInviteParamFromUrl();

      setJoinCodeLock(true, state.pendingInviteMeta.code);
      showAlert("", "", els.joinAlertBox);
      closeQrScannerPanel();
      setQrScannerStatus("QR kodni kamera oldida ushlab turing");
      openModal(els.joinModal);
      if (els.guestTeamInput) {
        setTimeout(function () {
          try {
            els.guestTeamInput.focus();
          } catch (_) {}
        }, 0);
      }
    });
  }

  function resolvePendingShareCode() {
    if (state.spectatorMode) return;
    if (state.pendingInviteToken) return;
    if (!state.socket || !state.socket.connected) return;
    if (state.resolvingShareCode) return;

    var code = String(state.pendingShareCode || "")
      .replace(/[^0-9]/g, "")
      .slice(0, 6);
    if (!code || code.length !== 6) {
      state.pendingShareCode = "";
      return;
    }

    state.resolvingShareCode = true;
    state.socket.emit("room:resolve", { code: code }, function (res) {
      state.resolvingShareCode = false;
      var latestCode = String(state.pendingShareCode || "")
        .replace(/[^0-9]/g, "")
        .slice(0, 6);
      if (latestCode !== code) return;
      state.pendingShareCode = "";

      if (!res || !res.ok || !res.code) {
        var errorText = (res && res.error) || "Room havolasi yaroqsiz.";
        setJoinCodeLock(false, "");
        showAlert("error", errorText);
        showAlert("error", errorText, els.joinAlertBox);
        return;
      }

      setJoinCodeLock(true, res.code);
      showAlert("", "");
      showAlert("success", "Room havolasi topildi.", els.joinAlertBox);
      closeQrScannerPanel();
      setQrScannerStatus("QR kodni kamera oldida ushlab turing");
      openModal(els.joinModal);
      if (els.guestTeamInput) {
        setTimeout(function () {
          try {
            els.guestTeamInput.focus();
          } catch (_) {}
        }, 0);
      }
    });
  }

  function extractShareCodeFromUrl() {
    try {
      var current = new URL(window.location.href);
      var rawCode = String(
        current.searchParams.get("code") || current.searchParams.get("room") || "",
      );
      var safeCode = rawCode.replace(/[^0-9]/g, "").slice(0, 6);
      return safeCode.length === 6 ? safeCode : "";
    } catch (_) {
      return "";
    }
  }

  function applyPendingShareCodeFromUrl() {
    var shareCode = extractShareCodeFromUrl();
    if (!shareCode) return;
    consumeShareCodeParamFromUrl();

    state.pendingInviteMeta = null;
    state.pendingInviteToken = "";
    state.pendingShareCode = shareCode;
    setJoinCodeLock(false, "");
    showAlert("success", "Room havolasi tekshirilmoqda...");
    resolvePendingShareCode();
  }

  function showAlert(type, message, target) {
    var box = target || els.alertBox;
    if (!box) return;
    var text = translateText(message).trim();
    if (!text) {
      box.hidden = true;
      box.className = "alert-box";
      box.textContent = "";
      return;
    }
    box.hidden = false;
    box.className = "alert-box " + (type === "success" ? "success" : "error");
    box.textContent = text;
    if (!target) {
      window.dispatchEvent(
        new CustomEvent("toast", {
          detail: {
            type: type === "success" ? "success" : "error",
            message: text,
          },
        }),
      );
    }
  }

  function setConnectionState(stateValue, note) {
    if (!els.connectionPill) return;

    var nextState = "offline";
    if (typeof stateValue === "string") {
      nextState = String(stateValue).toLowerCase().trim();
    } else if (stateValue) {
      nextState = "online";
    }
    if (
      nextState !== "online" &&
      nextState !== "offline" &&
      nextState !== "connecting"
    ) {
      nextState = "offline";
    }

    els.connectionPill.classList.remove(
      "is-online",
      "is-offline",
      "is-connecting",
    );
    els.connectionPill.classList.add("is-" + nextState);
    els.connectionPill.setAttribute("data-state", nextState);

    var statusText = translateText("Ulanmagan");
    if (nextState === "online") {
      statusText = translateText("Ulangan");
    } else if (nextState === "connecting") {
      statusText = translateText("Ulanmoqda...");
    }

    var extraNote = translateText(note).trim();
    if (extraNote) {
      statusText += ". " + extraNote;
    }

    els.connectionPill.setAttribute("aria-label", statusText);
    els.connectionPill.setAttribute("title", statusText);
  }

  function normalizeSide(side) {
    var safe = String(side || "").toLowerCase().trim();
    if (safe === "host" || safe === "guest" || safe === "spectator") return safe;
    return "";
  }

  function setYouSide(side) {
    var safe = normalizeSide(side);
    state.youSide = safe;
    if (safe !== "spectator") {
      state.spectatorFeedbackHoldUntil = 0;
    }
    if (safe) {
      state.lastKnownSide = safe;
    } else if (!state.roomCode) {
      state.lastKnownSide = "";
    }
    if (safe !== "spectator") {
      setSpectatorFeedbackTag("", "neutral");
    }
    refreshSpectatorAnswerPills();
    updateSpectatorCardSelectionUi();
    persistRoomSession();
    return safe;
  }

  function getYouSide() {
    var live = normalizeSide(state.youSide);
    if (live) return live;
    if (!state.roomCode) return "";
    return normalizeSide(state.lastKnownSide);
  }

  function isPlayerSide(side) {
    var safe = normalizeSide(side);
    return safe === "host" || safe === "guest";
  }

  function setRoomCode(code) {
    var safeCode = String(code || "")
      .replace(/[^0-9]/g, "")
      .slice(0, 6);
    state.roomCode = safeCode;
    if (state.socket) {
      var useHint = safeCode;
      if (state.spectatorMode || getYouSide() === "spectator") {
        useHint = "";
      }
      var currentAuth =
        state.socket.auth && typeof state.socket.auth === "object"
          ? state.socket.auth
          : {};
      currentAuth.token = state.token;
      currentAuth.roomCode = useHint;
      state.socket.auth = currentAuth;
    }
    persistRoomSession();
    return safeCode;
  }

  function formatTime(sec) {
    var safe = Math.max(0, Number(sec || 0));
    var m = Math.floor(safe / 60);
    var s = safe % 60;
    return String(m).padStart(2, "0") + ":" + String(s).padStart(2, "0");
  }

  function isInfiniteTimerRoom(room) {
    return !!room && Number(room.timeLimitSec || 0) === 0;
  }

  function formatRoomTimer(room, sec) {
    return isInfiniteTimerRoom(room) ? "\u221e" : formatTime(sec);
  }

  function getRoomWaitRemainingSec(room) {
    if (broadcast || !room) return 0;
    var status = String(room.status || "");
    if (status !== "waiting" && status !== "ready") return 0;

    var deadlineAt = Number(room.waitDeadlineAt || 0);
    if (Number.isFinite(deadlineAt) && deadlineAt > 0) {
      return Math.max(0, Math.ceil((deadlineAt - Date.now()) / 1000));
    }

    var fallback = Number(room.waitRemainingSec || 0);
    if (!Number.isFinite(fallback) || fallback <= 0) return 0;
    return Math.max(0, Math.ceil(fallback));
  }

  function withRoomWaitCountdown(text, room) {
    // The live wait countdown is surfaced in a single place — the top room
    // timer (els.timeValue). Secondary status labels (arena, idle pill,
    // question waiting, status pill) stay plain to avoid the "five timers"
    // clutter, so this helper intentionally omits the "(mm:ss)" suffix.
    return translateText(text);
  }

  function getArenaWaitingText(room) {
    if (!room) return "Raqib kutilmoqda";
    if (room.status === "ready") {
      if (getYouSide() === "host") {
        return withRoomWaitCountdown("Raqib tayyor", room);
      }
      return withRoomWaitCountdown("Owner o'yin boshlashini kuting", room);
    }
    if (hasGuest()) {
      return withRoomWaitCountdown("O'yin boshlanishini kuting", room);
    }
    return withRoomWaitCountdown("Raqib kutilmoqda", room);
  }

  function getQuestionWaitingText(room) {
    // The question panel only talks about questions; the "wait for the
    // owner/opponent" messaging lives on the arena (getArenaWaitingText).
    if (!room) return "Savollar kutilmoqda...";
    if (room.status === "ready" && getYouSide() === "host") {
      return withRoomWaitCountdown("Savollar tayyor", room);
    }
    return withRoomWaitCountdown("Savollar kutilmoqda...", room);
  }

  function clearRoomWaitCountdownTimer() {
    if (state.roomWaitCountdownTimer) {
      clearInterval(state.roomWaitCountdownTimer);
      state.roomWaitCountdownTimer = null;
    }
  }

  function refreshRoomWaitCountdownUi() {
    var room = state.roomState;
    if (!room) return;
    var waitSec = getRoomWaitRemainingSec(room);
    if (waitSec <= 0) {
      if (
        (room.status === "waiting" || room.status === "ready") &&
        !state.redirectingToMain
      ) {
        redirectToMain(cfg.mainUrl || "/game/online");
      }
      return;
    }

    if (els.timeValue) {
      els.timeValue.textContent = formatTime(waitSec);
    }
    if (els.stateValue) {
      els.stateValue.textContent = humanStatus(room.status);
    }

    if (room.status === "waiting" || room.status === "ready") {
      setArenaStatus(getArenaWaitingText(room));
      if (!state.currentQuestion) {
        showWaitingState(getQuestionWaitingText(room));
      }
      syncArenaIdleState();
    }
  }

  function syncRoomWaitCountdownTimer() {
    var room = state.roomState;
    var waitSec = getRoomWaitRemainingSec(room);
    var shouldRun = !!room && waitSec > 0;

    if (!shouldRun) {
      clearRoomWaitCountdownTimer();
      return;
    }

    refreshRoomWaitCountdownUi();
    if (state.roomWaitCountdownTimer) return;

    state.roomWaitCountdownTimer = setInterval(function () {
      var liveRoom = state.roomState;
      var liveWait = getRoomWaitRemainingSec(liveRoom);
      if (!liveRoom || liveWait <= 0) {
        clearRoomWaitCountdownTimer();
        return;
      }
      refreshRoomWaitCountdownUi();
    }, 1000);
  }

  function humanStatus(status) {
    var map = {
      waiting: "Kutilmoqda",
      ready: "Tayyor",
      active: "Jarayonda",
      paused: "Pauza",
      finished: "Yakunlandi",
    };
    return translateText(map[String(status || "waiting")] || "Kutilmoqda");
  }

  var modalReturnFocus = new WeakMap();

  function modalFocusableElements(modal) {
    if (!(modal instanceof HTMLElement)) return [];
    var dialog = modal.querySelector('[role="dialog"]');
    if (!(dialog instanceof HTMLElement)) return [];

    return Array.from(dialog.querySelectorAll(
      'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
    )).filter(function (element) {
      return element instanceof HTMLElement && !element.closest('[hidden], [inert]');
    });
  }

  function topOpenModal() {
    return [els.leaveConfirmModal, els.reportModal, els.inviteQrModal, els.joinModal, els.createModal].find(function (modal) {
      return modal instanceof HTMLElement && !modal.classList.contains("hidden");
    }) || null;
  }

  function syncModalBodyLock() {
    if (!document.body) return;
    document.body.classList.toggle("gm-modal-open", Boolean(topOpenModal()));
  }

  function trapModalFocus(event, modal) {
    var dialog = modal && modal.querySelector('[role="dialog"]');
    if (!(dialog instanceof HTMLElement)) return;

    var focusable = modalFocusableElements(modal);
    if (focusable.length === 0) {
      event.preventDefault();
      dialog.focus({ preventScroll: true });
      return;
    }

    var first = focusable[0];
    var last = focusable[focusable.length - 1];
    var active = document.activeElement;

    if (event.shiftKey && (active === first || !dialog.contains(active))) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && (active === last || !dialog.contains(active))) {
      event.preventDefault();
      first.focus();
    }
  }

  function openModal(modal) {
    if (!(modal instanceof HTMLElement) || !modal.classList.contains("hidden")) return;

    modalReturnFocus.set(modal, document.activeElement instanceof HTMLElement ? document.activeElement : null);
    modal.classList.remove("hidden");
    modal.setAttribute("aria-hidden", "false");
    modal.removeAttribute("inert");
    syncModalBodyLock();

    window.requestAnimationFrame(function () {
      var dialog = modal.querySelector('[role="dialog"]');
      var target = modalFocusableElements(modal)[0] || dialog;
      if (target instanceof HTMLElement) target.focus({ preventScroll: true });
    });
  }

  function firstWinnerAction() {
    return els.winnerModal.querySelector(
      ".game-result__action:not([hidden]):not([disabled])",
    );
  }

  function modalReturnTarget(opener) {
    var fromWindow = opener && els.winnerModal.contains(opener);
    if (winnerWindow?.isOpen) {
      return fromWindow && !opener.hidden && !opener.disabled
        ? opener
        : firstWinnerAction();
    }
    return fromWindow ? els.reportBtn : opener;
  }

  function closeModal(modal) {
    var wasOpen = modal instanceof HTMLElement && !modal.classList.contains("hidden");
    if (modal instanceof HTMLElement) {
      // Blur any focused element still inside the modal before marking it
      // aria-hidden/inert; Chrome warns when hiding an ancestor of the active
      // element. The return-focus logic below restores focus to the opener.
      if (
        document.activeElement instanceof HTMLElement &&
        modal.contains(document.activeElement)
      ) {
        document.activeElement.blur();
      }
      modal.classList.add("hidden");
      modal.setAttribute("aria-hidden", "true");
      modal.setAttribute("inert", "");
    }
    if (modal === els.joinModal) {
      closeQrScannerPanel();
    }

    syncModalBodyLock();

    if (wasOpen) {
      var returnFocus = modalReturnTarget(modalReturnFocus.get(modal));
      modalReturnFocus.delete(modal);
      if (winnerWindow?.isOpen) {
        returnFocus?.focus({ preventScroll: true });
        return;
      }
      if (returnFocus instanceof HTMLElement && document.contains(returnFocus)) {
        window.requestAnimationFrame(function () {
          returnFocus.focus({ preventScroll: true });
        });
      }
    }
  }

  function setRoomFocusMode(active) {
    if (!document.body) return;
    document.body.classList.toggle("online-room-focus", !!active);
  }

  function showLobby() {
    setRoomFocusMode(false);
    if (els.lobbyShell) els.lobbyShell.classList.remove("hidden");
    if (els.roomShell) els.roomShell.classList.add("hidden");
    setSettingsOpen(false);
    if (els.viewControls) els.viewControls.classList.add("hidden");
    closeInlineMenus("");
    clearRoomWaitCountdownTimer();
    pauseBackgroundMusic(true);
    removeWinnerOverlay();
    updateVoiceControls();
    subscribeLobby();
    scheduleRoomLayoutSync();
  }

  function applyTeamTint() {
    var qCard = document.querySelector(".question-card");
    if (!qCard) return;
    var side = getYouSide();
    qCard.classList.remove("is-host-side", "is-guest-side");
    if (side === "host") qCard.classList.add("is-host-side");
    else if (side === "guest") qCard.classList.add("is-guest-side");
  }

  function showRoom() {
    var entering = !isRoomShown();
    setRoomFocusMode(true);
    unsubscribeLobby();
    if (els.lobbyShell) els.lobbyShell.classList.add("hidden");
    if (els.roomShell) els.roomShell.classList.remove("hidden");
    if (els.viewControls && els.viewControls.classList.contains("hidden")) {
      els.viewControls.classList.remove("hidden");
      setSettingsOpen(!state.viewControlsCollapsed);
    }
    updateViewControlsAnchor();
    setTimeout(updateViewControlsAnchor, 0);
    closeModal(els.createModal);
    closeModal(els.joinModal);
    applyTeamTint();
    ensureBackgroundMusicPlayback();
    updateVoiceControls();
    persistRoomSession();
    scheduleRoomLayoutSync();
    // Auto-fit the stage to the viewport on room entry (create or join) so the
    // room is centered and sized to the largest zoom that fits — no manual
    // zooming, no content drifting to one side.
    if (entering) {
      state.fittedPhase = "";
      state.zoomChosen = false;
      state.matchQuestionShown = false;
      scheduleRoomFitZoom();
    }
  }

  function showBroadcastRoom() {
    setRoomFocusMode(true);
    els.lobbyShell.classList.add("hidden");
    els.roomShell.classList.remove("hidden");
    ensureBackgroundMusicPlayback();
  }

  function resetRoomState() {
    disableVoice(false);
    setRoomCode("");
    setYouSide("");
    clearRoomSession();
    state.roomState = null;
    state.lastRoomStatus = "";
    state.currentQuestion = null;
    state.pendingQuestion = null;
    state.awaitingAnswer = false;
    state.answerRevealUntil = 0;
    state.questionExhausted = false;
    state.closingFinishedRoom = false;
    state.lastFinishedSignature = "";
    state.lastGuestJoinCueKey = "";
    state.resumePending = false;
    state.syncInFlight = false;
    state.lastSyncAt = 0;
    clearQuestionSyncTimer();
    clearRoomWaitCountdownTimer();
    closeQrScannerPanel();
    clearInviteData();
    closeModal(els.inviteQrModal);
    closeInlineMenus("");
    removeWinnerOverlay();
    disarmPlayerFullscreenGesture();
    pauseBackgroundMusic(true);
    if (els.arenaBoard) {
      els.arenaBoard.style.setProperty("--arena-rope-offset", "0px");
    }
    if (els.spectatorCountValue) els.spectatorCountValue.textContent = "0";
    if (els.spectatorBadge) els.spectatorBadge.classList.add("hidden");
    setResultTag("", "neutral");
    setSpectatorFeedbackTag("", "neutral");
    if (state.answerRevealTimer) {
      clearTimeout(state.answerRevealTimer);
      state.answerRevealTimer = null;
    }
    resetSpectatorQuestionState();
    updateSpectatorCardSelectionUi();
    scheduleRoomLayoutSync();
  }

  function redirectToMain(targetUrl) {
    if (state.redirectingToMain) return;
    state.redirectingToMain = true;
    var destination = String(targetUrl || cfg.mainUrl || "/game/online").trim();
    window.location.href = destination || "/game/online";
  }

  // The realtime server still emits the legacy "/game/online" constant, which is
  // not the real localized page. Trust a server-provided URL only when it is a
  // safe same-origin destination; otherwise fall back to the localized
  // cfg.mainUrl the blade always sets.
  function resolveMainRedirectUrl(serverUrl) {
    var url = String(serverUrl || "").trim();
    if (!url || url === "/game/online") {
      return cfg.mainUrl;
    }
    try {
      var parsed = new URL(url, window.location.origin);
      if (parsed.origin !== window.location.origin) {
        return cfg.mainUrl;
      }
      return url;
    } catch (_) {
      return cfg.mainUrl;
    }
  }

  var FLASH_ERROR_STORAGE_KEY = "edugames:game-online:flash-error";

  function cleanFlashMessage(message) {
    var clean = String(message || "")
      .replace(/[\r\n\t]+/g, " ")
      .replace(/\s+/g, " ")
      .trim();
    if (!clean) clean = "Room yopildi.";
    if (clean.length > 220) clean = clean.slice(0, 220);
    return clean;
  }

  // Dispatches to the global toast store (resources/js/app.js listens for the
  // "toast" window event). Alpine may still be booting when the game first
  // loads, so retry briefly until the store is available before giving up.
  function emitGameToast(type, message, attempt) {
    var text = translateText(cleanFlashMessage(message));
    var tries = Number(attempt || 0);
    var store =
      window.Alpine && typeof window.Alpine.store === "function"
        ? window.Alpine.store("toasts")
        : null;

    if (store) {
      try {
        window.dispatchEvent(
          new CustomEvent("toast", {
            detail: { type: type || "danger", message: text },
          }),
        );
      } catch (_) {}
      return;
    }

    if (tries >= 20) return; // ~2s of retries, then give up silently.
    window.setTimeout(function () {
      emitGameToast(type, message, tries + 1);
    }, 100);
  }

  function cleanMainUrl() {
    var mainUrl = String(cfg.mainUrl || "/game/online").trim() || "/game/online";
    try {
      var parsed = new URL(mainUrl, window.location.origin);
      parsed.searchParams.delete("flash_error");
      if (parsed.origin === window.location.origin) {
        return parsed.pathname + parsed.search + parsed.hash;
      }
      return parsed.toString();
    } catch (_) {
      return mainUrl;
    }
  }

  function redirectToMainWithFlashError(message) {
    // Surface errors through the global toast system instead of an ugly
    // "?flash_error=..." query string. Stash the message in sessionStorage so
    // it survives the full-page redirect, then consume it on the next load.
    var stashed = false;
    try {
      window.sessionStorage.setItem(
        FLASH_ERROR_STORAGE_KEY,
        cleanFlashMessage(message),
      );
      stashed = true;
    } catch (_) {}

    if (!stashed) {
      // sessionStorage unavailable — show the toast in-place before leaving.
      emitGameToast("danger", message);
    }
    redirectToMain(cleanMainUrl());
  }

  function consumePendingFlashError() {
    // 1) sessionStorage handoff from an in-app redirect.
    try {
      var stored = window.sessionStorage.getItem(FLASH_ERROR_STORAGE_KEY);
      if (stored) {
        window.sessionStorage.removeItem(FLASH_ERROR_STORAGE_KEY);
        emitGameToast("danger", stored);
      }
    } catch (_) {}

    // 2) Legacy "?flash_error=" query param (bookmarks / older links). Convert
    //    to a toast and strip it so the raw message never lingers in the URL.
    try {
      var current = new URL(window.location.href);
      var legacy = current.searchParams.get("flash_error");
      if (legacy) {
        current.searchParams.delete("flash_error");
        var nextUrl = current.pathname + current.search + current.hash;
        if (typeof window.history.replaceState === "function") {
          window.history.replaceState({}, "", nextUrl);
        }
        emitGameToast("danger", legacy);
      }
    } catch (_) {}
  }

  function isGuestLeftRematchError(errorText) {
    var safe = String(errorText || "").toLowerCase();
    return (
      safe.indexOf("2-o'yinchi roomdan chiqib ketgan") !== -1 ||
      safe.indexOf("2-o'yinchi roomdan chiqib ketdi") !== -1
    );
  }

  function syncUrlToMainWithoutReload(targetUrl) {
    var destination = String(targetUrl || cfg.mainUrl || "/game/online").trim();
    if (!destination) destination = "/game/online";
    try {
      var parsed = new URL(destination, window.location.origin);
      if (parsed.origin !== window.location.origin) return false;
      var nextPath = parsed.pathname + parsed.search + parsed.hash;
      if (typeof window.history.replaceState !== "function") return false;
      window.history.replaceState({}, "", nextPath);
      return true;
    } catch (_) {
      return false;
    }
  }

  function hasGuest() {
    return !!(
      state.roomState &&
      state.roomState.players &&
      state.roomState.players.guest &&
      state.roomState.players.guest.connected
    );
  }

  function showWaitingState(text) {
    if (els.questionBody) els.questionBody.classList.remove("hidden");
    if (els.waitingText) els.waitingText.textContent = translateText(text);
    if (els.questionText) els.questionText.classList.add("hidden");
    if (els.questionImage) {
      els.questionImage.classList.add("hidden");
      els.questionImage.removeAttribute("src");
    }
    if (els.questionImageUnavailable) {
      els.questionImageUnavailable.classList.add("hidden");
    }
    if (els.answersGrid) els.answersGrid.innerHTML = "";
    syncPublicRoomWaitingNote();
    syncReportControls();
    syncAnswersGridMode();
  }

  function hideWaitingState() {
    if (els.questionBody) els.questionBody.classList.add("hidden");
    if (els.questionText) els.questionText.classList.remove("hidden");
  }

  function isCompareQuestion(question) {
    var options =
      question && Array.isArray(question.options) ? question.options.slice() : [];
    if (options.length !== 3) return false;
    return (
      options.indexOf("<") !== -1 &&
      options.indexOf("=") !== -1 &&
      options.indexOf(">") !== -1
    );
  }

  function syncAnswersGridMode() {
    if (!els.answersGrid) return;
    var mode = "";
    if (state.roomState && state.roomState.mode) {
      mode = String(state.roomState.mode).toLowerCase();
    }
    els.answersGrid.classList.toggle("answers-grid--math", mode === "math");
    els.answersGrid.classList.toggle(
      "answers-grid--compare",
      isCompareQuestion(state.currentQuestion),
    );
  }

  function canAnswerNow() {
    var side = getYouSide();
    return !!(
      state.roomState &&
      state.roomState.status === "active" &&
      (side === "host" || side === "guest")
    );
  }

  function syncAnswerButtonsAvailability() {
    if (!els.answersGrid) return;
    var buttons = Array.from(els.answersGrid.querySelectorAll(".answer-btn"));
    if (!buttons.length) return;

    var allowAnswer = !!(
      state.currentQuestion &&
      !state.currentQuestion.answered &&
      !state.awaitingAnswer &&
      canAnswerNow()
    );

    buttons.forEach(function (btn) {
      if (btn.classList.contains("correct") || btn.classList.contains("wrong")) {
        btn.disabled = true;
        return;
      }
      btn.disabled = !allowAnswer;
    });
  }

  function autoSizeQuestionContent() {
    if (broadcast) {
      fitBroadcastQuestion(els.questionCard);
      return;
    }

    if (els.questionText && state.currentQuestion) {
      var qText = String(els.questionText.textContent || "").trim();
      var qLen = qText.length;
      var qSize = 20;
      if (qLen > 220) qSize = 14;
      else if (qLen > 170) qSize = 15;
      else if (qLen > 130) qSize = 16;
      else if (qLen > 90) qSize = 17;
      else if (qLen > 60) qSize = 18;

      var vp = window.innerWidth || 1024;
      if (vp < 600) qSize = Math.max(13, qSize - 2);
      else if (vp < 900) qSize = Math.max(14, qSize - 1);
      els.questionText.style.fontSize = qSize + "px";
    } else if (els.questionText) {
      els.questionText.style.fontSize = "";
    }

    if (!els.answersGrid) return;
    var values = els.answersGrid.querySelectorAll(".answer-value");
    var buttons = els.answersGrid.querySelectorAll(".answer-btn");
    var longestAnswer = 0;
    values.forEach(function (valueEl) {
      var text = String(valueEl.textContent || "").trim();
      var len = text.length;
      longestAnswer = Math.max(longestAnswer, len);
      var size = 16;
      if (len > 120) size = 11;
      else if (len > 90) size = 12;
      else if (len > 65) size = 13;
      else if (len > 45) size = 14;
      else if (len > 25) size = 15;

      var vp = window.innerWidth || 1024;
      if (vp < 600) size = Math.max(11, size - 1);

      valueEl.style.fontSize = size + "px";
      valueEl.style.lineHeight = "1.3";
      valueEl.style.whiteSpace = "normal";
      valueEl.style.overflowWrap = "anywhere";
      valueEl.style.wordBreak = "break-word";
    });

    var vpWidth = window.innerWidth || 1024;
    var buttonMinHeight = 78;
    if (longestAnswer > 150) buttonMinHeight = 126;
    else if (longestAnswer > 110) buttonMinHeight = 112;
    else if (longestAnswer > 78) buttonMinHeight = 98;
    else if (longestAnswer > 42) buttonMinHeight = 88;

    if (
      vpWidth >= 768 &&
      els.questionImage &&
      !els.questionImage.classList.contains("hidden")
    ) {
      buttonMinHeight = vpWidth > window.innerHeight ? 58 : 78;
    } else if (vpWidth < 768) {
      buttonMinHeight = Math.max(74, buttonMinHeight - 8);
    }

    buttons.forEach(function (btn) {
      btn.style.minHeight = String(buttonMinHeight) + "px";
      btn.style.height = "100%";
    });
  }

  function setSpectatorFeedbackTag(text, tone) {
    if (!els.spectatorFeedbackRow || !els.spectatorFeedbackTag) return;
    var isSpectator = getYouSide() === "spectator";
    var message = translateText(text).trim();
    var safeTone = String(tone || "neutral").toLowerCase();
    var allowed = {
      neutral: true,
      info: true,
      pending: true,
      correct: true,
      wrong: true,
    };
    if (!allowed[safeTone]) safeTone = "neutral";

    els.spectatorFeedbackTag.classList.remove(
      "is-neutral",
      "is-info",
      "is-pending",
      "is-correct",
      "is-wrong",
    );
    if (!isSpectator || !message) {
      els.spectatorFeedbackTag.textContent = "";
      els.spectatorFeedbackRow.classList.add("hidden");
      return;
    }

    els.spectatorFeedbackTag.textContent = message;
    els.spectatorFeedbackTag.classList.add("is-" + safeTone);
    els.spectatorFeedbackRow.classList.remove("hidden");
  }

  function setResultTag(text, tone) {
    var message = translateText(text).trim();
    var safeTone = String(tone || "neutral").toLowerCase();
    var allowed = {
      neutral: true,
      info: true,
      pending: true,
      correct: true,
      wrong: true,
    };
    if (!allowed[safeTone]) safeTone = "neutral";

    if (getYouSide() === "spectator") {
      if (els.resultText) {
        els.resultText.textContent = "";
        els.resultText.classList.remove(
          "is-neutral",
          "is-info",
          "is-pending",
          "is-correct",
          "is-wrong",
        );
      }
      setSpectatorFeedbackTag(message, safeTone);
      return;
    }

    setSpectatorFeedbackTag("", "neutral");
    if (!els.resultText) return;

    els.resultText.textContent = message;
    els.resultText.classList.remove(
      "is-neutral",
      "is-info",
      "is-pending",
      "is-correct",
      "is-wrong",
    );
    if (!message) return;
    els.resultText.classList.add("is-" + safeTone);
  }

  function setSpectatorResultTag(text, tone, holdMs) {
    setResultTag(text, tone);
    if (getYouSide() !== "spectator") return;
    var hold = Number(holdMs || 0);
    if (!Number.isFinite(hold) || hold < 0) hold = 0;
    state.spectatorFeedbackHoldUntil = hold > 0 ? Date.now() + hold : 0;
  }

  function shouldKeepSpectatorResultTag() {
    if (getYouSide() !== "spectator") return false;
    return Date.now() < Number(state.spectatorFeedbackHoldUntil || 0);
  }

  function setSpectatorAnswerPill(side, tone, text) {
    var safeSide = normalizeQuestionSide(side);
    if (!safeSide) return;
    var el = safeSide === "host" ? els.hostAnswerPill : els.guestAnswerPill;
    if (!el) return;

    var message = String(text || "").trim();
    var safeTone = String(tone || "idle").toLowerCase();
    var iconName = "status-idle";
    if (safeTone === "pending") iconName = "status-pending";
    if (safeTone === "correct") iconName = "status-correct";
    if (safeTone === "wrong") iconName = "status-wrong";

    el.classList.remove("is-idle", "is-pending", "is-correct", "is-wrong");
    if (!message || getYouSide() !== "spectator") {
      el.textContent = "";
      el.classList.add("hidden");
      return;
    }

    el.classList.add("is-" + safeTone);
    el.classList.remove("hidden");
    el.textContent = "";
    var icon = iconNode(iconName);
    if (icon) el.appendChild(icon);
    var span = document.createElement("span");
    span.textContent = message;
    el.appendChild(span);
  }

  function refreshSpectatorAnswerPills() {
    if (getYouSide() !== "spectator") {
      setSpectatorAnswerPill("host", "idle", "");
      setSpectatorAnswerPill("guest", "idle", "");
      return;
    }

    ["host", "guest"].forEach(function (side) {
      var entry = state.spectatorQuestionsBySide[side];
      if (!entry) {
        setSpectatorAnswerPill(side, "idle", "");
        return;
      }
      if (!entry.answered) {
        setSpectatorAnswerPill(side, "pending", "Javob kutilmoqda");
        return;
      }
      setSpectatorAnswerPill(
        side,
        entry.isCorrect ? "correct" : "wrong",
        entry.isCorrect ? "To'g'ri javob" : "Noto'g'ri javob",
      );
    });
  }

  function showExhaustedState() {
    state.currentQuestion = null;
    state.awaitingAnswer = false;
    state.questionExhausted = true;
    clearQuestionSyncTimer();
    showWaitingState("Savollar tugadi");
    setResultTag("Savollar tugadi", "pending");
    fitRoomToPhase();
  }

  function updateRoomActions() {
    var room = state.roomState;
    if (!state.roomCode || !room) {
      if (els.roomActions) els.roomActions.classList.add("hidden");
      updateVoiceControls();
      return;
    }
    var side = getYouSide();

    var canStart =
      side === "host" &&
      !!room.canStart &&
      room.status !== "active" &&
      room.status !== "finished";
    var canResume = side === "host" && room.status === "paused";

    if (els.startBtn) {
      els.startBtn.classList.toggle("hidden", !canStart);
      els.startBtn.disabled = !canStart;
    }
    if (els.resumeBtn) {
      els.resumeBtn.classList.toggle("hidden", !canResume);
      els.resumeBtn.disabled = !canResume || !!state.resumePending;
    }

    var anyVisible = canStart || canResume;
    if (els.roomActions) {
      els.roomActions.classList.toggle("hidden", !anyVisible);
    }
    updateVoiceControls();
    scheduleRoomLayoutSync();
  }

  function setVoiceStatus(text) {
    var message = translateText(text);
    if (els.voiceStatusText) {
      els.voiceStatusText.textContent = message;
    }
    if (els.voiceToggleBtn) {
      els.voiceToggleBtn.title = message || translateText("Voice o'chirilgan");
      els.voiceToggleBtn.setAttribute(
        "aria-label",
        message || translateText("Voice o'chirilgan"),
      );
    }
  }

  function isVoiceAllowed() {
    return !!(state.roomState && state.roomState.voiceAllowed === true);
  }

  function updateVoiceControls() {
    var side = getYouSide();
    var playerMode = isPlayerSide(side);
    var voiceAllowed = isVoiceAllowed();
    if (els.voiceControls) {
      els.voiceControls.classList.toggle(
        "hidden",
        !playerMode ||
          !state.roomCode ||
          state.spectatorMode ||
          !voiceAllowed,
      );
    }

    if (
      !playerMode ||
      state.spectatorMode ||
      !state.roomCode ||
      !voiceAllowed
    ) {
      if (els.voiceToggleBtn) {
        els.voiceToggleBtn.classList.remove("is-on");
        els.voiceToggleBtn.disabled = true;
        setIconOnly(els.voiceToggleBtn, "mic-off");
      }
      setVoiceStatus("Tomoshabin rejimi");
      return;
    }

    if (els.voiceToggleBtn) {
      els.voiceToggleBtn.disabled = state.voiceBusy;
      els.voiceToggleBtn.classList.toggle("is-on", state.voiceEnabled);
      if (state.voiceBusy) {
        setIconOnly(els.voiceToggleBtn, "mic-busy");
      } else if (state.voiceEnabled) {
        setIconOnly(els.voiceToggleBtn, "mic-on");
      } else {
        setIconOnly(els.voiceToggleBtn, "mic-off");
      }
    }

    if (!state.voiceSupported) {
      setVoiceStatus("Voice uchun HTTPS va microphone ruxsati kerak");
      return;
    }

    if (!state.voiceEnabled) {
      setVoiceStatus("Ovozli ulanish o'chirilgan");
      return;
    }

    if (state.peerVoiceEnabled) {
      setVoiceStatus("Voice ulandi");
      return;
    }

    setVoiceStatus("Sherik voice yoqishini kuting...");
  }

  function clearVoiceRemoteAudio() {
    state.voiceRemoteStream = null;
    state.voiceHasRemoteDescription = false;
    if (!els.voiceRemoteAudio) return;
    try {
      els.voiceRemoteAudio.pause();
    } catch (_) {}
    try {
      els.voiceRemoteAudio.srcObject = null;
    } catch (_) {}
  }

  function stopVoicePeerConnection() {
    if (!state.voicePc) {
      clearVoiceRemoteAudio();
      return;
    }
    var pc = state.voicePc;
    state.voicePc = null;
    state.voiceMakingOffer = false;
    try {
      pc.onicecandidate = null;
      pc.ontrack = null;
      pc.onconnectionstatechange = null;
      pc.oniceconnectionstatechange = null;
      pc.close();
    } catch (_) {}
    clearVoiceRemoteAudio();
  }

  function stopVoiceLocalStream() {
    if (
      state.voiceLocalStream &&
      typeof state.voiceLocalStream.getTracks === "function"
    ) {
      state.voiceLocalStream.getTracks().forEach(function (track) {
        try {
          track.stop();
        } catch (_) {}
      });
    }
    state.voiceLocalStream = null;
  }

  function emitVoiceToggle(enabled, onDone) {
    var done = typeof onDone === "function" ? onDone : function () {};
    if (!state.socket || !state.socket.connected || !state.roomCode) {
      done(null);
      return;
    }
    if (!isPlayerSide(getYouSide())) {
      done(null);
      return;
    }
    state.socket.emit("voice:toggle", { enabled: !!enabled }, function (res) {
      done(res || null);
    });
  }

  function requestVoicePermission() {
    return new Promise(function (resolve) {
      state.socket
        .timeout(LOBBY_ACK_TIMEOUT_MS)
        .emit("voice:toggle", { enabled: false }, function (err, res) {
          resolve(err ? null : res);
        });
    });
  }

  function emitVoiceSignal(data) {
    if (!state.socket || !state.socket.connected || !state.roomCode) return;
    if (!isPlayerSide(getYouSide())) return;
    state.socket.emit("voice:signal", { data: data || {} }, function () {});
  }

  async function ensureVoiceLocalStream() {
    if (state.voiceLocalStream) return state.voiceLocalStream;
    var stream = await navigator.mediaDevices.getUserMedia({
      audio: {
        echoCancellation: true,
        noiseSuppression: true,
        autoGainControl: true,
      },
      video: false,
    });
    state.voiceLocalStream = stream;
    return stream;
  }

  function ensureVoicePeerConnection() {
    if (state.voicePc) return state.voicePc;

    var pc = new window.RTCPeerConnection({
      iceServers: [
        { urls: "stun:stun.l.google.com:19302" },
        { urls: "stun:stun1.l.google.com:19302" },
      ],
    });

    pc.onicecandidate = function (event) {
      if (!event || !event.candidate) return;
      emitVoiceSignal({
        candidate: {
          candidate: String(event.candidate.candidate || ""),
          sdpMid: String(event.candidate.sdpMid || ""),
          sdpMLineIndex: Number(event.candidate.sdpMLineIndex || 0),
        },
      });
    };

    pc.ontrack = function (event) {
      var stream =
        event && Array.isArray(event.streams) && event.streams[0]
          ? event.streams[0]
          : null;
      if (!stream) return;
      state.voiceRemoteStream = stream;
      if (els.voiceRemoteAudio) {
        try {
          els.voiceRemoteAudio.srcObject = stream;
          els.voiceRemoteAudio.play().catch(function () {});
        } catch (_) {}
      }
      updateVoiceControls();
    };

    pc.onconnectionstatechange = function () {
      if (state.voicePc !== pc) return;
      var cState = String(pc.connectionState || "");
      if (
        cState === "failed" ||
        cState === "closed" ||
        cState === "disconnected"
      ) {
        clearVoiceRemoteAudio();
      }
      updateVoiceControls();
    };

    state.voicePc = pc;

    if (
      state.voiceLocalStream &&
      typeof state.voiceLocalStream.getTracks === "function"
    ) {
      state.voiceLocalStream.getTracks().forEach(function (track) {
        try {
          pc.addTrack(track, state.voiceLocalStream);
        } catch (_) {}
      });
    }

    return pc;
  }

  function canStartVoiceOfferNow(pc) {
    if (!pc) return false;
    if (state.voiceMakingOffer) return false;
    if (pc.signalingState !== "stable") return false;
    if (pc.connectionState === "connecting" || pc.connectionState === "connected") {
      if (state.voiceHasRemoteDescription) return false;
    }
    return true;
  }

  async function maybeStartVoiceOffer() {
    if (!state.voiceEnabled || !state.peerVoiceEnabled) return;
    if (state.spectatorMode) return;
    if (getYouSide() !== "host") return;
    var pc = ensureVoicePeerConnection();
    if (!canStartVoiceOfferNow(pc)) return;

    state.voiceMakingOffer = true;
    updateVoiceControls();
    try {
      var offer = await pc.createOffer({
        offerToReceiveAudio: true,
      });
      await pc.setLocalDescription(offer);
      emitVoiceSignal({
        description: {
          type: String(offer.type || "offer"),
          sdp: String(offer.sdp || ""),
        },
      });
    } catch (_) {
      // ignore offer generation failures
    } finally {
      state.voiceMakingOffer = false;
      updateVoiceControls();
    }
  }

  async function handleVoiceSignal(payload) {
    if (!payload || !payload.data) return;
    if (!state.voiceEnabled || state.spectatorMode) return;
    if (!isPlayerSide(getYouSide())) return;

    var data = payload.data;
    var pc = ensureVoicePeerConnection();
    try {
      if (data.description && typeof data.description === "object") {
        var descType = String(data.description.type || "").toLowerCase();
        var sdp = String(data.description.sdp || "");
        if (!sdp || (descType !== "offer" && descType !== "answer")) return;

        var remoteDesc = {
          type: descType,
          sdp: sdp,
        };
        await pc.setRemoteDescription(remoteDesc);
        state.voiceHasRemoteDescription = true;

        if (descType === "offer") {
          var answer = await pc.createAnswer();
          await pc.setLocalDescription(answer);
          emitVoiceSignal({
            description: {
              type: String(answer.type || "answer"),
              sdp: String(answer.sdp || ""),
            },
          });
        }
      } else if (data.candidate && typeof data.candidate === "object") {
        var candidateText = String(data.candidate.candidate || "");
        if (!candidateText) return;
        await pc.addIceCandidate({
          candidate: candidateText,
          sdpMid: String(data.candidate.sdpMid || ""),
          sdpMLineIndex: Number(data.candidate.sdpMLineIndex || 0),
        });
      }
    } catch (_) {
      // ignore signaling errors to keep stream resilient
    }
    updateVoiceControls();
  }

  function syncVoicePresence(payload) {
    var side = getYouSide();
    if (!isPlayerSide(side) || !state.voiceEnabled) return;
    if (!payload || typeof payload !== "object") return;
    var nextPeerEnabled = side === "host" ? !!payload.guest : !!payload.host;
    state.peerVoiceEnabled = nextPeerEnabled;
    if (!nextPeerEnabled) {
      stopVoicePeerConnection();
    } else {
      maybeStartVoiceOffer();
    }
    updateVoiceControls();
  }

  function syncVoiceFromRoom(room) {
    var side = getYouSide();
    if (!isPlayerSide(side)) {
      if (state.voiceEnabled) {
        stopVoicePeerConnection();
        stopVoiceLocalStream();
      }
      state.voiceEnabled = false;
      state.peerVoiceEnabled = false;
      updateVoiceControls();
      return;
    }

    var players = room && room.players ? room.players : {};
    var self = players && players[side] ? players[side] : null;
    var oppSide = side === "host" ? "guest" : "host";
    var opp = players && players[oppSide] ? players[oppSide] : null;

    if (!self || !self.connected || !room.voiceAllowed) {
      state.voiceEnabled = false;
      state.peerVoiceEnabled = false;
      stopVoicePeerConnection();
      stopVoiceLocalStream();
      updateVoiceControls();
      return;
    }

    state.peerVoiceEnabled = !!(opp && opp.connected && opp.voiceEnabled);
    if (state.voiceEnabled && !(self && self.voiceEnabled)) {
      emitVoiceToggle(true);
    }
    if (state.voiceEnabled && !state.peerVoiceEnabled) {
      stopVoicePeerConnection();
    }
    if (state.voiceEnabled && state.peerVoiceEnabled) {
      maybeStartVoiceOffer();
    }
    updateVoiceControls();
  }

  function disableVoice(notifyServer) {
    var notify = !!notifyServer;
    state.voiceEnabled = false;
    state.peerVoiceEnabled = false;
    state.voiceBusy = false;
    stopVoicePeerConnection();
    stopVoiceLocalStream();
    if (notify) {
      emitVoiceToggle(false);
    }
    updateVoiceControls();
  }

  async function enableVoice() {
    if (state.voiceBusy || state.voiceEnabled) return;
    if (!state.voiceSupported) {
      showAlert("error", "Voice uchun HTTPS va microphone ruxsati kerak.");
      return;
    }
    if (state.spectatorMode || !isPlayerSide(getYouSide())) {
      showAlert("error", "Tomoshabinlar voice yoqa olmaydi.");
      return;
    }
    if (!state.socket || !state.socket.connected || !state.roomCode) {
      showAlert("error", "Socket ulanmagan.");
      return;
    }
    if (!isVoiceAllowed()) return;

    state.voiceBusy = true;
    updateVoiceControls();
    try {
      var permission = await requestVoicePermission();
      if (!permission || !permission.ok) {
        showAlert("error", (permission && permission.error) || "Voice yoqilmadi.");
        return;
      }
      await ensureVoiceLocalStream();
      if (!isVoiceAllowed()) {
        stopVoiceLocalStream();
        return;
      }
      ensureVoicePeerConnection();
      state.voiceEnabled = true;
      emitVoiceToggle(true, function (res) {
        if (res && res.ok) return;
        disableVoice(false);
        showAlert("error", (res && res.error) || "Voice yoqilmadi.");
      });
      maybeStartVoiceOffer();
    } catch (_) {
      state.voiceEnabled = false;
      stopVoicePeerConnection();
      stopVoiceLocalStream();
      showAlert("error", "Microphone ruxsati olinmadi.");
    } finally {
      state.voiceBusy = false;
      updateVoiceControls();
    }
  }

  function toggleVoice() {
    if (state.voiceBusy) return;
    if (state.voiceEnabled) {
      disableVoice(true);
      return;
    }
    enableVoice().catch(function () {});
  }

  function setArenaStatus(text) {
    if (els.arenaStatusText) {
      els.arenaStatusText.textContent = "";
      var icon = iconNode("arena-info");
      if (icon) els.arenaStatusText.appendChild(icon);
      els.arenaStatusText.appendChild(
        document.createTextNode(" " + translateText(text)),
      );
    }
  }

  function updateRope(room) {
    if (!room || !els.arenaBoard) return;

    var ropePos = Number(room.ropePosition || 0);
    var ropeLimit = Number(room.ropeLimit || 300);
    var maxPx = 250;
    var offset = 0;
    if (ropeLimit > 0) {
      offset = (ropePos / ropeLimit) * maxPx;
    }
    offset = Math.max(-maxPx, Math.min(maxPx, offset));
    els.arenaBoard.style.setProperty(
      "--arena-rope-offset",
      String(Math.round(offset)) + "px",
    );
  }

  function hideArenaMainVideo() {
    if (!els.arenaMainVideo) return;
    els.arenaMainVideo.classList.add("hidden");
    try {
      els.arenaMainVideo.pause();
    } catch (_) {}
    syncArenaIdleState();
  }

  function showArenaMainVideo() {
    if (!els.arenaMainVideo) return;
    els.arenaMainVideo.classList.remove("hidden");
    syncArenaIdleState();
  }

  function warmMedia(elements) {
    elements.forEach(function (media) {
      // Keyed on readiness rather than a "done" flag: a clip the browser
      // dropped since the last round has to be fetched again, not skipped.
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

  function hideWinVideos() {
    state.winVideoToken = (state.winVideoToken || 0) + 1;

    if (els.winVideoWrap) {
      els.winVideoWrap.classList.add("hidden");
    }
    if (els.blueWinVideo) {
      els.blueWinVideo.classList.add("hidden");
      try {
        els.blueWinVideo.pause();
      } catch (_) {}
    }
    if (els.redWinVideo) {
      els.redWinVideo.classList.add("hidden");
      try {
        els.redWinVideo.pause();
      } catch (_) {}
    }
  }

  function showWinVideo(winnerSide) {
    hideWinVideos();
    if (!els.winVideoWrap) return;
    var winner = String(winnerSide || "");
    if (winner !== "host" && winner !== "guest") return;

    var video = winner === "host" ? els.blueWinVideo : els.redWinVideo;

    if (!video) {
      hideArenaMainVideo();
      return;
    }

    warmMedia([video]);
    state.winVideoToken = (state.winVideoToken || 0) + 1;
    var token = state.winVideoToken;

    function reveal() {
      if (token !== state.winVideoToken) return;

      // The arena clip keeps playing until the win clip can paint; hiding it
      // first uncovers the wrap's white background for the length of the fetch.
      hideArenaMainVideo();
      els.winVideoWrap.classList.remove("hidden");
      video.classList.remove("hidden");
      try {
        video.currentTime = 0;
        video.play().catch(function () {});
      } catch (_) {}
    }

    if (video.readyState >= 2) {
      reveal();
      return;
    }

    video.addEventListener("canplay", reveal, { once: true });
  }

  function removeWinnerOverlay() {
    if (winnerWindow?.isOpen) {
      winnerWindow.close();
      updateViewControlsAnchor();
    }
    state.winnerSide = "";
    hideWinVideos();
    showArenaMainVideo();
    if (els.hostCard) els.hostCard.classList.remove("winner");
    if (els.guestCard) els.guestCard.classList.remove("winner");
    if (els.hostScore) els.hostScore.classList.remove("is-winner");
    if (els.guestScore) els.guestScore.classList.remove("is-winner");
  }

  function updateWinnerActions(room) {
    if (!els.winnerRematchBtn) return;
    var canShowPlayAgain = getYouSide() === "host";
    var guestConnected = !!(
      room &&
      room.players &&
      room.players.guest &&
      room.players.guest.connected
    );
    els.winnerRematchBtn.hidden = !canShowPlayAgain;
    els.winnerRematchBtn.disabled = !canShowPlayAgain || !guestConnected;
  }

  function requestRematch(onDone) {
    var done = typeof onDone === "function" ? onDone : function () {};
    if (
      !state.socket ||
      !state.socket.connected ||
      !state.roomCode ||
      getYouSide() !== "host"
    ) {
      done(false);
      return;
    }
    if (
      !state.roomState ||
      !state.roomState.players ||
      !state.roomState.players.guest ||
      !state.roomState.players.guest.connected
    ) {
      done(false);
      redirectToMainWithFlashError(
        "2-o'yinchi roomdan chiqib ketgani sababli qayta o'ynash mumkin emas.",
      );
      return;
    }

    var finished = false;
    function finalize(ok) {
      if (finished) return;
      finished = true;
      done(!!ok);
    }

    var timeoutId = setTimeout(function () {
      finalize(false);
      showAlert("error", "Qayta o'ynashga ulanib bo'lmadi.");
    }, 3200);

    var rematchSeq = state.roomStateSeq;

    state.socket.emit("room:rematch", {}, function (res) {
      clearTimeout(timeoutId);
      if (!res || !res.ok) {
        var errorText =
          res && res.error ? String(res.error) : "Qayta o'ynab bo'lmadi.";
        finalize(false);
        if (isGuestLeftRematchError(errorText)) {
          redirectToMainWithFlashError(
            "2-o'yinchi roomdan chiqib ketgani sababli qayta o'ynash mumkin emas.",
          );
          return;
        }
        showAlert("error", errorText);
        return;
      }

      showAlert("", "");
      state.lastFinishedSignature = "";
      removeWinnerOverlay();
      if (res.state) {
        applyRoomStateIfCurrent(rematchSeq, res.state);
      } else {
        setArenaStatus("Qayta o'yin boshlandi");
      }
      finalize(true);
    });
  }

  function closeFinishedGame() {
    if (state.closingFinishedRoom) return;
    state.closingFinishedRoom = true;
    removeWinnerOverlay();

    var done = false;
    function finishAndRedirect() {
      if (done) return;
      done = true;
      // Same fullscreen-freeze guard as finalizeLeave: exit fullscreen before
      // the room shell is torn down / redirected.
      if (document.fullscreenElement) {
        document.exitFullscreen().catch(function () {});
      }
      resetRoomState();
      redirectToMain();
    }

    if (!state.socket || !state.roomCode) {
      finishAndRedirect();
      return;
    }

    var timeoutId = setTimeout(finishAndRedirect, 1200);
    state.socket.emit("room:leave", {}, function () {
      clearTimeout(timeoutId);
      finishAndRedirect();
    });
  }

  function winnerSummary(winnerSide, room) {
    var isDecided = winnerSide === "host" || winnerSide === "guest";
    var players = room && room.players ? room.players : {};
    var teams = [
      [players.host, "Owner"],
      [players.guest, "2-o'yinchi"],
    ].map(function (entry) {
      return {
        name: entry[0] && entry[0].name ? entry[0].name : translateText(entry[1]),
        score: entry[0] ? entry[0].score || 0 : 0,
      };
    });

    var side = state.spectatorMode ? "" : getYouSide();
    var isLoser = isDecided && (side === "host" || side === "guest") && side !== winnerSide;

    return {
      tone: isLoser ? "lost" : isDecided ? "won" : "finished",
      eyebrow: state.gameOverText,
      title: isDecided
        ? teams[winnerSide === "host" ? 0 : 1].name
        : translateText(
            winnerSide === "draw" ? "Durang" : "O'yin yarim qoldi, g'olib yo'q",
          ),
      message: isDecided ? translateText("G'olib") : "",
      teams: teams,
    };
  }

  function showWinnerCelebration(winnerSide, room) {
    if (state.closingFinishedRoom) return;

    var isDecided = winnerSide === "host" || winnerSide === "guest";
    var isNew = !winnerWindow?.isOpen;

    if (els.hostCard) {
      els.hostCard.classList.toggle("winner", winnerSide === "host");
    }
    if (els.guestCard) {
      els.guestCard.classList.toggle("winner", winnerSide === "guest");
    }
    if (els.hostScore) {
      els.hostScore.classList.toggle("is-winner", winnerSide === "host");
    }
    if (els.guestScore) {
      els.guestScore.classList.toggle("is-winner", winnerSide === "guest");
    }

    if (isNew || state.winnerSide !== winnerSide) {
      if (isDecided) {
        showWinVideo(winnerSide);
      } else {
        hideWinVideos();
        showArenaMainVideo();
      }
    }
    state.winnerSide = winnerSide;

    updateWinnerActions(room);
    if (isNew) {
      closeInlineMenus("");
      setSettingsOpen(false);
    }
    winnerWindow?.open(winnerSummary(winnerSide, room));
    if (isNew) updateViewControlsAnchor();
  }

  function isPayloadForYou(payload) {
    if (!payload || !payload.side) return true;
    var side = getYouSide();
    if (!side) return true;
    if (side === "spectator") return true;
    return String(payload.side) === side;
  }

  function getQuestionOwnerLabel(side, fallbackName) {
    var safeSide = String(side || "").toLowerCase();
    var players =
      state.roomState && state.roomState.players ? state.roomState.players : {};
    if (safeSide === "host") {
      var hostName =
        fallbackName || (players.host && players.host.name) || translateText("Owner");
      return String(hostName);
    }
    if (safeSide === "guest") {
      var guestName =
        fallbackName ||
        (players.guest && players.guest.name) ||
        translateText("2-o'yinchi");
      return String(guestName);
    }
    return String(fallbackName || translateText("O'yinchi"));
  }

  function normalizeQuestionSide(side) {
    var safe = String(side || "").toLowerCase().trim();
    return safe === "host" || safe === "guest" ? safe : "";
  }

  function normalizeSpectatorQuestionPayload(payload, fallbackSide) {
    var source = payload && typeof payload === "object" ? payload : {};
    var side = normalizeQuestionSide(source.side || fallbackSide);
    if (!side) return null;

    var question = String(source.question || "")
      .replace(/[\r\n\t]+/g, " ")
      .replace(/\s+/g, " ")
      .trim();
    var options = Array.isArray(source.options)
      ? source.options
          .slice(0, 4)
          .map(function (item) {
            return String(item == null ? "" : item).trim();
          })
          .filter(Boolean)
      : [];
    if (!question || !options.length) return null;

    return {
      side: side,
      seq: Number(source.seq || 0),
      question: question,
      options: options,
      imageUrl: String(source.imageUrl || "").trim(),
      imageUnavailable: !!source.imageUnavailable,
      answered: !!source.answered,
      selectedIndex: Number(source.selectedIndex),
      correctIndex: Number(source.correctIndex),
      isCorrect: !!source.isCorrect,
      playerName: String(source.playerName || ""),
    };
  }

  function cacheSpectatorQuestion(payload, fallbackSide) {
    var normalized = normalizeSpectatorQuestionPayload(payload, fallbackSide);
    if (!normalized) return null;
    state.spectatorQuestionsBySide[normalized.side] = normalized;
    refreshSpectatorAnswerPills();
    return normalized;
  }

  function resetSpectatorQuestionState() {
    state.spectatorPinnedSide = "";
    state.spectatorAutoSide = "";
    state.spectatorQuestionsBySide.host = null;
    state.spectatorQuestionsBySide.guest = null;
    state.spectatorFeedbackHoldUntil = 0;
    refreshSpectatorAnswerPills();
  }

  function setSpectatorQuestionCleared(side) {
    var safeSide = normalizeQuestionSide(side);
    if (!safeSide) return;
    state.spectatorQuestionsBySide[safeSide] = null;
    if (state.spectatorAutoSide === safeSide) {
      state.spectatorAutoSide = "";
    }
    refreshSpectatorAnswerPills();
  }

  function getPreferredSpectatorSide(preferredSide) {
    var wanted = normalizeQuestionSide(preferredSide);
    var pinned = normalizeQuestionSide(state.spectatorPinnedSide);
    if (pinned) return pinned;
    if (wanted) return wanted;
    var autoSide = normalizeQuestionSide(state.spectatorAutoSide);
    if (autoSide) return autoSide;
    if (state.spectatorQuestionsBySide.host) return "host";
    if (state.spectatorQuestionsBySide.guest) return "guest";
    return "";
  }

  function updateSpectatorCardSelectionUi() {
    var isSpectator = getYouSide() === "spectator";
    var pinned = normalizeQuestionSide(state.spectatorPinnedSide);
    var selected = getPreferredSpectatorSide("");
    var hostSelected = isSpectator && (pinned === "host" || (!pinned && selected === "host"));
    var guestSelected = isSpectator && (pinned === "guest" || (!pinned && selected === "guest"));
    var autoSelected = isSpectator && !pinned;

    if (els.hostCard) {
      els.hostCard.classList.toggle("is-spectator-clickable", isSpectator);
      els.hostCard.classList.toggle("is-spectator-focus", hostSelected);
      els.hostCard.title = isSpectator
        ? translateText("Owner savollarini ko'rish")
        : "";
    }
    if (els.guestCard) {
      els.guestCard.classList.toggle("is-spectator-clickable", isSpectator);
      els.guestCard.classList.toggle("is-spectator-focus", guestSelected);
      els.guestCard.title = isSpectator
        ? translateText("2-o'yinchi savollarini ko'rish")
        : "";
    }

    if (els.spectatorFollowControls) {
      els.spectatorFollowControls.classList.toggle("hidden", !isSpectator);
      els.spectatorFollowControls.title = isSpectator
        ? translateText("Kuzatish jamoasini tanlang (Auto yoki aniq o'yinchi)")
        : "";
    }

    [
      {
        el: els.followAutoBtn,
        active: autoSelected,
        label: translateText("Auto kuzatish"),
      },
      {
        el: els.followHostBtn,
        active: pinned === "host",
        label: translateText("Ownerni kuzatish"),
      },
      {
        el: els.followGuestBtn,
        active: pinned === "guest",
        label: translateText("2-o'yinchini kuzatish"),
      },
    ].forEach(function (item) {
      if (!item.el) return;
      item.el.classList.toggle("is-active", item.active);
      item.el.setAttribute("aria-pressed", item.active ? "true" : "false");
      item.el.title = item.label;
    });
  }

  function setSpectatorFollowMode(mode) {
    if (getYouSide() !== "spectator") return;
    var safeMode = String(mode || "").toLowerCase().trim();
    if (safeMode === "auto") {
      state.spectatorPinnedSide = "";
    } else if (safeMode === "host" || safeMode === "guest") {
      state.spectatorPinnedSide = safeMode;
    } else {
      return;
    }
    updateSpectatorCardSelectionUi();
    renderSpectatorViewForSide(getPreferredSpectatorSide(""));
  }

  function isQuestionDrawn(entry) {
    var drawn = state.currentQuestion;
    return (
      !broadcast &&
      !!drawn &&
      ["side", "seq", "question", "imageUrl", "imageUnavailable"].every(
        function (key) {
          return drawn[key] === entry[key];
        },
      ) &&
      drawn.options.join("\n") === entry.options.join("\n")
    );
  }

  function renderSpectatorViewForSide(side) {
    var safeSide = normalizeQuestionSide(side);
    if (!safeSide) {
      renderQuestion(null);
      if (!shouldKeepSpectatorResultTag()) {
        setSpectatorResultTag("Live savol kutilmoqda", "pending", 0);
      }
      return;
    }

    var entry = state.spectatorQuestionsBySide[safeSide];
    if (!entry) {
      renderQuestion(null);
      if (!shouldKeepSpectatorResultTag()) {
        setSpectatorResultTag("Savol kutilmoqda", "pending", 0);
      }
      return;
    }

    if (isQuestionDrawn(entry)) {
      els.answersGrid.querySelectorAll(".answer-btn").forEach(function (btn) {
        btn.classList.remove("correct", "wrong");
      });
    } else {
      renderQuestion({
        side: entry.side,
        seq: entry.seq,
        question: entry.question,
        options: entry.options,
        imageUrl: entry.imageUrl,
        imageUnavailable: entry.imageUnavailable,
        playerName: entry.playerName,
      });
    }

    if (!entry.answered) {
      if (!shouldKeepSpectatorResultTag()) {
        setSpectatorResultTag("", "neutral", 0);
      }
      return;
    }

    var selectedIndex = Number(entry.selectedIndex);
    var correctIndex = Number(entry.correctIndex);
    var isCorrect = !!entry.isCorrect;
    var buttons = Array.from(els.answersGrid ? els.answersGrid.querySelectorAll(".answer-btn") : []);
    buttons.forEach(function (btn, idx) {
      btn.disabled = true;
      if (idx === correctIndex) {
        btn.classList.add("correct");
      } else if (idx === selectedIndex && !isCorrect) {
        btn.classList.add("wrong");
      }
    });

    var actor = getQuestionOwnerLabel(entry.side, entry.playerName);
    setSpectatorResultTag(
      translateText(
        isCorrect ? ":name to'g'ri javob berdi" : ":name noto'g'ri javob berdi",
        { name: actor },
      ),
      isCorrect ? "correct" : "wrong",
      1600,
    );
  }

  function setSpectatorPinnedSide(side) {
    var safeSide = normalizeQuestionSide(side);
    if (!safeSide || getYouSide() !== "spectator") return;
    if (state.spectatorPinnedSide === safeSide) {
      state.spectatorPinnedSide = "";
    } else {
      state.spectatorPinnedSide = safeSide;
    }
    var displaySide = getPreferredSpectatorSide(safeSide);
    updateSpectatorCardSelectionUi();
    renderSpectatorViewForSide(displaySide);
  }

  function applySpectatorQuestion(payload) {
    if (getYouSide() !== "spectator") return;
    var normalized = cacheSpectatorQuestion(payload, payload && payload.side);
    if (!normalized) return;
    state.spectatorAutoSide = normalized.side;
    updateSpectatorCardSelectionUi();
    renderSpectatorViewForSide(getPreferredSpectatorSide(normalized.side));
  }

  function flushPendingQuestion() {
    if (!state.pendingQuestion) return;
    if (Date.now() < state.answerRevealUntil) return;

    var payload = state.pendingQuestion;
    state.pendingQuestion = null;

    if (!payload || payload.exhausted) {
      showExhaustedState();
      return;
    }

    if (getYouSide() !== "spectator") {
      setResultTag("Javobni tanlang", "neutral");
    }
    renderQuestion(payload);
    if (getYouSide() === "spectator" && !shouldKeepSpectatorResultTag()) {
      setSpectatorResultTag("", "neutral", 0);
    }
  }

  function renderIncomingQuestion(payload) {
    if (!isPayloadForYou(payload)) return;

    if (Date.now() < state.answerRevealUntil) {
      state.pendingQuestion = payload || null;
      return;
    }

    if (!payload || payload.exhausted) {
      showExhaustedState();
      return;
    }

    if (getYouSide() !== "spectator") {
      setResultTag("Javobni tanlang", "neutral");
    }
    renderQuestion(payload);
    if (getYouSide() === "spectator" && !shouldKeepSpectatorResultTag()) {
      setSpectatorResultTag("", "neutral", 0);
    }
  }

  function renderQuestion(payload) {
    state.currentQuestion = payload && payload.question ? payload : null;
    state.awaitingAnswer = false;
    syncAnswersGridMode();
    if (state.currentQuestion) {
      state.currentQuestion.answered = false;
      state.questionExhausted = false;
      clearQuestionSyncTimer();
    }

    if (!state.currentQuestion) {
      var room = state.roomState;
      if (room && room.status === "finished") {
        showWaitingState("O'yin tugadi");
      } else if (state.questionExhausted) {
        showWaitingState("Savollar tugadi");
      } else if (room && room.status === "active") {
        showWaitingState("Savol kutilyapti...");
      } else if (room && (room.status === "waiting" || room.status === "ready")) {
        showWaitingState(getQuestionWaitingText(room));
      } else if (!hasGuest()) {
        showWaitingState("Raqib kutilmoqda...");
      } else {
        showWaitingState("O'yin boshlanishini kuting...");
      }
      fitRoomToPhase();
      scheduleRoomLayoutSync();
      return;
    }

    state.fittedPhase = "question";
    hideWaitingState();
    var imageUrl = String(state.currentQuestion.imageUrl || "").trim();
    if (els.questionImage) {
      if (imageUrl) {
        els.questionImage.src = imageUrl;
        els.questionImage.classList.remove("hidden");
      } else {
        els.questionImage.classList.add("hidden");
        els.questionImage.removeAttribute("src");
      }
    }
    if (els.questionImageUnavailable) {
      els.questionImageUnavailable.classList.toggle(
        "hidden",
        !state.currentQuestion.imageUnavailable,
      );
    }
    if (els.questionText)
      els.questionText.textContent = state.currentQuestion.question;
    if (!els.answersGrid) return;
    els.answersGrid.innerHTML = "";
    syncAnswersGridMode();

    var canAnswer =
      !!state.roomState &&
      state.roomState.status === "active" &&
      (getYouSide() === "host" || getYouSide() === "guest");

    (state.currentQuestion.options || []).forEach(function (text, index) {
      var btn = document.createElement("button");
      btn.type = "button";
      btn.className = "answer-btn";
      var badge = document.createElement("span");
      badge.className = "answer-badge";
      badge.textContent = String.fromCharCode(65 + index);
      var value = document.createElement("span");
      value.className = "answer-value";
      value.textContent = text;
      btn.appendChild(badge);
      btn.appendChild(value);
      btn.disabled = !canAnswer;
      btn.dataset.index = String(index);
      btn.dataset.answerValue = String(text || "").trim();
      btn.addEventListener("click", function () {
        submitAnswer(index);
      });
      els.answersGrid.appendChild(btn);
    });

    syncAnswerButtonsAvailability();

    if (broadcast) {
      window.requestAnimationFrame(autoSizeQuestionContent);
    } else {
      fitRoomToWindow();
      if (!state.matchQuestionShown && isRoomShown()) {
        state.matchQuestionShown = true;
        showQuestionCard();
      }
    }
    scheduleRoomLayoutSync();
  }

  function updateConnBadge(el, connected) {
    if (!el) return;
    el.textContent = translateText(connected ? "online" : "offline");
    el.classList.toggle("is-online", !!connected);
  }

  function updateScoreboard(room) {
    if (!room) return;
    var host = room.players ? room.players.host : null;
    var guest = room.players ? room.players.guest : null;

    if (els.hostTeamName)
      els.hostTeamName.textContent =
        host && host.name ? host.name : translateText("Foydalanuvchi");
    if (els.guestTeamName)
      els.guestTeamName.textContent =
        guest && guest.name ? guest.name : translateText("Kutilmoqda...");

    // Bot opponent gets a distinct avatar + role tag; the display name already
    // arrives from the server. opponentType is fixed for the room's lifetime.
    var isBotOpponent = !!(room && room.opponentType === "bot");
    if (els.guestCard) {
      els.guestCard.classList.toggle("is-bot", isBotOpponent);
    }
    if (els.guestAvatar) {
      setIconOnly(els.guestAvatar, isBotOpponent ? "avatar-bot" : "avatar-user");
    }
    if (isBotOpponent && els.guestRoleLabel) {
      els.guestRoleLabel.textContent = translateText("Bot");
    }
    if (els.hostScore)
      els.hostScore.textContent = String(
        host && Number.isFinite(host.score) ? host.score : 0,
      );
    if (els.guestScore)
      els.guestScore.textContent = String(
        guest && Number.isFinite(guest.score) ? guest.score : 0,
      );

    updateConnBadge(els.hostConn, host && host.connected);
    updateConnBadge(els.guestConn, guest && guest.connected);
    if (els.spectatorCountValue) {
      var count = Number(room && room.spectatorCount ? room.spectatorCount : 0);
      if (!Number.isFinite(count) || count < 0) count = 0;
      els.spectatorCountValue.textContent = String(Math.floor(count));
    }
    if (els.spectatorBadge) {
      els.spectatorBadge.classList.toggle(
        "hidden",
        !room || Number(room.spectatorCount || 0) <= 0,
      );
    }

    if (els.roomCodeValue)
      els.roomCodeValue.textContent = room.code || "------";
    var waitSec = getRoomWaitRemainingSec(room);
    if (els.timeValue) {
      if (waitSec > 0) {
        els.timeValue.textContent = formatTime(waitSec);
      } else {
        els.timeValue.textContent = formatRoomTimer(room, room.remainingSec || 0);
      }
    }
    if (els.stateValue) {
      var statusText = humanStatus(room.status);
      if (waitSec > 0) {
        statusText += " (" + formatTime(waitSec) + ")";
      }
      els.stateValue.textContent = statusText;
    }
    if (els.subjectName) {
      var sName = room.subject && room.subject.name ? room.subject.name : "-";
      var subjectIcon =
        String(room.mode || "").toLowerCase() === "math"
          ? "subject-math"
          : "subject-book";
      els.subjectName.textContent = "";
      var icon = iconNode(subjectIcon);
      if (icon) els.subjectName.appendChild(icon);
      els.subjectName.appendChild(document.createTextNode(" " + sName));
    }
  }

  function handleRoomState(room) {
    state.roomStateSeq += 1;
    state.roomState = room || null;
    var side = getYouSide();
    var prevStatus = String(state.lastRoomStatus || "");
    var nextStatus = room && room.status ? String(room.status) : "";
    if (nextStatus !== "paused" && state.resumePending) {
      state.resumePending = false;
    }
    if (nextStatus === "active" && prevStatus !== "active") {
      playSoundEffect("intro");
      ensureBackgroundMusicPlayback();
      if (prevStatus !== "paused") state.matchQuestionShown = false;
      if (side !== "spectator") {
        requestAutoFullscreen();
        armPlayerFullscreenGesture();
      }
    } else if (nextStatus !== "active") {
      pauseBackgroundMusic(false);
      disarmPlayerFullscreenGesture();
    }
    state.lastRoomStatus = nextStatus;

    if (broadcast) {
      showBroadcastRoom();
    } else if (room && room.code) {
      if (els.roomShell) {
        els.roomShell.classList.toggle(
          "is-playing",
          nextStatus !== "waiting" && nextStatus !== "ready",
        );
      }
      setRoomCode(room.code);
      showRoom();
    }

    updateScoreboard(room);
    updateWinnerActions(room);
    updateRoomActions();
    updateRope(room);

    if (!room) {
      clearRoomWaitCountdownTimer();
      syncInviteLifecycle();
      syncVoiceFromRoom(null);
      syncReportControls();
      scheduleRoomLayoutSync();
      return;
    }

    if (room.status !== "finished") {
      state.lastFinishedSignature = "";
      removeWinnerOverlay();
    }

    if (isPlayerSide(side) && room.players && room.players[side]) {
      state.questionExhausted = !!room.players[side].exhausted;
    }
    syncVoiceFromRoom(room);
    if (side === "spectator") {
      applySpectatorQuestionSnapshot(room);
    } else {
      updateSpectatorCardSelectionUi();
    }

    if (room.status === "active") {
      if (side === "spectator") {
        setArenaStatus("Live tomosha: o'yin davom etmoqda");
      } else {
        setArenaStatus(
          "To'g'ri javobni toping va arqonni o'z tomoningizga torting",
        );
      }
    } else if (room.status === "ready") {
      setArenaStatus(getArenaWaitingText(room));
    } else if (room.status === "paused") {
      setArenaStatus(
        side === "spectator"
          ? "Pauza: o'yinchilar qayta ulanmoqda"
          : "Pauza: ulanish tiklanmoqda",
      );
    } else if (room.status === "finished") {
      setArenaStatus("Yakunlandi");
      renderQuestion(null);
      var hostScore =
        room.players && room.players.host ? Number(room.players.host.score || 0) : 0;
      var guestScore =
        room.players && room.players.guest ? Number(room.players.guest.score || 0) : 0;
      var winner = resolveDisplayedWinner(
        room.winner,
        hostScore,
        guestScore,
        room.finishReason,
      );
      var finishedSignature =
        String(room.code || state.roomCode || "") +
        "|" +
        String(winner) +
        "|" +
        String(hostScore) +
        "|" +
        String(guestScore);
      if (state.lastFinishedSignature !== finishedSignature) {
        state.lastFinishedSignature = finishedSignature;
        room.winner = winner;
        showWinnerCelebration(winner, room);
      } else if (!winnerWindow?.isOpen) {
        showWinnerCelebration(winner, room);
      }
    } else {
      setArenaStatus(getArenaWaitingText(room));
    }

    if (!state.currentQuestion) {
      renderQuestion(null);
    } else {
      if (broadcast || nextStatus === prevStatus) {
        autoSizeQuestionContent();
      } else {
        fitRoomToWindow();
      }
      syncAnswerButtonsAvailability();
    }

    syncRoomWaitCountdownTimer();
    syncInviteLifecycle();
    syncReportControls();
    scheduleRoomLayoutSync();
  }

  function applyRoomStateIfCurrent(seq, room) {
    if (state.roomStateSeq !== seq) return;
    handleRoomState(room);
  }

  function applySelfAnswer(payload) {
    if (!payload || !els.answersGrid) return;
    if (state.currentQuestion) {
      state.currentQuestion.answered = true;
    }
    var buttons = Array.from(els.answersGrid.querySelectorAll(".answer-btn"));
    buttons.forEach(function (btn, idx) {
      btn.disabled = true;
      if (idx === Number(payload.correctIndex)) {
        btn.classList.add("correct");
      } else if (idx === Number(payload.selectedIndex) && !payload.isCorrect) {
        btn.classList.add("wrong");
      }
    });

    setResultTag(payload.isCorrect ? "To'g'ri!" : "Noto'g'ri", payload.isCorrect ? "correct" : "wrong");
    playSoundEffect(payload.isCorrect ? "puntos" : "fallo");
    state.awaitingAnswer = false;
    state.answerRevealUntil = 0;
    if (state.answerRevealTimer) {
      clearTimeout(state.answerRevealTimer);
      state.answerRevealTimer = null;
    }
    flushPendingQuestion();
  }

  function applyOpponentAnswer(payload) {
    if (!payload || !els.resultText) return;
    if (Date.now() < state.answerRevealUntil) return;
    var side = String(payload.side || "");
    var players =
      state.roomState && state.roomState.players ? state.roomState.players : {};
    var actorName =
      side === "host"
        ? players.host
          ? players.host.name
          : translateText("Owner")
        : players.guest
          ? players.guest.name
          : translateText("Raqib");

    setResultTag(
      translateText(
        payload.isCorrect
          ? ":name to'g'ri javob berdi"
          : ":name noto'g'ri javob berdi",
        { name: actorName },
      ),
      payload.isCorrect ? "correct" : "wrong",
    );
  }

  function applySpectatorAnswer(payload) {
    if (getYouSide() !== "spectator") return;
    var normalized = cacheSpectatorQuestion(
      {
        side: payload && payload.side,
        seq: payload && payload.seq,
        question: payload && payload.question,
        options: payload && payload.options,
        imageUrl: payload && payload.imageUrl,
        imageUnavailable: payload && payload.imageUnavailable,
        answered: true,
        selectedIndex: payload && payload.selectedIndex,
        correctIndex: payload && payload.correctIndex,
        isCorrect: payload && payload.isCorrect,
        playerName: payload && payload.playerName,
      },
      payload && payload.side,
    );
    if (!normalized) return;
    state.spectatorAutoSide = normalized.side;
    updateSpectatorCardSelectionUi();
    renderSpectatorViewForSide(getPreferredSpectatorSide(normalized.side));
  }

  function applySpectatorQuestionSnapshot(room) {
    if (getYouSide() !== "spectator") return;
    var statePack =
      room && room.spectatorQuestions && typeof room.spectatorQuestions === "object"
        ? room.spectatorQuestions
        : null;

    if (statePack) {
      var hostCached = cacheSpectatorQuestion(statePack.host, "host");
      if (!hostCached) {
        setSpectatorQuestionCleared("host");
      }
      var guestCached = cacheSpectatorQuestion(statePack.guest, "guest");
      if (!guestCached) {
        setSpectatorQuestionCleared("guest");
      }

      var active = normalizeQuestionSide(statePack.activeSide);
      if (active) {
        state.spectatorAutoSide = active;
      }
      updateSpectatorCardSelectionUi();
      renderSpectatorViewForSide(getPreferredSpectatorSide(active));
      return;
    }

    var legacy = room && room.spectatorQuestion ? room.spectatorQuestion : null;
    var normalizedLegacy = cacheSpectatorQuestion(legacy, legacy && legacy.side);
    if (!normalizedLegacy) return;
    state.spectatorAutoSide = normalizedLegacy.side;
    updateSpectatorCardSelectionUi();
    renderSpectatorViewForSide(getPreferredSpectatorSide(normalizedLegacy.side));
  }

  async function refreshSocketToken() {
    try {
      var params = new URLSearchParams();
      params.set("_token", String(cfg.csrfToken || ""));
      var response = await fetch(
        cfg.tokenRefreshUrl || "/api/game-online/token",
        {
          method: "POST",
          credentials: "same-origin",
          headers: {
            Accept: "application/json",
            "Content-Type": "application/x-www-form-urlencoded;charset=UTF-8",
            "X-Requested-With": "XMLHttpRequest",
            "X-CSRF-TOKEN": String(cfg.csrfToken || ""),
          },
          body: params.toString(),
        },
      );
      var data = await response.json();
      if (!data || !data.ok || !data.token) return null;
      state.token = String(data.token);
      return state.token;
    } catch (_) {
      return null;
    }
  }

  function applySocketAuth(token) {
    if (!state.socket) return;
    state.socket.auth = {
      token: String(token || state.token || ""),
      roomCode: state.spectatorMode ? "" : state.roomCode || "",
    };
  }

  function clearTokenRotation() {
    if (state.tokenRotationTimer) {
      clearTimeout(state.tokenRotationTimer);
      state.tokenRotationTimer = null;
    }
  }

  function scheduleTokenRotation(expiresAtSec) {
    clearTokenRotation();
    var expiresAt = Number(expiresAtSec || 0);
    if (!Number.isFinite(expiresAt) || expiresAt <= 0) return;

    var waitMs = expiresAt * 1000 - Date.now() - TOKEN_ROTATION_LEAD_MS;
    if (!Number.isFinite(waitMs) || waitMs < 5000) waitMs = 5000;
    state.tokenRotationTimer = setTimeout(rotateSocketToken, waitMs);
  }

  function scheduleTokenRotationRetry() {
    state.tokenRotationFailures += 1;
    if (state.tokenRotationFailures > TOKEN_ROTATION_MAX_RETRIES) return;
    clearTokenRotation();
    state.tokenRotationTimer = setTimeout(rotateSocketToken, 20000);
  }

  async function rotateSocketToken() {
    state.tokenRotationTimer = null;
    if (!state.socket || !state.socket.connected) return;

    var token = await refreshSocketToken();
    if (!token) {
      scheduleTokenRotationRetry();
      return;
    }

    applySocketAuth(token);
    state.socket.emit("session:refresh", { token: token }, function (res) {
      if (res && res.ok) {
        state.tokenRotationFailures = 0;
        scheduleTokenRotation(res.expiresAt);
        return;
      }
      scheduleTokenRotationRetry();
    });
  }

  async function reconnectAfterServerDisconnect() {
    if (!state.socket) return;

    var token = await refreshSocketToken();
    if (!token || !state.socket) {
      setConnectionState("offline", "Session tugagan");
      if (!state.sessionExpiredNotified) {
        state.sessionExpiredNotified = true;
        showAlert("error", "Session tugadi. Sahifani yangilang.");
      }
      return;
    }

    applySocketAuth(token);
    setTimeout(function () {
      if (state.socket) state.socket.connect();
    }, 350);
  }

  function clearRefusedReconnect() {
    clearTimeout(state.refusedReconnectTimer);
    state.refusedReconnectTimer = null;
    state.refusedReconnectCount = 0;
  }

  function scheduleRefusedReconnect() {
    var socket = state.socket;
    if (!socket || socket.active) return;
    clearTimeout(state.refusedReconnectTimer);
    var delay = Math.min(60000, 5000 * Math.pow(2, state.refusedReconnectCount));
    state.refusedReconnectCount += 1;
    state.refusedReconnectTimer = setTimeout(function () {
      if (state.socket === socket && !socket.connected) socket.connect();
    }, delay * (1 + Math.random()));
  }

  function requestHostSubjects() {
    if (!els.subjectSelect) return;
    if (!state.socket || !state.socket.connected || !state.authenticated)
      return;
    state.socket.emit("host:subjects:list", {}, function (res) {
      if (!res || !res.ok || !Array.isArray(res.subjects))
        return;
      state.hostSubjects = res.subjects
        .filter(function (subject) {
          return Number(subject && subject.id ? subject.id : 0) > 0;
        })
        .map(function (subject) {
          return {
            id: String(subject.id || ""),
            name: String(subject.name || ""),
            questionCount: Math.max(0, Number(subject.questionCount) || 0),
            visibility: String(subject.visibility || "").toLowerCase(),
          };
        });
      state.hostSubjectsLoaded = true;
      renderHostSubjectOptions(true);
      applyVisibilityUi();
    });
  }

  function clearQuestionSyncTimer() {
    if (!state.questionSyncTimer) return;
    clearTimeout(state.questionSyncTimer);
    state.questionSyncTimer = null;
  }

  function requestRoomSync(options) {
    var opts = options || {};
    if (state.spectatorMode) return;
    if (!state.socket || !state.socket.connected) return;
    if (!state.roomCode && !getYouSide()) return;
    if (state.syncInFlight && !opts.force) return;

    var now = Date.now();
    if (!opts.force && now - Number(state.lastSyncAt || 0) < 500) return;
    state.syncInFlight = true;
    state.lastSyncAt = now;

    var seq = state.roomStateSeq;

    state.socket.emit("room:sync", {}, function (res) {
      state.syncInFlight = false;
      state.lastSyncAt = Date.now();

      if (!res || !res.ok) {
        if (
          !opts.silent &&
          res &&
          res.error &&
          res.error !== "Roomga ulanmagansiz."
        ) {
          showAlert("error", String(res.error));
        }
        return;
      }

      if (res.side) {
        setYouSide(res.side);
      }
      if (res.state) {
        applyRoomStateIfCurrent(seq, res.state);
      }
    });
  }

  function scheduleQuestionResync(delayMs) {
    if (state.questionSyncTimer) return;
    var waitMs = Math.max(250, Number(delayMs || 450));
    state.questionSyncTimer = setTimeout(function () {
      state.questionSyncTimer = null;
      if (state.spectatorMode) return;
      if (!isPlayerSide(getYouSide())) return;
      if (!state.roomState || state.roomState.status !== "active") return;
      if (state.currentQuestion || state.questionExhausted) return;
      requestRoomSync({ silent: true });
    }, waitMs);
  }

  function handleGameTick(payload) {
    var sec = Number(payload && payload.remainingSec ? payload.remainingSec : 0);
    if (els.timeValue) {
      els.timeValue.textContent = formatRoomTimer(state.roomState, sec);
    }
    var timerEl = els.timeValue ? els.timeValue.closest(".room-timer") : null;
    if (timerEl) {
      timerEl.classList.toggle("is-urgent", sec > 0 && sec <= 30);
    }
  }

  function handleGameEnded(payload) {
    if (!payload) return;
    state.pendingQuestion = null;
    state.answerRevealUntil = 0;
    state.questionExhausted = false;
    if (state.answerRevealTimer) {
      clearTimeout(state.answerRevealTimer);
      state.answerRevealTimer = null;
    }

    var winner = String(payload.winner || "");
    var hs = Number(payload && payload.scores ? payload.scores.host || 0 : 0);
    var gs = Number(payload && payload.scores ? payload.scores.guest || 0 : 0);
    winner = resolveDisplayedWinner(winner, hs, gs, payload.reason);

    if (broadcast) {
      broadcast.endMatch(winner);
    } else {
      playMatchEndSound(winner);
    }
    pauseBackgroundMusic(false);

    if (state.roomState) {
      if (typeof payload.ropePosition === "number") {
        state.roomState.ropePosition = payload.ropePosition;
      }
      if (typeof payload.ropeLimit === "number" && payload.ropeLimit > 0) {
        state.roomState.ropeLimit = payload.ropeLimit;
      }
      if (state.roomState.players && state.roomState.players.host) {
        state.roomState.players.host.score = hs;
      }
      if (state.roomState.players && state.roomState.players.guest) {
        state.roomState.players.guest.score = gs;
      }
      state.roomState.status = "finished";
      state.roomState.winner = winner;
      state.roomState.finishReason = payload.reason;
    }

    state.lastFinishedSignature =
      String(state.roomCode || "") +
      "|" +
      String(winner) +
      "|" +
      String(hs) +
      "|" +
      String(gs);

    renderQuestion(null);
    updateRope(state.roomState);
    updateRoomActions();
    setArenaStatus("Yakunlandi");

    setTimeout(function () {
      if (state.roomState && state.roomState.status === "finished") {
        showWinnerCelebration(winner, state.roomState);
      }
    }, 220);
  }

  function attachSocketListeners(socket) {
    socket.on("connect", function () {
      setConnectionState("online");
      showAlert("", "");
      state.sessionExpiredNotified = false;
      state.originFallbackTried = false;
      clearRefusedReconnect();
      if (state.spectatorMode) {
        resolvePendingWatchToken();
      } else {
        requestHostSubjects();
        resolvePendingInviteToken();
        resolvePendingShareCode();
        syncInviteLifecycle();
        requestRoomSync({ force: true, silent: true });
        subscribeLobby();
      }
    });

    socket.on("lobby:room:upsert", function (payload) {
      applyLobbyUpsert(payload);
    });

    socket.on("lobby:room:remove", function (payload) {
      applyLobbyRemove(payload);
    });

    socket.on("disconnect", function (reason) {
      setConnectionState("connecting");
      disableVoice(false);
      clearTokenRotation();
      markLobbyDisconnected();
      // Socket.IO never auto-reconnects after a server-side disconnect, so an
      // expired realtime token would otherwise strand the client permanently.
      if (String(reason || "") === "io server disconnect") {
        reconnectAfterServerDisconnect();
      }
    });

    socket.on("connect_error", async function (err) {
      var message = String(err && err.message ? err.message : "");
      setConnectionState("connecting", "Qayta ulanmoqda");
      markLobbyDisconnected();
      if (message.toLowerCase().includes("unauthorized")) {
        var token = await refreshSocketToken();
        if (token && state.socket) {
          applySocketAuth(token);
          setTimeout(function () {
            if (state.socket) state.socket.connect();
          }, 350);
          return;
        }
        setConnectionState("offline", "Session tugagan");
        if (!state.sessionExpiredNotified) {
          state.sessionExpiredNotified = true;
          showAlert("error", "Session tugadi. Sahifani yangilang.");
        }
      } else {
        setConnectionState("connecting", "Realtime serverga ulanmoqda");
        scheduleRefusedReconnect();
      }
    });

    socket.on("session:ready", function (payload) {
      state.authenticated = !!(payload && payload.authenticated);
      state.tokenRotationFailures = 0;
      scheduleTokenRotation(payload && payload.expiresAt);
      if (els.hostAuthNote) els.hostAuthNote.hidden = state.authenticated;
      if (els.createRoomBtn) els.createRoomBtn.disabled = !state.authenticated;
      applyVisibilityUi();
      renderPublicRooms();
      subscribeLobby();
      if (state.authenticated && state.createMode === "subject") {
        requestHostSubjects();
      }
    });

    socket.on("room:you", function (payload) {
      if (!payload || !payload.side) return;
      setYouSide(payload.side);
      if (payload.code) {
        setRoomCode(payload.code);
      }
      updateRoomActions();
      syncInviteLifecycle();
      applyTeamTint();
      requestRoomSync({ force: true, silent: true });
    });

    socket.on("room:state", function (room) {
      handleRoomState(room);
      if (
        !state.spectatorMode &&
        isPlayerSide(getYouSide()) &&
        room &&
        room.status === "active" &&
        !state.currentQuestion &&
        !state.questionExhausted
      ) {
        scheduleQuestionResync(450);
      }
    });

    socket.on("room:guest:joined", function (payload) {
      if (getYouSide() !== "host") return;
      var safeCode = String((payload && payload.code) || "").trim();
      if (safeCode && state.roomCode && safeCode !== state.roomCode) return;
      var joinedAt = Number(payload && payload.joinedAt);
      var cueKey = safeCode + "|" + (Number.isFinite(joinedAt) ? String(joinedAt) : "");
      if (cueKey && cueKey === state.lastGuestJoinCueKey) return;
      state.lastGuestJoinCueKey = cueKey;
      playSoundEffect("join");
    });

    socket.on("game:tick", handleGameTick);

    socket.on("game:question", function (payload) {
      renderIncomingQuestion(payload);
    });

    socket.on("game:question:spectator", function (payload) {
      if (getYouSide() !== "spectator") return;
      applySpectatorQuestion(payload);
    });

    socket.on("game:answer:self", function (payload) {
      applySelfAnswer(payload);
    });

    socket.on("game:answer:opponent", function (payload) {
      applyOpponentAnswer(payload);
    });

    socket.on("game:answer:spectator", function (payload) {
      if (getYouSide() !== "spectator") return;
      applySpectatorAnswer(payload);
    });

    socket.on("game:ropeUpdate", function (payload) {
      if (!payload) return;
      if (state.roomState) {
        state.roomState.ropePosition = payload.ropePosition;
        if (payload.ropeLimit) state.roomState.ropeLimit = payload.ropeLimit;
      }
      updateRope(state.roomState);
    });

    socket.on("voice:ready", function (payload) {
      if (!payload || !state.voiceEnabled) return;
      var initiator = String(payload.initiator || "");
      if (initiator === "host" && getYouSide() === "host") {
        maybeStartVoiceOffer();
      }
    });

    socket.on("voice:presence", function (payload) {
      syncVoicePresence(payload);
    });

    socket.on("voice:signal", function (payload) {
      handleVoiceSignal(payload);
    });

    socket.on("game:ended", handleGameEnded);

    socket.on("room:closed", function (payload) {
      var shouldRedirect = !!(payload && payload.redirectToMain);
      var reason = String(payload && payload.reason ? payload.reason : "");
      var message = String(
        payload && payload.message ? payload.message : "Room yopildi.",
      );
      var redirectUrl = String(
        payload && payload.redirectUrl ? payload.redirectUrl : "",
      );

      resetRoomState();
      state.pendingInviteMeta = null;
      state.pendingInviteToken = "";
      removeWinnerOverlay();
      showLobby();
      setJoinCodeLock(false, "");
      if (state.spectatorMode) {
        redirectToMainWithFlashError(message);
        return;
      }
      if (reason === "waiting-timeout") {
        redirectToMain(resolveMainRedirectUrl(redirectUrl));
        return;
      }
      if (shouldRedirect || reason === "finished-close") {
        redirectToMain(resolveMainRedirectUrl(redirectUrl));
        return;
      }

      showAlert("error", message);
    });
  }

  function connectSocket() {
    if (state.bootBlocked) {
      setConnectionState("offline");
      showAlert("error", cfg.bootError || "Server vaqtincha ishlamayapti.");
      return;
    }
    if (typeof window.io !== "function") {
      setConnectionState("offline", "Socket client topilmadi");
      showAlert("error", "Socket client yuklanmadi.");
      return;
    }
    if (state.socket) {
      state.socket.removeAllListeners();
      state.socket.disconnect();
      state.socket = null;
    }

    var serverUrl = String(cfg.socketUrl || "").trim();
    var socketPath =
      String(cfg.socketPath || "/socket.io").trim() || "/socket.io";

    if (!serverUrl) {
      setConnectionState("offline", "Realtime server sozlanmagan");
      showAlert("error", cfg.bootError || "Realtime server sozlanmagan.");
      return;
    }

    setConnectionState("connecting");

    var socket = window.io(serverUrl, {
      path: socketPath,
      transports: ["polling", "websocket"],
      upgrade: true,
      rememberUpgrade: true,
      withCredentials: true,
      timeout: 15000,
      autoConnect: false,
      reconnection: true,
      reconnectionAttempts: Infinity,
      reconnectionDelay: 900,
      reconnectionDelayMax: 6000,
      randomizationFactor: 0.4,
      tryAllTransports: true,
      auth: {
        token: state.token,
        roomCode: state.spectatorMode ? "" : state.roomCode || "",
      },
    });

    attachSocketListeners(socket);
    state.socket = socket;
    socket.connect();
  }

  function submitAnswer(optionIndex) {
    markAudioUserActivated();
    if (!state.socket || !state.currentQuestion || state.awaitingAnswer) return;
    if (!state.roomState || state.roomState.status !== "active") return;

    state.awaitingAnswer = true;
    if (els.answersGrid) {
      var buttons = Array.from(els.answersGrid.querySelectorAll(".answer-btn"));
      buttons.forEach(function (btn) {
        btn.disabled = true;
        if (Number(btn.dataset.index) === Number(optionIndex)) {
          btn.classList.add("selected");
        }
      });
    }
    var actionId =
      Date.now().toString(36) + Math.random().toString(36).slice(2, 8);

    state.socket.emit(
      "game:answer",
      {
        seq: Number(state.currentQuestion.seq || 0),
        optionIndex: Number(optionIndex),
        actionId: actionId,
      },
      function (res) {
        if (!res || !res.ok) {
          state.awaitingAnswer = false;
          if (els.answersGrid) {
            var btns = Array.from(
              els.answersGrid.querySelectorAll(".answer-btn"),
            );
            btns.forEach(function (btn) {
              btn.disabled = false;
              btn.classList.remove("selected");
            });
          }
          showAlert(
            "error",
            "Javob yuborilmadi.",
          );
        }
      },
    );
  }

  async function createRoom() {
    markAudioUserActivated();
    if (state.spectatorMode) return;
    if (!state.socket || !state.socket.connected) {
      showAlert("error", "Socket ulanmagan.");
      return;
    }
    if (!state.authenticated) {
      showAlert("error", "Owner bo'lish uchun login kerak.");
      return;
    }
    if (state.creatingRoom) return;

    var createMode = normalizeCreateMode(state.createMode);
    var subjectId = Number(els.subjectSelect ? els.subjectSelect.value : 0);
    var selectedOps = [];
    var selectedDifficulty = "1";

    if (createMode === "subject") {
      if (!subjectId) {
        showAlert("error", "To'plamni tanlang.");
        return;
      }
    } else {
      selectedOps = getMathOperationsFromUi();
      selectedDifficulty = getMathDifficultyFromUi();
      if (!selectedOps.length) {
        showAlert("error", "Kamida bitta matematik amalni tanlang.");
        return;
      }
    }

    var teamName = sanitizeName(
      els.hostTeamInput ? els.hostTeamInput.value : "",
      cfg.username || "Foydalanuvchi",
    );

    state.creatingRoom = true;
    if (els.createRoomBtn) els.createRoomBtn.disabled = true;
    if (!(await validatePlayerName(teamName, els.alertBox))) {
      state.creatingRoom = false;
      if (els.createRoomBtn) els.createRoomBtn.disabled = false;
      return;
    }

    var opponentType = normalizeOpponentType(state.opponentType);
    var requestedVisibility =
      PUBLIC_ROOMS_ENABLED && opponentType !== "bot"
        ? normalizeRoomVisibility(state.createVisibility)
        : "private";
    var createPayload = {
      mode: createMode,
      teamName: teamName,
      timeLimitSec: state.selectedTime,
      opponentType: opponentType,
      language: currentContentLocale(),
    };
    if (PUBLIC_ROOMS_ENABLED) {
      createPayload.visibility = requestedVisibility;
    }
    if (createMode === "subject") {
      createPayload.subjectId = subjectId;
    } else {
      createPayload.math = {
        operations: selectedOps,
        difficulty: selectedDifficulty,
      };
    }
    if (opponentType === "bot") {
      createPayload.bot = buildBotPayload();
    }

    state.socket.emit(
      "room:create",
      createPayload,
      function (res) {
        state.creatingRoom = false;
        if (els.createRoomBtn) els.createRoomBtn.disabled = false;
        if (!res || !res.ok) {
          showAlert("error", (res && res.error) || "Room yaratib bo'lmadi.");
          return;
        }
        setYouSide(res.youSide || "host");
        setRoomCode(res.code || "");
        handleRoomState(res.state || null);
        renderQuestion(null);
        showRoom();
        announceVisibilityDowngrade(requestedVisibility, res);
        // The "Yaratish" click is a user gesture, so request fullscreen right
        // after entering the room. Best-effort: if the async ack already spent
        // the gesture the browser rejects it silently (auto-fit zoom still
        // centers and maximizes the stage).
        requestAutoFullscreen();
      },
    );
  }

  async function joinRoom() {
    markAudioUserActivated();
    if (state.spectatorMode) return;
    if (!state.socket || !state.socket.connected) {
      showAlert("error", "Socket ulanmagan.", els.joinAlertBox);
      return;
    }
    if (state.joiningRoom) return;

    var inviteMeta = state.pendingInviteMeta;
    var usingInvite = !!(inviteMeta && inviteMeta.token);
    var code = "";

    if (usingInvite) {
      code = String(inviteMeta.code || "").replace(/[^0-9]/g, "").slice(0, 6);
    } else {
      code = String(els.joinCodeInput ? els.joinCodeInput.value : "")
        .replace(/[^0-9]/g, "")
        .slice(0, 6);
      if (!code || code.length !== 6) {
        showAlert("error", "Room kodi noto'g'ri.", els.joinAlertBox);
        return;
      }
    }

    var teamName = sanitizeName(
      els.guestTeamInput ? els.guestTeamInput.value : "",
      "Foydalanuvchi",
    );

    state.joiningRoom = true;
    if (els.joinRoomBtn) els.joinRoomBtn.disabled = true;
    if (!(await validatePlayerName(teamName, els.joinAlertBox))) {
      state.joiningRoom = false;
      if (els.joinRoomBtn) els.joinRoomBtn.disabled = false;
      return;
    }

    var eventName = usingInvite ? "room:joinByInvite" : "room:join";
    var payload = usingInvite
      ? { token: inviteMeta.token, teamName: teamName, ready: true }
      : { code: code, teamName: teamName, ready: true };

    var joinSeq = state.roomStateSeq;

    state.socket.emit(eventName, payload, function (res) {
      state.joiningRoom = false;
      if (els.joinRoomBtn) els.joinRoomBtn.disabled = false;
      if (!res || !res.ok) {
        if (usingInvite) {
          state.pendingInviteToken = "";
          state.pendingInviteMeta = null;
          setJoinCodeLock(false, "");
          showAlert(
            "error",
            (res && res.error) || "Taklif havolasi yaroqsiz yoki band.",
            els.joinAlertBox,
          );
          return;
        }
        showAlert(
          "error",
          (res && res.error) || "Roomga kirib bo'lmadi.",
          els.joinAlertBox,
        );
        return;
      }
      setYouSide(res.youSide || "");
      setRoomCode(res.code || "");
      state.pendingInviteToken = "";
      state.pendingInviteMeta = null;
      setJoinCodeLock(false, "");
      consumeInviteParamFromUrl();
      consumeShareCodeParamFromUrl();
      applyRoomStateIfCurrent(joinSeq, res.state || null);
      showRoom();
    });
  }

  function startGame() {
    markAudioUserActivated();
    if (!state.socket || !state.roomCode || getYouSide() !== "host") return;
    scheduleRoomFitZoom();
    requestAutoFullscreen();
    state.socket.emit("room:start", {}, function (res) {
      if (!res || !res.ok) {
        showAlert("error", "Boshlanmadi.");
        return;
      }
      showAlert("", "");
      setArenaStatus("O'yin boshlandi");
    });
  }

  function resumeGame() {
    markAudioUserActivated();
    if (!state.socket || !state.roomCode || getYouSide() !== "host") return;
    if (state.resumePending) return;
    state.resumePending = true;
    updateRoomActions();

    var resumeSeq = state.roomStateSeq;

    state.socket.emit("room:resume", {}, function (res) {
      state.resumePending = false;
      updateRoomActions();
      if (!res || !res.ok) {
        showAlert(
          "error",
          (res && res.error) || "Davom ettirib bo'lmadi.",
        );
        return;
      }
      if (res.state) {
        applyRoomStateIfCurrent(resumeSeq, res.state);
      }
      requestRoomSync({ force: true, silent: true });
    });
  }

  function leaveRoom(onDone) {
    var finished = false;
    function finalizeLeave() {
      if (finished) return;
      finished = true;
      // Hiding #roomShell (showLobby) while it is the fullscreen element would
      // display:none the fullscreen target and freeze the screen. Drop out of
      // fullscreen first; do not await it, proceed with the reset regardless.
      if (document.fullscreenElement) {
        document.exitFullscreen().catch(function () {});
      }
      disableVoice(false);
      resetRoomState();
      setJoinCodeLock(false, "");
      removeWinnerOverlay();
      renderQuestion(null);
      showLobby();
      if (typeof onDone === "function") onDone();
    }

    if (!state.socket || !state.roomCode) {
      finalizeLeave();
      return;
    }

    var timeoutId = setTimeout(finalizeLeave, 1200);
    state.socket.emit("room:leave", {}, function () {
      clearTimeout(timeoutId);
      finalizeLeave();
    });
  }

  async function copyRoomCode() {
    if (!canUseRoomCodeTools()) return;
    var code = String(state.roomCode || "");
    if (!code) return;
    try {
      await navigator.clipboard.writeText(code);
      if (els.copyCodeBtn) {
        els.copyCodeBtn.classList.add("copied");
        setIconOnly(els.copyCodeBtn, "check");
        setTimeout(function () {
          els.copyCodeBtn.classList.remove("copied");
          setIconOnly(els.copyCodeBtn, "copy");
        }, 2000);
      }
    } catch (_) {
      showAlert("error", "Kod nusxalanmadi.");
    }
  }

  function isPublicRoom(room) {
    return !!room && String(room.visibility || "") === "public";
  }

  function publicRoomsText(key) {
    var value = publicRoomsCopy[key];
    return typeof value === "string" ? value : "";
  }

  function publicRoomsPluralCategory(count) {
    try {
      return new Intl.PluralRules(
        String(document.documentElement.lang || "en"),
      ).select(count);
    } catch (_) {
      return count === 1 ? "one" : "other";
    }
  }

  function publicRoomsCounted(key, count) {
    var safeCount = Math.max(0, Number(count) || 0);
    var forms = publicRoomsCopy[key];
    if (!forms || typeof forms !== "object") return String(safeCount);
    var text = forms[publicRoomsPluralCategory(safeCount)] || forms.other || "";
    return String(text).replace(/:count/g, String(safeCount));
  }

  function currentContentLocale() {
    var locale = String(cfg.currentLocale || document.documentElement.lang || "")
      .toLowerCase()
      .replace(/[^a-z]/g, "")
      .slice(0, 2);
    return locale;
  }

  function lobbyFilterSelect(name) {
    if (!els.publicRoomsFilters) return null;
    return els.publicRoomsFilters.querySelector(
      '[data-public-rooms-filter="' + name + '"]',
    );
  }

  function lobbyOptionLabel(name, value) {
    var select = lobbyFilterSelect(name);
    if (!select) return "";
    var wanted = String(value);
    var options = Array.from(select.options || []);
    for (var i = 0; i < options.length; i += 1) {
      if (String(options[i].value) === wanted) {
        return String(options[i].textContent || "").trim();
      }
    }
    return "";
  }

  function lobbyLanguageLabel(code) {
    var safe = String(code || "")
      .toLowerCase()
      .replace(/[^a-z]/g, "")
      .slice(0, 2);
    if (!safe) return "";
    var options = Array.isArray(cfg.localeOptions) ? cfg.localeOptions : [];
    for (var i = 0; i < options.length; i += 1) {
      if (String(options[i] && options[i].code) === safe) {
        return String((options[i] && options[i].label) || safe.toUpperCase());
      }
    }
    return safe.toUpperCase();
  }

  function readLobbyFiltersFromUi() {
    var modeSelect = lobbyFilterSelect("mode");
    var timeSelect = lobbyFilterSelect("time");
    var languageSelect = lobbyFilterSelect("language");
    var rawTime = timeSelect ? String(timeSelect.value || "") : "";

    return {
      mode: modeSelect && modeSelect.value === "math" ? "math" : modeSelect && modeSelect.value === "subject" ? "subject" : "",
      timeLimitSec: rawTime === "" ? null : Math.max(0, Number(rawTime) || 0),
      language: languageSelect
        ? String(languageSelect.value || "")
            .toLowerCase()
            .replace(/[^a-z]/g, "")
            .slice(0, 2)
        : "",
    };
  }

  function lobbyFilterPayload() {
    var filters = state.lobbyFilters || {};
    return {
      mode: filters.mode || "",
      timeLimitSec: filters.timeLimitSec === null ? "" : filters.timeLimitSec,
      language: filters.language || "",
    };
  }

  function lobbyFiltersActive() {
    var filters = state.lobbyFilters || {};
    return !!filters.mode || !!filters.language || filters.timeLimitSec !== null;
  }

  function normalizeLobbyEntry(raw) {
    if (!raw || typeof raw !== "object") return null;
    var code = String(raw.code || "")
      .replace(/[^0-9]/g, "")
      .slice(0, 6);
    if (code.length !== 6) return null;

    return {
      code: code,
      hostName: String(raw.hostName || "").slice(0, 32),
      mode: normalizeCreateMode(raw.mode),
      subjectName: String(raw.subjectName || "").slice(0, 80),
      questionCount: Math.max(0, Number(raw.questionCount) || 0),
      timeLimitSec: Math.max(0, Number(raw.timeLimitSec) || 0),
      language: String(raw.language || "")
        .toLowerCase()
        .replace(/[^a-z]/g, "")
        .slice(0, 2),
      createdAt: Math.max(0, Number(raw.createdAt) || 0),
      waitDeadlineAt: Math.max(0, Number(raw.waitDeadlineAt) || 0),
    };
  }

  function rememberLobbyLanguage(entry) {
    if (!entry || !entry.language) return false;
    if (state.lobbyLanguages.has(entry.language)) return false;
    state.lobbyLanguages.add(entry.language);
    return true;
  }

  function syncLobbyLanguageOptions() {
    var select = lobbyFilterSelect("language");
    if (!select) return;

    var previous = String(select.value || "");
    var codes = Array.from(state.lobbyLanguages).sort();

    while (select.options.length > 1) {
      select.remove(1);
    }
    codes.forEach(function (code) {
      var option = document.createElement("option");
      option.value = code;
      option.textContent = lobbyLanguageLabel(code);
      select.appendChild(option);
    });

    select.value = codes.indexOf(previous) >= 0 ? previous : "";
    if (select.value !== previous) {
      state.lobbyFilters = readLobbyFiltersFromUi();
    }
  }

  function replaceLobbyEntries(rooms) {
    state.lobbyEntries.clear();
    appendLobbyEntries(rooms);
  }

  // A page under the cursor adds to what is already held. The Map is keyed by
  // code, so a live lobby:room:upsert for a room older than the cursor replaces
  // its entry instead of adding a second card for the same room.
  function appendLobbyEntries(rooms) {
    var list = Array.isArray(rooms) ? rooms : [];
    var languagesChanged = false;
    list.forEach(function (raw) {
      var entry = normalizeLobbyEntry(raw);
      if (!entry) return;
      state.lobbyEntries.set(entry.code, entry);
      if (rememberLobbyLanguage(entry)) languagesChanged = true;
    });
    if (languagesChanged) syncLobbyLanguageOptions();
  }

  function clearLobbyEntries() {
    state.lobbyEntries.clear();
    state.lobbyNodes.clear();
    state.lobbyCursor = "";
    state.lobbyTotal = 0;
    if (els.publicRoomsList) els.publicRoomsList.textContent = "";
  }

  function visibleLobbyEntries() {
    var filters = state.lobbyFilters || {};
    var list = [];

    state.lobbyEntries.forEach(function (entry) {
      if (filters.mode && entry.mode !== filters.mode) return;
      if (filters.language && entry.language !== filters.language) return;
      if (
        filters.timeLimitSec !== null &&
        filters.timeLimitSec !== undefined &&
        entry.timeLimitSec !== filters.timeLimitSec
      ) {
        return;
      }
      list.push(entry);
    });

    list.sort(function (a, b) {
      if (a.createdAt !== b.createdAt) return a.createdAt - b.createdAt;
      if (a.code === b.code) return 0;
      return a.code < b.code ? -1 : 1;
    });

    return list;
  }

  function createLobbyCard(entry) {
    var template = els.publicRoomCardTemplate;
    if (!template || !template.content) return null;

    var node = template.content.firstElementChild
      ? template.content.firstElementChild.cloneNode(true)
      : null;
    if (!node) return null;

    node.setAttribute("data-public-room-code", entry.code);

    var joinBtn = node.querySelector("[data-public-room-join]");
    var signInLink = node.querySelector("[data-public-room-signin]");

    if (state.authenticated) {
      if (signInLink && signInLink.parentNode) {
        signInLink.parentNode.removeChild(signInLink);
      }
      if (joinBtn) {
        joinBtn.addEventListener("click", function () {
          joinPublicRoom(node.getAttribute("data-public-room-code"));
        });
      }
    } else if (joinBtn && joinBtn.parentNode) {
      joinBtn.parentNode.removeChild(joinBtn);
    }

    return node;
  }

  function setLobbyText(el, text) {
    if (!el) return;
    var next = String(text == null ? "" : text);
    if (el.textContent !== next) el.textContent = next;
  }

  function updateLobbyCard(node, entry, nowMs) {
    setLobbyText(node.querySelector("[data-public-room-host]"), entry.hostName);

    var isMath = entry.mode === "math";
    setLobbyText(
      node.querySelector("[data-public-room-subject]"),
      isMath
        ? lobbyOptionLabel("mode", "math")
        : entry.subjectName || lobbyOptionLabel("mode", "subject"),
    );

    var subjectIcon = node.querySelector('[data-public-room-icon="subject"]');
    var mathIcon = node.querySelector('[data-public-room-icon="math"]');
    if (subjectIcon) subjectIcon.classList.toggle("hidden", isMath);
    if (mathIcon) mathIcon.classList.toggle("hidden", !isMath);

    setLobbyText(
      node.querySelector("[data-public-room-questions]"),
      publicRoomsCounted("questions_count", entry.questionCount),
    );

    setLobbyText(
      node.querySelector("[data-public-room-time]"),
      lobbyOptionLabel("time", entry.timeLimitSec) ||
        formatTime(entry.timeLimitSec),
    );

    var languageChip = node.querySelector("[data-public-room-language-chip]");
    var languageLabel = lobbyLanguageLabel(entry.language);
    setLobbyText(
      node.querySelector("[data-public-room-language]"),
      languageLabel,
    );
    if (languageChip) {
      languageChip.classList.toggle("hidden", !languageLabel);
      languageChip.classList.toggle("inline-flex", !!languageLabel);
    }

    var waitedMin =
      entry.createdAt > 0
        ? Math.max(0, Math.floor((nowMs - entry.createdAt) / 60000))
        : 0;
    setLobbyText(
      node.querySelector("[data-public-room-waiting]"),
      publicRoomsCounted("waiting_for", waitedMin),
    );

    var expiring =
      entry.waitDeadlineAt > 0 &&
      entry.waitDeadlineAt - nowMs <= LOBBY_EXPIRING_MS;

    var card = node.querySelector("[data-public-room-card]");
    if (card) {
      card.classList.toggle("border-gray-200", !expiring);
      card.classList.toggle("dark:border-gray-800", !expiring);
      card.classList.toggle("border-warning-200", expiring);
      card.classList.toggle("dark:border-warning-500/30", expiring);
      card.classList.toggle("pointer-events-none", expiring);
    }

    var expiringChip = node.querySelector("[data-public-room-expiring]");
    if (expiringChip) {
      expiringChip.classList.toggle("hidden", !expiring);
      expiringChip.classList.toggle("inline-flex", expiring);
    }

    var joinBtn = node.querySelector("[data-public-room-join]");
    if (joinBtn) joinBtn.disabled = expiring || state.joiningRoom;

    var signInLink = node.querySelector("[data-public-room-signin]");
    if (signInLink) {
      signInLink.setAttribute("aria-disabled", expiring ? "true" : "false");
      if (expiring) signInLink.setAttribute("tabindex", "-1");
      else signInLink.removeAttribute("tabindex");
    }
  }

  function renderPublicRooms() {
    if (!PUBLIC_ROOMS_ENABLED || !els.publicRoomsList) {
      renderPublicRoomsState();
      return;
    }

    if (state.lobbyRenderedAuth !== state.authenticated) {
      state.lobbyRenderedAuth = state.authenticated;
      state.lobbyNodes.clear();
      els.publicRoomsList.textContent = "";
    }

    var entries = visibleLobbyEntries();
    var nowMs = Date.now();
    var visibleCodes = new Set();
    var cursorNode = els.publicRoomsList.firstElementChild;

    entries.forEach(function (entry) {
      visibleCodes.add(entry.code);
      var node = state.lobbyNodes.get(entry.code);
      if (!node) {
        node = createLobbyCard(entry);
        if (!node) return;
        state.lobbyNodes.set(entry.code, node);
      }
      updateLobbyCard(node, entry, nowMs);
      if (node !== cursorNode) {
        els.publicRoomsList.insertBefore(node, cursorNode);
      } else {
        cursorNode = cursorNode.nextElementSibling;
      }
    });

    state.lobbyNodes.forEach(function (node, code) {
      if (visibleCodes.has(code)) return;
      if (node && node.parentNode) node.parentNode.removeChild(node);
      state.lobbyNodes.delete(code);
    });

    state.lobbyVisibleCount = entries.length;
    renderPublicRoomsState();
  }

  function renderPublicRoomsState() {
    if (!PUBLIC_ROOMS_ENABLED || !els.publicRoomsSection) return;

    var active = "loading";
    if (state.lobbyError) {
      active = "offline";
    } else if (!state.lobbyLoaded) {
      active = "loading";
    } else if (state.lobbyVisibleCount > 0) {
      active = "list";
    } else if (lobbyFiltersActive()) {
      active = "empty-filtered";
    } else {
      active = "empty";
    }

    Array.from(
      els.publicRoomsSection.querySelectorAll("[data-public-rooms-state]"),
    ).forEach(function (block) {
      block.classList.toggle(
        "hidden",
        block.getAttribute("data-public-rooms-state") !== active,
      );
    });

    if (els.publicRoomsGuestNote) {
      els.publicRoomsGuestNote.classList.toggle("hidden", state.authenticated);
    }

    if (els.publicRoomsOfflineText) {
      setLobbyText(
        els.publicRoomsOfflineText,
        state.lobbyErrorText || publicRoomsText("offline"),
      );
    }

    if (els.publicRoomsFilters) {
      var hideFilters = active === "offline";
      els.publicRoomsFilters.classList.toggle("hidden", hideFilters);
      els.publicRoomsFilters.classList.toggle("grid", !hideFilters);
    }

    if (els.publicRoomsMore) {
      // The cursor is the server's own "there is more": it is null on the last
      // page, so the control cannot offer a page that does not exist.
      els.publicRoomsMore.classList.toggle(
        "hidden",
        active !== "list" || !state.lobbyCursor,
      );
    }
    if (els.publicRoomsMoreBtn) {
      els.publicRoomsMoreBtn.disabled = state.lobbyPaging;
    }

    if (els.publicRoomsCount) {
      var hideCount = active === "offline";
      els.publicRoomsCount.classList.toggle("hidden", hideCount);
      if (els.publicRoomsCountText && !hideCount) {
        // The live region announces the count, never the cards, so it is only
        // written when the text actually changes.
        var countText =
          active === "loading"
            ? publicRoomsText("loading")
            : publicRoomsCounted("rooms_count", state.lobbyVisibleCount);
        if (els.publicRoomsCountText.textContent !== countText) {
          els.publicRoomsCountText.textContent = countText;
        }
      }
    }
  }

  function startLobbyTick() {
    if (state.lobbyTickTimer) return;
    state.lobbyTickTimer = setInterval(function () {
      if (!state.lobbySubscribed) {
        stopLobbyTick();
        return;
      }
      renderPublicRooms();
    }, LOBBY_TICK_MS);
  }

  function stopLobbyTick() {
    if (!state.lobbyTickTimer) return;
    clearInterval(state.lobbyTickTimer);
    state.lobbyTickTimer = null;
  }

  // Every lobby ack is timed out, and a timeout is handed to the caller as a
  // missing reply so it takes the same refusal branch a server error takes.
  function emitLobby(event, payload, handler) {
    if (!state.socket || !state.socket.connected) return false;
    state.socket
      .timeout(LOBBY_ACK_TIMEOUT_MS)
      .emit(event, payload, function (err, res) {
        handler(err ? null : res);
      });
    return true;
  }

  function failLobby(res) {
    stopLobbyTick();
    state.lobbySubscribing = false;
    state.lobbyPaging = false;
    state.lobbySubscribed = false;
    state.lobbyLoaded = false;
    state.lobbyErrorText = translateText(
      String((res && res.error) || ""),
    ).trim();
    state.lobbyError = true;
    renderPublicRoomsState();
  }

  function subscribeLobby() {
    if (!PUBLIC_ROOMS_ENABLED || !els.publicRoomsSection) return;
    if (state.spectatorMode || state.roomCode) return;
    if (state.lobbySubscribing || state.lobbySubscribed) return;

    if (!state.socket || !state.socket.connected) {
      renderPublicRoomsState();
      return;
    }

    state.lobbySubscribing = true;
    state.lobbyError = false;
    state.lobbyErrorText = "";
    renderPublicRoomsState();

    emitLobby(
      "lobby:subscribe",
      { filters: lobbyFilterPayload() },
      function (res) {
        state.lobbySubscribing = false;
        if (!res || !res.ok) {
          failLobby(res);
          return;
        }
        state.lobbySubscribed = true;
        state.lobbyLoaded = true;
        state.lobbyErrorText = "";
        state.lobbyCursor = String(res.cursor || "");
        state.lobbyTotal = Math.max(0, Number(res.total) || 0);
        replaceLobbyEntries(res.rooms);
        startLobbyTick();
        renderPublicRooms();
      },
    );
  }

  function unsubscribeLobby() {
    if (!PUBLIC_ROOMS_ENABLED) return;

    var wasActive = state.lobbySubscribed || state.lobbySubscribing;
    if (!wasActive && !state.lobbyLoaded && !state.lobbyEntries.size) return;
    stopLobbyTick();
    state.lobbySubscribed = false;
    state.lobbySubscribing = false;
    state.lobbyPaging = false;
    state.lobbyLoaded = false;
    clearLobbyEntries();
    state.lobbyVisibleCount = 0;

    if (wasActive) {
      emitLobby("lobby:unsubscribe", {}, function () {});
    }
    renderPublicRoomsState();
  }

  function markLobbyDisconnected() {
    if (!PUBLIC_ROOMS_ENABLED || !els.publicRoomsSection) return;
    if (state.roomCode || state.spectatorMode) return;
    if (state.lobbyError && !state.lobbySubscribed && !state.lobbySubscribing) {
      return;
    }
    stopLobbyTick();
    state.lobbySubscribed = false;
    state.lobbySubscribing = false;
    state.lobbyPaging = false;
    state.lobbyLoaded = false;
    state.lobbyError = true;
    state.lobbyErrorText = "";
    clearLobbyEntries();
    state.lobbyVisibleCount = 0;
    renderPublicRoomsState();
  }

  function refreshLobbyPage() {
    if (!state.lobbySubscribed) {
      renderPublicRooms();
      return;
    }

    // A refresh is page one again, so the cursor a later page would build on is
    // dropped before the request rather than after its ack.
    state.lobbyCursor = "";
    state.lobbyPaging = true;

    var sent = emitLobby(
      "lobby:page",
      { cursor: "", filters: lobbyFilterPayload() },
      function (res) {
        if (!res || !res.ok) {
          failLobby(res);
          return;
        }
        state.lobbyPaging = false;
        state.lobbyCursor = String(res.cursor || "");
        state.lobbyTotal = Math.max(0, Number(res.total) || 0);
        replaceLobbyEntries(res.rooms);
        renderPublicRooms();
      },
    );

    if (!sent) {
      state.lobbyPaging = false;
      renderPublicRooms();
    }
  }

  // The cursor the last page acked is the only input: it is the (createdAt, code)
  // pair the server sorts by, so a page asked for with an empty cursor would
  // re-read page one and the rooms past it would stay unreachable.
  function loadMoreLobbyPage() {
    if (!state.lobbySubscribed || state.lobbyPaging) return;
    if (!state.lobbyCursor) return;

    state.lobbyPaging = true;
    renderPublicRoomsState();

    var sent = emitLobby(
      "lobby:page",
      { cursor: state.lobbyCursor, filters: lobbyFilterPayload() },
      function (res) {
        if (!res || !res.ok) {
          failLobby(res);
          return;
        }
        state.lobbyPaging = false;
        state.lobbyCursor = String(res.cursor || "");
        state.lobbyTotal = Math.max(0, Number(res.total) || 0);
        appendLobbyEntries(res.rooms);
        renderPublicRooms();
      },
    );

    if (!sent) markLobbyDisconnected();
  }

  function applyLobbyFilters() {
    state.lobbyFilters = readLobbyFiltersFromUi();
    renderPublicRooms();
    refreshLobbyPage();
  }

  function clearLobbyFilters() {
    ["mode", "time", "language"].forEach(function (name) {
      var select = lobbyFilterSelect(name);
      if (select) select.value = "";
    });
    applyLobbyFilters();
  }

  function applyLobbyUpsert(payload) {
    if (!PUBLIC_ROOMS_ENABLED || !state.lobbySubscribed) return;
    var entry = normalizeLobbyEntry(payload);
    if (!entry) return;
    state.lobbyEntries.set(entry.code, entry);
    if (rememberLobbyLanguage(entry)) syncLobbyLanguageOptions();
    renderPublicRooms();
  }

  function applyLobbyRemove(payload) {
    if (!PUBLIC_ROOMS_ENABLED) return;
    var code = String((payload && payload.code) || "")
      .replace(/[^0-9]/g, "")
      .slice(0, 6);
    if (code.length !== 6) return;
    if (!state.lobbyEntries.delete(code)) return;
    renderPublicRooms();
  }

  function notifyPublicRoomUnavailable() {
    var message = publicRoomsText("room_filled");
    if (!message) return;
    window.dispatchEvent(
      new CustomEvent("toast", {
        detail: { type: "error", message: message },
      }),
    );
  }

  async function joinPublicRoom(code) {
    markAudioUserActivated();
    var safeCode = String(code || "")
      .replace(/[^0-9]/g, "")
      .slice(0, 6);
    if (safeCode.length !== 6) return;

    if (!state.authenticated) {
      window.location.href = String(cfg.loginUrl || "/");
      return;
    }
    if (state.joiningRoom || state.spectatorMode) return;
    if (!state.socket || !state.socket.connected) {
      markLobbyDisconnected();
      return;
    }

    var teamName = sanitizeName(cfg.username || "", "Foydalanuvchi");

    state.joiningRoom = true;
    renderPublicRooms();

    if (!(await validatePlayerName(teamName, null))) {
      state.joiningRoom = false;
      renderPublicRooms();
      return;
    }

    var joinSeq = state.roomStateSeq;

    state.socket.emit(
      "room:join",
      { code: safeCode, teamName: teamName, ready: true },
      function (res) {
        state.joiningRoom = false;
        if (!res || !res.ok) {
          state.lobbyEntries.delete(safeCode);
          renderPublicRooms();
          notifyPublicRoomUnavailable();
          refreshLobbyPage();
          return;
        }
        setYouSide(res.youSide || "");
        setRoomCode(res.code || "");
        applyRoomStateIfCurrent(joinSeq, res.state || null);
        showRoom();
      },
    );
  }

  function openCreateModalForPublicRoom() {
    if (els.openCreateModal) {
      setCreateVisibility("public");
      els.openCreateModal.click();
    }
  }

  function normalizeRoomVisibility(value) {
    return String(value || "").toLowerCase() === "public" ? "public" : "private";
  }

  function setCreateVisibility(value) {
    state.createVisibility = normalizeRoomVisibility(value);
    applyVisibilityUi();
  }

  // D-1(a): a private set may never back a public room, so the gate is applied
  // to the option list itself. An absent `visibility` is treated as not public:
  // the least-privileged reading of a missing value.
  function publicSetGateActive() {
    return (
      PUBLIC_ROOMS_ENABLED &&
      !!els.roomVisibilityField &&
      normalizeOpponentType(state.opponentType) !== "bot" &&
      normalizeRoomVisibility(state.createVisibility) === "public"
    );
  }

  function hostSubjectOptionLabel(subject) {
    return translateText(":name (:count ta savol)", {
      name: subject.name || translateText("Savollar to'plami"),
      count: subject.questionCount,
    });
  }

  function renderHostSubjectOptions(force) {
    if (!els.subjectSelect || !state.hostSubjectsLoaded) return;

    var gated = publicSetGateActive();
    if (!force && state.hostSubjectsGated === gated) return;
    state.hostSubjectsGated = gated;

    var previous = String(els.subjectSelect.value || "");
    var subjects = state.hostSubjects;
    var eligibleCount = 0;

    els.subjectSelect.textContent = "";

    var placeholder = document.createElement("option");
    placeholder.value = "";
    placeholder.textContent = translateText("To'plamni tanlang");
    els.subjectSelect.appendChild(placeholder);

    subjects.forEach(function (subject) {
      var option = document.createElement("option");
      var label = hostSubjectOptionLabel(subject);
      option.value = subject.id;
      if (gated && subject.visibility !== "public") {
        option.disabled = true;
        option.textContent =
          interpolateText(publicRoomsText("set_option_not_public"), {
            label: label,
          }) || label;
      } else {
        option.textContent = label;
        eligibleCount += 1;
      }
      els.subjectSelect.appendChild(option);
    });

    if (!subjects.length || (gated && eligibleCount === 0)) {
      var empty = document.createElement("option");
      empty.value = "";
      var noSetsText = translateText("Siz yaratgan savollar to'plami topilmadi");
      empty.textContent = subjects.length
        ? publicRoomsText("no_public_sets") || noSetsText
        : noSetsText;
      els.subjectSelect.appendChild(empty);
    }

    var keepPrevious =
      !!previous &&
      subjects.some(function (subject) {
        return subject.id === previous;
      });
    els.subjectSelect.value = keepPrevious ? previous : "";
  }

  function selectedHostSubjectVisibility() {
    var id = String(els.subjectSelect ? els.subjectSelect.value : "");
    if (!id) return "";
    for (var i = 0; i < state.hostSubjects.length; i += 1) {
      if (state.hostSubjects[i].id === id) {
        return state.hostSubjects[i].visibility;
      }
    }
    return "";
  }

  function applyVisibilityUi() {
    renderHostSubjectOptions(false);
    if (!PUBLIC_ROOMS_ENABLED || !els.roomVisibilityField) return;

    var isBot = normalizeOpponentType(state.opponentType) === "bot";
    var effectiveVisibility = isBot
      ? "private"
      : normalizeRoomVisibility(state.createVisibility);
    var isPublic = effectiveVisibility === "public";

    if (els.roomVisibilityButtons) {
      Array.from(
        els.roomVisibilityButtons.querySelectorAll("button[data-visibility]"),
      ).forEach(function (btn) {
        var active =
          normalizeRoomVisibility(btn.dataset.visibility) ===
          effectiveVisibility;
        btn.classList.toggle("active", active);
        btn.setAttribute("aria-pressed", active ? "true" : "false");
        btn.disabled = isBot;
      });
    }

    if (els.roomVisibilityBotHint) {
      els.roomVisibilityBotHint.classList.toggle("hidden", !isBot);
    }

    if (els.roomVisibilityVoiceHint) {
      els.roomVisibilityVoiceHint.classList.toggle("hidden", !isPublic);
    }

    var selectedSetId = String(els.subjectSelect ? els.subjectSelect.value : "");
    var blockedSet =
      !isBot &&
      isPublic &&
      normalizeCreateMode(state.createMode) === "subject" &&
      !!selectedSetId &&
      selectedHostSubjectVisibility() !== "public";

    if (els.roomVisibilitySetNote) {
      els.roomVisibilitySetNote.classList.toggle("hidden", !blockedSet);
    }
    if (els.createRoomBtn) {
      els.createRoomBtn.disabled = !state.authenticated || blockedSet;
    }
  }

  function syncPublicRoomWaitingNote() {
    if (!PUBLIC_ROOMS_ENABLED || !els.publicRoomWaitingNote) return;
    var room = state.roomState;
    var show =
      isPublicRoom(room) &&
      getYouSide() === "host" &&
      String(room.status || "") === "waiting" &&
      !hasGuest();
    els.publicRoomWaitingNote.classList.toggle("hidden", !show);
  }

  function syncReportControls() {
    if (!els.reportBtn) return;
    var side = getYouSide();
    var show =
      PUBLIC_ROOMS_ENABLED &&
      isPublicRoom(state.roomState) &&
      !!state.roomCode &&
      !state.spectatorMode &&
      (side === "host" || side === "guest") &&
      hasGuest();
    els.reportBtn.classList.toggle("hidden", !show);
    if (els.winnerReportBtn) els.winnerReportBtn.hidden = !show;
  }

  function selectedReportReason() {
    if (!els.reportReasonList) return "";
    var checked = els.reportReasonList.querySelector(
      'input[name="reportReason"]:checked',
    );
    return checked ? String(checked.value || "") : "";
  }

  function submitRoomReport() {
    if (!state.socket || !state.roomCode) {
      showAlert("error", "Shikoyat yuborilmadi.");
      return;
    }
    var reason = selectedReportReason();
    if (!reason) {
      showAlert("error", "Shikoyat sababi noto'g'ri.");
      return;
    }
    if (!state.socket.connected) {
      showAlert("error", "Shikoyat yuborilmadi.");
      return;
    }
    if (els.confirmReportBtn) els.confirmReportBtn.disabled = true;
    state.socket
      .timeout(LOBBY_ACK_TIMEOUT_MS)
      .emit("room:report", { reason: reason }, function (err, res) {
        if (els.confirmReportBtn) els.confirmReportBtn.disabled = false;
        closeModal(els.reportModal);
        if (!err && res && res.ok) {
          showAlert("success", "Shikoyat yuborildi.");
          return;
        }
        showAlert(
          "error",
          (res && res.error) || "Shikoyat yuborilmadi.",
        );
      });
  }

  function announceVisibilityDowngrade(requestedVisibility, res) {
    if (!PUBLIC_ROOMS_ENABLED) return;
    if (normalizeRoomVisibility(requestedVisibility) !== "public") return;
    if (normalizeRoomVisibility(res && res.visibility) === "public") return;

    var notice =
      translateText(String((res && res.visibilityNotice) || "")) ||
      publicRoomsText("lobby_full");
    if (!notice) return;

    window.dispatchEvent(
      new CustomEvent("toast", {
        detail: { type: "error", message: notice },
      }),
    );
  }

  function bindUi() {
    if (els.openCreateModal)
      els.openCreateModal.addEventListener("click", function (event) {
        event.preventDefault();
        showAlert("", "", els.alertBox);
        syncMathButtonsFromState();
        applyCreateModeUi();
        applyOpponentUi();
        applyBotUi();
        if (state.authenticated && state.createMode === "subject") {
          requestHostSubjects();
        }
        openModal(els.createModal);
      });
    if (els.openJoinModal)
      els.openJoinModal.addEventListener("click", function (event) {
        event.preventDefault();
        if (!state.pendingInviteMeta) {
          setJoinCodeLock(false, "");
          showAlert("", "", els.joinAlertBox);
        }
        closeQrScannerPanel();
        setQrScannerStatus("QR kodni kamera oldida ushlab turing");
        openModal(els.joinModal);
      });
    if (els.closeCreateModal)
      els.closeCreateModal.addEventListener("click", function () {
        closeModal(els.createModal);
      });
    if (els.closeJoinModal)
      els.closeJoinModal.addEventListener("click", function () {
        closeModal(els.joinModal);
      });
    if (els.cancelCreateModal)
      els.cancelCreateModal.addEventListener("click", function () {
        closeModal(els.createModal);
      });
    if (els.cancelJoinModal)
      els.cancelJoinModal.addEventListener("click", function () {
        closeModal(els.joinModal);
      });
    if (els.closeInviteQrModal)
      els.closeInviteQrModal.addEventListener("click", function () {
        closeModal(els.inviteQrModal);
      });

    if (els.timeButtons) {
      els.timeButtons.addEventListener("click", function (event) {
        var btn = event.target.closest("button[data-time]");
        if (!btn) return;
        var value = Number(btn.dataset.time || 0);
        if ([0, 60, 180, 300, 600].indexOf(value) === -1) return;
        state.selectedTime = value;
        var allBtns = els.timeButtons.querySelectorAll("button[data-time]");
        allBtns.forEach(function (node) {
          node.classList.toggle("active", node === btn);
        });
      });
    }

    if (els.modeButtons) {
      els.modeButtons.addEventListener("click", function (event) {
        var btn = event.target.closest("button[data-mode]");
        if (!btn) return;
        setCreateMode(btn.dataset.mode);
      });
    }

    if (els.opponentButtons) {
      els.opponentButtons.addEventListener("click", function (event) {
        var btn = event.target.closest("button[data-opponent]");
        if (!btn) return;
        setOpponentType(btn.dataset.opponent);
      });
    }

    if (els.botDifficultyButtons) {
      els.botDifficultyButtons.addEventListener("click", function (event) {
        var btn = event.target.closest("button[data-bot-diff]");
        if (!btn) return;
        setBotDifficulty(btn.dataset.botDiff);
      });
    }

    if (els.botAdvancedToggle) {
      els.botAdvancedToggle.addEventListener("click", function () {
        state.botAdvancedOpen = !state.botAdvancedOpen;
        applyBotUi();
      });
    }

    if (els.botAccuracyRange) {
      els.botAccuracyRange.addEventListener("input", function () {
        state.botAccuracyPercent = clamp(Number(els.botAccuracyRange.value), 20, 100);
        if (els.botAccuracyValue) {
          els.botAccuracyValue.textContent =
            String(Math.round(state.botAccuracyPercent)) + "%";
        }
      });
    }

    if (els.botReactionRange) {
      els.botReactionRange.addEventListener("input", function () {
        state.botReactionPercent = clamp(Number(els.botReactionRange.value), 0, 100);
        if (els.botReactionValue) {
          els.botReactionValue.textContent = botReactionLabel(
            state.botReactionPercent,
          );
        }
      });
    }

    if (els.mathOperationButtons) {
      els.mathOperationButtons.addEventListener("click", function (event) {
        var btn = event.target.closest(".operation-btn[data-op]");
        if (!btn) return;
        var op = String(btn.dataset.op || "").trim();
        if (MATH_OPERATIONS.indexOf(op) === -1) return;
        btn.classList.toggle("active");
        state.selectedMathOperations = getMathOperationsFromUi();
      });
    }

    if (els.mathDifficultyButtons) {
      els.mathDifficultyButtons.addEventListener("click", function (event) {
        var btn = event.target.closest("button[data-level]");
        if (!btn) return;
        var level = normalizeMathDifficulty(btn.dataset.level);
        state.selectedMathDifficulty = level;
        Array.from(
          els.mathDifficultyButtons.querySelectorAll("button[data-level]"),
        ).forEach(function (node) {
          node.classList.toggle(
            "active",
            String(node.dataset.level || "") === level,
          );
        });
      });
    }

    if (els.createRoomBtn)
      els.createRoomBtn.addEventListener("click", createRoom);
    if (els.joinRoomBtn) els.joinRoomBtn.addEventListener("click", joinRoom);
    if (els.startBtn) els.startBtn.addEventListener("click", startGame);
    if (els.resumeBtn) els.resumeBtn.addEventListener("click", resumeGame);
    if (els.leaveBtn)
      els.leaveBtn.addEventListener("click", function () {
        openModal(els.leaveConfirmModal);
      });
    if (els.confirmLeaveBtn)
      els.confirmLeaveBtn.addEventListener("click", function () {
        closeModal(els.leaveConfirmModal);
        leaveRoom(function () {
          if (state.spectatorMode) {
            redirectToMain(cfg.mainUrl || "/game/online");
          }
        });
      });
    if (els.cancelLeaveBtn)
      els.cancelLeaveBtn.addEventListener("click", function () {
        closeModal(els.leaveConfirmModal);
      });
    if (els.closeLeaveConfirmModal)
      els.closeLeaveConfirmModal.addEventListener("click", function () {
        closeModal(els.leaveConfirmModal);
      });
    if (els.reportBtn)
      els.reportBtn.addEventListener("click", function () {
        openModal(els.reportModal);
      });
    if (els.winnerReportBtn)
      els.winnerReportBtn.addEventListener("click", function () {
        els.winnerReportBtn.focus({ preventScroll: true });
        openModal(els.reportModal);
      });
    if (els.confirmReportBtn)
      els.confirmReportBtn.addEventListener("click", submitRoomReport);
    if (els.cancelReportBtn)
      els.cancelReportBtn.addEventListener("click", function () {
        closeModal(els.reportModal);
      });
    if (els.closeReportModal)
      els.closeReportModal.addEventListener("click", function () {
        closeModal(els.reportModal);
      });
    if (els.winnerCloseBtn)
      els.winnerCloseBtn.addEventListener("click", closeFinishedGame);
    if (els.winnerRematchBtn)
      els.winnerRematchBtn.addEventListener("click", function () {
        if (rematchPending) return;
        rematchPending = true;
        els.winnerRematchBtn.setAttribute("aria-busy", "true");
        requestRematch(function () {
          rematchPending = false;
          els.winnerRematchBtn.removeAttribute("aria-busy");
        });
      });
    if (els.copyCodeBtn)
      els.copyCodeBtn.addEventListener("click", copyRoomCode);
    if (els.qrCodeBtn)
      els.qrCodeBtn.addEventListener("click", function () {
        if (!canHostCreateInvite()) {
          showAlert("error", "QR faqat host uchun va bo'sh slotda ishlaydi.");
          return;
        }
        requestInviteToken(true);
      });
    if (els.shareInviteBtn)
      els.shareInviteBtn.addEventListener("click", function () {
        if (!canHostCreateInvite()) {
          showAlert("error", "Havola faqat host uchun va bo'sh slotda ishlaydi.");
          return;
        }
        shareInviteLink();
      });
    if (els.spectatorLinkBtn)
      els.spectatorLinkBtn.addEventListener("click", function () {
        if (!canPlayerCreateWatchLink()) {
          showAlert("error", "Tomosha havolasi faqat host yoki guest uchun mavjud.");
          return;
        }
        shareWatchLink().catch(function () {});
      });
    if (els.copyInviteLinkBtn)
      els.copyInviteLinkBtn.addEventListener("click", copyInviteLink);
    if (els.hostCard)
      els.hostCard.addEventListener("click", function () {
        if (getYouSide() !== "spectator") return;
        setSpectatorPinnedSide("host");
      });
    if (els.guestCard)
      els.guestCard.addEventListener("click", function () {
        if (getYouSide() !== "spectator") return;
        setSpectatorPinnedSide("guest");
      });
    if (els.followAutoBtn)
      els.followAutoBtn.addEventListener("click", function () {
        setSpectatorFollowMode("auto");
      });
    if (els.followHostBtn)
      els.followHostBtn.addEventListener("click", function () {
        setSpectatorFollowMode("host");
      });
    if (els.followGuestBtn)
      els.followGuestBtn.addEventListener("click", function () {
        setSpectatorFollowMode("guest");
      });
    if (els.voiceToggleBtn)
      els.voiceToggleBtn.addEventListener("click", function () {
        toggleVoice();
      });
    if (els.openQrScannerBtn)
      els.openQrScannerBtn.addEventListener("click", function () {
        startQrScanner();
      });
    if (els.closeQrScannerBtn)
      els.closeQrScannerBtn.addEventListener("click", function () {
        closeQrScannerPanel();
      });

    if (els.roomVisibilityButtons) {
      els.roomVisibilityButtons.addEventListener("click", function (event) {
        var btn = event.target.closest("button[data-visibility]");
        if (!btn) return;
        setCreateVisibility(btn.dataset.visibility);
      });
    }

    if (els.subjectSelect) {
      els.subjectSelect.addEventListener("change", applyVisibilityUi);
    }

    if (els.publicRoomsFilters) {
      els.publicRoomsFilters.addEventListener("change", function (event) {
        if (!event.target.closest("[data-public-rooms-filter]")) return;
        applyLobbyFilters();
      });
    }

    if (els.publicRoomsClearFiltersBtn) {
      els.publicRoomsClearFiltersBtn.addEventListener(
        "click",
        clearLobbyFilters,
      );
    }

    if (els.publicRoomsMoreBtn) {
      els.publicRoomsMoreBtn.addEventListener("click", loadMoreLobbyPage);
    }

    if (els.publicRoomsCreateBtn) {
      els.publicRoomsCreateBtn.addEventListener(
        "click",
        openCreateModalForPublicRoom,
      );
    }

    if (els.joinCodeInput) {
      els.joinCodeInput.addEventListener("input", function () {
        if (els.joinCodeInput.readOnly) return;
        els.joinCodeInput.value = String(els.joinCodeInput.value || "")
          .replace(/[^0-9]/g, "")
          .slice(0, 6);
      });
    }
  }

  function connectBroadcast() {
    var serverUrl = String(cfg.socketUrl || "").trim().replace(/\/+$/, "");
    var close = function (reason) {
      broadcast.close(reason);
      pauseBackgroundMusic(false);
      if (state.socket) state.socket.disconnect();
    };

    if (state.bootBlocked || !serverUrl) {
      close("lost");
      return;
    }

    var socket = window.io(serverUrl + "/live-broadcast", {
      path: String(cfg.socketPath || "/socket.io").trim() || "/socket.io",
      transports: ["websocket"],
      reconnection: false,
      autoConnect: false,
      auth: { ticket: broadcastOrder.ticket },
    });

    broadcastOrder.ticket = "";
    socket.on("room:state", function (room) {
      if (!room) return;
      var players = room.players || {};
      broadcast.applyState(
        room,
        resolveDisplayedWinner(
          room.winner,
          players.host && players.host.score,
          players.guest && players.guest.score,
          room.finishReason,
        ),
      );
      handleRoomState(room);
    });
    socket.on("game:question:spectator", applySpectatorQuestion);
    socket.on("game:answer:spectator", function (payload) {
      broadcast.answered(payload || {});
      applySpectatorAnswer(payload);
    });
    socket.on("game:tick", handleGameTick);
    socket.on("game:ended", handleGameEnded);
    socket.on("live:beat", broadcast.beat);
    socket.on("live:closed", function (payload) {
      close(payload && payload.reason);
    });
    socket.on("disconnect", function () {
      close("lost");
    });
    socket.on("connect_error", function () {
      close("lost");
    });
    state.socket = socket;
    socket.connect();
  }

  function bootstrapBroadcast() {
    broadcast = createBroadcast({
      caption: broadcastOrder.caption,
      topbar: els.roomTopbar,
      soundBaseUrl: normalizeSoundBaseUrl(cfg.soundBaseUrl),
      soundOrder: broadcastOrder.sound,
      setMusic: function (percent) {
        state.volumePercent = percent;
        syncBackgroundMusicSettings();
      },
    });
    els.subjectName.after(els.spectatorFeedbackRow);
    state.pendingWatchToken = "";
    soundFx.userActivated = true;
    winnerWindow = createResultWindow(els.winnerModal, {
      confetti: true,
      layerAbove: null,
      beside: null,
    });
    warmMedia([els.backgroundMusic, els.blueWinVideo, els.redWinVideo]);
    setYouSide("spectator");
    document.fonts.ready.then(autoSizeQuestionContent);
    document.fonts.addEventListener("loadingdone", autoSizeQuestionContent);
    connectBroadcast();
  }

  function bootstrap() {
    consumePendingFlashError();
    restoreRoomSession();
    bindUi();
    bindAudioUnlock();
    setupViewControls();
    syncMathButtonsFromState();
    state.lobbyFilters = readLobbyFiltersFromUi();
    applyCreateModeUi();
    applyOpponentUi();
    applyBotUi();
    if (state.bootBlocked) state.lobbyError = true;
    showLobby();
    setConnectionState("connecting");
    setJoinCodeLock(false, "");
    setQrScannerStatus("QR kodni kamera oldida ushlab turing");
    updateInviteButtons();

    if (els.hostAuthNote) els.hostAuthNote.hidden = state.authenticated;
    if (els.createRoomBtn) els.createRoomBtn.disabled = !state.authenticated;
    if (els.loginLink && cfg.loginUrl)
      els.loginLink.href = String(cfg.loginUrl);
    if (els.hostTeamInput && cfg.username) {
      els.hostTeamInput.value = sanitizeName(cfg.username, "Foydalanuvchi");
    }

    loadBadWords();

    window.addEventListener("resize", function () {
      autoSizeQuestionContent();
      scheduleRoomLayoutSync();
    });

    if (state.spectatorMode) {
      state.pendingInviteToken = "";
      state.pendingInviteMeta = null;
      setJoinCodeLock(false, "");
      showAlert("", "", els.joinAlertBox);
    } else if (state.pendingInviteToken) {
      openModal(els.joinModal);
      showAlert("success", "Taklif havolasi tekshirilmoqda...", els.joinAlertBox);
    } else {
      applyPendingShareCodeFromUrl();
    }

    updateVoiceControls();
    updateSpectatorCardSelectionUi();
    // A persisted room is rejoined silently: the connection pill already shows
    // "connecting" and the room view appears once state arrives. The old success
    // toast lingered over the reconnected game (clearing the inline alert box
    // does not dismiss an already-dispatched toast) and mislabeled a same-room
    // refresh as reconnecting to a "previous" room, so it was removed.
    if (state.bootBlocked) {
      showAlert("error", cfg.bootError || "Server vaqtincha ishlamayapti.");
      return;
    }
    scheduleRoomLayoutSync();
    connectSocket();
  }

  if (broadcastOrder) {
    bootstrapBroadcast();
  } else {
    bootstrap();
  }
})();
