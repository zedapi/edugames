import './base.css';
import '../css/components/game-result.css';
import './online.css';
import {Chess} from 'chess.js';
import {createBoard, START_FEN} from './board.js';
import {explainRefusal} from './coach.js';
import {isSoundEnabled, playSound, setSoundEnabled, soundForMove} from './sound.js';
import {createMoveList, createPlayShell, strip} from './play-shell.js';
import {createEvalBar} from './evalbar.js';
import {createResultWindow} from '../js/lib/result-window.js';
import {bootData, closeDialog, dialogIsOpen, fillTemplate, h, learningStrings, openDialog, postJson, translator} from './dom.js';
import {getConnection} from './socket.js';
import {createMoveRows, createStatusBanner, glyph, initialLetter, onlineTranslator, readStored, refusalText, writeStored} from './online-kit.js';
import {LOW_CLOCK_MS, PHRASES, classifyPacket, createClockModel, formatClock, outcomeFor, ratingExpected, ratingSummary, ratingText, readRating, reasonKey, remainingFrom, signed} from './online-logic.js';

const boot = bootData();
const t = onlineTranslator();
const learningStringsData = learningStrings();
const learningT = translator(learningStringsData);
const MUTE_PREFIX = 'chess-muted-';
const MOVES_ROW_MIN_FREE = 60;
const TONES = {win: 'won', loss: 'lost', draw: 'finished', aborted: 'finished'};
const CONNECTION_NOTES = ['reconnecting', 'unavailable', 'expired'];

const mount = document.querySelector('[data-chess-page="game"]');

function colorWord(letter) {
    return letter === 'w' ? 'white' : 'black';
}

function toMove(uci) {
    return {from: uci.slice(0, 2), to: uci.slice(2, 4), promotion: uci.slice(4, 5) || undefined};
}

function replay(uciList) {
    const chess = new Chess();
    const moves = [];
    uciList.forEach((uci) => {
        const made = chess.move(toMove(uci));
        moves.push({uci: made.lan, san: made.san});
    });
    return {chess, moves};
}

function storedState(stored) {
    const {moves} = replay(stored.moves);
    const side = (entry) => ({pid: entry.pid, handle: entry.handle || t('game.deleted_player'), ratings: null, before: entry.before, after: entry.after});
    return {
        id: stored.id,
        mode: stored.mode,
        rated: stored.rated,
        control: stored.control,
        ratingClass: stored.ratingClass,
        white: side(stored.white),
        black: side(stored.black),
        moves,
        status: 'over',
        result: stored.result,
        reason: stored.reason,
        clock: null,
        you: stored.you,
        arenaId: stored.arenaId,
        drawOfferBy: null,
        presence: {white: true, black: true},
        firstMoveMs: null,
    };
}

