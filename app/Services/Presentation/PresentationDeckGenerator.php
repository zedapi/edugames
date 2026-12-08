<?php

namespace App\Services\Presentation;

use App\Models\AiMaterialAttempt;
use App\Services\Materials\AiGenerationConfig;
use Illuminate\Support\Facades\Log;

class PresentationDeckGenerator
{
    private const MAX_PROVIDER_CALLS = 2;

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
        $deliverable = null;

        while ($this->client->calls() < self::MAX_PROVIDER_CALLS) {
            if ($this->client->calls() > 0 && ! $this->hasTimeForAnotherCall($jobStartedAt)) {
                break;
            }

            $timeout = $this->client->calls() === 0
                ? AiGenerationConfig::deadlineSeconds(AiMaterialAttempt::KIND_PRESENTATION)
                : AiGenerationConfig::presentationRepairSeconds();

            try {
                $raw = $this->client->call($input, $timeout, $repair);
                $slides = deck_normalize_slides($raw, $input);
                $advisory = deck_script_advisory($slides, $input);

                if ($advisory === null) {
                    return deck_build_envelope($input, $slides, $started);
                }

                // OD-P9: a deck that renders is delivered. The mismatch buys one re-ask,
                // never a refusal, and the first deck stays in hand in case the re-ask dies.
                $deliverable ??= [$slides, $advisory];

                if ($this->client->calls() >= self::MAX_PROVIDER_CALLS || ! $this->hasTimeForAnotherCall($jobStartedAt)) {
                    break;
                }

                $repair = deck_advisory_repair_hint($advisory);
            } catch (\DeckValidationException $exception) {
                $lastError = $exception;
                $repair = $exception->getMessage();
            }
        }

        if ($deliverable !== null) {
            [$slides, $advisory] = $deliverable;

            Log::warning('materials.presentation.script_advisory', [
                'reason' => $advisory['reason'],
                'lang' => $advisory['lang'],
                'expected' => $advisory['expected'],
                'found' => $advisory['found'],
                'slide' => $advisory['slide'],
            ]);

            return deck_build_envelope($input, $slides, $started, $advisory);
        }

        throw $lastError;
    }

    private function hasTimeForAnotherCall(float $jobStartedAt): bool
    {
        $budget = AiGenerationConfig::presentationRepairSeconds();
        $remaining = AiGenerationConfig::jobTimeoutSeconds() - (microtime(true) - $jobStartedAt);

        return $remaining > $budget;
    }
}
