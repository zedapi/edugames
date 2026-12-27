const FADE_MS = 400;
const STEP_MS = 40;
const MESSAGE_MS = 4000;
const PRESS_GAP_MS = 250;

export function startHomeSound(root, {
    doc = document,
    win = window,
    createAudio = (source) => new Audio(source),
} = {}) {
    const button = root.querySelector('button');
    const status = root.querySelector('[data-home-sound-status]');
    let audio = null;
    let wanted = false;
    let state = 'off';
    let turn = 0;
    let fade = null;
    let notice = null;
    let pressedAt = -PRESS_GAP_MS;

    const show = (next) => {
        state = next;
        button.dataset.state = next;
        button.setAttribute('aria-pressed', String(next !== 'off'));
        button.title = next === 'off' ? button.dataset.titlePlay : button.dataset.titleStop;

        if (next === 'loading') {
            button.setAttribute('aria-busy', 'true');
        } else {
            button.removeAttribute('aria-busy');
        }
    };

    const say = (message) => {
        clearTimeout(notice);
        status.textContent = message;

        if (message !== '') {
            notice = setTimeout(() => say(''), MESSAGE_MS);
        }
    };

    const stopFade = () => {
        clearInterval(fade);
        fade = null;
    };

    const fadeTo = (target, done = () => {}) => {
        stopFade();

        let left = FADE_MS / STEP_MS;
        const step = (target - audio.volume) / left;

        fade = setInterval(() => {
            left -= 1;
            audio.volume = left > 0 ? Math.min(1, Math.max(0, audio.volume + step)) : target;

            if (left > 0) {
                return;
            }

            stopFade();
            done();
        }, STEP_MS);
    };

    const hush = () => {
        turn += 1;
        stopFade();
        audio?.pause();
    };

    const fail = () => {
        wanted = false;
        hush();

        if (audio?.error) {
            audio = null;
        }

        show('off');
        say(button.dataset.failed);
    };

    const create = () => {
        const made = createAudio(root.dataset.src);

        made.loop = true;
        made.volume = 0;
        made.addEventListener('error', () => {
            if (made !== audio) {
                return;
            }

            if (wanted) {
                fail();
            } else {
                audio = null;
            }
        });
        made.addEventListener('pause', () => {
            if (made === audio && wanted && state === 'on' && made.paused && !doc.hidden) {
                wanted = false;
                hush();
                show('off');
            }
        });
        made.addEventListener('play', () => {
            if (made === audio && !wanted && fade === null && !made.paused) {
                wanted = true;
                made.volume = 1;
                show('on');
            }
        });

        return made;
    };

    const begin = () => {
        if (audio === null) {
            audio = create();
        } else if (audio.paused) {
            audio.volume = 0;
        }

        turn += 1;
        stopFade();

        const mine = turn;

        Promise.resolve(audio.play()).then(() => {
            if (mine === turn) {
                show('on');
                fadeTo(1);
            }
        }, () => {
            if (mine === turn) {
                fail();
            }
        });
    };

    const press = ({ timeStamp }) => {
        if (timeStamp - pressedAt < PRESS_GAP_MS) {
            return;
        }

        pressedAt = timeStamp;
        say('');
        wanted = !wanted;

        if (wanted) {
            show('loading');
            begin();

            return;
        }

        const isAudible = state === 'on' && !audio.paused;

        show('off');

        if (!isAudible) {
            hush();

            return;
        }

        turn += 1;
        fadeTo(0, () => audio.pause());
    };

    button.addEventListener('click', press);
    button.addEventListener('keydown', (event) => {
        if (event.repeat && event.key === 'Enter') {
            event.preventDefault();
        }
    });

    doc.addEventListener('visibilitychange', () => {
        if (doc.hidden) {
            hush();
        } else if (wanted) {
            begin();
        }
    });

    win.addEventListener('pagehide', () => {
        wanted = false;
        hush();
        say('');
        show('off');
    });

    show('off');
    root.hidden = false;
}
