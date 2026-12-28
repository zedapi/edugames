import { motionAllowed } from './motion.js';
import './style.css';

const config = typeof window === 'undefined' ? undefined : window.__GAME_BG__;

if (config?.scenes && config.scope === 'page') {
    const root = document.documentElement;
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    let player;
    let loading;

    const wanted = () => {
        const id = root.getAttribute('data-game-bg');
        if (!root.hasAttribute('data-game-bg-active') || root.hasAttribute('data-game-bg-hold') || !Object.hasOwn(config.scenes, id ?? '')) {
            return null;
        }
        return { id, still: !motionAllowed() };
    };

    const sync = async () => {
        try {
            if (!wanted()) {
                player?.hide();
                return;
            }
            if (!player) {
                loading ??= import('./player.js').then((module) => module.createPlayer(config));
                try {
                    player = await loading;
                } catch {
                    loading = undefined;
                    return;
                }
            }
            const latest = wanted();
            if (latest) player.show(latest.id, { still: latest.still });
            else player.hide();
        } catch {
            player?.hide();
        }
    };

    window.addEventListener('game-bg:change', sync);
    reducedMotion.addEventListener?.('change', sync);
    new MutationObserver(sync).observe(root, { attributes: true, attributeFilter: ['data-game-bg-hold'] });
    sync();
}
