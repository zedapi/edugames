@php
    use App\Support\Localization;

    $savedItems = collect($savedMaterials->items())
        ->map(fn (array $material): array => [
            'uuid' => (string) ($material['uuid'] ?? ''),
            'type' => (string) ($material['type'] ?? ''),
            'type_label' => (string) ($material['type_label'] ?? ''),
            'title' => (string) ($material['title'] ?? ''),
            'summary' => (string) ($material['summary'] ?? ''),
            'visibility' => (string) ($material['visibility'] ?? 'private'),
            'created_at_label' => (string) ($material['created_at_label'] ?? ''),
            'updated_at_label' => (string) ($material['updated_at_label'] ?? ''),
            'views_count' => (int) ($material['views_count'] ?? 0),
            'view_url' => (string) ($material['view_url'] ?? ''),
        ])
        ->values()
        ->all();
    $labels = [
        'savedCardText' => __('materials.saved_card_text'),
        'publicLabel' => __('materials.saved_dashboard.visibility.public'),
        'privateLabel' => __('materials.saved_dashboard.visibility.private'),
        'viewsLabel' => __('materials.saved_manager.views_label'),
        'titleTooShort' => __('materials.saved_manager.errors.title_too_short'),
        'genericError' => __('materials.saved_manager.errors.request_failed'),
        'renameSuccess' => __('materials.saved_manager.messages.title_updated'),
        'visibilitySuccess' => __('materials.saved_manager.messages.visibility_updated'),
        'deleteSuccess' => __('materials.saved_manager.messages.delete_success'),
        'shareRequiresPublic' => __('materials.saved_manager.errors.share_requires_public'),
        'shareFailed' => __('materials.saved_manager.errors.share_failed'),
        'shareReady' => __('materials.saved_manager.messages.share_ready'),
    ];
@endphp

<div
    data-materials-panel="mine"
    x-data="savedMaterialsPage({
        initialItems: @js($savedItems),
        labels: @js($labels),
        routes: {
            update: @js(route('api.materials.saved.update', ['savedItem' => '__UUID__'])),
            destroy: @js(route('api.materials.saved.destroy', ['savedItem' => '__UUID__'])),
            share: @js(route('api.materials.saved.share', ['savedItem' => '__UUID__'])),
            create: @js(Localization::path('/materials')),
        },
    })"
    x-init="init()"
