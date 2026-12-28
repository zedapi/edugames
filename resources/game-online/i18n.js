export function createI18n({ messages = {}, locale = "", loadUrlTemplate = "", fetch: fetcher = (...args) => globalThis.fetch(...args) }) {
    let current = messages;
    let currentLocale = locale;
    let wanted = 0;
    const listeners = new Set();

    function find(key) {
        const value = String(key)
            .split(".")
            .reduce((node, part) => (node && Object.hasOwn(node, part) ? node[part] : undefined), current);
        return typeof value === "string" ? value : null;
    }

    function fill(text, params) {
        return Object.keys(params || {})
            .sort((left, right) => right.length - left.length)
            .reduce((result, name) => result.replaceAll(`:${name}`, () => String(params[name])), text);
    }

    function t(key, params) {
        const text = find(key);
        return text === null ? key : fill(text, params);
    }

    async function use(next) {
        wanted += 1;
        const own = wanted;
        if (next === currentLocale) {
            return true;
        }
        try {
            const response = await fetcher(loadUrlTemplate.replace("__LOCALE__", encodeURIComponent(next)), {
                credentials: "same-origin",
                headers: { Accept: "application/json" },
            });
            const data = await response.json();
            if (own !== wanted || !data?.ok || !data.messages) {
                return false;
            }
            current = data.messages;
            currentLocale = next;
        } catch (_) {
            return false;
        }
        listeners.forEach((listener) => listener(currentLocale));
        return true;
    }

    function refusalText(answer) {
        const code = String(answer?.error_code || "");
        if (code && find(`errors.${code}`) !== null) {
            return t(`errors.${code}`, answer.params);
        }
        return String(answer?.error || "") || t("errors.server_error");
    }

    return {
        t,
        use,
        refusalText,
        locale: () => currentLocale,
        onChange(listener) {
            listeners.add(listener);
            return () => listeners.delete(listener);
        },
    };
}
