<?php

namespace App\Support;

use App\Services\Auth\IpLocationService;
use Illuminate\Http\Request;

final class RequestCountry
{
    public const UNRESOLVED = '';

    /** @var array<string, string> */
    private array $cache = [];

    public function forIp(?string $ipAddress): string
    {
        $ip = trim((string) $ipAddress);

        if ($ip === '') {
            return self::UNRESOLVED;
        }

        if (array_key_exists($ip, $this->cache)) {
            return $this->cache[$ip];
        }

        try {
            // Resolved per call, not injected: this service outlives a rebound lookup,
            // and a stale reader silently answers for one that was replaced.
            $code = app(IpLocationService::class)->details($ip)['country_code'] ?? null;
        } catch (\Throwable) {
            $code = null;
        }

        $code = strtoupper(trim((string) $code));

        return $this->cache[$ip] = preg_match('/^[A-Z]{2}$/', $code) === 1 ? $code : self::UNRESOLVED;
    }

    public function forRequest(?Request $request): string
    {
        return $this->forIp($request?->ip());
    }
}
