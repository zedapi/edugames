<?php

namespace App\Services\Support\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

class AiSupportProviderClient
{
    public function __construct(
        private readonly AiSupportPrompt $prompt,
    ) {}

    /**
     * One provider call. The raw body never leaves this class except as content blocks in
     * the Anthropic shape (text, tool_use, thinking) the tool loop and validator read;
     * nothing here logs text.
     *
     * @param  list<array<string, mixed>>  $messages
     */
    public function send(string $model, string $knowledge, array $messages, int $timeoutSeconds): ProviderResult
    {
        return AiSupportConfig::providerFor($model) === AiSupportConfig::PROVIDER_OPENAI
            ? $this->sendOpenAi($model, $knowledge, $messages, $timeoutSeconds)
            : $this->sendAnthropic($model, $knowledge, $messages, $timeoutSeconds);
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     */
    private function sendAnthropic(string $model, string $knowledge, array $messages, int $timeoutSeconds): ProviderResult
    {
        $settings = $this->prompt->modelSettings($model);
        $outputConfig = ['format' => ['type' => 'json_schema', 'schema' => $this->prompt->outputSchema()]];

        if (isset($settings['effort'])) {
            $outputConfig['effort'] = $settings['effort'];
        }

        $body = [
            'model' => $model,
            'max_tokens' => $settings['max_tokens'],
            'system' => [
                ['type' => 'text', 'text' => $this->prompt->rules()],
                [
                    'type' => 'text',
                    'text' => $knowledge,
                    'cache_control' => ['type' => 'ephemeral', 'ttl' => $settings['cache_ttl']],
                ],
            ],
            'tools' => $this->prompt->tools(),
            'messages' => $messages,
            'output_config' => $outputConfig,
        ];

        if (isset($settings['thinking'])) {
            $body['thinking'] = $settings['thinking'];
        }

        $started = hrtime(true);

        try {
            $response = Http::baseUrl((string) config('ai_support.api.base_url'))
                ->withHeaders([
                    'x-api-key' => (string) AiSupportConfig::keyFor($model),
                    'anthropic-version' => (string) config('ai_support.api.version', '2023-06-01'),
                ])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(min(AiSupportConfig::connectTimeoutSeconds(), max(1, $timeoutSeconds)))
                ->timeout(max(1, $timeoutSeconds))
                ->post('/v1/messages', $body);
        } catch (ConnectionException) {
            return new ProviderResult($model, null, null, [], null, ProviderResult::ERROR_TIMEOUT, $this->elapsed($started));
        } catch (Throwable) {
            return new ProviderResult($model, null, null, [], null, ProviderResult::ERROR_5XX, $this->elapsed($started));
        }

        $status = $response->status();
        $json = $response->json();
        $json = is_array($json) ? $json : [];
        $usage = ProviderUsage::fromResponse(is_array($json['usage'] ?? null) ? $json['usage'] : null);

        if ($status !== 200) {
            $error = match (true) {
                $status === 429 => ProviderResult::ERROR_429,
                $status === 529 => ProviderResult::ERROR_OVERLOADED,
                $status >= 500 => ProviderResult::ERROR_5XX,
                default => ProviderResult::ERROR_4XX,
            };

            return new ProviderResult($model, $status, null, [], $usage, $error, $this->elapsed($started));
        }

        $content = array_values(array_filter((array) ($json['content'] ?? []), 'is_array'));
        $stopDetails = is_array($json['stop_details'] ?? null) ? $json['stop_details'] : [];

        return new ProviderResult(
            model: $model,
            httpStatus: $status,
            stopReason: is_string($json['stop_reason'] ?? null) ? $json['stop_reason'] : null,
            content: $content,
            usage: $usage,
            errorCode: null,
            latencyMs: $this->elapsed($started),
            refusalCategory: is_string($stopDetails['category'] ?? null) ? mb_substr($stopDetails['category'], 0, 64) : null,
        );
    }

    /**
     * Responses API with `store: false`. Reasoning and function-call items come back
     * verbatim inside the blocks (`openai_item`) so the next turn can return them, as the
     * API requires for reasoning models without stored state.
     *
     * @param  list<array<string, mixed>>  $messages
     */
    private function sendOpenAi(string $model, string $knowledge, array $messages, int $timeoutSeconds): ProviderResult
    {
        $settings = $this->prompt->modelSettings($model);
        $body = [
            'model' => $model,
            'instructions' => $this->prompt->rules()."\n\n".$knowledge,
            'input' => $this->openAiInput($messages),
            'tools' => array_map(fn (array $tool): array => [
                'type' => 'function',
                'name' => $tool['name'],
                'description' => $tool['description'],
                'strict' => true,
                'parameters' => $tool['input_schema'],
            ], $this->prompt->tools()),
            'text' => ['format' => [
                'type' => 'json_schema',
                'name' => 'support_reply',
                'schema' => $this->prompt->outputSchema(),
                'strict' => true,
            ]],
            'max_output_tokens' => $settings['max_tokens'],
            'store' => false,
            'prompt_cache_key' => 'ai-support',
        ];

        if (isset($settings['reasoning'])) {
            $body['reasoning'] = ['effort' => $settings['reasoning']];
            $body['include'] = ['reasoning.encrypted_content'];
        }

        $started = hrtime(true);

        try {
            $request = Http::baseUrl((string) config('ai_support.openai.base_url'))
                ->withToken((string) AiSupportConfig::keyFor($model))
                ->acceptJson()
                ->asJson()
                ->connectTimeout(min(AiSupportConfig::connectTimeoutSeconds(), max(1, $timeoutSeconds)))
                ->timeout(max(1, $timeoutSeconds));
            $caBundle = trim((string) config('edugames.openai.ca_bundle'));

            if ($caBundle !== '') {
                $request = $request->withOptions(['verify' => $caBundle]);
            } elseif (config('edugames.openai.http_verify', true) === false) {
                $request = $request->withoutVerifying();
            }

            $response = $request->post('/v1/responses', $body);
        } catch (ConnectionException) {
            return new ProviderResult($model, null, null, [], null, ProviderResult::ERROR_TIMEOUT, $this->elapsed($started));
        } catch (Throwable) {
            return new ProviderResult($model, null, null, [], null, ProviderResult::ERROR_5XX, $this->elapsed($started));
        }

        $status = $response->status();
        $json = $response->json();
        $json = is_array($json) ? $json : [];
        $usage = $this->openAiUsage(is_array($json['usage'] ?? null) ? $json['usage'] : null);

        if ($status !== 200) {
            $error = match (true) {
                $status === 429 => ProviderResult::ERROR_429,
                $status === 503 => ProviderResult::ERROR_OVERLOADED,
                $status >= 500 => ProviderResult::ERROR_5XX,
                default => ProviderResult::ERROR_4XX,
            };

            return new ProviderResult($model, $status, null, [], $usage, $error, $this->elapsed($started));
        }

        [$content, $refused, $calledTool] = $this->openAiContent((array) ($json['output'] ?? []));
        $stopReason = match (true) {
            $refused => 'refusal',
            ($json['status'] ?? null) === 'incomplete' => data_get($json, 'incomplete_details.reason') === 'max_output_tokens' ? 'max_tokens' : 'incomplete',
            $calledTool => 'tool_use',
            default => 'end_turn',
        };

        return new ProviderResult($model, $status, $stopReason, $content, $usage, null, $this->elapsed($started));
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    private function openAiInput(array $messages): array
    {
        $input = [];

        foreach ($messages as $message) {
            $role = (string) ($message['role'] ?? 'user');
            $content = $message['content'] ?? '';

            if (is_string($content)) {
                $input[] = ['role' => $role, 'content' => $content];

                continue;
            }

            foreach ((array) $content as $block) {
                $type = $block['type'] ?? null;

                if (is_array($block['openai_item'] ?? null)) {
                    $input[] = $block['openai_item'];
                } elseif ($type === 'tool_result') {
                    $input[] = ['type' => 'function_call_output', 'call_id' => (string) ($block['tool_use_id'] ?? ''), 'output' => (string) ($block['content'] ?? '')];
                } elseif ($type === 'text' && is_string($block['text'] ?? null)) {
                    $input[] = ['role' => $role, 'content' => $block['text']];
                }
            }
        }

        return $input;
    }

    /**
     * @param  array<int, mixed>  $output
     * @return array{0: list<array<string, mixed>>, 1: bool, 2: bool}
     */
    private function openAiContent(array $output): array
    {
        $content = [];
        $refused = false;
        $calledTool = false;

        foreach ($output as $item) {
            if (! is_array($item)) {
                continue;
            }

            $type = $item['type'] ?? null;

            if ($type === 'reasoning') {
                $content[] = ['type' => 'redacted_thinking', 'openai_item' => $item];
            } elseif ($type === 'function_call') {
                $calledTool = true;
                $arguments = json_decode((string) ($item['arguments'] ?? ''), true);
                $content[] = [
                    'type' => 'tool_use',
                    'id' => (string) ($item['call_id'] ?? ''),
                    'name' => (string) ($item['name'] ?? ''),
                    'input' => is_array($arguments) ? $arguments : [],
                    'openai_item' => $item,
                ];
            } elseif ($type === 'message') {
                foreach ((array) ($item['content'] ?? []) as $part) {
                    if (($part['type'] ?? null) === 'refusal') {
                        $refused = true;
                    } elseif (($part['type'] ?? null) === 'output_text' && is_string($part['text'] ?? null)) {
                        $content[] = ['type' => 'text', 'text' => $part['text']];
                    }
                }
            } else {
                $content[] = ['type' => 'unknown_'.(is_string($type) ? $type : 'item')];
            }
        }

        return [$content, $refused, $calledTool];
    }

    /**
     * OpenAI counts cached tokens inside input_tokens; split them so the price table
     * charges the cached share at the cache rate.
     *
     * @param  array<string, mixed>|null  $usage
     */
    private function openAiUsage(?array $usage): ?ProviderUsage
    {
        if ($usage === null) {
            return null;
        }

        $input = max(0, (int) ($usage['input_tokens'] ?? 0));
        $cached = min($input, max(0, (int) data_get($usage, 'input_tokens_details.cached_tokens', 0)));

        return new ProviderUsage(
            inputTokens: $input - $cached,
            outputTokens: max(0, (int) ($usage['output_tokens'] ?? 0)),
            cacheReadTokens: $cached,
        );
    }

    private function elapsed(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
