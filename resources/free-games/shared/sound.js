export function playClip(audio) {
    if (!audio) return;
    try {
        const clip = audio.cloneNode(true);
        const played = clip.play();
        if (played && typeof played.catch === 'function') played.catch(() => {});
    } catch (error) {}
}
