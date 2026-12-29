const PACKET = /^42(\d*)(\[.*\])$/s;

export async function script(page, answers = {}) {
    const sent = [];
    let socket = null;

    await page.route(/\/socket\.io\/.*transport=polling/, (route) => route.abort());
    await page.routeWebSocket(/\/socket\.io\//, (client) => {
        const server = client.connectToServer();

        socket = client;
        client.onMessage((message) => {
            const packet = PACKET.exec(String(message));

            if (packet) {
                const [event, payload] = JSON.parse(packet[2]);

                sent.push({ event, payload });

                if (Object.hasOwn(answers, event)) {
                    const answer = typeof answers[event] === 'function' ? answers[event](payload) : answers[event];

                    if (answer !== null && packet[1] !== '') {
                        client.send(`43${packet[1]}${JSON.stringify([answer])}`);
                    }

                    return;
                }
            }

            server.send(message);
        });
    });

    return {
        sent,
        answers,
        emit: (event, payload) => socket.send(`42${JSON.stringify([event, payload])}`),
        drop: () => socket.send('41'),
    };
}
