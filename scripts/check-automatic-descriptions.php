<?php
// Live CLI regression: exercise the ordinary attached-product chat flow.
// Only provider audits and this report are written; products/chats are not saved.
if(PHP_SAPI!=='cli')exit(1);
$root=realpath(getenv('CATALOG_CHECK_ROOT')?:dirname(__DIR__));
require $root.'/vendor/autoload.php';
if($patch=getenv('CATALOG_CHECK_PATCH'))foreach(glob($patch.'/*.php') as $file){
    if(preg_match('/^(?:Catalog[A-Za-z]+|RegDescriptionGenerator)\.php$/',basename($file)))require_once $file;
}
$app=require $root.'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if($patch && is_file($patch.'/catalog-specifications.php'))config(['catalog-specifications'=>require $patch.'/catalog-specifications.php']);
// A stability run must generate again, not merely replay the previous draft.
// Source caches retain ordinary production TTLs; no shared cache is flushed.
$repeat=getenv('CATALOG_CHECK_FRESH_GENERATION')==='1';
if($repeat)config(['ai.description_cache.enabled'=>false,'catalog-research.result_cache_enabled'=>false]);
$prompt=getenv('CATALOG_CHECK_PROMPT')?:'Создай описание для этого товара';
if(mb_strlen($prompt)>500)throw new InvalidArgumentException('Prompt too long');
$phase=$argv[1]??'';
if(!preg_match('/^[a-z0-9-]{1,40}$/',$phase))throw new InvalidArgumentException('Expected report name');
$conversation=App\Models\CatalogConversation::findOrFail($argv[2]??'');
Illuminate\Support\Facades\Auth::loginUsingId($conversation->user_id);
Illuminate\Support\Facades\Event::listen(Illuminate\Http\Client\Events\RequestSending::class,function($event){
    if($event->request->url()!=='https://ai.reg.cloud/v1/chat/completions')return;
    $inputs=request()->attributes->get('benchmark_generation_inputs',[]);
    foreach($event->request['messages']??[] as $message)if(($message['role']??null)==='user')$inputs[]=json_decode($message['content'],true);
    request()->attributes->set('benchmark_generation_inputs',$inputs);
});
$report=['phase'=>$phase,'release'=>realpath($root),'provider'=>config('catalog-research.provider','tavily'),
    'started_at'=>now()->toIso8601String(),'manual_sources'=>false,'fresh_generation'=>$repeat,
    'user_request'=>$prompt,
    'source_cache'=>'ordinary production TTL; may reuse source documents and search results',
    'patch_hashes'=>$patch?array_combine(array_map('basename',glob($patch.'/*.php')),array_map(fn($f)=>hash_file('sha256',$f),glob($patch.'/*.php'))):[], 'results'=>[]];
foreach(array_slice($argv,3) as $value){
    $id=filter_var($value,FILTER_VALIDATE_INT);if(!$id)throw new InvalidArgumentException('Expected product ID');
    $p=App\Models\Product::findOrFail($id);$before=$p->getAttributes();$started=microtime(true);
    $request=Illuminate\Http\Request::create('/admin/assistant/messages','POST');$app->instance('request',$request);
    $request->attributes->set('catalog_ai_deadline',$started+75);
    $state=['known_ids'=>[$id],'turns'=>[],'conversation_id'=>$conversation->id];$drafts=[];
    $row=['product'=>array_intersect_key($p->toArray(),array_flip(['id','name','sku','brand','category']))];
    try{
        $card=app(App\Admin\Ai\CatalogChatTools::class)->execute('read_product',['product_id'=>$id],$state,$drafts);
        $state=app(App\Admin\Ai\CatalogChat::class)->reply($prompt,$state,$drafts,[$card]);
        $last=end($state['turns']);$draft=$drafts?end($drafts):null;
        $row['answer']=$last['answer'];$row['draft']=$draft;
        $row['cards']=$last['cards'];
        $row['status']=!$draft?'no_draft':(($draft['mode']??'')!=='ai'?'title_fallback':(mb_strlen($draft['draft'])<400?'ai_short':'ai_draft'));
    }catch(Throwable $e){$row['status']='error';$row['error']=['type'=>get_class($e),'message'=>$e->getMessage()];}
    $row['research']=$state['research_results'][$id]??null;
    $row['sources']=$state['research_sources']??[];
    $row['candidates']=$state['research_candidates']??[];
    $row['validation']=$state['research_validation'][$id]??null;
    $row['diagnostics']=$state['description_diagnostics'][$id]??null;
    $row['actual_generation_inputs']=$request->attributes->get('benchmark_generation_inputs',[]);
    $row['generative_research']=$state['generative_research'][$id]??null;
    $row['access_blocks']=$state['research_access_blocks'][$id]??[];
    $row['seconds']=round(microtime(true)-$started,2);
    $row['product_unchanged']=$before===$p->fresh()->getAttributes();
    if(!$row['product_unchanged'])throw new RuntimeException('Unexpected product mutation');
    $report['results'][]=$row;
    $report['summary']=array_count_values(array_column($report['results'],'status'));
    file_put_contents(storage_path('app/private/automatic-descriptions-'.$phase.'.json'),json_encode($report,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT));
    echo json_encode(['id'=>$id,'brand'=>$p->brand,'status'=>$row['status'],'chars'=>mb_strlen($row['draft']['draft']??''),
        'counts'=>$row['research']['counts']??null,'seconds'=>$row['seconds'],'error'=>$row['error']['message']??null],JSON_UNESCAPED_UNICODE).PHP_EOL;
}
echo json_encode(['summary'=>$report['summary'],'report'=>storage_path('app/private/automatic-descriptions-'.$phase.'.json')]).PHP_EOL;
