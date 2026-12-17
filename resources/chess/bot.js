import './base.css';
import './learning.css';
import {Chess} from 'chess.js';
import {createBoard, START_FEN} from './board.js';
import {createEngine} from './engine.js';
import {ANALYSIS, LEVELS, chooseMove, levelConfig, lineScore} from './bot-policy.js';
import {explainMove, explainRefusal} from './coach.js';
import {isSoundEnabled, playSound, setSoundEnabled, soundForMove} from './sound.js';
import {createMoveList, createPlayShell, strip, coachCard} from './play-shell.js';
import {bootData, closeDialog, h, icon, learningStrings, openDialog, postJson, revealActiveTab, translator} from './dom.js';

const DANGER_LOSS = 200;
const SETTINGS_KEY = 'chess-bot-settings';

const strings = learningStrings();
const t = translator(strings);
const boot = bootData();

function readSettings() {
    try {
        const saved = JSON.parse(window.localStorage.getItem(SETTINGS_KEY));
        if (saved && saved.level >= 1 && saved.level <= 6) {
            return saved;
        }
    } catch (error) {
        return null;
    }
    return null;
}

function saveSettings(settings) {
    try {
        window.localStorage.setItem(SETTINGS_KEY, JSON.stringify(settings));
    } catch (error) {
        return;
    }
}

function pieceUse(code) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 40 40');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('class', 'chess-piece-icon');
    const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
    use.setAttribute('href', `/assets/chess/board/pieces.svg#${code}`);
    svg.append(use);
    return svg;
}

function mountSetup(mount) {
    const saved = readSettings() || {level: 2, color: 'white', hint: true, warn: true, take: true};
    const state = {...saved};

    const boardHost = h('div', {class: 'chess-board'});
    const levelText = h('p', {class: 'chess-setup__level-text', id: 'chess-level-text', 'aria-live': 'polite'});
    const levelGroup = h('div', {class: 'chess-seg', role: 'radiogroup', 'aria-labelledby': 'chess-level-title'});
    const colorGroup = h('div', {class: 'chess-choices', role: 'radiogroup', 'aria-labelledby': 'chess-color-title'});

    let preview = null;

    function showPreview() {
        const orientation = state.color === 'black' ? 'black' : 'white';
        if (preview) {
            preview.setOrientation(orientation);
        }
    }

    function renderLevels() {
        levelGroup.replaceChildren(...LEVELS.map((entry) => {
            const input = h('input', {type: 'radio', name: 'chess-level', value: String(entry.level), class: 'chess-seg__input', checked: state.level === entry.level});
            input.addEventListener('change', () => {
                state.level = entry.level;
                levelText.textContent = t(`bot.levels.${entry.level}.text`);
            });
            return h('label', {class: 'chess-seg__item'}, input, h('span', {class: 'chess-seg__face'}, h('span', {class: 'chess-seg__num'}, String(entry.level)), h('span', {class: 'chess-seg__name'}, t(`bot.levels.${entry.level}.name`))));
        }));
        levelText.textContent = t(`bot.levels.${state.level}.text`);
    }

    function renderColors() {
        const options = [
            {value: 'white', label: t('bot.color_white'), piece: 'wk'},
            {value: 'black', label: t('bot.color_black'), piece: 'bk'},
            {value: 'random', label: t('bot.color_random'), piece: null},
        ];
        colorGroup.replaceChildren(...options.map((option) => {
            const input = h('input', {type: 'radio', name: 'chess-color', value: option.value, class: 'chess-choice__input', checked: state.color === option.value});
            input.addEventListener('change', () => {
                state.color = option.value;
                showPreview();
            });
            return h('label', {class: 'chess-choice'}, input, h('span', {class: 'chess-choice__face'}, option.piece ? pieceUse(option.piece) : icon('shuffle'), option.label));
        }));
    }

    function switchRow(key, name, text) {
        const input = h('input', {type: 'checkbox', class: 'chess-switch__input', checked: Boolean(state[key]), 'aria-describedby': `chess-${key}-text`});
        input.addEventListener('change', () => {
            state[key] = input.checked;
        });
        return h('label', {class: 'chess-switch'}, h('span', {class: 'chess-switch__copy'}, h('span', {class: 'chess-switch__name'}, name), h('span', {class: 'chess-switch__text', id: `chess-${key}-text`}, text)), input);
    }

    const start = h('button', {type: 'button', class: 'chess-btn chess-btn--primary chess-btn--block'}, icon('play-circle'), t('bot.start'));
    start.addEventListener('click', async () => {
        const color = state.color === 'random' ? (Math.random() < 0.5 ? 'white' : 'black') : state.color;
        saveSettings(state);
        start.disabled = true;
        try {
            await postJson(boot.urls.botGames, {level: state.level, color});
        } catch (error) {
            start.disabled = false;
        }
        const query = new URLSearchParams({level: String(state.level), color, hint: state.hint ? '1' : '0', warn: state.warn ? '1' : '0', take: state.take ? '1' : '0'});
        window.location.assign(`${boot.urls.bot}?${query.toString()}`);
    });

    renderLevels();
    renderColors();

    mount.replaceChildren(h(
        'div',
        {class: 'chess-setup'},
        h('div', {class: 'chess-setup__board'}, boardHost),
        h(
            'div',
            {class: 'chess-setup__panel'},
            h('h2', {class: 'chess-setup__title', id: 'chess-level-title'}, t('bot.level_title')),
            levelGroup,
            levelText,
            h('h2', {class: 'chess-setup__title', id: 'chess-color-title'}, t('bot.color_title')),
            colorGroup,
            h('h2', {class: 'chess-setup__title'}, t('bot.coach_title')),
            h('div', {class: 'chess-switches'}, switchRow('hint', t('bot.switch_hint'), t('bot.switch_hint_text')), switchRow('warn', t('bot.switch_warn'), t('bot.switch_warn_text')), switchRow('take', t('bot.switch_take'), t('bot.switch_take_text'))),
            h('div', {class: 'chess-setup__start'}, start),
        ),
    ));

    preview = createBoard({
        element: boardHost,
        orientation: state.color === 'black' ? 'black' : 'white',
        fen: START_FEN,
        strings: strings.board,
    });
}

