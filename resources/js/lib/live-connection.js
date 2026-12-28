export const COMMAND_LIMIT_MS = 5000;
export const REFRESH_LIMIT_MS = 8000;
export const REFRESH_SLACK_MS = 6000;

const CONFIRMED_ACTIONS = { start: 'start', hide: 'hide', resume: 'resume', stop: 'stop', putOnAir: 'put_on_air' };
const DIRECT_ACTIONS = { hide: 'hide', takeOffAir: 'take_off_air' };
const METHODS = { saveChannel: 'save_channel', saveCaption: 'save_caption', setSound: 'set_sound' };

export function commandOf(calls, mountedAction = null) {
    for (const { name, params = [] } of calls) {
        const command = {
            mountAction: DIRECT_ACTIONS[params[0]],
            callMountedAction: CONFIRMED_ACTIONS[mountedAction],
        }[name] ?? METHODS[name];

        if (command) return command;
    }

    return null;
}

export const cleanCaption = (text) => (text ?? '').replace(/[\p{C}\s]+/gu, ' ').trim();

export function sentSoundOf(calls) {
    return Object.fromEntries(calls.filter(({ name }) => name === 'setSound').map(({ params }) => params));
}

export function isPress(calls) {
    return calls.some(({ name }) => name !== '$refresh');
}

function problemOf(status) {
    if (status === 419) return 'expired';

    return status !== null && status <= 500 ? 'error' : 'lost';
}

export function isCarriedOut(command, before, after) {
    switch (command) {
        case 'start':
            return after.on;
        case 'hide':
            return !after.on || (after.hidden && (after.confirmed || !before.hidden));
        case 'resume':
            return !after.on || !after.hidden;
        case 'stop':
            return !after.on;
        case 'put_on_air':
            return !after.on || (after.match && after.choice !== before.choice);
        case 'take_off_air':
            return !after.on || !after.match;
        case 'save_caption':
            return !after.on || after.caption === before.sentCaption;
        case 'set_sound':
            return !after.on || Object.entries(before.sentSound).every(([part, isOn]) => after[part] === isOn);
        case 'save_channel':
            return after.channel !== before.channel;
        default:
            return true;
    }
}

export function createLiveConnection({ view, facts, refreshEvery, now = () => Date.now() }) {
    const pending = new Map();
    const lost = new Map();
    const undone = new Map();
    let freshAt = now();

    function show(list, commands) {
        if (commands.join() !== view[list].join()) view[list] = commands;
    }

    function tell(problem) {
        view.problem = problem;
        show('unsent', [...lost.keys()]);
        show('undone', [...undone.keys()]);
    }

    function lose(entry, problem) {
        if (entry?.command) {
            const { command, before } = entry;
            const sentSound = { ...(lost.get(command) ?? undone.get(command))?.sentSound, ...before.sentSound };

            lost.set(command, { ...(lost.get(command) ?? before), sentSound });
            undone.delete(command);
        }

        tell(problem);
    }

    function take(request) {
        const entry = pending.get(request) ?? null;
        pending.delete(request);

        return entry;
    }

    return {
        sent(request, command = null, press = command !== null, sentCaption = '', sentSound = {}) {
            pending.set(request, { command, limit: press ? COMMAND_LIMIT_MS : REFRESH_LIMIT_MS, at: now(), before: { ...facts(), sentCaption, sentSound } });
        },
        failed(request, status = null) {
            lose(take(request), problemOf(status));
        },
        succeeded(request) {
            take(request);
        },
        done(command) {
            if (command === 'set_sound') return;

            lost.delete(command);
            undone.delete(command);
            show('undone', [...undone.keys()]);
        },
        refreshed() {
            const after = facts();

            freshAt = now();

            lost.forEach((before, command) => undone.set(command, before));
            lost.clear();
            undone.forEach((before, command) => {
                if (isCarriedOut(command, before, after)) undone.delete(command);
                else before.sentSound = Object.fromEntries(Object.entries(before.sentSound).filter(([part, isOn]) => after[part] !== isOn));
            });
            tell(null);
        },
        disconnected() {
            lose(null, 'lost');
        },
        seen() {
            freshAt = now();
        },
        dismiss() {
            undone.clear();
            show('undone', []);
        },
        tick(visible = true) {
            for (const [request, entry] of [...pending]) {
                if (request.isCancelled()) {
                    pending.delete(request);
                } else if (now() - entry.at >= entry.limit) {
                    pending.delete(request);
                    request.cancel();
                    lose(entry, 'lost');
                }
            }

            if (visible && view.problem === null && now() - freshAt >= refreshEvery() + REFRESH_SLACK_MS) {
                lose(null, 'lost');
            }
        },
    };
}
