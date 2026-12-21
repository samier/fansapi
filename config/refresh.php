<?php

/*
 * Timeouts must nest: http_timeout < job_timeout < Horizon supervisor timeout < queue retry_after.
 * A test in tests/Feature/RetryAndIsolationTest.php fails if somebody breaks that order in these defaults.
 */
return [
    // "generic" = the exercise's two response formats. "onlyfansapi" = FansAPI, the provider this task is for.
    'driver' => env('UPSTREAM_DRIVER', 'onlyfansapi'),
    'url' => rtrim((string) env('UPSTREAM_URL', 'https://api.fansapi.com/api'), '/'),
    'key' => env('UPSTREAM_API_KEY'),
    'fresh' => (bool) env('UPSTREAM_FRESH', true), // bypass the provider cache so "success" means "fresh"

    'connect_timeout' => (float) env('UPSTREAM_CONNECT_TIMEOUT', 5),
    'http_timeout' => (float) env('UPSTREAM_HTTP_TIMEOUT', 20),
    'job_timeout' => (int) env('REFRESH_JOB_TIMEOUT', 30),
    'max_body_bytes' => (int) env('UPSTREAM_MAX_BODY_BYTES', 512 * 1024),

    'queue' => 'refresh',
    'max_calls' => (int) env('REFRESH_MAX_CALLS', 6),              // upstream calls per refresh cycle
    'deadline_minutes' => (int) env('REFRESH_DEADLINE_MINUTES', 60), // a cycle may not outlive this
    'claim_ttl_minutes' => (int) env('REFRESH_CLAIM_TTL_MINUTES', 120), // must exceed the deadline
    'retry_base_seconds' => (int) env('REFRESH_RETRY_BASE_SECONDS', 5),
    'retry_max_seconds' => (int) env('REFRESH_RETRY_MAX_SECONDS', 300),
    'failed_cooldown_minutes' => (int) env('REFRESH_FAILED_COOLDOWN_MINUTES', 60),   // doubles per failed cycle
    'failed_cooldown_max_hours' => (int) env('REFRESH_FAILED_COOLDOWN_MAX_HOURS', 168), // ceiling for 404s

    'account' => [
        'concurrency' => (int) env('ACCOUNT_CONCURRENCY', 2),          // must stay below the worker count
        // Scheduler admission limit. Jobs beyond what the account's slots can finish before the next scheduler run
        // only bounce in Redis while they wait: 2 slots at one to two seconds a call is 60 to 120 calls a minute.
        'max_pending' => (int) env('ACCOUNT_MAX_PENDING', 100),
        'pause_base_seconds' => (float) env('ACCOUNT_PAUSE_BASE_SECONDS', 15),
        'pause_max_seconds' => (float) env('ACCOUNT_PAUSE_MAX_SECONDS', 600),
        'blocked_pause_seconds' => (float) env('ACCOUNT_BLOCKED_PAUSE_SECONDS', 900),
    ],

    'popular_above_likes' => 100_000,
    'popular_every_hours' => 24,
    'default_every_hours' => 72,

    // Incident drills only; ignored outside the "workload" environment.
    'crash_after_write' => env('INCIDENT_CRASH_AFTER_WRITE'),
];
