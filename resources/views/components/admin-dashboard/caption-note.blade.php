@props([
    'icon' => 'clock',
    'stale' => false,
])

<span {{ $attributes->class(['admin-dash-caption__note', 'admin-dash-caption__note--stale' => $stale]) }}>
    <x-filament::icon
        :icon="$icon === 'warning' ? 'heroicon-m-exclamation-triangle' : 'heroicon-m-clock'"
        class="admin-dash-caption__note-icon"
    />
    <span>{{ $slot }}</span>
</span>
