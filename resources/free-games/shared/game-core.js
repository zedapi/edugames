function comparePanels(a, b) {
    if (a.score !== b.score) return b.score - a.score;
    if (a.level !== b.level) return b.level - a.level;
    return a.wrongTaps - b.wrongTaps;
}

export function rankPanels(panels) {
    const sorted = [...panels].sort(comparePanels);
    let place = 0;
    const ranked = sorted.map((panel, index) => {
        if (index === 0 || comparePanels(sorted[index - 1], panel) !== 0) place = index + 1;
        return { panel, place };
    });
    const winners = ranked.filter((entry) => entry.place === 1).map((entry) => entry.panel);

    return { ranked, winners, draw: winners.length > 1 };
}
