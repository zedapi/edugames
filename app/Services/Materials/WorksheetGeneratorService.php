<?php

namespace App\Services\Materials;

use App\Exceptions\MaterialGenerationException;

class WorksheetGeneratorService
{
    public const MAX_DIGITS = 3;

    public const MAX_FRACTION_DIGITS = 2;

    public const OPERATIONS = ['addition', 'subtraction', 'multiplication', 'division', 'compare', 'fraction'];

    public const FRACTION_OPERATIONS = ['addition', 'subtraction', 'multiplication', 'division'];

    public function generate(array $config): array
    {
        $operations = $this->normalizeOperations($config);

        if ($operations === []) {
            throw new MaterialGenerationException(__('materials.errors.invalid_operation'));
        }

        $fractionOperations = $this->fractionOperations($operations);
        $ceiling = $fractionOperations === [] ? self::MAX_DIGITS : self::MAX_FRACTION_DIGITS;
        $firstDigits = max(1, min($ceiling, (int) ($config['first_digits'] ?? 2)));
        $secondDigits = max(1, min($ceiling, (int) ($config['second_digits'] ?? 2)));
        $count = max(12, min(25, (int) ($config['problem_count'] ?? 12)));
        $problems = [];
        $number = 1;

        if ($fractionOperations !== []) {
            $operations = ['fraction', ...$fractionOperations];

            foreach ($this->operationDistribution($fractionOperations, $count) as $operation => $operationCount) {
                for ($index = 0; $index < $operationCount; $index += 1) {
                    $problems[] = $this->fractionProblem($number++, $operation, $firstDigits, $secondDigits);
                }
            }
        } else {
            foreach ($this->operationDistribution($operations, $count) as $operation => $operationCount) {
                for ($index = 0; $index < $operationCount; $index += 1) {
                    $problems[] = $this->problem($number++, $operation, $firstDigits, $secondDigits, $index);
                }
            }
        }

        $primary = $fractionOperations === [] ? $operations[0] : 'fraction';

        return [
            'config' => [
                'operation' => $primary,
                'operations' => $operations,
                'first_digits' => $firstDigits,
                'second_digits' => $secondDigits,
                'problem_count' => $count,
            ],
            'problems' => $problems,
            'metadata' => [
                'topic' => __('materials.worksheet_title'),
                'operation' => count($operations) === 1 || $fractionOperations !== [] ? $primary : 'mixed',
                'operations' => $operations,
                'problemCount' => $count,
                'generatedAt' => now()->toIso8601String(),
            ],
        ];
    }

    private function fractionOperations(array $operations): array
    {
        if (! in_array('fraction', $operations, true)) {
            return [];
        }

        $selected = array_values(array_filter(
            $operations,
            fn (string $operation): bool => in_array($operation, self::FRACTION_OPERATIONS, true)
        ));

        return $selected === [] ? ['addition', 'subtraction'] : $selected;
    }

    private function normalizeOperations(array $config): array
    {
        $raw = $config['operations'] ?? [];

        if (! is_array($raw) && isset($config['operation'])) {
            $raw = [$config['operation']];
        }

        if (! is_array($raw) || $raw === []) {
            $raw = ['addition'];
        }

        return collect($raw)
            ->map(fn ($value): string => (string) $value)
            ->filter(fn (string $value): bool => in_array($value, self::OPERATIONS, true))
            ->unique()
            ->values()
            ->all();
    }

    private function operationDistribution(array $operations, int $count): array
    {
        $selectedCount = max(1, count($operations));
        $base = intdiv($count, $selectedCount);
        $remainder = $count % $selectedCount;
        $distribution = [];

        foreach (array_values($operations) as $index => $operation) {
            $distribution[$operation] = $base + ($index < $remainder ? 1 : 0);
        }

        return $distribution;
    }

