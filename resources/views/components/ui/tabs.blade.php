@props([
    'items' => [],
    'ariaLabel' => null,
    'state' => 'activeTab',
    'select' => 'selectTab(:key)',
    'keydown' => null,
    'panelPrefix' => null,
    'idPrefix' => null,
    'initial' => null,
    'show' => null,
    'labelClass' => null,
    'scroll' => false,
    'wide' => false,
])

@php
    $isTablist = filled($panelPrefix);
    // A tablist takes a roving tabindex, so the rail owns the keys that replace
    // the tab order it gives up; a call site never has to remember them.
    $keydown = $keydown ?? ($isTablist ? 'window.edugamesTabKeydown($event)' : null);
    $isDynamic = filled($state);
    $idBase = $idPrefix ?? $panelPrefix;
    $quoted = static fn (string $key): string => "'".str_replace("'", "\\'", $key)."'";
@endphp

<div
    {{ $attributes->merge(['class' => 'ui-tabs no-scrollbar'.($scroll || $wide ? ' ui-tabs--scroll' : '').($wide ? ' ui-tabs--wide' : '')]) }}
    role="{{ $isTablist ? 'tablist' : 'group' }}"
    @if ($isTablist) aria-orientation="horizontal" @endif
    @if (filled($ariaLabel)) aria-label="{{ $ariaLabel }}" @endif
    @if (filled($show)) x-show="{{ $show }}" x-cloak @endif
>
    @foreach ($items as $item)
        @php
            $key = (string) ($item['key'] ?? '');
            $isInitial = $item['active'] ?? ($initial !== null && (string) $initial === $key);
            $isActive = $isDynamic ? $state.' === '.$quoted($key) : null;
            $url = $item['url'] ?? null;
        @endphp

        @if (filled($url))
            <a
                href="{{ $url }}"
                class="ui-tab{{ ($item['active'] ?? false) ? ' is-active' : '' }}"
                @if ($item['active'] ?? false) aria-current="page" @endif
            >
                @if (filled($item['icon'] ?? null))
                    <x-menu.icon :name="$item['icon']" class="h-4 w-4 shrink-0" aria-hidden="true" />
                @endif
                <span class="ui-tab__label {{ $labelClass }}" @if (filled($item['label'] ?? null)) title="{{ $item['label'] }}" @endif>{{ $item['label'] ?? '' }}</span>
                @if (isset($item['count']))
                    <span class="ui-tab__count">{{ $item['count'] }}</span>
                @endif
            </a>
        @else
            <button
                type="button"
                data-tab-key="{{ $key }}"
                class="ui-tab{{ $isInitial ? ' is-active' : '' }}"
                @if ($isDynamic) :class="{ 'is-active': {{ $isActive }} }" @endif
                x-on:click="{{ preg_replace_callback('/(?<![\w:]):key\b/', fn (): string => $quoted($key), $item['onSelect'] ?? $select) }}"
                @if ($isTablist)
                    role="tab"
                    id="{{ $idBase }}tab-{{ $key }}"
                    aria-controls="{{ $panelPrefix }}{{ $key }}"
                    aria-selected="{{ $isInitial ? 'true' : 'false' }}"
                    tabindex="{{ $isInitial ? '0' : '-1' }}"
                    @if ($isDynamic)
                        :aria-selected="({{ $isActive }}).toString()"
                        :tabindex="{{ $isActive }} ? 0 : -1"
                    @endif
                    @if (filled($keydown)) x-on:keydown="{{ $keydown }}" @endif
                @else
                    aria-pressed="{{ $isInitial ? 'true' : 'false' }}"
                    @if ($isDynamic) :aria-pressed="({{ $isActive }}).toString()" @endif
                @endif
            >
                @if (filled($item['icon'] ?? null))
                    <x-menu.icon :name="$item['icon']" class="h-4 w-4 shrink-0" aria-hidden="true" />
                @endif
                <span
                    class="ui-tab__label {{ $labelClass }}"
                    @if (filled($item['label'] ?? null)) title="{{ $item['label'] }}" @endif
                    @if (filled($item['labelExpr'] ?? null)) x-text="{{ $item['labelExpr'] }}" @endif
                >{{ $item['label'] ?? '' }}</span>
                @if (filled($item['countExpr'] ?? null))
                    <span class="ui-tab__count" x-text="{{ $item['countExpr'] }}"></span>
                @elseif (isset($item['count']))
                    <span class="ui-tab__count">{{ $item['count'] }}</span>
                @endif
            </button>
        @endif
    @endforeach
</div>
