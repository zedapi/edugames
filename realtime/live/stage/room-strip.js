if (window === window.top) {
    const canvas = document.createElement('canvas');
    const context = canvas.getContext('2d', { alpha: false });
    const look = {
        all: 'initial', position: 'fixed', inset: 'auto', top: `${FRAME_CODE_TOP}px`, left: '0', display: 'block',
        width: '1920px', height: `${FRAME_CODE_CELL}px`, margin: '0', padding: '0', border: '0', 'z-index': '2147483647',
    };

    canvas.width = FRAME_CODE_BYTES * 8 * FRAME_CODE_CELL;
    canvas.height = FRAME_CODE_CELL;
    canvas.popover = 'manual';
    Object.entries(look).forEach(([name, value]) => canvas.style.setProperty(name, value, 'important'));

    const isOnTop = (root) => canvas.parentNode === root
        && document.elementFromPoint(canvas.width / 2, FRAME_CODE_TOP + FRAME_CODE_CELL / 2) === canvas;

    let drawn = '';

    const paint = () => {
        const root = document.documentElement;

        requestAnimationFrame(paint);

        if (! root) {
            return;
        }

        const { liveBeat, liveScene } = root.dataset;
        const scene = liveBeat && (liveScene === '1' || liveScene === '2') ? Number(liveScene) : SCENE_CODES.idle;

        const wanted = `${liveBeat} ${scene}`;

        if (drawn !== wanted) {
            drawn = wanted;
            drawFrameCode(context, encodeFrameCode({
                generation: LIVE_STRIP.generation,
                tick: Number(liveBeat ?? 0),
                scene,
                revision: LIVE_STRIP.choice,
            }));
        }

        if (! isOnTop(root)) {
            root.append(canvas);
            canvas.showPopover();
        }
    };

    paint();
}
