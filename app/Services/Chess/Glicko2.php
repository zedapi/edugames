<?php

namespace App\Services\Chess;

class Glicko2
{
    private const SCALE = 173.7178;

    private const CENTER = 1500.0;

    private const CONVERGENCE = 0.000001;

    public function __construct(
        private readonly float $tau = 0.5,
        private readonly float $minDeviation = 0.0,
    ) {}

    /**
     * @param  array<int, array{0: float, 1: float, 2: float}>  $results  opponent rating, opponent deviation, score
     * @return array{rating: float, deviation: float, volatility: float}
     */
    public function update(float $rating, float $deviation, float $volatility, array $results): array
    {
        $mu = ($rating - self::CENTER) / self::SCALE;
        $phi = $deviation / self::SCALE;

        if ($results === []) {
            $phiStar = sqrt($phi * $phi + $volatility * $volatility);

            return $this->pack($mu, $this->floorPhi($phiStar), $volatility);
        }

        $v = 0.0;
        $improvement = 0.0;

        foreach ($results as [$opponentRating, $opponentDeviation, $score]) {
            $muJ = ($opponentRating - self::CENTER) / self::SCALE;
            $phiJ = $opponentDeviation / self::SCALE;
            $g = $this->g($phiJ);
            $e = $this->expected($mu, $muJ, $phiJ);

            $v += $g * $g * $e * (1 - $e);
            $improvement += $g * ($score - $e);
        }

        $v = 1 / $v;
        $delta = $v * $improvement;

        $newVolatility = $this->volatility($phi, $volatility, $v, $delta);
        $phiStar = sqrt($phi * $phi + $newVolatility * $newVolatility);
        $newPhi = 1 / sqrt(1 / ($phiStar * $phiStar) + 1 / $v);
        $newMu = $mu + $newPhi * $newPhi * $improvement;

        return $this->pack($newMu, $this->floorPhi($newPhi), $newVolatility);
    }

    private function floorPhi(float $phi): float
    {
        return max($phi, $this->minDeviation / self::SCALE);
    }

    /**
     * @return array{rating: float, deviation: float, volatility: float}
     */
    private function pack(float $mu, float $phi, float $volatility): array
    {
        return [
            'rating' => $mu * self::SCALE + self::CENTER,
            'deviation' => $phi * self::SCALE,
            'volatility' => $volatility,
        ];
    }

    private function g(float $phi): float
    {
        return 1 / sqrt(1 + 3 * $phi * $phi / (M_PI * M_PI));
    }

    private function expected(float $mu, float $muJ, float $phiJ): float
    {
        return 1 / (1 + exp(-$this->g($phiJ) * ($mu - $muJ)));
    }

    private function volatility(float $phi, float $sigma, float $v, float $delta): float
    {
        $a = log($sigma * $sigma);
        $phi2 = $phi * $phi;
        $delta2 = $delta * $delta;
        $tau2 = $this->tau * $this->tau;

        $f = function (float $x) use ($a, $phi2, $delta2, $v, $tau2): float {
            $ex = exp($x);
            $denominator = $phi2 + $v + $ex;

            return $ex * ($delta2 - $phi2 - $v - $ex) / (2 * $denominator * $denominator) - ($x - $a) / $tau2;
        };

        $upper = $a;

        if ($delta2 > $phi2 + $v) {
            $b = log($delta2 - $phi2 - $v);
        } else {
            $k = 1;

            while ($f($a - $k * $this->tau) < 0) {
                $k++;
            }

            $b = $a - $k * $this->tau;
        }

        $fa = $f($upper);
        $fb = $f($b);

        while (abs($b - $upper) > self::CONVERGENCE) {
            $c = $upper + ($upper - $b) * $fa / ($fb - $fa);
            $fc = $f($c);

            if ($fc * $fb < 0) {
                $upper = $b;
                $fa = $fb;
            } else {
                $fa /= 2;
            }

            $b = $c;
            $fb = $fc;
        }

        return exp($upper / 2);
    }
}
