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
    const [part, isOn] = calls.find(({ name }) => name === 'setSound')?.params ?? [];

    return part ? { part, isOn } : null;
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
            return !after.on || (Boolean(before.sentSound) && after[before.sentSound.part] === before.sentSound.isOn);
        case 'save_channel':
            return after.channel !== before.channel;
        default:
            return true;
    }
}

export function createLiveConnection({ view, facts, refreshEvery, now = () => Date.now() }) {
    const pending = new Map();
    const lost = new Map();
    let freshAt = now();

    function lose(entry, problem) {
        if (entry?.command && !lost.has(entry.command)) lost.set(entry.command, entry.before);

        view.problem = problem;
        view.unsent = [...lost.keys()];
        view.undone = view.undone.filter((command) => !lost.has(command));
    }

    function take(request) {
        const entry = pending.get(request) ?? null;
        pending.delete(request);

        return entry;
    }

    return {
        sent(request, command = null, press = command !== null, sentCaption = '', sentSound = null) {
            pending.set(request, { command, limit: press ? COMMAND_LIMIT_MS : REFRESH_LIMIT_MS, at: now(), before: { ...facts(), sentCaption, sentSound } });
        },
        failed(request, status = null) {
            lose(take(request), problemOf(status));
        },
        succeeded(request) {
            take(request);
        },
        done(command) {
            lost.delete(command);
            view.undone = view.undone.filter((other) => other !== command);
        },
        refreshed() {
            const after = facts();

            freshAt = now();

            view.undone = [
                ...view.undone.filter((command) => !isCarriedOut(command, after, after)),
                ...[...lost].filter(([command, before]) => !isCarriedOut(command, before, after)).map(([command]) => command),
            ];
            lost.clear();
            view.problem = null;
            view.unsent = [];
        },
        disconnected() {
            lose(null, 'lost');
        },
        seen() {
            freshAt = now();
        },
        dismiss() {
            view.undone = [];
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
