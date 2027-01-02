const DRAFT_VERSION = 1;
const DRAFT_MAX_AGE_MS = 1000 * 60 * 60 * 24 * 7;
const TEMP_MEDIA_MAX_AGE_MS = 1000 * 60 * 60 * 24;
const DRAFT_WRITE_SUBMIT_WAIT_MS = 3000;

const watchTemporaryImageState = async (template, mediaUuid, headers) => {
    if (typeof window.edugamesWatchTemporaryImage !== 'function') {
        return { state: 'processing', previewUrl: '', message: '' };
    }

    return window.edugamesWatchTemporaryImage(template, mediaUuid, headers);
};

const builderUuid = () => {
    if (window.crypto?.randomUUID) {
        return window.crypto.randomUUID();
    }

    return `pair-${Date.now()}-${Math.random().toString(16).slice(2)}`;
};

const normalizeString = (value) => String(value ?? '').trim();

// Media identifiers travel as uuid strings. Builder drafts are retained for 14 days, so a
// draft written before the uuid migration still holds a legacy integer media id, which must
// keep posting under the legacy `*_id` field name for the backend's deprecated fallback to
// resolve it. Draft-compat only: remove once the 14-day draft window has elapsed post-deploy.
const isLegacyMediaId = (value) => /^\d+$/.test(normalizeString(value));

const mediaFieldName = (base, value) => `${base}_${isLegacyMediaId(value) ? 'id' : 'uuid'}`;

const mediaReference = (uuidValue, legacyValue = '') => normalizeString(uuidValue) || normalizeString(legacyValue);

const gameDraftEndpointUrl = (value) => {
    try {
        const url = new URL(String(value || ''), window.location.origin);
        const path = url.pathname.replace(/\/+$/, '');

        if (url.origin !== window.location.origin || !path.endsWith('/games/drafts')) {
            return '';
        }

        return url.toString();
    } catch (_) {
        return '';
    }
};

const requestJson = async (url, options = {}, config = {}) => {
    if (typeof window.edugamesRequestJson === 'function') {
        return window.edugamesRequestJson(url, options, config);
    }

    const response = await fetch(url, {
        credentials: 'same-origin',
        ...options,
    });
    const payload = await response.json().catch(() => ({}));

    return { response, payload };
};

const firstPayloadError = (payload) => {
    if (typeof window.edugamesFirstPayloadError === 'function') {
        return window.edugamesFirstPayloadError(payload);
    }

    if (payload?.errors && typeof payload.errors === 'object') {
        const first = Object.values(payload.errors)[0];

        if (Array.isArray(first) && first[0]) {
            return typeof first[0] === 'object' && first[0]?.message
                ? String(first[0].message)
                : String(first[0]);
        }
    }

    return '';
};

const imageUploadError = (file, maxKb, labels = {}) => {
    if (typeof window.edugamesImageUploadError === 'function') {
        return window.edugamesImageUploadError(file, maxKb, labels);
    }

    return Number(file?.size || 0) > Math.max(1, Number(maxKb || 10240)) * 1024
        ? String(labels.imageTooLarge || 'Image size must not exceed :max.').replace(':max', `${Math.ceil(Math.max(1, Number(maxKb || 10240)) / 1024)} MB`)
        : '';
};

const replaceObjectUrl = (target, key, file) => {
    if (typeof window.edugamesReplaceObjectUrl === 'function') {
        return window.edugamesReplaceObjectUrl(target, key, file);
    }

    if (!target || !key || !window.URL?.createObjectURL) {
        return '';
    }

    target[key] = window.URL.createObjectURL(file);

    return target[key];
};

const revokeObjectUrl = (url) => {
    if (typeof window.edugamesRevokeObjectUrl === 'function') {
        window.edugamesRevokeObjectUrl(url);
    }
};

const resolveCachedPreviewUrl = async (url) => {
    if (typeof window.edugamesResolveCachedImagePreviewUrl === 'function') {
        return window.edugamesResolveCachedImagePreviewUrl(url);
    }

    return String(url || '');
};

const destroyTemporaryMedia = async (template, mediaId, headers = {}) => {
    if (typeof window.edugamesDestroyTemporaryMedia === 'function') {
        return window.edugamesDestroyTemporaryMedia(template, mediaId, headers);
    }

    return false;
};

