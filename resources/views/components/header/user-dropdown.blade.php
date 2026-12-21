@php
    $user = auth()->user();
    $avatarUrl = $user ? \App\Support\UserProfileData::avatarThumbUrl($user->loadMissing('profile.avatar')) : null;
@endphp

@if (! $user)
    <a href="{{ \App\Support\Localization::path('/login') }}"
        class="bg-brand-500 hover:bg-brand-600 inline-flex min-h-10 items-center justify-center rounded-lg px-3 py-2.5 text-sm font-medium text-white transition xsm:px-4"
        aria-label="{{ __('auth.sign_in') }}">
        <x-menu.icon name="login" class="h-5 w-5 xsm:hidden" aria-hidden="true" />
        <span class="hidden xsm:inline">{{ __('auth.sign_in') }}</span>
    </a>
@else
<div class="relative shrink-0" x-data="{
    dropdownOpen: false,
    logoutModalOpen: false,
    user: @js([
        'name' => (string) $user->name,
        'email' => $user->hasPlaceholderEmail() ? '' : (string) $user->email,
        'avatarUrl' => $avatarUrl,
        'isVerified' => (bool) $user->is_verified,
    ]),
    toggleDropdown() {
        this.dropdownOpen = !this.dropdownOpen;
    },
    closeDropdown() {
        this.dropdownOpen = false;
    },
    openLogoutModal() {
        this.closeDropdown();
        this.logoutModalOpen = true;
    },
    closeLogoutModal() {
        this.logoutModalOpen = false;
    },
    confirmLogout() {
        window.edugamesClearPendingSecurityAction?.();
        this.$refs.logoutForm.submit();
    },
    syncProfile(profile) {
        if (!profile || typeof profile !== 'object') {
            return;
        }

        this.user = {
            ...this.user,
            name: profile.name ?? this.user.name,
            email: profile.email ?? this.user.email,
            avatarUrl: profile.avatarUrl ?? this.user.avatarUrl,
            isVerified: profile.isVerified ?? this.user.isVerified,
        };
    }
}" @profile-updated.window="syncProfile($event.detail && $event.detail.profile ? $event.detail.profile : null)" @click.away="closeDropdown()">
    <button
        class="inline-flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-full border border-gray-200 bg-white text-left text-gray-700 transition hover:bg-gray-100 sm:h-11 sm:w-11 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-400 dark:hover:bg-gray-800"
        @click.prevent="toggleDropdown()"
        type="button"
        :aria-label="user.name"
    >
        <img :src="user.avatarUrl" :alt="user.name" class="h-full w-full object-cover" />
    </button>

    <div
        x-show="dropdownOpen"
        x-transition:enter="transition ease-out duration-100"
        x-transition:enter-start="transform opacity-0 scale-95"
        x-transition:enter-end="transform opacity-100 scale-100"
        x-transition:leave="transition ease-in duration-75"
        x-transition:leave-start="transform opacity-100 scale-100"
        x-transition:leave-end="transform opacity-0 scale-95"
        class="absolute right-0 z-[100030] mt-0 flex w-[min(22rem,calc(100vw-1.5rem))] max-w-[22rem] flex-col rounded-2xl border border-gray-200 bg-white p-3 shadow-theme-lg dark:border-gray-800 dark:bg-gray-dark"
        style="display: none;"
    >
        <div class="min-w-0">
            <span class="flex min-w-0 items-center gap-1.5 font-medium text-gray-700 text-theme-sm dark:text-gray-400">
                <span class="min-w-0 truncate" x-text="user.name"></span>
                <span
                    x-show="user.isVerified"
                    class="inline-flex h-4 w-4 shrink-0 items-center justify-center"
                    role="img"
                    aria-label="{{ __('profile.verified_user') }}"
                    title="{{ __('profile.verified_user') }}"
                >
                    <img src="{{ asset('images/icons/verified.svg') }}" alt="" class="h-4 w-4" draggable="false" />
                </span>
            </span>
            <span class="mt-0.5 block break-all text-theme-xs text-gray-500 dark:text-gray-400" x-text="user.email"></span>
        </div>

        <ul class="flex flex-col gap-1 pt-4 pb-3 border-b border-gray-200 dark:border-gray-800">
            @php
                $menuItems = [
                    [
                        'text' => __('navigation.profile'),
                        'icon' => 'user-profile',
                        'path' => \App\Support\Localization::path('/profile'),
                    ],
                    [
                        'text' => __('navigation.my_games'),
                        'icon' => 'folder',
                        'path' => \App\Support\Localization::path('/my-games'),
                    ],
                    [
                        'text' => __('profile.support'),
                        'icon' => 'info',
                        'path' => \App\Support\Localization::path('/support')
                    ],
                ];
            @endphp

            @foreach ($menuItems as $item)
                <li>
                    <a
                        href="{{ $item['path'] }}"
                        class="flex items-center gap-3 px-3 py-2 font-medium text-gray-700 rounded-lg group text-theme-sm hover:bg-gray-100 hover:text-gray-700 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-gray-300"
                    >
                        <span class="text-gray-500 group-hover:text-gray-700 dark:group-hover:text-gray-300">
                            <x-menu.icon :name="$item['icon']" class="h-5 w-5" aria-hidden="true" />
                        </span>
                        {{ $item['text'] }}
                    </a>
                </li>
            @endforeach
        </ul>

        <form method="post" action="{{ \App\Support\Localization::path('/logout') }}" x-ref="logoutForm">
            @csrf
            <button
                type="button"
                class="flex items-center w-full gap-3 px-3 py-2 mt-3 font-medium text-gray-700 rounded-lg group text-theme-sm hover:bg-gray-100 hover:text-gray-700 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-gray-300"
                @click="openLogoutModal()"
            >
                <span class="text-gray-500 group-hover:text-gray-700 dark:group-hover:text-gray-300">
                    <x-menu.icon name="logout" class="h-5 w-5" aria-hidden="true" />
                </span>
                {{ __('profile.sign_out') }}
            </button>
        </form>
    </div>

    <x-ui.confirm-modal
        open="logoutModalOpen"
        cancel="closeLogoutModal()"
        :title="__('profile.logout_confirm_title')"
        :description="__('profile.logout_confirm_text')"
        icon="warning"
        tone="danger"
        title-id="logout-confirm-modal-title"
    >
        <x-slot:actions>
            <button
                type="button"
                data-modal-cancel
                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/[0.06]"
                @click="closeLogoutModal()"
            >
                <x-menu.icon name="chevron-left" class="h-4 w-4" />
                {{ __('profile.logout_confirm_cancel') }}
            </button>
            <button
                type="button"
                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-error-600"
                @click="confirmLogout()"
            >
                <x-menu.icon name="warning" class="h-4 w-4" />
                {{ __('profile.logout_confirm_submit') }}
            </button>
        </x-slot:actions>
    </x-ui.confirm-modal>
</div>
@endif
