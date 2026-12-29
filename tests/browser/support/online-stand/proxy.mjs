import http from 'node:http';
import net from 'node:net';
import { createHash } from 'node:crypto';

const MODES = ['on', 'off', 'silent'];

export const addressOf = (browser) => {
    const [a, b, c] = createHash('sha256').update(browser).digest();

    return `10.${a}.${b}.${1 + (c % 254)}`;
};

export const createProxy = (host) => {
    const modes = new Map();
    const addresses = new Map();
    const links = new Set();
    let port = 0;

    const modeOf = (browser) => modes.get(browser) ?? 'on';
    const forwarded = (browser) => addresses.get(browser) ?? addressOf(browser);

    const link = (browser, destroy) => {
        const entry = { browser, queue: [], destroy: () => {
            links.delete(entry);
            entry.queue.length = 0;
            destroy();
        } };

        links.add(entry);

        return entry;
    };

    const pass = (entry, action) => {
        const mode = modeOf(entry.browser);

        if (mode === 'off') {
            entry.destroy();
        } else if (mode === 'silent') {
            entry.queue.push(action);
        } else {
            action();
        }
    };

    const gate = (browser, request, response, action) => {
        let upstream = null;
        const entry = link(browser, () => {
            upstream?.destroy();
            request.socket.destroy();
        });

        response.on('close', () => pass(entry, () => {
            links.delete(entry);
            upstream?.destroy();
        }));
        pass(entry, () => action(entry, (next) => { upstream = next; }));
    };

    const polling = (browser, request, response) => gate(browser, request, response, (entry, track) => {
        const upstream = http.request({
            host,
            port,
            method: request.method,
            path: request.url,
            agent: false,
            headers: { ...request.headers, 'x-forwarded-for': forwarded(browser) },
        }, (reply) => {
            const chunks = [];

            reply.on('data', (chunk) => chunks.push(chunk));
            reply.on('end', () => pass(entry, () => {
                response.writeHead(reply.statusCode, reply.headers);
                response.end(Buffer.concat(chunks));
            }));
        });

        track(upstream);
        upstream.on('error', () => pass(entry, () => request.socket.destroy()));
        request.pipe(upstream);
    });

    const websocket = (browser, request, client, head) => {
        client.on('error', () => {});

        if (modeOf(browser) === 'off') {
            client.destroy();

            return;
        }

        const upstream = net.connect(port, host);
        const entry = link(browser, () => {
            client.destroy();
            upstream.destroy();
        });
        const lines = [`${request.method} ${request.url} HTTP/1.1`];

        for (let index = 0; index < request.rawHeaders.length; index += 2) {
            if (request.rawHeaders[index].toLowerCase() !== 'x-forwarded-for') {
                lines.push(`${request.rawHeaders[index]}: ${request.rawHeaders[index + 1]}`);
            }
        }

        lines.push(`X-Forwarded-For: ${forwarded(browser)}`, '', '');
        upstream.on('error', () => {});
        pass(entry, () => upstream.write(Buffer.concat([Buffer.from(lines.join('\r\n'), 'latin1'), head])));
        client.on('data', (chunk) => pass(entry, () => upstream.write(chunk)));
        upstream.on('data', (chunk) => pass(entry, () => client.write(chunk)));
        client.on('end', () => client.end());
        client.on('close', () => pass(entry, () => {
            links.delete(entry);
            upstream.destroy();
        }));
        upstream.on('close', () => pass(entry, () => client.end()));
    };

    const set = (browser, mode) => {
        if (! MODES.includes(mode)) {
            throw new Error(`A connection is "on", "off" or "silent": ${mode}`);
        }

        modes.set(browser, mode);

        for (const entry of [...links].filter((candidate) => candidate.browser === browser)) {
            if (mode === 'off') {
                entry.destroy();
            } else if (mode === 'on') {
                entry.queue.splice(0).forEach((action) => action());
            }
        }
    };

    return {
        set,
        gate,
        polling,
        websocket,
        useAddress: (browser, address) => addresses.set(browser, address),
        useUpstream: (next) => { port = next; },
        stop: () => [...links].forEach((entry) => entry.destroy()),
    };
};
