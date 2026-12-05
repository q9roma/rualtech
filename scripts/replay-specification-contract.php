<?php
/** Offline read-only replay of the already saved audit corpus. No providers or DB writes. */
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$corpus=json_decode(file_get_contents(__DIR__.'/../docs/specification-quality-replay-local.json'),true);
$products=json_decode(file_get_contents(__DIR__.'/../docs/specification-quality-evidence-local.json'),true)['products'];
$ids=['01a1e47d-749f-7205-99f2-121fa41ac1ca'=>1245,'01a1e44b-45cf-7309-a093-b58ce619a1b2'=>1244,'01a1e424-962a-71fd-b31b-a3c8642661fc'=>1087];
$output=[];
foreach($ids as $chat=>$id){
    $data=collect($products)->firstWhere('id',$id);$p=new App\Models\Product($data);$p->id=$id;
    $sources=[];
    foreach($corpus[$chat]['sources'] as $i=>$s)$sources[]=[...$s,'knowledge_id'=>$i,'title'=>$s['url'],'fetched_at'=>null,'verification'=>$s['kind']==='verified_context'?'confirmed':'unverified'];
    $result=app(App\Admin\Ai\CatalogSpecificationTools::class)->preview($p,$sources);
    $rows=app(App\Admin\Ai\CatalogSpecificationCandidates::class)->decorate($result['rows'],$sources);
    $output[]=['product_id'=>$id,'sku'=>$p->sku,'before_count'=>count($corpus[$chat]['preview']['rows']),
        'after_count'=>count($rows),'outcome'=>$rows?'partial':'empty','rows'=>$rows,'rejected'=>$result['rejected']];
}
echo json_encode($output,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
