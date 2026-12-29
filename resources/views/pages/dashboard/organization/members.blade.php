@extends('layouts.app')

@php
    use App\Enums\SeatStatus;
    use App\Support\Localization;

    $impersonating = app(\App\Services\Auth\AdminImpersonationService::class)->isActive(request());
    $blockedHint = __('common.impersonation.blocked_hint');

    $seatPills = [
        SeatStatus::Active->value => ['icon' => 'check', 'classes' => 'bg-success-50 text-success-700 ring-success-100 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-500/20'],
        SeatStatus::PendingPersonalExpiry->value => ['icon' => 'clock', 'classes' => 'bg-warning-50 text-warning-700 ring-warning-100 dark:bg-warning-500/10 dark:text-warning-300 dark:ring-warning-500/20'],
        SeatStatus::Suspended->value => ['icon' => 'pause', 'classes' => 'bg-orange-50 text-orange-700 ring-orange-100 dark:bg-orange-500/10 dark:text-orange-300 dark:ring-orange-500/20'],
        SeatStatus::Removed->value => ['icon' => 'user-minus', 'classes' => 'bg-gray-100 text-gray-600 ring-gray-200 dark:bg-white/5 dark:text-gray-300 dark:ring-gray-700'],
    ];

    $noFreeSeat = $licence?->isUsable() === true && $seatSummary['available'] < 1;
    $ownsSchool = (int) $organization->owner_user_id === (int) $member->user_id;
    $billingUrl = Localization::path('/dashboard/organization/billing').'?organization='.$organization->uuid;

    $actionBase = 'inline-flex h-10 items-center gap-1.5 rounded-lg border px-3 text-xs font-semibold transition disabled:cursor-not-allowed disabled:opacity-60';
    $actionWarning = 'border-warning-200 bg-warning-50 text-warning-700 hover:bg-warning-100 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200 dark:hover:bg-warning-500/20';
    $actionSuccess = 'border-success-200 bg-success-50 text-success-700 hover:bg-success-100 dark:border-success-500/30 dark:bg-success-500/10 dark:text-success-200 dark:hover:bg-success-500/20';
    $actionError = 'border-error-200 bg-error-50 text-error-600 hover:bg-error-100 dark:border-error-500/40 dark:bg-error-500/10 dark:text-error-300 dark:hover:bg-error-500/20';
    $actionNeutral = 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/[0.06]';

    $memberRows = $members->map(static function ($row) use ($member, $noFreeSeat): array {
        $status = SeatStatus::normalize($row->seat_status);
        $awaitsResume = $row->awaitsResume();
        $shownStatus = $awaitsResume ? SeatStatus::Suspended : $status;
        $isOwner = $row->role->value === 'owner';
        $outranks = $row->role->value !== 'admin' || $member->role->value === 'owner';
        $name = trim((string) $row->user?->name) ?: __('organization.console.members.deleted_user');
        $email = trim((string) $row->user?->email);

        return [
            'name' => $name,
            'is_verified' => (bool) ($row->user?->is_verified ?? false),
            'email' => $email,
            'role_label' => __('organization.roles.'.$row->role->value),
            'status_value' => $shownStatus->value,
            'status_label' => __($shownStatus->labelKey()),
            'joined' => $row->seat_activated_at?->format('d.m.Y'),
            'last_login' => $row->user?->last_login_at,
            'update_url' => Localization::path('/dashboard/organization/members/'.$row->id),
            'can_suspend' => ! $isOwner && $outranks && $status === SeatStatus::Active,
            'can_resume' => $awaitsResume && ($isOwner ? $row->user_id === $member->user_id : $outranks),
            'can_remove' => ! $isOwner && ($shownStatus !== SeatStatus::Removed || $row->endedWithLicence())
                && ($outranks || ($row->user_id === $member->user_id && ! $awaitsResume)),
            'can_readd' => ! $isOwner && $status === SeatStatus::Removed && ! $awaitsResume && $email !== '' && ! $noFreeSeat,
            'show_pending_hint' => $status === SeatStatus::PendingPersonalExpiry,
            'muted' => $shownStatus === SeatStatus::Removed,
            'remove_description' => __('organization.console.members.remove_confirm_description', ['name' => $name]),
        ];
    });
