import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync, existsSync} from 'node:fs';
import {execFileSync} from 'node:child_process';
import {Chess} from 'chess.js';
import {LESSONS, GROUPS, solveStars, startTask, tryMove} from '../../../resources/chess/lessons.js';

const contract = JSON.parse(readFileSync('tests/Fixtures/chess/contract.json', 'utf8'));
const LOCALES = ['uz', 'en', 'ru', 'de', 'es'];

function lang(locale) {
    const file = `lang/${locale}/chess_learning.php`;
    if (!existsSync(file)) {
        return null;
    }
    const script = `echo json_encode(require '${file}', JSON_UNESCAPED_UNICODE);`;
    return JSON.parse(execFileSync('php', ['-d', 'display_errors=0', '-r', script], {encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore']}));
}

const step = (value) => (Array.isArray(value) ? value : [value]);

test('lessons follow the contract order and group the lessons', () => {
    assert.deepEqual(LESSONS.map((lesson) => lesson.slug), contract.lesson_slugs);
    LESSONS.forEach((lesson) => assert.ok(GROUPS.includes(lesson.group), lesson.slug));
    assert.deepEqual(
        LESSONS.map((lesson) => lesson.group),
        ['pieces', 'pieces', 'pieces', 'pieces', 'pieces', 'pieces', 'rules', 'rules', 'rules', 'rules', 'rules', 'rules', 'rules', 'rules', 'first-mates', 'first-mates'],
    );
});

test('every lesson has two to four tasks', () => {
    LESSONS.forEach((lesson) => {
        assert.ok(lesson.tasks.length >= 2 && lesson.tasks.length <= 4, lesson.slug);
    });
});

LESSONS.forEach((lesson) => {
    lesson.tasks.forEach((task, number) => {
        const label = `${lesson.slug} task ${number + 1} (${task.kind})`;

        test(`${label} loads and its solution is proved`, () => {
            if (task.kind === 'stars') {
                const chess = new Chess(task.fen, {skipValidation: true});
                const pieces = chess.board().flat().filter(Boolean);
                assert.equal(pieces.length, 1, 'one piece only');
                const squares = chess.board().flat().filter(Boolean).map((cell) => cell.square);
                task.stars.forEach((star) => assert.ok(!squares.includes(star), `star ${star} sits on the piece`));
                assert.ok(task.stars.length >= 1 && task.stars.length <= 4);
                const solved = solveStars(task);
                assert.ok(solved !== null && solved <= task.limit, 'stars solvable within the limit');
                return;
            }

            const chess = new Chess(task.fen);
            if (task.kind === 'mate1') {
                const mates = chess.moves({verbose: true}).filter((move) => new Chess(move.after).isCheckmate());
                assert.ok(mates.length >= 1, 'a mating move exists');
                const state = startTask(task);
                const move = mates[0];
                assert.equal(tryMove(task, state, {from: move.from, to: move.to, promotion: move.promotion}).outcome, 'done');
                return;
            }

            let current = startTask(task);
            const history = [];
            let result = null;
            while (!result || result.outcome === 'progress') {
                const options = step(task.solution[current.index]);
                const board = new Chess(current.fen);
                let move;
                if (options[0] === '*') {
                    const any = board.moves({verbose: true})[0];
                    move = {from: any.from, to: any.to, promotion: any.promotion || null};
                } else {
                    move = {from: options[0].slice(0, 2), to: options[0].slice(2, 4), promotion: options[0].slice(4, 5) || null};
                }
                const before = new Chess(current.fen);
                const made = before.move({from: move.from, to: move.to, promotion: move.promotion || undefined});
                history.push({made, after: new Chess(made.after)});
                result = tryMove(task, current, move);
                assert.ok(['progress', 'done'].includes(result.outcome), `${options[0]} is accepted`);
                current = result.state;
            }
            assert.equal(result.outcome, 'done');
            const first = history[0];
            const finalBoard = new Chess(current.fen);
            const claims = {
                capture: () => assert.ok(first.made.captured),
                check: () => assert.ok(first.after.isCheck()),
                castle: () => assert.ok(first.made.isKingsideCastle() || first.made.isQueensideCastle()),
                promotion: () => assert.ok(first.made.promotion),
                stalemate: () => assert.ok(first.after.isStalemate()),
                mate: () => assert.ok(finalBoard.isCheckmate()),
                legal: () => assert.ok(new Chess(task.fen).isCheck()),
                block: () => assert.ok(new Chess(task.fen).isCheck() && first.made.piece !== 'k'),
                en_passant: () => assert.ok(history.some((entry) => entry.made.isEnPassant())),
            };
            if (task.claim) {
                claims[task.claim]();
            }
        });

        test(`${label} refuses a wrong try`, () => {
            if (task.kind === 'stars') {
                return;
            }
            const chess = new Chess(task.fen);
            const wanted = new Set(task.kind === 'mate1' ? [] : step(task.solution[0]));
            const wrong = chess.moves({verbose: true}).find((move) => {
                const uci = move.from + move.to + (move.promotion || '');
                const isMate = new Chess(move.after).isCheckmate();
                return task.kind === 'mate1' ? !isMate : !wanted.has(uci) && !wanted.has('*');
            });
            if (!wrong) {
                return;
            }
            const result = tryMove(task, startTask(task), {from: wrong.from, to: wrong.to, promotion: wrong.promotion || null});
            assert.equal(result.outcome, 'wrong');
            assert.equal(result.state.fen, task.fen);
        });
    });
});

test('every lesson has its text in every language that exists', () => {
    LOCALES.forEach((locale) => {
        const strings = lang(locale);
        if (strings === null) {
            if (locale === 'uz' || locale === 'en') {
                assert.fail(`lang/${locale}/chess_learning.php is missing`);
            }
            return;
        }
        LESSONS.forEach((lesson) => {
            const entry = strings.lessons?.[lesson.slug];
            assert.ok(entry, `${locale}: ${lesson.slug}`);
            assert.ok(entry.title && entry.intro, `${locale}: ${lesson.slug} title and intro`);
            lesson.tasks.forEach((task, index) => {
                const text = entry.tasks?.[index + 1];
                assert.ok(text && text.prompt && text.hint, `${locale}: ${lesson.slug} task ${index + 1}`);
            });
        });
    });
});
