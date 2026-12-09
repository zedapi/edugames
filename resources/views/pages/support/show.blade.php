@extends('layouts.app')

@section('content')
    @php
        use App\Models\SupportTicket;

        $currentUser = auth()->user();
        $canReply = $currentUser?->can('reply', $ticket);
        $canClose = ! $ticket->isClosed() && auth()->user()?->can('close', $ticket);
        $canReopen = $currentUser?->can('reopen', $ticket);
        $canManageMessages = $currentUser?->hasAdminPermission(config('admin.permissions.support_reply'));
        $viewerIsTicketOwner = $currentUser && (int) $ticket->user_id === (int) $currentUser->getKey();
        $showCounterpartPresence = $currentUser && ! $viewerIsTicketOwner;
        $canPotentiallyReply = $currentUser
            && ((int) $ticket->user_id === (int) $currentUser->getKey() || $canManageMessages);
        $attachmentAccept = implode(',', (array) config('support.attachments.accept', []));
    @endphp

    @include('partials.form-feedback')

    <div class="dashboard-page">
        <div
            class="support-chat-shell flex min-h-0 flex-col"
            x-ref="layoutRoot"
            x-on:click.window="handleWindowClick($event)"
            x-on:scroll.window="closeMessageMenu()"
            x-on:keydown.escape.window="closeMessageMenu(); closeAttachment(); closeEmojiPicker(); closeCannedReplies(cannedRepliesOpen)"
            x-data="supportTicketPage({{ \Illuminate\Support\Js::from([
                'ticket' => $ticketPayload,
                'counterpart' => $counterpartPayload,
                'messages' => $messagePayload,
                'hasOlderMessages' => (bool) $hasOlderMessages,
                'lastReadMessageId' => (int) $lastReadMessageId,
                'messageMaxLength' => (int) config('support.messages.max_length', 8000),
                'channelName' => 'support.ticket.'.$ticket->public_id,
                'currentUserRef' => app(\App\Services\Support\SupportTicketService::class)->participantRef($ticket, auth()->id()),
                'currentUser' => $currentUser ? [
                    'name' => (string) $currentUser->name,
                    'isVerified' => (bool) $currentUser->is_verified,
                    'avatarUrl' => \App\Support\UserProfileData::avatarThumbUrl($currentUser),
                ] : null,
                'canReply' => (bool) $canReply,
                'canClose' => (bool) $canClose,
                'canReopen' => (bool) $canReopen,
                'cannedReplies' => $cannedReplies,
                'canManageMessages' => (bool) $canManageMessages,
                'showCounterpartPresence' => (bool) $showCounterpartPresence,
                'showReadReceipts' => (bool) $showCounterpartPresence,
                'urls' => [
                    'reply' => \App\Support\Localization::path('/support/'.$ticket->public_id.'/reply'),
                    'close' => \App\Support\Localization::path('/support/'.$ticket->public_id.'/close'),
                    'reopen' => \App\Support\Localization::path('/support/'.$ticket->public_id.'/reopen'),
                    'presence' => \App\Support\Localization::path('/support/'.$ticket->public_id.'/presence'),
                    'updateMessage' => \App\Support\Localization::path('/support/'.$ticket->public_id.'/messages/__MESSAGE__'),
                    'deleteMessage' => \App\Support\Localization::path('/support/'.$ticket->public_id.'/messages/__MESSAGE__'),
                    'olderMessages' => \App\Support\Localization::path('/support/'.$ticket->public_id.'/messages'),
                    'aiFeedback' => \App\Support\Localization::path('/support/'.$ticket->public_id.'/ai-feedback'),
                ],
                'isTicketOwner' => (int) $ticket->user_id === (int) auth()->id()
                    && ! app(\App\Services\Auth\AdminImpersonationService::class)->isActive(request()),
                'upload' => $uploadPolicy,
                'labels' => [
                    'messageActions' => __('support.message_actions'),
                    'close' => __('navigation.close'),
                    'reply' => __('support.reply_action'),
                    'edit' => __('support.edit_action'),
                    'delete' => __('support.delete_action'),
                    'copy' => __('support.copy_action'),
                    'replyingTo' => __('support.replying_to'),
                    'editingMessage' => __('support.editing_message'),
                    'editTextOnly' => __('support.edit_text_only'),
                    'jumpToLatest' => __('support.jump_to_latest'),
                    'messageTooLong' => __('support.message_too_long'),
                    'markdownHint' => __('support.markdown_hint'),
                    'edited' => __('support.edited'),
                    'messageDeleted' => __('support.message_deleted'),
                    'selectedFiles' => __('support.selected_files'),
                    'uploadError' => __('support.upload_error'),
                    'copyError' => __('support.copy_error'),
                    'openAttachment' => __('support.open_attachment'),
                    'downloadAttachment' => __('support.download_attachment'),
                    'removeAttachment' => __('support.remove_attachment'),
                    'read' => __('support.read'),
                    'online' => __('support.online'),
                    'typing' => __('support.typing'),
                    'typingIndicator' => __('support.typing_indicator', ['name' => ':name']),
                    'lastSeen' => __('support.last_seen'),
                    'siteLastActive' => __('support.site_last_active'),
                    'sending' => __('support.sending'),
                    'sent' => __('support.sent'),
                    'uploading' => __('support.uploading'),
                    'failedToSend' => __('support.failed_to_send'),
                    'unreadMessages' => __('support.unread_messages'),
                    'loadOlderMessages' => __('support.load_older_messages'),
                    'loadingOlderMessages' => __('support.loading_older_messages'),
                    'ticketCopied' => __('support.ticket_copied'),
                    'today' => __('support.date_today'),
                    'yesterday' => __('support.date_yesterday'),
                    'loadingAttachment' => __('support.loading_attachment'),
                    'dropFiles' => __('support.drop_files'),
                    'fileTooLarge' => __('support.file_too_large', ['name' => ':name', 'size' => ':size']),
                    'filesTooLargeTotal' => __('support.files_too_large_total', ['size' => ':size']),
                    'fileCountExceeded' => __('support.file_count_exceeded', ['count' => ':count']),
                    'imageProcessingError' => __('support.image_processing_error'),
                    'aiLabel' => __('support.assistant_label'),
                    'aiHelped' => __('support.ai.helped'),
                    'aiNeedAdmin' => __('support.ai.need_admin'),
                    'aiFeedbackPrompt' => __('support.ai.feedback_prompt'),
                ],
            ]) }})"
        >
        <section x-ref="chatCard" class="dashboard-surface support-chat-card flex min-h-0 flex-1 flex-col">
            <div class="dashboard-surface-header support-chat-header shrink-0">
                <div class="support-chat-rail flex w-full items-center gap-3">
                    <div class="min-w-0 flex-1">
                        <div class="flex items-center gap-3">
                            <a href="{{ \App\Support\Localization::path('/support') }}" class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-gray-500 transition hover:bg-gray-100 hover:text-brand-600 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-brand-300" title="{{ __('support.back_to_support') }}">
                                <x-menu.icon name="chevron-left" class="h-4 w-4 shrink-0" />
                                <span class="sr-only">{{ __('support.back_to_support') }}</span>
                            </a>
                            <span class="relative flex h-10 w-10 shrink-0 overflow-hidden rounded-full bg-gray-100 ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700 sm:h-11 sm:w-11">
                                <template x-if="counterpart && counterpart.avatarUrl">
                                    <img :src="counterpart.avatarUrl" :alt="counterpartName()" class="h-full w-full object-cover" />
                                </template>
                                <template x-if="!counterpart || !counterpart.avatarUrl">
                                    <span class="flex h-full w-full items-center justify-center text-sm font-semibold text-gray-600 dark:text-gray-300" x-text="initials(counterpartName())"></span>
                                </template>
                            </span>

                            <div class="min-w-0 flex-1">
                                <div class="flex min-w-0 items-center gap-2">
                                    <h1 class="truncate text-base font-semibold text-gray-900 dark:text-white/90 sm:text-lg" x-text="counterpartName()"></h1>
                                    <template x-if="counterpart && counterpart.isVerified">
                                        <span
                                            tabindex="0"
                                            role="img"
                                            aria-label="{{ __('profile.verified_user') }}"
                                            title="{{ __('profile.verified_user') }}"
                                            class="inline-flex h-5 w-5 shrink-0 cursor-help items-center justify-center"
                                        >
                                            <img src="{{ asset('images/icons/verified.svg') }}" alt="" class="h-5 w-5" draggable="false" />
                                        </span>
                                    </template>
                                </div>

                                <div class="mt-0.5 flex min-w-0 items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
                                    <span x-show="hasCounterpartStatusDot()" x-cloak class="h-1.5 w-1.5 rounded-full" :class="counterpartStatusToneClass()"></span>
                                    <span x-show="shouldShowCounterpartSubtitle()" x-cloak :class="counterpartShowsSiteActivity() ? 'min-w-0' : 'max-w-[11rem] truncate sm:max-w-none'" x-text="counterpartSubtitle()"></span>
                                </div>
                            </div>

                            <div class="ml-auto flex shrink-0 items-center gap-2">
                                @if ($canReopen)
                                    <button
                                        type="button"
                                        x-show="ticket.isClosed"
                                        x-on:click="reopenTicket()"
                                        x-bind:disabled="reopening"
                                        class="inline-flex h-10 w-10 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-700 transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5 sm:h-auto sm:w-auto sm:gap-2 sm:rounded-xl sm:px-4 sm:py-2.5"
                                        title="{{ __('support.reopen_ticket') }}"
                                    >
                                        <x-menu.icon name="refresh" class="h-4 w-4" />
                                        <span class="hidden sm:inline">{{ __('support.reopen_ticket') }}</span>
                                    </button>
                                @endif

                                @if ($canClose)
                                    <button
                                        type="button"
                                        x-show="!ticket.isClosed && canClose"
                                        x-on:click="closeConfirmOpen = true"
                                        class="inline-flex h-10 w-10 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5 sm:h-auto sm:w-auto sm:gap-2 sm:rounded-xl sm:px-4 sm:py-2.5"
                                        title="{{ __('support.close_ticket') }}"
                                    >
                                        <x-menu.icon name="check" class="h-4 w-4" />
                                        <span class="hidden sm:inline">{{ __('support.close_ticket') }}</span>
                                    </button>
                                @endif
                                <button
                                    type="button"
                                    x-on:click="copyTicketNumber()"
                                    class="hidden h-10 w-10 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-500 transition hover:text-brand-600 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5 sm:inline-flex"
                                    :title="ticket.number || ticket.publicId"
                                >
                                    <x-menu.icon name="copy" class="h-4 w-4" />
                                    <span class="sr-only">{{ __('support.ticket') }}</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="flex min-h-0 flex-1 flex-col">
                <div class="relative flex min-h-0 flex-1 flex-col">
                <div class="support-chat-thread custom-scrollbar relative min-h-0 flex-1 overflow-x-hidden overflow-y-auto px-4 py-3 sm:px-5 sm:py-4" x-ref="messageList" x-on:scroll.passive="handleThreadScroll()">
                    <div class="support-chat-thread-stack w-full space-y-0">
                        <template x-if="hasOlderMessages">
                            <div class="flex justify-center pb-3">
                                <button type="button"
                                    class="inline-flex items-center gap-1.5 rounded-full border border-gray-200 bg-white px-4 py-1.5 text-xs font-medium text-gray-600 transition hover:bg-gray-50 disabled:opacity-60 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-300 dark:hover:bg-white/[0.08]"
                                    :disabled="loadingOlderMessages"
                                    x-on:click="loadOlderMessages()">
                                    <x-menu.icon name="clock" class="h-4 w-4" aria-hidden="true" />
                                    <span x-text="loadingOlderMessages ? labels.loadingOlderMessages : labels.loadOlderMessages"></span>
                                </button>
                            </div>
                        </template>
                        <template x-for="(message, index) in messages" :key="message.id">
                            <div :class="messageRowClass(index)">
                                <template x-if="shouldShowDateSeparator(index)">
                                    <div class="flex justify-center py-2">
                                        <span class="support-chat-separator rounded-full px-3 py-1 text-[10px] font-semibold tracking-[0.08em] text-gray-500 dark:text-gray-300" x-text="dateSeparatorLabel(message)"></span>
                                    </div>
                                </template>
                                <template x-if="shouldShowUnreadDivider(index)">
                                    <div class="flex justify-center py-2.5">
                                        <span class="support-chat-unread-divider rounded-full px-4 py-1 text-[10px] font-semibold tracking-[0.08em] text-brand-700 dark:text-brand-200" x-text="labels.unreadMessages"></span>
                                    </div>
                                </template>

                                <div class="flex transition" :class="message.isOwn ? 'justify-end' : 'justify-start'" :data-message-id="message.id">
                                    <div
                                        class="support-message-group group min-w-0"
                                        data-message-action-trigger
                                        x-on:contextmenu.prevent.stop="openMessageMenu($event, message)"
                                        x-on:touchstart.passive="queueMessageLongPress($event, message)"
                                        x-on:touchend="cancelMessageLongPress()"
                                        x-on:touchmove="cancelMessageLongPress()"
                                        x-on:touchcancel="cancelMessageLongPress()"
                                    >
                                        <div class="flex items-end gap-2" :class="message.isOwn ? 'flex-row-reverse' : ''">
                                            <div class="support-message-bubble min-w-0 flex-1 px-3.5 py-2.5 text-sm leading-[1.6] shadow-theme-xs sm:px-4 sm:py-3" :class="[messageBubbleVariantClass(message), messageBubbleStateClass(message), messageBubbleShapeClass(index)]">
                                                <template x-if="message.replyTo">
                                                    <button
                                                        type="button"
                                                        x-on:click="scrollToMessage(message.replyTo.id)"
                                                        class="mb-2 block w-full rounded-[10px] border-l-2 px-2.5 py-1.5 text-left text-[11px] transition hover:-translate-y-px hover:shadow-theme-xs focus:outline-hidden focus:ring-2 focus:ring-brand-300/40"
                                                        :class="replyPreviewClass(message)"
                                                    >
                                                        <span class="block text-[10px] font-semibold uppercase tracking-[0.08em] opacity-70" x-text="labels.reply"></span>
                                                        <span class="mt-0.5 block line-clamp-2" x-text="message.replyTo.message"></span>
                                                    </button>
                                                </template>

                                                <template x-if="message.isAssistant">
                                                    <span class="mb-1.5 inline-flex max-w-full items-start gap-1 rounded-xl bg-brand-50 px-2 py-0.5 text-[11px] font-semibold leading-4 text-brand-700 ring-1 ring-brand-100 dark:bg-brand-500/15 dark:text-brand-200 dark:ring-brand-500/25">
                                                        <x-menu.icon name="sparkles" class="h-3.5 w-3.5 shrink-0 translate-y-px" aria-hidden="true" />
                                                        <span class="min-w-0" x-text="labels.aiLabel"></span>
                                                    </span>
                                                </template>
                                                <template x-if="!message.isOwn || message.senderIsVerified">
                                                    <div class="mb-1.5 flex items-center gap-1.5 text-[11px] font-semibold" :class="message.isOwn ? 'text-white/80' : 'text-gray-500 dark:text-gray-400'">
                                                        <span x-show="!message.isOwn" x-text="message.senderName"></span>
                                                        <template x-if="message.senderIsVerified">
                                                            <span class="inline-flex items-center gap-1" role="img" aria-label="{{ __('profile.verified_user') }}" title="{{ __('profile.verified_user') }}">
                                                                <img src="{{ asset('images/icons/verified.svg') }}" alt="" class="h-4 w-4" draggable="false" />
                                                                <span class="sr-only">{{ __('profile.verified_user') }}</span>
                                                            </span>
                                                        </template>
                                                    </div>
                                                </template>
                                                <div class="support-message-markdown break-words" :class="message.isDeleted ? 'italic opacity-75' : ''" x-html="messageHtml(message)"></div>

                                                <template x-if="message.attachments && message.attachments.length">
                                                    <div class="mt-3 grid gap-2">
                                                        <template x-for="attachment in message.attachments" :key="attachment.uuid">
                                                            <div>
                                                                <template x-if="attachment.mimeType && attachment.mimeType.startsWith('image/')">
                                                                    <button type="button" x-on:click="openAttachment(attachment)" class="mb-2 block w-full overflow-hidden rounded-2xl border border-transparent bg-white/10 text-left">
                                                                        <img :src="attachmentDisplayUrl(attachment)" :alt="attachment.name" class="max-h-56 w-full object-cover" loading="lazy" />
                                                                    </button>
                                                                </template>
                                                                <button
                                                                    type="button"
                                                                    x-on:click="openAttachment(attachment)"
                                                                    class="flex w-full min-w-0 max-w-full items-start gap-2 rounded-2xl border px-3 py-2 text-xs font-medium transition"
                                                                    :class="message.isOwn ? 'border-transparent bg-white/10 hover:bg-white/20' : 'border-gray-200 bg-gray-50 text-gray-700 hover:bg-gray-100 dark:border-gray-700 dark:bg-white/5 dark:text-gray-200 dark:hover:bg-white/10'"
                                                                >
                                                                    <x-menu.icon name="upload" class="h-4 w-4 shrink-0" />
                                                                    <span class="min-w-0 flex-1 break-all text-left leading-5" x-text="attachment.name"></span>
                                                                    <span class="shrink-0 opacity-80" x-text="attachment.sizeLabel"></span>
                                                                </button>
                                                            </div>
                                                        </template>
                                                    </div>
                                                </template>

                                                <div class="support-message-meta text-[11px] font-medium" :class="[messageFooterClass(message), messageFooterLayoutClass(message)]">
                                                    <span class="support-message-meta__time" x-text="message.createdAtTime || message.createdAtFull"></span>
                                                    <template x-if="message.editedAt && !message.isDeleted">
                                                        <span class="opacity-80" x-text="labels.edited"></span>
                                                    </template>
                                                    <template x-if="message.isOwn">
                                                        <span class="support-message-meta__status inline-flex items-center gap-1" :title="messageDeliveryLabel(message)">
                                                            <template x-if="messageDeliveryState(message) === 'pending'">
                                                                <x-menu.icon name="clock" class="h-3.5 w-3.5 opacity-90" />
                                                            </template>
                                                            <template x-if="messageDeliveryState(message) === 'failed'">
                                                                <x-menu.icon name="x" class="h-3.5 w-3.5" />
                                                            </template>
                                                            <template x-if="messageDeliveryState(message) === 'sent'">
                                                                <x-menu.icon name="check" class="h-3.5 w-3.5" />
                                                            </template>
                                                            <template x-if="messageDeliveryState(message) === 'read'">
                                                                <span class="inline-flex items-center -space-x-1.5 support-message-meta__read">
                                                                    <x-menu.icon name="check" class="h-3.5 w-3.5" />
                                                                    <x-menu.icon name="check" class="h-3.5 w-3.5" />
                                                                </span>
                                                            </template>
                                                            <template x-if="message.isFailed || pendingMessageStatusText(message)">
                                                                <span x-text="pendingMessageStatusText(message)"></span>
                                                            </template>
                                                        </span>
                                                    </template>
                                                </div>

                                                <template x-if="showUploadProgress(message)">
                                                    <div class="mt-2.5 h-1 w-full overflow-hidden rounded-full" :class="message.isOwn ? 'bg-white/20' : 'bg-gray-200 dark:bg-gray-700'">
                                                        <div
                                                            class="h-full rounded-full transition-all duration-200"
                                                            :class="message.isOwn ? 'bg-white/80' : 'bg-brand-500'"
                                                            :style="`width: ${uploadProgressWidth(message)}`"
                                                        ></div>
                                                    </div>
                                                </template>
                                            </div>
                                            <button
                                                type="button"
                                                x-show="messageHasActions(message)"
                                                x-cloak
                                                x-on:click.stop="openMessageMenu($event, message)"
                                                class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-500 opacity-100 shadow-theme-xs transition hover:bg-gray-100 hover:text-gray-700 sm:opacity-0 sm:group-hover:opacity-100 sm:focus-visible:opacity-100 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/10"
                                                x-bind:aria-label="labels.messageActions"
                                                x-bind:title="labels.messageActions"
                                            >
                                                <x-menu.icon name="dots-horizontal" class="h-4 w-4" />
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </template>

                    </div>
                </div>

                <button
                    type="button"
                    data-support-jump
                    x-show="!atBottom"
                    x-cloak
                    x-transition.opacity
                    x-on:click="jumpToLatest()"
                    class="absolute bottom-4 right-4 z-20 inline-flex h-11 w-11 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-600 shadow-theme-lg transition hover:bg-gray-50 hover:text-brand-600 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/10 sm:right-5"
                    x-bind:aria-label="labels.jumpToLatest"
                    x-bind:title="labels.jumpToLatest"
                >
                    <x-menu.icon name="chevron-down" class="h-5 w-5" aria-hidden="true" />
                    <template x-if="unreadCount() > 0">
                        <span
                            class="absolute -right-1 -top-1 inline-flex h-5 min-w-[1.25rem] items-center justify-center rounded-full bg-brand-500 px-1.5 text-[11px] font-semibold text-white"
                            x-text="unreadCount() > 99 ? '99+' : unreadCount()"
                        ></span>
                    </template>
                </button>
                </div>

                <div class="support-chat-composer shrink-0 border-t border-gray-100 px-4 py-3 dark:border-gray-800 sm:px-5 sm:py-4">
                    <template x-if="showDraftCounter()">
                        <p
                            class="mb-2 text-right text-xs tabular-nums"
                            :class="draftTooLong() ? 'text-error-600 dark:text-error-300' : 'text-gray-500 dark:text-gray-400'"
                            aria-live="polite"
                        >
                            <span x-show="draftTooLong()" x-cloak class="mr-2" x-text="labels.messageTooLong"></span>
                            <span x-text="`${draftLength()}/${messageMaxLength}`"></span>
                        </p>
                    </template>

                    <template x-if="error">
                        <div class="mb-3 rounded-xl border border-error-200 bg-error-50 px-4 py-3 text-sm text-error-700 dark:border-error-500/20 dark:bg-error-500/10 dark:text-error-300" x-text="error"></div>
                    </template>

                    <template x-if="isTicketOwner && ticket.aiFeedbackAvailable">
                        <div class="support-chat-rail mb-3 flex w-full flex-col gap-2 rounded-xl border border-brand-100 bg-brand-50/60 px-3 py-2.5 dark:border-brand-500/20 dark:bg-brand-500/10 sm:flex-row sm:items-center sm:justify-between" role="group" :aria-label="labels.aiFeedbackPrompt">
                            <p class="min-w-0 text-sm text-gray-700 dark:text-gray-200" x-text="labels.aiFeedbackPrompt"></p>
                            <div class="grid shrink-0 grid-cols-2 gap-2 sm:flex">
                                <button type="button" x-on:click="sendAiFeedback('helped')" :disabled="aiFeedbackSending" class="inline-flex min-h-11 min-w-0 items-center justify-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3 py-1.5 text-center text-sm leading-tight font-medium text-gray-700 transition hover:bg-gray-50 focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-brand-500 disabled:opacity-60 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-white/5">
                                    <x-menu.icon name="check" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                    <span x-text="labels.aiHelped"></span>
                                </button>
                                <button type="button" x-on:click="sendAiFeedback('need_admin')" :disabled="aiFeedbackSending" class="inline-flex min-h-11 min-w-0 items-center justify-center gap-1.5 rounded-lg bg-brand-500 px-3 py-1.5 text-center text-sm leading-tight font-semibold text-white transition hover:bg-brand-600 focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 disabled:opacity-60 dark:focus-visible:ring-offset-gray-900">
                                    <x-menu.icon name="user-profile" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                    <span x-text="labels.aiNeedAdmin"></span>
                                </button>
                            </div>
                        </div>
                    </template>

                    @if ($canPotentiallyReply)
                        <form x-show="canReply" x-cloak x-on:submit.prevent="submitReply()" class="support-chat-composer-panel support-chat-rail w-full space-y-3">
                            <div x-show="contextMode" x-cloak class="flex items-center justify-between gap-2 rounded-xl border border-gray-200 bg-gray-50 px-2.5 py-2 dark:border-gray-700 dark:bg-white/5">
                                <div class="min-w-0 text-xs">
                                    <div class="font-medium text-gray-700 dark:text-gray-200" x-text="contextTitle()"></div>
                                    <div class="truncate text-[11px] text-gray-500 dark:text-gray-400" x-text="contextText()"></div>
                                </div>
                                <button type="button" x-on:click="cancelContext()" class="flex h-8 w-8 items-center justify-center rounded-lg text-gray-500 transition hover:bg-gray-200 dark:text-gray-300 dark:hover:bg-white/10">
                                    <x-menu.icon name="x" class="h-4 w-4" />
                                </button>
                            </div>

                            <div x-show="selectedFiles.length" x-cloak class="flex flex-wrap gap-2">
                                <template x-for="file in selectedFiles" :key="file.id">
                                    <div class="support-selected-file inline-flex max-w-full items-center gap-2.5 rounded-2xl px-2.5 py-1.5 text-xs text-gray-600 dark:text-gray-300">
                                        <template x-if="file.previewUrl">
                                            <img :src="file.previewUrl" :alt="file.name" class="h-9 w-9 rounded-xl object-cover" />
                                        </template>
                                        <div class="min-w-0">
                                            <div class="truncate font-medium text-gray-700 dark:text-gray-100" x-text="file.name"></div>
                                            <div class="mt-0.5 text-[11px] text-gray-400" x-text="fileSize(file.size)"></div>
                                        </div>
                                        <button type="button" x-on:click="removeSelectedFile(file.id)" class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-gray-400 transition hover:bg-gray-200 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-100" :aria-label="labels.removeAttachment" :title="labels.removeAttachment">
                                            <x-menu.icon name="x" class="h-4 w-4" />
                                        </button>
                                    </div>
                                </template>
                            </div>

                                <div class="support-chat-composer-shell relative">
                                    <div
                                        x-show="emojiPickerOpen"
                                    x-cloak
                                    x-transition.origin.bottom.left
                                    x-ref="emojiPicker"
                                    x-on:click.stop
                                    class="support-chat-emoji-panel"
                                >
                                    <div class="support-chat-emoji-grid">
                                        <template x-for="emoji in emojiOptions" :key="emoji">
                                            <button type="button" x-on:click="insertEmoji(emoji)" class="support-chat-emoji-chip" x-text="emoji"></button>
                                        </template>
                                    </div>
                                </div>

                                @if (is_array($cannedReplies))
                                    <div
                                        x-show="cannedRepliesOpen"
                                        x-cloak
                                        x-transition.origin.bottom.left
                                        x-ref="cannedPanel"
                                        x-on:click.stop
                                        x-on:keydown="handleCannedKeydown($event)"
                                        class="support-chat-emoji-panel"
                                        role="dialog"
                                        aria-label="{{ __('support.canned_replies.title') }}"
                                    >
                                        <label for="support-canned-search" class="sr-only">{{ __('support.canned_replies.search') }}</label>
                                        <input
                                            id="support-canned-search"
                                            x-ref="cannedSearch"
                                            x-model="cannedQuery"
                                            x-on:input="cannedActiveIndex = 0"
                                            type="search"
                                            autocomplete="off"
                                            role="combobox"
                                            aria-controls="support-canned-list"
                                            aria-expanded="true"
                                            :aria-activedescendant="filteredCannedReplies().length ? 'support-canned-option-' + cannedActiveIndex : null"
                                            placeholder="{{ __('support.canned_replies.search') }}"
                                            class="h-10 w-full rounded-lg border border-gray-200 bg-white px-3 text-sm text-gray-800 outline-hidden focus:border-brand-300 focus:ring-4 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90"
                                        >
                                        <ul id="support-canned-list" x-ref="cannedList" role="listbox" class="mt-2 max-h-64 overflow-y-auto overflow-x-hidden">
                                            <template x-for="(reply, index) in filteredCannedReplies()" :key="reply.id">
                                                <li
                                                    :id="'support-canned-option-' + index"
                                                    :data-canned-index="index"
                                                    role="option"
                                                    :aria-selected="index === cannedActiveIndex ? 'true' : 'false'"
                                                    x-on:click="chooseCannedReply(reply)"
                                                    x-on:mouseenter="cannedActiveIndex = index"
                                                    class="cursor-pointer rounded-lg px-3 py-2"
                                                    :class="index === cannedActiveIndex ? 'bg-brand-50 dark:bg-white/10' : ''"
                                                >
                                                    <span class="block truncate text-sm font-medium text-gray-800 dark:text-white/90" x-text="reply.title"></span>
                                                    <span class="block truncate text-xs text-gray-500 dark:text-gray-400" x-text="cannedReplyPreview(reply)"></span>
                                                </li>
                                            </template>
                                        </ul>
                                        <p
                                            x-show="filteredCannedReplies().length === 0"
                                            class="px-3 py-2 text-sm text-gray-500 dark:text-gray-400"
                                            x-text="cannedReplies.length === 0 ? @js(__('support.canned_replies.none')) : @js(__('support.canned_replies.empty'))"
                                        ></p>
                                    </div>
                                @endif

                                <div class="support-chat-composer-row">
                                    <div
                                        class="support-chat-composer-pill focus-within:border-brand-300 focus-within:ring-4 focus-within:ring-brand-500/10"
                                        :class="{ 'support-chat-composer-pill--drag': dragOverComposer }"
                                        x-on:dragenter.prevent="handleComposerDragOver($event)"
                                        x-on:dragover.prevent="handleComposerDragOver($event)"
                                        x-on:dragleave="handleComposerDragLeave($event)"
                                        x-on:drop.prevent="handleComposerDrop($event)"
                                    >
                                        <button
                                            x-ref="emojiToggle"
                                            type="button"
                                            x-on:click.stop="toggleEmojiPicker()"
                                            class="support-chat-composer-icon"
                                            aria-label="{{ __('support.add_emoji') }}"
                                            title="{{ __('support.add_emoji') }}"
                                        >
                                            <x-menu.icon name="smile" class="h-5 w-5" />
                                        </button>

                                        @if (is_array($cannedReplies))
                                            <button
                                                x-ref="cannedToggle"
                                                type="button"
                                                x-on:click.stop="toggleCannedReplies()"
                                                class="support-chat-composer-icon support-chat-composer-icon--canned"
                                                aria-haspopup="dialog"
                                                :aria-expanded="cannedRepliesOpen ? 'true' : 'false'"
                                                aria-label="{{ __('support.canned_replies.open') }}"
                                                title="{{ __('support.canned_replies.open') }}"
                                            >
                                                <x-menu.icon name="bolt" class="h-5 w-5" />
                                            </button>
                                        @endif

                                        <textarea
                                            x-ref="messageInput"
                                            x-model="draft"
                                            x-on:input="handleComposerInput()"
                                            x-on:focus="handleComposerFocus()"
                                            x-on:paste="handleComposerPaste($event)"
                                            x-on:keydown="handleInputKeydown($event)"
                                            rows="1"
                                            class="support-chat-input block min-h-[1.5rem] max-h-[8.75rem] w-full flex-1 resize-none bg-transparent text-[15px] leading-[1.45] text-gray-800 outline-hidden dark:text-white/90"
                                            placeholder="{{ __('support.reply_placeholder') }}"
                                        ></textarea>

                                        <label
                                            x-show="contextMode !== 'edit'"
                                            x-cloak
                                            class="support-chat-composer-icon support-chat-composer-icon--attach"
                                            aria-label="{{ __('support.attach_files') }}"
                                            title="{{ __('support.attach_files') }}"
                                        >
                                            <x-menu.icon name="paperclip" class="h-5 w-5" />
                                            <input
                                                x-ref="fileInput"
                                                x-on:change="onFilesChanged($event)"
                                                type="file"
                                                name="attachments[]"
                                                multiple
                                                accept="{{ $attachmentAccept }}"
                                                class="sr-only"
                                            />
                                        </label>

                                        <button
                                            type="submit"
                                            x-bind:disabled="!canSubmit()"
                                            class="support-chat-send-button"
                                            aria-label="{{ __('support.send_reply') }}"
                                            title="{{ __('support.send_reply') }}"
                                        >
                                            <x-menu.icon name="paper-airplane" class="h-5 w-5" />
                                        </button>
                                    </div>
                                    <p class="mt-1 px-1 text-[11px] text-gray-400 dark:text-gray-500" x-text="labels.markdownHint"></p>
                                </div>
                            </div>
                        </form>
                        <div x-show="!canReply" x-cloak class="support-chat-closed-notice support-chat-rail w-full">
                            <span class="support-chat-closed-notice__icon">
                                <x-menu.icon name="lock" class="h-4 w-4" />
                            </span>
                            <span>{{ __('support.closed_reply_notice') }}</span>
                        </div>
                    @else
                        <div class="support-chat-closed-notice support-chat-rail w-full">
                            <span class="support-chat-closed-notice__icon">
                                <x-menu.icon name="lock" class="h-4 w-4" />
                            </span>
                            <span>{{ __('support.closed_reply_notice') }}</span>
                        </div>
                    @endif
                </div>
            </div>
        </section>

        <div
            x-show="messageMenu.open && messageMenu.mode === 'popover'"
            x-cloak
            x-transition.opacity
            x-on:click.stop
            class="fixed z-[100120] w-48 overflow-hidden rounded-xl border border-gray-200 bg-white py-1 shadow-xl dark:border-gray-700 dark:bg-gray-900"
            :style="`left: ${messageMenu.x}px; top: ${messageMenu.y}px;`"
        >
            <button type="button" x-show="messageMenu.message && !messageMenu.message.isDeleted && canReply" x-on:click="setReply(messageMenu.message); closeMessageMenu()" class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5">
                <x-menu.icon name="paper-airplane" class="h-4 w-4" />
                <span x-text="labels.reply"></span>
            </button>
            <button type="button" x-show="messageMenu.message && messageMenu.message.canEdit" x-on:click="setEdit(messageMenu.message); closeMessageMenu()" class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5">
                <x-menu.icon name="edit" class="h-4 w-4" />
                <span x-text="labels.edit"></span>
            </button>
            <button type="button" x-show="messageMenu.message && canCopyMessage(messageMenu.message)" x-on:click="copyMessage(messageMenu.message); closeMessageMenu()" class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5">
                <x-menu.icon name="copy" class="h-4 w-4" />
                <span x-text="labels.copy"></span>
            </button>
            <button type="button" x-show="messageMenu.message && messageMenu.message.canDelete" x-on:click="deleteMessage(messageMenu.message); closeMessageMenu()" class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-error-600 transition hover:bg-error-50 dark:text-error-300 dark:hover:bg-error-500/10">
                <x-menu.icon name="trash" class="h-4 w-4" />
                <span x-text="labels.delete"></span>
            </button>
        </div>

        <div
            x-data="uiModal({ close() { closeMessageMenu() } })"
            x-effect="sync(messageMenu.open && messageMenu.mode === 'sheet')"
            x-show="messageMenu.open && messageMenu.mode === 'sheet'"
            x-cloak
            x-on:keydown.escape.window="requestClose()"
            x-on:keydown.tab="trapFocus($event)"
            class="fixed inset-0 z-[100125] flex items-end bg-gray-950/55 backdrop-blur-sm print:hidden sm:hidden"
        >
            <div class="absolute inset-0" x-on:click="closeMessageMenu()" aria-hidden="true"></div>
            <div
                x-ref="dialog"
                x-on:click.stop
                role="dialog"
                aria-modal="true"
                :aria-label="labels.messageActions"
                tabindex="-1"
                class="relative w-full rounded-t-2xl border border-b-0 border-gray-200 bg-white px-4 pb-[max(1rem,env(safe-area-inset-bottom))] pt-3 shadow-theme-xl outline-none dark:border-gray-800 dark:bg-gray-900">
                <div class="mx-auto mb-3 h-1.5 w-12 rounded-full bg-gray-200 dark:bg-gray-700"></div>
                <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white py-1 dark:border-gray-700 dark:bg-gray-900">
                    <button type="button" x-show="messageMenu.message && !messageMenu.message.isDeleted && canReply" x-on:click="setReply(messageMenu.message); closeMessageMenu()" class="flex w-full items-center gap-3 px-4 py-3 text-left text-sm text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5">
                        <x-menu.icon name="paper-airplane" class="h-4 w-4" />
                        <span x-text="labels.reply"></span>
                    </button>
                    <button type="button" x-show="messageMenu.message && messageMenu.message.canEdit" x-on:click="setEdit(messageMenu.message); closeMessageMenu()" class="flex w-full items-center gap-3 px-4 py-3 text-left text-sm text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5">
                        <x-menu.icon name="edit" class="h-4 w-4" />
                        <span x-text="labels.edit"></span>
                    </button>
                    <button type="button" x-show="messageMenu.message && canCopyMessage(messageMenu.message)" x-on:click="copyMessage(messageMenu.message); closeMessageMenu()" class="flex w-full items-center gap-3 px-4 py-3 text-left text-sm text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5">
                        <x-menu.icon name="copy" class="h-4 w-4" />
                        <span x-text="labels.copy"></span>
                    </button>
                    <button type="button" x-show="messageMenu.message && messageMenu.message.canDelete" x-on:click="deleteMessage(messageMenu.message); closeMessageMenu()" class="flex w-full items-center gap-3 px-4 py-3 text-left text-sm text-error-600 transition hover:bg-error-50 dark:text-error-300 dark:hover:bg-error-500/10">
                        <x-menu.icon name="trash" class="h-4 w-4" />
                        <span x-text="labels.delete"></span>
                    </button>
                </div>
            </div>
        </div>

        <div
            x-data="uiModal({ close() { closeAttachment() } })"
            x-effect="sync(mediaModalOpen)"
            x-show="mediaModalOpen"
            x-cloak
            x-on:keydown.escape.window="requestClose()"
            x-on:keydown.tab="trapFocus($event)"
            class="fixed inset-0 z-[100130] flex items-center justify-center bg-gray-950/55 p-4 backdrop-blur-sm print:hidden"
        >
            <div class="absolute inset-0" x-on:click="closeAttachment()" aria-hidden="true"></div>
            <div
                x-ref="dialog"
                role="dialog"
                aria-modal="true"
                aria-labelledby="support-attachment-modal-title"
                aria-describedby="support-attachment-modal-description"
                tabindex="-1"
                class="relative flex max-h-[90vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xl outline-none dark:border-gray-800 dark:bg-gray-900">
                <div class="flex items-center justify-between gap-3 border-b border-gray-100 px-4 py-3 dark:border-gray-800">
                    <div class="min-w-0">
                        <h2 id="support-attachment-modal-title" class="truncate text-base font-semibold text-gray-800 dark:text-white/90" x-text="activeAttachment?.name || labels.openAttachment"></h2>
                        <p id="support-attachment-modal-description" class="mt-0.5 text-xs text-gray-500 dark:text-gray-400" x-text="activeAttachment?.sizeLabel || ''"></p>
                    </div>
                    <button type="button" x-on:click="closeAttachment()" :aria-label="labels.close" class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-gray-200 text-gray-500 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                        <x-menu.icon name="x" class="h-4 w-4" />
                    </button>
                </div>
                <div class="min-h-0 flex-1 overflow-auto bg-gray-50 p-4 dark:bg-gray-950/30">
                    <template x-if="attachmentLoading">
                        <div class="flex h-[48vh] items-center justify-center text-sm font-medium text-gray-500 dark:text-gray-400" x-text="labels.loadingAttachment"></div>
                    </template>
                    <template x-if="!attachmentLoading && activeAttachment && isImageAttachment(activeAttachment)">
                        <img :src="attachmentDisplayUrl(activeAttachment)" :alt="activeAttachment.name" class="mx-auto max-h-[72vh] max-w-full rounded-xl object-contain" />
                    </template>
                    <template x-if="!attachmentLoading && activeAttachment && isPdfAttachment(activeAttachment)">
                        <iframe :src="attachmentDisplayUrl(activeAttachment)" :title="activeAttachment.name" class="h-[72vh] w-full rounded-xl border border-gray-200 bg-white dark:border-gray-800"></iframe>
                    </template>
                    <template x-if="!attachmentLoading && activeAttachment && !isImageAttachment(activeAttachment) && !isPdfAttachment(activeAttachment)">
                        <div class="mx-auto flex max-w-md flex-col items-center justify-center rounded-xl border border-gray-200 bg-white px-5 py-8 text-center dark:border-gray-800 dark:bg-gray-900">
                            <x-menu.icon name="upload" class="h-8 w-8 text-gray-400" />
                            <p class="mt-3 max-w-full truncate text-sm font-medium text-gray-800 dark:text-white/90" x-text="activeAttachment.name"></p>
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400" x-text="activeAttachment.sizeLabel"></p>
                        </div>
                    </template>
                </div>
                <div class="flex justify-end border-t border-gray-100 px-4 py-3 dark:border-gray-800">
                    <a :href="activeAttachmentHref()" :download="activeAttachment?.name || null" target="_blank" rel="noopener" class="inline-flex items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-medium text-white transition hover:bg-brand-600">
                        <x-menu.icon name="upload" class="h-4 w-4" />
                        <span x-text="labels.downloadAttachment"></span>
                    </a>
                </div>
            </div>
        </div>

        <x-ui.confirm-modal
            open="closeConfirmOpen"
            cancel="closeConfirmOpen = false"
            :title="__('support.confirm_close_title')"
            :description="__('support.confirm_close_text')"
            icon="archive"
            tone="primary"
            title-id="support-close-confirm-modal-title"
        >
            <x-slot:actions>
                <button
                    type="button"
                    data-modal-cancel
                    x-on:click="closeConfirmOpen = false"
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5"
                >
                    <x-menu.icon name="chevron-left" class="h-4 w-4" />
                    {{ __('support.confirm_close_no') }}
                </button>
                <button
                    type="button"
                    x-on:click="closeTicket()"
                    x-bind:disabled="closing"
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-60"
                >
                    <x-menu.icon name="archive" class="h-4 w-4" />
                    {{ __('support.confirm_close_yes') }}
                </button>
            </x-slot:actions>
        </x-ui.confirm-modal>
        </div>
    </div>
@endsection
