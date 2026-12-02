<?php

namespace App\Jobs;

use App\Services\Support\Ai\AiSupportConfig;
use App\Services\Support\Ai\AiSupportKnowledge;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

class RebuildAiSupportKnowledge implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $timeout = 60;

    public int $uniqueFor = 60;

    public function handle(AiSupportKnowledge $knowledge): void
    {
        if (! AiSupportConfig::enabled()) {
            return;
        }

        $knowledge->rebuild();
    }
}
