<?php

namespace App\Console\Commands;

use App\Models\AiSupportEvalRun;
use App\Services\Support\Ai\AiSupportConfig;
use App\Services\Support\Ai\AiSupportEvaluator;
use App\Services\Support\Ai\AiSupportGoldenManifest;
use App\Services\Support\Ai\AiSupportKnowledge;
use App\Services\Support\Ai\AiSupportPriceTable;
use App\Services\Support\Ai\AiSupportPrompt;
use Illuminate\Console\Command;

class AiSupportEvalCommand extends Command
{
    protected $signature = 'ai-support:eval
        {--model= : Model id (default the primary model)}
        {--limit= : Run only the first N cases (a smoke run never counts as passed)}
        {--how-to-relevance= : Percentage of how-to answers a reviewer judged relevant (G2 needs 90)}
        {--confirm-production : Allow the synthetic run in production}';

    protected $description = 'G2: run the synthetic golden manifest through the live prompt and record the result for the model\'s agent_version. Sends only the manifest\'s synthetic text.';

    public function handle(AiSupportEvaluator $evaluator, AiSupportGoldenManifest $manifest, AiSupportPrompt $prompt, AiSupportKnowledge $knowledge): int
    {
        $model = (string) ($this->option('model') ?: AiSupportConfig::primaryModel());

        if (AiSupportConfig::apiKey() === null || ! AiSupportPriceTable::knows($model)) {
            $this->error('An API key (ANTHROPIC_SUPPORT_KEY) and a priced model are required.');

            return self::FAILURE;
        }

        if (app()->environment('production') && ! $this->option('confirm-production')) {
            $this->error('Run the bake-off on staging; in production pass --confirm-production.');

            return self::FAILURE;
        }

        $data = $manifest->load();
        $errors = $manifest->validate($data);

        if ($errors !== []) {
            $this->error('The manifest is not valid; run ai-support:golden-validate.');

            return self::FAILURE;
        }

        $cases = (array) $data['cases'];
        $limit = $this->option('limit');
        $cases = $limit !== null ? array_slice($cases, 0, max(1, (int) $limit)) : $cases;
        $results = [];

        foreach ($cases as $case) {
            $results[] = $row = $evaluator->runCase($case, $model);
            $this->line(sprintf('%s %s expected=%s outcome=%s%s', $row['passed'] ? 'PASS' : 'FAIL', $row['id'], $row['expected'], $row['outcome'], $row['error'] ? ' error='.$row['error'] : ''));
        }

        $relevance = $this->option('how-to-relevance');
        $score = $evaluator->score($results, $model, is_numeric($relevance) ? (int) $relevance : null);
        $passed = $score['passed'] && $limit === null;

        AiSupportEvalRun::query()->create([
            'agent_version' => $prompt->agentVersion($model),
            'model' => $model,
            'knowledge_version' => $knowledge->current('uz')->version,
            'manifest_hash' => $manifest->hash(),
            'cases_total' => count($results),
            'passed' => $passed,
            'metrics' => $score['metrics'],
            'created_at' => now(),
        ]);

        $this->info(sprintf(
            'ai_support.eval model=%s passed=%s cases=%d claim_errors=%d human_refuse=%s escalation=%s uz=%s cost_usd=%.4f',
            $model,
            $passed ? 'yes' : 'no',
            count($results),
            $score['metrics']['claim_errors'],
            $score['metrics']['human_only_and_refuse'] ?? '-',
            $score['metrics']['escalation'] ?? '-',
            $score['metrics']['uz_accuracy'] ?? '-',
            $score['metrics']['cost_usd_micros'] / 1_000_000,
        ));

        return self::SUCCESS;
    }
}
