@if ($canSeeAnswers ?? false)
    <div class="mb-4 flex justify-end">
        <label class="inline-flex cursor-pointer items-center gap-3 text-sm font-medium text-gray-700 dark:text-gray-300">
            <input x-model="showAnswers" type="checkbox" class="peer sr-only">
            <span class="relative inline-flex h-7 w-12 items-center rounded-full bg-gray-200 transition peer-checked:bg-brand-500 peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500 peer-focus-visible:ring-offset-2 dark:bg-gray-700 dark:peer-focus-visible:ring-offset-gray-900">
                <span class="absolute left-1 h-5 w-5 rounded-full bg-white shadow-theme-xs transition" :class="showAnswers ? 'translate-x-5' : 'translate-x-0'"></span>
            </span>
            {{ __('games.show_answers') }}
        </label>
    </div>
@endif
