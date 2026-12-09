/*
 * Design sample for the create page. The parent owns the template registry and
 * posts the current selection; this document only paints it.
 */
(() => {
    const stage = document.getElementById('stage');
    const viewport = document.getElementById('viewport');
    const kicker = document.getElementById('kicker');
    const title = document.getElementById('title');
    const slide = document.getElementById('slide');

    let allowed = [];
    let painted = '';

    const resize = () => {
        const k = Math.min(viewport.clientWidth / 1600, viewport.clientHeight / 900);
        stage.style.transform = `translate(-50%,-50%) scale(${k})`;
    };

    const fit = () => {
        const body = slide.querySelector('.s-body');

        if (!body) {
            return;
        }

        let k = 1;
        slide.style.setProperty('--k', k);

        const over = () => body.scrollHeight > body.clientHeight + 2 || body.scrollWidth > body.clientWidth + 2;

        while (over() && k > 0.5) {
            k = Math.round((k - 0.04) * 100) / 100;
            slide.style.setProperty('--k', k);
        }
    };

    const replay = () => {
        slide.classList.remove('is-active');
        void slide.offsetWidth;
        slide.classList.add('is-active');
    };

    const paint = (state) => {
        const wanted = String(state.theme || '');
        const fallback = String(state.fallback || '');
        const theme = allowed.includes(wanted) ? wanted : (allowed.includes(fallback) ? fallback : '');

        const changed = theme !== '' && theme !== painted;

        if (changed) {
            stage.className = `stage th-${theme}`;
            painted = theme;
        }

        const lang = String(state.lang || '').slice(0, 12);
        if (/^[a-zA-Z-]*$/.test(lang) && lang) {
            stage.setAttribute('lang', lang);
        }

        const kickerText = String(state.kicker || '');
        kicker.textContent = kickerText;
        kicker.hidden = kickerText === '';
        title.textContent = String(state.title || '');
        title.classList.toggle('is-placeholder', Boolean(state.placeholder));

        fit();

        if (changed) {
            replay();
        }

        resize();
    };

    window.addEventListener('message', (event) => {
        if (event.origin !== window.location.origin || !event.data || event.data.type !== 'deck-preview') {
            return;
        }

        if (Array.isArray(event.data.templates)) {
            allowed = event.data.templates.filter((id) => typeof id === 'string' && /^[a-z0-9-]+$/.test(id));
        }

        paint(event.data);
    });

    window.addEventListener('resize', resize);
    resize();

    if (window.parent !== window) {
        window.parent.postMessage({ type: 'deck-preview-ready' }, window.location.origin);
    }
})();
