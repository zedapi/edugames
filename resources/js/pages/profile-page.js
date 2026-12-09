import { PENDING_SECURITY_ACTION_KEY } from '../lib/pending-security-action';

const DEVICE_REFRESH_DEDUPE_MS = 15000;
const PENDING_SECURITY_ACTION_TTL_MS = 300000;
const PENDING_SECURITY_ACTION_SCHEMA = {
    revokeDevice: (pending) => {
        const deviceId = Number(pending.deviceId);

        return Number.isInteger(deviceId) && deviceId > 0
            ? { action: 'revokeDevice', deviceId }
            : null;
    },
    terminateOtherSessions: () => ({ action: 'terminateOtherSessions' }),
    connectTelegram: () => ({ action: 'connectTelegram' }),
    disconnectTelegram: () => ({ action: 'disconnectTelegram' }),
    openEmailChange: (pending) => ({
        action: 'openEmailChange',
        email: typeof pending.email === 'string'
            ? pending.email.trim().toLowerCase().slice(0, 191)
            : '',
    }),
    openEmailVerify: () => ({ action: 'openEmailVerify' }),
    openPasswordChange: () => ({ action: 'openPasswordChange' }),
};

window.profilePage = (config = {}) => ({
            profile: config.profile,
            devices: {
                current: config.devices?.current || null,
                others: Array.isArray(config.devices?.others) ? config.devices.others : [],
            },
            loginHistory: Array.isArray(config.loginHistory) ? config.loginHistory : [],
            loginHistoryMeta: {
                currentPage: Number(config.loginHistoryMeta?.currentPage || 1),
                lastPage: Number(config.loginHistoryMeta?.lastPage || 1),
                perPage: Number(config.loginHistoryMeta?.perPage || 20),
                total: Number(config.loginHistoryMeta?.total || (Array.isArray(config.loginHistory) ? config.loginHistory.length : 0)),
                hasMorePages: Boolean(config.loginHistoryMeta?.hasMorePages),
            },
            loginHistoryStatus: 'all',
            loginHistoryLoading: false,
            sessionPanel: 'devices',
            recentAuthenticationConfirmed: config.recentAuthenticationConfirmed === true,
            sessionRevocation: {
                allowed: config.sessionRevocation?.allowed !== false,
                freshnessHours: Number(config.sessionRevocation?.freshnessHours ?? 24),
                availableAtLabel: config.sessionRevocation?.availableAtLabel || '',
            },
            countries: Array.isArray(config.countries) ? config.countries : [],
            locale: config.locale || document.documentElement.lang || 'uz',
            routes: config.routes || {},
            messages: config.messages || {},
            unknownDeviceLabel: config.unknownDeviceLabel || 'Unknown device',
            avatarMaxKb: Number(config.avatarMaxKb ?? 0),
            usernameMinLength: Number(config.usernameMinLength ?? 0),
            usernameMaxLength: Number(config.usernameMaxLength ?? 0),
            homeUrl: typeof config.homeUrl === 'string' ? config.homeUrl : '/',
            csrfToken: document.querySelector('meta[name="csrf-token"]')?.content ?? '',
            avatarModalOpen: false,
            avatarViewOpen: false,
            avatarDeleteConfirmOpen: false,
            deviceRevokeConfirmOpen: false,
            detailsModalOpen: false,
            passwordModalOpen: false,
            accountDeleteModalOpen: false,
            previewUrl: null,
            previewName: '',
            file: null,
            imageReady: false,
            saving: false,
            savingStage: null,
            savingStageTimer: null,
            deleting: false,
            savingDetails: false,
            updatingPassword: false,
            deletingAccount: false,
            revokingDeviceId: null,
            pendingDeviceRevokeId: null,
            refreshingDevices: false,
            devicesFetchedAt: 0,
            devicesVisibilityHandler: null,
            terminatingOthers: false,
            terminateOthersConfirmOpen: false,
            disconnectingTelegram: false,
            connectingTelegram: false,
            telegramDisconnectConfirmOpen: false,
            sendingEmailCode: false,
            verifyingEmailCode: false,
            editingPendingEmail: false,
            emailRetryUntil: 0,
            emailRetryMessage: '',
            emailRetryTimer: null,
            codeRetryUntil: 0,
            codeRetryMessage: '',
            codeRetryTimer: null,
            accountDeleteRetryUntil: 0,
            accountDeleteRetryMessage: '',
            accountDeleteRetryTimer: null,
            dragging: false,
            pointerId: null,
            zoom: 1,
            minSide: 0,
            naturalWidth: 0,
            naturalHeight: 0,
            cropX: 0,
            cropY: 0,
            cropSize: 0,
            boxSize: 280,
            dragStartX: 0,
            dragStartY: 0,
            dragStartCropX: 0,
            dragStartCropY: 0,
            detailsErrors: {},
            passwordErrors: {},
            accountDeleteErrors: {},
            emailErrors: {},
            codeErrors: {},
            avatarNotice: '',
            avatarNoticeType: 'success',
            countrySearch: '',
            countrySelectOpen: false,
            form: {
                name: '',
                username: '',
                countryId: '',
                currentPassword: '',
                password: '',
                password2: '',
                accountDeletePassword: '',
                newEmail: '',
                emailCode: '',
            },
            copiedField: null,
            copiedTimer: null,
            usernameAvailabilityState: 'idle',
            usernameAvailabilityFor: '',
            usernameAvailabilityCache: {},
            usernameAvailabilitySuggestions: [],
            usernameAvailabilityMessage: '',
            usernameAvailabilityTimer: null,
            usernameAvailabilityRequestId: 0,
            usernameAvailabilityAbort: null,
            activeSection: 'profile',

            init() {
                this.activeSection = this.profileSectionFromLocation();
                this.syncActiveSectionPanel();
                this.syncForm();
                this.applyDevices(this.devices);
                this.bindDeviceRefresh();

                if (window.location.hash === '#email-change') {
                    this.openDetailsModal();
                }

                if (this.recentAuthenticationConfirmed) {
                    this.resumePendingSecurityAction();
                } else {
                    this.clearPendingSecurityAction();
                }

                window.addEventListener('resize', () => this.refreshBox());
                window.addEventListener('hashchange', () => {
                    this.activeSection = this.profileSectionFromLocation();
                    this.syncActiveSectionPanel();
                    this.refreshDevices();
                });
            },

            destroy() {
                if (this.devicesVisibilityHandler) {
                    document.removeEventListener('visibilitychange', this.devicesVisibilityHandler);
                    this.devicesVisibilityHandler = null;
                }
            },

            profileSections() {
                return ['profile', 'security', 'sessions', 'history'];
            },

            profileSectionFromLocation() {
                const section = String(window.location.hash || '').replace(/^#/, '');

                return this.profileSections().includes(section) ? section : 'profile';
            },

            selectProfileSection(section, updateLocation = true) {
                if (!this.profileSections().includes(section)) {
                    return;
                }

                this.activeSection = section;
                this.syncActiveSectionPanel();
                this.refreshDevices();

                if (updateLocation && window.history?.replaceState) {
                    window.history.replaceState(
                        null,
                        '',
                        `${window.location.pathname}${window.location.search}#${section}`,
                    );
                }
            },

            syncActiveSectionPanel() {
                if (this.activeSection === 'sessions') {
                    this.sessionPanel = 'devices';
                } else if (this.activeSection === 'history') {
                    this.sessionPanel = 'history';
                }

                this.ensureSessionPanelLoaded();
            },

            moveProfileSection(offset) {
                const sections = this.profileSections();
                const currentIndex = Math.max(0, sections.indexOf(this.activeSection));
                const nextIndex = (currentIndex + offset + sections.length) % sections.length;

                this.selectProfileSection(sections[nextIndex]);
                this.$nextTick(() => document.getElementById(`profile-tab-${sections[nextIndex]}`)?.focus());
            },

            focusProfileSection(section) {
                this.selectProfileSection(section);
                this.$nextTick(() => document.getElementById(`profile-tab-${section}`)?.focus());
            },

            syncForm() {
                this.form.name = this.profile.name || '';
                this.form.username = this.profile.username || '';
                this.form.countryId = this.profile.country?.id ? String(this.profile.country.id) : '';
                this.countrySearch = '';
                this.resetPasswordForm();
                this.form.newEmail = this.profile.emailChange?.pendingEmail || '';
                this.form.emailCode = '';
                this.editingPendingEmail = !Boolean(this.profile.emailChange?.pendingEmail);
                this.resetUsernameAvailability();
            },

            resetPasswordForm() {
                this.form.currentPassword = '';
                this.form.password = '';
                this.form.password2 = '';
                this.passwordErrors = {};
            },

            resetAccountDeleteForm() {
                this.form.accountDeletePassword = '';
                this.accountDeleteErrors = {};
                this.clearRetryWindow('accountDelete');
            },

            clearRetryTimer(type) {
                const timerKey = {
                    code: 'codeRetryTimer',
                    accountDelete: 'accountDeleteRetryTimer',
                }[type] || 'emailRetryTimer';
                const timer = this[timerKey];

                if (timer) {
                    window.clearTimeout(timer);
                    this[timerKey] = null;
                }
            },

            clearRetryWindow(type) {
                const untilKey = {
                    code: 'codeRetryUntil',
                    accountDelete: 'accountDeleteRetryUntil',
                }[type] || 'emailRetryUntil';
                const messageKey = {
                    code: 'codeRetryMessage',
                    accountDelete: 'accountDeleteRetryMessage',
                }[type] || 'emailRetryMessage';

                this.clearRetryTimer(type);
                this[untilKey] = 0;
                this[messageKey] = '';
            },

            applyRetryWindow(type, seconds, message = '') {
                const retryAfterSeconds = Number(seconds || 0);

                if (!Number.isFinite(retryAfterSeconds) || retryAfterSeconds <= 0) {
                    return;
                }

                const untilKey = {
                    code: 'codeRetryUntil',
                    accountDelete: 'accountDeleteRetryUntil',
                }[type] || 'emailRetryUntil';
                const messageKey = {
                    code: 'codeRetryMessage',
                    accountDelete: 'accountDeleteRetryMessage',
                }[type] || 'emailRetryMessage';
                const timerKey = {
                    code: 'codeRetryTimer',
                    accountDelete: 'accountDeleteRetryTimer',
                }[type] || 'emailRetryTimer';

                this[untilKey] = Date.now() + (retryAfterSeconds * 1000);
                this[messageKey] = String(message || '');

                this.clearRetryTimer(type);
                this[timerKey] = window.setTimeout(() => {
                    this[untilKey] = 0;
                    this[messageKey] = '';
                    this[timerKey] = null;
                }, Math.ceil(retryAfterSeconds * 1000));
            },

            onNameInput() {
                this.form.name = this.limitValue(this.form.name, 120);
                this.syncDetailsField('name');
            },

            onNameBlur() {
                this.form.name = this.normalizeHumanName(this.form.name);
                this.syncDetailsField('name');
            },

            onUsernameInput() {
                this.form.username = this.normalizeUsernameInput(this.form.username);
                this.syncDetailsField('username');
                this.queueUsernameAvailability();
            },

            onUsernameBlur() {
                this.form.username = this.normalizeUsernameInput(this.form.username);
                this.syncDetailsField('username');
                this.queueUsernameAvailability(true);
            },

            onEmailInput() {
                this.form.newEmail = this.normalizeEmailInput(this.form.newEmail);
                this.syncEmailField();
            },

            onCurrentPasswordInput() {
                this.syncPasswordField('current_password');
                this.syncPasswordField('password');
            },

            onPasswordInput() {
                this.syncPasswordField('password');
                this.syncPasswordField('password2');
            },

            onPasswordConfirmInput() {
                this.syncPasswordField('password2');
            },

            onEmailCodeInput() {
                this.form.emailCode = this.normalizeVerificationCode(this.form.emailCode);
                this.syncCodeField();
            },

            onAccountDeletePasswordInput() {
                this.syncAccountDeleteField('current_password');
            },

            syncDetailsField(field) {
                if (field === 'name') {
                    this.updateErrorBag('detailsErrors', 'name', this.nameErrorValue());
                    return;
                }

                if (field === 'username') {
                    this.updateErrorBag('detailsErrors', 'username', this.usernameErrorValue());
                    return;
                }

                if (field === 'country_id') {
                    this.updateErrorBag('detailsErrors', 'country_id', this.countryErrorValue());
                }
            },

            syncDetailsErrors() {
                this.syncDetailsField('name');
                this.syncDetailsField('username');
                this.syncDetailsField('country_id');
            },

            syncEmailField() {
                this.updateErrorBag('emailErrors', 'email', this.emailErrorValue());
            },

            syncPasswordField(field) {
                if (field === 'current_password') {
                    this.updateErrorBag('passwordErrors', 'current_password', this.currentPasswordErrorValue());
                    return;
                }

                if (field === 'password') {
                    this.updateErrorBag('passwordErrors', 'password', this.passwordErrorValue());
                    return;
                }

                if (field === 'password2') {
                    this.updateErrorBag('passwordErrors', 'password2', this.passwordConfirmErrorValue());
                }
            },

            syncPasswordErrors() {
                this.syncPasswordField('current_password');
                this.syncPasswordField('password');
                this.syncPasswordField('password2');
            },

            syncCodeField() {
                this.updateErrorBag('codeErrors', 'code', this.codeErrorValue());
            },

            syncAccountDeleteField(field) {
                if (field === 'current_password') {
                    this.updateErrorBag('accountDeleteErrors', 'current_password', this.accountDeletePasswordErrorValue());
                }
            },

            syncAccountDeleteErrors() {
                this.syncAccountDeleteField('current_password');
            },

            updateErrorBag(bagName, field, message) {
                const next = { ...(this[bagName] || {}) };

                if (message) {
                    next[field] = [message];
                } else {
                    delete next[field];
                }

                this[bagName] = next;
            },

            resetUsernameAvailability() {
                this.usernameAvailabilityState = 'idle';
                this.usernameAvailabilityFor = '';
                this.usernameAvailabilitySuggestions = [];
                this.usernameAvailabilityMessage = '';

                if (this.usernameAvailabilityTimer) {
                    window.clearTimeout(this.usernameAvailabilityTimer);
                    this.usernameAvailabilityTimer = null;
                }

                if (this.usernameAvailabilityAbort?.abort) {
                    this.usernameAvailabilityAbort.abort();
                }

                this.usernameAvailabilityAbort = null;
            },

            openDetailsModal() {
                this.syncForm();
                this.detailsErrors = {};
                this.emailErrors = {};
                this.codeErrors = {};
                this.detailsModalOpen = true;
            },

            openPasswordModal() {
                this.resetPasswordForm();
                this.passwordModalOpen = true;
            },

            openAccountDeleteModal() {
                this.resetAccountDeleteForm();
                this.accountDeleteModalOpen = true;
            },

            closeDetailsModal() {
                if (this.savingDetails || this.sendingEmailCode || this.verifyingEmailCode) {
                    return;
                }

                this.detailsModalOpen = false;
                this.detailsErrors = {};
                this.emailErrors = {};
                this.codeErrors = {};
                this.syncForm();
            },

            closePasswordModal() {
                if (this.updatingPassword) {
                    return;
                }

                this.passwordModalOpen = false;
                this.resetPasswordForm();
            },

            closeAccountDeleteModal() {
                if (this.deletingAccount) {
                    return;
                }

                this.accountDeleteModalOpen = false;
                this.resetAccountDeleteForm();
            },

            applyDevices(devices) {
                this.devices = {
                    current: devices?.current || null,
                    others: Array.isArray(devices?.others) ? devices.others : [],
                };

                if (this.pendingDeviceRevokeId !== null && !this.otherDeviceById(this.pendingDeviceRevokeId)) {
                    this.pendingDeviceRevokeId = null;
                    this.deviceRevokeConfirmOpen = false;
                }
            },

            applySessionRevocation(revocation) {
                if (!revocation || typeof revocation !== 'object') {
                    return;
                }

                this.sessionRevocation = {
                    allowed: revocation.allowed !== false,
                    freshnessHours: Number(revocation.freshnessHours ?? this.sessionRevocation.freshnessHours),
                    availableAtLabel: revocation.availableAtLabel || '',
                };
            },

            sessionRevocationMessage() {
                let message = String(this.messages.sessionRevokeTooFresh || '');

                message = this.replacePlaceholder(message, ':hours', this.sessionRevocation.freshnessHours);
                message = this.replacePlaceholder(
                    message,
                    ':time',
                    this.sessionRevocation.availableAtLabel || 'keyinroq',
                );

                return message;
            },

            bindDeviceRefresh() {
                this.devicesFetchedAt = this.activeSection === 'sessions' ? Date.now() : 0;
                this.devicesVisibilityHandler = () => this.refreshDevices();

                document.addEventListener('visibilitychange', this.devicesVisibilityHandler, { passive: true });
            },

            canRefreshDevices() {
                return this.activeSection === 'sessions'
                    && document.visibilityState === 'visible'
                    && this.revokingDeviceId === null
                    && !this.terminatingOthers
                    && !this.deviceRevokeConfirmOpen
                    && !this.terminateOthersConfirmOpen;
            },

            async refreshDevices() {
                const startedAt = Date.now();

                if (this.refreshingDevices
                    || !this.routes.devices
                    || startedAt - this.devicesFetchedAt < DEVICE_REFRESH_DEDUPE_MS
                    || !this.canRefreshDevices()) {
                    return;
                }

                this.refreshingDevices = true;
                this.devicesFetchedAt = startedAt;

                const payload = await this.sendRequest(this.routes.devices, 'GET').catch(() => null);

                if (payload?.data?.devices) {
                    this.applyDevices(payload.data.devices);
                }

                this.applySessionRevocation(payload?.data?.revocation);
                if (this.sessionPanel === 'history') {
                    await this.refreshLoginHistory();
                }

                this.refreshingDevices = false;
            },

            ensureSessionPanelLoaded() {
                if (this.sessionPanel === 'history' && (this.loginHistory.length === 0 || this.loginHistoryMeta.currentPage !== 1)) {
                    this.refreshLoginHistory();
                }
            },

            async refreshLoginHistory(page = 1) {
                if (!this.routes.loginHistory || this.loginHistoryLoading) {
                    return;
                }

                this.loginHistoryLoading = true;
                const query = new URLSearchParams({
                    page: String(Math.max(1, Number(page || 1))),
                    per_page: String(this.loginHistoryMeta.perPage || 20),
                    status: this.loginHistoryStatus || 'all',
                });
                const payload = await this.sendRequest(`${this.routes.loginHistory}?${query.toString()}`, 'GET').catch(() => null);

                if (Array.isArray(payload?.data?.entries)) {
                    this.loginHistory = payload.data.entries;
                    this.loginHistoryMeta = {
                        currentPage: Number(payload?.data?.meta?.currentPage || 1),
                        lastPage: Number(payload?.data?.meta?.lastPage || 1),
                        perPage: Number(payload?.data?.meta?.perPage || this.loginHistoryMeta.perPage || 20),
                        total: Number(payload?.data?.meta?.total || payload.data.entries.length || 0),
                        hasMorePages: Boolean(payload?.data?.meta?.hasMorePages),
                    };
                    this.loginHistoryStatus = String(payload?.data?.filters?.status || this.loginHistoryStatus || 'all');
                }

                this.loginHistoryLoading = false;
            },

            async setLoginHistoryStatus(status) {
                this.loginHistoryStatus = ['success', 'failure'].includes(status) ? status : 'all';
                await this.refreshLoginHistory(1);
            },

            async goToLoginHistoryPage(page) {
                if (page < 1 || page > this.loginHistoryMeta.lastPage || page === this.loginHistoryMeta.currentPage) {
                    return;
                }

                await this.refreshLoginHistory(page);
            },

            loginHistoryPageItems() {
                const current = Math.max(1, Number(this.loginHistoryMeta.currentPage || 1));
                const last = Math.max(1, Number(this.loginHistoryMeta.lastPage || 1));

                if (last <= 7) {
                    return Array.from({ length: last }, (_, index) => {
                        const page = index + 1;

                        return { key: page, page, current: page === current, ellipsis: false };
                    });
                }

                const pages = new Set([1, last, current, current - 1, current + 1]);

                if (current <= 4) {
                    [2, 3, 4, 5].forEach((page) => pages.add(page));
                }

                if (current >= last - 3) {
                    [last - 4, last - 3, last - 2, last - 1].forEach((page) => pages.add(page));
                }

                const items = [];
                let previous = 0;

                [...pages]
                    .filter((page) => page >= 1 && page <= last)
                    .sort((left, right) => left - right)
                    .forEach((page) => {
                        if (previous > 0 && page - previous > 1) {
                            items.push({ key: `ellipsis-${previous}-${page}`, ellipsis: true });
                        }

                        items.push({ key: page, page, current: page === current, ellipsis: false });
                        previous = page;
                    });

                return items;
            },

            otherDeviceById(deviceId) {
                return this.devices.others.find((device) => Number(device.id) === Number(deviceId)) || null;
            },

            get devicePendingRevoke() {
                return this.otherDeviceById(this.pendingDeviceRevokeId);
            },

            deviceRevokeConfirmDescription() {
                const device = this.devicePendingRevoke;

                if (!device) {
                    return this.messages.deviceRevokeConfirmText;
                }

                return this.replacePlaceholder(
                    this.messages.deviceRevokeConfirmText,
                    '__device__',
                    this.deviceTitle(device),
                );
            },

            deviceTitle(device) {
                if (!device) {
                    return this.unknownDeviceLabel;
                }

                const name = String(device.name || '').trim();

                if (name) {
                    return name;
                }

                const browser = String(device.browserLabel || '').trim();
                const platform = String(device.platformLabel || '').trim();

                return browser || platform || this.unknownDeviceLabel;
            },

            deviceDestroyUrl(deviceId) {
                return this.routes.destroyDevice.replace('__DEVICE__', encodeURIComponent(String(deviceId)));
            },

            selectedCountry() {
                return this.countries.find((country) => String(country.id) === String(this.form.countryId || '')) || null;
            },

            focusCountrySearch() {
                this.$nextTick(() => this.$refs.countrySearch?.focus());
            },

            toggleCountrySelect() {
                this.countrySelectOpen = !this.countrySelectOpen;
            },

            filteredCountries() {
                const query = this.normalizeCountryQuery(this.countrySearch);

                if (query === '') {
                    return [];
                }

                return this.countries
                    .filter((country) => this.countryMatchesQuery(country, query))
                    .slice(0, 8);
            },

            countrySelectOptions() {
                const query = this.normalizeCountryQuery(this.countrySearch);

                if (query === '') {
                    return this.countries;
                }

                return this.countries.filter((country) => this.countryMatchesQuery(country, query));
            },

            selectCountry(country) {
                this.form.countryId = String(country.id);
                this.countrySearch = '';
                this.countrySelectOpen = false;
                this.syncDetailsField('country_id');
            },

            clearCountry() {
                this.form.countryId = '';
                this.countrySearch = '';
                this.countrySelectOpen = false;
                this.syncDetailsField('country_id');
            },

            normalizeCountryQuery(value) {
                return String(value || '').trim().toLowerCase();
            },

            countryMatchesQuery(country, query) {
                const name = String(country.name || '').trim().toLowerCase();
                const code = String(country.code || '').trim().toLowerCase();

                return name.includes(query) || code.includes(query);
            },

            closeAvatarModal(force = false) {
                if (this.saving && !force) {
                    return;
                }

                this.avatarModalOpen = false;
                this.clearAvatarNotice();
                this.cancelCrop();
            },

            openAvatarView() {
                if (!this.profile.avatarUrl) {
                    return;
                }

                this.avatarViewOpen = true;
            },

            closeAvatarView() {
                this.avatarViewOpen = false;
            },

            openAvatarDeleteConfirm() {
                if (!this.profile.hasAvatar || this.deleting || this.saving) {
                    return;
                }

                this.avatarDeleteConfirmOpen = true;
            },

            closeAvatarDeleteConfirm() {
                if (this.deleting) {
                    return;
                }

                this.avatarDeleteConfirmOpen = false;
            },

            openDeviceRevokeConfirm(deviceId) {
                const targetId = Number(deviceId || 0);

                if (this.revokingDeviceId !== null || targetId < 1 || !this.otherDeviceById(targetId)) {
                    return;
                }

                this.pendingDeviceRevokeId = targetId;
                this.deviceRevokeConfirmOpen = true;
            },

            closeDeviceRevokeConfirm() {
                if (this.revokingDeviceId !== null) {
                    return;
                }

                this.deviceRevokeConfirmOpen = false;
                this.pendingDeviceRevokeId = null;
            },

            closeModals() {
                if (this.avatarDeleteConfirmOpen) {
                    this.closeAvatarDeleteConfirm();
                }

                if (this.deviceRevokeConfirmOpen) {
                    this.closeDeviceRevokeConfirm();
                }

                if (this.terminateOthersConfirmOpen) {
                    this.closeTerminateOthersConfirm();
                }

                if (this.telegramDisconnectConfirmOpen) {
                    this.closeTelegramDisconnectConfirm();
                }

                if (this.avatarViewOpen) {
                    this.closeAvatarView();
                }

                if (this.avatarModalOpen) {
                    this.closeAvatarModal();
                }

                if (this.detailsModalOpen) {
                    this.closeDetailsModal();
                }

                if (this.passwordModalOpen) {
                    this.closePasswordModal();
                }

                if (this.accountDeleteModalOpen) {
                    this.closeAccountDeleteModal();
                }
            },

            openPicker() {
                if (this.saving || this.deleting) {
                    return;
                }

                this.$refs.fileInput.click();
            },

            handleFileChange(event) {
                const [file] = event.target.files || [];
                if (!file) {
                    return;
                }

                const uploadError = typeof window.edugamesImageUploadError === 'function'
                    ? window.edugamesImageUploadError(file, this.avatarMaxKb, {
                        imageInvalidType: this.messages.invalidType,
                        imageTooLarge: this.messages.maxSize,
                    })
                    : '';

                if (uploadError) {
                    this.setNotice('error', uploadError);
                    event.target.value = '';
                    return;
                }

                this.clearPreview();
                this.file = file;
                this.previewName = file.name;
                this.previewUrl = URL.createObjectURL(file);
                this.clearAvatarNotice();
                this.avatarModalOpen = true;

                this.$nextTick(() => this.refreshBox());
            },

            onPreviewLoad(event) {
                this.naturalWidth = event.target.naturalWidth || 0;
                this.naturalHeight = event.target.naturalHeight || 0;

                if (!this.naturalWidth || !this.naturalHeight) {
                    this.setAvatarNotice('error', this.messages.invalidImage);
                    return;
                }

                this.minSide = Math.min(this.naturalWidth, this.naturalHeight);
                this.zoom = 1;
                this.cropSize = this.minSide;
                this.cropX = (this.naturalWidth - this.cropSize) / 2;
                this.cropY = (this.naturalHeight - this.cropSize) / 2;
                this.imageReady = true;
                this.refreshBox();
            },

            refreshBox() {
                if (!this.$refs.cropBox) {
                    return;
                }

                this.boxSize = this.$refs.cropBox.clientWidth || 280;
            },

            updateZoom(value) {
                if (!this.imageReady) {
                    return;
                }

                const nextZoom = this.clamp(Number(value) || 1, 1, 4);
                const centerX = this.cropX + (this.cropSize / 2);
                const centerY = this.cropY + (this.cropSize / 2);

                this.zoom = nextZoom;
                this.cropSize = this.minSide / nextZoom;
                this.cropX = this.clamp(centerX - (this.cropSize / 2), 0, this.naturalWidth - this.cropSize);
                this.cropY = this.clamp(centerY - (this.cropSize / 2), 0, this.naturalHeight - this.cropSize);
            },

            startDrag(event) {
                if (!this.imageReady) {
                    return;
                }

                this.dragging = true;
                this.pointerId = event.pointerId;
                this.dragStartX = event.clientX;
                this.dragStartY = event.clientY;
                this.dragStartCropX = this.cropX;
                this.dragStartCropY = this.cropY;

                if (event.currentTarget.setPointerCapture) {
                    event.currentTarget.setPointerCapture(event.pointerId);
                }
            },

            moveDrag(event) {
                if (!this.dragging || event.pointerId !== this.pointerId || !this.cropSize) {
                    return;
                }

                const scale = this.boxSize / this.cropSize;
                const deltaX = (event.clientX - this.dragStartX) / scale;
                const deltaY = (event.clientY - this.dragStartY) / scale;

                this.cropX = this.clamp(this.dragStartCropX - deltaX, 0, this.naturalWidth - this.cropSize);
                this.cropY = this.clamp(this.dragStartCropY - deltaY, 0, this.naturalHeight - this.cropSize);
            },

            endDrag(event) {
                if (!this.dragging || event.pointerId !== this.pointerId) {
                    return;
                }

                if (this.$refs.cropBox?.releasePointerCapture) {
                    try {
                        this.$refs.cropBox.releasePointerCapture(event.pointerId);
                    } catch (error) {}
                }

                this.dragging = false;
                this.pointerId = null;
            },

            previewStyle() {
                if (!this.imageReady || !this.cropSize || !this.boxSize) {
                    return '';
                }

                const scale = this.boxSize / this.cropSize;

                return [
                    `width:${this.naturalWidth * scale}px`,
                    `height:${this.naturalHeight * scale}px`,
                    `transform:translate3d(${-this.cropX * scale}px, ${-this.cropY * scale}px, 0)`,
                ].join(';');
            },

            cancelCrop() {
                if (this.$refs.fileInput) {
                    this.$refs.fileInput.value = '';
                }

                this.clearPreview();
            },

            clearPreview() {
                if (this.previewUrl) {
                    URL.revokeObjectURL(this.previewUrl);
                }

                this.previewUrl = null;
                this.previewName = '';
                this.file = null;
                this.imageReady = false;
                this.dragging = false;
                this.pointerId = null;
                this.zoom = 1;
            },

            async saveAvatar() {
                if (!this.file || !this.imageReady || this.saving) {
                    return;
                }

                this.saving = true;
                this.savingStage = 'preparing';
                this.clearAvatarNotice();

                try {
                    const avatarUpload = await this.buildAvatarUpload();
                    const formData = new FormData();
                    formData.append('avatar', avatarUpload.blob, avatarUpload.filename);
                    formData.append('crop[x]', 0);
                    formData.append('crop[y]', 0);
                    formData.append('crop[size]', avatarUpload.outputSize);
                    formData.append('crop[zoom]', '1.000');
                    formData.append('crop[source_width]', avatarUpload.outputSize);
                    formData.append('crop[source_height]', avatarUpload.outputSize);

                    this.savingStage = 'uploading';
                    this.savingStageTimer = window.setTimeout(() => {
                        if (this.saving) {
                            this.savingStage = 'scanning';
                        }
                    }, 2500);

                    const payload = await this.sendRequest(this.routes.uploadAvatar, 'POST', formData);
                    const avatar = payload.data?.avatar || {};

                    this.profile.avatarUrl = avatar.url || payload.data?.avatarUrl || this.profile.avatarUrl;
                    this.profile.hasAvatar = Boolean(
                        Object.prototype.hasOwnProperty.call(avatar, 'has_avatar')
                            ? avatar.has_avatar
                            : payload.data?.hasAvatar,
                    );
                    this.syncHeaderProfile();
                    this.saving = false;
                    this.setNotice('success', payload.message || this.messages.avatarUpdated);
                    this.closeAvatarModal(true);
                } catch (error) {
                    this.setAvatarNotice('error', error.message || this.messages.avatarUploadFailed);
                } finally {
                    this.saving = false;

                    if (this.savingStageTimer) {
                        window.clearTimeout(this.savingStageTimer);
                        this.savingStageTimer = null;
                    }

                    this.savingStage = null;
                }
            },

            async buildAvatarUpload() {
                const outputSize = 512;
                const image = await this.loadImageForCanvas();
                const canvas = document.createElement('canvas');
                canvas.width = outputSize;
                canvas.height = outputSize;

                const context = canvas.getContext('2d');
                if (!context) {
                    throw new Error(this.messages.avatarUploadFailed);
                }

                context.clearRect(0, 0, outputSize, outputSize);
                context.drawImage(
                    image,
                    Math.round(this.cropX),
                    Math.round(this.cropY),
                    Math.round(this.cropSize),
                    Math.round(this.cropSize),
                    0,
                    0,
                    outputSize,
                    outputSize,
                );

                const preferredMime = this.avatarOutputMimeType();
                const blob = await this.canvasToBlob(
                    canvas,
                    preferredMime,
                    preferredMime === 'image/png' ? undefined : 0.86,
                ) || await this.canvasToBlob(canvas, 'image/png');

                if (!blob) {
                    throw new Error(this.messages.avatarUploadFailed);
                }

                const baseName = (this.previewName || 'avatar').replace(/\.[^.]+$/, '');
                const extension = this.avatarExtensionFromMime(blob.type || preferredMime);

                return {
                    blob,
                    filename: `${baseName}.${extension}`,
                    outputSize,
                };
            },

            loadImageForCanvas() {
                if (!this.previewUrl) {
                    return Promise.reject(new Error(this.messages.invalidImage));
                }

                return new Promise((resolve, reject) => {
                    const image = new Image();
                    image.decoding = 'async';
                    image.onload = () => resolve(image);
                    image.onerror = () => reject(new Error(this.messages.invalidImage));
                    image.src = this.previewUrl;
                });
            },

            canvasToBlob(canvas, type, quality = undefined) {
                return new Promise((resolve) => {
                    canvas.toBlob((blob) => resolve(blob), type, quality);
                });
            },

            avatarOutputMimeType() {
                const mime = String(this.file?.type || '').toLowerCase();

                return 'image/webp';
            },

            avatarExtensionFromMime(mime) {
                return mime === 'image/jpeg'
                    ? 'jpg'
                    : (mime === 'image/png' ? 'png' : 'webp');
            },

            async removeAvatar() {
                if (!this.profile.hasAvatar || this.deleting) {
                    return;
                }

                this.avatarDeleteConfirmOpen = false;
                this.deleting = true;

                try {
                    const payload = await this.sendRequest(this.routes.deleteAvatar, 'DELETE');
                    const avatar = payload.data?.avatar || {};
                    this.profile.avatarUrl = avatar.url || payload.data?.avatarUrl || this.profile.defaultAvatarUrl;
                    this.profile.hasAvatar = Boolean(
                        Object.prototype.hasOwnProperty.call(avatar, 'has_avatar')
                            ? avatar.has_avatar
                            : false,
                    );
                    this.syncHeaderProfile();
                    this.setNotice('success', payload.message || this.messages.avatarRemoved);
                } catch (error) {
                    this.setNotice('error', error.message || this.messages.avatarRemoveFailed);
                } finally {
                    this.deleting = false;
                }
            },

            async revokeDevice(deviceId) {
                if (this.revokingDeviceId !== null) {
                    return;
                }

                this.revokingDeviceId = Number(deviceId);

                try {
                    const payload = await this.sendRequest(this.deviceDestroyUrl(deviceId), 'DELETE');
                    this.applyDevices(payload.data?.devices || this.devices);
                    this.applySessionRevocation(payload.data?.revocation);
                    this.closeDeviceRevokeConfirm();
                    this.setNotice('success', payload.message || this.messages.deviceRevoked);
                } catch (error) {
                    if (this.handleRecentAuth(error, { action: 'revokeDevice', deviceId: Number(deviceId) })) {
                        return;
                    }

                    this.applySessionRevocation(error.data?.revocation);
                    this.setNotice('error', error.message || this.messages.deviceRevokeFailed);
                } finally {
                    this.revokingDeviceId = null;
                }
            },

            async confirmDeviceRevoke() {
                if (!this.devicePendingRevoke) {
                    return;
                }

                await this.revokeDevice(this.devicePendingRevoke.id);
            },

            handleRecentAuth(error, pendingAction = null) {
                if (error?.code !== 'recent_auth_required') {
                    return false;
                }

                const target = error.data?.confirm_url;

                // Without a confirmation route there is nowhere to send the owner:
                // an authenticated visit to the sign-in page just bounces back.
                if (!target) {
                    this.setNotice('error', error.message || '');

                    return true;
                }

                this.storePendingSecurityAction(pendingAction);
                window.location.assign(target);

                return true;
            },

            pendingSecurityAccountId() {
                const accountId = this.profile?.id;

                return typeof accountId === 'string' || typeof accountId === 'number'
                    ? String(accountId)
                    : '';
            },

            normalizePendingSecurityAction(pendingAction) {
                if (!pendingAction || typeof pendingAction !== 'object') {
                    return null;
                }

                const name = String(pendingAction.action || '');

                return Object.prototype.hasOwnProperty.call(PENDING_SECURITY_ACTION_SCHEMA, name)
                    ? PENDING_SECURITY_ACTION_SCHEMA[name](pendingAction)
                    : null;
            },

            storePendingSecurityAction(pendingAction) {
                const normalized = this.normalizePendingSecurityAction(pendingAction);
                const accountId = this.pendingSecurityAccountId();

                if (!normalized || !accountId) {
                    return;
                }

                try {
                    window.sessionStorage.setItem(
                        PENDING_SECURITY_ACTION_KEY,
                        JSON.stringify({ ...normalized, accountId, at: Date.now() }),
                    );
                } catch (_) {
                    return;
                }
            },

            clearPendingSecurityAction() {
                try {
                    window.sessionStorage.removeItem(PENDING_SECURITY_ACTION_KEY);
                } catch (_) {
                    return;
                }
            },

            takePendingSecurityAction() {
                let raw = null;

                try {
                    raw = window.sessionStorage.getItem(PENDING_SECURITY_ACTION_KEY);
                    window.sessionStorage.removeItem(PENDING_SECURITY_ACTION_KEY);
                } catch (_) {
                    return null;
                }

                if (!raw) {
                    return null;
                }

                let pending = null;

                try {
                    pending = JSON.parse(raw);
                } catch (_) {
                    return null;
                }

                const accountId = this.pendingSecurityAccountId();

                if (!accountId || String(pending?.accountId ?? '') !== accountId) {
                    return null;
                }

                if (!(Date.now() - Number(pending?.at ?? 0) <= PENDING_SECURITY_ACTION_TTL_MS)) {
                    return null;
                }

                return this.normalizePendingSecurityAction(pending);
            },

            async resumePendingSecurityAction() {
                const pending = this.takePendingSecurityAction();

                if (!pending) {
                    return;
                }

                if (pending.action === 'terminateOtherSessions') {
                    this.activeSection = 'sessions';
                    await this.terminateOtherSessions();

                    return;
                }

                if (pending.action === 'revokeDevice' && Number(pending.deviceId) > 0) {
                    this.activeSection = 'sessions';
                    await this.revokeDevice(Number(pending.deviceId));

                    return;
                }

                if (pending.action === 'disconnectTelegram') {
                    this.activeSection = 'security';
                    await this.disconnectTelegram();

                    return;
                }

                if (pending.action === 'connectTelegram') {
                    this.activeSection = 'security';
                    await this.connectTelegram();

                    return;
                }

                // Requesting a code for an address the owner already typed is a
                // bounded action, so it replays once; a rejected replay leaves the
                // form open with the address and the server's reason.
                if (pending.action === 'openEmailChange') {
                    this.activeSection = 'profile';
                    this.form.newEmail = this.normalizeEmailInput(pending.email);
                    this.emailErrors = {};
                    this.codeErrors = {};
                    this.editingPendingEmail = true;
                    this.detailsModalOpen = true;
                    await this.requestEmailChange();

                    return;
                }

                // The password itself is never stored: the form re-opens empty.
                if (pending.action === 'openPasswordChange') {
                    this.activeSection = 'security';
                    this.passwordErrors = {};
                    this.openPasswordModal();

                    return;
                }

                // The six-digit code is never stored: the form re-opens empty.
                if (pending.action === 'openEmailVerify') {
                    const stillPending = this.hasPendingEmail();

                    this.activeSection = 'profile';
                    this.form.emailCode = '';
                    this.codeErrors = {};
                    this.editingPendingEmail = !stillPending;
                    this.detailsModalOpen = true;

                    if (!stillPending) {
                        this.setNotice('error', this.messages.emailSessionExpired);
                    }
                }
            },

            openTerminateOthersConfirm() {
                if (this.terminatingOthers || this.devices.others.length === 0) {
                    return;
                }

                this.terminateOthersConfirmOpen = true;
            },

            closeTerminateOthersConfirm() {
                if (this.terminatingOthers) {
                    return;
                }

                this.terminateOthersConfirmOpen = false;
            },

            async terminateOtherSessions() {
                if (this.terminatingOthers || this.devices.others.length === 0) {
                    return;
                }

                this.terminatingOthers = true;

                try {
                    const payload = await this.sendRequest(this.routes.terminateOtherSessions, 'DELETE');
                    this.applyDevices(payload.data?.devices || this.devices);
                    this.applySessionRevocation(payload.data?.revocation);
                    this.terminateOthersConfirmOpen = false;
                    this.setNotice('success', payload.message || this.messages.otherSessionsTerminated);
                } catch (error) {
                    if (this.handleRecentAuth(error, { action: 'terminateOtherSessions' })) {
                        return;
                    }

                    this.applySessionRevocation(error.data?.revocation);
                    this.terminateOthersConfirmOpen = false;
                    this.setNotice('error', error.message || this.messages.otherSessionsTerminateFailed);
                } finally {
                    this.terminatingOthers = false;
                }
            },

            applyTelegram(telegram) {
                if (!telegram || typeof telegram !== 'object') {
                    return;
                }

                this.profile = { ...this.profile, telegram: { ...telegram } };
            },

            async connectTelegram() {
                if (this.connectingTelegram || this.profile.telegram?.connected) {
                    return;
                }

                this.connectingTelegram = true;
                const popup = window.open('', '_blank');

                try {
                    const payload = await this.sendRequest(this.routes.telegramChallenge, 'POST', {}, true);
                    const deepLink = payload.data?.telegram?.deep_link || '';

                    if (!deepLink) {
                        throw new Error(this.messages.telegramConnectFailed);
                    }

                    if (popup) {
                        popup.opener = null;
                        popup.location = deepLink;
                    } else {
                        window.location.assign(deepLink);
                    }

                    this.setNotice('info', this.messages.telegramConnectOpened);
                } catch (error) {
                    if (popup) {
                        popup.close();
                    }

                    if (this.handleRecentAuth(error, { action: 'connectTelegram' })) {
                        return;
                    }

                    this.setNotice('error', error.message || this.messages.telegramConnectFailed);
                } finally {
                    this.connectingTelegram = false;
                }
            },

            openTelegramDisconnectConfirm() {
                if (this.disconnectingTelegram || !this.profile.telegram?.connected) {
                    return;
                }

                this.telegramDisconnectConfirmOpen = true;
            },

            closeTelegramDisconnectConfirm() {
                if (this.disconnectingTelegram) {
                    return;
                }

                this.telegramDisconnectConfirmOpen = false;
            },

            async disconnectTelegram() {
                if (this.disconnectingTelegram) {
                    return;
                }

                this.disconnectingTelegram = true;

                try {
                    const payload = await this.sendRequest(this.routes.telegramDisconnect, 'DELETE');
                    this.applyTelegram(payload.data?.telegram);
                    this.telegramDisconnectConfirmOpen = false;
                    this.setNotice('success', payload.message || this.messages.telegramDisconnected);
                } catch (error) {
                    if (this.handleRecentAuth(error, { action: 'disconnectTelegram' })) {
                        return;
                    }

                    this.setNotice('error', error.message || this.messages.telegramDisconnectFailed);
                } finally {
                    this.disconnectingTelegram = false;
                }
            },

            async saveDetails() {
                this.form.name = this.normalizeHumanName(this.form.name);
                this.form.username = this.normalizeUsernameInput(this.form.username);
                this.syncDetailsErrors();

                if (this.savingDetails || !this.isDetailsDirty() || this.hasDetailsClientErrors()) {
                    return;
                }

                if (this.usernameNeedsAvailabilityCheck()) {
                    await this.requestUsernameAvailability(true);

                    if (this.usernameAvailabilityState !== 'available') {
                        return;
                    }
                }

                this.savingDetails = true;
                this.detailsErrors = {};

                try {
                    const payload = await this.sendRequest(this.routes.updateProfile, 'PATCH', {
                        name: this.normalizeHumanName(this.form.name),
                        username: this.normalizeUsername(this.form.username),
                        country_id: this.form.countryId || null,
                    }, true);

                    if (payload.data?.profile) {
                        this.applyProfile(payload.data.profile);
                    } else if (payload.data?.security) {
                        this.profile = {
                            ...this.profile,
                            security: {
                                ...(this.profile.security || {}),
                                ...payload.data.security,
                            },
                        };
                        this.syncHeaderProfile();
                    }
                    this.detailsModalOpen = false;
                    this.setNotice('success', payload.message || this.messages.detailsUpdated);
                } catch (error) {
                    this.detailsErrors = error.errors || {};

                    if (this.detailsErrors.username) {
                        this.usernameAvailabilityFor = this.normalizeUsername(this.form.username);
                        this.usernameAvailabilityState = 'taken';
                        this.queueUsernameAvailability(true);
                    }

                    this.setNotice('error', error.message || this.messages.detailsFailed);
                } finally {
                    this.savingDetails = false;
                }
            },

            async updatePassword() {
                this.syncPasswordErrors();

                if (this.updatingPassword || !this.isPasswordFormDirty() || this.hasPasswordClientErrors()) {
                    return;
                }

                this.updatingPassword = true;
                this.passwordErrors = {};

                try {
                    const payload = await this.sendRequest(this.routes.updatePassword, 'PUT', {
                        current_password: this.currentPasswordRequired() ? this.form.currentPassword : null,
                        password: this.form.password,
                        password2: this.form.password2,
                    }, true);

                    this.applyProfile(payload.data?.profile || this.profile);

                    if (payload.data?.devices) {
                        this.applyDevices(payload.data.devices);
                    }

                    this.passwordModalOpen = false;
                    this.resetPasswordForm();
                    this.setNotice('success', payload.message || this.messages.passwordUpdated);
                } catch (error) {
                    if (this.handleRecentAuth(error, { action: 'openPasswordChange' })) {
                        return;
                    }

                    this.passwordErrors = error.errors || {};
                    this.setNotice('error', error.message || this.messages.passwordUpdateFailed);
                } finally {
                    this.updatingPassword = false;
                }
            },

            async deleteAccount() {
                this.syncAccountDeleteErrors();

                if (this.deletingAccount || !this.canDeleteAccount()) {
                    return;
                }

                this.deletingAccount = true;
                this.accountDeleteErrors = {};

                try {
                    const payload = await this.sendRequest(this.routes.deleteAccount, 'DELETE', {
                        current_password: this.form.accountDeletePassword,
                    }, true);

                    this.clearPendingSecurityAction();
                    window.location.assign(payload.data?.redirect_url || this.homeUrl);
                } catch (error) {
                    if (error.code === 'too_many_attempts') {
                        this.applyRetryWindow('accountDelete', error.retryAfterSeconds, error.message);
                    }

                    this.accountDeleteErrors = Object.keys(error.errors || {}).length > 0
                        ? error.errors
                        : { account: [error.message || this.messages.accountDeleteFailed] };
                    this.setNotice('error', error.message || this.messages.accountDeleteFailed);
                } finally {
                    this.deletingAccount = false;
                }
            },

            confirmAccountDeletionWithGoogle() {
                if (!this.canConfirmAccountDeletionWithGoogle()) {
                    return;
                }

                fetch(this.routes.confirmAccountDeletionWithGoogle, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                })
                    .then((response) => (response.ok ? response.json() : Promise.reject(response)))
                    .then((payload) => window.location.assign(payload.redirect))
                    .catch(() => this.setNotice('error', this.messages.accountDeleteFailed));
            },

            async requestEmailChange() {
                this.form.newEmail = this.normalizeEmailInput(this.form.newEmail);
                this.syncEmailField();

                if (this.emailCooldownActive() || this.emailRequestThrottleActive() || this.sendingEmailCode || !this.isEmailChangeDirty() || this.hasEmailClientErrors()) {
                    return;
                }

                this.sendingEmailCode = true;
                this.emailErrors = {};
                this.codeErrors = {};

                try {
                    const payload = await this.sendRequest(this.routes.requestEmailChange, 'POST', {
                        email: this.normalizeEmail(this.form.newEmail),
                    }, true);

                    this.clearRetryWindow('email');
                    this.applyEmailChangeResponse(payload);
                    this.editingPendingEmail = false;
                    this.form.emailCode = '';
                    this.codeErrors = {};
                    this.setNotice('success', payload.message || this.messages.emailCodeSent);
                } catch (error) {
                    if (this.handleRecentAuth(error, {
                        action: 'openEmailChange',
                        email: this.normalizeEmail(this.form.newEmail),
                    })) {
                        return;
                    }

                    if (error.code === 'too_many_attempts') {
                        this.applyRetryWindow('email', error.retryAfterSeconds, error.message);
                    }

                    this.emailErrors = Object.keys(error.errors || {}).length > 0
                        ? error.errors
                        : { email: [error.message || this.messages.emailChangeFailed] };
                    this.setNotice('error', error.message || this.messages.emailChangeFailed);
                } finally {
                    this.sendingEmailCode = false;
                }
            },

            async verifyEmailChange() {
                this.form.emailCode = this.normalizeVerificationCode(this.form.emailCode);
                this.syncCodeField();

                if (this.codeVerifyThrottleActive() || this.verifyingEmailCode || this.form.emailCode.length !== 6 || this.hasCodeClientErrors()) {
                    return;
                }

                this.verifyingEmailCode = true;
                this.codeErrors = {};

                try {
                    const payload = await this.sendRequest(this.routes.verifyEmailChange, 'POST', {
                        code: this.form.emailCode,
                    }, true);

                    this.clearRetryWindow('code');
                    this.applyEmailChangeResponse(payload);
                    this.setNotice('success', payload.message || this.messages.emailUpdated);
                } catch (error) {
                    if (this.handleRecentAuth(error, { action: 'openEmailVerify' })) {
                        this.form.emailCode = '';

                        return;
                    }

                    const fallbackMessage = error.message || this.messages.emailSessionExpired;
                    const pendingEmail = this.pendingEmailValue();

                    if (error.code === 'too_many_attempts') {
                        this.applyRetryWindow('code', error.retryAfterSeconds, fallbackMessage);
                    }

                    if (error.code === 'email_change_session_expired') {
                        this.profile = {
                            ...this.profile,
                            emailChange: {
                                ...(this.profile.emailChange || {}),
                                pendingEmail: null,
                            },
                        };
                        this.form.newEmail = pendingEmail;
                        this.form.emailCode = '';
                        this.editingPendingEmail = true;
                    }

                    if (error.code === 'email_unavailable') {
                        this.form.newEmail = pendingEmail;
                        this.editingPendingEmail = true;
                        this.emailErrors = { email: [fallbackMessage] };
                    } else {
                        this.codeErrors = Object.keys(error.errors || {}).length > 0
                            ? error.errors
                            : { code: [fallbackMessage] };
                    }

                    this.setNotice('error', error.message || this.messages.emailSessionExpired);
                } finally {
                    this.verifyingEmailCode = false;
                }
            },

            applyProfile(profile) {
                this.profile = profile;
                this.syncForm();
                this.syncHeaderProfile();
            },

            applyEmailChangeResponse(payload) {
                const data = payload?.data || {};

                if (data.profile) {
                    this.applyProfile(data.profile);
                    return;
                }

                const emailChange = data.email_change || data.emailChange || {};
                const pendingEmail = Object.prototype.hasOwnProperty.call(emailChange, 'pending_email')
                    ? emailChange.pending_email
                    : (Object.prototype.hasOwnProperty.call(emailChange, 'pendingEmail') ? emailChange.pendingEmail : this.profile.emailChange?.pendingEmail);
                const remainingDays = Object.prototype.hasOwnProperty.call(emailChange, 'remaining_days')
                    ? emailChange.remaining_days
                    : (Object.prototype.hasOwnProperty.call(emailChange, 'remainingDays') ? emailChange.remainingDays : this.profile.emailChange?.remainingDays);
                const expiresInSeconds = Object.prototype.hasOwnProperty.call(emailChange, 'expires_in_seconds')
                    ? emailChange.expires_in_seconds
                    : (Object.prototype.hasOwnProperty.call(emailChange, 'expiresInSeconds') ? emailChange.expiresInSeconds : this.profile.emailChange?.expiresInSeconds);
                const verifiedEmail = emailChange.email || data.email || this.profile.email;
                const nextPendingEmail = emailChange.status === 'verified' ? null : pendingEmail;

                this.profile = {
                    ...this.profile,
                    email: verifiedEmail,
                    emailChange: {
                        ...(this.profile.emailChange || {}),
                        status: emailChange.status || this.profile.emailChange?.status || null,
                        pendingEmail: nextPendingEmail || null,
                        remainingDays: Number(remainingDays || 0),
                        expiresInSeconds: expiresInSeconds ? Number(expiresInSeconds) : null,
                    },
                };
                this.syncForm();
                this.syncHeaderProfile();
            },

            syncHeaderProfile() {
                window.dispatchEvent(new CustomEvent('profile-updated', {
                    detail: {
                        profile: this.profile,
                    },
                }));
            },

            copyField(key, value) {
                if (!value) return;
                const write = navigator.clipboard && window.isSecureContext
                    ? navigator.clipboard.writeText(value)
                    : new Promise((resolve, reject) => {
                        const ta = document.createElement('textarea');
                        ta.value = value;
                        ta.readOnly = true;
                        Object.assign(ta.style, { position: 'fixed', top: '-1000px', left: '-1000px', opacity: '0' });
                        document.body.appendChild(ta);
                        ta.focus();
                        ta.select();
                        try { document.execCommand('copy') ? resolve() : reject(); } catch (e) { reject(e); }
                        finally { document.body.removeChild(ta); }
                    });
                write.then(() => {
                    clearTimeout(this.copiedTimer);
                    this.copiedField = key;
                    this.copiedTimer = setTimeout(() => { this.copiedField = null; }, 2000);
                });
            },

            emailCooldownActive() {
                return Number(this.profile.emailChange?.remainingDays || 0) > 0;
            },

            hasPendingEmail() {
                return Boolean(this.profile.emailChange?.pendingEmail);
            },

            pendingEmailValue() {
                return this.normalizeEmail(this.profile.emailChange?.pendingEmail || '');
            },

            showEmailRequestForm() {
                return this.canRequestEmailChange()
                    && (!this.hasPendingEmail() || this.editingPendingEmail);
            },

            showEmailVerifyForm() {
                return this.hasPendingEmail() && !this.editingPendingEmail;
            },

            openEmailChangeEditor() {
                if (!this.hasPendingEmail() || this.emailCooldownActive()) {
                    return;
                }

                this.form.newEmail = this.pendingEmailValue();
                this.emailErrors = {};
                this.codeErrors = {};
                this.editingPendingEmail = true;

                this.$nextTick(() => this.$refs.newEmailInput?.focus());
            },

            cancelEmailChangeEditor() {
                if (!this.hasPendingEmail()) {
                    return;
                }

                this.form.newEmail = this.pendingEmailValue();
                this.emailErrors = {};
                this.codeErrors = {};
                this.editingPendingEmail = false;
            },

            async resendEmailCode() {
                if (!this.hasPendingEmail() || this.sendingEmailCode || this.emailCooldownActive()) {
                    return;
                }

                this.form.newEmail = this.pendingEmailValue();
                await this.requestEmailChange();
            },

            emailRequestButtonLabel() {
                if (!this.hasPendingEmail()) {
                    return this.messages.sendCode;
                }

                return this.normalizeEmail(this.form.newEmail) === this.pendingEmailValue()
                    ? this.messages.resendCode
                    : this.messages.changeEmail;
            },

            canRequestEmailChange() {
                return !this.emailCooldownActive() && !this.emailRequestThrottleActive();
            },

            emailRequestThrottleActive() {
                return Number(this.emailRetryUntil || 0) > Date.now();
            },

            codeVerifyThrottleActive() {
                return Number(this.codeRetryUntil || 0) > Date.now();
            },

            currentPasswordRequired() {
                return Boolean(this.profile.security?.requiresCurrentPassword ?? true);
            },

            accountDeleteMethod() {
                return this.profile.security?.accountDeletionMethod === 'google' ? 'google' : 'password';
            },

            accountDeleteUsesGoogle() {
                return this.accountDeleteMethod() === 'google';
            },

            accountDeleteUsesPassword() {
                return !this.accountDeleteUsesGoogle();
            },

            isPasswordFormDirty() {
                return this.form.currentPassword !== ''
                    || this.form.password !== ''
                    || this.form.password2 !== '';
            },

            hasPasswordClientErrors() {
                return Boolean(
                    this.currentPasswordErrorValue()
                    || this.passwordErrorValue()
                    || this.passwordConfirmErrorValue()
                );
            },

            canUpdatePassword() {
                return !this.updatingPassword
                    && this.isPasswordFormDirty()
                    && !this.hasPasswordClientErrors();
            },

            accountDeleteRequestThrottleActive() {
                return Number(this.accountDeleteRetryUntil || 0) > Date.now();
            },

            hasAccountDeleteClientErrors() {
                return Boolean(this.accountDeletePasswordErrorValue());
            },

            canDeleteAccount() {
                return !this.deletingAccount
                    && this.accountDeleteUsesPassword()
                    && !this.accountDeleteRequestThrottleActive()
                    && String(this.form.accountDeletePassword || '') !== ''
                    && !this.hasAccountDeleteClientErrors();
            },

            canConfirmAccountDeletionWithGoogle() {
                return this.accountDeleteUsesGoogle() && !this.deletingAccount;
            },

            usernameNeedsAvailabilityCheck() {
                const username = this.normalizeUsername(this.form.username);
                const current = this.normalizeUsername(this.profile.username);

                return username !== ''
                    && username !== current
                    && this.usernameErrorValue() === '';
            },

            queueUsernameAvailability(immediate = false) {
                if (this.usernameAvailabilityTimer) {
                    window.clearTimeout(this.usernameAvailabilityTimer);
                    this.usernameAvailabilityTimer = null;
                }

                if (!this.usernameNeedsAvailabilityCheck()) {
                    this.resetUsernameAvailability();
                    return;
                }

                if (immediate) {
                    this.requestUsernameAvailability();
                    return;
                }

                this.usernameAvailabilityTimer = window.setTimeout(() => {
                    this.requestUsernameAvailability();
                }, 500);
            },

            async requestUsernameAvailability(force = false) {
                const username = this.normalizeUsername(this.form.username);

                if (!this.usernameNeedsAvailabilityCheck()) {
                    this.resetUsernameAvailability();
                    return;
                }

                if (!force && Object.prototype.hasOwnProperty.call(this.usernameAvailabilityCache, username)) {
                    const cached = this.usernameAvailabilityCache[username];
                    this.applyUsernameAvailability(username, cached);
                    return;
                }

                if (this.usernameAvailabilityAbort?.abort) {
                    this.usernameAvailabilityAbort.abort();
                }

                const requestId = ++this.usernameAvailabilityRequestId;
                this.usernameAvailabilityState = 'checking';
                this.usernameAvailabilityFor = username;
                this.usernameAvailabilitySuggestions = [];
                this.usernameAvailabilityMessage = '';
                this.usernameAvailabilityAbort = typeof AbortController === 'function'
                    ? new AbortController()
                    : null;

                const headers = {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': this.csrfToken,
                    'X-Locale': this.locale,
                    'X-Requested-With': 'XMLHttpRequest',
                };

                try {
                    const response = await fetch(this.routes.usernameAvailability, {
                        method: 'POST',
                        credentials: 'same-origin',
                        body: JSON.stringify({ username }),
                        headers,
                        signal: this.usernameAvailabilityAbort?.signal,
                    });
                    const payload = await response.json().catch(() => ({}));

                    if (requestId !== this.usernameAvailabilityRequestId || this.normalizeUsername(this.form.username) !== username) {
                        return;
                    }

                    if (!response.ok) {
                        this.usernameAvailabilityState = 'error';
                        this.usernameAvailabilityMessage = payload?.message || this.messages.usernameCheckFailed;
                        this.usernameAvailabilitySuggestions = [];
                        return;
                    }

                    const available = Boolean(payload?.data?.available);
                    const reason = ['taken', 'reserved'].includes(payload?.data?.reason)
                        ? payload.data.reason
                        : (available ? 'available' : 'taken');
                    const suggestions = Array.isArray(payload?.data?.suggestions)
                        ? payload.data.suggestions
                            .map((item) => this.normalizeUsername(item))
                            .filter((item, index, items) => item !== '' && items.indexOf(item) === index)
                            .slice(0, 3)
                        : [];

                    this.usernameAvailabilityCache[username] = {
                        available,
                        reason,
                        suggestions,
                    };
                    this.applyUsernameAvailability(username, this.usernameAvailabilityCache[username]);
                } catch (error) {
                    if (error?.name === 'AbortError') {
                        return;
                    }

                    this.usernameAvailabilityState = 'error';
                    this.usernameAvailabilityMessage = this.messages.usernameCheckFailed;
                    this.usernameAvailabilitySuggestions = [];
                } finally {
                    if (requestId === this.usernameAvailabilityRequestId) {
                        this.usernameAvailabilityAbort = null;
                    }
                }
            },

            usernameStatusText() {
                if (!this.usernameNeedsAvailabilityCheck() || this.normalizeUsername(this.form.username) !== this.usernameAvailabilityFor) {
                    return '';
                }

                return {
                    checking: this.messages.usernameChecking,
                    available: this.messages.usernameAvailable,
                    reserved: this.messages.usernameReserved,
                    taken: this.messages.usernameTaken,
                    error: this.usernameAvailabilityMessage || this.messages.usernameCheckFailed,
                }[this.usernameAvailabilityState] || '';
            },

            usernameStatusClass() {
                return {
                    checking: 'text-gray-500 dark:text-gray-400',
                    available: 'text-green-600 dark:text-green-400',
                    reserved: 'text-red-600 dark:text-red-400',
                    taken: 'text-red-600 dark:text-red-400',
                    error: 'text-red-600 dark:text-red-400',
                }[this.usernameAvailabilityState] || 'text-gray-500 dark:text-gray-400';
            },

            usernameHasBlockingState() {
                return this.usernameNeedsAvailabilityCheck()
                    && this.normalizeUsername(this.form.username) === this.usernameAvailabilityFor
                    && ['taken', 'reserved', 'error'].includes(this.usernameAvailabilityState);
            },

            usernameInputClass() {
                if (this.detailsErrors.username || this.usernameHasBlockingState()) {
                    return 'border-red-300 focus:border-red-500 dark:border-red-500/60';
                }

                if (
                    this.usernameNeedsAvailabilityCheck()
                    && this.normalizeUsername(this.form.username) === this.usernameAvailabilityFor
                ) {
                    if (this.usernameAvailabilityState === 'available') {
                        return 'border-green-300 focus:border-green-500 dark:border-green-500/60';
                    }

                    if (this.usernameAvailabilityState === 'checking') {
                        return 'border-brand-300 focus:border-brand-500 dark:border-brand-500/60';
                    }
                }

                return 'border-gray-300 focus:border-brand-500 dark:border-gray-700';
            },

            usernameSuggestionsVisible() {
                return ['taken', 'reserved'].includes(this.usernameAvailabilityState)
                    && this.usernameNeedsAvailabilityCheck()
                    && this.normalizeUsername(this.form.username) === this.usernameAvailabilityFor
                    && this.usernameAvailabilitySuggestions.length > 0;
            },

            applyUsernameAvailability(username, result = {}) {
                this.usernameAvailabilityFor = username;
                this.usernameAvailabilityState = result.available
                    ? 'available'
                    : (['taken', 'reserved'].includes(result.reason) ? result.reason : 'taken');
                this.usernameAvailabilitySuggestions = result.available
                    ? []
                    : (Array.isArray(result.suggestions) ? result.suggestions.slice(0, 3) : []);
                this.usernameAvailabilityMessage = result.available ? '' : (result.message || '');
            },

            applyUsernameSuggestion(suggestion) {
                const username = this.normalizeUsernameInput(suggestion);

                if (username === '') {
                    return;
                }

                this.form.username = username;
                delete this.usernameAvailabilityCache[username];
                this.usernameAvailabilityFor = username;
                this.usernameAvailabilityState = 'checking';
                this.usernameAvailabilitySuggestions = [];
                this.usernameAvailabilityMessage = '';
                this.syncDetailsField('username');
                this.$nextTick(() => {
                    this.$refs.usernameInput?.focus();
                    this.queueUsernameAvailability(true);
                });
            },

            canSaveDetails() {
                return !this.savingDetails
                    && this.isDetailsDirty()
                    && !this.hasDetailsClientErrors()
                    && !(
                        this.usernameNeedsAvailabilityCheck()
                        && ['checking', 'taken', 'reserved', 'error'].includes(this.usernameAvailabilityState)
                        && this.normalizeUsername(this.form.username) === this.usernameAvailabilityFor
                    );
            },

            canRequestEmailCode() {
                return !this.sendingEmailCode
                    && this.isEmailChangeDirty()
                    && this.canRequestEmailChange()
                    && !this.hasEmailClientErrors();
            },

            canVerifyEmailCode() {
                return !this.verifyingEmailCode
                    && !this.codeVerifyThrottleActive()
                    && this.normalizeVerificationCode(this.form.emailCode).length === 6
                    && !this.hasCodeClientErrors();
            },

            hasDetailsClientErrors() {
                return Boolean(this.nameErrorValue() || this.usernameErrorValue() || this.countryErrorValue());
            },

            currentPasswordErrorValue() {
                if (!this.currentPasswordRequired()) {
                    return '';
                }

                if (this.form.currentPassword === '') {
                    return this.messages.currentPasswordRequired;
                }

                return '';
            },

            passwordErrorValue() {
                const password = String(this.form.password || '');
                const currentPassword = String(this.form.currentPassword || '');

                if (password === '') {
                    return this.messages.passwordRequired;
                }

                if (password.length < 8) {
                    return this.messages.passwordMin;
                }

                if (!/[A-Za-z]/.test(password)) {
                    return this.messages.passwordLetter;
                }

                if (!/[0-9]/.test(password)) {
                    return this.messages.passwordNumber;
                }

                if (currentPassword !== '' && password === currentPassword) {
                    return this.messages.passwordDifferent;
                }

                return '';
            },

            passwordConfirmErrorValue() {
                const password2 = String(this.form.password2 || '');

                if (password2 === '') {
                    return this.messages.password2Required;
                }

                if (password2 !== String(this.form.password || '')) {
                    return this.messages.password2Match;
                }

                return '';
            },

            accountDeletePasswordErrorValue() {
                if (this.accountDeleteUsesGoogle()) {
                    return '';
                }

                if (String(this.form.accountDeletePassword || '') === '') {
                    return this.messages.accountDeletePasswordRequired;
                }

                return '';
            },

            hasEmailClientErrors() {
                return Boolean(this.emailErrorValue());
            },

            hasCodeClientErrors() {
                return Boolean(this.codeErrorValue());
            },

            nameErrorValue() {
                const name = this.normalizeHumanName(this.form.name);

                if (name === '') {
                    return this.messages.nameRequired;
                }

                if (name.length > 120) {
                    return this.messages.nameMax;
                }

                return '';
            },

            usernameErrorValue() {
                const username = this.normalizeUsername(this.form.username);

                if (username === '') {
                    return this.messages.usernameRequired;
                }

                if (username.length < this.usernameMinLength) {
                    return this.messages.usernameMin;
                }

                if (username.length > this.usernameMaxLength) {
                    return this.messages.usernameMax;
                }

                if (!/^(?![0-9])[A-Za-z0-9_]+$/.test(username)) {
                    return this.messages.usernameFormat;
                }

                return '';
            },

            countryErrorValue() {
                const countryId = String(this.form.countryId || '');

                if (countryId !== '' && !this.selectedCountry()) {
                    return this.messages.countryInvalid;
                }

                return '';
            },

            emailErrorValue() {
                const email = this.normalizeEmail(this.form.newEmail);

                if (email === '') {
                    return '';
                }

                if (email.length > 191) {
                    return this.messages.emailMax;
                }

                if (!this.isValidEmailFormat(email)) {
                    return this.messages.emailInvalid;
                }

                if (email === this.normalizeEmail(this.profile.email)) {
                    return this.messages.emailSameAsCurrent;
                }

                return '';
            },

            codeErrorValue() {
                const code = this.normalizeVerificationCode(this.form.emailCode);

                if (code === '') {
                    return '';
                }

                if (!/^\d{6}$/.test(code)) {
                    return this.messages.emailCodeDigits;
                }

                return '';
            },

            isDetailsDirty() {
                const currentCountryId = this.profile.country?.id ? String(this.profile.country.id) : '';

                return this.normalizeHumanName(this.form.name) !== this.normalizeHumanName(this.profile.name) ||
                    this.normalizeUsername(this.form.username) !== this.normalizeUsername(this.profile.username) ||
                    String(this.form.countryId || '') !== currentCountryId;
            },

            isEmailChangeDirty() {
                const email = this.normalizeEmail(this.form.newEmail);

                return email !== '' && email !== this.normalizeEmail(this.profile.email);
            },

            normalizeText(value) {
                return String(value || '').trim();
            },

            normalizeHumanName(value) {
                return this.normalizeText(value).replace(/\s+/g, ' ');
            },

            normalizeUsername(value) {
                return this.normalizeText(value)
                    .normalize('NFKD')
                    .replace(/[\u0300-\u036f]/g, '')
                    .toLowerCase()
                    .replace(/['`\u2018\u2019\u02BB\u02BC\u02B9]+/g, '')
                    .replace(/[^a-z0-9_]+/g, '_')
                    .replace(/_+/g, '_')
                    .replace(/^_+|_+$/g, '');
            },

            normalizeUsernameInput(value) {
                return this.limitValue(this.normalizeUsername(value), this.usernameMaxLength);
            },

            normalizeEmail(value) {
                return this.normalizeText(value).toLowerCase();
            },

            normalizeEmailInput(value) {
                return this.limitValue(this.normalizeEmail(value), 191);
            },

            normalizeVerificationCode(value) {
                return String(value || '').replace(/\D+/g, '').slice(0, 6);
            },

            isValidEmailFormat(value) {
                return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(value || ''));
            },

            limitValue(value, max) {
                return String(value || '').slice(0, Number(max || 0) || undefined);
            },

            replaceDays(text, value) {
                return String(text).replace('__days__', value ?? 0);
            },

            replacePlaceholder(text, token, value) {
                return String(text || '').replace(String(token || ''), String(value || ''));
            },

            async sendRequest(url, method, body = null, json = false) {
                const headers = {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': this.csrfToken,
                    'X-Locale': this.locale,
                    'X-Requested-With': 'XMLHttpRequest',
                };

                let payloadBody = body;

                if (json) {
                    headers['Content-Type'] = 'application/json';
                    payloadBody = JSON.stringify(body || {});
                }

                const { response, payload } = window.edugamesRequestJson
                    ? await window.edugamesRequestJson(url, {
                        method,
                        body: payloadBody,
                        headers,
                    })
                    : await (async () => {
                        const response = await fetch(url, {
                            method,
                            body: payloadBody,
                            credentials: 'same-origin',
                            headers,
                        });

                        return {
                            response,
                            payload: await response.json().catch(() => ({})),
                        };
                    })();

                if (!response.ok) {
                    const firstError = window.edugamesFirstPayloadError
                        ? window.edugamesFirstPayloadError(payload)
                        : (payload.errors ? Object.values(payload.errors).flat()[0] : null);
                    const normalizedErrors = window.edugamesNormalizePayloadErrors
                        ? window.edugamesNormalizePayloadErrors(payload.errors)
                        : payload.errors || {};
                    const retryAfter = Number.parseFloat(
                        payload?.retry_after ?? response.headers?.get('Retry-After') ?? ''
                    );
                    const firstErrorMessage = firstError && typeof firstError === 'object'
                        ? firstError.message
                        : firstError;

                    const error = new Error(firstErrorMessage || payload.message || 'Request failed.');
                    error.status = Number(response.status || 0);
                    error.code = payload.code || null;
                    error.messageKey = payload.message_key || null;
                    error.errors = normalizedErrors;
                    error.data = payload.data || null;
                    error.retryAfterSeconds = Number.isFinite(retryAfter) && retryAfter > 0 ? retryAfter : null;
                    throw error;
                }

                return payload;
            },

            setNotice(type, message) {
                this.notify(type, message);
            },

            setAvatarNotice(type, message) {
                this.notify(type, message);
            },

            clearAvatarNotice() {
                this.avatarNoticeType = 'success';
                this.avatarNotice = '';
            },

            notify(type, message) {
                window.dispatchEvent(new CustomEvent('toast', {
                    detail: {
                        type: type === 'error' ? 'danger' : type,
                        message,
                    },
                }));
            },

            clamp(value, min, max) {
                return Math.min(Math.max(value, min), max);
            },
        });


