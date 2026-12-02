export const PENDING_SECURITY_ACTION_KEY = 'edugames:profile:pending-security-action';

// Left behind at logout, a pending action would be replayable by whoever signs
// in next in the same tab; the resume path's account check is the second layer.
export function clearPendingSecurityAction() {
    try {
        window.sessionStorage.removeItem(PENDING_SECURITY_ACTION_KEY);
    } catch {
        // sessionStorage can be unavailable in private mode or with blocked cookies.
    }
}
