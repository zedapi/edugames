'use strict';

/**
 * Number-sequence generator for the "mental-arithmetic" flash-anzan free game.
 *
 * Pure, framework-free ES module: no DOM, no network, no side effects. The RNG
 * is injected so a session is deterministic for a given stream. The soroban
 * formula-trigger tables from the task spec are encoded as lookup data (see
 * ADD_CAT / SUB_CAT) rather than scattered conditionals.
 *
 * Public API:
 *   - generateSession(settings, rng?)   -> { examples, estimatedSeconds }
 *   - estimateSessionSeconds(settings)  -> number
 *   - LIMITS                            -> frozen bounds object
 */

/**
 * Hard bounds for the settings UI and backend validation.
 * @type {{examples:number[],numbers:number[],digits:number[],pauseMs:number[]}}
 */
export const LIMITS = Object.freeze({
    examples: [1, 40],
    numbers: [2, 20],
    digits: [1, 3],
    pauseMs: [100, 4000],
});

// ---------------------------------------------------------------------------
// Soroban trigger tables (canonical — encoded verbatim from the spec).
// Category codes for a units-column move of magnitude n at running-units d:
//   0 = direct, 1 = five-law, 2 = ten-law, 3 = mix-law.
// ---------------------------------------------------------------------------
const DIRECT = 0;
const FIVE = 1;
const TEN = 2;
const MIX = 3;

// ADD_CAT[n][d] for add +n (n = 1..9, index 0 unused; d = 0..9).
const ADD_CAT = [
    null,
    [DIRECT, DIRECT, DIRECT, DIRECT, FIVE, DIRECT, DIRECT, DIRECT, DIRECT, TEN], // +1
    [DIRECT, DIRECT, DIRECT, FIVE, FIVE, DIRECT, DIRECT, DIRECT, TEN, TEN], // +2
    [DIRECT, DIRECT, FIVE, FIVE, FIVE, DIRECT, DIRECT, TEN, TEN, TEN], // +3
    [DIRECT, FIVE, FIVE, FIVE, FIVE, DIRECT, TEN, TEN, TEN, TEN], // +4
    [DIRECT, DIRECT, DIRECT, DIRECT, DIRECT, TEN, TEN, TEN, TEN, TEN], // +5
    [DIRECT, DIRECT, DIRECT, DIRECT, TEN, MIX, MIX, MIX, MIX, TEN], // +6
    [DIRECT, DIRECT, DIRECT, TEN, TEN, MIX, MIX, MIX, TEN, TEN], // +7
    [DIRECT, DIRECT, TEN, TEN, TEN, MIX, MIX, TEN, TEN, TEN], // +8
    [DIRECT, TEN, TEN, TEN, TEN, MIX, TEN, TEN, TEN, TEN], // +9
];

// SUB_CAT[n][d] for subtract -n (additionally requires the running total >= n,
// enforced by the range/prefix checks during generation).
const SUB_CAT = [
    null,
    [TEN, DIRECT, DIRECT, DIRECT, DIRECT, FIVE, DIRECT, DIRECT, DIRECT, DIRECT], // -1
    [TEN, TEN, DIRECT, DIRECT, DIRECT, FIVE, FIVE, DIRECT, DIRECT, DIRECT], // -2
    [TEN, TEN, TEN, DIRECT, DIRECT, FIVE, FIVE, FIVE, DIRECT, DIRECT], // -3
    [TEN, TEN, TEN, TEN, DIRECT, FIVE, FIVE, FIVE, FIVE, DIRECT], // -4
    [TEN, TEN, TEN, TEN, TEN, DIRECT, DIRECT, DIRECT, DIRECT, DIRECT], // -5
    [TEN, MIX, MIX, MIX, MIX, TEN, DIRECT, DIRECT, DIRECT, DIRECT], // -6
    [TEN, TEN, MIX, MIX, MIX, TEN, TEN, DIRECT, DIRECT, DIRECT], // -7
    [TEN, TEN, TEN, MIX, MIX, TEN, TEN, TEN, DIRECT, DIRECT], // -8
    [TEN, TEN, TEN, TEN, MIX, TEN, TEN, TEN, TEN, DIRECT], // -9
];

const FIVE_FORMULAS = [1, 2, 3, 4];
const TEN_FORMULAS = [1, 2, 3, 4, 5, 6, 7, 8, 9];

// ---------------------------------------------------------------------------
// Small pure helpers.
// ---------------------------------------------------------------------------
function pow10(k) {
    if (k <= 0) return 1;
    if (k === 1) return 10;
    if (k === 2) return 100;
    return 1000;
}

