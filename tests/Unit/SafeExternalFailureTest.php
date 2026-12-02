<?php

use App\Support\SafeExternalFailure;
use App\Support\SafeFailureReason;

it('keeps only the exception class and a bounded non-zero integer code', function (int $code, array $expected): void {
    $exception = new RuntimeException('provider text must stay private', $code);

    expect(SafeExternalFailure::context($exception))->toBe($expected);
})->with([
    'positive code' => [17, ['exception' => RuntimeException::class, 'code' => 17]],
    'zero code' => [0, ['exception' => RuntimeException::class]],
    'negative code' => [-7, ['exception' => RuntimeException::class, 'code' => -7]],
    'oversized code' => [PHP_INT_MAX, ['exception' => RuntimeException::class]],
]);

it('does not expose messages or previous exceptions in context or labels', function (): void {
    $previousSecret = 'https://provider.example.test/callback?signature=fake-signed-value';
    $messageSecret = 'Bearer fake-api-credential';
    $exception = new RuntimeException($messageSecret, 28, new RuntimeException($previousSecret));

    $serialized = json_encode([
        SafeExternalFailure::context($exception),
        SafeExternalFailure::label($exception),
    ], JSON_THROW_ON_ERROR);

    expect($serialized)
        ->toContain(RuntimeException::class)
        ->toContain('28')
        ->not->toContain($messageSecret)
        ->not->toContain($previousSecret)
        ->not->toContain('Bearer')
        ->not->toContain('signature');
});

it('adds a declared safe reason to context and label', function (): void {
    $exception = new class('provider text must stay private', 413) extends RuntimeException implements SafeFailureReason
    {
        public function safeReason(): string
        {
            return 'cdn_media_http_413';
        }
    };

    expect(SafeExternalFailure::context($exception))->toBe([
        'exception' => $exception::class,
        'code' => 413,
        'reason' => 'cdn_media_http_413',
    ])->and(SafeExternalFailure::label($exception))->toEndWith('(code 413): cdn_media_http_413')
        ->and(SafeExternalFailure::label($exception))->not->toContain('provider text');
});

it('drops a declared reason that is not a fixed internal token', function (string $reason): void {
    $exception = new class($reason) extends RuntimeException implements SafeFailureReason
    {
        public function __construct(private readonly string $reason)
        {
            parent::__construct('provider text must stay private');
        }

        public function safeReason(): string
        {
            return $this->reason;
        }
    };

    expect(SafeExternalFailure::context($exception))->toBe(['exception' => $exception::class])
        ->and(SafeExternalFailure::label($exception))->not->toContain('provider text')
        ->and(SafeExternalFailure::label($exception))->not->toEndWith(': '.$reason);
})->with([
    'bearer credential' => ['Bearer fake-reason-credential'],
    'signed url' => ['https://provider.example.test/x?signature=fake'],
    'email address' => ['private@example.test'],
    'empty' => [''],
]);

it('reads no reason from an exception outside the reason contract', function (): void {
    $exception = new class('provider text must stay private', 7) extends RuntimeException
    {
        public function safeReason(): string
        {
            return 'undeclared_reason';
        }
    };

    expect(fn () => SafeExternalFailure::context(new RuntimeException('plain', 5)))->not->toThrow(Throwable::class)
        ->and(SafeExternalFailure::context($exception))->toBe(['exception' => $exception::class, 'code' => 7])
        ->and(SafeExternalFailure::label($exception))->not->toContain('undeclared_reason');
});
