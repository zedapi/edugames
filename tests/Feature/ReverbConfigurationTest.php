<?php

beforeEach(function () {
    $this->reverbEnvironment = collect(['APP_URL', 'REVERB_ALLOWED_ORIGINS'])
        ->mapWithKeys(fn (string $key) => [$key => env($key)]);
});

afterEach(function () {
    foreach ($this->reverbEnvironment as $key => $value) {
        setReverbEnvironmentValue($key, $value);
    }
});

it('normalizes configured reverb origins to hosts', function () {
    setReverbEnvironmentValue('APP_URL', 'https://lara.edugames.uz');
    setReverbEnvironmentValue('REVERB_ALLOWED_ORIGINS', 'https://lara.edugames.uz,http://admin.edugames.uz:8443,api.edugames.uz');

    expect(reverbAllowedOrigins())->toBe([
        'lara.edugames.uz',
        'admin.edugames.uz',
        'api.edugames.uz',
    ]);
});

it('allows loopback host aliases together for local development', function () {
    setReverbEnvironmentValue('APP_URL', 'http://localhost:8000');
    setReverbEnvironmentValue('REVERB_ALLOWED_ORIGINS', null);

    expect(reverbAllowedOrigins())->toBe([
        'localhost',
        '127.0.0.1',
        '::1',
    ]);
});

function reverbAllowedOrigins(): array
{
    $config = require base_path('config/reverb.php');

    return $config['apps']['apps'][0]['allowed_origins'];
}

function setReverbEnvironmentValue(string $key, mixed $value): void
{
    if ($value === null) {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);

        return;
    }

    $value = (string) $value;

    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}
