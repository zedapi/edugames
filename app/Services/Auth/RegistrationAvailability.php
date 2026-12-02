<?php

namespace App\Services\Auth;

use App\Exceptions\RegistrationClosedException;
use App\Support\Localization;
use Illuminate\Http\Response;

class RegistrationAvailability
{
    public function enabled(): bool
    {
        return (bool) config('edugames.security.registration_enabled', true);
    }

    public function disabled(): bool
    {
        return ! $this->enabled();
    }

    public function ensureEnabled(): void
    {
        if ($this->disabled()) {
            throw new RegistrationClosedException;
        }
    }

    public function closedResponse(int $status = 200): Response
    {
        $title = __('auth.registration_closed_title');
        $siteName = __('seo.site_name');

        return response()
            ->view('pages.auth.registration-closed', [
                'title' => $title,
                'seo' => [
                    'title' => str_contains($title, $siteName) ? $title : $title.' - '.$siteName,
                    'description' => __('auth.registration_closed_description'),
                    'robots' => 'noindex, nofollow, noarchive',
                ],
                'loadRecaptcha' => false,
            ], $status)
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }

    public function closedRedirectUrl(): string
    {
        return Localization::path('/register');
    }
}