>
    <div class="dashboard-surface-body">
        <div class="material-hub-grid" x-show="items.length > 0" x-cloak>
            <template x-for="material in items" :key="material.uuid">
                <article class="material-hub-card material-hub-card--interactive group" :class="{ 'is-menu-open': isMenuOpen(material.uuid) }">
                    <a :href="material.view_url" class="material-hub-card-link" :aria-label="material.title"></a>

                    <div class="absolute right-4 top-4 z-20 pointer-events-auto" x-on:click.outside="closeMenu(material.uuid)">
                        <button type="button" class="inline-flex h-11 w-11 items-center justify-center rounded-2xl border border-white/70 bg-white/95 text-gray-600 shadow-theme-sm backdrop-blur transition hover:border-brand-200 hover:text-brand-600 focus:outline-none focus:ring-4 focus:ring-brand-500/15 dark:border-gray-700 dark:bg-gray-900/90 dark:text-gray-300 dark:hover:border-brand-500/30 dark:hover:text-brand-300" @click.stop="toggleMenu(material.uuid)" :aria-expanded="isMenuOpen(material.uuid) ? 'true' : 'false'" aria-haspopup="menu" aria-label="{{ __('materials.saved_manager.settings') }}">
                            <x-menu.icon name="settings" class="h-4 w-4" />
                        </button>

                        <div x-show="isMenuOpen(material.uuid)" x-cloak x-transition class="absolute right-0 top-14 z-30 w-72 max-w-[calc(100vw-2rem)] rounded-2xl border border-gray-200 bg-white p-2 shadow-2xl dark:border-gray-700 dark:bg-gray-900" role="menu">
                            <button type="button" role="menuitem" class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]" @click.stop="share(material)" :disabled="isBusy(material.uuid)">
                                <x-menu.icon name="share" class="h-4 w-4 text-brand-500" />
                                {{ __('materials.saved_manager.share') }}
                            </button>
                            <button type="button" role="menuitem" class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-700 transition hover:bg-gray-50 disabled:opacity-60 dark:text-gray-200 dark:hover:bg-white/[0.04]" @click.stop="toggleVisibility(material)" :disabled="isBusy(material.uuid)">
                                <template x-if="material.visibility === 'public'"><x-menu.icon name="lock" class="h-4 w-4 text-brand-500" /></template>
                                <template x-if="material.visibility !== 'public'"><x-menu.icon name="globe" class="h-4 w-4 text-brand-500" /></template>
                                <span x-text="material.visibility === 'public' ? @js(__('materials.saved_dashboard.actions.make_private')) : @js(__('materials.saved_dashboard.actions.make_public'))"></span>
                            </button>
                            <button type="button" role="menuitem" class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]" @click.stop="openRename(material)">
                                <x-menu.icon name="edit" class="h-4 w-4 text-brand-500" />
                                {{ __('materials.edit') }}
                            </button>
                            <button type="button" role="menuitem" class="mt-1 flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-error-600 transition hover:bg-error-50 dark:text-error-300 dark:hover:bg-error-500/10" @click.stop="openDelete(material)">
                                <x-menu.icon name="trash-can" class="h-4 w-4" />
                                {{ __('materials.delete') }}
                            </button>
                        </div>
                    </div>

                    <div class="material-hub-card-content">
                        <div class="flex min-w-0 flex-col">
                            <div class="flex flex-wrap items-center gap-2 pr-14">
                                <span class="rounded-full px-2.5 py-1 text-xs font-semibold" :class="typeBadgeClasses(material.type)" x-text="material.type_label"></span>
                                <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ring-1" :class="visibilityClasses(material.visibility)">
                                    <template x-if="material.visibility === 'public'"><x-menu.icon name="globe" class="h-3.5 w-3.5" /></template>
                                    <template x-if="material.visibility !== 'public'"><x-menu.icon name="lock" class="h-3.5 w-3.5" /></template>
                                    <span x-text="visibilityText(material.visibility)"></span>
                                </span>
                            </div>
                            <h2 class="mt-4 pr-10 text-lg font-semibold text-gray-950 dark:text-white" x-text="material.title"></h2>
                            <p class="mt-3 text-sm leading-7 text-gray-500 dark:text-gray-400" x-text="material.summary || @js(__('materials.saved_card_text'))"></p>
                        </div>

                        <span class="material-hub-card-cta mt-6">
                            <x-menu.icon name="eye" class="h-4 w-4" />
                            {{ __('materials.preview') }}
                        </span>
                    </div>
                </article>
            </template>
        </div>

        @if ($savedMaterials->hasPages())
            <div class="mt-5 border-t border-gray-100 pt-4 dark:border-gray-800" x-show="items.length > 0" x-cloak>
                {{ $savedMaterials->links() }}
            </div>
        @endif

        <div x-show="items.length === 0" x-cloak class="dashboard-empty-state">
            <div class="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-300">
                <x-menu.icon name="copy" class="h-7 w-7" />
            </div>
            <h2 class="text-xl font-semibold text-gray-950 dark:text-white">{{ __('materials.empty_saved') }}</h2>
            <p class="text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('materials.saved_manager.empty_description') }}</p>
        </div>
    </div>

    <div
        x-data="uiModal({ close() { closeRename() } })"
        x-effect="sync(renameModalOpen)"
        x-show="renameModalOpen"
        x-cloak
        x-transition.opacity
        x-on:keydown.escape.window="requestClose()"
        x-on:keydown.tab="trapFocus($event)"
        class="fixed inset-0 z-[100120] flex items-center justify-center overflow-y-auto bg-gray-950/55 px-4 py-6 backdrop-blur-sm print:hidden"
        style="display: none;"
    >
        <div
            x-ref="dialog"
            class="relative w-full max-w-lg rounded-2xl border border-gray-200 bg-white px-6 py-6 shadow-theme-xl outline-none dark:border-gray-800 dark:bg-gray-900 sm:px-7 sm:py-7"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0 scale-95"
            x-transition:enter-end="opacity-100 scale-100"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100 scale-100"
            x-transition:leave-end="opacity-0 scale-95"
            role="dialog"
            aria-modal="true"
            aria-labelledby="saved-rename-modal-title"
            aria-describedby="saved-rename-modal-description"
            tabindex="-1"
        >
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h3 id="saved-rename-modal-title" class="text-lg font-semibold leading-7 text-gray-900 dark:text-white">{{ __('materials.saved_manager.rename_title') }}</h3>
                    <p id="saved-rename-modal-description" class="mt-2 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('materials.saved_manager.rename_description') }}</p>
                </div>
                <button type="button" class="inline-flex h-10 w-10 items-center justify-center rounded-xl border border-gray-200 text-gray-500 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/[0.04]" @click="closeRename()" aria-label="{{ __('navigation.close') }}">
                    <x-menu.icon name="x" class="h-4 w-4" />
                </button>
            </div>

            <div class="mt-6">
                <label for="saved-material-title" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('materials.saved_manager.rename_label') }}</label>
                <input
                    id="saved-material-title"
                    x-ref="renameInput"
                    x-model="renameTitle"
                    type="text"
                    maxlength="160"
                    class="h-12 w-full rounded-xl border border-gray-300 px-4 text-sm text-gray-900 focus:border-brand-500 focus:outline-none focus:ring-4 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-950 dark:text-white"
                    :placeholder="@js(__('materials.saved_manager.rename_placeholder'))"
                >
                <p x-show="renameError" x-cloak class="mt-2 text-sm text-error-600" x-text="renameError"></p>
            </div>

            <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                <button type="button" data-modal-cancel class="inline-flex h-11 w-full items-center justify-center rounded-xl border border-gray-300 px-5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/[0.04] sm:w-auto" @click="closeRename()">
                    {{ __('materials.cancel') }}
                </button>
                <button type="button" class="inline-flex h-11 w-full items-center justify-center rounded-xl bg-brand-500 px-5 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600 disabled:opacity-60 sm:w-auto" @click="submitRename()" :disabled="renameBusy">
                    {{ __('materials.saved_manager.rename_submit') }}
                </button>
            </div>
        </div>
    </div>

    <x-ui.confirm-modal
        open="deleteModalOpen"
        cancel="closeDelete()"
        :title="__('materials.saved_manager.delete_title')"
        :description="__('materials.saved_manager.delete_description')"
        icon="trash-can"
        tone="danger"
        title-id="saved-delete-modal-title"
    >
        <p class="text-sm font-medium text-gray-700 dark:text-gray-200" x-show="deleteTitle" x-text="deleteTitle"></p>

        <x-slot:actions>
            <button
                type="button"
                data-modal-cancel
                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-white/[0.03]"
                @click="closeDelete()"
            >
                <x-menu.icon name="chevron-left" class="h-4 w-4" />
                {{ __('materials.saved_manager.delete_cancel') }}
            </button>
            <button
                type="button"
                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600 disabled:opacity-60"
                @click="confirmDelete()"
                :disabled="deleteBusy"
            >
                <x-menu.icon name="trash-can" class="h-4 w-4" />
                {{ __('materials.saved_manager.delete_confirm') }}
            </button>
        </x-slot:actions>
    </x-ui.confirm-modal>
</div>