function clampInt(value, bounds, fallback) {
    const x = Math.round(Number(value));
    if (!Number.isFinite(x)) return fallback;
    return Math.min(bounds[1], Math.max(bounds[0], x));
}

function randInt(rng, lo, hi) {
    return lo + Math.floor(rng() * (hi - lo + 1));
}

function pick(rng, arr) {
    return arr[Math.floor(rng() * arr.length)];
}

function digitAt(total, column) {
    return Math.floor(total / pow10(column)) % 10;
}

/**
 * Direct soroban add of a single-column digit m onto column digit t
 * (no carry produced). Mirrors the spec's direct-add condition.
 */
function directAddOk(t, m) {
    if (m === 0) return true;
    const lower = t % 5;
    const upper = t >= 5 ? 1 : 0;
    if (m <= 4) return lower + m <= 4;
    return upper === 0 && lower + (m - 5) <= 4;
}

/**
 * Direct soroban subtract of a single-column digit m from column digit t
 * (no borrow produced). Mirrors the spec's direct-subtract condition.
 */
function directSubOk(t, m) {
    if (m === 0) return true;
    const lower = t % 5;
    const upper = t >= 5 ? 1 : 0;
    if (m <= 4) return lower >= m;
    return upper === 1 && lower >= m - 5;
}

function normalizeFormulaSet(value, all) {
    if (value === 'any' || value == null) return new Set(all);
    if (Array.isArray(value)) {
        const set = new Set(
            value
                .map((x) => Math.round(Number(x)))
                .filter((x) => all.indexOf(x) !== -1),
        );
        return set.size ? set : new Set(all);
    }
    return new Set(all);
}

function normalizeSettings(settings) {
    const s = settings && typeof settings === 'object' ? settings : {};
    const operation =
        s.operation === 'add' ||
        s.operation === 'sub' ||
        s.operation === 'multiply' ||
        s.operation === 'divide'
            ? s.operation
            : 'addsub';
    const law =
        s.law === 'five' || s.law === 'ten' || s.law === 'mix' ? s.law : 'simple';
    return {
        operation,
        law,
        digits: clampInt(s.digits, LIMITS.digits, 1),
        numbers: clampInt(s.numbers, LIMITS.numbers, 5),
        examples: clampInt(s.examples, LIMITS.examples, 10),
        pauseMs: clampInt(s.pause_ms, LIMITS.pauseMs, 1000),
        fiveSet: normalizeFormulaSet(s.fiveFormulas, FIVE_FORMULAS),
        tenSet: normalizeFormulaSet(s.tenFormulas, TEN_FORMULAS),
    };
}

/**
 * Working range for the running total. digits=1 ten/mix laws are widened to
 * [0,19] because friend-of-ten crossings need a tens column to carry into —
 * this is exactly how physical soroban trainers run one-digit "Do'stlar"
 * drills (the displayed terms stay single digit; only the total reaches teens).
 */
function rangeMaxFor(law, digits) {
    if (digits === 1 && (law === 'ten' || law === 'mix')) return 19;
    return pow10(digits) - 1;
}

/**
 * Classify a units-column move (sign s, magnitude n) at running-units d under
 * the given law. Returns whether it is a legal candidate, whether it counts as
 * a formula trigger, and whether it carries into the tens column.
 */
function classifyUnits(law, s, n, d, fiveSet, tenSet) {
    const cat = (s > 0 ? ADD_CAT : SUB_CAT)[n][d];
    if (cat === DIRECT) return { ok: true, trigger: false, carrying: false };
    if (law === 'simple') return { ok: false, trigger: false, carrying: false };
    if (cat === FIVE) {
        const ok = (law === 'five' || law === 'mix') && fiveSet.has(n);
        return { ok, trigger: ok, carrying: false };
    }
    if (cat === TEN) {
        const ok = (law === 'ten' || law === 'mix') && tenSet.has(n);
        return { ok, trigger: ok, carrying: true };
    }
    // cat === MIX — the move crosses ten AND resolves its inner step with a five
    // complement of magnitude 10-n, so both chip sets have to allow it. Filtering
    // on tenSet alone made the five chips silently inert for exactly the moves
    // that use them.
    const ok = law === 'mix' && tenSet.has(n) && fiveSet.has(10 - n);
    return { ok, trigger: ok, carrying: true };
}

/**
 * Build the legal candidate set for one step, split into direct and trigger
 * moves. Higher columns are materialized later; carrying moves (ten/mix) act on
 * the units column only, so the tens carry/borrow must not cascade.
 */
