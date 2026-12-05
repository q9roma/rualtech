<?php
// Read-only status of a newly bootstrapped process. Never prints keys or their hashes.
require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(in_array('--require-idle',$argv,true)){
    $count=Illuminate\Support\Facades\DB::table('jobs')->where('queue','catalog-ai')->count();
    echo json_encode(['catalog_ai_jobs'=>$count,'idle'=>$count===0]).PHP_EOL;
    exit($count===0?0:2);
}
echo json_encode([
    'environment_file'=>$app->environmentFile(),
    'configuration_cached'=>$app->configurationIsCached(),
    'generation_provider'=>App\Admin\Ai\CatalogAiProvider::name(),
    'generation_configured'=>App\Admin\Ai\CatalogAiProvider::configured(),
    'model'=>App\Admin\Ai\CatalogAiProvider::option('model'),
    'knowledge_enabled'=>(bool)config('catalog-knowledge.enabled'),
    'search_mode'=>config('catalog-research.mode'),
    'search_order'=>App\Admin\Ai\CatalogSearchPolicy::providers(),
    'deepseek_search_configured'=>App\Admin\Ai\CatalogSearchPolicy::configured('deepseek'),
    'yandex_search_configured'=>App\Admin\Ai\CatalogSearchPolicy::configured('yandex'),
],JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT).PHP_EOL;
