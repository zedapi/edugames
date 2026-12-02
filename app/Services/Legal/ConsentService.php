<?php

namespace App\Services\Legal;

use App\Exceptions\LegalArchiveUnavailableException;
use App\Models\LegalDocumentVersion;
use App\Models\User;
use App\Models\UserConsent;
use App\Support\LegalDocuments;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class ConsentService
{
    private const GATE_CACHE_TTL_SECONDS = 300;

    public function __construct(private readonly LegalDocumentRenderer $renderer) {}

    public function recordAcceptance(User $user, ConsentContext $context): void
    {
        $this->write($user, $context);
    }

    /**
     * The act that creates an account, which may only ever be the whole configured set: a narrowed
     * context here would register somebody on a partial acceptance, the act O-110 removed from the
     * One Tap card. A caller with a legitimate subset — a renewal re-acceptance — uses
     * `recordAcceptance()` instead.
     */
    public function recordRegistrationAcceptance(User $user, ConsentContext $context): void
    {
        if ($context->documents !== null) {
            throw new RuntimeException('Registration must accept every configured consent document.');
        }

        $this->write($user, $context);
    }

    /**
     * The subject accepting a newer version from the consent screen. There is no withdrawal to
     * end (O-112), so this differs from `recordAcceptance()` only in the act it names.
     */
    public function recordReacceptance(User $user, ConsentContext $context): void
    {
        $this->write($user, $context);
    }

    private function write(User $user, ConsentContext $context): void
    {
        $versions = LegalDocuments::consentVersions($context->documents);

        // An empty version map must not read as "no consent required": it would create the
        // account without the evidence the acceptance is supposed to leave behind.
        if ($versions === []) {
            throw new RuntimeException('No legal document versions are configured for consent capture.');
        }

        $seals = $this->seals($versions);
        $acceptedAt = Carbon::now();
        // One acceptance is one act (O-109), so the rows it writes carry one id and a later read
        // does not have to infer the act from timestamps that happen to agree.
        $actId = (string) Str::ulid();

        DB::transaction(function () use ($user, $context, $versions, $seals, $acceptedAt, $actId): void {
            foreach ($versions as $document => $version) {
                $consent = UserConsent::query()->firstOrNew([
                    'user_id' => $user->getKey(),
                    'document' => $document,
                    'version' => $version,
                ]);

                // Append-only, and now unconditionally so: consent is never withdrawn (O-112), so no
                // act can ever supersede a recorded one and nothing may overwrite the row.
                if ($consent->exists) {
                    continue;
                }

                try {
                    $consent->fill([
                        'consent_event_id' => $actId,
                        'content_hash' => $seals[$document],
                        'accepted_at' => $acceptedAt,
                        'accepted_via' => $context->acceptedVia,
                        'locale' => $context->locale,
                        'ip' => $context->ip,
                        'user_agent' => $context->userAgent,
                        'withdrawn_at' => null,
                    ])->save();
                } catch (UniqueConstraintViolationException) {
                    // `firstOrNew` reads before it writes, so two acceptances arriving together both
                    // see no row and both insert. The index is the real guard and it held; the loser
                    // is the same case as the branch above — an acceptance already recorded — and
                    // turning it into a 500 would fail a subject who did nothing wrong.
                    continue;
                }
            }
        });

        $this->forgetGateState((int) $user->getKey());
    }

    /**
     * The digest of the text the subject is being shown, computed from the live document rather
     * than read off the archive: a row sealed from the archive would claim an acceptance of text
     * the subject never saw once the two had drifted. The published row must exist and must agree,
     * or there is no recoverable text behind the act, so the act is refused instead of recorded
     * unprovable (O-109). This is the one place a seal is derived; the backfill calls it too.
     *
     * @param  array<string, string>  $versions
     * @return array<string, string>
     */
    public function seals(array $versions): array
    {
        $seals = [];

        foreach ($versions as $document => $version) {
            // Only the digest is compared, and this runs inside the transaction that creates the
            // account, so the snapshot column stays unread.
            $published = LegalDocumentVersion::publishedVersion($document, $version, false);

            if ($published === null) {
                Log::error('legal.consent.unsealed', ['document' => $document, 'version' => $version, 'published' => false]);

                throw new LegalArchiveUnavailableException(sprintf(
                    '%s %s has no published snapshot; run legal:publish-version before consent is taken.',
                    $document,
                    $version,
                ));
            }

            // The live text is the text of the version in force and of no other. For an earlier
            // version there is nothing live to drift from and the archived row is the only record
            // of what was shown, so the seal is that row's digest. Comparing today's text against
            // an older row would refuse every act the backfill claims (REG-34).
            if ($version !== LegalDocuments::version($document)) {
                $seals[$document] = (string) $published->content_hash;

                continue;
            }

            $hash = $this->renderer->hash($this->renderer->renderAllLocales($document));

            if (! $published->matchesHash($hash)) {
                Log::error('legal.consent.unsealed', ['document' => $document, 'version' => $version, 'published' => true]);

                throw new LegalArchiveUnavailableException(sprintf(
                    'The published %s %s snapshot and the current text disagree; bump the version in config/legal.php.',
                    $document,
                    $version,
                ));
            }

            $seals[$document] = $hash;
        }

        return $seals;
    }

    /**
     * The documents this account still owes, from one read: the middleware runs on every
     * authenticated web request. An account holds one row per document per version accepted, so
     * the whole set is a handful of rows.
     *
     * `withdrawn_at` is still read even though nothing writes it any more (O-112): the column keeps
     * whatever a database wrote before the ruling, and a row marked withdrawn is not an acceptance.
     * Ignoring it would be the permissive reading of an absent answer (retro-06).
     *
     * @return array<string, string>
     */
    public function gateState(User $user): array
    {
        $versions = LegalDocuments::consentVersions();

        $rows = UserConsent::query()
            ->where('user_id', $user->getKey())
            ->get(['document', 'version', 'withdrawn_at']);

        $standing = $rows
            ->filter(fn (UserConsent $row): bool => $row->withdrawn_at === null)
            ->filter(fn (UserConsent $row): bool => ($versions[$row->document] ?? null) === $row->version)
            ->pluck('document')
            ->all();

        return array_diff_key($versions, array_flip($standing));
    }

    /**
     * The middleware runs on every authenticated web request and almost always decides
     * "do nothing", so the decision is served from cache. The cache is an accelerator
     * only: every write that can change it drops the key, and a cache failure falls back
     * to the authoritative read.
     *
     * @return array<string, string>
     */
    public function cachedGateState(User $user): array
    {
        try {
            return Cache::remember(
                $this->gateCacheKey((int) $user->getKey()),
                self::GATE_CACHE_TTL_SECONDS,
                fn (): array => $this->gateState($user),
            );
        } catch (\Throwable) {
            return $this->gateState($user);
        }
    }

    public function forgetGateState(int $userId): void
    {
        try {
            Cache::forget($this->gateCacheKey($userId));
        } catch (\Throwable) {
            // The cache is an accelerator only; the authoritative read stays correct.
        }
    }

    private function gateCacheKey(int $userId): string
    {
        $signature = substr(sha1((string) json_encode(LegalDocuments::consentVersions())), 0, 16);

        return sprintf('legal:consent:gate:%d:%s', $userId, $signature);
    }

    /**
     * Documents whose current version this account has not accepted.
     *
     * @return array<string, string>
     */
    public function missingDocuments(User $user): array
    {
        return $this->gateState($user);
    }

    public function scrubIdentifiers(int $userId): void
    {
        UserConsent::query()
            ->where('user_id', $userId)
            ->update(['ip' => null, 'user_agent' => null]);
    }

    /**
     * Retention sweep for live accounts. The acceptance record is the evidence and is
     * never removed; only the two network identifiers age out, on the window the
     * published privacy text states. Chunked so the sweep never takes one long write
     * lock on a table that grows with every registration.
     */
    public function scrubStaleIdentifiers(?Carbon $now = null): int
    {
        $cutoff = ($now ?: Carbon::now())->copy()->subDays(LegalDocuments::identifierRetentionDays());
        $scrubbed = 0;

        do {
            $ids = UserConsent::query()
                ->where('accepted_at', '<', $cutoff)
                ->where(function ($query): void {
                    $query->whereNotNull('ip')->orWhereNotNull('user_agent');
                })
                ->orderBy('id')
                ->limit(500)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $scrubbed += UserConsent::query()
                ->whereIn('id', $ids)
                ->update(['ip' => null, 'user_agent' => null]);
        } while (true);

        return $scrubbed;
    }
}
