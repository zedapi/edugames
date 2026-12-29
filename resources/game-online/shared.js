export const CODE_PATTERN = /^[0-9]{6}$/;
export const SETUP_KEY = "edugames:online-tug:setup";

export function usableName(value) {
    const length = [...String(value || "").trim()].length;
    return length >= 2 && length <= 32;
}

export function clockText(seconds) {
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, "0")}`;
}

export function storageOf(name) {
    try {
        return window[name];
    } catch (_) {
        return null;
    }
}

export const returnRefusal = (answer) => (answer.error_code === "offline" ? { ...answer, error_code: "timeout" } : answer);
