<?php
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach(array_slice($argv,1) as $id){
    $p=App\Models\Product::findOrFail($id);
    request()->attributes->set('catalog_ai_deadline',microtime(true)+15);
    $proof=app(App\Admin\Ai\CatalogManufacturer::class)->proof($p);
    echo json_encode(['id'=>$id,'identity'=>App\Admin\Ai\CatalogProductIdentity::primary($p),'codes'=>App\Admin\Ai\CatalogProductIdentity::codes($p),'domains'=>$proof['domains']??[],'method'=>$proof['method']??null],JSON_UNESCAPED_UNICODE).PHP_EOL;
    if(!$proof){$r=Illuminate\Support\Facades\Http::timeout(5)->get('https://www.wikidata.org/w/api.php',['action'=>'wbsearchentities','search'=>$p->brand,'language'=>'en','limit'=>5,'format'=>'json']);echo json_encode(['http'=>$r->status(),'entities'=>$r->json('search')],JSON_UNESCAPED_UNICODE).PHP_EOL;}
}
