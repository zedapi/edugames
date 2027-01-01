const FILES = {
    frame: () => import('./frame.js'),
    blocks: () => import('./blocks.js'),
    line: () => import('./line.js'),
    bar: () => import('./bar.js'),
    share: () => import('./share.js'),
    ruler: () => import('./ruler.js'),
    scale: () => import('./scale.js'),
    clock: () => import('./clock.js'),
    places: () => import('./places.js'),
    parts: () => import('./parts.js'),
    hundred: () => import('./hundred.js'),
    grid: () => import('./grid.js'),
    division: () => import('./division.js'),
    round: () => import('./round.js'),
};

function typeOf(host) {
    try {
        return JSON.parse(host.dataset.live).type;
    } catch {
        return null;
    }
}

export async function loadTools(hosts) {
    const types = [...new Set([...hosts].map(typeOf))].filter((type) => Object.hasOwn(FILES, type));
    const tools = await Promise.all(types.map((type) => FILES[type]().catch((error) => {
        window.reportError?.(error);
    })));

    return Object.fromEntries(types.map((type, index) => [type, tools[index]]));
}
