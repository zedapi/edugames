<?php

return [
    'queue' => [
        'connection' => env('AI_GENERATION_QUEUE_CONNECTION', 'ai-generation'),
        'name' => env('AI_GENERATION_QUEUE', 'ai-generation'),
    ],

    // provider deadline < job timeout < lease < queue retry_after, and lease < max_wait.
    // AiGenerationConfig::timingChainIsValid() refuses to dispatch when this order breaks.
    // It checks one provider call. Crossword may try both keys in one job, each bounded by
    // its own deadline (connect sits inside that, not beside it), so the crossword deadline
    // must stay below job_timeout / keys — 65 s at 130 s and two keys (SR-06, OD-C).
    'topic_deadline_seconds' => (int) env('AI_GENERATION_TOPIC_DEADLINE_SECONDS', 120),
    'crossword_deadline_seconds' => (int) env('AI_GENERATION_CROSSWORD_DEADLINE_SECONDS', 45),
    'presentation_deadline_seconds' => (int) env('AI_GENERATION_PRESENTATION_DEADLINE_SECONDS', 90),
    'reading_deadline_seconds' => (int) env('AI_GENERATION_READING_DEADLINE_SECONDS', 45),
    'presentation_repair_seconds' => (int) env('AI_GENERATION_PRESENTATION_REPAIR_SECONDS', 20),

    // Structured Outputs for the deck call. Off until a staging run proves it: when it
    // is on, the json_object retry after a schema rejection replaces the repair round,
    // so an attempt still makes at most two provider calls
    // (presentation_deadline + presentation_repair < job_timeout: 90 + 20 < 130).
    'presentation_schema_enabled' => filter_var(env('AI_GENERATION_PRESENTATION_SCHEMA', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false,
    'job_timeout_seconds' => (int) env('AI_GENERATION_JOB_TIMEOUT_SECONDS', 130),
    'lease_seconds' => (int) env('AI_GENERATION_LEASE_SECONDS', 210),
    'max_wait_seconds' => (int) env('AI_GENERATION_MAX_WAIT_SECONDS', 400),

    'retention_days' => (int) env('AI_GENERATION_RETENTION_DAYS', 90),

    'poll_interval_ms' => (int) env('AI_GENERATION_POLL_INTERVAL_MS', 3000),
    'status_limit_per_minute' => (int) env('AI_GENERATION_STATUS_LIMIT_PER_MINUTE', 180),

    // Serialises the in-flight check against the insert, so two simultaneous posts
    // cannot both pass the daily bound or OD-2's one-in-flight rule.
    'admission_lock_seconds' => (int) env('AI_GENERATION_ADMISSION_LOCK_SECONDS', 15),
    'admission_lock_wait_seconds' => (int) env('AI_GENERATION_ADMISSION_LOCK_WAIT_SECONDS', 3),
];
