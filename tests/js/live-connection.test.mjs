import assert from 'node:assert/strict';
import test from 'node:test';

import {
    cleanCaption,
    COMMAND_LIMIT_MS,
    commandOf,
    createLiveConnection,
    isCarriedOut,
    isPress,
    REFRESH_LIMIT_MS,
    REFRESH_SLACK_MS,
    sentSoundOf,
} from '../../resources/js/lib/live-connection.js';

const EVERY = 2000;
const ON_AIR = { on: true, hidden: false, confirmed: true, channel: '10', choice: 1, match: true, caption: '', music: true, effects: true };

function setUp(first = ON_AIR) {
    const world = { at: 1000, facts: first };
    const view = { problem: null, unsent: [], undone: [] };
    const connection = createLiveConnection({ view, facts: () => world.facts, refreshEvery: () => EVERY, now: () => world.at });
    const request = () => ({ cancelled: false, cancel() { this.cancelled = true; }, isCancelled() { return this.cancelled; } });

    return { world, view, connection, request };
}

test('a refused or unanswered refresh raises the alert and the next good one takes it away', () => {
    const { view, connection, request } = setUp();

    for (const [status, problem] of [[null, 'lost'], [502, 'lost'], [504, 'lost'], [419, 'expired'], [403, 'error'], [429, 'error'], [500, 'error']]) {
        const refresh = request();
        connection.sent(refresh);
        connection.failed(refresh, status);
        assert.equal(view.problem, problem);
        assert.deepEqual(view.unsent, []);

        connection.refreshed();
        assert.deepEqual(view, { problem: null, unsent: [], undone: [] });
    }
});

test('losing the network raises the alert before any request fails', () => {
    const { view, connection } = setUp();

    connection.disconnected();

    assert.equal(view.problem, 'lost');
});

test('a hanging request is cancelled and counts as failed, a press sooner than a refresh', () => {
    for (const [command, press, limit] of [['hide', true, COMMAND_LIMIT_MS], [null, true, COMMAND_LIMIT_MS], [null, false, REFRESH_LIMIT_MS]]) {
        const { world, view, connection, request } = setUp();
        const hanging = request();
        connection.sent(hanging, command, press);

        world.at += limit - 1;
        connection.seen();
        connection.tick();
        assert.equal(view.problem, null);
        assert.equal(hanging.cancelled, false);

        world.at += 1;
        connection.tick();
        assert.equal(view.problem, 'lost');
        assert.equal(hanging.cancelled, true);
        assert.deepEqual(view.unsent, command ? [command] : []);
    }
});

test('a request that Livewire cancelled itself is not a failure', () => {
    const { world, view, connection, request } = setUp();
    const replaced = request();
    connection.sent(replaced);
    replaced.cancel();

    world.at += REFRESH_LIMIT_MS;
    connection.seen();
    connection.tick();

    assert.equal(view.problem, null);
});

test('a page that has not been refreshed for about eight seconds counts as lost, a background tab does not', () => {
    const { world, view, connection } = setUp();

    world.at += EVERY + REFRESH_SLACK_MS - 1;
    connection.tick();
    assert.equal(view.problem, null);

    world.at += 1;
    connection.tick(false);
    assert.equal(view.problem, null);

    connection.tick();
    assert.equal(view.problem, 'lost');
    assert.equal(EVERY + REFRESH_SLACK_MS, 8000);
});

test('a lost command is named while the connection is gone and reported once it is back', () => {
    const { view, connection, request } = setUp();
    const hide = request();
    connection.sent(hide, 'hide');
    connection.failed(hide);
    assert.deepEqual(view.unsent, ['hide']);

    connection.refreshed();
    assert.deepEqual(view, { problem: null, unsent: [], undone: ['hide'] });

    connection.refreshed();
    assert.deepEqual(view.undone, ['hide']);

    const again = request();
    connection.sent(again, 'hide');
    connection.succeeded(again);
    assert.deepEqual(view.undone, ['hide']);
    connection.done('hide');
    assert.deepEqual(view.undone, []);
});

test('only the command itself takes its report away, nothing else that works meanwhile', () => {
    const { view, connection, request } = setUp();
    const lose = (command) => {
        const press = request();
        connection.sent(press, command);
        connection.failed(press);
    };

    lose('hide');
    const dialog = request();
    connection.sent(dialog, null, true);
    connection.succeeded(dialog);
    connection.done('save_channel');
    connection.refreshed();
    assert.deepEqual(view.undone, ['hide']);

    connection.disconnected();
    connection.refreshed();
    assert.deepEqual(view.undone, ['hide']);

    lose('stop');
    assert.deepEqual([view.unsent, view.undone], [['stop'], ['hide']]);
    connection.refreshed();
    assert.deepEqual(view.undone, ['hide', 'stop']);

    lose('hide');
    assert.deepEqual([view.unsent, view.undone], [['hide'], ['stop']]);
    connection.done('hide');
    connection.refreshed();
    assert.deepEqual(view.undone, ['stop']);
});

