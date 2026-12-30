import { createStars } from '../../true-false/effects.js';
import { bindHoldGuard } from '../lib/hold-guard.js';
import { goHomeOrBack } from '../lib/home-nav.js';
import { bindPressFeedback } from '../lib/press-feedback.js';
import { renderRich } from '../lib/render-rich.js';
import { createResultWindow } from '../lib/result-window.js';
import { bindFullscreenSwitch, createSettingsCard, setSwitch } from '../lib/settings-card.js';
import { calm, createBoard } from './board.js';
import { createCheckQueue } from './check-queue.js';
import { BOARD, CHECK, ROUND } from './constants.js';
import { cardPicture } from './deck.js';
import { dress, openDialog, storedRules } from './dialogs.js';
import { fitsTeams, planBoard } from './layout.js';
import { apartTexts, clockText, dealOrders, Round } from './round.js';
import { rulesInForce } from './rules.js';
import { createSeat } from './seat.js';
import { createSounds } from './sound.js';
import { forgetWidths } from './text.js';
import { createSender } from './transport.js';

const TICK_MS = 100;
const RESULT_MS = 700;
const WAIT_MS = 1200;
const REFOCUS_MS = 60;

const fill = (text, values) => Object.entries(values).reduce((line, [key, value]) => line.replace(`:${key}`, () => String(value)), String(text ?? ''));

const make = (tag, name, text = '') => {
    const node = document.createElement(tag);

    node.className = name;
    node.textContent = text;

    return node;
};

export class GroupingGame {
    constructor(root, payload) {
        const find = (name) => root.querySelector(`[data-${name}]`);

        this.root = root;
        this.labels = payload.labels ?? {};
        this.groups = Array.isArray(payload.groups) ? payload.groups : [];
        this.elements = new Map((Array.isArray(payload.elements) ? payload.elements : []).map((item, index) => {
            const text = String(item.text ?? '').trim();

            return [Number(item.id), {
                ...item,
                text,
                name: text || fill(this.labels.card_number, { number: index + 1 }),
                lost: Boolean(item.image_unavailable) || (item.type === 'image' && ! item.image_url),
            }];
        }));
        this.second = Array.isArray(payload.second_order) ? payload.second_order.map(Number) : null;
        this.fresh = true;
        this.longest = Math.max(0, ...[...this.elements.values()].map(({ text }) => [...text].length));
        this.phase = 'start';
        this.number = 0;
        this.boards = [];
        this.stuckSince = null;
        this.stopReason = '';
        this.small = false;
        this.icons = new Map([...root.querySelectorAll('[data-icon-template]')].map((node) => [node.dataset.iconTemplate, node]));
        this.icon = (name) => this.icons.get(name)?.content.cloneNode(true) ?? document.createDocumentFragment();
        this.nodes = Object.fromEntries(['stage', 'boards', 'line', 'live', 'empty', 'time', 'left', 'hearts', 'score', 'home', 'restart', 'groups', 'sound'].map((name) => [name, find(name)]));
        this.sounds = createSounds(root.dataset.sounds);
        this.stars = createStars();
        this.queue = createCheckQueue({
            send: createSender(root.dataset.checkUrl, Object.fromEntries(['play_revision', 'statement_day'].filter((key) => payload[key]).map((key) => [key, payload[key]]))),
            onVerdict: (job, verdict) => this.judge(job, verdict),
            onStop: (reason) => this.stop(reason),
            onChange: () => this.update(),
        });
    }

    init() {
        this.bindShell();

        if (this.groups.length < 2 || this.elements.size < 2) {
            this.nodes.stage.hidden = true;
            this.nodes.empty.hidden = false;

            return;
        }

        this.note = document.querySelector('[data-game-projection-note]');
        this.cover = createSeat(this.nodes.stage, { icon: this.icon });
        this.oneWindow = this.window('resultWindow');
        this.teamsWindow = this.window('teamsWindow');
        this.bindWindow();
        this.build();
        new ResizeObserver(() => this.layout()).observe(this.nodes.stage);
        document.fonts?.ready.then(() => {
            forgetWidths();
            this.layout(true);
        });
        window.setInterval(() => this.tick(), TICK_MS);
        void dress();
    }

