@props(['kind', 'title', 'description', 'backUrl', 'backLabel', 'chips', 'author', 'start', 'second' => null, 'draft' => null])
                <div class="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-center lg:gap-x-5">
                    <x-page-header
                        class="break-words"
                        :title="$title"
                        :description="$description"
                        whole-description
                        :back-url="$backUrl"
                        :back-label="$backLabel"
                    />

                    <div class="mt-3 min-w-0 sm:pl-15 md:pl-15.5 lg:col-span-2 lg:row-start-2">
                        <div class="flex flex-wrap items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
                            @foreach ($chips as $icon => $text)
                                <span data-chip class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300"><x-menu.icon :name="$icon" class="h-3.5 w-3.5 text-brand-500" aria-hidden="true" />{{ $text }}</span>
                            @endforeach
                            @if ($draft !== null)
                                <span data-{{ $kind }}-draft class="inline-flex items-center gap-1.5 rounded-full bg-brand-50 px-2.5 py-1 text-brand-700 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20"><x-menu.icon name="edit" class="h-3.5 w-3.5" aria-hidden="true" />{{ $draft }}</span>
                            @endif
                        </div>
                        <div class="mt-3 flex items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
                            <x-menu.icon name="user-profile" class="h-4 w-4 shrink-0" aria-hidden="true" />
                            <span class="min-w-0 truncate">{{ __('games.by_author', ['name' => $author]) }}</span>
                        </div>
                    </div>

                    <div class="mt-5 flex flex-col gap-2 sm:flex-row sm:flex-wrap lg:col-start-2 lg:row-start-1 lg:mt-0 lg:justify-end">
                        <a
                            href="{{ $start['url'] }}"
                            class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-brand-300 dark:focus-visible:ring-offset-gray-900"
                        >
                            <x-menu.icon :name="$start['icon']" class="h-4 w-4" aria-hidden="true" />
                            {{ $start['label'] }}
                        </a>
                        @if ($second !== null)
                            <a href="{{ $second['url'] }}" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5 dark:focus-visible:ring-brand-300">
                                <x-menu.icon :name="$second['icon']" class="h-4 w-4" aria-hidden="true" />
                                {{ $second['label'] }}
                            </a>
                        @endif
                    </div>
                </div>
