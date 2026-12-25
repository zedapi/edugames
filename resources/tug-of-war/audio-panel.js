import { SETTINGS_STORAGE_KEY } from "./storage-keys.js";

(function () {
  "use strict";

  var rawConfig = window.__TUG_AUDIO_PANEL__ || null;
  if (!rawConfig || !Array.isArray(rawConfig.audios) || !rawConfig.audios.length) {
    return;
  }

  var TEXT = {
    uz: {
      trigger: "Musiqa",
      triggerMetaFallback: "Audio tanlash",
      title: "Musiqa",
      preview: "Eshitish",
      pause: "To'xtatish",
      select: "Tanlash",
      selected: "Tanlangan",
      close: "Yopish",
    },
    ru: {
      trigger: "Музыка",
      triggerMetaFallback: "Выбор аудио",
      title: "Музыка",
      preview: "Слушать",
      pause: "Пауза",
      select: "Выбрать",
      selected: "Выбрано",
      close: "Закрыть",
    },
    en: {
      trigger: "Music",
      triggerMetaFallback: "Choose audio",
      title: "Music",
      preview: "Preview",
      pause: "Pause",
      select: "Select",
      selected: "Selected",
      close: "Close",
    },
  };

  TEXT.de = {
    ...TEXT.en,
    trigger: "Musik",
    triggerMetaFallback: "Audio wählen",
    title: "Musik",
    preview: "Anhören",
    pause: "Pause",
    select: "Wählen",
    selected: "Ausgewählt",
    close: "Schließen",
  };

  TEXT.es = {
    ...TEXT.en,
    trigger: "Música",
    triggerMetaFallback: "Elegir audio",
    title: "Música",
    preview: "Escuchar",
    pause: "Pausa",
    select: "Elegir",
    selected: "Seleccionado",
    close: "Cerrar",
  };

  var config = {
    storageKey: String(rawConfig.storageKey || SETTINGS_STORAGE_KEY),
    selectedField: String(rawConfig.selectedField || "selectedAudioId"),
    defaultAudioId: String(rawConfig.defaultAudioId || ""),
    audioElementId: String(rawConfig.audioElementId || ""),
    autoPlayOnSelect: rawConfig.autoPlayOnSelect !== false,
  };

  var audios = rawConfig.audios
    .map(function (item, index) {
      if (!item || typeof item !== "object") return null;

      var id = String(item.id || item.file || "track-" + (index + 1)).trim();
      var src = String(item.src || "").trim();
      if (!id || !src) return null;

      return {
        id: id,
        src: src,
        label: String(item.label || id),
        description: String(item.description || ""),
        file: String(item.file || ""),
        accent: String(item.accent || "#2563eb"),
      };
    })
    .filter(Boolean);

  if (!audios.length) return;

  var state = {
    selectedId: resolveSelectedId(readSettings()[config.selectedField]),
    playingId: "",
    open: false,
    lang: detectLang(),
  };

  var drawerReturnFocus = null;

  var els = buildUi();
  mountTrigger(els.trigger);
  document.body.appendChild(els.drawer);

  var outputAudio = resolveOutputAudio();
  bindAudioState(outputAudio);
  bindEvents();
  applySelectedAudio({
    autoplay: false,
    resetTime: false,
    persist: false,
    keepPlaying: false,
  });
  renderAll();

  function getText() {
    return TEXT[state.lang] || TEXT.uz;
  }

  function escapeHtml(value) {
    return String(value || "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  function detectLang() {
    var active = String(window.i18n?.currentLang || "");
    if (TEXT[active]) return active;

    var settings = readSettings();
    var saved = String(settings.lang || "").trim().toLowerCase();
    if (TEXT[saved]) return saved;

    var docLang = String(document.documentElement.getAttribute("lang") || "")
      .trim()
      .toLowerCase();
    if (TEXT[docLang]) return docLang;

    return "uz";
  }

  function getStore() {
    return window.__TUG_GAME_SETTINGS__ || null;
  }

  function readSettings() {
    var store = getStore();
    if (store && typeof store.read === "function") {
      var storeData = store.read();
      return storeData && typeof storeData === "object" ? storeData : {};
    }

    try {
      var raw = localStorage.getItem(config.storageKey) || "";
      if (!raw) return {};
      var parsed = JSON.parse(raw);
      return parsed && typeof parsed === "object" ? parsed : {};
    } catch (_) {
      return {};
    }
  }

  function writeSettingsPatch(patch) {
    var store = getStore();
    if (store && typeof store.update === "function") {
      return store.update(patch || {});
    }

    var current = readSettings();
    var next = Object.assign({}, current, patch || {});

    try {
      localStorage.setItem(config.storageKey, JSON.stringify(next));
    } catch (_) {
      // ignore
    }

    return next;
  }

  function hasAudio(id) {
    return audios.some(function (item) {
      return item.id === id;
    });
  }

  function resolveSelectedId(value) {
    var requested = String(value || "").trim();
    if (hasAudio(requested)) return requested;

    var defaultId = String(config.defaultAudioId || "").trim();
    if (hasAudio(defaultId)) return defaultId;

    return audios[0].id;
  }

  function getAudioById(id) {
    var found = audios.find(function (item) {
      return item.id === id;
    });
    return found || audios[0];
  }

  function getSelectedAudio() {
    return getAudioById(state.selectedId);
  }

  function getTrackText(audio) {
    var page = window.__TUG_DEMO_I18N__?.[state.lang]?.page;
    var translated = page?.audio?.[audio.id];

    return {
      label: translated?.label || audio.label,
      description: translated?.description || audio.description,
    };
  }

  function readVolumeSettings() {
    var settings = readSettings();
    var volume = Number(settings.volumePercent);
    if (!Number.isFinite(volume)) {
      volume = 80;
    }

    return {
      volumePercent: Math.max(0, Math.min(100, Math.round(volume))),
      isMuted: !!settings.isMuted,
    };
  }

  function resolveOutputAudio() {
    var el = null;

    if (config.audioElementId) {
      el = document.getElementById(config.audioElementId);
    }

    if (!el) {
      el = document.getElementById("backgroundMusic");
    }

    if (!el) {
      el = document.getElementById("tugAudioPreview");
    }

    if (!el) {
      el = document.createElement("audio");
      el.id = "tugAudioPreview";
      el.hidden = true;
      el.loop = true;
      el.preload = "metadata";
      document.body.appendChild(el);
    }

    if (!el.hasAttribute("loop")) {
      el.loop = true;
    }

    return el;
  }

  function bindAudioState(audio) {
    ["play", "pause", "ended"].forEach(function (eventName) {
      audio.addEventListener(eventName, syncPlaybackStateFromElement);
    });
  }

  function syncAudioOutputSettings() {
    if (!outputAudio) return;

    var audioSettings = readVolumeSettings();
    outputAudio.volume = audioSettings.volumePercent / 100;
    outputAudio.muted = audioSettings.isMuted;
  }

  function applySelectedAudio(options) {
    var opts = options || {};
    var selected = getSelectedAudio();
    if (!selected || !outputAudio) return;

    syncAudioOutputSettings();

    var currentSrc = String(
      outputAudio.getAttribute("src") || outputAudio.currentSrc || "",
    );
    var sameTrack =
      outputAudio.dataset.tugAudioId === selected.id ||
      (currentSrc && currentSrc.indexOf(selected.src) !== -1);
    var wasPlaying = !outputAudio.paused && !outputAudio.ended;
    var shouldAutoplay = !!opts.autoplay || (!!opts.keepPlaying && wasPlaying);

    outputAudio.dataset.tugAudioId = selected.id;

    if (!sameTrack) {
      try {
        outputAudio.pause();
      } catch (_) {
        // ignore
      }

      outputAudio.src = selected.src;
      outputAudio.load();
    }

    if (opts.resetTime) {
      try {
        outputAudio.currentTime = 0;
      } catch (_) {
        // ignore
      }
    }

    if (opts.persist !== false) {
      writeSettingsPatch(
        (function () {
          var patch = {};
          patch[config.selectedField] = selected.id;
          return patch;
        })(),
      );
    }

    if (shouldAutoplay) {
      try {
        var playback = outputAudio.play();
        if (playback && typeof playback.catch === "function") {
          playback.catch(function () {});
        }
      } catch (_) {
        // ignore
      }
    }

    syncPlaybackStateFromElement();
    dispatchSelectionChange(selected);
  }

  function dispatchSelectionChange(selected) {
    document.dispatchEvent(
      new CustomEvent("tugAudioSelectionChange", {
        detail: {
          audio: selected,
          selectedId: selected.id,
          storageKey: config.storageKey,
          field: config.selectedField,
        },
      }),
    );
  }

  function syncPlaybackStateFromElement() {
    if (!outputAudio) return;

    var isPlaying = !outputAudio.paused && !outputAudio.ended;
    state.playingId = isPlaying
      ? String(outputAudio.dataset.tugAudioId || state.selectedId)
      : "";

    renderCards();
  }

  function playAudio(id) {
    state.selectedId = resolveSelectedId(id);
    applySelectedAudio({
      autoplay: true,
      resetTime: true,
      persist: true,
      keepPlaying: true,
    });
    renderAll();
  }

  function pauseAudio() {
    if (!outputAudio) return;

    try {
      outputAudio.pause();
    } catch (_) {
      // ignore
    }

    syncPlaybackStateFromElement();
    renderAll();
  }

  function selectAudio(id) {
    state.selectedId = resolveSelectedId(id);
    applySelectedAudio({
      autoplay: !!config.autoPlayOnSelect,
      resetTime: !!config.autoPlayOnSelect,
      persist: true,
      keepPlaying: true,
    });
    renderAll();
  }

  function toggleDrawer(open) {
    var next = !!open;
    var wasOpen = state.open;
    state.open = next;
    els.drawer.hidden = !state.open;
    if (state.open) placeOnCard();
    els.drawer.classList.toggle("is-open", state.open);
    els.trigger.setAttribute("aria-expanded", state.open ? "true" : "false");
    document.body.classList.toggle("tug-audio-drawer-open", state.open);

    if (state.open) {
      if (!wasOpen) {
        drawerReturnFocus =
          document.activeElement instanceof HTMLElement
            ? document.activeElement
            : els.trigger;
      }
      window.requestAnimationFrame(function () {
        (getDrawerFocusable()[0] || els.panel || els.trigger).focus();
      });
    } else if (wasOpen) {
      if (
        document.activeElement instanceof HTMLElement &&
        els.drawer.contains(document.activeElement)
      ) {
        document.activeElement.blur();
      }
      var returnTarget =
        drawerReturnFocus instanceof HTMLElement &&
        document.contains(drawerReturnFocus)
          ? drawerReturnFocus
          : els.trigger;
      drawerReturnFocus = null;
      if (returnTarget) returnTarget.focus();
    }
  }

  function placeOnCard() {
    var card = document.querySelector(".view-controls--card .view-controls-panel");
    var onCard = !!card && card.getClientRects().length > 0;
    els.drawer.classList.toggle("tug-audio-drawer--card", onCard);
    if (!onCard) return;

    var space = els.drawer.getBoundingClientRect();
    var rect = card.getBoundingClientRect();
    els.drawer.style.setProperty("--tug-audio-left", rect.left - space.left + "px");
    els.drawer.style.setProperty("--tug-audio-width", rect.width + "px");
    els.drawer.style.setProperty("--tug-audio-bottom", space.bottom - rect.bottom + "px");
    els.drawer.style.setProperty("--tug-audio-height", rect.bottom - space.top - 8 + "px");
  }

  function getDrawerFocusable() {
    if (!els.panel) return [];
    return Array.prototype.slice
      .call(
        els.panel.querySelectorAll(
          'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
        ),
      )
      .filter(function (el) {
        return !el.closest("[hidden], [inert]");
      });
  }

  function trapDrawerFocus(event) {
    if (!els.panel) return;

    var focusable = getDrawerFocusable();
    if (focusable.length === 0) {
      event.preventDefault();
      els.panel.focus();
      return;
    }

    var first = focusable[0];
    var last = focusable[focusable.length - 1];
    var active = document.activeElement;

    if (event.shiftKey && (active === first || !els.panel.contains(active))) {
      event.preventDefault();
      last.focus();
      return;
    }

    if (!event.shiftKey && (active === last || !els.panel.contains(active))) {
      event.preventDefault();
      first.focus();
    }
  }

  /*
   * The panel builds its markup as strings, so the canonical icons are cloned
   * out of the <template> blocks the page renders rather than pulled from a
   * second icon font.
   */
  var iconCache = null;

  function iconMarkup(name) {
    // The panel can be built before this statement runs, so the cache is
    // created on first use rather than at module scope.
    if (!iconCache) {
      iconCache = {};
    }

    if (Object.prototype.hasOwnProperty.call(iconCache, name)) {
      return iconCache[name];
    }

    var template = document.querySelector(
      '[data-icon-template="' + name + '"]',
    );

    if (!template) {
      // Not cached: the panel may be built before the templates are parsed.
      return "";
    }

    iconCache[name] = template.innerHTML.trim();

    return iconCache[name];
  }

  function buildUi() {
    var trigger = document.createElement("button");
    trigger.type = "button";
    trigger.className = "tug-audio-trigger";
    trigger.setAttribute("aria-haspopup", "dialog");
    trigger.setAttribute("aria-expanded", "false");
    trigger.innerHTML =
      '<span class="tug-audio-trigger__icon game-settings__tile game-settings__tile--music" aria-hidden="true">' + iconMarkup("music") + "</span>" +
      '<span class="tug-audio-trigger__text">' +
      '  <strong data-audio-trigger-label></strong>' +
      '  <small data-audio-trigger-meta></small>' +
      "</span>" +
      '<span class="tug-audio-trigger__count" data-audio-trigger-count></span>' +
      '<span class="tug-audio-trigger__chevron" aria-hidden="true">' + iconMarkup("chevron-right") + "</span>";

    var drawer = document.createElement("div");
    drawer.className = "tug-audio-drawer";
    drawer.hidden = true;
    drawer.innerHTML =
      '<button class="tug-audio-drawer__overlay" type="button" data-audio-close tabindex="-1" aria-hidden="true"></button>' +
      '<aside class="tug-audio-drawer__panel" role="dialog" aria-modal="true" aria-labelledby="tugAudioDrawerTitle" tabindex="-1">' +
      '  <header class="tug-audio-drawer__header">' +
      '    <span class="tug-audio-drawer__icon" aria-hidden="true">' + iconMarkup("music") + "</span>" +
      '    <h2 id="tugAudioDrawerTitle" class="tug-audio-drawer__title" data-audio-title></h2>' +
      '    <button class="tug-audio-drawer__close" type="button" data-audio-close>' +
      "      " + iconMarkup("x") +
      "    </button>" +
      "  </header>" +
      '  <div class="tug-audio-list" data-audio-list></div>' +
      "</aside>";

    return {
      trigger: trigger,
      drawer: drawer,
      panel: drawer.querySelector(".tug-audio-drawer__panel"),
      triggerLabel: trigger.querySelector("[data-audio-trigger-label]"),
      triggerMeta: trigger.querySelector("[data-audio-trigger-meta]"),
      triggerCount: trigger.querySelector("[data-audio-trigger-count]"),
      title: drawer.querySelector("[data-audio-title]"),
      list: drawer.querySelector("[data-audio-list]"),
    };
  }

  function mountTrigger(trigger) {
    var viewControlsPanel = document.getElementById("viewControlsPanel");
    var viewControls = document.getElementById("viewControls");
    if (viewControlsPanel || viewControls) {
      var musicGroup = document.getElementById("musicControlsGroup");
      if (!musicGroup) {
        musicGroup = document.createElement("div");
        musicGroup.className = "view-group view-group--music";
        musicGroup.id = "musicControlsGroup";
        musicGroup.setAttribute("role", "group");
        (viewControlsPanel || viewControls).appendChild(musicGroup);
      }

      trigger.classList.add("view-btn", "tug-audio-trigger--control");
      musicGroup.appendChild(trigger);
      els.musicGroup = musicGroup;
      return;
    }

    var tugHeader = document.querySelector(".tug-header");
    if (tugHeader) {
      trigger.classList.add("tug-audio-trigger--inline");
      tugHeader.appendChild(trigger);
      return;
    }

    trigger.classList.add("tug-audio-trigger--floating");
    if (document.getElementById("languageSelector")) {
      trigger.classList.add("tug-audio-trigger--game");
    }
    document.body.appendChild(trigger);
  }

  function bindEvents() {
    els.trigger.addEventListener("click", function () {
      toggleDrawer(!state.open);
    });

    els.drawer.addEventListener("click", function (event) {
      var closeTarget = event.target.closest("[data-audio-close]");
      if (closeTarget) {
        toggleDrawer(false);
        return;
      }

      var previewBtn = event.target.closest("[data-audio-preview]");
      if (previewBtn) {
        var previewId = previewBtn.getAttribute("data-audio-preview");
        if (
          previewId &&
          state.playingId === previewId &&
          outputAudio &&
          !outputAudio.paused
        ) {
          pauseAudio();
        } else if (previewId) {
          playAudio(previewId);
        }
        return;
      }

      var selectBtn = event.target.closest("[data-audio-select]");
      if (selectBtn) {
        var selectId = selectBtn.getAttribute("data-audio-select");
        if (selectId) {
          selectAudio(selectId);
        }
      }
    });

    document.addEventListener("keydown", function (event) {
      if (event.key === "Escape" && state.open) {
        toggleDrawer(false);
        return;
      }

      if (event.key === "Tab" && state.open) {
        trapDrawerFocus(event);
      }
    });

    window.addEventListener("resize", function () {
      if (state.open) placeOnCard();
    });

    document.addEventListener("languageChanged", function () {
      state.lang = detectLang();
      renderAll();
    });

    window.addEventListener("storage", function (event) {
      if (event.key && event.key !== config.storageKey) {
        return;
      }

      state.lang = detectLang();
      state.selectedId = resolveSelectedId(readSettings()[config.selectedField]);
      applySelectedAudio({
        autoplay: false,
        resetTime: false,
        persist: false,
        keepPlaying: false,
      });
      renderAll();
    });
  }

  function renderAll() {
    renderStaticText();
    renderTrigger();
    renderCards();
  }

  function renderStaticText() {
    var text = getText();

    if (els.title) els.title.textContent = text.title;

    if (els.musicGroup) {
      els.musicGroup.setAttribute("aria-label", text.title);
    }

    var closeButtons = els.drawer.querySelectorAll("[data-audio-close]");
    closeButtons.forEach(function (button) {
      if (button.classList.contains("tug-audio-drawer__close")) {
        button.setAttribute("aria-label", text.close);
        button.setAttribute("title", text.close);
      }
    });
  }

  function renderTrigger() {
    var text = getText();
    var selected = getSelectedAudio();
    var selectedLabel = selected ? getTrackText(selected).label : "";
    var triggerLabel = text.title;
    if (selectedLabel) {
      triggerLabel += ": " + selectedLabel;
    }

    if (els.triggerLabel) {
      els.triggerLabel.textContent = text.trigger;
    }

    if (els.triggerMeta) {
      els.triggerMeta.textContent = selected
        ? selectedLabel
        : text.triggerMetaFallback;
    }

    if (els.triggerCount) {
      els.triggerCount.textContent = String(audios.length);
      els.triggerCount.setAttribute("title", String(audios.length));
    }

    els.trigger.setAttribute("aria-label", triggerLabel);
    els.trigger.setAttribute("title", triggerLabel);
  }

  /*
   * One row per track: the state is carried by icons (check for the selected
   * track, speaker while it plays) instead of a repeated status label, and the
   * description moves to the row tooltip. Screen readers still get the full
   * wording through aria-label.
   */
  function renderCards() {
    if (!els.list) return;

    var text = getText();
    els.list.innerHTML = audios
      .map(function (audio) {
        var isSelected = audio.id === state.selectedId;
        var isPlaying = audio.id === state.playingId;
        var track = getTrackText(audio);
        var previewText = isPlaying ? text.pause : text.preview;
        var selectLabel = isSelected ? text.selected : text.select;

        return (
          '<article class="tug-audio-card' +
          (isSelected ? " is-selected" : "") +
          (isPlaying ? " is-playing" : "") +
          '" style="--tug-audio-accent:' +
          escapeHtml(audio.accent) +
          ';">' +
          '  <button class="tug-audio-card__select" type="button" data-audio-select="' +
          escapeHtml(audio.id) +
          '" aria-pressed="' +
          (isSelected ? "true" : "false") +
          '" aria-label="' +
          escapeHtml(selectLabel + ": " + track.label) +
          '" title="' +
          escapeHtml(track.description || track.label) +
          '">' +
          '    <span class="tug-audio-card__mark" aria-hidden="true">' +
          iconMarkup(isPlaying ? "volume-high" : "check") +
          "</span>" +
          '    <span class="tug-audio-card__title">' +
          escapeHtml(track.label) +
          "</span>" +
          "  </button>" +
          '  <button class="tug-audio-card__preview" type="button" data-audio-preview="' +
          escapeHtml(audio.id) +
          '" aria-label="' +
          escapeHtml(previewText + ": " + track.label) +
          '" title="' +
          escapeHtml(previewText) +
          '">' +
          "    " +
          iconMarkup(isPlaying ? "pause" : "play") +
          "  </button>" +
          "</article>"
        );
      })
      .join("");
  }
})();
