@php
    use App\Support\GameBackground;
    use App\Support\MediaAsset;

    $groundOptions = GameBackground::options();
    $groundQuarters = array_filter(array_map(
        static fn (string $id): ?string => $groundOptions[$id]['thumb'] ?? null,
        ['ocean', 'khiva', 'tulips', 'space'],
    ));
@endphp
<div class="builder-anchor min-w-0 rounded-2xl border border-gray-100 bg-gray-50/70 p-3 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]" data-builder-field="ground" role="radiogroup" aria-labelledby="builderGroundLabel" :data-invalid="isMarked('ground') ? 'true' : null">
    <div id="builderGroundLabel" data-builder-label class="mb-3 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
        <x-menu.icon name="image" class="h-4 w-4 text-brand-500" aria-hidden="true" />
        {{ __('grouping.material.set_ground') }}
    </div>
    <div class="no-scrollbar relative -mx-3 flex snap-x scroll-px-3 gap-3 overflow-x-auto px-3 py-1.5 sm:mx-0 sm:grid sm:grid-cols-5 sm:overflow-visible sm:px-0 xl:grid-cols-8" data-ground-strip x-effect="revealGround($el, form.ground)">
        @foreach (['', ...GameBackground::ids()] as $groundId)
            <label class="group/ground relative block w-30 shrink-0 cursor-pointer snap-start sm:w-auto" data-ground="{{ $groundId }}">
                <input type="radio" name="ground" value="{{ $groundId }}" x-model="form.ground" class="peer sr-only">
                <span class="relative block aspect-video overflow-hidden rounded-xl bg-white outline-3 outline-offset-2 outline-transparent transition-[outline-color] duration-150 peer-checked:outline-brand-500 peer-focus-visible:outline-gray-900! dark:peer-focus-visible:outline-white! motion-reduce:transition-none dark:bg-gray-950 dark:peer-checked:outline-brand-400" aria-hidden="true">
                    @if ($groundId === '')
                        <span class="grid h-full grid-cols-2 grid-rows-2">
                            @foreach ($groundQuarters as $groundQuarter)
                                <img src="{{ MediaAsset::url($groundQuarter) }}" alt="" width="368" height="207" loading="lazy" decoding="async" class="h-full min-h-0 w-full object-cover">
                            @endforeach
                        </span>
                        <span class="absolute inset-0 m-auto grid h-9 w-9 place-items-center rounded-full bg-white text-brand-600 shadow-theme-md"><x-menu.icon name="user" class="h-5 w-5" /></span>
                    @elseif (isset($groundOptions[$groundId]['thumb']))
                        <img src="{{ MediaAsset::url($groundOptions[$groundId]['thumb']) }}" alt="" width="368" height="207" loading="lazy" decoding="async" class="h-full w-full object-cover">
                    @endif
                    <span class="absolute inset-0 rounded-[inherit] ring-1 ring-gray-900/12 ring-inset dark:ring-white/20"></span>
                </span>
                <span class="absolute right-1.5 top-1.5 hidden h-6 w-6 place-items-center rounded-full bg-brand-500 text-white ring-2 ring-white peer-checked:grid" aria-hidden="true"><x-menu.icon name="check" class="h-4 w-4" /></span>
                <span class="mt-2 block text-balance text-base font-medium leading-tight text-gray-700 peer-checked:font-semibold peer-checked:text-brand-600 dark:text-gray-200 dark:peer-checked:text-brand-300">{{ $groundId === '' ? __('grouping.material.ground_player') : __('game_background.options.'.$groundId) }}</span>
            </label>
        @endforeach
    </div>
</div>
