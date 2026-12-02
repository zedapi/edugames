<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ApiResponse
{
    public static function success(
        string $code,
        string $messageKey,
        ?array $data = [],
        int $status = 200,
        array $headers = [],
        array $replace = [],
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'code' => $code,
            'message_key' => $messageKey,
            'message' => __($messageKey, $replace),
            'data' => $data,
        ], $status, $headers);
    }

    public static function error(
        string $code,
        string $messageKey,
        int $status,
        ?array $errors = null,
        ?array $data = null,
        array $headers = [],
        array $replace = [],
    ): JsonResponse {
        $payload = [
            'success' => false,
            'code' => $code,
            'message_key' => $messageKey,
            'message' => __($messageKey, $replace),
        ];

        if ($errors !== null) {
            $payload['errors'] = $errors;
        }

        if ($data !== null) {
            $payload['data'] = $data;
        }

        return response()->json($payload, $status, $headers);
    }

    public static function validation(ValidationException $exception): JsonResponse
    {
        return self::error(
            'validation_failed',
            'validation.failed',
            $exception->status,
            self::validationErrors($exception->errors(), $exception),
        );
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, array<int, array{code: string, message_key: string, message: string}>>
     */
    public static function validationErrors(array $errors, ?ValidationException $exception = null): array
    {
        $failedRules = $exception?->validator?->failed() ?? [];

        return collect($errors)
            ->mapWithKeys(function (array $messages, string $field) use ($failedRules): array {
                $rules = array_keys($failedRules[$field] ?? []);

                return [
                    $field => collect($messages)
                        ->values()
                        ->map(function (string $message, int $index) use ($rules): array {
                            $code = self::ruleCode((string) ($rules[$index] ?? $rules[0] ?? 'invalid'));

                            return [
                                'code' => $code,
                                'message_key' => self::ruleMessageKey($code),
                                'message' => $message,
                            ];
                        })
                        ->all(),
                ];
            })
            ->all();
    }

    public static function rateLimit(int $retryAfter, array $headers = []): JsonResponse
    {
        $retryAfter = max(1, $retryAfter);
        $minutes = max(1, (int) ceil($retryAfter / 60));

        return response()->json([
            'success' => false,
            'code' => 'too_many_attempts',
            'message_key' => 'auth.messages.too_many_attempts',
            'message' => __('auth.messages.too_many_attempts', ['minutes' => $minutes]),
            'retry_after' => $retryAfter,
        ], 429, $headers);
    }

    private static function ruleCode(string $rule): string
    {
        $rule = trim($rule);

        return $rule === '' ? 'invalid' : Str::snake(class_basename($rule));
    }

    private static function ruleMessageKey(string $code): string
    {
        return $code === 'invalid' ? 'validation.invalid' : 'validation.'.$code;
    }
}
