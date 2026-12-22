import './base.css';
import './learning.css';
import {Chess} from 'chess.js';
import {createBoard, START_FEN} from './board.js';
import {createEngine} from './engine.js';
import {ANALYSIS, chooseMove, levelConfig, lineScore} from './bot-policy.js';
import {explainMove, explainRefusal} from './coach.js';
import {isSoundEnabled, playSound, setSoundEnabled, soundForMove} from './sound.js';
import {createMoveList, createPlayShell, strip, coachCard} from './play-shell.js';
import {bootData, closeDialog, h, icon, learningStrings, openDialog, translator} from './dom.js';
import {createEvalBar} from './evalbar.js';

const DANGER_LOSS = 200;
const SLOW_MOVE_MS = 5000;
const EVAL = {depth: 11, movetime: 400};
const strings = learningStrings();
const t = translator(strings);
const boot = bootData();

function mountGame(mount) {
    const params = new URLSearchParams(window.location.search);
    const level = Math.min(6, Math.max(1, Number(params.get('level')) || 2));
    const playerColor = params.get('color') === 'black' ? 'black' : 'white';
    const guidance = {hint: params.get('hint') !== '0', warn: params.get('warn') !== '0', take: params.get('take') !== '0', evalbar: params.get('eval') !== '0'};
    const mine = playerColor === 'white' ? 'w' : 'b';
    const setupUrl = `${boot.urls.hub}?setup=computer`;
    const levelName = t(`bot.levels.${level}.name`);

    const shell = createPlayShell({
        mount,
        t,
        title: t('bot.game_title', {level}),
        backUrl: setupUrl,
        backLabel: t('shell.back_to_setup'),
        coach: true,
        menuItems: [
            {icon: 'refresh', label: t('bot.new_game'), run: () => window.location.reload()},
            {icon: 'arrow-left', label: t('bot.change_level'), run: () => window.location.assign(setupUrl)},
            {
                state: () => (isSoundEnabled() ? {icon: 'volume-high', label: t('shell.sound_off')} : {icon: 'volume-off', label: t('shell.sound_on')}),
                run: () => setSoundEnabled(!isSoundEnabled()),
            },
        ],
    });

    const evalBar = guidance.evalbar ? createEvalBar({t}) : null;
    if (evalBar) {
        evalBar.setOrientation(playerColor);
        shell.boardArea.prepend(evalBar.node);
    }

    const opponent = strip({name: t('bot.computer'), meta: t('bot.computer_meta', {name: levelName}), initial: t('bot.computer').charAt(0)});
    const you = strip({name: t('bot.you'), meta: '', you: true, initial: t('bot.you').charAt(0)});
    shell.top.append(opponent.node);
    shell.bottom.append(you.node);

    const moveList = createMoveList(shell.moves, t);
    const chess = new Chess();
    const uciMoves = [];
    const sans = [];
    let board = null;
    let engine = null;
    let generation = 0;
    let thinking = false;
    let over = false;
    let hintState = null;
    let pre = null;
    let pendingDanger = null;

    const hintButton = h('button', {type: 'button', class: 'chess-btn chess-btn--primary', disabled: true}, icon('lightbulb'), t('bot.hint'));
    const takeButton = h('button', {type: 'button', class: 'chess-btn', disabled: true}, icon('undo'), t('bot.take_back'));
    const newButton = h('button', {type: 'button', class: 'chess-btn chess-btn--primary'}, icon('play-circle'), t('bot.new_game'));
    const reviewButton = h('button', {type: 'button', class: 'chess-btn'}, icon('ranking-star'), t('bot.review'));

    function renderActions() {
        shell.actions.replaceChildren();
        if (over) {
            shell.actions.append(reviewButton, newButton);
            shell.actions.removeAttribute('data-single');
            return;
        }
        const buttons = [];
        if (guidance.take) {
            buttons.push(takeButton);
        }
        if (guidance.hint) {
            buttons.push(hintButton);
        }
        shell.actions.hidden = buttons.length === 0;
        if (buttons.length === 1) {
            shell.actions.setAttribute('data-single', '');
        } else {
            shell.actions.removeAttribute('data-single');
        }
        shell.actions.append(...buttons);
    }

    function showCard(card) {
        shell.coachBox.replaceChildren(card || '');
        shell.coachBox.hidden = !card;
    }

    let evalGeneration = 0;

    async function refreshEval() {
        if (!evalBar) {
            return;
        }
        evalGeneration += 1;
        if (over) {
            evalBar.set(chess.isCheckmate() ? {mate: chess.turn() === 'w' ? -1 : 1} : {cp: 0}, 'w');
            return;
        }
        if (!engine) {
            return;
        }
        const token = evalGeneration;
        const fen = chess.fen();
        evalBar.pending();
        let lines = [];
        try {
            const result = await engine.analyse({fen, depth: EVAL.depth, multipv: 1, movetime: EVAL.movetime});
            lines = result.lines;
        } catch (error) {
            if (token === evalGeneration) {
                evalBar.setMaterial(fen);
            }
            return;
        }
        if (token !== evalGeneration) {
            return;
        }
        if (lines.length === 0) {
            evalBar.setMaterial(fen);
            return;
        }
        evalBar.set({cp: lines[0].cp, mate: lines[0].mate}, fen.split(' ')[1] === 'b' ? 'b' : 'w');
    }

    function clearGuidance() {
        hintState = null;
        pendingDanger = null;
        if (board) {
            board.clearArrows();
            board.mark('hint', []);
            board.mark('danger', []);
        }
        showCard(null);
    }

    function legalTargets(square) {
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

    function markState(from, to) {
        board.markLast(from, to);
        if (chess.isCheck()) {
            const king = chess.findPiece({type: 'k', color: chess.turn()})[0];
            board.markCheck(king);
        } else {
            board.markCheck(null);
        }
    }

    function updateTurn() {
        const playerTurn = chess.turn() === mine && !over;
        you.showTurn(playerTurn);
        you.setMeta(playerTurn ? t('shell.your_turn') : '');
        opponent.setMeta(thinking ? t('bot.thinking') : t('bot.computer_meta', {name: levelName}));
        takeButton.disabled = uciMoves.length === 0 || (guidance.take === false);
        hintButton.disabled = !playerTurn || !engine || thinking;
    }

    function enablePlayer() {
        board.setMovable({color: playerColor, targets: legalTargets});
        board.lock(false);
        updateTurn();
    }

    function lockPlayer() {
        board.lock(true);
    }

    function sentenceFor(result, reason) {
        if (result === 'draw') {
            return t(`bot.result.draw_${reason}`);
        }
        const playerWon = (result === 'white') === (playerColor === 'white');
        return t(playerWon ? `bot.result.win_${reason}` : `bot.result.loss_${reason}`);
    }

    function finish() {
        over = true;
        thinking = false;
        lockPlayer();
        let result = 'draw';
        let reason = 'draw';
        if (chess.isCheckmate()) {
            result = chess.turn() === 'w' ? 'black' : 'white';
            reason = 'checkmate';
        } else if (chess.isStalemate()) {
            reason = 'stalemate';
        } else if (chess.isInsufficientMaterial()) {
            reason = 'insufficient';
        } else if (chess.isThreefoldRepetition()) {
            reason = 'threefold';
        } else {
            reason = 'fifty';
        }
        renderActions();
        updateTurn();
        refreshEval();
        const text = sentenceFor(result, reason);
        shell.announce(text);
        const playerWon = result !== 'draw' && (result === 'white') === (playerColor === 'white');
        const heading = result === 'draw' ? t('bot.result.draw') : playerWon ? t('bot.result.win') : t('bot.result.loss');
        showCard(coachCard({icon: playerWon ? 'trophy' : 'info', title: heading, text, variant: playerWon ? 'good' : ''}));

        const dialog = h(
            'dialog',
            {class: 'chess-dialog', 'aria-labelledby': 'chess-result-title'},
            h('h2', {class: 'chess-dialog__title', id: 'chess-result-title'}, heading),
            h('p', {class: 'chess-dialog__text'}, text),
            h(
                'div',
                {class: 'chess-dialog__buttons'},
                h('button', {type: 'button', class: 'chess-btn chess-btn--primary', onClick: () => window.location.reload()}, icon('play-circle'), t('bot.new_game')),
                h('button', {type: 'button', class: 'chess-btn', onClick: () => {
                    closeDialog(dialog);
                    openReview();
                }}, icon('ranking-star'), t('bot.review')),
                h('button', {type: 'button', class: 'chess-btn', onClick: () => window.location.assign(setupUrl)}, icon('arrow-left'), t('bot.change_level')),
                h('button', {type: 'button', class: 'chess-btn', onClick: () => closeDialog(dialog)}, icon('x'), t('bot.close')),
            ),
        );
        dialog.addEventListener('close', () => dialog.remove());
        document.body.append(dialog);
        openDialog(dialog);
    }

    function applyMove(move, by) {
        const made = chess.move({from: move.from, to: move.to, promotion: move.promotion || undefined});
        uciMoves.push(made.lan);
        sans.push(made.san);
        board.setPosition(chess.fen(), true);
        markState(made.from, made.to);
        moveList.render(sans, sans.length - 1);
        const spoken = `${by === 'you' ? t('bot.you_played', {move: made.san}) : t('bot.computer_played', {move: made.san})}${chess.isCheck() ? ` ${t('bot.check')}` : ''}`;
        shell.announce(spoken);
        playSound(soundForMove({captured: Boolean(made.captured), check: chess.isCheck(), over: chess.isGameOver()}));
        if (by === 'bot') {
            refreshEval();
        } else if (evalBar) {
            evalBar.pending();
        }
        return made;
    }

    async function ensureEngine() {
        if (engine) {
            return;
        }
        engine = createEngine({
            onProgress: ({state, percent}) => {
                if (state === 'loading') {
                    showCard(coachCard({icon: 'info', title: t('bot.loading_title'), text: t('bot.loading_text', {percent: Math.round(percent * 100)})}));
                }
            },
        });
        try {
            await engine.start();
        } catch (error) {
            engine = null;
            throw error;
        }
        showCard(null);
    }

    function offerRetry(action, copy = null) {
        updateTurn();
        clearSlow();
        const title = copy ? copy.title : t('bot.engine_failed_title');
        const text = copy ? copy.text : t('bot.engine_failed_text');
        const retry = h('button', {type: 'button', class: 'chess-btn chess-btn--primary'}, icon('refresh'), t('bot.retry'));
        retry.addEventListener('click', () => {
            showCard(null);
            action();
        });
        showCard(coachCard({icon: 'warning', variant: 'warn', title, text, buttons: [retry]}));
        shell.announce(`${title}. ${text}`);
    }

    let slowTimer = null;
    let slowShown = false;

    function noteSlow(key = 'slow') {
        window.clearTimeout(slowTimer);
        slowTimer = window.setTimeout(() => {
            if (!thinking || !shell.coachBox.hidden) {
                return;
            }
            slowShown = true;
            const title = t(`bot.${key}_title`);
            showCard(coachCard({icon: 'info', title, text: t(`bot.${key}_text`)}));
            shell.announce(title);
        }, SLOW_MOVE_MS);
    }

    function clearSlow() {
        window.clearTimeout(slowTimer);
        slowTimer = null;
        if (slowShown) {
            slowShown = false;
            showCard(null);
        }
    }

    async function startPrefetch() {
        if (!engine || over || (!guidance.hint && !guidance.warn)) {
            pre = null;
            return;
        }
        const fen = chess.fen();
        const current = engine.analyse({fen, depth: ANALYSIS.depth, multipv: ANALYSIS.multipv, movetime: ANALYSIS.movetime}).then((result) => ({fen, ...result}));
        pre = current;
        current.catch(() => {});
    }

    async function botMove() {
        if (over || chess.turn() === mine) {
            return;
        }
        const token = ++generation;
        thinking = true;
        lockPlayer();
        updateTurn();
        try {
            await ensureEngine();
        } catch (error) {
            thinking = false;
            offerRetry(() => botMove());
            return;
        }
        const config = levelConfig(level);
        const legal = chess.moves({verbose: true}).map((move) => move.lan);
        let uci = null;
        noteSlow('slow');
        try {
            const {lines} = await engine.analyse({fen: chess.fen(), depth: config.depth, multipv: Math.min(config.multipv, legal.length), movetime: config.movetime});
            if (token !== generation) {
                clearSlow();
                return;
            }
            clearSlow();
            uci = chooseMove({level, lines, legalMoves: legal, random: Math.random});
        } catch (error) {
            clearSlow();
            if (token !== generation) {
                return;
            }
            thinking = false;
            offerRetry(() => botMove());
            return;
        }
        thinking = false;
        applyMove({from: uci.slice(0, 2), to: uci.slice(2, 4), promotion: uci.slice(4, 5) || null}, 'bot');
        if (chess.isGameOver()) {
            finish();
            return;
        }
        enablePlayer();
        startPrefetch();
    }

    async function measureLoss(fenBefore, uci, fenAfter) {
        const previous = pre ? await pre.catch(() => null) : null;
        if (!previous || previous.fen !== fenBefore || previous.lines.length === 0) {
            return null;
        }
        const best = lineScore(previous.lines[0]);
        const listed = previous.lines.find((line) => line.pv[0] === uci);
        if (listed) {
            return {loss: best - lineScore(listed), mate: false};
        }
        const reply = await engine.analyse({fen: fenAfter, depth: ANALYSIS.depth, multipv: 1, movetime: ANALYSIS.movetime});
        if (reply.lines.length === 0) {
            return null;
        }
        const opponentScore = lineScore(reply.lines[0]);
        return {loss: best + opponentScore, mate: reply.lines[0].mate !== null && reply.lines[0].mate > 0};
    }

    async function onPlayerMove(move) {
        if (over || thinking) {
            return false;
        }
        clearGuidance();
        const fenBefore = chess.fen();
        const uciBefore = `${move.from}${move.to}${move.promotion || ''}`;
        let made;
        try {
            made = applyMove(move, 'you');
        } catch (error) {
            return false;
        }
        lockPlayer();
        updateTurn();
        if (chess.isGameOver()) {
            finish();
            return true;
        }
        const token = ++generation;
        if (guidance.warn && engine) {
            thinking = true;
            updateTurn();
            let danger = null;
            let guardFailed = false;
            noteSlow('slow_guard');
            try {
                danger = await measureLoss(fenBefore, uciBefore, chess.fen());
            } catch (error) {
                danger = null;
                guardFailed = true;
            }
            clearSlow();
            thinking = false;
            if (token !== generation) {
                return true;
            }
            if (danger && danger.loss >= DANGER_LOSS) {
                pendingDanger = {made};
                board.mark('danger', [made.to]);
                const keep = h('button', {type: 'button', class: 'chess-btn chess-btn--soft'}, icon('check'), t('bot.keep'));
                const undo = h('button', {type: 'button', class: 'chess-btn'}, icon('undo'), t('bot.take_back'));
                keep.addEventListener('click', () => {
                    clearGuidance();
                    botMove();
                });
                undo.addEventListener('click', () => takeBack());
                showCard(coachCard({
                    icon: 'warning',
                    variant: 'warn',
                    title: t('bot.danger_title'),
                    text: danger.mate ? t('bot.danger_mate') : t('bot.danger_text'),
                    buttons: guidance.take ? [undo, keep] : [keep],
                }));
                shell.announce(t('bot.danger_title'));
                keep.focus();
                updateTurn();
                return true;
            }
            if (guardFailed) {
                // The check is the only thing that would have warned the player, so its
                // own failure is said on the screen and not only in the live region.
                const go = h('button', {type: 'button', class: 'chess-btn chess-btn--primary'}, icon('check'), t('bot.keep'));
                go.addEventListener('click', () => {
                    showCard(null);
                    botMove();
                });
                showCard(coachCard({
                    icon: 'info',
                    title: t('bot.guard_failed_title'),
                    text: t('bot.guard_failed'),
                    buttons: [go],
                }));
                shell.announce(`${t('bot.guard_failed_title')}. ${t('bot.guard_failed')}`);
                go.focus();
                updateTurn();

                return true;
            }
        }
        botMove();
        return true;
    }

    function takeBack() {
        if (uciMoves.length === 0 || !guidance.take) {
            return;
        }
        generation += 1;
        thinking = false;
        over = false;
        clearGuidance();
        chess.undo();
        uciMoves.pop();
        sans.pop();
        if (chess.turn() !== mine && uciMoves.length > 0) {
            chess.undo();
            uciMoves.pop();
            sans.pop();
        }
        board.setPosition(chess.fen(), true);
        const last = chess.history({verbose: true}).slice(-1)[0];
        markState(last ? last.from : null, last ? last.to : null);
        moveList.render(sans, sans.length - 1);
        renderActions();
        if (chess.turn() === mine) {
            refreshEval();
        }
        shell.announce(t('bot.took_back'));
        if (chess.turn() !== mine) {
            botMove();
            return;
        }
        enablePlayer();
        startPrefetch();
        board.focus();
    }

    async function showHint() {
        if (over || thinking || !engine) {
            return;
        }
        if (hintState && hintState.step === 2) {
            return;
        }
        if (!hintState) {
            thinking = true;
            updateTurn();
            const token = generation;
            let result = null;
            noteSlow('slow_hint');
            try {
                if (!pre) {
                    startPrefetch();
                }
                result = pre ? await pre : null;
            } catch (error) {
                result = null;
            }
            clearSlow();
            thinking = false;
            if (token !== generation) {
                updateTurn();
                return;
            }
            if (!result || result.lines.length === 0) {
                offerRetry(() => showHint(), {title: t('bot.hint_failed_title'), text: t('bot.hint_failed_text')});
                return;
            }
            if (result.fen !== chess.fen()) {
                updateTurn();
                return;
            }
            const best = result.lines[0].pv[0];
            hintState = {step: 1, best};
            board.mark('hint', [best.slice(0, 2)]);
            showCard(coachCard({icon: 'lightbulb', title: t('bot.hint_piece_title'), text: t('bot.hint_piece_text')}));
            shell.announce(`${t('bot.hint_piece_title')} ${best.slice(0, 2)}`);
            hintButton.lastChild.textContent = t('bot.show_move');
            updateTurn();
            return;
        }
        const best = hintState.best;
        const code = explainMove(chess.fen(), best, {engineBest: true}) || 'best';
        const san = new Chess(chess.fen()).move({from: best.slice(0, 2), to: best.slice(2, 4), promotion: best.slice(4, 5) || undefined}).san;
        board.arrow(best.slice(0, 2), best.slice(2, 4), 'hint');
        hintState.step = 2;
        showCard(coachCard({icon: 'lightbulb', title: t(`coach.${code}.title`, {move: san}), text: t(`coach.${code}.text`, {move: san})}));
        shell.announce(`${t(`coach.${code}.title`, {move: san})}. ${t(`coach.${code}.text`, {move: san})}`);
        hintButton.lastChild.textContent = t('bot.hint');
    }

    function onRefuse({from, to}) {
        if (over) {
            return;
        }
        const code = explainRefusal(chess.fen(), from, to);
        showCard(coachCard({icon: 'info', variant: 'warn', title: t('bot.refusal_title'), text: t(`bot.refusal.${code}`)}));
        shell.announce(t(`bot.refusal.${code}`));
    }

    async function openReview() {
        const module = await import('./review.js');
        module.openReview({
            moves: uciMoves,
            color: playerColor,
            t,
            strings,
            board,
            host: document.body,
            createEngine: () => engine || createEngine(),
        });
    }

    renderActions();
    showCard(null);
    moveList.render(sans, -1);

    board = createBoard({
        element: shell.boardHost,
        orientation: playerColor,
        fen: START_FEN,
        strings: strings.board,
        onMove: onPlayerMove,
        onRefuse,
    });

    shell.boardHost.addEventListener('pointerdown', () => {
        if (thinking && !over) {
            showCard(coachCard({icon: 'info', title: t('bot.refusal_title'), text: t('bot.refusal.thinking')}));
        }
    });

    hintButton.addEventListener('click', showHint);
    takeButton.addEventListener('click', takeBack);
    newButton.addEventListener('click', () => window.location.reload());
    reviewButton.addEventListener('click', openReview);

    shell.announce(playerColor === 'white' ? t('bot.start_white') : t('bot.start_black'));
    updateTurn();

    if (chess.turn() === mine) {
        enablePlayer();
        ensureEngine().then(() => {
            updateTurn();
            startPrefetch();
            refreshEval();
        }).catch(() => offerRetry(() => window.location.reload()));
    } else {
        botMove();
    }
}

const mount = document.querySelector('[data-chess-page="bot"]');
if (mount) {
    mountGame(mount);
}
