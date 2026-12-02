<?php

namespace App\Console\Commands;

use App\Services\Support\Ai\AiSupportGoldenManifest;
use Illuminate\Console\Command;

class AiSupportGoldenValidateCommand extends Command
{
    protected $signature = 'ai-support:golden-validate {--path= : Manifest path (default resources/ai-support/golden.json)}';

    protected $description = 'Check the AI support golden manifest without calling the provider: ids, distribution, actions, and every expected claim against the live public facts.';

    public function handle(AiSupportGoldenManifest $manifest): int
    {
        $path = $this->option('path') ?: AiSupportGoldenManifest::path();
        $errors = $manifest->validate($manifest->load((string) $path));

        foreach ($errors as $error) {
            $this->error($error);
        }

        $this->info(sprintf('ai_support.golden_validate errors=%d manifest=%s', count($errors), $manifest->hash((string) $path)));

        return $errors === [] ? self::SUCCESS : self::FAILURE;
    }
}
