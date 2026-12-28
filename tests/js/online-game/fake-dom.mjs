export function fakeNode() {
    const found = new Map();
    const listeners = new Map();
    const classes = new Set();
    const node = {
        hidden: false,
        disabled: false,
        textContent: "",
        value: "",
        href: "",
        dataset: {},
        attributes: {},
        classList: {
            toggle: (name, on) => (on ? classes.add(name) : classes.delete(name)),
            contains: (name) => classes.has(name),
        },
        set innerHTML(value) {
            throw new Error(`innerHTML written: ${value}`);
        },
        querySelector(selector) {
            if (!found.has(selector)) {
                found.set(selector, fakeNode());
            }
            return found.get(selector);
        },
        querySelectorAll: () => [],
        addEventListener: (type, listener) => listeners.set(type, listener),
        removeEventListener: (type) => listeners.delete(type),
        fire: (type) => listeners.get(type)?.({ preventDefault() {} }),
        setAttribute: (name, value) => (node.attributes[name] = String(value)),
        removeAttribute: (name) => delete node.attributes[name],
        focus() {},
    };
    return node;
}