test('a lost save stays in doubt until a save is answered', () => {
    const { view, connection, request } = setUp();
    const save = request();
    connection.sent(save, 'save_channel');
    connection.failed(save);

    connection.refreshed();
    connection.refreshed();
    assert.deepEqual(view.undone, ['save_channel']);

    connection.done('save_channel');
    assert.deepEqual(view.undone, []);
});

test('a command whose answer was lost but which the server carried out is not reported', () => {
    const { world, view, connection, request } = setUp();
    const hide = request();
    connection.sent(hide, 'hide');
    connection.failed(hide);
    world.facts = { ...ON_AIR, hidden: true, confirmed: false };

    connection.refreshed();

    assert.deepEqual(view, { problem: null, unsent: [], undone: [] });
});

test('the report goes away when it is dismissed or no longer true', () => {
    for (const end of [
        ({ connection }) => connection.dismiss(),
        ({ connection, world }) => {
            world.facts = { ...ON_AIR, on: false };
            connection.refreshed();
        },
    ]) {
        const setup = setUp();
        const hide = setup.request();
        setup.connection.sent(hide, 'hide');
        setup.connection.failed(hide);
        setup.connection.refreshed();
        assert.deepEqual(setup.view.undone, ['hide']);

        end(setup);
        assert.deepEqual(setup.view.undone, []);
        setup.connection.refreshed();
        assert.deepEqual(setup.view.undone, []);
    }
});

test('knows from the page whether a command was carried out', () => {
    const hidden = { ...ON_AIR, hidden: true };
    const waiting = { ...hidden, confirmed: false };
    const off = { on: false, hidden: false, confirmed: false, channel: '10' };

    for (const [command, before, after, expected] of [
        ['start', off, ON_AIR, true],
        ['start', off, off, false],
        ['hide', ON_AIR, ON_AIR, false],
        ['hide', ON_AIR, waiting, true],
        ['hide', waiting, waiting, false],
        ['hide', waiting, hidden, true],
        ['resume', hidden, hidden, false],
        ['resume', hidden, ON_AIR, true],
        ['stop', ON_AIR, ON_AIR, false],
        ['stop', ON_AIR, off, true],
        ['put_on_air', ON_AIR, ON_AIR, false],
        ['put_on_air', ON_AIR, { ...ON_AIR, choice: 2 }, true],
        ['put_on_air', ON_AIR, { ...ON_AIR, choice: 2, match: false }, false],
        ['put_on_air', ON_AIR, off, true],
        ['take_off_air', ON_AIR, ON_AIR, false],
        ['take_off_air', ON_AIR, { ...ON_AIR, choice: 2, match: false }, true],
        ['take_off_air', ON_AIR, off, true],
        ['save_caption', ON_AIR, ON_AIR, false],
        ['save_caption', { ...ON_AIR, sentCaption: 'Final' }, { ...ON_AIR, caption: 'Final' }, true],
        ['save_caption', { ...ON_AIR, caption: 'Final', sentCaption: 'Final' }, { ...ON_AIR, caption: 'Final' }, true],
        ['save_caption', { ...ON_AIR, sentCaption: 'Final' }, { ...ON_AIR, caption: 'Yarim final' }, false],
        ['save_caption', ON_AIR, off, true],
        ['set_sound', { ...ON_AIR, sentSound: { music: false } }, ON_AIR, false],
        ['set_sound', { ...ON_AIR, sentSound: { music: false } }, { ...ON_AIR, music: false }, true],
        ['set_sound', { ...ON_AIR, sentSound: { music: false } }, { ...ON_AIR, effects: false }, false],
        ['set_sound', { ...ON_AIR, sentSound: { music: false, effects: false } }, { ...ON_AIR, music: false }, false],
        ['set_sound', ON_AIR, off, true],
        ['save_channel', off, off, false],
        ['save_channel', off, { ...off, channel: '11' }, true],
    ]) {
        assert.equal(isCarriedOut(command, before, after), expected, `${command} ${JSON.stringify(after)}`);
    }
});

test('reads the command out of the Livewire calls', () => {
    assert.equal(commandOf([{ name: 'mountAction', params: ['hide'] }]), 'hide');
    assert.equal(commandOf([{ name: 'callMountedAction', params: [{}] }], 'stop'), 'stop');
    assert.equal(commandOf([{ name: 'saveChannel', params: ['typed'] }]), 'save_channel');
    assert.equal(commandOf([{ name: 'callMountedAction', params: [{}] }], 'putOnAir'), 'put_on_air');
    assert.equal(commandOf([{ name: 'mountAction', params: ['takeOffAir'] }]), 'take_off_air');
    assert.equal(commandOf([{ name: 'saveCaption', params: [] }]), 'save_caption');
    assert.equal(commandOf([{ name: 'setSound', params: ['music', false] }]), 'set_sound');
    assert.equal(commandOf([{ name: 'findMatch', params: ['481516'] }]), null);
    assert.equal(commandOf([{ name: '$refresh' }]), null);

    for (const dialog of ['start', 'resume', 'stop', 'putOnAir']) {
        assert.equal(commandOf([{ name: 'mountAction', params: [dialog] }]), null);
    }

    assert.equal(isPress([{ name: 'mountAction', params: ['stop'] }]), true);
    assert.equal(isPress([{ name: '$refresh' }]), false);
    assert.equal(isPress([]), false);
    assert.equal(commandOf([{ name: 'unmountAction', params: [] }], 'stop'), null);
});

