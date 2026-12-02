<?php

namespace App\Support;

use App\Models\MediaAsset;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\SupportTicketEvent;
use App\Models\User;
use App\Services\Media\CdnMediaRefused;
use App\Services\Media\MediaUploadService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class LegacySupportSqlImporter
{
    private const TICKET_COLUMNS = [
        'id',
        'public_id',
        'user_id',
        'category',
        'subject',
        'status',
        'priority',
        'assigned_admin_id',
        'last_message_at',
        'created_at',
        'updated_at',
        'closed_at',
    ];

    private const MESSAGE_COLUMNS = [
        'id',
        'ticket_id',
        'sender_id',
        'sender_role',
        'reply_to_id',
        'is_deleted',
        'deleted_at',
        'deleted_by',
        'message',
        'created_at',
        'updated_at',
    ];

    private const ATTACHMENT_COLUMNS = [
        'id',
        'message_id',
        'original_name',
        'stored_name',
        'storage_path',
        'mime_type',
        'size_bytes',
        'created_at',
    ];

    private const STATUS_HISTORY_COLUMNS = [
        'id',
        'ticket_id',
        'old_status',
        'new_status',
        'actor_id',
        'actor_role',
        'note',
        'created_at',
    ];

    private const CATEGORY_MAP = [
        'technical' => SupportTicket::CATEGORY_TECHNICAL,
        'financial' => SupportTicket::CATEGORY_BILLING,
        'account' => SupportTicket::CATEGORY_ACCOUNT,
        'content' => SupportTicket::CATEGORY_CONTENT,
        'suggestion' => SupportTicket::CATEGORY_SUGGESTION,
        'appeal' => SupportTicket::CATEGORY_OTHER,
        'other' => SupportTicket::CATEGORY_OTHER,
    ];

    private const STATUS_VALUES = [
        SupportTicket::STATUS_NEW,
        SupportTicket::STATUS_IN_REVIEW,
        SupportTicket::STATUS_WAITING_USER,
        SupportTicket::STATUS_ANSWERED,
        SupportTicket::STATUS_CLOSED,
        SupportTicket::STATUS_REJECTED,
    ];

    private const ROLE_VALUES = [
        SupportMessage::ROLE_USER,
        SupportMessage::ROLE_ADMIN,
        SupportMessage::ROLE_OPERATOR,
        SupportMessage::ROLE_SYSTEM,
    ];

    private CarbonImmutable $capturedAt;

    private LegacySqlDumpReader $reader;

    /** @var array<string, string>|null */
    private ?array $uploadsByName = null;

    private ?MediaUploadService $mediaUploads = null;

    public function __construct(
        private readonly string $sqlPath,
        private readonly string $uploadsPath,
        ?CarbonImmutable $capturedAt = null,
    ) {
        $this->capturedAt = $capturedAt ?? CarbonImmutable::now((string) config('app.timezone'));
        $this->reader = new LegacySqlDumpReader($sqlPath);
    }

    public static function make(?string $sqlPath = null, ?string $uploadsPath = null): self
    {
        return new self(
            LegacySqlDumpReader::resolvePath($sqlPath),
            self::resolveUploadsPath($uploadsPath),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        $this->assertSchemaReady();

        return $this->analyse()['report'];
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(): array
    {
        $this->assertSchemaReady();
        $analysis = $this->analyse();

        return DB::transaction(function () use ($analysis): array {
            $this->assertTargetEmpty();
            $this->persist($analysis);

            return $analysis['report'];
        }, 1);
    }

    /**
     * @return array<string, mixed>
     */
    public function applyMissing(): array
    {
        $this->assertSchemaReady();
        $analysis = $this->analyse();

        return DB::transaction(function () use ($analysis): array {
            $existingTicketIds = DB::table('support_tickets')
                ->whereIn('id', array_map(static fn (array $ticket): int => (int) $ticket['id'], $analysis['tickets']))
                ->pluck('id')
                ->mapWithKeys(fn (mixed $id): array => [(int) $id => true])
                ->all();

            $tickets = array_values(array_filter(
                $analysis['tickets'],
                static fn (array $ticket): bool => ! isset($existingTicketIds[(int) $ticket['id']]),
            ));
            $newTicketIds = array_fill_keys(array_map(static fn (array $ticket): int => (int) $ticket['id'], $tickets), true);

            $messages = array_values(array_filter(
                $analysis['messages'],
                static fn (array $message): bool => isset($newTicketIds[(int) $message['ticket_id']]),
            ));
            $newMessageIds = array_fill_keys(array_map(static fn (array $message): int => (int) $message['id'], $messages), true);

            $filtered = [
                'tickets' => $tickets,
                'messages' => $messages,
                'status_events' => array_values(array_filter(
                    $analysis['status_events'],
                    static fn (array $event): bool => isset($newTicketIds[(int) $event['ticket_id']]),
                )),
                'attachments' => array_values(array_filter(
                    $analysis['attachments'],
                    static fn (array $attachment): bool => isset($newMessageIds[(int) $attachment['message_id']]),
                )),
            ];

            if ($filtered['tickets'] !== []) {
                $this->persist($filtered);
            }

            $report = $analysis['report'];
            $report['tickets']['existing'] = count($existingTicketIds);
            $report['tickets']['inserted'] = count($tickets);

            return $report;
        }, 1);
    }

    /**
     * @return array{
     *     report: array<string, mixed>,
     *     tickets: list<array<string, mixed>>,
     *     messages: list<array<string, mixed>>,
     *     status_events: list<array<string, mixed>>,
     *     attachments: list<array<string, mixed>>
     * }
     */
    private function analyse(): array
    {
        $this->reader->assertReadable('Legacy support SQL dump');

        $targetUsers = DB::table('users')
            ->pluck('locale', 'id')
            ->mapWithKeys(fn (mixed $locale, mixed $id): array => [
                (int) $id => $this->normalizeLocale($locale),
            ])
            ->all();

        $report = [
            'tickets' => [
                'total' => 0,
                'importable' => 0,
                'imported' => 0,
                'missing_owner' => 0,
                'missing_assignee' => 0,
            ],
            'messages' => [
                'total' => 0,
                'importable' => 0,
                'orphaned' => 0,
                'missing_sender' => 0,
            ],
            'status_events' => [
                'total' => 0,
                'importable' => 0,
                'orphaned' => 0,
                'missing_actor' => 0,
            ],
            'attachments' => [
                'total' => 0,
                'importable' => 0,
                'orphaned' => 0,
                'missing_files' => 0,
                'unsupported_type' => 0,
            ],
        ];

        $ticketsById = [];

        foreach ($this->reader->rows('support_tickets', self::TICKET_COLUMNS) as $row) {
            $report['tickets']['total']++;

            $legacyId = $this->positiveInt($row['id'] ?? null, 'support ticket ID');
            $ownerId = $this->positiveInt($row['user_id'] ?? null, 'support ticket owner ID');

            if (! isset($targetUsers[$ownerId])) {
                $report['tickets']['missing_owner']++;

                continue;
            }

            $assignedAdminId = $this->targetUserId($targetUsers, $row['assigned_admin_id'] ?? null);
            if (($row['assigned_admin_id'] ?? null) !== null && $assignedAdminId === null) {
                $report['tickets']['missing_assignee']++;
            }

            $status = $this->normalizeStatus($row['status'] ?? null);
            $closedAt = $this->nullableDateTime($row['closed_at'] ?? null);

            $ticketsById[$legacyId] = [
                'id' => $legacyId,
                'public_id' => $this->legacyPublicId($legacyId),
                'number' => $this->ticketNumber($legacyId),
                'user_id' => $ownerId,
                'assigned_admin_id' => $assignedAdminId,
                'closed_by_id' => null,
                'locale' => $targetUsers[$ownerId],
                'source' => 'web',
                'category' => $this->normalizeCategory($row['category'] ?? null),
                'subject' => $this->requiredText($row['subject'] ?? null, 'support ticket subject'),
                'status' => $status,
                'last_message_at' => $this->dateTimeOrCaptured($row['last_message_at'] ?? null),
                'last_user_message_at' => null,
                'last_staff_message_at' => null,
                'resolved_at' => $closedAt,
                'closed_at' => $closedAt,
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
                'deleted_at' => null,
            ];
        }

        $messages = [];
        $messageIdsByTicket = [];
        $latestMessageIdByTicket = [];

        foreach ($this->reader->rows('support_ticket_messages', self::MESSAGE_COLUMNS) as $row) {
            $report['messages']['total']++;

            $legacyId = $this->positiveInt($row['id'] ?? null, 'support message ID');
            $ticketId = $this->positiveInt($row['ticket_id'] ?? null, 'support message ticket ID');

            if (! isset($ticketsById[$ticketId])) {
                $report['messages']['orphaned']++;

                continue;
            }

            $senderId = $this->targetUserId($targetUsers, $row['sender_id'] ?? null);
            if (($row['sender_id'] ?? null) !== null && $senderId === null) {
                $report['messages']['missing_sender']++;
            }

            $senderRole = $this->normalizeRole($row['sender_role'] ?? null);
            $createdAt = $this->dateTimeOrCaptured($row['created_at'] ?? null);
            $updatedAt = $this->nullableDateTime($row['updated_at'] ?? null) ?? $createdAt;
            $deletedAt = $this->nullableDateTime($row['deleted_at'] ?? null);
            $deletedById = $this->targetUserId($targetUsers, $row['deleted_by'] ?? null);

            $messages[$legacyId] = [
                'id' => $legacyId,
                'ticket_id' => $ticketId,
                'sender_id' => $senderId,
                'reply_to_id' => $this->nullablePositiveInt($row['reply_to_id'] ?? null),
                'sender_role' => $senderRole,
                'type' => SupportMessage::TYPE_MESSAGE,
                'message' => $this->requiredText($row['message'] ?? null, 'support message body'),
                'edited_at' => null,
                'deleted_at' => (bool) ($row['is_deleted'] ?? false) ? ($deletedAt ?? $updatedAt) : null,
                'deleted_by_id' => (bool) ($row['is_deleted'] ?? false) ? $deletedById : null,
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ];

            if ($senderRole === SupportMessage::ROLE_USER) {
                $ticketsById[$ticketId]['last_user_message_at'] = $createdAt;
            } else {
                $ticketsById[$ticketId]['last_staff_message_at'] = $createdAt;
            }

            $messageIdsByTicket[$ticketId][] = $legacyId;
            $latestMessageIdByTicket[$ticketId] = $legacyId;
            $report['messages']['importable']++;
        }

        foreach ($ticketsById as $ticketId => &$ticket) {
            $ticket['last_user_message_at'] ??= $ticket['created_at'];

            if ($ticket['last_message_at'] === null) {
                $ticket['last_message_at'] = $ticket['last_staff_message_at']
                    ?? $ticket['last_user_message_at']
                    ?? $ticket['updated_at']
                    ?? $ticket['created_at'];
            }
        }
        unset($ticket);

        $statusEvents = [];

        foreach ($this->reader->rows('support_ticket_status_history', self::STATUS_HISTORY_COLUMNS) as $row) {
            $report['status_events']['total']++;

            $this->positiveInt($row['id'] ?? null, 'support status event ID');
            $ticketId = $this->positiveInt($row['ticket_id'] ?? null, 'support status event ticket ID');

            if (! isset($ticketsById[$ticketId])) {
                $report['status_events']['orphaned']++;

                continue;
            }

            $actorId = $this->targetUserId($targetUsers, $row['actor_id'] ?? null);
            if (($row['actor_id'] ?? null) !== null && $actorId === null) {
                $report['status_events']['missing_actor']++;
            }

            $toStatus = $this->normalizeStatus($row['new_status'] ?? null);
            $fromStatus = $this->nullableStatus($row['old_status'] ?? null);
            $createdAt = $this->dateTimeOrCaptured($row['created_at'] ?? null);

            if ($toStatus === SupportTicket::STATUS_CLOSED && $actorId !== null) {
                $ticketsById[$ticketId]['closed_by_id'] = $actorId;
                $ticketsById[$ticketId]['resolved_at'] = $createdAt;
                $ticketsById[$ticketId]['closed_at'] ??= $createdAt;
            }

            $statusEvents[] = [
                'ticket_id' => $ticketId,
                'actor_id' => $actorId,
                'kind' => SupportTicketEvent::KIND_STATUS,
                'from_status' => $fromStatus,
                'to_status' => $toStatus,
                'created_at' => $createdAt,
            ];

            $report['status_events']['importable']++;
        }

        $attachments = [];

        foreach ($this->reader->rows('support_ticket_attachments', self::ATTACHMENT_COLUMNS) as $row) {
            $report['attachments']['total']++;

            $legacyId = $this->positiveInt($row['id'] ?? null, 'support attachment ID');
            $messageId = $this->positiveInt($row['message_id'] ?? null, 'support attachment message ID');

            if (! isset($messages[$messageId])) {
                $report['attachments']['orphaned']++;

                continue;
            }

            $source = $this->resolveAttachmentSourcePath(
                (string) ($row['storage_path'] ?? ''),
                (string) ($row['stored_name'] ?? '')
            );

            if ($source === null) {
                $report['attachments']['missing_files']++;

                continue;
            }

            $mimeType = $this->detectedAttachmentMime($source);
            if ($mimeType === null || ! $this->isAllowedAttachmentMime($mimeType)) {
                $report['attachments']['unsupported_type']++;

                continue;
            }

            $ticket = $ticketsById[$messages[$messageId]['ticket_id']];
            $attachments[] = [
                'id' => $legacyId,
                'message_id' => $messageId,
                'ticket_public_id' => (string) $ticket['public_id'],
                'source_path' => $source,
                'stored_name' => (string) ($row['stored_name'] ?? ''),
                'original_name' => $this->requiredText($row['original_name'] ?? null, 'support attachment original name'),
                'mime_type' => $mimeType,
                'size_bytes' => File::size($source),
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'user_id' => $messages[$messageId]['sender_id'] ?? $ticket['user_id'],
            ];

            $report['attachments']['importable']++;
        }

        $report['tickets']['importable'] = count($ticketsById);
        $report['tickets']['imported'] = count($ticketsById);

        if ($report['tickets']['total'] === 0) {
            throw new RuntimeException('Legacy SQL dump does not contain support_tickets data.');
        }

        return [
            'report' => $report,
            'tickets' => array_values($ticketsById),
            'messages' => array_values($messages),
            'status_events' => $statusEvents,
            'attachments' => $attachments,
        ];
    }

    /**
     * @param  array{
     *     tickets: list<array<string, mixed>>,
     *     messages: list<array<string, mixed>>,
     *     status_events: list<array<string, mixed>>,
     *     attachments: list<array<string, mixed>>
     * }  $analysis
     */
    private function persist(array $analysis): void
    {
        DB::table('support_tickets')->insert(array_map(
            fn (array $ticket): array => $this->buildTicketRow($ticket),
            $analysis['tickets'],
        ));

        DB::table('support_messages')->insert(array_map(
            fn (array $message): array => $this->buildMessageRow($message),
            $analysis['messages'],
        ));

        if ($analysis['status_events'] !== []) {
            DB::table('support_ticket_events')->insert($analysis['status_events']);
        }

        $ticketsById = collect($analysis['tickets'])
            ->keyBy('id')
            ->all();
        $messagesById = collect($analysis['messages'])
            ->keyBy('id')
            ->all();

        $this->persistAssignments($analysis['tickets']);
        $this->persistParticipants($analysis['tickets'], $analysis['messages']);
        $this->persistAttachments($analysis['attachments'], $ticketsById, $messagesById);
    }

    /**
     * @param  list<array<string, mixed>>  $tickets
     */
    private function persistAssignments(array $tickets): void
    {
        $rows = [];

        foreach ($tickets as $ticket) {
            if (($ticket['assigned_admin_id'] ?? null) === null) {
                continue;
            }

            $rows[] = [
                'ticket_id' => (int) $ticket['id'],
                'actor_id' => (int) $ticket['assigned_admin_id'],
                'kind' => SupportTicketEvent::KIND_ASSIGNMENT,
                'previous_admin_id' => null,
                'assigned_admin_id' => (int) $ticket['assigned_admin_id'],
                'created_at' => (string) $ticket['created_at'],
            ];
        }

        if ($rows !== []) {
            DB::table('support_ticket_events')->insert($rows);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $tickets
     * @param  list<array<string, mixed>>  $messages
     */
    private function persistParticipants(array $tickets, array $messages): void
    {
        $latestMessageByTicketUser = [];

        foreach ($messages as $message) {
            $senderId = $message['sender_id'] ?? null;

            if ($senderId === null) {
                continue;
            }

            $latestMessageByTicketUser[(int) $message['ticket_id']][(int) $senderId] = [
                'id' => (int) $message['id'],
                'created_at' => (string) $message['created_at'],
            ];
        }

        $participants = [];

        foreach ($tickets as $ticket) {
            $ticketId = (int) $ticket['id'];
            $participants[$ticketId][(int) $ticket['user_id']] = SupportMessage::ROLE_USER;

            if (($ticket['assigned_admin_id'] ?? null) !== null) {
                $participants[$ticketId][(int) $ticket['assigned_admin_id']] = SupportMessage::ROLE_ADMIN;
            }
        }

        foreach ($messages as $message) {
            $senderId = $message['sender_id'] ?? null;

            if ($senderId === null) {
                continue;
            }

            $ticketId = (int) $message['ticket_id'];
            $role = (string) $message['sender_role'];
            $existing = $participants[$ticketId][(int) $senderId] ?? SupportMessage::ROLE_USER;
            $participants[$ticketId][(int) $senderId] = $this->preferredRole($existing, $role);
        }

        $rows = [];

        foreach ($tickets as $ticket) {
            $ticketId = (int) $ticket['id'];

            foreach ($participants[$ticketId] ?? [] as $userId => $role) {
                $latestOwnMessage = $latestMessageByTicketUser[$ticketId][$userId] ?? null;

                $rows[] = [
                    'ticket_id' => $ticketId,
                    'user_id' => $userId,
                    'role' => $role,
                    'last_read_message_id' => $latestOwnMessage['id'] ?? null,
                    'last_read_at' => $latestOwnMessage['created_at'] ?? null,
                    'last_seen_at' => $latestOwnMessage['created_at'] ?? null,
                    'last_typing_at' => null,
                    'created_at' => (string) $ticket['created_at'],
                    'updated_at' => (string) $ticket['updated_at'],
                ];
            }
        }

        if ($rows !== []) {
            DB::table('support_participants')->insert($rows);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<int, array<string, mixed>>  $ticketsById
     * @param  array<int, array<string, mixed>>  $messagesById
     */
    private function persistAttachments(array $attachments, array $ticketsById, array $messagesById): void
    {
        $rows = [];

        foreach ($attachments as $attachment) {
            $message = $messagesById[(int) $attachment['message_id']] ?? null;
            $ticket = is_array($message) ? ($ticketsById[(int) $message['ticket_id']] ?? null) : null;

            if (! is_array($message) || ! is_array($ticket)) {
                continue;
            }

            $storedName = trim((string) $attachment['stored_name']);
            $filename = $storedName !== '' ? $storedName : basename((string) $attachment['source_path']);
            $contents = File::get((string) $attachment['source_path']);
            try {
                $asset = $this->mediaUploads()->storeBinary(
                    refuseUnusable: true,
                    user: $this->actingUser((int) $attachment['user_id']),
                    contents: $contents,
                    originalName: (string) $attachment['original_name'],
                    mimeType: (string) $attachment['mime_type'],
                    kind: 'support-attachment',
                    visibility: 'private',
                    localStore: function () use ($attachment, $ticket, $filename, $contents): MediaAsset {
                        $targetPath = 'support/'.(string) $ticket['public_id'].'/'.$filename;

                        if (! Storage::disk('local')->exists($targetPath) && ! Storage::disk('local')->put($targetPath, $contents)) {
                            throw new RuntimeException('support_attachment_store_failed');
                        }

                        return MediaAsset::query()->create([
                            'uuid' => (string) Str::uuid(),
                            'user_id' => $attachment['user_id'],
                            'disk' => 'local',
                            'path' => $targetPath,
                            'original_name' => (string) $attachment['original_name'],
                            'mime_type' => (string) $attachment['mime_type'],
                            'size_bytes' => (int) $attachment['size_bytes'],
                            'kind' => 'support-attachment',
                            'metadata' => [
                                'source' => 'import',
                            ],
                            'created_at' => (string) $attachment['created_at'],
                            'updated_at' => (string) $attachment['updated_at'],
                        ]);
                    },
                    metadata: [
                        'source' => 'import',
                    ],
                );
            } catch (CdnMediaRefused $exception) {
                // One refused attachment must not abandon the rest of the import.
                Log::warning('imported support attachment refused', [
                    'ticket' => (string) $ticket['public_id'],
                    'reason' => $exception->safeReason(),
                ]);

                continue;
            }

            $rows[] = [
                'id' => (int) $attachment['id'],
                'uuid' => (string) Str::uuid(),
                'message_id' => (int) $attachment['message_id'],
                'media_id' => (int) $asset->getKey(),
                'created_at' => (string) $attachment['created_at'],
                'updated_at' => (string) $attachment['updated_at'],
            ];
        }

        if ($rows !== []) {
            DB::table('support_attachments')->insert($rows);
        }
    }

    /**
     * @param  array<string, mixed>  $ticket
     * @return array<string, mixed>
     */
    private function buildTicketRow(array $ticket): array
    {
        $model = new SupportTicket;
        $model->forceFill($ticket);

        return $model->getAttributes();
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private function buildMessageRow(array $message): array
    {
        $model = new SupportMessage;
        $model->forceFill($message);

        return $model->getAttributes();
    }

    private function assertSchemaReady(): void
    {
        $contracts = [
            'users' => ['id', 'locale'],
            'support_tickets' => [
                'id', 'public_id', 'number', 'user_id', 'assigned_admin_id', 'locale', 'source',
                'category', 'category_key', 'subject', 'status', 'status_key', 'last_message_at',
                'last_user_message_at', 'last_staff_message_at', 'resolved_at', 'closed_at',
                'closed_by_id', 'created_at', 'updated_at', 'deleted_at',
            ],
            'support_messages' => [
                'id', 'ticket_id', 'sender_id', 'reply_to_id', 'sender_role', 'type', 'message',
                'edited_at', 'deleted_at', 'deleted_by_id', 'created_at', 'updated_at',
            ],
            'support_ticket_events' => [
                'ticket_id', 'actor_id', 'kind', 'from_status', 'to_status',
                'previous_admin_id', 'assigned_admin_id', 'created_at',
            ],
            'support_participants' => [
                'ticket_id', 'user_id', 'role', 'last_read_message_id', 'last_read_at',
                'last_seen_at', 'last_typing_at', 'created_at', 'updated_at',
            ],
            'support_attachments' => [
                'id', 'uuid', 'message_id', 'media_id', 'created_at', 'updated_at',
            ],
            'media_assets' => [
                'id', 'uuid', 'user_id', 'disk', 'path', 'original_name', 'mime_type',
                'size_bytes', 'kind', 'metadata', 'created_at', 'updated_at',
            ],
        ];

        foreach ($contracts as $table => $columns) {
            if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns)) {
                throw new RuntimeException("Target table {$table} is missing its required import contract.");
            }
        }
    }

    private function assertTargetEmpty(): void
    {
        foreach ([
            'support_tickets',
            'support_messages',
            'support_ticket_events',
            'support_participants',
            'support_attachments',
        ] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException("Target table {$table} must be empty before applying the legacy support import.");
            }
        }
    }

    private function legacyPublicId(int $legacyId): string
    {
        return 'LSPT'.str_pad((string) $legacyId, 22, '0', STR_PAD_LEFT);
    }

    private function ticketNumber(int $legacyId): string
    {
        return 'SUP-'.$legacyId;
    }

    private function normalizeCategory(mixed $value): string
    {
        $category = mb_strtolower(trim((string) $value));

        return self::CATEGORY_MAP[$category] ?? SupportTicket::CATEGORY_OTHER;
    }

    private function normalizeStatus(mixed $value): string
    {
        $status = mb_strtolower(trim((string) $value));

        if (! in_array($status, self::STATUS_VALUES, true)) {
            throw new RuntimeException('Legacy support ticket contains an unsupported status.');
        }

        return $status;
    }

    private function nullableStatus(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $status = trim((string) $value);

        return $status === '' ? null : $this->normalizeStatus($status);
    }

    private function normalizeRole(mixed $value): string
    {
        $role = mb_strtolower(trim((string) $value));

        return in_array($role, self::ROLE_VALUES, true) ? $role : SupportMessage::ROLE_SYSTEM;
    }

    /**
     * @param  array<int, string>  $targetUsers
     */
    private function targetUserId(array $targetUsers, mixed $value): ?int
    {
        $id = $this->nullablePositiveInt($value);

        return $id !== null && isset($targetUsers[$id]) ? $id : null;
    }

    private function preferredRole(string $current, string $candidate): string
    {
        $weights = [
            SupportMessage::ROLE_USER => 1,
            SupportMessage::ROLE_SYSTEM => 2,
            SupportMessage::ROLE_OPERATOR => 3,
            SupportMessage::ROLE_ADMIN => 4,
        ];

        return ($weights[$candidate] ?? 0) >= ($weights[$current] ?? 0) ? $candidate : $current;
    }

    private function normalizeLocale(mixed $locale): string
    {
        $locale = trim((string) $locale);

        return in_array($locale, ['uz', 'ru', 'de', 'es', 'en'], true) ? $locale : 'uz';
    }

    private function requiredText(mixed $value, string $label): string
    {
        $text = trim((string) $value);

        if ($text === '') {
            throw new RuntimeException("Legacy {$label} is blank.");
        }

        return $text;
    }

    private function positiveInt(mixed $value, string $label): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);

        if ($integer === false || $integer < 1) {
            throw new RuntimeException("Legacy {$label} is invalid.");
        }

        return $integer;
    }

    private function nullablePositiveInt(mixed $value): ?int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);

        return $integer === false || $integer < 1 ? null : $integer;
    }

    private function nullableDateTime(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($text, (string) config('app.timezone'))->toDateTimeString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function dateTimeOrCaptured(mixed $value): string
    {
        return $this->nullableDateTime($value) ?? $this->capturedAt->toDateTimeString();
    }

    private static function resolveUploadsPath(?string $path = null): string
    {
        $candidates = array_values(array_filter([
            $path,
            base_path('tmp/users_for_migrate/edugames.uz/storage'),
            base_path('tmp/users_for_migrate/uploads'),
        ]));

        foreach ($candidates as $candidate) {
            $resolved = $candidate;

            if (! File::isDirectory($resolved) && ! self::isAbsolutePath($resolved)) {
                $resolved = base_path($resolved);
            }

            if (File::isDirectory($resolved)) {
                return $resolved;
            }
        }

        return $path ?? base_path('tmp/users_for_migrate/edugames.uz/storage');
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    private function resolveAttachmentSourcePath(string $storagePath, string $storedName): ?string
    {
        $storagePath = trim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $storagePath), DIRECTORY_SEPARATOR);
        $storedName = trim($storedName);
        $candidates = [];

        if ($storagePath !== '') {
            $candidates[] = $this->uploadsPath.DIRECTORY_SEPARATOR.$storagePath;
            $candidates[] = $this->uploadsPath.DIRECTORY_SEPARATOR.'support'.DIRECTORY_SEPARATOR.$storagePath;
        }

        if ($storedName !== '') {
            $candidates[] = $this->uploadsPath.DIRECTORY_SEPARATOR.$storedName;
            $candidates[] = $this->uploadsPath.DIRECTORY_SEPARATOR.'support'.DIRECTORY_SEPARATOR.$storedName;
        }

        foreach ($candidates as $candidate) {
            if ($resolved = $this->containedUploadFile($candidate)) {
                return $resolved;
            }
        }

        if ($storedName === '') {
            return null;
        }

        $this->uploadsByName ??= collect(File::isDirectory($this->uploadsPath) ? File::allFiles($this->uploadsPath) : [])
            ->mapWithKeys(fn (\SplFileInfo $file): array => [$file->getFilename() => $file->getPathname()])
            ->all();

        $candidate = $this->uploadsByName[$storedName] ?? null;

        return is_string($candidate) ? $this->containedUploadFile($candidate) : null;
    }

    private function containedUploadFile(string $candidate): ?string
    {
        $base = realpath($this->uploadsPath);
        $path = realpath($candidate);

        if ($base === false || $path === false || ! is_file($path)) {
            return null;
        }

        $normalizedBase = rtrim(str_replace('\\', '/', $base), '/').'/';
        $normalizedPath = str_replace('\\', '/', $path);

        return str_starts_with($normalizedPath, $normalizedBase) ? $path : null;
    }

    private function detectedAttachmentMime(string $path): ?string
    {
        if (function_exists('mime_content_type')) {
            $mime = @mime_content_type($path);

            if (is_string($mime) && trim($mime) !== '') {
                return strtolower(trim($mime));
            }
        }

        $info = @getimagesize($path);

        return is_array($info) && ! empty($info['mime'])
            ? strtolower((string) $info['mime'])
            : null;
    }

    private function isAllowedAttachmentMime(string $mimeType): bool
    {
        $allowZip = (bool) config('support.attachments.allow_zip', false);

        return in_array($mimeType, UploadPolicy::attachmentMimetypes($allowZip), true);
    }

    private function actingUser(int $userId): User
    {
        $user = new User;
        $user->forceFill(['id' => $userId]);

        return $user;
    }

    private function mediaUploads(): MediaUploadService
    {
        return $this->mediaUploads ??= app(MediaUploadService::class);
    }
}
