<?php

namespace App\Console\Commands;

use App\Services\Media\CdnMediaClient;
use App\Support\LegacySqlDumpReader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only GO/NO-GO check for the legacy data migration.
 *
 * Two importers refuse to apply unless their target tables are empty, and the refusal
 * happens inside the transaction — late, after a long parse. This reports the same
 * preconditions up front, before anything is started. It writes nothing, anywhere.
 *
 * The procedure it guards is docs/ai/legacy-data-migration.md.
 */
class LegacyMigrationStatusCommand extends Command
{
    protected $signature = 'legacy:migration-status
        {source? : SQL dump path; defaults to tmp/edugames.sql}
        {--uploads=tmp/edugames.uz/public : Legacy site public directory holding the uploads tree}';

    protected $description = 'Report whether the legacy data migration can run: sources, target-table preconditions, catalogs and CDN state.';

    /**
     * LegacyUsersSqlImporter and LegacySupportSqlImporter each refuse to apply while
     * any of their target tables holds a row.
     */
    private const MUST_BE_EMPTY = [
        'legacy:import-users' => ['sessions', 'users', 'profiles', 'subscriptions', 'social_accounts', 'model_has_roles', 'model_has_permissions'],
        'legacy:import-support' => ['support_tickets', 'support_messages', 'support_ticket_events', 'support_participants', 'support_attachments'],
    ];

    private const REQUIRED_PLAN_CODES = ['free', 'plus', 'premium', 'vip', 'gift'];

    public function handle(CdnMediaClient $cdn): int
    {
        $source = $this->argument('source');
        $dump = LegacySqlDumpReader::resolvePath(is_string($source) ? $source : null, 'tmp/edugames.sql');
        $uploads = base_path((string) $this->option('uploads'));

        $blockers = [];

        $this->components->info('Sources');
        $this->table(['Artefact', 'Path', 'State'], [
            ['SQL dump', $dump, $this->fileState($dump, $blockers, 'the legacy SQL dump')],
            ['Uploads tree', $uploads.'/uploads', $this->dirState($uploads.'/uploads', $blockers, 'the legacy uploads tree')],
        ]);

        $this->components->info('Target tables that must be empty');
        $rows = [];
        foreach (self::MUST_BE_EMPTY as $command => $tables) {
            foreach ($tables as $table) {
                if (! Schema::hasTable($table)) {
                    $rows[] = [$command, $table, 'MISSING TABLE'];
                    $blockers[] = "Table {$table} does not exist.";

                    continue;
                }

                $count = DB::table($table)->count();
                $rows[] = [$command, $table, $count === 0 ? 'empty' : "HOLDS {$count}"];

                if ($count > 0) {
                    $blockers[] = "{$command} will refuse: {$table} holds {$count} row(s).";
                }
            }
        }
        $this->table(['Importer', 'Table', 'State'], $rows);

        $this->components->info('Catalog prerequisites');
        $planCodes = Schema::hasTable('plans') ? DB::table('plans')->pluck('code')->all() : [];
        $missingPlans = array_values(array_diff(self::REQUIRED_PLAN_CODES, array_map('strval', $planCodes)));
        $countries = Schema::hasTable('countries') ? DB::table('countries')->count() : 0;
        $grades = Schema::hasTable('education_grades') ? DB::table('education_grades')->count() : 0;
        $subjects = Schema::hasTable('education_subjects') ? DB::table('education_subjects')->count() : 0;

        if ($missingPlans !== []) {
            $blockers[] = 'legacy:import-users will throw: plans missing code(s) '.implode(', ', $missingPlans).'.';
        }
        if ($countries === 0) {
            $blockers[] = 'countries is empty; legacy profiles resolve their country against it.';
        }

        $this->table(['Prerequisite', 'State'], [
            ['plans codes', $missingPlans === [] ? 'all present' : 'MISSING '.implode(', ', $missingPlans)],
            ['countries', (string) $countries],
            ['education_grades', $grades === 0 ? '0 (run legacy:import-education first)' : (string) $grades],
            ['education_subjects', $subjects === 0 ? '0 (run legacy:import-education first)' : (string) $subjects],
        ]);

        $this->components->info('Media pipeline');
        $enabled = $cdn->enabled();
        $this->table(['Setting', 'Value'], [
            ['CDN uploads', $enabled ? 'enabled — legacy images go to the CDN' : 'disabled — legacy images stay on the local disk'],
            ['fail_open', config('edugames.media.cdn.fail_open') ? 'true' : 'false (a CDN failure aborts the upload)'],
            ['uploads per user per minute', (string) config('edugames.media.cdn.uploads_per_minute', 30)],
        ]);

        if ($blockers === []) {
            $this->components->info('GO — every precondition for docs/ai/legacy-data-migration.md is met.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->error('NO-GO — '.count($blockers).' precondition(s) unmet:');
        foreach ($blockers as $blocker) {
            $this->components->bulletList([$blocker]);
        }

        return self::FAILURE;
    }

    /**
     * @param  list<string>  $blockers
     */
    private function fileState(string $path, array &$blockers, string $label): string
    {
        if (! File::isFile($path)) {
            $blockers[] = ucfirst($label).' is not readable at '.$path.'.';

            return 'MISSING';
        }

        return number_format(File::size($path) / 1048576, 1).' MB';
    }

    /**
     * @param  list<string>  $blockers
     */
    private function dirState(string $path, array &$blockers, string $label): string
    {
        if (! File::isDirectory($path)) {
            $blockers[] = ucfirst($label).' is not a directory at '.$path.'.';

            return 'MISSING';
        }

        return count(File::allFiles($path)).' files';
    }
}
