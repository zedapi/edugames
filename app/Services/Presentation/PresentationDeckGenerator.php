<?php

namespace App\Services\Presentation;

use App\Models\AiMaterialAttempt;
use App\Services\Materials\AiGenerationConfig;

class PresentationDeckGenerator
{
    public function __construct(private readonly DeckProviderClient $client) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function generate(array $input, float $jobStartedAt): array
    {
        require_once app_path('Services/Presentation/DeckEngine.php');

        $started = microtime(true);
        $repair = null;
        $lastError = null;

        for ($attempt = 0; $attempt < 2; $attempt++) {
            if ($attempt === 1) {
                $repairBudget = AiGenerationConfig::presentationRepairSeconds();
                $remaining = AiGenerationConfig::jobTimeoutSeconds() - (microtime(true) - $jobStartedAt);
                if ($remaining <= $repairBudget) {
                    break;
                }
            }

            $timeout = $attempt === 0
                ? AiGenerationConfig::deadlineSeconds(AiMaterialAttempt::KIND_PRESENTATION)
                : AiGenerationConfig::presentationRepairSeconds();

            try {
                $raw = $this->client->call($input, $timeout, $repair);
                $slides = deck_normalize_slides($raw, $input);

                return deck_build_envelope($input, $slides, $started);
            } catch (\DeckValidationException $exception) {
                $lastError = $exception;
                $repair = $exception->getMessage();
            }
        }

        throw $lastError ?? new \DeckValidationException('Generated deck failed validation');
    }
}
