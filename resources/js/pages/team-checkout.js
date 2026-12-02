const GEO_ENDPOINT_FALLBACK = '/api/v1/geo/regions';

const positiveIntOrNull = (value) => {
    const parsed = Number.parseInt(value, 10);

    return Number.isInteger(parsed) && parsed > 0 ? parsed : null;
};

const normalizePayloadErrors = (errors) => {
    if (typeof window.edugamesNormalizePayloadErrors === 'function') {
        return window.edugamesNormalizePayloadErrors(errors);
    }

    if (!errors || typeof errors !== 'object') {
        return {};
    }

    return Object.fromEntries(Object.entries(errors).map(([field, messages]) => [
        field,
        (Array.isArray(messages) ? messages : [messages])
            .filter((message) => typeof message === 'string' && message.trim() !== ''),
    ]));
};

const firstPayloadError = (payload) => {
    if (typeof window.edugamesFirstPayloadError === 'function') {
        return window.edugamesFirstPayloadError(payload);
    }

    const first = Object.values(payload?.errors || {}).flat()[0];

    return typeof first === 'string' ? first : (first?.message ?? null);
};

const requestJson = async (url, options) => {
    if (typeof window.edugamesRequestJson === 'function') {
        return window.edugamesRequestJson(url, options);
    }

    const response = await fetch(url, { credentials: 'same-origin', ...options });

    return {
        response,
        payload: await response.json().catch(() => ({})),
        csrfMismatch: false,
    };
};

const fetchGeoCollection = async (url, key) => {
    const response = await fetch(url, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
    });

    if (!response.ok) {
        return [];
    }

    const payload = await response.json().catch(() => ({}));

    return Array.isArray(payload?.data?.[key]) ? payload.data[key] : [];
};

window.organizationForm = (config = {}) => ({
    alpineActive: true,
    countryId: positiveIntOrNull(config.countryId),
    regionId: positiveIntOrNull(config.regionId),
    districtId: positiveIntOrNull(config.districtId),
    referenceCountryIds: Array.isArray(config.referenceCountryIds)
        ? config.referenceCountryIds.map((id) => Number(id))
        : [],
    geoUrl: typeof config.geoUrl === 'string' && config.geoUrl !== '' ? config.geoUrl : GEO_ENDPOINT_FALLBACK,
    anchors: config.anchors && typeof config.anchors === 'object' ? config.anchors : {},
    messages: config.messages && typeof config.messages === 'object' ? config.messages : {},
    csrfToken: document.querySelector('meta[name="csrf-token"]')?.content ?? '',
    regions: [],
    districts: [],
    loadingDistricts: false,
    errors: normalizePayloadErrors(config.errors),
    submitting: false,
    redirecting: false,
    sent: config.sent === true,

    get usesReference() {
        return this.countryId !== null && this.referenceCountryIds.includes(this.countryId);
    },

    get errorItems() {
        return Object.entries(this.errors).flatMap(([field, messages]) => (Array.isArray(messages) ? messages : [])
            .map((message, index) => ({
                key: `${field}:${index}`,
                anchor: typeof this.anchors[field] === 'string' ? this.anchors[field] : '',
                message,
            })));
    },

    get hasErrors() {
        return this.errorItems.length > 0;
    },

    init() {
        if (!this.usesReference) {
            return;
        }

        this.loadRegions();

        if (this.regionId) {
            this.loadDistricts();
        }
    },

    fieldError(field) {
        const messages = this.errors?.[field];

        return Array.isArray(messages) && messages.length > 0 ? messages[0] : '';
    },

    fieldClass(field) {
        const invalid = this.fieldError(field) !== '';

        return {
            'border-error-300': invalid,
            'focus:border-error-500': invalid,
            'focus:ring-error-500/30': invalid,
            'dark:border-error-500/50': invalid,
            'border-gray-300': !invalid,
            'focus:border-brand-500': !invalid,
            'focus:ring-brand-500/30': !invalid,
            'dark:border-gray-700': !invalid,
        };
    },

    fieldErrorClass(field) {
        const invalid = this.fieldError(field) !== '';

        return { flex: invalid, hidden: !invalid };
    },

    clearFieldError(field) {
        const key = typeof field === 'string' ? field : '';

        if (key === '' || !Array.isArray(this.errors[key])) {
            return;
        }

        this.errors = Object.fromEntries(Object.entries(this.errors).filter(([name]) => name !== key));
    },

    async loadRegions() {
        this.regions = await fetchGeoCollection(`${this.geoUrl}?country=UZ`, 'regions');
    },

    onRegionChange() {
        this.districtId = null;
        this.districts = [];
        this.clearFieldError('region_id');
        this.loadDistricts();
    },

    async loadDistricts() {
        if (!this.regionId) {
            return;
        }

        this.loadingDistricts = true;

        try {
            this.districts = await fetchGeoCollection(`${this.geoUrl}/${this.regionId}/districts`, 'districts');
        } finally {
            this.loadingDistricts = false;
        }
    },

    focusAnchor(anchor) {
        this.reveal(typeof anchor === 'string' && anchor !== '' ? document.getElementById(anchor) : null);
    },

    focusSummary() {
        this.reveal(this.$refs.errorSummary || null);
    },

    reveal(target) {
        if (!target) {
            return;
        }

        target.focus({ preventScroll: true });
        target.scrollIntoView({ block: 'center', behavior: 'smooth' });
    },

    async submit(event) {
        const form = event?.target;

        if (!(form instanceof HTMLFormElement) || this.submitting) {
            return;
        }

        this.submitting = true;

        try {
            const { response, payload, csrfMismatch } = await requestJson(form.action, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': this.csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Locale': document.documentElement.lang || '',
                },
                body: new FormData(form),
            });

            if (csrfMismatch) {
                this.redirecting = true;

                return;
            }

            if (!response.ok) {
                this.errors = normalizePayloadErrors(payload?.errors);
                this.notify(firstPayloadError(payload) || payload?.message || this.messages.error);
                this.$nextTick(() => this.focusSummary());

                return;
            }

            this.errors = {};

            const redirect = typeof payload?.redirect === 'string' ? payload.redirect.trim() : '';

            if (redirect !== '') {
                this.redirecting = true;
                window.location.assign(redirect);

                return;
            }

            this.sent = true;
            window.scrollTo({ top: 0, behavior: 'smooth' });
            this.$nextTick(() => this.$refs.successPanel?.focus());
        } catch {
            this.notify(this.messages.error);
        } finally {
            if (!this.redirecting) {
                this.submitting = false;
            }
        }
    },

    notify(message) {
        if (typeof message !== 'string' || message.trim() === '') {
            return;
        }

        window.dispatchEvent(new CustomEvent('toast', {
            detail: { type: 'danger', message },
        }));
    },
});
