const uid = (prefix) => {
    if (window.crypto?.randomUUID) {
        return `${prefix}-${window.crypto.randomUUID()}`;
    }

    return `${prefix}-${Date.now()}-${Math.random().toString(16).slice(2)}`;
};

const text = (value) => String(value ?? '').trim();

// Media identifiers travel as uuid strings. Grouping drafts never persist temporary media, but the
// editor bootstrap may still be replayed from a pre-migration `old()` payload holding a
// legacy integer media id, which must keep posting under the legacy `*_id` field name for
// the backend's deprecated fallback to resolve it. Remove with the fallback post-deploy.
const isLegacyMediaId = (value) => /^\d+$/.test(text(value));

const mediaFieldName = (base, value) => `${base}_${isLegacyMediaId(value) ? 'id' : 'uuid'}`;

const mediaReference = (uuidValue, legacyValue = '') => text(uuidValue) || text(legacyValue);

const flag = (value) => value === true || ['1', 'true', 'on'].includes(String(value));

const GROUP_TONES = {
    emerald: '#137A3F', blue: '#2340E6', violet: '#7A2FD0', amber: '#8F6A00',
    rose: '#C2185B', cyan: '#0B7285', lime: '#4A6B12', orange: '#B4470A',
};

const GROUPING_DRAFT_VERSION = 1;
const GROUPING_DRAFT_MAX_AGE_MS = 1000 * 60 * 60 * 24 * 14;
const DRAFT_WRITE_SUBMIT_WAIT_MS = 3000;

const requestJson = async (url, options = {}) => {
    const response = await fetch(url, { credentials: 'same-origin', ...options });
    const payload = await response.json().catch(() => ({}));

    if (!response.ok) {
        const first = Object.values(payload?.errors ?? {})[0];
        const message = Array.isArray(first) ? first[0] : payload?.message;
        throw new Error(String(message || 'Upload failed.'));
    }

    return payload;
};

// Same-origin allowlist for the draft endpoints (must resolve to /games/drafts).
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

