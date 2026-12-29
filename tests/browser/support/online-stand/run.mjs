import { startStand } from './stand.mjs';

const publicRooms = process.argv.includes('--public');
const stand = await startStand({ publicRooms });

console.log(`Online tug stand${publicRooms ? ' with public rooms' : ''}. Room server port: ${stand.port}.`);
console.log('A private window or another browser is another device. Open an address to take that person:');

for (const person of ['host', 'guest', 'third', 'visitor']) {
    console.log(`  ${person.padEnd(8)} ${stand.url}/__stand/as/${person}?next=/uz/games/online`);
}

console.log('Ctrl+C stops the stand.');

for (const signal of ['SIGINT', 'SIGTERM']) {
    process.once(signal, async () => {
        await stand.stop();
        process.exit(0);
    });
}
