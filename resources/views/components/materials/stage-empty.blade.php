@props(['icon', 'message'])

<div class="material-stage-empty">
    <span class="material-stage-empty__icon">
        <x-menu.icon :name="$icon" class="h-7 w-7" aria-hidden="true" />
    </span>
    <p>{{ $message }}</p>
</div>
