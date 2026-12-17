import './base.css';
import './learning.css';
import {Chess} from 'chess.js';
import {createBoard} from './board.js';
import {explainRefusal} from './coach.js';
import {boardFor, findLesson, startTask, targets, tryMove} from './lessons.js';
import {createPlayShell, coachCard} from './play-shell.js';
import {bootData, fillTemplate, h, icon, learningStrings, postJson, translator} from './dom.js';

const strings = learningStrings();
const t = translator(strings);
const boot = bootData();
const REPLY_DELAY = 450;

function mountLesson(mount) {
    const slug = boot.data.slug;
    const lesson = findLesson(slug);
    if (!lesson) {
        return;
    }
    const nextSlug = boot.data.next || null;
    const listUrl = boot.urls.learn;
    const title = t(`lessons.${slug}.title`);

    const shell = createPlayShell({
        mount,
        t,
        title,
        backUrl: listUrl,
        backLabel: t('shell.back_to_lessons'),
        coach: true,
    });
    shell.root.classList.add('chess-play--lesson');
    shell.top.hidden = true;
    shell.moves.hidden = true;

    const steps = h('ol', {class: 'chess-steps', 'aria-label': t('lesson.steps')});
    const stepLabel = h('p', {class: 'chess-steps__label', role: 'status'});
    shell.bottom.append(h('div', {class: 'chess-steps-wrap'}, stepLabel, steps));

    const restart = h('button', {type: 'button', class: 'chess-btn'}, icon('refresh'), t('lesson.restart'));
    const next = h('button', {type: 'button', class: 'chess-btn chess-btn--primary', disabled: true}, icon('chevron-right'), t('lesson.next_task'));
    shell.actions.append(restart, next);

    let taskIndex = 0;
    let state = null;
    let solved = false;
    let busy = false;
    let board = null;
    let finished = false;

    function task() {
        return lesson.tasks[taskIndex];
    }

    function renderSteps() {
        steps.replaceChildren(...lesson.tasks.map((entry, index) => h('li', {
            class: `chess-steps__dot${index < taskIndex || (index === taskIndex && solved) ? ' is-done' : ''}${index === taskIndex ? ' is-current' : ''}`,
            'aria-current': index === taskIndex ? 'step' : false,
        }, h('span', {class: 'chess-sr'}, String(index + 1)))));
        stepLabel.textContent = t('lesson.task_of', {n: taskIndex + 1, total: lesson.tasks.length});
    }

    function showCard(card) {
        shell.coachBox.replaceChildren(card);
        shell.coachBox.hidden = false;
    }

    function showPrompt() {
        const key = `lessons.${slug}.tasks.${taskIndex + 1}`;
        showCard(coachCard({
            icon: 'info',
            title: t(`${key}.prompt`),
            text: taskIndex === 0 ? t(`lessons.${slug}.intro`) : '',
        }));
        shell.announce(t(`${key}.prompt`));
    }

    function currentTargets(square) {
        return targets(task(), state, square);
    }

    function paint(fen, from, to) {
        board.setPosition(fen, true);
        board.markLast(from || null, to || null);
        if (task().kind !== 'stars') {
            const chess = new Chess(fen);
            const king = chess.isCheck() ? chess.findPiece({type: 'k', color: chess.turn()})[0] : null;
            board.markCheck(king);
        } else {
            board.mark('star', state.remaining);
        }
    }

    function loadTask() {
        state = startTask(task());
        solved = false;
        busy = false;
        next.disabled = true;
        next.lastChild.textContent = taskIndex === lesson.tasks.length - 1 ? t('lesson.finish') : t('lesson.next_task');
        board.clearArrows();
        board.markLast(null, null);
        board.setPosition(state.fen, false);
        paint(state.fen);
        board.setMovable({color: 'white', targets: currentTargets});
        board.lock(false);
        renderSteps();
        showPrompt();
    }

    function replayFens(fromFen, played) {
        const chess = new Chess(fromFen);
        return played.map((entry) => {
            const made = chess.move({from: entry.uci.slice(0, 2), to: entry.uci.slice(2, 4), promotion: entry.uci.slice(4, 5) || undefined});
            return {fen: chess.fen(), from: made.from, to: made.to, by: entry.by, san: made.san};
        });
    }

    async function complete() {
        solved = true;
        board.lock(true);
        renderSteps();
        showCard(coachCard({icon: 'check', variant: 'good', title: t('lesson.well_done'), text: t(`lessons.${slug}.tasks.${taskIndex + 1}.done`) || ''}));
        shell.announce(t('lesson.well_done'));
        next.disabled = false;
        next.focus();
    }

    async function finishLesson() {
        finished = true;
        next.disabled = true;
        let saved = true;
        try {
            const response = await postJson(fillTemplate(boot.urls.lessons, slug), {});
            saved = response.ok;
        } catch (error) {
            saved = false;
        }
        const buttons = [];
        if (nextSlug) {
            buttons.push(h('a', {href: fillTemplate(boot.urls.lesson, nextSlug), class: 'chess-btn chess-btn--primary'}, icon('chevron-right'), t('lesson.next_lesson')));
        }
        buttons.push(h('a', {href: listUrl, class: nextSlug ? 'chess-btn' : 'chess-btn chess-btn--primary'}, icon('book-open'), t('lesson.all_lessons')));
        shell.actions.replaceChildren(...buttons);
        shell.actions.removeAttribute('data-single');
        showCard(coachCard({
            icon: saved ? 'trophy' : 'warning',
            variant: saved ? 'good' : 'warn',
            title: t('lesson.complete_title'),
            text: saved ? t('lesson.complete_text') : t('lesson.save_failed'),
        }));
        shell.announce(t('lesson.complete_title'));
        buttons[0].focus();
    }

    async function onMove(move) {
        if (busy || solved) {
            return false;
        }
        const previousFen = state.fen;
        const result = tryMove(task(), state, move);
        if (result.outcome === 'illegal') {
            return false;
        }
        if (result.outcome === 'wrong') {
            const key = `lessons.${slug}.tasks.${taskIndex + 1}`;
            const text = result.flag === 'stalemate' ? t('lesson.wrong_stalemate') : t(`${key}.hint`);
            showCard(coachCard({icon: 'warning', variant: 'warn', title: t('lesson.try_again'), text}));
            shell.announce(`${t('lesson.try_again')} ${text}`);
            return false;
        }
        busy = true;
        board.lock(true);
        state = result.state;
        if (task().kind === 'stars') {
            paint(state.fen, move.from, move.to);
            busy = false;
            board.lock(false);
            shell.announce(t('lesson.star_collected', {left: state.remaining.length}));
            if (result.outcome === 'done') {
                complete();
            } else {
                showPrompt();
            }
            return true;
        }
        const steps = replayFens(previousFen, result.played);
        for (let index = 0; index < steps.length; index += 1) {
            if (index > 0) {
                await new Promise((resolve) => window.setTimeout(resolve, REPLY_DELAY));
            }
            paint(steps[index].fen, steps[index].from, steps[index].to);
            shell.announce(steps[index].san);
        }
        busy = false;
        if (result.outcome === 'done') {
            complete();
        } else {
            board.lock(false);
            showPrompt();
        }
        return true;
    }

    function onRefuse({from, to}) {
        if (task().kind === 'stars') {
            showCard(coachCard({icon: 'info', variant: 'warn', title: t('lesson.try_again'), text: t('lesson.refusal_move')}));
            return;
        }
        const code = explainRefusal(state.fen, from, to);
        showCard(coachCard({icon: 'info', variant: 'warn', title: t('lesson.try_again'), text: t(`bot.refusal.${code}`)}));
        shell.announce(t(`bot.refusal.${code}`));
    }

    board = createBoard({
        element: shell.boardHost,
        orientation: 'white',
        fen: startTask(lesson.tasks[0]).fen,
        strings: strings.board,
        onMove,
        onRefuse,
    });

    restart.addEventListener('click', () => {
        if (!finished) {
            loadTask();
            board.focus();
        }
    });
    next.addEventListener('click', () => {
        if (!solved) {
            return;
        }
        if (taskIndex === lesson.tasks.length - 1) {
            finishLesson();
            return;
        }
        taskIndex += 1;
        loadTask();
        board.focus();
    });

    loadTask();
}

const mount = document.querySelector('[data-chess-page="lesson"]');
if (mount) {
    mountLesson(mount);
}
