@php
    $lineOwner = auth()->check() && (int) $set->owner_id === (int) auth()->id();
    $lineRemaining = max(0, app(\App\Services\Games\GameContentService::class)->publicMinItems((string) data_get($set->config, 'game_key')) - (int) $set->items_count);
@endphp

@if ($lineOwner && $lineRemaining > 0)
    {{-- The reason the Publish button is disabled, stated as the remaining count
         (O-367 removed games.public_requires_min from this page). --}}
    <p id="setPublishRemaining" x-show="! isPublic()" x-cloak class="mt-2 text-xs text-gray-500 dark:text-gray-400">
        {{ trans_choice('games.publish_remaining', $lineRemaining, ['count' => $lineRemaining]) }}
    </p>
@endif
