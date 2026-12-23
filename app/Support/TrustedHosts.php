<?php

namespace App\Support;

class TrustedHosts
{
    /**
     * @return array<int, string>
     */
    public static function patterns(): array
    {
        $listed = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) config('app.trusted_hosts')),
        )));

        if ($listed === []) {
            return [];
        }

        foreach (['app.url', 'app.public_url', 'admin.panel.domain', 'chess.app_url', 'edugames.game_online.app_url'] as $key) {
            $value = trim((string) config($key));

            if ($value !== '') {
                $listed[] = (string) (parse_url($value, PHP_URL_HOST) ?: $value);
            }
        }

        return array_map(
            static fn (string $host): string => '^'.preg_quote(strtolower($host)).'$',
            array_values(array_unique($listed)),
        );
    }
}
