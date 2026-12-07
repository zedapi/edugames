import { applyGateResponse, guestGate, isQuotaRefusal, readGateState } from '../../js/lib/guest-gate.js';

let pending = null;

/**
 * A quota refusal is not a failed start: it is answered by the gate and must not reach
 * the generic "reload and try again" notice.
 */
export function gateRefusedRound(response, data) {
    if (!isQuotaRefusal(response?.status, data)) {
        return false;
    }

    applyGateResponse(response?.status, data);

    return true;
}

export function gateRefusalError() {
    const error = new Error('');

    error.guestGate = true;

    return error;
}

export function armGuestGate(data) {
    pending = readGateState(data);
}

/** The soft arm opens between rounds, so the armed state waits for the round to end. */
export function flushGuestGate() {
    const state = pending;

    pending = null;

    if (state) {
        guestGate()?.apply(state);
    }
}
