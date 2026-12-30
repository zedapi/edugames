import '../css/guest-gate.css';
import '../css/grouping-game.css';
import './lib/play-record.js';
import './game-background/index.js';
import { groupingDialogs } from './grouping/dialogs.js';
import { GroupingGame } from './grouping/index.js';

window.groupingDialogs = groupingDialogs;

const root = document.getElementById('groupingGame');

if (root) {
    let payload = {};

    try {
        payload = JSON.parse(root.querySelector('[data-game-payload]')?.textContent || '{}');
    } catch {
        payload = {};
    }

    new GroupingGame(root, payload).init();
}
