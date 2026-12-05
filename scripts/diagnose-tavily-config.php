<?php
// Presence-only diagnostics. Never emit dotenv values or parser exception messages.
require __DIR__.'/../vendor/autoload.php';
foreach(['.env','.env.local','.env.example'] as $file){
    try {$values=Dotenv\Dotenv::parse(file_get_contents(__DIR__.'/../'.$file));echo json_encode(['source'=>$file,'local'=>($values['APP_ENV']??'')==='local','tavily_present'=>trim($values['TAVILY_API_KEY']??'')!=='']).PHP_EOL;}
    catch(Throwable){echo json_encode(['source'=>$file,'readable_and_valid'=>false]).PHP_EOL;}
}
$value=getenv('TAVILY_API_KEY');echo json_encode(['source'=>'process','tavily_present'=>is_string($value)&&trim($value)!=='']).PHP_EOL;
try {$app=require __DIR__.'/../bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();echo json_encode(['source'=>'bootstrapped_config','environment_file'=>$app->environmentFile(),'cached'=>$app->configurationIsCached(),'tavily_present'=>App\Admin\Ai\CatalogResearch::configured()]).PHP_EOL;}
catch(Throwable){echo json_encode(['source'=>'bootstrapped_config','bootstrap_failed'=>true]).PHP_EOL;exit(1);}