function stepCandidates(law, total, rangeMax, fiveSet, tenSet) {
    const d = total % 10;
    const direct = [];
    const trigger = [];
    for (let s = 1; s >= -1; s -= 2) {
        for (let n = 1; n <= 9; n++) {
            const cls = classifyUnits(law, s, n, d, fiveSet, tenSet);
            if (!cls.ok) continue;
            const next = total + s * n;
            if (next < 0 || next > rangeMax) continue;
            if (cls.carrying) {
                const tens = digitAt(total, 1);
                // +1 carry must not cascade (tens != 9); -1 borrow needs tens != 0.
                if (s > 0 ? tens === 9 : tens === 0) continue;
            }
            const cand = { s, n, carrying: cls.carrying, trigger: cls.trigger };
            (cls.trigger ? trigger : direct).push(cand);
        }
    }
    return { direct, trigger };
}

/**
 * Turn a chosen units candidate into a concrete signed term. Non-carrying moves
 * may gain direct-safe higher-column digits so that digits>1 produces genuine
 * multi-digit terms; carrying moves stay single-column (higher columns zero).
 */
function materializeTerm(rng, cand, total, digits, reserveCarry = false) {
    let magnitude = cand.n;
    if (!cand.carrying && digits > 1) {
        for (let c = 1; c < digits; c++) {
            const tDigit = digitAt(total, c);
            const safe = [];
            for (let m = 0; m <= 9; m++) {
                if (!(cand.s > 0 ? directAddOk(tDigit, m) : directSubOk(tDigit, m))) continue;
                // Under a carrying law the tens column has to keep room for the
                // next units crossing to carry into (or borrow from). Without
                // this the column raced to 9 and every later crossing dead-ended.
                if (reserveCarry && c === 1) {
                    const next = cand.s > 0 ? tDigit + m : tDigit - m;
                    if (cand.s > 0 ? next > 8 : next < 1) continue;
                }
                safe.push(m);
            }
            let m = 0;
            if (safe.length > 1 && rng() < 0.6) m = pick(rng, safe);
            magnitude += m * pow10(c);
        }
    }
    return cand.s * magnitude;
}

/**
 * Generate one add/subtract example: a first (settable, positive) term followed
 * by numbers-1 law-constrained steps. Uses per-step candidate filtering, an
 * even trigger-spacing bias with a hard force at stepsLeft === triggersLeft, and
 * bounded retries. Law rules are never relaxed; only the first term is re-rolled.
 */
function generateExampleAddSub(rng, cfg) {
    const { law, digits, numbers, fiveSet, tenSet } = cfg;
    const rangeMax = rangeMaxFor(law, digits);
    const termMax = pow10(digits) - 1; // displayed terms stay within `digits`
    const triggersRequired = law === 'simple' ? 0 : Math.max(1, Math.floor(numbers / 3));

    const OUTER = 240; // first-term regenerations (the documented relaxation)
    const INNER = 50; // re-walks per fixed first term (spec cap)

    for (let outer = 0; outer < OUTER; outer++) {
        const firstTerm = randInt(rng, 1, termMax);
        for (let inner = 0; inner < INNER; inner++) {
            const terms = [firstTerm];
            let total = firstTerm;
            let stepsLeft = numbers - 1;
            let triggersLeft = triggersRequired;
            let dead = false;

            while (stepsLeft > 0) {
                const { direct, trigger } = stepCandidates(law, total, rangeMax, fiveSet, tenSet);

                let wantTrigger = false;
                if (triggersLeft > 0) {
                    wantTrigger =
                        triggersLeft >= stepsLeft || rng() < triggersLeft / stepsLeft;
                }

                let pool;
                if (wantTrigger) {
                    if (trigger.length) {
                        pool = trigger;
                    } else if (triggersLeft >= stepsLeft) {
                        dead = true; // forced trigger impossible -> retry
                        break;
                    } else {
                        pool = direct;
                    }
                } else {
                    pool = direct.length ? direct : trigger;
                }

                if (!pool || pool.length === 0) {
                    dead = true;
                    break;
                }

                const cand = pick(rng, pool);
                const termValue = materializeTerm(rng, cand, total, digits);
                total += termValue;
                terms.push(termValue);
                if (cand.trigger) triggersLeft--;
                stepsLeft--;
            }

            if (!dead && triggersLeft <= 0) {
                return { op: 'addsub', terms, answer: total };
            }
        }
    }

    throw new Error(
        `mental-arithmetic: could not generate example for law=${law} digits=${digits} numbers=${numbers}`,
    );
}

