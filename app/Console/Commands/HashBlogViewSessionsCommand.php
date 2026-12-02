<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class HashBlogViewSessionsCommand extends Command
{
    private const CHUNK = 1000;

    protected $signature = 'blog:hash-view-sessions {--chunk=1000} {--pause-ms=100} {--apply}';

    protected $description = 'Replace legacy raw session identifiers in blog_post_views with their sha256 digest.';

    /**
     * This is a one-off remediation, not a migration: the rewrite touches every existing
     * row, and a migration would put an O(rows) statement loop inside the deploy's
     * `migrate` step with no way to pace it. Run it after the release, out of peak.
     *
     * Forward-only and idempotent: a value that is already a 64-character lowercase hex
     * digest is left alone, so a re-run and an interrupted run are both safe. No row is
     * deleted and no column is dropped.
     */
    public function handle(): int
    {
        if (! Schema::hasTable('blog_post_views') || ! Schema::hasColumn('blog_post_views', 'session_id')) {
            $this->components->warn('blog_post_views.session_id is absent; nothing to do.');

            return self::SUCCESS;
        }

        $chunk = max(1, min(5000, (int) ($this->option('chunk') ?: self::CHUNK)));
        $pauseMs = max(0, min(5000, (int) $this->option('pause-ms')));
        $apply = (bool) $this->option('apply');

        $lastId = 0;
        $scanned = 0;
        $rewritten = 0;

        while (true) {
            $rows = DB::table('blog_post_views')
                ->select(['id', 'session_id'])
                ->whereNotNull('session_id')
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit($chunk)
                ->get();

            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $lastId = (int) $row->id;
                $scanned++;
                $value = trim((string) $row->session_id);

                if ($value === '' || preg_match('/^[a-f0-9]{64}$/', $value) === 1) {
                    continue;
                }

                $rewritten++;

                if ($apply) {
                    DB::table('blog_post_views')
                        ->where('id', $row->id)
                        ->update(['session_id' => hash('sha256', $value)]);
                }
            }

            if ($pauseMs > 0) {
                usleep($pauseMs * 1000);
            }
        }

        $summary = ['scanned' => $scanned, 'rewritten' => $rewritten, 'applied' => $apply];
        Log::info('blog.view_sessions_hashed', $summary);

        $this->components->info($apply ? 'APPLIED' : 'DRY RUN (pass --apply to write)');
        $this->table(['Metric', 'Count'], [
            ['Rows scanned', $scanned],
            ['Raw identifiers rewritten', $rewritten],
        ]);

        return self::SUCCESS;
    }
}
