<?php

namespace App\Services\Games\Support;

class ContentHasher
{
    public function fastHash(string $text): string
    {
        $hash = 5381;

        foreach ($this->utf16CodeUnits($text) as $code) {
            $hash = (($hash << 5) + $hash + $code) & 0xFFFFFFFF;
        }

        return $this->toBase36($hash);
    }

    private function utf16CodeUnits(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $units = unpack('n*', mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'));

        return $units === false ? [] : array_map('intval', array_values($units));
    }

    private function toBase36(int $value): string
    {
        $digits = '0123456789abcdefghijklmnopqrstuvwxyz';

        if ($value === 0) {
            return '0';
        }

        $result = '';

        while ($value > 0) {
            $result = $digits[$value % 36].$result;
            $value = intdiv($value, 36);
        }

        return $result;
    }
}
