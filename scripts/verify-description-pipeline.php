<?php
// CLI-only smoke check: creates draft artifacts and knowledge audit records, never saves products or chats.
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$conversation=App\Models\CatalogConversation::findOrFail($argv[1]??'');
Illuminate\Support\Facades\Auth::loginUsingId($conversation->user_id);
$results=[];
foreach(array_slice($argv,2) as $value){
    $id=filter_var($value,FILTER_VALIDATE_INT);if(!$id)throw new InvalidArgumentException('Expected product ID');
    $request=Illuminate\Http\Request::create('/admin/assistant/messages','POST');$app->instance('request',$request);
    $started=microtime(true);$request->attributes->set('catalog_ai_deadline',$started+75);
    $product=App\Models\Product::findOrFail($id);$before=$product->getAttributes();
    $state=['known_ids'=>[$id],'turns'=>[],'conversation_id'=>$conversation->id];$drafts=[];
    $card=app(App\Admin\Ai\CatalogChatTools::class)->execute('read_product',['product_id'=>$id],$state,$drafts);
    $state=app(App\Admin\Ai\CatalogChat::class)->reply('Создай описание для этого товара',$state,$drafts,[$card]);
    if($before!==$product->fresh()->getAttributes())throw new RuntimeException('Product unexpectedly changed');
    $turn=end($state['turns']);$result=['product_id'=>$id,'answer'=>$turn['answer'],'actions'=>$state['server_actions'],
        'research'=>$state['research_results'][$id]??null,'validation'=>$state['research_validation'][$id]??null,
        'drafts'=>array_values($drafts),'product_unchanged'=>true,'elapsed_seconds'=>round(microtime(true)-$started,2)];
    $results[]=$result;
    echo json_encode(array_diff_key($result,['drafts'=>true]),JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
}
$path=storage_path('app/private/description-pipeline-check.json');file_put_contents($path,json_encode($results,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT));
echo 'Draft artifacts: '.$path.PHP_EOL;
foreach($results as $result)if(!$result['drafts'])exit(2);
