import '../css/speed-reading.css';

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

const postJson = async (url, body) => {
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
        },
        credentials: 'same-origin',
        body: JSON.stringify(body || {}),
    });

    let payload = null;

    try {
        payload = await response.json();
    } catch (error) {
        payload = null;
    }

    return { ok: response.ok, status: response.status, payload };
};

window.speedReadingBoard = (config = {}) => ({
    running: false,
    starting: false,
    saving: false,
    errorArmed: false,
    elapsed: 0,
    playToken: '',
    marks: {},
    result: null,
    message: '',
    exitOpen: false,
    ticker: 0,

    init() {
        this.errorArmed = false;
    },

    get markedCount() {
        return Object.keys(this.marks).length;
    },

    get errorCount() {
        return Object.values(this.marks).filter((mark) => mark.state === 'error').length;
    },

    get elapsedLabel() {
        const minutes = Math.floor(this.elapsed / 60);
        const seconds = this.elapsed % 60;

        return `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
    },

    stateOf(index) {
        return this.marks[index]?.state || '';
    },

    markLabel(index, word) {
        const state = this.stateOf(index);

        return state === '' ? word : `${word} — ${config.messages[state]}`;
    },

    async start() {
        if (this.starting || this.running) {
            return;
        }

        this.starting = true;
        this.message = '';
        const { ok, payload } = await postJson(config.startUrl);
        this.starting = false;

        if (!ok || !payload?.data?.play_token) {
            this.message = config.messages.saveFailed;

            return;
        }

        this.playToken = payload.data.play_token;
        this.marks = {};
        this.result = null;
        this.errorArmed = false;
        this.elapsed = 0;
        this.running = true;
        this.ticker = window.setInterval(() => {
            this.elapsed += 1;
        }, 1000);
    },

    mark(index) {
        if (!this.running) {
            return;
        }

        this.marks[index] = { index, state: this.errorArmed ? 'error' : 'correct' };
        this.errorArmed = false;
    },

    armError() {
        this.errorArmed = !this.errorArmed;
    },

    stopTicker() {
        if (this.ticker) {
            window.clearInterval(this.ticker);
            this.ticker = 0;
        }
    },

    async finish() {
        if (!this.running || this.saving) {
            return;
        }

        this.stopTicker();
        this.running = false;
        this.saving = true;
        this.message = '';

        const { ok, status, payload } = await postJson(config.submitUrl, {
            play_token: this.playToken,
            marks: Object.values(this.marks),
        });

        this.saving = false;
        this.playToken = '';

        if (!ok || typeof payload?.data?.wcpm !== 'number') {
            this.message = status === 401 ? config.messages.signInToSave : config.messages.saveFailed;

            return;
        }

        this.result = payload.data;
    },

    restart() {
        this.stopTicker();
        this.running = false;
        this.saving = false;
        this.errorArmed = false;
        this.elapsed = 0;
        this.marks = {};
        this.result = null;
        this.message = '';
        this.playToken = '';
    },

    requestExit() {
        this.exitOpen = true;
    },

    cancelExit() {
        this.exitOpen = false;
    },

    confirmExit() {
        this.stopTicker();
        window.location.assign(config.hubUrl);
    },

    destroy() {
        this.stopTicker();
    },
});
