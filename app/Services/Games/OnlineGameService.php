<?php

namespace App\Services\Games;

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\OnlineGameRoomReport;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Lang;
use Symfony\Component\HttpFoundation\IpUtils;

class OnlineGameService
{
    private const GUEST_SESSION_KEY = 'game_online_guest_id';

    /**
     * The browser translates a realtime refusal by looking its Uzbek sentence up in
     * the `js` map (translateText() in resources/game-online/script.js), so the wire
     * string these endpoints hand the Node server is pinned to that locale. The
     * internal API is the stateless `api` group and carries no request locale, so
     * rendering in app.locale would show one locale's sentence to all five.
     */
    public const CLIENT_SOURCE_LOCALE = 'uz';

    public function __construct(
        private readonly GameContentService $games,
    ) {}

    /**
     * Extra claims are added after the standard ones and never replace them; a claim may
     * be a list or a nested array, because the payload is serialised with json_encode.
     *
     * @param  array<string, mixed>  $claims
     */
    public function buildSocketToken(
        Request $request,
        ?User $user = null,
        ?int $ttlSeconds = null,
        ?string $tokenSecret = null,
        string $audience = 'online-game',
        array $claims = [],
    ): string {
        $secret = trim((string) ($tokenSecret ?? config('edugames.game_online.token_secret', config('edugames.legacy.csrf_key', ''))));

        if ($secret === '') {
            throw new \RuntimeException('Realtime token secret is not configured.');
        }

        $configuredTtl = (int) config(
            $audience === 'online-quiz' ? 'edugames.online_quiz.token_ttl_seconds' : 'edugames.game_online.token_ttl_seconds',
            300,
        );
        $ttlSeconds = min(300, max(120, $ttlSeconds ?? $configuredTtl));
        $now = now()->timestamp;
        $userId = (int) ($user?->getAuthIdentifier() ?? 0);
        $username = trim((string) ($user?->username ?: $user?->name ?: ''));
        $role = 'guest';
        $supportAdmin = false;

        if ($userId > 0) {
            $role = $user->hasAdminAccess() ? 'admin' : 'user';
            // Support-queue access is a distinct capability from generic admin access;
            // the realtime server trusts only this scoped flag, never `role`.
            $supportAdmin = $this->userCanAccessSupportQueue($user);
        } else {
            $username = '';
        }

        $payload = [
            'uid' => $userId > 0 ? $userId : 0,
            'uname' => mb_substr($username, 0, 64),
            'role' => mb_substr($role, 0, 32),
            'support_admin' => $supportAdmin,
            'sid' => $this->sessionDigest($request, $secret),
            'gid' => mb_substr($this->guestIdentity($request), 0, 64),
            'iat' => $now,
            'exp' => $now + $ttlSeconds,
            'nonce' => bin2hex(random_bytes(8)),
            'aud' => $audience,
            'purpose' => 'socket-auth',
        ];
        $payload += $claims;

        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (! is_string($payloadJson)) {
            $payloadJson = '{}';
        }

        $payloadPart = $this->base64UrlEncode($payloadJson);
        $signature = hash_hmac('sha256', $payloadPart, $secret);

        return $payloadPart.'.'.$signature;
    }

    // Matched by sessionIsActive() in realtime/lib/socket-token.cjs, which digests the
    // user's sessions.id rows with the same secret; page JavaScript never sees the raw id.
    private function sessionDigest(Request $request, string $secret): string
    {
        $sessionId = (string) $request->session()->getId();

        if ($sessionId === '') {
            return '';
        }

        return hash_hmac('sha256', $sessionId, $secret);
    }

    private function userCanAccessSupportQueue(User $user): bool
    {
        foreach (['support_view', 'support_reply', 'support_assign'] as $permission) {
            if ($user->hasAdminPermission((string) config('admin.permissions.'.$permission))) {
                return true;
            }
        }

        return false;
    }

