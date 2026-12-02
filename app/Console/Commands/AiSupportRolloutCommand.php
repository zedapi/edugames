<?php

namespace App\Console\Commands;

use App\Models\AiSupportEvalRun;
use App\Models\AiSupportRollout;
use App\Services\Admin\AdminAuditLogService;
use App\Services\Support\Ai\AiSupportConfig;
use App\Services\Support\Ai\AiSupportPrompt;
use App\Services\Support\Ai\AiSupportRolloutRepository;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

class AiSupportRolloutCommand extends Command
{
    protected $signature = 'ai-support:rollout
        {--mode= : off, shadow or live}
        {--percentage= : 0-100 share of users on the AI path}
        {--categories= : comma-separated live categories (never refund; billing answers pricing questions only, account only self-service how-to)}
        {--fallback= : on or off; on requires a passed golden run for the fallback model}
        {--counsel-approved-at= : YYYY-MM-DD of counsel\'s written approval (D-08)}
        {--operator= : who runs the change, recorded in the audit log}
        {--allowlist-only : production before counsel approval: serve only AI_SUPPORT_QA_USER_IDS (O-191)}';

    protected $description = 'Show or change the AI support rollout row. The only writer of ai_support_rollout and the rollback tool (ai-support:rollout --mode=off).';

    public function handle(AdminAuditLogService $audit, AiSupportPrompt $prompt): int
    {
        $changes = array_filter([
            'mode' => $this->option('mode'),
            'percentage' => $this->option('percentage'),
            'categories' => $this->option('categories'),
            'fallback' => $this->option('fallback'),
            'counsel' => $this->option('counsel-approved-at'),
        ], fn (mixed $value): bool => $value !== null);

        if ($changes === []) {
            $this->printState();

            return self::SUCCESS;
        }

        try {
            $result = DB::transaction(fn (): array => $this->apply($changes, $prompt));
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        [$before, $after] = $result;

        $audit->record(null, null, 'ai_support.rollout_changed', 'AI support rollout changed', $before, $after, [
            'operator' => mb_substr((string) ($this->option('operator') ?? get_current_user()), 0, 120),
            'allowlist_only' => (bool) $this->option('allowlist-only'),
        ]);

        $this->printState();

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function apply(array $changes, AiSupportPrompt $prompt): array
    {
        $row = AiSupportRollout::query()->lockForUpdate()->find(1)
            ?? AiSupportRollout::query()->create(['id' => 1, 'mode' => AiSupportRollout::MODE_OFF, 'categories_live' => []]);

        $before = $this->snapshot($row);
        $next = $before;

        if (isset($changes['mode'])) {
            if (! in_array($changes['mode'], AiSupportRollout::modes(), true)) {
                throw new \InvalidArgumentException('mode must be off, shadow or live.');
            }

            $next['mode'] = $changes['mode'];
        }

        if (isset($changes['percentage'])) {
            if (! ctype_digit((string) $changes['percentage']) || (int) $changes['percentage'] > 100) {
                throw new \InvalidArgumentException('percentage must be an integer from 0 to 100.');
            }

            $next['percentage'] = (int) $changes['percentage'];
        }

        if (isset($changes['categories'])) {
            $categories = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $changes['categories'])))));
            $invalid = array_diff($categories, AiSupportRolloutRepository::liveCategories());

            if ($invalid !== []) {
                throw new \InvalidArgumentException('Not a live category: '.implode(', ', $invalid).'. Refund stays with staff; billing is answered only for pricing questions and account only for self-service how-tos.');
            }

