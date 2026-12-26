export class FakeElement {
    constructor(tag) {
        this.tag = tag;
        this.children = [];
        this.parent = null;
        this.listeners = {};
        this.dataset = {};
        this.attributes = new Set();
        this.style = { values: {}, setProperty: (name, value) => { this.style.values[name] = value; } };
        this.clientWidth = 0;
        this.clientHeight = 0;
        this.classes = new Set();
        this.textContent = '';
        this.hidden = false;
        this.className = '';
        this.classList = {
            add: (...names) => names.forEach((name) => this.classes.add(name)),
            remove: (...names) => names.forEach((name) => this.classes.delete(name)),
            contains: (name) => this.classes.has(name) || this.className.split(' ').includes(name),
        };
    }

    append(...nodes) {
        nodes.forEach((node) => {
            node.parent = this;
            this.children.push(node);
        });
    }

    replaceChildren(...nodes) {
        this.children = [];
        this.append(...nodes);
    }

    focus() {
        globalThis.document.activeElement = this;
    }

    setAttribute(name) {
        this.attributes.add(name);
    }

    toggleAttribute(name, on) {
        if (on) this.attributes.add(name);
        else this.attributes.delete(name);
    }

    addEventListener(type, handler) {
        (this.listeners[type] ||= []).push(handler);
    }

    removeEventListener(type, handler) {
        this.listeners[type] = (this.listeners[type] || []).filter((item) => item !== handler);
    }

    all() {
        return this.children.flatMap((child) => [child, ...child.all()]);
    }

    querySelectorAll(selector) {
        const name = selector.replace('.', '');
        return this.all().filter((node) => node.classList.contains(name));
    }

    querySelector(selector) {
        return selector === 'strong' ? this.all().find((node) => node.tag === 'strong') ?? null : null;
    }

    contains(node) {
        return node === this || this.all().includes(node);
    }

    closest(selector) {
        const name = selector.replace('.', '');
        for (let node = this; node; node = node.parent) if (node.classList.contains(name)) return node;
        return null;
    }

    cloneNode() {
        return new FakeElement(this.tag);
    }

    fire(type, event) {
        (this.listeners[type] || []).forEach((handler) => handler({ currentTarget: this, target: event.target ?? this, ...event }));
    }
}

const realGlobals = {};
export let clock;
export let timers;
export let resized;

export const press = (board, cell, pointerId = 1) => board.fire('pointerdown', { target: cell, pointerId, pointerType: 'touch' });
export const release = (pointerId = 1, type = 'pointerup') => window.fire(type, { pointerId });

export function tickTo(ms) {
    while (true) {
        const due = timers.filter((timer) => !timer.cleared && timer.at <= ms).sort((a, b) => a.at - b.at)[0];
        if (!due) break;
        clock = due.at;
        if (due.every) due.at += due.every;
        else due.cleared = true;
        due.fn();
    }
    clock = ms;
}

export function installPage() {
    clock = 0;
    timers = [];
    ['document', 'window', 'ResizeObserver', 'requestAnimationFrame', 'cancelAnimationFrame', 'Element', 'performance', 'setInterval', 'setTimeout', 'clearInterval', 'clearTimeout', 'fetch'].forEach((key) => {
        realGlobals[key] = Object.getOwnPropertyDescriptor(globalThis, key);
    });
    const define = (key, value) => Object.defineProperty(globalThis, key, { value, configurable: true, writable: true });
    define('document', { createElement: (tag) => new FakeElement(tag), activeElement: null });
    define('window', Object.assign(new FakeElement('window'), {
        innerWidth: 1366,
        innerHeight: 641,
        matchMedia: () => ({ matches: window.innerHeight <= 480 && window.innerWidth >= window.innerHeight * 1.5 }),
        getComputedStyle: () => ({ getPropertyValue: () => '0px' }),
    }));
    define('ResizeObserver', class {
        constructor(handler) { resized = handler; }
        observe() {}
        disconnect() {}
    });
    define('requestAnimationFrame', (handler) => { handler(); return 0; });
    define('cancelAnimationFrame', () => {});
    define('Element', FakeElement);
    define('performance', { now: () => clock });
    define('setInterval', (fn, every) => {
        const timer = { fn, every, at: clock + every, cleared: false };
        timers.push(timer);
        return timer;
    });
    define('setTimeout', (fn, delay) => {
        const timer = { fn, at: clock + delay, cleared: false };
        timers.push(timer);
        return timer;
    });
    define('clearInterval', (timer) => { if (timer) timer.cleared = true; });
    define('clearTimeout', (timer) => { if (timer) timer.cleared = true; });
}

export function restorePage() {
    Object.entries(realGlobals).forEach(([key, descriptor]) => {
        if (descriptor) Object.defineProperty(globalThis, key, descriptor);
        else delete globalThis[key];
    });
}

export function resizeTo(stage, [width, height]) {
    Object.assign(window, { innerWidth: width, innerHeight: height });
    Object.assign(stage, { clientWidth: width, clientHeight: height - 56 });
}