    public function socketUrl(): string
    {
        $configured = rtrim(trim((string) config('edugames.game_online.socket_url', '')), '/');

        if ($configured !== '') {
            return $configured;
        }

        $host = trim((string) config('edugames.game_online.host', ''));
        $port = (int) config('edugames.game_online.port', 0);
        if ($host === '' || $port <= 0) {
            return '';
        }

        // The config key always exists (env() yields null when unset), so config()'s default
        // argument can never fire — an https site would fall through to http and the browser
        // would block the socket as mixed content.
        $scheme = trim((string) config('edugames.game_online.socket_scheme'))
            ?: (parse_url($this->appUrl(), PHP_URL_SCHEME) ?: 'http');

        $defaultPort = $scheme === 'https' ? 443 : 80;
        $suffix = $port === $defaultPort ? '' : ':'.$port;

        return sprintf('%s://%s%s', $scheme, $host, $suffix);
    }

    public function socketPath(): string
    {
        $path = trim((string) config('edugames.game_online.socket_path', '/socket.io'));

        if ($path === '') {
            return '/socket.io';
        }

        return str_starts_with($path, '/') ? $path : '/'.$path;
    }

    public function appUrl(): string
    {
        return rtrim(trim((string) config('edugames.game_online.app_url', config('app.url', ''))), '/');
    }

    public function authorizeInternalRequest(Request $request): void
    {
        $expected = trim((string) config('edugames.game_online.internal_secret', ''));
        $provided = trim((string) $request->header('X-Game-Online-Secret', ''));

        abort_if($expected === '' || $provided === '' || ! hash_equals($expected, $provided), 403);

        // Defence in depth: if an IP allowlist is configured, the shared secret is
        // no longer enough on its own — the caller must also come from a trusted
        // address. An empty allowlist keeps the secret-only behaviour.
        $allowlist = $this->internalAllowlist();
        if ($allowlist !== []) {
            abort_unless(IpUtils::checkIp((string) $request->ip(), $allowlist), 403);
        }
    }