// ---------------------------------------------------------------------------
// Single-direction modes: 'add' (all steps positive) and 'sub' (subtraction
// dominant). These reuse the exact same soroban classification, materialization
// and law-purity rules as addsub; only the sign policy and the running-range
// discipline differ:
//
//   - 'add': every step is a positive move. The running total is NOT capped by
//     the digit range — like a real flash-anzan addition drill the *terms* stay
//     within `digits` but the *sum* grows freely. (A digit-range cap would make
//     long single-decade chains impossible; ten-crossings are what let the total
//     climb, so simple/five with all-positive steps are inherently short.)
//
//   - 'sub': after the first (positive) term, negative steps dominate. Positive
//     "refill" steps are emitted ONLY when no legal negative step exists (the
//     total is too small to subtract), and a refill is still law-pure — direct
//     unless it happens to satisfy the trigger quota. At least ceil(0.6 * steps)
//     of the post-first steps are negative; the quota is enforced by the same
//     dead-end/retry loop (law rules are never relaxed).
//
// Both keep every invariant that matters for these modes: prefix sums >= 0,
// term magnitude within `digits`, carrying moves single-column with no cascade,
// and the trigger quota max(1, floor(numbers/3)).
// ---------------------------------------------------------------------------

/**
 * Candidate set for one add/sub step, grouped by sign then direct/trigger.
 * There is no upper range cap (add totals grow; sub totals stay low because
 * refills only fire at genuine dead-ends); the prefix-sum invariant (next >= 0)
 * and the ten/mix carry-cascade guard are still enforced.
 */
function stepCandidatesSigned(law, total, fiveSet, tenSet) {
    const d = total % 10;
    const pos = { direct: [], trigger: [] };
    const neg = { direct: [], trigger: [] };
    for (let s = 1; s >= -1; s -= 2) {
        for (let n = 1; n <= 9; n++) {
            const cls = classifyUnits(law, s, n, d, fiveSet, tenSet);
            if (!cls.ok) continue;
            const next = total + s * n;
            if (next < 0) continue; // prefix-sum invariant; deliberately no upper cap
            if (cls.carrying) {
                const tens = digitAt(total, 1);
                // +1 carry must not cascade (tens != 9); -1 borrow needs tens != 0.
                if (s > 0 ? tens === 9 : tens === 0) continue;
            }
            const cand = { s, n, carrying: cls.carrying, trigger: cls.trigger };
            const bucket = s > 0 ? pos : neg;
            (cls.trigger ? bucket.trigger : bucket.direct).push(cand);
        }
    }
    return { pos, neg };
}

/**
 * Look-ahead: can a trigger of the given sign actually fire from `total`? Checks
 * the same prefix-sum and carry-cascade guards as stepCandidatesSigned, so the
 * aim is not misled toward carrying triggers that a missing tens column blocks
 * (e.g. a ten-law borrow under mix law at digits=1, where the total stays < 10).
 */
function unitsHasTrigger(law, total, sign, fiveSet, tenSet) {
    const d = total % 10;
    for (let n = 1; n <= 9; n++) {
        const cls = classifyUnits(law, sign, n, d, fiveSet, tenSet);
        if (!cls.ok || !cls.trigger) continue;
        if (total + sign * n < 0) continue;
        if (cls.carrying) {
            const tens = digitAt(total, 1);
            if (sign > 0 ? tens === 9 : tens === 0) continue;
        }
        return true;
    }
    return false;
}

/**
 * Choose one candidate from a single-sign bucket while honouring the trigger
 * quota. Placement is greedy-with-spacing (take a trigger when one is available
 * and still needed, but insert a direct after a trigger so restrictive formula
 * subsets — whose triggers cannot be consecutive, e.g. ten-law +5 always lands
 * on d=0 — do not deadlock). Magnitudes are picked RANDOMLY so the INNER retries
 * explore genuinely different walks; when a trigger is still owed a look-ahead
 * "aim" biases the step toward a units value from which the next `aimSign`
 * trigger is reachable (this is what lets restrictive subsets converge).
 *
 * @returns the chosen candidate, or null to signal a dead-end (retry).
 */
function chooseStepCand(
    rng,
    law,
    total,
    bucket,
    triggersLeft,
    stepsLeft,
    lastWasTrigger,
    fiveSet,
    tenSet,
    aimSign,
) {
    const hasTrig = bucket.trigger.length > 0;
    const hasDir = bucket.direct.length > 0;

    let useTrigger;
    if (triggersLeft <= 0) useTrigger = false;
    else if (triggersLeft >= stepsLeft) useTrigger = true; // hard force: every step must trigger
    else if (!hasTrig) useTrigger = false; // none here — defer to a direct
    else if (lastWasTrigger && hasDir) useTrigger = false; // space triggers apart
    else useTrigger = true; // greedy placement

    if (useTrigger) {
        return hasTrig ? pick(rng, bucket.trigger) : null; // forced but impossible -> dead
    }
    if (!hasDir) {
        return hasTrig ? pick(rng, bucket.trigger) : null; // no direct available; use trigger not dead-end
    }

    // Direct step. If a trigger is still owed, bias toward directs whose next
    // units value admits an aimSign trigger (e.g. a sub-mode refill that lands on
    // units 8 so the following subtraction can be a five-law trigger).
    if (triggersLeft > 0) {
        const aimed = bucket.direct.filter((c) =>
            unitsHasTrigger(law, total + c.s * c.n, aimSign, fiveSet, tenSet),
        );
        if (aimed.length) return pick(rng, aimed);
    }
    return pick(rng, bucket.direct);
}

