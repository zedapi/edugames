<?php

namespace App\Console\Commands\Concerns;

trait RendersLegacyMigrationReport
{
    /**
     * @param  array{coverage: list<array<string, mixed>>, invariants: list<array<string, mixed>>, failures: int, warnings: int}  $report
     */
    protected function renderLegacyMigrationReport(array $report, bool $coverage): int
    {
        $this->components->info('Invariants');
        $this->table(
            ['Check', 'Offenders', 'Status', 'What it means'],
            array_map(static fn (array $row): array => [
                $row['check'],
                $row['offenders'],
                $row['status'],
                $row['status'] === 'OK' ? '' : $row['meaning'],
            ], $report['invariants']),
        );

        if ($coverage) {
            $this->components->info('Coverage');
            $this->table(
                ['Domain', 'Dump source', 'Dump', 'Database', 'Status', 'Note'],
                array_map(static fn (array $row): array => [
                    $row['domain'],
                    $row['source'],
                    $row['dump'] < 0 ? '-' : (string) $row['dump'],
                    (string) $row['database'],
                    $row['status'],
                    $row['note'],
                ], $report['coverage']),
            );
        }

        if ($report['failures'] > 0) {
            $this->components->error($report['failures'].' check(s) failed.');

            return self::FAILURE;
        }

        if ($report['warnings'] > 0) {
            $this->components->warn($report['warnings'].' check(s) need attention but do not block.');

            return self::SUCCESS;
        }

        $this->components->info('Every check passed.');

        return self::SUCCESS;
    }
}
