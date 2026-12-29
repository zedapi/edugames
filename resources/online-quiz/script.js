import { bindPressFeedback } from "../js/lib/press-feedback.js";
import { createSettingsCard, setSwitch } from "../js/lib/settings-card.js";

(function () {
  "use strict";

  var cfg = window.__ONLINE_QUIZ__ || {};
  var gsapLib = window.__OQ_GSAP__ || null;
  var storageKey = "edugames:online-quiz:session";
  var prefsKey = "edugames:online-quiz:prefs";
  var finalSeenKey = "edugames:online-quiz:final-seen";
  var sessionTtlMs = 1000 * 60 * 60 * 4;
  var translations =
    cfg.translations && typeof cfg.translations === "object"
      ? cfg.translations
      : {};

  var TOKEN_ROTATION_LEAD_MS = 60000;
  var TOKEN_ROTATION_MAX_RETRIES = 5;
  var SEAT_RETRY_MAX = 6;
  var SEAT_RETRY_BASE_MS = 5000;
  var SEAT_RETRY_CAP_MS = 60000;

  var iconTemplates = new Map(
    Array.prototype.map.call(
      document.querySelectorAll("[data-icon-template]"),
      function (template) {
        return [template.getAttribute("data-icon-template"), template];
      },
    ),
  );

  function icon(name) {
    var template = iconTemplates.get(String(name || ""));
    return template ? template.innerHTML : "";
  }


  var state = {
    socket: null,
    hostAwayTimer: 0,
    hostAwayActive: false,
    roomExpiryKey: "",
    roomExpiryCardKey: "",
    roomExpiryDismissed: false,
    connected: false,
    tokenRotationTimer: null,
    tokenRotationFailures: 0,
    refusedReconnectTimer: null,
    refusedReconnectCount: 0,
    seatRetryTimer: null,
    seatRetryCount: 0,
    seatRetryTurn: 0,
    seatNoticeTarget: null,
    joining: false,
    pinChecking: false,
    autoPinCheckAttempted: false,
    role: "guest",
    pin: "",
    pinVerified: "",
    participantId: "",
    reconnectToken: "",
    hostSubjectId: 0,
    selectedAvatar: "rocket",
    questionEndsAt: 0,
    questionDurationMs: 0,
    timerId: 0,
    scanner: {
      stream: null,
      running: false,
      rafId: 0,
      detector: null,
    },
    lastStatus: "",
    currentStatus: "",
    lastQuestionKey: "",
    lastResultPhaseKey: "",
    lastAnsweredCount: 0,
    top5ReorderId: 0,
    top5CountdownId: 0,
    top5CountdownKey: "",
    top5CountdownDurationMs: 0,
    top5BoardRevealId: 0,
    top5BoardRevealKey: "",
    top5EndsAt: 0,
    top5SnapshotById: {},
    top5ShownKey: "",
    answeredSfxCounter: 0,
    finalRevealTimerIds: [],
    finalRevealTimeline: null,
    layoutSyncRaf: 0,
    waitingLayoutSyncRaf: 0,
    endingInProgress: false,
    nextSubmitting: false,
    questionIndex: 0,
    hostNextAction: "",
    canAnswer: false,
    myAnswerIndex: -1,
    pendingAnswer: null,
    phaseToken: "",
    pendingCreate: null,
    kickSubmitting: false,
    avatarUpdateSubmitting: false,
    waitingAvatarPickerOpen: false,
    pendingKickParticipantId: "",
    pendingKickParticipantName: "",
    playerSnapshotById: {},
    lastRenderedPlayers: [],
    leaderboardFrozenPlayers: [],
    serverTimeOffsetMs: 0,
    boardManualCollapsed: null,
    prefs: {
      muted: false,
      volume: 80,
      displayMode: "system",
    },
    roomSettings: {
      showQuestionsOnDevices: true,
    },
    selfStreak: 0,
    selfPreviousStreak: 0,
    roomTheme: null,
    settingsDraft: null,
    audio: {
      unlocked: false,
      lobby: null,
      answer: null,
      playerAnswered: null,
      points: null,
      podium: null,
    },
  };

  var el = {
    appShell: document.getElementById("oqAppShell"),
    lobby: document.getElementById("oqLobby"),
    room: document.getElementById("oqRoom"),
    roomTop: document.querySelector("#oqRoom .oq-room-top"),
    connState: document.getElementById("oqConnState"),
    lobbyAlert: document.getElementById("oqLobbyAlert"),
    roomAlert: document.getElementById("oqRoomAlert"),
    roomExpiry: document.getElementById("oqRoomExpiry"),
    roomExpiryLive: document.getElementById("oqRoomExpiryLive"),
    roomBody: document.getElementById("oqRoomBody"),
    board: document.getElementById("oqBoard"),
    boardToggleBtn: document.getElementById("oqBoardToggleBtn"),

    hostName: document.getElementById("oqHostName"),
    hostSubject: document.getElementById("oqHostSubject"),
    hostSubjectSearch: document.getElementById("oqHostSubjectSearch"),
    hostSubjectHint: document.getElementById("oqHostSubjectHint"),
    createRoomBtn: document.getElementById("oqCreateRoomBtn"),

    joinStep1: document.getElementById("oqJoinStep1"),
    joinStep2: document.getElementById("oqJoinStep2"),
    pinNextBtn: document.getElementById("oqPinNextBtn"),
    joinBackBtn: document.getElementById("oqJoinBackBtn"),
    joinPin: document.getElementById("oqJoinPin"),
    joinVerified: document.getElementById("oqJoinVerified"),
    playerName: document.getElementById("oqPlayerName"),
    joinNameHint: document.getElementById("oqJoinNameHint"),
    avatarGrid: document.getElementById("oqAvatarGrid"),
    joinRoomBtn: document.getElementById("oqJoinRoomBtn"),
    scanBtn: document.getElementById("oqScanBtn"),
    scanPanel: document.getElementById("oqScanPanel"),
    scanVideo: document.getElementById("oqScanVideo"),
    scanStatus: document.getElementById("oqScanStatus"),
    scanStopBtn: document.getElementById("oqScanStopBtn"),

    subjectName: document.getElementById("oqSubjectName"),
    roomStatus: document.getElementById("oqRoomStatus"),
    roomPin: document.getElementById("oqRoomPin"),
    copyPinBtn: document.getElementById("oqCopyPinBtn"),
    qrBtn: document.getElementById("oqQrBtn"),
    timer: document.getElementById("oqTimer"),
    timerBox: document.getElementById("oqTimer"),
    timerCircle: document.getElementById("oqTimerCircle"),
    timerCircleValue: document.getElementById("oqTimerCircleValue"),
    playerTimerBar: document.getElementById("oqPlayerTimerBar"),
    playerTimerFill: document.getElementById("oqPlayerTimerFill"),
    leaveBtn: document.getElementById("oqLeaveBtn"),
    replayBtns: document.querySelectorAll("[data-replay-room]"),
    topStartBtn: document.getElementById("oqTopStartBtn"),
    topNextBtn: document.getElementById("oqTopNextBtn"),
    topMediaBtn: document.getElementById("oqTopMediaBtn"),

    stage: document.getElementById("oqStage"),
    stageHead: document.getElementById("oqStageHead"),
    questionProgress: document.getElementById("oqQuestionProgress"),
    roleBadge: document.getElementById("oqRoleBadge"),
    questionCard: document.getElementById("oqQuestionCard"),
    waitingPanel: document.getElementById("oqWaitingPanel"),
    waitingBadge: document.getElementById("oqWaitingBadge"),
    waitingTitle: document.getElementById("oqWaitingTitle"),
    waitingNote: document.getElementById("oqWaitingNote"),
    waitingPin: document.getElementById("oqWaitingPin"),
    waitingRoomUrl: document.getElementById("oqWaitingRoomUrl"),
    waitingQrWrap: document.getElementById("oqWaitingQrWrap"),
    waitingQrLegacy: document.getElementById("oqWaitingQrLegacy"),
    waitingQrCanvas: document.getElementById("oqWaitingQrCanvas"),
    waitingParticipants: document.getElementById("oqWaitingParticipants"),
    distributionStrip: document.getElementById("oqDistributionStrip"),
    questionMediaWrap: document.getElementById("oqQuestionMediaWrap"),
    questionMedia: document.getElementById("oqQuestionMedia"),
    questionMediaUnavailable: document.getElementById("oqQuestionMediaUnavailable"),
    questionText: document.getElementById("oqQuestionText"),
    playerHint: document.getElementById("oqPlayerHint"),
    options: document.getElementById("oqOptions"),
    answerWait: document.getElementById("oqAnswerWait"),
    answerWaitText: document.getElementById("oqAnswerWaitText"),
    answerWaitTitle: document.getElementById("oqAnswerWaitTitle"),
    questionResult: document.getElementById("oqQuestionResult"),
    top5Modal: document.getElementById("oqTop5Modal"),
    top5Wrap: document.getElementById("oqTop5Wrap"),
    top5Meta: document.getElementById("oqTop5Meta"),
    top5Ring: document.getElementById("oqTop5Ring"),
    top5RingText: document.getElementById("oqTop5RingText"),
    top5List: document.getElementById("oqTop5List"),
    top5Progress: document.getElementById("oqTop5Progress"),
    top5NextBtn: document.getElementById("oqTop5NextBtn"),

    playersCount: document.getElementById("oqPlayersCount"),
    boardTitle: document.getElementById("oqBoardTitle"),
    players: document.getElementById("oqPlayers"),

    startBtn: document.getElementById("oqStartBtn"),
    nextBtn: document.getElementById("oqNextBtn"),
    mediaBtn: document.getElementById("oqMediaBtn"),

    final: document.getElementById("oqFinal"),
    podium: document.getElementById("oqPodium"),
    finalSuspense: document.getElementById("oqFinalSuspense"),
    finalFeedback: document.getElementById("oqFinalFeedback"),
    finalReason: document.getElementById("oqFinalReason"),
    winnerText: document.getElementById("oqWinnerText"),
    finalCloseBtn: document.getElementById("oqFinalCloseBtn"),

    qrModal: document.getElementById("oqQrModal"),
    qrLegacy: document.getElementById("oqQrLegacy"),
    qrCanvas: document.getElementById("oqQrCanvas"),
    joinLink: document.getElementById("oqJoinLink"),
    qrCopyBtn: document.getElementById("oqQrCopyBtn"),
    confettiCanvas: document.getElementById("oqConfettiCanvas"),

    settingsBtns: document.querySelectorAll("[data-oq-settings]"),
    settingsModal: document.getElementById("oqSettingsModal"),
    settingsAlert: document.getElementById("oqSettingsAlert"),
    settingsDiscardModal: document.getElementById("oqSettingsDiscardModal"),
    createConfirmModal: document.getElementById("oqCreateConfirmModal"),
    settingsCloseBtn: document.getElementById("oqSettingsCloseBtn"),
    settingsSaveBtn: document.getElementById("oqSettingsSaveBtn"),
    settingsCancelBtn: document.getElementById("oqSettingsCancelBtn"),
    muteToggle: document.getElementById("oqMuteToggle"),
    volumeRange: document.getElementById("oqVolumeRange"),
    volumeValue: document.getElementById("oqVolumeValue"),
    volumeDownBtn: document.getElementById("oqVolumeDownBtn"),
    volumeUpBtn: document.getElementById("oqVolumeUpBtn"),
    showQuestionsToggle: document.getElementById("oqShowQuestionsToggle"),
    settingsThemeSection: document.getElementById("oqSettingsThemeSection"),
    settingsThemePreview: document.getElementById("oqSettingsThemePreview"),
    settingsThemeBadge: document.getElementById("oqSettingsThemeBadge"),
    settingsCoverToggle: document.getElementById("oqSettingsCoverToggle"),
    roomThemePresetBtns: document.querySelectorAll("[data-room-theme-preset]"),

    avatarModal: document.getElementById("oqAvatarModal"),
    avatarModalGrid: document.getElementById("oqAvatarModalGrid"),
    avatarModalCloseBtn: document.getElementById("oqAvatarModalCloseBtn"),

    mediaModal: document.getElementById("oqMediaModal"),
    mediaImage: document.getElementById("oqMediaImage"),

    endConfirmModal: document.getElementById("oqEndConfirmModal"),
    endConfirmText: document.getElementById("oqEndConfirmText"),
    endConfirmCloseBtn: document.getElementById("oqEndConfirmCloseBtn"),
    endConfirmCancelBtn: document.getElementById("oqEndConfirmCancelBtn"),
    endConfirmYesBtn: document.getElementById("oqEndConfirmYesBtn"),

    kickConfirmModal: document.getElementById("oqKickConfirmModal"),
    kickConfirmText: document.getElementById("oqKickConfirmText"),
    kickConfirmCloseBtn: document.getElementById("oqKickConfirmCloseBtn"),
    kickConfirmCancelBtn: document.getElementById("oqKickConfirmCancelBtn"),
    kickConfirmYesBtn: document.getElementById("oqKickConfirmYesBtn"),

    viewControls: document.querySelector("[data-oq-view-controls]"),
    viewControlsToggle: document.querySelector("[data-oq-view-settings]"),
    viewControlsPanel: document.querySelector("[data-oq-view-panel]"),
    soundBtn: document.getElementById("oqSoundBtn"),
    groundRow: document.querySelector("[data-oq-view-panel] .view-group--background"),
    settingsGrid: document.querySelector("#oqSettingsModal .oq-settings-grid"),
  };
  var roomGroundBox = null;
  var viewCard = null;
  var activeModal = null;
  var modalReturnFocus = null;
  var modalFocusableSelector =
    'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

  function setConnState(mode, text) {
    if (!el.connState) return;
    el.connState.classList.remove("is-online", "is-error");
    if (mode === "online") el.connState.classList.add("is-online");
    if (mode === "error") {
      el.connState.classList.add("is-error");
      if (state.lobbyLaunching) setLobbyLaunching(false);
    }
    el.connState.textContent = text;
    // Below 480px the pill collapses to its status dot, so the label only
    // survives as the tooltip and the accessible name.
    el.connState.setAttribute("title", String(text == null ? "" : text));
  }

  // A host arriving from the catalog's confirm dialog is opening a room, not
  // picking one: the create form stays hidden until the room opens or the
  // attempt fails, so the empty picker never flashes between the two.
  function setLobbyLaunching(active) {
    var on = !!active;
    state.lobbyLaunching = on;
    if (el.lobby) el.lobby.classList.toggle("is-launching", on);
    if (on) {
      showAlert(el.lobbyAlert, tr("status_connecting"), "info", true);
    } else if (state.lobbyLaunchingAlert) {
      showAlert(el.lobbyAlert, "", "");
    }
    state.lobbyLaunchingAlert = on;
  }

  function showGroundPage(shown) {
    var page = el.groundRow.querySelector("#gameBgPage");
    if (page) page.hidden = !shown;
  }

  function placeGroundPicker(inRoom) {
    if (!el.groundRow || !el.settingsGrid || !el.viewControlsPanel) return;
    if (inRoom) {
      if (!roomGroundBox) {
        roomGroundBox = document.createElement("div");
        roomGroundBox.className = "view-controls--card oq-room-ground";
      }
      if (el.groundRow.parentNode === roomGroundBox) return;
      if (viewCard) viewCard.closePage();
      roomGroundBox.appendChild(el.groundRow);
      el.settingsGrid.appendChild(roomGroundBox);
      showGroundPage(true);
      return;
    }
    if (!roomGroundBox || el.groundRow.parentNode !== roomGroundBox) return;
    showGroundPage(false);
    el.viewControlsPanel.appendChild(el.groundRow);
    roomGroundBox.remove();
  }

  function setRoomShellState(isActive) {
    if (!el.appShell) return;
    var active = !!isActive;
    var role = String(state.role || "guest");
    var pageMain = el.appShell.closest(".oq-join-page-main, .oq-host-page-main");
    var pageWrap = el.appShell.closest(".oq-join-page-wrap, .oq-host-page-wrap");

    el.appShell.classList.toggle("is-room-active", active);
    el.appShell.classList.toggle("is-player-room", active && role === "player");
    el.appShell.classList.toggle("is-host-room", active && role === "host");
    if (pageMain) {
      pageMain.classList.toggle("is-room-shell-active", active);
      pageMain.classList.toggle("is-player-room-shell", active && role === "player");
      pageMain.classList.toggle("is-host-room-shell", active && role === "host");
    }
    if (pageWrap) {
      pageWrap.classList.toggle("is-room-shell-active", active);
      pageWrap.classList.toggle("is-player-room-shell", active && role === "player");
      pageWrap.classList.toggle("is-host-room-shell", active && role === "host");
    }
    if (document.body) {
      document.body.classList.toggle("oq-live-room-active", active);
      document.body.classList.toggle("oq-live-player-room", active && role === "player");
      document.body.classList.toggle("oq-live-host-room", active && role === "host");
    }
    if (active) {
      el.appShell.setAttribute("data-room-role", role);
      el.appShell.setAttribute(
        "data-room-status",
        String(state.currentStatus || ""),
      );
    } else {
      el.appShell.removeAttribute("data-room-role");
      el.appShell.removeAttribute("data-room-status");
    }
    syncRoomGround();
    placeGroundPicker(active);
  }

  function clearRoomTheme() {
    if (!el.appShell) return;
    [
      "--oq-room-theme-bg",
      "--oq-room-theme-bg-alt",
      "--oq-room-theme-accent",
      "--oq-room-theme-surface",
      "--oq-room-theme-panel",
      "--oq-room-theme-text",
      "--oq-room-theme-muted",
      "--oq-room-theme-image",
      "--oq-room-bar-ink",
      "--oq-room-bar-muted",
    ].forEach(function (name) {
      el.appShell.style.removeProperty(name);
    });
    el.appShell.removeAttribute("data-room-theme");
    el.appShell.removeAttribute("data-room-cover");
    el.appShell.removeAttribute("data-room-logo-tone");
    el.appShell.removeAttribute("data-room-bar-tone");
    syncRoomGround();
  }

  function parseHexColor(value) {
    var safe = String(value || "").trim().replace("#", "");
    if (!/^[0-9a-fA-F]{6}$/.test(safe)) return null;
    return {
      r: parseInt(safe.slice(0, 2), 16),
      g: parseInt(safe.slice(2, 4), 16),
      b: parseInt(safe.slice(4, 6), 16),
    };
  }

  function channelLuminance(channel) {
    var normalized = Number(channel || 0) / 255;
    return normalized <= 0.03928
      ? normalized / 12.92
      : Math.pow((normalized + 0.055) / 1.055, 2.4);
  }

  function backgroundIsDark(color) {
    var rgb = parseHexColor(color);
    if (!rgb) return false;
    var luminance =
      0.2126 * channelLuminance(rgb.r) +
      0.7152 * channelLuminance(rgb.g) +
      0.0722 * channelLuminance(rgb.b);
    return luminance < 0.42;
  }

  function roomLogoTone(theme) {
    if (!theme || typeof theme !== "object") return "light";
    return backgroundIsDark(theme.backgroundColor) ? "dark" : "light";
  }

  // The top bar is painted with the theme surface, not the room background, so
  // its ink must be read against the surface. theme.textColor is derived from
  // the background and is light on the dark-background presets.
  function roomBarTone(theme) {
    if (!theme || typeof theme !== "object") return "light";
    return backgroundIsDark(theme.surfaceColor) ? "dark" : "light";
  }

  function applyRoomTheme(theme) {
    if (!el.appShell) return;
    if (!theme || typeof theme !== "object") {
      clearRoomTheme();
      return;
    }

    var coverUrl = String(theme.coverImageUrl || "").trim();
    var coverImage =
      theme.useCoverImage && coverUrl && coverUrl !== refusedCoverUrl
        ? 'url("' +
          String(theme.coverImageUrl || "").replace(/"/g, "%22") +
          '")'
        : "none";

    el.appShell.style.setProperty(
      "--oq-room-theme-bg",
      String(theme.backgroundColor || "#F6B90A"),
    );
    el.appShell.style.setProperty(
      "--oq-room-theme-bg-alt",
      String(theme.backgroundColorAlt || theme.backgroundColor || "#D4A304"),
    );
    el.appShell.style.setProperty(
      "--oq-room-theme-accent",
      String(theme.accentColor || "#4A2A00"),
    );
    el.appShell.style.setProperty(
      "--oq-room-theme-surface",
      String(theme.surfaceColor || "#FFF1B8"),
    );
    el.appShell.style.setProperty(
      "--oq-room-theme-panel",
      String(theme.panelColor || theme.surfaceColor || "#FFF7E5"),
    );
    el.appShell.style.setProperty(
      "--oq-room-theme-text",
      String(theme.textColor || "#111827"),
    );
    el.appShell.style.setProperty(
      "--oq-room-theme-muted",
      String(theme.mutedColor || "#4B5563"),
    );
    el.appShell.style.setProperty("--oq-room-theme-image", coverImage);

    var barTone = roomBarTone(theme);
    el.appShell.style.setProperty(
      "--oq-room-bar-ink",
      barTone === "dark" ? "#F8FAFC" : "#111827",
    );
    el.appShell.style.setProperty(
      "--oq-room-bar-muted",
      barTone === "dark"
        ? "rgba(248, 250, 252, 0.74)"
        : "rgba(17, 24, 39, 0.68)",
    );
    el.appShell.setAttribute("data-room-bar-tone", barTone);
    el.appShell.setAttribute(
      "data-room-theme",
      String(theme.preset || "yellow"),
    );
    el.appShell.setAttribute("data-room-logo-tone", roomLogoTone(theme));
    syncRoomGround();
    confirmRoomCover(coverImage === "none" ? "" : theme.coverImageUrl);
  }

  var pendingCoverUrl = "";
  var refusedCoverUrl = "";

  // The cover is painted in place of the theme gradient, so one this viewer cannot fetch would
  // leave the room with no ground at all rather than an unstyled picture
  function confirmRoomCover(rawUrl) {
    var url = String(rawUrl || "").trim();
    pendingCoverUrl = url;

    if (!url) return;

    var probe = new Image();
    probe.onerror = function () {
      if (pendingCoverUrl !== url) return;
      refusedCoverUrl = url;
      el.appShell.style.setProperty("--oq-room-theme-image", "none");
      syncRoomGround();
    };
    probe.src = url;
  }

  function syncRoomGround() {
    if (!el.appShell) return;
    var root = document.documentElement;
    var image = el.appShell.style.getPropertyValue("--oq-room-theme-image").trim();
    var ownCover = image !== "" && image !== "none";
    var active = el.appShell.classList.contains("is-room-active");
    var scene = active && !ownCover && root.hasAttribute("data-game-bg-active");
    el.appShell.setAttribute("data-room-cover", ownCover || scene ? "on" : "off");
    el.appShell.toggleAttribute("data-room-scene", scene);
    root.toggleAttribute("data-game-bg-hold", active && ownCover);
  }

  function themePresets() {
    return Array.isArray(cfg.themePresets) ? cfg.themePresets : [];
  }

  function themePresetById(id) {
    var safeId = String(id || "").trim().toLowerCase();
    var presets = themePresets();
    for (var i = 0; i < presets.length; i += 1) {
      var preset = presets[i];
      if (String((preset && preset.id) || "").trim().toLowerCase() === safeId) {
        return preset;
      }
    }
    return presets[0] || null;
  }

  function resolveThemeDraft(theme) {
    var source = theme && typeof theme === "object" ? theme : {};
    var requestedPreset = String(source.preset || "yellow").trim().toLowerCase();
    var preset = themePresetById(requestedPreset) || {
      id: "yellow",
      background_color: "#F6B90A",
      accent_color: "#4A2A00",
      surface_color: "#FFF1B8",
      label: "Yellow",
    };
    var backgroundColor =
      requestedPreset === "custom"
        ? String(source.backgroundColor || preset.background_color || "#F6B90A")
        : String(preset.background_color || "#F6B90A");
    var accentColor =
      requestedPreset === "custom"
        ? String(source.accentColor || preset.accent_color || "#4A2A00")
        : String(preset.accent_color || "#4A2A00");
    var surfaceColor =
      requestedPreset === "custom"
        ? String(source.surfaceColor || preset.surface_color || "#FFF1B8")
        : String(preset.surface_color || "#FFF1B8");
    return {
      preset: requestedPreset === "custom" ? "custom" : String(preset.id || "yellow"),
      backgroundColor: backgroundColor,
      accentColor: accentColor,
      surfaceColor: surfaceColor,
      coverImageUrl: String(source.coverImageUrl || state.roomTheme && state.roomTheme.coverImageUrl || ""),
      useCoverImage: !!source.useCoverImage,
    };
  }

  function roomThemeSettingsKey(theme) {
    var safe = resolveThemeDraft(theme);
    return [
      safe.preset,
      safe.backgroundColor,
      safe.accentColor,
      safe.surfaceColor,
      safe.useCoverImage ? "1" : "0",
    ].join("|");
  }

  function roomThemePayload(theme) {
    var safe = resolveThemeDraft(theme);
    return {
      preset: safe.preset,
      background_color: safe.backgroundColor,
      accent_color: safe.accentColor,
      surface_color: safe.surfaceColor,
      use_cover_image: safe.useCoverImage ? 1 : 0,
    };
  }

  function themeDraftLabel(theme) {
    var safe = resolveThemeDraft(theme);
    var preset = themePresetById(safe.preset);
    var presetLabel =
      preset && String(preset.label || "").trim()
        ? String(preset.label).trim()
        : tr("theme_color_badge");
    if (safe.useCoverImage && String(safe.coverImageUrl || "").trim()) {
      return presetLabel + " / " + tr("theme_cover_badge");
    }
    return presetLabel;
  }

  function applyThemeDraftUi(theme) {
    var safe = resolveThemeDraft(theme);
    if (el.settingsCoverToggle) {
      el.settingsCoverToggle.checked = !!safe.useCoverImage;
    }
    if (el.settingsThemePreview) {
      el.settingsThemePreview.style.setProperty(
        "--oq-settings-theme-bg",
        safe.backgroundColor,
      );
      el.settingsThemePreview.style.setProperty(
        "--oq-settings-theme-accent",
        safe.accentColor,
      );
      el.settingsThemePreview.style.setProperty(
        "--oq-settings-theme-surface",
        safe.surfaceColor,
      );
    }
    if (el.settingsThemeBadge) {
      el.settingsThemeBadge.textContent = themeDraftLabel(safe);
    }
    Array.prototype.forEach.call(el.roomThemePresetBtns || [], function (btn) {
      var presetId = String(btn.getAttribute("data-room-theme-preset") || "");
      var isActive = presetId === safe.preset;
      btn.classList.toggle("is-active", isActive);
      btn.setAttribute("aria-pressed", isActive ? "true" : "false");
    });
  }

  function nextActionLabel(action) {
    var safe = String(action || "").trim();
    if (safe === "finish") return tr("next_action_finish");
    if (safe === "show_leaderboard") return tr("next_action_show_leaderboard");
    if (safe === "next_question") return tr("next_action_next_question");
    return tr("next_action_next_question");
  }

  function syncButtonLabel(button, label, iconName) {
    if (!button) return;
    var text = String(label || "");
    button.innerHTML =
      icon(iconName || "next") + "<span>" + escapeHtml(text) + "</span>";
    if (text) button.setAttribute("aria-label", text);
  }

  function modalCardFor(modal) {
    if (!modal) return null;
    return (
      modal.querySelector('[role="dialog"]') ||
      modal.querySelector(".oq-modal-card") ||
      modal
    );
  }

  function hasOpenModal() {
    return [el.top5Modal, el.settingsModal, el.settingsDiscardModal, el.createConfirmModal, el.avatarModal, el.mediaModal, el.endConfirmModal, el.kickConfirmModal, el.qrModal].some(
      function (node) {
        return isModalOpen(node);
      },
    );
  }

  function restoreModalFocus() {
    var target = modalReturnFocus;
    if (
      target &&
      typeof target.focus === "function" &&
      document.contains(target)
    ) {
      requestAnimationFrame(function () {
        if (target && typeof target.focus === "function" && document.contains(target)) {
          target.focus();
        }
      });
    }

    modalReturnFocus = null;
  }

  function focusModal(modal, selector) {
    var card = modalCardFor(modal);
    if (!card) return;

    var target = selector ? modal.querySelector(selector) : null;
    if (
      target &&
      typeof target.focus === "function" &&
      !target.hasAttribute("disabled")
    ) {
      target.focus();
      return;
    }

    var firstFocusable = card.querySelector(modalFocusableSelector);
    if (firstFocusable && typeof firstFocusable.focus === "function") {
      firstFocusable.focus();
      return;
    }

    card.setAttribute("tabindex", "-1");
    card.focus();
  }

  function setModalHiddenState(modal, hidden) {
    if (!modal) return;
    var isHidden = !!hidden;
    modal.classList.toggle("hidden", isHidden);
    modal.setAttribute("aria-hidden", isHidden ? "true" : "false");
    if ("inert" in modal) {
      modal.inert = isHidden;
    } else if (isHidden) {
      modal.setAttribute("inert", "");
    } else {
      modal.removeAttribute("inert");
    }
  }

  function moveFocusOutOfModal(modal) {
    if (!modal || !modal.contains(document.activeElement)) return;
    if (
      modalReturnFocus &&
      typeof modalReturnFocus.focus === "function" &&
      document.contains(modalReturnFocus)
    ) {
      try {
        modalReturnFocus.focus({ preventScroll: true });
        return;
      } catch (_) {
        modalReturnFocus.focus();
        return;
      }
    }
    if (document.body && typeof document.body.focus === "function") {
      document.body.setAttribute("tabindex", "-1");
      document.body.focus();
    }
  }

  function openModal(modal, options) {
    if (!modal) return;

    if (activeModal !== modal) {
      modalReturnFocus =
        document.activeElement instanceof HTMLElement
          ? document.activeElement
          : null;
    }

    activeModal = modal;
    setModalHiddenState(modal, false);
    setModalScrollLock(true);
    syncBackgroundInert();
    requestAnimationFrame(function () {
      modal.classList.add("is-open");
      focusModal(modal, options && options.focusSelector);
    });
  }

  function closeModal(modal, options) {
    if (!modal) return;

    moveFocusOutOfModal(modal);
    modal.classList.remove("is-open");
    setModalHiddenState(modal, true);

    if (activeModal === modal) {
      activeModal = null;
      setModalScrollLock(hasOpenModal());
      syncBackgroundInert();

      if (!hasOpenModal() && (!options || options.restoreFocus !== false)) {
        restoreModalFocus();
      }

      return;
    }

    setModalScrollLock(hasOpenModal());
    syncBackgroundInert();
  }

  function syncBackgroundInert() {
    var locked = hasOpenModal();
    [el.room, el.lobby].forEach(function (node) {
      if (!node) return;
      if ("inert" in node) node.inert = locked;
      else if (locked) node.setAttribute("inert", "");
      else node.removeAttribute("inert");
    });
  }

  function handleModalKeydown(event) {
    if (!activeModal || !isModalOpen(activeModal)) {
      return;
    }

    if (event.key === "Escape") {
      if (activeModal === el.settingsDiscardModal) closeModal(el.settingsDiscardModal);
      else if (activeModal === el.createConfirmModal) closeModal(el.createConfirmModal);
      else if (activeModal === el.settingsModal) requestSettingsClose();
      else if (activeModal === el.avatarModal) closeWaitingAvatarModal();
      else if (activeModal === el.mediaModal) closeMediaModal();
      else if (activeModal === el.endConfirmModal) closeEndConfirmModal();
      else if (activeModal === el.kickConfirmModal) closeKickConfirmModal();
      else if (activeModal === el.qrModal) closeQrModal();
      else if (activeModal === el.top5Modal) hideTop5Modal();

      event.preventDefault();
      return;
    }

    if (event.key !== "Tab") {
      return;
    }

    var card = modalCardFor(activeModal);
    if (!card) {
      return;
    }

    var focusable = Array.prototype.filter.call(
      card.querySelectorAll(modalFocusableSelector),
      function (node) {
        return !node.hasAttribute("disabled");
      },
    );

    if (!focusable.length) {
      event.preventDefault();
      card.focus();
      return;
    }

    var first = focusable[0];
    var last = focusable[focusable.length - 1];
    var current = document.activeElement;

    if (event.shiftKey && current === first) {
      event.preventDefault();
      last.focus();
      return;
    }

    if (!event.shiftKey && current === last) {
      event.preventDefault();
      first.focus();
    }
  }

  function tr(key, replacements) {
    var text = Object.prototype.hasOwnProperty.call(translations, key)
      ? translations[key]
      : key;

    if (!replacements || typeof replacements !== "object") {
      return String(text == null ? "" : text);
    }

    return String(text == null ? "" : text).replace(
      /:([a-zA-Z0-9_]+)/g,
      function (match, token) {
        return Object.prototype.hasOwnProperty.call(replacements, token)
          ? String(replacements[token])
          : match;
      },
    );
  }

  function questionProgressLabel(index, total) {
    var idx = Math.max(0, Number(index || 0));
    var count = Math.max(0, Number(total || 0));
    if (!idx || !count) return tr("question_label");
    return tr("question_progress", { index: idx, total: count });
  }

  function questionProgressValue(index, total) {
    var idx = Math.max(0, Math.round(Number(index || 0)));
    var count = Math.max(0, Math.round(Number(total || 0)));
    return String(idx) + "/" + String(count);
  }

  function answeredStageValue(count) {
    var safeCount = Math.max(0, Math.round(Number(count || 0)));
    return String(safeCount);
  }

  function stageBadgeValue(label, value) {
    var safeLabel = String(label == null ? "" : label).trim();
    var safeValue = String(value == null ? "" : value).trim();
    if (!safeLabel) {
      return (
        '<strong class="oq-stage-badge-value">' +
        escapeHtml(safeValue) +
        "</strong>"
      );
    }
    return (
      '<small class="oq-stage-badge-label">' +
      escapeHtml(safeLabel) +
      "</small>" +
      '<strong class="oq-stage-badge-value">' +
      escapeHtml(safeValue) +
      "</strong>"
    );
  }

  function setStageBadge(node, label, value, tone, meta) {
    if (!node) return;
    node.innerHTML = stageBadgeValue(label, value);
    if (tone) node.setAttribute("data-tone", String(tone));
    else node.removeAttribute("data-tone");
    if (meta) node.setAttribute("data-meta", String(meta));
    else node.removeAttribute("data-meta");
  }

  function setStagePlain(node, text, tone, meta) {
    if (!node) return;
    node.textContent = String(text == null ? "" : text);
    if (tone) node.setAttribute("data-tone", String(tone));
    else node.removeAttribute("data-tone");
    if (meta) node.setAttribute("data-meta", String(meta));
    else node.removeAttribute("data-meta");
  }

  function syncStageTimerValue(seconds) {
    if (!el.questionProgress) return;
    if (String(el.questionProgress.getAttribute("data-meta") || "") !== "time") {
      return;
    }
    var strong = el.questionProgress.querySelector(".oq-stage-badge-value");
    if (!strong) return;
    var safe = Math.max(0, Number(seconds || 0));
    strong.textContent = String(Math.round(safe)).padStart(2, "0");
  }

  function connectedStateLabel(isConnected) {
    return isConnected ? tr("status_connected_short") : tr("status_disconnected_short");
  }

  function presenceStateLabel(isConnected) {
    return isConnected ? tr("presence_online") : tr("presence_offline");
  }

  function formatPlayersCount(total, onlineCount, offlineCount, isWaiting) {
    var totalSafe = Math.max(0, Number(total || 0));
    var onlineSafe = Math.max(0, Number(onlineCount || 0));
    var offlineSafe = Math.max(0, Number(offlineCount || 0));
    if (isWaiting) {
      if (offlineSafe > 0) {
        return tr("participants_online_offline", {
          online: onlineSafe,
          offline: offlineSafe,
        });
      }
      return tr("participants_online_only", { online: onlineSafe });
    }

    return tr("participants_total_online_offline", {
      total: totalSafe,
      online: onlineSafe,
      offline: offlineSafe,
    });
  }

  function formatWinnerLine(winner, scoreText) {
    return tr("winner_line", {
      winner: String(winner || "").trim(),
      score: String(scoreText || "").trim(),
    });
  }

  function roomStatusLabel(status, fallback) {
    switch (String(status || "").trim()) {
      case "waiting":
        return tr("room_state_waiting");
      case "question":
        return tr("room_state_question");
      case "question_result":
        return tr("room_state_question_result");
      case "finished":
        return tr("room_state_finished");
      default:
        return String(fallback || tr("room_state_waiting"));
    }
  }

  function formatResponseSeconds(ms) {
    var safeMs = Math.max(0, Number(ms || 0));
    var rounded = Math.round((safeMs / 1000) * 10) / 10;
    if (!Number.isFinite(rounded)) return "0";
    return String(rounded).replace(/\.0$/, "");
  }

  var serverMessageMap = {
    "Juda ko'p so'rov.": "error_rate_limited",
    "Juda ko'p urinish.": "error_too_many_attempts",
    "Boshlovchi bo'lish uchun tizimga kiring.": "host_login_required",
    "Mavzu tanlanmagan.": "subject_select_error",
    "Mavzu yuklanmadi.": "subject_load_failed",
    "Mavzu topilmadi yoki savollar soni yetarli emas.": "subject_not_ready_server",
    "Room PIN yaratib bo'lmadi.": "room_pin_create_failed",
    "PIN noto'g'ri.": "pin_invalid",
    "Room topilmadi.": "room_not_found",
    "Room yakunlangan.": "room_finished",
    "O'yin boshlangan. Yangi ishtirokchi qo'shila olmaydi.":
      "room_already_started_join_locked",
    "Reconnect ma'lumotlari noto'g'ri.": "reconnect_invalid",
    "Ishtirokchi topilmadi.": "participant_not_found",
    "Reconnect token noto'g'ri.": "reconnect_token_invalid",
    "Faqat host boshlaydi.": "host_only_start",
    "Hozir boshlash mumkin emas.": "start_not_available",
    "Kamida 1 ta o'quvchi ulanmagan.": "start_requires_player",
    "Savollar topilmadi.": "questions_missing",
    "Faqat host o'tkazadi.": "host_only_next",
    "Hali natija bosqichi emas.": "result_phase_not_ready",
    "Natija ko'rsatish jarayoni tugamadi.": "result_reveal_not_ready",
    "Keyingi savolga o'tib bo'lmadi.": "next_failed",
    "Faqat host yakunlaydi.": "host_only_finish",
    "Faqat host chiqaradi.": "host_only_kick",
    "O'yin boshlanganidan keyin ishtirokchini chiqarib bo'lmaydi.":
      "kick_not_available_after_start",
    "Ishtirokchi belgilanmagan.": "participant_missing",
    "Boshlovchi sizni sessiyadan chiqardi.": "kicked_by_host",
    "Faqat host sozlaydi.": "host_only_settings",
    "Faqat o'quvchi javob beradi.": "player_only_answer",
    "Hozir savol aktiv emas.": "question_not_active",
    "Variant noto'g'ri.": "answer_option_invalid",
    "Server band. Birozdan so'ng qayta urinib ko'ring.": "server_busy",
    "Room to'lgan.": "room_full",
    "Ism 1-40 belgidan iborat bo'lishi kerak.": "name_length_invalid",
    "Faqat ishtirokchi profilini yangilaydi.": "profile_update_participant_only",
    "O'yin boshlanganidan keyin avatarni o'zgartirib bo'lmaydi.": "avatar_locked_after_start",
    "Room ma'lumoti topilmadi.": "room_info_not_found",
    "Bu room sizga tegishli emas.": "room_not_owned",
    "Faqat host media boshqaradi.": "host_only_media",
    "Savolga media biriktirilmagan.": "question_media_missing",
    "Media hozir ochib bo'lmaydi.": "media_unavailable",
    "Bu savolga javob qabul qilinmaydi.": "answer_not_accepted",
    "Savol vaqti tugagan.": "answer_deadline_passed",
    "Bu bosqich allaqachon o'tib ketgan.": "phase_already_passed",
    "Bu urinish boshqa hisob yoki mavzuga tegishli.": "create_attempt_mismatch",
    "Xona ochish tasdiqlanmagan. Qayta tasdiqlang.": "create_attempt_unconfirmed",
    "Bu urinish yakunlangan. Yangi xona uchun qayta tasdiqlang.": "create_attempt_ended",
    "Xona ochish natijasi noma'lum. Qayta tasdiqlang.": "create_attempt_uncertain",
  };

  function localizeMessage(message) {
    var text = String(message == null ? "" : message).trim();
    if (!text) return "";
    if (Object.prototype.hasOwnProperty.call(serverMessageMap, text)) {
      return tr(serverMessageMap[text]);
    }
    return text;
  }

  function formatBall(value) {
    var n = Number(value || 0);
    if (!Number.isFinite(n)) n = 0;
    return tr("points_with_value", { points: Math.max(0, Math.round(n)) });
  }

  function optionLetter(index) {
    var labels = ["A", "B", "C", "D"];
    var n = Number(index);
    if (!Number.isFinite(n) || n < 0 || n >= labels.length) return "";
    return labels[n];
  }

  function currentServerNow() {
    return Date.now() + Number(state.serverTimeOffsetMs || 0);
  }

  function syncServerClock(packet) {
    var serverNow = Number(packet && packet.serverNow);
    if (!Number.isFinite(serverNow) || serverNow <= 0) return;
    state.serverTimeOffsetMs = serverNow - Date.now();
  }

  var answerTracks = {
    20: [
      "answer_20sec-CVLb4ezJ.webm",
      "answer_20sec_ghost-DmK0M0Uf.webm",
      "alt02-answer_020sec-BWxIpQoj.webm",
      "alt03-answer_020sec-DuzNGihB.webm",
    ],
    30: [
      "answer_30sec-BcGRNdIS.webm",
      "answer_30sec_ghost-_NlydTI3.webm",
      "alt02-answer_030sec-C-mVhLl8.webm",
      "alt03-answer_030sec-BnmpfoZd.webm",
    ],
    60: [
      "answer_60sec-Bw2kK45B.webm",
      "alt02-answer_060sec-CMeCw9ON.webm",
      "alt03-answer_060sec-BNFM9Hsm.webm",
    ],
    90: [
      "answer_90sec-B9I3TZ5I.webm",
      "alt02-answer_090sec-C3a-93ZH.webm",
      "alt03-answer_090sec-CxvByKWe.webm",
    ],
  };

  function soundsBaseUrl() {
    return String(cfg.soundBaseUrl || "/assets/online-quiz/sounds/").trim();
  }

  function buildSoundUrl(fileName) {
    return soundsBaseUrl() + String(fileName || "");
  }

  function clampVolume(value) {
    var n = Number(value);
    if (!Number.isFinite(n)) n = 80;
    if (n < 0) n = 0;
    if (n > 100) n = 100;
    return Math.round(n);
  }

  function loadPrefs() {
    var defaults = { muted: false, volume: 80, displayMode: "system" };
    try {
      var raw = localStorage.getItem(prefsKey);
      if (!raw) return defaults;
      var parsed = JSON.parse(raw);
      if (!parsed || typeof parsed !== "object") return defaults;
      var displayMode = String(parsed.displayMode || "system").trim().toLowerCase();
      if (
        displayMode !== "system" &&
        displayMode !== "light" &&
        displayMode !== "dark"
      ) {
        displayMode = "system";
      }
      return {
        muted: !!parsed.muted,
        volume: clampVolume(parsed.volume),
        displayMode: displayMode,
      };
    } catch (_) {
      return defaults;
    }
  }

  function savePrefs() {
    try {
      localStorage.setItem(
        prefsKey,
        JSON.stringify({
          muted: !!state.prefs.muted,
          volume: clampVolume(state.prefs.volume),
          displayMode: String(state.prefs.displayMode || "system"),
        }),
      );
    } catch (_) {}
  }

  function resolveDisplayMode(mode) {
    var safe = String(mode || "system").trim().toLowerCase();
    if (safe !== "light" && safe !== "dark") {
      safe = "system";
    }
    if (safe === "light" || safe === "dark") return safe;
    var prefersDark =
      typeof window.matchMedia === "function" &&
      window.matchMedia("(prefers-color-scheme: dark)").matches;
    return prefersDark ? "dark" : "light";
  }

  function applyDisplayMode(mode) {
    state.prefs.displayMode = String(mode || "system").trim().toLowerCase() || "system";
    var resolved = resolveDisplayMode(state.prefs.displayMode);
    document.documentElement.classList.toggle("dark", resolved === "dark");
    if (el.appShell) {
      el.appShell.setAttribute("data-display-mode", resolved);
      el.appShell.setAttribute(
        "data-display-mode-preference",
        String(state.prefs.displayMode || "system"),
      );
    }
  }

  function masterVolume() {
    if (state.prefs.muted) return 0;
    return clampVolume(state.prefs.volume) / 100;
  }

  function updateVolumeRangeUi(value) {
    if (!el.volumeRange) return;
    var pct = clampVolume(value);
    el.volumeRange.style.setProperty("--oq-volume-pct", String(pct) + "%");
  }

  function applyPrefsUi(sourcePrefs) {
    var prefs = sourcePrefs || state.prefs;
    if (el.muteToggle) el.muteToggle.checked = !!prefs.muted;
    if (el.soundBtn) setSwitch(el.soundBtn, !prefs.muted);
    if (el.volumeRange) {
      el.volumeRange.value = String(clampVolume(prefs.volume));
      updateVolumeRangeUi(prefs.volume);
    }
    if (el.volumeValue)
      el.volumeValue.textContent = String(clampVolume(prefs.volume)) + "%";
  }

  function setVolume(value) {
    state.prefs.volume = clampVolume(value);
    applyPrefsUi();
    savePrefs();
    refreshAllAudioVolumes();
  }

  function setMuted(value) {
    state.prefs.muted = !!value;
    applyPrefsUi();
    savePrefs();
    refreshAllAudioVolumes();
  }

  function setDisplayMode(value) {
    state.prefs.displayMode = String(value || "system").trim().toLowerCase() || "system";
    applyDisplayMode(state.prefs.displayMode);
    applyPrefsUi();
    savePrefs();
  }

  function applyAudioVolume(audio, factor) {
    if (!audio) return;
    var lvl = masterVolume() * (Number(factor) || 1);
    if (lvl < 0) lvl = 0;
    if (lvl > 1) lvl = 1;
    audio.volume = lvl;
  }

  function stopAudio(audio) {
    if (!audio) return;
    try {
      audio.pause();
      audio.currentTime = 0;
    } catch (_) {}
  }

  function stopAnswerTrack() {
    stopAudio(state.audio.answer);
    state.audio.answer = null;
  }

  function playAudio(fileName, opts) {
    if (!state.audio.unlocked || !fileName) return null;
    var options = opts || {};
    var audio = new Audio(buildSoundUrl(fileName));
    audio.preload = "auto";
    audio.loop = !!options.loop;
    applyAudioVolume(audio, options.factor == null ? 1 : options.factor);
    audio.play().catch(function () {});
    return audio;
  }

  function playOneShot(fileName, factor) {
    var audio = playAudio(fileName, { loop: false, factor: factor || 1 });
    if (!audio) return null;
    audio.addEventListener("ended", function () {
      try {
        audio.removeAttribute("src");
      } catch (_) {}
    });
    return audio;
  }

  function pickAnswerTrack(timeLimitSec) {
    var sec = Number(timeLimitSec || 20);
    var bucket = 20;
    if (sec >= 90) bucket = 90;
    else if (sec >= 60) bucket = 60;
    else if (sec >= 30) bucket = 30;
    var list = answerTracks[bucket] || answerTracks[20];
    if (!Array.isArray(list) || !list.length) return "";
    var idx = Math.floor(Math.random() * list.length);
    return String(list[idx] || "");
  }

  function startLobbyMusic() {
    if (!state.audio.unlocked) return;
    if (state.audio.lobby) {
      applyAudioVolume(state.audio.lobby, 0.55);
      return;
    }
    state.audio.lobby = playAudio("lobby-fantasy-BFiaW7RC.webm", {
      loop: true,
      factor: 0.55,
    });
  }

  function stopLobbyMusic() {
    stopAudio(state.audio.lobby);
    state.audio.lobby = null;
  }

  function playAnswerTrack(question) {
    stopAnswerTrack();
    if (!question) return;
    var file = pickAnswerTrack(Number(question.timeLimitSec || 20));
    if (!file) return;
    state.audio.answer = playAudio(file, { loop: false, factor: 0.75 });
  }

  function playPlayerAnsweredSfx() {
    if (!state.audio.unlocked) return;
    state.audio.playerAnswered = playOneShot(
      "player_answered_2-BMaxg4BR.mp3",
      0.95,
    );
  }

  function playPointsSfx() {
    if (!state.audio.unlocked) return;
    state.audio.points = playOneShot("points-CPuC0A9q.mp3", 0.9);
  }

  function playPodiumSfx() {
    if (!state.audio.unlocked) return;
    stopAudio(state.audio.podium);
    state.audio.podium = playOneShot("podium-BIaasy5o.mp3", 0.95);
  }

  function stopTransientAudio() {
    ["playerAnswered", "points", "podium"].forEach(function (key) {
      stopAudio(state.audio[key]);
      state.audio[key] = null;
    });
  }

  function stopAllGameAudio() {
    stopTransientAudio();
    stopAnswerTrack();
    stopLobbyMusic();
  }

  function unlockAudio() {
    if (state.audio.unlocked) return;
    state.audio.unlocked = true;
    refreshAllAudioVolumes();
    if (state.lastStatus === "waiting") {
      startLobbyMusic();
    }
  }

  var alertTimers = new WeakMap();

  function hideAlert(target) {
    if (!target) return;
    if (alertTimers.has(target)) {
      clearTimeout(alertTimers.get(target));
      alertTimers.delete(target);
    }
    target.classList.add("hidden");
    target.innerHTML = "";
    target.classList.remove("error", "success", "info");
  }

  function alertMeta(type) {
    if (type === "success") {
      return {
        title: tr("toast_success"),
        icon: "toast-success",
      };
    }
    if (type === "info") {
      return {
        title: tr("toast_info"),
        icon: "toast-info",
      };
    }
    return {
      title: tr("toast_error"),
      icon: "toast-error",
    };
  }

  function showAlert(target, message, type, sticky) {
    if (!target) return;
    var text = localizeMessage(message);
    if (!text) {
      hideAlert(target);
      if (target === state.seatNoticeTarget) showSeatReturning();
      return;
    }
    if (alertTimers.has(target)) {
      clearTimeout(alertTimers.get(target));
      alertTimers.delete(target);
    }
    var safeType =
      type === "success" ? "success" : type === "info" ? "info" : "error";
    var meta = alertMeta(safeType);
    target.classList.remove("hidden", "error", "success", "info");
    target.classList.add(safeType);
    target.innerHTML =
      '<div class="oq-toast-card">' +
      '<div class="oq-toast-icon">' +
      icon(meta.icon) +
      "</div>" +
      '<div class="oq-toast-body">' +
      '<strong class="oq-toast-title">' +
      escapeHtml(meta.title) +
      "</strong>" +
      '<p class="oq-toast-text">' +
      escapeHtml(text) +
      "</p>" +
      "</div>" +
      '<div class="oq-toast-actions">' +
      '<button type="button" class="oq-toast-close" data-close-toast aria-label="' +
      escapeHtml(tr("toast_close")) +
      '">' +
      icon("toast-close") +
      "</button>" +
      "</div>" +
      "</div>";
    Array.prototype.forEach.call(
      target.querySelectorAll("[data-close-toast]"),
      function (btn) {
        btn.addEventListener("click", function () {
          hideAlert(target);
        });
      },
    );
    if (sticky) return;
    var tid = setTimeout(function () {
      showAlert(target, "", "");
    }, 5200);
    alertTimers.set(target, tid);
  }

  function roomExpiryMessage(warning, lobbyEmpty) {
    var reason = String(warning.reason || "");
    var minutes = Math.max(1, Math.ceil(Number(warning.minutesLeft) || 1));
    if (reason === "hard_cap") {
      var hours = limitHours(warning.limitMinutes);
      return hours
        ? tr("room_expiry_hard_cap", { minutes: minutes, hours: hours })
        : tr("room_expiry_hard_cap_unknown", { minutes: minutes });
    }
    if (reason === "lobby_ttl") {
      return tr(lobbyEmpty ? "room_expiry_lobby_empty" : "room_expiry_lobby", { minutes: minutes });
    }
    return tr("room_expiry_idle", { minutes: minutes });
  }

  function roomExpiryTitle(reason) {
    if (reason === "hard_cap") return tr("room_expiry_title");
    if (reason === "lobby_ttl") return tr("room_expiry_title_lobby");
    return tr("room_expiry_title_idle");
  }

  function placeRoomExpiry(inWaitingPanel) {
    if (!el.roomExpiry) return;
    var grid = inWaitingPanel && el.waitingPanel ? el.waitingPanel.querySelector(".oq-waiting-grid") : null;
    var parent = grid ? el.waitingPanel : el.roomAlert && el.roomAlert.parentNode;
    var before = grid || (el.roomAlert && el.roomAlert.nextSibling);
    el.roomExpiry.classList.toggle("is-inline", !!grid);
    if (!parent || el.roomExpiry.parentNode === parent) return;
    parent.insertBefore(el.roomExpiry, before);
  }

  function roomFocusTarget() {
    var buttons = [el.topNextBtn, el.nextBtn, el.topStartBtn, el.startBtn];
    for (var i = 0; i < buttons.length; i += 1) {
      var btn = buttons[i];
      if (btn && !btn.disabled && !btn.classList.contains("hidden") && btn.getClientRects().length) {
        return btn;
      }
    }
    if (el.subjectName && el.subjectName.getClientRects().length) {
      el.subjectName.setAttribute("tabindex", "-1");
      return el.subjectName;
    }
    if (el.waitingPin && el.waitingPin.getClientRects().length) return el.waitingPin;
    return null;
  }

  function focusRoomAfterExpiry() {
    var target = roomFocusTarget();
    if (target) target.focus({ preventScroll: true });
  }

  function renderRoomExpiryWarning(warning, room) {
    var context = room && typeof room === "object" ? room : {};
    var reason = warning ? String(warning.reason || "") : "";
    var lobbyEmpty = reason === "lobby_ttl" && !context.hasPlayers;
    var text = warning ? roomExpiryMessage(warning, lobbyEmpty) : "";
    var cardKey = text ? reason + (lobbyEmpty ? "|empty" : "") : "";
    var key = text ? cardKey + "|" + text : "";
    if (key === state.roomExpiryKey) return;
    var cardChanged = cardKey !== state.roomExpiryCardKey;
    state.roomExpiryKey = key;
    state.roomExpiryCardKey = cardKey;
    if (cardChanged) state.roomExpiryDismissed = false;
    if (el.roomExpiryLive && !state.roomExpiryDismissed) el.roomExpiryLive.textContent = text;
    if (!el.roomExpiry) return;
    if (!text) {
      var hadFocus = el.roomExpiry.contains(document.activeElement);
      el.roomExpiry.classList.add("hidden");
      el.roomExpiry.innerHTML = "";
      placeRoomExpiry(false);
      if (hadFocus) focusRoomAfterExpiry();
      return;
    }
    placeRoomExpiry(String(context.status || "") === "waiting");
    if (!cardChanged) {
      var textNode = el.roomExpiry.querySelector(".oq-toast-text");
      if (textNode) textNode.textContent = text;
      return;
    }
    el.roomExpiry.innerHTML =
      '<div class="oq-toast-card">' +
      '<div class="oq-toast-icon">' +
      icon("toast-warning") +
      "</div>" +
      '<div class="oq-toast-body">' +
      '<strong class="oq-toast-title">' +
      escapeHtml(roomExpiryTitle(reason)) +
      "</strong>" +
      '<p class="oq-toast-text" aria-hidden="true">' +
      escapeHtml(text) +
      "</p>" +
      (reason === "idle_timeout"
        ? '<button type="button" class="oq-btn oq-btn-secondary oq-expiry-keep" data-room-keep-open>' +
          icon("keep-open") +
          "<span>" +
          escapeHtml(tr("room_keep_open")) +
          "</span></button>"
        : "") +
      "</div>" +
      '<div class="oq-toast-actions">' +
      '<button type="button" class="oq-toast-close" data-close-toast aria-label="' +
      escapeHtml(tr("toast_close")) +
      '">' +
      icon("toast-close") +
      "</button>" +
      "</div>" +
      "</div>";
    el.roomExpiry.classList.toggle("hidden", !!state.roomExpiryDismissed);
    Array.prototype.forEach.call(
      el.roomExpiry.querySelectorAll("[data-close-toast]"),
      function (btn) {
        btn.addEventListener("click", function () {
          state.roomExpiryDismissed = true;
          focusRoomAfterExpiry();
          el.roomExpiry.classList.add("hidden");
        });
      },
    );
    Array.prototype.forEach.call(
      el.roomExpiry.querySelectorAll("[data-room-keep-open]"),
      function (btn) {
        btn.addEventListener("click", function () {
          handleKeepRoomOpen();
        });
      },
    );
  }

  async function handleKeepRoomOpen() {
    if (state.role !== "host") return;
    try {
      var res = await emitAck("quiz:host:keep-alive", {}, 8000);
      if (!res || !res.ok) {
        showAlert(
          el.roomAlert,
          String((res && res.error) || tr("room_keep_open_failed")),
          "error",
        );
        return;
      }
      renderRoomExpiryWarning(null);
      if (el.roomExpiryLive) el.roomExpiryLive.textContent = tr("room_keep_open_done");
    } catch (_) {
      showAlert(el.roomAlert, tr("room_keep_open_failed"), "error");
    }
  }

  function sanitizePin(value) {
    return String(value == null ? "" : value)
      .replace(/[^0-9]/g, "")
      .slice(0, 6);
  }

  function formatDisplayPin(value) {
    var safe = sanitizePin(value);
    if (!safe) return "------";
    return safe.replace(/(\d{3})(?=\d)/g, "$1 ").trim();
  }

  function sanitizeName(value, fallback, maxLength) {
    var safe = String(value == null ? "" : value)
      .replace(/[<>]/g, "")
      .replace(/[\r\n\t]+/g, " ")
      .replace(/\s+/g, " ")
      .trim();
    var fallbackValue =
      fallback !== undefined && fallback !== null
        ? String(fallback)
        : String(tr("player_default_name"));
    if (!safe) safe = fallbackValue;
    var limit = Number(maxLength || 40);
    if (!Number.isFinite(limit) || limit <= 0) limit = 40;
    if (safe.length > limit) safe = safe.slice(0, limit);
    return safe;
  }

  function normalizeNameDraft(value) {
    return String(value == null ? "" : value)
      .replace(/[<>]/g, "")
      .replace(/[\r\n\t]+/g, " ")
      .replace(/\s{2,}/g, " ");
  }

  function validateJoinName(value) {
    var safe = normalizeNameDraft(value).replace(/\s+/g, " ").trim();
    if (safe.length < 1 || safe.length > 24) {
      return {
        ok: false,
        value: safe,
        error: tr("join_name_length_error"),
      };
    }
    return {
      ok: true,
      value: safe,
      error: "",
    };
  }

  function syncJoinNameValidation(forceShow) {
    if (!el.playerName) return validateJoinName("");
    var raw = String(el.playerName.value || "");
    var validated = validateJoinName(raw);
    var showError = !validated.ok && (!!forceShow || raw.trim() !== "");
    if (el.joinNameHint) {
      el.joinNameHint.textContent = showError ? validated.error : "";
      el.joinNameHint.classList.toggle("hidden", !showError);
      el.joinNameHint.classList.toggle("is-error", showError);
    }
    el.playerName.setAttribute("aria-invalid", showError ? "true" : "false");
    return validated;
  }

  function clearJoinNameValidation() {
    if (el.joinNameHint) {
      el.joinNameHint.textContent = "";
      el.joinNameHint.classList.add("hidden");
      el.joinNameHint.classList.remove("is-error");
    }
    if (el.playerName) {
      el.playerName.setAttribute("aria-invalid", "false");
    }
  }

  function sessionStore() {
    try {
      return window.sessionStorage || null;
    } catch (_) {
      return null;
    }
  }


  function isUnauthorizedSocketError(err) {
    var msg = String(err && err.message ? err.message : "").toLowerCase();
    return msg.indexOf("unauthorized") !== -1 || msg.indexOf("auth") !== -1;
  }

  async function refreshToken() {
    var res = await fetch(
      String(cfg.tokenRefreshUrl || "/api/online-quiz/token"),
      {
        method: "POST",
        headers: {
          Accept: "application/json",
          "X-CSRF-TOKEN": String(cfg.csrfToken || ""),
          "X-Requested-With": "XMLHttpRequest",
        },
        credentials: "same-origin",
      },
    );
    var data = await res.json().catch(function () {
      return {};
    });
    if (!res.ok || !data.ok || !data.token) {
      throw new Error(tr("token_refresh_failed"));
    }
    cfg.authToken = String(data.token || "");
    return cfg.authToken;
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

    var token = "";
    try {
      token = await refreshToken();
    } catch (_) {
      token = "";
    }
    if (!token) {
      scheduleTokenRotationRetry();
      return;
    }

    applySocketToken(token);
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

    try {
      var token = await refreshToken();
      if (!token || !state.socket) return;
      applySocketToken(token);
      state.socket.connect();
    } catch (_) {}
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

  function emitAck(eventName, payload, timeoutMs) {
    return new Promise(function (resolve, reject) {
      if (!state.socket || !state.socket.connected) {
        reject(new Error(tr("socket_not_connected")));
        return;
      }
      var done = false;
      var timer = setTimeout(function () {
        if (done) return;
        done = true;
        reject(new Error(tr("server_timeout")));
      }, timeoutMs || 10000);

      try {
        state.socket.emit(eventName, payload || {}, function (res) {
          if (done) return;
          done = true;
          clearTimeout(timer);
          resolve(res || {});
        });
      } catch (err) {
        if (done) return;
        done = true;
        clearTimeout(timer);
        reject(err);
      }
    });
  }

  function saveSession() {
    if (!state.pin || !state.participantId || !state.reconnectToken) return;
    var payload = {
      pin: state.pin,
      participantId: state.participantId,
      reconnectToken: state.reconnectToken,
      role: state.role,
      savedAt: Date.now(),
    };
    var store = sessionStore();
    if (!store) return;
    try {
      store.setItem(storageKey, JSON.stringify(payload));
    } catch (_) {}
  }

  function clearStoredSession() {
    var store = sessionStore();
    if (!store) return;
    try {
      store.removeItem(storageKey);
    } catch (_) {}
  }

  function clearSession() {
    clearStoredSession();
    resetSeatState();
  }

  function resetSeatState() {
    clearSeatRetry();
    state.pin = "";
    state.participantId = "";
    state.reconnectToken = "";
    state.role = "guest";
    state.hostSubjectId = 0;
    state.pinVerified = "";
    state.pinChecking = false;
    state.lastStatus = "";
    state.currentStatus = "";
    state.lastQuestionKey = "";
    state.lastAnsweredCount = 0;
    state.top5ShownKey = "";
    state.endingInProgress = false;
  }

  function preferredLobbyUrl() {
    if (cfg.showJoinPanel && !cfg.showHostPanel) {
      return String(cfg.roomUrl || cfg.homeUrl || window.location.pathname);
    }
    if (cfg.showHostPanel && !cfg.showJoinPanel) {
      return String(cfg.hostUrl || cfg.homeUrl || window.location.pathname);
    }
    return String(
      cfg.homeUrl || cfg.hostUrl || cfg.roomUrl || window.location.pathname,
    );
  }

  function currentRoleBaseUrl() {
    if (state.role === "host") {
      return String(cfg.hostUrl || preferredLobbyUrl());
    }
    if (state.role === "player") {
      return String(cfg.roomUrl || preferredLobbyUrl());
    }
    return preferredLobbyUrl();
  }

  function pageRoleMode() {
    if (cfg.showJoinPanel && !cfg.showHostPanel) return "player";
    if (cfg.showHostPanel && !cfg.showJoinPanel) return "host";
    return "mixed";
  }

  function canRestoreRoleOnCurrentPage(role) {
    var safeRole = String(role || "guest").trim().toLowerCase();
    var pageMode = pageRoleMode();
    if (pageMode === "mixed") {
      return safeRole === "host" || safeRole === "player";
    }
    return safeRole === pageMode;
  }

  function replaceHistoryUrl(url) {
    var target = String(url || "").trim();
    if (
      !target ||
      !window.history ||
      typeof window.history.replaceState !== "function"
    ) {
      return;
    }

    try {
      var resolved = new URL(target, window.location.origin);
      var current = new URL(window.location.href);
      var nextPath = resolved.pathname + resolved.search + resolved.hash;
      var currentPath = current.pathname + current.search + current.hash;
      if (nextPath === currentPath) return;
      window.history.replaceState(window.history.state, "", nextPath);
    } catch (_) {}
  }

  function syncCurrentRoomRoute() {
    var url = currentRoleBaseUrl();
    if (state.pin) {
      try {
        var parsed = new URL(url, window.location.origin);
        var paramName = state.role === "host" ? "room" : "pin";
        parsed.searchParams.delete(paramName === "room" ? "pin" : "room");
        parsed.searchParams.set(paramName, String(state.pin));
        url = parsed.toString();
      } catch (_) {}
    }
    replaceHistoryUrl(url);
  }

  function clearCurrentRoomRoute() {
    replaceHistoryUrl(currentRoleBaseUrl());
  }

  function resetCurrentRoute() {
    replaceHistoryUrl(preferredLobbyUrl());
  }

  function isMissingRoomError(message) {
    var text = String(message || "").toLowerCase();
    return text.indexOf("room topilmadi") !== -1 || text.indexOf("room ma'lumoti topilmadi") !== -1;
  }

  function isSeatGone(message) {
    return isMissingRoomError(message) || message === "Reconnect ma'lumotlari noto'g'ri.";
  }

  function isTemporaryRefusal(message) {
    return (
      message === "Juda ko'p urinish." ||
      message === "Server band. Birozdan so'ng qayta urinib ko'ring."
    );
  }

  function clearSeatRetry() {
    clearTimeout(state.seatRetryTimer);
    state.seatRetryTimer = null;
    state.seatRetryCount = 0;
    state.seatRetryTurn += 1;
    var target = state.seatNoticeTarget;
    state.seatNoticeTarget = null;
    if (target) hideAlert(target);
  }

  function isRoomShown() {
    return !!el.room && !el.room.classList.contains("hidden");
  }

  function showSeatReturning() {
    state.seatNoticeTarget = isRoomShown() ? el.roomAlert : el.lobbyAlert;
    showAlert(state.seatNoticeTarget, tr("seat_returning"), "info", true);
  }

  function holdForSeatReturn(pin) {
    if (!state.seatNoticeTarget) return false;
    if (state.seatRetryTimer && pin) {
      var saved = loadSession();
      if (!saved || saved.pin !== pin) return false;
    }
    showSeatReturning();
    return true;
  }

  function scheduleSeatRetry(turn) {
    if (turn !== state.seatRetryTurn) return true;
    if (state.seatRetryTimer) return true;
    if (state.seatRetryCount >= SEAT_RETRY_MAX) return false;
    var delay = Math.min(
      SEAT_RETRY_CAP_MS,
      SEAT_RETRY_BASE_MS * Math.pow(2, state.seatRetryCount),
    );
    state.seatRetryCount += 1;
    state.seatRetryTimer = setTimeout(retrySeatReturn, delay * (1 + Math.random()));
    if (!state.seatNoticeTarget) showSeatReturning();
    return true;
  }

  async function retrySeatReturn() {
    state.seatRetryTimer = null;
    if (!state.socket || !state.socket.connected) {
      clearSeatRetry();
      return;
    }
    if (state.joining || state.pinChecking) {
      state.seatRetryTimer = setTimeout(retrySeatReturn, SEAT_RETRY_BASE_MS);
      return;
    }
    var turn = state.seatRetryTurn;
    if (await tryRestoreHostFromQuery()) return;
    if (turn !== state.seatRetryTurn) return;
    if (await tryReconnectStored()) return;
    if (state.seatRetryTimer) return;
    await endSeatReturn();
  }

  async function endSeatReturn() {
    clearSeatRetry();
    if (isRoomShown()) {
      resetSeatState();
      switchToLobby();
      state.autoPinCheckAttempted = false;
    }
    var turn = state.seatRetryTurn;
    showAlert(el.lobbyAlert, tr("seat_return_failed"), "error", true);
    await tryAutoCheckJoinPin();
    if (turn !== state.seatRetryTurn) return;
    showAlert(el.lobbyAlert, tr("seat_return_failed"), "error", true);
  }

  function redirectToHomeAfterRoomLoss() {
    try {
      detachFromRoomSilently();
    } catch (_) {}
    resetCurrentRoute();
    clearSession();
    switchToLobby();
    window.location.assign(String(cfg.homeUrl || "/games/online-quiz"));
  }

  function loadSession() {
    var primary = sessionStore();
    try {
      var raw = primary ? primary.getItem(storageKey) : "";
      if (!raw) return null;
      var parsed = JSON.parse(raw);
      if (!parsed || typeof parsed !== "object") return null;
      if (!parsed.pin || !parsed.participantId || !parsed.reconnectToken)
        return null;
      parsed.pin = sanitizePin(parsed.pin);
      parsed.participantId = String(parsed.participantId || "").trim();
      parsed.reconnectToken = String(parsed.reconnectToken || "").trim();
      parsed.role = String(parsed.role || "guest").trim();
      var savedAt = Number(parsed.savedAt || 0);
      var now = Date.now();
      if (
        parsed.pin.length !== 6 ||
        !parsed.participantId ||
        !parsed.reconnectToken ||
        !savedAt ||
        savedAt > now + 300000 ||
        now - savedAt > sessionTtlMs
      ) {
        clearStoredSession();
        return null;
      }
      return parsed;
    } catch (_) {
      clearStoredSession();
      return null;
    }
  }

  function buildFinishedStateKey(packet) {
    if (!packet || String(packet.status || "") !== "finished") return "";
    var roomCode = String(packet.roomCode || packet.pin || "").trim();
    var endedAt = Number(packet.endedAt || 0);
    if (!roomCode || endedAt <= 0) return "";
    return roomCode + ":" + String(Math.round(endedAt));
  }

  function readSeenFinalKey() {
    try {
      var raw = localStorage.getItem(finalSeenKey);
      if (!raw) return "";
      if (raw.charAt(0) !== "{") return String(raw);
      var parsed = JSON.parse(raw);
      return parsed && parsed.key ? String(parsed.key) : "";
    } catch (_) {
      return "";
    }
  }

  function rememberSeenFinal(packet) {
    var key = buildFinishedStateKey(packet);
    if (!key) return "";
    try {
      localStorage.setItem(
        finalSeenKey,
        JSON.stringify({
          key: key,
          seenAt: Date.now(),
        }),
      );
    } catch (_) {}
    return key;
  }

  function hasSeenFinal(packet) {
    var key = buildFinishedStateKey(packet);
    return !!key && key === readSeenFinalKey();
  }

  function hasCompetitiveWinner(packet) {
    if (!packet || typeof packet !== "object") return false;
    return Array.isArray(packet.players) && packet.players.length > 0;
  }

  function finalPodiumPlayers(packet) {
    return hasCompetitiveWinner(packet) &&
      Array.isArray(packet && packet.players)
      ? packet.players
      : [];
  }

  function prefersReducedMotion() {
    return !!(
      window.matchMedia &&
      window.matchMedia("(prefers-reduced-motion: reduce)").matches
    );
  }

  function resetTimer() {
    if (state.timerId) {
      clearInterval(state.timerId);
      state.timerId = 0;
    }
    state.questionEndsAt = 0;
    state.questionDurationMs = 0;
    if (el.timer) el.timer.textContent = "00";
    syncStageTimerValue(0);
    syncExtendedTimerUi(0, 0, false);
    if (el.timerBox) el.timerBox.classList.remove("is-urgent");
  }

  function syncExtendedTimerUi(seconds, remainingMs, forceUrgent) {
    var safeSeconds = Math.max(0, Math.round(Number(seconds || 0)));
    var totalMs = Math.max(0, Number(state.questionDurationMs || 0));
    var safeRemainingMs = Math.max(0, Number(remainingMs || 0));
    var ratio = totalMs > 0 ? Math.max(0, Math.min(1, safeRemainingMs / totalMs)) : 0;
    var urgent = typeof forceUrgent === "boolean" ? forceUrgent : safeSeconds <= 5 && safeSeconds > 0;

    if (el.timerCircleValue) {
      el.timerCircleValue.textContent = String(safeSeconds).padStart(2, "0");
    }
    if (el.timerCircle) {
      el.timerCircle.style.setProperty("--oq-timer-progress", String(ratio));
      el.timerCircle.classList.toggle("is-urgent", urgent);
    }
    if (el.playerTimerFill) {
      el.playerTimerFill.style.width = String((ratio * 100).toFixed(2)) + "%";
    }
  }

  function startTimer(endsAt, durationMs) {
    var nextEndsAt = Number(endsAt || 0);
    if (!nextEndsAt || !el.timer) {
      resetTimer();
      return;
    }
    var nextDurationMs = Math.max(
      0,
      Number(durationMs || state.questionDurationMs || 0),
    );

    if (
      state.timerId &&
      state.questionEndsAt &&
      Math.abs(state.questionEndsAt - nextEndsAt) < 250
    ) {
      state.questionEndsAt = nextEndsAt;
      if (nextDurationMs > 0) state.questionDurationMs = nextDurationMs;
      return;
    }

    resetTimer();
    state.questionEndsAt = nextEndsAt;
    state.questionDurationMs = nextDurationMs;

    var tick = function () {
      var remainingMs = Math.max(0, state.questionEndsAt - currentServerNow());
      var diff = Math.max(
        0,
        Math.ceil(remainingMs / 1000),
      );
      el.timer.textContent = String(diff).padStart(2, "0");
      syncStageTimerValue(diff);
      syncExtendedTimerUi(diff, remainingMs);
      if (el.timerBox) {
        var urgent = diff <= 5 && diff > 0;
        el.timerBox.classList.toggle("is-urgent", urgent);
      }
      if (diff <= 0) {
        resetTimer();
      }
    };
    tick();
    state.timerId = setInterval(tick, 250);
  }

  var avatarCatalog = {
    rocket: {
      label: tr("avatar_rocket"),
      base: "#5b21b6",
      accent: "#8b5cf6",
      glow: "#fbbf24",
      art: function (meta) {
        return (
          '<path d="M35.1 16.5c-4.4 1.4-8.7 4.8-11.5 9.3l-1.7 2.8-4 1.5c-1.4.5-2.4 1.9-2.4 3.4 0 1 .4 1.9 1.1 2.6l7.3-.9 2.4 7.3c.7.7 1.6 1.1 2.6 1.1 1.5 0 2.9-1 3.4-2.4l1.5-4 2.8-1.7c4.5-2.8 7.9-7.1 9.3-11.5l1.3-4.4-4.4 1.3Z" fill="#fff"/>' +
          '<circle cx="34.2" cy="28.8" r="3.4" fill="' +
          meta.base +
          '"/>' +
          '<path d="M21.1 41.1c-2.7.5-4.8 2.6-5.3 5.3 2.7-.5 4.8-2.6 5.3-5.3Zm5.8 5.8c-1.9.3-3.4 1.8-3.7 3.7 1.9-.3 3.4-1.8 3.7-3.7Z" fill="' +
          meta.glow +
          '"/>'
        );
      },
    },
    cat: {
      label: tr("avatar_cat"),
      base: "#0f766e",
      accent: "#14b8a6",
      glow: "#f59e0b",
      art: function (meta) {
        return (
          '<path d="M22 23.5 28 17l4.2 4.7 4.1-4.7 5.7 6.5 3 7.7c0 9.1-5.8 15.6-13 15.6s-13-6.5-13-15.6l3-7.7Z" fill="#fff"/>' +
          '<circle cx="27.6" cy="31.1" r="2.5" fill="' +
          meta.base +
          '"/>' +
          '<circle cx="36.4" cy="31.1" r="2.5" fill="' +
          meta.base +
          '"/>' +
          '<path d="M31.9 33.8 29.7 36l2.2 2.2 2.2-2.2-2.2-2.2Z" fill="' +
          meta.glow +
          '"/>' +
          '<path d="M25.4 39.5c2.2 1.9 4.4 2.8 6.6 2.8s4.4-.9 6.6-2.8" stroke="' +
          meta.base +
          '" stroke-width="3" stroke-linecap="round"/>'
        );
      },
    },
    fox: {
      label: tr("avatar_fox"),
      base: "#b45309",
      accent: "#f97316",
      glow: "#fde68a",
      art: function (meta) {
        return (
          '<path d="M32 15.4 45.6 24l-3.6 16.1L32 48.6l-10-8.5L18.4 24 32 15.4Z" fill="#fff"/>' +
          '<path d="M24 27.5 32 35l8-7.5" fill="' +
          meta.glow +
          '"/>' +
          '<circle cx="27.5" cy="29.5" r="2.2" fill="' +
          meta.base +
          '"/>' +
          '<circle cx="36.5" cy="29.5" r="2.2" fill="' +
          meta.base +
          '"/>' +
          '<path d="M28.4 38.2c1.2 1 2.4 1.5 3.6 1.5s2.4-.5 3.6-1.5" stroke="' +
          meta.base +
          '" stroke-width="3" stroke-linecap="round"/>'
        );
      },
    },
    owl: {
      label: tr("avatar_owl"),
      base: "#1d4ed8",
      accent: "#38bdf8",
      glow: "#facc15",
      art: function (meta) {
        return (
          '<path d="M22 20c0-3.3 2.2-6 5-6h10c2.8 0 5 2.7 5 6v16.4c0 7.1-4.2 11.6-10 11.6s-10-4.5-10-11.6V20Z" fill="#fff"/>' +
          '<circle cx="27.4" cy="30.2" r="5.8" fill="' +
          meta.accent +
          '"/>' +
          '<circle cx="36.6" cy="30.2" r="5.8" fill="' +
          meta.accent +
          '"/>' +
          '<circle cx="27.4" cy="30.2" r="2.4" fill="' +
          meta.base +
          '"/>' +
          '<circle cx="36.6" cy="30.2" r="2.4" fill="' +
          meta.base +
          '"/>' +
          '<path d="M32 33.4 28.8 37h6.4L32 33.4Z" fill="' +
          meta.glow +
          '"/>'
        );
      },
    },
    robot: {
      label: tr("avatar_robot"),
      base: "#475569",
      accent: "#94a3b8",
      glow: "#22d3ee",
      art: function (meta) {
        return (
          '<rect x="18" y="20" width="28" height="22" rx="8" fill="#fff"/>' +
          '<rect x="29" y="13" width="6" height="8" rx="3" fill="#fff"/>' +
          '<circle cx="32" cy="11.5" r="2.5" fill="' +
          meta.glow +
          '"/>' +
          '<circle cx="25.2" cy="30.5" r="3" fill="' +
          meta.base +
          '"/>' +
          '<circle cx="38.8" cy="30.5" r="3" fill="' +
          meta.base +
          '"/>' +
          '<rect x="25.5" y="36.3" width="13" height="3.4" rx="1.7" fill="' +
          meta.accent +
          '"/>' +
          '<path d="M22.4 20 20 17.6M41.6 20l2.4-2.4" stroke="#fff" stroke-width="3" stroke-linecap="round"/>'
        );
      },
    },
    bolt: {
      label: tr("avatar_bolt"),
      base: "#0f172a",
      accent: "#334155",
      glow: "#22c55e",
      art: function (meta) {
        return (
          '<path d="M34.4 15.2 21.8 34h8.4l-3.6 14.8 15.6-22h-8.1l3.3-11.6Z" fill="#fff"/>' +
          '<path d="M32.4 17.8 24.9 31h6.1l-2.4 9.4 10.7-15.3h-5.5l2.1-7.3Z" fill="' +
          meta.glow +
          '" opacity=".85"/>'
        );
      },
    },
    star: {
      label: tr("avatar_star"),
      base: "#be185d",
      accent: "#ec4899",
      glow: "#fcd34d",
      art: function (meta) {
        return (
          '<path d="m32 15.6 5 10.1 11.2 1.6-8.1 7.7 1.9 11.1L32 40.8l-10 5.3 1.9-11.1-8.1-7.7 11.2-1.6 5-10.1Z" fill="#fff"/>' +
          '<path d="m32 20.7 3.2 6.4 7.1 1-5.1 4.9 1.2 7.1-6.4-3.4-6.4 3.4 1.2-7.1-5.1-4.9 7.1-1 3.2-6.4Z" fill="' +
          meta.glow +
          '" opacity=".85"/>'
        );
      },
    },
    crown: {
      label: tr("avatar_crown"),
      base: "#7c3aed",
      accent: "#c084fc",
      glow: "#fbbf24",
      art: function (meta) {
        return (
          '<path d="m18 42 3.4-18 10.1 8 10.6-14 3.9 24H18Z" fill="#fff"/>' +
          '<path d="M22.8 38.6h18.4" stroke="' +
          meta.glow +
          '" stroke-width="3.2" stroke-linecap="round"/>' +
          '<circle cx="21.4" cy="23.8" r="2.7" fill="' +
          meta.glow +
          '"/>' +
          '<circle cx="31.5" cy="31.8" r="2.6" fill="' +
          meta.glow +
          '"/>' +
          '<circle cx="42.1" cy="18.6" r="2.7" fill="' +
          meta.glow +
          '"/>'
        );
      },
    },
    brain: {
      label: tr("avatar_brain"),
      base: "#7c2d12",
      accent: "#fb7185",
      glow: "#fda4af",
      art: function (meta) {
        return (
          '<path d="M26 18c-4 0-7 3.1-7 7.1 0 1.1.2 2.1.7 3.1-2.3 1.2-3.7 3.6-3.7 6.4 0 4.3 3.5 7.8 7.8 7.8h16.4c4.3 0 7.8-3.5 7.8-7.8 0-2.8-1.4-5.2-3.7-6.4.5-1 .7-2 .7-3.1 0-4-3-7.1-7-7.1-1.9 0-3.7.7-5 1.9-1.3-1.2-3.1-1.9-5-1.9Z" fill="#fff"/>' +
          '<path d="M32 22.5v18.5M26.2 25.8c1.8 1.1 2.7 2.8 2.7 5.1 0 2.3-.9 4-2.7 5.1m11.6-10.2c-1.8 1.1-2.7 2.8-2.7 5.1 0 2.3.9 4 2.7 5.1" stroke="' +
          meta.base +
          '" stroke-width="2.8" stroke-linecap="round"/>'
        );
      },
    },
    book: {
      label: tr("avatar_book"),
      base: "#1d4ed8",
      accent: "#93c5fd",
      glow: "#fde68a",
      art: function (meta) {
        return (
          '<path d="M18 19c0-2.2 1.8-4 4-4h10.4c2.2 0 4 1.8 4 4v23.8H22c-2.2 0-4-1.8-4-4V19Z" fill="#fff"/>' +
          '<path d="M32 15h10c2.2 0 4 1.8 4 4v19.8c0 2.2-1.8 4-4 4H32V15Z" fill="rgba(255,255,255,0.84)"/>' +
          '<path d="M25 23.5h7.1M25 28.8h7.1M25 34.1h7.1M35.3 23.8h5.6M35.3 29h5.6M35.3 34.2h5.6" stroke="' +
          meta.base +
          '" stroke-width="2.5" stroke-linecap="round"/>' +
          '<path d="M32 15.6v27" stroke="' +
          meta.glow +
          '" stroke-width="2.2" stroke-linecap="round"/>'
        );
      },
    },
  };

  var avatarOrder = Array.isArray(cfg.avatarOptions)
    ? cfg.avatarOptions
        .map(function (code) {
          return String(code || "").trim().toLowerCase();
        })
        .filter(function (code) {
          return Object.prototype.hasOwnProperty.call(avatarCatalog, code);
        })
    : [];
  if (!avatarOrder.length) avatarOrder = Object.keys(avatarCatalog);
  state.selectedAvatar = avatarOrder[0] || "rocket";

  function normalizeAvatarCode(code) {
    var safe = String(code || "").trim().toLowerCase();
    if (Object.prototype.hasOwnProperty.call(avatarCatalog, safe)) return safe;
    return avatarOrder[0] || "rocket";
  }

  function getAvatarMeta(code) {
    return avatarCatalog[normalizeAvatarCode(code)];
  }

  function getAvatarSvg(code) {
    var meta = getAvatarMeta(code);
    return (
      '<svg viewBox="0 0 64 64" role="img" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg">' +
      '<circle cx="32" cy="32" r="28" fill="' +
      meta.base +
      '"/>' +
      '<circle cx="20" cy="18" r="10" fill="' +
      meta.accent +
      '" opacity=".92"/>' +
      '<circle cx="47" cy="46" r="11" fill="' +
      meta.glow +
      '" opacity=".82"/>' +
      '<circle cx="47" cy="16" r="4.5" fill="#fff" opacity=".18"/>' +
      meta.art(meta) +
      "</svg>"
    );
  }

  function getAvatarMarkup(code, variant) {
    var safeVariant = String(variant || "picker")
      .trim()
      .toLowerCase()
      .replace(/[^a-z0-9-]/g, "");
    return (
      '<span class="oq-avatar-badge oq-avatar-badge--' +
      safeVariant +
      '" aria-hidden="true">' +
      getAvatarSvg(code) +
      "</span>"
    );
  }

  function renderAvatarPicker() {
    if (!el.avatarGrid) return;
    state.selectedAvatar = normalizeAvatarCode(state.selectedAvatar);
    el.avatarGrid.innerHTML = avatarOrder
      .map(function (code) {
        var meta = getAvatarMeta(code);
        var active = code === state.selectedAvatar ? " is-active" : "";
        return (
          '<button type="button" class="oq-avatar' +
          active +
          '" data-avatar="' +
          escapeHtml(code) +
          '" aria-label="' +
          escapeHtml(meta.label) +
          '" title="' +
          escapeHtml(meta.label) +
          '">' +
          '<span class="oq-avatar-art">' +
          getAvatarMarkup(code, "picker") +
          '</span><span class="oq-avatar-check" aria-hidden="true">' +
          icon("avatar-check") +
          "</span></button>"
        );
      })
      .join("");
  }

  function renderWaitingAvatarChoices() {
    state.selectedAvatar = normalizeAvatarCode(state.selectedAvatar);
    return avatarOrder
      .map(function (code) {
        var meta = getAvatarMeta(code);
        var active = code === state.selectedAvatar ? " is-active" : "";
        return (
          '<button type="button" class="oq-waiting-avatar-option' +
          active +
          '" data-waiting-avatar="' +
          escapeHtml(code) +
          '" aria-label="' +
          escapeHtml(meta.label) +
          '" title="' +
          escapeHtml(meta.label) +
          '">' +
          getAvatarMarkup(code, "waiting-picker") +
          "</button>"
        );
      })
      .join("");
  }

  function waitingNameWidthUnits(name, minUnits, maxUnits) {
    var safe = String(name || "").trim().replace(/\s+/g, " ");
    var min = Math.max(4, Number(minUnits || 0) || 6);
    var max = Math.max(min, Number(maxUnits || 0) || 24);
    return Math.max(min, Math.min(max, safe.length || min));
  }

  function splitDisplayNameLines(name) {
    var safe = String(name || "").trim().replace(/\s+/g, " ");
    return [safe];
  }

  function wrappedDisplayName(name) {
    var safe = String(name || "").trim().replace(/\s+/g, " ");
    return {
      lines: [safe],
      maxLineChars: safe.length,
      markup: escapeHtml(safe),
    };
  }

  function clampNumber(value, min, max) {
    return Math.max(min, Math.min(max, Number(value || 0)));
  }

  function scheduleWaitingLobbyLayout() {
    if (!el.waitingParticipants) return;
    if (state.waitingLayoutSyncRaf) return;
    state.waitingLayoutSyncRaf = window.requestAnimationFrame(function () {
      state.waitingLayoutSyncRaf = 0;
      syncWaitingLobbyLayout();
    });
  }

  function measureWaitingNameWidth(node) {
    if (!node) return 0;
    var source = String(node.getAttribute("title") || node.textContent || "").trim();
    var lines = splitDisplayNameLines(source);
    var style = window.getComputedStyle(node);
    var canvas = measureWaitingNameWidth.canvas;
    if (!canvas) {
      canvas = document.createElement("canvas");
      measureWaitingNameWidth.canvas = canvas;
    }
    var ctx = canvas.getContext("2d");
    if (!ctx) {
      return Math.ceil(Number(node.getBoundingClientRect().width || 0));
    }
    ctx.font =
      style.font && String(style.font || "").trim()
        ? style.font
        : [
            style.fontStyle,
            style.fontVariant,
            style.fontWeight,
            style.fontSize,
            style.fontFamily,
          ]
            .filter(Boolean)
            .join(" ");
    var letterSpacing = parseFloat(style.letterSpacing || "0") || 0;
    return Math.ceil(
      lines.reduce(function (maxWidth, line) {
        var safeLine = String(line || "");
        var measuredWidth = Number(ctx.measureText(safeLine).width || 0);
        if (letterSpacing && safeLine.length > 1) {
          measuredWidth += letterSpacing * (safeLine.length - 1);
        }
        return Math.max(maxWidth, measuredWidth);
      }, 0),
    );
  }

  function fitWaitingCardToContent(card, frameWidth) {
    if (!card) return;
    var nameNode = card.querySelector(".oq-waiting-player-name, .oq-waiting-self-name");
    var avatarNode = card.querySelector(".oq-waiting-player-avatar, .oq-waiting-self-avatar");
    if (!nameNode || !avatarNode) return;

    var cardStyle = window.getComputedStyle(card);
    var nameStyle = window.getComputedStyle(nameNode);
    var paddingLeft = parseFloat(cardStyle.paddingLeft || "0") || 0;
    var paddingRight = parseFloat(cardStyle.paddingRight || "0") || 0;
    var borderLeft = parseFloat(cardStyle.borderLeftWidth || "0") || 0;
    var borderRight = parseFloat(cardStyle.borderRightWidth || "0") || 0;
    var namePaddingLeft = parseFloat(nameStyle.paddingLeft || "0") || 0;
    var namePaddingRight = parseFloat(nameStyle.paddingRight || "0") || 0;
    var nameBorderLeft = parseFloat(nameStyle.borderLeftWidth || "0") || 0;
    var nameBorderRight = parseFloat(nameStyle.borderRightWidth || "0") || 0;
    var columnGap = parseFloat(cardStyle.columnGap || "0") || 0;
    // offsetWidth is the untransformed box: the card measures itself while its entrance still scales it.
    var avatarWidth = Math.ceil(
      Number(avatarNode.offsetWidth || avatarNode.getBoundingClientRect().width || 0),
    );
    var nameWidth = Math.ceil(
      measureWaitingNameWidth(nameNode) +
        namePaddingLeft +
        namePaddingRight +
        nameBorderLeft +
        nameBorderRight,
    );
    var naturalWidth = Math.ceil(
      avatarWidth + nameWidth + columnGap + paddingLeft + paddingRight + borderLeft + borderRight,
    );
    var availableWidth = Math.max(0, Math.floor(Number(frameWidth || 0)));
    var appliedWidth = naturalWidth;

    if (availableWidth > 0) {
      appliedWidth = Math.min(naturalWidth, availableWidth);
      card.style.setProperty("max-width", String(availableWidth) + "px", "important");
    } else {
      card.style.removeProperty("max-width");
    }

    var usableNameWidth = Math.max(
      0,
      Math.floor(
        appliedWidth - avatarWidth - columnGap - paddingLeft - paddingRight - borderLeft - borderRight,
      ),
    );

    if (usableNameWidth > 0) {
      nameNode.style.setProperty("box-sizing", "border-box", "important");
      nameNode.style.setProperty("width", String(usableNameWidth) + "px", "important");
      nameNode.style.setProperty("max-width", String(usableNameWidth) + "px", "important");
    } else {
      nameNode.style.removeProperty("box-sizing");
      nameNode.style.removeProperty("width");
      nameNode.style.removeProperty("max-width");
    }

    card.style.setProperty("box-sizing", "border-box", "important");
    card.style.setProperty("width", String(Math.max(appliedWidth, 0)) + "px", "important");
    card.style.setProperty("min-width", "0px", "important");
  }

  function syncWaitingLobbyLayout() {
    if (!el.waitingParticipants) return;
    var container = el.waitingParticipants;
    if (container.classList.contains("hidden")) return;

    var cards = Array.prototype.slice.call(
      container.querySelectorAll(".oq-waiting-player"),
    );
    var frame = container.parentElement || container;
    var containerWidth = Math.max(0, Number(frame.clientWidth || 0));
    container.style.removeProperty("--oq-lobby-card-width");
    container.style.removeProperty("--oq-lobby-gap");
    container.style.removeProperty("--oq-lobby-columns");
    container.style.removeProperty("--oq-lobby-grid-width");
    if (containerWidth > 0) {
      container.style.setProperty("--oq-lobby-max-width", String(containerWidth) + "px");
    } else {
      container.style.removeProperty("--oq-lobby-max-width");
    }

    cards.forEach(function (card) {
      if (!card) return;
      card.style.removeProperty("width");
      card.style.removeProperty("min-width");
      card.style.removeProperty("max-width");
      var nameNode = card.querySelector(".oq-waiting-player-name");
      if (nameNode) {
        nameNode.style.removeProperty("width");
        nameNode.style.removeProperty("max-width");
      }
      fitWaitingCardToContent(card, containerWidth);
    });

    var selfCard = container.querySelector(".oq-waiting-self-card");
    if (selfCard) {
      selfCard.style.removeProperty("width");
      selfCard.style.removeProperty("min-width");
      selfCard.style.removeProperty("max-width");
      var selfNameNode = selfCard.querySelector(".oq-waiting-self-name");
      if (selfNameNode) {
        selfNameNode.style.removeProperty("width");
        selfNameNode.style.removeProperty("max-width");
      }
      fitWaitingCardToContent(selfCard, containerWidth);
    }
  }

  function syncWaitingAvatarModal() {
    if (!el.avatarModalGrid) return;
    el.avatarModalGrid.innerHTML = renderWaitingAvatarChoices();
  }

  function openWaitingAvatarModal() {
    if (!el.avatarModal) return;
    state.waitingAvatarPickerOpen = true;
    renderWaitingParticipants(state.lastRenderedPlayers, true);
    syncWaitingAvatarModal();
    openModal(el.avatarModal, { focusSelector: "#oqAvatarModalCloseBtn" });
  }

  function closeWaitingAvatarModal() {
    state.waitingAvatarPickerOpen = false;
    closeModal(el.avatarModal);
    if (state.role === "player" && String(state.currentStatus || "") === "waiting") {
      renderWaitingParticipants(state.lastRenderedPlayers, true);
    }
  }

  function findSelfPlayer(players) {
    var list = Array.isArray(players) ? players : [];
    for (var i = 0; i < list.length; i += 1) {
      if (list[i] && list[i].isMe) return list[i];
    }
    var myId = String(state.participantId || "").trim();
    if (!myId) return null;
    for (var j = 0; j < list.length; j += 1) {
      var player = list[j];
      if (!player) continue;
      if (String(player.participantId || "").trim() === myId) return player;
    }
    return null;
  }

  function renderPodium(players, totalQuestions) {
    if (!el.podium) return;
    var ranked = Array.isArray(players) ? players.filter(Boolean) : [];
    var list = ranked.slice(0, 3);
    var runners = ranked.slice(3, 5);
    var layout = [
      [],
      [1],
      [2, 1],
      [2, 1, 3],
    ][Math.min(list.length, 3)];

    var podiumName = function (player) {
      var nickname = String((player && player.nickname) || "").trim();
      return nickname || tr("player_default_name");
    };

    var buildMainSlot = function (rank) {
      var player = list[rank - 1];
      var nickname = podiumName(player);
      return (
        '<div class="oq-podium-slot oq-podium-' +
        String(rank) +
        ' is-filled" data-rank="' +
        String(rank) +
        '">' +
        '<div class="oq-podium-nameplate" title="' +
        escapeHtml(nickname) +
        '">' +
        '<span class="oq-podium-nameplate-avatar">' +
        getAvatarMarkup(String(player.avatar || ""), "podium") +
        "</span>" +
        '<span class="oq-podium-nameplate-name">' +
        wrappedDisplayName(nickname).markup +
        "</span>" +
        "</div>" +
        '<div class="oq-podium-block" data-podium-card>' +
        '<div class="oq-podium-medal" data-podium-medal aria-hidden="true">' +
        '<span class="oq-podium-medal-shape">' +
        String(rank) +
        "</span>" +
        "</div>" +
        '<div class="oq-podium-score">' +
        formatBall(Number(player.score || 0)) +
        "</div>" +
        "</div>" +
        "</div>"
      );
    };

    var buildRunnerRow = function (player, index) {
      var rank = index + 4;
      var nickname = podiumName(player);
      return (
        '<li class="oq-runner-card is-hidden" data-rank="' +
        String(rank) +
        '">' +
        '<span class="oq-runner-rank">' +
        top5RankMarkup(rank) +
        "</span>" +
        '<span class="oq-runner-avatar">' +
        getAvatarMarkup(String(player.avatar || ""), "runner") +
        "</span>" +
        '<span class="oq-runner-meta">' +
        '<span class="oq-runner-name" title="' +
        escapeHtml(nickname) +
        '">' +
        wrappedDisplayName(nickname).markup +
        "</span>" +
        '<span class="oq-runner-score">' +
        formatBall(Number(player.score || 0)) +
        "</span>" +
        "</span>" +
        "</li>"
      );
    };

    var html =
      '<div class="oq-podium-shell is-count-' +
      String(layout.length) +
      '" data-filled-count="' +
      String(list.length) +
      '"><div class="oq-podium-main">' +
      layout.map(buildMainSlot).join("") +
      "</div>";

    if (runners.length) {
      html +=
        '<ol class="oq-podium-runners" data-podium-runners>' +
        runners.map(buildRunnerRow).join("") +
        "</ol>";
    }

    el.podium.innerHTML = html + "</div>";
  }

  function revealPodiumRunners() {
    if (!el.podium) return;
    var rows = el.podium.querySelectorAll(".oq-runner-card");
    for (var i = 0; i < rows.length; i += 1) {
      rows[i].classList.remove("is-hidden");
    }
  }

  function clearFinalRevealTimers() {
    if (
      state.finalRevealTimeline &&
      typeof state.finalRevealTimeline.kill === "function"
    ) {
      state.finalRevealTimeline.kill();
    }
    state.finalRevealTimeline = null;

    if (!Array.isArray(state.finalRevealTimerIds)) {
      state.finalRevealTimerIds = [];
      return;
    }
    while (state.finalRevealTimerIds.length) {
      var timerId = state.finalRevealTimerIds.pop();
      if (timerId) clearTimeout(timerId);
    }
  }

  function renderFinalResult(packet) {
    if (!packet || typeof packet !== "object" || !el.final) return;
    var players = finalPodiumPlayers(packet);
    var winner = String(packet.winnerName || "").trim();
    var winnerScore = Number(packet.winnerScore || 0);
    var totalQuestions = Math.max(
      0,
      Number(packet.totalQuestions || state.totalQuestions || 0),
    );

    clearFinalRevealTimers();
    renderFinalFeedback(packet);
    renderPodium(players, totalQuestions);
    applyStaticPodiumWinnerFocus();

    if (el.finalSuspense) {
      el.finalSuspense.classList.add("hidden");
      el.finalSuspense.textContent = "";
    }
    if (el.winnerText) {
      el.winnerText.classList.remove("hidden");
      el.winnerText.textContent = winner
        ? formatWinnerLine(winner, formatBall(winnerScore))
        : tr("no_winner");
    }

    el.final.classList.remove("is-revealing");
    el.final.classList.add("is-reveal-done");
  }

  function applyStaticPodiumWinnerFocus() {
    if (!el.podium) return;
    revealPodiumRunners();
    var shell = el.podium.querySelector(".oq-podium-shell");
    var winnerSlot = shell ? shell.querySelector('[data-rank="1"]') : null;
    if (!shell || !winnerSlot) return;
    shell.classList.remove("is-winner-focused");
    shell.classList.add("is-reveal-done");
    winnerSlot.classList.add("is-grand-reveal");
  }

  function startFinalReveal(packet) {
    if (!packet || typeof packet !== "object") return;
    if (!el.final) return;

    clearFinalRevealTimers();
    el.final.classList.add("is-revealing");
    el.final.classList.remove("is-reveal-done");

    var players = finalPodiumPlayers(packet);
    var winner = String(packet.winnerName || "").trim();
    var winnerScore = Number(packet.winnerScore || 0);
    var totalQuestions = Math.max(
      0,
      Number(packet.totalQuestions || state.totalQuestions || 0),
    );

    renderFinalFeedback(packet);

    if (el.finalSuspense) {
      el.finalSuspense.textContent = tr("top_results_preparing");
      el.finalSuspense.classList.remove("hidden");
    }
    if (el.winnerText) {
      el.winnerText.classList.remove("hidden");
      el.winnerText.textContent = tr("results_preparing");
    }

    renderPodium(players, totalQuestions);
    stopAnswerTrack();
    stopLobbyMusic();
    stopTransientAudio();
    playPodiumSfx();

    if (!players.length) {
      if (el.finalSuspense) {
        el.finalSuspense.classList.add("hidden");
        el.finalSuspense.textContent = "";
      }
      renderPodium([]);
      if (el.winnerText) {
        el.winnerText.classList.remove("hidden");
        el.winnerText.textContent = tr("no_winner");
      }
      el.final.classList.remove("is-revealing");
      el.final.classList.add("is-reveal-done");
      return;
    }

    if (prefersReducedMotion()) {
      applyStaticPodiumWinnerFocus();
      if (el.finalSuspense) {
        el.finalSuspense.classList.add("hidden");
        el.finalSuspense.textContent = "";
      }
      if (el.winnerText) {
        el.winnerText.classList.remove("hidden");
        el.winnerText.textContent = winner
          ? formatWinnerLine(winner, formatBall(winnerScore))
          : tr("no_winner");
      }
      el.final.classList.remove("is-revealing");
      el.final.classList.add("is-reveal-done");
      return;
    }

    var shell = el.podium.querySelector(".oq-podium-shell");
    var secondSlot = shell ? shell.querySelector('[data-rank="2"]') : null;
    var thirdSlot = shell ? shell.querySelector('[data-rank="3"]') : null;
    var winnerSlot = shell ? shell.querySelector('[data-rank="1"]') : null;
    var winnerCard = winnerSlot
      ? winnerSlot.querySelector("[data-podium-card]")
      : null;
    var winnerMedal = winnerSlot
      ? winnerSlot.querySelector("[data-podium-medal]")
      : null;
    var winnerGlow = winnerSlot
      ? winnerSlot.querySelector("[data-podium-card-glow]")
      : null;
    var winnerBase = winnerSlot
      ? winnerSlot.querySelector("[data-podium-base]")
      : null;
    var spotlight = shell ? shell.querySelector("[data-podium-spotlight]") : null;
    var backdrop = shell ? shell.querySelector("[data-podium-backdrop]") : null;
    var sideSlots = shell
      ? shell.querySelectorAll('[data-rank="2"],[data-rank="3"]')
      : [];

    var revealTargets = function (target) {
      if (!target) return null;
      if (typeof target.length === "number" && !target.length) return null;
      return target;
    };
    var setReveal = function (target, vars) {
      var safe = revealTargets(target);
      if (safe) gsapLib.set(safe, vars);
    };
    // A board with fewer than three places has no second or third plinth to tween.
    var sparePodiumTarget = document.createElement("div");
    var tweenTarget = function (target) {
      return revealTargets(target) || sparePodiumTarget;
    };

    if (!gsapLib || !shell || !winnerSlot || !winnerCard || !winnerMedal) {
      applyStaticPodiumWinnerFocus();
      if (el.finalSuspense) {
        el.finalSuspense.classList.add("hidden");
        el.finalSuspense.textContent = "";
      }
      if (el.winnerText) {
        el.winnerText.classList.remove("hidden");
        el.winnerText.textContent = winner
          ? formatWinnerLine(winner, formatBall(winnerScore))
          : tr("no_winner");
      }
      el.final.classList.remove("is-revealing");
      el.final.classList.add("is-reveal-done");
      launchConfetti();
      return;
    }

    shell.classList.add("is-winner-focused");
    winnerSlot.classList.add("is-grand-reveal");
    if (el.finalSuspense) {
      el.finalSuspense.textContent = tr("announcing_winner");
    }
    if (el.winnerText) {
      el.winnerText.textContent = tr("announcing_winner");
    }

    setReveal(backdrop, { opacity: 0 });
    setReveal(spotlight, {
      opacity: 0,
      scale: 0.2,
      transformOrigin: "50% 50%",
    });
    setReveal([secondSlot, thirdSlot, winnerSlot].filter(Boolean), {
      y: 84,
      opacity: 0,
      transformOrigin: "50% 100%",
    });
    gsapLib.set(winnerCard, {
      y: 0,
      scale: 1,
      zIndex: 100,
      transformOrigin: "50% 100%",
      clearProps: "filter",
    });
    setReveal(winnerBase, {
      scaleY: 1,
      transformOrigin: "50% 100%",
    });
    gsapLib.set(winnerMedal, {
      y: -200,
      opacity: 0,
      rotate: -8,
      scale: 0.86,
      transformOrigin: "50% 50%",
    });
    setReveal(winnerGlow, {
      scale: 0.55,
      opacity: 0,
      transformOrigin: "50% 50%",
    });
    setReveal(sideSlots, {
      scale: 1,
      filter: "blur(0px) brightness(1)",
      transformOrigin: "50% 100%",
    });

    state.finalRevealTimeline = gsapLib.timeline({
      defaults: {
        ease: "power3.out",
      },
      onComplete: function () {
        state.finalRevealTimeline = null;
        if (el.finalSuspense) {
          el.finalSuspense.classList.add("hidden");
          el.finalSuspense.textContent = "";
        }
        if (el.winnerText) {
          el.winnerText.classList.remove("hidden");
          el.winnerText.textContent = winner
            ? formatWinnerLine(winner, formatBall(winnerScore))
            : tr("no_winner");
        }
        el.final.classList.remove("is-revealing");
        el.final.classList.add("is-reveal-done");
        shell.classList.remove("is-winner-focused");
        shell.classList.add("is-reveal-done");
        revealPodiumRunners();
        gsapLib.set(
          [
            secondSlot,
            thirdSlot,
            winnerSlot,
            winnerCard,
            winnerBase,
            winnerMedal,
            winnerGlow,
            spotlight,
            backdrop,
            sideSlots,
          ].filter(Boolean),
          { clearProps: "transform,opacity,filter" },
        );
      },
    });

    state.finalRevealTimeline
      .to(
        tweenTarget(thirdSlot),
        {
          y: 0,
          opacity: 1,
          duration: 0.92,
          ease: "expo.out",
        },
        0.18,
      )
      .to(
        tweenTarget(secondSlot),
        {
          y: 0,
          opacity: 1,
          duration: 0.92,
          ease: "expo.out",
        },
        1.42,
      )
      .to(
        tweenTarget(winnerSlot),
        {
          y: 0,
          opacity: 1,
          duration: 1.02,
          ease: "expo.out",
        },
        2.72,
      )
      .to(tweenTarget(backdrop), { opacity: 0.32, duration: 0.52 }, 2.9)
      .to(
        tweenTarget(spotlight),
        { scale: 1.18, opacity: 0.38, duration: 1.22, ease: "power2.out" },
        2.92,
      )
      .to(
        tweenTarget(sideSlots),
        {
          filter: "blur(1px) brightness(0.84)",
          opacity: 0.75,
          scale: 0.97,
          duration: 0.56,
          ease: "power2.out",
          stagger: 0.03,
        },
        3.02,
      )
      .to(
        tweenTarget(winnerCard),
        {
          y: -14,
          scale: 1.1,
          duration: 1.04,
        },
        3.08,
      )
      .to(
        tweenTarget(winnerBase),
        {
          scaleY: 1.05,
          duration: 1.04,
        },
        3.08,
      )
      .to(
        tweenTarget(winnerMedal),
        {
          y: 0,
          opacity: 1,
          rotate: 0,
          scale: 1,
          duration: 1.12,
          ease: "bounce.out",
        },
        3.2,
      )
      .to(
        tweenTarget(winnerGlow),
        {
          scale: 1,
          opacity: 0.56,
          duration: 1,
          ease: "power2.out",
        },
        3.18,
      )
      .to(
        tweenTarget(winnerGlow),
        {
          scale: 1.12,
          opacity: 0.22,
          duration: 0.62,
          repeat: 1,
          yoyo: true,
          ease: "sine.inOut",
        },
        3.98,
      )
      .to(
        tweenTarget(sideSlots),
        {
          filter: "blur(0px) brightness(1)",
          opacity: 1,
          scale: 1,
          duration: 0.52,
          ease: "power2.out",
          stagger: 0.03,
        },
        4.12,
      )
      .to(
        tweenTarget(spotlight),
        {
          scale: 1.12,
          opacity: 0,
          duration: 0.42,
          ease: "power2.inOut",
        },
        4.18,
      )
      .to(
        tweenTarget(backdrop),
        {
          opacity: 0.08,
          duration: 0.36,
          ease: "power2.inOut",
        },
        4.2,
      )
      .call(revealPodiumRunners, null, 4.12)
      .call(
        function () {
          launchConfetti();
        },
        null,
        4.18,
      );
  }

  function launchConfetti() {
    var canvas = el.confettiCanvas;
    if (!canvas) return;
    canvas.style.display = "block";
    canvas.width = window.innerWidth;
    canvas.height = window.innerHeight;
    var ctx = canvas.getContext("2d");
    var colors = [
      "#e21b3c",
      "#1368ce",
      "#ffa602",
      "#26890c",
      "#ffd700",
      "#a855f7",
      "#fff",
    ];
    var pieces = [];
    for (var i = 0; i < 140; i++) {
      pieces.push({
        x: Math.random() * canvas.width,
        y: Math.random() * canvas.height - canvas.height,
        w: Math.random() * 12 + 6,
        h: Math.random() * 7 + 4,
        color: colors[Math.floor(Math.random() * colors.length)],
        speed: Math.random() * 3.5 + 1.5,
        angle: Math.random() * Math.PI * 2,
        spin: (Math.random() - 0.5) * 0.22,
        drift: (Math.random() - 0.5) * 2.2,
      });
    }
    var frameId = 0;
    var settledAt = 0;

    function finish() {
      if (frameId) cancelAnimationFrame(frameId);
      frameId = 0;
      ctx.clearRect(0, 0, canvas.width, canvas.height);
      canvas.style.display = "none";
    }

    function draw() {
      ctx.clearRect(0, 0, canvas.width, canvas.height);
      var visibleCount = 0;
      pieces.forEach(function (p) {
        ctx.save();
        ctx.translate(p.x, p.y);
        ctx.rotate(p.angle);
        ctx.fillStyle = p.color;
        ctx.globalAlpha = 0.88;
        ctx.fillRect(-p.w / 2, -p.h / 2, p.w, p.h);
        ctx.restore();
        p.y += p.speed;
        p.x += p.drift;
        p.angle += p.spin;
        p.speed += 0.04;
        if (p.y <= canvas.height + p.h * 2) {
          visibleCount += 1;
        }
      });
      if (visibleCount > 0) {
        settledAt = 0;
        frameId = requestAnimationFrame(draw);
        return;
      }
      if (!settledAt) settledAt = Date.now();
      if (Date.now() - settledAt < 220) {
        frameId = requestAnimationFrame(draw);
        return;
      }
      finish();
    }
    draw();
  }

  function playerDomKey(player, idx) {
    var participantId = String(player && player.participantId ? player.participantId : "").trim();
    if (participantId) return participantId;
    return "player-" + String(idx);
  }

  function buildPlayerMarkup(player, idx, isWaiting) {
    var rank = Number(player.rank || idx + 1);
    var score = Number(player.score || 0);
    var correct = Number(player.correctCount || 0);
    var avg = Number(player.avgResponseMs || 0);
    var avgSeconds = (Math.max(0, avg) / 1000).toFixed(1);
    var avatarMarkup = getAvatarMarkup(String(player.avatar || ""), "player");
    var nickname = String(player.nickname || tr("player_default_name"));
    var you = player.isMe ? tr("player_you_suffix") : "";
    var isConnected = !!player.connected;
    var canKick =
      state.role === "host" &&
      state.currentStatus === "waiting" &&
      !player.isMe &&
      String(player.participantId || "").trim() !== "";
    var participantId = String(player.participantId || "").trim();
    var subLine = isWaiting
      ? ""
      : '<span class="oq-player-presence' +
        (isConnected ? " is-online" : " is-offline") +
        '">' +
        presenceStateLabel(isConnected) +
        "</span>" +
        tr("player_correct_seconds", {
          count: correct,
          seconds: avgSeconds,
        });
    var scoreHtml = isWaiting
      ? ""
      : '<span class="oq-player-score">' + formatBall(score) + "</span>";
    return {
      key: playerDomKey(player, idx),
      canKick: canKick,
      participantId: participantId,
      className:
        "oq-player-item" +
        (isWaiting ? " is-waiting" : "") +
        (isConnected ? "" : " is-offline") +
        (canKick ? " is-kickable" : ""),
      html:
        '<span class="oq-player-rank">' +
        rank +
        "</span>" +
        '<div class="oq-player-main">' +
        '<div class="oq-player-name"><span class="oq-player-avatar">' +
        avatarMarkup +
        '</span><span class="oq-player-name-text">' +
        escapeHtml(nickname) +
        you +
        "</span></div>" +
        (subLine
          ? '<div class="oq-player-sub">' + subLine + "</div>"
          : "") +
        "</div>" +
        scoreHtml +
        (canKick
          ? '<button type="button" class="oq-player-kick" data-kick-id="' +
            escapeHtml(participantId) +
            '" data-kick-name="' +
            escapeHtml(nickname) +
            '" title="' +
            escapeHtml(tr("kick_participant")) +
            '">' +
            icon("kick") +
            "</button>"
          : ""),
    };
  }

  function patchPlayerNode(node, player, idx, isWaiting, prevSnapshot) {
    if (!node) return;
    var markup = buildPlayerMarkup(player, idx, isWaiting);
    node.className = markup.className;
    node.setAttribute("data-player-id", markup.key);
    if (markup.canKick) {
      node.setAttribute("data-kick-id", markup.participantId);
      node.setAttribute(
        "data-kick-name",
        String(player && player.nickname ? player.nickname : tr("player_default_name")),
      );
    } else {
      node.removeAttribute("data-kick-id");
      node.removeAttribute("data-kick-name");
    }
    node.innerHTML = markup.html;
    node.classList.remove("is-rank-up", "is-score-up");
    if (
      prevSnapshot &&
      Number(prevSnapshot.rank || idx + 1) > Number(player.rank || idx + 1)
    ) {
      node.classList.add("is-rank-up");
    }
    if (
      prevSnapshot &&
      Number(player.score || 0) > Number(prevSnapshot.score || 0)
    ) {
      node.classList.add("is-score-up");
    }
  }

  function animatePlayerList(reusedNodes, firstRects, enteringNodes) {
    reusedNodes.forEach(function (node) {
      var key = String(node.getAttribute("data-player-id") || "");
      var first = firstRects[key];
      if (!first) return;
      var last = node.getBoundingClientRect();
      var dx = first.left - last.left;
      var dy = first.top - last.top;
      if (Math.abs(dx) < 1 && Math.abs(dy) < 1) return;
      if (typeof node.animate === "function") {
        node.animate(
          [
            { transform: "translate(" + dx + "px," + dy + "px)" },
            { transform: "translate(0,0)" },
          ],
          {
            duration: 420,
            easing: "cubic-bezier(0.22, 1, 0.36, 1)",
          },
        );
      }
    });
    enteringNodes.forEach(function (node) {
      if (typeof node.animate !== "function") return;
      node.animate(
        [
          { opacity: 0, transform: "translateY(12px) scale(0.98)" },
          { opacity: 1, transform: "translateY(0) scale(1)" },
        ],
        {
          duration: 260,
          easing: "cubic-bezier(0.22, 1, 0.36, 1)",
        },
      );
    });
  }

  function clonePlayersList(players) {
    return Array.isArray(players)
      ? players.map(function (player) {
          return player && typeof player === "object"
            ? Object.assign({}, player)
            : player;
        })
      : [];
  }

  function mergeFrozenPlayersView(frozenPlayers, livePlayers) {
    var frozenList = Array.isArray(frozenPlayers) ? frozenPlayers : [];
    var liveList = Array.isArray(livePlayers) ? livePlayers : [];
    if (!frozenList.length) return clonePlayersList(liveList);

    var liveByKey = {};
    liveList.forEach(function (player, idx) {
      if (!player || typeof player !== "object") return;
      liveByKey[playerDomKey(player, idx)] = player;
    });

    return frozenList.map(function (player, idx) {
      var base = player && typeof player === "object" ? player : {};
      var live = liveByKey[playerDomKey(base, idx)] || {};
      return Object.assign({}, live, base, {
        connected:
          typeof live.connected === "boolean"
            ? live.connected
            : !!base.connected,
        isMe: typeof live.isMe === "boolean" ? live.isMe : !!base.isMe,
        avatar: String(live.avatar || base.avatar || ""),
        nickname: String(
          live.nickname || base.nickname || tr("player_default_name"),
        ),
      });
    });
  }

  function renderPlayers(players) {
    var list = Array.isArray(players) ? players : [];
    var onlineCount = list.filter(function (player) {
      return !!(player && player.connected);
    }).length;
    var offlineCount = Math.max(0, list.length - onlineCount);
    var isWaiting = String(state.currentStatus || "") === "waiting";
    if (el.board) {
      el.board.classList.toggle("is-waiting", isWaiting);
    }
    if (el.boardTitle) {
      el.boardTitle.innerHTML = isWaiting
        ? icon("board-participants") + escapeHtml(tr("board_participants"))
        : icon("board-leaderboard") + escapeHtml(tr("board_leaderboard"));
    }
    if (el.playersCount) {
      el.playersCount.textContent = formatPlayersCount(
        list.length,
        onlineCount,
        offlineCount,
        isWaiting,
      );
    }
    if (!el.players) return;
    state.lastRenderedPlayers = clonePlayersList(list);
    renderWaitingParticipants(list, isWaiting);

    if (!list.length) {
      el.players.innerHTML =
        '<div class="oq-players-empty"><span class="oq-empty-icon">' +
        icon("empty-participants") +
        '</span><span class="oq-empty-text">' +
        escapeHtml(tr("participants_none")) +
        "</span></div>";
      state.playerSnapshotById = {};
      state.lastRenderedPlayers = [];
      return;
    }

    var prevSnapshot = state.playerSnapshotById || {};
    var existingNodes = {};
    var firstRects = {};
    Array.prototype.forEach.call(
      el.players.querySelectorAll(".oq-player-item[data-player-id]"),
      function (node) {
        var key = String(node.getAttribute("data-player-id") || "");
        if (!key) return;
        existingNodes[key] = node;
        firstRects[key] = node.getBoundingClientRect();
      },
    );

    var fragment = document.createDocumentFragment();
    var nextSnapshot = {};
    var reusedNodes = [];
    var enteringNodes = [];

    list.forEach(function (player, idx) {
      var key = playerDomKey(player, idx);
      var node = existingNodes[key] || document.createElement("div");
      patchPlayerNode(node, player, idx, isWaiting, prevSnapshot[key]);
      fragment.appendChild(node);
      nextSnapshot[key] = {
        rank: Number(player.rank || idx + 1),
        score: Number(player.score || 0),
      };
      if (existingNodes[key]) reusedNodes.push(node);
      else enteringNodes.push(node);
    });

    el.players.innerHTML = "";
    el.players.appendChild(fragment);
    animatePlayerList(reusedNodes, firstRects, enteringNodes);
    state.playerSnapshotById = nextSnapshot;
    state.lastRenderedPlayers = clonePlayersList(list);
    scheduleResponsiveStageLayout();
  }

  function renderWaitingParticipants(players, shouldShow) {
    if (!el.waitingParticipants) return;
    var visible = !!shouldShow;
    var list = Array.isArray(players) ? players : [];
    var safeRole = String(state.role || "");
    var isWaitingStatus = String(state.currentStatus || "") === "waiting";
    var hostWaiting =
      visible &&
      isWaitingStatus &&
      safeRole === "host";
    var playerWaiting =
      visible &&
      isWaitingStatus &&
      safeRole === "player";
    visible = hostWaiting || playerWaiting;
    el.waitingParticipants.classList.toggle("hidden", !visible);
    if (!visible) {
      el.waitingParticipants.innerHTML = "";
      return;
    }

    if (hostWaiting && !list.length) {
      el.waitingParticipants.innerHTML =
        '<div class="oq-waiting-empty"><span class="oq-empty-icon">' +
        icon("empty-waiting") +
        '</span><span class="oq-empty-text">' +
        escapeHtml(tr("waiting_for_participants")) +
        "</span></div>";
      scheduleWaitingLobbyLayout();
      return;
    }

    if (hostWaiting) {
      el.waitingParticipants.innerHTML = list
        .map(function (player, idx) {
          var nickname = String(
            player && player.nickname ? player.nickname : tr("player_default_name"),
          );
          var wrappedName = wrappedDisplayName(nickname);
          var connected = !!(player && player.connected);
          var participantId = String(
            player && player.participantId ? player.participantId : "",
          ).trim();
          var nameUnits = waitingNameWidthUnits(nickname, 6, 24);
          var canKick =
            !player.isMe &&
            !!participantId;
          var tagName = canKick ? "button" : "div";
          var attrs =
            ' class="oq-waiting-player' +
            (connected ? "" : " is-offline") +
            (canKick ? " is-kickable" : "") +
            '" data-player-id="' +
            escapeHtml(playerDomKey(player, idx)) +
            '" data-player-lobby-card style="--oq-name-ch:' +
            String(nameUnits) +
            '"' +
            (canKick
              ? ' data-kick-id="' +
                escapeHtml(participantId) +
                '" data-kick-name="' +
                escapeHtml(nickname) +
                '" title="' +
                escapeHtml(tr("kick_participant")) +
                '"'
              : "") +
            (tagName === "button" ? ' type="button"' : "");
          return (
            "<" +
            tagName +
            attrs +
            ">" +
            '<span class="oq-waiting-player-avatar">' +
            getAvatarMarkup(String(player && player.avatar ? player.avatar : ""), "waiting") +
            "</span>" +
            '<span class="oq-waiting-player-name" title="' +
            escapeHtml(nickname) +
            '">' +
            wrappedName.markup +
            "</span>" +
            "</" +
            tagName +
            ">"
          );
        })
        .join("");
      scheduleWaitingLobbyLayout();
      return;
    }

    var selfPlayer = findSelfPlayer(list) || {};
    var selfName = String(
      selfPlayer.nickname || (el.playerName ? el.playerName.value : "") || tr("player_default_name"),
    );
    var selfAvatar = String(selfPlayer.avatar || state.selectedAvatar || "rocket");
    var wrappedSelfName = wrappedDisplayName(selfName);
    var selfNameUnits = waitingNameWidthUnits(selfName, 6, 24);
    el.waitingParticipants.innerHTML =
      '<div class="oq-waiting-self-panel">' +
      '<div class="oq-waiting-self-card" style="--oq-name-ch:' +
      String(selfNameUnits) +
      '">' +
      '<span class="oq-waiting-self-avatar">' +
      getAvatarMarkup(selfAvatar, "waiting") +
      "</span>" +
      '<span class="oq-waiting-self-name" title="' +
      escapeHtml(selfName) +
      '">' +
      wrappedSelfName.markup +
      "</span>" +
      '<button type="button" class="oq-waiting-avatar-pen" data-open-avatar-edit aria-expanded="' +
      (state.waitingAvatarPickerOpen ? "true" : "false") +
      '" aria-label="' +
      escapeHtml(tr("waiting_avatar_action")) +
      '" title="' +
      escapeHtml(tr("waiting_avatar_action")) +
      '">' +
      icon("avatar-edit") +
      "</button>" +
      "</div>";
    scheduleWaitingLobbyLayout();
  }

  function questionSizeClass(text) {
    var value = String(text || "");
    var len = value.length;
    if (len > 320) return "oq-q-xlong";
    if (len > 180) return "oq-q-long";
    if (len > 90) return "oq-q-medium";
    return "oq-q-short";
  }

  function applyQuestionTypography(text) {
    if (!el.questionText) return;
    el.questionText.classList.remove(
      "oq-q-short",
      "oq-q-medium",
      "oq-q-long",
      "oq-q-xlong",
    );
    el.questionText.classList.add(questionSizeClass(text));
  }

  function syncQuestionMedia(question, shouldHide) {
    if (el.questionMediaUnavailable) {
      el.questionMediaUnavailable.classList.toggle(
        "hidden",
        Boolean(shouldHide) ||
          !(question && typeof question === "object" && question.imageUnavailable),
      );
    }

    if (!el.questionMediaWrap || !el.questionMedia) return;

    var imageUrl =
      question && typeof question === "object"
        ? String(question.imageUrl || "")
        : "";
    var isPlayerQuestionView =
      String(state.role || "") === "player" &&
      String(state.currentStatus || "") === "question";
    var mediaVisible =
      !question || typeof question !== "object"
        ? false
        : isPlayerQuestionView
          ? true
          : question.mediaVisible !== false;
    var hidden = shouldHide || !imageUrl || !mediaVisible;
    var mediaAlt = String(
      question && typeof question === "object"
        ? question.text || tr("question_label")
        : tr("question_label"),
    );

    if (imageUrl) {
      el.questionMediaWrap.setAttribute("data-media-src", imageUrl);
      el.questionMediaWrap.setAttribute("data-media-alt", mediaAlt);
    } else {
      el.questionMediaWrap.removeAttribute("data-media-src");
      el.questionMediaWrap.removeAttribute("data-media-alt");
    }

    el.questionMediaWrap.classList.toggle("hidden", hidden);
    if (hidden) {
      closeMediaModal();
      el.questionMediaWrap.removeAttribute("role");
      el.questionMediaWrap.removeAttribute("tabindex");
      el.questionMediaWrap.removeAttribute("title");
      el.questionMediaWrap.removeAttribute("aria-haspopup");
      el.questionMedia.removeAttribute("src");
      el.questionMedia.setAttribute("alt", "");
      return;
    }

    el.questionMediaWrap.setAttribute("role", "button");
    el.questionMediaWrap.setAttribute("tabindex", "0");
    el.questionMediaWrap.setAttribute("title", tr("media_show"));
    el.questionMediaWrap.setAttribute("aria-haspopup", "dialog");
    el.questionMedia.src = imageUrl;
    el.questionMedia.alt = mediaAlt;
  }

  function openQuestionMediaModal() {
    if (!el.mediaModal || !el.mediaImage || !el.questionMedia) return;
    var src = String(
      el.questionMedia.getAttribute("src") ||
        (el.questionMediaWrap
          ? el.questionMediaWrap.getAttribute("data-media-src") || ""
          : ""),
    ).trim();
    if (!src) return;
    el.mediaImage.src = src;
    el.mediaImage.alt = String(
      el.questionMedia.getAttribute("alt") ||
        (el.questionMediaWrap
          ? el.questionMediaWrap.getAttribute("data-media-alt") || ""
          : ""),
    );
    openModal(el.mediaModal, {
      focusSelector: "#oqMediaModal .oq-modal-head button[data-close-media]",
    });
  }

  function closeMediaModal() {
    closeModal(el.mediaModal);
    if (el.mediaImage) {
      el.mediaImage.removeAttribute("src");
      el.mediaImage.setAttribute("alt", "");
    }
  }

  function clearTop5Countdown() {
    if (state.top5ReorderId) {
      clearTimeout(state.top5ReorderId);
      state.top5ReorderId = 0;
    }
    if (state.top5BoardRevealId) {
      clearTimeout(state.top5BoardRevealId);
      state.top5BoardRevealId = 0;
    }
    if (state.top5CountdownId) {
      clearInterval(state.top5CountdownId);
      state.top5CountdownId = 0;
    }
    state.top5EndsAt = 0;
    state.top5CountdownKey = "";
    state.top5CountdownDurationMs = 0;
  }

  function top5SnapshotFromPlayers(players) {
    var snapshot = {};
    var list = Array.isArray(players) ? players.slice(0, 5) : [];
    list.forEach(function (player, idx) {
      snapshot[playerDomKey(player, idx)] = {
        rank: idx + 1,
        score: Number(player.score || 0),
      };
    });
    return snapshot;
  }

  function primeTop5AnimationBaseline(players) {
    if (!el.top5List) return;
    var list = Array.isArray(players) ? players.slice(0, 5) : [];
    var meta = top5ViewMeta(list);
    if (!list.length) return;
    el.top5List.innerHTML = list
      .map(function (player, idx) {
        return (
          '<div class="oq-top5-item' +
          (idx === 0 ? " is-lead" : "") +
          '" data-top5-id="' +
          escapeHtml(playerDomKey(player, idx)) +
          '">' +
          buildTop5ItemMarkup(player, idx, meta) +
          "</div>"
        );
      })
      .join("");
    state.top5SnapshotById = top5SnapshotFromPlayers(list);
  }

  function syncTop5CountdownUi() {
    var durationMs = Math.max(0, Number(state.top5CountdownDurationMs || 0));
    var remainingMs = Math.max(0, Number(state.top5EndsAt || 0) - currentServerNow());
    var pct = durationMs > 0 ? (remainingMs / durationMs) * 100 : 0;
    if (el.top5Ring) {
      el.top5Ring.style.setProperty(
        "--oq-ring-pct",
        String(Math.max(0, Math.min(100, pct))) + "%",
      );
    }
    if (el.top5RingText) {
      el.top5RingText.textContent = String(Math.max(0, Math.ceil(remainingMs / 1000)));
    }
    if (el.top5Meta && remainingMs <= 0) {
      el.top5Meta.textContent =
        state.role === "host"
          ? nextActionLabel(state.hostNextAction)
          : tr("top5_wait_host");
    }
    if (el.top5Progress) {
      el.top5Progress.style.transition = "none";
      el.top5Progress.style.width =
        String(Math.max(0, Math.min(100, pct))) + "%";
    }
  }

  function startTop5Countdown(top5Key, durationMs) {
    if (!top5Key) return;
    if (state.top5CountdownId) {
      clearInterval(state.top5CountdownId);
      state.top5CountdownId = 0;
    }
    state.top5CountdownKey = top5Key;
    state.top5CountdownDurationMs = Math.max(1000, Number(durationMs || 0));
    state.top5EndsAt = currentServerNow() + state.top5CountdownDurationMs;
    syncTop5CountdownUi();
    state.top5CountdownId = setInterval(function () {
      if (state.top5CountdownKey !== top5Key) {
        clearTop5Countdown();
        return;
      }
      syncTop5CountdownUi();
      if (currentServerNow() >= state.top5EndsAt) {
        if (state.top5CountdownId) {
          clearInterval(state.top5CountdownId);
          state.top5CountdownId = 0;
        }
        syncTop5CountdownUi();
      }
    }, 120);
  }

  function hideTop5Modal() {
    closeModal(el.top5Modal, { restoreFocus: false });
    if (el.top5Wrap) el.top5Wrap.classList.add("hidden");
  }

  function resetTop5Ui() {
    clearTop5Countdown();
    state.top5BoardRevealKey = "";
    state.top5ShownKey = "";
    state.top5SnapshotById = {};
    hideTop5Modal();
    if (el.top5List) el.top5List.innerHTML = "";
    syncTop5NextAction(null);
    if (el.top5Ring) {
      el.top5Ring.style.setProperty("--oq-ring-pct", "100%");
    }
    if (el.top5RingText) {
      el.top5RingText.textContent = "0";
    }
    if (el.top5Progress) {
      el.top5Progress.style.transition = "none";
      el.top5Progress.style.width = "0%";
    }
  }

  function canRevealResultUi(packet) {
    return (
      String((packet && packet.status) || state.currentStatus || "") ===
        "question_result" &&
      !!(packet && packet.leaderboardVisible)
    );
  }

  function resultPhaseKey(packet) {
    if (!packet || typeof packet !== "object") return "";
    var idx = Number(packet.question && packet.question.index) || 0;
    var pin = String(packet.pin || state.pin || "");
    var phase = packet.leaderboardVisible ? "leaderboard" : "answers";
    if (!pin || !idx) return "";
    return pin + ":" + String(idx) + ":" + phase;
  }

  function canShowNextAction(packet) {
    return (
      String(packet && packet.role ? packet.role : state.role || "") ===
        "host" &&
      !!(packet && packet.hostCanNext)
    );
  }

  function getSelfPlayer(packet) {
    var players = Array.isArray(packet && packet.players) ? packet.players : [];
    for (var i = 0; i < players.length; i += 1) {
      var player = players[i];
      if (player && player.isMe) return player;
    }
    return null;
  }

  function sortPlayersByScore(players) {
    return (Array.isArray(players) ? players.slice() : []).sort(function (a, b) {
      var aScore = Number(a && a.score ? a.score : 0);
      var bScore = Number(b && b.score ? b.score : 0);
      if (bScore !== aScore) return bScore - aScore;
      var aCorrect = Number(a && a.correctCount ? a.correctCount : 0);
      var bCorrect = Number(b && b.correctCount ? b.correctCount : 0);
      if (bCorrect !== aCorrect) return bCorrect - aCorrect;
      var aAvg = Number(a && a.avgResponseMs ? a.avgResponseMs : 0);
      var bAvg = Number(b && b.avgResponseMs ? b.avgResponseMs : 0);
      if (aAvg !== bAvg) return aAvg - bAvg;
      return String((a && a.nickname) || "").localeCompare(
        String((b && b.nickname) || ""),
      );
    });
  }

  function top5ViewMeta(players) {
    var list = Array.isArray(players) ? players : [];
    var topCorrectCount = list.reduce(function (maxCorrect, player) {
      return Math.max(
        maxCorrect,
        Math.max(0, Number(player && player.correctCount ? player.correctCount : 0)),
      );
    }, 0);
    return {
      topCorrectCount: topCorrectCount > 0 ? topCorrectCount : 0,
    };
  }

  function top5RankMarkup(rank) {
    if (rank === 1) {
      return icon("rank-1");
    }
    if (rank === 2) {
      return icon("rank-2");
    }
    if (rank === 3) {
      return icon("rank-3");
    }
    return String(rank);
  }

  function getSelfRankNote(packet) {
    var me = getSelfPlayer(packet);
    if (!me) return "";
    var rank = Number(me.rank || 0);
    if (!Number.isFinite(rank) || rank <= 0) return "";
    if (rank === 1) return tr("self_rank_first");
    if (rank <= 3) return tr("self_rank_podium");
    return tr("self_rank_other", { rank: Math.round(rank) });
  }

  function getLiveRankNote(rank) {
    var safeRank = Math.max(0, Math.round(Number(rank || 0)));
    if (!safeRank) return "";
    if (safeRank <= 5) return tr("self_rank_podium");
    return tr("self_rank_other", { rank: safeRank });
  }

  function buildPlayerAnswerFeedback(packet) {
    var status = String((packet && packet.status) || state.currentStatus || "");
    if (status !== "question_result") return null;

    var answerResult =
      packet && packet.answerResult && typeof packet.answerResult === "object"
        ? packet.answerResult
        : null;
    if (!answerResult) {
      var selectedFallback = Number(packet && packet.myAnswerIndex);
      if (!Number.isFinite(selectedFallback)) selectedFallback = -1;
      var correctFallback = Number(
        packet && packet.question && packet.question.correctOption,
      );
      if (!Number.isFinite(correctFallback)) correctFallback = -1;
      answerResult = {
        selectedOption: selectedFallback,
        isCorrect:
          selectedFallback >= 0 &&
          correctFallback >= 0 &&
          selectedFallback === correctFallback,
        scoreAwarded: 0,
        correctOption: correctFallback,
      };
    }

    var tone = "is-timeout";
    var title = tr("answer_not_received");
    var iconName = "answer-timeout";
    var selectedOption = Number(answerResult.selectedOption);
    var isCorrect = !!answerResult.isCorrect;
    var score = Math.max(0, Math.round(Number(answerResult.scoreAwarded || 0)));
    var detailText = "";
    var scoreText = score > 0 ? "+" + String(score) : "";

    if (isCorrect) {
      tone = "is-correct";
      title = tr("answer_correct");
      iconName = "answer-correct";
    } else if (Number.isFinite(selectedOption) && selectedOption >= 0) {
      tone = "is-wrong";
      title = tr("answer_wrong");
      iconName = "answer-wrong";
      if (Number(state.selfPreviousStreak || 0) > 0) {
        detailText = tr("answer_streak_lost");
      }
    } else {
      detailText = tr("answer_timeout_detail");
    }

    var streak = Math.max(0, Number(state.selfStreak || 0));
    var previousStreak = Math.max(0, Number(state.selfPreviousStreak || 0));
    var me = getSelfPlayer(packet);
    var rank = me ? Math.max(0, Number(me.rank || 0)) : 0;

    return {
      isCorrect: isCorrect,
      tone: tone,
      title: title,
      iconName: iconName,
      scoreText: scoreText,
      detailText: detailText,
      streak: streak,
      previousStreak: previousStreak,
      rank: rank,
      inTop5: rank > 0 && rank <= 5,
    };
  }

  function buildPlayerQuestionResult(packet) {
    var feedback = buildPlayerAnswerFeedback(packet);
    if (!feedback) return null;

    var streakHtml = "";
    if (feedback.isCorrect && feedback.streak >= 1) {
      streakHtml =
        '<div class="oq-result-streak-badge">' +
        '<span class="oq-result-streak-label">' +
        escapeHtml(tr("answer_streak") || "Answer Streak") +
        "</span>" +
        '<span class="oq-result-streak-count">' +
        String(feedback.streak) +
        "</span>" +
        "</div>";
    }

    var rankHtml = "";
    if (Number.isFinite(feedback.rank) && feedback.rank > 0) {
      rankHtml =
        '<p class="oq-result-rank-note' +
        (feedback.inTop5 ? "" : " oq-result-rank-note--plain") +
        '">' +
        escapeHtml(getLiveRankNote(feedback.rank)) +
        "</p>";
    }

    return {
      html:
        '<div class="oq-result-screen">' +
        '<div class="oq-result-screen__icon">' +
        icon(feedback.iconName) +
        "</div>" +
        '<div class="oq-result-screen__body">' +
        '<strong class="oq-result-screen__title">' +
        escapeHtml(feedback.title) +
        "</strong>" +
        streakHtml +
        (feedback.scoreText
          ? '<span class="oq-result-screen__score">' +
            escapeHtml(feedback.scoreText) +
            "</span>"
          : "") +
        (feedback.detailText
          ? '<p class="oq-result-screen__detail">' +
            escapeHtml(feedback.detailText) +
            "</p>"
          : "") +
        rankHtml +
        "</div>" +
        "</div>",
      tone: feedback.tone,
    };
  }

  function limitHours(limitMinutes) {
    var minutes = Number(limitMinutes);
    return Number.isFinite(minutes) && minutes > 0 ? Math.max(1, Math.round(minutes / 60)) : 0;
  }

  function finalReasonKey(packet) {
    var reason = String((packet && packet.statusReason) || "");
    var isHost = String(state.role || "") === "host";
    if (reason === "lobby_ttl") return "room_end_reason_lobby_ttl";
    if (reason === "idle_timeout") return "room_end_reason_idle_timeout";
    if (reason === "hard_cap") {
      return limitHours(packet.statusLimitMinutes) ? "room_end_reason_hard_cap" : "room_end_reason_hard_cap_unknown";
    }
    if (reason === "superseded" || reason === "host_switched_room") {
      return isHost ? "room_end_reason_new_room_host" : "room_closed";
    }
    if (reason === "host_disconnect_timeout" || reason === "host_left") {
      return isHost ? "" : "room_end_reason_host_gone";
    }
    if (reason === "all_players_left") return isHost ? "room_end_reason_all_players_left" : "";
    return "";
  }

  function renderFinalReason(packet) {
    if (!el.finalReason) return;
    var key = finalReasonKey(packet);
    el.finalReason.classList.toggle("hidden", !key);
    el.finalReason.innerHTML = key
      ? icon("toast-info") +
        "<span>" +
        escapeHtml(tr(key, { hours: limitHours(packet.statusLimitMinutes) })) +
        "</span>"
      : "";
  }

  function hideFinalFeedback() {
    if (!el.finalFeedback) return;
    el.finalFeedback.className = "oq-final-feedback hidden";
    el.finalFeedback.innerHTML = "";
  }

  function renderFinalFeedback(packet) {
    hideFinalFeedback();
    if (!packet || typeof packet !== "object" || !el.finalFeedback) return;
    if (String(state.role || "") !== "player") return;
    if (!hasCompetitiveWinner(packet)) return;

    var me = getSelfPlayer(packet);
    if (!me) return;

    var summary = tr("player_correct_seconds", {
      count: Math.max(0, Number(me.correctCount || 0)),
      seconds: formatResponseSeconds(me.avgResponseMs || 0),
    });

    el.finalFeedback.className = "oq-final-feedback";
    el.finalFeedback.innerHTML =
      '<div class="oq-final-feedback-card">' +
      '<span class="oq-final-feedback-label">' +
      escapeHtml(tr("final_your_result")) +
      "</span>" +
      '<div class="oq-final-feedback-row">' +
      "<strong>" +
      escapeHtml(getSelfRankNote(packet) || tr("final_result")) +
      "</strong>" +
      '<span class="oq-final-feedback-score">' +
      escapeHtml(formatBall(me.score)) +
      "</span>" +
      "</div>" +
      '<p class="oq-final-feedback-text">' +
      escapeHtml(summary) +
      "</p>" +
      "</div>";
  }

  function resolveBoardPlayers(livePlayers, packet, prevStatus) {
    var status = String((packet && packet.status) || "");
    var list = Array.isArray(livePlayers) ? livePlayers : [];

    if (status === "waiting") {
      state.top5BoardRevealKey = "";
      state.leaderboardFrozenPlayers = clonePlayersList(list);
      return list;
    }

    if (status === "question") {
      if (String(prevStatus || "") !== "question") {
        state.leaderboardFrozenPlayers = clonePlayersList(
          state.lastRenderedPlayers.length ? state.lastRenderedPlayers : list,
        );
        state.top5BoardRevealKey = "";
      }
      return mergeFrozenPlayersView(state.leaderboardFrozenPlayers, list);
    }

    if (status === "question_result" && !packet.leaderboardVisible) {
      return mergeFrozenPlayersView(
        state.leaderboardFrozenPlayers.length
          ? state.leaderboardFrozenPlayers
          : state.lastRenderedPlayers,
        list,
      );
    }

    state.leaderboardFrozenPlayers = clonePlayersList(list);
    return list;
  }

  function revealBoardResults(players, packet) {
    var list = Array.isArray(players) ? players : [];
    state.top5BoardRevealKey = resultPhaseKey(packet);
    renderPlayers(list);
    state.leaderboardFrozenPlayers = clonePlayersList(list);
    syncHeaderNextActions(
      canShowNextAction(packet),
      packet && packet.hostNextAction,
    );
    setNextButtonsBusy(state.nextSubmitting);
  }

  function scheduleBoardReveal(players, packet) {
    if (state.top5BoardRevealId) {
      clearTimeout(state.top5BoardRevealId);
      state.top5BoardRevealId = 0;
    }
    var livePlayers = Array.isArray(players) ? clonePlayersList(players) : [];
    var delayMs = Math.max(0, state.top5EndsAt - currentServerNow());
    state.top5BoardRevealId = setTimeout(function () {
      state.top5BoardRevealId = 0;
      if (String(state.currentStatus || "") !== "question_result") return;
      revealBoardResults(livePlayers, packet);
      renderTop5(livePlayers, packet);
    }, delayMs);
  }

  function buildTop5ItemMarkup(player, idx, meta) {
    var rank = idx + 1;
    var hasTopCorrect =
      !!meta &&
      Number(meta.topCorrectCount || 0) > 0 &&
      Number(player && player.correctCount ? player.correctCount : 0) ===
        Number(meta.topCorrectCount || 0);
    return (
      '<span class="oq-top5-rank' +
      (rank <= 3 ? " is-top-" + String(rank) : "") +
      '">' +
      top5RankMarkup(rank) +
      "</span>" +
      '<span class="oq-top5-name" title="' +
      escapeHtml(String((player && player.nickname) || tr("player_default_name"))) +
      '">' +
      '<span class="oq-top5-name-text">' +
      escapeHtml(
        String((player && player.nickname) || tr("player_default_name")),
      ) +
      "</span>" +
      (hasTopCorrect
        ? icon("top5-star")
        : "") +
      "</span>" +
      '<span class="oq-top5-score">' +
      formatBall(player && player.score) +
      "</span>"
    );
  }

  function patchTop5Node(node, player, idx, prevSnapshot, meta) {
    if (!node) return;
    var key = playerDomKey(player, idx);
    node.className = "oq-top5-item" + (idx === 0 ? " is-lead" : "");
    node.setAttribute("data-top5-id", key);
    node.innerHTML = buildTop5ItemMarkup(player, idx, meta);
    node.classList.remove("is-rank-up", "is-score-up");
    if (
      prevSnapshot &&
      Number(prevSnapshot.rank || idx + 1) > Number(idx + 1)
    ) {
      node.classList.add("is-rank-up");
    }
    if (
      prevSnapshot &&
      Number(player.score || 0) > Number(prevSnapshot.score || 0)
    ) {
      node.classList.add("is-score-up");
    }
  }

  function renderTop5List(players, shouldAnimate) {
    if (!el.top5List) return;
    var list = Array.isArray(players) ? players : [];
    var meta = top5ViewMeta(list);
    if (!list.length) {
      el.top5List.innerHTML = "";
      state.top5SnapshotById = {};
      return;
    }

    if (!shouldAnimate) {
      el.top5List.innerHTML = list
        .map(function (player, idx) {
          return (
            '<div class="oq-top5-item' +
            (idx === 0 ? " is-lead" : "") +
            '" data-top5-id="' +
            escapeHtml(playerDomKey(player, idx)) +
            '">' +
            buildTop5ItemMarkup(player, idx, meta) +
            "</div>"
          );
        })
        .join("");
      state.top5SnapshotById = {};
      list.forEach(function (player, idx) {
      state.top5SnapshotById[playerDomKey(player, idx)] = {
          rank: idx + 1,
          score: Number(player.score || 0),
        };
      });
      return;
    }

    var prevSnapshot = state.top5SnapshotById || {};
    var existingNodes = {};
    var firstRects = {};
    Array.prototype.forEach.call(
      el.top5List.querySelectorAll(".oq-top5-item[data-top5-id]"),
      function (node) {
        var key = String(node.getAttribute("data-top5-id") || "");
        if (!key) return;
        existingNodes[key] = node;
        firstRects[key] = node.getBoundingClientRect();
      },
    );

    var fragment = document.createDocumentFragment();
    var nextSnapshot = {};
    var reusedNodes = [];
    var enteringNodes = [];

    list.forEach(function (player, idx) {
      var key = playerDomKey(player, idx);
      var node = existingNodes[key] || document.createElement("div");
      patchTop5Node(node, player, idx, prevSnapshot[key], meta);
      fragment.appendChild(node);
      nextSnapshot[key] = {
        rank: idx + 1,
        score: Number(player.score || 0),
      };
      if (existingNodes[key]) reusedNodes.push(node);
      else enteringNodes.push(node);
    });

    el.top5List.innerHTML = "";
    el.top5List.appendChild(fragment);

    reusedNodes.forEach(function (node) {
      var key = String(node.getAttribute("data-top5-id") || "");
      var first = firstRects[key];
      if (!first || typeof node.animate !== "function") return;
      var last = node.getBoundingClientRect();
      var dx = first.left - last.left;
      var dy = first.top - last.top;
      if (Math.abs(dx) < 1 && Math.abs(dy) < 1) return;
      node.animate(
        [
          { transform: "translate(" + dx + "px," + dy + "px)" },
          { transform: "translate(0,0)" },
        ],
        {
          duration: 520,
          easing: "cubic-bezier(0.22, 1, 0.36, 1)",
        },
      );
    });

    enteringNodes.forEach(function (node) {
      if (typeof node.animate !== "function") return;
      node.animate(
        [
          { opacity: 0, transform: "translateY(10px) scale(0.98)" },
          { opacity: 1, transform: "translateY(0) scale(1)" },
        ],
        {
          duration: 320,
          easing: "cubic-bezier(0.22, 1, 0.36, 1)",
        },
      );
    });

    state.top5SnapshotById = nextSnapshot;
  }

  function syncTop5NextAction(packet) {
    if (!el.top5NextBtn) return;
    var showNext = canShowNextAction(packet);
    el.top5NextBtn.classList.toggle("hidden", !showNext);
    el.top5NextBtn.disabled = !showNext || !!state.nextSubmitting;
    if (showNext) {
      syncButtonLabel(
        el.top5NextBtn,
        nextActionLabel(packet && packet.hostNextAction),
        "next",
      );
    }
  }

  function syncHeaderNextActions(showNext, action) {
    [el.nextBtn, el.topNextBtn].forEach(function (btn) {
      if (!btn) return;
      btn.classList.toggle("hidden", !showNext);
      btn.disabled = !showNext || !!state.nextSubmitting;
      if (showNext) {
        syncButtonLabel(
          btn,
          nextActionLabel(action),
          "next",
        );
      }
    });
  }

  function setNextButtonsBusy(isBusy) {
    state.nextSubmitting = !!isBusy;
    [el.nextBtn, el.topNextBtn, el.top5NextBtn].forEach(function (btn) {
      if (!btn) return;
      var isVisible = !btn.classList.contains("hidden");
      btn.disabled = !isVisible || !!state.nextSubmitting;
      btn.classList.toggle("is-loading", !!state.nextSubmitting && isVisible);
    });
  }

  function renderTop5(players, packet) {
    if (!el.top5Modal || !el.top5Wrap || !el.top5List || !el.top5Meta) return;
    var isHost =
      String(packet && packet.role ? packet.role : state.role || "") === "host";
    if (!isHost) {
      resetTop5Ui();
      return;
    }
    var status = String((packet && packet.status) || "");
    if (status !== "question_result" || !packet.leaderboardVisible) {
      resetTop5Ui();
      return;
    }

    var list = sortPlayersByScore(Array.isArray(players) ? players : []).slice(0, 5);
    if (!list.length) {
      resetTop5Ui();
      return;
    }

    var idx = Number(packet && packet.question && packet.question.index) || 0;
    var total = Number(packet && packet.totalQuestions) || 0;
    var baseMeta =
      idx > 0 && total > 0
        ? tr("top5_question_meta", { index: idx, total: total })
        : tr("top5_label");
    var top5Key = resultPhaseKey(packet);
    var isFreshReveal = state.top5ShownKey !== top5Key;
    if (isFreshReveal && state.leaderboardFrozenPlayers.length) {
      primeTop5AnimationBaseline(state.leaderboardFrozenPlayers);
    }
    var initialList =
      isFreshReveal && state.leaderboardFrozenPlayers.length
        ? state.leaderboardFrozenPlayers.slice(0, 5)
        : list;
    if (isFreshReveal) {
      renderTop5List(initialList, true);
    } else if (!state.top5ReorderId) {
      renderTop5List(list, true);
    }
    el.top5Meta.textContent = baseMeta;
    if (state.top5CountdownKey !== top5Key || !state.top5EndsAt) {
      startTop5Countdown(top5Key, 5000);
    } else {
      syncTop5CountdownUi();
    }
    syncTop5NextAction(packet);
    openModal(el.top5Modal, { focusSelector: "#oqTop5Wrap" });
    el.top5Wrap.classList.remove("hidden");
    if (isFreshReveal) {
      state.top5ShownKey = top5Key;
      state.top5BoardRevealKey = top5Key;
      playPointsSfx();
      if (state.top5ReorderId) {
        clearTimeout(state.top5ReorderId);
        state.top5ReorderId = 0;
      }
      state.top5ReorderId = setTimeout(function () {
        state.top5ReorderId = 0;
        if (
          state.top5ShownKey !== top5Key ||
          String(state.currentStatus || "") !== "question_result"
        ) {
          return;
        }
        renderTop5List(list, true);
      }, 2000);
      scheduleBoardReveal(list, packet);
    }
  }

  function setShowQuestionsToggleEditable(isHost) {
    if (!el.showQuestionsToggle) return;
    el.showQuestionsToggle.disabled = !isHost;
  }

  function refreshAllAudioVolumes() {
    applyAudioVolume(state.audio.lobby, 0.55);
    applyAudioVolume(state.audio.answer, 0.75);
    applyAudioVolume(state.audio.playerAnswered, 0.95);
    applyAudioVolume(state.audio.points, 0.9);
    applyAudioVolume(state.audio.podium, 0.95);
  }

  function isModalOpen(node) {
    return !!node && !node.classList.contains("hidden");
  }

  function initSettingsDraft() {
    state.settingsDraft = {
      showQuestionsOnDevices: !!state.roomSettings.showQuestionsOnDevices,
      theme: resolveThemeDraft(state.roomTheme),
    };
  }

  function applySettingsDraftUi() {
    if (!state.settingsDraft) initSettingsDraft();
    applyPrefsUi(state.prefs);
    if (el.showQuestionsToggle) {
      el.showQuestionsToggle.checked =
        !!state.settingsDraft.showQuestionsOnDevices;
      setShowQuestionsToggleEditable(state.role === "host");
    }
    applyThemeDraftUi(state.settingsDraft.theme);
  }

  function updateSettingsDraft(patch) {
    if (!state.settingsDraft) initSettingsDraft();
    if (patch && typeof patch === "object") {
      if (
        Object.prototype.hasOwnProperty.call(patch, "showQuestionsOnDevices")
      ) {
        state.settingsDraft.showQuestionsOnDevices =
          !!patch.showQuestionsOnDevices;
      }
      if (Object.prototype.hasOwnProperty.call(patch, "theme")) {
        state.settingsDraft.theme = resolveThemeDraft(patch.theme);
      }
    }
    applySettingsDraftUi();
  }

  function ensureOptionUiBits(btn) {
    if (!btn) return;
    if (!btn.querySelector(".oq-option-fill")) {
      var fill = document.createElement("span");
      fill.className = "oq-option-fill";
      btn.insertBefore(fill, btn.firstChild || null);
    }
    if (!btn.querySelector(".oq-option-verdict")) {
      var verdict = document.createElement("span");
      verdict.className = "oq-option-verdict hidden";
      btn.appendChild(verdict);
    }
    if (!btn.querySelector(".oq-option-stats")) {
      var stats = document.createElement("span");
      stats.className = "oq-option-stats";
      stats.innerHTML =
        '<span class="oq-option-percent">0%</span><span class="oq-option-votes">0</span>';
      btn.appendChild(stats);
    }
    if (!btn.querySelector(".oq-option-count")) {
      var count = document.createElement("span");
      count.className = "oq-option-count hidden";
      count.textContent = "0";
      btn.appendChild(count);
    }
  }

  function resolveOptionStat(stats, idx) {
    if (!stats || !Array.isArray(stats.options)) return null;
    var found = stats.options[idx];
    if (!found || typeof found !== "object") return null;
    return found;
  }

  function optionKeyLabel(idx) {
    return ["A", "B", "C", "D"][Number(idx)] || "?";
  }

  function optionShapeLabel(idx) {
    return ["▲", "◆", "●", "■"][Number(idx)] || "•";
  }

  function renderDistributionStrip(question, stats, showStrip) {
    if (!el.distributionStrip) return;
    if (!showStrip || !stats || !Array.isArray(stats.options)) {
      el.distributionStrip.classList.add("hidden");
      el.distributionStrip.innerHTML = "";
      return;
    }

    var options = stats.options.slice(0, 4);
    el.distributionStrip.setAttribute("data-option-count", String(options.length));
    var maxCount = options.reduce(function (currentMax, option) {
      var count = Math.max(
        0,
        Math.round(Number(option && option.count != null ? option.count : 0)),
      );
      return Math.max(currentMax, count);
    }, 0);
    var safeMax = maxCount > 0 ? maxCount : 1;
    var correctOption =
      question && question.correctOption != null
        ? Number(question.correctOption)
        : -1;
    if (!Number.isFinite(correctOption)) correctOption = -1;

    el.distributionStrip.innerHTML = options
      .map(function (option) {
        var optionIndex = Number(
          option && option.optionIndex != null ? option.optionIndex : -1,
        );
        var count = Math.max(
          0,
          Math.round(Number(option && option.count != null ? option.count : 0)),
        );
        var percent = Math.max(
          0,
          Math.round(Number(option && option.percent != null ? option.percent : 0)),
        );
        var level = count / safeMax;
        var barHeight = 10 + Math.round(level * 150);

        return (
          '<article class="oq-distribution-card' +
          (optionIndex === correctOption ? " is-correct" : "") +
          '" data-option="' +
          String(optionIndex) +
          '" style="--oq-distribution-level:' +
          String(level.toFixed(4)) +
          ";--oq-distribution-bar-height:" +
          String(barHeight) +
          "px" +
          '">' +
          '<div class="oq-distribution-card__head">' +
          '<span class="oq-distribution-card__key" aria-hidden="true">' +
          optionKeyLabel(optionIndex) +
          "</span>" +
          "</div>" +
          '<div class="oq-distribution-card__bar" aria-hidden="true">' +
          '<span class="oq-distribution-card__fill"></span>' +
          "</div>" +
          '<div class="oq-distribution-card__body">' +
          '<strong class="oq-distribution-card__count">' +
          String(count) +
          "</strong>" +
          '<span class="oq-distribution-card__meta">' +
          String(percent) +
          "%" +
          "</span>" +
          "</div>" +
          "</article>"
        );
      })
      .join("");

    el.distributionStrip.classList.remove("hidden");
  }

  function renderAnswerWait(showWait, answeredCount, totalPlayers) {
    if (!el.answerWait) return;

    var show = !!showWait;
    el.answerWait.classList.toggle("hidden", !show);
    if (!show) return;

    var answered = Math.max(0, Math.round(Number(answeredCount || 0)));
    var total = Math.max(0, Math.round(Number(totalPlayers || 0)));
    var remaining = Math.max(0, total - answered);
    var text =
      remaining > 0
        ? tr("answers_waiting_remaining", {
            answered: answered,
            total: total,
            remaining: remaining,
          })
        : tr("answers_waiting_all_in", {
            answered: answered,
            total: total,
          });

    if (el.answerWaitText) {
      el.answerWaitText.textContent = text;
    }
  }

  function renderOptions(
    question,
    allowAnswer,
    mySelected,
    revealCorrect,
    stats,
    showStats,
    hideCorrectHighlight,
  ) {
    if (!el.options) return;
    var nodes = Array.prototype.slice.call(
      el.options.querySelectorAll(".oq-option"),
    );
    var opts =
      question && Array.isArray(question.options) ? question.options : [];
    var optionCount = Math.max(0, Math.min(4, opts.length));
    var correctOption =
      question && question.correctOption != null
        ? Number(question.correctOption)
        : -1;
    if (!Number.isFinite(correctOption)) correctOption = -1;
    var maxCount = 0;
    if (stats && Array.isArray(stats.options)) {
      maxCount = stats.options.reduce(function (currentMax, option) {
        var count = Number(option && option.count != null ? option.count : 0);
        if (!Number.isFinite(count)) count = 0;
        return Math.max(currentMax, Math.max(0, count));
      }, 0);
    }
    var safeMaxCount = maxCount > 0 ? maxCount : 1;
    var revealAllOptions = !!showStats;
    var showLiveCount = false;
    el.options.setAttribute("data-option-count", String(optionCount));
    nodes.forEach(function (btn, idx) {
      ensureOptionUiBits(btn);
      var isVisible = idx < optionCount;
      var keyNode = btn.querySelector(".oq-option-key");
      if (keyNode) keyNode.textContent = optionKeyLabel(idx);
      var textNode = btn.querySelector(".oq-option-text");
      if (textNode) {
        textNode.textContent = String(opts[idx] == null ? "" : opts[idx]);
      }
      btn.classList.toggle("hidden", !isVisible);
      btn.classList.toggle(
        "oq-option--wide",
        isVisible && optionCount === 3 && idx === optionCount - 1,
      );
      if (!isVisible) {
        btn.disabled = true;
        btn.classList.remove(
          "is-selected",
          "is-reveal-mode",
          "is-reveal-correct",
          "is-reveal-wrong",
          "is-correct",
          "is-wrong",
          "is-show-stats",
        );
        return;
      }
      var verdictNode = btn.querySelector(".oq-option-verdict");
      var statNode = btn.querySelector(".oq-option-stats");
      var countNode = btn.querySelector(".oq-option-count");
      var percentNode = statNode
        ? statNode.querySelector(".oq-option-percent")
        : null;
      var votesNode = statNode ? statNode.querySelector(".oq-option-votes") : null;
      var stat = resolveOptionStat(stats, idx);
      var pct = Number(stat && stat.percent != null ? stat.percent : 0);
      if (!Number.isFinite(pct)) pct = 0;
      var count = Number(stat && stat.count != null ? stat.count : 0);
      if (!Number.isFinite(count)) count = 0;
      btn.style.setProperty("--oq-stat-pct", String(Math.max(0, Math.min(100, pct))) + "%");
      btn.style.setProperty(
        "--oq-result-ratio",
        String((Math.max(0, count) / safeMaxCount).toFixed(4)),
      );
      btn.setAttribute("data-votes", String(Math.max(0, Math.round(count))));
      btn.setAttribute("data-percent", String(Math.round(pct)));
      if (percentNode) percentNode.textContent = String(Math.round(pct)) + "%";
      if (votesNode) votesNode.textContent = String(Math.max(0, Math.round(count)));
      if (countNode) {
        countNode.textContent = String(Math.max(0, Math.round(count)));
        countNode.classList.toggle("hidden", !showLiveCount);
      }
      btn.disabled = !allowAnswer || !opts.length;
      btn.classList.toggle("is-selected", Number(mySelected) === idx);
      btn.classList.toggle("is-reveal-mode", revealAllOptions);
      btn.classList.toggle(
        "is-reveal-correct",
        revealAllOptions && correctOption === idx,
      );
      btn.classList.toggle(
        "is-reveal-wrong",
        revealAllOptions && correctOption !== idx,
      );
      btn.classList.toggle(
        "is-correct",
        !revealAllOptions &&
          !!revealCorrect &&
          !hideCorrectHighlight &&
          correctOption === idx,
      );
      btn.classList.toggle(
        "is-wrong",
        !revealAllOptions &&
          !!revealCorrect &&
          Number(mySelected) === idx &&
          correctOption !== idx,
      );
      btn.classList.toggle("is-show-stats", !!showStats && !!stat);
      if (verdictNode) {
        verdictNode.classList.toggle("hidden", !revealAllOptions);
        verdictNode.setAttribute(
          "data-verdict",
          correctOption === idx ? "correct" : "wrong",
        );
        verdictNode.innerHTML = revealAllOptions
          ? correctOption === idx
            ? icon("answer-correct")
            : icon("answer-wrong")
          : "";
      }
    });
    scheduleResponsiveStageLayout();
  }

  function scheduleResponsiveStageLayout() {
    if (state.layoutSyncRaf) {
      cancelAnimationFrame(state.layoutSyncRaf);
    }
    state.layoutSyncRaf = requestAnimationFrame(function () {
      state.layoutSyncRaf = 0;
      syncResponsiveStageLayout();
    });
  }

  function syncRoomViewportMetrics() {
    if (!el.appShell || !el.roomTop) return;
    if (el.room && el.room.classList.contains("hidden")) return;
    var topHeight = Math.ceil(Number(el.roomTop.getBoundingClientRect().height || 0));
    if (topHeight > 0) {
      el.appShell.style.setProperty("--oq-live-top-height", String(topHeight) + "px");
    }
  }

  function syncResponsiveStageLayout() {
    if (!el.appShell || !el.appShell.classList.contains("is-room-active")) return;
    if (!el.questionCard) return;
    syncRoomViewportMetrics();

    el.questionCard.style.removeProperty("--oq-option-height");

    var status = String(state.currentStatus || "");
    if (status !== "question" && status !== "question_result") return;
    if (!el.options || el.options.classList.contains("hidden")) return;

    var optionNodes = Array.prototype.slice.call(
      el.options.querySelectorAll(".oq-option"),
    ).filter(function (node) {
      return !node.classList.contains("hidden");
    });
    if (!optionNodes.length) return;

    var isPlayerView = String(state.role || "") === "player";
    var isHostDistribution =
      !isPlayerView &&
      status === "question_result" &&
      el.questionCard.classList.contains("is-host-distribution-mode");
    var stageWidth = Math.max(0, Number(el.questionCard.clientWidth || 0));
    var longestText = optionNodes.reduce(function (maxLen, node) {
      var textNode = node.querySelector(".oq-option-text");
      return Math.max(
        maxLen,
        String(textNode ? textNode.textContent || "" : "").trim().length,
      );
    }, 0);
    var isPhoneWidth = window.matchMedia("(max-width: 640px)").matches;
    var columns = isPhoneWidth ? 1 : 2;
    if (optionNodes.length <= 1) {
      columns = 1;
    }
    if (isPlayerView && optionNodes.length > 1) {
      columns = 2;
      if (stageWidth > 0 && stageWidth < 318 && longestText > 84) {
        columns = 1;
      }
    }
    if (!isPlayerView && optionNodes.length === 3 && window.matchMedia("(max-width: 980px)").matches) {
      columns = 1;
    }
    if (
      !isPlayerView &&
      isHostDistribution &&
      stageWidth > 0 &&
      (stageWidth <= 920 || (longestText > 78 && stageWidth <= 1120))
    ) {
      columns = 1;
    }
    var rows = Math.max(1, Math.ceil(optionNodes.length / columns));
    var optionsStyles = window.getComputedStyle(el.options);
    var cardStyles = window.getComputedStyle(el.questionCard);
    var optionGap = parseFloat(optionsStyles.rowGap || optionsStyles.gap || "0") || 0;
    var cardGap = parseFloat(cardStyles.rowGap || cardStyles.gap || "0") || 0;

    var occupied = 0;
    [
      el.distributionStrip,
      el.questionMediaWrap,
      el.questionText,
      el.playerHint,
      el.answerWait,
      el.questionResult,
    ].forEach(function (node) {
      if (!node || node.classList.contains("hidden")) return;
      occupied += node.offsetHeight;
    });

    if (el.distributionStrip && !el.distributionStrip.classList.contains("hidden")) {
      occupied += 10;
    }
    if (el.answerWait && !el.answerWait.classList.contains("hidden")) {
      occupied += 12;
    }
    if (el.questionResult && !el.questionResult.classList.contains("hidden")) {
      occupied += 10;
    }

    var stageHeadHeight =
      el.stageHead && !el.stageHead.classList.contains("hidden")
        ? el.stageHead.offsetHeight
        : 0;
    var cardHeight = Math.max(
      Number(el.questionCard.clientHeight || 0),
      Math.max(0, Number((el.stage && el.stage.clientHeight) || 0) - stageHeadHeight),
    );
    var remaining =
      cardHeight -
      occupied -
      optionGap * Math.max(0, rows - 1) -
      cardGap * 2 -
      (isPlayerView ? 18 : isHostDistribution ? 24 : 16);

    var viewportHeight = Math.max(
      0,
      typeof window !== "undefined" ? Number(window.innerHeight || 0) : 0,
    );
    var compactViewport = viewportHeight > 0 && viewportHeight <= 920;
    var narrowViewport = viewportHeight > 0 && viewportHeight <= 820;
    var shortViewport = viewportHeight > 0 && viewportHeight <= 700;
    var estimatedTextLines =
      longestText > 150 ? 4 : longestText > 88 ? 3 : longestText > 42 ? 2 : 1;
    var minHeight = columns === 1 ? 72 : 82;
    var maxHeight = columns === 1 ? 108 : 124;
    if (isPlayerView) {
      minHeight = columns === 1 ? 76 : 88;
      maxHeight = columns === 1 ? 132 : 148;
    } else if (isHostDistribution) {
      minHeight = columns === 1 ? 52 : 58;
      maxHeight = columns === 1 ? 82 : 98;
    }
    if (compactViewport) {
      minHeight = columns === 1 ? 64 : 74;
      maxHeight = columns === 1 ? 96 : 112;
      if (isPlayerView) {
        minHeight = columns === 1 ? 72 : 82;
        maxHeight = columns === 1 ? 124 : 138;
      } else if (isHostDistribution) {
        minHeight = columns === 1 ? 48 : 54;
        maxHeight = columns === 1 ? 76 : 90;
      }
    }
    if (narrowViewport) {
      minHeight = columns === 1 ? 58 : 68;
      maxHeight = columns === 1 ? 90 : 102;
      if (isPlayerView) {
        minHeight = columns === 1 ? 68 : 76;
        maxHeight = columns === 1 ? 116 : 128;
      } else if (isHostDistribution) {
        minHeight = columns === 1 ? 44 : 50;
        maxHeight = columns === 1 ? 64 : 70;
      }
    }
    if (shortViewport) {
      minHeight = columns === 1 ? 56 : 64;
      maxHeight = columns === 1 ? 84 : 96;
      if (isPlayerView) {
        minHeight = columns === 1 ? 64 : 72;
        maxHeight = columns === 1 ? 106 : 116;
      } else if (isHostDistribution) {
        minHeight = columns === 1 ? 42 : 46;
        maxHeight = columns === 1 ? 58 : 62;
      }
    }
    var textDrivenMin =
      (isPlayerView ? 48 : isHostDistribution ? 30 : 34) +
      estimatedTextLines * (isPlayerView ? 28 : 22);
    if (longestText > 42) {
      minHeight = Math.max(minHeight, Math.min(maxHeight, textDrivenMin));
    }
    var nextHeight = Math.floor(Math.max(0, remaining - 6) / rows);
    var bounded = Math.max(minHeight, Math.min(maxHeight, nextHeight));
    var tightThreshold = isPlayerView ? 76 : isHostDistribution ? 78 : 82;
    el.questionCard.classList.toggle(
      "is-tight-options",
      nextHeight > 0 && nextHeight < tightThreshold,
    );
    el.questionCard.classList.toggle(
      "is-compact-options",
      longestText > (isPlayerView ? 48 : isHostDistribution ? 40 : 44) ||
        bounded < (isPlayerView ? 78 : isHostDistribution ? 88 : 90),
    );
    el.questionCard.classList.toggle(
      "is-ultra-compact-options",
      longestText > (isPlayerView ? 72 : isHostDistribution ? 64 : 68) ||
        bounded < (isPlayerView ? 64 : isHostDistribution ? 72 : 76),
    );
    el.questionCard.style.setProperty("--oq-option-rows", String(rows));
    el.questionCard.style.setProperty("--oq-option-cols", String(columns));
    el.questionCard.style.setProperty("--oq-option-height", String(bounded) + "px");
    if (el.options) {
      el.options.style.gridTemplateColumns =
        "repeat(" + String(columns) + ", minmax(0, 1fr))";
      el.options.style.gridTemplateRows =
        "repeat(" + String(rows) + ", minmax(" + String(bounded) + "px, auto))";
      el.options.style.gridAutoRows = "minmax(" + String(bounded) + "px, auto)";
    }
    optionNodes.forEach(function (node) {
      node.style.minHeight = String(bounded) + "px";
      node.style.removeProperty("height");
    });
  }

  function switchToRoom() {
    if (el.lobby) el.lobby.classList.add("hidden");
    if (el.room) el.room.classList.remove("hidden");
    setRoomShellState(true);
    scheduleResponsiveStageLayout();
  }

  function switchToLobby() {
    renderRoomExpiryWarning(null);
    if (el.room) el.room.classList.add("hidden");
    if (el.lobby) el.lobby.classList.remove("hidden");
    if (el.roomBody) el.roomBody.classList.remove("hidden");
    setRoomShellState(false);
    if (el.board) el.board.classList.remove("hidden");
    if (el.roomBody) el.roomBody.classList.remove("is-no-board");
    clearFinalRevealTimers();
    closeSettingsModal();
    closeWaitingAvatarModal();
    closeMediaModal();
    closeEndConfirmModal();
    closeKickConfirmModal();
    if (el.final) {
      el.final.classList.add("hidden");
      el.final.classList.remove("is-revealing", "is-reveal-done");
    }
    if (el.stage) {
      el.stage.classList.remove("is-player-result", "is-host-distribution");
    }
    if (el.questionCard) {
      el.questionCard.classList.remove(
        "is-player-result-mode",
        "is-host-distribution-mode",
      );
    }
    if (el.finalSuspense) {
      el.finalSuspense.classList.add("hidden");
      el.finalSuspense.textContent = "";
    }
    if (el.winnerText) {
      el.winnerText.classList.add("hidden");
      el.winnerText.textContent = "";
    }
    hideFinalFeedback();
    renderDistributionStrip(null, false);
    renderAnswerWait(false, 0, 0);
    if (el.questionResult) {
      el.questionResult.classList.add("hidden");
      el.questionResult.classList.remove("is-correct", "is-wrong", "is-timeout");
      el.questionResult.textContent = "";
    }
    resetTop5Ui();
    setNextButtonsBusy(false);
    resetTimer();
    stopAllGameAudio();
    setBoardCollapsed(false);
    state.boardManualCollapsed = null;
    state.currentStatus = "";
    state.lastResultPhaseKey = "";
    state.roomTheme = null;
    state.lastRenderedPlayers = [];
    state.leaderboardFrozenPlayers = [];
    state.top5BoardRevealKey = "";
    state.top5SnapshotById = {};
    clearRoomTheme();
    syncReplayActions("guest", "");
    syncMediaButtons(null);
    clearVerifiedPin();
    clearJoinNameValidation();
    setPinNextBusy(false);
    showJoinStep(1);
  }

  function updateRoleBadge(role) {
    if (!el.roleBadge) return;
    var safe = String(role || "guest");
    if (safe === "host") el.roleBadge.textContent = tr("role_host");
    else if (safe === "player") el.roleBadge.textContent = tr("role_player");
    else el.roleBadge.textContent = tr("role_guest");
  }

  function syncStageHead(packet, questionStats, isHost, isPlayer, status) {
    if (!el.questionProgress || !el.roleBadge) return;

    var safeStatus = String(status || "");
    var question =
      packet && packet.question && typeof packet.question === "object"
        ? packet.question
        : null;
    var idx = Number(question && question.index ? question.index : 0);
    var total = Number(question && question.total ? question.total : packet && packet.totalQuestions ? packet.totalQuestions : 0);
    var answeredCount = Math.max(
      0,
      Number(packet && packet.questionAnsweredCount ? packet.questionAnsweredCount : 0),
    );
    var totalPlayers = Math.max(
      0,
      Number(
        questionStats && questionStats.totalPlayers != null
          ? questionStats.totalPlayers
          : packet && Array.isArray(packet.players)
            ? packet.players.length
            : 0,
      ),
    );
    var answersValue = answeredStageValue(answeredCount);
    var progressValue = questionProgressValue(idx, total);

    if (safeStatus === "question") {
      if (isHost) {
        setStageBadge(
          el.questionProgress,
          "",
          progressValue,
          "info",
          "progress",
        );
        setStageBadge(
          el.roleBadge,
          "",
          answersValue,
          answeredCount >= totalPlayers && totalPlayers > 0 ? "success" : "info",
          "answers",
        );
      } else {
        setStageBadge(
          el.questionProgress,
          tr("room_time"),
          el.timer ? String(el.timer.textContent || "00") : "00",
          "time",
          "time",
        );
        setStageBadge(
          el.roleBadge,
          tr("question_label"),
          idx > 0 && total > 0
            ? String(idx) + "/" + String(total)
            : tr("question_label"),
          "info",
          "progress",
        );
      }
      return;
    }

    if (safeStatus === "question_result") {
      if (isHost) {
        setStageBadge(
          el.questionProgress,
          "",
          progressValue,
          "info",
          "progress",
        );
        setStageBadge(
          el.roleBadge,
          "",
          answersValue,
          "success",
          "answers",
        );
      } else {
        setStageBadge(
          el.questionProgress,
          tr("question_label"),
          idx > 0 && total > 0
            ? String(idx) + "/" + String(total)
            : tr("room_state_question_result"),
          "info",
          "progress",
        );
        setStageBadge(
          el.roleBadge,
          tr("stage_phase_label"),
          tr("room_state_question_result"),
          "soft",
          "phase",
        );
      }
      return;
    }

    if (safeStatus === "waiting") {
      setStagePlain(el.questionProgress, tr("waiting_room"), "soft");
      setStagePlain(
        el.roleBadge,
        isHost ? tr("role_host") : isPlayer ? tr("role_player") : tr("role_guest"),
        isHost ? "info" : "soft",
      );
      return;
    }

    if (safeStatus === "finished") {
      setStagePlain(el.questionProgress, tr("final_result"), "soft");
      setStagePlain(el.roleBadge, tr("room_state_finished"), "soft");
      return;
    }

    setStagePlain(el.questionProgress, questionProgressLabel(idx, total), "soft");
    setStagePlain(
      el.roleBadge,
      isHost ? tr("role_host") : isPlayer ? tr("role_player") : tr("role_guest"),
      "soft",
    );
  }

  function setBoardCollapsed(collapsed) {
    var isCollapsed = !!collapsed;
    if (el.board) el.board.classList.toggle("is-collapsed", isCollapsed);
    if (el.roomBody) {
      el.roomBody.classList.toggle(
        "is-board-collapsed",
        isCollapsed && state.role === "host",
      );
    }
    if (el.boardToggleBtn) {
      el.boardToggleBtn.setAttribute(
        "aria-expanded",
        isCollapsed ? "false" : "true",
      );
      el.boardToggleBtn.setAttribute(
        "title",
        isCollapsed ? tr("leaderboard_open") : tr("leaderboard_close"),
      );
      el.boardToggleBtn.innerHTML = isCollapsed
        ? icon("board-expand")
        : icon("board-collapse");
    }
    state.waitingAvatarPickerOpen = false;
  }

  function prefersCollapsedBoard() {
    if (typeof window === "undefined") return false;
    return window.innerWidth <= 1180;
  }

  function syncResponsiveBoardState(force) {
    if (state.role !== "host") {
      state.boardManualCollapsed = null;
      setBoardCollapsed(false);
      return;
    }
    if (force || state.boardManualCollapsed === null) {
      setBoardCollapsed(prefersCollapsedBoard());
    }
  }

  function updateLeaveAction(role, status) {
    if (!el.leaveBtn) return;
    var safeRole = String(role || "guest");
    var safeStatus = String(status || "");
    var iconName = "leave";
    var label = tr("leave_action");
    var title = tr("leave_action_title");

    if (safeRole === "host" && safeStatus !== "finished") {
      if (safeStatus === "waiting") {
        iconName = "finish-session";
        label = tr("finish_session_action");
        title = tr("finish_session_action");
      } else {
        iconName = "finish-game";
        label = tr("finish_game_action");
        title = tr("finish_game_action");
      }
    }

    syncButtonLabel(el.leaveBtn, label, iconName);
    el.leaveBtn.setAttribute("title", title);
  }

  function syncReplayActions(role, status) {
    var replayButtons = el.replayBtns || [];
    var show =
      String(role || state.role || "") === "host" &&
      String(status || state.currentStatus || "") === "finished";
    Array.prototype.forEach.call(replayButtons, function (btn) {
      btn.classList.toggle("hidden", !show);
      btn.disabled = !show || !!state.joining;
      btn.classList.toggle("is-loading", !!show && !!state.joining);
    });
    if (el.finalCloseBtn) {
      el.finalCloseBtn.classList.toggle("game-result__action--main", !show);
    }
  }

  function setHostCreateBusy(isBusy) {
    if (el.createRoomBtn) {
      el.createRoomBtn.disabled = !!isBusy;
      el.createRoomBtn.classList.toggle("is-loading", !!isBusy);
    }
    Array.prototype.forEach.call(el.replayBtns || [], function (btn) {
      var visible = !btn.classList.contains("hidden");
      btn.disabled = !!isBusy || !visible;
      btn.classList.toggle("is-loading", !!isBusy && visible);
    });
  }

  function showSubjectMissing(alertNode, isReplay) {
    var target = alertNode || el.lobbyAlert;
    if (!isReplay) {
      showAlert(target, tr("subject_select_error"), "error");
      return;
    }
    showAlert(target, tr("replay_subject_unavailable"), "error", true);
    var body = target && target.querySelector ? target.querySelector(".oq-toast-body") : null;
    if (!body) return;
    var button = document.createElement("button");
    button.type = "button";
    button.className = "oq-btn oq-btn-secondary oq-toast-action";
    button.setAttribute("data-replay-back", "");
    button.innerHTML = icon("leave") + "<span>" + escapeHtml(tr("replay_back_to_lobby")) + "</span>";
    button.addEventListener("click", function () {
      hideAlert(target);
      leaveRoom();
    });
    body.appendChild(button);
  }

  function readHostRoomRequest(alertNode, isReplay) {
    if (!cfg.isAuthenticated) {
      showAlert(alertNode || el.lobbyAlert, tr("host_login_required"), "error");
      return null;
    }
    var subjectId = Number(el.hostSubject ? el.hostSubject.value : 0);
    if (!subjectId && Number(state.hostSubjectId || 0) > 0) {
      subjectId = Number(state.hostSubjectId || 0);
      if (el.hostSubject) {
        el.hostSubject.value = String(subjectId);
      }
    }
    if (!subjectId) {
      showSubjectMissing(alertNode, isReplay);
      return null;
    }

    var selected = null;
    Array.prototype.forEach.call(
      (el.hostSubject && el.hostSubject.options) || [],
      function (option) {
        if (!selected && String(option.value) === String(subjectId)) selected = option;
      },
    );
    if (!selected) {
      showSubjectMissing(alertNode, isReplay);
      return null;
    }
    if (selected.getAttribute("data-can-play") !== "1") {
      showAlert(
        alertNode || el.lobbyAlert,
        tr("subject_not_ready"),
        "error",
      );
      return null;
    }

    return {
      subjectId: subjectId,
      hostName: sanitizeName(
        el.hostName ? el.hostName.value : "",
        cfg.username || tr("host_default_name"),
      ),
    };
  }

  function setWaitingMode(packet, isHost, status) {
    var isWaiting = String(status || "") === "waiting";
    var roomLandingUrl = buildRoomLandingUrl();
    if (el.room) el.room.classList.toggle("is-waiting", isWaiting);
    if (el.roomBody) el.roomBody.classList.toggle("is-waiting", isWaiting);
    if (el.stage) el.stage.classList.toggle("is-waiting", isWaiting);
    if (el.board) el.board.classList.toggle("is-waiting", isWaiting);
    if (el.waitingPanel) {
      el.waitingPanel.classList.toggle("hidden", !isWaiting);
      el.waitingPanel.classList.toggle("is-host", isWaiting && !!isHost);
      el.waitingPanel.classList.toggle("is-player", isWaiting && !isHost);
    }
    if (isWaiting && el.questionMediaWrap) el.questionMediaWrap.classList.add("hidden");
    if (el.questionText) el.questionText.classList.toggle("hidden", isWaiting);
    if (el.playerHint) el.playerHint.classList.toggle("hidden", true);
    if (el.options) el.options.classList.toggle("hidden", isWaiting);
    if (el.questionResult) el.questionResult.classList.toggle("hidden", isWaiting);
    if (!isWaiting) return;

    if (el.waitingPin) {
      el.waitingPin.textContent = formatDisplayPin(
        packet && packet.pin ? packet.pin : state.pin || "",
      );
    }
    if (el.waitingRoomUrl) {
      el.waitingRoomUrl.textContent = roomLandingUrl;
    }

    if (isHost) {
      if (el.waitingBadge) el.waitingBadge.textContent = tr("room_open");
      if (el.waitingTitle) el.waitingTitle.textContent = "";
      if (el.waitingNote) el.waitingNote.textContent = "";
      if (el.waitingQrWrap) el.waitingQrWrap.classList.remove("hidden");
      renderWaitingQr();
      return;
    }

    if (el.waitingBadge) el.waitingBadge.textContent = tr("joined_game");
    if (el.waitingTitle) el.waitingTitle.textContent = tr("wait_for_start");
    if (el.waitingNote) {
      el.waitingNote.textContent = tr("questions_appear_here");
    }
    if (el.waitingQrWrap) el.waitingQrWrap.classList.add("hidden");
  }

  function resetRoomScrollOnStatusChange(prevStatus, nextStatus) {
    if (String(prevStatus || "") === String(nextStatus || "")) return;
    requestAnimationFrame(function () {
      [el.roomBody, el.stage, el.board].forEach(function (node) {
        if (node) node.scrollTop = 0;
      });
    });
  }

  function shouldReturnToLobbyAfterFinish(packet, prevStatus) {
    if (!packet || String(packet.status || "") !== "finished") return false;
    var reason = String(packet.statusReason || "").trim();
    if (reason !== "host_end" && reason !== "host_left") return false;
    return String(prevStatus || "") === "waiting";
  }

  function detachFromRoomSilently() {
    if (!state.socket || !state.socket.connected || !state.pin) return;
    emitAck("quiz:room:leave", { pin: state.pin }, 3000).catch(function () {});
  }

  function roomExpiryContext(packet) {
    return {
      status: String(packet.status || ""),
      hasPlayers: Array.isArray(packet.players) && packet.players.length > 0,
    };
  }

  function hostAwaySecondsLeft(away) {
    var endsAt = Number(away && away.endsAt ? away.endsAt : 0);
    if (endsAt > 0) {
      return Math.max(0, Math.ceil((endsAt - currentServerNow()) / 1000));
    }

    return Math.max(0, Number(away && away.secondsLeft ? away.secondsLeft : 0));
  }

  function paintHostAwayNotice(away) {
    var seconds = hostAwaySecondsLeft(away);
    if (seconds <= 0) {
      stopHostAwayNotice();
      return;
    }

    showAlert(el.roomAlert, tr("host_away", { seconds: String(seconds) }), "info", true);
  }

  function stopHostAwayNotice() {
    if (state.hostAwayTimer) {
      clearInterval(state.hostAwayTimer);
      state.hostAwayTimer = 0;
    }

    if (state.hostAwayActive) {
      state.hostAwayActive = false;
      showAlert(el.roomAlert, "", "info");
    }
  }

  function renderHostAwayNotice(hostAway) {
    var away = hostAway && typeof hostAway === "object" ? hostAway : null;

    if (!away) {
      stopHostAwayNotice();
      return;
    }

    state.hostAwayActive = true;
    paintHostAwayNotice(away);

    if (state.hostAwayTimer) clearInterval(state.hostAwayTimer);
    state.hostAwayTimer = setInterval(function () {
      paintHostAwayNotice(away);
    }, 1000);
  }

  function clearRoomAlertFor(nextStatus) {
    if (!el.roomAlert) return;
    if (nextStatus === "finished" && el.roomAlert.querySelector("[data-replay-back]")) return;
    showAlert(el.roomAlert, "", "error");
  }

  function applyRoomState(packet) {
    if (!packet || typeof packet !== "object") return;
    clearSeatRetry();
    var nextStatus = String(packet.status || "");
    var prevStatus = String(state.lastStatus || "");
    syncServerClock(packet);

    switchToRoom();
    clearRoomAlertFor(nextStatus);

    var incomingQuestionIndex = Number(packet.question && packet.question.index) || 0;
    state.questionIndex = incomingQuestionIndex;
    state.hostNextAction = String(packet.hostNextAction || "");
    state.canAnswer = !!packet.canAnswer;
    state.myAnswerIndex = Number(packet.myAnswerIndex);
    if (!Number.isFinite(state.myAnswerIndex)) state.myAnswerIndex = -1;
    state.phaseToken = incomingQuestionIndex + ":" + nextStatus + ":" + state.hostNextAction;
    if (
      state.pendingAnswer &&
      (state.pendingAnswer.questionIndex !== incomingQuestionIndex || nextStatus !== "question")
    ) {
      state.pendingAnswer = null;
    }
    if (state.pendingAnswer && state.myAnswerIndex >= 0) state.pendingAnswer = null;
    if (!state.pendingAnswer) clearAnswerRetryAlert();
    state.role = String(packet.role || state.role || "guest");
    renderRoomExpiryWarning(state.role === "host" ? packet.expiryWarning : null, roomExpiryContext(packet));
    renderHostAwayNotice(state.role === "host" ? null : packet.hostAway);
    state.pin = String(packet.pin || state.pin || "");
    state.hostSubjectId = Math.max(
      0,
      Number(packet.subjectId || state.hostSubjectId || cfg.prefillSubjectId || 0),
    );
    state.currentStatus = nextStatus;
    setRoomShellState(true);
    if (nextStatus === "finished") clearCurrentRoomRoute();
    else syncCurrentRoomRoute();
    if (el.roomBody) {
      el.roomBody.classList.toggle("hidden", nextStatus === "finished");
    }

    if (packet.participantId)
      state.participantId = String(packet.participantId);
    if (packet.reconnectToken)
      state.reconnectToken = String(packet.reconnectToken);
    saveSession();

    if (nextStatus === "waiting" && prevStatus !== "waiting") {
      state.selfStreak = 0;
      state.selfPreviousStreak = 0;
    }

    if (el.roomPin) el.roomPin.textContent = state.pin || "------";
    if (el.subjectName)
      el.subjectName.textContent = String(packet.subjectName || tr("subject_label"));
    if (el.hostSubject && state.hostSubjectId > 0) {
      el.hostSubject.value = String(state.hostSubjectId);
    }
    if (el.roomStatus)
      el.roomStatus.textContent = roomStatusLabel(
        nextStatus,
        packet.statusLabel || packet.status,
      );
    if (el.questionProgress) {
      var q = packet.question || {};
      var idx = Number(q.index || 0);
      var total = Number(q.total || packet.totalQuestions || 0);
      if (nextStatus === "waiting") {
        el.questionProgress.textContent = tr("waiting_room");
      } else if (nextStatus === "finished") {
        el.questionProgress.textContent = tr("final_result");
      } else {
        el.questionProgress.textContent = questionProgressLabel(idx, total);
      }
    }

    updateRoleBadge(state.role);
    updateLeaveAction(state.role, nextStatus);
    syncReplayActions(state.role, nextStatus);
    var isPlayer = state.role === "player";
    var isHost = state.role === "host";
    setShowQuestionsToggleEditable(isHost);
    if (!isHost) {
      setBoardCollapsed(false);
      state.boardManualCollapsed = null;
    } else {
      syncResponsiveBoardState(false);
    }

    state.roomSettings.showQuestionsOnDevices = !!packet.showQuestionsOnDevices;
    if (el.showQuestionsToggle) {
      if (!isModalOpen(el.settingsModal) || !state.settingsDraft) {
        el.showQuestionsToggle.checked =
          !!state.roomSettings.showQuestionsOnDevices;
      }
    }
    state.roomTheme =
      packet.roomTheme && typeof packet.roomTheme === "object"
        ? packet.roomTheme
        : null;
    applyRoomTheme(state.roomTheme);
    if (!isModalOpen(el.settingsModal) || !state.settingsDraft) {
      if (!state.settingsDraft) initSettingsDraft();
      state.settingsDraft.theme = resolveThemeDraft(state.roomTheme);
    }
    var showBoard =
      !!isHost &&
      nextStatus !== "waiting" &&
      nextStatus !== "question" &&
      !(nextStatus === "question_result" && !packet.leaderboardVisible);
    if (el.board) el.board.classList.toggle("hidden", !showBoard);
    if (el.roomBody) el.roomBody.classList.toggle("is-no-board", !showBoard);

    var question =
      packet.question && typeof packet.question === "object"
        ? packet.question
        : null;
    if (shouldReturnToLobbyAfterFinish(packet, prevStatus)) {
      var closedRole = state.role;
      detachFromRoomSilently();
      clearCurrentRoomRoute();
      clearSession();
      switchToLobby();
      showAlert(
        el.lobbyAlert,
        closedRole === "host"
          ? tr("session_closed")
          : tr("host_closed_session"),
        "info",
      );
      return;
    }
    var questionText = question ? String(question.text || "") : "";
    var questionStats =
      packet.questionStats && typeof packet.questionStats === "object"
        ? packet.questionStats
        : null;
    var showPlayerResultCard = !isHost && nextStatus === "question_result";
    var showHostDistribution =
      isHost &&
      nextStatus === "question_result" &&
      !!questionStats &&
      Array.isArray(questionStats.options);
    var isOptionsOnlyView =
      isPlayer && nextStatus === "question" && !!packet.playerViewOnlyOptions;
    if (el.questionText) {
      if (!question) {
        if (nextStatus === "finished") {
          el.questionText.textContent = tr("game_finished");
        } else {
          el.questionText.textContent = isHost
            ? tr("room_ready")
            : tr("wait_for_start");
        }
      } else if (isPlayer && packet.playerViewOnlyOptions) {
        el.questionText.textContent = tr("choose_from_options");
      } else {
        el.questionText.textContent = questionText || tr("question_label");
      }
      applyQuestionTypography(el.questionText.textContent);
    }
    syncQuestionMedia(
      question,
      !question ||
        showPlayerResultCard ||
        showHostDistribution,
    );
    syncMediaButtons(packet, question);
    setWaitingMode(packet, isHost, nextStatus);
    resetRoomScrollOnStatusChange(prevStatus, nextStatus);
    if (nextStatus === "finished" && !question) {
      if (el.options) el.options.classList.add("hidden");
      if (el.questionResult) {
        el.questionResult.classList.add("hidden");
        el.questionResult.classList.remove("is-correct", "is-wrong", "is-timeout");
      }
    }

    if (el.playerHint) {
      var showPlayerHint =
        isPlayer &&
        !!question &&
        nextStatus === "question" &&
        !!packet.playerViewOnlyOptions;
      el.playerHint.classList.toggle("hidden", !showPlayerHint);
    }

    var canAnswer = !!packet.canAnswer;
    var myAnswer = Number(packet.myAnswerIndex);
    if (!Number.isFinite(myAnswer)) myAnswer = -1;
    if (
      state.pendingAnswer &&
      question &&
      state.pendingAnswer.questionIndex === Number(question.index)
    ) {
      myAnswer = state.pendingAnswer.optionIndex;
      canAnswer = false;
    }
    var reveal = !!packet.revealAnswers;
    var showStats =
      !!reveal &&
      !!questionStats &&
      Array.isArray(questionStats.options) &&
      Number(questionStats.answeredCount || 0) >= 0 &&
      showHostDistribution;
    var ar =
      packet.answerResult && typeof packet.answerResult === "object"
        ? packet.answerResult
        : null;
    var hideCorrectHighlight =
      isPlayer && reveal && myAnswer >= 0 && !!ar && !ar.isCorrect;
    var answeredCount = Math.max(
      0,
      Number(packet.questionAnsweredCount || questionStats && questionStats.answeredCount || 0),
    );
    var totalPlayers = Math.max(
      0,
      Number(
        questionStats && questionStats.totalPlayers != null
          ? questionStats.totalPlayers
          : Array.isArray(packet.players)
            ? packet.players.length
            : 0,
      ),
    );
    var showAnswerWait =
      isPlayer && nextStatus === "question" && !canAnswer && myAnswer >= 0;
    syncStageHead(packet, questionStats, isHost, isPlayer, nextStatus);
    renderDistributionStrip(question, questionStats, showHostDistribution);
    renderAnswerWait(showAnswerWait, answeredCount, totalPlayers);
    renderOptions(
      question,
      canAnswer && isPlayer,
      myAnswer,
      reveal && !showPlayerResultCard,
      questionStats,
      showStats,
      hideCorrectHighlight,
    );
    if (el.questionCard) {
      el.questionCard.classList.toggle("is-player-result-mode", showPlayerResultCard);
      el.questionCard.classList.toggle("is-host-distribution-mode", showHostDistribution);
      el.questionCard.classList.toggle("is-options-only", isOptionsOnlyView);
    }
    if (el.stage) {
      el.stage.classList.toggle("is-player-result", showPlayerResultCard);
      el.stage.classList.toggle("is-host-distribution", showHostDistribution);
      el.stage.classList.toggle("is-options-only", isOptionsOnlyView);
    }
    if (el.questionText) {
      el.questionText.classList.toggle(
        "hidden",
        nextStatus === "waiting" || showPlayerResultCard,
      );
    }
    if (showPlayerResultCard && el.questionMediaWrap) {
      el.questionMediaWrap.classList.add("hidden");
    }
    if (el.options) {
      var shouldHideOptions =
        nextStatus === "waiting" ||
        showPlayerResultCard ||
        showAnswerWait ||
        !question ||
        !Array.isArray(question.options) ||
        !question.options.length;
      el.options.classList.toggle("hidden", shouldHideOptions);
    }
    if (el.timerCircle) {
      el.timerCircle.classList.toggle("hidden", !(isHost && nextStatus === "question" && !!question));
    }
    if (el.playerTimerBar) {
      el.playerTimerBar.classList.toggle(
        "hidden",
        !(isPlayer && nextStatus === "question" && !!question),
      );
    }

    if (question && question.endsAt) {
      startTimer(
        Number(question.endsAt),
        Math.max(0, Number(question.timeLimitSec || 0)) * 1000,
      );
    } else {
      resetTimer();
    }

    var livePlayers = Array.isArray(packet.players) ? packet.players : [];
    var selfPlayer = findSelfPlayer(livePlayers);
    if (selfPlayer && selfPlayer.avatar) {
      state.selectedAvatar = normalizeAvatarCode(String(selfPlayer.avatar || ""));
    }
    if (!(isPlayer && nextStatus === "waiting")) {
      closeWaitingAvatarModal();
    }
    if (!(isHost && nextStatus === "waiting")) {
      closeKickConfirmModal();
    }
    renderPlayers(resolveBoardPlayers(livePlayers, packet, prevStatus));
    renderTop5(livePlayers, packet);

    if (
      nextStatus === "question" &&
      prevStatus === "question" &&
      answeredCount > state.lastAnsweredCount
    ) {
      var delta = answeredCount - state.lastAnsweredCount;
      var step = 0;
      while (step < delta) {
        playPlayerAnsweredSfx();
        step += 1;
      }
    }
    state.lastAnsweredCount = answeredCount;

    if (!isHost && ar) {
      if (nextStatus === "question_result" && prevStatus === "question") {
        state.selfPreviousStreak = Math.max(0, Number(state.selfStreak || 0));
        if (ar.isCorrect) {
          state.selfStreak = state.selfPreviousStreak + 1;
        } else {
          state.selfStreak = 0;
        }
      }
    }

    if (el.questionResult) {
      el.questionResult.classList.remove("is-correct", "is-wrong", "is-timeout");
      el.questionResult.classList.toggle("is-player-feedback", showPlayerResultCard);
      var playerResult =
        showPlayerResultCard
          ? buildPlayerQuestionResult(packet)
          : null;
      var resultText =
        !playerResult && !isHost ? String(packet.resultText || "") : "";
      if (playerResult || resultText) {
        if (playerResult && playerResult.tone) {
          el.questionResult.classList.add(playerResult.tone);
        }
        if (playerResult && playerResult.html) {
          el.questionResult.innerHTML = playerResult.html;
        } else {
          el.questionResult.innerHTML = "";
          el.questionResult.textContent = resultText;
        }
        el.questionResult.classList.remove("hidden");
      } else {
        el.questionResult.classList.add("hidden");
        el.questionResult.classList.remove("is-correct", "is-wrong", "is-timeout");
        el.questionResult.innerHTML = "";
        el.questionResult.textContent = "";
      }
    }

    var nextResultPhaseKey = resultPhaseKey(packet);
    if (
      state.nextSubmitting &&
      !!state.lastResultPhaseKey &&
      !!nextResultPhaseKey &&
      nextResultPhaseKey !== state.lastResultPhaseKey
    ) {
      state.nextSubmitting = false;
    }

    var showStartBtn = !!isHost && !!packet.hostCanStart;
    var showNextBtn = !!isHost && canShowNextAction(packet);
    if (nextStatus !== "question_result" || !showNextBtn) {
      state.nextSubmitting = false;
    }
    if (el.startBtn) el.startBtn.classList.toggle("hidden", !showStartBtn);
    if (el.topStartBtn)
      el.topStartBtn.classList.toggle("hidden", !showStartBtn);
    syncHeaderNextActions(showNextBtn, packet.hostNextAction);
    setNextButtonsBusy(state.nextSubmitting);

    var questionKey =
      nextStatus +
      ":" +
      String(question && question.index ? question.index : 0) +
      ":" +
      String(question && question.endsAt ? question.endsAt : 0);
    var isNewQuestionFrame =
      nextStatus === "question" && questionKey !== state.lastQuestionKey;
    if (isNewQuestionFrame) {
      stopLobbyMusic();
      playAnswerTrack(question || {});
      state.lastAnsweredCount = Number(packet.questionAnsweredCount || 0);
    } else if (nextStatus === "waiting") {
      stopAnswerTrack();
      startLobbyMusic();
      state.lastAnsweredCount = 0;
    } else if (nextStatus === "question_result" && prevStatus === "question") {
      stopAnswerTrack();
    }

    if (nextStatus === "finished") {
      var finalWasSeen = hasSeenFinal(packet);
      rememberSeenFinal(packet);
      clearStoredSession();
      clearCurrentRoomRoute();
      closeEndConfirmModal();
      renderFinalReason(packet);
      if (el.final) el.final.classList.remove("hidden");
      if (prevStatus !== "finished" && !finalWasSeen) {
        startFinalReveal(packet);
      } else if (!el.final || !el.final.classList.contains("is-revealing")) {
        renderFinalResult(packet);
      }
      stopAnswerTrack();
      stopLobbyMusic();
    } else if (el.final) {
      renderFinalReason(null);
      el.final.classList.add("hidden");
      el.final.classList.remove("is-revealing", "is-reveal-done");
      clearFinalRevealTimers();
      if (el.finalSuspense) {
        el.finalSuspense.classList.add("hidden");
        el.finalSuspense.textContent = "";
      }
      hideFinalFeedback();
    }

    state.lastStatus = nextStatus;
    state.lastQuestionKey = questionKey;
    state.lastResultPhaseKey = nextResultPhaseKey;
    scheduleResponsiveStageLayout();
  }

  // Text-node serialization leaves quotes intact, and this output is pasted into
  // double-quoted attributes carrying another player's nickname — an unescaped `"`
  // closes the attribute and the rest becomes live attributes on the same tag.
  function escapeHtml(text) {
    return String(text)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  function ensureQrLib() {
    return Promise.resolve(
      !!(
        window.QRCode &&
        (typeof window.QRCode.toCanvas === "function" ||
          typeof window.QRCode === "function")
      ),
    );
  }

  function buildRoomJoinUrl(pin) {
    var base = String(cfg.roomUrl || "/room").trim();
    try {
      var parsed = new URL(base, window.location.origin);
      parsed.searchParams.set("pin", String(pin || ""));
      return parsed.toString().toLowerCase();
    } catch (_) {
      return (
        window.location.origin.toLowerCase() +
        "/room?pin=" +
        encodeURIComponent(String(pin || ""))
      );
    }
  }

  function buildRoomLandingUrl() {
    var base = String(cfg.roomUrl || "/room").trim();
    try {
      return new URL(base, window.location.origin).toString().toLowerCase();
    } catch (_) {
      return window.location.origin.toLowerCase() + "/room";
    }
  }

  function subjectOptionMarkup(item) {
    var id = Number(item.id || 0);
    if (!id) return "";

    var count = Number(item.question_count || 0);
    var min = Number(item.minimum || cfg.minQuestions);
    var canPlay = !!item.can_play;
    var label = String(item.name || tr("subject_label")) + " (" + count + ")";

    if (!canPlay) {
      label += " - " + tr("subject_requires_more", { minimum: min });
    }

    return (
      '<option value="' +
      id +
      '" data-can-play="' +
      (canPlay ? "1" : "0") +
      '">' +
      escapeHtml(label) +
      "</option>"
    );
  }

  var subjectSearchTimer = null;
  var subjectSearchToken = 0;

  async function loadSubjects(search) {
    if (!cfg.isAuthenticated || !el.hostSubject) return;

    var term = String(search == null ? "" : search).trim();
    // Out-of-order responses must not overwrite a newer search.
    var token = ++subjectSearchToken;

    // A narrowed list must never drop the set the host already picked, so the
    // current selection is carried over even when it falls outside the results.
    var selectedId = Math.max(
      0,
      Number(
        (el.hostSubject && el.hostSubject.value) ||
          state.hostSubjectId ||
          cfg.prefillSubjectId ||
          0,
      ),
    );
    var selectedOption = selectedId
      ? el.hostSubject.querySelector('option[value="' + selectedId + '"]')
      : null;
    var selectedMarkup = selectedOption ? selectedOption.outerHTML : "";

    try {
      var url = new URL(
        String(cfg.subjectsUrl || "/api/online-quiz/subjects"),
        window.location.origin,
      );
      if (term !== "") url.searchParams.set("q", term);

      var res = await fetch(url.toString(), {
        credentials: "same-origin",
        cache: "no-store",
      });
      var data = await res.json().catch(function () {
        return {};
      });

      if (token !== subjectSearchToken) return;

      var items = Array.isArray(data.data) ? data.data : [];
      var options = [
        '<option value="">' + escapeHtml(tr("subject_select")) + "</option>",
      ];
      var hasSelected = false;

      items.forEach(function (item) {
        if (Number(item.id || 0) === selectedId) hasSelected = true;
        var markup = subjectOptionMarkup(item);
        if (markup) options.push(markup);
      });

      if (selectedId > 0 && !hasSelected && selectedMarkup) {
        options.push(selectedMarkup);
      }

      el.hostSubject.innerHTML = options.join("");
      if (selectedId > 0) el.hostSubject.value = String(selectedId);

      if (el.hostSubjectHint) {
        var truncated = !!(data.meta && data.meta.truncated);
        el.hostSubjectHint.textContent = truncated
          ? tr("subject_search_hint", {
              limit: Number((data.meta && data.meta.limit) || 0),
            })
          : "";
        el.hostSubjectHint.hidden = !truncated;
      }
    } catch (_) {}
  }

  function bindSubjectSearch() {
    if (!el.hostSubjectSearch) return;

    el.hostSubjectSearch.addEventListener("input", function () {
      var term = el.hostSubjectSearch.value;
      window.clearTimeout(subjectSearchTimer);
      subjectSearchTimer = window.setTimeout(function () {
        loadSubjects(term);
      }, 250);
    });
  }

  function bindAvatarPicker() {
    if (!el.avatarGrid) return;
    renderAvatarPicker();
    el.avatarGrid.addEventListener("click", function (event) {
      var btn = event.target.closest("[data-avatar]");
      if (!btn) return;
      state.selectedAvatar = normalizeAvatarCode(
        btn.getAttribute("data-avatar") || "rocket",
      );
      Array.prototype.forEach.call(
        el.avatarGrid.querySelectorAll("[data-avatar]"),
        function (node) {
          node.classList.toggle("is-active", node === btn);
        },
      );
    });
  }

  async function executeHostRoomCreate(request, alertNode) {
    if (!request || typeof request !== "object") return;
    state.hostSubjectId = Math.max(0, Number(request.subjectId || 0));
    if (el.hostSubject && state.hostSubjectId > 0) {
      el.hostSubject.value = String(state.hostSubjectId);
    }
    state.joining = true;
    setHostCreateBusy(true);
    try {
      var createPayload = {
        subjectId: request.subjectId,
        hostName: request.hostName,
      };
      if (request.createAttemptId) {
        createPayload.createAttemptId = String(request.createAttemptId);
        createPayload.createAttemptReplay = !!request.createAttemptReplay;
      }
      var res = await emitAck("quiz:host:create", createPayload);
      if (!res || !res.ok) {
        var attemptState = String(res && res.attempt ? res.attempt : "");
        if (attemptState === "ended" || attemptState === "superseded" || attemptState === "unknown" || attemptState === "rejected" || attemptState === "uncertain" || attemptState === "mismatch") {
          clearCreateAttempt();
        }
        showAlert(
          alertNode || el.lobbyAlert,
          String((res && res.error) || tr("room_open_failed")),
          "error",
        );
        return;
      }
      state.role = "host";
      state.pin = String(res.pin || "");
      state.participantId = String(res.participantId || "");
      state.reconnectToken = String(res.reconnectToken || "");
      state.hostSubjectId = Math.max(
        0,
        Number(
          (res.state && res.state.subjectId) || request.subjectId || state.hostSubjectId || 0,
        ),
      );
      if (el.hostSubject && state.hostSubjectId > 0) {
        el.hostSubject.value = String(state.hostSubjectId);
      }
      saveSession();
      clearCreateAttempt();
      applyRoomState(res.state || {});
      showAlert(el.roomAlert, tr("room_opened"), "success");
    } catch (_) {
      showAlert(alertNode || el.lobbyAlert, tr("room_open_failed"), "error");
    } finally {
      state.joining = false;
      setHostCreateBusy(false);
    }
  }

  async function handleCreateRoom() {
    showAlert(el.lobbyAlert, "", "error");
    if (state.joining) return;
    var request = readHostRoomRequest(el.lobbyAlert);
    if (!request) return;
    openCreateConfirm(request, el.lobbyAlert);
  }

  async function handleReplayRoom() {
    showAlert(el.roomAlert, "", "error");
    if (state.joining || state.role !== "host") return;
    stopAllGameAudio();
    var request = readHostRoomRequest(el.roomAlert, true);
    if (!request) return;
    openCreateConfirm(request, el.roomAlert);
  }

  function openCreateConfirm(request, alertNode) {
    if (holdForSeatReturn("")) return;
    state.pendingCreate = { request: request, alertNode: alertNode };
    if (!el.createConfirmModal) {
      confirmPendingCreate();
      return;
    }
    openModal(el.createConfirmModal, { focusSelector: "#oqCreateConfirmAccept" });
  }

  async function confirmPendingCreate() {
    var pending = state.pendingCreate;
    state.pendingCreate = null;
    closeModal(el.createConfirmModal);
    if (!pending || !pending.request) return;
    if (holdForSeatReturn("")) return;
    var attemptId = newCreateAttemptId();
    writeCreateAttempt({
      id: attemptId,
      subjectId: Number(pending.request.subjectId || 0),
      accountId: Number(cfg.userId || 0),
      createdAt: Date.now(),
      submitted: true,
    });
    pending.request.createAttemptId = attemptId;
    pending.request.createAttemptReplay = false;
    await executeHostRoomCreate(pending.request, pending.alertNode);
  }

  async function handleJoinRoom() {
    showAlert(el.lobbyAlert, "", "error");
    if (state.joining) return;
    var pin = sanitizePin(el.joinPin ? el.joinPin.value : "");
    if (pin.length !== 6) {
      showAlert(el.lobbyAlert, tr("pin_length_error"), "error");
      return;
    }
    if (holdForSeatReturn(pin)) return;
    if (state.pinVerified !== pin) {
      showAlert(el.lobbyAlert, tr("pin_verify_first"), "error");
      showJoinStep(1);
      if (el.joinPin) el.joinPin.focus();
      return;
    }
    var validatedName = syncJoinNameValidation(true);
    if (!validatedName.ok) {
      showAlert(el.lobbyAlert, validatedName.error, "error");
      if (el.playerName) el.playerName.focus();
      return;
    }
    var name = validatedName.value;
    clearSeatRetry();
    state.joining = true;
    if (el.joinRoomBtn) el.joinRoomBtn.disabled = true;
    try {
      var res = await emitAck("quiz:player:join", {
        pin: pin,
        nickname: name,
        avatar: state.selectedAvatar,
      });
      if (!res || !res.ok) {
        var joinError = String((res && res.error) || tr("room_join_failed"));
        if (
          joinError.indexOf("Room") !== -1 ||
          joinError.indexOf("PIN") !== -1 ||
          joinError.toLowerCase().indexOf("boshlangan") !== -1
        ) {
          clearVerifiedPin();
          showJoinStep(1);
        }
        showAlert(
          el.lobbyAlert,
          joinError,
          "error",
        );
        return;
      }
      state.role = "player";
      state.pin = String(res.pin || pin);
      state.participantId = String(res.participantId || "");
      state.reconnectToken = String(res.reconnectToken || "");
      saveSession();
      applyRoomState(res.state || {});
      showAlert(el.roomAlert, tr("room_joined"), "success");
    } catch (_) {
      showAlert(el.lobbyAlert, tr("room_join_failed"), "error");
    } finally {
      state.joining = false;
      if (el.joinRoomBtn) el.joinRoomBtn.disabled = false;
    }
  }

  async function tryReconnectStored() {
    var saved = loadSession();
    if (!saved || !state.socket || !state.socket.connected) return false;
    if (!canRestoreRoleOnCurrentPage(saved.role)) return false;
    var turn = state.seatRetryTurn;
    if (String(saved.role || "") === "player") {
      var requestedPin = sanitizePin(String(cfg.joinPin || ""));
      var savedPin = sanitizePin(String(saved.pin || ""));
      if (requestedPin && requestedPin !== savedPin) return false;
    }
    try {
      var res;
      try {
        res = await emitAck("quiz:reconnect", saved, 9000);
      } catch (_) {
        return scheduleSeatRetry(turn);
      }
      if (!res || !res.ok) {
        var refusal = String((res && res.error) || "");
        if (isSeatGone(refusal)) clearSession();
        return isTemporaryRefusal(refusal) && scheduleSeatRetry(turn);
      }
      if (!res.state || !String(res.state.status || "").trim()) {
        clearSession();
        return false;
      }
      state.role = String(res.role || saved.role || "guest");
      state.pin = String(res.pin || saved.pin || "");
      state.participantId = String(saved.participantId || "");
      state.reconnectToken = String(saved.reconnectToken || "");
      applyRoomState(res.state || {});
      return true;
    } catch (_) {
      clearSession();
      return false;
    }
  }

  async function tryRestoreHostFromQuery() {
    if (!state.socket || !state.socket.connected) return false;
    if (pageRoleMode() !== "host" || !cfg.isAuthenticated) return false;
    var pin = sanitizePin(String(cfg.joinPin || ""));
    if (pin.length !== 6) return false;
    var turn = state.seatRetryTurn;
    try {
      var res = await emitAck("quiz:host:restore", { pin: pin }, 9000);
      if (!res || !res.ok) {
        if (isTemporaryRefusal(String((res && res.error) || ""))) scheduleSeatRetry(turn);
        return false;
      }
      if (!res.state || !String(res.state.status || "").trim()) return false;
      state.role = "host";
      state.pin = String(res.pin || pin);
      state.participantId = String(res.participantId || "");
      state.reconnectToken = String(res.reconnectToken || "");
      saveSession();
      applyRoomState(res.state || {});
      return true;
    } catch (_) {
      return false;
    }
  }

  async function leaveRoom() {
    try {
      if (state.socket && state.socket.connected) {
        await emitAck("quiz:room:leave", { pin: state.pin }, 6000);
      }
    } catch (_) {}
    stopAllGameAudio();
    resetCurrentRoute();
    clearSession();
    switchToLobby();
  }

  async function drawQrCode(content, canvasNode, legacyRoot, size) {
    await ensureQrLib();
    var text = String(content || "").trim();
    var width = Number(size || 240);
    var canCanvas = window.QRCode && typeof window.QRCode.toCanvas === "function";
    var canLegacy = typeof window.QRCode === "function";

    if (legacyRoot) {
      legacyRoot.classList.add("hidden");
      legacyRoot.innerHTML = "";
    }
    if (canvasNode) {
      canvasNode.classList.remove("hidden");
      canvasNode.width = width;
      canvasNode.height = width;
    }

    if (canCanvas && canvasNode) {
      await new Promise(function (resolve, reject) {
        window.QRCode.toCanvas(
          canvasNode,
          text,
          {
            width: width,
            margin: 2,
            color: { dark: "#111827", light: "#ffffff" },
          },
          function (err) {
            if (err) {
              reject(err);
              return;
            }
            resolve(true);
          },
        );
      });
      return;
    }

    if (canLegacy && legacyRoot) {
      if (canvasNode) canvasNode.classList.add("hidden");
      legacyRoot.classList.remove("hidden");
      var qrOpts = {
        text: text,
        width: width,
        height: width,
        colorDark: "#111827",
        colorLight: "#ffffff",
      };
      if (window.QRCode.CorrectLevel && window.QRCode.CorrectLevel.H) {
        qrOpts.correctLevel = window.QRCode.CorrectLevel.H;
      }
      new window.QRCode(legacyRoot, qrOpts);
      return;
    }

    throw new Error(tr("qr_api_missing"));
  }

  function renderWaitingQr() {
    if (!state.pin || !el.waitingQrWrap) return;
    drawQrCode(
      buildRoomJoinUrl(state.pin),
      el.waitingQrCanvas,
      el.waitingQrLegacy,
      220,
    ).catch(function () {});
  }

  async function renderQrModal() {
    if (!state.pin) return;
    var joinUrl = buildRoomJoinUrl(state.pin);
    if (el.joinLink) el.joinLink.value = joinUrl;

    try {
      await drawQrCode(joinUrl, el.qrCanvas, el.qrLegacy, 300);
    } catch (err) {
      showAlert(
        el.roomAlert,
        String(err && err.message ? err.message : tr("qr_library_load_failed")),
        "error",
      );
      return;
    }

    openModal(el.qrModal, { focusSelector: '#oqQrModal [data-close-qr]' });
  }

  function closeQrModal() {
    closeModal(el.qrModal);
  }

  function setModalScrollLock(isLocked) {
    document.documentElement.classList.toggle("oq-modal-lock", !!isLocked);
    document.body.classList.toggle("oq-modal-lock", !!isLocked);
  }

  function openSettingsModal() {
    if (!el.settingsModal) return;
    hideAlert(el.settingsAlert);
    initSettingsDraft();
    applySettingsDraftUi();
    var isHost = state.role === "host";
    if (el.settingsSaveBtn) {
      el.settingsSaveBtn.classList.toggle("hidden", !isHost);
    }
    if (el.showQuestionsToggle) {
      var row = el.showQuestionsToggle.closest(".oq-setting-row");
      if (row) row.classList.toggle("hidden", !isHost);
    }
    if (el.settingsThemeSection) {
      el.settingsThemeSection.classList.toggle("hidden", !isHost);
    }
    if (el.settingsCancelBtn) {
      el.settingsCancelBtn.textContent = isHost
        ? tr("action_cancel")
        : tr("toast_close");
    }
    openModal(el.settingsModal, { focusSelector: "#oqSettingsCloseBtn" });
  }

  function roomDraftIsDirty() {
    if (!state.settingsDraft || state.role !== "host") return false;
    if (!!state.settingsDraft.showQuestionsOnDevices !== !!state.roomSettings.showQuestionsOnDevices) return true;
    return roomThemeSettingsKey(state.settingsDraft.theme) !== roomThemeSettingsKey(state.roomTheme);
  }

  function closeSettingsModal() {
    hideAlert(el.settingsAlert);
    closeModal(el.settingsModal);
    closeModal(el.settingsDiscardModal);
    state.settingsDraft = null;
  }

  function requestSettingsClose() {
    if (roomDraftIsDirty() && el.settingsDiscardModal) {
      openModal(el.settingsDiscardModal, { focusSelector: "#oqSettingsDiscardContinue" });
      return;
    }
    closeSettingsModal();
  }

  async function saveSettingsModal() {
    if (!state.settingsDraft) {
      closeSettingsModal();
      return;
    }
    if (state.role !== "host") {
      closeSettingsModal();
      return;
    }

    var prevShow = !!state.roomSettings.showQuestionsOnDevices;
    var nextShow = !!state.settingsDraft.showQuestionsOnDevices;
    var prevThemeKey = roomThemeSettingsKey(state.roomTheme);
    var nextThemeKey = roomThemeSettingsKey(state.settingsDraft.theme);
    var roomSettingSaved = true;
    var shouldUpdateRoom = prevShow !== nextShow || prevThemeKey !== nextThemeKey;
    if (shouldUpdateRoom && state.role === "host") {
      roomSettingSaved = await updateRoomSettings({
        showQuestionsOnDevices: nextShow,
        theme: roomThemePayload(state.settingsDraft.theme),
      });
      if (!roomSettingSaved) {
        showAlert(
          el.settingsAlert,
          tr("settings_device_visibility_failed"),
          "error",
          true,
        );
        return;
      }
    }

    if (shouldUpdateRoom && roomSettingSaved) {
      showAlert(el.roomAlert, tr("settings_saved"), "success");
    }
    closeSettingsModal();
  }

  function setEndConfirmBusy(isBusy) {
    state.endingInProgress = !!isBusy;
    if (!el.endConfirmYesBtn) return;
    el.endConfirmYesBtn.disabled = !!isBusy;
    el.endConfirmYesBtn.textContent = isBusy
      ? tr("ending_in_progress")
      : tr("action_confirm");
  }

  function openEndConfirmModal() {
    openModal(el.endConfirmModal, { focusSelector: "#oqEndConfirmCloseBtn" });
  }

  function closeEndConfirmModal() {
    closeModal(el.endConfirmModal);
    setEndConfirmBusy(false);
  }

  async function confirmHostEnd() {
    if (state.role !== "host") return;
    if (state.endingInProgress) return;
    setEndConfirmBusy(true);
    try {
      var res = await emitAck("quiz:host:end", { pin: state.pin }, 10000);
      if (!res || !res.ok) {
        var msg =
          String(res && res.error ? res.error : "").trim() ||
          tr("finish_failed");
        if (isMissingRoomError(msg)) {
          closeEndConfirmModal();
          redirectToHomeAfterRoomLoss();
          return;
        }
        showAlert(el.roomAlert, msg, "error");
        setEndConfirmBusy(false);
        return;
      }
      closeEndConfirmModal();
      setEndConfirmBusy(false);
    } catch (_) {
      showAlert(el.roomAlert, tr("finish_failed"), "error");
      setEndConfirmBusy(false);
    }
  }

  function openKickConfirmModal(participantId, participantName) {
    var targetId = String(participantId || "").trim();
    if (!targetId) return;
    state.pendingKickParticipantId = targetId;
    state.pendingKickParticipantName = String(participantName || "").trim();
    state.kickSubmitting = false;
    if (el.kickConfirmYesBtn) {
      el.kickConfirmYesBtn.disabled = false;
      el.kickConfirmYesBtn.textContent = tr("kick_confirm_action");
    }
    if (el.kickConfirmText) {
      el.kickConfirmText.textContent = state.pendingKickParticipantName
        ? tr("kick_confirm_named", { name: state.pendingKickParticipantName })
        : tr("kick_confirm");
    }
    openModal(el.kickConfirmModal, {
      focusSelector: "#oqKickConfirmCloseBtn",
    });
  }

  function closeKickConfirmModal() {
    closeModal(el.kickConfirmModal);
    state.pendingKickParticipantId = "";
    state.pendingKickParticipantName = "";
    state.kickSubmitting = false;
  }

  async function confirmHostKick() {
    if (state.role !== "host" || state.kickSubmitting) return;
    var target = String(state.pendingKickParticipantId || "").trim();
    if (!target) {
      closeKickConfirmModal();
      return;
    }
    state.kickSubmitting = true;
    if (el.kickConfirmYesBtn) el.kickConfirmYesBtn.disabled = true;
    try {
      var res = await emitAck(
        "quiz:host:kick",
        { pin: state.pin, participantId: target },
        10000,
      );
      if (!res || !res.ok) {
        showAlert(
          el.roomAlert,
          String((res && res.error) || tr("kick_failed")),
          "error",
        );
        state.kickSubmitting = false;
        if (el.kickConfirmYesBtn) el.kickConfirmYesBtn.disabled = false;
        return;
      }
      closeKickConfirmModal();
    } catch (_) {
      showAlert(el.roomAlert, tr("kick_failed"), "error");
      state.kickSubmitting = false;
      if (el.kickConfirmYesBtn) el.kickConfirmYesBtn.disabled = false;
    }
  }

  async function updateWaitingAvatar(nextAvatar) {
    if (state.role !== "player") return;
    if (String(state.currentStatus || "") !== "waiting") return;
    if (state.avatarUpdateSubmitting) return;
    var safeAvatar = normalizeAvatarCode(nextAvatar);
    state.selectedAvatar = safeAvatar;
    state.waitingAvatarPickerOpen = true;
    renderWaitingParticipants(state.lastRenderedPlayers, true);
    state.avatarUpdateSubmitting = true;
    try {
      var res = await emitAck(
        "quiz:player:update-profile",
        { pin: state.pin, avatar: safeAvatar },
        8000,
      );
      if (!res || !res.ok) {
        showAlert(
          el.roomAlert,
          String((res && res.error) || tr("avatar_update_failed")),
          "error",
        );
      } else {
        state.waitingAvatarPickerOpen = false;
        renderWaitingParticipants(state.lastRenderedPlayers, true);
        closeWaitingAvatarModal();
      }
    } catch (_) {
      showAlert(el.roomAlert, tr("avatar_update_failed"), "error");
    } finally {
      state.avatarUpdateSubmitting = false;
    }
  }

  async function updateRoomSettings(payload) {
    if (state.role !== "host") return false;
    try {
      var res = await emitAck(
        "quiz:host:settings",
        Object.assign({ pin: state.pin }, payload || {}),
        8000,
      );
      if (!res || !res.ok) return false;
      state.roomSettings.showQuestionsOnDevices = !!res.showQuestionsOnDevices;
      state.roomTheme =
        res.roomTheme && typeof res.roomTheme === "object"
          ? res.roomTheme
          : state.roomTheme;
      applyRoomTheme(state.roomTheme);
      if (el.showQuestionsToggle) {
        el.showQuestionsToggle.checked =
          !!state.roomSettings.showQuestionsOnDevices;
      }
      if (state.settingsDraft) {
        state.settingsDraft.theme = resolveThemeDraft(state.roomTheme);
      }
      return true;
    } catch (_) {
      return false;
    }
  }

  function syncMediaButtons(packet, question) {
    var isVisible = !!(packet && packet.mediaVisible);
    var status = String((packet && packet.status) || state.currentStatus || "");
    var packetQuestion =
      packet && packet.question && typeof packet.question === "object"
        ? packet.question
        : null;
    var currentQuestion =
      question && typeof question === "object" ? question : packetQuestion;
    var hasQuestionMedia = !!(
      currentQuestion && String(currentQuestion.imageUrl || "").trim()
    );
    var canOpenModal =
      state.role === "host" && status === "question_result" && hasQuestionMedia;
    var canToggle =
      !!(packet && packet.hostCanToggleMedia) ||
      (state.role === "host" && status === "question" && hasQuestionMedia);
    var shouldShow = canOpenModal || canToggle;
    var label =
      status === "question_result"
        ? tr("media_show")
        : isVisible
          ? tr("media_hide")
          : tr("media_show");
    [el.mediaBtn, el.topMediaBtn].forEach(function (btn) {
      if (!btn) return;
      btn.classList.toggle("hidden", !shouldShow);
      btn.disabled = !shouldShow;
      if (shouldShow) {
        syncButtonLabel(btn, label, "media");
      }
    });
  }

  async function toggleQuestionMedia() {
    if (state.role !== "host") return;
    if (
      String(state.currentStatus || "") === "question_result" &&
      ((el.questionMedia &&
        String(el.questionMedia.getAttribute("src") || "").trim()) ||
        (el.questionMediaWrap &&
          String(el.questionMediaWrap.getAttribute("data-media-src") || "").trim()))
    ) {
      openQuestionMediaModal();
      return;
    }
    try {
      var res = await emitAck(
        "quiz:host:media-toggle",
        { pin: state.pin },
        8000,
      );
      if (!res || !res.ok) {
        showAlert(el.roomAlert, tr("media_toggle_failed"), "error");
      }
    } catch (_) {
      showAlert(el.roomAlert, tr("media_toggle_failed"), "error");
    }
  }

  async function copyPin() {
    var pin = String(state.pin || "").trim();
    if (!pin) return;
    try {
      await navigator.clipboard.writeText(buildRoomJoinUrl(pin));
      showAlert(el.roomAlert, tr("pin_copied"), "success");
    } catch (_) {}
    if (typeof window !== "undefined" && window.getSelection) {
      var selection = window.getSelection();
      if (selection && selection.removeAllRanges) selection.removeAllRanges();
    }
  }

  function markQrCopySuccess() {
    if (!el.qrCopyBtn) return;
    el.qrCopyBtn.classList.add("is-copied");
    el.qrCopyBtn.innerHTML = icon("copied");
    window.setTimeout(function () {
      if (!el.qrCopyBtn) return;
      el.qrCopyBtn.classList.remove("is-copied");
      el.qrCopyBtn.innerHTML = icon("copy");
    }, 2000);
  }

  async function copyJoinLink() {
    var text = String(el.joinLink && el.joinLink.value ? el.joinLink.value : "").trim();
    if (!text) return;

    try {
      if (navigator.clipboard && typeof navigator.clipboard.writeText === "function") {
        await navigator.clipboard.writeText(text);
      } else if (el.joinLink) {
        el.joinLink.focus();
        el.joinLink.select();
        document.execCommand("copy");
      }
    } catch (_) {
      // Keep the same UI feedback even when clipboard fallback throws.
    }

    markQrCopySuccess();
  }

  function bindCopyablePin(node) {
    if (!node) return;
    node.setAttribute("role", "button");
    node.setAttribute("tabindex", "0");
    node.addEventListener("mousedown", function (event) {
      event.preventDefault();
      if (typeof window !== "undefined" && window.getSelection) {
        var selection = window.getSelection();
        if (selection && selection.removeAllRanges) selection.removeAllRanges();
      }
    });
    node.addEventListener("selectstart", function (event) {
      event.preventDefault();
    });
    node.addEventListener("click", function (event) {
      event.preventDefault();
      copyPin();
    });
    node.addEventListener("keydown", function (event) {
      if (event.key !== "Enter" && event.key !== " ") return;
      event.preventDefault();
      copyPin();
    });
  }

  function answerRequestPayload(questionIndex, optionIndex) {
    var payload = { optionIndex: Number(optionIndex || 0) };
    var index = Number(questionIndex || 0);
    if (index > 0) payload.questionIndex = index;
    return payload;
  }

  function hostNextRequestPayload(pin, questionIndex, expectedAction) {
    var payload = { pin: String(pin || "") };
    var index = Number(questionIndex || 0);
    var action = String(expectedAction || "");
    if (index > 0 && action) {
      payload.questionIndex = index;
      payload.expectedAction = action;
    }
    return payload;
  }

  var CREATE_ATTEMPT_ID = /^[A-Za-z0-9_-]{16,80}$/;

  function newCreateAttemptId() {
    if (window.crypto && typeof window.crypto.randomUUID === "function") {
      return window.crypto.randomUUID();
    }
    return (
      "oq" +
      Date.now().toString(36) +
      Math.random().toString(36).slice(2, 12) +
      "attempt"
    );
  }

  function readCreateAttempt() {
    try {
      var raw = window.sessionStorage.getItem("edugames.oq.createAttempt");
      if (!raw) return null;
      var parsed = JSON.parse(raw);
      if (!parsed || typeof parsed !== "object") return null;
      if (!CREATE_ATTEMPT_ID.test(String(parsed.id || ""))) return null;
      return parsed;
    } catch (_) {
      return null;
    }
  }

  function writeCreateAttempt(marker) {
    try {
      window.sessionStorage.setItem("edugames.oq.createAttempt", JSON.stringify(marker));
    } catch (_) {}
  }

  function clearCreateAttempt() {
    try {
      window.sessionStorage.removeItem("edugames.oq.createAttempt");
    } catch (_) {}
  }

  var CREATE_ATTEMPT_TTL_MS = 10 * 60 * 1000;

  function pendingCreateAttempt() {
    var marker = readCreateAttempt();
    if (!marker) return null;
    var createdAt = Number(marker.createdAt || 0);
    if (!createdAt || Date.now() - createdAt > CREATE_ATTEMPT_TTL_MS) {
      clearCreateAttempt();
      return null;
    }
    var accountId = Number(marker.accountId || 0);
    var userId = Number(cfg.userId || 0);
    if (accountId > 0 && userId > 0 && accountId !== userId) {
      clearCreateAttempt();
      return null;
    }
    if (accountId === 0 && userId > 0) {
      marker.accountId = userId;
      writeCreateAttempt(marker);
    }
    return marker;
  }

  function markPendingOption(index) {
    if (!el.options) return;
    Array.prototype.forEach.call(el.options.querySelectorAll(".oq-option"), function (btn) {
      var optionIndex = Number(btn.getAttribute("data-option") || 0);
      var selected = optionIndex === Number(index);
      btn.classList.toggle("is-selected", selected);
      btn.disabled = true;
    });
  }

  function releasePendingOptions(selectedIndex) {
    if (!el.options) return;
    Array.prototype.forEach.call(el.options.querySelectorAll(".oq-option"), function (btn) {
      if (btn.classList.contains("hidden")) return;
      var optionIndex = Number(btn.getAttribute("data-option") || 0);
      if (selectedIndex == null || optionIndex === Number(selectedIndex)) {
        btn.classList.remove("is-selected");
      }
      btn.disabled = false;
    });
  }

  function questionStillOpen(questionIndex) {
    return (
      state.currentStatus === "question" &&
      Number(state.questionIndex) === Number(questionIndex) &&
      Number(state.myAnswerIndex) < 0
    );
  }

  async function submitAnswer(index) {
    if (state.role !== "player") return;
    if (state.pendingAnswer) return;
    if (state.currentStatus !== "question" || !state.canAnswer) return;
    var questionIndex = Number(state.questionIndex || 0);
    if (questionIndex <= 0) return;
    var optionIndex = Number(index || 0);
    var token = Date.now();
    state.pendingAnswer = {
      questionIndex: questionIndex,
      optionIndex: optionIndex,
      pin: state.pin,
      token: token,
      uncertain: false,
    };
    markPendingOption(optionIndex);
    showAnswerStatus(tr("answer_pending"));
    if (!state.socket || !state.socket.connected) {
      state.pendingAnswer.uncertain = true;
      showAnswerOutcome(tr("answer_not_saved"), true);
      return;
    }
    try {
      var res = await emitAck("quiz:player:answer", answerRequestPayload(questionIndex, optionIndex));
      if (!state.pendingAnswer || state.pendingAnswer.token !== token) return;
      if (state.questionIndex !== questionIndex || state.currentStatus !== "question") {
        state.pendingAnswer = null;
        return;
      }
      if (!res || !res.ok) {
        state.pendingAnswer = null;
        var stillOpen = questionStillOpen(questionIndex);
        if (stillOpen) {
          state.canAnswer = true;
          releasePendingOptions(optionIndex);
        }
        showAnswerOutcome(String((res && res.error) || tr("answer_not_saved")), false);
        return;
      }
      showAnswerStatus(tr("answer_accepted"));
      if (res.duplicate) state.pendingAnswer = null;
    } catch (err) {
      if (!state.pendingAnswer || state.pendingAnswer.token !== token) return;
      state.pendingAnswer.uncertain = true;
      var timedOut = String(err && err.message ? err.message : "") === tr("server_timeout");
      showAnswerOutcome(timedOut ? tr("answer_timeout") : tr("answer_not_saved"), true);
    }
  }

  function showAnswerStatus(title) {
    if (!el.answerWait) return;
    el.answerWait.classList.remove("hidden");
    if (el.answerWaitTitle) el.answerWaitTitle.textContent = String(title || "");
    if (el.answerWaitText) el.answerWaitText.textContent = "";
  }

  function clearAnswerRetryAlert() {
    if (!el.roomAlert || !el.roomAlert.querySelector) return;
    if (!el.roomAlert.querySelector("[data-answer-retry]")) return;
    hideAlert(el.roomAlert);
  }

  function showAnswerOutcome(message, canRetry) {
    showAlert(el.roomAlert, message, "error", !!canRetry);
    if (!canRetry || !el.roomAlert) return;
    var body = el.roomAlert.querySelector ? el.roomAlert.querySelector(".oq-toast-body") : null;
    if (!body || body.querySelector("[data-answer-retry]")) return;
    var button = document.createElement("button");
    button.type = "button";
    button.className = "oq-btn oq-btn-secondary oq-toast-action";
    button.setAttribute("data-answer-retry", "");
    button.innerHTML = icon("pin-checking") + "<span>" + escapeHtml(tr("answer_retry")) + "</span>";
    button.addEventListener("click", function () {
      retryPendingAnswer();
    });
    body.appendChild(button);
  }

  async function retryPendingAnswer() {
    var pending = state.pendingAnswer;
    if (!pending || !pending.uncertain) return;
    if (!state.socket || !state.socket.connected) return;
    if (state.currentStatus !== "question" || state.myAnswerIndex !== -1) return;
    if (Number(state.questionIndex) !== Number(pending.questionIndex)) return;
    if (!state.canAnswer && state.myAnswerIndex !== -1) return;
    var optionIndex = pending.optionIndex;
    state.pendingAnswer = null;
    state.canAnswer = true;
    await submitAnswer(optionIndex);
  }

  async function hostStart() {
    try {
      var res = await emitAck("quiz:host:start", { pin: state.pin }, 10000);
      if (!res || !res.ok) {
        showAlert(
          el.roomAlert,
          String(res && res.error ? res.error : tr("start_failed")),
          "error",
        );
      }
    } catch (_) {
      showAlert(el.roomAlert, tr("start_failed"), "error");
    }
  }

  async function hostNext() {
    if (state.role !== "host") return;
    if (!String(state.pin || "").trim()) {
      showAlert(el.roomAlert, tr("room_data_missing"), "error");
      return;
    }
    if (state.nextSubmitting) return;
    var phaseToken = state.phaseToken;
    var questionIndex = Number(state.questionIndex || 0);
    var expectedAction = String(state.hostNextAction || "");
    setNextButtonsBusy(true);
    try {
      var res = await emitAck(
        "quiz:host:next",
        hostNextRequestPayload(state.pin, questionIndex, expectedAction),
        10000,
      );
      if (state.phaseToken !== phaseToken) return;
      if (!res || !res.ok) {
        setNextButtonsBusy(false);
        if (res && res.state) applyRoomState(res.state);
        showAlert(
          el.roomAlert,
          String(res && res.error ? res.error : tr("next_failed")),
          "error",
        );
      }
    } catch (_) {
      setNextButtonsBusy(false);
      showAlert(el.roomAlert, tr("host_next_unknown"), "error");
      try {
        var restored = await emitAck("quiz:host:restore", { pin: state.pin }, 9000);
        if (restored && restored.ok && restored.state && state.phaseToken === phaseToken) {
          applyRoomState(restored.state);
        }
      } catch (_) {}
    }
  }

  async function hostEnd() {
    if (state.role !== "host") {
      showAlert(el.roomAlert, tr("host_only_finish"), "error");
      return;
    }
    if (state.lastStatus === "finished") return;
    if (!String(state.pin || "").trim()) {
      redirectToHomeAfterRoomLoss();
      return;
    }
    if (el.endConfirmText) {
      el.endConfirmText.textContent =
        state.currentStatus === "waiting"
          ? tr("end_confirm_waiting")
          : tr("end_confirm_running");
    }
    setEndConfirmBusy(false);
    openEndConfirmModal();
  }

  function hostKickPlayer(participantId, participantName) {
    if (state.role !== "host") return;
    var target = String(participantId || "").trim();
    if (!target) return;
    openKickConfirmModal(target, participantName);
  }

  async function startScanner() {
    if (!el.scanPanel || !el.scanVideo) return;
    if (state.scanner.running) return;

    if (
      !("mediaDevices" in navigator) ||
      !navigator.mediaDevices.getUserMedia
    ) {
      showAlert(
        el.lobbyAlert,
        tr("camera_unsupported"),
        "error",
      );
      return;
    }

    if (!("BarcodeDetector" in window)) {
      showAlert(
        el.lobbyAlert,
        tr("scanner_unsupported"),
        "error",
      );
      return;
    }

    try {
      state.scanner.detector = new window.BarcodeDetector({
        formats: ["qr_code"],
      });
    } catch (_) {
      showAlert(el.lobbyAlert, tr("scanner_start_failed"), "error");
      return;
    }

    try {
      state.scanner.stream = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: "environment" },
        audio: false,
      });
      el.scanVideo.srcObject = state.scanner.stream;
      await el.scanVideo.play().catch(function () {});
      state.scanner.running = true;
      el.scanPanel.classList.remove("hidden");
      if (el.scanStatus)
        el.scanStatus.textContent = tr("scanner_hold_qr");
      scanLoop();
    } catch (err) {
      showAlert(el.lobbyAlert, tr("camera_permission_denied"), "error");
    }
  }

  function stopScanner() {
    state.scanner.running = false;
    if (state.scanner.rafId) {
      cancelAnimationFrame(state.scanner.rafId);
      state.scanner.rafId = 0;
    }
    if (state.scanner.stream) {
      state.scanner.stream.getTracks().forEach(function (track) {
        try {
          track.stop();
        } catch (_) {}
      });
      state.scanner.stream = null;
    }
    if (el.scanVideo) {
      try {
        el.scanVideo.pause();
      } catch (_) {}
      el.scanVideo.srcObject = null;
    }
    if (el.scanPanel) el.scanPanel.classList.add("hidden");
  }

  async function scanLoop() {
    if (!state.scanner.running || !el.scanVideo || !state.scanner.detector)
      return;
    try {
      var barcodes = await state.scanner.detector.detect(el.scanVideo);
      if (Array.isArray(barcodes) && barcodes.length > 0) {
        var rawValue = String(barcodes[0].rawValue || "");
        var pin = extractPinFromText(rawValue);
        if (pin) {
          if (el.joinPin) el.joinPin.value = pin;
          if (el.scanStatus) {
            el.scanStatus.textContent = tr("pin_found", { pin: pin });
          }
          stopScanner();
          showAlert(el.lobbyAlert, tr("scanner_pin_checking"), "info");
          handlePinNext();
          return;
        }
      }
    } catch (_) {}
    state.scanner.rafId = requestAnimationFrame(scanLoop);
  }

  function extractPinFromText(text) {
    var raw = String(text || "").trim();
    if (!raw) return "";
    var direct = sanitizePin(raw);
    if (direct.length === 6) return direct;

    try {
      var url = new URL(raw, window.location.origin);
      var fromParam = sanitizePin(url.searchParams.get("pin") || "");
      if (fromParam.length === 6) return fromParam;
      var match = url.pathname.match(/(\d{6})/);
      if (match) return String(match[1]);
    } catch (_) {}

    var any = raw.match(/(\d{6})/);
    return any ? String(any[1]) : "";
  }

  function showJoinStep(step) {
    var hero = document.querySelector(".oq-hero");
    if (hero) hero.classList.toggle("is-join-confirmed", step === 2);
    if (el.joinStep1) el.joinStep1.classList.toggle("hidden", step !== 1);
    if (el.joinStep2) el.joinStep2.classList.toggle("hidden", step !== 2);
    if (step !== 2) {
      clearJoinNameValidation();
      return;
    }
    if (el.playerName) el.playerName.focus();
  }

  function setPinNextBusy(isBusy) {
    state.pinChecking = !!isBusy;
    if (!el.pinNextBtn) return;
    el.pinNextBtn.disabled = !!isBusy;
    el.pinNextBtn.innerHTML = isBusy
      ? icon("pin-checking") +
        "<span>" +
        escapeHtml(tr("pin_checking")) +
        "</span>"
      : icon("pin-verify") +
        "<span>" +
        escapeHtml(tr("pin_verify_action")) +
        "</span>";
  }

  function clearVerifiedPin() {
    state.pinVerified = "";
    if (el.joinVerified) {
      el.joinVerified.textContent = "";
      el.joinVerified.classList.add("hidden");
    }
    clearJoinNameValidation();
  }

  function setVerifiedPin(pin, checkState) {
    state.pinVerified = pin;
    if (!el.joinVerified) return;
    var text = tr("pin_verified_badge", { pin: pin });
    el.joinVerified.textContent = text;
    el.joinVerified.classList.remove("hidden");
    clearJoinNameValidation();
  }

  async function checkJoinPin(pin) {
    if (!state.socket || !state.socket.connected) {
      throw new Error(tr("server_connection_missing"));
    }
    var res = await emitAck("quiz:pin:check", { pin: pin }, 9000);
    if (!res || !res.ok) {
      throw new Error(String((res && res.error) || tr("room_not_found")));
    }
    return res;
  }

  async function handlePinNext() {
    if (state.pinChecking || state.joining) return;
    var pin = sanitizePin(el.joinPin ? el.joinPin.value : "");
    if (pin.length !== 6) {
      clearVerifiedPin();
      showAlert(el.lobbyAlert, tr("pin_length_error"), "error");
      if (el.joinPin) el.joinPin.focus();
      return;
    }
    if (holdForSeatReturn(pin)) return;
    setPinNextBusy(true);
    try {
      var checked = await checkJoinPin(pin);
      if (!holdForSeatReturn(pin) && state.seatNoticeTarget) clearSeatRetry();
      setVerifiedPin(pin, checked.state || {});
      showAlert(el.lobbyAlert, "", "");
      showJoinStep(2);
    } catch (err) {
      clearVerifiedPin();
      showJoinStep(1);
      showAlert(
        el.lobbyAlert,
        String(err && err.message ? err.message : tr("room_not_found")),
        "error",
      );
      if (el.joinPin) el.joinPin.focus();
    } finally {
      setPinNextBusy(false);
    }
  }

  function bindUi() {
    if (el.pinNextBtn) {
      el.pinNextBtn.addEventListener("click", handlePinNext);
    }
    if (el.joinBackBtn) {
      el.joinBackBtn.addEventListener("click", function () {
        showAlert(el.lobbyAlert, "", "");
        clearVerifiedPin();
        showJoinStep(1);
      });
    }
    if (el.joinPin) {
      el.joinPin.addEventListener("keydown", function (e) {
        if (e.key === "Enter") handlePinNext();
      });
    }
    if (el.playerName) {
      el.playerName.addEventListener("input", function () {
        syncJoinNameValidation(false);
      });
      el.playerName.addEventListener("blur", function () {
        syncJoinNameValidation(true);
      });
      el.playerName.addEventListener("keydown", function (e) {
        if (e.key === "Enter") handleJoinRoom();
      });
    }
    if (el.createRoomBtn) {
      el.createRoomBtn.addEventListener("click", function () {
        handleCreateRoom();
      });
    }
    var createAccept = document.getElementById("oqCreateConfirmAccept");
    if (createAccept) createAccept.addEventListener("click", function () { confirmPendingCreate(); });
    var createCancel = document.getElementById("oqCreateConfirmCancel");
    if (createCancel) createCancel.addEventListener("click", function () { closeModal(el.createConfirmModal); });
    var createClose = document.getElementById("oqCreateConfirmCloseBtn");
    if (createClose) createClose.addEventListener("click", function () { closeModal(el.createConfirmModal); });
    var discardClose = document.getElementById("oqSettingsDiscardCloseBtn");
    if (discardClose) discardClose.addEventListener("click", function () { closeModal(el.settingsDiscardModal); });
    var discardContinue = document.getElementById("oqSettingsDiscardContinue");
    if (discardContinue) discardContinue.addEventListener("click", function () { closeModal(el.settingsDiscardModal); });
    var discardAccept = document.getElementById("oqSettingsDiscardAccept");
    if (discardAccept) discardAccept.addEventListener("click", function () { closeSettingsModal(); });
    Array.prototype.forEach.call(el.replayBtns || [], function (btn) {
      btn.addEventListener("click", function () {
        handleReplayRoom();
      });
    });
    if (el.joinRoomBtn) {
      el.joinRoomBtn.addEventListener("click", function () {
        handleJoinRoom();
      });
    }
    if (el.startBtn) el.startBtn.addEventListener("click", hostStart);
    if (el.nextBtn) el.nextBtn.addEventListener("click", hostNext);
    if (el.topStartBtn) el.topStartBtn.addEventListener("click", hostStart);
    if (el.topNextBtn) el.topNextBtn.addEventListener("click", hostNext);
    if (el.top5NextBtn) el.top5NextBtn.addEventListener("click", hostNext);
    if (el.mediaBtn) el.mediaBtn.addEventListener("click", toggleQuestionMedia);
    if (el.topMediaBtn) {
      el.topMediaBtn.addEventListener("click", toggleQuestionMedia);
    }
    if (el.questionMediaWrap) {
      el.questionMediaWrap.addEventListener("click", openQuestionMediaModal);
      el.questionMediaWrap.addEventListener("keydown", function (e) {
        if (e.key === "Enter" || e.key === " ") {
          e.preventDefault();
          openQuestionMediaModal();
        }
      });
    }
    Array.prototype.forEach.call(el.settingsBtns || [], function (btn) {
      btn.addEventListener("click", function () {
        openSettingsModal();
      });
    });
    if (el.soundBtn) {
      el.soundBtn.addEventListener("click", function () {
        setMuted(!state.prefs.muted);
      });
    }
    viewCard = createSettingsCard({
      cluster: el.viewControls,
      toggle: el.viewControlsToggle,
      panel: el.viewControlsPanel,
      keepsOpen: ".oq-modal",
      holdsOpen: function () {
        return !!activeModal;
      },
    });
    bindPressFeedback(el.options, ".oq-option");
    if (el.leaveBtn) {
      el.leaveBtn.addEventListener("click", function () {
        if (state.role === "host" && state.currentStatus !== "finished") {
          hostEnd();
          return;
        }
        leaveRoom();
      });
    }
    if (el.boardToggleBtn) {
      el.boardToggleBtn.addEventListener("click", function () {
        var collapsed = !!(
          el.board && el.board.classList.contains("is-collapsed")
        );
        state.boardManualCollapsed = !collapsed;
        setBoardCollapsed(!collapsed);
      });
    }
    if (el.finalCloseBtn) {
      el.finalCloseBtn.addEventListener("click", function () {
        leaveRoom();
      });
    }
    if (el.qrBtn) el.qrBtn.addEventListener("click", renderQrModal);
    if (el.waitingQrWrap) {
      el.waitingQrWrap.addEventListener("click", renderQrModal);
    }
    bindCopyablePin(el.waitingPin);
    bindCopyablePin(el.roomPin);
    if (el.copyPinBtn) el.copyPinBtn.addEventListener("click", copyPin);
    if (el.qrCopyBtn) el.qrCopyBtn.addEventListener("click", copyJoinLink);
    if (el.qrModal) {
      el.qrModal.addEventListener("click", function (event) {
        if (event.target.closest("[data-close-qr]")) {
          closeQrModal();
        }
      });
    }
    if (el.settingsModal) {
      el.settingsModal.addEventListener("click", function (event) {
        if (event.target.closest("[data-discard-settings]")) {
          closeSettingsModal();
          return;
        }
        if (event.target.closest("[data-close-settings]")) {
          requestSettingsClose();
        }
      });
    }
    if (el.avatarModal) {
      el.avatarModal.addEventListener("click", function (event) {
        if (event.target.closest("[data-close-avatar-modal]")) {
          closeWaitingAvatarModal();
        }
      });
    }
    if (el.mediaModal) {
      el.mediaModal.addEventListener("click", function (event) {
        if (event.target.closest("[data-close-media]")) {
          closeMediaModal();
        }
      });
    }
    if (el.questionMedia) {
      el.questionMedia.addEventListener("error", function () {
        this.removeAttribute("src");
        this.setAttribute("alt", "");
        if (el.questionMediaWrap) {
          el.questionMediaWrap.classList.add("hidden");
          el.questionMediaWrap.removeAttribute("data-media-src");
          el.questionMediaWrap.removeAttribute("role");
          el.questionMediaWrap.removeAttribute("tabindex");
        }
        closeMediaModal();
      });
    }
    if (el.mediaImage) {
      el.mediaImage.addEventListener("error", function () {
        this.removeAttribute("src");
        this.setAttribute("alt", "");
        closeMediaModal();
      });
    }
    if (el.settingsCancelBtn) {
      el.settingsCancelBtn.addEventListener("click", function () {
        closeSettingsModal();
      });
    }
    if (el.settingsCloseBtn) {
      el.settingsCloseBtn.addEventListener("click", function () {
        closeSettingsModal();
      });
    }
    if (el.avatarModalCloseBtn) {
      el.avatarModalCloseBtn.addEventListener("click", function () {
        closeWaitingAvatarModal();
      });
    }
    if (el.settingsSaveBtn) {
      el.settingsSaveBtn.addEventListener("click", function () {
        saveSettingsModal();
      });
    }
    if (el.muteToggle) {
      el.muteToggle.addEventListener("change", function () {
        setMuted(!!this.checked);
      });
    }
    if (el.volumeRange) {
      el.volumeRange.addEventListener("input", function () {
        setVolume(this.value);
      });
    }
    if (el.volumeDownBtn) {
      el.volumeDownBtn.addEventListener("click", function () {
        setVolume(clampVolume(state.prefs.volume) - 10);
      });
    }
    if (el.volumeUpBtn) {
      el.volumeUpBtn.addEventListener("click", function () {
        setVolume(clampVolume(state.prefs.volume) + 10);
      });
    }
    if (el.showQuestionsToggle) {
      el.showQuestionsToggle.addEventListener("change", function () {
        if (state.role !== "host") {
          updateSettingsDraft({
            showQuestionsOnDevices: !!state.roomSettings.showQuestionsOnDevices,
          });
          return;
        }
        updateSettingsDraft({ showQuestionsOnDevices: !!this.checked });
      });
    }
    if (el.settingsCoverToggle) {
      el.settingsCoverToggle.addEventListener("change", function () {
        var currentTheme = state.settingsDraft && state.settingsDraft.theme
          ? state.settingsDraft.theme
          : resolveThemeDraft(state.roomTheme);
        updateSettingsDraft({
          theme: Object.assign({}, currentTheme, {
            useCoverImage: !!this.checked,
          }),
        });
      });
    }
    Array.prototype.forEach.call(el.roomThemePresetBtns || [], function (btn) {
      btn.addEventListener("click", function () {
        var presetId = String(
          btn.getAttribute("data-room-theme-preset") || "yellow",
        );
        var currentTheme = state.settingsDraft && state.settingsDraft.theme
          ? state.settingsDraft.theme
          : resolveThemeDraft(state.roomTheme);
        updateSettingsDraft({
          theme: Object.assign({}, currentTheme, { preset: presetId }),
        });
      });
    });
    if (el.endConfirmModal) {
      el.endConfirmModal.addEventListener("click", function (event) {
        if (event.target.closest("[data-close-end-confirm]")) {
          closeEndConfirmModal();
        }
      });
    }
    if (el.endConfirmCloseBtn) {
      el.endConfirmCloseBtn.addEventListener("click", function () {
        closeEndConfirmModal();
      });
    }
    if (el.endConfirmCancelBtn) {
      el.endConfirmCancelBtn.addEventListener("click", function () {
        closeEndConfirmModal();
      });
    }
    if (el.endConfirmYesBtn) {
      el.endConfirmYesBtn.addEventListener("click", function () {
        confirmHostEnd();
      });
    }
    if (el.kickConfirmModal) {
      el.kickConfirmModal.addEventListener("click", function (event) {
        if (event.target.closest("[data-close-kick-confirm]")) {
          closeKickConfirmModal();
        }
      });
    }
    if (el.kickConfirmCloseBtn) {
      el.kickConfirmCloseBtn.addEventListener("click", function () {
        closeKickConfirmModal();
      });
    }
    if (el.kickConfirmCancelBtn) {
      el.kickConfirmCancelBtn.addEventListener("click", function () {
        closeKickConfirmModal();
      });
    }
    if (el.kickConfirmYesBtn) {
      el.kickConfirmYesBtn.addEventListener("click", function () {
        confirmHostKick();
      });
    }
    if (el.scanBtn) {
      el.scanBtn.addEventListener("click", function () {
        startScanner();
      });
    }
    if (el.scanStopBtn) {
      el.scanStopBtn.addEventListener("click", function () {
        stopScanner();
      });
    }

    if (el.joinPin) {
      el.joinPin.addEventListener("input", function () {
        var next = sanitizePin(this.value);
        if (this.value !== next) this.value = next;
        if (state.pinVerified && state.pinVerified !== next) {
          clearVerifiedPin();
        }
      });
    }
    if (el.playerName) {
      el.playerName.addEventListener("input", function () {
        var next = normalizeNameDraft(this.value);
        if (this.value !== next) this.value = next;
        syncJoinNameValidation(false);
      });
    }
    if (typeof window !== "undefined") {
      window.addEventListener("resize", function () {
        if (state.role === "host" && state.boardManualCollapsed === null) {
          syncResponsiveBoardState(false);
        }
        scheduleWaitingLobbyLayout();
        scheduleResponsiveStageLayout();
      });
    }
    if (
      typeof document !== "undefined" &&
      document.fonts &&
      document.fonts.ready &&
      typeof document.fonts.ready.then === "function"
    ) {
      document.fonts.ready
        .then(function () {
          scheduleWaitingLobbyLayout();
        })
        .catch(function () {});
    }

    if (el.options) {
      el.options.addEventListener("click", function (event) {
        var btn = event.target.closest(".oq-option");
        if (!btn) return;
        if (btn.disabled) return;
        var idx = Number(btn.getAttribute("data-option") || 0);
        submitAnswer(idx);
      });
    }
    if (el.questionMedia) {
      el.questionMedia.addEventListener("load", function () {
        scheduleResponsiveStageLayout();
      });
    }

    if (el.players) {
      el.players.addEventListener("click", function (event) {
        var kickBtn = event.target.closest(".oq-player-kick");
        if (kickBtn) {
          hostKickPlayer(
            kickBtn.getAttribute("data-kick-id") || "",
            kickBtn.getAttribute("data-kick-name") || "",
          );
          return;
        }

        var row = event.target.closest(".oq-player-item[data-kick-id]");
        if (!row || !el.players.contains(row)) return;
        hostKickPlayer(
          row.getAttribute("data-kick-id") || "",
          row.getAttribute("data-kick-name") || "",
        );
      });
    }
    if (el.waitingParticipants) {
      el.waitingParticipants.addEventListener("click", function (event) {
        var avatarToggle = event.target.closest("[data-open-avatar-edit]");
        if (avatarToggle) {
          if (state.waitingAvatarPickerOpen) closeWaitingAvatarModal();
          else openWaitingAvatarModal();
          return;
        }

        var waitingTile = event.target.closest(".oq-waiting-player[data-kick-id]");
        if (!waitingTile || !el.waitingParticipants.contains(waitingTile)) return;
        hostKickPlayer(
          waitingTile.getAttribute("data-kick-id") || "",
          waitingTile.getAttribute("data-kick-name") || "",
        );
      });
    }
    if (el.avatarModalGrid) {
      el.avatarModalGrid.addEventListener("click", function (event) {
        var avatarBtn = event.target.closest("[data-waiting-avatar]");
        if (!avatarBtn) return;
        updateWaitingAvatar(avatarBtn.getAttribute("data-waiting-avatar") || "");
      });
    }

    bindAvatarPicker();
  }

  function applySocketToken(token) {
    var safe = String(token || "").trim();
    if (!state.socket) return;
    // Send the token via the handshake auth payload only. Never place it on
    // the URL query string, where it would leak into proxy/access logs.
    state.socket.auth = { token: safe, wsToken: safe };
  }

  function connectSocket() {
    if (typeof window.io !== "function") {
      setConnState("error", tr("socket_library_missing"));
      return;
    }

    var baseUrl = String(cfg.socketUrl || "").trim();
    if (!baseUrl) baseUrl = window.location.origin;
    var bootToken = String(cfg.authToken || "").trim();

    state.socket = window.io(baseUrl, {
      path: String(cfg.socketPath || "/socket.io-quiz"),
      transports: ["websocket", "polling"],
      tryAllTransports: true,
      withCredentials: true,
      reconnection: true,
      reconnectionDelay: 1000,
      reconnectionDelayMax: 5000,
      timeout: 15000,
      auth: { token: bootToken, wsToken: bootToken },
    });
    applySocketToken(bootToken);

    state.socket.on("connect", function () {
      state.connected = true;
      clearRefusedReconnect();
      setConnState("online", tr("status_connected"));
      var marker = pendingCreateAttempt();
      Promise.resolve()
        .then(function () {
          if (sanitizePin(String(cfg.joinPin || "")).length === 6) return tryRestoreHostFromQuery();
          return false;
        })
        .then(function (restored) {
          if (restored) return restored;
          if (marker && pageRoleMode() === "host") return runConfirmedCreate(marker);
          return tryReconnectStored();
        })
        .then(function (restored) {
          if (restored) return restored;
          return tryAutoCheckJoinPin();
        })
        .catch(function () {});
    });

    state.socket.on("session:ready", function (payload) {
      state.tokenRotationFailures = 0;
      scheduleTokenRotation(payload && payload.expiresAt);
    });

    state.socket.on("disconnect", function (reason) {
      state.connected = false;
      setConnState("error", tr("status_disconnected"));
      clearTokenRotation();
      clearSeatRetry();
      // Socket.IO never auto-reconnects after a server-side disconnect, so an
      // expired realtime token would otherwise strand the client permanently.
      if (String(reason || "") === "io server disconnect") {
        reconnectAfterServerDisconnect();
      }
    });

    state.socket.on("connect_error", async function (err) {
      var msg = String(err && err.message ? err.message : "").trim();
      setConnState("error", msg ? tr("status_connection_issue") : tr("status_connection_issue"));
      if (!isUnauthorizedSocketError(err)) {
        scheduleRefusedReconnect();
        return;
      }
      try {
        var token = await refreshToken();
        if (!token || !state.socket) return;
        applySocketToken(token);
        state.socket.connect();
      } catch (_) {}
    });

    state.socket.on("quiz:state", function (packet) {
      applyRoomState(packet);
    });

    state.socket.on("quiz:kicked", function () {
      clearSession();
      switchToLobby();
      showAlert(el.lobbyAlert, tr("kicked_by_host"), "error");
    });
  }

  function initFromQuery() {
    if (!el.joinPin) return;
    var fromCfg = sanitizePin(String(cfg.joinPin || ""));
    clearVerifiedPin();
    state.autoPinCheckAttempted = false;
    if (fromCfg) {
      el.joinPin.value = fromCfg;
      showJoinStep(1);
    } else {
      showJoinStep(1);
    }
  }

  async function tryAutoCheckJoinPin() {
    if (state.autoPinCheckAttempted) return false;
    if (!el.joinPin || pageRoleMode() === "host") return false;
    var pin = sanitizePin(String(cfg.joinPin || el.joinPin.value || ""));
    if (pin.length !== 6) return false;
    state.autoPinCheckAttempted = true;
    el.joinPin.value = pin;
    await handlePinNext();
    return state.pinVerified === pin;
  }

  async function runConfirmedCreate(marker) {
    if (!marker || state.joining || state.role === "host" && state.pin) return false;
    if (!cfg.isAuthenticated) {
      window.location.assign(String(cfg.loginUrl || "/login"));
      return true;
    }
    var replay = !!marker.submitted;
    marker.submitted = true;
    writeCreateAttempt(marker);
    var request = {
      subjectId: Number(marker.subjectId || cfg.prefillSubjectId || 0),
      hostName: sanitizeName(cfg.username || "", cfg.username || tr("host_default_name")),
      createAttemptId: String(marker.id || ""),
      createAttemptReplay: replay,
    };
    if (!request.subjectId || !request.createAttemptId) {
      setLobbyLaunching(false);
      return false;
    }
    try {
      await executeHostRoomCreate(request, el.lobbyAlert);
    } finally {
      setLobbyLaunching(false);
    }
    return true;
  }

  function init() {
    var marker = pendingCreateAttempt();
    if (
      marker &&
      !cfg.isAuthenticated &&
      pageRoleMode() === "host" &&
      sanitizePin(String(cfg.joinPin || "")).length !== 6
    ) {
      window.location.assign(String(cfg.loginUrl || "/login"));
      return;
    }
    state.prefs = loadPrefs();
    applyDisplayMode(state.prefs.displayMode);
    applyPrefsUi();
    setConnState("loading", tr("status_connecting"));
    [el.top5Modal, el.settingsModal, el.settingsDiscardModal, el.createConfirmModal, el.avatarModal, el.mediaModal, el.endConfirmModal, el.kickConfirmModal, el.qrModal].forEach(
      function (modal) {
        if (modal) setModalHiddenState(modal, modal.classList.contains("hidden"));
      },
    );
    bindUi();
    initFromQuery();
    switchToLobby();
    if (marker && pageRoleMode() === "host") setLobbyLaunching(true);
    bindSubjectSearch();
    loadSubjects();
    connectSocket();
    document.addEventListener("keydown", handleModalKeydown);

    window.addEventListener("game-bg:change", syncRoomGround);

    window.addEventListener("pointerdown", unlockAudio, {
      once: true,
      passive: true,
    });
    window.addEventListener(
      "keydown",
      function () {
        unlockAudio();
      },
      { once: true },
    );
    if (typeof window.matchMedia === "function") {
      var displayQuery = window.matchMedia("(prefers-color-scheme: dark)");
      var handleDisplayModeChange = function () {
        if (String(state.prefs.displayMode || "system") === "system") {
          applyDisplayMode("system");
          applyPrefsUi();
        }
      };
      if (typeof displayQuery.addEventListener === "function") {
        displayQuery.addEventListener("change", handleDisplayModeChange);
      } else if (typeof displayQuery.addListener === "function") {
        displayQuery.addListener(handleDisplayModeChange);
      }
    }
  }

  document.addEventListener("visibilitychange", function () {
    if (document.visibilityState === "hidden") {
      stopScanner();
      stopAnswerTrack();
      stopLobbyMusic();
      return;
    }
    if (
      document.visibilityState === "visible" &&
      state.lastStatus === "waiting"
    ) {
      startLobbyMusic();
    }
  });

  window.addEventListener("beforeunload", function () {
    stopScanner();
    stopAnswerTrack();
    stopLobbyMusic();
  });

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
