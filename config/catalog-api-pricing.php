<?php

return [
    // Verified 2026-11-22. USD is retained; no implicit exchange rate or REG tariff.
    'deepseek'=>[
        'source'=>'https://api-docs.deepseek.com/quick_start/pricing/',
        'checked_at'=>'2026-11-22','version'=>'deepseek-2026-11-22','request_usd'=>0.00075,
        // Off-peak: cache hit, cache miss, output per million tokens. Exact aliases only.
        'models'=>[
            'deepseek-flash'=>[0.003,0.15,0.6],
            'deepseek-v4-flash'=>[0.003,0.15,0.6],
            'deepseek-v4-flash-vision-exp'=>[0.003,0.15,0.6],
            'deepseek-v4.1-flash-1017'=>[0.003,0.15,0.6],
            'deepseek-v4-pro'=>[0.022,0.66,1.98],
            'deepseek-v4-pro-0813'=>[0.022,0.66,1.98],
        ],
    ],
    // RUB including VAT, per request. Public tariffs checked on 2026-11-15:
    // https://aistudio.yandex.ru/ru/docs/search-api/pricing
    // Discounts and individual contracts are not applied. Night: 00:00–07:59 Moscow.
    'yandex' => [
        'web_day_rub' => env('YANDEX_SEARCH_WEB_DAY_RUB', 0.488),
        'web_night_rub' => env('YANDEX_SEARCH_WEB_NIGHT_RUB', 0.366),
        'image_rub' => env('YANDEX_SEARCH_IMAGE_RUB', 0.915),
        'generative_rub' => env('YANDEX_SEARCH_GENERATIVE_RUB', 5.08),
    ],
    // Set the contract's RUB rates explicitly. Missing prices remain unknown, never zero.
    'reg' => ['models' => [
        env('REG_AI_PRICING_MODEL', 'deepseek-v4.1-flash') => [
            'input_per_million_rub' => env('REG_AI_INPUT_PER_MILLION_RUB'),
            'output_per_million_rub' => env('REG_AI_OUTPUT_PER_MILLION_RUB'),
            'source' => env('REG_AI_PRICING_SOURCE', 'configured_contract'),
            // No separate cache rate supplied: estimate all prompt tokens at the base rate.
            'cached_input_policy' => 'base_input_rate',
        ],
    ]],
    // Plan/currency dependent: https://docs.tavily.com/documentation/api-credits
    'tavily' => ['credit_rub' => env('TAVILY_CREDIT_RUB')],
];
