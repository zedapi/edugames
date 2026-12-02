@props([
    'options',
    'optionKey' => 'option.id',
    'optionValue' => 'option.id',
    'optionLabel' => 'option.name',
    'optionSearch' => null,
    'selected',
    'onSelect',
    'triggerLabel',
    'triggerClass' => null,
    'icon' => 'book-open',
    'disabled' => 'false',
    'searchPlaceholder' => null,
    'emptyText' => null,
    'triggerId' => null,
    'triggerLabelledby' => null,
    'invalid' => 'false',
    'errorId' => null,
])

{{-- Searchable single-select dropdown for the game builders. Every prop except
     the labels is a JavaScript expression evaluated in the surrounding Alpine
     scope, so the caller keeps ownership of its own state:

       :options      expression returning the array to list
       option-value  value written on pick        (`option` is in scope)
       option-label  text rendered for a row      (`option` is in scope)
       option-search text the query filters on    (defaults to option-label)
       :selected     expression returning the current value
       on-select     statement run on pick        (`option` is in scope)
--}}
@php
    $searchExpression = $optionSearch ?? $optionLabel;
    // Kept out of the tag body: a Blade directive inside a long HTML tag makes
    // Livewire's morph-aware compiler build an oversized regex and fail.
    $triggerClassExpression = $triggerClass ?: "''";
    $triggerIdentity = trim(($triggerId ? 'id="'.e($triggerId).'"' : '').' '.($triggerLabelledby ? 'aria-labelledby="'.e($triggerLabelledby).'"' : ''));
    $invalidAriaExpression = '('.$invalid.") ? 'true' : null";
    $describedbyExpression = $errorId ? '('.$invalid.") ? '".e($errorId)."' : null" : 'null';
@endphp

<div
    x-data="{
        open: false,
        q: '',
        matches(option) {
            const needle = this.q.trim().toLowerCase();

            return needle === '' || String({{ $searchExpression }}).toLowerCase().includes(needle);
        },
        filtered() {
            return ({{ $options }}).filter((option) => this.matches(option));
        },
        pick(option) {
            {{ $onSelect }};
            this.open = false;
            this.q = '';
        },
        toggle() {
            if ({{ $disabled }}) {
                return;
            }

            this.open = !this.open;

            if (this.open) {
                $nextTick(() => $refs.search?.focus());
            }
        },
    }"
    @click.outside="open = false"
    @keydown.escape="open = false"
    class="relative"
>
    <button
        type="button"
        {!! $triggerIdentity !!}
        @click="toggle()"
        :disabled="{{ $disabled }}"
        :aria-expanded="open.toString()"
        :aria-invalid="{{ $invalidAriaExpression }}"
        :aria-describedby="{{ $describedbyExpression }}"
        aria-haspopup="listbox"
        :class="{{ $triggerClassExpression }}"
        class="flex h-11 w-full items-center justify-between gap-2 rounded-xl border border-gray-200 bg-white px-3 text-sm text-gray-800 outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 disabled:cursor-not-allowed disabled:bg-gray-50 disabled:text-gray-400 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:disabled:bg-gray-950"
    >
        <span class="flex min-w-0 items-center gap-2">
            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-300"><x-menu.icon :name="$icon" class="h-3.5 w-3.5" /></span>
            <span class="truncate" x-text="{{ $triggerLabel }}"></span>
        </span>
        <x-menu.icon name="chevron-down" class="h-4 w-4 shrink-0 text-gray-400" />
    </button>

    <div x-show="open" x-cloak x-transition.opacity class="absolute inset-x-0 top-full z-30 mt-2 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-theme-xl dark:border-gray-700 dark:bg-gray-900">
        <div class="border-b border-gray-100 p-2 dark:border-gray-800">
            <div class="flex items-center gap-2 rounded-lg border border-gray-200 px-2.5 dark:border-gray-700">
                <x-menu.icon name="search" class="h-4 w-4 shrink-0 text-gray-400" />
                <input x-ref="search" x-model="q" type="text" @keydown.enter.prevent="filtered()[0] && pick(filtered()[0])" placeholder="{{ $searchPlaceholder ?? __('search.submit') }}" aria-label="{{ $searchPlaceholder ?? __('search.submit') }}" class="h-10 w-full bg-transparent text-base text-gray-800 sm:text-sm outline-none placeholder:text-gray-400 dark:text-white/90">
            </div>
        </div>
        <div class="max-h-64 overflow-y-auto p-1" role="listbox">
            <template x-for="option in filtered()" :key="{{ $optionKey }}">
                <button
                    type="button"
                    @click="pick(option)"
                    role="option"
                    :aria-selected="String({{ $selected }}) === String({{ $optionValue }})"
                    class="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-sm transition hover:bg-gray-50 dark:hover:bg-white/5"
                    :class="String({{ $selected }}) === String({{ $optionValue }}) ? 'bg-brand-50 text-brand-700 dark:bg-brand-500/10 dark:text-brand-200' : 'text-gray-700 dark:text-gray-200'"
                >
                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-300"><x-menu.icon :name="$icon" class="h-4 w-4" /></span>
                    <span class="min-w-0 flex-1 truncate" x-text="{{ $optionLabel }}"></span>
                    <x-menu.icon name="check" class="h-4 w-4 shrink-0 text-brand-500" x-show="String({{ $selected }}) === String({{ $optionValue }})" />
                </button>
            </template>
            <div x-show="filtered().length === 0" class="px-3 py-6 text-center text-sm text-gray-500 dark:text-gray-400">{{ $emptyText ?? __('search.empty_title') }}</div>
        </div>
    </div>
</div>
