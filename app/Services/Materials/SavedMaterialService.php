<?php

namespace App\Services\Materials;

use App\Jobs\RefreshSearchDocumentJob;
use App\Models\SavedItem;
use App\Models\SavedItemShareLink;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\GameContentService;
use App\Support\Localization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SavedMaterialService
{
    public const TYPES = ['crossword', 'worksheet', 'topic', 'math-crossword', 'presentation'];

    private ?array $presentationSubmitted = null;

    private ?string $presentationError = null;

    public const VISIBILITIES = [SavedItem::VISIBILITY_PRIVATE, SavedItem::VISIBILITY_PUBLIC];

    public const STATUSES = [SavedItem::STATUS_DRAFT, SavedItem::STATUS_PUBLISHED, SavedItem::STATUS_ARCHIVED];

    public const SORTS = ['latest', 'oldest', 'most_used', 'alphabetical', 'recently_opened'];

    public const DATE_RANGES = ['all', 'today', 'last_7_days', 'last_30_days', 'this_year'];

    public const PER_PAGE_OPTIONS = [10, 20, 30, 50, 100];

    /** Items per page on the saved and public material grids. */
    public const PAGE_SIZE = 24;

    /**
     * Hard ceiling for a crossword grid side. The generators cap at 46 before trimming
     * (MathCrosswordGeneratorService:238), so this only ever bounds a hostile payload:
     * width/height are client-supplied and feed array_fill.
     */
    private const MAX_GRID_DIMENSION = 100;

    public const BULK_ACTIONS = [
        'delete',
        'restore',
        'archive',
        'duplicate',
        'publish',
        'unpublish',
        'make_public',
        'make_private',
        'move_folder',
        'set_tags',
        'clear_tags',
    ];

    private ?bool $shareLinksTablePresent = null;

    public function __construct(
        private readonly DailyAnalyticsService $analytics,
        private readonly MaterialUsageService $usage,
    ) {}

    /**
     * The owner's saved materials, paginated. Replaces the old display cap that
     * silently hid everything past a fixed number of items.
     */
    public function listPaginated(User $user, ?string $type = null, ?int $perPage = null): LengthAwarePaginator
    {
        return SavedItem::query()
            ->where('user_id', $user->getKey())
            ->when($type, fn ($query) => $query->where('item_type', $type))
            ->whereNull('deleted_at')
            ->latest()
            ->with('user:id,name,is_verified')
            ->paginate($this->resolvePageSize($perPage))
            ->withQueryString()
            ->through(fn (SavedItem $item): array => $this->mapSummary($item));
    }

    public function dashboard(User $user, array $filters = []): array
    {
        $filters = $this->normalizeFilters($filters);
        $query = $this->queryForFilters($user, $filters);
        $paginator = $query->paginate(
            $filters['per_page'],
            ['*'],
            'page',
            $filters['page'],
        );

        $items = $paginator->getCollection()
            ->map(fn (SavedItem $item) => $this->mapSummary($item))
            ->values()
            ->all();

        return [
            'data' => $items,
            'meta' => [
                'filters' => $filters,
                'pagination' => [
                    'page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'count' => count($items),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                    'has_more' => $paginator->hasMorePages(),
                ],
                'stats' => $this->stats($user),
                'options' => $this->dashboardOptions($user),
                'recently_edited' => $this->recentlyEdited($user),
            ],
        ];
    }

    public function findForUser(User $user, SavedItem $savedItem): SavedItem
    {
        abort_unless((int) $savedItem->user_id === (int) $user->getKey(), 404);

        return $savedItem;
    }

    /**
     * Public browse feed: every user's public materials, visible to everyone
     * (guests included). Mirrors the share-link visibility rule — public and
     * not trashed — so a directly-browsed item behaves like a shared one.
     * Paginated so the catalog stays fully reachable.
     */
    public function publicFeedPaginated(?string $type = null, ?int $perPage = null): LengthAwarePaginator
    {
        return SavedItem::query()
            ->publiclyVisible()
            ->when(
                $type !== null && in_array($type, self::TYPES, true),
                fn ($query) => $query->where('item_type', $type),
            )
            ->whereNull('deleted_at')
            ->latest()
            ->with('user:id,name,is_verified')
            ->paginate($this->resolvePageSize($perPage))
            ->withQueryString()
            ->through(fn (SavedItem $item): array => $this->mapSummary($item) + [
                'public_view_url' => $this->publicViewUrl($item),
            ]);
    }

    private function resolvePageSize(?int $perPage): int
    {
        return max(1, min(100, $perPage ?? self::PAGE_SIZE));
    }

    /**
     * Resolve a material for read access. The owner may always view their own
     * item (even private/draft); everyone else may view it only when it is
     * public, not trashed and its author is not banned (content staff may). 404 (not 403) on mismatch to avoid disclosing
     * that a private item exists.
     */
    public function findForViewer(?User $user, SavedItem $savedItem): SavedItem
    {
        if ($user && (int) $savedItem->user_id === (int) $user->getKey()) {
            return $savedItem;
        }

        abort_if($savedItem->trashed(), 404);
        abort_unless(
            $savedItem->isPubliclyVisible()
                || ($savedItem->isHiddenByBan() && $user?->hasAdminPermission(config('admin.permissions.content_manage'))),
            404,
        );

        return $savedItem;
    }

    public function publicViewUrl(SavedItem $item): string
    {
        return Localization::path('/materials/public/'.$item->uuid);
    }

    public function save(User $user, string $type, string $title, array $payload, ?SavedItem $savedItem = null, array $options = []): SavedItem
    {
        abort_unless(in_array($type, self::TYPES, true), 422);

        $this->presentationSubmitted = $type === 'presentation' ? $payload : null;
        $this->presentationError = null;

        $record = $savedItem && (int) $savedItem->user_id === (int) $user->getKey()
            ? $savedItem
            : new SavedItem;

        $submittedWords = $this->submittedGridWords($payload);
        $payload = $this->normalizePayload($type, $payload);
        $this->validatePayload($type, $payload, $submittedWords);
        $metadata = $this->metadataFor($type, $payload);

        $previousStatus = $record->exists ? (string) $record->status : null;

        $record->fill([
            'uuid' => $record->uuid ?: (string) Str::uuid(),
            'user_id' => $user->getKey(),
            'item_type' => $type,
            'visibility' => $this->gatedVisibility(
                requestedVisibility: $options['visibility'] ?? $record->visibility,
                type: $type,
                payload: $payload,
                metadata: $metadata,
            ),
            'status' => $this->normalizeStatus($options['status'] ?? $record->status),
            'folder' => $this->normalizeFolder($options['folder'] ?? $record->folder),
            'tags' => $this->normalizeTags($options['tags'] ?? $record->tags ?? []),
            'title' => trim($title) !== '' ? trim($title) : $this->fallbackTitle($type, $metadata),
            'payload' => $payload,
            'metadata' => $metadata,
            'subject_name' => $this->nullableString($metadata['subject'] ?? $record->subject_name),
            'grade_label' => $this->nullableString($metadata['grade'] ?? $record->grade_label),
            'language' => $this->nullableString($metadata['language'] ?? $record->language),
        ]);
        $this->syncLifecycleColumns($record, $record->status);

        if ($record->status === SavedItem::STATUS_ARCHIVED
            || ($previousStatus === SavedItem::STATUS_PUBLISHED && $record->status === SavedItem::STATUS_DRAFT)) {
            $record->visibility = SavedItem::VISIBILITY_PRIVATE;
        }

        $record->save();

        if ($previousStatus !== null && $record->visibility === SavedItem::VISIBILITY_PRIVATE) {
            $this->revokeShareLinks($record);
        }

        $this->analytics->recordUserEvent(
            DailyAnalyticsService::EVENT_CONTENT_SAVE,
            $user,
            $type,
        );

        return $record->refresh();
    }

    public function delete(User $user, SavedItem $savedItem): void
    {
        $record = $this->findForUser($user, $savedItem);
        $this->revokeShareLinks($record);
        $record->delete();
    }

    public function update(User $user, SavedItem $savedItem, array $attributes): SavedItem
    {
        $record = $this->findForUser($user, $savedItem);

        if (array_key_exists('title', $attributes)) {
            $record->title = trim((string) $attributes['title']);
        }

        if (array_key_exists('visibility', $attributes)) {
            $gated = $this->gatedVisibility(
                requestedVisibility: $attributes['visibility'],
                type: (string) $record->item_type,
                payload: $this->normalizePayload((string) $record->item_type, (array) ($record->payload ?? [])),
                metadata: is_array($record->metadata) ? $record->metadata : [],
            );

            // Reject instead of silently downgrading: a caller that asked to
            // publish must not get a "visibility updated" success while the
            // item stays private. Mirrors the game hub's 422 on the same rule.
            if ($this->normalizeVisibility($attributes['visibility']) === SavedItem::VISIBILITY_PUBLIC
                && $gated !== SavedItem::VISIBILITY_PUBLIC) {
                throw ValidationException::withMessages([
                    'visibility' => __('materials.saved_manager.errors.public_requires_min', [
                        'min' => GameContentService::PUBLIC_MIN_ITEMS,
                    ]),
                ]);
            }

            $record->visibility = $gated;
        }

        if ($record->isDirty()) {
            $record->save();
        }

        if (array_key_exists('visibility', $attributes) && $record->visibility === SavedItem::VISIBILITY_PRIVATE) {
            $this->revokeShareLinks($record);
        }

        return $record->refresh();
    }

    public function touch(User $user, SavedItem $savedItem): void
    {
        $record = $this->findForUser($user, $savedItem);
        $record->forceFill([
            'views_count' => max(0, (int) $record->views_count) + 1,
            'last_opened_at' => now(),
        ])->save();
    }

    public function touchShared(SavedItem $savedItem): void
    {
        $openedAt = now();

        // A view is not an edit. `updated_at` is what the sitemap publishes as the public
        // listing's `lastmod`, so the counter moves through the query builder.
        SavedItem::query()->whereKey($savedItem->getKey())->toBase()->update([
            'views_count' => DB::raw('COALESCE(views_count, 0) + 1'),
            'last_opened_at' => $openedAt,
        ]);

        $savedItem->forceFill([
            'views_count' => max(0, (int) $savedItem->views_count) + 1,
            'last_opened_at' => $openedAt,
        ])->syncOriginal();
    }

    public function shareLink(User $user, SavedItem $savedItem, string $locale): array
    {
        $record = $this->findForUser($user, $savedItem);

        if ($this->normalizeVisibility($record->visibility) !== SavedItem::VISIBILITY_PUBLIC) {
            throw ValidationException::withMessages([
                'visibility' => __('materials.saved_manager.errors.share_requires_public'),
            ]);
        }

        $expiresAt = $this->shareLinkExpiresAt();

        if (! $this->shareLinksTableAvailable()) {
            return [
                'url' => $this->legacyShareUrl($record, $locale, $expiresAt),
                'expires_at' => $expiresAt?->toIso8601String(),
                'expires_at_label' => $expiresAt?->timezone(config('app.timezone'))->format('d.m.Y H:i')
                    ?? __('materials.saved_manager.permanent_expiry'),
            ];
        }

        $shareLink = $this->activeShareLink($record);

        if ($shareLink) {
            $shareLink->forceFill([
                'expires_at' => $expiresAt,
            ])->save();
        } else {
            $token = $this->generateShareToken();

            $shareLink = SavedItemShareLink::query()->create([
                'saved_item_id' => $record->getKey(),
                'user_id' => $user->getKey(),
                'token' => $token,
                'token_hash' => hash('sha256', $token),
                'expires_at' => $expiresAt,
            ]);
        }

        return [
            'url' => route('materials.shared.token', [
                'locale' => $locale,
                'shareToken' => $shareLink->token,
            ]),
            'expires_at' => $expiresAt?->toIso8601String(),
            'expires_at_label' => $expiresAt?->timezone(config('app.timezone'))->format('d.m.Y H:i')
                ?? __('materials.saved_manager.permanent_expiry'),
        ];
    }

    public function resolveSharedToken(string $token): SavedItemShareLink
    {
        abort_unless($this->shareLinksTableAvailable(), 404);

        $shareLink = SavedItemShareLink::query()
            ->with('savedItem')
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('revoked_at')
            ->first();

        abort_unless($shareLink instanceof SavedItemShareLink, 404);
        abort_if($shareLink->expires_at?->isPast(), 404);
        abort_unless($shareLink->savedItem instanceof SavedItem, 404);
        abort_if($shareLink->savedItem->trashed(), 404);
        abort_unless($shareLink->savedItem->isPubliclyVisible(), 404);

        return $shareLink;
    }

    public function touchSharedLink(SavedItemShareLink $shareLink): void
    {
        $shareLink->forceFill([
            'last_accessed_at' => now(),
        ])->save();

        $this->touchShared($shareLink->savedItem);
    }

    public function revokeShareLinks(SavedItem $savedItem): void
    {
        if (! $this->shareLinksTableAvailable()) {
            return;
        }

        SavedItemShareLink::query()
            ->where('saved_item_id', $savedItem->getKey())
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function revokeShareLinksOfUnshared(array $savedItemIds): void
    {
        if (! $this->shareLinksTableAvailable()) {
            return;
        }

        foreach (array_chunk($savedItemIds, 500) as $chunk) {
            SavedItemShareLink::query()
                ->whereIn('saved_item_id', $chunk)
                ->whereNull('revoked_at')
                ->whereNotIn('saved_item_id', SavedItem::query()
                    ->select('id')
                    ->whereIn('id', $chunk)
                    ->where('visibility', SavedItem::VISIBILITY_PUBLIC))
                ->update([
                    'revoked_at' => now(),
                    'updated_at' => now(),
                ]);
        }
    }

    public function bulkAction(User $user, string $action, array $selection = [], array $options = []): array
    {
        if (! in_array($action, self::BULK_ACTIONS, true)) {
            throw ValidationException::withMessages([
                'action' => __('materials.saved_dashboard.errors.invalid_action'),
            ]);
        }

        return DB::transaction(function () use ($user, $action, $selection, $options): array {
            $query = $this->selectionQuery($user, $selection);
            // Bulk paths mutate through the query builder, so no model event fires and the
            // public search document would keep serving a material that just went private.
            $touchedIds = (clone $query)->withoutGlobalScope(SoftDeletingScope::class)->pluck('id')->all();
            $affected = match ($action) {
                'delete' => $this->bulkDelete(clone $query),
                'restore' => $this->bulkRestore(clone $query),
                'archive' => $this->bulkUpdateStatus(clone $query, SavedItem::STATUS_ARCHIVED),
                'duplicate' => $this->bulkDuplicate($user, clone $query),
                'publish' => $this->bulkUpdateStatus(clone $query, SavedItem::STATUS_PUBLISHED),
                'unpublish' => $this->bulkUpdateStatus(clone $query, SavedItem::STATUS_DRAFT),
                'make_public' => $this->bulkUpdateVisibility(clone $query, SavedItem::VISIBILITY_PUBLIC),
                'make_private' => $this->bulkUpdateVisibility(clone $query, SavedItem::VISIBILITY_PRIVATE),
                'move_folder' => $this->bulkUpdateFolder(clone $query, $options['folder'] ?? null),
                'set_tags' => $this->bulkUpdateTags(clone $query, $options['tags'] ?? []),
                'clear_tags' => $this->bulkUpdateTags(clone $query, []),
            };

            if (in_array($action, ['delete', 'archive', 'unpublish', 'make_private', 'make_public'], true)) {
                $this->revokeShareLinksOfUnshared($touchedIds);
            }

            foreach ($touchedIds as $touchedId) {
                RefreshSearchDocumentJob::dispatch(SavedItem::class, (int) $touchedId)->afterCommit();
            }

            return [
                'affected' => $affected,
                'message' => $this->bulkActionMessage($action, $affected),
            ];
        });
    }

    public function export(User $user, array $selection = []): array
    {
        $query = $this->selectionQuery($user, $selection)
            ->orderByDesc('updated_at')
            ->with('user:id,name,email');

        $items = $query->get()->map(function (SavedItem $item): array {
            return [
                'uuid' => (string) $item->uuid,
                'type' => (string) $item->item_type,
                'title' => (string) $item->title,
                'visibility' => $this->normalizeVisibility($item->visibility),
                'status' => $this->effectiveStatus($item),
                'folder' => $this->nullableString($item->folder),
                'tags' => $this->normalizeTags($item->tags ?? []),
                'subject' => $this->nullableString($item->subject_name),
                'grade' => $this->nullableString($item->grade_label),
                'language' => $this->nullableString($item->language),
                'views_count' => (int) $item->views_count,
                'created_at' => optional($item->created_at)?->toIso8601String(),
                'updated_at' => optional($item->updated_at)?->toIso8601String(),
                'last_opened_at' => optional($item->last_opened_at)?->toIso8601String(),
                'author' => [
                    'name' => (string) ($item->user?->name ?? ''),
                    'email' => (string) ($item->user?->email ?? ''),
                ],
                'metadata' => $item->metadata ?? [],
                'payload' => $this->normalizePayload((string) $item->item_type, (array) ($item->payload ?? [])),
            ];
        })->values()->all();

        return [
            'exported_at' => now()->toIso8601String(),
            'count' => count($items),
            'items' => $items,
        ];
    }

    public function mapSummary(SavedItem $item): array
    {
        $metadata = is_array($item->metadata) ? $item->metadata : [];
        $effectiveStatus = $this->effectiveStatus($item);

        return [
            'uuid' => (string) $item->uuid,
            'type' => (string) $item->item_type,
            'type_label' => __('materials.types.'.$item->item_type),
            'title' => (string) $item->title,
            'visibility' => $this->normalizeVisibility($item->visibility),
            'visibility_label' => __('materials.saved_dashboard.visibility.'.($item->visibility ?: SavedItem::VISIBILITY_PRIVATE)),
            'status' => $effectiveStatus,
            'status_label' => __('materials.saved_dashboard.statuses.'.$effectiveStatus),
            'folder' => $this->nullableString($item->folder),
            'tags' => $this->normalizeTags($item->tags ?? []),
            'metadata' => $metadata,
            'summary' => $this->buildSummaryFor((string) $item->item_type, $metadata),
            'subject' => $this->nullableString($item->subject_name ?: ($metadata['subject'] ?? null)),
            'grade' => $this->nullableString($item->grade_label ?: ($metadata['grade'] ?? null)),
            'language' => $this->nullableString($item->language ?: ($metadata['language'] ?? null)),
            'views_count' => (int) $item->views_count,
            'view_url' => $this->viewUrl($item),
            'created_at' => optional($item->created_at)?->toIso8601String(),
            'created_at_label' => optional($item->created_at)?->format('d.m.Y H:i'),
            'updated_at' => optional($item->updated_at)?->toIso8601String(),
            'updated_at_label' => optional($item->updated_at)?->format('d.m.Y H:i'),
            'last_opened_at' => optional($item->last_opened_at)?->toIso8601String(),
            'last_opened_at_label' => optional($item->last_opened_at)?->format('d.m.Y H:i'),
            'author' => [
                'name' => (string) ($item->user === null ? __('games.deleted_author') : $item->user->name),
                'is_verified' => $item->user !== null && (bool) $item->user->is_verified,
            ],
            'is_trashed' => $item->trashed(),
        ];
    }

    public function mapMutationDelta(SavedItem $item): array
    {
        return [
            'uuid' => (string) $item->uuid,
            'title' => (string) $item->title,
            'visibility' => $this->normalizeVisibility($item->visibility),
            'updated_at' => optional($item->updated_at)?->toIso8601String(),
            'updated_at_label' => optional($item->updated_at)?->format('d.m.Y H:i'),
        ];
    }

    public function mapDetail(SavedItem $item): array
    {
        $payload = $this->normalizePayload((string) $item->item_type, (array) ($item->payload ?? []));
        $mapped = $this->mapSummary($item);
        $mapped['payload'] = $payload;

        return $mapped;
    }

    /**
     * What a public or share-link visitor may read. `mapDetail` is the owner's own
     * dashboard shape and carries the owner's filing (folder, tags, status,
     * visibility), their reading activity (last_opened_at) and the internal row id;
     * none of that describes the material, so none of it crosses to a visitor.
     */
    public function mapPublicDetail(SavedItem $item): array
    {
        $public = array_intersect_key($this->mapSummary($item), array_flip([
            'uuid', 'type', 'type_label', 'title', 'summary',
            'subject', 'grade', 'language', 'views_count',
            'created_at', 'created_at_label', 'author',
        ]));

        $public['payload'] = $this->normalizePayload((string) $item->item_type, (array) ($item->payload ?? []));

        return $public;
    }

    public function map(SavedItem $item): array
    {
        return $this->mapDetail($item);
    }

    public function crosswordLayoutIssues(array $payload, string $type = 'crossword'): array
    {
        $stored = data_get($payload, 'data') ?: data_get($payload, 'crossword') ?: $payload;
        $storedWords = array_values(array_filter((array) data_get($stored, 'grid.words', []), 'is_array'));
        $renderedWords = array_values(array_filter((array) data_get($this->normalizePayload($type, $payload), 'data.grid.words', []), 'is_array'));

        if ($type === 'math-crossword') {
            return [
                'length_mismatches' => $this->mathCrosswordLengthMismatches($storedWords),
                'stored_conflicts' => $this->mathCrosswordConflicts($storedWords),
                'rendered_conflicts' => $this->mathCrosswordConflicts($renderedWords),
                'letter_token_words' => 0,
            ];
        }

        return [
            'length_mismatches' => CrosswordLayout::lengthMismatches($storedWords),
            'stored_conflicts' => CrosswordLayout::conflicts($storedWords),
            'rendered_conflicts' => CrosswordLayout::conflicts($renderedWords),
            'letter_token_words' => count(array_filter(
                $storedWords,
                fn (array $word): bool => CrosswordLayout::wordTokens($word) !== CrosswordLayout::tokens((string) ($word['word'] ?? '')),
            )),
        ];
    }

    public function viewUrl(SavedItem $item): string
    {
        return Localization::path('/materials/'.$item->item_type.'/'.$item->uuid);
    }

    private function stats(User $user): array
    {
        $stats = SavedItem::query()
            ->withTrashed()
            ->where('user_id', $user->getKey())
            ->selectRaw(
                'COUNT(*) as total,
                COALESCE(SUM(CASE WHEN deleted_at IS NOT NULL THEN 1 ELSE 0 END), 0) as trashed,
                COALESCE(SUM(CASE WHEN deleted_at IS NULL AND status = ? THEN 1 ELSE 0 END), 0) as draft,
                COALESCE(SUM(CASE WHEN deleted_at IS NULL AND status = ? THEN 1 ELSE 0 END), 0) as published,
                COALESCE(SUM(CASE WHEN deleted_at IS NULL AND status = ? THEN 1 ELSE 0 END), 0) as archived,
                COALESCE(SUM(CASE WHEN deleted_at IS NULL AND visibility = ? THEN 1 ELSE 0 END), 0) as public_count,
                COALESCE(SUM(CASE WHEN deleted_at IS NULL AND visibility = ? THEN 1 ELSE 0 END), 0) as private_count,
                COALESCE(SUM(CASE WHEN deleted_at IS NULL THEN views_count ELSE 0 END), 0) as views',
                [
                    SavedItem::STATUS_DRAFT,
                    SavedItem::STATUS_PUBLISHED,
                    SavedItem::STATUS_ARCHIVED,
                    SavedItem::VISIBILITY_PUBLIC,
                    SavedItem::VISIBILITY_PRIVATE,
                ],
            )
            ->first();

        if ($stats === null) {
            return [
                'total' => 0,
                'active' => 0,
                'draft' => 0,
                'published' => 0,
                'archived' => 0,
                'trash' => 0,
                'public' => 0,
                'private' => 0,
                'views' => 0,
            ];
        }

        $total = (int) $stats->total;
        $trashed = (int) $stats->trashed;

        return [
            'total' => $total,
            'active' => max(0, $total - $trashed),
            'draft' => (int) $stats->draft,
            'published' => (int) $stats->published,
            'archived' => (int) $stats->archived,
            'trash' => $trashed,
            'public' => (int) $stats->public_count,
            'private' => (int) $stats->private_count,
            'views' => (int) $stats->views,
        ];
    }

    private function recentlyEdited(User $user): array
    {
        return SavedItem::query()
            ->where('user_id', $user->getKey())
            ->whereNull('deleted_at')
            ->latest('updated_at')
            ->limit(3)
            ->with('user:id,name')
            ->get()
            ->map(fn (SavedItem $item): array => [
                'uuid' => (string) $item->uuid,
                'title' => (string) $item->title,
                'type' => (string) $item->item_type,
                'type_label' => __('materials.types.'.$item->item_type),
                'updated_at_label' => optional($item->updated_at)?->format('d.m.Y H:i'),
                'view_url' => $this->viewUrl($item),
            ])
            ->values()
            ->all();
    }

    private function dashboardOptions(User $user): array
    {
        $query = SavedItem::query()->withTrashed()->where('user_id', $user->getKey());

        return [
            'types' => collect(self::TYPES)
                ->map(fn (string $type): array => ['value' => $type, 'label' => __('materials.types.'.$type)])
                ->values()
                ->all(),
            'statuses' => [
                ['value' => 'all', 'label' => __('materials.saved_dashboard.filters.all_statuses')],
                ['value' => SavedItem::STATUS_DRAFT, 'label' => __('materials.saved_dashboard.statuses.'.SavedItem::STATUS_DRAFT)],
                ['value' => SavedItem::STATUS_PUBLISHED, 'label' => __('materials.saved_dashboard.statuses.'.SavedItem::STATUS_PUBLISHED)],
                ['value' => SavedItem::STATUS_ARCHIVED, 'label' => __('materials.saved_dashboard.statuses.'.SavedItem::STATUS_ARCHIVED)],
                ['value' => 'trash', 'label' => __('materials.saved_dashboard.statuses.trash')],
            ],
            'visibilities' => [
                ['value' => 'all', 'label' => __('materials.saved_dashboard.filters.all_visibility')],
                ['value' => SavedItem::VISIBILITY_PRIVATE, 'label' => __('materials.saved_dashboard.visibility.'.SavedItem::VISIBILITY_PRIVATE)],
                ['value' => SavedItem::VISIBILITY_PUBLIC, 'label' => __('materials.saved_dashboard.visibility.'.SavedItem::VISIBILITY_PUBLIC)],
            ],
            'sorts' => [
                ['value' => 'latest', 'label' => __('materials.saved_dashboard.sort.latest')],
                ['value' => 'oldest', 'label' => __('materials.saved_dashboard.sort.oldest')],
                ['value' => 'most_used', 'label' => __('materials.saved_dashboard.sort.most_used')],
                ['value' => 'alphabetical', 'label' => __('materials.saved_dashboard.sort.alphabetical')],
                ['value' => 'recently_opened', 'label' => __('materials.saved_dashboard.sort.recently_opened')],
            ],
            'date_ranges' => [
                ['value' => 'all', 'label' => __('materials.saved_dashboard.filters.any_date')],
                ['value' => 'today', 'label' => __('materials.saved_dashboard.filters.today')],
                ['value' => 'last_7_days', 'label' => __('materials.saved_dashboard.filters.last_7_days')],
                ['value' => 'last_30_days', 'label' => __('materials.saved_dashboard.filters.last_30_days')],
                ['value' => 'this_year', 'label' => __('materials.saved_dashboard.filters.this_year')],
            ],
            'per_page' => self::PER_PAGE_OPTIONS,
            'subjects' => $this->distinctOptions(clone $query, 'subject_name'),
            'grades' => $this->distinctOptions(clone $query, 'grade_label'),
            'folders' => $this->distinctOptions(clone $query, 'folder'),
            'tags' => $this->distinctTags(clone $query),
        ];
    }

    private function queryForFilters(User $user, array $filters): Builder
    {
        $query = SavedItem::query()
            ->withTrashed()
            ->with('user:id,name')
            ->where('user_id', $user->getKey());

        if ($filters['status'] === 'trash') {
            $query->onlyTrashed();
        } else {
            $query->whereNull('deleted_at');

            if ($filters['status'] !== 'all') {
                $query->where('status', $filters['status']);
            }
        }

        if ($filters['type'] !== 'all') {
            $query->where('item_type', $filters['type']);
        }

        if ($filters['visibility'] !== 'all') {
            $query->where('visibility', $filters['visibility']);
        }

        if ($filters['subject'] !== '') {
            $query->where('subject_name', $filters['subject']);
        }

        if ($filters['grade'] !== '') {
            $query->where('grade_label', $filters['grade']);
        }

        if ($filters['folder'] !== '') {
            $query->where('folder', $filters['folder']);
        }

        $search = $this->nullableString($filters['search']);
        if ($search !== null) {
            $like = '%'.$this->escapeLike($search).'%';
            $query->where(function (Builder $builder) use ($like): void {
                $builder->where('title', 'like', $like)
                    ->orWhere('subject_name', 'like', $like)
                    ->orWhere('grade_label', 'like', $like)
                    ->orWhere('folder', 'like', $like)
                    ->orWhere('item_type', 'like', $like);
            });
        }

        $this->applyDateFilter($query, $filters['date_range']);
        $this->applySort($query, $filters['sort']);

        return $query;
    }

    private function normalizeFilters(array $filters): array
    {
        $perPage = (int) ($filters['per_page'] ?? 20);
        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = 20;
        }

        $status = (string) ($filters['status'] ?? 'all');
        if (! in_array($status, array_merge(['all', 'trash'], self::STATUSES), true)) {
            $status = 'all';
        }

        $type = (string) ($filters['type'] ?? 'all');
        if (! in_array($type, array_merge(['all'], self::TYPES), true)) {
            $type = 'all';
        }

        $visibility = (string) ($filters['visibility'] ?? 'all');
        if (! in_array($visibility, array_merge(['all'], self::VISIBILITIES), true)) {
            $visibility = 'all';
        }

        $sort = (string) ($filters['sort'] ?? 'latest');
        if (! in_array($sort, self::SORTS, true)) {
            $sort = 'latest';
        }

        $dateRange = (string) ($filters['date_range'] ?? 'all');
        if (! in_array($dateRange, self::DATE_RANGES, true)) {
            $dateRange = 'all';
        }

        return [
            'search' => $this->nullableString($filters['search'] ?? '') ?? '',
            'type' => $type,
            'status' => $status,
            'visibility' => $visibility,
            'subject' => $this->nullableString($filters['subject'] ?? '') ?? '',
            'grade' => $this->nullableString($filters['grade'] ?? '') ?? '',
            'folder' => $this->nullableString($filters['folder'] ?? '') ?? '',
            'date_range' => $dateRange,
            'sort' => $sort,
            'page' => max(1, (int) ($filters['page'] ?? 1)),
            'per_page' => $perPage,
        ];
    }

    private function selectionQuery(User $user, array $selection): Builder
    {
        $scope = ($selection['scope'] ?? 'items') === 'filtered' ? 'filtered' : 'items';

        if ($scope === 'filtered') {
            return $this->queryForFilters($user, $this->normalizeFilters($selection['filters'] ?? []));
        }

        $uuids = collect($selection['uuids'] ?? [])
            ->filter(fn ($value): bool => is_string($value) && preg_match('/^[0-9a-fA-F-]{36}$/', $value) === 1)
            ->unique()
            ->values()
            ->all();

        if ($uuids === []) {
            throw ValidationException::withMessages([
                'uuids' => __('materials.saved_dashboard.errors.selection_required'),
            ]);
        }

        return SavedItem::query()
            ->withTrashed()
            ->where('user_id', $user->getKey())
            ->whereIn('uuid', $uuids);
    }

    private function distinctOptions(Builder $query, string $column): array
    {
        return $query
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->distinct()
            ->orderBy($column)
            ->pluck($column)
            ->filter(fn ($value): bool => is_string($value) && trim($value) !== '')
            ->map(fn (string $value): array => ['value' => $value, 'label' => $value])
            ->values()
            ->all();
    }

    private function distinctTags(Builder $query): array
    {
        return $query
            ->whereNotNull('tags')
            ->pluck('tags')
            ->flatMap(function ($value): array {
                $tags = is_array($value)
                    ? $value
                    : (is_string($value) ? (json_decode($value, true) ?: []) : []);

                return collect($tags)
                    ->filter(fn ($tag): bool => is_string($tag) && trim($tag) !== '')
                    ->map(fn (string $tag): string => trim($tag))
                    ->values()
                    ->all();
            })
            ->unique()
            ->sort()
            ->values()
            ->map(fn (string $tag): array => ['value' => $tag, 'label' => $tag])
            ->all();
    }

    private function applyDateFilter(Builder $query, string $dateRange): void
    {
        match ($dateRange) {
            'today' => $query->whereDate('updated_at', now()->toDateString()),
            'last_7_days' => $query->where('updated_at', '>=', now()->subDays(7)),
            'last_30_days' => $query->where('updated_at', '>=', now()->subDays(30)),
            'this_year' => $query->whereYear('updated_at', now()->year),
            default => null,
        };
    }

    private function applySort(Builder $query, string $sort): void
    {
        match ($sort) {
            'oldest' => $query->orderBy('created_at')->orderBy('id', 'desc'),
            'most_used' => $query->orderByDesc('views_count')->orderByDesc('updated_at')->orderBy('id', 'desc'),
            'alphabetical' => $query->orderBy('title')->orderBy('id', 'desc'),
            'recently_opened' => $query->orderByDesc('last_opened_at')->orderByDesc('updated_at')->orderBy('id', 'desc'),
            default => $query->orderByDesc('updated_at')->orderBy('id', 'desc'),
        };
    }

    private function bulkDelete(Builder $query): int
    {
        $trashed = (clone $query)->onlyTrashed()->count();
        $all = (clone $query)->count();

        if ($all > 0 && $trashed === $all) {
            return $query->reorder()->forceDelete();
        }

        return $query
            ->whereNull('deleted_at')
            ->reorder()
            ->update([
                'deleted_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function bulkRestore(Builder $query): int
    {
        return $query
            ->onlyTrashed()
            ->reorder()
            ->restore();
    }

    private function bulkUpdateStatus(Builder $query, string $status): int
    {
        $status = $this->normalizeStatus($status);
        $payload = [
            'status' => $status,
            'updated_at' => now(),
            'published_at' => $status === SavedItem::STATUS_PUBLISHED ? now() : null,
            'archived_at' => $status === SavedItem::STATUS_ARCHIVED ? now() : null,
        ];

        if ($status !== SavedItem::STATUS_PUBLISHED) {
            $payload['visibility'] = SavedItem::VISIBILITY_PRIVATE;
        }

        return $query
            ->whereNull('deleted_at')
            ->reorder()
            ->update($payload);
    }

    private function bulkDuplicate(User $user, Builder $query): int
    {
        $count = 0;

        $maxId = (int) (clone $query)->whereNull('deleted_at')->max('id');

        if ($maxId === 0) {
            return $count;
        }

        $query
            ->whereNull('deleted_at')
            ->where('id', '<=', $maxId)
            ->reorder()
            ->orderBy('id')
            ->chunkById(100, function ($items) use ($user, &$count): void {
                foreach ($items as $item) {
                    if (! $item instanceof SavedItem) {
                        continue;
                    }

                    $this->usage->consume($user, $this->usage->featureKeyForItemType((string) $item->item_type));

                    $copy = $item->replicate([
                        'uuid',
                        'views_count',
                        'last_opened_at',
                        'published_at',
                        'archived_at',
                        'deleted_at',
                        'created_at',
                        'updated_at',
                    ]);
                    $copy->uuid = (string) Str::uuid();
                    $copy->user_id = $user->getKey();
                    $copy->title = $this->duplicateTitle($item->title);
                    $copy->visibility = SavedItem::VISIBILITY_PRIVATE;
                    $copy->status = SavedItem::STATUS_DRAFT;
                    $copy->folder = $item->folder;
                    $copy->tags = $this->normalizeTags($item->tags ?? []);
                    $copy->views_count = 0;
                    $copy->last_opened_at = null;
                    $copy->published_at = null;
                    $copy->archived_at = null;
                    $copy->deleted_at = null;
                    $copy->save();
                    $count++;
                }
            });

        return $count;
    }

    private function bulkUpdateVisibility(Builder $query, string $visibility): int
    {
        $normalized = $this->normalizeVisibility($visibility);

        if ($normalized === SavedItem::VISIBILITY_PRIVATE) {
            return $query
                ->whereNull('deleted_at')
                ->reorder()
                ->update([
                    'visibility' => $normalized,
                    'updated_at' => now(),
                ]);
        }

        $affected = 0;

        $query
            ->whereNull('deleted_at')
            ->reorder()
            ->orderBy('id')
            ->chunkById(100, function ($items) use (&$affected): void {
                foreach ($items as $item) {
                    if (! $item instanceof SavedItem) {
                        continue;
                    }

                    $targetVisibility = $this->gatedVisibility(
                        requestedVisibility: SavedItem::VISIBILITY_PUBLIC,
                        type: (string) $item->item_type,
                        payload: $this->normalizePayload((string) $item->item_type, (array) ($item->payload ?? [])),
                        metadata: is_array($item->metadata) ? $item->metadata : [],
                    );

                    if ($item->visibility === $targetVisibility) {
                        continue;
                    }

                    $item->forceFill([
                        'visibility' => $targetVisibility,
                        'updated_at' => now(),
                    ])->save();
                    $affected++;
                }
            });

        return $affected;
    }

    private function bulkUpdateFolder(Builder $query, mixed $folder): int
    {
        return $query
            ->whereNull('deleted_at')
            ->reorder()
            ->update([
                'folder' => $this->normalizeFolder($folder),
                'updated_at' => now(),
            ]);
    }

    private function bulkUpdateTags(Builder $query, mixed $tags): int
    {
        $normalized = $this->normalizeTags($tags);
        $affected = 0;

        $query
            ->whereNull('deleted_at')
            ->reorder()
            ->orderBy('id')
            ->chunkById(100, function ($items) use ($normalized, &$affected): void {
                foreach ($items as $item) {
                    if (! $item instanceof SavedItem) {
                        continue;
                    }

                    $item->forceFill([
                        'tags' => $normalized,
                        'updated_at' => now(),
                    ])->save();
                    $affected++;
                }
            });

        return $affected;
    }

    private function bulkActionMessage(string $action, int $affected): string
    {
        return trans('materials.saved_dashboard.messages.'.$action, ['count' => $affected]);
    }

    private function effectiveStatus(SavedItem $item): string
    {
        if ($item->trashed()) {
            return 'trash';
        }

        return $this->normalizeStatus($item->status);
    }

    private function summaryFor(string $type, array $metadata): string
    {
        return $this->buildSummaryFor($type, $metadata);
    }

    private function normalizeVisibility(mixed $value): string
    {
        return in_array($value, self::VISIBILITIES, true)
            ? (string) $value
            : SavedItem::VISIBILITY_PRIVATE;
    }

    private function gatedVisibility(mixed $requestedVisibility, string $type, array $payload, array $metadata): string
    {
        $normalized = $this->normalizeVisibility($requestedVisibility);

        if ($normalized !== SavedItem::VISIBILITY_PUBLIC) {
            return SavedItem::VISIBILITY_PRIVATE;
        }

        return $this->publicItemCount($type, $payload, $metadata) < GameContentService::PUBLIC_MIN_ITEMS
            ? SavedItem::VISIBILITY_PRIVATE
            : SavedItem::VISIBILITY_PUBLIC;
    }

    private function normalizeStatus(mixed $value): string
    {
        return in_array($value, self::STATUSES, true)
            ? (string) $value
            : SavedItem::STATUS_DRAFT;
    }

    private function normalizeFolder(mixed $value): ?string
    {
        return $this->nullableString($value);
    }

    private function normalizeTags(mixed $value): array
    {
        $items = is_array($value) ? $value : [];

        return collect($items)
            ->filter(fn ($tag): bool => is_string($tag) && trim($tag) !== '')
            ->map(fn (string $tag): string => Str::limit(trim($tag), 32, ''))
            ->unique()
            ->values()
            ->take(16)
            ->all();
    }

    private function syncLifecycleColumns(SavedItem $record, string $status): void
    {
        if ($status === SavedItem::STATUS_PUBLISHED && ! $record->published_at) {
            $record->published_at = now();
        }

        if ($status !== SavedItem::STATUS_PUBLISHED) {
            $record->published_at = null;
        }

        if ($status === SavedItem::STATUS_ARCHIVED && ! $record->archived_at) {
            $record->archived_at = now();
        }

        if ($status !== SavedItem::STATUS_ARCHIVED) {
            $record->archived_at = null;
        }
    }

    private function shareLinkExpiresAt()
    {
        // Admin-managed value: a non-positive entry clamps to the default window
        // rather than minting a permanent bearer URL.
        $days = (int) config('edugames.materials.share_links.default_days', 30);

        return now()->addDays($days > 0 ? $days : 30);
    }

    private function activeShareLink(SavedItem $savedItem): ?SavedItemShareLink
    {
        if (! $this->shareLinksTableAvailable()) {
            return null;
        }

        return SavedItemShareLink::query()
            ->where('saved_item_id', $savedItem->getKey())
            ->whereNull('revoked_at')
            ->where(function (Builder $query): void {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->latest('id')
            ->first();
    }

    private function generateShareToken(): string
    {
        $bytes = max(16, min(64, (int) config('edugames.materials.share_links.token_bytes', 24)));

        do {
            $token = rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
        } while (SavedItemShareLink::query()->where('token_hash', hash('sha256', $token))->exists());

        return $token;
    }

    private function legacyShareUrl(SavedItem $savedItem, string $locale, mixed $expiresAt): string
    {
        $parameters = [
            'locale' => $locale,
            'savedItem' => (string) $savedItem->uuid,
            'v' => 'legacy',
        ];

        return $expiresAt
            ? URL::temporarySignedRoute('materials.shared', $expiresAt, $parameters)
            : URL::signedRoute('materials.shared', $parameters);
    }

    private function shareLinksTableAvailable(): bool
    {
        return $this->shareLinksTablePresent ??= \App\Support\DatabaseReadiness::table('saved_item_share_links', 'saved_item_share_links');
    }

    private function buildSummaryFor(string $type, array $metadata): string
    {
        $operationKeys = collect((array) ($metadata['operations'] ?? []))
            ->filter(fn ($value) => is_string($value) && $value !== '');
        $operationLabel = $operationKeys->isNotEmpty()
            ? $operationKeys->map(fn ($value) => __('materials.operations.'.$value))->implode(', ')
            : (isset($metadata['operation']) ? __('materials.operations.'.$metadata['operation']) : null);

        return collect([
            $metadata['subject'] ?? null,
            $metadata['grade'] ?? null,
            isset($metadata['digits']) ? __('materials.digits').': '.$metadata['digits'] : null,
            $operationLabel,
            $type === 'crossword' && isset($metadata['wordCount']) ? __('materials.word_count').': '.$metadata['wordCount'] : null,
            $type === 'topic' && isset($metadata['taskCount']) ? __('materials.task_count').': '.$metadata['taskCount'] : null,
            $type === 'presentation' && isset($metadata['slideCount']) ? (string) $metadata['slideCount'] : null,
        ])->filter()->implode(' • ');
    }

    private function duplicateTitle(string $title): string
    {
        $base = trim($title) !== '' ? trim($title) : __('materials.saved_dashboard.copy_fallback');

        return Str::limit($base.' '.__('materials.saved_dashboard.copy_suffix'), 180, '');
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' ? $value : null;
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }

    private function metadataFor(string $type, array $payload): array
    {
        $data = $payload['data'] ?? $payload;
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];

        return match ($type) {
            'crossword' => [
                'topic' => $metadata['topic'] ?? null,
                'wordCount' => $metadata['wordCount'] ?? null,
                'placedWordCount' => $metadata['placedWordCount'] ?? null,
                'generatedAt' => $metadata['generatedAt'] ?? now()->toIso8601String(),
            ],
            'worksheet' => [
                'topic' => $metadata['topic'] ?? __('materials.worksheet_title'),
                'operation' => $metadata['operation'] ?? data_get($data, 'config.operation'),
                'operations' => $metadata['operations'] ?? data_get($data, 'config.operations'),
                'problemCount' => $metadata['problemCount'] ?? count((array) data_get($data, 'problems', [])),
                'generatedAt' => $metadata['generatedAt'] ?? now()->toIso8601String(),
            ],
            'math-crossword' => [
                'topic' => $metadata['topic'] ?? __('materials.math_crossword_title'),
                'questionCount' => $metadata['questionCount'] ?? count((array) data_get($data, 'grid.words', [])),
                'operations' => $metadata['operations'] ?? data_get($data, 'config.operations'),
                'digits' => $metadata['digits'] ?? data_get($data, 'config.digits'),
                'hideMode' => $metadata['hideMode'] ?? data_get($data, 'config.hide_mode'),
                'generatedAt' => $metadata['generatedAt'] ?? now()->toIso8601String(),
            ],
            'topic' => [
                'topic' => $metadata['topic'] ?? data_get($data, 'config.topic_name'),
                'subject' => $metadata['subject'] ?? data_get($data, 'config.subject_name'),
                'grade' => $metadata['grade'] ?? data_get($data, 'config.grade_label'),
                'language' => $metadata['language'] ?? data_get($data, 'config.language'),
                'taskCount' => $metadata['taskCount'] ?? count((array) data_get($data, 'tasks', [])),
                'generatedAt' => $metadata['generatedAt'] ?? now()->toIso8601String(),
            ],
            'presentation' => [
                'topic' => $data['topic'] ?? ($data['title'] ?? null),
                'subject' => $data['subject'] ?? data_get($data, 'deck.meta.subject'),
                'grade' => $data['grade'] ?? data_get($data, 'deck.meta.grade'),
                'language' => $data['lang'] ?? data_get($data, 'deck.meta.lang'),
                'slideCount' => (int) ($data['slide_count'] ?? count((array) data_get($data, 'deck.slides', []))),
                'generatedAt' => $data['created_at'] ?? now()->toIso8601String(),
            ],
            default => $metadata,
        };
    }

    private function publicItemCount(string $type, array $payload, array $metadata): int
    {
        $data = $payload['data'] ?? $payload;

        return match ($type) {
            'crossword' => max(
                (int) ($metadata['placedWordCount'] ?? 0),
                (int) ($metadata['wordCount'] ?? 0),
                count((array) data_get($data, 'grid.words', [])),
            ),
            'worksheet' => max(
                (int) ($metadata['problemCount'] ?? 0),
                count((array) data_get($data, 'problems', [])),
            ),
            'topic' => max(
                (int) ($metadata['taskCount'] ?? 0),
                count((array) data_get($data, 'tasks', [])),
            ),
            'math-crossword' => max(
                (int) ($metadata['questionCount'] ?? 0),
                count((array) data_get($data, 'grid.words', [])),
            ),
            default => 0,
        };
    }

    private function normalizePayload(string $type, array $payload): array
    {
        if ($type === 'presentation') {
            return $this->normalizePresentationPayload($payload);
        }

        if (! in_array($type, ['crossword', 'math-crossword'], true)) {
            return $payload;
        }

        $data = data_get($payload, 'data') ?: data_get($payload, 'crossword') ?: $payload;
        if (! is_array($data)) {
            return $payload;
        }

        $words = data_get($data, 'grid.words', []);
        if ((! is_array($words) || $words === []) && is_array(data_get($payload, 'builder.custom_words'))) {
            $legacyWords = [];
            foreach ((array) data_get($payload, 'builder.custom_words', []) as $index => $customWord) {
                if (! is_array($customWord) || trim((string) ($customWord['word'] ?? '')) === '') {
                    continue;
                }
                $legacyWords[] = [
                    'number' => $index + 1,
                    'direction' => 'across',
                    'x' => 0,
                    'y' => $index,
                    'word' => strtoupper(trim((string) $customWord['word'])),
                    'clue' => trim((string) ($customWord['clue'] ?? $customWord['word'])),
                    'length' => count(CrosswordLayout::tokens((string) $customWord['word'])),
                ];
            }

            if ($legacyWords !== []) {
                data_set($data, 'grid.words', $legacyWords);
                $words = $legacyWords;
            }
        }
        if (is_array($words)) {
            $across = [];
            $down = [];
            foreach ($words as $word) {
                if (! is_array($word)) {
                    continue;
                }
                $entry = [
                    'number' => (int) ($word['number'] ?? 0),
                    'clue' => (string) ($word['clue'] ?? ''),
                    'word' => (string) ($word['word'] ?? ''),
                ];
                if (($word['direction'] ?? '') === 'down') {
                    $down[] = $entry;
                } else {
                    $across[] = $entry;
                }
            }
            usort($across, fn (array $a, array $b): int => $a['number'] <=> $b['number']);
            usort($down, fn (array $a, array $b): int => $a['number'] <=> $b['number']);
            $data['clues'] = ['across' => $across, 'down' => $down];
        }

        if ($type === 'math-crossword') {
            $this->normalizeMathCrosswordGrid($data);
        } else {
            $this->normalizeCrosswordGrid($data);
        }
        $payload['data'] = $data;

        return $payload;
    }

    private function boundedGridDimension(int $value): int
    {
        return max(1, min(self::MAX_GRID_DIMENSION, $value));
    }

    private function normalizeCrosswordGrid(array &$data): void
    {
        $words = data_get($data, 'grid.words', []);
        if (! is_array($words) || $words === []) {
            return;
        }

        $cells = data_get($data, 'grid.cells', []);
        $height = $this->boundedGridDimension((int) (data_get($data, 'grid.height') ?: (is_array($cells) ? count($cells) : 1)));
        $width = $this->boundedGridDimension((int) (data_get($data, 'grid.width') ?: (is_array($cells[0] ?? null) ? count($cells[0]) : 1)));

        foreach ($words as $index => $word) {
            if (! is_array($word) || ($word['direction'] ?? null) !== 'down') {
                continue;
            }

            $tokens = CrosswordLayout::wordTokens($word);
            if ($tokens === []) {
                continue;
            }

            $placement = $this->bestDownPlacement($cells, (int) ($word['x'] ?? 0), (int) ($word['y'] ?? 0), $tokens, $height);

            if ($placement !== null && CrosswordLayout::downStartFitsCrossings($words, $index, $placement)) {
                $words[$index]['y'] = $placement;
            }
        }

        $next = array_fill(0, $height, array_fill(0, $width, null));
        foreach ($words as $word) {
            if (! is_array($word)) {
                continue;
            }

            foreach (CrosswordLayout::wordCells($word) as [$x, $y, $token]) {
                if ($y >= 0 && $y < $height && $x >= 0 && $x < $width) {
                    $next[$y][$x] = $token;
                }
            }
        }

        data_set($data, 'grid.width', $width);
        data_set($data, 'grid.height', $height);
        data_set($data, 'grid.words', array_values($words));
        data_set($data, 'grid.cells', $next);
    }

    private function normalizeMathCrosswordGrid(array &$data): void
    {
        $words = data_get($data, 'grid.words', []);
        if (! is_array($words) || $words === []) {
            return;
        }

        $computedWidth = 1;
        $computedHeight = 1;

        foreach ($words as $word) {
            if (! is_array($word)) {
                continue;
            }

            $tokens = $this->splitMathCrosswordTokens((string) ($word['word'] ?? ''));
            $length = count($tokens);
            $x = max(0, (int) ($word['x'] ?? 0));
            $y = max(0, (int) ($word['y'] ?? 0));
            $direction = ($word['direction'] ?? 'across') === 'down' ? 'down' : 'across';

            if ($direction === 'down') {
                $computedWidth = max($computedWidth, $x + 1);
                $computedHeight = max($computedHeight, $y + $length);
            } else {
                $computedWidth = max($computedWidth, $x + $length);
                $computedHeight = max($computedHeight, $y + 1);
            }
        }

        $width = $this->boundedGridDimension(max($computedWidth, (int) (data_get($data, 'grid.width') ?: 1)));
        $height = $this->boundedGridDimension(max($computedHeight, (int) (data_get($data, 'grid.height') ?: 1)));
        $next = array_fill(0, $height, array_fill(0, $width, null));

        foreach ($words as &$word) {
            if (! is_array($word)) {
                continue;
            }

            $tokens = $this->splitMathCrosswordTokens((string) ($word['word'] ?? ''));
            $direction = ($word['direction'] ?? 'across') === 'down' ? 'down' : 'across';
            $word['direction'] = $direction;
            $word['length'] = count($tokens);

            foreach ($tokens as $index => $token) {
                $x = $direction === 'down'
                    ? (int) ($word['x'] ?? 0)
                    : (int) ($word['x'] ?? 0) + $index;
                $y = $direction === 'down'
                    ? (int) ($word['y'] ?? 0) + $index
                    : (int) ($word['y'] ?? 0);

                if ($y >= 0 && $y < $height && $x >= 0 && $x < $width) {
                    $next[$y][$x] = $token;
                }
            }
        }
        unset($word);

        data_set($data, 'grid.width', $width);
        data_set($data, 'grid.height', $height);
        data_set($data, 'grid.words', array_values($words));
        $existingHiddenCells = (array) data_get($data, 'grid.hiddenCells', []);
        data_set(
            $data,
            'grid.hiddenCells',
            $existingHiddenCells === []
                ? []
                : $this->normalizeMathCrosswordHiddenCells($words, $existingHiddenCells)
        );
        data_set($data, 'grid.cells', $next);
    }

    private function splitMathCrosswordTokens(string $value): array
    {
        preg_match_all('/\d+|_+|[^\d_]/u', str_replace(' ', '', trim($value)), $matches);

        return $matches[0] ?? [];
    }

    private function normalizeMathCrosswordHiddenCells(array $words, array $hiddenCells): array
    {
        $fromClues = [];

        foreach ($words as $word) {
            if (! is_array($word)) {
                continue;
            }

            $wordTokens = $this->splitMathCrosswordTokens((string) ($word['word'] ?? ''));
            $clueTokens = $this->splitMathCrosswordTokens((string) ($word['clue'] ?? ''));

            foreach ($wordTokens as $index => $token) {
                if (! ctype_digit($token)) {
                    continue;
                }

                $clueToken = $clueTokens[$index] ?? null;
                if ($clueToken === null || ! preg_match('/^_+$/', $clueToken)) {
                    continue;
                }

                $x = ($word['direction'] ?? 'across') === 'down'
                    ? (int) ($word['x'] ?? 0)
                    : (int) ($word['x'] ?? 0) + $index;
                $y = ($word['direction'] ?? 'across') === 'down'
                    ? (int) ($word['y'] ?? 0) + $index
                    : (int) ($word['y'] ?? 0);

                $fromClues["{$y}:{$x}"] = "{$y}:{$x}";
            }
        }

        if ($fromClues !== []) {
            return array_values($fromClues);
        }

        return collect($hiddenCells)
            ->filter(fn ($cell): bool => is_string($cell) && preg_match('/^\d+:\d+$/', $cell) === 1)
            ->unique()
            ->values()
            ->all();
    }

    private function bestDownPlacement(array $cells, int $x, int $currentY, array $tokens, int $height): ?int
    {
        $length = count($tokens);
        if ($length === 0 || $x < 0 || $height < $length) {
            return null;
        }

        $currentScore = $this->scoreDownStart($cells, $x, $currentY, $tokens, $height);
        $bestForward = ['start' => $currentY, 'score' => $currentScore];
        $bestReverse = ['start' => $currentY, 'score' => 0];

        for ($startY = 0; $startY <= $height - $length; $startY++) {
            $forwardScore = $this->scoreDownStart($cells, $x, $startY, $tokens, $height);
            if ($this->isBetterDownCandidate($forwardScore, $startY, $bestForward, $currentY)) {
                $bestForward = ['start' => $startY, 'score' => $forwardScore];
            }

            $reverseScore = $this->scoreDownReverseStart($cells, $x, $startY, $tokens, $height);
            if ($this->isBetterDownCandidate($reverseScore, $startY, $bestReverse, $currentY)) {
                $bestReverse = ['start' => $startY, 'score' => $reverseScore];
            }
        }

        $threshold = min($length, 3);
        $overflowsDownward = $currentY < 0 || $currentY + $length > $height;

        if ($bestReverse['score'] >= $threshold && $bestReverse['score'] > $bestForward['score']) {
            return $bestReverse['start'];
        }

        if ($bestForward['score'] >= $threshold && ($overflowsDownward || $bestForward['score'] > $currentScore || $bestForward['start'] !== $currentY)) {
            return $bestForward['start'];
        }

        $legacyTop = $currentY + 1 - $length;
        $legacyScore = $this->scoreUpFrom($cells, $x, $currentY, $tokens);
        if ($legacyTop >= 0 && $legacyScore >= $threshold && ($overflowsDownward || $legacyScore > $currentScore)) {
            return $legacyTop;
        }

        if ($overflowsDownward) {
            return max(0, min($currentY, $height - $length));
        }

        return null;
    }

    private function isBetterDownCandidate(int $score, int $startY, array $best, int $currentY): bool
    {
        if ($score !== $best['score']) {
            return $score > $best['score'];
        }

        if ($startY === $currentY && $best['start'] !== $currentY) {
            return true;
        }

        return abs($startY - $currentY) < abs($best['start'] - $currentY);
    }

    private function scoreDownStart(array $cells, int $x, int $startY, array $tokens, int $height): int
    {
        if ($startY < 0 || $startY + count($tokens) > $height) {
            return 0;
        }

        $score = 0;
        foreach ($tokens as $index => $token) {
            if ($this->cellToken($cells, $startY + $index, $x) === $token) {
                $score++;
            }
        }

        return $score;
    }

    private function scoreDownReverseStart(array $cells, int $x, int $startY, array $tokens, int $height): int
    {
        if ($startY < 0 || $startY + count($tokens) > $height) {
            return 0;
        }

        $score = 0;
        $length = count($tokens);
        foreach ($tokens as $index => $token) {
            if ($this->cellToken($cells, $startY + $index, $x) === $tokens[$length - 1 - $index]) {
                $score++;
            }
        }

        return $score;
    }

    private function scoreUpFrom(array $cells, int $x, int $bottomY, array $tokens): int
    {
        if ($bottomY - count($tokens) + 1 < 0) {
            return 0;
        }

        $score = 0;
        foreach ($tokens as $index => $token) {
            if ($this->cellToken($cells, $bottomY - $index, $x) === $token) {
                $score++;
            }
        }

        return $score;
    }

    private function cellToken(array $cells, int $row, int $col): ?string
    {
        return CrosswordLayout::normalizeCell($cells[$row][$col] ?? null);
    }

    private function submittedGridWords(array $payload): array
    {
        $data = data_get($payload, 'data') ?: data_get($payload, 'crossword') ?: $payload;
        $words = is_array($data) ? data_get($data, 'grid.words', []) : [];

        return is_array($words) ? $words : [];
    }

    private function mathCrosswordLengthMismatches(array $words): array
    {
        $mismatches = [];

        foreach ($words as $index => $word) {
            if (! is_array($word) || ! is_numeric($word['length'] ?? null) || (int) $word['length'] < 1) {
                continue;
            }

            $cells = count($this->splitMathCrosswordTokens((string) ($word['word'] ?? '')));

            if ((int) $word['length'] !== $cells) {
                $mismatches[] = [
                    'index' => $index,
                    'number' => (int) ($word['number'] ?? 0),
                    'direction' => (string) ($word['direction'] ?? ''),
                    'word' => (string) ($word['word'] ?? ''),
                    'length' => (int) $word['length'],
                    'cells' => $cells,
                ];
            }
        }

        return $mismatches;
    }

    private function mathCrosswordConflicts(array $words): array
    {
        $cells = [];

        foreach ($words as $index => $word) {
            if (! is_array($word)) {
                continue;
            }

            $down = ($word['direction'] ?? null) === 'down';
            $x = (int) ($word['x'] ?? 0);
            $y = (int) ($word['y'] ?? 0);

            foreach ($this->splitMathCrosswordTokens((string) ($word['word'] ?? '')) as $offset => $token) {
                $cellX = $down ? $x : $x + $offset;
                $cellY = $down ? $y + $offset : $y;
                $cells["{$cellX}:{$cellY}"]['x'] = $cellX;
                $cells["{$cellX}:{$cellY}"]['y'] = $cellY;
                $cells["{$cellX}:{$cellY}"]['entries'][] = [
                    'index' => $index,
                    'number' => (int) ($word['number'] ?? 0),
                    'direction' => (string) ($word['direction'] ?? ''),
                    'word' => (string) ($word['word'] ?? ''),
                    'letter' => $token,
                ];
            }
        }

        return array_values(array_filter(
            $cells,
            fn (array $cell): bool => count(array_unique(array_column($cell['entries'], 'letter'))) > 1,
        ));
    }

    private function validatePayload(string $type, array $payload, array $submittedWords): void
    {
        if (in_array($type, ['crossword', 'math-crossword'], true)) {
            $words = data_get($payload, 'data.grid.words', []);
            if (! is_array($words) || count($words) < 1) {
                throw ValidationException::withMessages([
                    'payload' => $type === 'math-crossword'
                        ? __('materials.errors.invalid_math_crossword_payload')
                        : __('materials.errors.invalid_crossword_payload'),
                ]);
            }

            foreach ($words as $word) {
                if (! is_array($word)
                    || ! in_array($word['direction'] ?? null, ['across', 'down'], true)
                    || trim((string) ($word['word'] ?? '')) === ''
                    || trim((string) ($word['clue'] ?? '')) === ''
                    || ! is_numeric($word['x'] ?? null)
                    || ! is_numeric($word['y'] ?? null)) {
                    throw ValidationException::withMessages([
                        'payload' => $type === 'math-crossword'
                            ? __('materials.errors.invalid_math_crossword_payload')
                            : __('materials.errors.invalid_crossword_payload'),
                    ]);
                }
            }

            if ($type === 'crossword' && CrosswordLayout::lengthMismatches($words) !== []) {
                throw ValidationException::withMessages(['payload' => __('materials.errors.length_mismatch')]);
            }

            if ($type === 'crossword' && CrosswordLayout::conflicts($words) !== []) {
                throw ValidationException::withMessages(['payload' => __('materials.errors.intersection_mismatch')]);
            }

            if ($type === 'math-crossword') {
                $hiddenCells = data_get($payload, 'data.grid.hiddenCells', []);

                if (! is_array($hiddenCells) || count($hiddenCells) < 1) {
                    throw ValidationException::withMessages([
                        'payload' => __('materials.errors.invalid_math_crossword_payload'),
                    ]);
                }

                if ($this->mathCrosswordLengthMismatches($submittedWords) !== []) {
                    throw ValidationException::withMessages(['payload' => __('materials.errors.math_length_mismatch')]);
                }

                if ($this->mathCrosswordConflicts($words) !== []) {
                    throw ValidationException::withMessages(['payload' => __('materials.errors.math_intersection_mismatch')]);
                }
            }
        }

        if ($type === 'topic' && count((array) data_get($payload, 'data.tasks', [])) < 1) {
            throw ValidationException::withMessages(['payload' => __('materials.errors.invalid_topic_payload')]);
        }

        if ($type === 'presentation') {
            $this->validatePresentationPayload($payload);
        }
    }

    private function fallbackTitle(string $type, array $metadata): string
    {
        $topic = trim((string) ($metadata['topic'] ?? ''));

        if ($topic !== '') {
            return $topic;
        }

        return match ($type) {
            'worksheet' => __('materials.worksheet_default_title'),
            'math-crossword' => __('materials.math_crossword_default_title'),
            'topic' => __('materials.topic_default_title'),
            'presentation' => __('materials.presentation_default_title'),
            default => __('materials.crossword_default_title'),
        };
    }

    /**
     * @param  array<string, mixed>  $storedPayload
     * @param  array<string, mixed>  $submittedPayload
     * @return array<string, mixed>
     */
    public function rewritePresentationAnswers(array $storedPayload, array $submittedPayload): array
    {
        $storedSlides = data_get($storedPayload, 'data.deck.slides', []);
        $slides = data_get($submittedPayload, 'data.deck.slides');
        if (! is_array($slides) || ! is_array($storedSlides)) {
            return $submittedPayload;
        }

        foreach ($slides as $index => &$slide) {
            if (! is_array($slide) || ($slide['layout'] ?? null) !== 'quiz' || ! is_array($slide['questions'] ?? null)) {
                continue;
            }

            $storedQuestions = data_get($storedSlides, $index.'.questions', []);
            if (! is_array($storedQuestions)) {
                continue;
            }

            foreach ($slide['questions'] as $questionIndex => &$question) {
                if (! is_array($question)) {
                    continue;
                }

                $stored = $storedQuestions[$questionIndex] ?? null;
                $storedOptions = is_array($stored) ? ($stored['options'] ?? null) : null;
                $submittedOptions = $question['options'] ?? null;
                if (! is_array($stored) || ! is_array($storedOptions) || ! is_array($submittedOptions)) {
                    continue;
                }

                $storedAnswer = $stored['answer'] ?? null;
                foreach ($storedOptions as $optionIndex => $option) {
                    if ($option === $storedAnswer && array_key_exists($optionIndex, $submittedOptions) && $submittedOptions[$optionIndex] !== $option) {
                        $question['answer'] = $submittedOptions[$optionIndex];
                    }
                }
            }
            unset($question);
        }
        unset($slide);

        data_set($submittedPayload, 'data.deck.slides', $slides);

        return $submittedPayload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizePresentationPayload(array $payload): array
    {
        require_once app_path('Services/Presentation/DeckEngine.php');

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $slides = data_get($data, 'deck.slides');
        if (! is_array($slides)) {
            $this->presentationError = (string) __('materials.errors.invalid_presentation_payload');

            return [
                'version' => $payload['version'] ?? 1,
                'data' => $data,
            ];
        }

        $request = [
            'topic' => (string) ($data['topic'] ?? ''),
            'brief' => (string) ($data['brief'] ?? ''),
            'slide_count' => (int) ($data['slide_count'] ?? count($slides)),
        ];

        try {
            $normalized = deck_normalize_slides(['slides' => $this->shieldAngles($slides)], $request);
            $data['deck']['slides'] = $this->unshieldAngles($normalized);
            $data['slide_count'] = count($normalized);
            if (isset($normalized[0]['title']) && is_string($normalized[0]['title']) && $normalized[0]['title'] !== '') {
                $data['title'] = $normalized[0]['title'];
            }
        } catch (\DeckValidationException $exception) {
            $this->presentationError = $exception->getMessage();
        }

        return [
            'version' => $payload['version'] ?? 1,
            'data' => $data,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function validatePresentationPayload(array $payload): void
    {
        if ($this->presentationError !== null) {
            throw ValidationException::withMessages(['payload' => $this->presentationError]);
        }

        $submittedSlides = data_get($this->presentationSubmitted, 'data.deck.slides', []);
        $normalizedSlides = data_get($payload, 'data.deck.slides', []);
        if (! is_array($submittedSlides)) {
            throw ValidationException::withMessages(['payload' => __('materials.errors.invalid_presentation_payload')]);
        }

        foreach ($submittedSlides as $index => $slide) {
            if (! is_array($slide) || ($slide['layout'] ?? null) !== 'quiz') {
                continue;
            }

            foreach ((array) ($slide['questions'] ?? []) as $questionIndex => $question) {
                if (! is_array($question) || ! is_array($question['options'] ?? null) || count($question['options']) !== 4) {
                    continue;
                }

                $options = data_get($normalizedSlides, $index.'.questions.'.$questionIndex.'.options');
                if (! is_array($options) || count($options) !== 4) {
                    throw ValidationException::withMessages(['payload' => __('materials.errors.invalid_presentation_payload')]);
                }
            }
        }
    }

    private function shieldAngles(mixed $value): mixed
    {
        if (is_string($value)) {
            return str_replace(['<', '>'], ["\u{E000}", "\u{E001}"], $value);
        }

        if (! is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            $value[$key] = $this->shieldAngles($item);
        }

        return $value;
    }

    private function unshieldAngles(mixed $value): mixed
    {
        if (is_string($value)) {
            return str_replace(["\u{E000}", "\u{E001}"], ['<', '>'], $value);
        }

        if (! is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            $value[$key] = $this->unshieldAngles($item);
        }

        return $value;
    }
}