test('judges a lost sound switch by the switch and the value that were sent', () => {
    assert.deepEqual(sentSoundOf([{ name: '$refresh' }]), {});

    for (const [stored, after, undone] of [
        [{ music: true }, { music: false }, []],
        [{ music: true }, { music: true, effects: false }, ['set_sound']],
        [{ music: false }, { music: false }, []],
    ]) {
        const { world, view, connection, request } = setUp({ ...ON_AIR, ...stored });
        const press = request();
        connection.sent(press, 'set_sound', true, '', sentSoundOf([{ name: 'setSound', params: ['music', false] }]));
        connection.failed(press);
        world.facts = { ...ON_AIR, ...after };
        connection.refreshed();
        connection.refreshed();
        assert.deepEqual(view.undone, undone, JSON.stringify([stored, after]));
    }
});

function loseSound({ connection, request }, part, isOn) {
    const press = request();
    connection.sent(press, 'set_sound', true, '', sentSoundOf([{ name: 'setSound', params: [part, isOn] }]));
    connection.failed(press);
}

test('takes the report of a lost sound switch away as soon as the switch has the value that was sent', () => {
    const setup = setUp();
    loseSound(setup, 'music', false);
    setup.connection.refreshed();
    assert.deepEqual(setup.view.undone, ['set_sound']);

    setup.world.facts = { ...ON_AIR, music: false };
    setup.connection.refreshed();
    assert.deepEqual(setup.view.undone, []);
});

test('judges every sound switch that was lost, also after a good press on the other one', () => {
    for (const between of [() => {}, ({ connection }) => connection.refreshed()]) {
        const setup = setUp();
        const { world, view, connection } = setup;
        loseSound(setup, 'music', false);
        between(setup);
        loseSound(setup, 'effects', false);
        assert.deepEqual([view.unsent, view.undone], [['set_sound'], []]);

        for (const [after, undone] of [[{ effects: false }, ['set_sound']], [{ music: false, effects: false }, []]]) {
            world.facts = { ...ON_AIR, ...after };
            connection.done('set_sound');
            connection.refreshed();
            assert.deepEqual(view.undone, undone, JSON.stringify(after));
        }
    }

    const setup = setUp();
    loseSound(setup, 'music', false);
    loseSound(setup, 'music', true);
    setup.connection.refreshed();
    assert.deepEqual(setup.view.undone, []);
    assert.deepEqual(sentSoundOf([{ name: 'setSound', params: ['music', false] }, { name: 'setSound', params: ['effects', true] }]), { music: false, effects: true });
});

test('does not ask again for a switch that had the value that was sent', () => {
    const setup = setUp();
    const { world, view, connection, request } = setup;
    loseSound(setup, 'music', false);
    loseSound(setup, 'effects', false);
    connection.refreshed();

    for (const [part, isOn, undone] of [['music', false, ['set_sound']], ['music', true, ['set_sound']], ['effects', false, []]]) {
        const press = request();
        connection.sent(press, 'set_sound', true, '', { [part]: isOn });
        connection.succeeded(press);
        connection.done('set_sound');
        world.facts = { ...world.facts, [part]: isOn };
        connection.refreshed();
        assert.deepEqual(view.undone, undone, `${part} ${isOn}`);
    }
});

test('does not write a standing report anew at every refresh', () => {
    const setup = setUp();
    loseSound(setup, 'music', false);
    setup.connection.refreshed();
    const { unsent, undone } = setup.view;

    setup.connection.refreshed();
    assert.equal(setup.view.undone, undone);
    assert.equal(setup.view.unsent, unsent);
});

test('judges a lost caption by the text that was sent', () => {
    for (const [stored, sent, after, undone] of [
        ['Final', ' Final ', 'Final', []],
        ['', 'Yarim  final', 'Yarim final', []],
        ['', 'Yarim final', 'Final', ['save_caption']],
        ['Final', '', 'Final', ['save_caption']],
    ]) {
        const { world, view, connection, request } = setUp({ ...ON_AIR, caption: stored });
        const save = request();
        connection.sent(save, 'save_caption', true, cleanCaption(sent));
        connection.failed(save);
        world.facts = { ...ON_AIR, caption: after };
        connection.refreshed();
        assert.deepEqual(view.undone, undone, `${stored} / ${sent} / ${after}`);
    }

    assert.equal(cleanCaption('Fi\u202Enal\n\u0007'), 'Fi nal');
    assert.equal(cleanCaption(null), '');
});
