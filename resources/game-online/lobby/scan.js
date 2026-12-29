import { trapDialogFocus } from "../../js/lib/modal-focus.js";
import { loadModule } from "../net/load-module.js";
import { CODE_PATTERN } from "../shared.js";

const SCAN_EVERY_MS = 200;
const GAME_PATH = /^\/(?:(?:uz|ru|en|de|es)\/)?(?:games\/online|game\/online|game-online)(?:\/[0-9]{6}|\/invite\/[A-Za-z0-9_-]{8,80})?\/?$/;

export function addressFromScan(text, { origin, roomUrl }) {
    const value = String(text || "").trim();
    const digits = value.replace(/[\s-]+/g, "");
    if (CODE_PATTERN.test(digits)) {
        return roomUrl(digits);
    }
    try {
        const url = new URL(value);
        return url.origin === origin && GAME_PATH.test(url.pathname) ? url.href : "";
    } catch (_) {
        return "";
    }
}

const reasonOf = (error) => {
    if (error?.name === "NotAllowedError" || error?.name === "SecurityError") {
        return "denied";
    }
    return error?.name === "NotFoundError" || error?.name === "OverconstrainedError" ? "missing" : "failed";
};

export function createScanner({
    dialog,
    onText,
    media = () => navigator.mediaDevices,
    loadDecoder = () => loadModule(() => import("jsqr")).then((module) => module.default),
}) {
    const video = dialog.querySelector("[data-scan-video]");
    const canvas = document.createElement("canvas");
    let run = 0;
    let open = false;
    let stream = null;
    let timer = null;
    let release = null;

    function say(state) {
        dialog.querySelectorAll("[data-scan-state]").forEach((node) => {
            node.hidden = node.dataset.scanState !== state;
        });
    }

    const stopTracks = (target) => target?.getTracks().forEach((track) => track.stop());

    function close() {
        if (!open) {
            return;
        }
        open = false;
        run += 1;
        clearTimeout(timer);
        stopTracks(stream);
        stream = null;
        video.srcObject = null;
        dialog.hidden = true;
        release?.();
        release = null;
    }

    function read(decode, own) {
        if (own !== run) {
            return;
        }
        const { videoWidth: width, videoHeight: height } = video;
        if (width && height) {
            canvas.width = width;
            canvas.height = height;
            const context = canvas.getContext("2d", { willReadFrequently: true });
            context.drawImage(video, 0, 0, width, height);
            const found = decode(context.getImageData(0, 0, width, height).data, width, height);
            if (found?.data) {
                if (onText(found.data)) {
                    close();
                    return;
                }
                say("foreign");
            }
        }
        timer = setTimeout(() => read(decode, own), SCAN_EVERY_MS);
    }

    async function start() {
        if (open) {
            return;
        }
        open = true;
        run += 1;
        const own = run;
        dialog.hidden = false;
        say("starting");
        release = trapDialogFocus(dialog.querySelector("[data-scan-panel]"), { onEscape: close, initialFocus: "[data-scan-dismiss]" });
        try {
            const granted = await media().getUserMedia({ video: { facingMode: { ideal: "environment" } }, audio: false });
            if (own !== run) {
                stopTracks(granted);
                return;
            }
            stream = granted;
            video.srcObject = granted;
            await video.play();
            const decode = await loadDecoder();
            say("");
            read(decode, own);
        } catch (error) {
            if (own === run) {
                say(reasonOf(error));
            }
        }
    }

    dialog.querySelectorAll("[data-scan-close]").forEach((node) => node.addEventListener("click", close));

    return { start, close };
}
