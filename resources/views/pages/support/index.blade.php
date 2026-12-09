@extends('layouts.app')

@section('content')
    @php
        use App\Services\Support\SupportTicketService;
        use Illuminate\Support\Str;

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
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="support" class="h-6 w-6" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('support.page_title') }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('support.page_description') }}</p>
                </div>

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

                <div class="dashboard-surface-body pt-0">
                    <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
                        @if ($canViewAssigned)
                            @php
                                $scopeTabActive = 'inline-flex min-h-10 flex-1 items-center justify-center gap-1.5 rounded-lg bg-white px-3.5 py-1.5 text-sm font-semibold text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white sm:flex-none';
                                $scopeTabIdle = 'inline-flex min-h-10 flex-1 items-center justify-center gap-1.5 rounded-lg px-3.5 py-1.5 text-sm font-medium text-gray-500 transition hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200 sm:flex-none';
                                $scopeBadgeActive = 'rounded-full bg-gray-100 px-1.5 py-0.5 text-[11px] font-semibold text-gray-600 dark:bg-white/10 dark:text-gray-200';
                                $scopeBadgeIdle = 'rounded-full bg-gray-200/70 px-1.5 py-0.5 text-[11px] font-semibold text-gray-500 dark:bg-white/10 dark:text-gray-300';
                                $scopeTabs = [
                                    'all' => ['label' => __('support.tabs.all'), 'count' => (int) ($scopeCounts['all'] ?? 0)],
                                    'mine' => ['label' => __('support.tabs.mine'), 'count' => (int) ($scopeCounts['mine'] ?? 0)],
                                    'assigned' => ['label' => __('support.tabs.assigned'), 'count' => (int) ($scopeCounts['assigned'] ?? 0)],
                                ];
                            @endphp

                            <div class="border-b border-gray-200 px-4 py-4 dark:border-gray-800 sm:px-5">
                                <div role="tablist" aria-label="{{ __('support.page_title') }}" class="no-scrollbar flex w-full min-w-0 overflow-x-auto rounded-xl bg-gray-100 p-1 dark:bg-white/[0.06] sm:inline-flex sm:w-auto sm:overflow-x-visible">
                                    @foreach ($scopeTabs as $scopeKey => $scopeTab)
                                        <button
                                            type="button"
                                            role="tab"
                                            x-on:click="activeScope = @js($scopeKey)"
                                            :aria-selected="(activeScope === @js($scopeKey)).toString()"
                                            :tabindex="activeScope === @js($scopeKey) ? 0 : -1"
                                            :class="activeScope === @js($scopeKey) ? @js($scopeTabActive) : @js($scopeTabIdle)"
                                        >
                                            <span class="whitespace-nowrap">{{ $scopeTab['label'] }}</span>
                                            <span :class="activeScope === @js($scopeKey) ? @js($scopeBadgeActive) : @js($scopeBadgeIdle)">{{ $scopeTab['count'] }}</span>
                                        </button>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        @if ($tickets->count() > 0)
                        <div x-show="visibleCount() > 0" class="hidden lg:block overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-800">
                                <thead class="bg-gray-50/80 dark:bg-gray-950/30">
                                    <tr>
                                        <th scope="col" class="px-5 py-4 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('support.fields.number') }}</th>
                                        <th scope="col" class="px-5 py-4 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('support.fields.requester') }}</th>
                                        <th scope="col" class="px-5 py-4 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('support.fields.subject') }}</th>
                                        <th scope="col" class="px-5 py-4 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('billing.created_at') }}</th>
                                        <th scope="col" class="px-5 py-4 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('support.fields.status') }}</th>
                                        <th scope="col" class="px-5 py-4 text-right text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('support.actions_column_title') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                    @foreach ($tickets as $ticket)
                                        @php
                                            $participant = $ticket->participants->firstWhere('user_id', auth()->id());
                                            $isUnread = $ticket->last_message_at && (! $participant?->last_read_at || $ticket->last_message_at->gt($participant->last_read_at));
                                            $lastMessage = $ticket->latestMessage;
                                            $attachmentCount = $lastMessage?->attachments?->count() ?? 0;
                                            $messagePreview = Str::of((string) ($lastMessage?->message ?? ''))
                                                ->squish()
                                                ->limit(150)
                                                ->value();
                                            $requesterName = $ticket->user?->name ?: __('support.unknown_sender');
                                            $requesterEmail = $ticket->user?->email ?: null;
                                            $createdAt = $ticket->created_at;
                                            $createdAtLabel = $createdAt?->format('d.m.Y') ?? '-';
                                            $createdAtTimeLabel = $createdAt?->format('H:i') ?? null;
                                            $canDeleteTicket = auth()->user()?->can('delete', $ticket) ?? false;
                                            ['mine' => $isMine, 'assigned' => $isAssigned] = $ticketScope($ticket);
                                            $actionMenuId = 'support-action-menu-'.$ticket->public_id;
                                        @endphp
                                        <tr
                                            x-show="scopeMatches(@js($isMine), @js($isAssigned))"
                                            class="align-top transition hover:bg-gray-50/70 dark:hover:bg-white/[0.03]"
                                        >
                                            <td class="px-5 py-4">
                                                <div class="min-w-[12rem]">
                                                    <div class="flex items-center gap-2">
                                                        @if ($isUnread)
                                                            <span class="h-2.5 w-2.5 shrink-0 rounded-full bg-brand-500"></span>
                                                        @endif
                                                        <a href="{{ \App\Support\Localization::path('/support/'.$ticket->public_id) }}" class="block truncate py-2.5 text-sm font-semibold text-gray-900 transition hover:text-brand-600 dark:text-white dark:hover:text-brand-300">
                                                            {{ $ticket->number ?: $ticket->public_id }}
                                                        </a>
                                                    </div>
                                                    <div class="mt-2 inline-flex items-center gap-1.5 rounded-full border border-gray-200 bg-gray-50 px-2.5 py-1 text-[11px] font-medium text-gray-600 dark:border-gray-700 dark:bg-white/5 dark:text-gray-300">
                                                        <x-menu.icon name="article" class="h-3.5 w-3.5" />
                                                        {{ __('support.categories.'.$ticket->category) }}
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="px-5 py-4">
                                                <div class="flex min-w-[15rem] items-center gap-3">
                                                    <span class="flex h-11 w-11 shrink-0 items-center justify-center overflow-hidden rounded-2xl bg-gray-100 ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700">
                                                        @if ($ticket->user)
                                                            <img
                                                                src="{{ \App\Support\UserProfileData::avatarThumbUrl($ticket->user) }}"
                                                                alt="{{ $requesterName }}"
                                                                class="h-full w-full object-cover"
                                                            />
                                                        @else
                                                            <span class="text-xs font-semibold text-gray-500 dark:text-gray-300">{{ strtoupper(substr($requesterName, 0, 1)) }}</span>
                                                        @endif
                                                    </span>
                                                    <div class="min-w-0">
                                                        <p class="flex min-w-0 items-center gap-1 truncate text-sm font-semibold text-gray-900 dark:text-white">
                                                            <span class="truncate">{{ $requesterName }}</span>
                                                            @if ($ticket->user?->is_verified)
                                                                <img src="{{ asset('images/icons/verified.svg') }}" alt="{{ __('profile.verified_user') }}" class="h-4 w-4 shrink-0" draggable="false" />
                                                            @endif
                                                        </p>
                                                        <p class="truncate text-xs text-gray-500 dark:text-gray-400">{{ $requesterEmail ?: __('support.unknown_sender') }}</p>
                                                        @if ($ticket->assignedAdmin)
                                                            <div class="mt-1 flex items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400">
                                                                <x-menu.icon name="support" class="h-3.5 w-3.5 shrink-0" />
                                                                <span class="truncate">{{ $ticket->assignedAdmin->name }}</span>
                                                                <x-verified-badge :user="$ticket->assignedAdmin" size="xs" />
                                                            </div>
                                                        @endif
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="px-5 py-4">
                                                <div class="min-w-[20rem]">
                                                    <a href="{{ \App\Support\Localization::path('/support/'.$ticket->public_id) }}" class="block truncate py-2.5 text-sm font-semibold text-gray-900 transition hover:text-brand-600 dark:text-white dark:hover:text-brand-300">
                                                        {{ $ticket->subject }}
                                                    </a>
                                                    <div class="mt-2 flex flex-wrap items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                                                        @if ($messagePreview !== '')
                                                            <span class="max-w-[26rem] truncate">{{ $messagePreview }}</span>
                                                        @endif
                                                        @if ($attachmentCount > 0)
                                                            <span class="inline-flex shrink-0 items-center gap-1 rounded-full border border-gray-200 bg-gray-50 px-2 py-0.5 text-[11px] font-medium text-gray-600 dark:border-gray-700 dark:bg-white/5 dark:text-gray-300">
                                                                <x-menu.icon name="paperclip" class="h-3.5 w-3.5" />
                                                                {{ $attachmentCount }} x {{ __('support.attachment') }}
                                                            </span>
                                                        @endif
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="px-5 py-4 whitespace-nowrap">
                                                <div class="text-sm font-medium text-gray-700 dark:text-gray-200">{{ $createdAtLabel }}</div>
                                                @if ($createdAtTimeLabel)
                                                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $createdAtTimeLabel }}</div>
                                                @endif
                                            </td>
                                            <td class="px-5 py-4 whitespace-nowrap">
                                                <span class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-semibold ring-1 {{ $statusColor($ticket->status) }}">
                                                    {{ __('support.statuses.'.$ticket->status) }}
                                                </span>
                                            </td>
                                            <td class="px-5 py-4 text-right">
                                                <div class="inline-flex">
                                                    <button
                                                        type="button"
                                                        class="inline-flex h-10 w-10 items-center justify-center rounded-xl border border-gray-200 bg-white text-gray-500 shadow-theme-xs transition hover:border-brand-200 hover:text-brand-600 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-300 dark:hover:border-brand-500/30 dark:hover:text-brand-200"
                                                        @click.stop="toggleActionMenu($event, {
                                                            id: @js('desktop-'.$ticket->public_id),
                                                            viewUrl: @js(\App\Support\Localization::path('/support/'.$ticket->public_id)),
                                                            deleteUrl: @js($canDeleteTicket ? route('support.destroy', ['locale' => app()->getLocale(), 'ticket' => $ticket]) : null),
                                                            title: @js($ticket->subject),
                                                            canDelete: @js($canDeleteTicket),
                                                        })"
                                                        :aria-expanded="(actionMenu.open && actionMenu.item?.id === @js('desktop-'.$ticket->public_id)).toString()"
                                                        aria-haspopup="menu"
                                                        aria-label="{{ __('support.actions_column_title') }}"
                                                        aria-controls="support-fixed-action-menu"
                                                    >
                                                        <x-menu.icon name="dots-horizontal" class="h-4 w-4" />
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div x-show="visibleCount() > 0" class="divide-y divide-gray-100 dark:divide-gray-800 lg:hidden">
                            @foreach ($tickets as $ticket)
                                @php
                                    $participant = $ticket->participants->firstWhere('user_id', auth()->id());
                                    $isUnread = $ticket->last_message_at && (! $participant?->last_read_at || $ticket->last_message_at->gt($participant->last_read_at));
                                    $lastMessage = $ticket->latestMessage;
                                    $attachmentCount = $lastMessage?->attachments?->count() ?? 0;
                                    $messagePreview = Str::of((string) ($lastMessage?->message ?? ''))
                                        ->squish()
                                        ->limit(120)
                                        ->value();
                                    $requesterName = $ticket->user?->name ?: __('support.unknown_sender');
                                    $requesterEmail = $ticket->user?->email ?: null;
                                    $createdAt = $ticket->created_at;
                                    $createdAtLabel = $createdAt?->format('d.m.Y') ?? '-';
                                    $createdAtTimeLabel = $createdAt?->format('H:i') ?? null;
                                    $canDeleteTicket = auth()->user()?->can('delete', $ticket) ?? false;
                                    ['mine' => $isMine, 'assigned' => $isAssigned] = $ticketScope($ticket);
                                    $actionMenuId = 'support-mobile-action-menu-'.$ticket->public_id;
                                @endphp
                                <article
                                    x-show="scopeMatches(@js($isMine), @js($isAssigned))"
                                    class="px-4 py-4 sm:px-5"
                                >
                                    <div class="flex items-start gap-3">
                                        <span class="flex h-11 w-11 shrink-0 items-center justify-center overflow-hidden rounded-2xl bg-gray-100 ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700">
                                            @if ($ticket->user)
                                                <img
                                                    src="{{ \App\Support\UserProfileData::avatarThumbUrl($ticket->user) }}"
                                                    alt="{{ $requesterName }}"
                                                    class="h-full w-full object-cover"
                                                />
                                            @else
                                                <span class="text-xs font-semibold text-gray-500 dark:text-gray-300">{{ strtoupper(substr($requesterName, 0, 1)) }}</span>
                                            @endif
                                        </span>

                                        <div class="min-w-0 flex-1">
                                            <div class="flex items-start justify-between gap-3">
                                                <div class="min-w-0">
                                                    <div class="flex items-center gap-2">
                                                        @if ($isUnread)
                                                            <span class="h-2.5 w-2.5 shrink-0 rounded-full bg-brand-500"></span>
                                                        @endif
                                                        <a href="{{ \App\Support\Localization::path('/support/'.$ticket->public_id) }}" class="block truncate py-2.5 text-sm font-semibold text-gray-900 transition hover:text-brand-600 dark:text-white dark:hover:text-brand-300">
                                                            {{ $ticket->number ?: $ticket->public_id }}
                                                        </a>
                                                    </div>
                                                    <p class="mt-1 flex min-w-0 items-center gap-1 truncate text-sm font-medium text-gray-700 dark:text-gray-200">
                                                        <span class="truncate">{{ $requesterName }}</span>
                                                        @if ($ticket->user?->is_verified)
                                                            <img src="{{ asset('images/icons/verified.svg') }}" alt="{{ __('profile.verified_user') }}" class="h-4 w-4 shrink-0" draggable="false" />
                                                        @endif
                                                    </p>
                                                    <p class="truncate text-xs text-gray-500 dark:text-gray-400">{{ $requesterEmail ?: __('support.unknown_sender') }}</p>
                                                </div>

                                                <div>
                                                    <button
                                                        type="button"
                                                        class="inline-flex h-10 w-10 items-center justify-center rounded-xl border border-gray-200 bg-white text-gray-500 shadow-theme-xs transition hover:border-brand-200 hover:text-brand-600 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-300"
                                                        @click.stop="toggleActionMenu($event, {
                                                            id: @js('mobile-'.$ticket->public_id),
                                                            viewUrl: @js(\App\Support\Localization::path('/support/'.$ticket->public_id)),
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
                                            </div>

                                            <div class="mt-3 inline-flex items-center gap-1.5 rounded-full border border-gray-200 bg-gray-50 px-2.5 py-1 text-[11px] font-medium text-gray-600 dark:border-gray-700 dark:bg-white/5 dark:text-gray-300">
                                                <x-menu.icon name="article" class="h-3.5 w-3.5" />
                                                {{ __('support.categories.'.$ticket->category) }}
                                            </div>

                                            <a href="{{ \App\Support\Localization::path('/support/'.$ticket->public_id) }}" class="mt-3 block py-2.5 text-sm font-semibold text-gray-900 transition hover:text-brand-600 dark:text-white dark:hover:text-brand-300">
                                                {{ $ticket->subject }}
                                            </a>

                                            @if ($messagePreview !== '')
                                                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ $messagePreview }}</p>
                                            @endif

                                            <div class="mt-3 flex flex-wrap items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                                                <span>{{ $createdAtLabel }}</span>
                                                @if ($createdAtTimeLabel)
                                                    <span>{{ $createdAtTimeLabel }}</span>
                                                @endif
                                                @if ($attachmentCount > 0)
                                                    <span class="inline-flex shrink-0 items-center gap-1 rounded-full border border-gray-200 bg-gray-50 px-2 py-0.5 text-[11px] font-medium text-gray-600 dark:border-gray-700 dark:bg-white/5 dark:text-gray-300">
                                                        <x-menu.icon name="paperclip" class="h-3.5 w-3.5" />
                                                        {{ $attachmentCount }} x {{ __('support.attachment') }}
                                                    </span>
                                                @endif
                                            </div>

                                            <div class="mt-3">
                                                <span class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-semibold ring-1 {{ $statusColor($ticket->status) }}">
                                                    {{ __('support.statuses.'.$ticket->status) }}
                                                </span>
                                            </div>
                                        </div>
                                    </div>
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
