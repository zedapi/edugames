<?php

namespace App\Services\Games;

/**
 * Opaque one-use grading capabilities for Baraban choice questions.
 *
 * A multiple-choice answer key cannot be shipped in any form the browser can
 * compare against: the candidate set is small and fully visible, so any digest
 * the client can recompute reveals the answer. Choice questions therefore carry
 * only a random token, and the correct option ids stay server-side until the
 * player has actually committed to a pick.
 */
class BarabanAnswerGrader
{
    private const TTL_SECONDS = 7200;

    /**
     * @param  array<int, string>  $correctOptionIds
     */
    public function issueToken(array $correctOptionIds): string
    {
        $token = bin2hex(random_bytes(20));

        cache()->put(
            $this->cacheKey($token),
            array_values(array_unique(array_map(
                static fn (string $id): string => trim($id),
                $correctOptionIds,
            ))),
            now()->addSeconds(self::TTL_SECONDS),
        );

        return $token;
    }

    /**
     * @param  array<int, mixed>  $content
     */
    public function revision(int $itemId, array $content): string
    {
        // Keyed: a plain digest would let the client test which option is correct.
        return hash_hmac(
            'sha256',
            'baraban-revision|'.json_encode([$itemId, $content], JSON_THROW_ON_ERROR),
            (string) config('app.key'),
        );
    }

    /**
     * @return array{correct: bool, correctOptionIds: array<int, string>}|null
     */
    public function grade(string $token, string $selectedOptionId): ?array
    {
        $token = trim($token);

        if ($token === '' || ! preg_match('/^[a-f0-9]{40}$/', $token)) {
            return null;
        }

        $correctOptionIds = cache()->get($this->cacheKey($token));

        if (! is_array($correctOptionIds) || $correctOptionIds === []) {
            return null;
        }

        // The capability is spent on first use so a client cannot probe options
        // one at a time until the key falls out.
        cache()->forget($this->cacheKey($token));

        return [
            'correct' => in_array(trim($selectedOptionId), $correctOptionIds, true),
            'correctOptionIds' => array_values($correctOptionIds),
        ];
    }

    private function cacheKey(string $token): string
    {
        return 'baraban:grade:'.$token;
    }
}
