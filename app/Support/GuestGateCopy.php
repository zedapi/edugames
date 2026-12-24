<?php

namespace App\Support;

final class GuestGateCopy
{
    /**
     * @return array{soft: array{title: string, body: string}, hard: array{title: string, body: string}, unbound: array{title: string, body: string}, resets: string, actions: array{dismiss: string}}
     */
    public static function for(string $locale): array
    {
        return [
            'soft' => [
                'title' => self::text('title_soft', $locale),
                'body' => self::text('body_soft', $locale),
            ],
            'hard' => [
                'title' => self::text('title_hard', $locale),
                'body' => self::text('body_hard', $locale),
            ],
            'unbound' => [
                'title' => self::text('title_unbound', $locale),
                'body' => self::text('body_unbound', $locale),
            ],
            'resets' => self::text('resets_line', $locale, ['time' => ':time']),
            'actions' => [
                'dismiss' => self::text('action_dismiss', $locale),
            ],
        ];
    }

    /**
     * @return array{google: string, register: string, login: string}
     */
    public static function actions(string $locale): array
    {
        return [
            'google' => self::text('action_google', $locale),
            'register' => self::text('action_register', $locale),
            'login' => self::text('action_login', $locale),
        ];
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, string $locale, array $replace = []): string
    {
        return (string) trans('games.guest_gate.'.$key, $replace, $locale);
    }
}
