<?php

namespace App\Console\Commands;

use App\Exceptions\LegalArchiveUnavailableException;
use App\Models\LegalDocumentVersion;
use App\Models\User;
use App\Models\UserConsent;
use App\Services\Legal\ConsentService;
use App\Support\LegalDocuments;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class BackfillRegistrationConsentsCommand extends Command
{
    /**
     * Rows per INSERT. MySQL caps a statement at 65 535 bindings and each row carries 13, so the
     * ceiling is expressed in rows: one in accounts would move whenever a consent document is
     * added or removed.
     */
    private const INSERT_BATCH = 2000;

    protected $signature = 'consents:backfill
        {--apply : Persist the rows (without this flag the command only previews)}
        {--chunk=1000 : Users read per pass}';

    protected $description = 'Record the registration consent that imported accounts gave on the site this one replaces. Idempotent and re-runnable.';

    public function __construct(private readonly ConsentService $consents)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $versions = $this->inferredVersions();
        $via = (string) config('legal.inferred.via', '');
        $registeredVia = (array) config('legal.inferred.registered_via', []);

        if ($via === '' || $registeredVia === []) {
            $this->error('legal.inferred is not configured; nothing was written.');

            return self::FAILURE;
        }

        // An empty map is configured correctly and still has nothing to claim: no configured
        // document has a published row at or below its version. Naming that separately keeps an
        // operator from editing a config key that is already right.
        if ($versions === []) {
            $this->error('No configured document has a published version the inferred acceptance can reach; nothing was written.');

            return self::FAILURE;
        }

        // The same seal registration writes, from the same deriver, so the two writers of one fact
        // cannot drift (retro-07). It also makes G-27 mechanical: without the published archive the
        // backfill refuses rather than writing 109 485 rows that point at nothing.
        try {
            $seals = $this->consents->seals($versions);
        } catch (LegalArchiveUnavailableException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        // Named, not assumed: the resolver may claim an older published version than the one in
        // force, while `gateState()` accepts only an exact match. A run that reported success on a
        // partial claim would leave G-25 reading the cutover step as complete.
        $behind = [];

        foreach ($versions as $document => $claimed) {
            $configured = LegalDocuments::version($document);
            $this->line(sprintf('%s: claiming %s (configured %s).', $document, $claimed, $configured));

            if ($claimed !== $configured) {
                $behind[] = $document;
            }
        }

        if ($behind !== []) {
            $this->warn(sprintf(
                'Claiming an older version than the one in force for: %s. Those accounts will still be asked for the current version. Publish the archive first.',
                implode(', ', $behind),
            ));
        }

        $apply = (bool) $this->option('apply');
        $chunk = max(100, (int) $this->option('chunk'));

        $skipped = User::query()->whereNotIn('registered_via', $registeredVia)->count();
        $written = 0;
        $offered = 0;
        $candidates = 0;

        User::query()
            ->whereIn('registered_via', $registeredVia)
            // An account is a candidate when it is missing any one of the configured documents, not
            // only when it holds none at all. Skipping on "holds a row" left an account that had
            // accepted the offer at checkout with no record of the privacy and terms it accepted at
            // registration, and nothing would ever have completed it.
            ->where(function (Builder $incomplete) use ($versions): void {
                foreach ($versions as $document => $documentVersion) {
                    $incomplete->orWhereDoesntHave('consents', function (Builder $held) use ($document, $documentVersion): void {
                        $held->where('document', $document)->where('version', $documentVersion);
                    });
                }
            })
            ->select(['id', 'locale', 'created_at'])
            ->orderBy('id')
            ->chunkById($chunk, function ($users) use ($versions, $seals, $via, $apply, &$written, &$offered, &$candidates): void {
                $rows = [];
                $now = Carbon::now();
                $existing = $this->existingConsents($users->modelKeys());

                foreach ($users as $user) {
                    $missing = $this->missingDocumentsFor($versions, $existing[$user->getKey()] ?? []);

                    if ($missing === []) {
                        continue;
                    }

                    $candidates++;
                    // The rows one account is missing are one act — the acceptance it gave at the old
                    // platform's registration form (O-107) — so they share one id. A row the account
                    // already holds belongs to whatever act wrote it and keeps that act's id.
                    $actId = (string) Str::ulid();

                    foreach ($missing as $document => $documentVersion) {
                        $rows[] = [
                            'user_id' => $user->getKey(),
                            'document' => $document,
                            'version' => $documentVersion,
                            'consent_event_id' => $actId,
                            'content_hash' => $seals[$document],
                            'accepted_at' => $user->created_at ?: $now,
                            'accepted_via' => $via,
                            'locale' => $user->locale ?: config('app.locale'),
                            'ip' => null,
                            'user_agent' => null,
                            'withdrawn_at' => null,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }

                // Counted before the preview returns: an account missing one document offers one row,
                // not one per configured document, so `accounts × documents` would overstate a
                // preview the cutover gate reads (G-25).
                $offered += count($rows);

                if ($rows === [] || ! $apply) {
                    return;
                }

                // Bound the statement by rows, not by accounts: one insert carries
                // `chunk × documents × 13` bindings against MySQL's 65 535 limit, so a ceiling
                // expressed in accounts moves every time a consent document is added or removed.
                // `insertOrIgnore` returns what the database accepted — a row that lost a race to a
                // live registration is dropped on purpose, and reporting the offered count instead
                // would hide it from the gate that reads this output (G-25).
                foreach (array_chunk($rows, self::INSERT_BATCH) as $batch) {
                    $written += UserConsent::query()->insertOrIgnore($batch);
                }
            });

        $this->line(sprintf(
            '%s: %d account(s) matched, %d row(s) %s. %d account(s) skipped: they registered through a route the backfill does not cover.',
            $apply ? 'Applied' : 'Preview',
            $candidates,
            $apply ? $written : $offered,
            $apply ? 'written' : 'would be written',
            $skipped,
        ));

        // A row the database declined is one a live registration recorded first, which is the case
        // `insertOrIgnore` exists to tolerate. Reporting the offered count as written would hide
        // that difference from the gate that reads this output (G-25).
        if ($apply && $offered !== $written) {
            $this->line(sprintf(
                '%d of the %d row(s) offered were already recorded and were left alone.',
                $offered - $written,
                $offered,
            ));
        }

        if (! $apply) {
            $this->line('Re-run with --apply to persist.');
        }

        // Reported after the rows land, never before: the accounts the claim does reach are
        // recorded, and the exit code still refuses, so G-25 cannot read a partial claim as a
        // complete step. The warning above names which documents are behind.
        if ($behind !== []) {
            $this->error(sprintf(
                'Incomplete: %s claimed behind the version in force. Publish the archive and re-run.',
                implode(', ', $behind),
            ));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Every consent row the chunk's accounts already hold, in one query rather than one per account.
     *
     * @param  array<int, int|string>  $userIds
     * @return array<int, array<int, object{document: string, version: string, withdrawn: bool}>>
     */
    private function existingConsents(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $held = [];

        foreach (UserConsent::query()->whereIn('user_id', $userIds)->get(['user_id', 'document', 'version', 'withdrawn_at']) as $row) {
            $held[(int) $row->user_id][] = (object) [
                'document' => (string) $row->document,
                'version' => (string) $row->version,
                'withdrawn' => $row->withdrawn_at !== null,
            ];
        }

        return $held;
    }

    /**
     * The version each document is backfilled at: the version in force, or the newest published one
     * below it when the configured version has no archive row yet.
     *
     * O-114 retires the `material_change` wall this used to carry — the owner confirms the imported
     * accounts accepted every consent document as it stands, so no guard decides how far the claim
     * may reach. An unpublished version is still never claimed: `seals()` refuses one (G-27), and a
     * document with no published version at all is left out rather than claimed against no text.
     *
     * @return array<string, string>
     */
    private function inferredVersions(): array
    {
        $versions = [];

        foreach (LegalDocuments::consentVersions() as $document => $configured) {
            // No `published_at` predicate: the column is `NOT NULL`, so it could never filter a
            // row, and a future-dated value would pass it anyway. `seals()` is the real guard.
            $reachable = LegalDocumentVersion::query()
                ->where('document', $document)
                ->where('version', '<=', $configured)
                ->orderByDesc('version')
                ->value('version');

            if ($reachable !== null) {
                $versions[$document] = (string) $reachable;
            }
        }

        return $versions;
    }

    /**
     * The configured documents this account has no row for. A document it withdrew is left out
     * whatever version the withdrawal was against: this command claims an acceptance the account
     * gave at registration, and it may never be the path that reverses the subject's own act.
     *
     * @param  array<string, string>  $versions
     * @param  array<int, object{document: string, version: string, withdrawn: bool}>  $held
     * @return array<string, string>
     */
    private function missingDocumentsFor(array $versions, array $held): array
    {
        $pairs = [];
        $withdrawn = [];

        foreach ($held as $row) {
            $pairs[$row->document.'|'.$row->version] = true;

            if ($row->withdrawn) {
                $withdrawn[$row->document] = true;
            }
        }

        $missing = [];

        foreach ($versions as $document => $version) {
            if (isset($pairs[$document.'|'.$version]) || isset($withdrawn[$document])) {
                continue;
            }

            $missing[$document] = $version;
        }

        return $missing;
    }
}
