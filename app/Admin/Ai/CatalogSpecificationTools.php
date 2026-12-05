<?php
namespace App\Admin\Ai;
use App\Models\{Product,CatalogSpecificationProposal};
use Illuminate\Support\Facades\{Gate,Validator};

final class CatalogSpecificationTools {
    public static function definitions():array {return [['type'=>'function','function'=>[
        'name'=>'prepare_specifications','description'=>'Предложить дополнение структурированных характеристик выбранного товара из сохранённых материалов с явным разделением подтверждённых сведений и неподтверждённых кандидатов для ручного принятия. Только по явной просьбе пользователя дополнить характеристики. Описание не является доказательством. Не сохраняет товар. Возвращает предложения, конфликты и причины пропусков; применение выполняет пользователь отдельной кнопкой.',
        'parameters'=>['type'=>'object','properties'=>['product_id'=>['type'=>'integer']],'required'=>['product_id'],'additionalProperties'=>false],
    ]]];}
    public function version(Product $p):string {return hash('sha256',json_encode([CatalogSpecificationContract::VERSION,app(CatalogKnowledge::class)->identity($p),$p->catalog_category_id,$p->category,$p->specifications,config('catalog-specifications.evidence_version'),config('catalog-specifications.attributes'),config('catalog-specifications.synonyms')],JSON_UNESCAPED_UNICODE));}
    public function execute(array $args,array &$state,array $drafts):array {
        $data=Validator::make($args,['product_id'=>['required','integer','min:1']])->validate();
        if(!in_array($data['product_id'],$state['known_ids']??[],true))throw new \InvalidArgumentException('Сначала выберите товар из каталога.');
        $intent=(string)request()->attributes->get('catalog_user_instruction','');
        if(!preg_match('/характеристик|спецификац|specification|габарит|usb|формат.*плат/iu',$intent) || !preg_match('/доп\.|допол|предлож|подгот|заполн|добав|собер|состав|сформ|напиш|созда|сдела|prepare|suggest/iu',$intent))throw new \InvalidArgumentException('Нужна явная просьба подготовить или дополнить характеристики товара.');
        $p=Product::findOrFail($data['product_id']);Gate::authorize('update',$p);
        $knowledge=app(CatalogKnowledge::class);$knowledge->linkHistorical($p,$state,$drafts);
        $knowledge->remember($p,$state,['sources'=>array_values(array_map(fn($s)=>['url'=>$s['url'],'title'=>$s['title'],'read_status'=>'read','fetched_at'=>$s['fetched_at']??null],$state['research_sources']??[]))]);
        $registrySources=$knowledge->sources($p);
        $sources=array_filter($registrySources,fn($s)=>!($s['identity_only']??false));
        $origin=request()->attributes->get('catalog_specification_draft_context');
        if($origin){
            if($origin['product_id']!==$p->id)throw new \InvalidArgumentException('Черновик относится к другому товару.');
            $sources=array_filter($sources,function($s)use($origin){foreach($origin['contexts'] as $context)if(($context['url']??null)===$s['url'] && !empty($context['excerpt'])){
                if(str_contains($s['text'],$context['excerpt']))return true;
                $lines=array_filter(array_map('trim',preg_split('/\R/u',$s['text'])));
                if($lines && !array_filter($lines,fn($line)=>!str_contains($context['excerpt'],$line)))return true;
            }return false;});
        }
        $candidates=app(CatalogSpecificationCandidates::class);
        $candidateSources=$candidates->collect($p,$state,$drafts,$origin);
        $confirmedUrls=array_column($sources,'url');
        $candidateSources=array_filter($candidateSources,fn($s)=>!in_array($s['url'],$confirmedUrls,true));
        $allSources=[...$sources,...$candidateSources];
        $providerUnavailable=false;
        try {['rows'=>$rows,'rejected'=>$rejected]=$this->preparePreview($p,$allSources);}
        catch(\App\Admin\Descriptions\DescriptionProviderException $error){
            $providerUnavailable=true;
            ['rows'=>$rows,'rejected'=>$rejected]=$this->preview($p,$allSources);
            $rejected[]=['name'=>'Модельное извлечение недоступно; показаны явно указанные значения','reason'=>'provider_unavailable'];
        }
        // Every path passes the same contract; model omission is not an automatic veto.
        $fallback=$this->preview($p,$allSources);
        $contract=app(CatalogSpecificationContract::class);
        ['rows'=>$rows,'rejected'=>$rejected]=$contract->finalize($p,$contract->mergeReviewed($rows,$fallback['rows']),$allSources,$rejected);
        $outcome=$rows?'partial':'empty';
        $summary=$rows?'Извлечены кандидаты из сохранённых материалов. Полнота не гарантирована; проверьте цитаты и условия.':'Пригодных значений не найдено. Предоставьте дополнительные исходные материалы и подготовьте предложение заново.';
        if($providerUnavailable)$summary='Модельное извлечение недоступно. '.$summary;
        $rows=$candidates->decorate($rows,$allSources);
        $rows=array_map(fn($row)=>app(CatalogSpecificationModel::class)->seal($p,[...$registrySources,...$candidateSources],$row),$rows);
        $candidateOrigin=$origin?array_intersect_key($origin,array_flip(['conversation_id','draft_token','draft_hash'])):(isset($state['conversation_id'])?['conversation_id'=>$state['conversation_id']]:null);
        $proposal=CatalogSpecificationProposal::create(['product_id'=>$p->id,'user_id'=>auth()->id(),'version'=>$this->version($p),'payload'=>['outcome'=>$outcome,'summary'=>$summary,'validation_version'=>CatalogSpecificationContract::VERSION,'rows'=>$rows,'rejected'=>$rejected,'candidate_sources'=>$candidateSources,'candidate_origin'=>$candidateOrigin,'origin'=>$origin?array_intersect_key($origin,array_flip(['conversation_id','draft_token','draft_hash'])):null],'expires_at'=>now()->addDay()]);
        return ['kind'=>'specification_proposal','product'=>app(CatalogChatTools::class)->card($p),'proposal_id'=>$proposal->id,'version'=>$proposal->version,
            'outcome'=>$outcome,'summary'=>$summary,'rows'=>$rows,'rejected'=>$rejected,'url'=>'/admin/assistant/specification-proposals/'.$proposal->id,
            'note'=>$rows?'Проверьте значения и цитаты. Товар не изменён; применяются только явно выбранные строки.':'Однозначных значений не найдено. Нужны строки вида «характеристика: значение» или таблица. Товар не изменён.'];
    }
    /** Pure preview. Callers supply only registry-validated sources; no network or writes. */
    public function preview(Product $p,array $sources):array {
        $parser=app(CatalogSpecificationSchema::class);$schema=$parser->forProduct($p);
        $groups=[];$rejected=[];$rules=[];
        foreach($sources as $source)foreach(app(CatalogSpecificationCandidates::class)->lines($source['text'],$p) as $line){
            if(CatalogSpecificationCandidates::commercial($line['label'],$line['value'])||CatalogSpecificationCandidates::nonSpecification($line['label'],$line['value']))continue;
            if($parser->isCoreField($p,$line['label'],$line['value']))continue;
            $key=$parser->key($line['label'],$schema);
            $rules[$key]=$parser->rule($line['label'],$schema);
            $value=$parser->normalize($line['value'],$rules[$key],$line['label']);
            if($value===null){$rejected[]=['name'=>$line['label'],'reason'=>'ambiguous_or_invalid_value'];continue;}
            $groups[$key][$value][]=['source_id'=>$source['knowledge_id'],'url'=>$source['url'],'title'=>$source['title'],'quote'=>$line['quote'],'fetched_at'=>$source['fetched_at'],'original_name'=>$line['label'],'original_value'=>$line['value'],'condition'=>$line['condition']??null];
        }
        $rows=[];
        foreach($groups as $key=>$values){
            $current=[];$normalized=[];$matched=[];$name=$rules[$key]['name'];foreach($p->specifications??[] as $spec)if($parser->key($spec['name'],$schema)===$key){$matched[]=$spec['name'];$name=$parser->rule($spec['name'],$schema)['name'];$current[]=$spec['value'];$normalized[]=$parser->normalize($spec['value'],$rules[$key],$spec['name']);}
            foreach($values as $value=>$evidence){$value=(string)$value;$same=$current && !array_filter($normalized,fn($v)=>$v!==$value);
                $unit=preg_match('/^\d+(?:[.,]\d+)?\s*(DPI|IPS|G|Гц|МГц|ГГц|мм|см|г|кг|Вт|В|%|°C)$/u',$value,$m)?$m[1]:null;
                $rows[]=['id'=>substr(hash('sha256',$key.':'.$value),0,24),'key'=>$key,'name'=>$name,'value'=>$value,
                    'condition'=>$evidence[0]['condition']??null,'unit'=>$unit,'matched_names'=>$matched,
                    'status'=>count($values)>1?'source_conflict':($same?'unchanged':($current?'conflict':'add')),'current_values'=>$current,'evidence'=>$evidence];
            }
        }
        return app(CatalogSpecificationContract::class)->finalize($p,$rows,$sources,$rejected);
    }
    /** Model fallback reads existing sources only. Does not write products, proposals or conversations. */
    public function preparePreview(Product $p,array $sources):array {
        $det=$this->preview($p,$sources);$model=app(CatalogSpecificationModel::class);
        if(!$sources || !$model->enabled())return $det;
        $result=$model->extract($p,$sources,$det['rows']);$parser=app(CatalogSpecificationSchema::class);$schema=$parser->forProduct($p);$groups=[];
        foreach($result['candidates'] as $c){
            if($parser->isCoreField($p,$c['name'],$c['value'])||$parser->isCoreField($p,$c['original_name']??'',$c['original_value']??''))continue;
            $key=$parser->key($c['existing_names'][0]??$c['name'],$schema);
            $source=collect($sources)->firstWhere('knowledge_id',$c['source_id']);
            $groups[$key][$c['value']][]=['candidate'=>$c,'source'=>$source];
        }
        $rows=[];foreach($groups as $key=>$values)foreach($values as $value=>$items){
            $c=$items[0]['candidate'];$value=(string)$value;$current=[];$names=$c['existing_names'];
            foreach($p->specifications??[] as $spec)if(in_array($spec['name'],$names,true)||$parser->key($spec['name'],$schema)===$key){$names[]=$spec['name'];$current[]=$spec['value'];}
            $same=$current&&!array_filter($current,fn($v)=>app(CatalogSpecificationLocalization::class)->value($v,$c['name'])!==$value);
            $rows[]=['id'=>substr(hash('sha256',$key.':'.$value),0,24),'key'=>$key,'name'=>$c['name'],'value'=>$value,'unit'=>$c['unit']??null,
                'status'=>count($values)>1?'source_conflict':($same?'unchanged':($current?'conflict':'add')),'current_values'=>$current,'matched_names'=>array_values(array_unique($names)),
                'method'=>'model_reviewed','evidence'=>array_map(fn($item)=>['source_id'=>$item['source']['knowledge_id'],'url'=>$item['source']['url'],'title'=>$item['source']['title'],
                    'fetched_at'=>$item['source']['fetched_at'],'quote'=>$item['candidate']['quote'],'original_name'=>$item['candidate']['original_name'],'original_value'=>$item['candidate']['original_value']],$items)];
        }
        return ['rows'=>$rows,'rejected'=>array_slice($result['rejected'],0,10),'model_cached'=>$result['cached']];
    }
}
