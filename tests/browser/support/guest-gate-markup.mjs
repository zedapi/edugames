import { read } from './play-page.mjs';

export const STATE = {
    variant: 'hard',
    limit: 3,
    used: 3,
    remaining: 0,
    blocked: true,
    show_modal: true,
    resets_at: '2026-12-07T00:00:00+05:00',
    google_url: `https://guest-gate-harness.test/uz/games/continue/google`,
    register_url: `https://guest-gate-harness.test/uz/games/continue/register`,
    login_url: `https://guest-gate-harness.test/uz/games/continue/login`,
};

export const COPY = {
    soft: { title: 'Soft title', body: 'Soft body' },
    hard: { title: 'Hard title', body: 'Hard body' },
    resets: 'Free games renew at :time.',
};

/**
 * The shipped component, with its Blade expressions resolved the way the server resolves
 * them: the structure, the attributes and the classes under test are the committed ones.
 */
export const gateMarkup = (state = STATE) => {
    const googleMark = read('resources/views/partials/auth/google-mark.blade.php');

    return read('resources/views/components/game/guest-gate.blade.php')
        .replace(/@props\([\s\S]*?\)\n/, '')
        .replace(/@if \([\s\S]*?\)\n/, '')
        .replace(/@php[\s\S]*?@endphp\n/, '')
        .replace(/@endif\s*$/, '')
        .replace("{{ json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}", JSON.stringify(state).replace(/"/g, '&quot;'))
        .replace("{{ json_encode($gateCopy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}", JSON.stringify(COPY).replace(/"/g, '&quot;'))
        .replace("{{ $gateCopy['hard']['title'] }}", COPY.hard.title)
        .replace("{{ $gateCopy['hard']['body'] }}", COPY.hard.body)
        .replace("{{ $state['google_url'] ?? '#' }}", STATE.google_url)
        .replace("{{ $state['register_url'] ?? '#' }}", STATE.register_url)
        .replace("{{ $state['login_url'] ?? '#' }}", STATE.login_url)
        .replace(/\{\{ \$gateId \}\}/g, 'gate')
        .replace("{{ $gateActions['google'] }}", 'Continue with Google')
        .replace("{{ $gateActions['register'] }}", 'Create an account')
        .replace("{{ $gateActions['login'] }}", 'I already have an account')
        .replace("{{ $gateCopy['actions']['dismiss'] }}", 'Keep playing as a guest')
        .replace("@include('partials.auth.google-mark')", googleMark)
        .replace(/<x-menu\.icon\s+name="[^"]*"([^>]*?)\s*\/>/g, '<svg viewBox="0 0 24 24"$1></svg>');
};
