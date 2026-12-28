export const OPEN_ROOM_KEY = "online_game_open_room";

export function createOpenRoom({ storage, now = () => Date.now() }) {
    function read() {
        try {
            const record = JSON.parse(storage.getItem(OPEN_ROOM_KEY) || "null");
            if (!record || !/^[0-9]{6}$/.test(record.code)) {
                return null;
            }
            if (record.endsAt !== null && !(record.endsAt > now())) {
                storage.removeItem(OPEN_ROOM_KEY);
                return null;
            }
            return { code: record.code, endsAt: record.endsAt };
        } catch (_) {
            return null;
        }
    }

    function write({ code, endsAt = null }) {
        try {
            storage.setItem(OPEN_ROOM_KEY, JSON.stringify({ code: String(code), endsAt: endsAt || null }));
        } catch (_) {
            return false;
        }
        return true;
    }

    function clear(code) {
        try {
            const held = read();
            if (!code || !held || held.code === String(code)) {
                storage.removeItem(OPEN_ROOM_KEY);
            }
        } catch (_) {
            return false;
        }
        return true;
    }

    return { read, write, clear };
}
