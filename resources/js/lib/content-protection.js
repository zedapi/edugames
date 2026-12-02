const VIOLATION_EVENT = 'edugames:security-violation';

function isEditableTarget(target) {
    if (!(target instanceof Element)) {
        return false;
    }

    const tagName = target.tagName.toLowerCase();

    return target.isContentEditable
        || ['input', 'textarea', 'select'].includes(tagName)
        || Boolean(target.closest('[contenteditable="true"]'));
}

function createViolationEvent(reason, now) {
    const detail = { reason, detectedAt: now() };

    if (typeof CustomEvent === 'function') {
        return new CustomEvent(VIOLATION_EVENT, { bubbles: true, detail });
    }

    return { type: VIOLATION_EVENT, detail };
}

export function createContentProtection(options = {}) {
    const target = options.target || document;
    const now = options.now || (() => Date.now());
    const performanceNow = options.performanceNow || (() => (
        typeof performance !== 'undefined' && typeof performance.now === 'function'
            ? performance.now()
            : Date.now()
    ));
    const dimensions = options.dimensions || (() => ({
        outerWidth: window.outerWidth,
        innerWidth: window.innerWidth,
        outerHeight: window.outerHeight,
        innerHeight: window.innerHeight,
    }));
    const debuggerProbe = options.debuggerProbe || (() => {
        const start = performanceNow();
        Function('debugger')();
        return performanceNow() - start;
    });
    const setTimer = options.setInterval || ((callback, delay) => window.setInterval(callback, delay));
    const clearTimer = options.clearInterval || ((id) => window.clearInterval(id));
    const threshold = Math.max(80, Number(options.threshold) || 160);
    const debuggerThresholdMs = Math.max(50, Number(options.debuggerThresholdMs) || 100);
    const intervalMs = Math.max(250, Number(options.intervalMs) || 500);
    let started = false;
    let timerId = null;
    let open = false;

    const emit = (reason) => {
        target.dispatchEvent(createViolationEvent(reason, now));
    };

    const handleContextMenu = (event) => {
        if (isEditableTarget(event.target)) {
            return;
        }

        event.preventDefault();
    };

    const handleKeydown = (event) => {
        const key = String(event.key || '').toLowerCase();
        const isF12 = event.key === 'F12';
        const isInspectCombo = (event.ctrlKey && event.shiftKey && ['i', 'j', 'c'].includes(key))
            || (event.metaKey && event.altKey && key === 'i');
        const isViewSource = (event.ctrlKey && ['u', 's'].includes(key))
            || (event.metaKey && key === 'u');

        if (!isF12 && !isInspectCombo && !isViewSource) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        if (isF12 || isInspectCombo) {
            emit('shortcut');
        }
    };

    const inspectDimensions = () => {
        const size = dimensions();
        const widthGap = Math.abs(Number(size.outerWidth || 0) - Number(size.innerWidth || 0));
        const heightGap = Math.abs(Number(size.outerHeight || 0) - Number(size.innerHeight || 0));
        const nextOpen = widthGap > threshold || heightGap > threshold;

        if (nextOpen && !open) {
            emit('devtools-open');
        }

        open = nextOpen;
    };

    const inspectDebuggerPause = () => {
        if (debuggerProbe() > debuggerThresholdMs) {
            emit('debugger');
        }
    };

    const inspect = () => {
        inspectDimensions();
        inspectDebuggerPause();
    };

    return {
        start() {
            if (started) {
                return;
            }

            started = true;
            target.addEventListener('contextmenu', handleContextMenu);
            target.addEventListener('keydown', handleKeydown, true);
            timerId = setTimer(inspect, intervalMs);
        },
        stop() {
            if (!started) {
                return;
            }

            started = false;
            target.removeEventListener?.('contextmenu', handleContextMenu);
            target.removeEventListener?.('keydown', handleKeydown, true);

            if (timerId !== null) {
                clearTimer(timerId);
                timerId = null;
            }
        },
    };
}
