<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | AI Event Co-pilot
    |--------------------------------------------------------------------------
    |
    | Configuration for the host-facing AI co-pilot. The provider is pluggable:
    | "openai" talks to the OpenAI chat-completions API, "anthropic" to the
    | Anthropic messages API, and "null" disables remote calls entirely — the
    | co-pilot then serves its deterministic heuristic fallbacks only, so the
    | feature degrades gracefully without an API key.
    |
    | No API key or prompt payload ever leaves the server unless the provider
    | is enabled; prompts are built from event data the host is already
    | authorized to manage. Responses are cached and AI endpoints are
    | rate-limited (see the api/v1/ai routes and throttle middleware).
    |
    */

    'enabled' => env('AI_ENABLED', true),

    'provider' => env('AI_PROVIDER', 'openai'), // openai | anthropic | null

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
    ],

    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com/v1'),
        'model' => env('ANTHROPIC_MODEL', 'claude-sonnet-4-5'),
        'api_version' => env('ANTHROPIC_API_VERSION', '2023-06-01'),
        'max_tokens' => (int) env('ANTHROPIC_MAX_TOKENS', 1500),
    ],

    // Seconds to wait for the provider before falling back to heuristics.
    'timeout' => (int) env('AI_TIMEOUT', 20),

    // How long identical prompts reuse a stored AI answer.
    'cache_ttl' => (int) env('AI_CACHE_TTL', 3600),

    // Ceiling on stored responses so the cache cannot grow unbounded.
    'cache_store' => env('AI_CACHE_STORE', env('CACHE_STORE', 'file')),

];
