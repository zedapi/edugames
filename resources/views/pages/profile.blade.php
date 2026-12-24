@extends('layouts.app')

@php
    $avatarMaxKb = max(1, (int) config('edugames.media.photo_max_kb', \App\Support\UploadPolicy::DEFAULT_IMAGE_MAX_KB));
    $avatarMaxLabel = \App\Support\UploadPolicy::sizeLabel($avatarMaxKb);
@endphp

@push('head')
    @vite('resources/js/pages/profile-page.js')
@endpush

@section('content')
<div
    data-profile-page
    x-data="profilePage(@js([
            'profile' => $profileUser,
            'devices' => $devices,
            'loginHistory' => $loginHistory,
            'loginHistoryMeta' => $loginHistoryMeta,
            'sessionRevocation' => $sessionRevocation,
            'recentAuthenticationConfirmed' => $recentAuthenticationConfirmed,
            'countries' => $countries,
            'locale' => app()->getLocale(),
            'unknownDeviceLabel' => __('profile.unknown_device'),
            'avatarMaxKb' => $avatarMaxKb,
            'usernameMinLength' => \App\Services\Auth\UsernameService::MIN_LENGTH,
            'usernameMaxLength' => \App\Services\Auth\UsernameService::MAX_LENGTH,
            'homeUrl' => \App\Support\Localization::path('/'),
            'routes' => [
                'devices' => route('api.me.devices.index'),
                'loginHistory' => route('api.me.login-history.index'),
                'destroyDevice' => route('api.me.devices.destroy', ['device' => '__DEVICE__']),
                'uploadAvatar' => route('api.me.avatar.store'),
                'deleteAvatar' => route('api.me.avatar.destroy'),
                'updateProfile' => route('api.me.profile.update'),
                'updatePassword' => route('api.me.profile.password.update'),
                'usernameAvailability' => route('api.me.profile.username-availability'),
                'requestEmailChange' => route('api.me.profile.email-change.request'),
                'verifyEmailChange' => route('api.me.profile.email-change.verify'),
                'deleteAccount' => route('api.me.account.destroy'),
                'confirmAccountDeletionWithGoogle' => route('auth.google.account-delete'),
                'terminateOtherSessions' => route('api.me.devices.destroy-others'),
                'telegramChallenge' => route('api.me.telegram.challenge'),
                'telegramDisconnect' => route('api.me.telegram.destroy'),
                'telegramStatus' => route('api.me.telegram.show'),
                'signIn' => \App\Support\Localization::path('/login'),
            ],
            'messages' => [
                'avatarUpdated' => __('profile.avatar_updated'),
                'avatarRemoved' => __('profile.avatar_removed'),
                'avatarUploadFailed' => __('profile.avatar_upload_failed'),
                'avatarRemoveFailed' => __('profile.avatar_remove_failed'),
                'avatarStagePreparing' => __('profile.avatar_stage_preparing'),
                'avatarStageUploading' => __('profile.avatar_stage_uploading'),
                'avatarStageScanning' => __('profile.avatar_stage_scanning'),
                'invalidType' => __('profile.avatar_invalid_type'),
                'maxSize' => __('uploads.image_too_large', ['max' => $avatarMaxLabel]),
                'invalidImage' => __('profile.avatar_image_invalid'),
                'detailsUpdated' => __('profile.details_updated'),
                'detailsFailed' => __('profile.details_update_failed'),
                'passwordUpdated' => __('profile.password_updated'),
                'passwordUpdateFailed' => __('profile.password_update_failed'),
                'accountDeleteFailed' => __('profile.account_delete_failed'),
                'accountDeletePasswordRequired' => __('validation.required', ['attribute' => __('profile.current_password')]),
                'emailCodeSent' => __('profile.email_code_sent'),
                'emailChangeFailed' => __('auth.messages.mail_send_failed'),
                'emailUpdated' => __('profile.email_updated'),
                'emailSessionExpired' => __('profile.email_change_session_expired'),
                'sendCode' => __('auth.send_code'),
                'resendCode' => __('auth.resend_code'),
                'changeEmail' => __('profile.email_change'),
                'deviceRevoked' => __('profile.device_revoked'),
                'deviceRevokeFailed' => __('profile.device_revoke_failed'),
                'deviceRevokeConfirmTitle' => __('profile.device_revoke_confirm_title'),
                'deviceRevokeConfirmText' => __('profile.device_revoke_confirm_text'),
                'deviceRevokeConfirmSubmit' => __('profile.device_revoke_confirm_submit'),
                'sessionRevokeTooFresh' => __('profile.session_revoke_too_fresh'),
                'otherSessionsTerminated' => __('profile.other_devices_revoked'),
                'otherSessionsTerminateFailed' => __('profile.terminate_other_sessions_failed'),
                'telegramDisconnected' => __('profile.telegram.unlinked'),
                'telegramConnectOpened' => __('profile.telegram.connect_opened'),
                'telegramConnectFailed' => __('profile.telegram.connect_failed'),
                'telegramDisconnectFailed' => __('profile.telegram.disconnect_failed'),
                'nameRequired' => __('validation.required', ['attribute' => __('profile.full_name')]),
                'nameMax' => __('validation.max.string', ['attribute' => __('profile.full_name'), 'max' => 120]),
                'usernameRequired' => __('validation.required', ['attribute' => __('profile.username')]),
                'usernameMin' => __('auth.validation.username_min'),
                'usernameMax' => __('auth.validation.username_max'),
                'usernameFormat' => __('auth.validation.username_format'),
                'currentPasswordRequired' => __('validation.required', ['attribute' => __('profile.current_password')]),
                'currentPasswordInvalid' => __('profile.password_current_invalid'),
                'passwordRequired' => __('auth.validation.password_required'),
                'passwordMin' => __('auth.validation.password_min'),
                'passwordLetter' => __('auth.validation.password_letter'),
                'passwordNumber' => __('auth.validation.password_number'),
                'passwordDifferent' => __('profile.password_must_differ'),
                'password2Required' => __('auth.validation.password2_required'),
                'password2Match' => __('auth.validation.password2_match'),
                'countryInvalid' => __('validation.exists', ['attribute' => __('profile.country')]),
                'emailRequired' => __('validation.required', ['attribute' => __('auth.email')]),
                'emailInvalid' => __('validation.email', ['attribute' => __('auth.email')]),
                'emailMax' => __('validation.max.string', ['attribute' => __('auth.email'), 'max' => 191]),
                'emailSameAsCurrent' => __('profile.email_same_as_current'),
                'emailCodeDigits' => __('validation.digits', ['attribute' => __('profile.verification_code'), 'digits' => 6]),
                'usernameChecking' => __('profile.username_checking'),
                'usernameAvailable' => __('profile.username_available'),
                'usernameTaken' => __('profile.username_taken'),
                'usernameReserved' => __('profile.username_reserved'),
                'usernameCheckFailed' => __('profile.username_check_failed'),
                'usernameSuggestions' => __('profile.username_suggestions'),
                'usernameUseSuggestion' => __('profile.username_use_suggestion', ['username' => '__username__']),
            ],
        ]))"
    @keydown.escape.window="closeModals()"
    class="dashboard-page">
    @include('partials.form-feedback')

    <section class="dashboard-surface">
        <div class="dashboard-surface-header block">
            <div class="dashboard-page-header">
                <div class="dashboard-page-heading">
                    <span class="dashboard-page-icon">
                        <x-menu.icon name="user-profile" class="h-6 w-6" />
                    </span>
                    <div class="dashboard-page-copy">
                        <h1 class="dashboard-page-title">{{ __('profile.page_title') }}</h1>
                    </div>
                </div>
                <p class="dashboard-page-subtitle">{{ __('profile.page_subtitle') }}</p>
            </div>

            <nav aria-label="{{ __('profile.user_profile') }}" class="mt-4">
                <div role="tablist" aria-orientation="horizontal" class="flex w-full rounded-xl bg-gray-100 p-1 dark:bg-white/[0.06] sm:inline-flex sm:w-auto">
            <button
                id="profile-tab-profile"
                type="button"
                role="tab"
                aria-controls="profile-panel-profile"
                :aria-selected="(activeSection === 'profile').toString()"
                :tabindex="activeSection === 'profile' ? 0 : -1"
                @click="selectProfileSection('profile')"
                @keydown.arrow-right.prevent="moveProfileSection(1)"
                @keydown.arrow-left.prevent="moveProfileSection(-1)"
                @keydown.home.prevent="focusProfileSection('profile')"
                @keydown.end.prevent="focusProfileSection('history')"
                :class="activeSection === 'profile' ? 'bg-white text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white' : 'text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200'"
                class="inline-flex min-h-10 min-w-0 flex-1 items-center justify-center gap-1.5 rounded-lg px-2 py-2 text-sm font-semibold outline-none transition focus-visible:ring-2 focus-visible:ring-brand-500 sm:flex-none sm:px-3.5">
                <x-menu.icon name="user-profile" class="h-4 w-4 shrink-0" aria-hidden="true" />
                <span class="sr-only sm:not-sr-only">{{ __('profile.personal_information') }}</span>
            </button>
            <button
                id="profile-tab-security"
                type="button"
                role="tab"
                aria-controls="profile-panel-security"
                :aria-selected="(activeSection === 'security').toString()"
                :tabindex="activeSection === 'security' ? 0 : -1"
                @click="selectProfileSection('security')"
                @keydown.arrow-right.prevent="moveProfileSection(1)"
                @keydown.arrow-left.prevent="moveProfileSection(-1)"
                @keydown.home.prevent="focusProfileSection('profile')"
                @keydown.end.prevent="focusProfileSection('history')"
                :class="activeSection === 'security' ? 'bg-white text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white' : 'text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200'"
                class="inline-flex min-h-10 min-w-0 flex-1 items-center justify-center gap-1.5 rounded-lg px-2 py-2 text-sm font-semibold outline-none transition focus-visible:ring-2 focus-visible:ring-brand-500 sm:flex-none sm:px-3.5">
                <x-menu.icon name="lock" class="h-4 w-4 shrink-0" aria-hidden="true" />
                <span class="sr-only sm:not-sr-only">{{ __('profile.security_title') }}</span>
            </button>
            <button
                id="profile-tab-sessions"
                type="button"
                role="tab"
                aria-controls="profile-panel-sessions"
                :aria-selected="(activeSection === 'sessions').toString()"
                :tabindex="activeSection === 'sessions' ? 0 : -1"
                @click="selectProfileSection('sessions')"
                @keydown.arrow-right.prevent="moveProfileSection(1)"
                @keydown.arrow-left.prevent="moveProfileSection(-1)"
                @keydown.home.prevent="focusProfileSection('profile')"
                @keydown.end.prevent="focusProfileSection('history')"
                :class="activeSection === 'sessions' ? 'bg-white text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white' : 'text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200'"
                class="inline-flex min-h-10 min-w-0 flex-1 items-center justify-center gap-1.5 rounded-lg px-2 py-2 text-sm font-semibold outline-none transition focus-visible:ring-2 focus-visible:ring-brand-500 sm:flex-none sm:px-3.5">
                <x-menu.icon name="authentication" class="h-4 w-4 shrink-0" />
                <span class="sr-only sm:not-sr-only">{{ __('profile.device_sessions') }}</span>
            </button>
            <button
                id="profile-tab-history"
                type="button"
                role="tab"
                aria-controls="profile-panel-history"
                :aria-selected="(activeSection === 'history').toString()"
                :tabindex="activeSection === 'history' ? 0 : -1"
                @click="selectProfileSection('history')"
                @keydown.arrow-right.prevent="moveProfileSection(1)"
                @keydown.arrow-left.prevent="moveProfileSection(-1)"
                @keydown.home.prevent="focusProfileSection('profile')"
                @keydown.end.prevent="focusProfileSection('history')"
                :class="activeSection === 'history' ? 'bg-white text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white' : 'text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200'"
                class="inline-flex min-h-10 min-w-0 flex-1 items-center justify-center gap-1.5 rounded-lg px-2 py-2 text-sm font-semibold outline-none transition focus-visible:ring-2 focus-visible:ring-brand-500 sm:flex-none sm:px-3.5">
                <x-menu.icon name="clock" class="h-4 w-4 shrink-0" aria-hidden="true" />
                <span class="sr-only sm:not-sr-only">{{ __('profile.login_history') }}</span>
            </button>
                </div>
            </nav>

            <a
                href="{{ route('games.mine', ['locale' => app()->getLocale()]) }}"
                class="mt-3 flex min-h-10 w-full items-center gap-2 rounded-xl border border-gray-200 bg-white px-3 text-sm font-medium text-gray-700 transition hover:border-brand-200 hover:text-brand-600 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:border-brand-500/30 sm:w-fit"
            >
                <x-menu.icon name="folder" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                {{ __('navigation.my_games') }}
                <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
            </a>
        </div>
    </section>

    <section
        id="profile-panel-profile"
        role="tabpanel"
        aria-labelledby="profile-tab-profile"
        x-show="activeSection === 'profile'"
        x-cloak
        @copy.prevent
        @cut.prevent
        @dragstart.prevent
        @contextmenu.prevent
        class="select-none overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
        <div class="grid gap-5 px-4 py-4 md:px-5 md:py-5 md:grid-cols-[220px_minmax(0,1fr)] lg:grid-cols-[248px_minmax(0,1fr)]">
            <div class="mx-auto w-full min-w-0 max-w-sm md:mx-0 md:max-w-none md:border-r md:border-gray-100 md:pr-5 md:dark:border-gray-800">
                <div class="flex items-center gap-3">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gray-50 text-brand-600 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:text-brand-300 dark:ring-gray-800">
                        <x-menu.icon name="user-profile" class="h-5 w-5" />
                    </span>
                    <div>
                        <h2 class="text-base font-semibold text-gray-800 dark:text-white/90">
                            {{ __('profile.profile_picture') }}
                        </h2>
                    </div>
                </div>

                <div class="mt-4 flex flex-col items-center gap-3 text-center">
                    <button
                        type="button"
                        @click="openAvatarView"
                        class="group relative h-28 w-28 overflow-hidden rounded-full border border-gray-200 bg-gray-100 outline-none transition hover:ring-4 hover:ring-brand-500/15 focus:ring-4 focus:ring-brand-500/20 dark:border-gray-700 dark:bg-gray-800"
                        aria-label="{{ __('profile.profile_picture') }}"
                    >
                        <img
                            :src="profile.avatarUrl"
                            :alt="profile.name"
                            draggable="false"
                            class="h-full w-full object-cover" />
                        <span class="pointer-events-none absolute inset-0 grid place-items-center bg-gray-950/0 text-white opacity-0 transition group-hover:bg-gray-950/35 group-hover:opacity-100 group-focus:bg-gray-950/35 group-focus:opacity-100">
                            <x-menu.icon name="eye" class="h-7 w-7" />
                        </span>
                    </button>

                    <div class="relative w-full min-w-0 space-y-1">
                        <p class="mx-auto max-w-[16rem] break-words text-center text-base font-semibold leading-7 text-gray-800 dark:text-white/90">
                            <span x-text="profile.name"></span>
                            <span
                                x-show="profile.isVerified"
                                style="display:none;"
                                tabindex="0"
                                role="img"
                                aria-label="{{ __('profile.verified_user') }}"
                                class="group/verified ml-1 inline-flex h-5 w-5 cursor-help align-middle">
                                <img
                                    src="{{ asset('images/icons/verified.svg') }}"
                                    alt=""
                                    class="h-5 w-5"
                                    draggable="false" />
                                <span class="pointer-events-none invisible absolute bottom-full left-1/2 z-20 mb-2 w-max max-w-48 -translate-x-1/2 rounded-lg bg-gray-900 px-2.5 py-1.5 text-xs font-medium leading-4 text-white opacity-0 shadow-lg transition duration-150 group-hover/verified:visible group-hover/verified:opacity-100 group-focus/verified:visible group-focus/verified:opacity-100 dark:bg-gray-700">
                                    {{ __('profile.verified_user') }}
                                </span>
                            </span>
                        </p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">
                            {{ __('profile.photo_requirements', ['max' => $avatarMaxLabel]) }}
                        </p>
                    </div>
                </div>

                <div class="mt-4 grid gap-3" :class="profile.hasAvatar ? 'sm:grid-cols-2 md:grid-cols-1' : ''">
                    <button
                        type="button"
                        @click="openPicker"
                        class="inline-flex min-h-10 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-3 py-2 text-sm font-medium leading-5 text-white transition hover:bg-brand-600">
                        <x-menu.icon name="upload" class="h-4 w-4 shrink-0" />
                        <span class="min-w-0 text-center" x-text="profile.hasAvatar ? @js(__('profile.change_photo')) : @js(__('profile.upload_photo'))"></span>
                    </button>

                    <template x-if="profile.hasAvatar">
                        <button
                            type="button"
                            @click="openAvatarDeleteConfirm"
                            :disabled="deleting"
                            class="inline-flex min-h-10 w-full items-center justify-center gap-2 rounded-xl border border-error-200 bg-white px-3 py-2 text-sm font-medium leading-5 text-error-600 transition hover:border-error-300 hover:bg-error-50 disabled:cursor-not-allowed disabled:opacity-50 dark:border-error-400/40 dark:bg-error-500/10 dark:text-error-100 dark:hover:border-error-300/60 dark:hover:bg-error-500/20">
                            <x-menu.icon name="trash-can" class="h-4 w-4 shrink-0" />
                            <span class="min-w-0 text-center" x-text="deleting ? (@js(__('profile.remove_photo')) + '...') : @js(__('profile.remove_photo'))"></span>
                        </button>
                    </template>
                </div>
            </div>

            <div class="grid min-w-0 grid-cols-1 gap-x-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center">
                <div class="flex items-center gap-3">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gray-50 text-brand-600 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:text-brand-300 dark:ring-gray-800">
                        <x-menu.icon name="article" class="h-5 w-5" />
                    </span>
                    <h2 class="text-base font-semibold text-gray-800 dark:text-white/90">
                        {{ __('profile.personal_information') }}
                    </h2>
                </div>

                <div class="order-last mt-4 flex justify-end sm:order-none sm:mt-0">
                    <button
                        type="button"
                        @click="openDetailsModal"
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 sm:w-auto sm:min-w-[170px]">
                        <x-menu.icon name="edit" class="h-4 w-4" aria-hidden="true" />
                        {{ __('profile.edit_details') }}
                    </button>
                </div>

                <dl class="mt-4 divide-y divide-gray-100 overflow-hidden rounded-2xl border border-gray-200 dark:divide-gray-800 dark:border-gray-700 sm:col-span-2">
                    <div
                        role="button"
                        tabindex="0"
                        @click="copyField('name', profile.name)"
                        @keydown.enter.prevent="copyField('name', profile.name)"
                        @keydown.space.prevent="copyField('name', profile.name)"
                        class="group flex cursor-pointer items-center justify-between gap-4 px-4 py-3.5 outline-none transition-colors focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-500"
                        :class="copiedField === 'name' ? 'bg-success-50 dark:bg-success-500/10' : 'hover:bg-gray-50 dark:hover:bg-white/[0.03]'">
                        <dt class="flex shrink-0 items-center gap-2.5 text-sm text-gray-500 dark:text-gray-400">
                            <x-menu.icon name="user-profile" class="h-4 w-4 shrink-0 text-brand-500 dark:text-brand-300" />
                            <span>{{ __('profile.full_name') }}</span>
                        </dt>
                        <dd class="flex min-w-0 select-none items-center justify-end gap-2">
                            <span class="min-w-0 break-words text-right text-sm font-semibold text-gray-800 dark:text-white/90" x-text="profile.name || @js(__('profile.not_provided'))"></span>
                            <span x-show="copiedField === 'name'" style="display:none;" class="shrink-0 text-success-600 dark:text-success-400">
                                <x-menu.icon name="check" class="h-4 w-4 shrink-0" />
                            </span>
                            <x-menu.icon x-show="copiedField !== 'name'" name="copy" class="h-4 w-4 shrink-0 text-gray-400 opacity-0 transition-opacity group-hover:opacity-100" />
                        </dd>
                    </div>

                    <div
                        role="button"
                        tabindex="0"
                        @click="copyField('username', profile.username)"
                        @keydown.enter.prevent="copyField('username', profile.username)"
                        @keydown.space.prevent="copyField('username', profile.username)"
                        class="group flex cursor-pointer items-center justify-between gap-4 px-4 py-3.5 outline-none transition-colors focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-500"
                        :class="copiedField === 'username' ? 'bg-success-50 dark:bg-success-500/10' : 'hover:bg-gray-50 dark:hover:bg-white/[0.03]'">
                        <dt class="flex shrink-0 items-center gap-2.5 text-sm text-gray-500 dark:text-gray-400">
                            <x-menu.icon name="authentication" class="h-4 w-4 shrink-0 text-brand-500 dark:text-brand-300" />
                            <span>{{ __('profile.username') }}</span>
                        </dt>
                        <dd class="flex min-w-0 select-none items-center justify-end gap-2">
                            <span class="min-w-0 break-all text-right text-sm font-semibold text-gray-800 dark:text-white/90" x-text="profile.username || @js(__('profile.not_provided'))"></span>
                            <span x-show="copiedField === 'username'" style="display:none;" class="shrink-0 text-success-600 dark:text-success-400">
                                <x-menu.icon name="check" class="h-4 w-4 shrink-0" />
                            </span>
                            <x-menu.icon x-show="copiedField !== 'username'" name="copy" class="h-4 w-4 shrink-0 text-gray-400 opacity-0 transition-opacity group-hover:opacity-100" />
                        </dd>
                    </div>

                    <div
                        role="button"
                        tabindex="0"
                        @click="copyField('email', profile.email)"
                        @keydown.enter.prevent="copyField('email', profile.email)"
                        @keydown.space.prevent="copyField('email', profile.email)"
                        class="group flex cursor-pointer items-center justify-between gap-4 px-4 py-3.5 outline-none transition-colors focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-500"
                        :class="copiedField === 'email' ? 'bg-success-50 dark:bg-success-500/10' : 'hover:bg-gray-50 dark:hover:bg-white/[0.03]'">
                        <dt class="flex shrink-0 items-center gap-2.5 text-sm text-gray-500 dark:text-gray-400">
                            <x-menu.icon name="mail" class="h-4 w-4 shrink-0 text-brand-500 dark:text-brand-300" />
                            <span>{{ __('profile.email_address') }}</span>
                        </dt>
                        <dd class="flex min-w-0 select-none items-center justify-end gap-2">
                            <span class="min-w-0 break-all text-right text-sm font-semibold text-gray-800 dark:text-white/90" x-text="profile.email || @js(__('profile.not_provided'))"></span>
                            <span x-show="copiedField === 'email'" style="display:none;" class="shrink-0 text-success-600 dark:text-success-400">
                                <x-menu.icon name="check" class="h-4 w-4 shrink-0" />
                            </span>
                            <x-menu.icon x-show="copiedField !== 'email'" name="copy" class="h-4 w-4 shrink-0 text-gray-400 opacity-0 transition-opacity group-hover:opacity-100" />
                        </dd>
                    </div>

                    <div
                        role="button"
                        tabindex="0"
                        @click="copyField('id', profile.id)"
                        @keydown.enter.prevent="copyField('id', profile.id)"
                        @keydown.space.prevent="copyField('id', profile.id)"
                        class="group flex cursor-pointer items-center justify-between gap-4 px-4 py-3.5 outline-none transition-colors focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-500"
                        :class="copiedField === 'id' ? 'bg-success-50 dark:bg-success-500/10' : 'hover:bg-gray-50 dark:hover:bg-white/[0.03]'">
                        <dt class="flex shrink-0 items-center gap-2.5 text-sm text-gray-500 dark:text-gray-400">
                            <x-menu.icon name="credit-card" class="h-4 w-4 shrink-0 text-brand-500 dark:text-brand-300" />
                            <span>{{ __('profile.user_id') }}</span>
                        </dt>
                        <dd class="flex min-w-0 select-none items-center justify-end gap-2">
                            <span class="min-w-0 text-right text-sm font-semibold text-gray-800 dark:text-white/90" x-text="profile.id"></span>
                            <span x-show="copiedField === 'id'" style="display:none;" class="shrink-0 text-success-600 dark:text-success-400">
                                <x-menu.icon name="check" class="h-4 w-4 shrink-0" />
                            </span>
                            <x-menu.icon x-show="copiedField !== 'id'" name="copy" class="h-4 w-4 shrink-0 text-gray-400 opacity-0 transition-opacity group-hover:opacity-100" />
                        </dd>
                    </div>

                    <div
                        role="button"
                        tabindex="0"
                        @click="copyField('country', profile.country?.title)"
                        @keydown.enter.prevent="copyField('country', profile.country?.title)"
                        @keydown.space.prevent="copyField('country', profile.country?.title)"
                        class="group flex items-center justify-between gap-4 px-4 py-3.5 outline-none transition-colors focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-500"
                        :class="copiedField === 'country' ? 'bg-success-50 dark:bg-success-500/10' : (profile.country ? 'cursor-pointer hover:bg-gray-50 dark:hover:bg-white/[0.03]' : '')">
                        <dt class="flex shrink-0 items-center gap-2.5 text-sm text-gray-500 dark:text-gray-400">
                            <x-menu.icon name="home" class="h-4 w-4 shrink-0 text-brand-500 dark:text-brand-300" />
                            <span>{{ __('profile.country') }}</span>
                        </dt>
                        <dd class="flex min-w-0 select-none items-center justify-end gap-2 text-right">
                            <template x-if="profile.country">
                                <span class="inline-flex items-center gap-2 text-sm font-semibold text-gray-800 dark:text-white/90">
                                    <span class="inline-flex h-5 w-5 items-center justify-center overflow-hidden rounded-full bg-white ring-1 ring-gray-200 dark:bg-white/[0.08] dark:ring-white/10">
                                        <img
                                            x-bind:src="profile.country.flagUrl || ''"
                                            alt=""
                                            aria-hidden="true"
                                            loading="lazy"
                                            decoding="async"
                                            class="h-3.5 w-3.5 rounded-sm object-cover"
                                            x-on:error="$el.classList.add('hidden'); $el.nextElementSibling?.classList.remove('hidden')"
                                        />
                                        <span class="hidden text-[9px] font-semibold uppercase tracking-[0.14em]" x-text="profile.country.code"></span>
                                    </span>
                                    <span x-text="profile.country.title"></span>
                                    <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400" x-text="profile.country.code"></span>
                                </span>
                            </template>
                            <template x-if="!profile.country">
                                <span class="text-sm text-gray-500 dark:text-gray-400">
                                    {{ __('profile.country_not_selected') }}
                                </span>
                            </template>
                            <span x-show="copiedField === 'country'" style="display:none;" class="shrink-0 text-success-600 dark:text-success-400">
                                <x-menu.icon name="check" class="h-4 w-4 shrink-0" />
                            </span>
                            <x-menu.icon x-show="profile.country && copiedField !== 'country'" name="copy" class="h-4 w-4 shrink-0 text-gray-400 opacity-0 transition-opacity group-hover:opacity-100" />
                        </dd>
                    </div>
                </dl>

            </div>
        </div>
    </section>

    <section
        id="profile-panel-security"
        role="tabpanel"
        aria-labelledby="profile-tab-security"
        x-show="activeSection === 'security'"
        x-cloak
        class="rounded-2xl border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-white/[0.03] md:p-5">
        <div class="dashboard-page-header">
            <div class="dashboard-page-heading">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gray-50 text-brand-600 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:text-brand-300 dark:ring-gray-800">
                    <x-menu.icon name="lock" class="h-5 w-5" />
                </span>

                <div class="dashboard-page-copy">
                    <h2 class="text-base font-semibold text-gray-800 dark:text-white/90">
                        {{ __('profile.security_title') }}
                    </h2>
                </div>
            </div>

            <p class="dashboard-page-subtitle">
                {{ __('profile.security_summary') }}
            </p>
        </div>

        <div class="mt-6 space-y-4">
            <div id="email-preferences" class="rounded-2xl border border-gray-200 px-4 py-4 dark:border-gray-700 md:px-5 md:py-5">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20">
                            <x-menu.icon name="mail" class="h-5 w-5" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h2 class="text-base font-semibold text-gray-800 dark:text-white/90">
                                {{ __('profile.email_preferences_title') }}
                            </h2>
                        </div>
                    </div>

                    <p class="dashboard-page-subtitle">
                        {{ __('profile.email_preferences_summary') }}
                    </p>
                </div>

                <form method="POST" action="{{ \App\Support\Localization::path('/email-preferences') }}" class="mt-5 space-y-4" x-data="{ busy: false }" @submit="busy = true">
                    @csrf

                    @foreach ($emailPreferenceCategories as $emailCategory)
                        <label for="email-category-{{ $emailCategory['value'] }}"
                            class="flex cursor-pointer items-start gap-3 rounded-xl border border-gray-200 px-4 py-3 transition hover:border-gray-300 dark:border-gray-700 dark:hover:border-gray-600">
                            <input
                                id="email-category-{{ $emailCategory['value'] }}"
                                type="checkbox"
                                name="categories[]"
                                value="{{ $emailCategory['value'] }}"
                                @checked($emailCategory['subscribed'])
                                style="accent-color: var(--color-brand-500, #465fff);"
                                class="mt-0.5 h-5 w-5 shrink-0 cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900" />
                            <span class="min-w-0">
                                <span class="block text-sm font-medium text-gray-800 dark:text-white/90">{{ $emailCategory['label'] }}</span>
                                <span class="block text-sm text-gray-500 dark:text-gray-400">{{ $emailCategory['description'] }}</span>
                            </span>
                        </label>
                    @endforeach

                    <div class="flex justify-end">
                        <button type="submit" x-bind:disabled="busy"
                            class="inline-flex h-11 w-full shrink-0 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60 dark:focus-visible:ring-offset-gray-900 sm:w-auto sm:min-w-[170px]">
                            <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                            {{ __('profile.email_preferences_submit') }}
                        </button>
                    </div>
                </form>
            </div>

            <div class="rounded-2xl border border-gray-200 px-4 py-4 dark:border-gray-700 md:px-5 md:py-5">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                    <div class="dashboard-page-header">
                        <div class="dashboard-page-heading">
                            <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20">
                                <x-menu.icon name="lock" class="h-5 w-5" />
                            </span>
                            <div class="dashboard-page-copy">
                                <h2 class="text-base font-semibold text-gray-800 dark:text-white/90">
                                    {{ __('profile.password_card_title') }}
                                </h2>
                            </div>
                        </div>

                        <p
                            x-show="profile.security?.passwordChangedLabel"
                            style="display:none;"
                            class="mt-3 text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <span>{{ __('profile.password_last_changed') }}:</span>
                            <span x-text="profile.security?.passwordChangedLabel || ''"></span>
                        </p>
                    </div>

                    <button
                        type="button"
                        @click="openPasswordModal"
                        class="inline-flex h-11 w-full shrink-0 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white transition hover:bg-brand-600 sm:w-auto sm:min-w-[170px]">
                        <x-menu.icon name="lock" class="h-4 w-4" />
                        {{ __('profile.password_change_action') }}
                    </button>
                </div>
            </div>

            <div class="rounded-2xl border border-gray-200 px-4 py-4 dark:border-gray-700 md:px-5 md:py-5">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                    <div class="dashboard-page-header">
                        <div class="dashboard-page-heading">
                            <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20">
                                <x-menu.icon name="telegram" class="h-5 w-5" />
                            </span>
                            <div class="dashboard-page-copy">
                                <h2 class="text-base font-semibold text-gray-800 dark:text-white/90">
                                    {{ __('profile.telegram.title') }}
                                </h2>
                            </div>
                        </div>

                        <p class="dashboard-page-subtitle">
                            {{ __('profile.telegram.summary') }}
                        </p>
                        <p class="mt-3 inline-flex rounded-full border px-3 py-1 text-xs font-medium"
                           :class="profile.telegram?.connected ? 'border-success-200 bg-success-50 text-success-700 dark:border-success-500/30 dark:bg-success-500/10 dark:text-success-100' : 'border-gray-200 bg-gray-50 text-gray-600 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-300'"
                           x-text="profile.telegram?.connected ? @js(__('profile.telegram.connected')) : @js(__('profile.telegram.not_connected'))">
                        </p>
                    </div>

                    <div class="grid w-full gap-2 sm:w-auto sm:min-w-[170px]">
                        <button
                            type="button"
                            x-show="profile.telegram?.configured && !profile.telegram?.connected"
                            style="display:none;"
                            @click="connectTelegram()"
                            :disabled="connectingTelegram"
                            class="inline-flex h-11 w-full shrink-0 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-60">
                            <x-menu.icon name="telegram" class="h-4 w-4" />
                            <span x-text="connectingTelegram ? (@js(__('profile.telegram.connect')) + '...') : @js(__('profile.telegram.connect'))"></span>
                        </button>

                        <button
                            type="button"
                            x-show="profile.telegram?.connected"
                            style="display:none;"
                            @click="openTelegramDisconnectConfirm()"
                            :disabled="disconnectingTelegram"
                            class="inline-flex h-11 w-full shrink-0 items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/5">
                            <x-menu.icon name="x" class="h-4 w-4" />
                            {{ __('profile.telegram.disconnect') }}
                        </button>

                        <p
                            x-show="!profile.telegram?.configured"
                            style="display:none;"
                            class="rounded-xl border border-warning-200 bg-warning-50 px-3 py-2 text-sm text-warning-800 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-100">
                            {{ __('profile.telegram.not_configured') }}
                        </p>
                    </div>
                </div>
            </div>

            <div class="rounded-2xl border border-red-200 bg-red-50/70 px-4 py-4 dark:border-red-500/30 dark:bg-red-500/10 md:px-5 md:py-5">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                    <div class="dashboard-page-header">
                        <div class="dashboard-page-heading">
                            <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white text-red-600 ring-1 ring-red-100 dark:bg-red-500/10 dark:text-red-200 dark:ring-red-500/30">
                                <x-menu.icon name="trash-can" class="h-5 w-5" />
                            </span>
                            <div class="dashboard-page-copy">
                                <h3 class="text-base font-semibold text-red-700 dark:text-red-200">
                                    {{ __('profile.account_delete_card_title') }}
                                </h3>
                            </div>
                        </div>

                        <p class="dashboard-page-subtitle text-red-700/80 dark:text-red-200/80">
                            {{ __('profile.account_delete_card_summary') }}
                        </p>
                    </div>

                    <button
                        type="button"
                        @click="openAccountDeleteModal"
                        class="inline-flex h-11 w-full shrink-0 items-center justify-center gap-2 rounded-xl border border-red-300 bg-white px-4 text-sm font-medium text-red-600 transition hover:bg-red-50 dark:border-red-500/40 dark:bg-transparent dark:text-red-200 dark:hover:bg-red-500/10 sm:w-auto sm:min-w-[170px]">
                        <x-menu.icon name="trash-can" class="h-4 w-4" />
                        {{ __('profile.account_delete_action') }}
                    </button>
                </div>
            </div>
        </div>
    </section>

    <section
        id="profile-panel-sessions"
        role="tabpanel"
        aria-labelledby="profile-tab-sessions"
        x-show="activeSection === 'sessions'"
        x-cloak
        class="rounded-2xl border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-white/[0.03] md:p-5">
            <div class="dashboard-page-header">
                <div class="dashboard-page-heading">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gray-50 text-brand-600 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:text-brand-300 dark:ring-gray-800">
                        <x-menu.icon name="authentication" class="h-5 w-5" />
                    </span>

                    <div class="dashboard-page-copy">
                        <h2 class="text-base font-semibold text-gray-800 dark:text-white/90">
                            {{ __('profile.device_sessions') }}
                        </h2>
                    </div>
                </div>

                <p class="dashboard-page-subtitle">
                    {{ __('profile.device_sessions_summary') }}
                </p>
            </div>

            <div class="mt-6 space-y-4">
                <div x-show="sessionPanel === 'devices'" x-cloak class="space-y-4">
                <template x-if="devices.current">
                    <article class="rounded-2xl border border-emerald-200 bg-emerald-50/70 px-4 py-4 dark:border-emerald-500/30 dark:bg-emerald-500/10 md:px-5 md:py-5">
                        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                            <div class="min-w-0">
                                <div class="flex items-center gap-4">
                                    <span class="inline-flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-200">
                                        <template x-if="devices.current?.type === 'mobile'">
                                            <x-menu.icon name="device-mobile" class="h-6 w-6" />
                                        </template>
                                        <template x-if="devices.current?.type === 'tablet'">
                                            <x-menu.icon name="device-tablet" class="h-6 w-6" />
                                        </template>
                                        <template x-if="devices.current?.type === 'desktop'">
                                            <x-menu.icon name="device-desktop" class="h-6 w-6" />
                                        </template>
                                    </span>

                                    <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1.5">
                                        <h3 class="min-w-0 break-words text-lg font-semibold text-gray-900 dark:text-white" x-text="deviceTitle(devices.current)"></h3>
                                        <span class="inline-flex items-center rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold text-emerald-800 dark:bg-emerald-500/20 dark:text-emerald-200">
                                            {{ __('profile.current_session') }}
                                        </span>
                                    </div>
                                </div>

                                <div class="mt-4 grid gap-2 text-sm text-gray-600 dark:text-gray-300 sm:flex sm:flex-wrap sm:items-center sm:gap-x-5 sm:gap-y-2">
                                    <div class="flex items-center gap-2">
                                        <x-menu.icon name="location-pin" class="h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" />
                                        <span x-text="devices.current?.locationLabel || @js(__('profile.location_unavailable'))"></span>
                                    </div>

                                    <div class="flex items-center gap-2" x-show="devices.current?.ipAddress" style="display: none;">
                                        <x-menu.icon name="shield-check" class="h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" />
                                        <span x-text="devices.current?.ipAddress || ''"></span>
                                    </div>

                                    <div class="flex items-center gap-2">
                                        <x-menu.icon name="authentication" class="h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" aria-hidden="true" />
                                        <span
                                            :title="devices.current?.signedInLabel || ''"
                                            x-text="@js(__('profile.signed_in')) + ': ' + (devices.current?.signedInLabel || @js(__('profile.signed_in_unknown')))"></span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </article>
                </template>

                <div class="border-t border-gray-200 pt-4 dark:border-gray-800">
                    <p
                        x-show="!sessionRevocation.allowed"
                        style="display: none;"
                        class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm leading-6 text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200"
                        x-text="sessionRevocationMessage()"></p>

                    <p
                        x-show="devices.others.length > 0"
                        style="display: none;"
                        class="text-sm font-semibold text-gray-800 dark:text-white/90">
                        {{ __('profile.other_devices') }}
                    </p>

                    <div class="mt-4 space-y-3" x-show="devices.others.length > 0" style="display: none;">
                        <template x-for="device in devices.others" :key="device.id">
                            <article class="rounded-2xl border border-gray-200 px-4 py-4 transition dark:border-gray-700 md:px-5 md:py-5">
                                <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-4">
                                            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-200">
                                                <template x-if="device.type === 'mobile'">
                                                    <x-menu.icon name="device-mobile" class="h-5 w-5" />
                                                </template>
                                                <template x-if="device.type === 'tablet'">
                                                    <x-menu.icon name="device-tablet" class="h-5 w-5" />
                                                </template>
                                                <template x-if="device.type === 'desktop'">
                                                    <x-menu.icon name="device-desktop" class="h-5 w-5" />
                                                </template>
                                            </span>

                                            <p class="min-w-0 break-words text-sm font-semibold text-gray-800 dark:text-white/90" x-text="deviceTitle(device)"></p>
                                        </div>

                                        <div class="mt-3 grid gap-2 text-sm text-gray-500 dark:text-gray-400 sm:flex sm:flex-wrap sm:items-center sm:gap-x-5 sm:gap-y-2">
                                            <div class="flex items-center gap-2">
                                                <x-menu.icon name="location-pin" class="h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" />
                                                <span x-text="device.locationLabel || @js(__('profile.location_unavailable'))"></span>
                                            </div>

                                            <div class="flex items-center gap-2" x-show="device.ipAddress" style="display: none;">
                                                <x-menu.icon name="shield-check" class="h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" />
                                                <span x-text="device.ipAddress"></span>
                                            </div>

                                            <div class="flex items-center gap-2">
                                                <x-menu.icon name="authentication" class="h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" />
                                                <span
                                                    :title="device.signedInLabel || ''"
                                                    x-text="@js(__('profile.signed_in')) + ': ' + (device.signedInLabel || @js(__('profile.signed_in_unknown')))"></span>
                                            </div>

                                            <div class="flex items-center gap-2">
                                                <x-menu.icon name="clock" class="h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" />
                                                <span
                                                    :title="device.lastUsedLabel || ''"
                                                    x-text="@js(__('profile.last_activity')) + ': ' + (device.lastSeenLabel || '')"></span>
                                            </div>
                                        </div>
                                    </div>

                                    <button
                                        type="button"
                                        @click="openDeviceRevokeConfirm(device.id)"
                                        :disabled="revokingDeviceId === device.id || !sessionRevocation.allowed"
                                        class="inline-flex h-10 shrink-0 items-center justify-center gap-2 rounded-xl border border-red-200 px-4 text-sm font-medium text-red-600 transition hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-red-500/30 dark:text-red-300 dark:hover:bg-red-500/10">
                                        <x-menu.icon name="trash-can" class="h-4 w-4" aria-hidden="true" />
                                        <span x-text="revokingDeviceId === device.id ? (@js(__('profile.revoking_device')) + '...') : @js(__('profile.revoke_device'))"></span>
                                    </button>
                                </div>
                            </article>
                        </template>
                    </div>

                    <div
                        x-show="devices.others.length > 0"
                        style="display: none;"
                        class="mt-4 flex sm:justify-end">
                        <button
                            type="button"
                            @click="openTerminateOthersConfirm()"
                            :disabled="terminatingOthers || !sessionRevocation.allowed"
                            class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-red-200 px-4 text-sm font-medium text-red-600 transition hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-red-500/30 dark:text-red-300 dark:hover:bg-red-500/10 sm:w-auto">
                            <x-menu.icon name="shield-check" class="h-4 w-4" aria-hidden="true" />
                            <span x-text="terminatingOthers ? (@js(__('profile.terminate_other_sessions_pending')) + '...') : @js(__('profile.terminate_other_sessions'))"></span>
                        </button>
                    </div>

                    <div
                        x-show="devices.others.length === 0"
                        style="display: none;"
                        class="mt-6 flex flex-col items-center justify-center rounded-2xl px-4 py-8 text-center">
                        <span class="inline-flex h-10 w-10 items-center justify-center rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-200">
                            <x-menu.icon name="check" class="h-5 w-5" />
                        </span>
                        <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">
                            {{ __('profile.no_other_devices') }}
                        </p>
                    </div>
                </div>
                </div>
            </div>
    </section>

    <section
        id="profile-panel-history"
        role="tabpanel"
        aria-labelledby="profile-tab-history"
        x-show="activeSection === 'history'"
        x-cloak
        class="rounded-2xl border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-white/[0.03] md:p-5">
                    <div class="dashboard-page-header">
                        <div class="dashboard-page-heading">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gray-50 text-brand-600 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:text-brand-300 dark:ring-gray-800">
                                <x-menu.icon name="clock" class="h-5 w-5" aria-hidden="true" />
                            </span>

                            <div class="dashboard-page-copy">
                                <h2 class="text-base font-semibold text-gray-800 dark:text-white/90">
                                    {{ __('profile.login_history') }}
                                </h2>
                            </div>
                        </div>

                        <p class="dashboard-page-subtitle">
                            {{ __('profile.login_history_summary') }}
                        </p>
                    </div>

                    <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                        <div class="profile-login-history-filters grid min-w-0 flex-1 grid-cols-3 gap-1 rounded-xl bg-gray-100 p-1 dark:bg-white/[0.06] sm:inline-grid sm:flex-none">
                            <button type="button" @click="setLoginHistoryStatus('all')" :class="loginHistoryStatus === 'all' ? 'bg-white text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white' : 'text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200'" class="inline-flex min-h-10 min-w-0 items-center justify-center gap-1.5 rounded-lg px-2 py-2 text-sm font-semibold transition">
                                <x-menu.icon name="clock" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                <span class="sr-only sm:not-sr-only sm:truncate">{{ __('profile.login_history') }}</span>
                            </button>
                            <button type="button" @click="setLoginHistoryStatus('success')" :class="loginHistoryStatus === 'success' ? 'bg-white text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white' : 'text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200'" class="inline-flex min-h-10 min-w-0 items-center justify-center gap-1.5 rounded-lg px-2 py-2 text-sm font-semibold transition">
                                <x-menu.icon name="check" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                <span class="sr-only sm:not-sr-only sm:truncate">{{ __('auth.login_history.status.success') }}</span>
                            </button>
                            <button type="button" @click="setLoginHistoryStatus('failure')" :class="loginHistoryStatus === 'failure' ? 'bg-white text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white' : 'text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200'" class="inline-flex min-h-10 min-w-0 items-center justify-center gap-1.5 rounded-lg px-2 py-2 text-sm font-semibold transition">
                                <x-menu.icon name="x" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                <span class="sr-only sm:not-sr-only sm:truncate">{{ __('auth.login_history.status.failure') }}</span>
                            </button>
                        </div>
                    </div>

                    <div x-show="loginHistoryLoading" x-cloak class="mt-4 rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-500 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-400">
                        {{ __('profile.login_history_listed') }}
                    </div>

                    <ul class="mt-4 space-y-2" x-show="loginHistory.length > 0" style="display: none;">
                        <template x-for="(entry, index) in loginHistory" :key="[entry.createdAt, entry.successful, entry.deviceLabel, index].join('|')">
                            <li class="flex items-start gap-3 rounded-xl border border-gray-200 px-4 py-3 dark:border-gray-700">
                                <span
                                    class="mt-0.5 inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full"
                                    :class="entry.successful ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-200' : 'bg-red-100 text-red-600 dark:bg-red-500/15 dark:text-red-300'">
                                    <template x-if="entry.successful">
                                        <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                                    </template>
                                    <template x-if="!entry.successful">
                                        <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                                    </template>
                                </span>

                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                        <p class="text-sm font-semibold text-gray-800 dark:text-white/90" x-text="entry.statusLabel"></p>
                                        <span class="text-xs text-gray-500 dark:text-gray-400" x-text="entry.methodLabel"></span>
                                        <span
                                            x-show="entry.isCurrentSession"
                                            style="display: none;"
                                            class="inline-flex items-center rounded-full bg-emerald-100 px-2 py-0.5 text-[11px] font-semibold text-emerald-800 dark:bg-emerald-500/20 dark:text-emerald-200">
                                            {{ __('profile.current_session') }}
                                        </span>
                                    </div>

                                    <div class="mt-2 grid gap-1.5 text-sm text-gray-500 dark:text-gray-400 sm:flex sm:flex-wrap sm:items-center sm:gap-x-5">
                                        <span class="inline-flex items-center gap-2">
                                            <x-menu.icon name="device-desktop" class="h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" aria-hidden="true" />
                                            <span x-text="entry.deviceLabel"></span>
                                        </span>
                                        <span class="inline-flex items-center gap-2">
                                            <x-menu.icon name="location-pin" class="h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" aria-hidden="true" />
                                            <span x-text="entry.locationLabel"></span>
                                        </span>
                                        <span class="inline-flex items-center gap-2">
                                            <x-menu.icon name="clock" class="h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" aria-hidden="true" />
                                            <span x-text="entry.createdAtLabel"></span>
                                        </span>
                                    </div>

                                    <p
                                        x-show="entry.reasonLabel"
                                        style="display: none;"
                                        class="mt-1.5 text-sm text-red-600 dark:text-red-300"
                                        x-text="entry.reasonLabel"></p>
                                </div>
                            </li>
                        </template>
                    </ul>

                    <div
                        x-show="loginHistory.length === 0"
                        style="display: none;"
                        class="mt-4 flex flex-col items-center justify-center rounded-2xl px-4 py-8 text-center">
                        <span class="inline-flex h-10 w-10 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                            <x-menu.icon name="clock" class="h-5 w-5" aria-hidden="true" />
                        </span>
                        <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">
                            {{ __('profile.login_history_empty') }}
                        </p>
                    </div>

                    <nav class="mt-4 flex justify-center" role="navigation" aria-label="{{ __('pagination.label') }}" x-show="loginHistoryMeta.lastPage > 1" x-cloak>
                        <ul class="flex flex-wrap items-center justify-center gap-2">
                            <li>
                                <button type="button" aria-label="{{ __('pagination.previous') }}" @click="goToLoginHistoryPage(loginHistoryMeta.currentPage - 1)" :disabled="loginHistoryMeta.currentPage <= 1 || loginHistoryLoading" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-200 bg-white text-sm font-semibold text-gray-700 transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:text-gray-300 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/[0.06] dark:disabled:border-gray-800 dark:disabled:text-gray-600">
                                    <x-menu.icon name="arrow-left" class="h-4 w-4" aria-hidden="true" />
                                </button>
                            </li>
                            <template x-for="item in loginHistoryPageItems()" :key="`history-page-${item.key}`">
                                <li>
                                    <span x-show="item.ellipsis" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-sm font-semibold text-gray-700 dark:text-gray-200" aria-hidden="true">...</span>
                                    <button type="button" x-show="!item.ellipsis" @click="goToLoginHistoryPage(item.page)" :disabled="loginHistoryLoading" :aria-label="replacePlaceholder(@js(__('pagination.page')), ':page', item.page)" :aria-current="item.current ? 'page' : null" :class="item.current ? 'bg-brand-500 text-white shadow-theme-xs' : 'text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]'" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-sm font-semibold transition focus:outline-none focus:ring-4 focus:ring-brand-500/15 disabled:cursor-not-allowed disabled:opacity-60" x-text="item.page"></button>
                                </li>
                            </template>
                            <li>
                                <button type="button" aria-label="{{ __('pagination.next') }}" @click="goToLoginHistoryPage(loginHistoryMeta.currentPage + 1)" :disabled="loginHistoryMeta.currentPage >= loginHistoryMeta.lastPage || loginHistoryLoading" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-200 bg-white text-sm font-semibold text-gray-700 transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:text-gray-300 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/[0.06] dark:disabled:border-gray-800 dark:disabled:text-gray-600">
                                    <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                                </button>
                            </li>
                        </ul>
                    </nav>
    </section>

    <input
        x-ref="fileInput"
        type="file"
        accept="{{ implode(',', \App\Support\UploadPolicy::displayImageAccept()) }}"
        class="hidden"
        @change="handleFileChange" />

    <div
        x-data="uiModal({ close() { closeAvatarModal() } })"
        x-effect="sync(avatarModalOpen)"
        x-show="avatarModalOpen"
        style="display: none;"
        @keydown.tab="trapFocus($event)"
        class="fixed inset-0 z-[100120] flex items-start justify-center overflow-hidden bg-gray-950/55 px-4 pb-6 pt-[calc(var(--app-header-offset)+0.75rem)] backdrop-blur-sm print:hidden xl:items-center xl:py-6">
        <div
            x-ref="dialog"
            role="dialog"
            aria-modal="true"
            aria-labelledby="profile-avatar-modal-title"
            aria-describedby="profile-avatar-modal-description"
            tabindex="-1"
            class="flex max-h-[86vh] w-full max-w-lg flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xl outline-none dark:border-gray-800 dark:bg-gray-900 xl:max-h-[90vh]">
            <div class="flex items-start justify-between gap-4 border-b border-gray-200 px-5 py-4 dark:border-gray-800">
                <div class="min-w-0">
                    <div class="min-w-0">
                        <h3 id="profile-avatar-modal-title" class="text-base font-semibold text-gray-800 dark:text-white/90">
                            {{ __('profile.avatar_modal_title') }}
                        </h3>
                        <p id="profile-avatar-modal-description" class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            {{ __('profile.avatar_modal_text') }}
                        </p>
                    </div>
                </div>

                <button
                    type="button"
                    @click="closeAvatarModal"
                    aria-label="{{ __('navigation.close') }}"
                    class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-gray-200 text-gray-600 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                    <x-menu.icon name="x" class="h-5 w-5" />
                </button>
            </div>

            <div class="min-h-0 flex-1 overflow-y-auto px-5 py-5">
                <div class="space-y-5">
                    <div>
                        <div
                            x-ref="cropBox"
                            @pointerdown="startDrag($event)"
                            @pointermove.window="moveDrag($event)"
                            @pointerup.window="endDrag($event)"
                            @pointercancel.window="endDrag($event)"
                            class="relative mx-auto aspect-square w-full max-w-[236px] overflow-hidden rounded-2xl bg-gray-100 dark:bg-gray-800 sm:max-w-[288px]"
                            :class="dragging ? 'cursor-grabbing' : 'cursor-grab'"
                            style="touch-action: none;">
                            <img
                                x-show="previewUrl"
                                style="display: none;"
                                :src="previewUrl"
                                @load="onPreviewLoad"
                                :style="previewStyle()"
                                class="pointer-events-none absolute left-0 top-0 max-w-none select-none"
                                alt="" />
                            <div class="pointer-events-none absolute inset-0 ring-1 ring-inset ring-white/80 dark:ring-gray-700"></div>
                            <div class="pointer-events-none absolute inset-[10%] rounded-full border border-dashed border-white/90 shadow-[0_0_0_9999px_rgba(2,6,23,0.45)] ring-1 ring-inset ring-gray-950/25"></div>
                        </div>

                        <div class="mt-5">
                            <div class="mb-2 flex items-center justify-between gap-3">
                                <label class="text-sm font-medium text-gray-700 dark:text-gray-300">
                                    {{ __('profile.zoom') }}
                                </label>
                                <span class="text-xs text-gray-500 dark:text-gray-400" x-text="zoom.toFixed(1) + 'x'"></span>
                            </div>

                            <input
                                type="range"
                                min="1"
                                max="4"
                                step="0.1"
                                x-model.number="zoom"
                                @input="updateZoom($event.target.value)"
                                class="h-2 w-full cursor-pointer appearance-none rounded-full bg-gray-200 accent-brand-500 dark:bg-gray-700" />

                            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                                {{ __('profile.drag_photo') }}
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            <div class="grid shrink-0 gap-3 border-t border-gray-200 px-5 py-4 dark:border-gray-800 sm:grid-cols-2">
                <button
                    type="button"
                    @click="saveAvatar"
                    :disabled="!imageReady || saving"
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-60">
                    <span x-show="saving" x-cloak class="inline-flex h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"></span>
                    <x-menu.icon x-show="!saving" name="check" class="h-4 w-4" />
                    <span x-text="savingStage === 'preparing' ? messages.avatarStagePreparing : (savingStage === 'uploading' ? messages.avatarStageUploading : (savingStage === 'scanning' ? messages.avatarStageScanning : (saving ? (@js(__('profile.save_photo')) + '...') : @js(__('profile.save_photo')))))"></span>
                </button>

                <button
                    type="button"
                    @click="closeAvatarModal"
                    :disabled="saving"
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/5">
                    <x-menu.icon name="x" class="h-4 w-4" />
                    {{ __('profile.cancel') }}
                </button>
            </div>
        </div>
    </div>

    <div
        x-data="uiModal({ close() { closeAvatarView() } })"
        x-effect="sync(avatarViewOpen)"
        x-show="avatarViewOpen"
        style="display: none;"
        @keydown.tab="trapFocus($event)"
        class="fixed inset-0 z-[100120] flex items-start justify-center overflow-y-auto bg-gray-950/55 px-4 pb-6 pt-[calc(var(--app-header-offset)+0.75rem)] backdrop-blur-sm print:hidden xl:items-center xl:py-6"
    >
        <div
            x-ref="dialog"
            role="dialog"
            aria-modal="true"
            :aria-label="profile.name"
            tabindex="-1"
            class="relative w-full max-w-xl outline-none">
            <button
                type="button"
                @click="closeAvatarView"
                class="absolute right-3 top-3 z-10 inline-flex h-10 w-10 items-center justify-center rounded-full bg-white/90 text-gray-700 shadow-theme-md transition hover:bg-white dark:bg-gray-900/90 dark:text-gray-200 dark:hover:bg-gray-800"
                aria-label="{{ __('navigation.close') }}"
            >
                <x-menu.icon name="x" class="h-5 w-5" />
            </button>
            <div class="overflow-hidden rounded-3xl border border-white/20 bg-white shadow-2xl dark:border-white/10 dark:bg-gray-900">
                <img
                    :src="profile.avatarUrl"
                    :alt="profile.name"
                    class="max-h-[78vh] w-full object-contain"
                    draggable="false"
                />
            </div>
        </div>
    </div>

    <x-ui.confirm-modal
        open="avatarDeleteConfirmOpen"
        cancel="closeAvatarDeleteConfirm()"
        :title="__('profile.avatar_delete_confirm_title')"
        :description="__('profile.avatar_delete_confirm_text')"
        icon="trash-can"
        tone="danger"
        title-id="avatar-delete-confirm-modal-title"
    >
        <x-slot:actions>
            <button
                type="button"
                data-modal-cancel
                @click="closeAvatarDeleteConfirm"
                :disabled="deleting"
                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/5"
            >
                <x-menu.icon name="chevron-left" class="h-4 w-4" />
                {{ __('profile.cancel') }}
            </button>
            <button
                type="button"
                @click="removeAvatar"
                :disabled="deleting"
                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600 disabled:cursor-not-allowed disabled:opacity-60"
            >
                <x-menu.icon name="trash-can" class="h-4 w-4" />
                <span x-text="deleting ? (@js(__('profile.remove_photo')) + '...') : @js(__('profile.avatar_delete_confirm_submit'))"></span>
            </button>
        </x-slot:actions>
    </x-ui.confirm-modal>

    <x-ui.confirm-modal
        open="deviceRevokeConfirmOpen"
        cancel="closeDeviceRevokeConfirm()"
        :title="__('profile.device_revoke_confirm_title')"
        icon="trash-can"
        tone="danger"
        title-id="device-revoke-confirm-modal-title"
    >
        <p class="mx-auto max-w-[22rem] text-sm leading-6 text-gray-500 dark:text-gray-400" x-text="deviceRevokeConfirmDescription()"></p>

        <x-slot:actions>
            <button
                type="button"
                data-modal-cancel
                @click="closeDeviceRevokeConfirm"
                :disabled="revokingDeviceId !== null"
                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/5"
            >
                <x-menu.icon name="chevron-left" class="h-4 w-4" />
                {{ __('profile.cancel') }}
            </button>
            <button
                type="button"
                @click="confirmDeviceRevoke"
                :disabled="!devicePendingRevoke || revokingDeviceId !== null"
                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600 disabled:cursor-not-allowed disabled:opacity-60"
            >
                <x-menu.icon name="trash-can" class="h-4 w-4" />
                <span x-text="revokingDeviceId !== null ? (@js(__('profile.revoking_device')) + '...') : messages.deviceRevokeConfirmSubmit"></span>
            </button>
        </x-slot:actions>
    </x-ui.confirm-modal>

    <x-ui.confirm-modal
        open="terminateOthersConfirmOpen"
        cancel="closeTerminateOthersConfirm()"
        :title="__('profile.terminate_other_sessions_confirm_title')"
        icon="shield-check"
        tone="danger"
        title-id="terminate-others-confirm-modal-title"
    >
        <p class="mx-auto max-w-[22rem] text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('profile.terminate_other_sessions_confirm_text') }}</p>

        <x-slot:actions>
            <button
                type="button"
                data-modal-cancel
                @click="closeTerminateOthersConfirm"
                :disabled="terminatingOthers"
                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/5"
            >
                <x-menu.icon name="chevron-left" class="h-4 w-4" />
                {{ __('profile.cancel') }}
            </button>
            <button
                type="button"
                @click="terminateOtherSessions"
                :disabled="terminatingOthers"
                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600 disabled:cursor-not-allowed disabled:opacity-60"
            >
                <x-menu.icon name="shield-check" class="h-4 w-4" />
                <span x-text="terminatingOthers ? (@js(__('profile.terminate_other_sessions_pending')) + '...') : @js(__('profile.terminate_other_sessions_confirm_submit'))"></span>
            </button>
        </x-slot:actions>
    </x-ui.confirm-modal>

    <x-ui.confirm-modal
        open="telegramDisconnectConfirmOpen"
        cancel="closeTelegramDisconnectConfirm()"
        :title="__('profile.telegram.disconnect_confirm_title')"
        icon="telegram"
        tone="danger"
        title-id="telegram-disconnect-confirm-modal-title"
    >
        <p class="mx-auto max-w-[22rem] text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('profile.telegram.disconnect_confirm_text') }}</p>

        <x-slot:actions>
            <button
                type="button"
                data-modal-cancel
                @click="closeTelegramDisconnectConfirm"
                :disabled="disconnectingTelegram"
                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/5"
            >
                <x-menu.icon name="chevron-left" class="h-4 w-4" />
                {{ __('profile.cancel') }}
            </button>
            <button
                type="button"
                @click="disconnectTelegram"
                :disabled="disconnectingTelegram"
                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600 disabled:cursor-not-allowed disabled:opacity-60"
            >
                <x-menu.icon name="x" class="h-4 w-4" />
                <span x-text="disconnectingTelegram ? (@js(__('profile.telegram.disconnect')) + '...') : @js(__('profile.telegram.disconnect_confirm_submit'))"></span>
            </button>
        </x-slot:actions>
    </x-ui.confirm-modal>

    <div
        x-data="uiModal({ close() { closePasswordModal() } })"
        x-effect="sync(passwordModalOpen)"
        x-show="passwordModalOpen"
        style="display: none;"
        @keydown.tab="trapFocus($event)"
        class="fixed inset-0 z-[100120] flex items-start justify-center overflow-y-auto bg-gray-950/55 px-4 pb-[calc(var(--app-bottom-nav-height,0px)+env(safe-area-inset-bottom)+0.75rem)] pt-[calc(var(--app-header-offset)+0.25rem)] backdrop-blur-sm print:hidden xl:items-center xl:py-6">
        <div
            x-ref="dialog"
            role="dialog"
            aria-modal="true"
            aria-labelledby="profile-password-modal-title"
            aria-describedby="profile-password-modal-description"
            tabindex="-1"
            class="flex max-h-[90vh] w-full max-w-2xl flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xl outline-none dark:border-gray-800 dark:bg-gray-900">
            <div class="flex items-start justify-between gap-4 border-b border-gray-200 px-5 py-4 dark:border-gray-800">
                <div class="min-w-0">
                    <div class="min-w-0">
                        <h3 id="profile-password-modal-title" class="text-base font-semibold text-gray-800 dark:text-white/90">
                            {{ __('profile.password_modal_title') }}
                        </h3>
                        <p id="profile-password-modal-description" class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            {{ __('profile.password_modal_text') }}
                        </p>
                    </div>
                </div>

                <button
                    type="button"
                    @click="closePasswordModal"
                    aria-label="{{ __('navigation.close') }}"
                    class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-gray-200 text-gray-600 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                    <x-menu.icon name="x" class="h-5 w-5" />
                </button>
            </div>

            <form class="contents" @submit.prevent="updatePassword">
            <input
                type="text"
                tabindex="-1"
                autocomplete="username"
                :value="profile.username || profile.email || ''"
                class="sr-only"
                aria-hidden="true" />
            <div class="overflow-y-auto px-5 py-5">
                <div class="space-y-4">
                    <div
                        x-show="!currentPasswordRequired()"
                        style="display:none;"
                        class="rounded-2xl border border-brand-200 bg-brand-50 px-4 py-3 text-sm text-brand-700 dark:border-brand-500/30 dark:bg-brand-500/10 dark:text-brand-200">
                        <div class="flex items-start gap-2">
                            <x-menu.icon name="shield-check" class="mt-0.5 h-4 w-4 shrink-0" />
                            <span>{{ __('profile.current_password_not_required') }}</span>
                        </div>
                    </div>

                    <div
                        x-show="currentPasswordRequired()"
                        style="display:none;"
                        class="space-y-2">
                        <label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="lock" class="h-4 w-4 text-brand-500" />
                            <span>{{ __('profile.current_password') }}<span class="text-error-500">*</span></span>
                        </label>
                        <div x-data="{ showCurrentPassword: false }" class="relative">
                            <input
                                :type="showCurrentPassword ? 'text' : 'password'"
                                name="current_password"
                                x-model="form.currentPassword"
                                @input="onCurrentPasswordInput"
                                @blur="onCurrentPasswordInput"
                                :disabled="updatingPassword"
                                autocomplete="current-password"
                                placeholder="{{ __('profile.current_password_placeholder') }}"
                                :aria-invalid="passwordErrors.current_password ? 'true' : 'false'"
                                aria-describedby="profile-current-password-error"
                                :class="passwordErrors.current_password ? 'border-red-300 focus:border-red-500 dark:border-red-500/60' : 'border-gray-300 focus:border-brand-500 dark:border-gray-700'"
                                class="h-11 w-full rounded-xl border bg-transparent px-4 pr-11 text-sm text-gray-800 outline-none transition disabled:cursor-not-allowed disabled:opacity-60 dark:text-white/90" />
                            @include('partials.auth.password-toggle', ['field' => 'showCurrentPassword'])
                        </div>
                        <p id="profile-current-password-error" aria-live="polite" class="text-xs text-red-600" x-text="passwordErrors.current_password?.[0] || ''"></p>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <x-menu.icon name="lock" class="h-4 w-4 text-brand-500" />
                                <span>{{ __('auth.new_password') }}<span class="text-error-500">*</span></span>
                            </label>
                            <div x-data="{ showNewPassword: false }" class="relative">
                                <input
                                    :type="showNewPassword ? 'text' : 'password'"
                                    name="password"
                                    x-model="form.password"
                                    @input="onPasswordInput"
                                    @blur="onPasswordInput"
                                    :disabled="updatingPassword"
                                    autocomplete="new-password"
                                    placeholder="{{ __('profile.new_password_placeholder') }}"
                                    :aria-invalid="passwordErrors.password ? 'true' : 'false'"
                                    aria-describedby="profile-password-error"
                                    :class="passwordErrors.password ? 'border-red-300 focus:border-red-500 dark:border-red-500/60' : 'border-gray-300 focus:border-brand-500 dark:border-gray-700'"
                                    class="h-11 w-full rounded-xl border bg-transparent px-4 pr-11 text-sm text-gray-800 outline-none transition disabled:cursor-not-allowed disabled:opacity-60 dark:text-white/90" />
                                @include('partials.auth.password-toggle', ['field' => 'showNewPassword'])
                            </div>
                            <p id="profile-password-error" aria-live="polite" class="text-xs text-red-600" x-text="passwordErrors.password?.[0] || ''"></p>
                        </div>

                        <div class="space-y-2">
                            <label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <x-menu.icon name="shield-check" class="h-4 w-4 text-brand-500" />
                                <span>{{ __('profile.confirm_new_password') }}<span class="text-error-500">*</span></span>
                            </label>
                            <div x-data="{ showPasswordConfirmation: false }" class="relative">
                                <input
                                    :type="showPasswordConfirmation ? 'text' : 'password'"
                                    name="password_confirmation"
                                    x-model="form.password2"
                                    @input="onPasswordConfirmInput"
                                    @blur="onPasswordConfirmInput"
                                    :disabled="updatingPassword"
                                    autocomplete="new-password"
                                    placeholder="{{ __('profile.confirm_new_password_placeholder') }}"
                                    :aria-invalid="passwordErrors.password2 ? 'true' : 'false'"
                                    aria-describedby="profile-password2-error"
                                    :class="passwordErrors.password2 ? 'border-red-300 focus:border-red-500 dark:border-red-500/60' : 'border-gray-300 focus:border-brand-500 dark:border-gray-700'"
                                    class="h-11 w-full rounded-xl border bg-transparent px-4 pr-11 text-sm text-gray-800 outline-none transition disabled:cursor-not-allowed disabled:opacity-60 dark:text-white/90" />
                                @include('partials.auth.password-toggle', ['field' => 'showPasswordConfirmation'])
                            </div>
                            <p id="profile-password2-error" aria-live="polite" class="text-xs text-red-600" x-text="passwordErrors.password2?.[0] || ''"></p>
                        </div>
                    </div>

                    <div class="rounded-2xl border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-600 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-300">
                        <div class="flex items-start gap-2">
                            <x-menu.icon name="shield-check" class="mt-0.5 h-4 w-4 shrink-0 text-brand-500" />
                            <span>{{ __('profile.password_security_hint') }}</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="flex flex-col gap-3 border-t border-gray-200 px-5 py-4 dark:border-gray-800 sm:flex-row sm:justify-end">
                <button
                    type="button"
                    @click="closePasswordModal"
                    :disabled="updatingPassword"
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/5 sm:w-auto">
                    <x-menu.icon name="x" class="h-4 w-4" />
                    {{ __('profile.cancel') }}
                </button>

                <button
                    type="submit"
                    :disabled="!canUpdatePassword()"
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto">
                    <x-menu.icon name="check" class="h-4 w-4" />
                    <span x-text="updatingPassword ? (@js(__('profile.password_change_action')) + '...') : @js(__('profile.password_change_action'))"></span>
                </button>
            </div>
            </form>
        </div>
    </div>

    <div
        x-data="uiModal({ close() { closeAccountDeleteModal() }, initialFocus: '[data-modal-cancel]' })"
        x-effect="sync(accountDeleteModalOpen)"
        x-show="accountDeleteModalOpen"
        style="display: none;"
        @keydown.tab="trapFocus($event)"
        class="fixed inset-0 z-[100130] overflow-y-auto bg-gray-950/55 px-4 py-6 backdrop-blur-sm print:hidden">
        <div class="flex min-h-full items-center justify-center">
            <div
                x-ref="dialog"
                role="alertdialog"
                aria-modal="true"
                aria-labelledby="profile-account-delete-modal-title"
                aria-describedby="profile-account-delete-modal-description"
                tabindex="-1"
                class="flex w-full max-w-lg flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xl outline-none dark:border-gray-800 dark:bg-gray-900">
                <div class="flex items-start justify-between gap-4 border-b border-gray-200 px-5 py-4 dark:border-gray-800">
                    <div class="min-w-0">
                        <div class="min-w-0">
                            <h3 id="profile-account-delete-modal-title" class="text-base font-semibold text-gray-800 dark:text-white/90">
                                {{ __('profile.account_delete_modal_title') }}
                            </h3>
                            <p id="profile-account-delete-modal-description" class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                {{ __('profile.account_delete_modal_text') }}
                            </p>
                        </div>
                    </div>

                    <button
                        type="button"
                        @click="closeAccountDeleteModal"
                        :disabled="deletingAccount"
                        aria-label="{{ __('navigation.close') }}"
                        class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-gray-200 text-gray-600 transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                        <x-menu.icon name="x" class="h-5 w-5" />
                    </button>
                </div>

                <form class="contents" @submit.prevent="deleteAccount">
                <input
                    type="text"
                    tabindex="-1"
                    autocomplete="username"
                    :value="profile.username || profile.email || ''"
                    class="sr-only"
                    aria-hidden="true" />

                <div class="space-y-4 px-5 py-5">
                    <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-200">
                        <div class="flex items-start gap-2">
                            <x-menu.icon name="shield-check" class="mt-0.5 h-4 w-4 shrink-0" />
                            <div class="min-w-0 space-y-1">
                                <p class="font-semibold">{{ __('profile.account_delete_warning_title') }}</p>
                                <p>{{ __('profile.account_delete_warning_profile') }}</p>
                                <p>{{ __('profile.account_delete_warning_sessions') }}</p>
                                <p>{{ __('profile.account_delete_warning_renewal') }}</p>
                                @if (\App\Support\AccountDeletionWindow::enabled())
                                    <p>{{ __('profile.account_delete_warning_window', ['days' => \App\Support\AccountDeletionWindow::windowDays()]) }}</p>
                                @endif
                            </div>
                        </div>
                    </div>

                    <div
                        x-show="accountDeleteUsesGoogle()"
                        style="display:none;"
                        class="rounded-2xl border border-gray-200 px-4 py-3 text-sm text-gray-600 dark:border-gray-700 dark:text-gray-300">
                        <div class="flex items-start gap-2">
                            <x-menu.icon name="authentication" class="mt-0.5 h-4 w-4 shrink-0 text-red-500" />
                            <span>{{ __('profile.account_delete_google_text') }}</span>
                        </div>
                    </div>

                    <div
                        x-show="accountDeleteUsesPassword()"
                        style="display:none;"
                        class="space-y-2">
                        <label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="lock" class="h-4 w-4 text-red-500" />
                            <span>{{ __('profile.current_password') }}<span class="text-error-500">*</span></span>
                        </label>
                        <p class="text-xs text-gray-500 dark:text-gray-400">
                            {{ __('profile.account_delete_password_text') }}
                        </p>
                        <div x-data="{ showAccountDeletePassword: false }" class="relative">
                            <input
                                :type="showAccountDeletePassword ? 'text' : 'password'"
                                name="account_delete_current_password"
                                x-model="form.accountDeletePassword"
                                @input="onAccountDeletePasswordInput"
                                @blur="onAccountDeletePasswordInput"
                                :disabled="deletingAccount || accountDeleteUsesGoogle()"
                                autocomplete="current-password"
                                placeholder="{{ __('profile.current_password_placeholder') }}"
                                :aria-invalid="accountDeleteErrors.current_password ? 'true' : 'false'"
                                aria-describedby="profile-account-delete-password-error"
                                :class="accountDeleteErrors.current_password ? 'border-red-300 focus:border-red-500 dark:border-red-500/60' : 'border-gray-300 focus:border-red-500 dark:border-gray-700'"
                                class="h-11 w-full rounded-xl border bg-transparent px-4 pr-11 text-sm text-gray-800 outline-none transition disabled:cursor-not-allowed disabled:opacity-60 dark:text-white/90" />
                            @include('partials.auth.password-toggle', ['field' => 'showAccountDeletePassword'])
                        </div>
                        <p id="profile-account-delete-password-error" aria-live="polite" class="text-xs text-red-600" x-text="accountDeleteErrors.current_password?.[0] || ''"></p>
                    </div>

                    <p
                        x-show="accountDeleteRetryMessage"
                        style="display:none;"
                        class="text-xs font-medium text-red-600 dark:text-red-300"
                        x-text="accountDeleteRetryMessage"></p>

                    <p
                        x-show="accountDeleteErrors.account"
                        style="display:none;"
                        aria-live="polite"
                        class="text-sm font-medium text-red-600 dark:text-red-300"
                        x-text="accountDeleteErrors.account?.[0] || ''"></p>
                </div>

                <div class="flex flex-col gap-3 border-t border-gray-200 px-5 py-4 dark:border-gray-800 sm:flex-row sm:justify-end">
                    <button
                        type="button"
                        data-modal-cancel
                        @click="closeAccountDeleteModal"
                        :disabled="deletingAccount"
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/5 sm:w-auto">
                        <x-menu.icon name="x" class="h-4 w-4" />
                        {{ __('profile.cancel') }}
                    </button>

                    <button
                        x-show="accountDeleteUsesGoogle()"
                        style="display:none;"
                        type="button"
                        @click="confirmAccountDeletionWithGoogle"
                        :disabled="!canConfirmAccountDeletionWithGoogle()"
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-semibold text-white transition hover:bg-error-600 disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto">
                        <x-menu.icon name="authentication" class="h-4 w-4" />
                        {{ __('profile.account_delete_google_action') }}
                    </button>

                    <button
                        x-show="accountDeleteUsesPassword()"
                        style="display:none;"
                        type="submit"
                        :disabled="!canDeleteAccount()"
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-semibold text-white transition hover:bg-error-600 disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto">
                        <x-menu.icon name="trash-can" class="h-4 w-4" />
                        <span x-text="deletingAccount ? (@js(__('profile.account_delete_confirm_submit')) + '...') : @js(__('profile.account_delete_confirm_submit'))"></span>
                    </button>
                </div>
                </form>
            </div>
        </div>
    </div>

    <div
        x-data="uiModal({ close() { closeDetailsModal() } })"
        x-effect="sync(detailsModalOpen)"
        x-show="detailsModalOpen"
        style="display: none;"
        @keydown.tab="trapFocus($event)"
        class="fixed inset-0 z-[100120] flex items-start justify-center overflow-y-auto bg-gray-950/55 px-4 pb-6 pt-[calc(var(--app-header-offset)+0.75rem)] backdrop-blur-sm print:hidden xl:items-center xl:py-6">
        <div
            x-ref="dialog"
            role="dialog"
            aria-modal="true"
            aria-labelledby="profile-details-modal-title"
            aria-describedby="profile-details-modal-description"
            tabindex="-1"
            class="flex max-h-[min(calc(100dvh_-_var(--app-header-offset,0px)_-_var(--app-bottom-nav-height,0px)_-_1rem),42rem)] w-full max-w-3xl flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xl outline-none dark:border-gray-800 dark:bg-gray-900 xl:max-h-[90vh]">
            <div class="flex items-start justify-between gap-4 border-b border-gray-200 px-5 py-4 dark:border-gray-800">
                <div class="min-w-0">
                    <div class="min-w-0">
                        <h3 id="profile-details-modal-title" class="text-base font-semibold text-gray-800 dark:text-white/90">
                            {{ __('profile.details_modal_title') }}
                        </h3>
                        <p id="profile-details-modal-description" class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            {{ __('profile.details_modal_text') }}
                        </p>
                    </div>
                </div>

                <button
                    type="button"
                    @click="closeDetailsModal"
                    aria-label="{{ __('navigation.close') }}"
                    class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-gray-200 text-gray-600 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                    <x-menu.icon name="x" class="h-5 w-5" />
                </button>
            </div>

            <div class="profile-details-modal-body overflow-y-auto px-5 py-5">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="space-y-2">
                        <label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="user-profile" class="h-4 w-4 text-brand-500" />
                            <span>{{ __('profile.full_name') }}<span class="text-error-500">*</span></span>
                        </label>
                        <input
                            type="text"
                            x-model="form.name"
                            @input="onNameInput"
                            @blur="onNameBlur"
                            maxlength="120"
                            autocomplete="name"
                            :aria-invalid="detailsErrors.name ? 'true' : 'false'"
                            aria-describedby="profile-name-error"
                            :class="detailsErrors.name ? 'border-red-300 focus:border-red-500 dark:border-red-500/60' : 'border-gray-300 focus:border-brand-500 dark:border-gray-700'"
                            class="h-11 w-full rounded-xl border bg-transparent px-4 text-sm text-gray-800 outline-none transition dark:text-white/90" />
                        <p id="profile-name-error" aria-live="polite" class="text-xs text-red-600" x-text="detailsErrors.name?.[0] || ''"></p>
                    </div>

                    <div class="space-y-2">
                        <label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="authentication" class="h-4 w-4 text-brand-500" />
                            <span>{{ __('profile.username') }}<span class="text-error-500">*</span></span>
                        </label>
                        <input
                            x-ref="usernameInput"
                            type="text"
                            x-model="form.username"
                            @input="onUsernameInput"
                            @blur="onUsernameBlur"
                            minlength="{{ \App\Services\Auth\UsernameService::MIN_LENGTH }}"
                            maxlength="{{ \App\Services\Auth\UsernameService::MAX_LENGTH }}"
                            autocapitalize="off"
                            autocomplete="username"
                            spellcheck="false"
                            :aria-invalid="(detailsErrors.username || usernameHasBlockingState()) ? 'true' : 'false'"
                            aria-describedby="profile-username-error"
                            :class="usernameInputClass()"
                            class="h-11 w-full rounded-xl border bg-transparent px-4 text-sm text-gray-800 outline-none transition dark:text-white/90" />
                        <div x-show="!detailsErrors.username && usernameStatusText()" x-cloak class="flex min-h-5 items-center gap-2 text-xs" :class="usernameStatusClass()">
                            <span x-show="usernameAvailabilityState === 'checking'" x-cloak class="inline-flex h-3.5 w-3.5 animate-spin rounded-full border-2 border-current border-t-transparent"></span>
                            <x-menu.icon x-show="usernameAvailabilityState === 'available'" x-cloak name="check" class="h-3.5 w-3.5" />
                            <x-menu.icon x-show="['taken', 'reserved', 'error'].includes(usernameAvailabilityState)" x-cloak name="x" class="h-3.5 w-3.5" />
                            <span x-text="usernameStatusText()"></span>
                        </div>
                        <div x-show="usernameSuggestionsVisible()" x-cloak class="flex flex-wrap items-center gap-2 text-xs text-green-700 dark:text-green-300">
                            <span class="font-medium" x-text="messages.usernameSuggestions"></span>
                            <template x-for="suggestion in usernameAvailabilitySuggestions" :key="suggestion">
                                <button
                                    type="button"
                                    @click="applyUsernameSuggestion(suggestion)"
                                    :aria-label="replacePlaceholder(messages.usernameUseSuggestion, '__username__', suggestion)"
                                    class="inline-flex min-h-8 items-center justify-center rounded-full border border-green-200 bg-green-50 px-3 py-1.5 font-semibold text-green-700 transition hover:border-green-300 hover:bg-green-100 focus:outline-none focus:ring-2 focus:ring-brand-500/20 dark:border-green-500/30 dark:bg-green-500/10 dark:text-green-200 dark:hover:bg-green-500/15">
                                    <span x-text="suggestion"></span>
                                </button>
                            </template>
                        </div>
                        <p id="profile-username-error" aria-live="polite" class="text-xs text-red-600" x-text="detailsErrors.username?.[0] || ''"></p>
                    </div>

                    <div class="space-y-2 sm:col-span-2">
                        <label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="home" class="h-4 w-4 text-brand-500" />
                            {{ __('profile.country') }}
                        </label>
                        <div class="space-y-4 rounded-2xl border border-gray-200 p-4 dark:border-gray-700">
                            <div class="rounded-2xl border border-gray-200 bg-gray-50/80 p-3 dark:border-gray-700 dark:bg-white/[0.03]">
                                <template x-if="selectedCountry()">
                                    <div class="flex flex-wrap items-center gap-3">
                                        <span class="inline-flex h-12 w-12 items-center justify-center overflow-hidden rounded-full bg-white ring-1 ring-gray-200 dark:bg-white/[0.08] dark:ring-white/10">
                                            <img
                                                data-profile-country-flag
                                                x-bind:src="selectedCountry().flagUrl || ''"
                                                alt=""
                                                aria-hidden="true"
                                                loading="lazy"
                                                decoding="async"
                                                class="h-8 w-8 rounded-sm object-cover"
                                                x-on:error="$el.classList.add('hidden'); $el.nextElementSibling?.classList.remove('hidden')"
                                            />
                                            <span class="hidden text-[11px] font-semibold uppercase tracking-[0.14em]" x-text="selectedCountry().code"></span>
                                        </span>
                                        <span class="min-w-0 flex-1">
                                            <span class="block text-sm font-semibold text-gray-800 dark:text-white/90" x-text="selectedCountry().name"></span>
                                            <span class="mt-1 block text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400" x-text="selectedCountry().code"></span>
                                        </span>
                                    </div>
                                </template>

                                <template x-if="!selectedCountry()">
                                    <span class="block text-sm text-gray-500 dark:text-gray-400">
                                        {{ __('profile.country_not_selected') }}
                                    </span>
                                </template>
                            </div>

                            <div class="grid gap-3 lg:grid-cols-[minmax(0,1fr)_minmax(220px,260px)]">
                                <div class="space-y-2">
                                    <div class="relative">
                                        <x-menu.icon name="home" class="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-brand-500" />
                                        <input
                                            x-ref="countrySearch"
                                            type="search"
                                            x-model.trim="countrySearch"
                                            placeholder="{{ __('profile.country_search_placeholder') }}"
                                            aria-label="{{ __('profile.country_placeholder') }}"
                                            class="country-flag-text h-11 w-full rounded-xl border border-gray-300 bg-transparent px-11 text-sm text-gray-800 outline-none transition focus:border-brand-500 dark:border-gray-700 dark:text-white/90" />
                                    </div>

                                    <div
                                        class="grid gap-2 sm:grid-cols-2"
                                        x-show="countrySearch.length > 0"
                                        style="display: none;">
                                        <template x-for="country in filteredCountries()" :key="country.id">
                                            <button
                                                type="button"
                                                @click="selectCountry(country)"
                                                class="inline-flex min-h-10 items-center gap-2 rounded-xl border px-3 py-2 text-left text-sm font-medium transition"
                                                :class="String(country.id) === String(form.countryId || '')
                                                    ? 'border-brand-200 bg-brand-50 text-brand-700 dark:border-brand-500/30 dark:bg-brand-500/10 dark:text-brand-200'
                                                    : 'border-gray-200 text-gray-700 hover:border-brand-300 hover:bg-brand-50 dark:border-gray-700 dark:text-gray-200 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10'">
                                                <span class="inline-flex h-7 w-7 items-center justify-center overflow-hidden rounded-full bg-white ring-1 ring-gray-200 dark:bg-white/[0.08] dark:ring-white/10">
                                                    <img
                                                        data-profile-country-option-flag
                                                        x-bind:src="country.flagUrl || ''"
                                                        alt=""
                                                        aria-hidden="true"
                                                        loading="lazy"
                                                        decoding="async"
                                                        class="h-5 w-5 rounded-sm object-cover"
                                                        x-on:error="$el.classList.add('hidden'); $el.nextElementSibling?.classList.remove('hidden')"
                                                    />
                                                    <span class="hidden text-[10px] font-semibold uppercase tracking-[0.14em]" x-text="country.code"></span>
                                                </span>
                                                <span class="min-w-0 flex-1 truncate" x-text="country.name"></span>
                                                <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400" x-text="country.code"></span>
                                            </button>
                                        </template>

                                        <p
                                            x-show="filteredCountries().length === 0"
                                            style="display: none;"
                                            class="text-sm text-gray-500 dark:text-gray-400 sm:col-span-2">
                                            {{ __('profile.country_search_empty') }}
                                        </p>
                                    </div>
                                </div>

                                <div class="space-y-2">
                                    <input type="hidden" name="country_id" x-bind:value="form.countryId">
                                    <div class="relative" x-on:click.outside="countrySelectOpen = false">
                                        <button
                                            type="button"
                                            x-on:click="toggleCountrySelect()"
                                            x-on:keydown.escape.prevent.stop="countrySelectOpen = false"
                                            x-bind:aria-expanded="countrySelectOpen.toString()"
                                            aria-haspopup="listbox"
                                            class="flex min-h-11 w-full items-center gap-2 rounded-xl border border-gray-300 bg-transparent px-3 py-2 pr-10 text-left text-sm text-gray-800 outline-none transition focus:border-brand-500 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:text-white/90">
                                            <template x-if="selectedCountry()">
                                                <span class="flex min-w-0 flex-1 items-center gap-2">
                                                    <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center overflow-hidden rounded-full bg-white ring-1 ring-gray-200 dark:bg-white/[0.08] dark:ring-white/10">
                                                        <img
                                                            data-profile-country-select-flag
                                                            x-bind:src="selectedCountry().flagUrl || ''"
                                                            alt=""
                                                            aria-hidden="true"
                                                            loading="lazy"
                                                            decoding="async"
                                                            class="h-5 w-5 rounded-sm object-cover"
                                                            x-on:error="$el.classList.add('hidden'); $el.nextElementSibling?.classList.remove('hidden')"
                                                        />
                                                        <span class="hidden text-[10px] font-semibold uppercase tracking-[0.14em]" x-text="selectedCountry().code"></span>
                                                    </span>
                                                    <span class="min-w-0 flex-1 truncate">
                                                        <span x-text="selectedCountry().code"></span>
                                                        <span aria-hidden="true"> - </span>
                                                        <span x-text="selectedCountry().name"></span>
                                                    </span>
                                                </span>
                                            </template>
                                            <template x-if="!selectedCountry()">
                                                <span class="min-w-0 flex-1 truncate text-gray-500 dark:text-gray-400">{{ __('profile.country_placeholder') }}</span>
                                            </template>
                                        </button>
                                        <x-menu.icon name="chevron-down" class="pointer-events-none absolute right-4 top-5 h-4 w-4 -translate-y-1/2 text-gray-400" />
                                        <div
                                            x-show="countrySelectOpen"
                                            x-cloak
                                            x-transition.opacity
                                            role="listbox"
                                            class="absolute inset-x-0 top-full z-40 mt-2 max-h-72 overflow-y-auto rounded-xl border border-gray-200 bg-white p-1.5 shadow-theme-xl dark:border-gray-700 dark:bg-gray-900">
                                            <button
                                                type="button"
                                                role="option"
                                                x-on:click="clearCountry()"
                                                x-bind:aria-selected="String(form.countryId || '') === ''"
                                                class="flex min-h-10 w-full items-center gap-2 rounded-lg px-2.5 py-2 text-left text-sm font-medium text-gray-600 transition hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-white/[0.04]">
                                                <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-gray-100 text-gray-400 dark:bg-white/[0.06]">
                                                    <x-menu.icon name="home" class="h-4 w-4" aria-hidden="true" />
                                                </span>
                                                <span class="min-w-0 flex-1 truncate">{{ __('profile.country_placeholder') }}</span>
                                            </button>
                                            <template x-for="country in countrySelectOptions()" :key="country.id">
                                                <button
                                                    type="button"
                                                    role="option"
                                                    x-on:click="selectCountry(country)"
                                                    x-bind:aria-selected="String(country.id) === String(form.countryId || '')"
                                                    class="flex min-h-10 w-full items-center gap-2 rounded-lg px-2.5 py-2 text-left text-sm font-medium transition"
                                                    :class="String(country.id) === String(form.countryId || '')
                                                        ? 'bg-brand-50 text-brand-700 dark:bg-brand-500/10 dark:text-brand-200'
                                                        : 'text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]'">
                                                    <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center overflow-hidden rounded-full bg-white ring-1 ring-gray-200 dark:bg-white/[0.08] dark:ring-white/10">
                                                        <img
                                                            data-profile-country-select-option-flag
                                                            x-bind:src="country.flagUrl || ''"
                                                            alt=""
                                                            aria-hidden="true"
                                                            loading="lazy"
                                                            decoding="async"
                                                            class="h-5 w-5 rounded-sm object-cover"
                                                            x-on:error="$el.classList.add('hidden'); $el.nextElementSibling?.classList.remove('hidden')"
                                                        />
                                                        <span class="hidden text-[10px] font-semibold uppercase tracking-[0.14em]" x-text="country.code"></span>
                                                    </span>
                                                    <span class="min-w-0 flex-1 truncate">
                                                        <span x-text="country.code"></span>
                                                        <span aria-hidden="true"> - </span>
                                                        <span x-text="country.name"></span>
                                                    </span>
                                                    <x-menu.icon name="check" class="h-4 w-4 shrink-0 text-brand-500" x-show="String(country.id) === String(form.countryId || '')" />
                                                </button>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <p aria-live="polite" class="text-xs text-red-600" x-text="detailsErrors.country_id?.[0] || ''"></p>
                    </div>
                </div>

                <div id="email-change" class="mt-6 scroll-mt-24 rounded-2xl border border-gray-200 p-4 dark:border-gray-700">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <h4 class="inline-flex items-center gap-2 text-sm font-semibold text-gray-800 dark:text-white/90">
                                <x-menu.icon name="mail" class="h-4 w-4 text-brand-500" />
                                {{ __('profile.email_change') }}
                            </h4>
                            <p
                                x-show="showEmailRequestForm() && !hasPendingEmail()"
                                style="display: none;"
                                class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                {{ __('profile.email_change_note') }}
                            </p>
                            <p
                                x-show="showEmailVerifyForm()"
                                style="display: none;"
                                class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                {{ __('profile.pending_email_help') }}
                            </p>
                        </div>

                        <span
                            class="inline-flex min-h-9 max-w-full items-center rounded-full border border-gray-200 px-3 py-1 text-xs font-medium text-gray-600 break-all dark:border-gray-700 dark:text-gray-300 sm:max-w-[18rem]"
                            x-text="profile.email || @js(__('profile.not_provided'))">
                        </span>
                    </div>

                    <div
                        class="mt-4 grid gap-4 md:grid-cols-[minmax(0,1fr)_minmax(170px,auto)] md:items-start"
                        x-show="showEmailRequestForm()"
                        style="display: none;">
                        <div class="space-y-2">
                            <label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <x-menu.icon name="mail" class="h-4 w-4 text-brand-500" />
                                <span>{{ __('profile.new_email') }}<span class="text-error-500">*</span></span>
                            </label>
                            <input
                                x-ref="newEmailInput"
                                type="email"
                                x-model="form.newEmail"
                                @input="onEmailInput"
                                @blur="onEmailInput"
                                :disabled="sendingEmailCode"
                                maxlength="191"
                                autocomplete="email"
                                placeholder="{{ __('profile.new_email_placeholder') }}"
                                :aria-invalid="emailErrors.email ? 'true' : 'false'"
                                aria-describedby="profile-email-error"
                                :class="emailErrors.email ? 'border-red-300 focus:border-red-500 dark:border-red-500/60' : 'border-gray-300 focus:border-brand-500 dark:border-gray-700'"
                                class="h-11 w-full rounded-xl border bg-transparent px-4 text-sm text-gray-800 outline-none transition disabled:cursor-not-allowed disabled:opacity-60 dark:text-white/90" />
                            <p id="profile-email-error" aria-live="polite" class="text-xs text-red-600" x-text="emailErrors.email?.[0] || ''"></p>
                        </div>

                        <div class="space-y-2 md:min-w-[170px]">
                            <span aria-hidden="true" class="hidden min-h-5 items-center text-sm font-medium leading-5 text-transparent md:inline-flex">
                                {{ __('profile.new_email') }}
                            </span>
                            <div class="grid gap-2">
                                <button
                                    type="button"
                                    @click="requestEmailChange"
                                    :disabled="!canRequestEmailCode()"
                                    class="inline-flex h-11 min-h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 text-sm font-medium leading-none whitespace-nowrap text-gray-700 transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/5 md:min-w-[170px]">
                                    <x-menu.icon name="telegram" class="h-4 w-4" />
                                    <span x-text="sendingEmailCode ? (emailRequestButtonLabel() + '...') : emailRequestButtonLabel()"></span>
                                </button>

                                <button
                                    type="button"
                                    x-show="hasPendingEmail()"
                                    style="display: none;"
                                    @click="cancelEmailChangeEditor"
                                    class="inline-flex h-11 min-h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 text-sm font-medium leading-none whitespace-nowrap text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/5 md:min-w-[170px]">
                                    <x-menu.icon name="chevron-left" class="h-4 w-4" />
                                    {{ __('profile.cancel') }}
                                </button>
                            </div>
                        </div>
                    </div>

                    @if (($emailCannotReceiveMail ?? false) === true)
                        <div class="mt-3 flex flex-wrap items-center gap-2 rounded-xl border border-error-200 bg-error-50 px-3 py-2 text-sm text-error-700 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-200" role="alert">
                            <x-menu.icon name="mail" class="h-4 w-4 shrink-0" aria-hidden="true" />
                            <span>{{ __('auth.messages.email_cannot_receive_mail') }}</span>
                        </div>
                    @endif

                    <div
                        class="mt-3 rounded-xl border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-600 dark:border-gray-700 dark:bg-gray-800/70 dark:text-gray-300"
                        x-show="emailCooldownActive()"
                        style="display: none;">
                        <span x-text="replaceDays(@js(__('profile.email_change_wait', ['days' => '__days__'])), profile.emailChange.remainingDays)"></span>
                    </div>

                    <div
                        class="mt-3 rounded-xl border border-warning-200 bg-warning-50 px-3 py-2 text-sm text-warning-800 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-100"
                        x-show="emailRequestThrottleActive() && emailRetryMessage"
                        style="display: none;"
                        x-text="emailRetryMessage">
                    </div>

                    <div
                        class="mt-3 rounded-xl border border-brand-200 bg-brand-50 px-3 py-2 text-sm text-brand-700 dark:border-brand-500/30 dark:bg-brand-500/10 dark:text-brand-200"
                        x-show="profile.emailChange.pendingEmail"
                        style="display: none;">
                        <span class="font-medium">{{ __('profile.pending_email') }}:</span>
                        <span x-text="profile.emailChange.pendingEmail"></span>
                    </div>

                    <div
                        class="mt-4 grid gap-4 md:grid-cols-[minmax(0,1fr)_minmax(170px,auto)] md:items-start"
                        x-show="showEmailVerifyForm()"
                        style="display: none;">
                        <div class="space-y-2">
                            <label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <x-menu.icon name="shield-check" class="h-4 w-4 text-brand-500" />
                                <span>{{ __('profile.verification_code') }}<span class="text-error-500">*</span></span>
                            </label>
                            <input
                                type="text"
                                inputmode="numeric"
                                maxlength="6"
                                autocomplete="one-time-code"
                                x-model="form.emailCode"
                                @input="onEmailCodeInput"
                                @blur="onEmailCodeInput"
                                :aria-invalid="codeErrors.code ? 'true' : 'false'"
                                aria-describedby="profile-code-error"
                                :class="codeErrors.code ? 'border-red-300 focus:border-red-500 dark:border-red-500/60' : 'border-gray-300 focus:border-brand-500 dark:border-gray-700'"
                                class="h-11 w-full rounded-xl border bg-transparent px-4 text-sm text-gray-800 outline-none transition dark:text-white/90" />
                            <p id="profile-code-error" aria-live="polite" class="text-xs text-red-600" x-text="codeErrors.code?.[0] || ''"></p>
                        </div>

                        <div class="space-y-2 md:min-w-[170px]">
                            <span aria-hidden="true" class="hidden min-h-5 items-center text-sm font-medium leading-5 text-transparent md:inline-flex">
                                {{ __('profile.verification_code') }}
                            </span>
                            <button
                                type="button"
                                @click="verifyEmailChange"
                                :disabled="!canVerifyEmailCode()"
                                class="inline-flex h-11 min-h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium leading-none whitespace-nowrap text-white transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-60 md:min-w-[170px]">
                                <x-menu.icon name="check" class="h-4 w-4" />
                                <span x-text="verifyingEmailCode ? (@js(__('auth.verify')) + '...') : @js(__('auth.verify'))"></span>
                            </button>
                        </div>
                    </div>

                    <div
                        class="mt-4 grid gap-3 md:grid-cols-2"
                        x-show="showEmailVerifyForm()"
                        style="display: none;">
                        <button
                            type="button"
                            @click="resendEmailCode"
                            :disabled="sendingEmailCode || !canRequestEmailChange()"
                            class="inline-flex h-11 min-h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 text-sm font-medium leading-none text-gray-700 transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/5">
                            <x-menu.icon name="telegram" class="h-4 w-4" />
                            <span x-text="sendingEmailCode ? (messages.resendCode + '...') : messages.resendCode"></span>
                        </button>

                        <button
                            type="button"
                            @click="openEmailChangeEditor"
                            :disabled="emailRequestThrottleActive()"
                            class="inline-flex h-11 min-h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 text-sm font-medium leading-none text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/5">
                            <x-menu.icon name="edit" class="h-4 w-4" />
                            {{ __('profile.email_change') }}
                        </button>
                    </div>

                    <div
                        class="mt-3 rounded-xl border border-warning-200 bg-warning-50 px-3 py-2 text-sm text-warning-800 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-100"
                        x-show="codeVerifyThrottleActive() && codeRetryMessage"
                        style="display: none;"
                        x-text="codeRetryMessage">
                    </div>
                </div>
            </div>

            <div class="profile-details-modal-actions flex flex-col gap-3 border-t border-gray-200 px-5 py-4 dark:border-gray-800 sm:flex-row sm:justify-end">
                <button
                    type="button"
                    @click="closeDetailsModal"
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/5 sm:w-auto">
                    <x-menu.icon name="x" class="h-4 w-4" />
                    {{ __('profile.cancel') }}
                </button>

                <button
                    type="button"
                    @click="saveDetails"
                    :disabled="!canSaveDetails()"
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto">
                    <x-menu.icon name="check" class="h-4 w-4" />
                    <span x-text="savingDetails ? (@js(__('profile.save_changes')) + '...') : @js(__('profile.save_changes'))"></span>
                </button>
            </div>
        </div>
    </div>
</div>
</div>
@endsection
