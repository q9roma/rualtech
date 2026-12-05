<?php

return [
    // Credentials are server-side only; no settings are exported to the client.
    'description_provider' => env('CATALOG_AI_PROVIDER', env('REG_AI_PROVIDER', 'demo')),
    'description_cache' => ['enabled'=>env('DESCRIPTION_CACHE_ENABLED',true)],
    'deepseek' => [
        'endpoint' => 'https://api.deepseek.com/chat/completions',
        'model' => env('DEEPSEEK_MODEL', 'deepseek-flash'),
        'api_key' => env('DEEPSEEK_API_KEY'),
        'max_tokens' => 400,
        'max_completion_tokens' => 16384,
        'generation_timeout_seconds' => 90,
        'routing_timeout_seconds' => 60,
    ],
    'reg' => [
        'endpoint' => env('REG_AI_ENDPOINT', 'https://ai.reg.cloud/v1/chat/completions'),
        'model' => env('REG_AI_MODEL', 'deepseek-v4.1-flash'),
        'api_key' => env('REG_AI_API_KEY'),
        'max_tokens' => 400,
        'max_completion_tokens' => 16384,
        'generation_timeout_seconds' => 90,
        'routing_timeout_seconds' => 60,
    ],
];
