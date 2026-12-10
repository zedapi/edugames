<?php

namespace App\Services\Materials;

use App\Models\AiMaterialAttempt;
use App\Services\Admin\AdminSettingsService;

/**
 * The only reader of the admin kill switch and of the provider keys. The controller needs
 * the same answer the transport needs, and a fact with two readers drifts, so both ask here.
 */
final class AiGenerationGate
{
    public const DECISION_REFUSE = 'refuse';

    public const DECISION_QUEUE = 'queue';

    public const DECISION_SYNCHRONOUS = 'synchronous';

    /**
     * Read through the settings service, not config(): a queue worker snapshots config at
     * boot and lives for an hour, so a kill switch turned off meanwhile would not reach it
     * and OD-6's cancellation would never fire.
     */
    public static function generationEnabled(): bool
    {
        return (bool) app(AdminSettingsService::class)->currentValue('ai.generation_enabled');
    }

    /**
     * @return list<string>
     */
    public static function crosswordKeys(): array
    {
        return array_values(array_unique(array_filter([
            trim((string) config('edugames.openai.crossword_key')),
            trim((string) config('edugames.openai.topic_key')),
        ], fn (string $key): bool => $key !== '')));
    }

    public static function topicKey(): ?string
    {
        $key = trim((string) config('edugames.openai.topic_key'));

        return $key === '' ? null : $key;
    }

    /**
     * A route that cannot reach the provider is never queued: a topic without a key and a
     * crossword the teacher's own words already fill are generated locally today and answer
     * in milliseconds. Only a generation that will actually be billed goes onto the queue.
     *
     * @param  array<string, mixed>  $input
     */
    public static function decide(string $kind, array $input = []): string
    {
        if ($kind === AiMaterialAttempt::KIND_TOPIC) {
            if (self::topicKey() === null) {
                return self::DECISION_SYNCHRONOUS;
            }

            return self::queueIsUsable() ? self::DECISION_QUEUE : self::DECISION_REFUSE;
        }

        if ($kind === AiMaterialAttempt::KIND_PRESENTATION) {
            if (! self::generationEnabled()) {
                return self::DECISION_REFUSE;
            }

            if (! self::queueIsUsable()) {
                return self::DECISION_REFUSE;
            }

            if (self::topicKey() === null) {
                return self::DECISION_REFUSE;
            }

            return self::DECISION_QUEUE;
        }

        if ($kind === AiMaterialAttempt::KIND_READING) {
            if (self::topicKey() === null && self::crosswordKeys() === []) {
                return self::DECISION_REFUSE;
            }

            return self::queueIsUsable() ? self::DECISION_QUEUE : self::DECISION_REFUSE;
        }

        if (! self::crosswordNeedsProvider($input)) {
            return self::DECISION_SYNCHRONOUS;
        }

        if (self::crosswordKeys() === [] || ! self::queueIsUsable()) {
            return self::DECISION_REFUSE;
        }

        return self::DECISION_QUEUE;
    }

    /**
     * Nothing is queued into a broken fence: a configuration violating the timing chain
     * refuses here, where the quota is not yet reserved, instead of taking the month and
     * failing the teacher after the wait. Checked after the synchronous branches above, so
     * a route that never reaches the provider keeps answering while the chain is wrong.
     */
    private static function queueIsUsable(): bool
    {
        return self::generationEnabled() && AiGenerationConfig::timingChainIsValid();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private static function crosswordNeedsProvider(array $input): bool
    {
        if ($input === []) {
            return true;
        }

        // Resolved per call, not injected: the rule belongs to the generator, and a second
        // copy of it here would let the boundary refuse a grid the generator can build.
        return app(CrosswordGeneratorService::class)->missingWordCount(
            (int) ($input['word_count'] ?? 0),
            (array) ($input['custom_words'] ?? []),
        ) > 0;
    }
}
