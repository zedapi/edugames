<?php

namespace App\Console\Commands;

use App\Models\ContactMessage;
use Illuminate\Console\Command;

class PruneContactMessagesCommand extends Command
{
    protected $signature = 'contact:prune-messages {--apply : Delete the rows instead of only counting them}';

    protected $description = 'Delete contact-form messages older than the retention period.';

    public function handle(): int
    {
        $days = (int) config('edugames.contact.retention_days');

        if ($days < 1) {
            $this->error('No contact message retention period is configured; nothing was removed.');

            return self::FAILURE;
        }

        $expired = ContactMessage::query()->where('created_at', '<', now()->subDays($days));

        if (! $this->option('apply')) {
            $this->info("{$expired->count()} contact messages are older than {$days} days. Run with --apply to delete them.");

            return self::SUCCESS;
        }

        $deleted = 0;

        $expired->chunkById(200, function ($messages) use (&$deleted): void {
            $deleted += ContactMessage::query()->whereKey($messages->modelKeys())->delete();
        });

        $this->info("Deleted {$deleted} contact messages older than {$days} days.");

        return self::SUCCESS;
    }
}
