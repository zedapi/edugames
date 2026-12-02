// A replacement the server accepted purged the row it replaced, so restoring that row's uuid posts
// an identifier `exists:media_assets,uuid` refuses and turns down the operator's whole save on a
// field they cannot see. After acceptance a refused slot falls back to the saved picture instead.

// A slot holding a temporary upload shows that upload's url in its own fields, so only a slot
// without one can lend its url as the saved picture.
export function savedImageFallback(slot = {}, declared = {}) {
    const hasTemporary = String(slot?.temporaryId || '') !== '';

    return {
        url: String(declared?.url || '') || (hasTemporary ? '' : String(slot?.url || '')),
        name: String(declared?.name || '') || (hasTemporary ? '' : String(slot?.name || '')),
    };
}

export function refusedCoverState(previous, saved = {}) {
    const snapshot = previous && typeof previous === 'object' ? previous : {};

    // With no temporary upload in the slot there was nothing for the server to purge.
    if (String(snapshot.mediaId || '') === '') {
        return { ...snapshot };
    }

    const removed = String(snapshot.remove || '0') === '1';

    return {
        ...snapshot,
        mediaId: '',
        previewUrl: removed ? '' : String(saved.previewUrl || ''),
        name: removed ? '' : String(saved.name || ''),
    };
}
