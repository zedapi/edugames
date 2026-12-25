<?php

use Dotenv\Repository\RepositoryInterface;
use Illuminate\Support\Env;

function configFileWithoutEnvironmentName(string $name): array
{
    $repository = new ReflectionProperty(Env::class, 'repository');
    $original = Env::getRepository();

    $repository->setValue(null, new class($original) implements RepositoryInterface
    {
        public function __construct(private RepositoryInterface $inner) {}

        public function has(string $name): bool
        {
            return $name !== 'APP_ENV' && $this->inner->has($name);
        }

        public function get(string $name): ?string
        {
            return $name === 'APP_ENV' ? null : $this->inner->get($name);
        }

        public function set(string $name, string $value): bool
        {
            return false;
        }

        public function clear(string $name): bool
        {
            return false;
        }
    });

    try {
        return require config_path($name.'.php');
    } finally {
        $repository->setValue(null, $original);
    }
}

it('names a missing environment production', function (): void {
    expect(configFileWithoutEnvironmentName('app')['env'])->toBe('production');
});

it('scans support attachments when the environment name is missing', function (): void {
    $scan = configFileWithoutEnvironmentName('support')['attachments']['scan'];

    expect($scan['enabled'])->toBeTrue()
        ->and($scan['require_clean_result'])->toBeTrue();
});

it('lets search engines index the site when the environment name is missing', function (): void {
    expect(configFileWithoutEnvironmentName('edugames')['seo']['index'])->toBeTrue();
});

it('keeps production defaults off when the environment is named otherwise', function (): void {
    expect(env('APP_ENV'))->toBe('testing')
        ->and((require config_path('edugames.php'))['seo']['index'])->toBeFalse();
});
