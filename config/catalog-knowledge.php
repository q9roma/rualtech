<?php
return [
    'enabled' => env('CATALOG_KNOWLEDGE_ENABLED', false),
    'ttl_days' => 90,
    'max_sources' => 3,
    'max_text_chars' => 6000,
    'max_total_chars' => 12000,
    'verifier_version' => 'evidence-contract-v6',
];
