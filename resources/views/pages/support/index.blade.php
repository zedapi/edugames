@extends('layouts.app')

@section('content')
    @php
        use App\Services\Support\SupportTicketService;

        $supportPresenter = app(SupportTicketService::class);

        $viewerId = (int) auth()->id();
        $ticketScope = static fn (\App\Models\SupportTicket $ticket): array => [
            'mine' => (int) $ticket->user_id === $viewerId,
            'assigned' => (int) $ticket->assigned_admin_id === $viewerId,
        ];
        $rowScopes = $tickets->getCollection()->map($ticketScope)->values()->all();

        $statusColor = static fn (string $status): string => match ($status) {
            \App\Models\SupportTicket::STATUS_ANSWERED, \App\Models\SupportTicket::STATUS_RESOLVED => 'bg-success-50 text-success-700 ring-success-100 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-500/20',
            \App\Models\SupportTicket::STATUS_WAITING_USER => 'bg-warning-50 text-warning-700 ring-warning-100 dark:bg-warning-500/10 dark:text-warning-300 dark:ring-warning-500/20',
            \App\Models\SupportTicket::STATUS_CLOSED, \App\Models\SupportTicket::STATUS_REJECTED => 'bg-gray-100 text-gray-600 ring-gray-200 dark:bg-white/5 dark:text-gray-300 dark:ring-gray-700',
            default => 'bg-brand-50 text-brand-700 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20',
        };
    @endphp

    @include('partials.form-feedback')

    <div
        class="dashboard-page"
        x-on:click.window="closeActionMenu()"
        x-on:scroll.window="closeActionMenu()"
        x-on:resize.window="closeActionMenu()"
        x-on:keydown.escape.window="closeActionMenu()"
        x-data="{
            activeScope: @js($scope),
            rows: @js($rowScopes),
            deleteModalOpen: false,
            deleteAction: '',
            deleteTitle: '',
            scopeMatches(isMine, isAssigned) {
                if (this.activeScope === 'mine') {
                    return Boolean(isMine);
                }

                if (this.activeScope === 'assigned') {
                    return Boolean(isAssigned);
                }

                return true;
            },
            visibleCount() {
                return this.rows.filter((row) => this.scopeMatches(row.mine, row.assigned)).length;
            },
            actionMenu: {
                open: false,
                x: 0,
                y: 0,
                item: null,
            },
            openDeleteModal(action, title) {
                this.deleteAction = action;
                this.deleteTitle = title;
                this.deleteModalOpen = true;
            },
            closeDeleteModal() {
                this.deleteModalOpen = false;
                this.deleteAction = '';
                this.deleteTitle = '';
            },
            toggleActionMenu(event, item) {
                const trigger = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;

                if (!trigger) {
                    return;
                }

                if (this.actionMenu.open && this.actionMenu.item?.id === item.id) {
                    this.closeActionMenu();
                    return;
                }

                this.actionMenu.open = true;
                this.actionMenu.item = item;
                this.$nextTick(() => this.positionActionMenu(trigger));
            },
            positionActionMenu(trigger) {
                const panel = this.$refs.actionMenu;

                if (!(trigger instanceof HTMLElement) || !(panel instanceof HTMLElement)) {
                    return;
                }

                const viewportPadding = window.innerWidth < 640 ? 8 : 12;
                const gap = 10;
                const triggerRect = trigger.getBoundingClientRect();
                const panelRect = panel.getBoundingClientRect();
                const panelWidth = Math.min(panelRect.width || 192, window.innerWidth - (viewportPadding * 2));
                const panelHeight = panelRect.height || 140;
                const left = Math.min(
                    Math.max(triggerRect.right - panelWidth, viewportPadding),
                    Math.max(viewportPadding, window.innerWidth - panelWidth - viewportPadding)
                );
                const spaceBelow = Math.max(0, window.innerHeight - triggerRect.bottom - gap - viewportPadding);
                const spaceAbove = Math.max(0, triggerRect.top - gap - viewportPadding);
                const openAbove = spaceBelow < panelHeight && spaceAbove > spaceBelow;
                const top = openAbove
                    ? Math.max(viewportPadding, triggerRect.top - panelHeight - gap)
                    : Math.min(triggerRect.bottom + gap, window.innerHeight - panelHeight - viewportPadding);

                this.actionMenu.x = left;
                this.actionMenu.y = top;
            },
            closeActionMenu() {
                this.actionMenu.open = false;
                this.actionMenu.x = 0;
                this.actionMenu.y = 0;
                this.actionMenu.item = null;
            },
        }"
    >
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                <div class="dashboard-header-bar">
                    <x-page-header
                        icon="support"
                        :title="__('support.page_title')"
                        :description="__('support.page_description')"
                    />

                    @if ($canViewAssigned)
                        <x-ui.tabs
                            :items="[
                                ['key' => 'all', 'label' => __('support.tabs.all'), 'icon' => 'support', 'count' => (int) ($scopeCounts['all'] ?? 0)],
                                ['key' => 'mine', 'label' => __('support.tabs.mine'), 'icon' => 'user-profile', 'count' => (int) ($scopeCounts['mine'] ?? 0)],
                                ['key' => 'assigned', 'label' => __('support.tabs.assigned'), 'icon' => 'shield-check', 'count' => (int) ($scopeCounts['assigned'] ?? 0)],
                            ]"
                            :aria-label="__('support.page_title')"
                            state="activeScope"
                            select="activeScope = :key"
                            :initial="$scope"
                            scroll
                        />
                    @endif

                    <div class="dashboard-page-actions">
                        <a
                            href="{{ \App\Support\Localization::path('/support/new') }}"
                            class="inline-flex items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600"
                        >
                            <x-menu.icon name="plus" class="h-4 w-4" />
                            {{ __('support.new_ticket') }}
                        </a>
                    </div>
                </div>
            </div>

                <div class="dashboard-surface-body pt-0">
                    <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
                        @if ($tickets->count() > 0)
                        <div x-show="visibleCount() > 0" class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($tickets as $ticket)
                                @php
                                    $participant = $ticket->participants->firstWhere('user_id', auth()->id());
                                    $isUnread = $ticket->last_message_at && (! $participant?->last_read_at || $ticket->last_message_at->gt($participant->last_read_at));
                                    $requesterName = $ticket->user?->name ?: __('support.unknown_sender');
                                    $createdAtLabel = $ticket->created_at?->format('d.m.Y') ?? '-';
                                    $ticketUrl = \App\Support\Localization::path('/support/'.$ticket->public_id);
                                    $canDeleteTicket = auth()->user()?->can('delete', $ticket) ?? false;
                                    ['mine' => $isMine, 'assigned' => $isAssigned] = $ticketScope($ticket);
                                @endphp
                                <article
                                    x-show="scopeMatches(@js($isMine), @js($isAssigned))"
                                    class="px-4 py-3 sm:px-5"
                                >
                                    <div class="flex items-start gap-3 sm:items-center">
                                    <span class="flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-full bg-gray-100 ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700">
                                        @if ($ticket->user)
                                            <img
                                                src="{{ \App\Support\UserProfileData::avatarThumbUrl($ticket->user) }}"
                                                alt=""
                                                class="h-full w-full object-cover"
                                            />
                                        @else
                                            <span class="text-xs font-semibold text-gray-500 dark:text-gray-300">{{ strtoupper(substr($requesterName, 0, 1)) }}</span>
                                        @endif
                                    </span>

                                    <div class="min-w-0 flex-1">
                                        <div class="flex min-w-0 items-center gap-2">
                                            @if ($isUnread)
                                                <span class="h-2 w-2 shrink-0 rounded-full bg-brand-500" aria-hidden="true"></span>
                                            @endif
                                            <a href="{{ $ticketUrl }}" class="truncate text-sm font-semibold text-gray-900 transition hover:text-brand-600 dark:text-white dark:hover:text-brand-300">
                                                {{ $ticket->subject }}
                                            </a>
                                        </div>
                                        <p class="mt-0.5 flex min-w-0 items-center gap-1.5 truncate text-xs text-gray-500 dark:text-gray-400">
                                            <span class="truncate">{{ $requesterName }}</span>
                                            @if ($ticket->user?->is_verified)
                                                <img src="{{ asset('images/icons/verified.svg') }}" alt="{{ __('profile.verified_user') }}" class="h-3.5 w-3.5 shrink-0" draggable="false" />
                                            @endif
                                            <span class="hidden shrink-0 sm:inline" aria-hidden="true">&middot;</span>
                                            <span class="hidden shrink-0 sm:inline">{{ $ticket->number ?: $ticket->public_id }}</span>
                                        </p>

                                    </div>

                                    <span class="hidden shrink-0 text-xs text-gray-500 dark:text-gray-400 sm:inline">{{ $createdAtLabel }}</span>

                                    <span class="hidden shrink-0 items-center rounded-full px-2.5 py-1 text-xs font-medium ring-1 sm:inline-flex {{ $statusColor($ticket->status) }}">
                                        {{ __('support.statuses.'.$ticket->status) }}
                                    </span>

                                    <button
                                        type="button"
                                        class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-gray-500 transition hover:bg-gray-100 hover:text-brand-600 dark:text-gray-300 dark:hover:bg-white/5"
                                        @click.stop="toggleActionMenu($event, {
                                            id: @js('mobile-'.$ticket->public_id),
                                            viewUrl: @js($ticketUrl),
                                            deleteUrl: @js($canDeleteTicket ? route('support.destroy', ['locale' => app()->getLocale(), 'ticket' => $ticket]) : null),
                                            title: @js($ticket->subject),
                                            canDelete: @js($canDeleteTicket),
                                        })"
                                        :aria-expanded="(actionMenu.open && actionMenu.item?.id === @js('mobile-'.$ticket->public_id)).toString()"
                                        aria-haspopup="menu"
                                        aria-label="{{ __('support.actions_column_title') }}"
                                        aria-controls="support-fixed-action-menu"
                                    >
                                        <x-menu.icon name="dots-horizontal" class="h-4 w-4" />
                                    </button>
                                    </div>

                                    {{-- A phone has no room for a status beside the subject, so the pill
                                         takes its own line at the row's full width. --}}
                                    <p class="mt-2 flex items-center gap-2 sm:hidden">
                                        <span class="inline-flex min-w-0 items-center truncate rounded-full px-2.5 py-1 text-xs font-medium ring-1 {{ $statusColor($ticket->status) }}">
                                            {{ __('support.statuses.'.$ticket->status) }}
                                        </span>
                                        <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $createdAtLabel }}</span>
                                    </p>
                                </article>
                            @endforeach
                        </div>
                        <div x-show="visibleCount() === 0" x-cloak class="dashboard-empty-state">
                            <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                                <x-menu.icon name="filter" class="h-7 w-7" />
                            </div>
                            <h2 class="text-lg font-semibold text-gray-800 dark:text-white/90">{{ __('support.empty_title') }}</h2>
                            <p class="mt-3 max-w-md text-sm text-gray-500 dark:text-gray-400">{{ __('support.empty_text') }}</p>
                        </div>
                        @else
                        <div class="dashboard-empty-state">
                            <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                                <x-menu.icon name="support" class="h-7 w-7" />
                            </div>
                            <h2 class="text-lg font-semibold text-gray-800 dark:text-white/90">{{ __('support.empty_title') }}</h2>
                            <p class="mt-3 max-w-md text-sm text-gray-500 dark:text-gray-400">{{ __('support.empty_text') }}</p>
                        </div>
                        @endif
                    </div>
                </div>

                @if ($tickets->hasPages())
                    <div class="dashboard-surface-footer">
                        {{ $tickets->links() }}
                    </div>
                @endif
        </section>

        <div
            id="support-fixed-action-menu"
            x-show="actionMenu.open && actionMenu.item"
            x-cloak
            x-ref="actionMenu"
            x-transition.opacity.duration.150ms
            x-on:click.stop
            class="fixed z-[100120] w-48 rounded-2xl border border-gray-200 bg-white p-2 shadow-2xl dark:border-gray-700 dark:bg-gray-900"
            :style="`left:${actionMenu.x}px;top:${actionMenu.y}px;`"
            role="menu"
        >
            <a
                x-bind:href="actionMenu.item?.viewUrl || '#'"
                role="menuitem"
                class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]"
            >
                <x-menu.icon name="eye" class="h-4 w-4 text-brand-500" />
                {{ __('support.view_more') }}
            </a>

            <button
                type="button"
                x-show="actionMenu.item?.canDelete"
                x-cloak
                role="menuitem"
                class="mt-1 flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-error-600 transition hover:bg-error-50 dark:text-error-300 dark:hover:bg-error-500/10"
                @click="openDeleteModal(actionMenu.item?.deleteUrl || '', actionMenu.item?.title || ''); closeActionMenu()"
            >
                <x-menu.icon name="trash-can" class="h-4 w-4" />
                {{ __('support.delete_action') }}
            </button>
        </div>

        <x-ui.confirm-modal
            open="deleteModalOpen"
            cancel="closeDeleteModal()"
            :title="__('support.confirm_delete_title')"
            :description="__('support.confirm_delete_text')"
            icon="trash-can"
            tone="danger"
            title-id="support-delete-modal-title"
        >
            <p class="text-sm leading-6 text-gray-500 dark:text-gray-400" x-text="deleteTitle"></p>

            <x-slot:actions>
                <button
                    type="button"
                    data-modal-cancel
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/5"
                    @click="closeDeleteModal()"
                >
                    <x-menu.icon name="chevron-left" class="h-4 w-4" />
                    {{ __('profile.cancel') }}
                </button>

                <form
                    method="POST"
                    x-bind:action="deleteAction"
                    x-on:submit.prevent="window.edugamesSubmitWithFreshCsrfToken($event.target)"
                    class="w-full"
                >
                    @csrf
                    @method('DELETE')
                    <button
                        type="submit"
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600"
                    >
                        <x-menu.icon name="trash-can" class="h-4 w-4" />
                        {{ __('support.confirm_delete_yes') }}
                    </button>
                </form>
            </x-slot:actions>
        </x-ui.confirm-modal>
    </div>
@endsection
