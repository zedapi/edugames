<?php

namespace App\Services\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

class RecaptchaVerifier
{
    public function verify(string $token, string $expectedAction, Request $request): bool
    {
        if (! $this->enabled()) {
            return true;
        }

        $token = trim($token);
        $expectedAction = trim($expectedAction);

        if ($token === '' || $expectedAction === '') {
            return false;
        }

        $secret = trim((string) config('edugames.recaptcha.secret_key'));

        if ($secret === '') {
            return $this->serviceUnavailable();
        }

        try {
            $response = Http::asForm()
                ->timeout(max(1, (int) config('edugames.recaptcha.timeout', 3)))
                ->post((string) config('edugames.recaptcha.verify_url'), [
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $request->ip(),
                ]);
        } catch (Throwable) {
            return $this->serviceUnavailable();
        }

        if (! $response->ok()) {
            return $this->serviceUnavailable();
        }

        $payload = $response->json();

        if (! is_array($payload) || ($payload['success'] ?? false) !== true) {
            return false;
        }

        if (! hash_equals($expectedAction, (string) ($payload['action'] ?? ''))) {
            return false;
        }

        if (! $this->hostnameAllowed((string) ($payload['hostname'] ?? ''))) {
            return false;
        }

        return (float) ($payload['score'] ?? 0) >= $this->threshold($expectedAction);
    }

    public function enabled(): bool
    {
        return (bool) config('edugames.recaptcha.enabled', false);
    }

    private function threshold(string $action): float
    {
        $threshold = config('edugames.recaptcha.thresholds.'.$action);

        if (is_numeric($threshold)) {
            return (float) $threshold;
        }

        return (float) config('edugames.recaptcha.score_threshold', 0.5);
    }

    private function hostnameAllowed(string $hostname): bool
    {
        $allowedHostnames = config('edugames.recaptcha.allowed_hostnames', []);

        if (! is_array($allowedHostnames) || $allowedHostnames === []) {
            return true;
        }

        return in_array(strtolower($hostname), array_map('strtolower', $allowedHostnames), true);
    }

    private function serviceUnavailable(): bool
    {
        return (bool) config('edugames.recaptcha.fail_open', false);
    }
}
