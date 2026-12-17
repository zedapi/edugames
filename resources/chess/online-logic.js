export const PROVISIONAL_GAMES = 10;
export const BOT_OFFER_MS = 45000;
export const LOW_CLOCK_MS = 20000;
export const PHRASES = ['hello', 'good_luck', 'good_move', 'thanks', 'well_played', 'sorry', 'oops', 'good_game'];
export const REPORT_REASONS = ['cheating', 'bad_name', 'stalling', 'other'];
export const QUEUE_CONTROLS = ['5+3', '10+0'];
export const ROOM_CONTROLS = ['5+3', '10+0', '3+2', '15+10', 'none'];
export const REASONS = ['checkmate', 'resign', 'timeout', 'stalemate', 'agreement', 'insufficient', 'threefold', 'fifty_moves', 'timeout_insufficient', 'abandoned', 'no_start', 'aborted'];

export function formatClock(ms) {
    const total = Math.max(0, Math.ceil((Number(ms) || 0) / 1000));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const seconds = total % 60;
    const pad = (value) => String(value).padStart(2, '0');
    return hours > 0 ? `${hours}:${pad(minutes)}:${pad(seconds)}` : `${minutes}:${pad(seconds)}`;
}

export function ratingClassOf(control, controls) {
    const entry = controls && Object.prototype.hasOwnProperty.call(controls, control) ? controls[control] : null;
    return entry ? entry.class : null;
}

export function leagueFor(rating, leagues) {
    let current = leagues[0];
    leagues.forEach((league) => {
        if (league.min === null || rating >= league.min) {
            current = league;
        }
    });
    return current ? current.key : null;
}

export function nextLeague(rating, leagues) {
    const index = leagues.findIndex((league) => league.key === leagueFor(rating, leagues));
    const next = leagues[index + 1];
    if (!next) {
        return null;
    }
    const from = leagues[index].min === null ? 0 : leagues[index].min;
    return {key: next.key, from, to: next.min, remaining: Math.max(0, next.min - rating)};
}

export function leagueProgress(rating, leagues) {
    const next = nextLeague(rating, leagues);
    if (!next) {
        return 1;
    }
    const span = next.to - next.from;
    return span <= 0 ? 1 : Math.min(1, Math.max(0, (rating - next.from) / span));
}

export function readRating(ratings, ratingClass) {
    const entry = ratings && ratingClass ? ratings[ratingClass] : null;
    if (!Array.isArray(entry)) {
        return {rating: null, games: 0, provisional: true};
    }
    return {rating: Math.round(Number(entry[0])), games: Number(entry[1]) || 0, provisional: (Number(entry[1]) || 0) < PROVISIONAL_GAMES};
}

export function ratingText(entry) {
    if (entry.rating === null) {
        return '';
    }
    return `${entry.rating}${entry.provisional ? '?' : ''}`;
}

export function outcomeFor(result, you) {
    if (result === 'aborted') {
        return 'aborted';
    }
    if (result === 'draw') {
        return 'draw';
    }
    return result === you ? 'win' : 'loss';
}

export function reasonKey(outcome, reason) {
    return `reasons.${outcome}.${REASONS.includes(reason) ? reason : 'aborted'}`;
}

export function ratingExpected(game) {
    return Boolean(game.rated) && game.result !== 'aborted';
}

export function ratingSummary(note, side) {
    if (note) {
        return {kind: 'note', note};
    }
    if (!side) {
        return {kind: 'none'};
    }
    return {kind: 'moved', before: side.before, after: side.after, delta: side.after - side.before, games: side.games};
}

export function signed(value) {
    return value > 0 ? `+${value}` : String(value);
}

export function createClockModel() {
    let base = {white: null, black: null};
    let running = false;
    let turn = 'white';
    let at = 0;
    return {
        set(clock, nextTurn, now) {
            if (!clock) {
                base = {white: null, black: null};
                running = false;
                return;
            }
            base = {white: clock.white, black: clock.black};
            running = Boolean(clock.running);
            turn = nextTurn;
            at = now;
        },
        read(color, now) {
            if (base[color] === null) {
                return null;
            }
            const spent = running && turn === color ? Math.max(0, now - at) : 0;
            return Math.max(0, base[color] - spent);
        },
        isRunning() {
            return running;
        },
    };
}

export function classifyPacket(currentPly, packetPly) {
    if (packetPly === currentPly + 1) {
        return 'apply';
    }
    if (packetPly <= currentPly) {
        return 'ignore';
    }
    return 'resync';
}

export function remainingFrom(ms, since, now) {
    return Math.max(0, Number(ms) - Math.max(0, now - since));
}

export function queueWindowText(window, t) {
    if (!window) {
        return t('hub.window_any');
    }
    return t('hub.window_range', {min: window.min, max: window.max});
}

export function errorKey(code) {
    const known = ['rate_limited', 'unavailable', 'not_found', 'not_allowed', 'already_playing', 'not_your_turn', 'stale_ply', 'illegal', 'game_over', 'blocked', 'offline', 'timeout', 'unauthorized', 'bad_request'];
    return `errors.${known.includes(code) ? code : 'unavailable'}`;
}

export function pinnedRow(rows, mePid, visibleCount) {
    const index = rows.findIndex((row) => row.pid === mePid);
    if (index < 0 || index < visibleCount) {
        return null;
    }
    return rows[index];
}

export function resultBadge(value) {
    if (value === 1) {
        return {text: '+', kind: 'win'};
    }
    if (value === 0.5) {
        return {text: '=', kind: 'draw'};
    }
    return {text: '\u2212', kind: 'loss'};
}

export function parseFen(fen) {
    const squares = [];
    String(fen).split(' ')[0].split('/').forEach((rank, rankIndex) => {
        let file = 0;
        rank.split('').forEach((char) => {
            if (/\d/.test(char)) {
                file += Number(char);
                return;
            }
            const color = char === char.toUpperCase() ? 'w' : 'b';
            squares.push({file, rank: 7 - rankIndex, piece: `${color}${char.toLowerCase()}`});
            file += 1;
        });
    });
    return squares;
}

export function squareCoords(square) {
    return {file: square.charCodeAt(0) - 97, rank: Number(square.charAt(1)) - 1};
}

export function validCode(value) {
    return /^[0-9]{6}$/.test(String(value));
}

export function cleanCode(value) {
    return String(value || '').replace(/\D/g, '').slice(0, 6);
}

export function backoff(attempt, base = 500, max = 5000) {
    return Math.min(max, base * 2 ** Math.max(0, attempt));
}
