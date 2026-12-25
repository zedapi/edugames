<?php

namespace App\Services\Presentation;

use App\Models\AiMaterialAttempt;
use App\Services\Materials\AiGenerationConfig;
use App\Services\Materials\AiMaterialAttemptState;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

class PresentationDeckGenerator
{
    private const MAX_ANSWERS = 2;

    public function __construct(
        private readonly DeckProviderClient $client,
        private readonly AiMaterialAttemptState $attemptState,
    ) {}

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
        $lastUpstream = null;
        $deliverable = null;
        $answers = 0;
        $replacements = 0;
        $replacement = false;

        while ($answers < self::MAX_ANSWERS && $this->client->calls() < DeckProviderClient::MAX_DISPATCHES) {
            $budget = (int) floor(AiGenerationConfig::jobTimeoutSeconds() - (microtime(true) - $jobStartedAt)) - 5;
            if ($this->client->calls() > 0 && $budget < 10) {
                break;
            }
            $deadline = AiGenerationConfig::deadlineSeconds(AiMaterialAttempt::KIND_PRESENTATION);
            $timeout = $this->client->calls() === 0 ? $deadline : min(
                $replacement ? $deadline : AiGenerationConfig::presentationRepairSeconds(),
                $budget,
            );

            $answered = false;
            try {
                $raw = $this->client->call($input, $timeout, $repair, ! $replacement, $jobStartedAt + AiGenerationConfig::jobTimeoutSeconds() - 5);
                $answered = true;
                $answers++;
                $slides = deck_normalize_slides($raw, $input, true);
                $advisory = deck_script_advisory($slides, $input);

                if ($advisory === null) {
                    return deck_build_envelope($input, $slides, $started);
                }

                // OD-P9: a deck that renders is delivered. The mismatch buys one re-ask,
                // never a refusal, and the first deck stays in hand in case the re-ask dies.
                $deliverable ??= [$slides, $advisory];

                $repair = deck_advisory_repair_hint($advisory);
            } catch (\DeckValidationException $exception) {
                if (! $answered) {
                    $answers++;
                }
                $lastError = $exception;
                $repair = $exception->getMessage();
            } catch (\DeckUpstreamException $exception) {
                $lastUpstream = $exception;
                $budget = (int) floor(AiGenerationConfig::jobTimeoutSeconds() - (microtime(true) - $jobStartedAt)) - 5;
                $transient = $exception instanceof \DeckTransportException;
                $transport = $exception->getPrevious() instanceof ConnectionException || $exception->getPrevious() instanceof RequestException;
                $refused = match (true) {
                    $deliverable !== null => 'in_hand',
                    ! $transient => 'not_transient',
                    $replacements >= 1 || $answers >= self::MAX_ANSWERS || $this->client->calls() >= DeckProviderClient::MAX_DISPATCHES => 'no_slot',
                    $budget < 10 => 'no_budget',
                    default => null,
                };
                $retry = $transient && $refused === null;
                Log::warning('materials.presentation.call_failed', [
                    'attempt_id' => $this->attemptState->attemptId(),
                    'cause' => $transport ? 'transport' : 'upstream',
                    'deliverable' => $deliverable !== null,
                    'retry_attempted' => $retry,
                    'refused' => $refused,
                    'answers' => $answers,
                    'dispatches' => $this->client->calls(),
                ]);
                if ($deliverable !== null) {
                    break;
                }
                if (! $retry) {
                    throw $exception;
                }
                $replacements++;
                $replacement = true;

                continue;
            }
            $replacement = false;
        }

        if ($deliverable !== null) {
            [$slides, $advisory] = $deliverable;

            Log::warning('materials.presentation.script_advisory', [
                'attempt_id' => $this->attemptState->attemptId(),
                'reason' => $advisory['reason'],
                'lang' => $advisory['lang'],
                'expected' => $advisory['expected'],
                'found' => $advisory['found'],
                'slide' => $advisory['slide'],
            ]);

            return deck_build_envelope($input, $slides, $started, $advisory);
        }

        throw $lastUpstream ?? $lastError ?? new \DeckUpstreamException((string) __('materials.errors.ai_failed'));
    }
}
