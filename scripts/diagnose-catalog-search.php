<?php
// Read-only: never prints credentials, queries, environment dumps or API responses.
require dirname(__DIR__).'/vendor/autoload.php';
try {
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    echo json_encode([
        'environment_file'=>$app->environmentFile(),
        'configuration_cached'=>$app->configurationIsCached(),
        'provider'=>config('catalog-research.provider'),
        'yandex_key_present'=>trim((string)config('catalog-research.yandex_key'))!=='',
        'yandex_folder_present'=>trim((string)config('catalog-research.yandex_folder'))!=='',
        'configured'=>App\Admin\Ai\CatalogResearch::configured(),
        'alternative_search_provider_enabled'=>false,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "Cannot inspect search configuration; secret values omitted.\n");
    exit(1);
}