    /**
     * @return array<int, string>
     */
    private function internalAllowlist(): array
    {
        $raw = config('edugames.game_online.internal_allowlist', '');
        $list = is_array($raw)
            ? $raw
            : preg_split('/[\s,]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter(
            array_map(static fn ($ip): string => trim((string) $ip), $list ?: []),
            static fn (string $ip): bool => $ip !== '',
        ));
    }

    /**
     * The room's visibility partitions the cache: a private-room lookup must never
     * warm the entry a public-room lookup then reads.
     */
    public static function catalogCacheKey(int $userId, bool $publicRoom): string
    {
        return sprintf('online-game:catalog:user:%d:%s', $userId, $publicRoom ? 'public' : 'private');
    }

    public static function questionBundleCacheKey(int $contentSetId, int $userId, bool $publicRoom): string
    {
        return sprintf('online-game:set:%d:user:%d:%s', $contentSetId, $userId, $publicRoom ? 'public' : 'private');
    }

    /**
     * Renders an internal-API refusal in CLIENT_SOURCE_LOCALE. The literal locale is
     * what keeps the cached bundle locale-invariant: partitioning the cache by locale
     * would give questionBundleCacheKey() a second writer and leave every flush site
     * forgetting keys nothing writes.
     */
    public static function clientRefusal(string $key): string
    {
        $message = Lang::get($key, [], self::CLIENT_SOURCE_LOCALE);

        return is_string($message) ? $message : $key;
    }

    /**
     * @return array<int, array{id:int,uuid:string,title:string,language:string,visibility:string,questionCount:int,updatedAt:?string}>
     */
    public function catalogForUser(User $user, bool $publicRoom = false): array
    {
        $cacheKey = self::catalogCacheKey((int) $user->getKey(), $publicRoom);

        return Cache::remember($cacheKey, now()->addMinutes(2), function () use ($user, $publicRoom): array {
            return ContentSet::query()
                ->where('owner_id', $user->getKey())
                ->where('type', GameContentService::SET_TYPE)
                ->where('status', 'published')
                ->when(
                    $publicRoom,
                    fn ($query) => $query->where('visibility', GameContentService::VISIBILITY_PUBLIC),
                )
                ->latest('updated_at')
                ->with([
                    'items.options' => fn ($query) => $query->orderBy('sort_order'),
                ])
                ->limit(200)
                ->get()
                ->filter(fn (ContentSet $set): bool => $this->games->supportsGame($set, GameContentService::GAME_TUG_OF_WAR))
                ->map(function (ContentSet $set): array {
                    return [
                        'id' => (int) $set->getKey(),
                        'uuid' => (string) $set->uuid,
                        'title' => trim((string) $set->title) ?: 'Savollar to\'plami',
                        // The stateless api group carries no request locale, so
                        // app()->getLocale() here would advertise every unset set
                        // as the app default. An unknown language stays unknown.
                        'language' => (string) ($set->language ?: ''),
                        // Anything but an exact "public" is reported as private, so the
                        // host modal marks an ineligible set before submit rather than
                        // reading an absent value as eligible.
                        'visibility' => (string) $set->visibility === GameContentService::VISIBILITY_PUBLIC
                            ? GameContentService::VISIBILITY_PUBLIC
                            : GameContentService::VISIBILITY_PRIVATE,
                        'questionCount' => $this->countOnlineQuestions($set),
                        'updatedAt' => optional($set->updated_at)?->toIso8601String(),
                    ];
                })
                ->filter(fn (array $set): bool => $set['questionCount'] >= 2)
                ->values()
                ->all();
        });
    }

    /**
     * @return array{ok:true,subject:array{id:int,name:string,uuid:string,language:string},questions:array<int,array<string,mixed>>}|array{ok:false,error:string}
     */
    public function questionBundleForUser(User $user, int $contentSetId, bool $publicRoom = false): array
    {
        $cacheKey = self::questionBundleCacheKey($contentSetId, (int) $user->getKey(), $publicRoom);

        return Cache::remember($cacheKey, now()->addMinutes(2), function () use ($user, $contentSetId, $publicRoom): array {
            return $this->buildQuestionBundle($user, $contentSetId, $publicRoom);
        });
    }

    /**
     * @return array{ok:true,subject:array{id:int,name:string,uuid:string,language:string},questions:array<int,array<string,mixed>>}|array{ok:false,error:string}
     */
    private function buildQuestionBundle(User $user, int $contentSetId, bool $publicRoom): array
    {
        $set = ContentSet::query()
            ->whereKey($contentSetId)
            ->where('owner_id', $user->getKey())
            ->where('type', GameContentService::SET_TYPE)
            ->where('status', 'published')
            ->with([
                'items.options' => fn ($query) => $query->orderBy('sort_order'),
                'items.media',
            ])
            ->first();

        if (! $set || ! $this->games->supportsGame($set, GameContentService::GAME_TUG_OF_WAR)) {
            return ['ok' => false, 'error' => self::clientRefusal('online-game.errors.set_not_found')];
        }

        // A public room shows the set to a stranger, so only a public set may back one.
        if ($publicRoom && (string) $set->visibility !== GameContentService::VISIBILITY_PUBLIC) {
            return ['ok' => false, 'error' => self::clientRefusal('online-game.errors.set_not_public')];
        }

        $questions = $this->onlineQuestions($set);

        if (count($questions) < 2) {
            return ['ok' => false, 'error' => self::clientRefusal('online-game.errors.too_few_questions')];
        }

        return [
            'ok' => true,
            'subject' => [
                'id' => (int) $set->getKey(),
                'name' => trim((string) $set->title) ?: 'Savollar to\'plami',
                'uuid' => (string) $set->uuid,
                'language' => (string) ($set->language ?: ''),
            ],
            'questions' => $questions,
        ];
    }

    private function guestIdentity(Request $request): string
    {
        $session = $request->session();
        $value = trim((string) $session->get(self::GUEST_SESSION_KEY, ''));

        if ($value !== '') {
            return $value;
        }

        $value = bin2hex(random_bytes(12));
        $session->put(self::GUEST_SESSION_KEY, $value);
        $session->save();

        return $value;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * @return array<int, array{id:int,text:string,correct:string,options:array<int,string>,imageUrl?:string}>
     */
    private function onlineQuestions(ContentSet $set): array
    {
        $set->loadMissing([
            'items.options' => fn ($query) => $query->orderBy('sort_order'),
            'items.media',
        ]);

        return $set->items
            ->sortBy('sort_order')
            ->map(fn (ContentItem $item): ?array => $this->presentOnlineQuestion($set, $item))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return array{id:int,text:string,correct:string,options:array<int,string>,imageUrl?:string,imageUnavailable?:bool}|null
     */
    private function presentOnlineQuestion(ContentSet $set, ContentItem $item): ?array
    {
        $core = $this->onlineQuestionCore($item);
        if ($core === null) {
            return null;
        }

        $payload = [
            'id' => (int) $item->getKey(),
            'text' => $core['text'],
            'correct' => $core['correct'],
            'options' => $this->limitOptions($core['texts'], $core['correct']),
        ];

        $imageUrl = $this->games->questionImageUrl($item->media, $set, $set->language ?: app()->getLocale());
        if (is_string($imageUrl) && $imageUrl !== '') {
            $payload['imageUrl'] = $imageUrl;
        } elseif ($this->games->mediaIsUnusable($item->media)) {
            $payload['imageUnavailable'] = true;
        }

        return $payload;
    }

    private function countOnlineQuestions(ContentSet $set): int
    {
        $set->loadMissing([
            'items.options' => fn ($query) => $query->orderBy('sort_order'),
        ]);

        return $set->items
            ->filter(fn (ContentItem $item): bool => $this->onlineQuestionCore($item) !== null)
            ->count();
    }

    /**
     * @return array{text:string,correct:string,texts:Collection<int,string>}|null
     */
    private function onlineQuestionCore(ContentItem $item): ?array
    {
        $question = trim(preg_replace('/\s+/u', ' ', (string) $item->prompt) ?? '');
        if ($question === '') {
            return null;
        }

        /** @var Collection<int, ContentItemOption> $options */
        $options = $item->options->sortBy('sort_order')->values();
        $correct = $options
            ->first(fn (ContentItemOption $option): bool => (bool) $option->is_correct);

        if (! $correct) {
            return null;
        }

        /** @var Collection<int, string> $texts */
        $texts = $options
            ->map(fn (ContentItemOption $option): string => trim((string) $option->text))
            ->filter(fn (string $text): bool => $text !== '')
            ->unique(null, true)
            ->values();

        $correctText = trim((string) $correct->text);
        if ($correctText === '' || $texts->count() < 2 || ! $texts->containsStrict($correctText)) {
            return null;
        }

        return [
            'text' => $question,
            'correct' => $correctText,
            'texts' => $texts,
        ];
    }

    /**
     * Persist a public-room abuse report (O-92). The realtime process may call
     * this over the internal secret, or write the same columns itself.
     *
     * @return array{ok: true, id: int}|array{ok: false, error: string}
     */
    public function storeRoomReport(Request $request): array
    {
        $reporterUserId = (int) $request->integer('reporter_user_id');
        $reportedUserId = (int) $request->integer('reported_user_id');
        $roomCode = strtoupper(trim((string) $request->input('room_code', '')));
        $reasonCode = strtolower(trim((string) $request->input('reason_code', '')));

        if ($reporterUserId <= 0 || $reportedUserId <= 0) {
            return ['ok' => false, 'error' => 'invalid_identity'];
        }

        if ($reporterUserId === $reportedUserId) {
            return ['ok' => false, 'error' => 'self_report'];
        }

        if (! preg_match('/^[A-Z0-9]{6}$/', $roomCode)) {
            return ['ok' => false, 'error' => 'invalid_room'];
        }

        if (! OnlineGameRoomReport::isValidReasonCode($reasonCode)) {
            return ['ok' => false, 'error' => 'invalid_reason'];
        }

        $report = OnlineGameRoomReport::query()->create([
            'reporter_user_id' => $reporterUserId,
            'reported_user_id' => $reportedUserId,
            'room_code' => $roomCode,
            'reason_code' => $reasonCode,
        ]);

        return ['ok' => true, 'id' => (int) $report->id];
    }

    /**
     * @param  Collection<int, string>  $texts
     * @return array<int, string>
     */
    private function limitOptions(Collection $texts, string $correctText): array
    {
        $options = $texts->values()->all();

        if (count($options) <= 4) {
            return $options;
        }

        $kept = [$correctText];
        foreach ($options as $option) {
            if (count($kept) >= 4) {
                break;
            }

            if ($option !== $correctText) {
                $kept[] = $option;
            }
        }

        return array_values(array_filter(
            $options,
            static fn (string $option): bool => in_array($option, $kept, true),
        ));
    }
}
