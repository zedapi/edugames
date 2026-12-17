export const LANDSCAPE_QUERY = '(orientation: landscape) and (max-height: 559.98px)';

export function isLandscapeShort() {
    return typeof window.matchMedia === 'function' && window.matchMedia(LANDSCAPE_QUERY).matches;
}

export function isFullscreen() {
    return Boolean(document.fullscreenElement || document.webkitFullscreenElement);
}

export function canFullscreen(target = document.documentElement) {
    return typeof target.requestFullscreen === 'function' || typeof target.webkitRequestFullscreen === 'function';
}

export function canLockOrientation() {
    return Boolean(window.screen && window.screen.orientation && typeof window.screen.orientation.lock === 'function');
}

export function createWideView({target = document.documentElement, onChange = () => {}} = {}) {
    let locked = false;

    function report() {
        onChange({fullscreen: isFullscreen(), locked, landscape: isLandscapeShort()});
    }

    function unlock() {
        if (!locked) {
            return;
        }
        locked = false;
        try {
            window.screen.orientation.unlock();
        } catch (error) {
            locked = false;
        }
    }

    function onFullscreenChange() {
        if (!isFullscreen()) {
            unlock();
        }
        report();
    }

    function onOrientationChange() {
        report();
    }

    document.addEventListener('fullscreenchange', onFullscreenChange);
    document.addEventListener('webkitfullscreenchange', onFullscreenChange);
    window.addEventListener('pagehide', unlock);
    window.addEventListener('orientationchange', onOrientationChange);

    async function enter() {
        let fullscreen = isFullscreen();
        if (!fullscreen && canFullscreen(target)) {
            try {
                const request = target.requestFullscreen || target.webkitRequestFullscreen;
                await request.call(target);
                fullscreen = true;
            } catch (error) {
                fullscreen = false;
            }
        }
        if (canLockOrientation()) {
            try {
                await window.screen.orientation.lock('landscape');
                locked = true;
            } catch (error) {
                locked = false;
            }
        }
        report();
        return {fullscreen, locked, needsTurn: !locked && !isLandscapeShort()};
    }

    async function exit() {
        unlock();
        if (isFullscreen()) {
            try {
                const leave = document.exitFullscreen || document.webkitExitFullscreen;
                await leave.call(document);
            } catch (error) {
                report();
            }
        }
        report();
    }

    function destroy() {
        unlock();
        document.removeEventListener('fullscreenchange', onFullscreenChange);
        document.removeEventListener('webkitfullscreenchange', onFullscreenChange);
        window.removeEventListener('pagehide', unlock);
        window.removeEventListener('orientationchange', onOrientationChange);
    }

    return {enter, exit, destroy, isFullscreen, canFullscreen: () => canFullscreen(target), canLockOrientation};
}
