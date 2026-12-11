@props(['state' => null, 'theme' => null, 'copy' => null, 'force' => false, 'dismissIcon' => 'play'])

{{-- `force` renders the host with whatever state it was given, including an empty one:
     a gate driven by an API response has nothing to render from on first paint, and a
     host that only appears once the server already knows is a host that never appears.
     `copy` overrides the wording per surface; the mechanics stay in one place. --}}
@if ($force || (is_array($state) && $state !== []))
    @php
        $gateId = 'guest-gate-'.\Illuminate\Support\Str::random(8);
        $gateCopy = [
            'soft' => [
                'title' => __('games.guest_gate.title_soft'),
                'body' => __('games.guest_gate.body_soft'),
            ],
            'hard' => [
                'title' => __('games.guest_gate.title_hard'),
                'body' => __('games.guest_gate.body_hard'),
            ],
            // A visitor with no durable identity is refused for a different reason, and
            // `control`'s copy would tell them a day they never spent is spent.
            'unbound' => [
                'title' => __('games.guest_gate.title_unbound'),
                'body' => __('games.guest_gate.body_unbound'),
            ],
            'resets' => __('games.guest_gate.resets_line', ['time' => ':time']),
            // Overridable with the rest: on a game the close control means "keep playing",
            // and on a book it would be nonsense.
            'actions' => [
                'dismiss' => __('games.guest_gate.action_dismiss'),
            ],
        ];

        if (is_array($copy)) {
            $gateCopy = array_replace_recursive($gateCopy, $copy);
        }

        $state = is_array($state) ? $state : [];
    @endphp

    <div data-guest-gate @if ($theme === 'dark') data-gate-theme="dark" @endif data-state="{{ json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}"
        data-copy="{{ json_encode($gateCopy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}" hidden
        class="guest-gate">
        <div data-guest-gate-dialog role="dialog" aria-modal="true" aria-labelledby="{{ $gateId }}-title"
            aria-describedby="{{ $gateId }}-body" tabindex="-1"
            class="guest-gate__dialog">
            <h2 id="{{ $gateId }}-title" data-guest-gate-title
                class="guest-gate__title">
                {{ $gateCopy['hard']['title'] }}
            </h2>
            <p id="{{ $gateId }}-body" data-guest-gate-body
                class="guest-gate__body">
                {{ $gateCopy['hard']['body'] }}
            </p>
            <p data-guest-gate-resets class="guest-gate__resets" hidden></p>

            <div class="guest-gate__actions">
                <a data-guest-gate-google data-guest-gate-initial-focus href="{{ $state['google_url'] ?? '#' }}"
                    class="guest-gate__action guest-gate__action--google">
                    @include('partials.auth.google-mark')
                    <span>{{ __('games.guest_gate.action_google') }}</span>
                </a>
                <a data-guest-gate-register href="{{ $state['register_url'] ?? '#' }}"
                    class="guest-gate__action guest-gate__action--primary">
                    <x-menu.icon name="plus" aria-hidden="true" />
                    {{ __('games.guest_gate.action_register') }}
                </a>
                <a data-guest-gate-login href="{{ $state['login_url'] ?? '#' }}"
                    class="guest-gate__action guest-gate__action--link">
                    <x-menu.icon name="login" aria-hidden="true" />
                    {{ __('games.guest_gate.action_login') }}
                </a>
                <button type="button" data-guest-gate-dismiss hidden
                    class="guest-gate__action guest-gate__action--ghost">
                    <x-menu.icon :name="$dismissIcon" aria-hidden="true" />
                    {{ $gateCopy['actions']['dismiss'] }}
                </button>
            </div>
        </div>
    </div>
@endif
