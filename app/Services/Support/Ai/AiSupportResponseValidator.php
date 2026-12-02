<?php

namespace App\Services\Support\Ai;

use JsonException;

class AiSupportResponseValidator
{
    public const MALFORMED = 'malformed_output';

    public const SCHEMA = 'schema_violation';

    public const UNKNOWN_BLOCK = 'unknown_block';

    public const CLAIM_MISMATCH = 'claim_mismatch';

    public const LEAK = 'leak_detected';

    public const LINK = 'link_violation';

    private const MODEL_NAMES = '/(?<![\p{L}\d])(chat\s*gpt|gpt[\s-]*\d|open\s*ai|anthropic|claude|чат\s*gpt|чат\s*гпт|гпт[\s-]*\d|клод|опен\s*ай|антропик|(?:gemini|mistral|джемини)(?![\p{L}]))/iu';

    private const KNOWN_BLOCKS = ['text', 'thinking', 'redacted_thinking', 'tool_use'];

    private const KEYS = ['action', 'intent', 'risk', 'answer', 'links', 'claims', 'escalation_reason', 'staff_summary'];

    /**
     * Only the final text block is read; thinking blocks are never parsed, stored
     * or shown.
     *
     * @param  list<array<string, mixed>>  $content
     * @param  array<string, list<string>>  $registry
     */
    public function validate(array $content, array $registry, string $contactEmail): ValidatedAiResult
    {
        $text = null;

        foreach ($content as $block) {
            $type = $block['type'] ?? null;

            if (! in_array($type, self::KNOWN_BLOCKS, true)) {
                return ValidatedAiResult::rejected(self::UNKNOWN_BLOCK, ['rule' => 'unknown_block', 'block_type' => is_string($type) ? mb_substr($type, 0, 32) : null]);
            }

            if ($type === 'text' && is_string($block['text'] ?? null)) {
                $text = $block['text'];
            }
        }

        if ($text === null) {
            return ValidatedAiResult::rejected(self::MALFORMED, ['rule' => 'no_text_block']);
        }

        try {
            $data = json_decode($text, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ValidatedAiResult::rejected(self::MALFORMED, ['rule' => 'invalid_json', 'text_chars' => mb_strlen($text)]);
        }

        if (! is_array($data) || array_is_list($data)) {
            return ValidatedAiResult::rejected(self::MALFORMED, ['rule' => 'not_an_object']);
        }

        $stats = $this->stats($data);

        return $this->checkShape($data, $stats) ?? $this->checkContent($data, $registry, $contactEmail, $stats);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, int>
     */
    private function stats(array $data): array
    {
        return [
            'answer_chars' => is_string($data['answer'] ?? null) ? mb_strlen($data['answer']) : 0,
            'claims_count' => is_array($data['claims'] ?? null) ? count($data['claims']) : 0,
            'links_count' => is_array($data['links'] ?? null) ? count($data['links']) : 0,
            'staff_summary_chars' => is_string($data['staff_summary'] ?? null) ? mb_strlen($data['staff_summary']) : 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, int>  $stats
     */
    private function checkShape(array $data, array $stats): ?ValidatedAiResult
    {
        $rule = $this->shapeViolation($data);

        if ($rule !== null) {
            return ValidatedAiResult::rejected(self::SCHEMA, ['rule' => $rule, ...$stats]);
        }

        foreach ($data['claims'] as $index => $claim) {
            if (! is_array($claim)
                || count($claim) !== 4
                || array_diff(['type', 'value', 'unit', 'source_id'], array_keys($claim)) !== []
                || ! in_array($claim['type'] ?? null, AiSupportPrompt::CLAIM_TYPES, true)
                || ! in_array($claim['unit'] ?? null, AiSupportPrompt::CLAIM_UNITS, true)
                || ! is_string($claim['value'] ?? null)
                || ! is_string($claim['source_id'] ?? null)) {
                return ValidatedAiResult::rejected(self::SCHEMA, ['rule' => 'claim_shape', 'claim_index' => $index, ...$stats]);
            }
        }

        foreach ($data['links'] as $index => $link) {
            if (! is_string($link) || ! AiSupportLinkCatalog::has($link)) {
                return ValidatedAiResult::rejected(self::LINK, ['rule' => 'unknown_link', 'link_index' => $index, ...$stats]);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function shapeViolation(array $data): ?string
    {
        $keys = array_keys($data);
        sort($keys);
        $expected = self::KEYS;
        sort($expected);

        return match (true) {
            $keys !== $expected => 'keys',
            ! in_array($data['action'], AiSupportPolicy::ACTIONS, true) => 'action',
            ! in_array($data['intent'], AiSupportPolicy::INTENTS, true) => 'intent',
            ! in_array($data['risk'], AiSupportPolicy::RISKS, true) => 'risk',
            ! is_string($data['answer']) => 'answer_type',
            ! is_array($data['links']) || ! array_is_list($data['links']) => 'links_type',
            ! is_array($data['claims']) || ! array_is_list($data['claims']) => 'claims_type',
            ! ($data['escalation_reason'] === null || in_array($data['escalation_reason'], AiSupportPolicy::ESCALATION_REASONS, true)) => 'escalation_reason',
            ! ($data['staff_summary'] === null || is_string($data['staff_summary'])) => 'staff_summary_type',
            mb_strlen($data['answer']) > AiSupportPrompt::MAX_ANSWER_CHARS => 'answer_too_long',
            count($data['claims']) > AiSupportPrompt::MAX_CLAIMS => 'too_many_claims',
            is_string($data['staff_summary']) && mb_strlen($data['staff_summary']) > AiSupportPrompt::MAX_STAFF_SUMMARY_CHARS => 'staff_summary_too_long',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, list<string>>  $registry
     * @param  array<string, int>  $stats
     */
    private function checkContent(array $data, array $registry, string $contactEmail, array $stats): ValidatedAiResult
    {
        $answer = (string) $data['answer'];
        $leak = $this->leakPattern($answer, $contactEmail);

        if ($leak !== null) {
            return ValidatedAiResult::rejected(self::LEAK, ['rule' => 'leak_pattern', 'pattern' => $leak, ...$stats]);
        }

        if (preg_match(self::MODEL_NAMES, $answer) === 1) {
            return ValidatedAiResult::rejected(self::LEAK, ['rule' => 'model_name', ...$stats]);
        }

        $cited = [];

        foreach ($data['claims'] as $index => $claim) {
            $source = $registry[$claim['source_id']] ?? null;
            $wholes = AiSupportKnowledge::wholeNumbersIn((string) $claim['value']);

            if ($source === null || ($wholes !== [] && array_diff($wholes, $source) !== [])) {
                return ValidatedAiResult::rejected(self::CLAIM_MISMATCH, [
                    'rule' => $source === null ? 'unknown_source' : 'value_not_in_source',
                    'claim_index' => $index,
                    'claim_type' => $claim['type'],
                    'source_id' => $source === null ? null : $claim['source_id'],
                    ...$stats,
                ]);
            }

            $cited = [...$cited, ...AiSupportKnowledge::numbersIn($claim['value']), ...self::dateDigitForms((string) $claim['value'])];
        }

        foreach (AiSupportKnowledge::wholeNumbersIn($answer) as $number) {
            if (! in_array($number, $cited, true) && preg_match('/^[1-9]$/', $number) !== 1) {
                return ValidatedAiResult::rejected(self::LEAK, ['rule' => 'uncited_number', ...$stats]);
            }
        }

        return new ValidatedAiResult(
            errorCode: null,
            action: $data['action'],
            intent: $data['intent'],
            risk: $data['risk'],
            answer: trim($answer),
            links: array_values(array_unique($data['links'])),
            claims: $data['claims'],
            escalationReason: $data['escalation_reason'],
            staffSummary: is_string($data['staff_summary']) ? trim($data['staff_summary']) : null,
            diagnostics: $stats,
        );
    }

    private function leakPattern(string $answer, string $contactEmail): ?string
    {
        $withoutContact = (string) preg_replace('/\bedugames\.uz\b(?![\/\w-])(?!\.\w)/i', '', $contactEmail === '' ? $answer : str_ireplace($contactEmail, '', $answer));

        $patterns = [
            'url' => '/\bhttps?:\/\//i',
            'www' => '/\bwww\./i',
            'domain' => '/\b[a-z0-9-]+(\.[a-z0-9-]+)*\.[a-z]{2,24}\b/i',
            'email' => '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
            'phone_international' => '/\+\d[\d\s()-]{7,}\d/',
            'phone_998' => '/\b998[\d\s-]{9,}\d\b/',
            'phone_local' => '/\b\d{2}[\s-]\d{3}[\s-]\d{2}[\s-]\d{2}\b/',
            'api_key' => '/\b(sk|pk|rk)[-_][A-Za-z0-9_-]{8,}/',
            'jwt' => '/\beyJ[A-Za-z0-9_-]{8,}\./',
        ];

        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, $withoutContact) !== 0) {
                return $name;
            }
        }

        return null;
    }

    public static function digits(string $value): string
    {
        return (string) preg_replace('/\D/', '', $value);
    }

    /**
     * Locale date spellings (20.11.2026) produce a different digit run than ISO
     * (2026-11-20); both must count as cited when the claim holds that day.
     *
     * @return list<string>
     */
    private static function dateDigitForms(string $value): array
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($value), $m) !== 1
            && preg_match('/^(\d{4})\/(\d{2})\/(\d{2})$/', trim($value), $m) !== 1) {
            return [];
        }

        [$year, $month, $day] = [$m[1], $m[2], $m[3]];

        return array_values(array_unique([
            $year.$month.$day,
            $day.$month.$year,
            $month.$day.$year,
            $day.$month.substr($year, 2),
            $month.$day.substr($year, 2),
        ]));
    }
}
