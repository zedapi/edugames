const own = new URL(import.meta.url);

export async function loadModule(load) {
    if (own.origin === globalThis.location?.origin) {
        await fetch(own, { method: "HEAD", cache: "no-store" });
    }
    return load();
}
