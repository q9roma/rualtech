<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\{Product,CatalogSpecificationProposal,CatalogConversation};
use App\Admin\Ai\{CatalogKnowledge,CatalogSpecificationSchema,CatalogSpecificationTools,CatalogApiUsage};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Gate,DB,Cache};

class SpecificationProposalController extends Controller {
    public function prepareFromDraft(Request $request,string $conversation,string $draft) {
        $request->attributes->set('catalog_ai_deadline',microtime(true)+85);
        $c=CatalogConversation::where('user_id',auth()->id())->findOrFail($conversation);
        if($request->boolean('async')){
            $candidate=$c->drafts[$draft]??null;abort_unless($candidate,404);Gate::authorize('update',Product::findOrFail($candidate['product_id']));
            return Cache::lock('catalog-specification-enqueue:'.$c->id,10)->block(3,function()use($c,$draft){
                if((\App\Admin\Ai\CatalogConversationActivity::state($c->id)['status']??null)!=='running'){
                    \App\Admin\Ai\CatalogConversationActivity::start($c->id,600);
                    try{\App\Jobs\PrepareCatalogSpecifications::dispatch($c->user_id,$c->id,$draft)->onConnection('database')->onQueue('catalog-ai');}
                    catch(\Throwable $error){\App\Admin\Ai\CatalogConversationActivity::finish($c->id,false);throw $error;}
                }
                return response()->json(['accepted'=>true,'conversation_id'=>$c->id],202);
            });
        }
        $lock=Cache::lock('catalog-conversation-'.$c->id,100);abort_unless($lock->get(),409,'Дождитесь текущего ответа помощника.');
        $previousLimit=(int)ini_get('max_execution_time');@set_time_limit(95);
        $success=false;\App\Admin\Ai\CatalogConversationActivity::start($c->id);CatalogApiUsage::begin();
        try {
            $response=DB::transaction(function()use($c,$draft,$request){
                $c->refresh();$old=$c->drafts[$draft]??null;abort_unless($old,404);
                $p=Product::findOrFail($old['product_id']);Gate::authorize('update',$p);$facts=$old['generation_facts']??[];
                $snapshot=new Product(['name'=>$facts['name']??'','brand'=>$facts['brand']??'','sku'=>$facts['identity']['sku']??'']);$k=app(CatalogKnowledge::class);
                abort_unless($k->identity($snapshot)===$k->identity($p),409,'Идентичность товара изменилась или не сохранена в черновике. Подготовьте новый черновик.');
                $state=$c->state;$state['known_ids']=array_values(array_unique([...($state['known_ids']??[]),$p->id]));
                $request->attributes->set('catalog_user_instruction','Подготовь предложения характеристик');
                $request->attributes->set('catalog_specification_draft_context',['product_id'=>$p->id,'conversation_id'=>$c->id,'draft_token'=>$draft,'draft_hash'=>hash('sha256',$old['draft']),'contexts'=>$facts['verified_context']??[]]);
                $card=app(CatalogSpecificationTools::class)->execute(['product_id'=>$p->id],$state,[$draft=>$old]);
                $answer=empty($card['rows'])?'Пригодных характеристик не найдено. Предоставьте дополнительные исходные материалы. Товар не изменён.':($card['kind']==='specification_proposal'?'Предложения характеристик по исходным материалам. Проверьте происхождение и выберите нужные строки. Товар не изменён.':'Нет пригодных исходных материалов для предложений характеристик. Товар не изменён.');
                $turn=\App\Admin\Ai\CatalogChat::answered(['user'=>'Создать характеристики для черновика товара №'.$p->id,'answer'=>$answer,'cards'=>[$card],'attachments'=>[],'api_usage'=>CatalogApiUsage::snapshot(),
                    'messages'=>[['role'=>'user','content'=>'Подготовь характеристики товара №'.$p->id],['role'=>'assistant','content'=>$answer.' '.json_encode($card,JSON_UNESCAPED_UNICODE)]]]);
                $history=$c->history;$history[]=\App\Admin\Ai\CatalogChat::visible(['turns'=>[$turn]])[0];$state['turns']=array_slice([...($state['turns']??[]),$turn],-6);
                $c->update(['history'=>$history,'state'=>$state]);return response()->json(['card'=>$card,'conversation_id'=>$c->id]);
            });
            $success=true;return $response;
        } catch(\App\Admin\Descriptions\DescriptionProviderException $error){
            return response()->json(['message'=>$error->getMessage()],422);
        } finally {CatalogApiUsage::end();\App\Admin\Ai\CatalogConversationActivity::finish($c->id,$success);$lock->release();@set_time_limit($previousLimit);}
    }
    public function show(string $proposal) {
        $r=CatalogSpecificationProposal::where('user_id',auth()->id())->findOrFail($proposal);$product=Product::findOrFail($r->product_id);Gate::authorize('update',$product);
        $parser=app(CatalogSpecificationSchema::class);$schema=$parser->forProduct($product);
        $legacy=($r->payload['validation_version']??null)!==\App\Admin\Ai\CatalogSpecificationContract::VERSION;
        $rows=array_map(function($row)use($product,$parser,$schema){
            $current=[];
            foreach($product->specifications??[] as $spec)if(in_array($spec['name'],$row['matched_names']??[],true)||(isset($row['key'])&&$parser->key($spec['name'],$schema)===$row['key']))$current[]=$spec['value'];
            $same=$current && !array_filter($current,fn($value)=>$parser->normalize($value,$parser->rule($row['name'],$schema),$row['name'])!==$row['value']);
            return [...$row,'name'=>$parser->rule($row['name'],$schema)['name'],'current_values'=>$current,'display_status'=>$row['status']==='source_conflict'?'source_conflict':($same?'unchanged':($current?'conflict':'add'))];
        },array_values(array_filter($r->payload['rows'],fn($row)=>!$parser->isCoreField($product,$row['name'],$row['value'])
            && !\App\Admin\Ai\CatalogSpecificationCandidates::nonSpecification($row['name'],$row['value'])
            && !\App\Admin\Ai\CatalogSpecificationCandidates::commercial($row['name'],$row['value']))));
        return response()->json(['id'=>$r->id,'product_id'=>$r->product_id,'version'=>$r->version,'revision'=>$r->payload['revision']??0,'rows'=>$rows,
            'stale'=>$legacy||!hash_equals($r->version,app(CatalogSpecificationTools::class)->version($product)),
            'outcome'=>$r->payload['outcome']??null,'summary'=>$legacy?'Этот список создан по прежним правилам. Служебные примечания скрыты; подготовьте характеристики заново.':($r->payload['summary']??null),
            'rejected'=>$r->payload['rejected']??[],'origin'=>$r->payload['origin']??null,'applied_at'=>$r->applied_at,'expires_at'=>$r->expires_at]);
    }
    public function addManual(Request $request,string $proposal) {
        $data=$request->validate(['version'=>['required','string','size:64'],'revision'=>['required','integer','min:0'],
            'name'=>['required','string','max:100'],'value'=>['required','string','max:200'],'unit'=>['nullable','string','max:20']]);
        DB::transaction(function()use($proposal,$data){
            $r=CatalogSpecificationProposal::where('user_id',auth()->id())->lockForUpdate()->findOrFail($proposal);
            $p=Product::whereKey($r->product_id)->lockForUpdate()->firstOrFail();Gate::authorize('update',$p);
            abort_if($r->applied_at || $r->expires_at->isPast() || $data['revision']!==($r->payload['revision']??0) || !hash_equals($r->version,$data['version']) || !hash_equals($r->version,app(CatalogSpecificationTools::class)->version($p)),409,'Предложение изменилось. Обновите его перед добавлением поля.');
            $parser=app(CatalogSpecificationSchema::class);$schema=$parser->forProduct($p);$name=trim($data['name']);$value=trim($data['value']);$unit=trim($data['unit']??'');
            abort_if($parser->isCoreField($p,$name,$value)||\App\Admin\Ai\CatalogSpecificationCandidates::commercial($name,$value),422,'Укажите дополнительную характеристику товара.');
            abort_if($unit!=='' && (!preg_match('/^[\pL%°\/·0-9²³]+$/u',$unit)||!preg_match('/^-?\d+(?:[.,]\d+)?$/u',$value)),422,'Единица указывается отдельно только для числового значения.');
            $rule=$parser->rule($name,$schema);$key=$parser->key($name,$schema);$normalized=$parser->normalize($value.($unit!==''?' '.$unit:''),$rule,$name);
            abort_if($normalized===null,422,'Значение или единица не подходят этому полю. Проверьте тип, единицу и допустимое значение.');
            $payload=$r->payload;abort_if(count($payload['rows'])>=40,422,'В предложении уже 40 строк.');
            abort_if(collect($payload['rows'])->contains('key',$key),422,'Такое поле уже есть в предложении. Выберите существующую строку или её вариант.');
            $sources=[...app(CatalogKnowledge::class)->sources($p),...app(\App\Admin\Ai\CatalogSpecificationCandidates::class)->current($p,$payload)];
            foreach($payload['rows'] as $row)abort_unless(app(\App\Admin\Ai\CatalogSpecificationModel::class)->validSeal($p,$sources,$row),409,'Исходные материалы изменились. Подготовьте предложение заново.');
            $matched=[];$current=[];foreach($p->specifications??[] as $spec)if($parser->key($spec['name'],$schema)===$key){$matched[]=$spec['name'];$current[]=$spec['value'];}
            $same=$current&&!array_filter($current,fn($v)=>$parser->normalize($v,$rule,$name)!==$normalized);
            $normalizedUnit=preg_match('/^-?\d+(?:[.,]\d+)?\s+(.+)$/u',$normalized,$unitMatch)?$unitMatch[1]:($rule['unit']??null);
            $row=['id'=>(string)\Illuminate\Support\Str::uuid(),'key'=>$key,'name'=>$rule['name'],'value'=>$normalized,'unit'=>$normalizedUnit,'type'=>$rule['type'],
                'status'=>$same?'unchanged':($current?'conflict':'add'),'matched_names'=>$matched,'current_values'=>$current,'evidence'=>[],
                'verification'=>'unverified','requires_manual_acceptance'=>true,'method'=>'manual','scope'=>'product','created_by'=>auth()->id()];
            $payload['rows'][]=app(\App\Admin\Ai\CatalogSpecificationModel::class)->seal($p,$sources,$row);$payload['revision']=($payload['revision']??0)+1;$r->update(['payload'=>$payload]);
        });
        return $this->show($proposal);
    }
    public function apply(Request $request,string $proposal) {
        $data=$request->validate(['version'=>['required','string','size:64'],'revision'=>['sometimes','integer','min:0'],'selections'=>['required','array','min:1','max:40'],
            'selections.*'=>['array:id,action,manual_acceptance'],'selections.*.id'=>['required','string','distinct'],'selections.*.action'=>['required','in:add,replace,resolve'],
            'selections.*.manual_acceptance'=>['sometimes','boolean']]);
        return DB::transaction(function()use($proposal,$data){
            $r=CatalogSpecificationProposal::where('user_id',auth()->id())->lockForUpdate()->findOrFail($proposal);
            $p=Product::whereKey($r->product_id)->lockForUpdate()->firstOrFail();Gate::authorize('update',$p);
            abort_if($r->applied_at,409,'Предложение уже применено.');
            abort_if(($data['revision']??0)!==($r->payload['revision']??0),409,'Список характеристик изменился. Обновите предложение и проверьте выбор.');
            abort_if($r->expires_at->isPast() || !hash_equals($r->version,$data['version']) || !hash_equals($r->version,app(CatalogSpecificationTools::class)->version($p)),409,'Карточка, схема или срок предложения изменились. Подготовьте новое предложение.');
            $parser=app(CatalogSpecificationSchema::class);$schema=$parser->forProduct($p);
            $sources=collect([...app(CatalogKnowledge::class)->sources($p),...app(\App\Admin\Ai\CatalogSpecificationCandidates::class)->current($p,$r->payload)])->keyBy('knowledge_id');
            $rows=collect($r->payload['rows'])->keyBy('id');$specs=$p->specifications??[];$applied=[];$selectedKeys=[];
            foreach($data['selections'] as $selection){
                $row=$rows->get($selection['id']);
                abort_if($row && $parser->isCoreField($p,$row['name'],$row['value']),422,'Это основное поле карточки, а не дополнительная характеристика. Подготовьте новое предложение.');
                abort_unless($row && app(\App\Admin\Ai\CatalogSpecificationModel::class)->validSeal($p,$sources->all(),$row),409,'Предложение или подтверждающие источники изменились. Подготовьте новое предложение.');
                abort_if(app(\App\Admin\Ai\CatalogSpecificationContract::class)->rejection($p,$row,$sources->all()),422,'Строка не прошла проверку исходных материалов. Подготовьте новое предложение.');
                $manual=($row['requires_manual_acceptance']??false)||$row['status']==='source_conflict';
                abort_if($manual && !($selection['manual_acceptance']??false),422,'Подтвердите ручной выбор непроверенного или конфликтующего значения.');
                abort_unless(($row['status']==='add' && $selection['action']==='add') || ($row['status']==='conflict' && $selection['action']==='replace') || ($row['status']==='source_conflict' && $selection['action']==='resolve'),422,'Эту строку нельзя применить выбранным действием.');
                abort_if(isset($selectedKeys[$row['key']]),422,'Выберите только одно значение одной характеристики.');$selectedKeys[$row['key']]=true;
                foreach($row['evidence'] as $proof){
                    $s=$sources->get($proof['source_id']);
                    abort_unless($s && str_contains($s['text'],$proof['quote']),409,'Источник изменился или устарел. Подготовьте новое предложение.');
                }
                // The signature binds reviewed content, all source texts, product state and evidence rules.
                // Translation-only changes do not re-interpret a previously reviewed candidate.
                if(in_array($selection['action'],['replace','resolve'],true))$specs=array_values(array_filter($specs,fn($s)=>!in_array($s['name'],$row['matched_names']??[],true)&&$parser->key($s['name'],$schema)!==$row['key']));
                $specs[]=['name'=>$row['name'],'value'=>$row['value']];
                // Approval is an editorial act, never independent verification of the value.
                $applied[]=[...$row,'fact_id'=>hash('sha256',$p->id.'|'.$row['key']),
                    'fact_revision'=>$r->id.':'.($r->payload['revision']??0),'acceptance'=>'manual',
                    'accepted_by'=>auth()->id(),'accepted_at'=>now()->toIso8601String()];
            }
            abort_if(count($specs)>100 || mb_strlen(json_encode($specs,JSON_UNESCAPED_UNICODE))>18000,422,'Превышен объём характеристик карточки.');
            $p->update(['specifications'=>$specs]);
            \App\Admin\CatalogHistory::record($p->id,'specifications_proposal_applied',[],['proposal_id'=>$r->id,'rows'=>$applied], collect($applied)->contains('acceptance','manual')?'assistant_manual_review':'assistant_verified_sources');
            $r->update(['applied_at'=>now(),'payload'=>[...$r->payload,'applied_ids'=>array_column($applied,'id')]]);
            return response()->json(['applied'=>true,'product_id'=>$p->id,'applied_count'=>count($applied)]);
        });
    }
}
