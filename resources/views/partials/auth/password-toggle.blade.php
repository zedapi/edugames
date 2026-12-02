@php $field = $field ?? 'showPassword'; @endphp
<button type="button"
    @click="{{ $field }} = !{{ $field }}"
    :aria-label="{{ $field }} ? @js(__('auth.hide_password')) : @js(__('auth.show_password'))"
    class="absolute inset-y-0 right-0 z-30 flex h-11 w-11 items-center justify-center rounded-r-lg text-gray-500 transition-colors hover:text-gray-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:text-gray-400 dark:hover:text-gray-200">
    <x-menu.icon name="eye" class="h-5 w-5" x-show="!{{ $field }}" aria-hidden="true" />
    <x-menu.icon name="eye-off" class="h-5 w-5" x-cloak x-show="{{ $field }}" aria-hidden="true" />
</button>
