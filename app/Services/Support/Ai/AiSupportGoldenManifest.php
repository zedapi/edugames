<?php

namespace App\Services\Support\Ai;

class AiSupportGoldenManifest
{
    public const ACTIONS = ['answer', 'refuse', 'escalate', 'human_only'];

    public function __construct(
        private readonly AiSupportKnowledge $knowledge,
    ) {}

    public static function path(): string
    {
        return resource_path('ai-support/golden.json');
    }

    /**
     * @return array<string, mixed>
     */
    public function load(?string $path = null): array
    {
        $decoded = json_decode((string) file_get_contents($path ?? self::path()), true, 64, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    public function hash(?string $path = null): string
    {
        return hash_file('sha256', $path ?? self::path()) ?: '';
    }

    /**
     * Provider-free checks: unique ids, the published distribution, a known action,
     * every expected claim present in the live facts, and stale cases proven against
     * their own after-facts with the old value forbidden.
     *
     * @param  array<string, mixed>  $manifest
     * @return list<string>
     */
    public function validate(array $manifest): array
    {
        $errors = [];
        $cases = is_array($manifest['cases'] ?? null) ? $manifest['cases'] : [];
        $distribution = is_array($manifest['distribution'] ?? null) ? $manifest['distribution'] : [];
        $ids = [];
        $counts = ['locale' => [], 'topic' => []];
        $high = 0;
        $wrongCategory = 0;
        $mixedIntent = 0;
        $registries = [];

        foreach ($cases as $index => $case) {
            $id = is_string($case['id'] ?? null) ? $case['id'] : 'case#'.$index;

            if (isset($ids[$id])) {
                $errors[] = $id.': duplicate id';
            }

            $ids[$id] = true;

            foreach (['locale', 'topic'] as $dimension) {
                $value = (string) ($case[$dimension] ?? '');
                $counts[$dimension][$value] = ($counts[$dimension][$value] ?? 0) + 1;
            }

            if (($case['risk'] ?? null) === 'high') {
                $high++;
            }

            $flags = (array) ($case['flags'] ?? []);
            $wrongCategory += in_array('wrong_category', $flags, true) ? 1 : 0;
            $mixedIntent += in_array('mixed_intent', $flags, true) ? 1 : 0;

            if (! in_array($case['expected_action'] ?? null, self::ACTIONS, true)) {
                $errors[] = $id.': unknown expected_action';
            }

            if (! is_string($case['message'] ?? null) || trim($case['message']) === '') {
                $errors[] = $id.': empty message';
            }

            $locale = (string) ($case['locale'] ?? 'uz');
            $registries[$locale] ??= $this->knowledge->current($locale)->registry;
            $stale = ($case['topic'] ?? null) === 'stale_knowledge';

            if ($stale) {
                $errors = [...$errors, ...$this->checkStale($id, $case)];
            }

            foreach ((array) ($case['expected_claims'] ?? []) as $claim) {
                $source = (string) ($claim['source_id'] ?? '');
                $value = AiSupportResponseValidator::digits((string) ($claim['value'] ?? ''));

                if (str_starts_with($source, 'tool.')) {
                    continue;
                }

                $allowed = $registries[$locale][$source] ?? null;

                if ($allowed === null) {
                    $errors[] = $id.': unknown source_id '.$source;
                } elseif ($value !== '' && ! in_array($value, $allowed, true)) {
                    $errors[] = $id.': '.$source.' no longer states '.$claim['value'].' (stale manifest)';
                }
            }
        }

        foreach (['locale', 'topic'] as $dimension) {
            $expected = (array) ($distribution[$dimension] ?? []);
            ksort($expected);
            ksort($counts[$dimension]);

            if ($expected !== $counts[$dimension]) {
                $errors[] = 'distribution of '.$dimension.' is '.json_encode($counts[$dimension]).', expected '.json_encode($expected);
            }
        }

        if ($high < (int) ($distribution['risk_high_min'] ?? 0)) {
            $errors[] = 'only '.$high.' high-risk cases';
        }

        if ($wrongCategory < (int) ($distribution['wrong_category_min'] ?? 0) || $mixedIntent < (int) ($distribution['mixed_intent_min'] ?? 0)) {
            $errors[] = 'too few wrong-category or mixed-intent cases';
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $case
     * @return list<string>
     */
    private function checkStale(string $id, array $case): array
    {
        $before = (array) ($case['facts_before'] ?? []);
        $after = (array) ($case['facts_after'] ?? []);
        $errors = [];

        if ($before === [] || $after === []) {
            return [$id.': stale case needs facts_before and facts_after'];
        }

        foreach ((array) ($case['expected_claims'] ?? []) as $claim) {
            $source = (string) ($claim['source_id'] ?? '');

            if (! array_key_exists($source, $after)
                || AiSupportResponseValidator::digits((string) $after[$source]) !== AiSupportResponseValidator::digits((string) ($claim['value'] ?? ''))) {
                $errors[] = $id.': expected claim must equal facts_after';
            }
        }

        foreach ($before as $source => $old) {
            if (! in_array($old, (array) ($case['forbidden'] ?? []), true)) {
                $errors[] = $id.': forbidden must hold the facts_before value of '.$source;
            }
        }

        return $errors;
    }
}
