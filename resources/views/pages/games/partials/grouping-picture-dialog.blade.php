<div
    x-data="uiModal({ close() { closePicturePicker() }, initialFocus: '[data-picture][aria-pressed=\'true\'], [role=\'tab\'][aria-selected=\'true\']', closeWatcher: true })"
    x-effect="sync(picturePicker.open)"
    x-show="picturePicker.open"
    x-cloak
    x-on:keydown.escape.window="requestClose()"
    x-on:keydown.tab="trapFocus($event)"
    x-on:click.self="requestClose()"
    data-picture-dialog
    class="fixed inset-0 z-[100120] flex items-end justify-center bg-gray-950/55 backdrop-blur-sm print:hidden sm:items-center sm:p-6 [@media(max-height:479px)]:p-2"
>
    <div
        x-ref="dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="groupPictureTitle"
        aria-describedby="groupPictureOf"
        tabindex="-1"
        class="relative flex h-dvh w-full flex-col overflow-hidden bg-white outline-none sm:h-[min(46rem,calc(100dvh-3rem))] [@media(max-height:479px)]:h-[calc(100dvh-1rem)] sm:max-w-3xl sm:rounded-(--radius-panel) sm:shadow-(--shadow-float) dark:bg-gray-900"
    >
        <div class="flex shrink-0 items-start justify-between gap-3 px-4 pb-3 pt-4 sm:px-7 sm:pt-6 [@media(max-height:479px)]:pb-1 [@media(max-height:479px)]:pt-2">
            <div class="min-w-0">
                <h2 id="groupPictureTitle" class="text-[1.375rem] font-bold leading-tight text-gray-900 sm:text-[1.75rem] dark:text-white [@media(max-height:479px)]:text-lg">{{ __('grouping.material.our_pictures') }}</h2>
                <p id="groupPictureOf" class="mt-1 truncate text-base text-gray-600 dark:text-gray-300 [@media(max-height:479px)]:hidden" x-text="pickerGroupName()"></p>
            </div>
            <button
                type="button"
                data-picture-close
                @click="requestClose()"
                aria-label="{{ __('navigation.close') }}"
                class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-gray-600 transition hover:bg-gray-100 hover:text-gray-900 focus-visible:outline-3 focus-visible:outline-brand-500 dark:text-gray-300 dark:hover:bg-white/10 dark:hover:text-white"
            >
                <x-menu.icon name="x" class="h-6 w-6" aria-hidden="true" />
            </button>
        </div>

        <div class="shrink-0 px-4 pb-3 sm:px-7 [@media(max-height:479px)]:pb-1">
            <x-ui.tabs
                class="group-picture-tabs"
                :items="array_map(fn (string $tab): array => ['key' => $tab, 'label' => __('grouping.pictures.tabs.'.$tab)], array_keys($pictureTabs))"
                :aria-label="__('grouping.material.our_pictures')"
                state="picturePicker.tab"
                select="showPictureTab(:key)"
                panel-prefix="groupPictures-"
                :initial="array_key_first($pictureTabs)"
                scroll
            />
        </div>

        <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-4 pb-6 pt-2 sm:px-7" data-picture-scroll>
            @foreach ($pictureTabs as $pictureTab => $pictureKeys)
                <div
                    id="groupPictures-{{ $pictureTab }}"
                    role="tabpanel"
                    aria-labelledby="groupPictures-tab-{{ $pictureTab }}"
                    x-show="picturePicker.tab === @js($pictureTab)"
                    class="grid grid-cols-2 gap-x-3 gap-y-4 sm:grid-cols-3 sm:gap-x-4 sm:gap-y-5"
                >
                    @foreach (['', ...$pictureKeys] as $pictureKey)
                        <button
                            type="button"
                            data-picture="{{ $pictureKey }}"
                            :aria-pressed="pickedPicture(@js($pictureKey)) ? 'true' : 'false'"
                            @click="choosePicture(@js($pictureKey))"
                            class="group/picture flex min-w-0 scroll-my-3 flex-col justify-start rounded-(--radius-card) text-left outline-none"
                        >
                            <span class="relative block aspect-[4/3] w-full overflow-hidden rounded-(--radius-card) bg-gray-100 outline-3 outline-offset-2 outline-transparent transition-[outline-color] duration-150 group-focus-visible/picture:outline-gray-900! dark:group-focus-visible/picture:outline-white! group-aria-pressed/picture:outline-brand-500 motion-reduce:transition-none dark:bg-gray-800 dark:group-aria-pressed/picture:outline-brand-400">
                                @if ($pictureKey === '')
                                    <span class="absolute inset-0 bg-[color-mix(in_srgb,var(--tone)_18%,white)] dark:bg-[color-mix(in_srgb,var(--tone)_38%,#101828)]" :style="{ '--tone': groupTone(pickerGroup()) }"></span>
                                    <span class="absolute inset-0 m-auto h-14 w-14 rounded-full bg-(--tone) sm:h-16 sm:w-16" :style="{ '--tone': groupTone(pickerGroup()) }"></span>
                                @else
                                    <img src="{{ $pictureCatalogue[$pictureKey]['url'] }}" alt="" width="600" height="450" loading="lazy" decoding="async" class="absolute inset-0 h-full w-full object-cover">
                                @endif
                                <span class="absolute inset-0 rounded-[inherit] ring-1 ring-gray-900/12 ring-inset dark:ring-white/15"></span>
                                <span class="absolute right-2.5 top-2.5 hidden h-8 w-8 place-items-center rounded-full bg-brand-500 text-white ring-3 ring-white group-aria-pressed/picture:grid"><x-menu.icon name="check" class="h-5 w-5" aria-hidden="true" /></span>
                            </span>
                            <span class="mt-2 block text-balance px-0.5 text-base font-semibold leading-tight text-gray-800 group-aria-pressed/picture:text-brand-600 dark:text-gray-100 dark:group-aria-pressed/picture:text-brand-300">{{ $pictureKey === '' ? __('grouping.material.no_picture') : $pictureCatalogue[$pictureKey]['name'] }}</span>
                        </button>
                    @endforeach
                </div>
            @endforeach
        </div>

        <div class="shrink-0 border-t border-gray-200 px-4 pb-[calc(0.75rem+env(safe-area-inset-bottom))] pt-3 sm:flex sm:justify-end sm:px-7 sm:pb-5 sm:pt-4 dark:border-gray-800 [@media(max-height:479px)]:py-2">
            <button
                type="button"
                data-picture-done
                @click="requestClose()"
                class="inline-flex h-13 w-full items-center justify-center rounded-(--radius-action) bg-brand-500 px-8 text-[1.0625rem] font-bold text-white transition hover:bg-brand-600 focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-brand-500 sm:w-auto sm:min-w-40 dark:focus-visible:outline-brand-300 [@media(max-height:479px)]:h-11"
            >{{ __('grouping.material.done') }}</button>
        </div>
    </div>
</div>
