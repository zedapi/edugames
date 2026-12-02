<?php

namespace App\Services\Auth;

use GdImage;

class GooglePlaceholderAvatarDetector
{
    private const SAMPLE_SIZE = 64;

    private const MAX_DIMENSION = 1024;

    private const CORNER_TOLERANCE = 4;

    private const BACKGROUND_TOLERANCE = 6;

    private const LINE_DISTANCE = 18.0;

    private const MIN_LINE_COVERAGE = 0.995;

    private const WHITE = [255, 255, 255];

    private const LETTER_BACKGROUNDS = [
        '#C2185B', '#5C6BC0', '#5D4037', '#512DA8', '#33691E', '#78909C', '#7E57C2',
        '#AB47BC', '#455A64', '#EC407A', '#689F38', '#00897B', '#7B1FA2', '#EF6C00',
        '#BF360C', '#0097A7', '#8D6E63', '#F4511E', '#01579B', '#004D40', '#0288D1',
    ];

    private const SILHOUETTE_BACKGROUND = '#A0C3FF';

    private const SILHOUETTE_FOREGROUND = '#4374E0';

    public function isPlaceholder(string $binary): bool
    {
        if (! str_starts_with($binary, "\x89PNG\r\n\x1a\n") || ! function_exists('imagecreatefromstring')) {
            return false;
        }

        $size = @getimagesizefromstring($binary);

        if ($size === false || $size[0] > self::MAX_DIMENSION || $size[1] > self::MAX_DIMENSION) {
            return false;
        }

        $sample = $this->sample($binary);

        if ($sample === null) {
            return false;
        }

        $background = $this->uniformCorner($sample);

        if ($background === null) {
            return false;
        }

        $foreground = $this->foregroundFor($background);

        return $foreground !== null && $this->lineCoverage($sample, $background, $foreground) >= self::MIN_LINE_COVERAGE;
    }

    /**
     * @return list<array{int, int, int}>|null
     */
    private function sample(string $binary): ?array
    {
        $source = @imagecreatefromstring($binary);

        if (! $source instanceof GdImage) {
            return null;
        }

        $canvas = imagecreatetruecolor(self::SAMPLE_SIZE, self::SAMPLE_SIZE);

        if (! $canvas instanceof GdImage) {
            return null;
        }

        imagecopyresampled($canvas, $source, 0, 0, 0, 0, self::SAMPLE_SIZE, self::SAMPLE_SIZE, imagesx($source), imagesy($source));

        $pixels = [];

        for ($y = 0; $y < self::SAMPLE_SIZE; $y++) {
            for ($x = 0; $x < self::SAMPLE_SIZE; $x++) {
                $rgb = imagecolorat($canvas, $x, $y);
                $pixels[] = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
            }
        }

        return $pixels;
    }

    /**
     * @param  list<array{int, int, int}>  $pixels
     * @return array{int, int, int}|null
     */
    private function uniformCorner(array $pixels): ?array
    {
        $last = self::SAMPLE_SIZE - 1;
        $corners = [
            $pixels[0],
            $pixels[$last],
            $pixels[$last * self::SAMPLE_SIZE],
            $pixels[self::SAMPLE_SIZE * self::SAMPLE_SIZE - 1],
        ];

        foreach ($corners as $corner) {
            if (! $this->near($corner, $corners[0], self::CORNER_TOLERANCE)) {
                return null;
            }
        }

        return $corners[0];
    }

    /**
     * @param  array{int, int, int}  $background
     * @return array{int, int, int}|null
     */
    private function foregroundFor(array $background): ?array
    {
        foreach (self::LETTER_BACKGROUNDS as $hex) {
            if ($this->near($background, $this->rgb($hex), self::BACKGROUND_TOLERANCE)) {
                return self::WHITE;
            }
        }

        if ($this->near($background, $this->rgb(self::SILHOUETTE_BACKGROUND), self::BACKGROUND_TOLERANCE)) {
            return $this->rgb(self::SILHOUETTE_FOREGROUND);
        }

        return null;
    }

    /**
     * @param  list<array{int, int, int}>  $pixels
     * @param  array{int, int, int}  $from
     * @param  array{int, int, int}  $to
     */
    private function lineCoverage(array $pixels, array $from, array $to): float
    {
        $segment = [$to[0] - $from[0], $to[1] - $from[1], $to[2] - $from[2]];
        $length = $segment[0] ** 2 + $segment[1] ** 2 + $segment[2] ** 2;

        if ($length === 0) {
            return 0.0;
        }

        $onLine = 0;

        foreach ($pixels as $pixel) {
            $offset = [$pixel[0] - $from[0], $pixel[1] - $from[1], $pixel[2] - $from[2]];
            $t = max(0.0, min(1.0, ($offset[0] * $segment[0] + $offset[1] * $segment[1] + $offset[2] * $segment[2]) / $length));
            $distance = sqrt(
                ($offset[0] - $t * $segment[0]) ** 2
                + ($offset[1] - $t * $segment[1]) ** 2
                + ($offset[2] - $t * $segment[2]) ** 2,
            );

            if ($distance < self::LINE_DISTANCE) {
                $onLine++;
            }
        }

        return $onLine / count($pixels);
    }

    /**
     * @param  array{int, int, int}  $a
     * @param  array{int, int, int}  $b
     */
    private function near(array $a, array $b, int $tolerance): bool
    {
        return abs($a[0] - $b[0]) <= $tolerance
            && abs($a[1] - $b[1]) <= $tolerance
            && abs($a[2] - $b[2]) <= $tolerance;
    }

    /**
     * @return array{int, int, int}
     */
    private function rgb(string $hex): array
    {
        return [(int) hexdec(substr($hex, 1, 2)), (int) hexdec(substr($hex, 3, 2)), (int) hexdec(substr($hex, 5, 2))];
    }
}