window.groupingBuilder = (config = {}) => ({
    minGroups: Math.max(2, Number(config.limits?.min_groups ?? 2)),
    maxGroups: Math.max(2, Number(config.limits?.max_groups ?? 8)),
    minElements: Math.max(2, Number(config.limits?.min_elements ?? 2)),
    maxElements: Math.max(2, Number(config.limits?.max_elements ?? 100)),
    imageUploadUrl: String(config.imageUploadUrl || ''),
    mediaStateUrlTemplate: String(config.mediaStateUrlTemplate || ''),
    coverUploadUrl: String(config.coverUploadUrl || ''),
    imageMaxKb: Math.max(1, Number(config.imageMaxKb ?? 10240)),
    coverMaxKb: Math.max(1, Number(config.coverMaxKb ?? 10240)),
    labels: config.labels || {},
    colorLabels: config.labels?.colors || {},
    subjects: Array.isArray(config.subjects) ? config.subjects : [],
    pictures: config.pictures && !Array.isArray(config.pictures) ? config.pictures : {},
    pictureTabs: config.pictureTabs && !Array.isArray(config.pictureTabs) ? config.pictureTabs : {},
    grounds: Array.isArray(config.grounds) ? config.grounds.map(String) : [],
    picturePicker: { open: false, clientId: '', tab: Object.keys(config.pictureTabs || {})[0] || '' },
    sameCards: {},
    groups: [],
    elements: [],
    cover: { mediaId: '', existingId: '', existingUrl: '', existingName: '', url: '', nameOfFile: '', temporary: false, remove: false, uploading: false, error: '' },
    form: {
        game_key: 'grouping', title: '', description: '', language: document.documentElement.lang || 'uz',
        grade_id: '', grade_ids: [], grade_other: '', subject_id: '', visibility: 'public', ground: '',
    },
    gradeOtherOpen: false,
    gradeOtherDraft: '',
    palette: ['emerald', 'blue', 'violet', 'amber', 'rose', 'cyan', 'lime', 'orange'],
    draftKey: String(config.draftKey || ''),
    draftTimer: null,
    draftSyncUrl: gameDraftEndpointUrl(config.draftSyncUrl),
    draftLoadUrl: gameDraftEndpointUrl(config.draftLoadUrl),
    draftClearUrl: gameDraftEndpointUrl(config.draftClearUrl),
    draftServerDebounceMs: Math.max(1000, Number(config.draftServerDebounceMs ?? 7000)),
    contentSetUuid: config.contentSetUuid ? String(config.contentSetUuid) : '',
    revision: String(config.revision ?? ''),
    draftRevision: String(config.draftRevision ?? config.revision ?? ''),
    savedVersion: config.savedVersion === true,
    openedSignature: null,
    openedContent: null,
    restoreDraftEnabled: config.restoreDraft !== false,
    allowDraftRestoreOnSeed: Boolean(config.allowDraftRestoreOnSeed),
    seededContent: false,
    serverSyncReady: false,
    userInteractedSinceInit: false,
    serverDraftTimer: null,
    submitting: false,
    submitHeld: false,
    submissionAttempted: false,
    revealedKey: '',
    serverErrors: [],
    touchedFields: { title: false, language: false, grade: false, subject: false },
    serverDraftWritesInFlight: [],
    serverDraftSuperseded: false,
    serverDraftRequestId: 0,
    pendingServerDraftPayload: null,
    pendingServerDraftSignature: '',
    lastServerDraftSignature: '',
    init() {
        window.addEventListener('pageshow', (event) => {
            if (event.persisted) {
                this.submitting = false;
                this.submitHeld = false;
            }
        });
        const initial = config.initial || {};
        const metadata = initial.metadata || {};
        this.seededContent = this.values(initial.groups).length > 0 || text(metadata.title) !== '';
        this.form = { ...this.form, ...metadata, game_key: 'grouping' };
        this.form.grade_ids = this.normalizeGradeIds(metadata.grade_ids || (metadata.grade_id ? [metadata.grade_id] : []));
        this.form.grade_id = this.form.grade_ids[0] || '';
        this.form.subject_id = String(metadata.subject_id || '');
        this.form.grade_other = String(metadata.grade_other || '').trim();
        this.form.ground = this.knownGround(metadata.ground);
        const coverMediaRef = mediaReference(metadata.cover_media_uuid, metadata.cover_media_id);
        const existingCoverRef = mediaReference(metadata.existing_cover_media_uuid, metadata.existing_cover_media_id);
        const coverShowsExisting = existingCoverRef !== '' && coverMediaRef === '';
        this.cover = {
            ...this.cover,
            mediaId: coverMediaRef,
            existingId: existingCoverRef,
            existingUrl: String(metadata.existing_cover_url || (coverShowsExisting ? metadata.cover_url : '') || ''),
            existingName: String(metadata.existing_cover_name || (coverShowsExisting ? metadata.cover_name : '') || ''),
            url: String(metadata.cover_url || ''),
            nameOfFile: String(metadata.cover_name || ''),
            temporary: Boolean(coverMediaRef && !existingCoverRef),
            remove: flag(metadata.remove_cover_image),
        };
        this.groups = this.values(initial.groups).map((group, index) => this.normalizeGroup(group, index));
        this.elements = this.values(initial.elements).map((element) => this.normalizeElement(element));

        while (this.groups.length < this.minGroups) this.addGroup();
        while (this.elements.length < this.minElements) this.addElement();
        this.repairAssignments();
        this.syncSubjectSelectElement();
        this.openedSignature = this.contentSetUuid ? this.draftPayloadSignature(this.buildDraftPayload()) : null;
        this.openedContent = this.contentSetUuid ? this.draftContent() : null;
        this.maybeRestoreDraft();
        this.initServerDraft();
        this.initServerErrors();
    },
    values(value) {
        return Array.isArray(value) ? value : Object.values(value || {});
    },
    normalizeGroup(group = {}, index = 0) {
        const tempId = mediaReference(group.temp_background_uuid, group.temp_background_id);
        const existingId = mediaReference(group.existing_background_uuid, group.existing_background_id);
        const remove = flag(group.remove_background);
        const uploaded = tempId !== '' || (existingId !== '' && !remove);
        const picture = uploaded ? '' : this.knownPicture(group.picture);
        const url = uploaded ? String(group.background_url || '') : '';
        const nameOfFile = String(group.background_name || '');
        const showsExisting = existingId !== '' && tempId === '';

        return {
            clientId: uid('group'),
            id: String(group.id || ''),
            key: text(group.key) || uid('g'),
            name: String(group.name || ''),
            color: this.palette.includes(group.color) ? group.color : this.palette[index % this.palette.length],
            tempId,
            existingId,
            existingUrl: String(group.existing_background_url || (showsExisting ? url : '')),
            existingName: String(group.existing_background_name || (showsExisting ? nameOfFile : '')),
            url,
            nameOfFile,
            picture,
            remove,
            settled: { picture, remove },
            uploading: false,
            error: '',
        };
    },
    normalizeElement(element = {}) {
        const type = element.type === 'image' ? 'image' : 'text';
        const tempId = mediaReference(element.temp_image_uuid, element.temp_image_id);
        const existingId = mediaReference(element.existing_media_uuid, element.existing_media_id);
        const url = String(element.image_url || '');
        const nameOfFile = String(element.image_name || '');
        const showsExisting = existingId !== '' && tempId === '';

        return {
            clientId: uid('element'),
            id: String(element.id || ''),
            groupKey: String(element.group_key || ''),
            type,
            text: String(element.text || ''),
            tempId,
            existingId,
            existingUrl: String(element.existing_image_url || (showsExisting ? url : '')),
            existingName: String(element.existing_image_name || (showsExisting ? nameOfFile : '')),
            url,
            nameOfFile,
            remove: flag(element.remove_image),
            uploading: false,
            error: '',
        };
    },
    normalizeGradeIds(values) {
        return this.values(values)
            .map((gradeId) => String(gradeId ?? '').trim())
            .filter((gradeId) => gradeId !== '')
            .filter((gradeId, index, items) => items.indexOf(gradeId) === index);
    },
    selectedGradeIds() {
        const values = this.normalizeGradeIds(this.form.grade_ids);

        if (values.length > 0) {
            return values;
        }

        return this.form.grade_id ? [String(this.form.grade_id)] : [];
    },
    primaryGradeId() {
        return this.selectedGradeIds()[0] || '';
    },
    gradeSelected(gradeId) {
        return this.selectedGradeIds().includes(String(gradeId || ''));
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
        }

        this.gradeOtherOpen = false;
        this.persistDraft?.();
    },
    clearGradeOther() {
        this.form.grade_other = '';
        this.gradeOtherDraft = '';
        this.gradeOtherOpen = false;
        this.persistDraft?.();
    },
    toggleGrade(gradeId) {
        const nextGradeId = String(gradeId || '').trim();
        if (nextGradeId === '') return;

        this.form.grade_other = '';

        const selected = new Set(this.selectedGradeIds());
        if (selected.has(nextGradeId)) {
            selected.delete(nextGradeId);
        } else {
            selected.add(nextGradeId);
        }

        // Keep form.grade_id (first selected) in sync for back-compat, then
        // re-filter the subject list against the new grade selection.
        this.form.grade_ids = Array.from(selected);
        this.form.grade_id = this.form.grade_ids[0] || '';
        this.markFieldTouched('grade');
        this.syncSubject();
    },
    availableSubjects() {
        const gradeIds = this.selectedGradeIds();

        if (gradeIds.length === 0) {
            // A free level has no grade->subject association, so the whole
            // catalogue is offered rather than none (O-366, SR-01).
            return this.hasGradeOther() ? this.subjects : [];
        }

        return this.subjects.filter((subject) => {
            if (subject?.is_fallback || String(subject?.id) === 'other') return true;
            const ids = Array.isArray(subject?.grade_ids) ? subject.grade_ids.map(String) : [];

            return gradeIds.some((gradeId) => String(subject?.grade_id || '') === gradeId || ids.includes(gradeId));
        });
    },
    syncSubject() {
        const available = this.availableSubjects().map((subject) => String(subject.id));
        if (!available.includes(String(this.form.subject_id || ''))) this.form.subject_id = '';
        this.syncSubjectSelectElement();
    },
    syncSubjectSelectElement() {
        this.$nextTick(() => {
            const select = this.$refs.subjectSelect;

            if (!select) return;

            const value = String(this.form.subject_id || '');
            select.value = value;

            if (select._x_model?.set) select._x_model.set(value);
        });
    },
    addGroup() {
        if (this.groups.length >= this.maxGroups) return;
        this.groups.push(this.normalizeGroup({}, this.groups.length));
        this.repairAssignments();
    },
    removeGroup(index) {
        if (this.groups.length <= this.minGroups) return;
        const [removed] = this.groups.splice(index, 1);
        const fallback = this.groups[0]?.key || '';
        this.elements.forEach((element) => {
            if (element.groupKey === removed.key) element.groupKey = fallback;
        });
    },
    atElementLimit() {
        return this.elements.length >= this.maxElements;
    },
    addElement(type = 'text') {
        if (this.atElementLimit()) return;
        this.elements.push(this.normalizeElement({ type, group_key: this.groups[0]?.key || '' }));
        if (this.atElementLimit()) this.$nextTick(() => this.$refs.elementLimitHint?.focus({ preventScroll: true }));
    },
    removeElement(index) {
        if (this.elements.length <= this.minElements) return;
        this.elements.splice(index, 1);
    },
    repairAssignments() {
        const keys = this.groups.map((group) => group.key);
        const fallback = keys[0] || '';
        this.elements.forEach((element) => {
            if (!keys.includes(element.groupKey)) element.groupKey = fallback;
        });
    },
    setElementType(element, type) {
        element.type = type === 'image' ? 'image' : 'text';
        element.error = '';
        if (element.type === 'text') element.remove = true;
        else if (element.tempId || element.existingId) element.remove = false;
    },
    knownGround(value) {
        const ground = text(value);

        return this.grounds.includes(ground) ? ground : '';
    },
    revealGround(strip, ground) {
        const tile = strip.querySelector(`[data-ground="${ground}"]`);

        if (tile && strip.scrollWidth > strip.clientWidth) {
            strip.scrollTo({ left: tile.offsetLeft - (strip.clientWidth - tile.offsetWidth) / 2 });
        }
    },
    knownPicture(value) {
        const key = text(value);

        return Object.prototype.hasOwnProperty.call(this.pictures, key) ? key : '';
    },
    groupTone(group) {
        return GROUP_TONES[group?.color] || GROUP_TONES.emerald;
    },
    groupPictureUrl(group) {
        return group.url || this.pictures[group.picture]?.url || '';
    },
    groupPictureName(group) {
        return group.picture ? this.pictures[group.picture].name : (group.url || group.tempId ? group.nameOfFile : '');
    },
    pickerGroup() {
        return this.groups.find((group) => group.clientId === this.picturePicker.clientId) || null;
    },
    pickerGroupName() {
        const index = this.groups.indexOf(this.pickerGroup());

        return this.groups[index]?.name || (index < 0 ? '' : `${this.labels.group || ''} ${index + 1}`);
    },
    openPicturePicker(group) {
        const tabs = Object.keys(this.pictureTabs);
        const tab = tabs.find((name) => this.pictureTabs[name].includes(group.picture)) || tabs[0] || '';

        this.picturePicker = { open: true, clientId: group.clientId, tab };
        this.$nextTick(() => {
            const root = this.$root.querySelector('[data-picture-dialog]');

            root?.querySelector('[data-picture-scroll]')?.scrollTo({ top: 0 });
            root?.querySelector('[role="tab"][aria-selected="true"]')?.scrollIntoView({ block: 'nearest', inline: 'center' });
            root?.querySelector(`[data-picture="${group.picture || '-'}"]`)?.scrollIntoView({ block: 'nearest' });
        });
    },
    closePicturePicker() {
        this.picturePicker.open = false;
    },
    showPictureTab(tab) {
        this.picturePicker.tab = tab;
        this.$nextTick(() => {
            const root = this.$root.querySelector('[data-picture-dialog]');

            root?.querySelector('[data-picture-scroll]')?.scrollTo({ top: 0 });
            root?.querySelector('[role="tab"][aria-selected="true"]')?.scrollIntoView({ block: 'nearest', inline: 'center' });
        });
    },
    pickedPicture(key) {
        const group = this.pickerGroup();

        return Boolean(group) && (key === '' ? !group.picture && !group.url : group.picture === key);
    },
    choosePicture(key) {
        const group = this.pickerGroup();

        if (group) this.setGroupPicture(group, key);
    },
    setGroupPicture(group, key) {
        this.userInteractedSinceInit = true;
        this.clearMedia(group, 'group');
        group.picture = this.knownPicture(key);
        group.settled = { picture: group.picture, remove: true };
    },
    takeTurn(target) {
        target.turn = (target.turn || 0) + 1;
        target.uploading = false;
        target.processing = false;
        target.error = '';

        return target.turn;
    },
    cardFace(element) {
        const words = text(element.text).replace(/\s+/gu, ' ');

        if (element.type !== 'image') return words && `text:${words}`;

        const picture = element.fileMark || element.tempId || (element.remove ? '' : element.existingId);

        return picture && `image:${picture}:${words}`;
    },
    markSameCards() {
        const faces = new Map();
        const marked = {};

        this.elements.forEach((element, index) => {
            const face = this.cardFace(element);

            if (face) faces.set(face, [...(faces.get(face) || []), { id: element.clientId, groupKey: element.groupKey, number: index + 1 }]);
        });
        faces.forEach((cards) => {
            if (new Set(cards.map((card) => card.groupKey)).size < 2) return;

            cards.forEach((card) => {
                marked[card.id] = cards.map(({ number }) => number).join(', ');
            });
        });
        this.sameCards = marked;
    },
    colorLabel(color) {
        return String(this.colorLabels?.[color] || color);
    },
    coverMediaField() {
        return mediaFieldName('cover_media', this.cover.mediaId);
    },
    existingCoverMediaField() {
        return mediaFieldName('existing_cover_media', this.cover.existingId);
    },
    groupBackgroundField(index, group, base) {
        const value = base === 'temp_background' ? group.tempId : group.existingId;

        return `groups[${index}][${mediaFieldName(base, value)}]`;
    },
    elementMediaField(index, element, base) {
        const value = base === 'temp_image' ? element.tempId : element.existingId;

        return `questions[${index}][${mediaFieldName(base, value)}]`;
    },
    async upload(event, target, kind = 'element') {
        const file = event?.target?.files?.[0];
        if (!file) return;
        event.target.value = '';
        target.error = '';
        const maxKb = kind === 'cover' ? this.coverMaxKb : this.imageMaxKb;
        if (!String(file.type || '').startsWith('image/') || file.size > maxKb * 1024) {
            target.error = file.size > maxKb * 1024
                ? String(this.labels.imageTooLarge || '').replace(':max', `${Math.ceil(maxKb / 1024)} MB`)
                : String(this.labels.imageInvalid || 'Invalid image.');
            return;
        }

        const replacedTemporary = kind === 'cover'
            ? Boolean(target.temporary) && String(target.mediaId || '') !== ''
            : kind !== 'group' && String(target.tempId || '') !== '';
        const previous = (kind === 'group' && target.processing && target.earlier) || {
            picture: String(target.picture || ''),
            fileMark: String(target.fileMark || ''),
            url: String(target.url || ''),
            nameOfFile: String(target.nameOfFile || ''),
            remove: Boolean(target.remove),
            mediaId: String(target.mediaId || ''),
            tempId: String(target.tempId || ''),
            temporary: Boolean(target.temporary),
        };
        const turn = this.takeTurn(target);
        const overtaken = () => target.turn !== turn;
        let accepted = false;

        target.earlier = previous;
        target.uploading = true;

        const restorePrevious = () => {
            const lostTemporary = accepted && replacedTemporary;

            target.remove = previous.remove;
            if (kind === 'group') target.picture = previous.picture;
            target.fileMark = lostTemporary ? '' : previous.fileMark;
            target.temporary = lostTemporary ? false : previous.temporary;
            target.mediaId = lostTemporary && kind === 'cover' ? '' : previous.mediaId;
            target.tempId = lostTemporary ? '' : previous.tempId;
            target.url = lostTemporary
                ? (previous.remove ? '' : String(target.existingUrl || ''))
                : previous.url;
            target.nameOfFile = lostTemporary
                ? (previous.remove ? '' : String(target.existingName || ''))
                : previous.nameOfFile;
            target.processing = false;
        };

        const body = new FormData();
        body.append('image', file);
        if (target.temporary && target.mediaId) body.append(mediaFieldName('replace_media', target.mediaId), target.mediaId);
        if (kind === 'element' && target.tempId) body.append(mediaFieldName('replace_media', target.tempId), target.tempId);

        try {
            const payload = await requestJson(kind === 'cover' ? this.coverUploadUrl : this.imageUploadUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
                body,
            });
            if (overtaken()) return;

            const data = payload.data || {};
            accepted = true;
            if (kind === 'cover') {
                target.mediaId = String(data.media_uuid || '');
                target.temporary = true;
            } else {
                target.tempId = String(data.media_uuid || '');
            }
            target.url = String(data.preview_url || '');
            target.nameOfFile = String(data.original_name || file.name || '');
            target.fileMark = `${file.name}:${file.size}:${file.lastModified || 0}`;
            target.remove = false;
            if (kind === 'group') target.picture = '';

            if (String(data.state || '') === 'processing') {
                await this.followMediaState(target, kind, restorePrevious);
            }
        } catch (error) {
            if (overtaken()) return;

            restorePrevious();
            target.error = String(error?.message || this.labels.uploadFailed || 'Upload failed.');
        } finally {
            if (!overtaken()) target.uploading = false;
        }
    },
    async followMediaState(target, kind = 'element', restorePrevious = null) {
        const turn = target.turn;
        target.processing = true;
        const mediaUuid = kind === 'cover' ? target.mediaId : target.tempId;
        const watch = window.edugamesWatchTemporaryImage;
        const result = typeof watch === 'function'
            ? await watch(this.mediaStateUrlTemplate, mediaUuid, { Accept: 'application/json' })
            : { state: 'processing', previewUrl: '', message: '' };

        if (target.turn !== turn) return;

        target.processing = false;

        if (result.state === 'ready') {
            target.error = '';
            target.url = result.previewUrl;

            return;
        }

        if (result.state === 'processing') {
            target.error = '';
            target.processing = true;

            return;
        }

        if (typeof restorePrevious === 'function') {
            restorePrevious();
        } else {
            this.clearMedia(target, kind);
        }

        target.error = String(result.message || this.labels.uploadFailed || '');
    },
    clearMedia(target, kind = 'element') {
        this.takeTurn(target);
        target.url = '';
        target.nameOfFile = '';
        target.fileMark = '';
        target.remove = true;
        if (kind === 'cover') target.mediaId = '';
        else target.tempId = '';
    },
    serializeGroup(group) {
        const { picture, remove } = group.tempId ? group.settled : group;

        return {
            id: group.id,
            key: group.key,
            name: group.name,
            color: group.color,
            existing_background_uuid: group.existingId,
            background_url: remove ? '' : group.existingUrl,
            background_name: remove ? '' : group.existingName,
            remove_background: remove,
            picture,
        };
    },
    serializeElement(element) {
        return {
            id: element.id,
            group_key: element.groupKey,
            type: element.type,
            text: element.text,
            existing_media_uuid: element.existingId,
            image_url: element.remove ? '' : element.existingUrl,
            image_name: element.remove ? '' : element.existingName,
            remove_image: element.remove,
        };
    },
    buildDraftPayload() {
        return {
            version: GROUPING_DRAFT_VERSION,
            ...(this.contentSetUuid ? { revision: this.draftRevision } : {}),
            updatedAt: Date.now(),
            metadata: {
                title: this.form.title,
                description: this.form.description,
                language: this.form.language,
                grade_id: this.form.grade_id,
                grade_ids: this.selectedGradeIds(),
                grade_other: this.gradeOtherLabel(),
                subject_id: this.form.subject_id,
                visibility: this.form.visibility,
                ground: this.form.ground,
            },
            groups: this.groups.map((group) => this.serializeGroup(group)),
            elements: this.elements.map((element) => this.serializeElement(element)),
        };
    },
    draftContent() {
        const { metadata, groups, elements } = this.buildDraftPayload();

        return JSON.stringify([metadata, groups, elements], (key, value) => (key.endsWith('_url') ? undefined : value));
    },
    isAsOpened(payload) {
        if (this.openedSignature === null) return false;
        if (this.draftPayloadSignature(payload) === this.openedSignature) return true;
        this.openedSignature = null;

        return false;
    },
    leaveSavedVersion() {
        if (!this.savedVersion) {
            return;
        }

        this.savedVersion = false;
        window.history?.replaceState?.(window.history.state, '', window.location.pathname);
    },
    // Reactive autosave. Building the payload here makes Alpine track every
    // persisted field (including nested group/element edits) as a dependency, so
    // this effect re-runs on any change and debounces a localStorage write. It is
    // best-effort and fully guarded: a draft failure never affects the builder.
    // Temporary uploads are intentionally NOT persisted so a restored draft can
    // never carry a temp-media id that the server already pruned.
    draftEffect() {
        if (!this.draftKey) return;
        let payload;
        try {
            payload = this.buildDraftPayload();
        } catch (error) {
            return;
        }
        window.clearTimeout(this.draftTimer);
        if (this.isAsOpened(payload)) return;
        this.leaveSavedVersion();
        this.draftTimer = window.setTimeout(() => {
            try {
                localStorage.setItem(this.draftKey, JSON.stringify(payload));
            } catch (error) {
                // storage unavailable/full — ignore
            }
            if (this.serverSyncReady) {
                this.scheduleServerDraftPersist(payload);
            }
        }, 500);
    },
    removeLocalDraft() {
        if (!this.draftKey) return;
        try {
            localStorage.removeItem(this.draftKey);
        } catch (error) {
            // ignore
        }
    },
    clearDraft() {
        this.removeLocalDraft();
        void this.clearServerDraft();
    },
    maybeRestoreDraft() {
        if (!this.draftKey || !this.restoreDraftEnabled) return;
        // In edit mode the draft is scoped to this set's uuid, so restoring is
        // desired; on create only restore when nothing was seeded.
        if (!this.allowDraftRestoreOnSeed && this.seededContent) return;
        try {
            const raw = localStorage.getItem(this.draftKey);
            if (!raw) return;
            const draft = JSON.parse(raw);
            if (!draft || draft.version !== GROUPING_DRAFT_VERSION) {
                this.removeLocalDraft();
                return;
            }
            const age = Date.now() - Number(draft.updatedAt || 0);
            if (!Number.isFinite(age) || age < 0 || age > GROUPING_DRAFT_MAX_AGE_MS) {
                this.removeLocalDraft();
                return;
            }
            this.applyDraftPayload(draft);
        } catch (error) {
            // Corrupt/unreadable draft — discard and keep the normal init state.
            this.removeLocalDraft();
        }
    },
    applyDraftPayload(draft, drop = () => this.removeLocalDraft()) {
        const metadata = draft?.metadata || {};
        const rows = this.backfillLegacyDraftRows(this.values(draft?.groups), this.values(draft?.elements));
        if (!rows) {
            this.removeLocalDraft();
            return false;
        }
        const { groups, elements } = rows;
        if (!groups.length && text(metadata.title) === '') return false;

        const { form, groups: openGroups, elements: openElements, revision, draftRevision, openedSignature } = this;

        this.revision = String(draft.revision ?? '');
        this.draftRevision = this.revision;
        this.openedSignature = null;
        const gradeIds = this.normalizeGradeIds(metadata.grade_ids || (metadata.grade_id ? [metadata.grade_id] : []));
        this.form = {
            ...this.form,
            title: String(metadata.title || ''),
            description: String(metadata.description || ''),
            language: String(metadata.language || this.form.language),
            grade_ids: gradeIds,
            grade_id: gradeIds[0] || '',
            grade_other: String(metadata.grade_other || '').trim(),
            subject_id: String(metadata.subject_id || ''),
            visibility: String(metadata.visibility || this.form.visibility),
            ground: 'ground' in metadata ? this.knownGround(metadata.ground) : this.form.ground,
            game_key: 'grouping',
        };
        this.groups = groups.map((group, index) => this.normalizeGroup('picture' in group ? group : { ...group, picture: this.seededPicture(group) }, index));
        this.elements = elements.map((element) => this.normalizeElement(element));
        while (this.groups.length < this.minGroups) this.addGroup();
        while (this.elements.length < this.minElements) this.addElement();
        this.repairAssignments();

        if (!('revision' in draft) && this.openedContent !== null && this.draftContent() === this.openedContent) {
            Object.assign(this, { form, groups: openGroups, elements: openElements, revision, draftRevision, openedSignature });
            drop();

            return false;
        }

        this.syncSubjectSelectElement();

        return true;
    },
    seededPicture(group) {
        return this.values(config.initial?.groups).find((seed) => text(seed?.key) !== '' && text(seed.key) === text(group.key))?.picture;
    },
    backfillLegacyDraftRows(groups, elements) {
        const isLegacyRow = (row) => Boolean(row) && typeof row === 'object' && !('id' in row);
        if (!this.seededContent || ![...groups, ...elements].some(isLegacyRow)) return { groups, elements };

        const seededGroups = this.values(config.initial?.groups);
        const seededElements = this.values(config.initial?.elements);
        const claimed = new Set();
        const elementType = (element) => (element?.type === 'image' ? 'image' : 'text');

        const backfilledGroups = groups.map((group) => {
            if (!isLegacyRow(group)) return group;
            const seed = seededGroups.find((candidate) => text(candidate?.key) !== '' && text(candidate.key) === text(group.key));

            return seed ? { ...seed, ...group, id: seed.id } : group;
        });

        let unmatchedImage = false;
        const backfilledElements = elements.map((element) => {
            if (!isLegacyRow(element)) return element;
            const candidates = seededElements
                .map((seed, index) => ({ seed, index }))
                .filter(({ seed, index }) => !claimed.has(index)
                    && elementType(seed) === elementType(element)
                    && text(seed?.text) === text(element.text));
            const sameGroup = candidates.filter(({ seed }) => String(seed?.group_key ?? '') === String(element.group_key ?? ''));
            const isImage = elementType(element) === 'image';
            const [match] = sameGroup;

            if (match && (!isImage || (candidates.length === 1 && sameGroup.length === 1))) {
                claimed.add(match.index);

                return { ...match.seed, ...element, id: match.seed.id };
            }
            if (isImage) unmatchedImage = true;

            return element;
        });

        return unmatchedImage ? null : { groups: backfilledGroups, elements: backfilledElements };
    },
    // --- Server-synced draft (localStorage stays the source of truth; the server
    // copy makes drafts survive across devices/sessions). Ported from match-pairs;
    // best-effort and fully guarded so a sync failure never affects the builder. ---
    async requestDraftJson(url, options = {}) {
        const response = await fetch(url, { credentials: 'same-origin', ...options });
        const payload = await response.json().catch(() => ({}));

        return { response, payload };
    },
    draftPayloadSignature(payload) {
        try {
            const clone = { ...(payload || {}) };
            delete clone.updatedAt;

            return JSON.stringify(clone);
        } catch (_) {
            return '';
        }
    },
    draftAgeMs(updatedAt) {
        const ts = Number(updatedAt);
        if (!Number.isFinite(ts) || ts <= 0) return null;
        const age = Date.now() - ts;

        return age >= 0 ? age : null;
    },
    preferredDraftPayload(localDraft, serverDraft) {
        if (!localDraft) return serverDraft;
        const localAge = this.draftAgeMs(localDraft?.updatedAt);
        const serverAge = this.draftAgeMs(serverDraft?.updatedAt);
        if (localAge === null) return serverDraft;
        if (serverAge === null) return localDraft;

        return serverAge <= localAge ? serverDraft : localDraft;
    },
    async initServerDraft() {
        if (!this.draftKey || (!this.draftSyncUrl && !this.draftLoadUrl)) {
            this.serverSyncReady = true;
            return;
        }

        let localDraft = null;
        try {
            const raw = localStorage.getItem(this.draftKey);
            if (raw) localDraft = JSON.parse(raw);
        } catch (_) {
            localDraft = null;
        }

        await this.restoreServerDraft(localDraft);
        this.serverSyncReady = true;

        window.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden') {
                this.flushServerDraft({ keepalive: true });
            }
        });
        window.addEventListener('beforeunload', () => {
            this.flushServerDraft({ force: true, keepalive: true });
        });
    },
    async restoreServerDraft(localDraft = null) {
        if (!this.restoreDraftEnabled || !this.draftLoadUrl) return;
        if (!this.allowDraftRestoreOnSeed && this.seededContent) return;

        const requestId = this.serverDraftRequestId + 1;
        this.serverDraftRequestId = requestId;

        try {
            const url = new URL(this.draftLoadUrl, window.location.origin);
            url.searchParams.set('game_key', String(this.form.game_key || 'grouping'));
            if (this.contentSetUuid) {
                url.searchParams.set('content_set_uuid', this.contentSetUuid);
            }

            const { response, payload } = await this.requestDraftJson(url.toString(), {
                method: 'GET',
                headers: { Accept: 'application/json' },
            });

            if (!response.ok || this.serverDraftRequestId !== requestId || this.userInteractedSinceInit) {
                return;
            }

            const serverDraft = payload?.data?.payload;
            if (!serverDraft || typeof serverDraft !== 'object' || serverDraft.version !== GROUPING_DRAFT_VERSION) {
                return;
            }

            if (this.preferredDraftPayload(localDraft, serverDraft) !== serverDraft) {
                return;
            }

            if (!this.applyDraftPayload(serverDraft, () => this.clearServerDraft())) return;

            try {
                localStorage.setItem(this.draftKey, JSON.stringify(serverDraft));
            } catch (_) {
                // ignore storage errors
            }
            this.lastServerDraftSignature = this.draftPayloadSignature(serverDraft);
            this.pendingServerDraftPayload = null;
            this.pendingServerDraftSignature = '';
        } catch (_) {
            // Keep the local draft fallback.
        }
    },
    scheduleServerDraftPersist(payload) {
        if (!this.draftSyncUrl || this.serverDraftSuperseded) return;

        const signature = this.draftPayloadSignature(payload);
        if (signature === this.lastServerDraftSignature) return;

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
        if (this.serverDraftSuperseded) return;

        this.serverDraftSuperseded = true;
        window.clearTimeout(this.serverDraftTimer);
        this.serverDraftTimer = null;
        this.pendingServerDraftPayload = null;
        this.pendingServerDraftSignature = '';
        const notice = text(this.labels.draftSuperseded || message);
        if (notice) {
            window.dispatchEvent(new CustomEvent('toast', { detail: { type: 'warning', message: notice } }));
        }
    },
    async persistDraftToServer(payload, options = {}) {
        if (!this.draftSyncUrl || this.submitting || this.serverDraftSuperseded) return;

        const signature = this.draftPayloadSignature(payload);
        if (!options.force && signature === this.lastServerDraftSignature) return;

        const write = this.requestDraftJson(this.draftSyncUrl, {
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
        });
        this.serverDraftWritesInFlight.push(write);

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
            this.serverDraftWritesInFlight = this.serverDraftWritesInFlight.filter((pending) => pending !== write);
        }
    },
    flushServerDraft(options = {}) {
        if (!this.draftSyncUrl || this.submitting) return;

        let payload;
        try {
            payload = this.buildDraftPayload();
        } catch (_) {
            return;
        }

        if (this.isAsOpened(payload)) return;

        const signature = this.draftPayloadSignature(payload);
        if (!options.force && signature === this.lastServerDraftSignature) return;

        if (this.serverDraftTimer) {
            window.clearTimeout(this.serverDraftTimer);
            this.serverDraftTimer = null;
        }

        try {
            localStorage.setItem(this.draftKey, JSON.stringify(payload));
        } catch (_) {
            // ignore storage errors
        }
        this.pendingServerDraftPayload = payload;
        this.pendingServerDraftSignature = signature;
        void this.persistDraftToServer(payload, options);
    },
    prepareForSubmit(event) {
        event?.preventDefault?.();

        if (this.isSaving()) {
            return false;
        }

        this.submissionAttempted = true;

        const errors = this.collectErrors();
        if (errors.length > 0) {
            void this.revealError(errors[0]);
            return false;
        }

        this.submitting = true;
        this.writeLocalDraftForSubmit();
        void this.postForm(event?.target || null);

        return false;
    },
    async postForm(form) {
        const pendingWrites = [...this.serverDraftWritesInFlight];

        if (pendingWrites.length > 0) {
            this.submitHeld = true;
            let timer = null;
            await Promise.race([
                Promise.allSettled(pendingWrites),
                new Promise((resolve) => {
                    timer = window.setTimeout(resolve, DRAFT_WRITE_SUBMIT_WAIT_MS);
                }),
            ]);
            window.clearTimeout(timer);
        }

        const errors = this.collectErrors();
        if (errors.length > 0) {
            this.submitting = false;
            this.submitHeld = false;
            void this.revealError(errors[0]);
            return false;
        }

        await this.nextRender();

        if (!form) {
            return false;
        }

        window.HTMLFormElement.prototype.submit.call(form);

        return true;
    },
    writeLocalDraftForSubmit() {
        if (!this.draftKey) return;
        try {
            localStorage.setItem(this.draftKey, JSON.stringify(this.buildDraftPayload()));
        } catch (_) {
            return;
        }
    },
    async clearServerDraft() {
        if (!this.draftClearUrl) return;

        try {
            const { response } = await this.requestDraftJson(this.draftClearUrl, {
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
            });

            if (response.ok) {
                this.pendingServerDraftPayload = null;
                this.pendingServerDraftSignature = '';
                this.lastServerDraftSignature = '';
            }
        } catch (_) {
            // Ignore draft clear errors.
        }
    },
    isSaving() {
        return this.submitting || this.submitHeld;
    },
    errorTools() {
        return window.builderErrorReveal || {};
    },
    nextRender() {
        return new Promise((resolve) => (typeof this.$nextTick === 'function' ? this.$nextTick(resolve) : resolve()));
    },
    guardImplicitSubmit(event) {
        this.errorTools().preventImplicitSubmit?.(event);
    },
    markFieldTouched(field) {
        if (Object.prototype.hasOwnProperty.call(this.touchedFields, field)) {
            this.touchedFields[field] = true;
        }
    },
    showFieldError(field) {
        return this.submissionAttempted || this.touchedFields[field] === true;
    },
    label(key, replacements = {}) {
        return Object.entries(replacements).reduce(
            (message, [name, value]) => message.replace(`:${name}`, String(value)),
            String(this.labels[key] || key),
        );
    },
    normalizedName(value) {
        return String(value ?? '').replace(/\s+/gu, ' ').trim().toLocaleLowerCase();
    },
    titleIssue() {
        const title = text(this.form.title);

        if (title === '') return this.label('titleRequired');
        if (title.length < 3) return this.label('titleMin');

        return String(this.form.title || '').length > 150 ? this.label('titleMax', { max: 150 }) : '';
    },
    descriptionIssue() {
        const value = String(this.form.description || '').trim();

        if (value === '') {
            return this.label('descriptionRequired');
        }

        if (value.length < 20) {
            return this.label('descriptionMin', { min: 20 });
        }

        return value.length > 300 ? this.label('descriptionMax', { max: 300 }) : '';
    },
    languageIssue() {
        return text(this.form.language) === '' ? this.label('languageRequired') : '';
    },
    gradeIssue() {
        if (this.hasGradeOther()) {
            return '';
        }

        return this.selectedGradeIds().length === 0 ? this.label('gradeRequired') : '';
    },
    subjectIssue() {
        const subjectId = String(this.form.subject_id || '');

        if (subjectId === '') return this.label('subjectRequired');
        if (subjectId === 'other' || this.selectedGradeIds().length === 0) return '';

        return this.availableSubjects().some((subject) => String(subject.id) === subjectId) ? '' : this.label('subjectGrade');
    },
    groupsIssue() {
        if (this.groups.length < this.minGroups) return this.label('groupsMin', { min: this.minGroups });

        return this.groups.length > this.maxGroups ? this.label('groupsMax', { max: this.maxGroups }) : '';
    },
    groupNameIssue(group) {
        const name = text(group?.name);

        if (name === '') return this.label('groupNameRequired');
        if (String(group.name).length > 120) return this.label('groupNameMax', { max: 120 });

        const normalized = this.normalizedName(group.name);
        const first = this.groups.find((candidate) => this.normalizedName(candidate.name) === normalized);

        return first && first !== group ? this.label('groupUnique') : '';
    },
    elementsIssue() {
        if (this.elements.length < this.minElements) return this.label('elementsMin', { min: this.minElements });

        return this.elements.length > this.maxElements ? this.label('limitReached') : '';
    },
    elementTextIssue(element) {
        if (element?.type === 'text' && text(element.text) === '') return this.label('textRequired');

        return String(element?.text || '').length > 500 ? this.label('textMax', { max: 500 }) : '';
    },
    elementImageIssue(element) {
        if (element?.uploading) return this.label('imageUploading');
        if (element?.type !== 'image') return '';

        return element.tempId || (element.existingId && !element.remove) ? '' : this.label('imageRequired');
    },
    elementGroupIssue(element) {
        return this.groups.some((group) => group.key === element?.groupKey) ? '' : this.label('groupInvalid');
    },
    builderNode(selector) {
        return this.$root?.querySelector?.(selector) || null;
    },
    builderField(name) {
        return this.builderNode(`[data-builder-field="${name}"]`);
    },
    builderItem(clientId) {
        const nodes = this.$root?.querySelectorAll?.('[data-builder-item]') || [];

        return Array.from(nodes).find((node) => node.dataset?.builderItem === String(clientId)) || null;
    },
    itemErrorKey(item, control) {
        return `${item?.clientId}.${control}`;
    },
    isMarked(key) {
        return this.revealedKey !== '' && this.revealedKey === key && this.collectErrors().some((entry) => entry.key === key);
    },
    isItemMarked(item) {
        return this.revealedKey.startsWith(`${item?.clientId}.`) && this.isMarked(this.revealedKey);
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
    itemTarget(item, section, index, control, rank) {
        return {
            key: this.itemErrorKey(item, control),
            order: [section, index, rank],
            resolveAnchor: () => this.builderItem(item.clientId),
            resolveFocus: () => this.builderItem(item.clientId)?.querySelector?.(`[data-builder-control="${control}"]`) || null,
        };
    },
    collectErrors() {
        const entries = [];
        const add = (target, message) => {
            if (message) {
                entries.push({ ...target, message });
            }
        };

        add(this.fieldTarget('title', 0, '#title'), this.titleIssue());
        add(this.fieldTarget('description', 1, '#description'), this.descriptionIssue());
        add(this.fieldTarget('grade', 2, '[data-builder-field="grade"] button'), this.gradeIssue());
        add(this.fieldTarget('cover', 3), this.cover.uploading ? this.label('imageUploading') : '');
        add(this.fieldTarget('language', 4, '[data-builder-field="language"] button'), this.languageIssue());
        add(this.fieldTarget('subject', 5, '#subject_id'), this.subjectIssue());
        add(this.fieldTarget('groups', 10), this.groupsIssue());
        this.groups.forEach((group, index) => {
            add(this.itemTarget(group, 20, index, 'name', 0), this.groupNameIssue(group));
            add(this.itemTarget(group, 20, index, 'background', 1), group.uploading ? this.label('imageUploading') : '');
        });
        add(this.fieldTarget('elements', 30), this.elementsIssue());
        this.elements.forEach((element, index) => {
            add(this.itemTarget(element, 40, index, 'content', 0), element.type === 'image' ? this.elementImageIssue(element) : this.elementTextIssue(element));
            add(this.itemTarget(element, 40, index, 'caption', 1), element.type === 'image' ? this.elementTextIssue(element) : '');
            add(this.itemTarget(element, 40, index, 'group', 2), this.elementGroupIssue(element));
        });

        const tools = this.errorTools();
        const sorted = typeof tools.sortBuilderErrors === 'function' ? tools.sortBuilderErrors(entries) : entries;

        return typeof tools.mergeServerErrors === 'function' ? tools.mergeServerErrors(sorted, this.serverErrors) : sorted;
    },
    revealError(entry) {
        this.revealedKey = entry?.key || '';
        const reveal = this.errorTools().revealBuilderError;

        if (typeof reveal !== 'function') {
            window.dispatchEvent(new CustomEvent('toast', { detail: { type: 'warning', message: entry?.message || '' } }));
            return Promise.resolve(false);
        }

        const notify = this.errorTools().notifyBuilderError;

        return reveal(entry, {
            notify: (message) => (typeof notify === 'function'
                ? notify(message, window)
                : window.dispatchEvent(new CustomEvent('toast', { detail: { type: 'warning', message } }))),
            tick: () => this.nextRender(),
            win: window,
        });
    },
    serverErrorTarget(key) {
        const meta = {
            title: ['title', 0, '#title', () => this.form.title],
            description: ['description', 1, '#description', () => this.form.description],
            language: ['language', 4, '[data-builder-field="language"] button', () => this.form.language],
            subject_id: ['subject', 5, '#subject_id', () => [this.form.subject_id, this.selectedGradeIds()]],
            visibility: ['visibility', 6, '[data-builder-field="visibility"] button', () => this.form.visibility],
            ground: ['ground', 7, '[name="ground"]:checked', () => this.form.ground],
            groups: ['groups', 10, null, () => this.groups.length],
            questions: ['elements', 30, null, () => [this.elements.length, this.elements.map((element) => [element.tempId, element.existingId])]],
        }[key];

        if (meta) {
            return { ...this.fieldTarget(meta[0], meta[1], meta[2]), snapshot: meta[3] };
        }

        if (key === 'grade_id' || key === 'grade_ids' || /^grade_ids\.\d+$/.test(key)) {
            return { ...this.fieldTarget('grade', 2, '[data-builder-field="grade"] button'), snapshot: () => this.selectedGradeIds() };
        }

        if (/^(cover_image|cover_media_(uuid|id)|existing_cover_media_(uuid|id)|remove_cover_image)$/.test(key)) {
            return { ...this.fieldTarget('cover', 3), snapshot: () => [this.cover.mediaId, this.cover.existingId, this.cover.remove] };
        }

        const groupMatch = key.match(/^groups\.(\d+)\.([a-z_]+)/);
        const group = groupMatch ? this.groups[Number(groupMatch[1])] : null;

        if (group) {
            const control = groupMatch[2] === 'name' ? 'name' : 'background';

            return { ...this.itemTarget(group, 20, Number(groupMatch[1]), control, control === 'name' ? 0 : 1), snapshot: () => [group.name, group.tempId, group.existingId, group.remove, group.picture] };
        }

        const elementMatch = key.match(/^questions\.(\d+)\.([a-z_]+)/);
        const element = elementMatch ? this.elements[Number(elementMatch[1])] : null;

        if (!element) {
            return null;
        }

        const field = elementMatch[2];
        const control = field === 'group_key' ? 'group' : (field === 'text' && element.type === 'image' ? 'caption' : 'content');
        const rank = { content: 0, caption: 1, group: 2 }[control];

        return { ...this.itemTarget(element, 40, Number(elementMatch[1]), control, rank), snapshot: () => [element.type, element.text, element.groupKey, element.tempId, element.existingId, element.remove] };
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

        if (first) {
            this.$nextTick?.(() => {
                void this.revealError(first);
            });
        }
    },
    canSubmit() {
        return this.valid() && !this.isSaving();
    },
    valid() {
        if (text(this.form.title).length < 3 || !this.form.subject_id || !this.form.language) return false;
        if (this.selectedGradeIds().length === 0 && !this.hasGradeOther()) return false;
        if (this.groups.length < this.minGroups || this.elements.length < this.minElements) return false;
        if (this.groups.some((group) => !text(group.name))) return false;
        const keys = this.groups.map((group) => group.key);

        return this.elements.every((element) => keys.includes(element.groupKey)
            && (element.type === 'text' ? Boolean(text(element.text)) : Boolean(element.tempId || (element.existingId && !element.remove))));
    },
});
