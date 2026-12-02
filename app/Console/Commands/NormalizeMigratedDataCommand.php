<?php

namespace App\Console\Commands;

use App\Support\ImportedDataNormalizer;
use Illuminate\Console\Command;

class NormalizeMigratedDataCommand extends Command
{
    protected $signature = 'imports:normalize-migrated-data {--apply : Rewrite imported rows to remove legacy markers}';

    protected $description = 'Preview or apply post-import normalization for migrated records';

    public function handle(): int
    {
        $normalizer = app(ImportedDataNormalizer::class);

        if (! $this->option('apply')) {
            $this->table(
                ['Scope', 'Rows'],
                collect($normalizer->preview())
                    ->map(fn (int $count, string $scope): array => [$scope, $count])
                    ->values()
                    ->all(),
            );

            return self::SUCCESS;
        }

        if (! $this->confirm('Apply migrated-data normalization to the current database?', false)) {
            $this->components->warn('Normalization cancelled.');

            return self::SUCCESS;
        }

        $this->table(
            ['Scope', 'Updated'],
            collect($normalizer->apply())
                ->map(fn (int $count, string $scope): array => [$scope, $count])
                ->values()
                ->all(),
        );

        return self::SUCCESS;
    }
}
