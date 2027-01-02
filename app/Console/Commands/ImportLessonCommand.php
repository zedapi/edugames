<?php

namespace App\Console\Commands;

use App\Services\Lessons\LessonImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\StreamableInputInterface;

class ImportLessonCommand extends Command
{
    public const LOCK_KEY = 'content:import-lesson';

    private const LOCK_SECONDS = 600;

    private const MOST_BYTES = 1_048_576;

    protected $signature = 'content:import-lesson
        {--apply : Write the lesson; without it the command only reports}
        {--digest= : Approved digest of the plan, required to apply}';

    protected $description = 'Validate one lesson file from standard input and create it as a draft or update it by its source.';

    public function handle(LessonImporter $importer): int
    {
        $contents = $this->contents();

        if ($contents !== null && strlen($contents) > self::MOST_BYTES) {
            $this->error('The file is larger than '.self::MOST_BYTES.' bytes; nothing was written.');

            return self::FAILURE;
        }

        if ($contents === null) {
            $this->error('Pass the lesson file on standard input; nothing was written.');

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            return $this->import($importer, $contents);
        }

        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);

        if (! $lock->get()) {
            $this->error('Another lesson import is running; nothing was written.');

            return self::FAILURE;
        }

        try {
            return $this->import($importer, $contents);
        } finally {
            $lock->release();
        }
    }

    private function import(LessonImporter $importer, string $contents): int
    {
        $plan = $importer->plan($contents);

        $this->line('Lesson: '.$this->shown($plan['source']));
        $this->line('Action: '.$plan['action']);
        $this->line('Slides: '.$plan['slides_count']);
        $this->line('File: '.$plan['file_hash']);

        foreach ($plan['warnings'] as $warning) {
            $this->warn('Warning: '.$this->shown($warning));
        }

        foreach ($plan['unchecked'] as $slide) {
            $this->warn('A person must check the '.$this->shown($slide));
        }

        if ($plan['digest'] === null) {
            foreach ($plan['problems'] as $problem) {
                $this->line('  - '.$this->shown($problem));
            }

            $this->error(count($plan['problems']).' problem(s); nothing was written.');

            return self::FAILURE;
        }

        $refusal = $this->digestRefusal($plan['digest']);

        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            $this->line('Digest: '.$plan['digest']);
            $this->info('Dry run: nothing was written. Re-run with --apply and the approved --digest to import.');

            return self::SUCCESS;
        }

        if ($plan['action'] === LessonImporter::ACTION_UNCHANGED) {
            $this->info('The stored lesson already holds this file; nothing was written.');

            return self::SUCCESS;
        }

        try {
            $lesson = $importer->apply($plan);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage().' Nothing was written.');

            return self::FAILURE;
        }

        $this->info("Imported: {$plan['action']} -> {$lesson?->uuid} ({$lesson?->status}).");

        return self::SUCCESS;
    }

    private function shown(string $text): string
    {
        return OutputFormatter::escape((string) preg_replace('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]+/u', ' ', mb_scrub($text)));
    }

    private function digestRefusal(string $digest): ?string
    {
        $given = $this->option('digest');

        if ($given === null && ! $this->option('apply')) {
            return null;
        }

        $expected = strtolower((string) $given);

        if (preg_match('/\A[0-9a-f]{64}\z/', $expected) !== 1) {
            return 'The --digest option must hold 64 hex characters, so nothing was written.';
        }

        return hash_equals($digest, $expected) ? null : 'The plan does not match the approved digest, so nothing was written.';
    }

    private function contents(): ?string
    {
        $stream = ($this->input instanceof StreamableInputInterface ? $this->input->getStream() : null) ?? STDIN;

        if (stream_isatty($stream)) {
            return null;
        }

        $contents = stream_get_contents($stream, self::MOST_BYTES + 1);

        return $contents === false || trim($contents) === '' ? null : $contents;
    }
}
