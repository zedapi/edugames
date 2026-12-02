<?php

namespace App\Console\Commands;

use App\Models\SavedItem;
use App\Services\Materials\SavedMaterialService;
use Illuminate\Console\Command;

class CrosswordLayoutReportCommand extends Command
{
    protected $signature = 'materials:crossword-layout-report {--json : Print one JSON document instead of tables}';

    protected $description = 'Read-only: list saved crosswords and math crosswords whose entries disagree on a shared cell or whose stored length does not match their cells.';

    public function handle(SavedMaterialService $materials): int
    {
        $scanned = 0;
        $findings = [];

        SavedItem::withTrashed()
            ->whereIn('item_type', ['crossword', 'math-crossword'])
            ->select(['id', 'uuid', 'item_type', 'payload', 'deleted_at'])
            ->chunkById(200, function ($items) use ($materials, &$scanned, &$findings): void {
                foreach ($items as $item) {
                    $scanned++;
                    $issues = $materials->crosswordLayoutIssues(is_array($item->payload) ? $item->payload : [], (string) $item->item_type);

                    if ($issues['length_mismatches'] === [] && $issues['stored_conflicts'] === [] && $issues['rendered_conflicts'] === []) {
                        continue;
                    }

                    $findings[] = [
                        'uuid' => (string) $item->uuid,
                        'item_type' => (string) $item->item_type,
                        'legacy_import' => substr((string) $item->uuid, 14, 1) === '5',
                        'trashed' => $item->deleted_at !== null,
                        'letter_token_words' => $issues['letter_token_words'],
                        'length_mismatches' => $issues['length_mismatches'],
                        'stored_conflicts' => $issues['stored_conflicts'],
                        'rendered_conflicts' => $issues['rendered_conflicts'],
                    ];
                }
            });

        $summary = [
            'scanned' => $scanned,
            'with_findings' => count($findings),
            'length_mismatch' => count(array_filter($findings, fn (array $row): bool => $row['length_mismatches'] !== [])),
            'stored_conflict' => count(array_filter($findings, fn (array $row): bool => $row['stored_conflicts'] !== [])),
            'still_conflicting_when_viewed' => count(array_filter($findings, fn (array $row): bool => $row['rendered_conflicts'] !== [])),
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode(['summary' => $summary, 'findings' => $findings], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(['metric', 'value'], collect($summary)->map(fn (int $value, string $key): array => [$key, $value])->values()->all());

        if ($findings === []) {
            return self::SUCCESS;
        }

        $this->table(
            ['uuid', 'type', 'legacy', 'trashed', 'issue', 'detail'],
            collect($findings)->flatMap(fn (array $row): array => [
                ...array_map(fn (array $mismatch): array => [
                    $row['uuid'], $row['item_type'], $row['legacy_import'] ? 'yes' : 'no', $row['trashed'] ? 'yes' : 'no', 'length',
                    "{$mismatch['number']} {$mismatch['direction']} {$mismatch['word']}: length {$mismatch['length']}, cells {$mismatch['cells']}",
                ], $row['length_mismatches']),
                ...array_map(fn (array $cell): array => [
                    $row['uuid'], $row['item_type'], $row['legacy_import'] ? 'yes' : 'no', $row['trashed'] ? 'yes' : 'no', 'stored conflict',
                    $this->describeConflict($cell),
                ], $row['stored_conflicts']),
                ...array_map(fn (array $cell): array => [
                    $row['uuid'], $row['item_type'], $row['legacy_import'] ? 'yes' : 'no', $row['trashed'] ? 'yes' : 'no', 'conflict when viewed',
                    $this->describeConflict($cell),
                ], $row['rendered_conflicts']),
            ])->all(),
        );

        return self::SUCCESS;
    }

    private function describeConflict(array $cell): string
    {
        $entries = array_map(
            fn (array $entry): string => "{$entry['number']} {$entry['direction']} {$entry['word']}={$entry['letter']}",
            $cell['entries'],
        );

        return "x{$cell['x']} y{$cell['y']}: ".implode(' / ', $entries);
    }
}
