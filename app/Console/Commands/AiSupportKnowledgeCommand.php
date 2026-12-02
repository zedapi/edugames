<?php

namespace App\Console\Commands;

use App\Services\Support\Ai\AiSupportKnowledge;
use Illuminate\Console\Command;

class AiSupportKnowledgeCommand extends Command
{
    protected $signature = 'ai-support:knowledge {--rebuild : Build a new snapshot from the live facts and point to it}';

    protected $description = 'Show or rebuild the AI support knowledge snapshot (public pricing facts, published policies, guide).';

    public function handle(AiSupportKnowledge $knowledge): int
    {
        if ($this->option('rebuild')) {
            $snapshot = $knowledge->rebuild();
            $this->info('ai_support.knowledge_rebuilt version='.$snapshot->knowledge_version);

            return self::SUCCESS;
        }

        $view = $knowledge->current('uz');
        $this->info('ai_support.knowledge version='.$view->version.' chars='.mb_strlen($view->text));

        return self::SUCCESS;
    }
}
