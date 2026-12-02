<?php

namespace App\Filament\Auth;

use App\Services\Auth\AdminSecondFactorSession;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\Forms\Components\OneTimeCodeInput;
use Illuminate\Contracts\Auth\Authenticatable;

class AdminEmailAuthentication extends EmailAuthentication
{
    public function isEnabled(Authenticatable $user): bool
    {
        return app(AdminSecondFactorSession::class)->isRequired() && parent::isEnabled($user);
    }

    public function getChallengeFormComponents(Authenticatable $user): array
    {
        return array_map(
            static fn ($component) => $component instanceof OneTimeCodeInput
                ? $component->validationAttribute(static fn (): string => __('filament-panels::auth/multi-factor/email/provider.login_form.code.validation_attribute'))
                : $component,
            parent::getChallengeFormComponents($user),
        );
    }
}
