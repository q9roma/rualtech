<?php
// Explicit live benchmark. Writes audits/reports only; never saves products or conversations.
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$phase=$argv[1]??'';if(!preg_match('/^[a-z0-9-]{1,32}$/',$phase))throw new InvalidArgumentException('Expected report phase');
$conversation=App\Models\CatalogConversation::findOrFail($argv[2]??'');
Illuminate\Support\Facades\Auth::loginUsingId($conversation->user_id);
$manifest=json_decode(file_get_contents(base_path('tests/Fixtures/catalog-research-holdout.json')),true);
$ids=array_slice($argv,3)?:$manifest['product_ids'];$report=['phase'=>$phase,'seed'=>$manifest['seed'],'started_at'=>now()->toIso8601String(),'results'=>[]];
// Freeze this process's implementation while another terminal works on the next version.
foreach(glob(app_path('Admin/Ai/*.php')) as $file)class_exists('App\\Admin\\Ai\\'.basename($file,'.php'));
$beforeChat=$conversation->getRawOriginal();
foreach($ids as $id){
    $p=App\Models\Product::findOrFail((int)$id);$before=$p->getAttributes();$started=microtime(true);
    $request=Illuminate\Http\Request::create('/admin/assistant/messages','POST');$app->instance('request',$request);
    $request->attributes->set('catalog_ai_deadline',$started+75);$request->attributes->set('catalog_user_instruction','Создай описание для этого товара');
    $state=['known_ids'=>[$p->id],'conversation_id'=>$conversation->id];$drafts=[];
    $row=['product'=>array_intersect_key($p->toArray(),array_flip(['id','name','brand','sku','category']))];
    try {
        $tools=app(App\Admin\Ai\CatalogChatTools::class);$research=$tools->execute('search_product_sources',['product_id'=>$p->id],$state,$drafts);
        $row['research']=$research;$row['sources']=$state['research_sources']??[];$row['research_validation']=$state['research_validation'][$p->id]??[];
        $row['generation']=$tools->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $row['drafts']=array_values($drafts);
        $row['status']=($row['generation']['kind']??'')==='draft'?'draft':'insufficient_evidence';
    }catch(Throwable $e){$row['status']='error';$row['error']=['type'=>get_class($e),'message'=>$e->getMessage()];}
    $row['elapsed_seconds']=round(microtime(true)-$started,2);$row['actions']=$state['server_actions']??[];$row['validation']=$state['research_validation'][$p->id]??[];
    $row['product_unchanged']=$before===$p->fresh()->getAttributes();
    if(!$row['product_unchanged'])throw new RuntimeException('Unexpected product mutation');
    $report['results'][]=$row;
    file_put_contents(storage_path('app/private/catalog-benchmark-'.$phase.'.json'),json_encode($report,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT));
    echo json_encode(['id'=>$p->id,'brand'=>$p->brand,'status'=>$row['status'],'counts'=>$row['research']['counts']??null,'seconds'=>$row['elapsed_seconds'],'error'=>$row['error']['message']??null],JSON_UNESCAPED_UNICODE).PHP_EOL;
}
if($beforeChat!==$conversation->fresh()->getRawOriginal())throw new RuntimeException('Conversation changed during benchmark');
$report['chat_unchanged']=true;$report['completed_at']=now()->toIso8601String();
$report['summary']=array_count_values(array_column($report['results'],'status'));
file_put_contents(storage_path('app/private/catalog-benchmark-'.$phase.'.json'),json_encode($report,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT));
echo 'Report: '.storage_path('app/private/catalog-benchmark-'.$phase.'.json').PHP_EOL;
