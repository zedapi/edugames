<?php

return [
    // Deploy-time ceiling. While false no AI row is created and the rollout row is not read.
    'enabled' => (bool) env('AI_SUPPORT_ENABLED', false),

    'api' => [
        'key' => env('ANTHROPIC_SUPPORT_KEY'),
        'base_url' => env('AI_SUPPORT_API_BASE_URL', 'https://api.anthropic.com'),
        'version' => '2023-06-01',
    ],

    'openai' => [
        'key' => env('OPENAI_SUPPORT_KEY'),
        'base_url' => env('AI_SUPPORT_OPENAI_BASE_URL', 'https://api.openai.com'),
    ],

    'models' => [
        'primary' => env('AI_SUPPORT_PRIMARY_MODEL', 'claude-sonnet-5-5'),
        'fallback' => env('AI_SUPPORT_FALLBACK_MODEL', 'claude-haiku-4-5'),
    ],

    'max_tokens' => (int) env('AI_SUPPORT_MAX_TOKENS', 600),
    'max_turns' => (int) env('AI_SUPPORT_MAX_TURNS', 8),
    'max_tool_rounds' => 2,
    'daily_user_limit' => (int) env('AI_SUPPORT_DAILY_USER_LIMIT', 20),
    'daily_budget_usd' => env('AI_SUPPORT_DAILY_BUDGET_USD', 5),
    'max_wait_seconds' => (int) env('AI_SUPPORT_MAX_WAIT_SECONDS', 300),
    'retention_days' => env('AI_SUPPORT_RETENTION_DAYS', 90),
    'cache_ttl' => env('AI_SUPPORT_CACHE_TTL', '1h'),

    // deadline < job timeout < lease < queue retry_after; the gate refuses AI when this order breaks.
    'deadline_seconds' => 60,
    'job_timeout_seconds' => 75,
    'lease_seconds' => 85,
    'call_timeout_seconds' => 30,
    'connect_timeout_seconds' => 5,

    'percentage_salt' => env('AI_SUPPORT_PERCENTAGE_SALT', 'ai-support'),
    'qa_user_ids' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('AI_SUPPORT_QA_USER_IDS', '')),
    ))),
];