    private function problem(int $number, string $operation, int $firstDigits, int $secondDigits, int $sequence): array
    {
        if ($operation === 'compare') {
            return $this->comparisonProblem($number, $firstDigits, $secondDigits, $sequence);
        }

        if ($operation === 'division') {
            return $this->divisionProblem($number, $firstDigits, $secondDigits);
        }

        $a = $this->numberWithDigits($firstDigits);
        $b = $this->numberWithDigits($secondDigits);

        if ($operation === 'subtraction' && $a < $b) {
            [$a, $b] = [$b, $a];
        }

        $answer = match ($operation) {
            'addition' => $a + $b,
            'subtraction' => $a - $b,
            'multiplication' => $a * $b,
        };

        return [
            'number' => $number,
            'a' => $a,
            'b' => $b,
            'operation' => $operation,
            'operator' => $this->operator($operation),
            'answer' => $answer,
            'answer_length' => max(1, strlen((string) $answer)),
        ];
    }

    private function divisionProblem(int $number, int $firstDigits, int $secondDigits): array
    {
        $dividendDigits = max($firstDigits, $secondDigits);
        $divisorDigits = min($firstDigits, $secondDigits);
        $lowest = $dividendDigits === 1 ? 1 : 10 ** ($dividendDigits - 1);
        $highest = (10 ** $dividendDigits) - 1;
        // Halving the divisor ceiling keeps room for a quotient above 1, so equal
        // digit counts cannot degenerate into "n / n = 1".
        $smallestDivisor = max(2, $divisorDigits === 1 ? 1 : 10 ** ($divisorDigits - 1));
        $largestDivisor = max($smallestDivisor, min((10 ** $divisorDigits) - 1, intdiv($highest, 2)));
        $divisor = random_int($smallestDivisor, $largestDivisor);
        $smallestQuotient = max(2, (int) ceil($lowest / $divisor));
        $largestQuotient = max($smallestQuotient, intdiv($highest, $divisor));
        $quotient = random_int($smallestQuotient, $largestQuotient);

        return [
            'number' => $number,
            'a' => $divisor * $quotient,
            'b' => $divisor,
            'operation' => 'division',
            'operator' => $this->operator('division'),
            'answer' => $quotient,
            'answer_length' => max(1, strlen((string) $quotient)),
        ];
    }

    private function fractionProblem(int $number, string $operation, int $firstDigits, int $secondDigits): array
    {
        $left = $this->properFraction($firstDigits);
        $right = $this->properFraction($secondDigits);
        $operator = $this->fractionOperator($operation);

        if ($operator === '-'
            && ($left['numerator'] * $right['denominator']) < ($right['numerator'] * $left['denominator'])) {
            [$left, $right] = [$right, $left];
        }

        $answer = match ($operator) {
            '-' => $this->subtractFractions($left, $right),
            '×' => $this->multiplyFractions($left, $right),
            '÷' => $this->divideFractions($left, $right),
            default => $this->addFractions($left, $right),
        };
        $answerText = $this->formatFraction($answer);

        return [
            'number' => $number,
            'a' => $this->formatFraction($left),
            'b' => $this->formatFraction($right),
            'operation' => 'fraction',
            'operator' => $operator,
            'fractions' => [
                'left' => $left,
                'right' => $right,
                'answer' => $answer,
            ],
            'answer' => $answerText,
            'answer_length' => max(1, strlen($answerText)),
        ];
    }

    private function fractionOperator(string $operation): string
    {
        return match ($operation) {
            'subtraction' => '-',
            'multiplication' => '×',
            'division' => '÷',
            default => '+',
        };
    }

    private function properFraction(int $digits): array
    {
        $lowest = $digits <= 1 ? 2 : 10 ** ($digits - 1);
        $highest = (10 ** max(1, $digits)) - 1;
        $denominator = random_int(max(2, $lowest), max(2, $highest));

        for ($attempt = 0; $attempt < 16; $attempt += 1) {
            $numerator = random_int(1, $denominator - 1);

            // The sheet prints the reduced fraction, so an unreduced operand
            // would silently shrink the digit count the slider promised.
            if ($this->gcd($numerator, $denominator) === 1) {
                return ['numerator' => $numerator, 'denominator' => $denominator];
            }
        }

        return ['numerator' => 1, 'denominator' => $denominator];
    }

