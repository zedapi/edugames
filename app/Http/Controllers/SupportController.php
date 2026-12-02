<?php

namespace App\Http\Controllers;

use App\Http\Requests\Support\StoreSupportReplyRequest;
use App\Http\Requests\Support\StoreSupportTicketRequest;
use App\Models\SupportAttachment;
use App\Models\SupportCannedReply;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Media\CdnMediaClient;
use App\Services\Support\Ai\AiSupportGate;
use App\Services\Support\Ai\AiSupportOrchestrator;
use App\Services\Support\SupportTicketService;
use App\Support\Localization;
use App\Support\MediaAssetUrl;
use App\Support\QueryParam;
use App\Support\UploadPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use League\Flysystem\PathTraversalDetected;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupportController extends Controller
{
    public function __construct(
        private readonly SupportTicketService $support,
        private readonly CdnMediaClient $cdnMedia,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $canViewAssigned = $user?->hasAdminPermission(config('admin.permissions.support_reply')) ?? false;
        $scope = $this->normalizeScope($request);
        $status = $this->normalizeStatus($request);

        // The tabs filter one loaded page in the browser, so the page itself always
        // carries the widest set the viewer may see and never the whole staff queue.
        $tickets = $this->support->paginateForUser($user, $status, $canViewAssigned ? 'all' : 'mine');
        $scopeCounts = [
            'mine' => $this->support->indexQueryForUser($user, 'mine')->count(),
            'all' => $canViewAssigned ? $this->support->indexQueryForUser($user, 'all')->count() : 0,
            'assigned' => $canViewAssigned ? $this->support->indexQueryForUser($user, 'assigned')->count() : 0,
        ];

        return view('pages.support.index', [
            'title' => __('support.page_title'),
            'tickets' => $tickets,
            'scope' => $scope,
            'status' => $status,
            'scopeCounts' => $scopeCounts,
            'canViewAssigned' => $canViewAssigned,
        ]);
    }

    public function create(): View
    {
        $uploadPolicy = $this->uploadPolicy();

        return view('pages.support.create', [
            'title' => __('support.new_ticket'),
            'uploadPolicy' => $uploadPolicy,
        ]);
    }

    public function store(StoreSupportTicketRequest $request, AiSupportGate $aiGate): RedirectResponse
    {
        $data = [
            ...$request->validated(),
            'attachments' => $request->file('attachments', []),
        ];

        $ticket = $this->support->createTicket(
            $request->user(),
            $data,
            options: $aiGate->forCreate($request, $request->user(), $data),
        );

        return redirect()
            ->to(Localization::path('/support/'.$ticket->public_id))
            ->with('status', __('support.messages.created'));
    }

    public function show(Request $request, string $locale, SupportTicket $ticket): View
    {
        abort_unless($request->user()?->can('view', $ticket), 403);

        $ticket->loadMissing(['user.profile.avatar', 'assignedAdmin.profile.avatar', 'closedBy']);
        [$messages, $hasOlderMessages] = $this->messageWindow($ticket);

        // Read before markPresent() advances the pointer, or the divider can never
        // survive the open that is meant to show it.
        $lastReadMessageId = $this->support->lastReadMessageIdFor($request->user(), $ticket);

        $this->support->markPresent(
            $request->user(),
            $ticket,
            read: true,
            active: true,
        );

        $uploadPolicy = $this->uploadPolicy();

        return view('pages.support.show', [
            'title' => $ticket->subject,
            'cannedReplies' => $this->cannedRepliesFor($request->user()),
            'ticket' => $ticket,
            'ticketPayload' => $this->support->presentTicket($ticket),
            'counterpartPayload' => $this->support->presentCounterpart($ticket, $request->user()),
            'uploadPolicy' => $uploadPolicy,
            'messages' => $messages,
            'hasOlderMessages' => $hasOlderMessages,
            'lastReadMessageId' => $lastReadMessageId,
            'messagePayload' => $messages
                ->map(fn ($message): array => $this->support->presentMessage($message, (int) $request->user()->getKey()))
                ->values()
                ->all(),
        ]);
    }

    public function messages(Request $request, string $locale, SupportTicket $ticket): JsonResponse
    {
        abort_unless($request->user()?->can('view', $ticket), 403);

        $before = QueryParam::int($request, 'before');
        [$messages, $hasOlderMessages] = $this->messageWindow($ticket, $before > 0 ? $before : null);

        return response()->json([
            'data' => [
                'messages' => $messages
                    ->map(fn ($message): array => $this->support->presentMessage($message, (int) $request->user()->getKey()))
                    ->values()
                    ->all(),
                'hasOlderMessages' => $hasOlderMessages,
            ],
        ]);
    }

    /**
     * @return list<array{id: int, title: string, body: string}>|null
     */
    private function cannedRepliesFor(?User $user): ?array
    {
        if (! $user instanceof User || ! $user->hasAdminPermission((string) config('admin.permissions.support_reply'))) {
            return null;
        }

        return SupportCannedReply::query()
            ->active()
            ->orderBy('title')
            ->get(['id', 'title', 'body'])
            ->map(fn (SupportCannedReply $reply): array => [
                'id' => (int) $reply->getKey(),
                'title' => (string) $reply->title,
                'body' => (string) $reply->body,
            ])
            ->all();
    }

    /**
     * Newest page of a thread, oldest-first. One extra row is fetched to detect
     * older history without a second COUNT query.
     *
     * @return array{0: \Illuminate\Support\Collection<int, mixed>, 1: bool}
     */
    private function messageWindow(SupportTicket $ticket, ?int $before = null): array
    {
        $pageSize = max(10, min(200, (int) config('support.messages.page_size', 50)));

        $query = $ticket->visibleMessages()
            ->with([
                'sender.profile.avatar',
                'attachments.media',
                // presentAttachment() needs the inverse chain; without it every
                // attachment re-queries its message and ticket one row at a time.
                'attachments.message.ticket',
                'replyTo.sender.profile.avatar',
            ])
            ->orderByDesc('id')
            ->limit($pageSize + 1);

        if ($before !== null) {
            $query->where('id', '<', $before);
        }

        $rows = $query->get();
        $hasOlderMessages = $rows->count() > $pageSize;

        return [$rows->take($pageSize)->sortBy('id')->values(), $hasOlderMessages];
    }

    public function reply(StoreSupportReplyRequest $request, string $locale, SupportTicket $ticket, AiSupportGate $aiGate): JsonResponse|RedirectResponse
    {
        $data = [
            ...$request->validated(),
            'attachments' => $request->file('attachments', []),
        ];
        $asStaff = $this->shouldReplyAsStaff($request->user(), $ticket);

        $message = $this->support->reply(
            $request->user(),
            $ticket,
            $data,
            $asStaff,
            $asStaff ? null : $aiGate->replyContext($request, $request->user(), $ticket, $data),
        );

        if ($request->expectsJson()) {
            $message->loadMissing(['ticket.assignedAdmin', 'ticket.closedBy']);

            return response()->json([
                'message' => __('support.messages.reply_sent'),
                'data' => [
                    'message' => $this->support->presentMessage($message, (int) $request->user()->getKey()),
                    'ticket' => $this->support->presentTicket($message->ticket),
                ],
            ]);
        }

        return redirect()
            ->to(Localization::path('/support/'.$ticket->public_id))
            ->with('status', __('support.messages.reply_sent'));
    }

    public function aiFeedback(Request $request, string $locale, SupportTicket $ticket, AiSupportOrchestrator $aiSupport): JsonResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->can('view', $ticket) && (int) $ticket->user_id === (int) $user->getKey(), 403);

        $validated = $request->validate([
            'feedback' => ['required', 'string', Rule::in([AiSupportOrchestrator::FEEDBACK_HELPED, AiSupportOrchestrator::FEEDBACK_NEED_ADMIN])],
        ]);

        if (! $aiSupport->recordFeedback($ticket, $user, $validated['feedback'])) {
            return response()->json(['message' => __('support.ai.feedback_unavailable')], 409);
        }

        return response()->json([
            'message' => __('support.ai.feedback_saved'),
            'data' => ['ticket' => $this->support->presentTicket($ticket->fresh())],
        ]);
    }

    public function close(Request $request, string $locale, SupportTicket $ticket): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()?->can('close', $ticket), 403);

        $ticket = $this->support->close($request->user(), $ticket);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => __('support.messages.closed'),
                'data' => [
                    'ticket' => $this->support->presentTicket($ticket),
                ],
            ]);
        }

        return redirect()
            ->to(Localization::path('/support/'.$ticket->public_id))
            ->with('status', __('support.messages.closed'));
    }

    public function reopen(Request $request, string $locale, SupportTicket $ticket): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()?->can('reopen', $ticket), 403);

        $ticket = $this->support->reopen($request->user(), $ticket);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => __('support.messages.reopened'),
                'data' => [
                    'ticket' => $this->support->presentTicket($ticket),
                ],
            ]);
        }

        return redirect()
            ->to(Localization::path('/support/'.$ticket->public_id))
            ->with('status', __('support.messages.reopened'));
    }

    public function destroy(Request $request, string $locale, SupportTicket $ticket): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()?->can('delete', $ticket), 403);

        $this->support->delete($request->user(), $ticket);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => __('support.messages.deleted'),
            ]);
        }

        return redirect()
            ->to(Localization::path('/support'))
            ->with('status', __('support.messages.deleted'));
    }

    public function updateMessage(Request $request, string $locale, SupportTicket $ticket, SupportMessage $message): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()?->can('updateMessage', [$ticket, $message]), 403);

        $validated = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:'.(int) config('support.messages.max_length', 8000)],
        ]);

        $message = $this->support->updateMessage($request->user(), $ticket, $message, (string) $validated['message']);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => __('support.messages.message_updated'),
                'data' => [
                    'message' => $this->support->presentMessage($message, (int) $request->user()->getKey()),
                    'ticket' => $this->support->presentTicket($message->ticket),
                ],
            ]);
        }

        return redirect()
            ->to(Localization::path('/support/'.$ticket->public_id))
            ->with('status', __('support.messages.message_updated'));
    }

    public function deleteMessage(Request $request, string $locale, SupportTicket $ticket, SupportMessage $message): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()?->can('deleteMessage', [$ticket, $message]), 403);

        $message = $this->support->deleteMessage($request->user(), $ticket, $message);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => __('support.messages.message_deleted'),
                'data' => [
                    'message' => $this->support->presentMessage($message, (int) $request->user()->getKey()),
                    'ticket' => $this->support->presentTicket($message->ticket),
                ],
            ]);
        }

        return redirect()
            ->to(Localization::path('/support/'.$ticket->public_id))
            ->with('status', __('support.messages.message_deleted'));
    }

    public function presence(Request $request, string $locale, SupportTicket $ticket): JsonResponse
    {
        abort_unless($request->user()?->can('view', $ticket), 403);

        $validated = $request->validate([
            'typing' => ['sometimes', 'boolean'],
            'read' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
            'client_id' => ['sometimes', 'string', 'max:120', 'regex:/^[A-Za-z0-9:_-]+$/'],
        ]);

        $this->support->markPresent(
            $request->user(),
            $ticket,
            read: array_key_exists('read', $validated) ? (bool) $validated['read'] : null,
            typing: array_key_exists('typing', $validated) ? (bool) $validated['typing'] : null,
            active: array_key_exists('active', $validated) ? (bool) $validated['active'] : null,
            clientId: array_key_exists('client_id', $validated) ? (string) $validated['client_id'] : null,
        );

        return response()->json(['ok' => true]);
    }

    public function attachment(Request $request, string $locale, SupportTicket $ticket, SupportAttachment $attachment): StreamedResponse|RedirectResponse
    {
        $attachment->loadMissing(['media', 'message.ticket']);
        $media = $attachment->media;
        $message = $attachment->message;

        abort_unless(
            $media !== null
            && $message instanceof SupportMessage
            && (int) $message->ticket_id === (int) $ticket->getKey()
            && $message->type === SupportMessage::TYPE_MESSAGE
            && $message->deleted_at === null
            && $request->user()?->can('view', $ticket),
            404,
        );

        if (MediaAssetUrl::isCdnBacked($media)) {
            try {
                $ttlSeconds = (int) config('support.attachments.temporary_url_minutes', 30) * 60;

                // Without a cache window every thumbnail in the thread costs its own
                // mint round trip on every page view; the snapped URL is a bearer any
                // viewer past the checks above would receive identically anyway.
                $url = $this->cdnMedia->signedUrl(
                    $media,
                    $request->user(),
                    $ttlSeconds,
                    (int) round($ttlSeconds / 2),
                );
            } catch (\Throwable $e) {
                report($e);
                $url = null;
            }

            abort_unless($url !== null, 404);

            return redirect()->away($url, 302, [
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        try {
            abort_unless(Storage::disk($media->disk)->exists($media->path), 404);

            return Storage::disk($media->disk)->response(
                $media->path,
                $media->original_name,
                [
                    'Content-Type' => $media->mime_type ?: 'application/octet-stream',
                    'Cache-Control' => 'private, no-store, max-age=0',
                    'X-Content-Type-Options' => 'nosniff',
                ],
            );
        } catch (PathTraversalDetected) {
            abort(404);
        }
    }

    private function normalizeScope(Request $request): string
    {
        $user = $request->user();

        if (! $user) {
            return 'mine';
        }

        $requested = trim(QueryParam::string($request, 'scope'));

        if ($user->hasAdminPermission(config('admin.permissions.support_reply'))) {
            return in_array($requested, ['all', 'assigned', 'mine'], true) ? $requested : 'all';
        }

        return 'mine';
    }

    private function normalizeStatus(Request $request): ?string
    {
        $status = trim(QueryParam::string($request, 'status'));

        return in_array($status, SupportTicket::userStatuses(), true) ? $status : null;
    }

    private function shouldReplyAsStaff($user, SupportTicket $ticket): bool
    {
        return $user
            && (int) $ticket->user_id !== (int) $user->getKey()
            && $user->hasAdminPermission(config('admin.permissions.support_reply'));
    }

    private function uploadPolicy(): array
    {
        $maxFiles = max(1, (int) config('support.attachments.max_files', 5));
        $appMaxBytes = max(1, (int) config('support.attachments.max_size_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB)) * 1024;
        $phpUploadMaxBytes = $this->iniBytes((string) ini_get('upload_max_filesize'));
        $phpPostMaxBytes = $this->iniBytes((string) ini_get('post_max_size'));

        $effectiveFileMaxBytes = min(array_filter([
            $appMaxBytes,
            $phpUploadMaxBytes > 0 ? $phpUploadMaxBytes : null,
            $phpPostMaxBytes > 0 ? $phpPostMaxBytes : null,
        ]));

        $effectiveTotalMaxBytes = min(array_filter([
            $appMaxBytes * $maxFiles,
            $phpPostMaxBytes > 0 ? max(1, $phpPostMaxBytes - 262_144) : null,
        ]));

        $preferredImageMaxBytes = max(
            300 * 1024,
            min($effectiveFileMaxBytes, 1024 * 1024)
        );

        return [
            'maxFiles' => $maxFiles,
            'maxFileBytes' => $effectiveFileMaxBytes,
            'maxFileSizeLabel' => $this->humanReadableBytes($effectiveFileMaxBytes),
            'maxTotalBytes' => $effectiveTotalMaxBytes,
            'maxTotalSizeLabel' => $this->humanReadableBytes($effectiveTotalMaxBytes),
            'preferredImageMaxBytes' => $preferredImageMaxBytes,
            'preferredImageSizeLabel' => $this->humanReadableBytes($preferredImageMaxBytes),
            'imageMaxDimension' => 2400,
        ];
    }

    private function iniBytes(string $value): int
    {
        $normalized = trim($value);

        if ($normalized === '') {
            return 0;
        }

        if (! preg_match('/^\s*(\d+(?:\.\d+)?)\s*([KMGTP]?)(?:B)?\s*$/i', $normalized, $matches)) {
            return (int) $normalized;
        }

        $amount = (float) $matches[1];
        $suffix = strtoupper($matches[2] ?? '');
        $multipliers = [
            '' => 1,
            'K' => 1024,
            'M' => 1024 ** 2,
            'G' => 1024 ** 3,
            'T' => 1024 ** 4,
            'P' => 1024 ** 5,
        ];

        return (int) round($amount * ($multipliers[$suffix] ?? 1));
    }

    private function humanReadableBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }

        if ($bytes < 1_048_576) {
            return round($bytes / 1024, 1).' KB';
        }

        return round($bytes / 1_048_576, 1).' MB';
    }
}
