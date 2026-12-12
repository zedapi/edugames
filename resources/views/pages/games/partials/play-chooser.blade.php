@php($chooserTargets = $switchTargets ?? [])

@if (count($chooserTargets) > 1)
    {{-- O-368: Play opens a chooser of the games this set can be played in. The
         cards are server-rendered anchors, hidden until the dialog opens, so the
         internal links survive for a crawler and for a no-JS visit; the Play
         anchor itself keeps its native href and is only intercepted here. --}}
    <div
        x-data="uiModal({ initialFocus: '[data-play-chooser-card]' })"
        x-effect="sync(playChooserOpen)"
        x-show="playChooserOpen"
        x-cloak
        x-transition.opacity
        x-on:keydown.escape.window="playChooserOpen = false"
        @keydown.tab="trapFocus($event)"
        class="fixed inset-0 z-[100120] flex items-end justify-center overflow-y-auto bg-gray-950/55 px-4 py-6 backdrop-blur-sm sm:items-center print:hidden"
        role="dialog"
        aria-modal="true"
        aria-labelledby="playChooserTitle"
        style="display: none;"
    >
        <div
            x-ref="dialog"
            class="dialog-width-list relative flex max-h-[85dvh] flex-col overflow-hidden rounded-t-2xl border border-gray-200 bg-white text-left shadow-theme-xl outline-none dark:border-gray-800 dark:bg-gray-900 sm:rounded-2xl"
            @click.stop
        >
            <div class="flex items-start justify-between gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800">
                <div class="min-w-0">
                    <h2 id="playChooserTitle" class="text-base font-semibold leading-6 text-gray-900 dark:text-white">{{ __('games.play_chooser.title') }}</h2>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('games.play_chooser.description') }}</p>
                </div>
                <button
                    type="button"
                    @click="playChooserOpen = false"
                    class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-gray-500 transition hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-white/5"
                    aria-label="{{ __('navigation.close') }}"
                >
                    <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
                </button>
            </div>

            <div class="overflow-y-auto px-5 py-4">
                <ul class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4" role="list">
                    @foreach ($chooserTargets as $target)
                        <li>
                            <a
                                href="{{ $target['url'] }}"
                                data-play-chooser-card
                                @class([
                                    'flex h-full flex-col gap-2 rounded-2xl border p-2 text-center transition',
                                    'border-brand-300 bg-brand-50 dark:border-brand-500/30 dark:bg-brand-500/10' => $target['native'],
                                    'border-gray-200 bg-white hover:border-brand-200 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:hover:border-brand-500/30 dark:hover:bg-white/5' => ! $target['native'],
                                ])
                                @if ($target['native']) aria-current="true" @endif
                            >
                                <img src="{{ $target['image'] }}" alt="" aria-hidden="true" class="aspect-[16/9] w-full rounded-xl object-cover" loading="lazy">
                                <span class="min-w-0 break-words text-sm font-medium text-gray-800 dark:text-white/90">{{ $target['label'] }}</span>
                                @if ($target['native'])
                                    <span class="text-xs font-medium text-brand-600 dark:text-brand-300">{{ __('games.switch.current') }}</span>
                                @endif
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>

            <div class="border-t border-gray-100 px-5 py-4 pb-[max(1rem,env(safe-area-inset-bottom))] dark:border-gray-800">
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('games.play_chooser.note') }}</p>
            </div>
        </div>
    </div>
@endif
