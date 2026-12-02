window.ensureEcho = async () => {
    if (!window.Echo) {
        try {
            await import('./echo');
        } catch {
            return null;
        }
    }

    return window.Echo ?? null;
};
