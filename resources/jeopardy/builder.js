import { findMathSpans, renderApostropheBackticks } from "../js/lib/quiz-mathjax.js";
import { mergeServerErrors, notifyBuilderError, preventImplicitSubmit, revealBuilderError, serverErrorEntries, waitForPendingWrites } from "../js/lib/builder-error-reveal.js";
import { collectJeopardyErrors, jeopardyCategoryKey, jeopardyCategoryName, jeopardyServerTarget, jeopardySlot } from "./builder-errors.js";
import { refusedCoverState, savedImageFallback } from "../js/lib/saved-image-fallback.js";
import { pendingPreview } from "../js/lib/media-upload-state.js";

(function () {
  const boot = window.QUIZ_BOARD_BOOT || {};
  const DRAFT_VERSION = 2;
  const DRAFT_MAX_AGE_MS = 1000 * 60 * 60 * 24 * 7;
  const TEMP_MEDIA_DRAFT_MAX_AGE_MS = 1000 * 60 * 60 * 24;
  const DRAFT_WRITE_SUBMIT_WAIT_MS = 3000;

  const state = {
    cellPreview: null,
    categories: [],
    minCategories: Number(boot.minCategories || 3),
    maxCategories: Number(boot.maxCategories || 5),
    minRows: Number(boot.minRows || 3),
    rows: Number(boot.rows || boot.maxRows || 5),
    maxRows: Number(boot.maxRows || 6),
    maxCells: Number(boot.maxCells || 0),
    pointStep: Number(boot.pointStep || 100),
    questionsById: new Map(),
    slotToId: new Map(),
    selectedCategoryIndex: 0,
    selectedSlot: "",
    mathTargetId: "",
    mathSelectionStart: 0,
    mathSelectionEnd: 0,
    modalOpen: false,
    nextTempId: -1,
    initialSnapshot: "",
    hasUserChanges: false,
    coverObjectUrl: "",
    coverUploading: false,
    isSubmitting: false,
    submitHeldForServerDraft: false,
    submissionAttempted: false,
    revealedKey: "",
    serverErrors: [],
    draftTimer: null,
    serverDraftTimer: null,
    serverDraftRequestId: 0,
    serverDraftWrites: new Set(),
    serverDraftSuperseded: false,
    pendingServerDraftPayload: null,
    pendingServerDraftSignature: "",
    lastServerDraftSignature: "",
    userInteractedSinceInit: false,
    revision: String(boot.revision ?? ""),
    draftRevision: String(boot.draftRevision ?? boot.revision ?? ""),
    savedVersion: boot.savedVersion === true,
    categoryWrites: new Set(),
  };

  // Media identifiers travel as uuid strings. Builder drafts are retained for 14 days, so a
  // draft written before the uuid migration still holds a legacy integer media id, which must
  // keep posting under the legacy `*_id` field name for the backend's deprecated fallback to
  // resolve it. Draft-compat only: remove once the 14-day draft window has elapsed post-deploy.
  const isLegacyMediaId = (value) => /^\d+$/.test(String(value ?? "").trim());

  const mediaFieldName = (base, value) => `${base}_${isLegacyMediaId(value) ? "id" : "uuid"}`;

  const mediaReference = (uuidValue, legacyValue = "") => String(uuidValue ?? "").trim() || String(legacyValue ?? "").trim();

  function gameDraftEndpointUrl(value) {
    try {
      const url = new URL(String(value || ""), window.location.origin);
      const path = url.pathname.replace(/\/+$/, "");

      if (url.origin !== window.location.origin || !path.endsWith("/games/drafts")) {
        return "";
      }

      return url.toString();
    } catch (_) {
      return "";
    }
  }

  const urls = boot.urls || {};
  const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content || String(boot.csrfToken || "");
  const draftKey = String(boot.draftKey || "");
  const draftSyncUrl = gameDraftEndpointUrl(boot.draftSyncUrl);
  const draftLoadUrl = gameDraftEndpointUrl(boot.draftLoadUrl);
  const draftClearUrl = gameDraftEndpointUrl(boot.draftClearUrl);
  const draftServerDebounceMs = Math.max(1000, Number(boot.draftServerDebounceMs || 7000));
  const contentSetUuid = boot.contentSetUuid ? String(boot.contentSetUuid) : "";
  const restoreDraftEnabled = boot.restoreDraft !== false;
  const allowDraftRestoreOnSeed = boot.allowDraftRestoreOnSeed === true;
  const labels = boot.labels || {};
  const imageMaxKb = Math.max(1, Number(boot.imageMaxKb || 10240));
  const coverMaxKb = Math.max(1, Number(boot.coverMaxKb || imageMaxKb));
  // The saved cover, which a replay never carries in `coverPreviewUrl`: that key holds the
  // temporary upload's url, and a refusal falling back to it would restore a purged row.
  const savedCoverPreviewUrl = String(boot.existingCoverPreviewUrl || "");
  const savedCoverName = String(boot.existingCoverName || "");
  const subjectsCatalog = Array.isArray(boot.subjects) ? boot.subjects : [];
  const languageCodes = Array.isArray(boot.languageCodes) ? boot.languageCodes : null;
  const postedQuestionSlots = Array.isArray(boot.postedQuestionSlots) ? boot.postedQuestionSlots : [];
  const rejectedSubmission = boot.rejectedSubmission === true;
  const requestJson = typeof window.edugamesRequestJson === "function"
    ? window.edugamesRequestJson
    : async (url, options = {}) => {
        const response = await fetch(url, {
          credentials: "same-origin",
          ...options,
        });
        const payload = await response.json().catch(() => ({}));
        return { response, payload };
      };
  const destroyTemporaryMedia = async (mediaId) => {
    if (typeof window.edugamesDestroyTemporaryMedia !== "function") {
      return false;
    }

    return window.edugamesDestroyTemporaryMedia(urls.tempMediaDeleteTemplate || "", mediaId, {
      Accept: "application/json",
      "X-CSRF-TOKEN": csrfToken(),
      "X-Requested-With": "XMLHttpRequest",
    });
  };

  const PLAN_LIMIT_HINT_ID = "qbPlanLimitHint";

  const refs = {
    planLimitHint: null,
    revisionInput: document.querySelector('#jeopardyBuilderForm [name="revision"]'),
    draftRevisionInput: document.querySelector('#jeopardyBuilderForm [name="draft_revision"]'),
    board: document.getElementById("qbBoard"),
    addColumnBtn: document.getElementById("qbAddColumnBtn"),
    addRowBtn: document.getElementById("qbAddRowBtn"),
    removeRowBtn: document.getElementById("qbRemoveRowBtn"),
    rowsChip: document.getElementById("qbRowsChip"),
    playBtn: document.getElementById("qbPlayBtn"),
    statQuestions: document.getElementById("qbStatQuestions"),
    statCategories: document.getElementById("qbStatCategories"),
    statGrid: document.getElementById("qbStatGrid"),
    statPoints: document.getElementById("qbStatPoints"),
    readinessText: document.getElementById("qbReadinessText"),
    readinessSub: document.getElementById("qbReadinessSub"),
    readinessBar: document.getElementById("qbReadinessBar"),
    modal: document.getElementById("qbModal"),
    modalCard: document.querySelector("#qbModal .qb-modal-card"),
    modalForm: document.getElementById("qbModalForm"),
    modalCategory: document.getElementById("qbModalCategory"),
    modalPoints: document.getElementById("qbModalPoints"),
    modalQuestionId: document.getElementById("qbModalQuestionId"),
    modalCellCategory: document.getElementById("qbModalCellCategory"),
    modalCellPoints: document.getElementById("qbModalCellPoints"),
    contentType: document.getElementById("qbContentType"),
    textBlock: document.getElementById("qbTextBlock"),
    imageBlock: document.getElementById("qbImageBlock"),
    questionText: document.getElementById("qbQuestionText"),
    imageUrl: document.getElementById("qbImageUrl"),
    imageCaption: document.getElementById("qbImageCaption"),
    imagePreview: document.getElementById("qbImagePreview"),
    answerText: document.getElementById("qbAnswerText"),
    uploadBtn: document.getElementById("qbUploadBtn"),
    fileInput: document.getElementById("qbFileInput"),
    modalTitle: document.getElementById("qbModalTitle"),
    typeTabs: Array.from(document.querySelectorAll("[data-content-type]")),
    imageViewBtn: document.getElementById("qbImageViewBtn"),
    imageRemoveBtn: document.getElementById("qbImageRemoveBtn"),
    imageStatus: document.getElementById("qbImageStatus"),
    deleteQuestionBtn: document.getElementById("qbDeleteQuestionBtn"),
    mathOpenButtons: Array.from(document.querySelectorAll(".qb-eq-open[data-target]")),
    mathDialog: document.getElementById("qbMathDialog"),
    mathInput: document.getElementById("qbMathInput"),
    mathInline: document.getElementById("qbMathInline"),
    mathPreview: document.getElementById("qbMathPreview"),
    mathOk: document.getElementById("qbMathOk"),
    dialog: document.getElementById("qbDialog"),
    dialogTitle: document.getElementById("qbDialogTitle"),
    dialogMessage: document.getElementById("qbDialogMessage"),
    dialogCancel: document.getElementById("qbDialogCancel"),
    dialogOk: document.getElementById("qbDialogOk"),
    categoryModal: document.getElementById("qbCategoryModal"),
    categoryModalForm: document.getElementById("qbCategoryModalForm"),
    categoryModalTitle: document.getElementById("qbCategoryModalTitle"),
    categoryOldName: document.getElementById("qbCategoryOldName"),
    categoryNameInput: document.getElementById("qbCategoryNameInput"),
    categoryModalError: document.getElementById("qbCategoryModalError"),
    categorySaveBtn: document.getElementById("qbCategorySaveBtn"),
    form: document.getElementById("jeopardyBuilderForm"),
    submitFields: document.getElementById("jeopardyBuilderSubmitFields"),
    submitButton: document.getElementById("jeopardyBuilderSubmitBtn"),
    coverGrid: document.getElementById("jeopardyCoverGrid"),
    coverChooser: document.getElementById("jeopardyCoverChooser"),
    coverInput: document.getElementById("jeopardyCoverInput"),
    chooseCoverBtn: document.getElementById("jeopardyChooseCoverBtn"),
    changeCoverBtn: document.getElementById("jeopardyChangeCoverBtn"),
    chooseCoverText: document.getElementById("jeopardyChooseCoverText"),
    coverStatus: document.getElementById("jeopardyCoverStatus"),
    coverPreview: document.getElementById("jeopardyCoverPreview"),
    coverPreviewImage: document.getElementById("jeopardyCoverPreviewImage"),
    coverPreviewName: document.getElementById("jeopardyCoverPreviewName"),
    coverMediaInput: document.getElementById("jeopardyCoverMediaInput"),
    existingCoverInput: document.getElementById("jeopardyExistingCoverInput"),
    removeCoverInput: document.getElementById("jeopardyRemoveCoverInput"),
    removeCoverBtn: document.getElementById("jeopardyRemoveCoverBtn"),
    saveQuestionBtn: document.getElementById("qbSaveQuestionBtn"),
    titleInput: document.getElementById("jeopardyTitle"),
    descriptionInput: document.getElementById("jeopardyDescription"),
    languageSelect: document.getElementById("jeopardyLanguage"),
    subjectSelect: document.getElementById("jeopardySubjectSelect"),
    gradeSelect: document.getElementById("jeopardyGradeSelect"),
    gradeFields: document.getElementById("jeopardyGradeFields"),
    gradeButtons: Array.from(document.querySelectorAll("[data-grade-option][data-grade-id]")),
    gradeOtherInput: document.getElementById("jeopardyGradeOther"),
    visibilityInputs: Array.from(document.querySelectorAll("[data-visibility-input]")),
    visibilityCards: Array.from(document.querySelectorAll("[data-visibility-card]")),
  };

  let dialogResolver = null;
  const modalReturnFocus = new WeakMap();

  function modalFocusableElements(modal) {
    if (!(modal instanceof HTMLElement)) return [];
    const card = modal.querySelector('[role="dialog"]');
    if (!(card instanceof HTMLElement)) return [];

    return Array.from(card.querySelectorAll(
      'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
    )).filter((element) => element instanceof HTMLElement && !element.closest('[hidden], [inert]') && element.style.display !== 'none');
  }

  function beginModalFocus(modal, preferredTarget = null) {
    if (!(modal instanceof HTMLElement)) return;
    modalReturnFocus.set(modal, document.activeElement instanceof HTMLElement ? document.activeElement : null);

    window.requestAnimationFrame(() => {
      // The dialog is interactive before this frame runs, so anything the operator reached in the
      // meantime would lose focus — and their typing would be redirected into the target below
      if (modal.contains(document.activeElement)) return;

      const card = modal.querySelector('[role="dialog"]');
      const target = preferredTarget instanceof HTMLElement && preferredTarget.style.display !== 'none'
        ? preferredTarget
        : modalFocusableElements(modal)[0] || card;
      target?.focus?.({ preventScroll: true });
    });
  }

  function restoreModalFocus(modal) {
    const target = modalReturnFocus.get(modal);
    modalReturnFocus.delete(modal);

    if (!(target instanceof HTMLElement)) return;

    window.requestAnimationFrame(() => {
      const slot = target.dataset ? target.dataset.slot : "";
      const node = document.contains(target) ? target : (slot && refs.board ? refs.board.querySelector(`[data-slot="${slot}"]`) : null);

      if (node && !node.closest('[hidden], [inert]')) {
        node.focus({ preventScroll: true });
      }
    });
  }

  function topVisibleModal() {
    return [refs.mathDialog, refs.dialog, refs.categoryModal, refs.modal]
      .find((modal) => modal instanceof HTMLElement && !modal.hidden) || null;
  }

  function trapModalFocus(event, modal) {
    const card = modal?.querySelector('[role="dialog"]');
    if (!(card instanceof HTMLElement)) return;

    const focusable = modalFocusableElements(modal);
    if (focusable.length === 0) {
      event.preventDefault();
      card.focus({ preventScroll: true });
      return;
    }

    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    const active = document.activeElement;

    if (event.shiftKey && (active === first || !card.contains(active))) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && (active === last || !card.contains(active))) {
      event.preventDefault();
      first.focus();
    }
  }

  mountFloatingLayers();
  initializeState();
  bindEvents();
  setupEquationTools();
  setupFormBindings();
  renderBoard();
  renderStats();
  captureInitialSnapshot();
  window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
      state.isSubmitting = false;
      state.submitHeldForServerDraft = false;
      updateSubmitActionState();
    }
  });
  const restoredDraft = restoreDraft();
  if (restoredDraft) {
    renderSubjectOptions(String((refs.subjectSelect && refs.subjectSelect.dataset.restoreSubjectId) || (refs.subjectSelect && refs.subjectSelect.value) || ""));
    syncVisibilityToggle();
    syncCoverPreviewFromExisting();
    renderBoard();
    renderStats();
    updateSubmitActionState();
  }
  void restoreServerDraft(restoredDraft);
  initServerErrors();
  document.addEventListener("visibilitychange", () => {
    if (document.visibilityState === "hidden") {
      flushServerDraft({ keepalive: true });
    }
  });

  function toSnakeCase(value) {
    return String(value || "")
      .replace(/([a-z0-9])([A-Z])/g, "$1_$2")
      .replace(/[-\s]+/g, "_")
      .toLowerCase();
  }

  // The plan caps the whole board, not a single edge, so growth is refused on
  // the product. maxCells 0 means the boot carried no cap.
  function boardFits(categories, rows) {
    return !state.maxCells || categories * rows <= state.maxCells;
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

  function label(key, fallback, replacements) {
    const directKey = String(key || "");
    const snakeKey = toSnakeCase(directKey);
    const value = labels && Object.prototype.hasOwnProperty.call(labels, directKey)
      ? labels[directKey]
      : (labels && Object.prototype.hasOwnProperty.call(labels, snakeKey)
          ? labels[snakeKey]
          : null);

    if (typeof value === "string" && value.trim() !== "") {
      return applyReplacements(value, replacements);
    }

    return applyReplacements(String(fallback || ""), replacements);
  }

  function validateImageUpload(file, maxKb) {
    if (typeof window.edugamesImageUploadError === "function") {
      return window.edugamesImageUploadError(file, maxKb, {
        imageTooLarge: label("imageSizeLimit", "Image size must stay below :max."),
        imageInvalidType: label("imageOnly", "Only image files can be uploaded."),
      });
    }

    if (!file) {
      return "";
    }

    if (!String(file.type || "").toLowerCase().startsWith("image/")) {
      return label("imageOnly", "Only image files can be uploaded.");
    }

    const maxBytes = Math.max(1, Number(maxKb || 10240)) * 1024;

    if (Number(file.size || 0) > maxBytes) {
      return label("imageSizeLimit", "Image size must stay below :max.", {
        max: `${Math.ceil(maxBytes / 1024 / 1024)} MB`,
      });
    }

    return "";
  }

  function initializeState() {
    state.minCategories = clampInt(state.minCategories, 1, 5);
    state.maxCategories = clampInt(state.maxCategories, state.minCategories, 5);
    state.minRows = clampInt(state.minRows, 1, 6);
    state.maxRows = clampInt(state.maxRows, state.minRows, 6);
    state.rows = clampInt(state.rows, state.minRows, state.maxRows);
    state.maxCells = Number.isFinite(state.maxCells) && state.maxCells > 0 ? Math.floor(state.maxCells) : 0;

    state.categories = restoredCategories(boot.categories);

    const questions = Array.isArray(boot.questions) ? boot.questions : [];
    questions.forEach((item) => {
      const question = normalizeQuestion(item);
      if (!question) return;
      if (!state.categories.includes(question.category)) {
        state.categories.push(question.category);
      }
      upsertQuestionLocal(question);
    });

    cleanupQuestionsOutsideBoard();
  }

  function bindEvents() {
    if (refs.addColumnBtn) {
      refs.addColumnBtn.addEventListener("click", onAddColumn);
    }
    if (refs.addRowBtn) {
      refs.addRowBtn.addEventListener("click", onAddRow);
    }
    if (refs.removeRowBtn) {
      refs.removeRowBtn.addEventListener("click", onRemoveRow);
    }

    if (refs.playBtn) {
      refs.playBtn.addEventListener("click", (event) => {
        if (refs.playBtn.classList.contains("is-disabled")) {
          event.preventDefault();
          showInfo(label("playDisabled", "Fill every board cell before starting the game."));
        }
      });
    }

    if (refs.contentType) {
      refs.typeTabs.forEach((tab) => {
        tab.addEventListener("click", () => {
          // Only the visible type is saved, but the other one keeps its value so
          // a mis-click never throws away typed text or an uploaded image.
          refs.contentType.value = tab.dataset.contentType === "image" ? "image" : "text";
          toggleModalContentType();
        });
      });

      refs.imageViewBtn?.addEventListener("click", () => {
        const url = heldCellPreviewUrl();
        if (!url) return;

        window.dispatchEvent(new CustomEvent("game-image-preview", {
          detail: { url, name: String(refs.imageUrl.dataset.originalName || "") },
        }));
      });

      refs.imageRemoveBtn?.addEventListener("click", clearCellImage);
    }

    if (refs.uploadBtn && refs.fileInput) {
      refs.uploadBtn.addEventListener("click", () => refs.fileInput.click());
      refs.fileInput.addEventListener("change", uploadImageFromModal);
    }

    if (refs.deleteQuestionBtn) {
      refs.deleteQuestionBtn.addEventListener("click", deleteModalQuestion);
    }
    if (refs.saveQuestionBtn) {
      refs.saveQuestionBtn.addEventListener("click", saveModalQuestion);
    }

    document.querySelectorAll("[data-modal-close]").forEach((element) => {
      element.addEventListener("click", closeModal);
    });
    document.querySelectorAll("[data-category-modal-close]").forEach((element) => {
      element.addEventListener("click", closeCategoryModal);
    });
    document.querySelectorAll("[data-dialog-close]").forEach((element) => {
      element.addEventListener("click", () => closeDialog(false));
    });
    document.querySelectorAll("[data-math-close]").forEach((element) => {
      element.addEventListener("click", closeMathDialog);
    });
    if (refs.dialogCancel) {
      refs.dialogCancel.addEventListener("click", () => closeDialog(false));
    }
    if (refs.dialogOk) {
      refs.dialogOk.addEventListener("click", () => closeDialog(true));
    }
    if (refs.categorySaveBtn) {
      refs.categorySaveBtn.addEventListener("click", submitCategoryRenameFromModal);
    }
    if (refs.categoryNameInput) {
      refs.categoryNameInput.addEventListener("keydown", (event) => {
        if (event.key !== "Enter") {
          return;
        }
        event.preventDefault();
        submitCategoryRenameFromModal();
      });
    }
    if (refs.imageCaption) {
      refs.imageCaption.addEventListener("keydown", (event) => {
        if (event.key !== "Enter") {
          return;
        }
        event.preventDefault();
        saveModalQuestion();
      });
    }

    document.addEventListener("keydown", (event) => {
      const activeModal = topVisibleModal();
      if (event.key === "Tab" && activeModal) {
        trapModalFocus(event, activeModal);
        return;
      }

      if (event.key === "Escape" && refs.mathDialog && !refs.mathDialog.hidden) {
        closeMathDialog();
      } else if (event.key === "Escape" && refs.categoryModal && !refs.categoryModal.hidden) {
        closeCategoryModal();
      } else if (event.key === "Escape" && state.modalOpen) {
        closeModal();
      } else if (event.key === "Escape" && refs.dialog && !refs.dialog.hidden) {
        closeDialog(false);
      }
    });
  }

  function mountFloatingLayers() {
    if (!document.body) {
      return;
    }

    [refs.modal, refs.dialog, refs.categoryModal, refs.mathDialog].forEach((node) => {
      if (!node || node.parentElement === document.body) {
        return;
      }

      document.body.appendChild(node);
    });
  }

  function setupFormBindings() {
    if (refs.form) {
      refs.form.addEventListener("submit", prepareFormSubmit);
      refs.form.addEventListener("keydown", preventImplicitSubmit);
    }

    if (refs.chooseCoverBtn && refs.coverInput) {
      refs.chooseCoverBtn.addEventListener("click", () => refs.coverInput.click());
    }
    if (refs.changeCoverBtn && refs.coverInput) {
      refs.changeCoverBtn.addEventListener("click", () => refs.coverInput.click());
    }

    if (refs.coverInput) {
      refs.coverInput.addEventListener("change", async () => {
        markDirty();
        await uploadSelectedCover();
        updateSubmitActionState();
      });
    }

    if (refs.removeCoverBtn) {
      refs.removeCoverBtn.addEventListener("click", () => {
        markDirty();
        clearCoverPreview();
        updateSubmitActionState();
      });
    }

    if (refs.gradeSelect && refs.subjectSelect) {
      if (Array.isArray(refs.gradeButtons)) {
        refs.gradeButtons.forEach((button) => {
          button.addEventListener("click", () => {
            toggleGradeSelection(String(button.dataset.gradeId || ""));
          });
        });
      }
      refs.gradeSelect.addEventListener("change", () => {
        syncGradeSelection(getSelectedGradeIds());
      });
      document.addEventListener("grade-other-changed", (event) => {
        if (normalizeId(event.detail?.label) !== "") {
          syncGradeSelection([]);
        }

        // The subject list is gated on the grade selection, so it is rebuilt
        // for the free level rather than left empty (SR-01).
        renderSubjectOptions(normalizeId(refs.subjectSelect && refs.subjectSelect.value));
        markDirty();
        updateSubmitActionState();
      });
      refs.subjectSelect.addEventListener("change", () => {
        markDirty();
        updateSubmitActionState();
      });
      syncGradeSelection(getSelectedGradeIds(), { dirty: false });
      renderSubjectOptions(String(refs.subjectSelect.dataset.restoreSubjectId || boot.selectedSubjectId || refs.subjectSelect.value || ""));
    }

    if (refs.titleInput) {
      refs.titleInput.addEventListener("input", () => {
        markDirty();
        updateSubmitActionState();
      });
    }
    if (refs.descriptionInput) {
      refs.descriptionInput.addEventListener("input", () => {
        markDirty();
        updateSubmitActionState();
      });
    }
    if (refs.languageSelect) {
      refs.languageSelect.addEventListener("change", () => {
        markDirty();
        updateSubmitActionState();
      });
    }
    if (Array.isArray(refs.visibilityInputs)) {
      refs.visibilityInputs.forEach((input) => {
        input.addEventListener("change", () => {
          markDirty();
          syncVisibilityToggle();
          updateSubmitActionState();
        });
      });
    }

    syncCoverPreviewFromExisting();
    syncVisibilityToggle();
    updateSubmitActionState();

    window.addEventListener("beforeunload", (event) => {
      if (state.isSubmitting || !hasPendingChanges()) {
        return;
      }

      event.preventDefault();
      event.returnValue = "";
    });
  }

  function captureInitialSnapshot() {
    state.initialSnapshot = serializeBuilderState();
    state.hasUserChanges = false;
    updateSubmitActionState();
  }

  function markDirty() {
    state.hasUserChanges = true;
    state.userInteractedSinceInit = true;
    scheduleDraftPersist();
  }

  function scheduleDraftPersist() {
    if (!draftKey) {
      return;
    }

    if (state.draftTimer) {
      window.clearTimeout(state.draftTimer);
    }

    state.draftTimer = window.setTimeout(() => {
      state.draftTimer = null;
      persistDraft();
    }, 350);
  }

  function setRevision(revision, draftRevision) {
    state.revision = revision;
    state.draftRevision = draftRevision;
    if (refs.revisionInput) refs.revisionInput.value = revision;
    if (refs.draftRevisionInput) refs.draftRevisionInput.value = draftRevision;
  }

  function leaveSavedVersion() {
    if (!state.savedVersion) {
      return;
    }

    state.savedVersion = false;
    window.history?.replaceState?.(window.history.state, "", window.location.pathname);
  }

  function persistDraft() {
    if (!draftKey) {
      return;
    }

    leaveSavedVersion();

    const payload = buildPersistedDraftPayload();

    try {
      const serialized = JSON.stringify(payload);
      if (serialized.length > 300000) {
        removeDraft();
        return;
      }
      writeLocalDraft(payload);
    } catch (_) {
      // Storage can be unavailable in private or restricted browser modes.
    }

    scheduleServerDraftPersist(payload);
  }

  function restoreDraft() {
    if (!draftKey || !restoreDraftEnabled) {
      return false;
    }

    if (!allowDraftRestoreOnSeed && hasServerSeed()) {
      return false;
    }

    const draft = readDraftPayload();
    if (!draft) {
      return false;
    }

    applyDraftPayload(draft);
    state.hasUserChanges = true;
    return draft;
  }

  function readDraftPayload() {
    let draft = null;
    try {
      const raw = localStorage.getItem(draftKey);
      draft = raw ? JSON.parse(raw) : null;
    } catch (_) {
      draft = null;
    }

    if (!draft || typeof draft !== "object") {
      removeDraft();
      return null;
    }

    if (Number(draft.v || 0) !== DRAFT_VERSION) {
      removeDraft();
      return null;
    }

    const ageMs = draftAgeMs(draft.updatedAt);
    if (ageMs === null || ageMs > DRAFT_MAX_AGE_MS) {
      removeDraft();
      return null;
    }

    const draftGameKey = String(draft.gameKey || "").trim();
    if (draftGameKey !== "" && draftGameKey !== String(boot.gameKey || "").trim()) {
      removeDraft();
      return null;
    }

    let shouldRewrite = false;
    if (ageMs > TEMP_MEDIA_DRAFT_MAX_AGE_MS) {
      pruneExpiredTemporaryDraftMedia(draft);
      shouldRewrite = true;
    }

    if (shouldRewrite) {
      localStorage.setItem(draftKey, JSON.stringify(draft));
    }

    return draft;
  }

  function draftAgeMs(updatedAt) {
    const timestamp = Date.parse(String(updatedAt || ""));
    if (!Number.isFinite(timestamp)) {
      return null;
    }

    return Math.max(0, Date.now() - timestamp);
  }

  function pruneExpiredTemporaryDraftMedia(draft) {
    if (draft.cover && typeof draft.cover === "object" && String(draft.cover.mediaId || "") !== "") {
      draft.cover = {
        ...draft.cover,
        mediaId: "",
        previewUrl: "",
        name: "",
        remove: false,
      };
    }

    if (!Array.isArray(draft.questions)) {
      return;
    }

    draft.questions = draft.questions.map((question) => ({
      ...question,
      temp_image_id: "",
      image_name: question && question.temp_image_id ? String(question?.existing_image_name || "") : String(question?.image_name || ""),
      preview_url: question && question.temp_image_id ? String(question?.existing_preview_url || "") : String(question?.preview_url || ""),
      remove_image: question && question.temp_image_id ? false : Boolean(question?.remove_image),
    }));
  }

  function removeDraft() {
    if (!draftKey) {
      return;
    }

    try {
      localStorage.removeItem(draftKey);
    } catch (_) {
      // ignore
    }
  }

  async function restoreServerDraft(localDraft = null) {
    if (!restoreDraftEnabled || !draftLoadUrl) {
      return;
    }

    if (!allowDraftRestoreOnSeed && hasServerSeed()) {
      return;
    }

    const requestId = state.serverDraftRequestId + 1;
    state.serverDraftRequestId = requestId;

    try {
      const url = new URL(draftLoadUrl, window.location.origin);
      url.searchParams.set("game_key", String(boot.gameKey || ""));

      if (contentSetUuid) {
        url.searchParams.set("content_set_uuid", contentSetUuid);
      }

      const { response, payload } = await requestJson(url.toString(), {
        method: "GET",
        headers: {
          Accept: "application/json",
        },
      });

      if (!response.ok || state.serverDraftRequestId !== requestId || state.userInteractedSinceInit) {
        return;
      }

      const serverDraft = payload?.data?.payload;
      if (!serverDraft || typeof serverDraft !== "object") {
        return;
      }

      const preferredDraft = preferredDraftPayload(localDraft, serverDraft);
      if (preferredDraft !== serverDraft) {
        return;
      }

      applyDraftPayload(serverDraft);
      writeLocalDraft(serverDraft);
      state.lastServerDraftSignature = draftPayloadSignature(serverDraft);
      state.pendingServerDraftPayload = null;
      state.pendingServerDraftSignature = "";
      state.hasUserChanges = true;
      renderSubjectOptions(String((refs.subjectSelect && refs.subjectSelect.dataset.restoreSubjectId) || (refs.subjectSelect && refs.subjectSelect.value) || ""));
      syncVisibilityToggle();
      syncCoverPreviewFromExisting();
      renderBoard();
      renderStats();
      updateSubmitActionState();
    } catch (_) {
      // Keep local draft fallback when server draft is unavailable.
    }
  }

  function preferredDraftPayload(localDraft, serverDraft) {
    if (!localDraft) {
      return serverDraft;
    }

    const localAge = draftAgeMs(localDraft?.updatedAt);
    const serverAge = draftAgeMs(serverDraft?.updatedAt);

    if (localAge === null) {
      return serverDraft;
    }

    if (serverAge === null) {
      return localDraft;
    }

    return serverAge <= localAge ? serverDraft : localDraft;
  }

  function buildPersistedDraftPayload() {
    return {
      ...buildDraftPayload(),
      updatedAt: new Date().toISOString(),
    };
  }

  function buildDraftPayload() {
    return {
      title: String((refs.titleInput && refs.titleInput.value) || "").slice(0, 150),
      description: String((refs.descriptionInput && refs.descriptionInput.value) || "").slice(0, 1000),
      language: String((refs.languageSelect && refs.languageSelect.value) || "").slice(0, 10),
      grade_ids: getSelectedGradeIds(),
      subject_id: String((refs.subjectSelect && refs.subjectSelect.value) || ""),
      visibility: getSelectedVisibility() === "public" ? "public" : "private",
      rows: Number(state.rows || 0),
      pointStep: Number(state.pointStep || 0),
      categories: state.categories.map((category) => normalizeCategory(category)),
      cover: {
        mediaId: refs.coverMediaInput ? String(refs.coverMediaInput.value || "") : "",
        existingMediaId: refs.existingCoverInput ? String(refs.existingCoverInput.value || "") : "",
        remove: refs.removeCoverInput ? refs.removeCoverInput.value === "1" : false,
        previewUrl: refs.coverPreviewImage ? String(refs.coverPreviewImage.getAttribute("src") || "") : "",
        name: refs.coverPreviewName ? String(refs.coverPreviewName.textContent || "") : "",
      },
      questions: Array.from(state.questionsById.values()).map((question) => ({
        persistedId: String(question.persistedId || ""),
        category: normalizeCategory(question.category),
        points: Number(question.points || 0),
        content_type: question.content_type === "image" ? "image" : "text",
        prompt: String(question.content || "").slice(0, 2000),
        caption: String(question.image_caption || "").slice(0, 255),
        answer: String(question.answer_text || "").slice(0, 2000),
      existing_media_id: String(question.existing_media_id || ""),
      existing_image_name: String(question.existing_image_name || ""),
      existing_preview_url: String(question.existing_preview_url || ""),
      temp_image_id: String(question.temp_image_id || ""),
      image_name: String(question.image_name || ""),
      preview_url: String(question.preview_url || ""),
      remove_image: Boolean(question.remove_image),
      })),
      gameKey: String(boot.gameKey || ""),
      ...(contentSetUuid ? { revision: state.draftRevision } : {}),
      v: DRAFT_VERSION,
    };
  }

  function applyDraftPayload(draft) {
    setRevision(String(draft.revision ?? ""), String(draft.revision ?? ""));
    if (refs.titleInput) refs.titleInput.value = String(draft.title || "");
    if (refs.descriptionInput) refs.descriptionInput.value = String(draft.description || "");
    if (refs.languageSelect && draft.language) {
      refs.languageSelect.value = String(draft.language || "");
      refs.languageSelect.dispatchEvent(new CustomEvent("jeopardy-language-restore", { bubbles: true, detail: refs.languageSelect.value }));
    }

    syncGradeSelection(Array.isArray(draft.grade_ids) ? draft.grade_ids : [], { dirty: false });

    if (refs.subjectSelect) {
      refs.subjectSelect.dataset.restoreSubjectId = String(draft.subject_id || "");
    }

    if (Array.isArray(refs.visibilityInputs)) {
      refs.visibilityInputs.forEach((input) => {
        input.checked = String(input.value) === (draft.visibility === "public" ? "public" : "private");
      });
    }

    if (Number.isFinite(Number(draft.rows))) {
      state.rows = clampInt(Number(draft.rows), state.minRows, state.maxRows);
    }
    if (Number.isFinite(Number(draft.pointStep)) && Number(draft.pointStep) > 0) {
      state.pointStep = Number(draft.pointStep);
    }

    const categories = Array.isArray(draft.categories)
      ? draft.categories.map(normalizeCategory).filter(Boolean)
      : [];
    if (categories.length > 0) {
      updateCategoriesFromServer(categories);
    }

    state.questionsById.clear();
    state.slotToId.clear();
    if (Array.isArray(draft.questions)) {
      draft.questions.forEach((question) => upsertQuestionLocal(question));
    }

    const cover = draft.cover && typeof draft.cover === "object" ? draft.cover : {};
    if (refs.coverMediaInput) refs.coverMediaInput.value = String(cover.mediaId || "");
    if (refs.existingCoverInput) refs.existingCoverInput.value = String(cover.existingMediaId || "");
    if (refs.removeCoverInput) refs.removeCoverInput.value = cover.remove ? "1" : "0";
    if (refs.coverPreviewImage) refs.coverPreviewImage.src = String(cover.previewUrl || "");
    if (refs.coverPreviewName) refs.coverPreviewName.textContent = String(cover.name || "");
  }

  function writeLocalDraft(payload) {
    if (!draftKey) {
      return;
    }

    try {
      localStorage.setItem(draftKey, JSON.stringify(payload));
    } catch (_) {
      // ignore
    }
  }

  function draftPayloadSignature(payload) {
    const source = payload && typeof payload === "object"
      ? payload
      : buildDraftPayload();

    const normalized = { ...source };
    delete normalized.updatedAt;

    return JSON.stringify(normalized);
  }

  function scheduleServerDraftPersist(payload) {
    if (!draftSyncUrl || state.serverDraftSuperseded) {
      return;
    }

    const signature = draftPayloadSignature(payload);
    if (signature === state.lastServerDraftSignature) {
      return;
    }

    state.pendingServerDraftPayload = payload;
    state.pendingServerDraftSignature = signature;

    if (state.serverDraftTimer) {
      window.clearTimeout(state.serverDraftTimer);
    }

    state.serverDraftTimer = window.setTimeout(() => {
      state.serverDraftTimer = null;
      void persistDraftToServer(state.pendingServerDraftPayload || payload);
    }, draftServerDebounceMs);
  }

  function stopServerDraftSync(message) {
    if (state.serverDraftSuperseded) {
      return;
    }

    state.serverDraftSuperseded = true;
    window.clearTimeout(state.serverDraftTimer);
    state.serverDraftTimer = null;
    state.pendingServerDraftPayload = null;
    state.pendingServerDraftSignature = "";

    const notice = label("draftSuperseded", String(message || "")).trim();
    if (notice) {
      window.dispatchEvent(new CustomEvent("toast", { detail: { type: "warning", message: notice } }));
    }
  }

  async function persistDraftToServer(payload, options = {}) {
    if (!draftSyncUrl || state.isSubmitting || state.serverDraftSuperseded) {
      return;
    }

    const signature = draftPayloadSignature(payload);
    if (!options.force && signature === state.lastServerDraftSignature) {
      return;
    }

    const write = requestJson(draftSyncUrl, {
      method: "PUT",
      keepalive: options.keepalive === true,
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        "X-CSRF-TOKEN": csrfToken(),
      },
      body: JSON.stringify({
        game_key: String(boot.gameKey || ""),
        content_set_uuid: contentSetUuid || null,
        payload,
      }),
    }, { onCsrfMismatch: "refresh" });
    state.serverDraftWrites.add(write);

    try {
      const { response, payload: responsePayload } = await write;

      if (response.status === 409) {
        stopServerDraftSync(responsePayload && responsePayload.message);
      } else if (response.ok) {
        state.lastServerDraftSignature = signature;
        if (state.pendingServerDraftSignature === signature) {
          state.pendingServerDraftPayload = null;
          state.pendingServerDraftSignature = "";
        }
      }
    } catch (_) {
      // Keep localStorage fallback when autosave request fails.
    } finally {
      state.serverDraftWrites.delete(write);
    }
  }

  function flushServerDraft(options = {}) {
    if (!draftSyncUrl || state.isSubmitting || state.savedVersion || !hasPendingChanges()) {
      return;
    }

    if (state.serverDraftTimer) {
      window.clearTimeout(state.serverDraftTimer);
      state.serverDraftTimer = null;
    }

    const payload = buildPersistedDraftPayload();
    writeLocalDraft(payload);
    state.pendingServerDraftPayload = payload;
    state.pendingServerDraftSignature = draftPayloadSignature(payload);

    void persistDraftToServer(payload, options);
  }

  async function clearServerDraft() {
    if (!draftClearUrl) {
      return;
    }

    try {
      const { response } = await requestJson(draftClearUrl, {
        method: "DELETE",
        headers: {
          Accept: "application/json",
          "Content-Type": "application/json",
          "X-CSRF-TOKEN": csrfToken(),
        },
        body: JSON.stringify({
          game_key: String(boot.gameKey || ""),
          content_set_uuid: contentSetUuid || null,
        }),
      }, { onCsrfMismatch: "reload" });

      if (response.ok) {
        state.pendingServerDraftPayload = null;
        state.pendingServerDraftSignature = "";
        state.lastServerDraftSignature = "";
      }
    } catch (_) {
      // ignore
    }
  }

  function hasServerSeed() {
    return String((refs.titleInput && refs.titleInput.value) || "").trim() !== ""
      || (Array.isArray(boot.questions) && boot.questions.length > 0)
      || Boolean(boot.coverPreviewUrl || boot.coverMediaId);
  }

  function getSelectedCoverMarker() {
    if (refs.coverMediaInput && refs.coverMediaInput.value) {
      return `temp:${refs.coverMediaInput.value}`;
    }

    if (refs.removeCoverInput && refs.removeCoverInput.value === "1") {
      return "__removed__";
    }

    return String(boot.coverPreviewUrl || boot.coverName || "");
  }

  function serializeBuilderState() {
    const questions = Array.from(state.questionsById.values())
      .map((question) => ({
        category: normalizeCategory(question.category),
        points: Number(question.points || 0),
        content_type: question.content_type === "image" ? "image" : "text",
        content: String(question.content || "").trim(),
        image_caption: String(question.image_caption || "").trim(),
        answer_text: String(question.answer_text || "").trim(),
        existing_media_id: String(question.existing_media_id || ""),
        existing_image_name: String(question.existing_image_name || ""),
        existing_preview_url: String(question.existing_preview_url || ""),
        temp_image_id: String(question.temp_image_id || ""),
        image_name: String(question.image_name || ""),
        preview_url: String(question.preview_url || ""),
        remove_image: Boolean(question.remove_image),
      }))
      .sort((left, right) => {
        const categoryCompare = String(left.category).localeCompare(String(right.category));
        if (categoryCompare !== 0) {
          return categoryCompare;
        }
        return Number(left.points || 0) - Number(right.points || 0);
      });

    return JSON.stringify({
      title: String((refs.titleInput && refs.titleInput.value) || "").trim(),
      description: String((refs.descriptionInput && refs.descriptionInput.value) || "").trim(),
      language: String((refs.languageSelect && refs.languageSelect.value) || "").trim(),
      grade_id: String((refs.gradeSelect && refs.gradeSelect.value) || "").trim(),
      grade_ids: getSelectedGradeIds(),
      subject_id: String((refs.subjectSelect && refs.subjectSelect.value) || "").trim(),
      visibility: getSelectedVisibility(),
      rows: Number(state.rows || 0),
      pointStep: Number(state.pointStep || 0),
      categories: state.categories.map((category) => normalizeCategory(category)),
      cover: getSelectedCoverMarker(),
      questions,
    });
  }

  function hasPendingChanges() {
    return serializeBuilderState() !== state.initialSnapshot;
  }

  function setupEquationTools() {
    if (Array.isArray(refs.mathOpenButtons)) {
      refs.mathOpenButtons.forEach((button) => {
        button.addEventListener("click", (event) => {
          event.preventDefault();
          openMathDialog(button.getAttribute("data-target"));
        });
      });
    }

    if (refs.mathInput) {
      refs.mathInput.addEventListener("input", renderMathDialogPreview);
    }
    if (refs.mathInline) {
      refs.mathInline.addEventListener("change", renderMathDialogPreview);
    }

    if (refs.mathOk) {
      refs.mathOk.addEventListener("click", applyMathDialog);
    }
  }

  function openMathDialog(targetId) {
    if (!refs.mathDialog || !refs.mathInput || !refs.mathPreview) return;
    const textarea = document.getElementById(String(targetId || ""));
    if (!textarea) return;

    const start = Number.isFinite(textarea.selectionStart) ? textarea.selectionStart : textarea.value.length;
    const end = Number.isFinite(textarea.selectionEnd) ? textarea.selectionEnd : start;
    const selectedText = textarea.value.slice(start, end).trim();

    state.mathTargetId = String(targetId || "");
    state.mathSelectionStart = start;
    state.mathSelectionEnd = end;

    const normalized = normalizeMathInput(selectedText);
    refs.mathInput.value = normalized || "2 xx 2/(3*x^2)";
    if (refs.mathInline) {
      refs.mathInline.checked = true;
    }

    beginModalFocus(refs.mathDialog, refs.mathInput);
    refs.mathDialog.hidden = false;
    renderMathDialogPreview();

    window.requestAnimationFrame(() => {
      refs.mathInput.focus();
      if (typeof refs.mathInput.select === "function") {
        refs.mathInput.select();
      }
    });
  }

  function closeMathDialog() {
    if (!refs.mathDialog || refs.mathDialog.hidden) return;
    refs.mathDialog.hidden = true;
    state.mathTargetId = "";
    restoreModalFocus(refs.mathDialog);
  }

  function renderMathDialogPreview() {
    if (!refs.mathPreview || !refs.mathInput) return;
    const raw = String(refs.mathInput.value || "").trim();
    if (!raw) {
      refs.mathPreview.textContent = "";
      return;
    }

    if (window.QuizMathJax && typeof window.QuizMathJax.renderAscii === "function") {
      const inline = refs.mathInline ? refs.mathInline.checked : true;
      window.QuizMathJax.renderAscii(refs.mathPreview, raw, { display: !inline });
      return;
    }

    refs.mathPreview.textContent = "`" + raw + "`";
  }

  function applyMathDialog() {
    if (!refs.mathInput) return;
    const target = document.getElementById(state.mathTargetId);
    if (!target) {
      closeMathDialog();
      return;
    }

    const raw = String(refs.mathInput.value || "").trim();
    if (!raw) {
      showInfo(label("mathRequired", "Enter a formula."));
      refs.mathInput.focus();
      return;
    }

    const inline = refs.mathInline ? refs.mathInline.checked : true;
    const wrapped = "`" + normalizeMathInput(raw) + "`";
    const value = inline ? wrapped : ("\n" + wrapped + "\n");

    replaceAtRange(
      target,
      state.mathSelectionStart,
      state.mathSelectionEnd,
      value,
    );

    closeMathDialog();
    target.focus({ preventScroll: true });
  }

  function replaceAtRange(textarea, start, end, value) {
    if (!textarea) return;
    const safeStart = Math.max(0, Number(start || 0));
    const safeEnd = Math.max(safeStart, Number(end || safeStart));
    const before = textarea.value.slice(0, safeStart);
    const after = textarea.value.slice(safeEnd);
    const insert = String(value || "");

    textarea.value = before + insert + after;
    const caret = before.length + insert.length;
    if (typeof textarea.setSelectionRange === "function") {
      textarea.setSelectionRange(caret, caret);
    }
    textarea.dispatchEvent(new Event("input", { bubbles: true }));
  }

  function normalizeMathInput(value) {
    const cleaned = String(value || "")
      .replace(/^`+/, "")
      .replace(/`+$/, "")
      .trim();
    return cleaned
      .replace(/[\u00D7\u2715\u2716]/g, " xx ")
      .replace(/[\u00F7]/g, "/")
      .replace(/\s{2,}/g, " ");
  }

  function normalizeCategory(value) {
    return jeopardyCategoryName(value);
  }

  function normalizeId(value) {
    return String(value ?? "").trim();
  }

  function getSelectedGradeIds() {
    if (refs.gradeFields) {
      const values = Array.from(refs.gradeFields.querySelectorAll('input[name="grade_ids[]"]'))
        .map((input) => normalizeId(input.value))
        .filter(Boolean);

      return Array.from(new Set(values));
    }

    const bootGradeIds = Array.isArray(boot.selectedGradeIds)
      ? boot.selectedGradeIds.map(normalizeId).filter(Boolean)
      : [];

    if (bootGradeIds.length > 0) {
      return Array.from(new Set(bootGradeIds));
    }

    const single = normalizeId(refs.gradeSelect && refs.gradeSelect.value);
    return single ? [single] : [];
  }

  function syncGradeSelection(gradeIds, options = {}) {
    const values = Array.from(new Set((Array.isArray(gradeIds) ? gradeIds : [])
      .map(normalizeId)
      .filter(Boolean)));

    if (refs.gradeSelect) {
      refs.gradeSelect.value = values[0] || "";
    }

    if (refs.gradeFields) {
      refs.gradeFields.replaceChildren();
      values.forEach((gradeId) => {
        const input = document.createElement("input");
        input.type = "hidden";
        input.name = "grade_ids[]";
        input.value = gradeId;
        refs.gradeFields.appendChild(input);
      });
    }

    if (Array.isArray(refs.gradeButtons)) {
      refs.gradeButtons.forEach((button) => {
        const selected = values.includes(normalizeId(button.dataset.gradeId));
        button.setAttribute("aria-pressed", selected ? "true" : "false");
        button.classList.toggle("border-brand-400", selected);
        button.classList.toggle("bg-brand-50", selected);
        button.classList.toggle("text-brand-600", selected);
        button.classList.toggle("ring-3", selected);
        button.classList.toggle("ring-brand-500/10", selected);
        button.classList.toggle("dark:bg-brand-500/10", selected);
        button.classList.toggle("dark:text-brand-300", selected);
        button.classList.toggle("border-gray-200", !selected);
        button.classList.toggle("bg-white", !selected);
        button.classList.toggle("text-gray-600", !selected);
        button.classList.toggle("hover:bg-gray-50", !selected);
        button.classList.toggle("dark:border-gray-700", !selected);
        button.classList.toggle("dark:bg-gray-900", !selected);
        button.classList.toggle("dark:text-gray-300", !selected);
        button.classList.toggle("dark:hover:bg-white/5", !selected);
      });
    }

    if (options.dirty !== false) {
      markDirty();
    }

    renderSubjectOptions(refs.subjectSelect ? refs.subjectSelect.value : "");
    updateSubmitActionState();
  }

  function gradeOtherLabel() {
    return normalizeId(refs.gradeOtherInput ? refs.gradeOtherInput.value : "");
  }

  function toggleGradeSelection(gradeId) {
    const normalized = normalizeId(gradeId);
    if (!normalized) return;

    // One selection at a time (O-366): the island owns the label, so clearing
    // it here goes through the island rather than through the input.
    if (gradeOtherLabel() !== "") {
      document.dispatchEvent(new CustomEvent("jeopardy-clear-grade-other"));
    }

    const selected = new Set(getSelectedGradeIds());
    if (selected.has(normalized)) {
      selected.delete(normalized);
    } else {
      selected.add(normalized);
    }

    syncGradeSelection(Array.from(selected));
  }

  function matchesGrade(subject, gradeId) {
    const gradeIds = Array.isArray(subject && subject.grade_ids)
      ? subject.grade_ids.map(normalizeId).filter(Boolean)
      : [];

    if (gradeIds.length > 0) {
      return gradeIds.includes(gradeId);
    }

    return normalizeId(subject && subject.grade_id) === gradeId;
  }

  function subjectOptionsForGrades(gradeIds) {
    if (gradeIds.length === 0) {
      // A free level has no grade->subject association, so the whole catalogue
      // is offered rather than none (O-366, SR-01).
      return gradeOtherLabel() !== "" ? subjectsCatalog.slice() : [];
    }

    return subjectsCatalog.filter((subject) => {
      if (subject && subject.is_fallback === true) {
        return true;
      }

      return gradeIds.some((gradeId) => matchesGrade(subject, gradeId));
    });
  }

  function renderSubjectOptions(preferredSubjectId) {
    if (!refs.subjectSelect || !refs.gradeSelect) return;

    const gradeIds = getSelectedGradeIds();
    const subjectId = normalizeId(preferredSubjectId);
    const options = subjectOptionsForGrades(gradeIds);

    refs.subjectSelect.replaceChildren();

    const placeholder = document.createElement("option");
    placeholder.value = "";
    placeholder.textContent = gradeIds.length > 0
      ? label("selectSubject", "Fanni tanlang")
      : label("selectGradeFirst", "Avval sinfni tanlang");
    refs.subjectSelect.appendChild(placeholder);

    options.forEach((subject) => {
      const option = document.createElement("option");
      option.value = normalizeId(subject.id);
      option.textContent = String(subject.name || "");
      refs.subjectSelect.appendChild(option);
    });

    const hasPreferred = options.some((subject) => normalizeId(subject.id) === subjectId);
    refs.subjectSelect.disabled = gradeIds.length === 0 && gradeOtherLabel() === "";
    refs.subjectSelect.value = hasPreferred ? subjectId : "";
    updateSubmitActionState();
  }

  function syncCoverPreviewFromExisting() {
    if (!refs.coverPreview) return;

    const url = String((refs.coverPreviewImage && refs.coverPreviewImage.getAttribute("src")) || boot.coverPreviewUrl || "");
    const name = String((refs.coverPreviewName && refs.coverPreviewName.textContent) || boot.coverName || "");
    const removed = refs.removeCoverInput ? refs.removeCoverInput.value === "1" : false;

    if (!url || removed) {
      refs.coverPreview.hidden = true;
      syncCoverControls("");
      return;
    }

    if (refs.coverPreviewImage) {
      refs.coverPreviewImage.src = url;
    }
    if (refs.coverPreviewName) {
      refs.coverPreviewName.textContent = name || label("coverSelected", "Muqova tanlandi");
    }
    refs.coverPreview.hidden = false;
    syncCoverControls(name || label("coverSelected", "Cover selected"));
  }

  async function uploadSelectedCover() {
    if (!refs.coverInput || !refs.coverPreview || !refs.coverPreviewImage) return;

    const file = refs.coverInput.files && refs.coverInput.files[0];
    if (!file) {
      syncCoverPreviewFromExisting();
      return;
    }

    const uploadError = validateImageUpload(file, coverMaxKb);
    if (uploadError) {
      showInfo(uploadError);
      refs.coverInput.value = "";
      return;
    }

    const previousCover = currentCoverState();
    let coverAccepted = false;
    const objectUrl = replaceCoverObjectUrl(file);
    if (refs.coverPreviewName) {
      refs.coverPreviewName.textContent = file.name;
    }
    refs.coverPreview.hidden = false;
    if (refs.removeCoverInput) {
      refs.removeCoverInput.value = "0";
    }
    syncCoverControls(file.name);

    if (!urls.coverUpload) {
      return;
    }

    const form = new FormData();
    form.append("image", file);
    if (refs.coverMediaInput && refs.coverMediaInput.value) {
      form.append(mediaFieldName("replace_media", refs.coverMediaInput.value), refs.coverMediaInput.value);
    }

    state.coverUploading = true;
    syncCoverControls(label("uploading", "Uploading..."));

    try {
      const response = await fetch(String(urls.coverUpload), {
        method: "POST",
        body: form,
        credentials: "same-origin",
        headers: {
          Accept: "application/json",
          "X-CSRF-TOKEN": csrfToken(),
          "X-Requested-With": "XMLHttpRequest",
        },
      });
      const data = await response.json().catch(() => ({}));

      const coverProcessing = String(data?.data?.state || "") === "processing";

      if (!response.ok || !data?.data?.media_uuid || (!data?.data?.preview_url && !coverProcessing)) {
        throw new Error(firstErrorMessage(data) || label("uploadFailed", "Image upload failed."));
      }

      coverAccepted = true;

      if (refs.coverMediaInput) {
        refs.coverMediaInput.value = String(data.data.media_uuid);
      }

      if (coverProcessing) {
        const watched = await followTemporaryImageState(String(data.data.media_uuid));

        if (watched.state === "processing") {
          showInfo(label("imageProcessing", "Checking the image..."));

          return;
        }

        if (watched.state !== "ready") {
          if (refs.coverMediaInput) {
            refs.coverMediaInput.value = "";
          }

          throw new Error(watched.message || label("uploadFailed", "Image upload failed."));
        }

        data.data.preview_url = watched.previewUrl;
      }

      if (refs.coverPreviewImage) {
        refs.coverPreviewImage.src = String(data.data.preview_url);
      }
      if (state.coverObjectUrl) {
        URL.revokeObjectURL(state.coverObjectUrl);
        state.coverObjectUrl = "";
      }
      if (refs.coverPreviewName) {
        refs.coverPreviewName.textContent = String(data.data.original_name || file.name);
      }
      refs.coverInput.value = "";
      syncCoverControls(String(data.data.original_name || file.name));
    } catch (error) {
      restoreCoverState(coverAccepted
        ? refusedCoverState(previousCover, { previewUrl: savedCoverPreviewUrl, name: savedCoverName })
        : previousCover);
      showInfo(error && error.message ? error.message : label("uploadFailed", "Image upload failed."));
    } finally {
      state.coverUploading = false;
      scheduleDraftPersist();
    }
  }

  function currentCoverState() {
    return {
      mediaId: refs.coverMediaInput ? String(refs.coverMediaInput.value || "") : "",
      existingMediaId: refs.existingCoverInput ? String(refs.existingCoverInput.value || "") : "",
      remove: refs.removeCoverInput ? String(refs.removeCoverInput.value || "0") : "0",
      previewUrl: refs.coverPreviewImage ? String(refs.coverPreviewImage.getAttribute("src") || "") : "",
      name: refs.coverPreviewName ? String(refs.coverPreviewName.textContent || "") : "",
      hidden: refs.coverPreview ? refs.coverPreview.hidden : true,
    };
  }

  function restoreCoverState(cover) {
    if (state.coverObjectUrl) {
      URL.revokeObjectURL(state.coverObjectUrl);
      state.coverObjectUrl = "";
    }
    if (refs.coverInput) refs.coverInput.value = "";
    if (refs.coverMediaInput) refs.coverMediaInput.value = String(cover.mediaId || "");
    if (refs.existingCoverInput) refs.existingCoverInput.value = String(cover.existingMediaId || "");
    if (refs.removeCoverInput) refs.removeCoverInput.value = String(cover.remove || "0");
    if (refs.coverPreviewImage) refs.coverPreviewImage.src = String(cover.previewUrl || "");
    if (refs.coverPreviewName) refs.coverPreviewName.textContent = String(cover.name || "");
    if (refs.coverPreview) refs.coverPreview.hidden = Boolean(cover.hidden) || !cover.previewUrl;
    syncCoverControls(cover.hidden ? "" : String(cover.name || label("coverSelected", "Cover selected")));
  }

  function replaceCoverObjectUrl(file) {
    if (state.coverObjectUrl) {
      URL.revokeObjectURL(state.coverObjectUrl);
      state.coverObjectUrl = "";
    }

    const objectUrl = URL.createObjectURL(file);
    state.coverObjectUrl = objectUrl;
    refs.coverPreviewImage.src = objectUrl;

    return objectUrl;
  }

  function clearCoverPreview() {
    const tempMediaId = refs.coverMediaInput ? String(refs.coverMediaInput.value || "") : "";
    const existingMediaId = refs.existingCoverInput ? String(refs.existingCoverInput.value || "") : "";

    if (refs.coverInput) {
      refs.coverInput.value = "";
    }
    if (state.coverObjectUrl) {
      URL.revokeObjectURL(state.coverObjectUrl);
      state.coverObjectUrl = "";
    }
    if (tempMediaId) {
      void destroyTemporaryMedia(tempMediaId);
    }

    if (tempMediaId && existingMediaId) {
      if (refs.removeCoverInput) {
        refs.removeCoverInput.value = "0";
      }
      if (refs.coverMediaInput) {
        refs.coverMediaInput.value = "";
      }
      if (refs.coverPreviewImage) {
        refs.coverPreviewImage.src = savedCoverPreviewUrl;
      }
      if (refs.coverPreviewName) {
        refs.coverPreviewName.textContent = savedCoverName || label("coverSelected", "Cover selected");
      }
      if (refs.coverPreview) {
        refs.coverPreview.hidden = savedCoverPreviewUrl === "";
      }
      syncCoverControls(savedCoverName || label("coverSelected", "Cover selected"));
      return;
    }

    if (refs.removeCoverInput) {
      refs.removeCoverInput.value = "1";
    }
    if (refs.coverMediaInput) {
      refs.coverMediaInput.value = "";
    }
    if (refs.coverPreview) {
      refs.coverPreview.hidden = true;
    }
    syncCoverControls("");
  }

  function syncCoverControls(fileName) {
    const hasCover = Boolean(fileName);
    if (refs.coverGrid) {
      refs.coverGrid.dataset.hasCover = hasCover ? "1" : "0";
    }
    if (refs.coverChooser) {
      refs.coverChooser.hidden = hasCover;
    }
    if (refs.chooseCoverText) {
      refs.chooseCoverText.textContent = hasCover
        ? label("updateCover", "Update cover image")
        : label("uploadCover", "Upload cover image");
    }
    if (refs.coverStatus) {
      refs.coverStatus.textContent = hasCover
        ? String(fileName)
        : label("coverNone", "No cover selected");
    }
  }

  function firstErrorMessage(payload) {
    if (!payload || typeof payload !== "object") {
      return "";
    }

    if (typeof payload.message === "string" && payload.message.trim() !== "") {
      return payload.message.trim();
    }

    const errors = Object.values(payload.errors || {}).flat();
    return typeof errors[0] === "string" ? errors[0] : "";
  }

  function prepareFormSubmit(event) {
    if (event) {
      event.preventDefault();
    }

    if (state.isSubmitting || state.submitHeldForServerDraft) {
      return false;
    }

    state.submissionAttempted = true;

    const blocker = submitBlocker();
    if (blocker) {
      updateSubmitActionState();
      void blocker();
      return false;
    }

    state.isSubmitting = true;
    updateSubmitActionState();
    void postForm();

    return false;
  }

  function submitBlocker() {
    const [first] = collectErrors();

    if (first) {
      return () => revealError(first);
    }

    if (boot.isEdit && !rejectedSubmission && !state.hasUserChanges && !hasPendingChanges()) {
      return notifyNoChanges;
    }

    return null;
  }

  async function postForm() {
    const pendingWrites = new Set([...state.serverDraftWrites, ...state.categoryWrites]);

    if (pendingWrites.size > 0) {
      state.submitHeldForServerDraft = true;
      updateSubmitActionState();
      await waitForPendingWrites(pendingWrites, DRAFT_WRITE_SUBMIT_WAIT_MS, window);
    }

    const blocker = submitBlocker();
    if (blocker) {
      state.isSubmitting = false;
      state.submitHeldForServerDraft = false;
      updateSubmitActionState();
      void blocker();
      return false;
    }

    syncCoverMediaFieldNames();
    buildSubmitFields();

    if (!refs.form) {
      return false;
    }

    window.HTMLFormElement.prototype.submit.call(refs.form);

    return true;
  }

  function buildSubmitFields() {
    if (!refs.submitFields) {
      return;
    }

    refs.submitFields.replaceChildren();

    appendHiddenField("game_key", String(boot.gameKey || "jeopardy"));
    appendHiddenField("board_rows", String(state.rows));
    appendHiddenField("point_step", String(state.pointStep));

    state.categories.forEach((category, index) => {
      appendHiddenField(`categories[${index}]`, category);
    });

    const questions = Array.from(state.questionsById.values())
      .sort((left, right) => {
        const leftCategoryIndex = state.categories.indexOf(left.category);
        const rightCategoryIndex = state.categories.indexOf(right.category);
        if (leftCategoryIndex !== rightCategoryIndex) {
          return leftCategoryIndex - rightCategoryIndex;
        }
        return Number(left.points || 0) - Number(right.points || 0);
      });

    questions.forEach((question, index) => {
      if (question.persistedId) {
        appendHiddenField(`questions[${index}][id]`, String(question.persistedId));
      }
      appendHiddenField(`questions[${index}][category]`, question.category);
      appendHiddenField(`questions[${index}][points]`, String(question.points));
      appendHiddenField(`questions[${index}][content_type]`, question.content_type);
      appendHiddenField(`questions[${index}][prompt]`, question.content || "");
      appendHiddenField(`questions[${index}][caption]`, question.image_caption || "");
      appendHiddenField(`questions[${index}][answer]`, question.answer_text || "");
      const existingMedia = question.existing_media_id || "";
      const tempMedia = question.temp_image_id || "";
      appendHiddenField(`questions[${index}][${mediaFieldName("existing_media", existingMedia)}]`, existingMedia);
      appendHiddenField(`questions[${index}][${mediaFieldName("temp_image", tempMedia)}]`, tempMedia);
      appendHiddenField(`questions[${index}][remove_image]`, question.remove_image ? "1" : "0");
    });
  }

  function notifyNoChanges() {
    const message = label("noChanges", "No changes to save.");
    window.dispatchEvent(new CustomEvent("toast", { detail: { type: "info", message } }));
  }

  function fieldAnchor(name) {
    return refs.form ? refs.form.querySelector(`[data-builder-field="${name}"]`) : null;
  }

  function fieldFocus(name) {
    if (name === "title") return refs.titleInput;
    if (name === "description") return refs.descriptionInput;
    if (name === "grade") return refs.gradeButtons[0] || null;
    if (name === "cover") return refs.coverChooser && refs.coverChooser.hidden ? refs.changeCoverBtn : refs.chooseCoverBtn;
    if (name === "language") return fieldAnchor("language")?.querySelector("button") || null;
    if (name === "subject") return refs.subjectSelect;
    if (name === "visibility") return refs.visibilityInputs.find((input) => input.checked) || refs.visibilityInputs[0] || null;
    return null;
  }

  function headerCell(index) {
    return refs.board ? refs.board.querySelector(`.qb-header-cell[data-index="${Number(index)}"]`) : null;
  }

  function slotCell(slot) {
    return refs.board ? refs.board.querySelector(`[data-slot="${slot}"]`) : null;
  }

  function withResolvers(entry) {
    const target = entry.target || {};

    if (target.type === "category") {
      return {
        ...entry,
        resolveAnchor: () => headerCell(target.index),
        resolveFocus: () => headerCell(target.index)?.querySelector(".qb-category-input") || null,
      };
    }

    if (target.type === "slot") {
      return {
        ...entry,
        resolveAnchor: () => slotCell(target.slot),
        resolveFocus: () => slotCell(target.slot),
      };
    }

    return {
      ...entry,
      scrollTo: "anchor",
      resolveAnchor: () => fieldAnchor(target.name),
      resolveFocus: () => fieldFocus(target.name),
    };
  }

  function collectErrors() {
    const entries = collectJeopardyErrors({
      title: refs.titleInput ? refs.titleInput.value : "",
      description: refs.descriptionInput ? refs.descriptionInput.value : "",
      gradeCount: getSelectedGradeIds().length,
      gradeOther: gradeOtherLabel(),
      coverUploading: state.coverUploading,
      language: refs.languageSelect ? refs.languageSelect.value : "",
      languageCodes,
      subjectId: refs.subjectSelect ? refs.subjectSelect.value : "",
      subjectIds: subjectOptionsForGrades(getSelectedGradeIds()).map((subject) => normalizeId(subject.id)),
      categories: state.categories,
      rows: state.rows,
      minCategories: state.minCategories,
      maxCategories: state.maxCategories,
      maxCells: state.maxCells,
      questionAt: (index, level) => getQuestionBySlot(state.categories[index], level * state.pointStep),
    }, (key, replacements) => label(key, key, replacements)).map(withResolvers);

    return mergeServerErrors(entries, state.serverErrors);
  }

  function revealedEntry(errors = null) {
    if (state.revealedKey === "") {
      return null;
    }

    return (errors || collectErrors()).find((entry) => entry.key === state.revealedKey) || null;
  }

  function revealError(entry) {
    state.revealedKey = entry && entry.key ? entry.key : "";

    return revealBuilderError(entry, {
      notify: (message) => notifyBuilderError(message, window),
      tick: () => {
        renderBoard();
        updateSubmitActionState();
      },
      win: window,
    });
  }

  function serverErrorSnapshot(target) {
    if (target.type === "category") {
      return state.categories[target.index] ?? null;
    }

    if (target.type === "slot") {
      const [index, level] = String(target.slot).split(":").map(Number);
      const question = getQuestionBySlot(state.categories[index], level * state.pointStep);

      return [state.categories[index] ?? null, question ? { ...question, id: null } : null];
    }

    return {
      title: () => refs.titleInput?.value,
      description: () => refs.descriptionInput?.value,
      grade: () => getSelectedGradeIds(),
      cover: () => [refs.coverMediaInput?.value, refs.existingCoverInput?.value, refs.removeCoverInput?.value],
      language: () => refs.languageSelect?.value,
      subject: () => [refs.subjectSelect?.value, getSelectedGradeIds()],
      visibility: () => getSelectedVisibility(),
      board: () => [state.categories, state.rows, state.questionsById.size],
    }[target.name]?.() ?? null;
  }

  function initServerErrors() {
    if (boot.serverErrors?.revision) {
      window.requestAnimationFrame(() => {
        void revealError({ resolveAnchor: () => refs.form?.querySelector("[data-builder-summary]") });
      });

      return;
    }

    const { entries, unmapped } = serverErrorEntries(boot.serverErrors, (key) => {
      const target = jeopardyServerTarget(key, {
        categories: state.categories,
        rows: state.rows,
        pointStep: state.pointStep,
        postedSlots: postedQuestionSlots,
      });

      return target ? { ...withResolvers(target), snapshot: () => serverErrorSnapshot(target.target) } : null;
    });

    state.serverErrors = entries;

    if (entries.length === 0 && unmapped === 0) {
      return;
    }

    state.submissionAttempted = true;
    const [first] = collectErrors();

    if (first) {
      window.requestAnimationFrame(() => {
        void revealError(first);
      });
    } else {
      updateSubmitActionState();
    }
  }

  function setMark(element, marked, errorId, invalid = true) {
    if (!element) return;

    if (marked && invalid) {
      element.setAttribute("aria-invalid", "true");
    } else {
      element.removeAttribute("aria-invalid");
    }

    if (marked && errorId) {
      element.setAttribute("aria-describedby", errorId);
    } else {
      element.removeAttribute("aria-describedby");
    }
  }

  function renderErrorMarks() {
    if (!refs.form || (!state.submissionAttempted && state.revealedKey === "")) {
      return;
    }

    const errors = collectErrors();
    const revealed = revealedEntry(errors);

    ["title", "description", "grade", "cover", "language", "subject", "visibility", "board"].forEach((name) => {
      const anchor = fieldAnchor(name);
      if (!anchor) return;

      const entry = name === "board"
        ? errors.find((candidate) => (candidate.order?.[0] ?? 0) >= 7) || null
        : errors.find((candidate) => candidate.target?.type === "field" && candidate.target.name === name) || null;
      const marked = Boolean(revealed && revealed.target?.type === "field" && revealed.target.name === name);
      const errorText = anchor.querySelector("[data-builder-error]");
      const control = anchor.querySelector("[data-builder-control]") || anchor;

      if (errorText) {
        errorText.textContent = state.submissionAttempted && entry ? entry.message : "";
        errorText.hidden = !(state.submissionAttempted && entry);
      }

      if (marked) {
        anchor.setAttribute("data-invalid", "true");
      } else {
        anchor.removeAttribute("data-invalid");
      }
      setMark(control, marked, errorText ? errorText.id : "", /^(INPUT|SELECT|TEXTAREA)$/.test(control.tagName));
    });
  }

  // The cover inputs are rendered by blade under the uuid field names; a legacy integer id
  // restored from an old draft has to post under its legacy name instead. Draft-compat only.
  function syncCoverMediaFieldNames() {
    if (refs.coverMediaInput) {
      refs.coverMediaInput.name = mediaFieldName("cover_media", refs.coverMediaInput.value);
    }
    if (refs.existingCoverInput) {
      refs.existingCoverInput.name = mediaFieldName("existing_cover_media", refs.existingCoverInput.value);
    }
  }

  function appendHiddenField(name, value) {
    if (!refs.submitFields) return;
    const input = document.createElement("input");
    input.type = "hidden";
    input.name = name;
    input.value = String(value ?? "");
    refs.submitFields.appendChild(input);
  }

  function syncVisibilityToggle() {
    if (!Array.isArray(refs.visibilityCards) || !Array.isArray(refs.visibilityInputs)) {
      return;
    }

    const activeValue = getSelectedVisibility();
    const activeClasses = [
      "border-brand-400",
      "bg-brand-50",
      "text-brand-600",
      "ring-3",
      "ring-brand-500/10",
      "dark:bg-brand-500/10",
      "dark:text-brand-300",
    ];
    const inactiveClasses = [
      "border-gray-200",
      "bg-white",
      "text-gray-600",
      "hover:bg-gray-50",
      "dark:border-gray-700",
      "dark:bg-gray-900",
      "dark:text-gray-300",
      "dark:hover:bg-white/5",
    ];

    refs.visibilityCards.forEach((card) => {
      const value = String(card.dataset.visibilityCard || "");
      const isActive = value !== "" && value === activeValue;

      card.style.transform = isActive ? "translateY(-1px)" : "";
      activeClasses.forEach((className) => card.classList.toggle(className, isActive));
      inactiveClasses.forEach((className) => card.classList.toggle(className, !isActive));
    });
  }

  function getSelectedVisibility() {
    if (!Array.isArray(refs.visibilityInputs)) {
      return "";
    }

    const selected = refs.visibilityInputs.find((input) => input.checked);
    return selected ? String(selected.value || "") : "";
  }

  function isQuestionComplete(question) {
    if (!question) {
      return false;
    }

    const answer = String(question.answer_text || "").trim();
    if (!answer) {
      return false;
    }

    if (question.content_type === "image") {
      return String(question.temp_image_id || question.existing_media_id || "").trim() !== "";
    }

    return String(question.content || "").trim() !== "";
  }

  function hasCompleteBoard() {
    if (state.categories.length < state.minCategories || state.categories.length > state.maxCategories) {
      return false;
    }

    const normalizedCategories = state.categories.map((category) => normalizeCategory(category));
    if (normalizedCategories.some((category) => category === "")) {
      return false;
    }

    const uniqueCategories = new Set(normalizedCategories.map((category) => category.toLowerCase()));
    if (uniqueCategories.size !== normalizedCategories.length) {
      return false;
    }

    for (let level = 1; level <= state.rows; level += 1) {
      const points = level * state.pointStep;
      for (let index = 0; index < state.categories.length; index += 1) {
        const question = getQuestionBySlot(state.categories[index], points);
        if (!isQuestionComplete(question)) {
          return false;
        }
      }
    }

    return true;
  }

  function updateSubmitActionState() {
    renderErrorMarks();

    if (!refs.submitButton) {
      return;
    }

    const saving = state.isSubmitting || state.submitHeldForServerDraft;

    refs.submitButton.disabled = saving;
    refs.submitButton.toggleAttribute("disabled", saving);
    refs.submitButton.setAttribute("aria-disabled", saving ? "true" : "false");
    refs.submitButton.setAttribute("aria-busy", saving ? "true" : "false");
    refs.submitButton.querySelectorAll("[data-submit-idle]").forEach((element) => {
      element.toggleAttribute("hidden", saving);
    });
    refs.submitButton.querySelectorAll("[data-submit-busy]").forEach((element) => {
      element.toggleAttribute("hidden", !saving);
    });
  }

  function clampInt(value, min, max) {
    const n = Number(value);
    if (!Number.isFinite(n)) return min;
    return Math.min(max, Math.max(min, Math.round(n)));
  }

  function normalizeQuestion(item) {
    const rawId = item && (item.id ?? item.persistedId);
    let id = Number(rawId);
    if (!Number.isFinite(id) || id === 0) {
      id = state.nextTempId;
      state.nextTempId -= 1;
    }

    const defaultCategory = label("generalCategory", "General");
    const category = normalizeCategory(item.category || defaultCategory) || defaultCategory;
    let points = Number(item.points || 0);
    if (!Number.isFinite(points) || points <= 0) {
      points = state.pointStep;
    }
    const level = Math.max(1, Math.min(state.maxRows, Math.round(points / state.pointStep)));
    points = level * state.pointStep;
    const removeImage = Boolean(item && item.remove_image);
    const tempImageId = item ? mediaReference(item.temp_image_uuid, item.temp_image_id) : "";
    const saved = savedImageFallback(
      { temporaryId: tempImageId, url: item.preview_url || item.imagePreviewUrl, name: item.image_name || item.imageName },
      { url: item.existing_preview_url || item.existingPreviewUrl, name: item.existing_image_name || item.existingImageName },
    );
    const existingImageName = saved.name.trim();
    const existingPreviewUrl = saved.url.trim();

    return {
      id,
      persistedId: item && item.persistedId ? String(item.persistedId) : (Number.isFinite(Number(rawId)) && Number(rawId) > 0 ? String(rawId) : ""),
      category,
      points,
      content_type: item.content_type === "image" ? "image" : "text",
      content: String(item.content ?? item.prompt ?? "").trim(),
      image_caption: String(item.image_caption ?? item.caption ?? "").trim(),
      answer_text: String(item.answer_text ?? item.answer ?? "").trim(),
      existing_media_id: item ? mediaReference(item.existing_media_uuid, item.existing_media_id) : "",
      existing_image_name: existingImageName,
      existing_preview_url: existingPreviewUrl,
      temp_image_id: tempImageId,
      image_name: removeImage ? "" : String(item.image_name ?? item.imageName ?? existingImageName).trim(),
      preview_url: removeImage ? "" : String(item.preview_url ?? item.imagePreviewUrl ?? existingPreviewUrl).trim(),
      remove_image: removeImage,
    };
  }

  function slotKey(category, points) {
    return `${category}__${points}`;
  }

  function getQuestionBySlot(category, points) {
    const id = state.slotToId.get(slotKey(category, points));
    if (!id) return null;
    return state.questionsById.get(id) || null;
  }

  function upsertQuestionLocal(question) {
    const normalized = normalizeQuestion(question);
    if (!normalized) return null;

    const old = state.questionsById.get(normalized.id);
    if (old) {
      state.slotToId.delete(slotKey(old.category, old.points));
    }

    const targetKey = slotKey(normalized.category, normalized.points);
    const conflictId = state.slotToId.get(targetKey);
    if (conflictId && conflictId !== normalized.id) {
      state.questionsById.delete(conflictId);
    }

    state.slotToId.set(targetKey, normalized.id);
    state.questionsById.set(normalized.id, normalized);

    return normalized;
  }

  function deleteQuestionLocal(questionId) {
    const id = Number(questionId || 0);
    if (!Number.isFinite(id) || id === 0) return;

    const old = state.questionsById.get(id);
    if (old && old.temp_image_id) {
      void destroyTemporaryMedia(old.temp_image_id);
    }
    if (old) {
      state.slotToId.delete(slotKey(old.category, old.points));
    }
    state.questionsById.delete(id);
  }

  function restoredCategories(source) {
    const next = (Array.isArray(source) ? source : []).map(normalizeCategory).filter(Boolean);
    const taken = new Set(next);

    for (let i = 1; next.length < state.minCategories && next.length < state.maxCategories; i += 1) {
      const fallback = `${label("categoryDefault", "Category")} ${i}`;
      if (taken.has(fallback)) continue;
      taken.add(fallback);
      next.push(fallback);
    }

    return next;
  }

  function updateCategoriesFromServer(serverCategories) {
    state.categories = restoredCategories(serverCategories);
    if (state.selectedCategoryIndex >= state.categories.length) {
      state.selectedCategoryIndex = state.categories.length - 1;
    }
    cleanupQuestionsOutsideBoard();
  }

  function cleanupQuestionsOutsideBoard() {
    const allowed = new Set(state.categories);
    const toDelete = [];
    const maxAllowedPoints = state.rows * state.pointStep;
    state.questionsById.forEach((question) => {
      if (!allowed.has(question.category) || Number(question.points || 0) > maxAllowedPoints) {
        toDelete.push(question.id);
      }
    });
    toDelete.forEach((id) => deleteQuestionLocal(id));

    if (state.selectedSlot) {
      const parts = String(state.selectedSlot).split("__");
      const selectedCategory = parts[0] || "";
      const selectedPoints = Number(parts[1] || 0);
      if (!allowed.has(selectedCategory) || selectedPoints > maxAllowedPoints) {
        state.selectedSlot = "";
      }
    }
  }

  function renderBoard() {
    if (!refs.board) return;
    const cols = state.categories.length;
    const active = document.activeElement;
    const activeSlot = active instanceof HTMLElement && refs.board.contains(active) ? String(active.dataset.slot || "") : "";
    const revealed = revealedEntry();

    refs.board.style.gridTemplateColumns = `64px repeat(${cols}, minmax(156px, 1fr))`;
    refs.board.style.gridTemplateRows = `70px repeat(${state.rows}, minmax(104px, auto))`;
    refs.board.innerHTML = "";

    const corner = document.createElement("div");
    corner.className = "qb-corner";
    refs.board.appendChild(corner);

    state.categories.forEach((categoryName, index) => {
      refs.board.appendChild(renderHeaderCell(categoryName, index, revealed));
    });

    for (let level = 1; level <= state.rows; level += 1) {
      const points = level * state.pointStep;

      const rowLabel = document.createElement("div");
      rowLabel.className = "qb-row-label";
      const rowPoints = document.createElement("span");
      rowPoints.className = "qb-row-points";
      rowPoints.textContent = String(points);
      rowLabel.appendChild(rowPoints);
      if (level === state.rows && state.rows > state.minRows) {
        const deleteRowBtn = document.createElement("button");
        deleteRowBtn.type = "button";
        deleteRowBtn.className = "qb-row-delete-btn";
        deleteRowBtn.title = label("rowDeleteTool", "Remove row");
        deleteRowBtn.setAttribute("aria-label", label("rowDeleteTool", "Remove row"));
        deleteRowBtn.innerHTML = headerToolIcon("trash");
        deleteRowBtn.addEventListener("click", (event) => {
          event.preventDefault();
          event.stopPropagation();
          onRemoveRow();
        });
        rowLabel.appendChild(deleteRowBtn);
      }
      refs.board.appendChild(rowLabel);

      state.categories.forEach((categoryName, index) => {
        const question = getQuestionBySlot(categoryName, points);
        refs.board.appendChild(renderQuestionCell(categoryName, points, question, jeopardySlot(index, level), revealed));
      });
    }

    if (activeSlot) {
      slotCell(activeSlot)?.focus({ preventScroll: true });
    }
  }

  function markBoardAnchor(anchor, control, marked, errorId, message) {
    if (!marked) return;

    const error = document.createElement("span");
    error.id = errorId;
    error.hidden = true;
    error.textContent = message;
    anchor.appendChild(error);
    anchor.setAttribute("data-invalid", "true");
    control.setAttribute("aria-invalid", "true");
    control.setAttribute("aria-describedby", errorId);
  }

  function syncCategoryHeaderSelection() {
    if (!refs.board) return;
    refs.board.querySelectorAll(".qb-header-cell").forEach((header) => {
      const idx = Number(header.dataset.index);
      header.classList.toggle("is-selected", Number.isInteger(idx) && idx === state.selectedCategoryIndex);
    });
  }

  function renderHeaderCell(categoryName, index, revealed = null) {
    const header = document.createElement("div");
    header.className = "qb-header-cell builder-anchor" + (index === state.selectedCategoryIndex ? " is-selected" : "");
    header.dataset.index = String(index);

    const input = document.createElement("input");
    input.className = "qb-category-input";
    input.type = "text";
    input.maxLength = 120;
    input.value = categoryName;
    input.dataset.oldValue = categoryName;

    input.addEventListener("focus", () => {
      state.selectedCategoryIndex = index;
      syncCategoryHeaderSelection();
    });

    input.addEventListener("keydown", (event) => {
      if (event.key === "Enter") {
        event.preventDefault();
        input.blur();
      }
    });

    input.addEventListener("blur", async () => {
      const oldName = normalizeCategory(input.dataset.oldValue || categoryName);
      const newName = normalizeCategory(input.value);
      if (!newName || newName === oldName) {
        input.value = oldName;
        input.dataset.oldValue = oldName;
        return;
      }
      const ok = await renameCategory(oldName, newName, index);
      if (!ok) {
        input.value = oldName;
        input.dataset.oldValue = oldName;
      }
    });

    const tools = document.createElement("div");
    tools.className = "qb-header-tools";

    const renameBtn = makeHeaderTool("rename", index, "edit", label("categoryRenameTool", "Rename category"));
    const deleteBtn = makeHeaderTool("delete", index, "trash", label("categoryDeleteTool", "Delete category"));
    tools.append(renameBtn, deleteBtn);

    header.append(input, tools);
    markBoardAnchor(
      header,
      input,
      Boolean(revealed && revealed.target?.type === "category" && revealed.target.index === index),
      `qbCategoryError-${index}`,
      revealed ? revealed.message : "",
    );

    return header;
  }

  function makeHeaderTool(action, index, iconName, title) {
    const btn = document.createElement("button");
    btn.type = "button";
    btn.className = "qb-mini-btn";
    btn.dataset.action = action;
    btn.dataset.index = String(index);
    btn.title = title;
    btn.innerHTML = headerToolIcon(iconName);
    if (action === "delete") {
      btn.classList.add("is-danger");
    }
    if (action === "delete" && state.categories.length <= state.minCategories) {
      btn.disabled = true;
      btn.classList.add("is-disabled");
      btn.title = label("minCategoriesRequired", `At least ${state.minCategories} categories are required.`, { count: state.minCategories });
    }
    btn.addEventListener("click", async (event) => {
      event.preventDefault();
      const idx = Number(btn.dataset.index);
      if (!Number.isInteger(idx) || idx < 0 || idx >= state.categories.length) return;

      if (action === "delete") {
        await removeCategory(idx);
      } else if (action === "rename") {
        openCategoryModal(idx);
      }
    });
    return btn;
  }

  function headerToolIcon(name) {
    if (name === "trash") {
      return `
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
          <path d="M3 6h18"></path>
          <path d="M8 6V4h8v2"></path>
          <path d="M19 6l-1 14H6L5 6"></path>
          <path d="M10 11v6"></path>
          <path d="M14 11v6"></path>
        </svg>
      `;
    }
    return `
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
        <path d="M12 20h9"></path>
        <path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L8 18l-4 1 1-4 11.5-11.5z"></path>
      </svg>
    `;
  }

  function renderQuestionCell(categoryName, points, question, slot, revealed = null) {
    const cell = document.createElement("button");
    cell.type = "button";
    const key = slotKey(categoryName, points);
    cell.className = "qb-cell builder-anchor" + (question ? " has-question" : "") + (state.selectedSlot === key ? " is-selected" : "");
    cell.dataset.slot = slot;
    if (question) {
      const previewLength = fullPreviewText(
        question.content_type === "image" ? (question.image_caption || label("cellImageDefault", "Image question")) : question.content,
        "",
      ).length + fullPreviewText(question.answer_text, "").length;
      if (previewLength > 170) {
        cell.classList.add("is-very-long");
      } else if (previewLength > 110) {
        cell.classList.add("is-long");
      }
    }

    const inner = document.createElement("span");
    inner.className = "qb-cell-inner";

    const front = document.createElement("span");
    front.className = "qb-face qb-front" + (question ? " has-text" : "");

    const back = document.createElement("span");
    back.className = "qb-face qb-back" + (question ? "" : " empty");
    if (question) {
      renderCellTextWithMath(front, questionPreview(question), { displayAuto: true });
      renderCellTextWithMath(back, answerPreview(question.answer_text), { displayAuto: true });
    } else {
      front.textContent = String(points);
      back.textContent = label("cellAddQuestion", "Add question");
    }

    if (question) {
      front.title = fullPreviewText(
        question.content_type === "image" ? (question.image_caption || label("cellImageDefault", "Image question")) : question.content,
        label("cellQuestionDefault", "Question"),
      );
      back.title = fullPreviewText(question.answer_text, label("answerMissing", "Answer missing."));
    }

    inner.append(front, back);
    cell.appendChild(inner);
    markBoardAnchor(
      cell,
      cell,
      Boolean(revealed && revealed.target?.type === "slot" && revealed.target.slot === slot),
      `qbCellError-${slot.replace(":", "-")}`,
      revealed ? revealed.message : "",
    );

    cell.addEventListener("click", () => {
      state.selectedSlot = key;
      openModal(categoryName, points, question);
    });

    return cell;
  }

  function questionPreview(question) {
    if (!question) return "";
    if (question.content_type === "image") {
      return question.image_caption ? trimText(question.image_caption, 52) : label("cellImageDefault", "Image question");
    }
    return formatCellPreviewText(question.content || "", 80) || label("cellQuestionDefault", "Question");
  }

  function answerPreview(answer) {
    return formatCellPreviewText(String(answer || ""), 88) || label("answerMissing", "Answer missing.");
  }

  function formatCellPreviewText(value, maxLen) {
    const raw = String(value || "").trim();
    if (!raw) return "";

    if (findMathSpans(raw).length === 0) {
      return trimText(raw.replace(/\s+/g, " "), maxLen);
    }

    return trimMathAwareText(raw, maxLen);
  }

  function fullPreviewText(value, fallback) {
    const raw = String(value || "").trim();
    if (!raw) return String(fallback || "");

    let expanded = "";
    let cursor = 0;
    findMathSpans(raw).forEach((span) => {
      expanded += raw.slice(cursor, span.start);
      const normalized = normalizeMathInput(span.body);
      expanded += normalized ? ` ${normalized} ` : " ";
      cursor = span.end;
    });
    expanded = (expanded + raw.slice(cursor)).replace(/\s+/g, " ").trim();

    return expanded || String(fallback || "");
  }

  function splitMathTokens(source) {
    const tokens = [];
    let cursor = 0;

    findMathSpans(source).forEach((span) => {
      if (span.start > cursor) {
        tokens.push({ text: source.slice(cursor, span.start), isFormula: false });
      }
      tokens.push({ text: source.slice(span.start, span.end), isFormula: true });
      cursor = span.end;
    });

    if (cursor < source.length) {
      tokens.push({ text: source.slice(cursor), isFormula: false });
    }

    return tokens;
  }

  function trimMathAwareText(text, maxLen) {
    const source = String(text || "").replace(/\r/g, "").trim();
    if (!source) return "";

    const tokens = splitMathTokens(source);
    let output = "";
    let used = 0;
    let truncated = false;

    for (let i = 0; i < tokens.length; i += 1) {
      const { text: token, isFormula } = tokens[i];
      const normalized = isFormula ? token : token.replace(/[ \t]+/g, " ");
      if (!isFormula && normalized.trim() === "") continue;

      const tokenLen = normalized.length;
      if (used + tokenLen <= maxLen) {
        output += normalized;
        used += tokenLen;
        continue;
      }

      if (isFormula) {
        if (output.trim() === "") {
          output = normalized;
        }
        truncated = true;
        break;
      }

      const remaining = Math.max(0, maxLen - used);
      if (remaining > 0) {
        output += normalized.slice(0, remaining);
      }
      truncated = true;
      break;
    }

    output = output
      .replace(/[ \t]+\n/g, "\n")
      .replace(/\n[ \t]+/g, "\n")
      .replace(/\n{3,}/g, "\n\n")
      .replace(/[ \t]{2,}/g, " ")
      .trim();

    if (truncated && output && !output.endsWith("...")) {
      output += "...";
    }
    return output;
  }

  function renderCellTextWithMath(container, value, options = {}) {
    if (!container) return;
    const text = String(value || "");
    const spans = findMathSpans(text);
    if (spans.length === 0) {
      container.textContent = renderApostropheBackticks(text);
      return;
    }

    const displayByOption = Boolean(options.display);
    const displayAuto = Boolean(options.displayAuto);
    const hasMixedText = hasNonFormulaText(text);
    const formulaOnly = spans.length === 1 && !hasMixedText;
    const useDisplay = displayByOption || (displayAuto && (formulaOnly || hasMixedText));

    container.innerHTML = "";
    const contentFlow = document.createElement("span");
    contentFlow.className = "qb-rich-text";
    container.appendChild(contentFlow);

    let lastIndex = 0;

    spans.forEach((span) => {
      appendPlainText(contentFlow, text.slice(lastIndex, span.start));
      const expression = normalizeMathInput(span.body);
      if (expression) {
        const trailingText = text.slice(span.end);
        if (useDisplay && hasMixedText && hasRenderableText(contentFlow)) {
          appendLineBreakIfNeeded(contentFlow);
        }

        const formulaNode = document.createElement("span");
        formulaNode.className = useDisplay ? "qb-formula-block" : "qb-formula-inline";
        contentFlow.appendChild(formulaNode);

        if (window.QuizMathJax && typeof window.QuizMathJax.renderAscii === "function") {
          window.QuizMathJax.renderAscii(formulaNode, expression, { display: useDisplay });
        } else {
          formulaNode.textContent = "`" + expression + "`";
        }

        if (useDisplay && hasMixedText && /\S/.test(trailingText)) {
          appendLineBreakIfNeeded(contentFlow);
        }
      }
      lastIndex = span.end;
    });

    appendPlainText(contentFlow, text.slice(lastIndex));
  }

  function hasNonFormulaText(value) {
    const text = String(value || "");
    let plain = "";
    let cursor = 0;

    findMathSpans(text).forEach((span) => {
      plain += text.slice(cursor, span.start);
      cursor = span.end;
    });

    return (plain + text.slice(cursor)).replace(/\s+/g, "").length > 0;
  }

  function hasRenderableText(node) {
    if (!node) return false;
    return String(node.textContent || "").trim() !== "";
  }

  function appendLineBreakIfNeeded(container) {
    if (!container || !container.lastChild) return;
    const last = container.lastChild;
    if (last.nodeType === 1 && last.tagName === "BR") return;
    container.appendChild(document.createElement("br"));
  }

  function appendPlainText(container, text) {
    const raw = renderApostropheBackticks(text);
    if (!raw) return;
    const chunks = raw.split(/\r?\n/);
    chunks.forEach((chunk, index) => {
      if (index > 0) {
        container.appendChild(document.createElement("br"));
      }
      if (chunk !== "") {
        container.appendChild(document.createTextNode(chunk));
      }
    });
  }

  function trimText(text, maxLen) {
    const value = String(text || "").trim();
    if (value.length <= maxLen) return value;
    return value.slice(0, maxLen - 1) + "...";
  }

  async function onAddRow() {
    if (state.rows >= state.maxRows) {
      showInfo(label("maxRowsReached", `You can add up to ${state.maxRows} rows.`, { count: state.maxRows }));
      return;
    }
    if (!boardFits(state.categories.length, state.rows + 1)) {
      showInfo(label("planLimitReached", `A board can hold at most ${state.maxCells} questions on your current plan.`));
      return;
    }
    updateRowsLocal(state.rows + 1);
  }

  async function onRemoveRow() {
    if (state.rows <= state.minRows) {
      showInfo(label("minRowsRequired", `At least ${state.minRows} rows are required.`, { count: state.minRows }));
      return;
    }

    const nextRows = state.rows - 1;
    const dropping = countQuestionsAboveRows(nextRows);
    if (dropping > 0) {
      const ok = await confirmDialog({
        title: label("reduceRowsTitle", "Remove row"),
        message: label("reduceRowsMessage", `${dropping} questions above ${nextRows * state.pointStep} points will be removed. Continue?`, {
          count: dropping,
          points: nextRows * state.pointStep,
        }),
        okLabel: label("confirmReduceRows", "Yes, remove row"),
        cancelLabel: label("cancel", "Cancel"),
      });
      if (!ok) return;
    }
    updateRowsLocal(nextRows, dropping);
  }

  function countQuestionsAboveRows(rows) {
    const maxPoints = rows * state.pointStep;
    let count = 0;
    state.questionsById.forEach((question) => {
      if (Number(question.points || 0) > maxPoints) {
        count += 1;
      }
    });
    return count;
  }

  function updateRowsLocal(nextRows, removedCount = 0) {
    const rows = clampInt(nextRows, state.minRows, state.maxRows);
    state.rows = rows;
    markDirty();
    cleanupQuestionsOutsideBoard();
    renderBoard();
    renderStats();

    if (removedCount > 0) {
      showInfo(label("rowsReducedRemoved", `${removedCount} questions were removed because the row count was reduced.`, { count: removedCount }));
    }
  }

  async function onAddColumn() {
    if (state.categories.length >= state.maxCategories) {
      showInfo(label("maxCategoriesReached", `You can add up to ${state.maxCategories} categories.`, { count: state.maxCategories }));
      return;
    }
    if (!boardFits(state.categories.length + 1, state.rows)) {
      showInfo(label("planLimitReached", `A board can hold at most ${state.maxCells} questions on your current plan.`));
      return;
    }

    const taken = new Set(state.categories.map((name) => normalizeCategory(name)));
    let name = "";
    for (let i = 1; i <= state.maxCategories * 4; i += 1) {
      const candidate = `${label("categoryDefault", "Category")} ${i}`;
      if (!taken.has(candidate)) {
        name = candidate;
        break;
      }
    }
    if (!name) {
      name = `${label("categoryDefault", "Category")} ${state.categories.length + 1}`;
    }

    state.categories.push(name);
    markDirty();
    const selectedIdx = state.categories.indexOf(name);
    state.selectedCategoryIndex = selectedIdx >= 0 ? selectedIdx : Math.max(0, state.categories.length - 1);
    renderBoard();
    renderStats();
    focusCategoryInput(state.selectedCategoryIndex);
  }

  function isRepeatedCategory(name) {
    return state.categories.filter((category) => category === name).length > 1;
  }

  async function renameCategory(oldName, newName, index = -1) {
    const write = saveCategoryName(oldName, newName, index);
    state.categoryWrites.add(write);

    try {
      return await write;
    } finally {
      state.categoryWrites.delete(write);
    }
  }

  async function saveCategoryName(oldName, newName, index) {
    const exists = state.categories.some((category) => jeopardyCategoryKey(category) === jeopardyCategoryKey(newName) && category !== oldName);
    if (exists) {
      showInfo(label("categoryDuplicate", "A category with this name already exists."));
      renderBoard();
      return false;
    }

    if (index >= 0 && state.categories[index] === oldName && isRepeatedCategory(oldName)) {
      state.categories[index] = newName;
      state.selectedCategoryIndex = index;
      markDirty();
      renderBoard();
      renderStats();
      return true;
    }

    if (urls.renameCategory && boot.isEdit) {
      try {
        const { response, payload } = await requestJson(String(urls.renameCategory), {
          method: "PATCH",
          headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            "X-CSRF-TOKEN": csrfToken(),
          },
          body: JSON.stringify({
            old_name: oldName,
            new_name: newName,
            revision: state.revision,
          }),
        }, { onCsrfMismatch: "reload" });

        if (!response.ok) {
          throw new Error(firstErrorMessage(payload) || label("genericError", "Something went wrong."));
        }

        const hadPendingChanges = state.hasUserChanges || hasPendingChanges();
        applyCategoryRenameLocal(oldName, newName, false);
        updateCategoriesFromServer(payload?.data?.categories || state.categories);
        if (payload?.data?.revision) {
          const renamed = String(payload.data.revision);
          setRevision(renamed, state.draftRevision === state.revision ? renamed : state.draftRevision);
        }
        if (hadPendingChanges) {
          state.hasUserChanges = true;
          scheduleDraftPersist();
          updateSubmitActionState();
        } else {
          captureInitialSnapshot();
        }
        renderBoard();
        renderStats();
        return true;
      } catch (error) {
        const message = error && error.message ? error.message : label("genericError", "Something went wrong.");
        if (refs.categoryModal && refs.categoryModal.hidden) {
          showInfo(message);
        } else {
          showCategoryModalError(message);
        }
        return false;
      }
    }

    applyCategoryRenameLocal(oldName, newName, true);
    return true;
  }

  function applyCategoryRenameLocal(oldName, newName, dirty = true) {
    state.questionsById.forEach((question) => {
      if (question.category === oldName) {
        state.slotToId.delete(slotKey(question.category, question.points));
        question.category = newName;
        state.slotToId.set(slotKey(question.category, question.points), question.id);
      }
    });

    state.categories = state.categories.map((category) => category === oldName ? newName : category);
    if (dirty) {
      markDirty();
    }
    const nextSelectedIdx = state.categories.indexOf(newName);
    if (nextSelectedIdx >= 0) {
      state.selectedCategoryIndex = nextSelectedIdx;
    }
    renderBoard();
    renderStats();
  }

  function openCategoryModal(index) {
    if (!refs.categoryModal || !refs.categoryNameInput || !refs.categoryOldName) return;
    const idx = Number(index);
    if (!Number.isInteger(idx) || idx < 0 || idx >= state.categories.length) return;

    const categoryName = state.categories[idx];
    state.selectedCategoryIndex = idx;
    syncCategoryHeaderSelection();

    refs.categoryOldName.value = categoryName;
    refs.categoryNameInput.value = categoryName;
    if (refs.categoryModalTitle) {
      refs.categoryModalTitle.textContent = label("renameCategoryTitle", `Rename "${categoryName}"`, { name: categoryName });
    }
    hideCategoryModalError();
    beginModalFocus(refs.categoryModal, refs.categoryNameInput);
    refs.categoryModal.hidden = false;
    document.body.style.overflow = "hidden";

    window.requestAnimationFrame(() => {
      refs.categoryNameInput.focus();
      if (typeof refs.categoryNameInput.select === "function") {
        refs.categoryNameInput.select();
      }
    });
  }

  function closeCategoryModal() {
    if (!refs.categoryModal || refs.categoryModal.hidden) return;
    refs.categoryModal.hidden = true;
    hideCategoryModalError();
    if (!state.modalOpen) {
      document.body.style.overflow = "";
    }
    restoreModalFocus(refs.categoryModal);
  }

  async function submitCategoryRenameFromModal(event) {
    if (event && typeof event.preventDefault === "function") {
      event.preventDefault();
    }
    if (!refs.categoryOldName || !refs.categoryNameInput) return;

    const oldName = normalizeCategory(refs.categoryOldName.value);
    const newName = normalizeCategory(refs.categoryNameInput.value);

    if (!newName) {
      showCategoryModalError(label("categoryRequired", "Enter a category name."));
      refs.categoryNameInput.focus();
      return;
    }

    if (newName === oldName) {
      closeCategoryModal();
      return;
    }

    const ok = await renameCategory(oldName, newName, state.selectedCategoryIndex);
    if (!ok) return;
    closeCategoryModal();
    focusCategoryInput(state.selectedCategoryIndex);
  }

  function showCategoryModalError(message) {
    if (!refs.categoryModalError) return;
    refs.categoryModalError.hidden = false;
    refs.categoryModalError.textContent = String(message || label("genericError", "Something went wrong."));
  }

  function hideCategoryModalError() {
    if (!refs.categoryModalError) return;
    refs.categoryModalError.hidden = true;
    refs.categoryModalError.textContent = "";
  }

  async function removeCategory(index) {
    if (state.categories.length <= state.minCategories) {
      showInfo(label("minCategoriesRequired", `At least ${state.minCategories} categories are required.`, { count: state.minCategories }));
      return;
    }

    const category = state.categories[index];
    if (!category) return;

    const ok = await confirmDialog({
      title: label("deleteCategoryTitle", "Delete category"),
      message: label("deleteCategoryMessage", `Delete "${category}" and every question inside it?`, { name: category }),
      okLabel: label("confirmDelete", "Yes, delete"),
      cancelLabel: label("cancel", "Cancel"),
    });
    if (!ok) return;

    if (isRepeatedCategory(category)) {
      state.categories.splice(index, 1);
    } else {
      const idsToRemove = [];
      state.questionsById.forEach((question) => {
        if (question.category === category) {
          idsToRemove.push(question.id);
        }
      });
      idsToRemove.forEach((id) => deleteQuestionLocal(id));

      state.categories = state.categories.filter((item) => item !== category);
    }
    markDirty();
    if (state.selectedCategoryIndex >= state.categories.length) {
      state.selectedCategoryIndex = Math.max(0, state.categories.length - 1);
    }
    renderBoard();
    renderStats();
  }

  function openModal(category, points, question) {
    if (!refs.modal) return;
    state.modalOpen = true;

    refs.modalCategory.textContent = category;
    refs.modalPoints.textContent = String(points);
    refs.modalQuestionId.value = question ? String(question.id) : "";
    refs.modalCellCategory.value = category;
    refs.modalCellPoints.value = String(points);
    refs.contentType.value = question && question.content_type === "image" ? "image" : "text";
    refs.questionText.value = question && question.content_type === "text" ? question.content : "";
    refs.imageUrl.value = question && question.content_type === "image" ? String(question.preview_url || question.content || "") : "";
    refs.imageUrl.dataset.mediaId = question ? String(question.temp_image_id || "") : "";
    refs.imageUrl.dataset.persistedMediaId = question ? String(question.existing_media_id || "") : "";
    const savedCellImage = savedImageFallback(
      {
        temporaryId: question ? question.temp_image_id : "",
        url: question ? question.preview_url : "",
        name: question ? question.image_name : "",
      },
      {
        url: question ? question.existing_preview_url : "",
        name: question ? question.existing_image_name : "",
      },
    );
    refs.imageUrl.dataset.existingPreviewUrl = question ? savedCellImage.url : "";
    refs.imageUrl.dataset.existingName = question ? savedCellImage.name : "";
    refs.imageUrl.dataset.originalName = question ? String(question.image_name || "") : "";
    refs.imageCaption.value = question ? String(question.image_caption || "") : "";
    refs.answerText.value = question ? String(question.answer_text || "") : "";
    refs.deleteQuestionBtn.style.display = question ? "inline-flex" : "none";

    if (refs.modalTitle) {
      const nextTitle = question
        ? refs.modalTitle.dataset.editTitle
        : refs.modalTitle.dataset.addTitle;
      if (nextTitle) refs.modalTitle.textContent = nextTitle;
    }

    setImageStatus("");
    renderImagePreview(refs.imageUrl.value);
    if (cellIsStillChecking()) {
      setImageStatus(label("imageProcessing", "Checking the image..."), "info");
    }
    toggleModalContentType();

    const initialFocusTarget = refs.contentType && refs.contentType.value === "image" ? refs.imageCaption : refs.questionText;
    beginModalFocus(refs.modal, initialFocusTarget);
    refs.modal.hidden = false;
    document.body.style.overflow = "hidden";
    if (refs.modalForm) {
      refs.modalForm.scrollTop = 0;
    }
  }

  function closeModal() {
    if (!refs.modal || refs.modal.hidden) return;
    const questionId = Number(refs.modalQuestionId && refs.modalQuestionId.value || 0);
    const pendingTempMediaId = String(refs.imageUrl && refs.imageUrl.dataset.mediaId || "");
    const referencedQuestion = Number.isFinite(questionId) && questionId !== 0
      ? state.questionsById.get(questionId)
      : null;

    if (pendingTempMediaId && (!referencedQuestion || String(referencedQuestion.temp_image_id || "") !== pendingTempMediaId)) {
      void destroyTemporaryMedia(pendingTempMediaId);
    }

    closeMathDialog();
    releaseCellPreview();
    state.modalOpen = false;
    refs.modal.hidden = true;
    if (refs.imageUrl) {
      refs.imageUrl.value = "";
      refs.imageUrl.dataset.mediaId = "";
      refs.imageUrl.dataset.persistedMediaId = "";
      refs.imageUrl.dataset.existingPreviewUrl = "";
      refs.imageUrl.dataset.existingName = "";
      refs.imageUrl.dataset.originalName = "";
    }
    if (!refs.categoryModal || refs.categoryModal.hidden) {
      document.body.style.overflow = "";
    }
    restoreModalFocus(refs.modal);
  }

  function toggleModalContentType() {
    const type = refs.contentType.value === "image" ? "image" : "text";

    refs.textBlock.style.display = type === "image" ? "none" : "block";
    refs.imageBlock.style.display = type === "image" ? "block" : "none";

    refs.typeTabs.forEach((tab) => {
      const active = tab.dataset.contentType === type;
      tab.classList.toggle("is-active", active);
      tab.setAttribute("aria-selected", active ? "true" : "false");
    });
  }

  function setImageStatus(message, tone = "info") {
    if (!refs.imageStatus) return;

    const text = String(message || "").trim();
    refs.imageStatus.textContent = text;
    refs.imageStatus.hidden = text === "";
    refs.imageStatus.dataset.tone = tone;
  }

  async function uploadImageFromModal() {
    const file = refs.fileInput.files && refs.fileInput.files[0];
    if (!file) return;

    const uploadError = validateImageUpload(file, imageMaxKb);
    if (uploadError) {
      setImageStatus(uploadError, "danger");
      showInfo(uploadError);
      refs.fileInput.value = "";
      return;
    }

    const form = new FormData();
    form.append("image", file);
    if (refs.imageUrl && refs.imageUrl.dataset.mediaId) {
      form.append(mediaFieldName("replace_media", refs.imageUrl.dataset.mediaId), refs.imageUrl.dataset.mediaId);
    }

    setImageStatus(label("uploading", "Uploading..."), "info");

    try {
      const response = await fetch(String(urls.upload || ""), {
        method: "POST",
        body: form,
        credentials: "same-origin",
        headers: {
          Accept: "application/json",
          "X-CSRF-TOKEN": csrfToken(),
          "X-Requested-With": "XMLHttpRequest",
        },
      });
      const data = await response.json().catch(() => ({}));

      if (!response.ok || (!data?.data?.preview_url && String(data?.data?.state || "") !== "processing")) {
        throw new Error(data?.message || label("uploadFailed", "Image upload failed."));
      }

      refs.imageUrl.dataset.mediaId = String(data.data.media_uuid || "");
      refs.imageUrl.dataset.originalName = String(data.data.original_name || file.name || "");

      if (String(data.data.state || "") === "processing") {
        setImageStatus(label("imageProcessing", "Checking the image..."), "info");

        // The state route answers no url while the CDN is still working, so the chosen file itself
        // stands in. It is never written into the field the save reads: a `blob:` url there would
        // reach a saved draft.
        releaseCellPreview();
        state.cellPreview = pendingPreview(file);
        // The replaced picture is no longer what the slot shows, so it must not stay in the field a
        // control or the save would read it from.
        refs.imageUrl.value = "";
        renderImagePreview(state.cellPreview.url);

        const watched = await followTemporaryImageState(refs.imageUrl.dataset.mediaId);

        if (watched.state === "ready") {
          releaseCellPreview();
          refs.imageUrl.value = watched.previewUrl;
          renderImagePreview(refs.imageUrl.value);
          setImageStatus("");

          return;
        }

        if (watched.state !== "processing") {
          releaseCellPreview();
          // The replaced upload is purged by now, so the cell falls back to the saved picture the
          // save would keep rather than to a blank slot the save then refuses.
          const savedPreviewUrl = String(refs.imageUrl.dataset.persistedMediaId || "") !== ""
            ? String(refs.imageUrl.dataset.existingPreviewUrl || "")
            : "";

          refs.imageUrl.value = savedPreviewUrl;
          refs.imageUrl.dataset.mediaId = "";
          refs.imageUrl.dataset.originalName = savedPreviewUrl === ""
            ? ""
            : String(refs.imageUrl.dataset.existingName || "");
          renderImagePreview(savedPreviewUrl);

          throw new Error(watched.message || label("uploadFailed", "Image upload failed."));
        }

        // Still working when the window ran out: the chosen file keeps the slot and its controls
        // until the modal closes, and the save decides on the id alone.
        setImageStatus(label("imageProcessing", "Checking the image..."), "info");

        return;
      }

      refs.imageUrl.value = String(data.data.preview_url);
      renderImagePreview(refs.imageUrl.value);
      setImageStatus("");
    } catch (error) {
      const message = error && error.message ? error.message : label("uploadFailed", "Image upload failed.");
      setImageStatus(message, "danger");
      showInfo(message);
    } finally {
      refs.fileInput.value = "";
    }
  }

  async function followTemporaryImageState(mediaUuid) {
    const watch = window.edugamesWatchTemporaryImage;

    if (typeof watch !== "function") {
      return { state: "processing", previewUrl: "", message: "" };
    }

    return watch(String(urls.mediaStateTemplate || ""), mediaUuid, {
      Accept: "application/json",
      "X-CSRF-TOKEN": csrfToken(),
      "X-Requested-With": "XMLHttpRequest",
    });
  }

  // While the CDN is still working the slot shows the chosen file, which is deliberately kept out of
  // the field the save reads, so a control has to ask for what the slot is showing.
  function heldCellPreviewUrl() {
    return String(refs.imageUrl.value || state.cellPreview?.url || "").trim();
  }

  // An upload the CDN had not finished when the cell was saved has an id and no url.
  function cellIsStillChecking() {
    return Boolean(refs.imageUrl.dataset.mediaId) && String(refs.imageUrl.value || "") === "";
  }

  function clearCellImage() {
    if (refs.imageUrl.dataset.mediaId) {
      void destroyTemporaryMedia(refs.imageUrl.dataset.mediaId);
    }

    releaseCellPreview();
    refs.imageUrl.value = "";
    refs.imageUrl.dataset.mediaId = "";
    refs.imageUrl.dataset.originalName = "";
    renderImagePreview("");
    setImageStatus("");
  }

  function releaseCellPreview() {
    if (state.cellPreview) {
      state.cellPreview.release();
      state.cellPreview = null;
    }
  }

  function renderImagePreview(url) {
    const imageUrl = String(url || "").trim();
    const hasImage = imageUrl !== "";

    if (refs.imageViewBtn) refs.imageViewBtn.hidden = !hasImage;
    if (refs.imageRemoveBtn) refs.imageRemoveBtn.hidden = !hasImage;

    if (!hasImage) {
      refs.imagePreview.style.display = "none";
      refs.imagePreview.innerHTML = "";
      return;
    }

    refs.imagePreview.style.display = "block";
    refs.imagePreview.innerHTML = `<img src=\"${escapeHtml(imageUrl)}\" alt=\"${escapeHtml(label("questionImageAlt", "Question image"))}\">`;
  }

  async function saveModalQuestion(event) {
    if (event && typeof event.preventDefault === "function") {
      event.preventDefault();
    }

    const category = normalizeCategory(refs.modalCellCategory.value);
    const points = Number(refs.modalCellPoints.value || 0);
    const type = refs.contentType.value === "image" ? "image" : "text";
    const questionId = Number(refs.modalQuestionId.value || 0);

    let content = "";
    if (type === "image") {
      content = String(refs.imageUrl.value || "").trim();
      // An upload the server accepted but has not finished has no preview url yet: the question
      // carries its id and the save decides, as the other builders do
      if (!content && !String(refs.imageUrl.dataset.mediaId || "").trim()) {
        focusAndScroll(refs.uploadBtn);
        showInfo(label("imageRequired", "Upload an image."));
        return;
      }
    } else {
      content = String(refs.questionText.value || "").trim();
      if (!content) {
        focusAndScroll(refs.questionText);
        showInfo(label("questionRequired", "Enter the question text."));
        return;
      }
    }

    const answerText = String(refs.answerText.value || "").trim();
    if (!answerText) {
      focusAndScroll(refs.answerText);
      showInfo(label("answerRequired", "Enter the correct answer."));
      return;
    }

    const savedQuestion = upsertQuestionLocal({
      id: questionId,
      persistedId: questionId > 0 ? String(questionId) : "",
      category,
      points,
      content_type: type,
      content,
      image_caption: String(refs.imageCaption.value || "").trim(),
      answer_text: answerText,
      existing_media_id: refs.imageUrl.dataset.persistedMediaId || "",
      existing_image_name: refs.imageUrl.dataset.existingName || "",
      existing_preview_url: refs.imageUrl.dataset.existingPreviewUrl || "",
      temp_image_id: type === "image" ? (refs.imageUrl.dataset.mediaId || "") : "",
      image_name: type === "image" ? (refs.imageUrl.dataset.originalName || "") : "",
      preview_url: type === "image" ? refs.imageUrl.value : "",
      remove_image: type !== "image" && Boolean(refs.imageUrl.dataset.persistedMediaId || ""),
    });

    if (type !== "image" && refs.imageUrl.dataset.mediaId) {
      void destroyTemporaryMedia(refs.imageUrl.dataset.mediaId);
      refs.imageUrl.dataset.mediaId = "";
    }

    if (savedQuestion && refs.modalQuestionId) {
      refs.modalQuestionId.value = String(savedQuestion.id || "");
    }

    markDirty();
    closeModal();
    renderBoard();
    renderStats();
  }

  async function deleteModalQuestion() {
    const questionId = Number(refs.modalQuestionId.value || 0);
    if (!questionId) {
      closeModal();
      return;
    }

    const ok = await confirmDialog({
      title: label("deleteQuestionTitle", "Delete question"),
      message: label("deleteQuestionMessage", "Remove this question from the board?"),
      okLabel: label("confirmDelete", "Yes, delete"),
      cancelLabel: label("cancel", "Cancel"),
    });
    if (!ok) return;

    deleteQuestionLocal(questionId);

    markDirty();
    closeModal();
    renderBoard();
    renderStats();
  }

  function renderStats() {
    const requiredCount = state.categories.length * state.rows;
    const questionCount = state.questionsById.size;
    const missingCount = Math.max(0, requiredCount - questionCount);
    let totalPoints = 0;
    state.questionsById.forEach((question) => {
      totalPoints += Number(question.points || 0);
    });

    if (refs.statQuestions) {
      refs.statQuestions.textContent = label("questionCount", `${questionCount} questions`, { count: questionCount });
    }
    if (refs.statCategories) {
      refs.statCategories.textContent = label("categoryCount", `${state.categories.length} categories`, { count: state.categories.length });
    }
    if (refs.statGrid) {
      refs.statGrid.textContent = `${state.categories.length}x${state.rows}`;
    }
    if (refs.statPoints) {
      refs.statPoints.textContent = label("totalPoints", `${totalPoints} points`, { count: totalPoints });
    }
    renderReadiness(questionCount, requiredCount, missingCount);
    updateControlStates();
  }

  function renderReadiness(filledCount, requiredCount, missingCount) {
    const percent = requiredCount > 0 ? Math.min(100, Math.round((filledCount / requiredCount) * 100)) : 0;
    const canPlay = requiredCount > 0 && missingCount === 0;

    if (refs.readinessText) {
      refs.readinessText.textContent = canPlay
        ? label("boardReady", "All cells are ready. You can start the game now.")
        : label("boardProgress", `${filledCount} of ${requiredCount} cells are ready.`, {
            required: requiredCount,
            filled: filledCount,
          });
    }
    if (refs.readinessSub) {
      refs.readinessSub.textContent = canPlay
        ? label("boardReadySub", "Share the play link or launch the board when you are ready.")
        : label("boardMissingSub", `The board needs ${missingCount} more questions before it can be launched.`, {
            count: missingCount,
          });
    }
    if (refs.readinessBar) {
      refs.readinessBar.style.width = `${percent}%`;
      refs.readinessBar.classList.toggle("is-ready", canPlay);
    }
  }

  function ensurePlanLimitHint() {
    if (refs.planLimitHint) return refs.planLimitHint;
    const toolbar = refs.addRowBtn?.closest(".qb-toolbar") || refs.addColumnBtn?.closest(".qb-toolbar");
    if (!toolbar) return null;

    const hint = document.createElement("p");
    hint.id = PLAN_LIMIT_HINT_ID;
    hint.className = "qb-plan-limit text-xs font-medium text-warning-600 dark:text-warning-300";
    hint.setAttribute("role", "status");
    hint.tabIndex = -1;
    hint.hidden = true;
    toolbar.insertAdjacentElement("afterend", hint);
    refs.planLimitHint = hint;
    return hint;
  }

  function renderPlanLimit(columnBlockedByPlan, rowBlockedByPlan) {
    if (!state.maxCells) return;
    const message = label("planLimitReached", `A board can hold at most ${state.maxCells} questions on your current plan.`);
    const focused = document.activeElement;

    [[refs.addColumnBtn, columnBlockedByPlan], [refs.addRowBtn, rowBlockedByPlan]].forEach(([button, blocked]) => {
      if (!button) return;
      if (blocked) {
        button.title = message;
        button.setAttribute("aria-describedby", PLAN_LIMIT_HINT_ID);
      } else {
        button.removeAttribute("title");
        button.removeAttribute("aria-describedby");
      }
    });

    const hint = ensurePlanLimitHint();
    if (!hint) return;
    const visible = columnBlockedByPlan && rowBlockedByPlan;
    hint.textContent = message;
    hint.hidden = !visible;
    if (visible && (focused === refs.addColumnBtn || focused === refs.addRowBtn) && focused.disabled) {
      focusAndScroll(hint);
    }
  }

  function updateControlStates() {
    const columnBlockedByPlan = !boardFits(state.categories.length + 1, state.rows);
    const rowBlockedByPlan = !boardFits(state.categories.length, state.rows + 1);
    if (refs.addColumnBtn) {
      refs.addColumnBtn.disabled = state.categories.length >= state.maxCategories || columnBlockedByPlan;
    }
    if (refs.addRowBtn) {
      refs.addRowBtn.disabled = state.rows >= state.maxRows || rowBlockedByPlan;
    }
    renderPlanLimit(columnBlockedByPlan, rowBlockedByPlan);
    if (refs.removeRowBtn) {
      refs.removeRowBtn.disabled = state.rows <= state.minRows;
    }
    if (refs.rowsChip) {
      refs.rowsChip.textContent = label("rowsCount", `${state.rows} rows`, { count: state.rows });
    }
    if (refs.playBtn) {
      const canPlay = hasCompleteBoard();
      refs.playBtn.classList.toggle("is-disabled", !canPlay);
      if (canPlay) {
        refs.playBtn.removeAttribute("tabindex");
        refs.playBtn.removeAttribute("aria-disabled");
      } else {
        refs.playBtn.setAttribute("tabindex", "-1");
        refs.playBtn.setAttribute("aria-disabled", "true");
      }
    }

    updateSubmitActionState();
  }

  function focusCategoryInput(index) {
    const idx = Number(index);
    if (!Number.isInteger(idx) || idx < 0) return;
    window.requestAnimationFrame(() => {
      if (!refs.board) return;
      const header = refs.board.querySelector(`.qb-header-cell[data-index="${idx}"] .qb-category-input`);
      if (!header) return;
      header.focus();
      if (typeof header.select === "function") {
        header.select();
      }
    });
  }

  function focusAndScroll(element) {
    if (!element) return;
    if (typeof element.focus === "function") {
      element.focus({ preventScroll: true });
    }
  }

  function showInfo(message, title = label("infoTitle", "Info")) {
    return confirmDialog({
      title,
      message,
      okLabel: label("acknowledge", "Got it"),
      cancelLabel: "",
      danger: false,
    });
  }

  function confirmDialog(options) {
    const title = String((options && options.title) || label("confirmTitle", "Confirm action"));
    const message = String((options && options.message) || "");
    const okLabel = String((options && options.okLabel) || label("continue", "Continue"));
    const cancelLabel = options && typeof options.cancelLabel === "string" ? options.cancelLabel : label("cancel", "Cancel");
    const danger = Boolean(options && options.danger);

    if (!refs.dialog || !refs.dialogTitle || !refs.dialogMessage || !refs.dialogOk || !refs.dialogCancel) {
      return Promise.resolve(window.confirm(message || title));
    }

    refs.dialogTitle.textContent = title;
    refs.dialogMessage.textContent = message;
    refs.dialogOk.textContent = okLabel;
    refs.dialogCancel.textContent = cancelLabel || label("close", "Close");
    refs.dialogCancel.style.display = cancelLabel ? "inline-flex" : "none";
    refs.dialogOk.classList.remove("action-danger", "action-create", "action-save");
    refs.dialogOk.classList.add(danger ? "action-danger" : "action-save");
    beginModalFocus(refs.dialog, cancelLabel ? refs.dialogCancel : refs.dialogOk);
    refs.dialog.hidden = false;

    return new Promise((resolve) => {
      dialogResolver = resolve;
    });
  }

  function closeDialog(result) {
    if (!refs.dialog || refs.dialog.hidden) return;
    refs.dialog.hidden = true;
    restoreModalFocus(refs.dialog);
    if (dialogResolver) {
      const resolver = dialogResolver;
      dialogResolver = null;
      resolver(Boolean(result));
    }
  }

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/\"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }
})();