/**
 * Generate one 'add' example: a positive first term followed by numbers-1
 * positive, law-constrained steps. Trigger quota and retries mirror addsub.
 */
function generateExampleAdd(rng, cfg) {
    const { law, digits, numbers, fiveSet, tenSet } = cfg;
    const termMax = pow10(digits) - 1;
    const triggersRequired = law === 'simple' ? 0 : Math.max(1, Math.floor(numbers / 3));
    const carryingLaw = law === 'ten' || law === 'mix';

    const OUTER = 400;
    const INNER = 60;

    for (let outer = 0; outer < OUTER; outer++) {
        const firstTerm = randInt(rng, 1, termMax);
        for (let inner = 0; inner < INNER; inner++) {
            const terms = [firstTerm];
            let total = firstTerm;
            let stepsLeft = numbers - 1;
            let triggersLeft = triggersRequired;
            let lastWasTrigger = false;
            let dead = false;

            while (stepsLeft > 0) {
                const { pos } = stepCandidatesSigned(law, total, fiveSet, tenSet);
                const cand = chooseStepCand(
                    rng, law, total, pos, triggersLeft, stepsLeft,
                    lastWasTrigger, fiveSet, tenSet, 1,
                );
                if (!cand) {
                    dead = true;
                    break;
                }
                // Under carrying laws (ten/mix) pure addition climbs the total, so
                // a multi-column direct term must leave the tens digit able to
                // absorb the next units crossing. That is a per-term reservation,
                // not a reason to drop every higher column: forcing single-column
                // terms made a 2- or 3-digit drill flash single digits while the
                // score still charged the wider digit multiplier.
                const termValue = materializeTerm(rng, cand, total, digits, carryingLaw);
                total += termValue;
                terms.push(termValue);
                lastWasTrigger = cand.trigger;
                if (cand.trigger) triggersLeft--;
                stepsLeft--;
            }

            if (!dead && triggersLeft <= 0) {
                return { op: 'addsub', terms, answer: total };
            }
        }
    }

    throw new Error(
        `mental-arithmetic: could not generate add example for law=${law} digits=${digits} numbers=${numbers}`,
    );
}

/**
 * Generate one 'sub' example: a positive first term, then subtraction-dominant
 * steps. Negative steps are always preferred; a positive refill is taken only
 * when no legal negative step exists, and refills push the total as high as
 * possible to minimise future refills. At least ceil(0.6 * (numbers-1)) steps
 * are negative and the trigger quota holds; both are enforced by retry.
 */
function generateExampleSub(rng, cfg) {
    const { law, digits, numbers, fiveSet, tenSet } = cfg;
    const termMax = pow10(digits) - 1;
    const steps = numbers - 1;
    const triggersRequired = law === 'simple' ? 0 : Math.max(1, Math.floor(numbers / 3));
    const negRequired = Math.ceil(0.6 * steps); // >= 60% of post-first steps negative

    const OUTER = 600; // first-term regenerations (biased high for headroom)
    const INNER = 60;

    for (let outer = 0; outer < OUTER; outer++) {
        const firstTerm = randInt(rng, Math.max(1, Math.floor(termMax / 2)), termMax);
        for (let inner = 0; inner < INNER; inner++) {
            const terms = [firstTerm];
            let total = firstTerm;
            let stepsLeft = steps;
            let triggersLeft = triggersRequired;
            let negLeft = negRequired;
            let lastWasTrigger = false;
            let dead = false;

            while (stepsLeft > 0) {
                const { pos, neg } = stepCandidatesSigned(law, total, fiveSet, tenSet);
                const hasNeg = neg.direct.length + neg.trigger.length > 0;

                let cand;
                let negative;
                if (hasNeg) {
                    // A legal negative exists -> never refill (spec: refills only
                    // when no valid negative step exists). Aim negatives toward
                    // sub-side trigger states; otherwise subtract the least.
                    negative = true;
                    // Aim negatives toward the next sub-side (aimSign -1) trigger.
                    cand = chooseStepCand(
                        rng, law, total, neg, triggersLeft, stepsLeft,
                        lastWasTrigger, fiveSet, tenSet, -1,
                    );
                } else {
                    // Forced to refill. Impossible if the remaining steps must all
                    // be negative to reach the 60% floor.
                    if (negLeft >= stepsLeft) {
                        dead = true;
                        break;
                    }
                    negative = false;
                    // Refill law-purely; aim the refill so the *next* subtraction
                    // (aimSign -1) can be a trigger, e.g. land on units 8 for a
                    // five-law borrow instead of the useless units 9.
                    cand = chooseStepCand(
                        rng, law, total, pos, triggersLeft, stepsLeft,
                        lastWasTrigger, fiveSet, tenSet, -1,
                    );
                }

                if (!cand) {
                    dead = true;
                    break;
                }

                const termValue = materializeTerm(rng, cand, total, digits);
                total += termValue;
                terms.push(termValue);
                lastWasTrigger = cand.trigger;
                if (cand.trigger) triggersLeft--;
                if (negative) negLeft--;
                stepsLeft--;
            }

            if (!dead && triggersLeft <= 0 && negLeft <= 0) {
                return { op: 'addsub', terms, answer: total };
            }
        }
    }

    throw new Error(
        `mental-arithmetic: could not generate sub example for law=${law} digits=${digits} numbers=${numbers}`,
    );
}

