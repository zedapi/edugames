<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Games\OfficialSetImporter;
use Illuminate\Console\Command;

class ImportOfficialSetsCommand extends Command
{
    protected $signature = 'content:import-official-sets
        {path : A set JSON file or a directory of them}
        {--apply : Write the sets; without it the command only reports}';

    protected $description = 'Validate platform-authored game sets and create or update them (idempotent by source).';

    public function handle(OfficialSetImporter $importer): int
    {
        $path = (string) $this->argument('path');
        $files = is_dir($path) ? glob(rtrim($path, '/').'/*.json') : (is_file($path) ? [$path] : []);

        if ($files === false || $files === []) {
            $this->error("No set JSON files found at {$path}.");

            return self::FAILURE;
        }

        sort($files);

        $ownerId = (int) config('edugames.official_sets.owner_id');
        $owner = User::query()->find($ownerId);

        if (! $owner instanceof User || $owner->isBanned()) {
            $this->error("The official sets account #{$ownerId} (edugames.official_sets.owner_id) does not exist or is banned.");

            return self::FAILURE;
        }

        $this->info("Owner: #{$owner->getKey()} {$owner->username}");

        $plans = array_map(fn (string $file): array => $importer->plan($file, $owner), $files);

        $this->table(
            ['Source', 'Status', 'Title'],
            array_map(fn (array $plan): array => [$plan['source'], $plan['status'], $plan['title']], $plans),
        );

        $invalid = array_filter($plans, fn (array $plan): bool => $plan['status'] === OfficialSetImporter::STATUS_INVALID);

        foreach ($invalid as $plan) {
            $this->error($plan['source'].':');

            foreach ($plan['errors'] as $error) {
                $this->line('  - '.$error);
            }
        }

        if ($invalid !== []) {
            $this->error(count($invalid).' invalid file(s); nothing was written.');

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            $this->info('Dry run: nothing was written. Re-run with --apply to import.');

            return self::SUCCESS;
        }

        $written = 0;

        foreach ($plans as $plan) {
            if (in_array($plan['status'], [OfficialSetImporter::STATUS_CREATE, OfficialSetImporter::STATUS_UPDATE], true)) {
                $set = $importer->apply($owner, $plan);
                $written++;
                $this->line("  {$plan['status']}: {$plan['source']} -> {$set?->uuid}");
            }
        }

        $this->info("Imported {$written} set(s) for user {$owner->getKey()}.");

        return self::SUCCESS;
    }
}
