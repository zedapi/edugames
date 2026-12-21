export function playClip(audio) {
    if (!audio) return null;
    try {
        const clip = audio.cloneNode(true);
        clip.volume = audio.volume;
        const played = clip.play();
        if (played && typeof played.catch === 'function') played.catch(() => {});

        return clip;
    } catch (error) {}

    return null;
}
