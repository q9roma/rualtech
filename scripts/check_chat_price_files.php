<?php
// Read-only parser smoke test; never calls preview or apply and never writes catalog rows.
require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach(array_slice($argv,1) as $file){
    $dir='catalog-chat-parser-check/'.hash_file('sha256',$file);
    Illuminate\Support\Facades\Storage::disk('local')->put($dir.'/source.xlsx',file_get_contents($file));
    $data=app(App\Admin\Ai\CatalogFileImport::class)->parse($dir);
    echo json_encode(['file'=>basename($file),'profile'=>$data['profile']??'manual','total'=>$data['total'],'categories'=>$data['categories']],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
}
