const FILTERS_FROM = 6;
const AWAY = ["offline", "timeout", "server_error"];
const ENDED = { session_ended: "unauthorized", replaced: "replaced" };

export function createPublicRooms({ section, connection, roomUrl }) {
    const list = section.querySelector("[data-public-list]");
    const template = section.querySelector("[data-public-card]");
    const filtersBox = section.querySelector("[data-public-filters]");
    const more = section.querySelector("[data-public-more]");
    const selects = [...section.querySelectorAll("[data-public-filter]")];
    const rooms = new Map();
    let cursor = "";
    let total = 0;
    let run = 0;

    const filters = () => Object.fromEntries(selects.map((select) => [select.dataset.publicFilter, select.value]));
    const filtered = () => selects.some((select) => select.value !== "");
    const matches = (room) => {
        const chosen = filters();
        return (
            (!chosen.mode || chosen.mode === room.mode) &&
            (!chosen.language || chosen.language === room.language) &&
            (chosen.timeLimitSec === "" || Number(chosen.timeLimitSec) === Number(room.timeLimitSec))
        );
    };

    function say(state) {
        section.querySelectorAll("[data-public-state]").forEach((node) => {
            node.hidden = node.dataset.publicState !== state;
        });
    }

    function refused(code) {
        list.replaceChildren();
        say(AWAY.includes(code) ? "offline" : code);
    }

    function card(room) {
        const node = template.content.firstElementChild.cloneNode(true);
        const subject = node.querySelector("[data-public-subject]");
        node.querySelector("[data-public-host]").textContent = room.hostName;
        subject.textContent = room.mode === "math" ? subject.dataset.math : room.subjectName;
        const time = node.querySelector(`[data-public-time="${Number(room.timeLimitSec)}"]`);
        if (time) {
            time.hidden = false;
        }
        node.querySelector("[data-public-join]").href = roomUrl(room.code);
        return node;
    }

    function render() {
        const shown = [...rooms.values()];
        list.replaceChildren(...shown.map(card));
        filtersBox.hidden = !filtered() && total < FILTERS_FROM;
        more.hidden = !cursor;
        say(shown.length ? "" : filtered() ? "none" : "empty");
    }

    function take(answer) {
        (answer.rooms || []).forEach((room) => rooms.set(room.code, room));
        cursor = answer.cursor || "";
        total = Number(answer.total || rooms.size);
        render();
    }

    async function load() {
        run += 1;
        const own = run;
        rooms.clear();
        cursor = "";
        say("loading");
        const answer = await connection.request("lobby:subscribe", { filters: filters() });
        if (own !== run) {
            return;
        }
        if (answer.ok) {
            take(answer);
        } else {
            refused(answer.error_code);
        }
    }

    selects.forEach((select) => select.addEventListener("change", load));
    more.addEventListener("click", async () => {
        const own = run;
        const answer = await connection.request("lobby:page", { filters: filters(), cursor });
        if (answer.ok && own === run) {
            take(answer);
        }
    });
    connection.on("lobby:room:upsert", (room) => {
        if (matches(room)) {
            total += rooms.has(room.code) ? 0 : 1;
            rooms.set(room.code, room);
            render();
        }
    });
    connection.on("lobby:room:remove", ({ code }) => {
        if (rooms.delete(code)) {
            total -= 1;
            render();
        }
    });
    connection.onStatus((status) => {
        if (status === "online") {
            load();
        } else if (status !== "connecting") {
            say(ENDED[status] || "offline");
        }
    });

    return {
        async start() {
            const answer = await connection.connect();
            if (!answer.ok) {
                refused(answer.error_code);
            }
        },
    };
}
