<?php

namespace App\Admin\Ai;

use App\Admin\Descriptions\DescriptionGenerator;
use App\Admin\Search\CatalogProductFinder;
use App\Models\Product;
use Illuminate\Support\Facades\{Gate,Validator};

final class CatalogChatTools
{
    public static function definitions(): array { return CatalogCapabilities::definitions(); }

    public static function baseDefinitions(): array
    {
        $tool=fn($name,$description,$properties,$required=[])=>['type'=>'function','function'=>['name'=>$name,'description'=>$description,
            'parameters'=>['type'=>'object','properties'=>$properties,'required'=>$required,'additionalProperties'=>false]]];
        return [
            $tool('answer_import_questions','Передать последнее сообщение пользователя как ответ на вопросы по прайсу. Используй только для активного файла со status=mapping и mapping_report. ИИ сам сопоставит колонки и вернёт отчёт или вопросы; каталог не изменяется.',[
                'import_id'=>['type'=>'string'],
            ],['import_id']),
            $tool('set_import_brand','Ограничить текущий импорт одним брендом по просьбе пользователя. Только выбор и сброс предпросмотра, без применения. Используй active_id из import_context. Если active_id отсутствует при нескольких файлах — уточни файл. Во время разбора ограничение сохраняется до получения брендов.',[
                'import_id'=>['type'=>'string'],'brand'=>['type'=>'string','maxLength'=>255],
            ],['import_id','brand']),
            ...CatalogCommerceTools::definitions(),
            ...CatalogSpecificationTools::definitions(),
            $tool('revise_description','Переработать текущий черновик по последнему сообщению пользователя. Используй точные token/version из доступного черновика. check_facts=true при новых фактических требованиях, false при стиле, сокращении, тоне и структуре.',[
                'product_id'=>['type'=>'integer'],'draft_token'=>['type'=>'string'],'version'=>['type'=>'string'],'check_facts'=>['type'=>'boolean'],
            ],['product_id','draft_token','version','check_facts']),
            $tool('search_products','Найти реальные товары. Для товаров без собственного описания установи without_description=true. Возвращает упорядоченный список с ID. query — буквальные фрагменты названия/артикула/бренда, например «клавиатур», не естественная фраза. По умолчанию 5 товаров; следующие порции загружает кнопка без нового вызова поиска.',[
                'query'=>['type'=>'string','maxLength'=>100],'without_description'=>['type'=>'boolean'],'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>5]]),
            $tool('search_product_sources','Найти официальные источники по бренду и точному артикулу выбранного товара. Один основной и при необходимости один резервный поиск с чтением страниц. При отсутствии ключа честно сообщает об этом.',['product_id'=>['type'=>'integer']],['product_id']),
            $tool('read_product','Прочитать карточку товара по ID из ранее показанного списка. Ничего не меняет.',['product_id'=>['type'=>'integer']],['product_id']),
            $tool('prepare_description','Подготовить черновик описания выбранного товара по реальным данным. Только по явной просьбе пользователя. Не сохраняет товар. Для «второго» используй ID второго товара предыдущего списка.', ['product_id'=>['type'=>'integer'],'source_facts'=>['type'=>'array','maxItems'=>5,'items'=>['type'=>'object','properties'=>['name'=>['type'=>'string','maxLength'=>80],'value'=>['type'=>'string','maxLength'=>255],'source_id'=>['type'=>'string'],'quote'=>['type'=>'string','maxLength'=>600]],'required'=>['name','value','source_id','quote'],'additionalProperties'=>false]]],['product_id']),
        ];
    }

    public function execute(string $name,array $args,array &$state,array &$drafts):array
    {
        if($name==='prepare_description')CatalogDescriptionDiagnostics::begin();
        try {
            $result=$this->dispatch($name,$args,$state,$drafts);
            $action=['action'=>$name,'product_id'=>$args['product_id']??null,'result'=>$result['kind']??null,
                'status'=>$result['status']??null,'usage'=>$result['usage']??null,'counts'=>$result['counts']??null,'reused'=>$result['reused']??false];
            if($name==='search_product_sources')$state['research_results'][$args['product_id']]=array_intersect_key($result,array_flip(['status','counts','usage','diagnostics','evidence_summary']));
            return $result;
        } catch(\Throwable $e){$action=['action'=>$name,'product_id'=>$args['product_id']??null,'result'=>'error','error_type'=>get_class($e)];if($e instanceof \App\Admin\Descriptions\DescriptionProviderException)$action['reason']=$e->getMessage();throw $e;}
        finally {
            if($name==='prepare_description'){
                $id=(int)($args['product_id']??0);unset($state['description_diagnostics'][$id]);
                $state['description_diagnostics'][$id]=CatalogDescriptionDiagnostics::finish($id,$state,$result??(($action['result']??null)==='error'?['kind'=>'error']:null));
                $state['description_diagnostics']=array_slice($state['description_diagnostics'],-10,null,true);
            }
            if(isset($action)){$state['server_actions'][]=$action;$state['server_actions']=array_slice($state['server_actions'],-30);}
        }
    }

    private function dispatch(string $name,array $args,array &$state,array &$drafts):array
    {
        CatalogExecution::checkpoint();
        Gate::authorize('viewAny',Product::class);
        abort_unless(auth()->user()?->is_admin,403);
        if($name==='list_capabilities') return ['kind'=>'report','capabilities'=>CatalogCapabilities::available(),'note'=>implode("\n",array_map(fn($r)=>$r['label'].': '.implode(' ',$r['limitations']).' '.$r['route'],CatalogCapabilities::available()))];
        if($name==='capability_limit') return CatalogCapabilities::limitation((string)($args['module']??''),(string)($args['request']??''));
        if($name==='answer_import_questions'){
            $v=Validator::make($args,['import_id'=>'required|uuid'])->validate();
            $context=app(\App\Admin\CatalogImportOperations::class)->context($state['conversation_id']??'', $state['active_import_id']??null);
            if(($context['active_id']??null)!==$v['import_id'])throw new \InvalidArgumentException('Сначала выберите активный файл.');
            $data=app(CatalogExcelMapping::class)->clarify($state['conversation_id'],$v['import_id'],(string)request()->attributes->get('catalog_user_instruction',''));
            return ['kind'=>'import_mapping','report'=>$data['mapping_report']??null,'ready_for_preview'=>!isset($data['inspection'])];
        }
        if($name==='set_import_brand'){
            $v=Validator::make($args,['import_id'=>'required|uuid','brand'=>'required|string|max:255'])->validate();
            $context=app(\App\Admin\CatalogImportOperations::class)->context($state['conversation_id']??'', $state['active_import_id']??null);
            if(($context['active_id']??null)!==$v['import_id'])throw new \InvalidArgumentException('Выберите активный файл. Нельзя менять другой импорт.');
            $answer=app(\App\Admin\CatalogImportOperations::class)->refineBrand($state['conversation_id'],$v['brand'],$v['import_id']);
            return ['kind'=>'import_selection','answer'=>$answer,'import_context'=>app(\App\Admin\CatalogImportOperations::class)->context($state['conversation_id'],$v['import_id'])];
        }
        if($name==='prepare_web_photos'){
            return ['kind'=>'report','note'=>'Работа с фотографиями в чате временно скрыта. Добавляйте фотографии в разделе «Прайсы»: /admin/catalog-prices.'];
        }
        if($name==='prepare_specifications')return app(CatalogSpecificationTools::class)->execute($args,$state,$drafts);
        if($name==='revise_description')return app(CatalogDraftRevision::class)->execute($args,$state,$drafts);
        if(in_array($name,CatalogCommerceTools::NAMES,true)) return app(CatalogCommerceTools::class)->execute($name,$args,$state);
        if($name==='search_products') {
            try { $data=app(\App\Admin\Search\CatalogProductQuery::class)->normalize($args); }
            catch(\Illuminate\Validation\ValidationException $e) { return [...CatalogCapabilities::limitation('products','Неподдерживаемые или некорректные фильтры'),'errors'=>$e->errors()]; }
            $data['limit']=min(5,$data['limit']);
            return app(CatalogChatProductSearch::class)->start($data,$state);
        }
        if(!in_array($name,['read_product','prepare_description','search_product_sources'],true)) throw new \InvalidArgumentException('Недоступный инструмент.');
        $rules=['args'=>[$name==='prepare_description'?'array:product_id,source_facts':'array:product_id'],'args.product_id'=>['required','integer','min:1']];
        if($name==='prepare_description') $rules += ['args.source_facts'=>['sometimes','array','max:5'],'args.source_facts.*'=>['array:name,value,source_id,quote'],'args.source_facts.*.name'=>['required','string','max:80'],'args.source_facts.*.value'=>['required','string','max:255'],'args.source_facts.*.source_id'=>['required','string','max:32'],'args.source_facts.*.quote'=>['required','string','max:600']];
        $data=Validator::make(['args'=>$args],$rules)->validate()['args'];
        if(!in_array((int)$data['product_id'],$state['known_ids']??[],true)) throw new \InvalidArgumentException('Сначала найдите товар, затем выберите его из результата.');
        $product=Product::findOrFail($data['product_id']);Gate::authorize('view',$product);
        if($name==='search_product_sources') return app(CatalogResearch::class)->search($product,$state);
        $specs=$product->specifications??[];
        $facts=['name'=>(string)$product->name,'brand'=>(string)($product->brand??''),'specifications'=>$specs];
        if($name==='read_product') return ['kind'=>'product','product'=>$this->card($product),'specifications'=>array_slice($specs,0,30),'description'=>mb_substr((string)$product->description,0,3000),'limited'=>count($specs)>30];
        Gate::authorize('update',$product);
        // Validate local input before knowledge loading, discovery, or paid requests.
        Validator::make($facts,['name'=>['required','string','max:255'],'brand'=>['nullable','string','max:255'],'specifications'=>['array','max:100'],
            'specifications.*'=>['array:name,value'],'specifications.*.name'=>['required','string','max:255'],'specifications.*.value'=>['required','string','max:2000']])->validate();
        if(mb_strlen(json_encode($facts,JSON_UNESCAPED_UNICODE))>18000) throw new \InvalidArgumentException('Слишком много характеристик. Подготовьте описание в карточке товара.');
        app(CatalogKnowledge::class)->validateState($product,$state,$drafts);
        $recovery=app(CatalogDescriptionRecovery::class);
        if((!$specs || request()->attributes->get('catalog_description_refresh_sources')) && $recovery->shouldSearch($product,$state)){
            $deadline=request()->attributes->get('catalog_ai_deadline');
            // Research must leave time for the requested description, not consume
            // the whole turn merely gathering more candidate links.
            if(is_numeric($deadline))request()->attributes->set('catalog_ai_deadline',(float)$deadline-25);
            try {$research=CatalogDescriptionDiagnostics::measure('research',function()use($product,&$state,&$drafts){return $this->execute('search_product_sources',['product_id'=>$product->id],$state,$drafts);});}
            catch(\App\Admin\Descriptions\DescriptionProviderException $error){
                $research=['kind'=>'sources','status'=>'candidates','sources'=>[],
                    'counts'=>['read_pages'=>0,'confirmed_sources'=>0,'usable_sources'=>0],
                    'diagnostics'=>[['stage'=>'search','message'=>$error->getMessage()]],'note'=>$error->getMessage()];
            } finally {if($deadline!==null)request()->attributes->set('catalog_ai_deadline',$deadline);}
            $state['research_results'][$product->id]=array_intersect_key($research,array_flip(['status','counts','usage','diagnostics','evidence_summary']));
            request()->attributes->set('catalog_auto_research',$research);
            app(CatalogKnowledge::class)->validateState($product,$state,$drafts);
        }
        $evidence=app(CatalogResearch::class)->facts($data['source_facts']??[],$product->id,$state);
        $evidence['contexts']=$evidence['contexts']??[];
        $evidence['unverified']=[];
        if(empty($data['source_facts'])) {
            foreach($state['research_sources']??[] as $source) {
                if($source['product_id']!==$product->id || !in_array($source['scope']??null,['model_common','exact_product'],true))continue;
                if(!($source['identity_only']??false))$evidence['contexts'][]=['scope'=>$source['scope'],'official'=>$source['official']??true,'excerpt'=>$source['text'],'url'=>$source['url']];
                foreach($source['description_contexts']??[] as $context)$evidence['contexts'][]=$context;
                $evidence['sources'][]=['url'=>$source['url'],'title'=>$source['title'],'quote'=>mb_substr($source['text'],0,600),'identity_sources'=>$source['identity_sources']??[],...array_intersect_key($source,array_flip(['search_provider','search_providers']))];
            }
            foreach([$state['research_candidates']??[],$state['research_family_candidates']??[],$state['research_model_candidates']??[]] as $bucket) {
                foreach($bucket as $source) {
                    if(($source['product_id']??null)!==$product->id || trim((string)($source['text']??$source['excerpt']??''))==='')continue;
                    if(!empty($source['fetched_at'])){
                        try {if(\Illuminate\Support\Carbon::parse($source['fetched_at'])->lt(now()->subHours(6)))continue;}
                        catch(\Throwable){continue;}
                    }
                    $excerpt=mb_substr((string)($source['text']??$source['excerpt']),0,3000);
                    if(($source['identity_only']??false) || trim($excerpt)===trim((string)($source['title']??'')))continue;
                    $url=(string)($source['url']??'');
                    if(in_array($url,array_column($evidence['contexts'],'url'),true))continue;
                    $evidence['unverified'][]=['scope'=>$source['scope']??'candidate','official'=>(bool)($source['official']??false),'excerpt'=>$excerpt,'url'=>$url];
                    $evidence['sources'][]=['url'=>$url,'title'=>$source['title']??$url,'quote'=>mb_substr($excerpt,0,600),'verification'=>'unverified',...array_intersect_key($source,array_flip(['search_provider','search_providers']))];
                }
            }
        }
        // Match and sanitize supplier material before deciding whether generation is possible.
        // The generator loads it again server-side; it remains unverified context.
        $supplierReader=app(CatalogSupplierContext::class);
        $supplierContext=$supplierReader->forGeneration($supplierReader->forProduct($product));
        $limited=!$specs && !$evidence['facts'] && empty($evidence['contexts']) && empty($evidence['unverified']) && !$supplierContext;
        $summary=$limited?CatalogDescriptionDiagnostics::measure('blocked_search_fallback',function()use($product,&$state){return app(CatalogGenerativeFallback::class)->recover($product,$state);}):null;
        if($summary){$limited=false;$evidence['sources']=array_map(fn($s)=>[...$s,'quote'=>'Источник, указанный генеративным поиском Яндекса.','retrieval'=>'yandex_generative_summary'],$summary['sources']);}
        $fallback=$limited?$recovery->identityDraft($product):null;
        if($limited && !$fallback)return ['kind'=>'insufficient_data','product'=>$this->card($product),...$recovery->missing($product,$state)];
        $generationFacts=$facts;
        $generationFacts['specifications']=[...$specs,...$evidence['facts']];
        $generationFacts['identity']=['sku'=>(string)($product->sku??''),'category'=>(string)($product->category??'')];
        if(!empty($evidence['contexts'])) $generationFacts['verified_context']=$evidence['contexts'];
        if(!empty($evidence['unverified'])) $generationFacts['unverified_context']=$evidence['unverified'];
        if($summary)$generationFacts['search_summary']=$summary;
        $generationFacts['user_instruction']=(string)request()->attributes->get('catalog_user_instruction','');
        request()->attributes->set('catalog_product_id',$product->id);
        request()->attributes->remove('catalog_last_knowledge_generation');
        request()->attributes->remove('catalog_description_cache_hit');
        $result=$fallback??CatalogDescriptionDiagnostics::measure('generation',fn()=>app(DescriptionGenerator::class)->generate($generationFacts));
        if($result->status!=='ready') return ['kind'=>'insufficient_data','product'=>$this->card($product),'missing'=>$result->missing];
        $notice=$result->notice;
        if($limited)$notice.=' '.implode(' ',$recovery->missing($product,$state)['missing']);
        if($summary)$notice.=' '.CatalogGenerativeFallback::NOTICE;
        elseif(!empty($evidence['unverified']) && empty($evidence['contexts']))$notice.=' Черновик опирается на непроверенные источники; проверьте выделенные фрагменты.';
        elseif(isset($state['manufacturer_checks'][$product->id]) && $state['manufacturer_checks'][$product->id]['status']!=='description_read')$notice.=' Полное описание производителя недоступно; часть сведений может быть непроверенной. Требуется редакторская проверка.';
        $token=(string)\Illuminate\Support\Str::uuid();
        $drafts[$token]=['product_id'=>$product->id,'facts'=>$facts,'generation_facts'=>$generationFacts,'sources'=>$evidence['sources'],'draft'=>$result->draft,'mode'=>$result->mode,'notice'=>$notice,'assessment'=>$result->assessment,'confidence'=>$result->confidence,'uncertain'=>$result->uncertain,'revision_instructions'=>[(string)request()->attributes->get('catalog_user_instruction','')]];
        $drafts=array_slice($drafts,-10,null,true);
        if($generationId=request()->attributes->get('catalog_last_knowledge_generation'))$drafts[$token]['knowledge_generation_id']=$generationId;
        $state['active_draft_token']=$token;
        return ['kind'=>'draft','product'=>$this->card($product),'draft'=>$result->draft,'notice'=>$notice,'assessment'=>$result->assessment,'confidence'=>$result->confidence,'uncertain'=>$result->uncertain,'sources'=>$evidence['sources'],'reused'=>(bool)request()->attributes->get('catalog_description_cache_hit'),'url'=>'/admin/products/'.$product->id.'/edit?description_draft='.$token];
    }

    public function card(Product $p):array
    {
        return ['id'=>$p->id,'name'=>$p->name,'url'=>'/admin/products/'.$p->id.'/edit','brand'=>$p->brand,'sku'=>$p->sku,
            'price'=>$p->price,'currency'=>$p->currency,'availability'=>$p->availability,'stock_free'=>$p->stock_free,'stock_transit'=>$p->stock_transit,'has_description'=>\App\Admin\Search\CatalogText::normalize($p->description)!==''];
    }
}