// ---------------------------------------------------------------------------
// Answer-diversity sampler for the add/sub/addsub modes.
//
// Why it exists: with same-sign steps and non-crossing laws (simple / five) the
// running total can only climb (add) or drain (sub) inside one decade, so a plain
// forward random walk that keeps any walk which happens to complete `numbers-1`
// steps is dominated by *survivorship bias* — the only walks that thread that
// many same-sign moves are the ones that fill the decade to its extreme. The
// owner saw every "add / simple / digits 1 / numbers 3" example sum to exactly 9;
// the mirror for 'sub' pins answers at 0. Restrictive single-formula subsets on
// long chains funnel the same way in every mode — e.g. addsub / ten / digits 1 /
// numbers 20 with tenFormulas=[1] collapsed ~80% of answers onto one value.
//
// The fix samples the ANSWER first, uniformly over the set of answers that are
// actually reachable by a legal complete walk, then reconstructs a random legal
// path that lands on it. Answer variety is therefore maximal (uniform over the
// theoretical ceiling) and independent of how many walks funnel to any one value.
//
// It only runs where it is both needed and cheap — add/sub/addsub at digits <= 2.
// digits = 3 (and any state space above DIVERSITY_MAX_STATES) already diversifies
// under the plain walk, and its reachability DP is far too large, so those fall
// back to the original generateExample* walks unchanged. multiply and divide are
// never touched. Every invariant is preserved exactly: 'addsub' keeps its digit-
// range cap, the 'sub' refill-only-when-stuck policy is mirrored in enumerateMoves
// (so e.g. sub/ten/digits=1 stays infeasible), and an infeasible combo yields no
// reachable answer so the caller falls back to the throwing walk generator.
// ---------------------------------------------------------------------------

const DIVERSITY_MAX_DIGITS = 2;
const DIVERSITY_MAX_STATES = 4000; // per-layer cap; larger spaces fall back to the walk
const DIVERSITY_MAX_PREDS = 16; // predecessor edges kept per state (bounds memory)
const DIVERSITY_CACHE_LIMIT = 6; // built-layer cache size (FIFO eviction)
const diversityCache = new Map();

/**
 * Enumerate every legal signed term reachable from `total` under the given law
 * and mode. Carrying (ten/mix) moves stay single-column; non-carrying moves
 * expand all direct-safe higher-column magnitudes so digits > 1 yields genuine
 * multi-digit terms. Mirrors stepCandidatesSigned + materializeTerm exactly, but
 * exhaustively. 'addsub' additionally caps the running total at `rangeMax` (its
 * digit-range invariant); add/sub run uncapped. For 'sub', positive "refill"
 * moves are emitted ONLY when no legal negative move exists — the same policy
 * generateExampleSub applies — so the feasibility boundary (e.g. sub/ten/digits=1
 * is impossible) is unchanged.
 * @returns {Array<{v:number, trig:boolean, neg:boolean}>}
 */
