<?php

namespace App\Console\Commands;

use App\Services\Chess\ChessArenaService;
use Illuminate\Console\Command;

class FinalizeChessArenasCommand extends Command
{
    protected $signature = 'chess:finalize-arenas';

    protected $description = 'Write the final ranks of chess arenas that ended at least two minutes ago.';

    public function handle(ChessArenaService $arenas): int
    {
        if (! (bool) config('chess.enabled')) {
            return self::SUCCESS;
        }

        $finalized = $arenas->finalizeDue();

        if ($finalized > 0) {
            $this->info(sprintf('chess.arenas_finalized count=%d', $finalized));
        }

        return self::SUCCESS;
    }
}