    private function multiplyFractions(array $left, array $right): array
    {
        return $this->reduceFraction([
            'numerator' => $left['numerator'] * $right['numerator'],
            'denominator' => $left['denominator'] * $right['denominator'],
        ]);
    }

    private function divideFractions(array $left, array $right): array
    {
        return $this->reduceFraction([
            'numerator' => $left['numerator'] * $right['denominator'],
            'denominator' => max(1, $left['denominator'] * $right['numerator']),
        ]);
    }

    private function addFractions(array $left, array $right): array
    {
        return $this->reduceFraction([
            'numerator' => ($left['numerator'] * $right['denominator']) + ($right['numerator'] * $left['denominator']),
            'denominator' => $left['denominator'] * $right['denominator'],
        ]);
    }

    private function subtractFractions(array $left, array $right): array
    {
        return $this->reduceFraction([
            'numerator' => ($left['numerator'] * $right['denominator']) - ($right['numerator'] * $left['denominator']),
            'denominator' => $left['denominator'] * $right['denominator'],
        ]);
    }

    private function reduceFraction(array $fraction): array
    {
        $numerator = $fraction['numerator'];
        $denominator = max(1, $fraction['denominator']);
        $gcd = $this->gcd(abs($numerator), $denominator);

        return [
            'numerator' => intdiv($numerator, $gcd),
            'denominator' => intdiv($denominator, $gcd),
        ];
    }

    private function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return max(1, $a);
    }

    private function formatFraction(array $fraction): string
    {
        return $fraction['denominator'] === 1
            ? (string) $fraction['numerator']
            : $fraction['numerator'].'/'.$fraction['denominator'];
    }

    private function comparisonProblem(int $number, int $firstDigits, int $secondDigits, int $sequence): array
    {
        if ($firstDigits > $secondDigits) {
            $a = $this->numberWithDigits($firstDigits);
            $b = $this->numberWithDigits($secondDigits);
        } elseif ($firstDigits < $secondDigits) {
            $a = $this->numberWithDigits($firstDigits);
            $b = $this->numberWithDigits($secondDigits);
        } else {
            $mode = $sequence % 3;
            $a = $this->numberWithDigits($firstDigits);
            $b = $this->numberWithDigits($secondDigits);

            if ($mode === 2) {
                $b = $a;
            } elseif ($mode === 0) {
                if ($a >= $b) {
                    [$a, $b] = [$b, $a];
                }

                if ($a === $b) {
                    $b = $this->nextComparisonNumber($a, $secondDigits, true);
                }
            } else {
                if ($a <= $b) {
                    [$a, $b] = [$b, $a];
                }

                if ($a === $b) {
                    $a = $this->nextComparisonNumber($a, $firstDigits, true);
                }
            }
        }

        $answer = $this->comparisonAnswer($a, $b);

        return [
            'number' => $number,
            'a' => $a,
            'b' => $b,
            'operation' => 'compare',
            'operator' => '?',
            'answer' => $answer,
            'answer_length' => 1,
        ];
    }

    private function nextComparisonNumber(int $current, int $digits, bool $preferHigher): int
    {
        $min = $digits === 1 ? 1 : 10 ** ($digits - 1);
        $max = (10 ** $digits) - 1;

        if ($preferHigher && $current < $max) {
            return $current + 1;
        }

        if (! $preferHigher && $current > $min) {
            return $current - 1;
        }

        if ($current > $min) {
            return $current - 1;
        }

        return min($max, $current + 1);
    }

    private function comparisonAnswer(int $a, int $b): string
    {
        return match (true) {
            $a < $b => '<',
            $a > $b => '>',
            default => '=',
        };
    }

    private function numberWithDigits(int $digits): int
    {
        $min = $digits === 1 ? 1 : 10 ** ($digits - 1);
        $max = (10 ** $digits) - 1;

        return random_int($min, $max);
    }

    private function operator(string $operation): string
    {
        return match ($operation) {
            'subtraction' => '-',
            'multiplication' => 'x',
            'division' => '/',
            'compare' => '?',
            default => '+',
        };
    }
}
