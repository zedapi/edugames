@props(['url', 'name', 'icon' => null, 'number' => null, 'text' => null])
                                        <a href="{{ $url }}" class="flex min-w-0 items-center gap-3 rounded-2xl border border-gray-200 px-4 py-3 dark:border-gray-800 h-full transition hover:border-brand-200 hover:bg-gray-50/70 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:hover:border-brand-500/30 dark:hover:bg-white/[0.02] dark:focus-visible:ring-brand-300">
                                            <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-sm font-semibold text-brand-600 dark:bg-white/5 dark:text-brand-300">@if ($number === null)<x-menu.icon :name="$icon" class="h-4 w-4" aria-hidden="true" />@else{{ $number }}@endif</span>
                                            <span class="min-w-0">
                                                <span class="block font-medium leading-6 text-gray-900 dark:text-white/90">{{ $name }}</span>
@if ($text !== null)
                                                <span class="block break-words text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $text }}</span>
@endif
                                            </span>
                                        </a>
