import { looksAlike } from './lookalikes.js';

export const FAILURES_TO_STOP = 3;
export const ANSWERS_SHOWN = 4;

export function shuffle(items) {
    const next = [...items];

    for (let index = next.length - 1; index > 0; index -= 1) {
        const swapIndex = Math.floor(Math.random() * (index + 1));
        [next[index], next[swapIndex]] = [next[swapIndex], next[index]];
    }

    return next;
}

export function pickAnswers(question, flags) {
    const answers = [question];

    for (const flag of shuffle(flags)) {
        if (answers.length === ANSWERS_SHOWN) {
            break;
        }

        if (answers.every((answer) => answer.code !== flag.code && !looksAlike(answer.code, flag.code))) {
            answers.push(flag);
        }
    }

    return shuffle(answers);
}

export function createFlagQueue(flags, total) {
    const waiting = shuffle(flags);
    const failedBefore = new Set();
    let passed = 0;
    let failures = 0;

    const pass = () => {
        waiting.shift();
        passed += 1;
    };

    return {
        get current() {
            return passed < total ? waiting[0] ?? null : null;
        },
        get number() {
            return Math.min(passed + 1, total);
        },
        next(count) {
            return waiting.slice(1, 1 + Math.min(count, total - passed - 1));
        },
        shown() {
            failures = 0;
        },
        pass,
        fail() {
            const flag = waiting[0];

            if (failedBefore.has(flag.code)) {
                pass();

                return 'unanswered';
            }

            failures += 1;

            if (failures === FAILURES_TO_STOP) {
                return 'stopped';
            }

            failedBefore.add(flag.code);
            waiting.push(waiting.shift());

            return 'later';
        },
    };
}