            sort($categories);
            $next['categories_live'] = $categories;
        }

        if (isset($changes['fallback'])) {
            if (! in_array($changes['fallback'], ['on', 'off'], true)) {
                throw new \InvalidArgumentException('fallback must be on or off.');
            }

            if ($changes['fallback'] === 'on' && ! AiSupportEvalRun::query()
                ->where('agent_version', $prompt->agentVersion(AiSupportConfig::fallbackModel()))
                ->where('passed', true)
                ->exists()) {
                throw new \InvalidArgumentException('The fallback model has no passed golden run for its current agent_version.');
            }

            $next['fallback_enabled'] = $changes['fallback'] === 'on';
        }

        if (isset($changes['counsel'])) {
            $date = Carbon::createFromFormat('Y-m-d', (string) $changes['counsel']);

            if ($date === null || $date->format('Y-m-d') !== $changes['counsel']) {
                throw new \InvalidArgumentException('counsel-approved-at must be YYYY-MM-DD.');
            }

            $next['counsel_approved_at'] = $changes['counsel'];
        }

        $widened = AiSupportRollout::rank($next['mode']) > AiSupportRollout::rank($before['mode'])
            || $next['percentage'] > $before['percentage']
            || array_diff($next['categories_live'], $before['categories_live']) !== []
            || ($before['counsel_approved_at'] === null && $next['counsel_approved_at'] !== null);

        if ($widened
            && AiSupportRollout::rank($next['mode']) >= AiSupportRollout::rank(AiSupportRollout::MODE_SHADOW)
            && ! AiSupportEvalRun::query()
                ->where('agent_version', $prompt->agentVersion(AiSupportConfig::primaryModel()))
                ->where('passed', true)
                ->exists()) {
            throw new \InvalidArgumentException('The primary model has no passed golden run for its current agent_version.');
        }

        if (AiSupportRollout::rank($next['mode']) >= AiSupportRollout::rank(AiSupportRollout::MODE_SHADOW)
            && app()->environment('production')) {
            $this->option('allowlist-only') && $next['counsel_approved_at'] === null
                ? $this->assertAllowlistOnly()
                : $this->assertProductionGate($next);
        }

        $narrowed = AiSupportRollout::rank($next['mode']) < AiSupportRollout::rank($before['mode'])
            || $next['percentage'] < $before['percentage']
            || array_diff($before['categories_live'], $next['categories_live']) !== []
            || ($before['fallback_enabled'] && ! $next['fallback_enabled']);

        $row->forceFill([
            'mode' => $next['mode'],
            'percentage' => $next['percentage'],
            'categories_live' => $next['categories_live'],
            'fallback_enabled' => $next['fallback_enabled'],
            'counsel_approved_at' => $next['counsel_approved_at'],
            'rollout_epoch' => $before['rollout_epoch'] + ($narrowed ? 1 : 0),
            'updated_by' => mb_substr((string) ($this->option('operator') ?? get_current_user()), 0, 120),
        ])->save();

        return [$before, $this->snapshot($row->refresh())];
    }

    private function assertAllowlistOnly(): void
    {
        if (AiSupportConfig::qaUserIds() === []) {
            throw new \InvalidArgumentException('O-191: --allowlist-only needs AI_SUPPORT_QA_USER_IDS; without it nobody would be served.');
        }

        $this->warn('Allowlist-only: before counsel approval only user ids '.implode(',', AiSupportConfig::qaUserIds()).' reach the provider.');
    }

    /**
     * @param  array<string, mixed>  $next
     */
    private function assertProductionGate(array $next): void
    {
        if ($next['counsel_approved_at'] === null) {
            throw new \InvalidArgumentException('D-08: production shadow or live needs --counsel-approved-at (counsel\'s written approval).');
        }

        foreach (['uz', 'ru', 'en', 'de', 'es'] as $locale) {
            $processor = AiSupportConfig::processorName(AiSupportConfig::primaryModel());

            if (! str_contains((string) json_encode(__('legal.pages.privacy.sections', [], $locale), JSON_UNESCAPED_UNICODE), $processor)) {
                throw new \InvalidArgumentException('D-08: privacy §6 does not name the AI processor ('.$processor.') in locale '.$locale.'.');
            }
        }

        try {
            $legalCheck = Artisan::call('legal:publish-version', ['--check' => true]);
        } catch (Throwable) {
            $legalCheck = 1;
        }

        if ($legalCheck !== 0) {
            throw new \InvalidArgumentException('D-08: legal:publish-version --check must exit 0 (privacy §6 naming the AI processor published).');
        }
    }

    /**
     * @return array{mode: string, percentage: int, categories_live: list<string>, rollout_epoch: int, fallback_enabled: bool, counsel_approved_at: string|null}
     */
    private function snapshot(AiSupportRollout $row): array
    {
        $categories = array_values(array_filter((array) ($row->categories_live ?? []), 'is_string'));
        sort($categories);

        return [
            'mode' => (string) $row->mode,
            'percentage' => (int) $row->percentage,
            'categories_live' => $categories,
            'rollout_epoch' => (int) $row->rollout_epoch,
            'fallback_enabled' => (bool) $row->fallback_enabled,
            'counsel_approved_at' => $row->counsel_approved_at?->toDateString(),
        ];
    }

    private function printState(): void
    {
        $row = AiSupportRollout::query()->find(1);
        $state = $row instanceof AiSupportRollout ? $this->snapshot($row) : null;

        $this->line('env AI_SUPPORT_ENABLED='.(AiSupportConfig::enabled() ? 'true' : 'false'));
        $this->line('row '.json_encode($state, JSON_UNESCAPED_SLASHES));
        $effective = app(AiSupportRolloutRepository::class)->current();
        $this->line('effective mode='.$effective->mode.($effective->allowlistOnly ? ' allowlist='.implode(',', AiSupportConfig::qaUserIds()) : ''));
    }
}
