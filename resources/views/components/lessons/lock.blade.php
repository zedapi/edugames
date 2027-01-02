@props(['art', 'number', 'left', 'pricing', 'login' => null, 'register' => null])
<x-lessons.frame :art="$art" kind="lock" :number="$number" :title="__('lessons.present.lock.title')">
    <h2 class="ls-strip">{{ __('lessons.present.lock.title') }}</h2>
    <div class="ls-in">
        <span class="ls-lock"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="11" width="14" height="9" rx="2.5"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg></span>
        <p class="ls-big">{{ __('lessons.present.lock.text', ['count' => $left]) }}</p>
        <p class="ls-doors">
            <a class="ls-go" href="{{ $pricing }}">{{ __('lessons.present.lock.open') }}</a>
            @if ($login !== null)
                <a class="ls-login" href="{{ $login }}">{{ __('lessons.present.lock.login') }}</a>
            @endif
            @if ($register !== null)
                <a class="ls-login" href="{{ $register }}">{{ __('lessons.present.lock.register') }}</a>
            @endif
        </p>
    </div>
</x-lessons.frame>