function enumerateMoves(law, total, digits, mode, fiveSet, tenSet, capped, rangeMax) {
    const d = total % 10;
    const moves = [];
    for (let s = 1; s >= -1; s -= 2) {
        if (mode === 'add' && s < 0) continue;
        for (let n = 1; n <= 9; n++) {
            const cls = classifyUnits(law, s, n, d, fiveSet, tenSet);
            if (!cls.ok) continue;
            if (cls.carrying) {
                const tens = digitAt(total, 1);
                if (s > 0 ? tens === 9 : tens === 0) continue;
                const nt = total + s * n;
                if (nt < 0 || (capped && nt > rangeMax)) continue;
                moves.push({ v: s * n, trig: cls.trigger, neg: s < 0 });
            } else {
                let mags = [n];
                for (let c = 1; c < digits; c++) {
                    const tDigit = digitAt(total, c);
                    const safe = [];
                    for (let m = 0; m <= 9; m++) {
                        if (s > 0 ? directAddOk(tDigit, m) : directSubOk(tDigit, m)) safe.push(m);
                    }
                    const expanded = [];
                    for (const base of mags) for (const m of safe) expanded.push(base + m * pow10(c));
                    mags = expanded;
                }
                for (const mag of mags) {
                    const nt = total + s * mag;
                    if (nt < 0 || (capped && nt > rangeMax)) continue; // prefix-sum / range
                    moves.push({ v: s * mag, trig: cls.trigger, neg: s < 0 });
                }
            }
        }
    }
    if (mode === 'sub' && moves.some((m) => m.neg)) {
        return moves.filter((m) => m.neg); // refill only when no negative move exists
    }
    return moves;
}

/**
 * Forward-reachability BFS over states (running total, trigger count, negative
 * count), building per-step layers with bounded predecessor edges and the set of
 * answers reachable by a legal complete walk. Trigger and negative counts are
 * capped at their required quotas so states collapse. Returns null when the state
 * space exceeds DIVERSITY_MAX_STATES (caller falls back to the plain walk) or no
 * answer is reachable (infeasible — caller falls back, which throws).
 */
function buildDiversityLayers(cfg, mode) {
    const { law, digits, numbers, fiveSet, tenSet } = cfg;
    const termMax = pow10(digits) - 1;
    const steps = numbers - 1;
    const need = law === 'simple' ? 0 : Math.max(1, Math.floor(numbers / 3));
    const negNeed = mode === 'sub' ? Math.ceil(0.6 * steps) : 0;
    const capped = mode === 'addsub';
    const rangeMax = rangeMaxFor(law, digits);
    const trSpan = need + 1;
    const ngSpan = negNeed + 1;
    const keyOf = (total, tr, ng) => (total * trSpan + tr) * ngSpan + ng;

    let layer = new Map();
    for (let ft = 1; ft <= termMax; ft++) {
        if (capped && ft > rangeMax) continue;
        const key = keyOf(ft, 0, 0);
        layer.set(key, { key, total: ft, tr: 0, ng: 0, preds: null });
    }
    const layers = [layer];

    for (let st = 0; st < steps; st++) {
        const next = new Map();
        for (const node of layer.values()) {
            const moves = enumerateMoves(law, node.total, digits, mode, fiveSet, tenSet, capped, rangeMax);
            for (const mv of moves) {
                const nt = node.total + mv.v;
                const tr = mv.trig ? Math.min(need, node.tr + 1) : node.tr;
                const ng = mv.neg ? Math.min(negNeed, node.ng + 1) : node.ng;
                const key = keyOf(nt, tr, ng);
                let child = next.get(key);
                if (!child) {
                    child = { key, total: nt, tr, ng, preds: [] };
                    next.set(key, child);
                }
                if (child.preds.length < DIVERSITY_MAX_PREDS) {
                    child.preds.push({ pk: node.key, v: mv.v });
                }
            }
        }
        if (next.size > DIVERSITY_MAX_STATES) return null; // too large -> plain walk
        if (next.size === 0) break; // dead layer -> no answers -> infeasible
        layer = next;
        layers.push(layer);
    }

    if (layers.length !== steps + 1) return null; // walk died early -> infeasible

    const answers = [];
    const seen = new Set();
    for (const node of layer.values()) {
        if (node.tr === need && node.ng === negNeed && !seen.has(node.total)) {
            seen.add(node.total);
            answers.push(node.total);
        }
    }
    if (answers.length === 0) return null; // infeasible -> caller falls back (throws)
    return { layers, answers, need, negNeed };
}

/**
 * Retrieve (or build and cache) the reachability layers for a session's settings.
 * Layers depend only on the settings, not the RNG, so they are safely reused
 * across every example in the session and across identical repeat sessions.
 * @returns built layers, or null to signal "fall back to the plain walk".
 */
function getDiversityLayers(cfg, mode) {
    const sig = [
        mode,
        cfg.law,
        cfg.digits,
        cfg.numbers,
        [...cfg.fiveSet].sort((a, b) => a - b).join(','),
        [...cfg.tenSet].sort((a, b) => a - b).join(','),
    ].join('|');
    if (diversityCache.has(sig)) return diversityCache.get(sig);
    const built = buildDiversityLayers(cfg, mode);
    diversityCache.set(sig, built);
    if (diversityCache.size > DIVERSITY_CACHE_LIMIT) {
        diversityCache.delete(diversityCache.keys().next().value);
    }
    return built;
}

