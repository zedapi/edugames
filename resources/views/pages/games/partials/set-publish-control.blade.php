@php
    $publishOwner = auth()->check() && (int) $set->owner_id === (int) auth()->id();
    $publishRemaining = max(0, app(\App\Services\Games\GameContentService::class)->publicMinItems((string) data_get($set->config, 'game_key')) - (int) $set->items_count);
@endphp

@if ($publishOwner)
    {{-- O-372: the control is a labelled button beside Edit, visible to the owner
         of a private set even below the minimum, and disabled there. --}}
    <button
        type="button"
        x-show="! isPublic()"
        x-cloak
        class="inline-flex items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 disabled:cursor-not-allowed disabled:opacity-60"
        :disabled="publishing || ! canPublish"
        @if ($publishRemaining > 0) aria-describedby="setPublishRemaining" @endif
        x-on:click="publish()"
    >
        <x-menu.icon name="globe" class="h-4 w-4" aria-hidden="true" />
        {{ __('games.private_share.publish') }}
    </button>
@endif
