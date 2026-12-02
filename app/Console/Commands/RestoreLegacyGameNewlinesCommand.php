<?php

namespace App\Console\Commands;

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Support\LegacySqlDumpReader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The game importers originally collapsed all whitespace (including newlines)
 * in question/answer text, so migrated jeopardy/true-false questions lost their
 * line breaks (e.g. "... a) ... b) ..." rendered as one blob). This restores
 * the newlines IN PLACE from the SQL dump — matched within each set by the
 * collapsed text — without recreating items (so media links are preserved).
 */
final class RestoreLegacyGameNewlinesCommand extends Command
{
    protected $signature = 'legacy:restore-game-newlines
        {source? : SQL dump path; defaults to tmp/users_for_migrate/edugames.sql}
        {--apply : Persist the restored line breaks}';

    protected $description = 'Restore lost newlines in migrated jeopardy/true-false question text from the legacy SQL dump';

    private const QUIZ_COLUMNS = [
        'id', 'subject_id', 'category', 'content_type', 'content',
        'image_caption', 'answer_text', 'explanation', 'points', 'created_at', 'updated_at',
    ];

    private const TF_COLUMNS = [
        'id', 'subject_id', 'content_type', 'content', 'image_caption', 'is_correct', 'created_at', 'updated_at',
    ];

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $reader = new LegacySqlDumpReader(LegacySqlDumpReader::resolvePath(is_string($source) ? $source : null));
            $reader->assertReadable('Legacy SQL dump');

            $apply = (bool) $this->option('apply');

            // subject_id => [collapsed => multiline] for content + answer
            $quiz = $this->indexQuiz($reader);
            $trueFalse = $this->indexTrueFalse($reader);

            $report = ['jeopardy_sets' => 0, 'jeopardy_items' => 0, 'true_false_sets' => 0, 'true_false_items' => 0];

            $run = function () use ($quiz, $trueFalse, $apply, &$report): void {
                $this->restore('LQZS', 'jeopardy', $quiz, $apply, $report, 'jeopardy_sets', 'jeopardy_items', true);
                $this->restore('LTFS', 'true_false', $trueFalse, $apply, $report, 'true_false_sets', 'true_false_items', false);
            };

            // restoreItem() only writes when $apply is true, so preview does no
            // DB mutation and needs no transaction.
            $apply ? DB::transaction($run) : $run();

            $this->components->info($apply ? 'APPLIED' : 'PREVIEW');
            $this->table(['Metric', 'Count'], [
                ['Jeopardy sets touched', $report['jeopardy_sets']],
                ['Jeopardy items restored', $report['jeopardy_items']],
                ['True/false sets touched', $report['true_false_sets']],
                ['True/false items restored', $report['true_false_items']],
            ]);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * @param  array<int, array{content: array<string,string>, answer: array<string,string>}>  $index
     * @param  array<string, int>  $report
     */
    private function restore(string $prefix, string $itemType, array $index, bool $apply, array &$report, string $setKey, string $itemKey, bool $withAnswer): void
    {
        ContentSet::query()
            ->where('public_id', 'like', $prefix.'%')
            ->with(['items' => fn ($q) => $q->where('type', $itemType)])
            ->chunkById(200, function ($sets) use ($index, $apply, &$report, $setKey, $itemKey, $withAnswer): void {
                foreach ($sets as $set) {
                    $legacyId = (int) data_get($set->config, 'legacy_set_id');
                    $maps = $index[$legacyId] ?? null;

                    if ($maps === null) {
                        continue;
                    }

                    $touched = false;

                    foreach ($set->items as $item) {
                        if ($this->restoreItem($item, $maps, $apply, $withAnswer)) {
                            $report[$itemKey]++;
                            $touched = true;
                        }
                    }

                    if ($touched) {
                        $report[$setKey]++;
                    }
                }
            });
    }

    /**
     * @param  array{content: array<string,string>, answer: array<string,string>}  $maps
     */
    private function restoreItem(ContentItem $item, array $maps, bool $apply, bool $withAnswer): bool
    {
        $changed = false;

        $prompt = (string) $item->prompt;
        $collapsedPrompt = $this->collapse($prompt);
        $promptTarget = $maps['content'][$collapsedPrompt] ?? null;
        if ($collapsedPrompt !== '' && is_string($promptTarget) && $promptTarget !== $prompt) {
            if ($apply) {
                $item->prompt = $promptTarget;
            }
            $changed = true;
        }

        if ($withAnswer) {
            $payload = is_array($item->answer_payload) ? $item->answer_payload : [];
            $answer = (string) ($payload['answer'] ?? '');
            $collapsedAnswer = $this->collapse($answer);
            $answerTarget = $maps['answer'][$collapsedAnswer] ?? null;
            if ($collapsedAnswer !== '' && is_string($answerTarget) && $answerTarget !== $answer) {
                if ($apply) {
                    $payload['answer'] = $answerTarget;
                    $item->answer_payload = $payload;
                }
                $changed = true;
            }
        }

        if ($changed && $apply) {
            $item->save();
        }

        return $changed;
    }

    /**
     * @return array<int, array{content: array<string,string>, answer: array<string,string>}>
     */
    private function indexQuiz(LegacySqlDumpReader $reader): array
    {
        $index = [];

        foreach ($reader->rows('quiz_questions', self::QUIZ_COLUMNS) as $row) {
            $subjectId = (int) ($row['subject_id'] ?? 0);
            $this->addMulti($index, $subjectId, 'content', $row['content'] ?? null);
            $this->addMulti($index, $subjectId, 'answer', $row['answer_text'] ?? null);
        }

        return $index;
    }

    /**
     * @return array<int, array{content: array<string,string>, answer: array<string,string>}>
     */
    private function indexTrueFalse(LegacySqlDumpReader $reader): array
    {
        $index = [];

        foreach ($reader->rows('true_false_questions', self::TF_COLUMNS) as $row) {
            $subjectId = (int) ($row['subject_id'] ?? 0);
            $this->addMulti($index, $subjectId, 'content', $row['content'] ?? null);
        }

        return $index;
    }

    /**
     * Only index values whose multiline form actually differs from the collapsed
     * form (i.e. genuinely contains a line break); drop ambiguous collisions.
     *
     * @param  array<int, array<string, array<string,string|false>>>  $index
     */
    private function addMulti(array &$index, int $subjectId, string $field, mixed $value): void
    {
        $multiline = $this->multiline($value);

        if ($multiline === null || ! str_contains($multiline, "\n")) {
            return;
        }

        $collapsed = $this->collapse($multiline);

        if ($collapsed === '') {
            return;
        }

        // Mark collisions as false so we never restore an ambiguous match.
        if (array_key_exists($collapsed, $index[$subjectId][$field] ?? [])) {
            if ($index[$subjectId][$field][$collapsed] !== $multiline) {
                $index[$subjectId][$field][$collapsed] = false;
            }

            return;
        }

        $index[$subjectId][$field][$collapsed] = $multiline;
    }

    private function collapse(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }

    private function multiline(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $text = str_replace(["\r\n", "\r"], "\n", $value);
        $text = preg_replace('/[ \t\x{00A0}]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/ *\n */', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;
        $text = trim($text);

        return $text === '' ? null : $text;
    }
}