/**
 * Sample one add/sub example: pick a reachable answer uniformly, then walk a
 * random legal path back to a valid first term. Every invariant is guaranteed by
 * construction (moves came from enumerateMoves; the end state met both quotas).
 */
function sampleDiverseExample(rng, built) {
    const { layers, answers, need, negNeed } = built;
    const steps = layers.length - 1;
    const target = pick(rng, answers);

    const ends = [];
    for (const node of layers[steps].values()) {
        if (node.total === target && node.tr === need && node.ng === negNeed) ends.push(node);
    }
    let cur = pick(rng, ends);

    const revTerms = [];
    for (let k = steps; k >= 1; k--) {
        const edge = pick(rng, cur.preds);
        revTerms.push(edge.v);
        cur = layers[k - 1].get(edge.pk);
    }

    const terms = [cur.total];
    for (let i = revTerms.length - 1; i >= 0; i--) terms.push(revTerms[i]);
    return { op: 'addsub', terms, answer: target };
}

/**
 * multiply: `a` has `digits` digits (a >= 2 so ×1 is skipped), b in [2,9].
 */
function generateMultiply(rng, digits) {
    const aLo = digits === 1 ? 2 : pow10(digits - 1);
    const aHi = pow10(digits) - 1;
    const a = randInt(rng, aLo, aHi);
    const b = randInt(rng, 2, 9);
    return { op: 'multiply', a, b, answer: a * b };
}

/**
 * divide: quotient q has `digits` digits (q >= 2), divisor b in [2,9],
 * a = q*b so integer division is guaranteed by construction; answer = q.
 */
function generateDivide(rng, digits) {
    const qLo = digits === 1 ? 2 : pow10(digits - 1);
    const qHi = pow10(digits) - 1;
    const q = randInt(rng, qLo, qHi);
    const b = randInt(rng, 2, 9);
    return { op: 'divide', a: q * b, b, answer: q };
}

/**
 * Estimated session length in seconds for the settings UI live label.
 * @param {object} settings
 * @returns {number} whole seconds
 */
export function estimateSessionSeconds(settings) {
    const s = settings && typeof settings === 'object' ? settings : {};
    const operation =
        s.operation === 'multiply' || s.operation === 'divide' ? s.operation : 'addsub';
    const examples = clampInt(s.examples, LIMITS.examples, 10);
    const pauseMs = clampInt(s.pause_ms, LIMITS.pauseMs, 1000);
    const numbers = operation === 'addsub' ? clampInt(s.numbers, LIMITS.numbers, 5) : 1;

    const pauseSec = pauseMs / 1000;
    const gap = Math.min(0.08, pauseSec * 0.1);
    const perExample = 3 + numbers * pauseSec + (numbers - 1) * gap + 6 + 1.5;
    return Math.round(examples * perExample);
}

/**
 * Generate a full session of examples for the given settings.
 * @param {object} settings normalized game settings (see module docs)
 * @param {() => number} [rng] injected uniform RNG in [0,1); defaults to Math.random
 * @returns {{examples: Array<object>, estimatedSeconds: number}}
 */
export function generateSession(settings, rng = Math.random) {
    const cfg = normalizeSettings(settings);
    const examples = [];

    // For add/sub/addsub at digits <= 2 the answer-diversity sampler replaces the
    // funnel-prone plain walk. Layers are built once per session and reused; a
    // null result (state space too large, or infeasible) falls back to the plain
    // walk, which either succeeds for large feasible combos or throws for
    // impossible ones — feasibility behaviour is unchanged.
    const walkMode =
        cfg.operation === 'add' || cfg.operation === 'sub' || cfg.operation === 'addsub';
    const diverse =
        walkMode && cfg.digits <= DIVERSITY_MAX_DIGITS
            ? getDiversityLayers(cfg, cfg.operation)
            : null;

    for (let i = 0; i < cfg.examples; i++) {
        if (cfg.operation === 'multiply') {
            examples.push(generateMultiply(rng, cfg.digits));
        } else if (cfg.operation === 'divide') {
            examples.push(generateDivide(rng, cfg.digits));
        } else if (diverse) {
            examples.push(sampleDiverseExample(rng, diverse));
        } else if (cfg.operation === 'add') {
            examples.push(generateExampleAdd(rng, cfg));
        } else if (cfg.operation === 'sub') {
            examples.push(generateExampleSub(rng, cfg));
        } else {
            examples.push(generateExampleAddSub(rng, cfg));
        }
    }
    return { examples, estimatedSeconds: estimateSessionSeconds(settings) };
}
