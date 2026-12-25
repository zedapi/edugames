import {test} from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import {createRequire} from 'node:module';

const {Server} = createRequire(import.meta.url)('socket.io');

test('a refused chess connection is not retried at once and mints no further token', async (t) => {
    const calls = {attempts: 0, tokens: 0};
    const httpServer = http.createServer();
    const io = new Server(httpServer);
    io.use((socket, next) => {
        calls.attempts += 1;
        next(new Error('too_many_connections'));
    });
    await new Promise((resolve) => httpServer.listen(0, '127.0.0.1', resolve));

    globalThis.document = {addEventListener: () => {}, querySelector: () => null, visibilityState: 'visible'};
    globalThis.window = {addEventListener: () => {}};
    globalThis.fetch = async () => {
        calls.tokens += 1;
        return {ok: true, status: 200, json: async () => ({ok: true, token: 'token', expires_in: 300})};
    };
    const {getConnection} = await import('../../../resources/chess/socket.js');
    const connection = getConnection({
        urls: {token: '/token'},
        socket: {url: `http://127.0.0.1:${httpServer.address().port}`, path: '/socket.io'},
    });
    t.after(async () => {
        connection.close();
        await io.close();
    });

    await new Promise((resolve) => setTimeout(resolve, 2000));
    assert.deepEqual(calls, {attempts: 1, tokens: 1});
    assert.equal(connection.getStatus(), 'reconnecting');
});