window.matchPairsBuilder = (config = {}) => ({
    min: Math.max(1, Number(config.min ?? 1)),
    max: Math.max(1, Number(config.max ?? 100)),
    draftKey: String(config.draftKey || 'edugames:builder:match-pairs:draft'),
    draftSyncUrl: gameDraftEndpointUrl(config.draftSyncUrl),
    draftLoadUrl: gameDraftEndpointUrl(config.draftLoadUrl),
    draftClearUrl: gameDraftEndpointUrl(config.draftClearUrl),
    draftServerDebounceMs: Math.max(1000, Number(config.draftServerDebounceMs ?? 7000)),
    contentSetUuid: config.contentSetUuid ? String(config.contentSetUuid) : '',
    revision: String(config.revision ?? ''),
    draftRevision: String(config.draftRevision ?? config.revision ?? ''),
    savedVersion: config.savedVersion === true,
    imageUploadUrl: String(config.imageUploadUrl || ''),
    coverUploadUrl: String(config.coverUploadUrl || ''),
    tempMediaDeleteUrlTemplate: String(config.tempMediaDeleteUrlTemplate || ''),
    mediaStateUrlTemplate: String(config.mediaStateUrlTemplate || ''),
    imageMaxKb: Math.max(1, Number(config.imageMaxKb || 10240)),
    coverMaxKb: Math.max(1, Number(config.coverMaxKb || config.imageMaxKb || 10240)),
    labels: config.labels || {},
    previewModal: {
        open: false,
        url: '',
        name: '',
    },
    savedLabel: '',
    savedTimer: null,
    pairs: [],
    subjects: [],
    coverPreviewUrl: '',
    coverMediaId: '',
    existingCoverMediaId: '',
    existingCoverPreviewUrl: '',
    coverIsTemporary: false,
    hasExistingCover: false,
    removeCover: false,
    coverUploading: false,
    coverProcessing: false,
    coverError: '',
    submissionAttempted: false,
    revealedKey: '',
    serverErrors: [],
    submitting: false,
    submitHeldForServerDraft: false,
    touchedFields: {
        title: false,
        language: false,
        grade: false,
        subject: false,
    },
    userInteractedSinceInit: false,
    serverDraftTimer: null,
    serverDraftRequestId: 0,
    serverDraftWrites: new Set(),
    serverDraftSuperseded: false,
    pendingServerDraftPayload: null,
    pendingServerDraftSignature: '',
    lastServerDraftSignature: '',
    restoreDraftEnabled: config.restoreDraft !== false,
    allowDraftRestoreOnSeed: config.allowDraftRestoreOnSeed === true,
    initialGradeIds: [],
    initialSubjectId: '',
    initialSnapshot: '',
    form: {
        game_key: 'match_pairs',
        title: '',
        description: '',
        language: document.documentElement.lang || 'uz',
        grade_id: '',
        grade_ids: [],
        grade_other: '',
        subject_id: '',
        visibility: 'public',
    },
    gradeOtherOpen: false,
    gradeOtherDraft: '',
    init() {
        window.addEventListener('pageshow', (event) => {
            if (event.persisted) {
                this.submitting = false;
                this.submitHeldForServerDraft = false;
            }
        });
        this.subjects = this.normalizeSubjects(config.subjects || []);
        this.applyInitial(config.initial || {});
        this.ensureMinimumPairs();
        this.syncSubjectSelection();
        this.syncSubjectSelectElement();
        this.captureInitialSnapshot();

        const restoredDraft = this.restoreDraft();

        if (restoredDraft) {
            this.ensureMinimumPairs();
            this.syncSubjectSelection();
            this.syncSubjectSelectElement();
        }

        void this.restoreServerDraft(restoredDraft);
        this.initServerErrors();

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden') {
                this.flushServerDraft({ keepalive: true });
            }
        });

        window.addEventListener('beforeunload', (event) => {
            if (this.submitting || !this.hasPendingChanges()) {
                return;
            }

            event.preventDefault();
            event.returnValue = '';
        });
    },
    normalizeSubjects(subjects) {
        return this.objectValues(subjects)
            .map((subject) => ({
                id: String(subject?.id ?? ''),
                name: String(subject?.name ?? ''),
                grade_id: subject?.grade_id ? String(subject.grade_id) : '',
                grade_ids: Array.isArray(subject?.grade_ids)
                    ? subject.grade_ids.map((id) => String(id)).filter(Boolean)
                    : [],
                is_fallback: Boolean(subject?.is_fallback),
            }))
            .filter((subject) => subject.id !== '' && subject.name !== '');
    },
    normalizeGradeIds(values) {
        const normalized = this.objectValues(values)
            .map((value) => normalizeString(value))
            .filter((value) => value !== '' && /^\d+$/.test(value));

        return [...new Set(normalized)].sort((left, right) => Number(left) - Number(right));
    },
    normalizeSideType(value) {
        return normalizeString(value).toLowerCase() === 'image' ? 'image' : 'text';
    },
    createEmptyPair() {
        return this.normalizePair({});
    },
    normalizePair(pair = {}) {
        const leftRemoveImage = Boolean(pair.left_remove_image);
        const rightRemoveImage = Boolean(pair.right_remove_image);
        const leftHasTemporary = String(pair.left_temp_image_id || pair.left_temp_image_uuid || '') !== '';
        const leftExistingImageName = String(
            pair.left_existingImageName
            || pair.left_existing_image_name
            || (leftHasTemporary ? '' : (pair.left_imageName || pair.left_image_name || '')),
        );
        const leftExistingImagePreviewUrl = String(
            pair.left_existingImagePreviewUrl
            || pair.left_existing_image_preview_url
            || (leftHasTemporary ? '' : (pair.left_imagePreviewUrl || pair.left_image_preview_url || '')),
        );
        const rightHasTemporary = String(pair.right_temp_image_id || pair.right_temp_image_uuid || '') !== '';
        const rightExistingImageName = String(
            pair.right_existingImageName
            || pair.right_existing_image_name
            || (rightHasTemporary ? '' : (pair.right_imageName || pair.right_image_name || '')),
        );
        const rightExistingImagePreviewUrl = String(
            pair.right_existingImagePreviewUrl
            || pair.right_existing_image_preview_url
            || (rightHasTemporary ? '' : (pair.right_imagePreviewUrl || pair.right_image_preview_url || '')),
        );

        return {
            id: String(pair.id || builderUuid()),
            persistedId: pair.persistedId
                ? String(pair.persistedId)
                : (pair.persisted_id ? String(pair.persisted_id) : ''),
            left_type: this.normalizeSideType(pair.left_type || 'text'),
            left_text: String(pair.left_text || ''),
            left_imageName: leftRemoveImage ? '' : String(pair.left_imageName || pair.left_image_name || leftExistingImageName || ''),
            left_imagePreviewUrl: leftRemoveImage ? '' : String(pair.left_imagePreviewUrl || pair.left_image_preview_url || leftExistingImagePreviewUrl || ''),
            left_imageLocalPreviewUrl: '',
            left_imageServerPreviewUrl: String(pair.left_imageServerPreviewUrl || ''),
            left_existing_media_id: mediaReference(pair.left_existing_media_uuid, pair.left_existing_media_id),
            left_existingImageName: leftExistingImageName,
            left_existingImagePreviewUrl: leftExistingImagePreviewUrl,
            left_temp_image_id: mediaReference(pair.left_temp_image_uuid, pair.left_temp_image_id),
            left_remove_image: leftRemoveImage,
            left_imageUploading: false,
            left_imageError: '',
            right_type: this.normalizeSideType(pair.right_type || 'text'),
            right_text: String(pair.right_text || ''),
            right_imageName: rightRemoveImage ? '' : String(pair.right_imageName || pair.right_image_name || rightExistingImageName || ''),
            right_imagePreviewUrl: rightRemoveImage ? '' : String(pair.right_imagePreviewUrl || pair.right_image_preview_url || rightExistingImagePreviewUrl || ''),
            right_imageLocalPreviewUrl: '',
            right_imageServerPreviewUrl: String(pair.right_imageServerPreviewUrl || ''),
            right_existing_media_id: mediaReference(pair.right_existing_media_uuid, pair.right_existing_media_id),
            right_existingImageName: rightExistingImageName,
            right_existingImagePreviewUrl: rightExistingImagePreviewUrl,
            right_temp_image_id: mediaReference(pair.right_temp_image_uuid, pair.right_temp_image_id),
            right_remove_image: rightRemoveImage,
            right_imageUploading: false,
            right_imageError: '',
            touchedFields: pair.touchedFields && typeof pair.touchedFields === 'object'
                ? { ...pair.touchedFields }
                : {},
        };
    },
    applyInitial(initial) {
        this.form = {
            ...this.form,
            game_key: String(initial.game_key || this.form.game_key || 'match_pairs'),
            title: String(initial.title || ''),
            description: String(initial.description || ''),
            language: String(initial.language || this.form.language || 'uz'),
            grade_id: initial.grade_id ? String(initial.grade_id) : '',
            grade_ids: this.normalizeGradeIds(initial.grade_ids || (initial.grade_id ? [initial.grade_id] : [])),
            subject_id: initial.subject_id ? String(initial.subject_id) : '',
            visibility: initial.visibility === 'private' ? 'private' : 'public',
        };
        this.syncPrimaryGrade();
        this.initialGradeIds = this.selectedGradeIds();
        this.initialSubjectId = this.form.subject_id;
        this.coverPreviewUrl = String(initial.coverPreviewUrl || '');
        this.coverMediaId = initial.coverMediaId ? String(initial.coverMediaId) : '';
        this.existingCoverMediaId = initial.existingCoverMediaId ? String(initial.existingCoverMediaId) : '';
        this.existingCoverPreviewUrl = String(initial.existingCoverPreviewUrl || '');
        this.coverIsTemporary = Boolean(initial.coverIsTemporary);
        this.hasExistingCover = Boolean(initial.hasExistingCover || this.existingCoverMediaId || this.existingCoverPreviewUrl);
        this.removeCover = Boolean(initial.removeCover);
        this.coverUploading = false;
        this.coverError = '';

        const initialPairs = this.objectValues(initial.pairs || initial.questions || []);
        this.pairs = initialPairs.length > 0
            ? initialPairs.map((pair) => this.normalizePair(pair))
            : [];
    },
    objectValues(value) {
        if (Array.isArray(value)) {
            return value;
        }

        if (value && typeof value === 'object') {
            return Object.values(value);
        }

        return [];
    },
    ensureMinimumPairs() {
        while (this.pairs.length < this.min) {
            this.pairs.push(this.createEmptyPair());
        }
    },
    selectedGradeIds() {
        return this.normalizeGradeIds(this.form.grade_ids || []);
    },
    syncPrimaryGrade() {
        this.form.grade_ids = this.normalizeGradeIds(this.form.grade_ids || []);
        this.form.grade_id = this.form.grade_ids[0] || '';
    },
    gradeSelected(gradeId) {
        return this.selectedGradeIds().includes(String(gradeId));
    },
    gradeOtherLabel() {
        return String(this.form.grade_other || '').trim();
    },
    hasGradeOther() {
        return this.gradeOtherLabel() !== '';
    },
    openGradeOther() {
        this.gradeOtherDraft = this.gradeOtherLabel();
        this.gradeOtherOpen = true;
    },
    closeGradeOther() {
        this.gradeOtherOpen = false;
    },
    // One selection at a time (O-366): a free level clears the grades and a
    // grade clears the label, so the pair is never posted.
    confirmGradeOther() {
        const label = String(this.gradeOtherDraft || '').replace(/\s+/g, ' ').trim().slice(0, 40);

        this.form.grade_other = label;

        if (label !== '') {
            this.form.grade_ids = [];
            this.form.grade_id = '';
            this.syncPrimaryGrade();
        }

        this.gradeOtherOpen = false;
        this.syncSubjectSelection();
        this.syncSubjectSelectElement();
        this.persistDraft();
    },
    clearGradeOther() {
        this.form.grade_other = '';
        this.gradeOtherDraft = '';
        this.gradeOtherOpen = false;
        this.syncSubjectSelection();
        this.syncSubjectSelectElement();
        this.persistDraft();
    },
    toggleGrade(gradeId) {
        const normalized = String(gradeId);
        this.markFieldTouched('grade');
        this.form.grade_other = '';
        const selected = this.selectedGradeIds();
        const next = selected.includes(normalized)
            ? selected.filter((id) => id !== normalized)
            : [...selected, normalized];

        this.form.grade_ids = this.normalizeGradeIds(next);
        this.syncPrimaryGrade();
        this.syncSubjectSelection();
        this.syncSubjectSelectElement();
        this.persistDraft();
    },
    catalogSubjectMatchesGrade(subject, gradeId) {
        const gradeIds = Array.isArray(subject?.grade_ids)
            ? subject.grade_ids.map((id) => String(id)).filter(Boolean)
            : [];

        if (gradeIds.length > 0) {
            return gradeIds.includes(String(gradeId));
        }

        return String(subject?.grade_id || '') === String(gradeId);
    },
    realAvailableSubjects() {
        const selected = this.selectedGradeIds();

        if (selected.length === 0) {
            // A free level has no grade->subject association, so the whole
            // catalogue is offered rather than none (O-366, SR-01).
            return this.hasGradeOther()
                ? this.subjects.filter((subject) => !subject.is_fallback)
                : [];
        }

        return this.subjects.filter((subject) => {
            if (subject.is_fallback) {
                return false;
            }

            return selected.some((gradeId) => this.catalogSubjectMatchesGrade(subject, gradeId));
        });
    },
    availableSubjects() {
        const available = this.realAvailableSubjects();
        const preservedSubject = this.preservedSubjectOption();
        const fallback = this.fallbackSubjectOption();

        if (preservedSubject && !available.some((subject) => subject.id === preservedSubject.id)) {
            available.push(preservedSubject);
        }

        if (fallback) {
            return available.some((subject) => subject.id === fallback.id)
                ? available
                : [...available, fallback];
        }

        return available;
    },
    fallbackSubjectOption() {
        return this.subjects.find((subject) => subject.is_fallback) || null;
    },
    preservedSubjectOption() {
        const subjectId = String(this.form.subject_id || '');

        if (
            subjectId === ''
            || subjectId === 'other'
            || subjectId !== String(this.initialSubjectId || '')
            || this.selectedGradeIds().join(',') !== this.initialGradeIds.join(',')
        ) {
            return null;
        }

        return this.subjects.find((subject) => subject.id === subjectId) || null;
    },
    syncSubjectSelection() {
        this.syncPrimaryGrade();

        if (this.selectedGradeIds().length === 0 && !this.hasGradeOther()) {
            this.form.subject_id = '';
            this.syncSubjectSelectElement();
            return;
        }

        const fallback = this.fallbackSubjectOption();
        const availableSubjects = this.availableSubjects();
        const allowedIds = availableSubjects.map((subject) => String(subject.id));
        const currentSubjectId = String(this.form.subject_id || '');

        if (!currentSubjectId && fallback && availableSubjects.length === 1 && availableSubjects[0].id === fallback.id) {
            this.form.subject_id = fallback.id;
            this.syncSubjectSelectElement();
            return;
        }

        if (currentSubjectId && !allowedIds.includes(currentSubjectId)) {
            this.form.subject_id = fallback && availableSubjects.length === 1 && availableSubjects[0].id === fallback.id
                ? fallback.id
                : '';
        }

        this.syncSubjectSelectElement();
    },
    syncSubjectSelectElement() {
        this.$nextTick(() => {
            const select = this.$refs.subjectSelect;

            if (!select) {
                return;
            }

            const value = String(this.form.subject_id || '');
            select.value = value;

            if (select._x_model?.set) {
                select._x_model.set(value);
            }
        });
    },
    hasCoverImage() {
        if (this.removeCover) {
            return false;
        }

        return Boolean(this.coverPreviewUrl || this.coverMediaId || this.existingCoverPreviewUrl || this.existingCoverMediaId);
    },
    coverStatusLabel() {
        if (!this.hasCoverImage()) {
            return this.labels.coverNone || '';
        }

        return this.labels.coverSelected || '';
    },
    coverMediaValue() {
        return this.removeCover || this.coverMediaId === this.existingCoverMediaId ? '' : String(this.coverMediaId || '');
    },
    coverMediaField() {
        return mediaFieldName('cover_media', this.coverMediaValue());
    },
    existingCoverMediaValue() {
        if (this.removeCover || this.coverMediaValue() !== '') {
            return '';
        }

        return String(this.existingCoverMediaId || '');
    },
    existingCoverMediaField() {
        return mediaFieldName('existing_cover_media', this.existingCoverMediaValue());
    },
    clearCoverImage(options = {}) {
        const hadExistingCover = Boolean(this.existingCoverMediaId);
        const tempMediaId = this.coverIsTemporary ? String(this.coverMediaId || '') : '';

        revokeObjectUrl(this.coverPreviewUrl);

        if (tempMediaId !== '') {
            void this.deleteTemporaryMedia(tempMediaId);
        }

        this.coverPreviewUrl = tempMediaId !== '' && hadExistingCover
            ? this.existingCoverPreviewUrl
            : '';
        this.coverMediaId = '';
        this.coverIsTemporary = false;
        this.coverUploading = false;
        this.coverError = '';
        this.removeCover = hadExistingCover && tempMediaId === '';

        if (options.persist !== false) {
            this.persistDraft();
        }
    },
    async followCoverImageState(removeCover = false) {
        this.coverError = '';
        this.coverProcessing = true;

        const result = await watchTemporaryImageState(this.mediaStateUrlTemplate, this.coverMediaId, this.uploadHeaders());

        this.coverProcessing = false;

        if (result.state === 'ready') {
            this.coverPreviewUrl = result.previewUrl;

            return;
        }

        if (result.state === 'processing') {
            return;
        }

        this.coverError = result.message || this.labels.imageUploadFailed || '';
        this.clearRefusedCover(null, removeCover);
    },
    clearRefusedCover(previous = null, removeCover = false) {
        revokeObjectUrl(this.coverPreviewUrl);
        this.coverMediaId = previous ? previous.coverMediaId : '';
        this.coverIsTemporary = previous ? previous.coverIsTemporary : false;
        this.removeCover = removeCover === true;
        this.coverPreviewUrl = this.removeCover
            ? ''
            : (previous ? previous.coverPreviewUrl : String(this.existingCoverPreviewUrl || ''));
    },
    async uploadCoverImage(event) {
        const file = event?.target?.files?.[0] || null;

        if (!file) {
            return;
        }

        const uploadError = imageUploadError(file, this.coverMaxKb, this.labels);
        if (uploadError) {
            this.coverError = uploadError;
            if (event?.target) {
                event.target.value = '';
            }
            return;
        }

        const previousCover = {
            coverMediaId: String(this.coverMediaId || ''),
            coverIsTemporary: Boolean(this.coverIsTemporary),
            coverPreviewUrl: String(this.coverPreviewUrl || ''),
            removeCover: this.removeCover === true,
        };
        let coverAccepted = false;

        this.coverUploading = true;
        this.coverError = '';
        this.removeCover = false;

        if (window.URL?.createObjectURL) {
            this.coverPreviewUrl = window.URL.createObjectURL(file);
        }

        if (!this.coverUploadUrl) {
            this.coverUploading = false;
            this.persistDraft();
            return;
        }

        const formData = new FormData();
        formData.append('image', file);

        if (this.coverIsTemporary && this.coverMediaId) {
            formData.append(mediaFieldName('replace_media', this.coverMediaId), this.coverMediaId);
        }

        try {
            const { response, payload } = await requestJson(this.coverUploadUrl, {
                method: 'POST',
                headers: this.uploadHeaders(),
                body: formData,
            }, { onCsrfMismatch: 'reload' });

            if (!response.ok) {
                throw new Error(firstPayloadError(payload) || this.labels.imageUploadFailed || 'Image upload failed.');
            }

            coverAccepted = true;
            this.coverMediaId = payload?.data?.media_uuid ? String(payload.data.media_uuid) : '';
            revokeObjectUrl(this.coverPreviewUrl);
            this.coverPreviewUrl = String(payload?.data?.preview_url || this.coverPreviewUrl || '');
            this.coverIsTemporary = true;
            this.removeCover = false;

            if (event?.target) {
                event.target.value = '';
            }

            if (String(payload?.data?.state || '') === 'processing') {
                await this.followCoverImageState(previousCover.removeCover);
            }
        } catch (error) {
            this.coverError = error?.message || this.labels.imageUploadFailed || 'Image upload failed.';
            this.clearRefusedCover(coverAccepted ? null : previousCover, previousCover.removeCover);
        } finally {
            this.coverUploading = false;
            this.persistDraft();
        }
    },
    addPair(shouldPersist = true) {
        if (this.pairs.length >= this.max) {
            return;
        }

        this.pairs.push(this.createEmptyPair());

        if (shouldPersist) {
            this.persistDraft();
        }
    },
    removePair(index) {
        if (this.pairs.length <= this.min) {
            return;
        }

        this.clearSideImage(this.pairs[index], 'left', { persist: false });
        this.clearSideImage(this.pairs[index], 'right', { persist: false });
        this.pairs.splice(index, 1);
        this.persistDraft();
    },
    pairField(index, field) {
        return `questions[${index}][${field}]`;
    },
    sideExistingMediaValue(pair, side) {
        return String(pair?.[`${side}_existing_media_id`] || '');
    },
    sideExistingMediaField(index, pair, side) {
        return this.pairField(index, mediaFieldName(`${side}_existing_media`, this.sideExistingMediaValue(pair, side)));
    },
    sideTempMediaValue(pair, side) {
        return String(pair?.[`${side}_temp_image_id`] || '');
    },
    sideTempMediaField(index, pair, side) {
        return this.pairField(index, mediaFieldName(`${side}_temp_image`, this.sideTempMediaValue(pair, side)));
    },
    sideHasImage(pair, side) {
        if (pair?.[`${side}_temp_image_id`]) {
            return true;
        }

        if (pair?.[`${side}_remove_image`]) {
            return false;
        }

        return Boolean(
            pair?.[`${side}_imagePreviewUrl`]
            || pair?.[`${side}_existingImagePreviewUrl`]
            || pair?.[`${side}_existingImageName`]
            || pair?.[`${side}_existing_media_id`],
        );
    },
    sideImageStatusLabel(pair, side) {
        if (pair?.[`${side}_imageUploading`]) {
            return this.labels.imageUploading || '';
        }

        if (pair?.[`${side}_imageProcessing`]) {
            return this.labels.imageProcessing || '';
        }

        if (pair?.[`${side}_imageName`]) {
            return String(pair[`${side}_imageName`]);
        }

        return this.labels.imageSelected || '';
    },
    setSideType(pair, side, type) {
        this.markPairTouched(pair, `${side}_type`);
        pair[`${side}_type`] = this.normalizeSideType(type);
        pair[`${side}_imageError`] = '';
        this.persistDraft();
    },
    clearSideImage(pair, side, options = {}) {
        const existingKey = `${side}_existing_media_id`;
        const tempKey = `${side}_temp_image_id`;
        const removeKey = `${side}_remove_image`;
        const localPreviewKey = `${side}_imageLocalPreviewUrl`;
        const existingPreviewKey = `${side}_existingImagePreviewUrl`;
        const existingNameKey = `${side}_existingImageName`;
        const tempMediaId = String(pair[tempKey] || '');
        const hasExistingImage = Boolean(pair[existingKey] || pair[existingPreviewKey] || pair[existingNameKey]);

        if (tempMediaId !== '') {
            void this.deleteTemporaryMedia(tempMediaId);
        }

        revokeObjectUrl(pair[localPreviewKey]);
        pair[localPreviewKey] = '';
        pair[`${side}_imageServerPreviewUrl`] = '';
        pair[`${side}_imageUploading`] = false;
        pair[`${side}_imageError`] = '';
        pair[tempKey] = '';

        if (tempMediaId !== '' && hasExistingImage) {
            pair[`${side}_imageName`] = pair[existingNameKey] || '';
            pair[`${side}_imagePreviewUrl`] = pair[existingPreviewKey] || '';
            pair[removeKey] = false;
        } else {
            pair[`${side}_imageName`] = '';
            pair[`${side}_imagePreviewUrl`] = '';
            pair[removeKey] = pair[existingKey] !== '' && tempMediaId === '';
        }

        if (options.persist !== false) {
            this.persistDraft();
        }
    },
    async followSideImageState(pair, side, restorePreviousImage) {
        pair[`${side}_imageProcessing`] = true;

        const result = await watchTemporaryImageState(this.mediaStateUrlTemplate, pair[`${side}_temp_image_id`], this.uploadHeaders());

        pair[`${side}_imageProcessing`] = false;

        if (result.state === 'ready') {
            pair[`${side}_imageServerPreviewUrl`] = result.previewUrl;
            pair[`${side}_imagePreviewUrl`] = String(pair[`${side}_imageLocalPreviewUrl`] || result.previewUrl);

            return;
        }

        if (result.state === 'processing') {
            return;
        }

        pair[`${side}_imageError`] = result.message || this.labels.imageUploadFailed || '';
        revokeObjectUrl(pair[`${side}_imageLocalPreviewUrl`]);
        pair[`${side}_imageLocalPreviewUrl`] = '';
        restorePreviousImage();
    },
    async uploadSideImage(pair, side, event) {
        const file = event?.target?.files?.[0] || null;

        if (!file) {
            return;
        }

        this.markPairTouched(pair, `${side}_image`);

        const uploadError = imageUploadError(file, this.imageMaxKb, this.labels);
        if (uploadError) {
            pair[`${side}_imageError`] = uploadError;
            if (event?.target) {
                event.target.value = '';
            }
            return;
        }

        const previousImage = {
            previewUrl: this.persistablePreviewUrl(pair, side),
            name: String(pair[`${side}_imageName`] || ''),
            tempImageId: String(pair[`${side}_temp_image_id`] || ''),
            remove: Boolean(pair[`${side}_remove_image`]),
            existingPreviewUrl: String(pair[`${side}_existingImagePreviewUrl`] || ''),
        };
        let accepted = false;

        const restorePreviousImage = () => {
            const lostTemporary = accepted && previousImage.tempImageId !== '';

            pair[`${side}_temp_image_id`] = lostTemporary ? '' : previousImage.tempImageId;
            pair[`${side}_imageServerPreviewUrl`] = '';
                pair[`${side}_imagePreviewUrl`] = lostTemporary
                ? (previousImage.remove ? '' : previousImage.existingPreviewUrl)
                : previousImage.previewUrl;
            pair[`${side}_imageName`] = lostTemporary ? '' : previousImage.name;
            pair[`${side}_remove_image`] = previousImage.remove;
        };

        pair[`${side}_imageUploading`] = true;
        pair[`${side}_imageError`] = '';
        pair[`${side}_remove_image`] = false;

        const localPreviewUrl = replaceObjectUrl(pair, `${side}_imageLocalPreviewUrl`, file);
        if (localPreviewUrl !== '') {
            pair[`${side}_imagePreviewUrl`] = localPreviewUrl;
        }

        if (!this.imageUploadUrl) {
            pair[`${side}_imageUploading`] = false;
            pair[`${side}_imageName`] = file.name || '';
            this.persistDraft();
            return;
        }

        const formData = new FormData();
        formData.append('image', file);

        if (pair[`${side}_temp_image_id`]) {
            const replaceValue = pair[`${side}_temp_image_id`];
            formData.append(mediaFieldName('replace_media', replaceValue), replaceValue);
        }

        try {
            const { response, payload } = await requestJson(this.imageUploadUrl, {
                method: 'POST',
                headers: this.uploadHeaders(),
                body: formData,
            }, { onCsrfMismatch: 'reload' });

            if (!response.ok) {
                throw new Error(firstPayloadError(payload) || this.labels.imageUploadFailed || 'Image upload failed.');
            }

            accepted = true;
            pair[`${side}_temp_image_id`] = payload?.data?.media_uuid ? String(payload.data.media_uuid) : '';
            pair[`${side}_imageServerPreviewUrl`] = String(payload?.data?.preview_url || '');
            pair[`${side}_imageName`] = String(payload?.data?.original_name || file.name || '');
            pair[`${side}_imagePreviewUrl`] = String(pair[`${side}_imageLocalPreviewUrl`] || pair[`${side}_imagePreviewUrl`] || payload?.data?.preview_url || '');
            pair[`${side}_remove_image`] = false;

            if (event?.target) {
                event.target.value = '';
            }

            if (String(payload?.data?.state || '') === 'processing') {
                await this.followSideImageState(pair, side, restorePreviousImage);
            }
        } catch (error) {
            pair[`${side}_imageError`] = error?.message || this.labels.imageUploadFailed || 'Image upload failed.';
            revokeObjectUrl(pair[`${side}_imageLocalPreviewUrl`]);
            pair[`${side}_imageLocalPreviewUrl`] = '';
            restorePreviousImage();
        } finally {
            pair[`${side}_imageUploading`] = false;
            this.persistDraft();
        }
    },
    persistablePreviewUrl(pair, side) {
        const previewUrl = String(pair?.[`${side}_imagePreviewUrl`] || '');

        if (!previewUrl.startsWith('blob:')) {
            return previewUrl;
        }

        return String(pair?.[`${side}_imageServerPreviewUrl`] || pair?.[`${side}_existingImagePreviewUrl`] || '');
    },
    uploadHeaders() {
        return {
            Accept: 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
        };
    },
    deleteTemporaryMedia(mediaId) {
        return destroyTemporaryMedia(this.tempMediaDeleteUrlTemplate, mediaId, this.uploadHeaders());
    },
    purgeCurrentTemporaryMedia() {
        const mediaIds = new Set();

        if (this.coverIsTemporary && this.coverMediaId) {
            mediaIds.add(String(this.coverMediaId));
        }

        this.pairs.forEach((pair) => {
            if (pair?.left_temp_image_id) {
                mediaIds.add(String(pair.left_temp_image_id));
            }

            if (pair?.right_temp_image_id) {
                mediaIds.add(String(pair.right_temp_image_id));
            }
        });

        mediaIds.forEach((mediaId) => {
            void this.deleteTemporaryMedia(mediaId);
        });
    },
    markFieldTouched(field) {
        const key = normalizeString(field);

        if (key !== '' && Object.prototype.hasOwnProperty.call(this.touchedFields, key)) {
            this.touchedFields[key] = true;
        }
    },
    markPairTouched(pair, field) {
        if (!pair || typeof pair !== 'object') {
            return;
        }

        const key = normalizeString(field);
        if (key === '') {
            return;
        }

        pair.touchedFields = {
            ...(pair.touchedFields && typeof pair.touchedFields === 'object' ? pair.touchedFields : {}),
            [key]: true,
        };
    },
    shouldShowFieldError(field) {
        return this.submissionAttempted || this.touchedFields[normalizeString(field)] === true;
    },
    shouldShowPairError(pair, side, mode) {
        if (this.submissionAttempted) {
            return true;
        }

        const touched = pair?.touchedFields && typeof pair.touchedFields === 'object'
            ? pair.touchedFields
            : {};
        const prefix = normalizeString(side);
        const normalizedMode = normalizeString(mode);

        if (normalizedMode === 'image') {
            return touched[`${prefix}_image`] === true;
        }

        return touched[`${prefix}_text`] === true;
    },
    activePairsCount() {
        return this.pairs.length;
    },
    activePairsCountLabel() {
        const count = this.activePairsCount();
        const template = count === 1
            ? (this.labels.count || ':count pair')
            : (this.labels.countPlural || ':count pairs');

        return template.replace(':count', String(count));
    },
    hasUploadingPairs() {
        return this.pairs.some((pair) => (
            pair.left_imageUploading
            || pair.right_imageUploading
        ));
    },
    lengthLimitIssue(value, limit, label) {
        return String(value || '').length > limit ? String(label || '').replace(':max', String(limit)) : '';
    },
    titleIssue() {
        const title = normalizeString(this.form.title);

        if (title === '') {
            return this.labels.titleRequired || '';
        }

        if (title.length < 3) {
            return this.labels.titleMin || '';
        }

        return this.lengthLimitIssue(this.form.title, 150, this.labels.titleMax);
    },
    descriptionIssue() {
        const value = normalizeString(this.form.description);

        if (value === '') {
            return this.labels.descriptionRequired || '';
        }

        if (value.length < 20) {
            return String(this.labels.descriptionMin || '').replace(':min', '20');
        }

        return this.lengthLimitIssue(this.form.description, 300, this.labels.descriptionMax);
    },
    languageIssue() {
        return normalizeString(this.form.language) === ''
            ? (this.labels.languageRequired || '')
            : '';
    },
    gradeIssue() {
        if (this.hasGradeOther()) {
            return '';
        }

        return this.selectedGradeIds().length === 0
            ? (this.labels.gradeRequired || '')
            : '';
    },
    subjectIssue() {
        const subjectId = normalizeString(this.form.subject_id);

        if (subjectId === '') {
            return this.labels.subjectRequired || '';
        }

        if (subjectId === 'other' || this.selectedGradeIds().length === 0) {
            return '';
        }

        return this.availableSubjects().some((subject) => subject.id === subjectId)
            ? ''
            : (this.labels.subjectGrade || this.labels.subjectRequired || '');
    },
    pairTextIssue(pair, side) {
        if (pair?.[`${side}_type`] !== 'text') {
            return '';
        }

        if (normalizeString(pair?.[`${side}_text`]) === '') {
            return this.labels[`${side}TextRequired`] || '';
        }

        return this.lengthLimitIssue(pair?.[`${side}_text`], 1000, this.labels.pairTextMax);
    },
    pairImageIssue(pair, side) {
        if (pair?.[`${side}_type`] !== 'image') {
            return '';
        }

        return this.sideHasImage(pair, side)
            ? ''
            : (this.labels[`${side}ImageRequired`] || '');
    },
    pairsIssue() {
        if (this.pairs.length < this.min) {
            return this.labels.pairRequired || '';
        }

        return this.pairs.length > this.max
            ? (this.labels.limitReached || '')
            : '';
    },
    titleError() {
        return this.shouldShowFieldError('title') ? this.titleIssue() : '';
    },
    descriptionError() {
        return this.submissionAttempted ? this.descriptionIssue() : '';
    },
    languageError() {
        return this.shouldShowFieldError('language') ? this.languageIssue() : '';
    },
    gradeError() {
        return this.shouldShowFieldError('grade') ? this.gradeIssue() : '';
    },
    subjectError() {
        return this.shouldShowFieldError('subject') ? this.subjectIssue() : '';
    },
    pairTextError(pair, side) {
        return this.shouldShowPairError(pair, side, 'text') ? this.pairTextIssue(pair, side) : '';
    },
    pairImageError(pair, side) {
        return this.shouldShowPairError(pair, side, 'image') ? this.pairImageIssue(pair, side) : '';
    },
    pairsError() {
        return this.submissionAttempted ? this.pairsIssue() : '';
    },
    hasClientErrors() {
        return this.collectErrors().length > 0;
    },
    firstBlockingError() {
        return this.collectErrors()[0]?.message || '';
    },
    errorTools() {
        return window.builderErrorReveal || {};
    },
    builderNode(selector) {
        return this.$root?.querySelector?.(selector) || null;
    },
    builderField(name) {
        return this.builderNode(`[data-builder-field="${name}"]`);
    },
    builderItem(pairId) {
        const nodes = this.$root?.querySelectorAll?.('[data-builder-item]') || [];

        return Array.from(nodes).find((node) => node.dataset?.builderItem === String(pairId)) || null;
    },
    pairErrorKey(pair, field) {
        return `pair.${pair?.id}.${field}`;
    },
    isMarked(key) {
        return this.revealedKey !== '' && this.revealedKey === key && this.collectErrors().some((entry) => entry.key === key);
    },
    isPairMarked(pair) {
        return this.revealedKey.startsWith(`pair.${pair?.id}.`) && this.isMarked(this.revealedKey);
    },
    fieldTarget(key, rank, focus = null) {
        return {
            key,
            order: [rank, -1, 0],
            scrollTo: 'anchor',
            resolveAnchor: () => this.builderField(key),
            resolveFocus: () => (focus ? this.builderNode(focus) : null),
        };
    },
    pairTarget(pair, index, control) {
        const rank = { left_text: 0, left_image: 1, right_text: 2, right_image: 3 }[control] ?? 0;

        return {
            key: this.pairErrorKey(pair, control),
            order: [20, index, rank],
            resolveAnchor: () => this.builderItem(pair.id),
            resolveFocus: () => this.builderItem(pair.id)?.querySelector?.(`[data-builder-side="${control}"]`) || null,
        };
    },
    collectErrors() {
        const entries = [];
        const add = (target, message) => {
            if (message) {
                entries.push({ ...target, message });
            }
        };
        const uploading = this.labels.imageUploading || 'Uploading...';

        add(this.fieldTarget('title', 0, '#title'), this.titleIssue());
        add(this.fieldTarget('description', 1, '#description'), this.descriptionIssue());
        add(this.fieldTarget('grade', 2, '[data-builder-field="grade"] button'), this.gradeIssue());
        add(this.fieldTarget('cover', 3), this.coverUploading ? uploading : '');
        add(this.fieldTarget('language', 4, '[data-builder-field="language"] button'), this.languageIssue());
        add(this.fieldTarget('subject', 5, '#subject_id'), this.subjectIssue());
        add(this.fieldTarget('pairs', 10), this.pairsIssue());

        this.pairs.forEach((pair, index) => {
            add(this.pairTarget(pair, index, 'left_text'), this.pairTextIssue(pair, 'left'));
            add(this.pairTarget(pair, index, 'left_image'), this.pairImageIssue(pair, 'left') || (pair.left_imageUploading ? uploading : ''));
            add(this.pairTarget(pair, index, 'right_text'), this.pairTextIssue(pair, 'right'));
            add(this.pairTarget(pair, index, 'right_image'), this.pairImageIssue(pair, 'right') || (pair.right_imageUploading ? uploading : ''));
        });

        const tools = this.errorTools();
        const sorted = typeof tools.sortBuilderErrors === 'function' ? tools.sortBuilderErrors(entries) : entries;

        return typeof tools.mergeServerErrors === 'function' ? tools.mergeServerErrors(sorted, this.serverErrors) : sorted;
    },
    serverErrorTarget(key) {
        const meta = {
            title: ['title', 0, '#title', () => this.form.title],
            description: ['description', 1, '#description', () => this.form.description],
            language: ['language', 4, '[data-builder-field="language"] button', () => this.form.language],
            subject_id: ['subject', 5, '#subject_id', () => [this.form.subject_id, this.selectedGradeIds()]],
            visibility: ['visibility', 6, '[data-builder-field="visibility"] button', () => this.form.visibility],
            questions: ['pairs', 10, null, () => this.pairs.length],
        }[key];

        if (meta) {
            return { ...this.fieldTarget(meta[0], meta[1], meta[2]), snapshot: meta[3] };
        }

        if (key === 'grade_id' || key === 'grade_ids' || /^grade_ids\.\d+$/.test(key)) {
            return { ...this.fieldTarget('grade', 2, '[data-builder-field="grade"] button'), snapshot: () => this.selectedGradeIds() };
        }

        if (/^(cover_image|cover_media_(uuid|id)|existing_cover_media_(uuid|id)|remove_cover_image)$/.test(key)) {
            return { ...this.fieldTarget('cover', 3), snapshot: () => [this.coverMediaId, this.existingCoverMediaId, this.removeCover, this.coverPreviewUrl] };
        }

        const match = key.match(/^questions\.(\d+)\.(left|right)_([a-z_]+)/);
        const pair = match ? this.pairs[Number(match[1])] : null;

        if (!pair) {
            return null;
        }

        const side = match[2];
        const control = ['text', 'type'].includes(match[3]) && pair[`${side}_type`] === 'text' ? `${side}_text` : `${side}_image`;

        return {
            ...this.pairTarget(pair, Number(match[1]), control),
            snapshot: () => [pair[`${side}_type`], pair[`${side}_text`], pair[`${side}_temp_image_id`], pair[`${side}_existing_media_id`], pair[`${side}_remove_image`]],
        };
    },
    initServerErrors() {
        if (config.serverErrors?.revision) {
            this.$nextTick?.(() => {
                void this.revealError({ resolveAnchor: () => this.builderNode('[data-builder-summary]') });
            });

            return;
        }

        const build = this.errorTools().serverErrorEntries;

        if (typeof build !== 'function') {
            return;
        }

        const { entries, unmapped } = build(config.serverErrors, (key) => this.serverErrorTarget(key));
        this.serverErrors = entries;

        if (entries.length === 0 && unmapped === 0) {
            return;
        }

        this.submissionAttempted = true;
        const [first] = this.collectErrors();

        if (!first) {
            return;
        }

        this.$nextTick?.(() => {
            void this.revealError(first);
        });
    },
    nextRender() {
        return new Promise((resolve) => (typeof this.$nextTick === 'function' ? this.$nextTick(resolve) : resolve()));
    },
    guardImplicitSubmit(event) {
        this.errorTools().preventImplicitSubmit?.(event);
    },
    revealError(entry) {
        this.revealedKey = entry?.key || '';
        const reveal = this.errorTools().revealBuilderError;

        if (typeof reveal !== 'function') {
            this.notify(entry?.message || '');
            return Promise.resolve(false);
        }

        const notify = this.errorTools().notifyBuilderError;

        return reveal(entry, {
            notify: (message) => (typeof notify === 'function' ? notify(message, window) : this.notify(message, 'warning')),
            tick: () => this.nextRender(),
            win: window,
        });
    },
    notify(message, type = 'warning') {
        if (typeof message !== 'string' || message.trim() === '') {
            return;
        }

        window.dispatchEvent(new CustomEvent('toast', {
            detail: {
                type,
                message: message.trim(),
            },
        }));
    },
    isSaving() {
        return this.submitting || this.submitHeldForServerDraft;
    },
    canSubmit() {
        return !this.coverUploading && !this.hasUploadingPairs() && !this.submitting;
    },
    prepareForSubmit(event) {
        event?.preventDefault?.();

        if (this.isSaving()) {
            return false;
        }

        this.submissionAttempted = true;
        this.syncSubjectSelection();
        this.syncSubjectSelectElement();

        const errors = this.collectErrors();
        if (errors.length > 0) {
            void this.revealError(errors[0]);
            return false;
        }

        this.submitting = true;
        void this.postForm(event?.target || null);

        return false;
    },
    async postForm(form) {
        if (this.serverDraftWrites.size > 0) {
            this.submitHeldForServerDraft = true;
            await this.waitForServerDraftWrites();
        }

        const errors = this.collectErrors();
        if (errors.length > 0) {
            this.submitting = false;
            this.submitHeldForServerDraft = false;
            void this.revealError(errors[0]);
            return false;
        }

        if (this.hasPendingChanges()) {
            this.writeDraftPayload(this.buildPersistedDraftPayload());
        }

        await this.nextRender();

        if (!form) {
            return false;
        }

        window.HTMLFormElement.prototype.submit.call(form);

        return true;
    },
    async waitForServerDraftWrites() {
        let timer = null;

        await Promise.race([
            Promise.allSettled([...this.serverDraftWrites]),
            new Promise((resolve) => {
                timer = window.setTimeout(resolve, DRAFT_WRITE_SUBMIT_WAIT_MS);
            }),
        ]);
        window.clearTimeout(timer);
    },
    pairHasContent(pair) {
        return Boolean(
            normalizeString(pair.left_text)
            || normalizeString(pair.right_text)
            || this.sideHasImage(pair, 'left')
            || this.sideHasImage(pair, 'right')
            || normalizeString(pair.persistedId),
        );
    },
    hasSeedContent() {
        if (normalizeString(this.form.title) !== '') {
            return true;
        }

        if (normalizeString(this.form.description) !== '') {
            return true;
        }

        if (this.hasCoverImage()) {
            return true;
        }

        return this.pairs.some((pair) => this.pairHasContent(pair));
    },
    buildDraftPayload() {
        return {
            v: DRAFT_VERSION,
            ...(this.contentSetUuid ? { revision: this.draftRevision } : {}),
            gameKey: String(this.form.game_key || 'match_pairs').slice(0, 40),
            form: {
                title: String(this.form.title || '').slice(0, 150),
                description: String(this.form.description || '').slice(0, 1000),
                game_key: String(this.form.game_key || 'match_pairs').slice(0, 40),
                language: String(this.form.language || 'uz').slice(0, 10),
                grade_id: String(this.form.grade_id || ''),
                grade_ids: this.selectedGradeIds(),
                subject_id: String(this.form.subject_id || ''),
                visibility: this.form.visibility === 'private' ? 'private' : 'public',
            },
            cover: {
                previewUrl: String(this.coverPreviewUrl || ''),
                mediaId: String(this.coverMediaId || ''),
                existingMediaId: String(this.existingCoverMediaId || ''),
                existingPreviewUrl: String(this.existingCoverPreviewUrl || ''),
                isTemporary: Boolean(this.coverIsTemporary),
                hasExistingCover: Boolean(this.hasExistingCover),
                remove: Boolean(this.removeCover),
            },
            pairs: this.pairs.map((pair) => ({
                id: String(pair.id || ''),
                persistedId: String(pair.persistedId || ''),
                left_type: this.normalizeSideType(pair.left_type),
                left_text: String(pair.left_text || '').slice(0, 1000),
                left_imageName: String(pair.left_imageName || '').slice(0, 255),
                left_imagePreviewUrl: this.persistablePreviewUrl(pair, 'left'),
                left_existing_media_id: String(pair.left_existing_media_id || ''),
                left_existingImageName: String(pair.left_existingImageName || '').slice(0, 255),
                left_existingImagePreviewUrl: String(pair.left_existingImagePreviewUrl || ''),
                left_temp_image_id: String(pair.left_temp_image_id || ''),
                left_remove_image: Boolean(pair.left_remove_image),
                right_type: this.normalizeSideType(pair.right_type),
                right_text: String(pair.right_text || '').slice(0, 1000),
                right_imageName: String(pair.right_imageName || '').slice(0, 255),
                right_imagePreviewUrl: this.persistablePreviewUrl(pair, 'right'),
                right_existing_media_id: String(pair.right_existing_media_id || ''),
                right_existingImageName: String(pair.right_existingImageName || '').slice(0, 255),
                right_existingImagePreviewUrl: String(pair.right_existingImagePreviewUrl || ''),
                right_temp_image_id: String(pair.right_temp_image_id || ''),
                right_remove_image: Boolean(pair.right_remove_image),
            })),
        };
    },
    buildPersistedDraftPayload() {
        return {
            ...this.buildDraftPayload(),
            updatedAt: new Date().toISOString(),
        };
    },
    draftPayloadSignature(payload = null) {
        const source = payload && typeof payload === 'object'
            ? payload
            : this.buildDraftPayload();
        const normalized = { ...source };

        delete normalized.updatedAt;

        return JSON.stringify(normalized);
    },
    writeDraftPayload(payload) {
        if (!this.draftKey) {
            return;
        }

        try {
            localStorage.setItem(this.draftKey, JSON.stringify(payload));
        } catch (_) {
            // Ignore storage errors.
        }
    },
    removeDraftPayload() {
        if (!this.draftKey) {
            return;
        }

        try {
            localStorage.removeItem(this.draftKey);
        } catch (_) {
            // Ignore storage errors.
        }
    },
    draftAgeMs(updatedAt) {
        const timestamp = Date.parse(String(updatedAt || ''));

        if (!Number.isFinite(timestamp)) {
            return null;
        }

        return Math.max(0, Date.now() - timestamp);
    },
    pruneExpiredTemporaryDraftMedia(draft) {
        if (draft?.cover?.isTemporary) {
            draft.cover = {
                ...draft.cover,
                previewUrl: '',
                mediaId: '',
                isTemporary: false,
                remove: false,
            };
        }

        const pairs = this.objectValues(draft?.pairs || draft?.questions || []);
        draft.pairs = pairs.map((pair) => ({
            ...pair,
            left_imagePreviewUrl: pair?.left_temp_image_id
                ? String(pair?.left_existingImagePreviewUrl || pair?.left_existing_image_preview_url || '')
                : String(pair?.left_imagePreviewUrl || ''),
            left_imageName: pair?.left_temp_image_id
                ? String(pair?.left_existingImageName || pair?.left_existing_image_name || '')
                : String(pair?.left_imageName || ''),
            left_temp_image_id: '',
            left_remove_image: pair?.left_temp_image_id ? false : Boolean(pair?.left_remove_image),
            right_imagePreviewUrl: pair?.right_temp_image_id
                ? String(pair?.right_existingImagePreviewUrl || pair?.right_existing_image_preview_url || '')
                : String(pair?.right_imagePreviewUrl || ''),
            right_imageName: pair?.right_temp_image_id
                ? String(pair?.right_existingImageName || pair?.right_existing_image_name || '')
                : String(pair?.right_imageName || ''),
            right_temp_image_id: '',
            right_remove_image: pair?.right_temp_image_id ? false : Boolean(pair?.right_remove_image),
        }));
    },
    readDraftPayload() {
        try {
            const raw = localStorage.getItem(this.draftKey);

            if (!raw) {
                return null;
            }

            const draft = JSON.parse(raw);

            if (!draft || typeof draft !== 'object') {
                this.removeDraftPayload();
                return null;
            }

            if (Number(draft.v || 0) !== DRAFT_VERSION) {
                this.removeDraftPayload();
                return null;
            }

            const ageMs = this.draftAgeMs(draft.updatedAt);

            if (ageMs === null || ageMs > DRAFT_MAX_AGE_MS) {
                this.removeDraftPayload();
                return null;
            }

            const draftGameKey = String(draft.gameKey || draft.form?.game_key || '').trim();

            if (draftGameKey !== '' && draftGameKey !== String(this.form.game_key || '').trim()) {
                this.removeDraftPayload();
                return null;
            }

            if (ageMs > TEMP_MEDIA_MAX_AGE_MS) {
                this.pruneExpiredTemporaryDraftMedia(draft);
                this.writeDraftPayload(draft);
            }

            return draft;
        } catch (_) {
            this.removeDraftPayload();
            return null;
        }
    },
    applyDraftPayload(draft) {
        this.revision = String(draft.revision ?? '');
        this.draftRevision = this.revision;
        this.form = {
            ...this.form,
            ...(draft.form || {}),
            grade_id: draft.form?.grade_id ? String(draft.form.grade_id) : '',
            grade_ids: this.normalizeGradeIds(draft.form?.grade_ids || (draft.form?.grade_id ? [draft.form.grade_id] : [])),
            subject_id: draft.form?.subject_id ? String(draft.form.subject_id) : '',
            visibility: draft.form?.visibility === 'private' ? 'private' : 'public',
        };
        this.syncPrimaryGrade();
        this.coverPreviewUrl = String(draft.cover?.previewUrl || '');
        this.coverMediaId = draft.cover?.mediaId ? String(draft.cover.mediaId) : '';
        this.existingCoverMediaId = draft.cover?.existingMediaId ? String(draft.cover.existingMediaId) : '';
        this.existingCoverPreviewUrl = String(draft.cover?.existingPreviewUrl || '');
        this.coverIsTemporary = Boolean(draft.cover?.isTemporary);
        this.hasExistingCover = Boolean(draft.cover?.hasExistingCover || this.existingCoverMediaId || this.existingCoverPreviewUrl);
        this.removeCover = Boolean(draft.cover?.remove);
        this.coverUploading = false;
        this.coverError = '';
        this.pairs = this.objectValues(draft.pairs || draft.questions || []).map((pair) => this.normalizePair(pair));
        this.initialGradeIds = this.selectedGradeIds();
        this.initialSubjectId = this.form.subject_id;
        this.syncSubjectSelection();
        this.savedLabel = '';
    },
    restoreDraft() {
        if (!this.draftKey || !this.restoreDraftEnabled) {
            return null;
        }

        if (!this.allowDraftRestoreOnSeed && this.hasSeedContent()) {
            return null;
        }

        const draft = this.readDraftPayload();

        if (!draft) {
            return null;
        }

        this.applyDraftPayload(draft);

        return draft;
    },
    leaveSavedVersion() {
        if (!this.savedVersion) {
            return;
        }

        this.savedVersion = false;
        window.history?.replaceState?.(window.history.state, '', window.location.pathname);
    },
    persistDraft() {
        if (!this.draftKey) {
            return;
        }

        this.leaveSavedVersion();

        const payload = this.buildPersistedDraftPayload();

        try {
            const serialized = JSON.stringify(payload);

            if (serialized.length > 250000) {
                this.removeDraftPayload();
                return;
            }

            localStorage.setItem(this.draftKey, serialized);
            this.savedLabel = this.labels.draftSaved || '';

            if (this.savedTimer) {
                window.clearTimeout(this.savedTimer);
            }

            this.savedTimer = window.setTimeout(() => {
                this.savedLabel = '';
                this.savedTimer = null;
            }, 2200);
        } catch (_) {
            // Ignore storage errors.
        }

        this.userInteractedSinceInit = true;
        this.scheduleServerDraftPersist(payload);
    },
    preferredDraftPayload(localDraft, serverDraft) {
        if (!localDraft) {
            return serverDraft;
        }

        const localAge = this.draftAgeMs(localDraft?.updatedAt);
        const serverAge = this.draftAgeMs(serverDraft?.updatedAt);

        if (localAge === null) {
            return serverDraft;
        }

        if (serverAge === null) {
            return localDraft;
        }

        return serverAge <= localAge ? serverDraft : localDraft;
    },
    async restoreServerDraft(localDraft = null) {
        if (!this.restoreDraftEnabled || !this.draftLoadUrl) {
            return;
        }

        if (!this.allowDraftRestoreOnSeed && this.hasSeedContent()) {
            return;
        }

        const requestId = this.serverDraftRequestId + 1;
        this.serverDraftRequestId = requestId;

        try {
            const url = new URL(this.draftLoadUrl, window.location.origin);
            url.searchParams.set('game_key', String(this.form.game_key || 'match_pairs'));

            if (this.contentSetUuid) {
                url.searchParams.set('content_set_uuid', this.contentSetUuid);
            }

            const { response, payload } = await requestJson(url.toString(), {
                method: 'GET',
                headers: {
                    Accept: 'application/json',
                },
            });

            if (!response.ok || this.serverDraftRequestId !== requestId || this.userInteractedSinceInit) {
                return;
            }

            const serverDraft = payload?.data?.payload;

            if (!serverDraft || typeof serverDraft !== 'object') {
                return;
            }

            // Server drafts expire on the same schedule as local ones. Discard stale
            // payloads, and strip temporary media that the hourly server-side prune has
            // already deleted, so we never restore a preview pointing at a dead asset.
            const serverAgeMs = this.draftAgeMs(serverDraft.updatedAt);
            if (serverAgeMs === null || serverAgeMs > DRAFT_MAX_AGE_MS) {
                return;
            }
            if (serverAgeMs > TEMP_MEDIA_MAX_AGE_MS) {
                this.pruneExpiredTemporaryDraftMedia(serverDraft);
            }

            const preferredDraft = this.preferredDraftPayload(localDraft, serverDraft);

            if (preferredDraft !== serverDraft) {
                return;
            }

            this.applyDraftPayload(serverDraft);
            this.writeDraftPayload(serverDraft);
            this.lastServerDraftSignature = this.draftPayloadSignature(serverDraft);
            this.pendingServerDraftPayload = null;
            this.pendingServerDraftSignature = '';
            this.captureInitialSnapshot();
        } catch (_) {
            // Keep local draft fallback.
        }
    },
    scheduleServerDraftPersist(payload) {
        if (!this.draftSyncUrl || this.serverDraftSuperseded) {
            return;
        }

        const signature = this.draftPayloadSignature(payload);

        if (signature === this.lastServerDraftSignature) {
            return;
        }

        this.pendingServerDraftPayload = payload;
        this.pendingServerDraftSignature = signature;

        if (this.serverDraftTimer) {
            window.clearTimeout(this.serverDraftTimer);
        }

        this.serverDraftTimer = window.setTimeout(() => {
            this.serverDraftTimer = null;
            void this.persistDraftToServer(this.pendingServerDraftPayload || payload);
        }, this.draftServerDebounceMs);
    },
    stopServerDraftSync(message) {
        if (this.serverDraftSuperseded) {
            return;
        }

        this.serverDraftSuperseded = true;
        window.clearTimeout(this.serverDraftTimer);
        this.serverDraftTimer = null;
        this.pendingServerDraftPayload = null;
        this.pendingServerDraftSignature = '';
        this.notify(this.labels.draftSuperseded || message, 'warning');
    },
    async persistDraftToServer(payload, options = {}) {
        if (!this.draftSyncUrl || this.submitting || this.serverDraftSuperseded) {
            return;
        }

        const signature = this.draftPayloadSignature(payload);

        if (!options.force && signature === this.lastServerDraftSignature) {
            return;
        }

        const write = requestJson(this.draftSyncUrl, {
            method: 'PUT',
            keepalive: options.keepalive === true,
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
            },
            body: JSON.stringify({
                game_key: this.form.game_key,
                content_set_uuid: this.contentSetUuid || null,
                payload,
            }),
        }, { onCsrfMismatch: 'refresh' });
        this.serverDraftWrites.add(write);

        try {
            const { response, payload: responsePayload } = await write;

            if (response.status === 409) {
                this.stopServerDraftSync(responsePayload?.message);
            } else if (response.ok) {
                this.lastServerDraftSignature = signature;

                if (this.pendingServerDraftSignature === signature) {
                    this.pendingServerDraftPayload = null;
                    this.pendingServerDraftSignature = '';
                }
            }
        } catch (_) {
            // Keep local fallback.
        } finally {
            this.serverDraftWrites.delete(write);
        }
    },
    flushServerDraft(options = {}) {
        if (!this.draftSyncUrl || this.submitting || this.savedVersion || !this.hasPendingChanges()) {
            return;
        }

        if (this.serverDraftTimer) {
            window.clearTimeout(this.serverDraftTimer);
            this.serverDraftTimer = null;
        }

        const payload = this.buildPersistedDraftPayload();
        this.writeDraftPayload(payload);
        this.pendingServerDraftPayload = payload;
        this.pendingServerDraftSignature = this.draftPayloadSignature(payload);
        void this.persistDraftToServer(payload, options);
    },
    async clearServerDraft() {
        if (!this.draftClearUrl) {
            return;
        }

        try {
            const { response } = await requestJson(this.draftClearUrl, {
                method: 'DELETE',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                },
                body: JSON.stringify({
                    game_key: this.form.game_key,
                    content_set_uuid: this.contentSetUuid || null,
                }),
            }, { onCsrfMismatch: 'reload' });

            if (response.ok) {
                this.pendingServerDraftPayload = null;
                this.pendingServerDraftSignature = '';
                this.lastServerDraftSignature = '';
            }
        } catch (_) {
            // Ignore draft clear errors.
        }
    },
    clearDraft() {
        this.purgeCurrentTemporaryMedia();
        this.removeDraftPayload();
        void this.clearServerDraft();
        revokeObjectUrl(this.coverPreviewUrl);

        this.form = {
            game_key: this.form.game_key || 'match_pairs',
            title: '',
            description: '',
            language: document.documentElement.lang || 'uz',
            grade_id: '',
            grade_ids: [],
            subject_id: '',
            visibility: 'public',
        };
        this.initialGradeIds = [];
        this.initialSubjectId = '';
        this.coverPreviewUrl = '';
        this.coverMediaId = '';
        this.existingCoverMediaId = '';
        this.existingCoverPreviewUrl = '';
        this.coverIsTemporary = false;
        this.hasExistingCover = false;
        this.removeCover = false;
        this.coverUploading = false;
        this.coverError = '';
        this.submissionAttempted = false;
        this.submitting = false;
        this.touchedFields = {
            title: false,
            language: false,
            grade: false,
            subject: false,
        };
        this.pairs = [];
        this.pendingServerDraftPayload = null;
        this.pendingServerDraftSignature = '';
        this.lastServerDraftSignature = '';
        this.ensureMinimumPairs();
        this.syncSubjectSelection();
        this.captureInitialSnapshot();
        this.savedLabel = '';
        this.closePreview();

        const coverInput = document.getElementById('cover_image');

        if (coverInput) {
            coverInput.value = '';
        }
    },
    captureInitialSnapshot() {
        this.initialSnapshot = this.draftPayloadSignature(this.buildDraftPayload());
    },
    hasPendingChanges() {
        return this.draftPayloadSignature(this.buildDraftPayload()) !== this.initialSnapshot;
    },
    async openPreview(url, name = '') {
        if (!url) {
            return;
        }

        const previewUrl = await resolveCachedPreviewUrl(url);

        this.previewModal = {
            open: true,
            url: String(previewUrl || url),
            name: String(name || ''),
        };
    },
    closePreview() {
        this.previewModal.open = false;
        this.previewModal.url = '';
        this.previewModal.name = '';
    },
});
