<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Rejects push endpoints that resolve to a private, loopback, link-local, or
 * otherwise reserved address. This closes the SSRF vector where an authenticated
 * user registers an internal HTTPS endpoint (e.g. cloud metadata at
 * 169.254.169.254) and the push worker is coerced into POSTing to it.
 */
class PublicHttpsEndpoint implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $url = is_string($value) ? trim($value) : '';
        $parts = parse_url($url);

        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
            $fail(__('validation.url', ['attribute' => $attribute]));

            return;
        }

        $host = trim((string) $parts['host'], '[]');
        $ips = $this->resolve($host);

        if ($ips === []) {
            $fail(__('validation.url', ['attribute' => $attribute]));

            return;
        }

        foreach ($ips as $ip) {
            if (! $this->isPublicIp($ip)) {
                $fail(__('validation.url', ['attribute' => $attribute]));

                return;
            }
        }
    }

    /**
     * @return list<string>
     */
    private function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $ips = [];

        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }

        $v6 = @dns_get_record($host, DNS_AAAA);
        if (is_array($v6)) {
            foreach ($v6 as $record) {
                if (! empty($record['ipv6'])) {
                    $ips[] = (string) $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($ips));
    }

    private function isPublicIp(string $ip): bool
    {
        // Unwrap IPv4-mapped IPv6 (::ffff:10.0.0.1) so the mapped v4 is range-checked.
        if (stripos($ip, '::ffff:') === 0
            && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $ip = substr($ip, 7);
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
}