function mountGame(mount) {
    const params = new URLSearchParams(window.location.search);
    const level = Math.min(6, Math.max(1, Number(params.get('level')) || 2));
    const playerColor = params.get('color') === 'black' ? 'black' : 'white';
    const guidance = {hint: params.get('hint') !== '0', warn: params.get('warn') !== '0', take: params.get('take') !== '0'};
    const mine = playerColor === 'white' ? 'w' : 'b';
    const setupUrl = boot.urls.bot;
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

    function offerRetry(action) {
        const retry = h('button', {type: 'button', class: 'chess-btn chess-btn--soft'}, icon('refresh'), t('bot.retry'));
        retry.addEventListener('click', action);
        showCard(coachCard({icon: 'warning', variant: 'warn', title: t('bot.engine_failed_title'), text: t('bot.engine_failed_text'), buttons: [retry]}));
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
        if (over) {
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
        try {
            const {lines} = await engine.analyse({fen: chess.fen(), depth: config.depth, multipv: Math.min(config.multipv, legal.length), movetime: config.movetime});
            if (token !== generation) {
                return;
            }
            uci = chooseMove({level, lines, legalMoves: legal, random: Math.random});
        } catch (error) {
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
            try {
                danger = await measureLoss(fenBefore, uciBefore, chess.fen());
            } catch (error) {
                danger = null;
            }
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
            try {
                if (!pre) {
                    startPrefetch();
                }
                result = pre ? await pre : null;
            } catch (error) {
                result = null;
            }
            thinking = false;
            if (token !== generation || !result || result.fen !== chess.fen() || result.lines.length === 0) {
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
        }).catch(() => offerRetry(() => window.location.reload()));
    } else {
        botMove();
    }
}

const mount = document.querySelector('[data-chess-page="bot"]');
if (mount) {
    if (mount.dataset.chessMode === 'game') {
        mountGame(mount);
    } else {
        mountSetup(mount);
        revealActiveTab();
    }
}
