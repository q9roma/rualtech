<?php
return [
    // Legacy single-provider setting remains valid until the new policy is enabled.
    'provider'=>env('CATALOG_RESEARCH_PROVIDER','yandex'),
    'mode'=>env('CATALOG_SEARCH_MODE','legacy'),
    'priority'=>array_map('trim', explode(',', env('CATALOG_SEARCH_PRIORITY','deepseek,yandex'))),
    'single'=>env('CATALOG_SEARCH_SINGLE','deepseek'),
    'deepseek_key'=>env('DEEPSEEK_API_KEY',''),
    'yandex_key'=>env('YANDEX_SEARCH_API_KEY',''),
    'yandex_folder'=>env('YANDEX_SEARCH_FOLDER_ID',''),
    'result_cache_enabled'=>env('CATALOG_RESEARCH_RESULT_CACHE_ENABLED',true),
    'generative_fallback'=>env('CATALOG_GENERATIVE_FALLBACK',true),
    'adaptive'=>true,
    'total_budget_seconds'=>(float)env('CATALOG_RESEARCH_TOTAL_BUDGET',45),
    'max_search_requests'=>(int)env('CATALOG_RESEARCH_MAX_SEARCH_REQUESTS',3),
    // Page reads cannot extend the shared research or turn deadline.
    'read_budget_seconds'=>(float)env('CATALOG_RESEARCH_READ_BUDGET',45),
    'read_timeout_seconds'=>(float)env('CATALOG_RESEARCH_READ_TIMEOUT',8),
    'read_retries'=>(int)env('CATALOG_RESEARCH_READ_RETRIES',2),
    'brand_aliases'=>['accord pc'=>['Accord','Accordpc']],
    'identity_domains'=>['razer'=>['microless.com','gcscomputerpro.com']],
    // Editorially verified manufacturers; ambiguous names must not resolve to a
    // namesake (for example the music company at genius.com). Other brands still
    // use independent discovery through CatalogManufacturer.
    'official_domains'=>[
        'genius'=>['geniusnet.com'], // https://www.geniusnet.com/en/products/view/uh_500
        'samsung'=>['samsung.com'], // https://www.samsung.com/de/support/model/MZ-77E500B/EU/
        'kingston'=>['kingston.com'], // https://www.kingston.com/en/memory/search?partId=SA400S37%2F960G
    ],
];
