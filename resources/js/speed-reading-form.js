const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

const requestJson = async (url, options = {}) => {
    let response;

    try {
        response = await fetch(url, {
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken(),
            },
            credentials: 'same-origin',
            ...options,
        });
    } catch (error) {
        // A dropped connection rejects the call; the page states it in its own words
        // instead of leaving the button disabled under a waiting sentence.
        return { ok: false, status: 0, payload: null };
    }

    let payload = null;

    try {
        payload = await response.json();
    } catch (error) {
        payload = null;
    }

    return { ok: response.ok, status: response.status, payload };
};

window.speedReadingForm = (config = {}) => ({
    topic: '',
    wordCount: 120,
    busy: false,
    submitting: false,
    message: '',
    deleteOpen: false,
    titleLength: Number(config.titleLength) || 0,
    bodyText: typeof config.bodyText === 'string' ? config.bodyText : '',
    visibility: config.visibility === 'public' ? 'public' : 'private',
    language: typeof config.language === 'string' ? config.language : 'uz',

    init() {
        window.addEventListener('pageshow', (event) => {
            if (event.persisted) {
                this.submitting = false;
            }
        });
        this.$nextTick(() => {
            window.typedPage?.keepTypedPage({
                root: this.$root,
                read: () => this.typedState(),
                write: (state) => this.writeTypedState(state),
                essence: ({ remove_cover_image: _, ...state }) => state,
                sending: () => this.submitting,
            });
            void window.builderErrorReveal?.revealBuilderError({
                resolveAnchor: () => this.$root.querySelector('[data-builder-summary]'),
            }, { win: window });
        });
    },

    typedControls() {
        const form = this.$root.querySelector('[name="revision"]').form;

        return Array.from(form.elements).filter((control) => control.name
            && control.type !== 'file'
            && !['_token', '_method', 'revision'].includes(control.name)
            && !(control.type === 'hidden' && control.name === 'syllable_split'));
    },

    typedState() {
        return Object.fromEntries(this.typedControls().map((control) => [control.name, control.type === 'checkbox' ? control.checked : control.value]));
    },

    writeTypedState(state) {
        this.typedControls().filter((control) => control.name in state).forEach((control) => {
            if (control.type === 'checkbox') {
                control.checked = state[control.name];
            } else {
                control.value = state[control.name];
            }

            control.dispatchEvent(new Event('input', { bubbles: true }));
            control.dispatchEvent(new Event('change', { bubbles: true }));
        });
    },

    holdRepeatedSubmit(event) {
        if (this.submitting) {
            event.preventDefault();

            return;
        }

        this.submitting = true;
    },

    bodyWordCount() {
        return this.bodyText.trim() === '' ? 0 : this.bodyText.trim().split(/\s+/u).length;
    },

    wordCountLabel(template) {
        return String(template).replace(':count', String(this.bodyWordCount()));
    },

    async generate() {
        if (this.busy || this.topic.trim() === '') {
            return;
        }

        this.busy = true;
        this.message = config.messages.waiting;

        const started = await requestJson(config.generateUrl, {
            method: 'POST',
            body: JSON.stringify({
                topic: this.topic.trim(),
                language: this.$refs.language?.value || '',
                grade_label: this.$refs.grade?.selectedOptions?.[0]?.value
                    ? this.$refs.grade.selectedOptions[0].textContent.trim()
                    : '',
                word_count: this.wordCount,
            }),
        });

        if (!started.ok || !started.payload?.data?.attempt_id) {
            this.busy = false;
            this.message = started.payload?.data?.message || started.payload?.message || config.messages.failed;

            return;
        }

        await this.poll(started.payload.data);
    },

    async poll(accepted) {
        const statusUrl = config.attemptStatusUrlTemplate.replace('__ATTEMPT__', accepted.attempt_id);
        const interval = Math.max(1000, Number(accepted.poll_interval_ms) || 3000);
        const deadline = Date.now() + (Number(accepted.max_wait_ms) || 400000);

        while (Date.now() < deadline) {
            await new Promise((resolve) => window.setTimeout(resolve, interval));

            const { ok, payload } = await requestJson(statusUrl);

            if (!ok) {
                continue;
            }

            const status = payload?.data?.status || payload?.status;

            const passage = payload?.passage || payload?.data?.passage;
            const editUrl = payload?.edit_url || payload?.data?.edit_url;

            if (status === 'completed' && passage) {
                this.busy = false;
                this.message = config.messages.done;

                if (editUrl) {
                    window.location.assign(editUrl);

                    return;
                }

                this.applyPassage(passage);

                return;
            }

            if (status && status !== 'queued' && status !== 'running') {
                this.busy = false;
                this.message = payload?.message || payload?.data?.message || config.messages.failed;

                return;
            }
        }

        this.busy = false;
        this.message = accepted.timeout_message || config.messages.failed;
    },

    // The counters beside the two fields read Alpine state, so a value written
    // straight onto the element would leave them showing the figures of the text
    // the generator replaced.
    applyPassage(passage) {
        if (this.$refs.title && !this.$refs.title.value) {
            this.$refs.title.value = passage.title || '';
            this.titleLength = this.$refs.title.value.length;
        }

        if (this.$refs.body) {
            this.$refs.body.value = passage.body || '';
            this.bodyText = this.$refs.body.value;
        }

        if (this.$refs.grade && !this.$refs.grade.value && passage.grade_label) {
            const option = Array.from(this.$refs.grade.options)
                .find((candidate) => candidate.textContent.trim() === String(passage.grade_label).trim());

            if (option) {
                this.$refs.grade.value = option.value;
            }
        }
    },
});