    window(id) {
        const node = document.getElementById(id);

        node.querySelector('[data-play-again]').addEventListener('click', () => this.playAgain());

        return createResultWindow(node, { confetti: true, onClose: () => this.boards[0].host.focus({ preventScroll: true }) });
    }

    bindShell() {
        this.settings = createSettingsCard({
            cluster: this.root.querySelector('[data-view-controls]'),
            toggle: this.root.querySelector('[data-view-settings]'),
            panel: this.root.querySelector('[data-view-panel]'),
            onOpenChange: (open) => this.hold('settings', open),
        });
        bindFullscreenSwitch(this.root.querySelector('[data-fullscreen]'));
        this.nodes.home.addEventListener('click', () => goHomeOrBack(this.root.dataset.homeUrl));
        this.nodes.sound.addEventListener('click', () => {
            this.sounds.set(! this.sounds.on);
            setSwitch(this.nodes.sound, this.sounds.on);
        });
        bindHoldGuard(document);
        bindPressFeedback(this.nodes.stage, '.gg-button, .gg-tool');
    }

    bindWindow() {
        const cancel = () => this.boards.forEach(({ drag }) => drag.cancel());

        this.nodes.groups.addEventListener('click', () => {
            this.settings.setOpen(false);
            this.showList();
        });
        this.nodes.restart.addEventListener('click', () => {
            this.settings.setOpen(false);
            if (this.phase === 'play' && this.round.sides.length > 1) openDialog('restart');
            else this.toStart();
        });
        window.addEventListener('grouping:rules', () => {
            if (this.phase === 'start') this.layout(true);
        });
        window.addEventListener('grouping:window', ({ detail }) => {
            this.hold('window', detail);
            if (! detail) window.setTimeout(() => this.refocus(), REFOCUS_MS);
        });
        window.addEventListener('grouping:answer', ({ detail }) => {
            if (detail === 'start') this.start();
            else this.toStart();
        });
        window.addEventListener('blur', cancel);
        window.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') cancel();
        }, true);
        document.addEventListener('visibilitychange', () => this.hold('hidden', document.hidden));
        window.addEventListener('resize', () => this.checkRoom());
        window.addEventListener('beforeprint', () => this.printSheet());
        window.addEventListener('beforeunload', (event) => {
            if (this.phase !== 'play' || this.round.open === 0) return;

            event.preventDefault();
            event.returnValue = '';
        });
        this.nodes.stage.addEventListener('keydown', (event) => this.key(event));
    }

    get rules() {
        const room = { groups: this.groups.length, width: window.innerWidth, height: window.innerHeight };

        return this.phase === 'start' ? rulesInForce(storedRules(), room) : this.round.rules;
    }

    build() {
        const { rules } = this;
        const reasons = this.round?.clock.reasons ?? [];
        const order = this.fresh ? { second: this.second ?? [] } : {};

        this.number += 1;
        this.round = new Round({ id: this.number, rules, orders: dealOrders({ ids: [...this.elements.keys()], teams: rules.teams, ...order }) });
        [...reasons].filter((reason) => reason !== 'stall' && reason !== 'small').forEach((reason) => this.hold(reason, true));
        this.stuckSince = null;

        if (this.boards.length !== rules.teams) {
            this.boards.forEach(({ tools }) => tools.remove());
            this.boards = Array.from({ length: rules.teams }, (_, team) => this.board(team, rules.teams));
            this.nodes.boards.replaceChildren(...this.boards.map(({ host }) => host));
            if (rules.teams === 1) this.nodes.stage.append(this.boards[0].tools);
            this.root.dataset.teams = String(rules.teams);
        }

        this.boards.forEach(({ host, seat }) => {
            seat.hide();
            host.classList.remove('is-ended', 'is-still');
            host.classList.add('is-idle');
        });
        this.cover.hide();
        this.makeRoom();
        this.layout(true);
        this.boards.forEach((board) => board.begin());
        this.update();
    }

    board(team, teams) {
        const board = createBoard({
            team,
            teams,
            groups: this.groups,
            element: (id) => this.elements.get(id),
            labels: this.labels,
            icon: this.icon,
            side: () => this.round.sides[team],
            hooks: {
                longest: this.longest,
                allows: (id) => this.phase === 'play' && this.round.opens(performance.now()) && this.round.sides[team].canMove && this.round.sides[team].deck[0] === id,
                hold: (id) => {
                    this.round.sides[team].hold(id);
                    this.sounds.play('mover');
                },
                drop: (target, at) => this.drop(team, target, at),
                tray: (index, at) => this.press(team, index, at),
                later: () => this.later(team),
                undo: () => this.takeBack(team),
                read: (id) => this.read(id),
                cue: (correct, node) => this.cue(correct, node),
                returned: (id) => {
                    if (! this.round.sides[team].returned(id)) return;

                    this.boards[team].deal();
                    this.update();
                },
            },
        });

        if (teams > 1) {
            board.plate = make('span', 'gg-plate');
            board.tools.prepend(board.plate);
        }

        return board;
    }

    layout(anew = false) {
        const { rules } = this;

        if (this.phase === 'start' && Object.keys(rules).some((key) => rules[key] !== this.round.rules[key])) {
            this.build();

            return;
        }

        const { stage, boards: scroller, line } = this.nodes;
        const { clientWidth: width, clientHeight: height } = stage;
        const key = `${width}x${height}`;

        if (! width || ! height || (! anew && this.plan === key)) return;

        this.plan = key;
        this.boards.forEach(({ drag }) => drag.cancel());
        this.showCounters();

        const plan = planBoard({
            width,
            height,
            groups: this.groups.length,
            teams: this.boards.length,
            longest: this.longest,
            undo: rules.check === 'end',
            controls: this.controls(),
        });
        const frame = stage.getBoundingClientRect();
        const [{ deck }] = plan.boards;

        this.root.classList.toggle('is-compact', plan.compact);
        this.root.style.setProperty('--gg-gap', `${plan.gap}px`);
        this.root.style.setProperty('--gg-dock-x', `${frame.left + plan.dock.x}px`);
        this.root.style.setProperty('--gg-dock-shift', `${plan.inColumn ? plan.boards[0].tools.width / 2 + 4 : 0}px`);
        this.root.style.setProperty('--gg-dock-y', `${window.innerHeight - frame.top - plan.dock.y - BOARD.control}px`);
        stage.style.setProperty('--gg-cover', this.boards.length > 1 ? `${deck.y}px auto auto 0` : '0');
        stage.style.setProperty('--gg-cover-height', this.boards.length > 1 ? `${deck.height}px` : 'auto');
        this.root.dataset.dock = plan.inColumn ? 'column' : 'row';
        scroller.style.height = `${plan.view}px`;
        scroller.classList.toggle('is-scrolling', plan.scrolls);
        this.boards.forEach((board, team) => {
            board.host.style.height = `${plan.scrolls ? plan.height : plan.view}px`;
            board.apply(plan.boards[team], plan.order);
        });
        if (plan.scrolls) scroller.scrollTop = Math.max(0, deck.y + deck.height - plan.view);
        Object.assign(line.style, { left: `${plan.line.x}px`, bottom: `${height - plan.line.bottom}px`, width: `${plan.line.width}px` });
        this.update();
    }

    controls() {
        const [{ undo, later, plate }] = this.boards;
        const ends = this.round.rules.check === 'end';

        this.root.classList.remove('is-compact');
        undo.hidden = ! ends;

        const team = plate ? plate.offsetWidth + 8 : 0;

        return {
            dock: this.nodes.home.parentElement.offsetWidth,
            tools: later.offsetWidth + team + (ends ? undo.offsetWidth + 8 : 0),
            compact: later.offsetWidth + team + (ends ? BOARD.control + 8 : 0),
        };
    }

    start() {
        if (this.phase !== 'start') return;

        this.sounds.load();
        this.go();
    }

    go() {
        this.fresh = false;
        this.phase = 'play';
        this.round.clock.start(performance.now());
        this.cover.hide();
        this.boards.forEach(({ host, seat, refresh }) => {
            host.classList.remove('is-idle');
            seat.hide();
            refresh();
        });
        this.boards[0].host.focus({ preventScroll: true });
        this.sounds.play('intro');
        this.checkRoom();
        this.announce(0);
        this.update();
    }

    playAgain() {
        if (this.phase !== 'over') return;

        this.reset();
        this.go();
    }

    toStart() {
        this.reset();
        (this.boards.length > 1 ? this.cover : this.boards[0].seat).focus();
    }

    refocus() {
        const { activeElement: held, body } = document;

        if (held !== body && ! held.closest('[role="dialog"]')) return;

        if (this.phase === 'start') (this.boards.length > 1 ? this.cover : this.boards[0].seat).focus('rules');
        else this.boards[0].host.focus({ preventScroll: true });
    }

    reset() {
        this.oneWindow.close();
        this.teamsWindow.close();
        this.queue.clear();
        this.stars.clear();
        this.phase = 'start';
        this.small = false;
        this.build();
    }

    hold(reason, on) {
        if (! this.round) return;

        const { clock } = this.round;

        if (on) this.boards.forEach(({ drag }) => drag.cancel());
        clock[on ? 'pause' : 'resume'](reason, performance.now());
        this.boards.forEach(({ host }) => host.classList.toggle('is-still', clock.reasons.has('stall') || clock.reasons.has('small')));
    }

    checkRoom() {
        if (this.phase !== 'play' || this.boards.length < 2) return;

        this.small ||= ! this.hasRoom;
        this.hold('small', this.small);
        this.update();
    }

    get hasRoom() {
        return fitsTeams(this.groups.length, window.innerWidth, window.innerHeight);
    }

    key(event) {
        const index = Number(event.key) - 1;

        if (this.boards.length > 1 || this.phase !== 'play' || event.repeat || event.ctrlKey || event.altKey || event.metaKey) return;
        if (! this.groups[index] || ! event.target.closest('.gg-board')) return;

        this.send(0, index, event.timeStamp);
    }

    press(team, index, at) {
        if (this.settings.isOpen) return;

        if (this.phase !== 'play' || this.round.sides[team].canAsk) this.showList();
        else this.send(team, index, at);
    }

    drop(team, target, at) {
        const side = this.round.sides[team];

        if (target >= 0 && this.phase === 'play' && this.round.opens(at) && side.held !== null) {
            this.place(team, target, at);

            return true;
        }

        side.release();
        this.update();

        return false;
    }

    send(team, index, at) {
        const side = this.round.sides[team];

        if (! this.round.opens(at) || side.held !== null || ! side.canMove) return;

        this.sounds.play('mover');
        this.place(team, index, at);
    }

    place(team, index, at) {
        const side = this.round.sides[team];
        const move = side.place(String(this.groups[index].key), at, { soft: this.elements.get(side.held ?? side.deck[0]).lost });

        this.boards[team].send(move, index);

        if (! side.atEnd) {
            this.queue.add({ round: move.round, team, seq: move.seq, body: { element_id: move.element_id, group_key: move.group } });
        }

        this.announce(team);
        this.update();
    }

    later(team) {
        if (this.phase !== 'play' || ! this.round.opens(performance.now()) || ! this.round.sides[team].later()) return;

        this.boards[team].deal();
        this.announce(team);
    }

    takeBack(team, id = undefined) {
        const taken = this.phase === 'play' && this.round.clock.accepts(performance.now()) ? this.round.sides[team].takeBack(id) : null;

        if (taken === null) return;

        this.boards[team].recall(taken);
        this.announce(team);
        this.update();
    }

    ask(batch) {
        if (! batch) return;

        const { round, team, seq, placements, full } = batch;

        this.queue.add({
            round,
            team,
            seq,
            ids: placements.map(({ element_id: id }) => id),
            body: { ...(full ? {} : { scope: 'partial' }), placements },
        });
        this.update();
    }

    judge(job, verdict) {
        if (job.round !== this.round.id || this.phase !== 'play') return;

        const side = this.round.sides[job.team];
        const board = this.boards[job.team];
        const settled = job.ids ? side.markAll(job.seq, verdict) : side.mark(job.seq, verdict);

        settled.forEach((item) => {
            board.judge(item, { closed: side.closed !== null, stays: side.atEnd });
            this.say(`${this.elements.get(item.id).name}: ${item.correct ? this.labels.correct_state : this.labels.incorrect_state}`);
        });
        if (! side.atEnd) board.streak(side.closed ? 0 : side.streak);
        this.update();
    }

    stop(reason) {
        if (this.phase !== 'play') return;

        this.phase = 'stopped';
        this.stopReason = reason;
        this.round.stopped = true;
        this.round.clock.stop(performance.now());
        this.boards.forEach(({ drag, host, refresh }) => {
            drag.cancel();
            host.classList.add('is-idle');
            refresh();
        });
        this.update();
    }

    makeRoom() {
        if (! this.note) return;

        const { stage } = this.nodes;
        const over = this.note.isConnected && ! this.note.hidden
            ? Math.max(0, Math.ceil(this.note.getBoundingClientRect().bottom - this.root.querySelector('.game-play-topbar').getBoundingClientRect().bottom))
            : 0;

        stage.style.marginTop = `${over}px`;
    }

    tick() {
        if (this.phase === 'start') this.makeRoom();
        if (this.phase !== 'play') return;

        const now = performance.now();
        const { clock, stuck, sides } = this.round;

        if (stuck) this.stuckSince ??= now;
        else if (this.stuckSince !== null) this.stuckSince = null;

        const stalls = stuck && now - this.stuckSince > CHECK.stallMs;

        if (stalls !== clock.reasons.has('stall')) this.hold('stall', stalls);

        const batches = this.round.expire(now);

        if (batches) {
            this.boards.forEach(({ drag, refresh }) => {
                drag.cancel();
                refresh();
            });
            batches.forEach((batch) => this.ask(batch));
        }

        const { waiting } = this.queue.state;

        this.boards.forEach((board, team) => board.waits((move) => {
            const { batch, atEnd } = sides[team];
            const asked = batch ? batch.ids.includes(move.element_id) : ! atEnd;

            return asked && (waiting.has(`${team}:${batch?.seq ?? move.seq}`) || now - (batch ?? move).at > WAIT_MS);
        }));
        this.update();
    }

    update() {
        if (! this.boards.length) return;

        this.showCounters();
        this.showSeats();
        this.showLine();

        if (this.phase === 'play' && this.round.over) this.finish();
    }

    showCounters() {
        const now = performance.now();
        const { clock, sides, rules } = this.round;
        const { time, left, hearts, score } = this.nodes;
        const [{ left: cards, hearts: kept, score: points }] = sides;
        const alone = sides.length === 1;
        const shown = clock.shown(now);
        const write = (node, text) => {
            if (node.textContent !== text) node.textContent = text;
        };

        write(time, clockText(clock.limit ? Math.ceil(shown / 1000) * 1000 : shown));
        time.parentElement.classList.toggle('game-play-topbar__pill--danger', clock.limit > 0 && this.phase === 'play' && shown <= ROUND.lastSeconds * 1000);
        left.parentElement.hidden = ! alone;
        score.parentElement.hidden = ! alone;
        hearts.parentElement.hidden = ! alone || ! rules.hearts;
        write(left, String(cards));
        write(hearts, String(kept ?? 0));
        write(score, String(points));

        if (alone) return;

        this.boards.forEach(({ plate }, team) => {
            const side = sides[team];
            const facts = [['left', side.left], ...(rules.hearts ? [['heart', side.hearts]] : []), ['score', side.score]];
            const key = facts.join();

            if (plate.dataset.key === key) return;

            plate.dataset.key = key;
            plate.replaceChildren(make('b', '', this.labels.team[team]), ...facts.map(([name, value]) => {
                const fact = make('span', '');

                fact.append(this.icon(name), make('i', '', String(value)));

                return fact;
            }));
        });
    }

    showSeats() {
        const { labels, phase, cover } = this;
        const { sides, clock } = this.round;
        const { halted } = this.queue.state;
        const alone = sides.length === 1;
        const whole = alone ? this.boards[0].seat : cover;
        const again = { label: labels.retry, name: 'retry', symbol: 'refresh', run: () => this.queue.retry() };
        const leave = { label: labels.leave_no_result, name: 'leave', kind: 'line', run: () => openDialog('leave') };

        if (phase === 'start') {
            whole.show('start', {
                title: this.root.dataset.title,
                text: fill(labels.cards_groups, { cards: this.elements.size, groups: this.groups.length }),
                actions: [
                    { label: labels.start, name: 'start', symbol: 'play', run: () => this.start() },
                    { label: labels.rules, name: 'rules', kind: 'line', run: () => openDialog('rules') },
                ],
            });

            return;
        }

        if (phase === 'stopped') {
            whole.show('stopped', {
                symbol: 'warning',
                text: this.stopReason === 'changed' ? labels.set_changed : labels.check_stale,
                actions: [{ label: labels.reload, name: 'reload', symbol: 'refresh', run: () => window.location.reload() }],
            });

            return;
        }

        if (phase === 'play' && this.small) {
            whole.show('small', this.hasRoom
                ? { actions: [{ label: labels.go_on, name: 'go-on', symbol: 'play', run: () => this.goOn() }] }
                : { text: labels.enlarge_screen, actions: [leave] });

            return;
        }

        if (! alone) cover.hide();

        sides.forEach((side, team) => {
            const { seat } = this.boards[team];

            if (phase === 'over') {
                seat.show('over', this.summary(side, alone));
            } else if (side.closed !== null && side.open > 0) {
                seat.show('awaited', halted
                    ? { text: fill(labels.need_internet, { count: side.open }), actions: [again, leave] }
                    : { text: side.closed === 'time' ? fill(labels.time_over_checking, { count: side.open }) : labels.waiting });
            } else if (side.over) {
                if (! alone) seat.show('ready', { text: fill(labels.team_waits, { team: labels.team[1 - team] }), symbol: 'ok' });
            } else if (side.canAsk) {
                seat.show('check', {
                    bare: true,
                    actions: [{ label: labels.check, name: 'check', symbol: 'ok', run: () => this.askCheck(team) }],
                });
            } else if (side.batch || (side.open > 0 && side.left === 0 && clock.reasons.has('stall'))) {
                seat.show('waiting', { text: side.batch ? labels.checking : labels.waiting });
            } else {
                seat.hide();
            }
        });
    }

    askCheck(team) {
        const now = performance.now();

        if (! this.round.opens(now)) return;

        this.ask(this.round.sides[team].ask(now));
        this.boards[team].refresh();
        this.boards[team].host.focus({ preventScroll: true });
    }

    goOn() {
        this.small = false;
        this.hold('small', false);
        this.boards[0].host.focus({ preventScroll: true });
        this.update();
    }

    summary(side, alone) {
        const { labels } = this;

        return {
            bare: alone && side.left === 0,
            title: alone ? '' : `${labels.score}: ${side.score}`,
            text: side.left > 0 ? `${labels.not_placed}: ${side.left}` : '',
            actions: alone ? [{ label: labels.again, name: 'again', symbol: 'refresh', run: () => this.playAgain() }] : [],
        };
    }

    showLine() {
        const { line } = this.nodes;
        const { halted, resting, refused } = this.queue.state;
        const awaited = this.round.sides.some((side) => side.closed !== null && side.open > 0);
        const kind = this.phase !== 'play' || awaited ? '' : (halted ? 'halted' : (resting ? 'resting' : ''));

        if (line.dataset.kind === kind) return;

        line.dataset.kind = kind;
        line.hidden = kind === '';
        line.replaceChildren();
        if (kind === '') return;

        line.append(this.icon('warning'), make('span', '', refused ? this.labels.busy : this.labels.request_failed));

        if (kind === 'halted') {
            const again = make('button', 'gg-line__again', this.labels.retry);

            again.type = 'button';
            again.addEventListener('click', () => {
                this.queue.retry();
                this.boards[0].host.focus({ preventScroll: true });
            });
            line.append(again);
        }
    }

    cue(correct, node) {
        this.sounds.play(correct ? 'puntos' : 'fallo');
        if (correct && ! calm()) this.stars.burst(node);
    }

    finish() {
        const { round, labels } = this;
        const [one, two] = round.sides;

        this.phase = 'over';
        round.clock.stop(performance.now());
        this.settings.setOpen(false);
        void Promise.all([dress(), new Promise((done) => window.setTimeout(done, calm() ? 0 : RESULT_MS))]).then(() => {
            if (round !== this.round) return;

            const spent = round.clock.elapsed(0);

            this.boards.forEach(({ end }) => end());
            this.update();

            if (! two) {
                this.oneWindow.open({
                    tone: one.done ? 'won' : 'finished',
                    title: one.done ? labels.complete_title : (one.closed === 'hearts' ? labels.hearts_over : labels.time_over),
                    message: '',
                    score: one.score,
                    facts: { time: clockText(spent), first: `${one.firstRight} / ${one.total}`, mistakes: one.mistakes },
                });

                return;
            }

            const { winner } = round;
            const last = Math.max(one.doneAt, two.doneAt);
            const times = winner !== null && one.score === two.score
                ? apartTexts(...round.sides.map(({ doneAt }) => Math.max(0, spent - (last - doneAt))))
                : [];

            this.teamsWindow.open({
                tone: winner === null ? 'finished' : 'won',
                title: winner === null ? labels.draw : labels.team[winner],
                badge: winner === null ? null : labels.winner,
                message: times.map((time, team) => `${labels.team[team]}: ${time}`).join(' · '),
                teams: round.sides.map(({ score }, team) => ({ name: labels.team[team], score })),
            });
        });
    }

    announce(team) {
        const side = this.round.sides[team];
        const id = side.deck[0];

        if (id !== undefined) this.say(fill(this.labels.live_card, { card: this.elements.get(id).name, left: side.left }));
    }

    say(text) {
        const { live } = this.nodes;

        live.append(make('p', '', text));
        while (live.children.length > 4) live.firstElementChild.remove();
    }

    read(id) {
        const item = this.elements.get(id);
        const body = document.querySelector('[data-gg-read]');
        const text = make('p', '');

        body.replaceChildren(...(item.type === 'image' && ! item.lost ? [cardPicture(item, { sizes: '560px' })] : []), text);
        renderRich(text, item.text, { displayAuto: true });
        openDialog('read');
    }

    printSheet() {
        const sheet = make('section', 'gg-print');
        const list = (name, items) => {
            const node = make('ul', name);

            node.append(...items.map((item) => {
                const row = make('li', '');
                const text = make('span', '');

                if (item.type === 'image' && ! item.lost) row.append(cardPicture(item, { small: true }));
                renderRich(text, String(item.name), { displayAuto: true });
                row.append(text);

                return row;
            }));

            return node;
        };

        sheet.append(make('h1', '', this.root.dataset.title), list('gg-print__groups', this.groups), list('gg-print__cards', [...this.elements.values()]));
        this.root.querySelector('.gg-print')?.remove();
        this.root.append(sheet);
    }

    showList() {
        document.querySelector('[data-gg-list]').replaceChildren(...this.round.sides.flatMap((side, team) => [
            ...(this.boards.length > 1 ? [make('h4', 'gg-list__team', this.labels.team[team])] : []),
            ...this.groups.map((group, index) => this.listGroup(side, team, group, index)),
            ...(this.phase === 'over' && side.left > 0 ? [this.listPart(side, make('h5', 'gg-list__name', this.labels.not_placed), (card) => card.where === 'deck')] : []),
        ]));
        openDialog('list');
    }

    listGroup(side, team, group, index) {
        const head = make('h5', 'gg-list__name');
        const name = make('span', '');
        const number = make('b', '', String(index + 1));

        number.dataset.tone = this.boards[team].trays[index].node.dataset.tone;
        renderRich(name, String(group.name), { displayAuto: true });
        head.append(number, name);

        return this.listPart(side, head, (card) => card.group === String(group.key) && ! ['deck', 'held'].includes(card.where), team);
    }

    listPart(side, head, belongs, team = null) {
        const section = make('section', 'gg-list__group');
        const list = make('ul', 'gg-list__cards');
        const frees = team !== null && side.atEnd && this.phase === 'play' && ! side.batch;

        list.append(...[...side.cards].filter(([, card]) => belongs(card)).map(([id, { where }]) => {
            const item = this.elements.get(id);
            const row = make('li', 'gg-list__card');
            const text = make('span', '');
            const kind = { right: 'ok', back: 'bad', checking: 'wait' }[where];

            if (item.type === 'image' && ! item.lost) row.append(cardPicture(item, { small: true }));
            renderRich(text, item.name, { displayAuto: true });
            row.append(text);

            if (kind) {
                row.classList.add(`is-${kind}`);
                row.append(this.icon(kind), make('span', 'sr-only', { ok: this.labels.correct_state, bad: this.labels.incorrect_state, wait: this.labels.waiting }[kind]));
            }

            if (frees && where === 'placed') {
                const back = make('button', 'gg-list__back');

                back.type = 'button';
                back.title = this.labels.undo;
                back.setAttribute('aria-label', `${this.labels.undo}: ${item.name}`);
                back.append(this.icon('undo'));
                back.addEventListener('click', () => {
                    this.takeBack(team, id);
                    this.showList();
                });
                row.append(back);
            }

            return row;
        }));
        section.append(head, ...(list.children.length ? [list] : []));

        return section;
    }
}
