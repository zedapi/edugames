<?php

namespace App\Console\Commands;

use App\Services\Profile\ProfileCountryBackfill;
use App\Support\LegacySqlDumpReader;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class BackfillProfileCountriesCommand extends Command
{
    protected $signature = 'profiles:backfill-country
        {--legacy-dump= : Legacy edugames SQL dump taken at cutover; adds its sign-in IPs}
        {--limit=0 : Fill at most this many profiles; 0 means all of them}
        {--ledger= : Write the run ledger to this path instead of storage/logs}
        {--revert= : Undo the fills recorded in this ledger}
        {--apply : Write the countries (or, with --revert, clear them)}
        {--force : Skip the confirmation prompt of --apply}';

    protected $description = 'Report (or fill with --apply) the country of profiles without one from the newest geolocatable sign-in IP.';

    public function handle(ProfileCountryBackfill $backfill): int
    {
        try {
            $revert = trim((string) $this->option('revert'));

            return $revert !== ''
                ? $this->revert($backfill, $revert, (bool) $this->option('apply'))
                : $this->backfill($backfill, (bool) $this->option('apply'));
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function backfill(ProfileCountryBackfill $backfill, bool $apply): int
    {
        $dumpOption = trim((string) $this->option('legacy-dump'));
        $legacy = $dumpOption !== '' ? new LegacySqlDumpReader(LegacySqlDumpReader::resolvePath($dumpOption)) : null;
        $limit = max(0, (int) $this->option('limit'));

        $plan = $backfill->plan($legacy);
        $candidates = array_filter($plan['eligible'], fn (array $user): bool => $user['best'] !== null);

        if ($apply && $candidates !== [] && ! $this->confirmed('Write a country to '.($limit > 0 ? min($limit, count($candidates)) : count($candidates)).' profile(s)?')) {
            $this->components->warn('Cancelled. Nothing was written.');

            return self::FAILURE;
        }

        $ledger = (string) ($this->option('ledger') ?: storage_path('logs/profile-country-backfill-'.now()->format('Ymd-His').($apply ? '' : '-report').'.tsv'));
        $handle = $this->openLedger($ledger);

        if ($handle === null) {
            return self::FAILURE;
        }

        $counts = array_fill_keys([
            ProfileCountryBackfill::OUTCOME_WOULD_FILL,
            ProfileCountryBackfill::OUTCOME_FILLED,
            ProfileCountryBackfill::OUTCOME_CHANGED,
            ProfileCountryBackfill::OUTCOME_ACCOUNT_GONE,
            ProfileCountryBackfill::OUTCOME_FAILED,
            ProfileCountryBackfill::OUTCOME_NO_IP,
            ProfileCountryBackfill::OUTCOME_UNRESOLVED,
        ], 0);
        $countries = [];
        $sources = [];
        $profilesCreated = 0;
        $written = 0;

        foreach ($plan['eligible'] as $userId => $user) {
            $best = $user['best'];

            if ($best === null) {
                $outcome = $user['observed'] ? ProfileCountryBackfill::OUTCOME_UNRESOLVED : ProfileCountryBackfill::OUTCOME_NO_IP;
                $counts[$outcome]++;
                $this->writeLedger($handle, [$userId, '', '', '', $outcome, 0, '']);

                continue;
            }

            if ($limit > 0 && $written >= $limit) {
                continue;
            }

            $written++;
            $result = $apply
                ? $this->fillOne($backfill, $handle, $userId, $user['has_profile'], $best)
                : ['outcome' => ProfileCountryBackfill::OUTCOME_WOULD_FILL, 'profile_created' => ! $user['has_profile'], 'written_at' => ''];

            $counts[$result['outcome']]++;

            if (in_array($result['outcome'], [ProfileCountryBackfill::OUTCOME_FILLED, ProfileCountryBackfill::OUTCOME_WOULD_FILL], true)) {
                $countries[$best['code']] = ($countries[$best['code']] ?? 0) + 1;
                $sources[$best['source']] = ($sources[$best['source']] ?? 0) + 1;
                $profilesCreated += $result['profile_created'] ? 1 : 0;
            }

            if ($result['outcome'] !== ProfileCountryBackfill::OUTCOME_FILLED) {
                $this->writeLedger($handle, [$userId, $best['code'], $best['source'], $best['at'], $result['outcome'], $result['profile_created'] ? 1 : 0, '']);
            }
        }

        fclose($handle);

        $this->components->twoColumnDetail('Mode', $apply ? 'apply' : 'report only');
        $this->components->twoColumnDetail('Legacy dump', $legacy?->path() ?? 'not used');
        $this->components->twoColumnDetail('Profiles without a country', (string) count($plan['eligible']));
        $this->components->twoColumnDetail('Resolvable from an IP', (string) count($candidates));

        foreach ($counts as $outcome => $count) {
            $this->components->twoColumnDetail(Str::headline($outcome), (string) $count);
        }

        $this->components->twoColumnDetail('Profile rows created', (string) $profilesCreated);

        if ($legacy !== null) {
            $this->components->twoColumnDetail('Legacy users read', (string) $plan['legacy']['rows']);
            $this->components->twoColumnDetail('Legacy users matched (id + created_at)', (string) $plan['legacy']['verified']);
            $this->components->twoColumnDetail('Legacy id reused by another account', (string) $plan['legacy']['identity_mismatch']);
            $this->components->twoColumnDetail('Legacy successful sign-ins used', (string) $plan['legacy']['logins']);
        }

        $this->renderTally('IP observations', $plan['ip_stats']);
        $this->renderTally('Winning source', $sources);
        $this->renderTally('Countries', $countries, 15);
        $this->renderTally('Codes missing from the countries table', $plan['unknown_codes']);

        $this->components->twoColumnDetail('Peak memory', round(memory_get_peak_usage(true) / 1048576).' MB');
        $this->components->twoColumnDetail('Ledger', $ledger);

        if (! $apply) {
            $this->components->info('Report only. Nothing was written. Re-run with --apply to fill.');
        }

        if ($counts[ProfileCountryBackfill::OUTCOME_FAILED] > 0) {
            $this->components->warn('Some writes failed; see the log for their user ids and re-run to retry them.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  resource  $handle
     * @param  array{tier: int, at: string, code: string, source: string}  $best
     * @return array{outcome: string, profile_created: bool, written_at: string}
     */
    private function fillOne(ProfileCountryBackfill $backfill, $handle, int $userId, bool $hasProfile, array $best): array
    {
        try {
            return DB::transaction(function () use ($backfill, $handle, $userId, $hasProfile, $best): array {
                $result = $backfill->fill($userId, $hasProfile, $best);

                if ($result['outcome'] === ProfileCountryBackfill::OUTCOME_FILLED) {
                    $this->writeLedger($handle, [$userId, $best['code'], $best['source'], $best['at'], $result['outcome'], $result['profile_created'] ? 1 : 0, $result['written_at']]);
                }

                return $result;
            });
        } catch (QueryException $exception) {
            Log::warning('profile country backfill write failed', [
                'user_id' => $userId,
                'sqlstate' => $exception->getCode(),
            ]);

            return ['outcome' => ProfileCountryBackfill::OUTCOME_FAILED, 'profile_created' => false, 'written_at' => ''];
        }
    }

    private function revert(ProfileCountryBackfill $backfill, string $path, bool $apply): int
    {
        $rows = $this->readLedger($path);

        if ($rows === null) {
            return self::FAILURE;
        }

        $filled = array_values(array_filter($rows, fn (array $row): bool => $row['outcome'] === ProfileCountryBackfill::OUTCOME_FILLED));

        if ($apply && $filled !== [] && ! $this->confirmed('Clear the country of up to '.count($filled).' profile(s) this ledger filled?')) {
            $this->components->warn('Cancelled. Nothing was written.');

            return self::FAILURE;
        }

        $counts = array_fill_keys([
            $apply ? ProfileCountryBackfill::OUTCOME_REVERTED : ProfileCountryBackfill::OUTCOME_WOULD_REVERT,
            ProfileCountryBackfill::OUTCOME_KEPT,
        ], 0);

        foreach ($filled as $row) {
            $counts[$backfill->revert((int) $row['user_id'], $row['country_code'], $row['written_at'], $apply)]++;
        }

        $this->components->twoColumnDetail('Mode', $apply ? 'revert' : 'revert report only');
        $this->components->twoColumnDetail('Ledger', $path);
        $this->components->twoColumnDetail('Filled rows in the ledger', (string) count($filled));

        foreach ($counts as $outcome => $count) {
            $this->components->twoColumnDetail(Str::headline($outcome), (string) $count);
        }

        if (! $apply) {
            $this->components->info('Report only. Nothing was written. Re-run with --apply to clear.');
        }

        return self::SUCCESS;
    }

    private function confirmed(string $question): bool
    {
        return (bool) $this->option('force') || $this->confirm($question, false);
    }

    /**
     * @return resource|null
     */
    private function openLedger(string $path)
    {
        $previousUmask = umask(0027);
        $handle = @fopen($path, 'xb');
        umask($previousUmask);

        if ($handle === false) {
            $this->components->error('Cannot create '.$path.' (it must not exist yet).');

            return null;
        }

        if (! chmod($path, 0640)) {
            fclose($handle);
            $this->components->error('Cannot restrict '.$path.' to mode 0640.');

            return null;
        }

        $this->writeLedger($handle, ProfileCountryBackfill::LEDGER_HEADER);

        return $handle;
    }

    /**
     * @param  resource  $handle
     * @param  list<int|string>  $fields
     */
    private function writeLedger($handle, array $fields): void
    {
        $line = implode("\t", $fields)."\n";

        if (fwrite($handle, $line) !== strlen($line) || ! fflush($handle)) {
            throw new RuntimeException('Cannot write the ledger.');
        }
    }

    /**
     * @return list<array<string, string>>|null
     */
    private function readLedger(string $path): ?array
    {
        $lines = is_file($path) && is_readable($path) ? file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;

        if ($lines === false || $lines === [] || explode("\t", (string) array_shift($lines)) !== ProfileCountryBackfill::LEDGER_HEADER) {
            $this->components->error('Not a profiles:backfill-country ledger: '.$path);

            return null;
        }

        $rows = [];

        foreach ($lines as $line) {
            $fields = explode("\t", $line);

            if (count($fields) !== count(ProfileCountryBackfill::LEDGER_HEADER)) {
                $this->components->error('Malformed ledger line: '.$line);

                return null;
            }

            $rows[] = array_combine(ProfileCountryBackfill::LEDGER_HEADER, $fields);
        }

        return $rows;
    }

    /**
     * @param  array<string, int>  $tally
     */
    private function renderTally(string $title, array $tally, int $top = 0): void
    {
        if ($tally === []) {
            return;
        }

        arsort($tally);
        $this->components->info($title);

        foreach ($top > 0 ? array_slice($tally, 0, $top, true) : $tally as $key => $count) {
            $this->components->twoColumnDetail((string) $key, (string) $count);
        }
    }
}