@endphp

@section('content')
    <div
        class="dashboard-page"
        x-data="{
            removeOpen: false,
            removeAction: '',
            removeDescription: '',
            revokeOpen: false,
            revokeAction: '',
            revokeDescription: '',
            openRemove(action, description) {
                this.removeAction = action;
                this.removeDescription = description;
                this.removeOpen = true;
            },
            closeRemove() {
                this.removeOpen = false;
                this.removeAction = '';
                this.removeDescription = '';
            },
            openRevoke(action, description) {
                this.revokeAction = action;
                this.revokeDescription = description;
                this.revokeOpen = true;
            },
            closeRevoke() {
                this.revokeOpen = false;
                this.revokeAction = '';
                this.revokeDescription = '';
            },
            prefillInvite(email) {
                const field = document.getElementById('invite-emails');

                if (! field) {
                    return;
                }

                const current = field.value.trim();
                field.value = current === '' ? email : current + '\n' + email;
                field.dispatchEvent(new Event('input'));
                field.focus();
                field.scrollIntoView({ behavior: 'smooth', block: 'center' });
            },
        }"
    >
        <x-organization.console
            :organization="$organization"
            active="members"
            icon="users"
            :heading="__('organization.console.members.title')"
            :description="__('organization.console.members.description')"
            :can-manage="true"
        >
            @if ($impersonating)
                <div class="mb-5 flex items-start gap-3 rounded-2xl border border-warning-200 bg-warning-50 p-4 text-sm text-warning-700 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200">
                    <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                    <span class="min-w-0">{{ __('common.impersonation.blocked') }}</span>
                </div>
            @endif

            <x-organization.over-used :summary="$seatSummary" :billing-url="$billingUrl" />

            @if ($noFreeSeat || in_array(__('organization.errors.no_free_seat'), $errors->all(), true))
                @if (! in_array(__('organization.errors.no_free_seat'), $errors->all(), true))
                    <p class="mb-3 text-sm text-gray-600 dark:text-gray-300">{{ __('organization.errors.no_free_seat') }}</p>
                @endif

                <div class="mb-5 flex flex-wrap gap-2" data-seat-ways-out>
                    <a href="{{ $billingUrl }}" class="{{ $actionBase }} {{ $actionNeutral }}">
                        <x-menu.icon name="credit-card" class="h-4 w-4" aria-hidden="true" />
                        {{ __('organization.console.billing.add_seats') }}
                    </a>
                    @if ($pendingInvites->isNotEmpty())
                        <a href="#pending-invites" class="{{ $actionBase }} {{ $actionNeutral }}">
                            <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                            {{ __('organization.console.members.revoke_confirm_title') }}
                        </a>
                    @else
                        <a href="#members-list" class="{{ $actionBase }} {{ $actionNeutral }}">
                            <x-menu.icon name="user-minus" class="h-4 w-4" aria-hidden="true" />
                            {{ __('organization.console.members.free_teacher_seat') }}
                        </a>
                    @endif
                </div>
            @endif

            @if (! $noFreeSeat || $ownsSchool)
            <form method="POST" action="{{ Localization::path('/dashboard/organization/invites') }}" class="mb-6 rounded-2xl border border-gray-200 bg-gray-50/60 p-4 dark:border-gray-800 dark:bg-white/[0.03] sm:p-5" x-data>
                @csrf
                <input type="hidden" name="organization" value="{{ $organization->uuid }}" />
                <label for="invite-emails" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.console.members.invite') }}<span class="text-error-500">*</span></label>
                <textarea id="invite-emails" name="emails_raw" rows="3" placeholder="{{ __('organization.console.members.invite_placeholder') }}"
                    aria-describedby="invite-emails-hint"
                    x-on:input="$refs.list.innerHTML = ''; $el.value.split(/[\s,;]+/).filter(Boolean).forEach((value) => { const input = document.createElement('input'); input.type = 'hidden'; input.name = 'emails[]'; input.value = value; $refs.list.appendChild(input); })"
                    class="w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 focus:border-brand-500 focus:ring-2 focus:ring-brand-500/30 dark:border-gray-700 dark:bg-white/[0.03] dark:text-white">{{ old('emails_raw') }}</textarea>
                <span x-ref="list"></span>

                <p id="invite-emails-hint" class="mt-2 text-xs leading-5 text-gray-500 dark:text-gray-400">{{ __($noFreeSeat ? 'organization.console.members.invite_admin_only' : 'organization.console.members.invite_hint') }}</p>

                <div class="mt-3 flex flex-wrap items-center gap-3">
                    <select name="role" class="h-11 rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-900 dark:border-gray-700 dark:bg-white/[0.03] dark:text-white">
                        @unless ($noFreeSeat)
                            <option value="teacher" @selected(old('role', 'teacher') === 'teacher')>{{ __('organization.roles.teacher') }}</option>
                        @endunless
                        <option value="admin" @selected(old('role') === 'admin')>{{ __('organization.roles.admin') }}</option>
                    </select>

                    <button type="submit"
                        @disabled($impersonating)
                        @if ($impersonating) aria-disabled="true" title="{{ $blockedHint }}" @endif
                        class="inline-flex h-11 items-center gap-2 rounded-xl bg-brand-500 px-5 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-60">
                        <x-menu.icon name="mail" class="h-4 w-4" aria-hidden="true" />
                        {{ __('organization.console.members.invite') }}
                    </button>

                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                        <span>{{ __('organization.console.overview.seats', ['used' => $seatSummary['used'], 'paid' => $seatSummary['paid']]) }}</span>
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 font-semibold text-gray-600 dark:bg-white/[0.06] dark:text-gray-300">
                            <x-menu.icon name="users" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                            {{ __('organization.console.members.seats_left', ['count' => $seatSummary['available']]) }}
                        </span>
                        @if ($seatSummary['reserved'] > 0)
                            <span>{{ __('organization.console.members.seats_reserved', ['count' => $seatSummary['reserved']]) }}</span>
                        @endif
                    </div>
                </div>
            </form>
            @endif

            <div id="members-list" class="scroll-mt-24">
            @if ($memberRows->isEmpty())
                <div class="flex flex-col items-center gap-3 rounded-2xl border border-dashed border-gray-300 px-6 py-12 text-center dark:border-gray-700">
                    <span class="inline-flex h-14 w-14 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-white/[0.06] dark:text-gray-300">
                        <x-menu.icon name="users" class="h-7 w-7" aria-hidden="true" />
                    </span>
                    <h2 class="text-base font-semibold text-gray-900 dark:text-white">{{ __('organization.console.members.empty') }}</h2>
                    <p class="max-w-sm text-sm text-gray-500 dark:text-gray-400">{{ __('organization.console.members.empty_description') }}</p>
                </div>
            @else
                <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
                    <div class="hidden overflow-x-auto lg:block">
                        <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-800">
                            <thead class="bg-gray-50/80 dark:bg-gray-950/30">
                                <tr>
                                    <th scope="col" class="px-4 py-3.5 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('organization.console.members.name') }}</th>
                                    <th scope="col" class="px-4 py-3.5 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('organization.console.members.email') }}</th>
                                    <th scope="col" class="px-4 py-3.5 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('organization.console.members.role') }}</th>
                                    <th scope="col" class="px-4 py-3.5 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('organization.console.members.status') }}</th>
                                    <th scope="col" class="px-4 py-3.5 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('organization.console.members.joined') }}</th>
                                    <th scope="col" class="px-4 py-3.5 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('organization.console.members.last_login') }}</th>
                                    <th scope="col" class="px-4 py-3.5 text-right text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('organization.console.members.actions') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                @foreach ($memberRows as $row)
                                    @php $pill = $seatPills[$row['status_value']]; @endphp
                                    <tr @class([
                                        'align-top transition hover:bg-gray-50/70 dark:hover:bg-white/[0.03]',
                                        'opacity-70' => $row['muted'],
                                    ])>
                                        <td class="px-4 py-3.5">
                                            <div class="flex min-w-0 max-w-[14rem] items-center gap-1.5 truncate font-semibold text-gray-900 dark:text-white">
                                                <span class="truncate">{{ $row['name'] }}</span>
                                                @if ($row['is_verified'])
                                                    <x-verified-badge :verified="$row['is_verified']" size="xs" />
                                                @endif
                                            </div>
                                        </td>
                                        <td class="px-4 py-3.5">
                                            <div class="min-w-0 max-w-[16rem] truncate text-gray-600 dark:text-gray-300">{{ $row['email'] ?: '—' }}</div>
                                        </td>
                                        <td class="px-4 py-3.5 whitespace-nowrap text-gray-600 dark:text-gray-300">{{ $row['role_label'] }}</td>
                                        <td class="px-4 py-3.5 whitespace-nowrap">
                                            <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 {{ $pill['classes'] }}">
                                                <x-menu.icon :name="$pill['icon']" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                                {{ $row['status_label'] }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-3.5 whitespace-nowrap text-gray-500 dark:text-gray-400">{{ $row['joined'] ?: '—' }}</td>
                                        <td class="px-4 py-3.5 whitespace-nowrap">
                                            @if ($row['last_login'])
                                                <div class="text-sm font-medium text-gray-700 dark:text-gray-200">{{ $row['last_login']->format('d.m.Y') }}</div>
                                                <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $row['last_login']->format('H:i') }}</div>
                                            @else
                                                <span class="text-sm text-gray-500 dark:text-gray-400">{{ __('organization.console.members.never') }}</span>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3.5">
                                            <div class="flex flex-col items-end gap-2">
                                                <div class="flex flex-wrap justify-end gap-2">
                                                    @if ($row['can_suspend'])
                                                        <form method="POST" action="{{ $row['update_url'] }}">
                                                            @csrf
                                                            @method('PATCH')
                                                            <input type="hidden" name="seat_action" value="suspend" />
                                                            <button type="submit"
                                                                @disabled($impersonating)
                                                                @if ($impersonating) aria-disabled="true" title="{{ $blockedHint }}" @endif
                                                                class="{{ $actionBase }} {{ $actionWarning }}">
                                                                <x-menu.icon name="pause" class="h-4 w-4" aria-hidden="true" />
                                                                {{ __('organization.console.members.suspend') }}
                                                            </button>
                                                        </form>
                                                    @endif

                                                    @if ($row['can_resume'])
                                                        <form method="POST" action="{{ $row['update_url'] }}">
                                                            @csrf
                                                            @method('PATCH')
                                                            <input type="hidden" name="seat_action" value="resume" />
                                                            <button type="submit"
                                                                @disabled($impersonating)
                                                                @if ($impersonating) aria-disabled="true" title="{{ $blockedHint }}" @endif
                                                                class="{{ $actionBase }} {{ $actionSuccess }}">
                                                                <x-menu.icon name="play" class="h-4 w-4" aria-hidden="true" />
                                                                {{ __('organization.console.members.resume') }}
                                                            </button>
                                                        </form>
                                                    @endif

                                                    @if ($row['can_readd'])
                                                        <button type="button"
                                                            x-on:click="prefillInvite(@js($row['email']))"
                                                            @disabled($impersonating)
                                                            @if ($impersonating) aria-disabled="true" title="{{ $blockedHint }}" @endif
                                                            class="{{ $actionBase }} {{ $actionNeutral }}">
                                                            <x-menu.icon name="mail" class="h-4 w-4" aria-hidden="true" />
                                                            {{ __('organization.console.members.readd') }}
                                                        </button>
                                                    @endif

                                                    @if ($row['can_remove'])
                                                        <button type="button"
                                                            x-on:click="openRemove(@js($row['update_url']), @js($row['remove_description']))"
                                                            @disabled($impersonating)
                                                            @if ($impersonating) aria-disabled="true" title="{{ $blockedHint }}" @endif
                                                            class="{{ $actionBase }} {{ $actionError }}">
                                                            <x-menu.icon name="user-minus" class="h-4 w-4" aria-hidden="true" />
                                                            {{ __('organization.console.members.remove') }}
                                                        </button>
                                                    @endif
                                                </div>

                                                @if ($row['show_pending_hint'])
                                                    <p class="max-w-[18rem] text-right text-xs leading-5 text-gray-500 dark:text-gray-400">{{ __('organization.console.members.pending_seat_hint') }}</p>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="divide-y divide-gray-100 dark:divide-gray-800 lg:hidden">
                        @foreach ($memberRows as $row)
                            @php $pill = $seatPills[$row['status_value']]; @endphp
                            <article @class([
                                'px-4 py-4 sm:px-5',
                                'opacity-70' => $row['muted'],
                            ])>
                                <div class="min-w-0">
                                    <h3 class="flex items-center gap-1.5 truncate text-sm font-semibold text-gray-900 dark:text-white">
                                        <span class="truncate">{{ $row['name'] }}</span>
                                        @if ($row['is_verified'])
                                            <x-verified-badge :verified="$row['is_verified']" size="xs" />
                                        @endif
                                    </h3>
                                    <p class="mt-1 truncate text-sm text-gray-600 dark:text-gray-300">{{ $row['email'] ?: '—' }}</p>
                                </div>

                                <div class="mt-3 flex flex-wrap items-center gap-2">
                                    <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 {{ $pill['classes'] }}">
                                        <x-menu.icon :name="$pill['icon']" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                        {{ $row['status_label'] }}
                                    </span>
                                    <span class="inline-flex items-center rounded-full bg-gray-100 px-2.5 py-1 text-xs font-semibold text-gray-600 dark:bg-white/[0.06] dark:text-gray-300">{{ $row['role_label'] }}</span>
                                </div>

                                <dl class="mt-3 grid gap-1 text-xs text-gray-500 dark:text-gray-400 2xsm:grid-cols-2">
                                    <div class="flex items-center gap-1.5">
                                        <dt class="font-semibold">{{ __('organization.console.members.joined') }}:</dt>
                                        <dd>{{ $row['joined'] ?: '—' }}</dd>
                                    </div>
                                    <div class="flex items-center gap-1.5">
                                        <dt class="font-semibold">{{ __('organization.console.members.last_login') }}:</dt>
                                        <dd>{{ $row['last_login'] ? $row['last_login']->format('d.m.Y H:i') : __('organization.console.members.never') }}</dd>
                                    </div>
                                </dl>

                                @if ($row['show_pending_hint'])
                                    <p class="mt-3 text-xs leading-5 text-gray-500 dark:text-gray-400">{{ __('organization.console.members.pending_seat_hint') }}</p>
                                @endif

                                @if ($row['can_suspend'] || $row['can_resume'] || $row['can_remove'] || $row['can_readd'])
                                    <div class="mt-4 flex flex-wrap gap-2">
                                        @if ($row['can_suspend'])
                                            <form method="POST" action="{{ $row['update_url'] }}">
                                                @csrf
                                                @method('PATCH')
                                                <input type="hidden" name="seat_action" value="suspend" />
                                                <button type="submit"
                                                    @disabled($impersonating)
                                                    @if ($impersonating) aria-disabled="true" title="{{ $blockedHint }}" @endif
                                                    class="{{ $actionBase }} {{ $actionWarning }}">
                                                    <x-menu.icon name="pause" class="h-4 w-4" aria-hidden="true" />
                                                    {{ __('organization.console.members.suspend') }}
                                                </button>
                                            </form>
                                        @endif

                                        @if ($row['can_resume'])
                                            <form method="POST" action="{{ $row['update_url'] }}">
                                                @csrf
                                                @method('PATCH')
                                                <input type="hidden" name="seat_action" value="resume" />
                                                <button type="submit"
                                                    @disabled($impersonating)
                                                    @if ($impersonating) aria-disabled="true" title="{{ $blockedHint }}" @endif
                                                    class="{{ $actionBase }} {{ $actionSuccess }}">
                                                    <x-menu.icon name="play" class="h-4 w-4" aria-hidden="true" />
                                                    {{ __('organization.console.members.resume') }}
                                                </button>
                                            </form>
                                        @endif

                                        @if ($row['can_readd'])
                                            <button type="button"
                                                x-on:click="prefillInvite(@js($row['email']))"
                                                @disabled($impersonating)
                                                @if ($impersonating) aria-disabled="true" title="{{ $blockedHint }}" @endif
                                                class="{{ $actionBase }} {{ $actionNeutral }}">
                                                <x-menu.icon name="mail" class="h-4 w-4" aria-hidden="true" />
                                                {{ __('organization.console.members.readd') }}
                                            </button>
                                        @endif

                                        @if ($row['can_remove'])
                                            <button type="button"
                                                x-on:click="openRemove(@js($row['update_url']), @js($row['remove_description']))"
                                                @disabled($impersonating)
                                                @if ($impersonating) aria-disabled="true" title="{{ $blockedHint }}" @endif
                                                class="{{ $actionBase }} {{ $actionError }}">
                                                <x-menu.icon name="user-minus" class="h-4 w-4" aria-hidden="true" />
                                                {{ __('organization.console.members.remove') }}
                                            </button>
                                        @endif
                                    </div>
                                @endif
                            </article>
                        @endforeach
                    </div>
                </div>

                @if ($members->hasPages())
                    <div class="mt-4">
                        {{ $members->links() }}
                    </div>
                @endif
            @endif
            </div>

            <div class="mt-8 grid gap-6 lg:grid-cols-2">
                <div id="pending-invites" class="scroll-mt-24">
                    <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('organization.console.members.pending_invites') }}</h2>

                    @if ($pendingInvites->isEmpty())
                        <div class="mt-3 flex flex-col items-center gap-3 rounded-2xl border border-dashed border-gray-300 px-6 py-10 text-center dark:border-gray-700">
                            <span class="inline-flex h-14 w-14 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-white/[0.06] dark:text-gray-300">
                                <x-menu.icon name="mail" class="h-7 w-7" aria-hidden="true" />
                            </span>
                            <p class="max-w-sm text-sm text-gray-500 dark:text-gray-400">{{ __('organization.console.members.pending_invites_empty') }}</p>
                        </div>
                    @else
                        <ul class="mt-3 space-y-2">
                            @foreach ($pendingInvites as $invite)
                                <li class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 px-4 py-3 text-sm dark:border-gray-800">
                                    <span class="flex min-w-0 flex-1 flex-wrap items-center gap-2">
                                        <span class="min-w-0 flex-1 truncate text-gray-700 dark:text-gray-200">{{ $invite->email }}</span>
                                        @if ($invite->mail_blocked_at !== null)
                                            <span class="inline-flex shrink-0 items-center rounded-full bg-warning-50 px-2 py-0.5 text-[11px] font-medium text-warning-700 dark:bg-warning-500/15 dark:text-warning-300">{{ __('organization.console.members.invite_not_delivered') }}</span>
                                        @endif
                                    </span>
                                    <button type="button"
                                        x-on:click="openRevoke(@js(Localization::path('/dashboard/organization/invites/'.$invite->id)), @js(__('organization.console.members.revoke_confirm_description', ['email' => $invite->email])))"
                                        @disabled($impersonating)
                                        @if ($impersonating) aria-disabled="true" title="{{ $blockedHint }}" @endif
                                        class="{{ $actionBase }} {{ $actionError }} shrink-0">
                                        <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                                        {{ __('organization.console.members.revoke') }}
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>

                <div>
                    <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('organization.console.members.join_requests') }}</h2>

                    @if ($joinRequests->isEmpty())
                        <div class="mt-3 flex flex-col items-center gap-3 rounded-2xl border border-dashed border-gray-300 px-6 py-10 text-center dark:border-gray-700">
                            <span class="inline-flex h-14 w-14 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-white/[0.06] dark:text-gray-300">
                                <x-menu.icon name="users" class="h-7 w-7" aria-hidden="true" />
                            </span>
                            <p class="max-w-sm text-sm text-gray-500 dark:text-gray-400">{{ __('organization.console.members.join_requests_empty') }}</p>
                        </div>
                    @else
                        <ul class="mt-3 space-y-2">
                            @foreach ($joinRequests as $request)
                                <li class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 px-4 py-3 text-sm dark:border-gray-800">
                                    <div class="min-w-0 flex-1">
                                        <p class="flex items-center gap-1.5 truncate text-gray-700 dark:text-gray-200">
                                            <span class="truncate">{{ trim((string) $request->user?->name) ?: __('organization.console.members.deleted_user') }}</span>
                                            <x-verified-badge :user="$request->user" size="xs" />
                                        </p>
                                        @if ($request->user?->email)
                                            <p class="truncate text-xs text-gray-500 dark:text-gray-400">{{ $request->user->email }}</p>
                                        @endif
                                    </div>

                                    <div class="flex shrink-0 gap-2">
                                        <form method="POST" action="{{ Localization::path('/dashboard/organization/join-requests/'.$request->id.'/decide') }}">
                                            @csrf
                                            <input type="hidden" name="organization" value="{{ $organization->uuid }}" />
                                            <input type="hidden" name="version" value="{{ $request->updated_at?->getTimestamp() }}" />
                                            <input type="hidden" name="decision" value="approve" />
                                            <button type="submit"
                                                @disabled($impersonating)
                                                @if ($impersonating) aria-disabled="true" title="{{ $blockedHint }}" @endif
                                                class="{{ $actionBase }} {{ $actionSuccess }}">
                                                <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                                                {{ __('organization.console.members.approve') }}
                                            </button>
                                        </form>

                                        <form method="POST" action="{{ Localization::path('/dashboard/organization/join-requests/'.$request->id.'/decide') }}">
                                            @csrf
                                            <input type="hidden" name="organization" value="{{ $organization->uuid }}" />
                                            <input type="hidden" name="version" value="{{ $request->updated_at?->getTimestamp() }}" />
                                            <input type="hidden" name="decision" value="refuse" />
                                            <button type="submit"
                                                @disabled($impersonating)
                                                @if ($impersonating) aria-disabled="true" title="{{ $blockedHint }}" @endif
                                                class="{{ $actionBase }} {{ $actionError }}">
                                                <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                                                {{ __('organization.console.members.reject') }}
                                            </button>
                                        </form>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>
        </x-organization.console>

        <x-ui.confirm-modal
            open="removeOpen"
            cancel="closeRemove()"
            :title="__('organization.console.members.remove_confirm_title')"
            icon="user-minus"
            tone="danger"
            title-id="organization-member-remove-title"
        >
            <p class="text-sm leading-6 text-gray-500 dark:text-gray-400" x-text="removeDescription"></p>

            <x-slot:actions>
                <button
                    type="button"
                    data-modal-cancel
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/5"
                    x-on:click="closeRemove()"
                >
                    <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
                    {{ __('profile.cancel') }}
                </button>
                <form method="POST" x-bind:action="removeAction" class="w-full">
                    @csrf
                    @method('DELETE')
                    <button
                        type="submit"
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600"
                    >
                        <x-menu.icon name="user-minus" class="h-4 w-4" aria-hidden="true" />
                        {{ __('organization.console.members.remove_confirm_action') }}
                    </button>
                </form>
            </x-slot:actions>
        </x-ui.confirm-modal>

        <x-ui.confirm-modal
            open="revokeOpen"
            cancel="closeRevoke()"
            :title="__('organization.console.members.revoke_confirm_title')"
            icon="x"
            tone="danger"
            title-id="organization-invite-revoke-title"
        >
            <p class="text-sm leading-6 text-gray-500 dark:text-gray-400" x-text="revokeDescription"></p>

            <x-slot:actions>
                <button
                    type="button"
                    data-modal-cancel
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/5"
                    x-on:click="closeRevoke()"
                >
                    <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
                    {{ __('profile.cancel') }}
                </button>
                <form method="POST" x-bind:action="revokeAction" class="w-full">
                    @csrf
                    <input type="hidden" name="organization" value="{{ $organization->uuid }}" />
                    @method('DELETE')
                    <button
                        type="submit"
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600"
                    >
                        <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                        {{ __('organization.console.members.revoke_confirm_action') }}
                    </button>
                </form>
            </x-slot:actions>
        </x-ui.confirm-modal>
    </div>
@endsection
