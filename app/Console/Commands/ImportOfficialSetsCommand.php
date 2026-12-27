<?php

namespace App\Console\Commands;

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\OfficialSetImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ImportOfficialSetsCommand extends Command
{
    public const LOCK_KEY = 'content:import-official-sets';

    private const LOCK_SECONDS = 3600;

    protected $signature = 'content:import-official-sets
        {path : A set JSON file or a directory of them}
        {--apply : Write the sets; without it the command only reports}
        {--only-new : Refuse anything but the creation of one new set}
        {--digest= : Approved digest of the plan, required to apply with --only-new}';

    protected $description = 'Validate platform-authored game sets and create or update them (idempotent by source).';

    public function handle(OfficialSetImporter $importer): int
    {
        if (! $this->option('only-new') && $this->option('digest') !== null) {
            $this->error('The --digest option is accepted only together with --only-new, so nothing was written.');

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            return $this->import($importer);
        }

        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);

        if (! $lock->get()) {
            $this->error('Another official set import is running; nothing was written.');

            return self::FAILURE;
        }

        try {
            return $this->import($importer);
        } finally {
            $lock->release();
        }
    }

    private function import(OfficialSetImporter $importer): int
    {
        $path = (string) $this->argument('path');
        $onlyNew = (bool) $this->option('only-new');

        if ($onlyNew && ! is_file($path)) {
            $this->error('With --only-new the path must be one set file, so nothing was written.');

            return self::FAILURE;
        }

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

        $fileHash = is_file($path) ? (string) hash_file('sha256', $path) : null;
        $plans = array_map(fn (string $file): array => $importer->plan($file, $owner), $files);

        if ($fileHash !== null && $fileHash !== (string) hash_file('sha256', $path)) {
            $this->error('The file changed while it was read, so nothing was written.');

            return self::FAILURE;
        }

        if ($onlyNew && ($refusal = $this->newSetRefusal($owner, $plans[0], (string) $fileHash)) !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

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
            if ($fileHash !== null) {
                $this->line('Digest: '.$this->digest($plans[0], $fileHash));
            }

            $this->info('Dry run: nothing was written. Re-run with --apply to import.');

            return self::SUCCESS;
        }

        $written = 0;

        $importer->onPictureProgress(function (string $source, int $done, int $total): void {
            if ($done === 0) {
                $this->line("  {$source}: {$total} picture(s) to upload");
            } elseif ($done % 10 === 0 || $done === $total) {
                $this->line("  {$source}: uploaded {$done}/{$total}");
            }
        });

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

    /**
     * @param  array{source: string, status: string, cover_hash: string|null, picture_slots: array<int, array<int|string, string>>}  $plan
     */
    private function newSetRefusal(User $owner, array $plan, string $fileHash): ?string
    {
        $existing = ContentSet::withTrashed()
            ->where('owner_id', $owner->getKey())
            ->where('config->'.OfficialSetImporter::SOURCE_KEY, $plan['source'])
            ->first();

        if ($plan['status'] === OfficialSetImporter::STATUS_INVALID && ! $existing?->trashed()) {
            return null;
        }

        if ($existing?->trashed()) {
            return "The official account holds a deleted set with the source {$plan['source']}, so nothing was written.";
        }

        if ($existing !== null) {
            return "The official account already has a set with the source {$plan['source']}, so nothing was written.";
        }

        if ($plan['status'] !== OfficialSetImporter::STATUS_CREATE) {
            return "The plan for this file is {$plan['status']}, not create, so nothing was written.";
        }

        return $this->digestRefusal($plan, $fileHash);
    }

    /**
     * @param  array{cover_hash: string|null, picture_slots: array<int, array<int|string, string>>}  $plan
     */
    private function digestRefusal(array $plan, string $fileHash): ?string
    {
        $given = $this->option('digest');

        if ($given === null && ! $this->option('apply')) {
            return null;
        }

        $expected = strtolower((string) $given);

        if (preg_match('/\A[0-9a-f]{64}\z/', $expected) !== 1) {
            return 'With --only-new the --digest option must hold 64 hex characters, so nothing was written.';
        }

        if (! hash_equals($this->digest($plan, $fileHash), $expected)) {
            return 'The plan does not match the expected digest, so nothing was written.';
        }

        return null;
    }

    /**
     * @param  array{cover_hash: string|null, picture_slots: array<int, array<int|string, string>>}  $plan
     */
    private function digest(array $plan, string $fileHash): string
    {
        return hash('sha256', json_encode([$fileHash, $plan['cover_hash'], $plan['picture_slots']], JSON_THROW_ON_ERROR));
    }
}
