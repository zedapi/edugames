<?php

namespace App\Services\Support\Ai;

final class AiSupportPriceTable
{
    public const VERSION = '2026-10-15';

    /**
     * USD per million tokens, from https://platform.claude.com/docs/en/about-claude/pricing and
     * https://developers.openai.com/api/docs/pricing (Standard tier) as read on 2026-10-15.
     * OpenAI has no cache-write premium, so both write columns equal the input price.
     * Change only together with VERSION.
     *
     * @var array<string, array{input: float, write_5m: float, write_1h: float, cache_read: float, output: float}>
     */
    private const PRICES = [
        'claude-sonnet-5-5' => ['input' => 2.00, 'write_5m' => 2.50, 'write_1h' => 4.00, 'cache_read' => 0.10, 'output' => 10.00],
        'claude-haiku-4-5' => ['input' => 1.00, 'write_5m' => 1.25, 'write_1h' => 2.00, 'cache_read' => 0.10, 'output' => 5.00],
        'gpt-5.4-mini' => ['input' => 0.75, 'write_5m' => 0.75, 'write_1h' => 0.75, 'cache_read' => 0.075, 'output' => 4.50],
        'gpt-5-mini' => ['input' => 0.25, 'write_5m' => 0.25, 'write_1h' => 0.25, 'cache_read' => 0.025, 'output' => 2.00],
        'gpt-4.1-mini' => ['input' => 0.40, 'write_5m' => 0.40, 'write_1h' => 0.40, 'cache_read' => 0.10, 'output' => 1.60],
        'gpt-4.1' => ['input' => 2.00, 'write_5m' => 2.00, 'write_1h' => 2.00, 'cache_read' => 0.50, 'output' => 8.00],
    ];

    public static function knows(string $model): bool
    {
        return array_key_exists($model, self::PRICES);
    }

    public static function costMicros(string $model, ProviderUsage $usage): int
    {
        $price = self::PRICES[$model] ?? null;

        if ($price === null) {
            throw new \InvalidArgumentException('No price for model '.$model);
        }

        $usd = ($usage->inputTokens * $price['input']
            + $usage->cacheWrite5mTokens * $price['write_5m']
            + $usage->cacheWrite1hTokens * $price['write_1h']
            + $usage->cacheReadTokens * $price['cache_read']
            + $usage->outputTokens * $price['output']) / 1_000_000;

        return (int) ceil($usd * 1_000_000);
    }
}