function mountGame() {
    const data = boot.data;
    const stored = data.stored;
    const live = !stored;
    const connection = live ? getConnection(boot) : null;
    const backUrl = boot.urls.hub;

    let g = null;
    let chess = new Chess();

    const shell = createPlayShell({
        mount,
        t: learningT,
        title: t('game.connecting_title'),
        backUrl,
        backLabel: t('game.back'),
        menuItems: [
            {
                state: () => (isSoundEnabled() ? {icon: 'volume-high', label: learningT('shell.sound_off')} : {icon: 'volume-off', label: learningT('shell.sound_on')}),
                run: () => setSoundEnabled(!isSoundEnabled()),
            },
            ...(live
                ? [{
                    state: () => (isMuted() ? {icon: 'volume-high', label: t('game.unmute_phrases')} : {icon: 'volume-off', label: t('game.mute_phrases')}),
                    run: () => setMuted(!isMuted()),
                }]
                : []),
        ],
    });
    shell.root.classList.add('chess-play--online');

    const evalBar = createEvalBar({t: learningT, digits: 0, labelKey: 'eval.material', scorePrefix: 'eval.material_'});
    shell.boardArea.prepend(evalBar.node);

    const notes = h('div', {class: 'chess-notes'});
    shell.coachBox.append(notes);
    const listHolder = h('div', {class: 'chess-online-moves'});
    const toggleNode = (extra) => h('button', {type: 'button', class: `chess-icon-btn chess-bordered chess-phrase-toggle ${extra}`, 'aria-expanded': 'false', 'aria-controls': 'chess-phrases', 'aria-label': t('game.phrases'), title: t('game.phrases')}, glyph('smile'));
    const phraseToggle = toggleNode('chess-phrase-toggle--moves');
    const phraseToggleHead = toggleNode('chess-phrase-toggle--head');
    shell.head.insertBefore(phraseToggleHead, shell.head.querySelector('.chess-wide-enter'));
    const moveList = createMoveList(listHolder, learningT);
    const rowsHolder = h('div', {class: 'chess-online-rows'});
    shell.moves.append(listHolder, rowsHolder, phraseToggle);
    const moveRows = createMoveRows(rowsHolder, learningT);

    function renderMoves(sans, last) {
        moveList.render(sans, last);
        moveRows.render(sans, last);
    }

    let board = null;
    let opponentStrip = null;
    let youStrip = null;
    let clockNodes = {white: null, black: null};
    const clocks = createClockModel();
    let lowAnnounced = {white: false, black: false};
    let pendingMove = false;
    let ratingMessage = null;
    let ratingReceived = !live;
    let result = null;
    let resultTimer = null;
    let confirmation = null;
    let resultView = 'main';
    let rematch = null;
    let rematchNotice = '';
    let blocked = false;
    let reportState = {status: 'idle'};
    let refusalTimer = null;
    let refusal = null;
    let away = null;
    let firstMoveAt = 0;
    let phraseTimers = {};
    let ended = false;
    let unavailable = false;
    let drawNotice = null;

    const drawButton = h('button', {type: 'button', class: 'chess-btn'}, t('game.draw'));
    const resignButton = h('button', {type: 'button', class: 'chess-btn chess-btn--danger'}, glyph('flag'), t('game.resign'));
    const resultButton = h('button', {type: 'button', class: 'chess-btn'}, glyph('trophy'), t('game.result'));
    const newGameLink = h('a', {class: 'chess-btn chess-btn--primary', href: backUrl}, glyph('play-circle'), t('game.new_game'));
    const phrases = h('div', {class: 'chess-phrases', id: 'chess-phrases', role: 'group', 'aria-label': t('game.phrases')});
    PHRASES.forEach((code) => {
        phrases.append(h('button', {type: 'button', class: 'chess-btn chess-btn--phrase', 'data-phrase': code, onClick: () => sendPhrase(code)}, t(`phrases.${code}`)));
    });

    function mutedKey() {
        return `${MUTE_PREFIX}${opponentOf() ? opponentOf().pid : ''}`;
    }
    function isMuted() {
        return readStored(mutedKey(), '0') === '1';
    }
    function setMuted(value) {
        writeStored(mutedKey(), value ? '1' : '0');
    }

    function you() {
        return g ? g.you : 'white';
    }
    function opponentColor() {
        return you() === 'white' ? 'black' : 'white';
    }
    function opponentOf() {
        return g ? g[opponentColor()] : null;
    }
    function myTurn() {
        return Boolean(g) && g.status === 'active' && colorWord(chess.turn()) === you();
    }
    function active() {
        return Boolean(g) && g.status === 'active';
    }

    let titleParts = null;

    function fitMoves() {
        shell.root.classList.remove('chess-play--moves-fit');
        if (!window.matchMedia('(orientation: landscape) and (max-height: 419.98px)').matches) {
            return;
        }
        const free = shell.bottom.getBoundingClientRect().top - shell.top.getBoundingClientRect().bottom;
        if (free >= MOVES_ROW_MIN_FREE) {
            shell.root.classList.add('chess-play--moves-fit');
        }
    }

    function fitTitle() {
        fitMoves();
        if (!titleParts) {
            return;
        }
        const node = shell.titleNode;
        node.classList.remove('chess-title--short');
        if (node.scrollWidth > node.clientWidth + 1) {
            node.classList.add('chess-title--short');
        }
    }

    function paintTitle(state) {
        const control = state.control === 'none' ? t('controls.none') : state.control;
        titleParts = {
            full: h('span', {class: 'chess-title__full'}, titleFor(state)),
            short: h('span', {class: 'chess-title__short', 'aria-hidden': 'true'}, control),
        };
        shell.titleNode.replaceChildren(titleParts.full, titleParts.short);
        fitTitle();
    }

    window.addEventListener('resize', fitTitle);

    function titleFor(state) {
        const key = state.mode === 'arena' ? 'title_arena' : state.mode === 'friend' ? 'title_friend' : state.mode === 'challenge' ? 'title_challenge' : state.rated ? 'title_rated' : 'title_casual';
        return t(`game.${key}`, {control: state.control === 'none' ? t('controls.none') : state.control});
    }

    function playerMeta(color) {
        const player = g[color];
        if (player.ratings) {
            const entry = readRating(player.ratings, g.ratingClass);
            return entry.rating === null ? '' : t('game.rating_meta', {rating: ratingText(entry)});
        }
        return player.before ? t('game.rating_meta', {rating: String(player.before)}) : '';
    }

    function opponentMeta() {
        return active() && !myTurn() ? t('game.their_turn') : playerMeta(opponentColor());
    }

    function buildStrips() {
        const mine = you();
        const other = opponentColor();
        opponentStrip = strip({name: g[other].handle, meta: playerMeta(other), initial: initialLetter(g[other].handle)});
        youStrip = strip({name: g[mine].handle, meta: '', you: true, initial: initialLetter(g[mine].handle)});
        const clockNode = (extra, label) => h('span', {class: `chess-clock${extra}`, role: 'timer', 'aria-label': label}, h('span', {class: 'chess-clock__text'}, '0:00'), glyph('warning', 'chess-clock__warn'));
        clockNodes = {
            [other]: clockNode('', t('game.clock_opponent')),
            [mine]: clockNode(' chess-clock--you', t('game.clock_you')),
        };
        const hasClock = Boolean(g.clock);
        if (hasClock) {
            opponentStrip.node.append(clockNodes[other]);
            youStrip.node.append(clockNodes[mine]);
        }
        shell.top.replaceChildren(opponentStrip.node);
        shell.bottom.replaceChildren(youStrip.node);
    }

    function markState(from, to) {
        board.markLast(from, to);
        if (chess.isCheck()) {
            board.markCheck(chess.findPiece({type: 'k', color: chess.turn()})[0]);
        } else {
            board.markCheck(null);
        }
    }

    function legalTargets(square) {
        if (!myTurn() || pendingMove) {
            return [];
        }
        return chess.moves({square, verbose: true}).reduce((list, move) => {
            const existing = list.find((entry) => entry.to === move.to);
            if (existing) {
                existing.promotion = existing.promotion || Boolean(move.promotion);
                return list;
            }
            list.push({to: move.to, capture: Boolean(move.captured), promotion: Boolean(move.promotion)});
            return list;
        }, []);
    }

    function syncBoardInput() {
        if (!board || !g) {
            return;
        }
        const connected = !live || connection.isConnected();
        board.setMovable(g.status === 'active' ? {color: you(), targets: legalTargets} : null);
        board.lock(!connected || !active() || pendingMove);
    }

    function showRefusal(text) {
        refusal = text;
        clearTimeout(refusalTimer);
        refusalTimer = setTimeout(() => {
            refusal = null;
            paintNotes();
        }, 6000);
        shell.announce(text);
        paintNotes();
    }

    function firstMoveLeft() {
        if (!g || g.firstMoveMs === null || g.firstMoveMs === undefined || g.moves.length >= 2 || !active()) {
            return null;
        }
        return remainingFrom(g.firstMoveMs, firstMoveAt, performance.now());
    }

    function awayLeft() {
        return away ? remainingFrom(away.awayMs, away.at, performance.now()) : 0;
    }

    function noteCard(kind, children) {
        return h('div', {class: `chess-note chess-note--${kind}`}, ...children);
    }

    function paintNotes() {
        notes.replaceChildren();
        if (!g) {
            return;
        }
        if (unavailable) {
            notes.append(noteCard('warn', [glyph('warning'), h('div', {}, h('p', {class: 'chess-note__title'}, t('game.gone_title')), h('p', {class: 'chess-note__text'}, t('game.gone_text')), h('a', {class: 'chess-btn', href: boot.urls.history}, t('game.to_history')))]));
        }
        if (active() && g.drawOfferBy === opponentColor()) {
            notes.append(noteCard('info', [
                glyph('info'),
                h('div', {}, h('p', {class: 'chess-note__title'}, t('game.draw_offered_title')), h('p', {class: 'chess-note__text'}, t('game.draw_offered_text')), h('div', {class: 'chess-note__buttons'}, h('button', {type: 'button', class: 'chess-btn chess-btn--soft', onClick: () => answerDraw('accept')}, glyph('check'), t('game.draw_accept')), h('button', {type: 'button', class: 'chess-btn', onClick: () => answerDraw('decline')}, glyph('x'), t('game.draw_decline')))),
            ]));
        }
        if (active() && away && !g.presence[opponentColor()]) {
            notes.append(noteCard('warn', [glyph('clock'), h('p', {class: 'chess-note__text', role: 'status', 'data-away': ''}, t('game.away', {time: formatClock(awayLeft())}))]));
        }
        const first = firstMoveLeft();
        if (first !== null && myTurn()) {
            notes.append(noteCard('info', [glyph('clock'), h('p', {class: 'chess-note__text', 'data-first': ''}, t('game.first_move', {time: formatClock(first)}))]));
        }
        if (drawNotice) {
            notes.append(noteCard('info', [glyph('info'), h('p', {class: 'chess-note__text', role: 'status'}, drawNotice)]));
        }
        if (refusal) {
            notes.append(noteCard('warn', [glyph('info'), h('p', {class: 'chess-note__text', role: 'alert'}, refusal)]));
        }
        if (ended && result && result.result === 'aborted') {
            notes.append(noteCard('info', [glyph('info'), h('div', {}, h('p', {class: 'chess-note__title'}, t('game.aborted_title')), h('p', {class: 'chess-note__text'}, t('game.aborted_text')))]));
        }
    }

    function paintTurn() {
        if (!g || !youStrip) {
            return;
        }
        const mine = myTurn();
        youStrip.showTurn(mine);
        youStrip.setMeta(mine ? t('game.your_turn') : '');
        opponentStrip.setMeta(opponentMeta());
        ['white', 'black'].forEach((color) => {
            const node = clockNodes[color];
            if (!node) {
                return;
            }
            const running = clocks.isRunning() && active() && colorWord(chess.turn()) === color && g.moves.length >= 2;
            node.classList.toggle('chess-clock--running', running);
        });
    }

    function paintActions() {
        shell.actions.replaceChildren();
        if (!g) {
            shell.actions.hidden = true;
            return;
        }
        shell.actions.hidden = false;
        if (g.status === 'over') {
            const rematchLink = g.mode === 'arena' && g.arenaId ? h('a', {class: 'chess-btn chess-btn--primary', href: fillTemplate(boot.urls.arena, g.arenaId)}, glyph('trophy'), t('game.to_arena')) : newGameLink;
            shell.actions.append(resultButton, rematchLink);
            return;
        }
        const offered = g.drawOfferBy === you();
        const connected = !live || connection.isConnected();
        drawButton.disabled = !live || !connected || offered || g.moves.length < 2;
        drawButton.lastChild.textContent = offered ? t('game.draw_sent') : t('game.draw');
        const abortMode = g.moves.length < 2 && g.mode !== 'arena';
        resignButton.disabled = !connected;
        resignButton.lastChild.textContent = abortMode ? t('game.abort') : t('game.resign');
        phrases.querySelectorAll('button[data-phrase]').forEach((button) => {
            button.disabled = !connected;
        });
        resignButton.dataset.mode = abortMode ? 'abort' : 'resign';
        shell.actions.append(drawButton, resignButton, phrases);
    }

    function paintClocks() {
        if (!g || !g.clock) {
            return;
        }
        const now = performance.now();
        ['white', 'black'].forEach((color) => {
            const left = clocks.read(color, now);
            const node = clockNodes[color];
            if (left === null || !node) {
                return;
            }
            const text = formatClock(left);
            const textNode = node.firstChild;
            if (textNode.textContent !== text) {
                textNode.textContent = text;
            }
            const low = left < LOW_CLOCK_MS && active();
            node.classList.toggle('chess-clock--low', low);
            if (low && !lowAnnounced[color]) {
                lowAnnounced[color] = true;
                if (color === you()) {
                    showRefusal(t('game.low_you'));
                } else {
                    shell.announce(t('game.low_opponent'));
                }
            }
            if (!low) {
                lowAnnounced[color] = false;
            }
        });
        const away$ = notes.querySelector('[data-away]');
        if (away$) {
            away$.textContent = t('game.away', {time: formatClock(awayLeft())});
        }
        const first = firstMoveLeft();
        const first$ = notes.querySelector('[data-first]');
        if (first$ && first !== null) {
            first$.textContent = t('game.first_move', {time: formatClock(first)});
        }
    }

    function paintAll() {
        if (g) {
            evalBar.setOrientation(g.you);
            shell.root.dataset.you = g.you;
            shell.root.dataset.status = g.status;
            shell.root.dataset.ply = String(g.moves.length);
        }
        evalBar.setMaterial(chess.fen());
        paintTurn();
        paintActions();
        paintNotes();
        syncBoardInput();
        paintClocks();
        fitMoves();
    }

    function setClock(clock) {
        clocks.set(clock || null, colorWord(chess.turn()), performance.now());
        lowAnnounced = {white: false, black: false};
    }

    function applyState(state) {
        const first = !g;
        const before = g;
        g = state;
        const replayed = replay(state.moves.map((move) => move.uci));
        chess = replayed.chess;
        g.moves = replayed.moves;
        if (first || !before || before.you !== state.you) {
            buildStrips();
            if (board) {
                board.setOrientation(state.you);
            }
        }
        paintTitle(state);
        if (!board) {
            board = createBoard({
                element: shell.boardHost,
                orientation: state.you,
                fen: chess.fen(),
                strings: learningStringsData.board,
                onMove: onPlayerMove,
                onRefuse: onRefuse,
            });
        } else {
            board.setPosition(chess.fen(), false);
        }
        const last = chess.history({verbose: true}).slice(-1)[0];
        markState(last ? last.from : null, last ? last.to : null);
        renderMoves(g.moves.map((move) => move.san), g.moves.length - 1);
        setClock(state.clock);
        firstMoveAt = performance.now();
        const away$ = state.presence ? state.presence[opponentColor()] === false : false;
        if (!away$) {
            away = null;
        }
        pendingMove = false;
        if (state.status === 'over') {
            finishGame(state.result, state.reason, false);
        } else {
            ended = false;
        }
        paintAll();
    }

    async function resync() {
        const answer = await connection.emit('game:sync', {id: data.id});
        if (answer.ok) {
            unavailable = false;
            applyState(answer.data);
        } else if (answer.code === 'not_found') {
            unavailable = true;
            if (!g) {
                g = {
                    id: data.id,
                    mode: 'quick',
                    rated: false,
                    control: 'none',
                    white: {pid: '', handle: '…', ratings: null},
                    black: {pid: '', handle: '…', ratings: null},
                    moves: [],
                    status: 'over',
                    result: 'aborted',
                    reason: 'aborted',
                    clock: null,
                    you: 'white',
                    drawOfferBy: null,
                    presence: {white: true, black: true},
                };
                buildStrips();
                shell.setTitle(t('game.gone_title'));
                board = createBoard({element: shell.boardHost, orientation: 'white', fen: START_FEN, strings: learningStringsData.board});
                board.lock(true);
                shell.actions.hidden = true;
            }
            paintNotes();
        } else if (answer.code !== 'offline') {
            showRefusal(refusalText(t, answer.code));
        }
    }

    function applyOwnOrOpponentMove(packet) {
        const decision = classifyPacket(g.moves.length, packet.ply);
        const lastKnown = g.moves[g.moves.length - 1];
        if (packet.ply === g.moves.length && lastKnown && lastKnown.uci === packet.uci) {
            setClock(packet.clock);
            firstMoveAt = performance.now();
            if (packet.firstMoveMs !== undefined) {
                g.firstMoveMs = packet.firstMoveMs;
            }
            paintAll();
            return;
        }
        if (decision === 'ignore') {
            return;
        }
        if (decision === 'resync') {
            resync();
            return;
        }
        let made;
        try {
            made = chess.move(toMove(packet.uci));
        } catch (error) {
            resync();
            return;
        }
        g.moves.push({uci: made.lan, san: made.san});
        if (g.drawOfferBy && g.drawOfferBy !== colorWord(made.color)) {
            g.drawOfferBy = null;
        }
        board.setPosition(chess.fen(), true);
        markState(made.from, made.to);
        renderMoves(g.moves.map((move) => move.san), g.moves.length - 1);
        setClock(packet.clock);
        g.firstMoveMs = packet.firstMoveMs === undefined ? null : packet.firstMoveMs;
        firstMoveAt = performance.now();
        playSound(soundForMove({captured: Boolean(made.captured), check: chess.isCheck(), over: chess.isGameOver()}));
        shell.announce(`${t('game.opponent_played', {move: made.san})}${chess.isCheck() ? ` ${t('game.check')}` : ''}`);
        paintAll();
    }

    async function onPlayerMove(move) {
        if (!myTurn() || pendingMove || !live) {
            return false;
        }
        const ply = g.moves.length;
        let made;
        try {
            made = chess.move({from: move.from, to: move.to, promotion: move.promotion || undefined});
        } catch (error) {
            return false;
        }
        const uci = made.lan;
        g.moves.push({uci, san: made.san});
        pendingMove = true;
        board.setPosition(chess.fen(), true);
        markState(made.from, made.to);
        renderMoves(g.moves.map((entry) => entry.san), g.moves.length - 1);
        playSound(soundForMove({captured: Boolean(made.captured), check: chess.isCheck(), over: chess.isGameOver()}));
        shell.announce(`${t('game.you_played', {move: made.san})}${chess.isCheck() ? ` ${t('game.check')}` : ''}`);
        paintAll();
        const answer = await connection.emit('game:move', {id: data.id, ply, uci});
        pendingMove = false;
        if (!answer.ok) {
            showRefusal(answer.code === 'stale_ply' || answer.code === 'illegal' || answer.code === 'not_your_turn' ? t(`errors.${answer.code}`) : refusalText(t, answer.code));
            await resync();
        } else {
            syncBoardInput();
            paintTurn();
        }
        return true;
    }

    function onRefuse({from, to}) {
        if (!g || g.status !== 'active') {
            return;
        }
        if (!myTurn()) {
            showRefusal(t('game.not_your_turn'));
            return;
        }
        const code = explainRefusal(chess.fen(), from, to);
        showRefusal(learningT(`bot.refusal.${code}`));
    }

    async function simple(event, payload) {
        const answer = await connection.emit(event, {id: data.id, ...payload});
        if (!answer.ok) {
            showRefusal(refusalText(t, answer.code));
        }
        return answer;
    }

    async function answerDraw(action) {
        await simple('game:draw', {action});
    }

    function confirmDialog({title, text, confirmLabel, onConfirm}) {
        const dialog = h(
            'dialog',
            {class: 'chess-dialog', 'aria-labelledby': 'chess-confirm-title'},
            h('h2', {class: 'chess-dialog__title', id: 'chess-confirm-title'}, title),
            h('p', {class: 'chess-dialog__text'}, text),
            h('div', {class: 'chess-dialog__buttons'}, h('button', {type: 'button', class: 'chess-btn chess-btn--danger', 'data-confirm': '', onClick: () => {
                closeDialog(dialog);
                onConfirm();
            }}, confirmLabel), h('button', {type: 'button', class: 'chess-btn', 'data-cancel': '', onClick: () => closeDialog(dialog)}, t('game.cancel'))),
        );
        dialog.addEventListener('close', () => {
            dialog.remove();
            if (confirmation === dialog) {
                confirmation = null;
            }
        });
        document.body.append(dialog);
        confirmation = dialog;
        openDialog(dialog);
        dialog.querySelector('[data-cancel]').focus();
    }

    drawButton.addEventListener('click', () => simple('game:draw', {action: 'offer'}));
    resignButton.addEventListener('click', () => {
        if (resignButton.dataset.mode === 'abort') {
            confirmDialog({title: t('game.abort_title'), text: t('game.abort_text'), confirmLabel: t('game.abort'), onConfirm: () => simple('game:abort', {})});
            return;
        }
        confirmDialog({title: t('game.resign_title'), text: t('game.resign_text'), confirmLabel: t('game.resign'), onConfirm: () => simple('game:resign', {})});
    });
    resultButton.addEventListener('click', () => openResult());

    function setPhrases(open, focusTarget) {
        phrases.classList.toggle('is-open', open);
        [phraseToggle, phraseToggleHead].forEach((node) => node.setAttribute('aria-expanded', String(open)));
        if (open) {
            const first = phrases.querySelector('button');
            if (first) {
                first.focus();
            }
        } else if (focusTarget) {
            focusTarget.focus();
        }
    }
    [phraseToggle, phraseToggleHead].forEach((node) => node.addEventListener('click', () => setPhrases(!phrases.classList.contains('is-open'))));
    shell.root.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && phrases.classList.contains('is-open')) {
            setPhrases(false, getComputedStyle(phraseToggleHead).display === 'none' ? phraseToggle : phraseToggleHead);
        }
    });
    if (!live) {
        phraseToggle.hidden = true;
        phraseToggleHead.hidden = true;
    }

    async function sendPhrase(code) {
        const answer = await simple('game:phrase', {code});
        if (answer.ok) {
            setPhrases(false, null);
        }
    }

    function showPhrase(by, code) {
        const mine = by === you();
        if (!mine && isMuted()) {
            return;
        }
        const target = mine ? youStrip : opponentStrip;
        target.setMeta(`“${t(`phrases.${code}`)}”`);
        clearTimeout(phraseTimers[by]);
        phraseTimers[by] = setTimeout(() => {
            target.setMeta(mine ? (myTurn() ? t('game.your_turn') : '') : opponentMeta());
        }, 5000);
        if (!mine) {
            shell.announce(t('game.phrase_heard', {handle: g[by].handle, phrase: t(`phrases.${code}`)}));
        }
    }

    function finishGame(resultValue, reason, announce = true) {
        const wasOver = ended;
        ended = true;
        g.status = 'over';
        g.result = resultValue;
        g.reason = reason;
        result = {result: resultValue, reason};
        clocks.set(g.clock ? {white: clocks.read('white', performance.now()), black: clocks.read('black', performance.now()), running: false} : null, 'white', performance.now());
        syncBoardInput();
        if (wasOver) {
            return;
        }
        board.cancelPromotion();
        if (confirmation) {
            closeDialog(confirmation);
        }
        if (announce) {
            playSound('end');
            const outcome = outcomeFor(resultValue, you());
            shell.announce(`${t(`result.${outcome}`)}. ${t(reasonKey(outcome, reason))}`);
        }
        resultTimer = window.setTimeout(() => openResult(), announce ? 500 : 0);
    }

    function ratingResult(outcome) {
        const none = {rating: null, change: null};
        if (outcome === 'aborted') {
            return {text: t('result.rating_none_aborted'), facts: none};
        }
        if (!g.rated) {
            return {text: t(live && g.mode !== 'friend' && g.mode !== 'challenge' ? 'result.rating_none' : 'result.rating_casual'), facts: none};
        }
        const player = g[you()];
        const rating = player.ratings ? readRating(player.ratings, g.ratingClass).rating : player.before;
        if (!ratingReceived && ratingExpected(g)) {
            return {text: '', counting: t('result.rating_counting'), facts: {rating, change: rating === null ? null : '…'}};
        }
        const summary = ratingSummary(ratingMessage ? ratingMessage.note : null, ratingMessage ? ratingMessage[you()] : null);
        if (summary.kind === 'moved') {
            return {
                text: '',
                facts: {rating: summary.delta === 0 ? summary.after : `${summary.before} → ${summary.after}`, change: signed(summary.delta)},
                direction: summary.delta > 0 ? 'up' : summary.delta < 0 ? 'down' : 'flat',
            };
        }
        return {text: t(summary.kind === 'note' ? `result.note_${summary.note}` : 'result.rating_none'), facts: {rating, change: null}};
    }

    async function submitReport() {
        const {value: reason} = endReport.querySelector(':checked');
        reportState.status = 'sending';
        refreshResult();
        const url = fillTemplate(boot.urls.report, data.id);
        let status = 0;
        for (let attempt = 0; attempt < 3; attempt += 1) {
            try {
                const response = await postJson(url, {reason});
                status = response.status;
            } catch (error) {
                status = 0;
            }
            if (status === 200 || status === 201) {
                break;
            }
            if (status !== 404) {
                break;
            }
            await new Promise((resolve) => setTimeout(resolve, 1500 * (attempt + 1)));
        }
        reportState.status = status === 200 || status === 201 ? 'sent' : status === 404 ? 'not_saved' : status === 429 ? 'limited' : 'failed';
        refreshResult();
    }

    async function blockOpponent() {
        const other = opponentOf();
        if (!other || !other.pid) {
            return;
        }
        let ok = false;
        try {
            const response = await postJson(`${boot.urls.blocks}/${encodeURIComponent(other.pid)}`, {});
            ok = response.ok;
        } catch (error) {
            ok = false;
        }
        blockStatus = ok ? 'done' : 'failed';
        if (ok) {
            blocked = true;
            if (rematch && rematch.by === opponentColor()) {
                rematchAction('decline');
            }
            if (connection) {
                await connection.refreshNow();
            }
        }
        refreshResult();
    }
    let blockStatus = 'idle';

    async function openReviewFlow() {
        const [reviewModule, engineModule] = await Promise.all([import('./review.js'), import('./engine.js')]);
        resultWindow.close();
        leaveResult();
        reviewModule.openReview({
            moves: g.moves.map((move) => move.uci),
            color: you(),
            t: learningT,
            board,
            host: document.body,
            createEngine: () => engineModule.createEngine(),
        });
    }

    async function rematchAction(action) {
        const answer = await connection.emit('game:rematch', {id: data.id, action});
        if (!answer.ok) {
            rematchNotice = refusalText(t, answer.code);
            refreshResult();
        }
    }

    const resultRoot = document.getElementById('chessResult');
    const part = (name) => resultRoot.querySelector(`[data-chess-${name}]`);
    const endMain = part('end="main"');
    const endReport = part('end="report"');
    const safety = part('safety');
    const reasons = part('reasons');
    const nextLink = part('next');
    const rematchButton = part('rematch');
    const declineButton = part('decline');
    const reviewButton = part('review');
    const reportButton = part('report');
    const blockButton = part('block');
    const sendButton = part('send');
    const backButton = part('back');
    const resultWindow = createResultWindow(resultRoot, {confetti: live, layerAbove: dialogIsOpen, onClose: leaveResult});

    function leaveResult() {
        paintAll();
        resultButton.focus({preventScroll: true});
    }

    function setText(node, text) {
        if (node.textContent !== text) {
            node.textContent = text;
        }
    }

    function setNote(name, text, kind = '') {
        const node = part(`note="${name}"`);
        setText(node.lastElementChild, text);
        node.hidden = text === '';
        node.dataset.kind = kind;
    }

    function setAllowed(button, allowed) {
        button.setAttribute('aria-disabled', String(!allowed));
    }

    function onPress(button, run) {
        button.addEventListener('click', () => {
            if (button.getAttribute('aria-disabled') !== 'true') {
                run();
            }
        });
    }

    function paintRematch(canRematch) {
        const connected = live && connection.isConnected();
        const offered = Boolean(rematch) && rematch.by === opponentColor();
        const waiting = Boolean(rematch) && rematch.by === you();
        rematchButton.hidden = !canRematch;
        declineButton.hidden = !canRematch || !offered;
        nextLink.classList.toggle('game-result__action--main', declineButton.hidden);
        rematchButton.classList.toggle('game-result__action--main', !declineButton.hidden);
        setText(rematchButton.lastElementChild, t(offered ? 'result.rematch_accept' : waiting ? 'result.rematch_waiting' : 'result.rematch'));
        setAllowed(rematchButton, connected && !waiting);
        setAllowed(declineButton, connected);
    }

    function paintResultNotes(rating) {
        const status = live ? connection.getStatus() : 'connected';
        const handle = opponentOf().handle;
        setNote('connection', CONNECTION_NOTES.includes(status) ? t(`conn.${status}`) : '', 'warn');
        setNote('counting', rating.counting || '');
        setNote('rating', rating.text);
        setNote('rematch', rematch && rematch.by === opponentColor() && !blocked ? t('result.rematch_offered', {handle}) : rematchNotice);
        setNote('block', blockStatus === 'idle' ? '' : blockStatus === 'done' ? t('result.block_done', {handle}) : t('result.block_failed'), blockStatus === 'done' ? 'ok' : 'warn');
    }

    function paintReport() {
        const {status} = reportState;
        const text = {
            sent: t('result.report_sent'),
            not_saved: t('result.report_not_saved'),
            failed: t('result.report_failed'),
            limited: t('result.report_limited'),
        }[status] || '';
        setNote('report', text, status === 'sent' ? 'ok' : 'warn');
        setText(sendButton.lastElementChild, t(status === 'sending' ? 'result.report_sending' : status === 'idle' ? 'result.report_send' : 'result.report_retry'));
        setAllowed(sendButton, status !== 'sending');
    }

    function paintResult() {
        const outcome = outcomeFor(g.result, you());
        const other = opponentOf();
        const met = g.result !== 'aborted' && Boolean(other && other.pid);
        const reporting = resultView === 'report';
        const rating = ratingResult(outcome);
        const held = document.activeElement;

        resultWindow.update(reporting
            ? {tone: 'finished', title: t('result.report_title', {handle: other.handle}), message: reportState.status === 'sent' ? '' : t('result.report_reason'), facts: {rating: null, change: null}}
            : {tone: TONES[outcome], title: t(`result.${outcome}`), message: t(reasonKey(outcome, g.reason)), facts: rating.facts});
        resultRoot.querySelector('[data-result-fact="change"]').dataset.direction = rating.direction || 'flat';

        endMain.hidden = reporting;
        endReport.hidden = !reporting;
        safety.hidden = !met;
        setAllowed(reportButton, ratingReceived);
        reportButton.title = ratingReceived ? '' : t('result.report_wait');
        setAllowed(blockButton, !blocked);
        setText(blockButton.lastElementChild, t(blocked ? 'result.blocked' : 'result.block'));

        paintResultNotes(rating);
        paintRematch(!reporting && live && g.mode !== 'arena' && met && !blocked);
        paintReport();
        nextLink.hidden = reporting;
        reviewButton.hidden = reporting || g.moves.length < 4;
        reasons.hidden = reportState.status === 'sent';
        sendButton.hidden = !reporting || reportState.status === 'sent';
        backButton.hidden = !reporting;
        nextLink.toggleAttribute('data-result-main', !reporting);
        sendButton.toggleAttribute('data-result-main', reporting);

        if (resultRoot.contains(held) && held.closest('[hidden]')) {
            const following = reporting ? backButton : [rematchButton, nextLink].find((button) => !button.hidden);
            following.focus({preventScroll: true});
        }
    }

    function refreshResult() {
        if (g && resultWindow.isOpen) {
            paintResult();
        }
    }

    function showView(view) {
        resultView = view;
        paintResult();
        if (view === 'report') {
            endReport.querySelector(':checked').focus({preventScroll: true});
        } else {
            reportButton.focus({preventScroll: true});
        }
    }

    onPress(rematchButton, () => rematchAction(rematch ? 'accept' : 'offer'));
    onPress(declineButton, () => rematchAction('decline'));
    onPress(reviewButton, openReviewFlow);
    onPress(blockButton, blockOpponent);
    onPress(reportButton, () => {
        reportState = {status: 'idle'};
        showView('report');
    });
    onPress(sendButton, submitReport);
    onPress(backButton, () => showView('main'));

    function openResult() {
        if (!g || g.status !== 'over') {
            return;
        }
        window.clearTimeout(resultTimer);
        if (resultWindow.isOpen) {
            return;
        }
        if (g.mode === 'arena' && g.arenaId) {
            nextLink.href = fillTemplate(boot.urls.arena, g.arenaId);
            nextLink.firstElementChild.replaceWith(glyph('trophy'));
            setText(nextLink.lastElementChild, t('game.to_arena'));
        }
        resultView = 'main';
        paintResult();
        resultWindow.open();
    }

    if (live) {
        createStatusBanner({t, boot, connection});
        connection.onStatus(() => {
            syncBoardInput();
            paintActions();
            refreshResult();
        });
        connection.on('session:state', () => resync());
        connection.on('game:state', (state) => {
            if (state.id === data.id) {
                applyState(state);
            }
        });
        connection.on('game:move', (packet) => {
            if (g && packet.id === data.id && g.status === 'active') {
                applyOwnOrOpponentMove(packet);
            }
        });
        connection.on('game:presence', (packet) => {
            if (!g || packet.id !== data.id) {
                return;
            }
            g.presence[packet.color] = packet.online;
            if (packet.color === opponentColor()) {
                away = packet.online ? null : {awayMs: Number(packet.awayMs) || 0, at: performance.now()};
                if (!packet.online) {
                    shell.announce(t('game.away_announce'));
                }
            }
            paintNotes();
        });
        connection.on('game:draw', (packet) => {
            if (!g || packet.id !== data.id) {
                return;
            }
            if (packet.action === 'offer') {
                g.drawOfferBy = packet.by;
                drawNotice = null;
                if (packet.by === opponentColor()) {
                    shell.announce(t('game.draw_offered_title'));
                }
            } else {
                g.drawOfferBy = null;
                const declinedByOpponent = packet.action === 'decline' && packet.by === opponentColor();
                const expiredOwn = packet.action === 'expire' && packet.by === you();
                if (declinedByOpponent || expiredOwn) {
                    drawNotice = declinedByOpponent ? t('game.draw_declined') : t('game.draw_expired');
                    shell.announce(drawNotice);
                    setTimeout(() => {
                        drawNotice = null;
                        paintNotes();
                    }, 6000);
                }
            }
            paintAll();
        });
        connection.on('game:phrase', (packet) => {
            if (g && packet.id === data.id && PHRASES.includes(packet.code)) {
                showPhrase(packet.by, packet.code);
            }
        });
        connection.on('game:over', (packet) => {
            if (g && packet.id === data.id && g.status === 'active') {
                finishGame(packet.result, packet.reason, true);
                paintAll();
            }
        });
        connection.on('game:rating', (packet) => {
            if (!g || packet.id !== data.id) {
                return;
            }
            ratingMessage = packet;
            ratingReceived = true;
            refreshResult();
        });
        connection.on('game:rematch', (packet) => {
            if (!g || packet.id !== data.id) {
                return;
            }
            if (packet.action === 'offer') {
                rematch = {by: packet.by};
                rematchNotice = '';
                if (packet.by === opponentColor()) {
                    shell.announce(t('result.rematch_offered', {handle: opponentOf().handle}));
                }
            } else {
                rematch = null;
                rematchNotice = packet.action === 'decline' ? (packet.by === opponentColor() ? t('result.rematch_declined') : '') : t('result.rematch_expired');
            }
            refreshResult();
        });
        connection.on('game:start', (packet) => {
            window.location.assign(fillTemplate(boot.urls.game, packet.id));
        });
    } else {
        const state = storedState(stored);
        ratingMessage = {
            note: stored.note,
            white: stored.white.before !== null && stored.white.after !== null ? {before: stored.white.before, after: stored.white.after} : null,
            black: stored.black.before !== null && stored.black.after !== null ? {before: stored.black.before, after: stored.black.after} : null,
        };
        applyState(state);
    }

    window.setInterval(() => {
        paintClocks();
        if (g && live && g.status === 'active' && away && awayLeft() <= 0) {
            away = null;
        }
    }, 250);

    window.addEventListener('pagehide', () => {
        shell.destroy();
    });
}

if (mount) {
    mountGame();
}
