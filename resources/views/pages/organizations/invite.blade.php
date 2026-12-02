@extends('layouts.app')

@php
    use App\Support\Localization;
@endphp

@section('content')
    <div class="dashboard-page">
        <section class="overflow-hidden rounded-[10px] border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            <div class="border-b border-gray-100 px-5 py-5 dark:border-gray-800 sm:px-6">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="users" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('organization.invite.title') }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">
                        {{ __('organization.invite.description', ['organization' => $invite->organization?->name ?: __('organization.invite.unknown_organization')]) }}
                    </p>
                </div>
            </div>

            <div class="px-5 py-6 sm:px-6">
                @if ($errors->any())
                    <div role="alert" class="mb-5 flex items-start gap-3 rounded-2xl border border-error-200 bg-error-50 p-4 text-sm text-error-700 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-200">
                        <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                        <ul class="min-w-0 space-y-1">
                            @foreach ($errors->all() as $message)
                                <li>{{ $message }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @unless ($emailMatches)
                    <div class="mb-5 flex items-start gap-3 rounded-2xl border border-warning-200 bg-warning-50 p-4 text-sm text-warning-700 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200">
                        <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                        <span class="min-w-0">{{ __('organization.invite.email_mismatch', ['email' => $invite->email]) }}</span>
                    </div>
                @endunless

                <dl class="grid gap-3 rounded-2xl border border-gray-200 bg-gray-50/60 p-4 text-sm sm:grid-cols-3 dark:border-gray-800 dark:bg-white/[0.03]">
                    <div class="min-w-0">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('organization.invite.organization') }}</dt>
                        <dd class="mt-0.5 truncate font-semibold text-gray-900 dark:text-white">{{ $invite->organization?->name ?: __('organization.invite.unknown_organization') }}</dd>
                    </div>
                    <div class="min-w-0">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('organization.invite.role') }}</dt>
                        <dd class="mt-0.5 truncate font-semibold text-gray-900 dark:text-white">{{ __('organization.roles.'.$invite->role->value) }}</dd>
                    </div>
                    <div class="min-w-0">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('organization.invite.expires') }}</dt>
                        <dd class="mt-0.5 truncate font-semibold text-gray-900 dark:text-white">{{ $invite->expires_at->format('d.m.Y') }}</dd>
                    </div>
                </dl>

                <p class="mt-4 flex items-start gap-2 text-sm leading-6 text-gray-500 dark:text-gray-400">
                    <x-menu.icon name="info" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                    <span>{{ __('organization.invite.seat_note') }}</span>
                </p>

                <div class="mt-6 flex flex-col gap-3 border-t border-gray-100 pt-5 sm:flex-row sm:justify-end dark:border-gray-800">
                    <a href="{{ Localization::path('/dashboard') }}"
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 px-5 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 sm:w-auto dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/[0.06]">
                        <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
                        {{ __('organization.invite.decline') }}
                    </a>

                    @if ($emailMatches)
                        <form method="POST" action="{{ Localization::path('/organizations/join/'.$token) }}" class="w-full sm:w-auto">
                            @csrf
                            <button type="submit"
                                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-6 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600 sm:w-auto">
                                <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                                {{ __('organization.invite.accept') }}
                            </button>
                        </form>
                    @endif
                </div>
            </div>
        </section>
    </div>
@endsection
