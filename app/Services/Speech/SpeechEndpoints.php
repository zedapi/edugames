<?php

namespace App\Services\Speech;

final class SpeechEndpoints
{
    /**
     * One owner of the socket's authority: the page's script and the Content-Security-Policy
     * are the same fact, and a policy naming a different host than the client opens is a
     * failure only the browser console reports.
     */
    public static function socketOrigin(): string
    {
        $configured = trim((string) config('speech.socket_origin', ''));
        $parts = parse_url($configured !== '' ? $configured : (string) config('app.url'));

        if ($parts === false || ! isset($parts['host'])) {
            return '';
        }

        $host = strtolower((string) $parts['host']);
        $port = (int) ($parts['port'] ?? 0);
        $secure = strtolower((string) ($parts['scheme'] ?? 'https')) !== 'http';
        $authority = $port > 0 && $port !== ($secure ? 443 : 80) ? $host.':'.$port : $host;

        return ($secure ? 'wss://' : 'ws://').$authority;
    }

    public static function socketUrl(): string
    {
        $origin = self::socketOrigin();

        if ($origin === '') {
            return '';
        }

        return $origin.'/'.ltrim((string) config('speech.socket_path', ''), '/');
    }

    public static function speakPath(): string
    {
        $path = trim((string) config('speech.speech_path', ''));

        return $path === '' ? '' : '/'.ltrim($path, '/');
    }
}
