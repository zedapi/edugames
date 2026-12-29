const WHY = { paused: "resume", finished: "rematch" };

function awayWhilePaused(room) {
    return Object.fromEntries(
        Object.entries(room.players || {}).map(([side, player]) => [
            side,
            player && { ...player, away: room.status === "paused" && !player.connected },
        ]),
    );
}

export function createRoomReader() {
    let match = 1;
    let status = "";
    let counted = null;

    return (room) => {
        if (status === "finished" && room.status !== "finished") {
            match += 1;
        }
        const matchId = `live-${match}`;
        const events = [["room:state", { ...room, matchId, players: awayWhilePaused(room) }]];
        const startsAt = room.phase === "countdown" ? room.startsAt : null;
        if (startsAt && startsAt !== counted) {
            events.push(["match:countdown", { matchId, startsAt, why: WHY[status] || "start" }]);
        }
        counted = startsAt;
        status = room.status;
        return events;
    };
}
