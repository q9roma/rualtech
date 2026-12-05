<?php
namespace App\Http\Controllers\Admin;
use App\Admin\Ai\{CatalogChat,CatalogExecution,CatalogExecutionCancelled,CatalogApiUsage};
use App\Admin\Descriptions\{DescriptionProviderException,RegDescriptionGenerator};
use App\Http\Controllers\Controller;
use App\Models\{Product,CatalogConversation};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Gate,Cache};
use Illuminate\Support\Str;
use Inertia\Inertia;

class CatalogChatController extends Controller {
    private function activeKey(Request $r):string {return 'catalog_conversation.'.$r->user()->id;}
    private function listing(Request $r):array {
        $conversations=CatalogConversation::where('user_id',$r->user()->id)->orderByDesc('created_at')->orderByDesc('id')->get(['id','user_id','title','type','created_at','updated_at','history']);
        $executions=CatalogExecution::currentMany($conversations);
        $activities=\App\Admin\Ai\CatalogConversationActivity::states($conversations->pluck('id')->all());
        return $conversations->map(function ($conversation)use($executions,$activities) {
            $history=$conversation->history ?? [];
            $last=$history ? $history[array_key_last($history)] : [];
            $result=null;
            foreach($last['cards']??[] as $card){
                if(($card['kind']??null)==='draft' && trim($card['draft']??'')!=='')$result='description';
                if(($card['kind']??null)==='specification_proposal' && !empty($card['rows']))$result='specifications';
            }
            return ['type'=>$conversation->type,'result_event'=>$result,'execution'=>$executions[$conversation->id]??null,'activity'=>$activities[$conversation->id]??null,'id'=>$conversation->id,'title'=>$conversation->title,'created_at'=>$conversation->created_at,'updated_at'=>$conversation->updated_at,
                'message_version'=>$history ? hash('sha256',json_encode([count($history),$last['user']??'', $last['answer']??''],JSON_UNESCAPED_UNICODE)) : null];
        })->all();
    }
    public function conversations(Request $request) {
        Gate::authorize('viewAny',Product::class);
        return response()->json(['conversations'=>$this->listing($request)]);
    }
    private function make(Request $r,array $state=[],array $drafts=[]):CatalogConversation {
        $conversation=CatalogConversation::create(['user_id'=>$r->user()->id,'title'=>Str::limit($state['turns'][0]['user']??'Новый диалог',80),'state'=>$state,'history'=>CatalogChat::visible($state),'drafts'=>$drafts]);
        $r->session()->put($this->activeKey($r),$conversation->id);
        return $conversation;
    }
    private function resolve(Request $r):CatalogConversation {
        $r->validate(['conversation_id'=>['nullable','uuid']]);
        $legacy='catalog_chat.'.$r->user()->id;
        if($r->session()->has($legacy)) {
            $this->make($r,$r->session()->get($legacy,[]),$r->session()->get('catalog_chat_drafts.'.$r->user()->id,[]));
            $r->session()->forget([$legacy,'catalog_chat_drafts.'.$r->user()->id]);
        }
        $id=$r->input('conversation_id')??$r->session()->get($this->activeKey($r));
        if($id) {
            $conversation=CatalogConversation::where('user_id',$r->user()->id)->find($id);
            if(!$conversation && $r->filled('conversation_id')) abort(404);
            if($conversation) {$r->session()->put($this->activeKey($r),$conversation->id);return $conversation;}
        }
        $last=CatalogConversation::where('user_id',$r->user()->id)->latest('updated_at')->first();
        if($last){$r->session()->put($this->activeKey($r),$last->id);return $last;}
        return $this->make($r);
    }
    private function payload(Request $r,CatalogConversation $c):array {
        $turns=\App\Admin\Ai\CatalogSourcePresentation::turns(CatalogChat::visible(['turns'=>$c->history??[]]));
        if(!CatalogApiUsage::canView($r->user()))$turns=CatalogApiUsage::redact($turns);
        // Media is UI-only: never send thumbnails/base64 previews to the language model.
        $ids=[];
        foreach($turns as $turn) {
            foreach($turn['cards']??[] as $card) {foreach($card['products']??[] as $product) $ids[]=$product['id'];if(isset($card['product']['id']))$ids[]=$card['product']['id'];}
            foreach($turn['attachments']??[] as $product)$ids[]=$product['id'];
        }
        $media=[];
        foreach(Product::with('catalogCategory.parent')->whereIn('id',array_unique($ids))->get() as $product) if(Gate::allows('view',$product)) {
            $dto=\App\Support\Storefront::product($product);
            $media[$product->id]=array_intersect_key($dto,array_flip(['images','imagePreviews','imageBackgrounds','category','categoryTone']));
            $media[$product->id]['image']=$dto['images'][0]??null;
            $media[$product->id]['has_description']=\App\Admin\Search\CatalogText::normalize($product->description)!=='';
            $descriptionText=\App\Admin\Search\CatalogText::forProduct($product);
            $media[$product->id]['description_origin']=$descriptionText['origin'];
            $media[$product->id]['existing_description']=$descriptionText['effective'];
        }
        $enrich=fn($product)=>[...$product,...($media[$product['id']]??[])];
        foreach($turns as &$turn) {
            foreach($turn['cards'] as &$card) {
                if(isset($card['pagination'])) $card['pagination']['next_url']=$card['pagination']['has_more']?'/admin/assistant/products/more?'.http_build_query(['conversation_id'=>$c->id,'search_id'=>$card['pagination']['search_id'],'cursor'=>$card['pagination']['cursor']]):null;
                if(isset($card['product']))$card['product']=$enrich($card['product']);
                if(($card['kind']??'')==='specification_proposal' && isset($card['product'])){
                    $snapshot=new Product($card['product']);$schema=app(\App\Admin\Ai\CatalogSpecificationSchema::class);
                    $card['rows']=array_values(array_filter($card['rows']??[],fn($row)=>!$schema->isCoreField($snapshot,$row['name'],$row['value'])));
                    if(!$card['rows'])$card['note']='Новых подтверждённых характеристик нет. Основные поля карточки повторно не предлагаются.';
                }
                if(isset($card['products']))$card['products']=array_map($enrich,$card['products']);
            }
            unset($card);
            if(isset($turn['attachments']))$turn['attachments']=array_map($enrich,$turn['attachments']);
        }
        unset($turn);

        foreach($turns as &$turn) foreach($turn['cards'] as &$card) if(($card['kind']??'')==='draft' && isset($card['url']) && !str_contains($card['url'],'conversation_id=')) $card['url'].='&conversation_id='.$c->id;
        $imports=Gate::allows('create',Product::class)?\Illuminate\Support\Facades\DB::table('catalog_price_uploads')->where('user_id',$r->user()->id)->where('conversation_id',$c->id)->whereNull('archived_at')->whereNotIn('status',['cancelled','cancel_requested'])->latest()->get()->map(fn($row)=>app(CatalogChatImportController::class)->payload($row))->all():[];
        return [...\App\Admin\Ai\CatalogConversationApiUsage::forViewer($c,$r->user()),'imports'=>$imports,'import_session'=>app(\App\Admin\CatalogImportSession::class)->state($c->id),'turns'=>$turns,'conversationId'=>$c->id,'conversations'=>$this->listing($r),'available'=>RegDescriptionGenerator::configured(),'webSearchAvailable'=>\App\Admin\Ai\CatalogResearch::configured(),'aiProvider'=>\App\Admin\Ai\CatalogAiProvider::publicInfo()];
    }
    public function index(Request $r) {
        Gate::authorize('viewAny',Product::class);
        $r->validate(['read_only'=>['sometimes','boolean'],'conversation_id'=>['required_if:read_only,1','nullable','uuid']]);
        // Background reads must bypass resolve(): it activates chats and migrates legacy sessions.
        $conversation=$r->boolean('read_only')
            ?CatalogConversation::where('user_id',$r->user()->id)->findOrFail($r->input('conversation_id'))
            :$this->resolve($r);
        $payload=$this->payload($r,$conversation);
        return $r->expectsJson()&&!$r->header('X-Inertia')?response()->json($payload):Inertia::render('Admin/CatalogChat',$payload);
    }
    public function create(Request $r) {
        Gate::authorize('viewAny',Product::class);
        $this->resolve($r); // Import the available legacy conversation before starting a new one.
        return response()->json($this->payload($r,$this->make($r)));
    }
    public function send(Request $r,CatalogChat $chat) {
        Gate::authorize('viewAny',Product::class);
        $data=$r->validate(['execution_id'=>['nullable','uuid'],'active_import_id'=>['nullable','uuid'],'message'=>['required','string','min:2','max:1000'],'conversation_id'=>['nullable','uuid'],'selected_product_ids'=>['sometimes','array','max:1'],'selected_product_ids.*'=>['required','integer','min:1','distinct'],
            'draft_choice'=>['sometimes','array:product_id,draft_token,version'],'draft_choice.product_id'=>['required_with:draft_choice','integer'],
            'draft_choice.draft_token'=>['required_with:draft_choice','string','max:100'],'draft_choice.version'=>['required_with:draft_choice','string','size:64'],
            'selected_draft_token'=>['sometimes','uuid'],
            'quoted_context'=>['nullable','array:text,conversation_id,turn_index,role'],
            'quoted_context.text'=>['required_with:quoted_context','string','min:1','max:1500'],
            'quoted_context.conversation_id'=>['nullable','uuid'],
            'quoted_context.turn_index'=>['required_with:quoted_context','integer','min:0'],
            'quoted_context.role'=>['required_with:quoted_context','in:user,assistant']]);
        $c=$this->resolve($r);
        // Job/worker timeouts own the budget; keep the conversation lock and PHP limit aligned.
        $timeout=\App\Jobs\RunCatalogChat::TIMEOUT_SECONDS;
        $lock=Cache::lock('catalog-conversation-'.$c->id,$timeout+100);
        if(!$lock->get()) return response()->json(['message'=>'В этом диалоге уже готовится ответ. Подождите.'],409);
        // Windows PHP counts network waits toward max_execution_time (default 30s).
        $previousLimit=(int)ini_get('max_execution_time');
        set_time_limit($timeout);
        $r->attributes->set('catalog_ai_deadline',microtime(true)+max(60,$timeout-30));
        $executionId=null;$replySaved=false;
        CatalogApiUsage::begin();
        try {
            $executionId=$data['execution_id']??(string)Str::uuid();
            if(!isset($data['execution_id']))CatalogExecution::register($executionId,$c);
            CatalogExecution::start($executionId,$c,hash('sha256',json_encode($data)));
            $r->attributes->set('catalog_execution_id',$executionId);
            CatalogExecution::checkpoint();
            $c->refresh();$drafts=$c->drafts;
            $quote=null;
            if(!empty($data['quoted_context'])) {
                $quote=$data['quoted_context'];
                $source=isset($quote['conversation_id'])?CatalogConversation::where('user_id',$r->user()->id)->findOrFail($quote['conversation_id']):$c;
                if($source->id!==$c->id) throw \Illuminate\Validation\ValidationException::withMessages(['quoted_context.conversation_id'=>'Выберите цитату из текущего диалога.']);
                $sourceTurn=$source->history[$quote['turn_index']]??null;
                $sourceText=$sourceTurn[$quote['role']==='user'?'user':'answer']??null;
                $quoteText=str_replace(["\r\n","\r"],"\n",$quote['text']);
                if(!is_string($sourceText)||!str_contains(str_replace(["\r\n","\r"],"\n",$sourceText),$quoteText)) throw \Illuminate\Validation\ValidationException::withMessages(['quoted_context.text'=>'Выделенный фрагмент не найден в исходном сообщении. Выделите текст снова.']);
                $quote=['text'=>$quoteText,'conversation_id'=>$source->id,'turn_index'=>(int)$quote['turn_index'],'role'=>$quote['role']];
            }
            $context=$c->state;$context['conversation_id']=$c->id;$context['active_import_id']=$data['active_import_id']??null;$attachments=[];
            if(!empty($data['selected_product_ids']))unset($context['active_draft_token']);
            if(isset($data['selected_draft_token'])){
                $selectedDraft=$drafts[$data['selected_draft_token']]??null;
                abort_unless($selectedDraft && in_array((int)$selectedDraft['product_id'],array_map('intval',$data['selected_product_ids']??[]),true),422,'Выберите товар выбранного черновика.');
                $context['active_draft_token']=$data['selected_draft_token'];
            }
            elseif($quote && ($quote['role']??null)==='assistant'){
                $quotedDrafts=[];
                foreach($sourceTurn['cards']??[] as $card)if(($card['kind']??null)==='draft' && isset($card['url'])){
                    parse_str(parse_url($card['url'],PHP_URL_QUERY)??'',$params);$token=$params['description_draft']??null;
                    if($token && isset($drafts[$token]))$quotedDrafts[$token]=$drafts[$token];
                }
                if(count($quotedDrafts)===1){
                    $token=array_key_first($quotedDrafts);$ids=$data['selected_product_ids']??($context['selection']??[]);
                    if(count($ids)===1 && (int)$ids[0]===(int)$quotedDrafts[$token]['product_id'])$context['active_draft_token']=$token;
                }
            }
            foreach($data['selected_product_ids']??[] as $id) {
                $product=Product::findOrFail((int)$id);Gate::authorize('view',$product);
                $context['selection']=[$product->id];
                $context['known_ids']=array_slice(array_values(array_unique([...($context['known_ids']??[]),$product->id])),-30);
                $attachments[]=app(\App\Admin\Ai\CatalogChatTools::class)->execute('read_product',['product_id'=>$product->id],$context,$drafts);
            }
            if(\App\Admin\Ai\CatalogDescriptionBacklog::isCommand($data['message'])) {
                $c->type=\App\Admin\Ai\CatalogDescriptionBacklog::TYPE;
                $turn=CatalogChat::answered(['user'=>$data['message'],'answer'=>'Бэклог описаний открыт справа. Выберите товары для подготовки.','cards'=>[],'messages'=>[]]);
                $state=$context;$state['turns']=array_slice([...($context['turns']??[]),$turn],-6);
            } else $state=$chat->reply($data['message'],$context,$drafts,$attachments,$quote);
            $state['turns'][array_key_last($state['turns'])]['execution_id']=$executionId;
            $state['turns'][array_key_last($state['turns'])]['api_usage']=CatalogApiUsage::snapshot();
            $latest=CatalogChat::visible($state);$history=$c->history;$history[]=$latest[array_key_last($latest)];
            $c->fill(['state'=>$state,'history'=>$history,'drafts'=>array_replace($c->drafts,$drafts)]);
            $run=CatalogExecution::finish($executionId,'completed',function()use($c,$history,$data){
                $c->save();
                app(\App\Admin\Ai\CatalogConversationTitle::class)->update($c);
            });
            $replySaved=true;
            return response()->json([...$this->payload($r,$c),'execution'=>CatalogExecution::publicState($run)]);
        } catch(CatalogExecutionCancelled $error) {
            // Discard all in-flight model output and drafts; retain only the submitted user turn.
            $c->refresh();$state=$c->state;$history=$c->history;
            $turn=CatalogChat::answered(['user'=>$data['message'],'answer'=>'Выполнение остановлено. Поздний ответ не сохранён.','cards'=>[],'api_usage'=>CatalogApiUsage::snapshot(),
                'attachments'=>array_column($attachments??[],'product'),'quoted_context'=>$quote??null,
                'execution_id'=>$executionId,'messages'=>[['role'=>'user','content'=>$data['message']],['role'=>'assistant','content'=>'Выполнение остановлено.']]]);
            $state['turns']=array_slice([...($state['turns']??[]),$turn],-6);
            $history[]=CatalogChat::visible(['turns'=>[$turn]])[0];
            $c->fill(['state'=>$state,'history'=>$history]);
            $run=CatalogExecution::finish($executionId,'cancelled',fn()=>$c->save());
            return response()->json([...$this->payload($r,$c),'execution'=>CatalogExecution::publicState($run)]);
        } catch(\Throwable $error) {
            // Delivery/payload failures must not overwrite an already persisted successful answer.
            if($replySaved)throw $error;
            // Only failures inside reply have a safe progress snapshot. Keep validation/auth handling intact.
            if(!$error instanceof DescriptionProviderException && !$r->attributes->has('catalog_chat_progress'))throw $error;
            $errorMessage=$error instanceof DescriptionProviderException?$error->getMessage():'Не удалось завершить подготовку ответа. Собранные материалы сохранены; товар не изменён.';
            // Preserve paid attempts even when no usable answer was produced (including queued runs).
            $c->refresh();$state=$c->state;$history=$c->history;
            $progress=$r->attributes->get('catalog_chat_progress');
            if(is_array($progress))$state=$progress;
            $state['last_failure_diagnostics']=['execution_id'=>$executionId,'at'=>now()->toIso8601String(),
                'error_type'=>get_class($error),'events'=>$r->attributes->get('catalog_chat_trace',[])];
            $turn=CatalogChat::answered(['user'=>$data['message'],'answer'=>$errorMessage,'cards'=>[],'execution_id'=>$executionId,
                'attachments'=>array_column($attachments??[],'product'),'quoted_context'=>$quote??null,
                'api_usage'=>CatalogApiUsage::snapshot(),'messages'=>[['role'=>'user','content'=>$data['message']],['role'=>'assistant','content'=>$errorMessage]]]);
            $history[]=CatalogChat::visible(['turns'=>[$turn]])[0];
            $state['turns']=array_slice([...($state['turns']??[]),$turn],-6);
            $c->update(['state'=>$state,'history'=>$history]);
            $run=$executionId?CatalogExecution::finish($executionId,'failed'):null;
            return response()->json(['message'=>$errorMessage,...CatalogApiUsage::forViewer($r->user()),...($run?['execution'=>CatalogExecution::publicState($run)]:[])],503);
        } finally {
            if($r->attributes->has('catalog_execution_id')){
                $run=CatalogExecution::owned($executionId,$c);
                if(in_array($run['status'],['running','cancel_requested'],true))CatalogExecution::finish($executionId,$run['status']==='cancel_requested'?'cancelled':'failed');
            }
            CatalogApiUsage::end();
            $lock->release();$r->attributes->remove('catalog_ai_deadline');$r->attributes->remove('catalog_execution_id');set_time_limit($previousLimit);
        }
    }
    public function moreProducts(Request $r) {
        Gate::authorize('viewAny',Product::class);
        $data=$r->validate(['conversation_id'=>['required','uuid'],'search_id'=>['required','uuid'],'cursor'=>['required','integer','min:0']]);
        $c=CatalogConversation::where('user_id',$r->user()->id)->findOrFail($data['conversation_id']);
        $lock=Cache::lock('catalog-conversation-'.$c->id,100);
        if(!$lock->get()) return response()->json(['message'=>'Дождитесь текущего ответа.'],409);
        try {
            $c->refresh();$state=$c->state;
            $page=app(\App\Admin\Ai\CatalogChatProductSearch::class)->next($data['search_id'],(int)$data['cursor'],$state);
            if($page!==null) {
                $allIds=[];
                $append=function(array $turns) use($data,$page,&$allIds):array {
                    foreach($turns as &$turn) foreach($turn['cards'] as &$card) if(($card['pagination']['search_id']??null)===$data['search_id']) {
                        $products=collect([...$card['products'],...$page['products']])->unique('id')->values()->all();
                        $card=[...$page,'products'=>$products];$allIds=array_column($products,'id');
                    }
                    return $turns;
                };
                $history=$append($c->history);$state['turns']=$append($state['turns']??[]);
                $state['selection']=$allIds;
                $state['known_ids']=array_values(array_unique([...($state['known_ids']??[]),...$allIds]));
                $c->fill(['state'=>$state,'history'=>$history])->save();
            }
            $payload=$this->payload($r,$c);$result=null;
            foreach($payload['turns'] as $turn) foreach($turn['cards'] as $card) if(($card['pagination']['search_id']??null)===$data['search_id'])$result=$card;
            $search=$state['product_searches'][$data['search_id']]??[];
            $newIds=$page!==null?array_column($page['products'],'id'):($search['page_ids'][(string)$data['cursor']]??null);
            if($newIds===null) {
                // Old saved searches have no page ledger. Their cursor is an ID only in legacy mode.
                $loaded=$result['products']??[];
                $retryProducts=!isset($search['filters']) || !empty($search['legacy_id_cursor'])
                    ? array_filter($loaded,fn($product)=>$product['id']>(int)$data['cursor'])
                    : array_slice($loaded,(int)$data['cursor'],5);
                $newIds=array_column($retryProducts,'id');
            }
            return response()->json([...$payload,'products'=>array_values(array_filter($result['products']??[],fn($product)=>in_array($product['id'],$newIds,true))),'pagination'=>$result['pagination']??['next_url'=>null]]);
        } finally {$lock->release();}
    }
    public function destroy(Request $r,string $conversation) {
        Gate::authorize('viewAny',Product::class);
        $r->validate(['conversation_id'=>['nullable','uuid']]);
        $owned=CatalogConversation::where('user_id',$r->user()->id);
        $target=(clone $owned)->findOrFail($conversation);
        $current=$r->input('conversation_id')??$r->session()->get($this->activeKey($r));
        // Validate an explicitly selected conversation before making any changes.
        if($r->filled('conversation_id')) (clone $owned)->findOrFail($current);
        $lock=Cache::lock('catalog-conversation-'.$target->id,100);
        if(!$lock->get()) return response()->json(['message'=>'Дождитесь ответа помощника, затем удалите диалог.'],409);
        try {
            return CatalogExecution::whileIdle($target,fn()=>\Illuminate\Support\Facades\DB::transaction(function() use($r,$target,$current,$owned) {
                // The chat owns its transcript, not the supplier file or applied catalog changes.
                CatalogConversation::whereKey($target->id)->lockForUpdate()->firstOrFail();
                $uploads=\App\Models\CatalogPriceUpload::where('conversation_id',$target->id)->lockForUpdate()->get();
                // Preparation writes files outside the DB transaction. Let it acknowledge cancellation
                // before removing the chat; application must finish before its result is classified.
                if($uploads->contains(fn($upload)=>in_array($upload->status,['preparing','cancel_requested','applying'],true))){
                    foreach($uploads as $upload)if($upload->status==='preparing')app(\App\Admin\CatalogImportOperations::class)->remove($upload);
                    return response()->json(['pending'=>true,'message'=>'Дожидаюсь безопасного завершения обработки прайса…'],202);
                }
                foreach($uploads as $upload){
                    if($upload->hasAppliedResults())$upload->update(['conversation_id'=>null]);
                    else app(\App\Admin\CatalogImportOperations::class)->remove($upload);
                }
                \Illuminate\Support\Facades\DB::table('catalog_import_sessions')->where('conversation_id',$target->id)->delete();
                $target->delete();
                $next=$current!==$target->id?(clone $owned)->find($current):null;
                $next??=(clone $owned)->orderByDesc('updated_at')->orderBy('id')->first();
                $next??=$this->make($r);
                $r->session()->put($this->activeKey($r),$next->id);
                return response()->json($this->payload($r,$next));
            }));
        } finally {$lock->release();}
    }
    // Compatibility for already-open clients: starting fresh preserves the old conversation.
    public function clear(Request $r) {return $this->create($r);}
}
