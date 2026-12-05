<?php
namespace App\Admin\Ai;
use App\Models\Product;
use App\Admin\Descriptions\DescriptionProviderException;
final class CatalogResearch {
    public static function configured():bool {
        try {return (bool)array_filter(CatalogSearchPolicy::providers(),fn($p)=>CatalogSearchPolicy::configured($p));}
        catch(DescriptionProviderException){return false;}
    }
    public static function imagesConfigured():bool { return CatalogSearchPolicy::configured('yandex'); }
    private function post(string $path,array $body):array {
        return CatalogSearchPolicy::post($path,$body);
    }
    private static function configurationNotice():string {
        return 'Поиск не настроен: проверьте политику, ключи и идентификатор каталога Яндекса.';
    }
    public function searchImages(Product $product):array {
        // Image search remains on the existing Yandex path, independently of text policy.
        if(!CatalogSearchPolicy::configured('yandex'))throw new DescriptionProviderException('Поиск Яндекса не настроен: нужны ключ API и идентификатор каталога.');
        return app(CatalogYandexSearch::class)->post('search',['query'=>CatalogProductIdentity::query($product),'max_results'=>20,'include_images'=>true]);
    }
    private function safeUrl(string $url):bool {
        $p=parse_url($url);$host=strtolower($p['host']??'');
        return ($p['scheme']??'')==='https' && !isset($p['user']) && !isset($p['pass']) && (!isset($p['port'])||$p['port']===443) && strlen($url)<=2048
            && str_contains($host,'.') && !filter_var($host,FILTER_VALIDATE_IP) && !preg_match('/(?:^|\.)(?:localhost|local|internal|test|invalid)$/i',$host);
    }
    private function evidenceText(string $full,int $start,string $sku):string {
        // Sidebars can contain thousands of standalone links before the actual
        // product prose. Remove those navigation lines before the text budget.
        $full=preg_replace('/^[\t ]*!?\[[^\]\r\n]*\]\([^\r\n)]*\)[\t ]*$/mu','',$full);
        $full=preg_replace('/\n{3,}/u',"\n\n",$full);
        if(preg_match(CatalogIdentity::pattern($sku),$full,$match,PREG_OFFSET_CAPTURE))$start=mb_strlen(substr($full,0,$match[0][1]));
        // A datasheet often puts the ordering code after its description/specs.
        // Keep the complete short single-model document instead of its last 200 characters.
        $section=mb_strlen($full)<=12000 && !CatalogIdentity::hasOtherVariants($sku,$full)
            ?$full:mb_substr($full,max(0,$start-200),20000);
        $section=preg_split('/Often Bought Together|RELATED\s*PRODUCTS|Customers also|С этим товаром|Рекомендуем также|Related Articles|Reset product comparison|Вышеприведенная информация/iu',$section)[0];
        // Preserve adjacency: splitting labels, values and tables destroys their meaning.
        $lines=[];$excludedLevel=null;
        foreach(preg_split('/\R/u',$section) as $line){
            $line=trim($line);
            $heading=preg_match('/^(#{1,6})\s+/u',$line,$level)?strlen($level[1]):null;
            if($excludedLevel!==null){if($heading===null||$heading>$excludedLevel)continue;$excludedLevel=null;}
            if(preg_match('/^#{1,6}\s*(?:Отзывы|Отзывы покупателей|Reviews|Customer Reviews|Customer Questions|Галерея|Gallery)\s*(?:\(\d+\)|\d+)?\s*$/iu',$line)){$excludedLevel=$heading;continue;}
            if(preg_match('/^\s*(?:[-*+]\s*)?\[.*\]\([^)]*\)\s*$/u',$line)||str_contains($line,'!['))continue;
            if(str_starts_with($line,'{')||str_contains($line,'{{')||str_contains($line,'}}'))continue;
            if(preg_match('/cookie|privacy|copyright|sign in|subscribe|sponsor|discord|промокод|push.уведомлен|корзин|доставк|скидк|гаранти|нажмите|QR.код|©/iu',$line))continue;
            $line=preg_replace('/\[([^\]]+)\]\([^)]*\)/u','$1',$line);
            if(mb_strlen($line)>1000)continue;
            $lines[]=$line;
        }
        $text=trim(preg_replace('/\n{3,}/u',"\n\n",implode("\n",$lines)));
        if(CatalogIdentity::hasOtherVariants($sku,$text)){
            $isolated=CatalogIdentity::isolate($sku,$text);
            if($isolated==='')return $sku;
            $text=$isolated;
        }
        $identityLine=null;
        foreach(preg_split('/\R/u',$text) as $line)if(CatalogIdentity::matches($sku,$line)&&mb_strlen($line)<=600){$identityLine=$line;break;}
        // Budget complete assertions before long prose, without detaching labels from values.
        if(mb_strlen($text)>6000){
            $schema=app(CatalogSpecificationSchema::class);$quotes=[];$size=0;
            foreach($schema->lines($text) as $row){
                $quote=$row['quote'];if(isset($quotes[$quote])||$size+mb_strlen($quote)>3800)continue;
                $quotes[$quote]=true;$size+=mb_strlen($quote)+1;
            }
            $prose=mb_substr($text,0,1800);$end=mb_strrpos($prose,"\n");if($end!==false)$prose=mb_substr($prose,0,$end);
            $text=$prose."\n".implode("\n",array_keys($quotes));
        }
        // Do not truncate an assertion or identifier in the middle of a line.
        if(mb_strlen($text)>6000){$text=mb_substr($text,0,6000);$last=mb_strrpos($text,"\n");if($last!==false)$text=mb_substr($text,0,$last);}
        if($identityLine!==null && !CatalogIdentity::matches($sku,$text)){
            $text=mb_substr($text,0,5999-mb_strlen($identityLine));$last=mb_strrpos($text,"\n");if($last!==false)$text=mb_substr($text,0,$last);
            $text.="\n".$identityLine;
        }
        return $text;
    }

    public function search(Product $product,array &$state,bool $fallback=false,bool $manufacturerOnly=false):array {
        CatalogResearchProgress::restore($product,$state);
        $previous=request()->attributes->get('catalog_ai_deadline');
        request()->attributes->set('catalog_ai_deadline',CatalogResearchBudget::deadline());
        try {
            if(!$fallback && !request()->attributes->get('catalog_description_refresh_sources') && CatalogResearchProgress::reusable($product,$state))
                return $this->finalize($product,$state,['kind'=>'sources','status'=>'candidates','sources'=>[], 'reused'=>true,'note'=>'Использованы ранее собранные материалы; новый поиск не выполнялся.']);
            return $this->searchWithinBudget($product,$state,$fallback,$manufacturerOnly);
        } finally {
            CatalogResearchProgress::remember($product,$state);
            if($previous===null)request()->attributes->remove('catalog_ai_deadline');
            else request()->attributes->set('catalog_ai_deadline',$previous);
        }
    }
    private function searchWithinBudget(Product $product,array &$state,bool $fallback=false,bool $manufacturerOnly=false):array {
        if(!$fallback)$state['research_access_blocks'][$product->id]=[];
        request()->attributes->set('catalog_description_research_attempted.'.$product->id,true);
        if($fallback || request()->attributes->get('catalog_description_refresh_sources') || !config('catalog-research.result_cache_enabled',true))return $this->runSearch($product,$state,$fallback,$manufacturerOnly);
        CatalogExecution::checkpoint();
        $knowledge=app(CatalogKnowledge::class);
        $supplier=app(CatalogSupplierContext::class)->forProduct($product);
        $state['supplier_materials'][$product->id]=$supplier;
        if($saved=$knowledge->reuse($product,$state))return $this->finalize($product,$state,$saved);
        $key='catalog-research:result:v1:'.hash('sha256',json_encode([
            $product->id,$knowledge->identity($product),$product->category,$supplier,
            config('catalog-knowledge.verifier_version'),config('catalog-research.official_domains'),
            config('catalog-research.adaptive'),config('catalog-research.manufacturer_check',true),
            CatalogSearchPolicy::fingerprint(),
        ]));
        $read=function()use($key,$product,&$state):?array {
            $cached=\Illuminate\Support\Facades\Cache::get($key);if(!$cached)return null;
            $entry=decrypt($cached);
            if(isset($entry['error']))throw new DescriptionProviderException($entry['error'].' Повтор поиска временно отложен на 20 секунд.');
            $result=$entry['result'];$result['reused']=true;
            foreach([...($result['sources']??[]),...($result['rejected_sources']??[])] as $candidate)
                if(($candidate['read_failure']['reason']??'')==='antibot')$state['research_access_blocks'][$product->id][]=['url'=>$candidate['url'],'title'=>$candidate['title'],...$candidate['read_failure']];
            foreach($result['usage']??[] as $metric=>$value)$result['usage'][$metric]=0;
            $result['note'].=' Использован результат недавней попытки; повторные запросы не отправлены. Новый поиск доступен через минуту.';
            $state['research_validation'][$product->id]=$entry['validation'];
            $state['research_results'][$product->id]=array_intersect_key($result,array_flip(['status','counts','usage','diagnostics','evidence_summary']));
            $state['research_attempts'][$product->id]=['status'=>$result['status']];
            return $result;
        };
        if($cached=$read())return $cached;
        $lock=\Illuminate\Support\Facades\Cache::lock($key.':lock',100);
        if(!$lock->get())throw new DescriptionProviderException('Поиск для этого товара уже выполняется. Дождитесь результата; повторные запросы не отправлены.');
        try {
            if($saved=$knowledge->reuse($product,$state))return $this->finalize($product,$state,$saved);
            if($cached=$read())return $cached;
            try {$result=$this->runSearch($product,$state,false,$manufacturerOnly);}
            catch(DescriptionProviderException $error){
                \Illuminate\Support\Facades\Cache::put($key,encrypt(['error'=>$error->getMessage()]),now()->addSeconds(20));
                throw $error;
            }
            if(($result['counts']['usable_sources']??0)===0)\Illuminate\Support\Facades\Cache::put($key,
                encrypt(['result'=>$result,'validation'=>$state['research_validation'][$product->id]??[]]),now()->addMinute());
            return $result;
        }finally{$lock->release();}
    }
    private function sparseEvidence(Product $product,array $sources):bool {
        $schema=app(CatalogSpecificationSchema::class);$rules=$schema->forProduct($product);$claims=[];
        foreach($sources as $source){
            if($source['identity_only']??false)continue;
            if($source['official']??false)return false;
            foreach(CatalogEvidenceConsensus::rows($source['text']) as $row){
                if($schema->isCoreField($product,$row['label'],$row['value']))continue;
                $value=$schema->normalize($row['value'],$schema->rule($row['label'],$rules),$row['label']);
                if($value!==null)$claims[$schema->key($row['label'],$rules).'|'.$value]=true;
            }
        }
        // This is a bounded discovery trigger, never a minimum length for a draft.
        return count($claims)<4;
    }
    private function runSearch(Product $product,array &$state,bool $fallback=false,bool $manufacturerOnly=false):array {
        if(config('catalog-research.mode','legacy')==='legacy')return $this->runProviderSearch($product,$state,$fallback,$manufacturerOnly);
        // Nested adaptive/manufacturer passes stay with the current provider and allowance.
        if(request()->attributes->has('catalog_search_provider'))return $this->runProviderSearch($product,$state,$fallback,$manufacturerOnly);
        $providers=CatalogSearchPolicy::providers();$attributes=request()->attributes;
        $keys=['catalog_search_provider','catalog_search_provider_deadline','catalog_search_request_limit',
            'catalog_search_preserve','catalog_search_identity_query','catalog_ai_deadline','catalog_read_deadline'];
        $previous=[];foreach($keys as $key)$previous[$key]=[$attributes->has($key),$attributes->get($key)];
        $deadline=CatalogResearchBudget::deadline();$result=['kind'=>'sources','status'=>'candidates','sources'=>[],'note'=>''];$attempts=[];
        try {
            $attributes->set('catalog_search_identity_query',trim($product->brand.' '.CatalogProductIdentity::primary($product)));
            foreach($providers as $index=>$provider){
                CatalogExecution::checkpoint();
                $remaining=$deadline-microtime(true);
                if($remaining<1){$attempts[]=['provider'=>$provider,'reason'=>'time_limit','search_requests'=>0];break;}
                if(!CatalogSearchPolicy::configured($provider)){$attempts[]=['provider'=>$provider,'reason'=>'not_configured'];continue;}
                $left=count($providers)-$index;
                $attributes->set('catalog_search_provider',$provider);
                $attributes->set('catalog_search_preserve',$index>0);
                $slice=microtime(true)+$remaining/$left;
                $attributes->set('catalog_search_provider_deadline',$slice);
                $attributes->set('catalog_ai_deadline',$slice);
                $attributes->set('catalog_read_deadline',min($slice,$previous['catalog_read_deadline'][0]?(float)$previous['catalog_read_deadline'][1]:INF));
                $used=(int)$attributes->get('catalog_research_search_requests',0);
                $max=max(1,(int)config('catalog-research.max_search_requests',3));
                $attributes->set('catalog_search_request_limit',$used+(int)ceil(max(0,$max-$used)/$left));
                $started=microtime(true);
                try {
                    $part=$this->runProviderSearch($product,$state,$fallback,$manufacturerOnly);
                    foreach(['sources','rejected_sources','diagnostics'] as $bucket)$result[$bucket]=[...($result[$bucket]??[]),...($part[$bucket]??[])];
                    foreach($part['usage']??[] as $metric=>$value)$result['usage'][$metric]=($result['usage'][$metric]??0)+($value??0);
                    $result['status']=$part['status'];$result['note']=$part['note'];
                    $accepted=app(CatalogEvidencePolicy::class)->admit($product,$state['research_sources']??[])['accepted'];
                    $usable=array_filter($accepted,fn($s)=>!($s['identity_only']??false));
                    $reason=$usable?'sufficient_evidence':(empty($part['sources'])&&empty($part['rejected_sources'])?'empty_results':'insufficient_evidence');
                    $attempts[]=['provider'=>$provider,'reason'=>$reason,'elapsed_ms'=>(int)round((microtime(true)-$started)*1000),'search_requests'=>(int)$attributes->get('catalog_research_search_requests',0)-$used];
                    if($usable||in_array($part['status'],['needs_identity','not_configured'],true))break;
                }catch(DescriptionProviderException $e){
                    $attempts[]=['provider'=>$provider,'reason'=>$e instanceof CatalogResearchLimit?$e->reason:'provider_error','code'=>$e->getCode(),'elapsed_ms'=>(int)round((microtime(true)-$started)*1000),'search_requests'=>(int)$attributes->get('catalog_research_search_requests',0)-$used];
                    $result['diagnostics'][]=['stage'=>$provider,'message'=>$e->getMessage()];
                }
            }
            $result['provider_attempts']=$attempts;
            $state['research_provider_attempts'][$product->id]=$attempts;
            // Include partial results from every provider; the existing admission policy decides trust.
            return $fallback?$result:$this->finalize($product,$state,$result);
        } finally {
            foreach($previous as $key=>[$exists,$value]){if($exists)$attributes->set($key,$value);else $attributes->remove($key);}
        }
    }
    private function runProviderSearch(Product $product,array &$state,bool $fallback=false,bool $manufacturerOnly=false):array {
        CatalogExecution::checkpoint();
        $knowledge=app(CatalogKnowledge::class);
        $supplier=$fallback?[]:app(CatalogSupplierContext::class)->forProduct($product);
        if(!$fallback)$state['supplier_materials'][$product->id]=$supplier;
        if(!$fallback && !request()->attributes->get('catalog_search_preserve') && !request()->attributes->get('catalog_description_refresh_sources') && $knowledge->enabled() && ($saved=$knowledge->reuse($product,$state)))return $this->finalize($product,$state,$saved);
        if(trim((string)$product->sku)==='' || trim((string)$product->brand)===''){
            $result=['kind'=>'sources','status'=>'needs_identity','sources'=>[],'note'=>'Для точного сопоставления нужны бренд и полный артикул модификации. Уточните их.'];
            return $fallback?$result:$this->finalize($product,$state,$result);
        }
        // Product discovery comes first. Manufacturer ownership may consume multiple
        // searches and reads, and must never exhaust the primary provider beforehand.
        $discovery=[];
        $seed=$fallback?[]:app(CatalogSupplierContext::class)->officialCandidates($product,$supplier);$seedResult=null;
        if($seed)try{$seedResult=$this->performSearch($product,$state,false,false,$seed);}catch(DescriptionProviderException $e){$state['supplier_link_read_error']=$e->getMessage();}
        if($seedResult)$knowledge->remember($product,$state,$seedResult);
        if(($seedResult['status']??null)==='matched')$result=$seedResult;
        else {
            $result=$this->performSearch($product,$state,$fallback,$manufacturerOnly);
            if($seedResult){
                foreach($result['usage']??[] as $key=>$value)$result['usage'][$key]=($value===null||($seedResult['usage'][$key]??null)===null)?null:$value+$seedResult['usage'][$key];
                $result['sources']=[...($seedResult['sources']??[]),...($result['sources']??[])];
            }
        }
        CatalogExecution::checkpoint();
        $accepted=app(CatalogEvidencePolicy::class)->admit($product,$state['research_sources']??[])['accepted'];
        $remaining=(float)request()->attributes->get('catalog_ai_deadline',microtime(true)+75)-microtime(true);
        if(!CatalogResearchProgress::draftReady($product,$state) && !$fallback && !$manufacturerOnly && config('catalog-research.adaptive',true) && !preg_match('/\s/u',$product->sku) && $remaining>35
            && CatalogResearchBudget::canSearch(8) && $this->sparseEvidence($product,$accepted)){
            try {
                $found=$this->post('search',['query'=>CatalogProductIdentity::query($product).' specifications характеристики',
                    'search_depth'=>'basic','max_results'=>10,'include_answer'=>false,'include_raw_content'=>false,'auto_parameters'=>false,'include_usage'=>true]);
                $readUrls=array_column(array_filter($result['sources']??[],fn($s)=>($s['read_status']??'')!=='not_read'),'url');
                $fresh=array_values(array_filter($found['results']??[],fn($s)=>!in_array($s['url']??'',$readUrls,true)));
                if($fresh){
                    $extra=$this->performSearch($product,$state,true,false,array_slice($fresh,0,4));
                    foreach($result['usage'] as $key=>$value)$result['usage'][$key]=($value===null||($extra['usage'][$key]??null)===null)?null:$value+$extra['usage'][$key];
                    $result['sources']=[...$result['sources'],...$extra['sources']];
                    $accepted=app(CatalogEvidencePolicy::class)->admit($product,$state['research_sources']??[])['accepted'];
                }
                $result['usage']['search_requests']+=($found['search_requests']??(($found['cached']??false)?0:1));
            }catch(DescriptionProviderException $e){$result['diagnostics'][]=['stage'=>'precise_sku_search','message'=>$e->getMessage()];}
            $remaining=(float)request()->attributes->get('catalog_ai_deadline',microtime(true)+75)-microtime(true);
        }
        if(!CatalogResearchProgress::draftReady($product,$state) && !$fallback && $remaining>40 && (!array_filter($accepted,fn($s)=>!($s['identity_only']??false))
            || (config('catalog-research.adaptive',true) && $this->sparseEvidence($product,$accepted)))){
            // Exhaust a small number of already discovered candidates before
            // declaring failure. No new query, no synthesized evidence.
            $pending=array_values(array_filter($result['sources']??[],fn($s)=>($s['read_status']??'')==='not_read'&&empty($s['rejection'])));
            $codes=array_unique([$product->sku,...CatalogProductIdentity::codes($product)]);
            if(CatalogSearchPolicy::active()==='yandex')usort($pending,fn($a,$b)=>CatalogYandexSearch::readPriority($b['url'],$codes)<=>CatalogYandexSearch::readPriority($a['url'],$codes));
            if($pending)try{
                $extra=$this->performSearch($product,$state,true,false,array_slice($pending,0,2));
                foreach($result['usage'] as $key=>$value)$result['usage'][$key]=($value===null||($extra['usage'][$key]??null)===null)?null:$value+$extra['usage'][$key];
                $result['sources']=[...$result['sources'],...$extra['sources']];
                $result['status']=$extra['status'];$result['note']=$extra['note'];
            }catch(DescriptionProviderException $e){$result['diagnostics'][]=['stage'=>'remaining_candidates','message'=>$e->getMessage()];}
        }
        foreach($discovery as $key=>$value)$result['usage'][$key]=isset($result['usage'][$key])?$result['usage'][$key]+$value:null;
        $unique=[];
        foreach($result['sources']??[] as $candidate){
            if((isset($candidate['rejection'])&&$candidate['rejection']!=='extract_failed')||(($candidate['official']??false)&&($candidate['read_status']??'')==='not_read'&&($candidate['match']??'candidate')==='candidate')){$result['rejected_sources'][]=$candidate;continue;}
            if(str_starts_with($candidate['match']??'','corroborated'))$candidate['read_status']='read';
            $unique[$candidate['url']]=$candidate;
        }
        $result['sources']=array_values($unique);
        if(!$fallback)$knowledge->remember($product,$state,[...$result,'sources'=>[...$result['sources'],...($result['rejected_sources']??[])]]);
        // Tool results can later become model history. Keep supplier provenance local only.
        foreach(['sources','rejected_sources'] as $key)if(isset($result[$key]))foreach($result[$key] as &$candidate)unset($candidate['provenance']);unset($candidate);
        return $fallback?$result:$this->finalize($product,$state,$result);
    }
    private function finalize(Product $product,array &$state,array $result):array {
        $blocks=[];
        foreach([...($result['sources']??[]),...($result['rejected_sources']??[])] as $candidate)
            if(($candidate['read_failure']['reason']??'')==='antibot')$blocks[]=['url'=>$candidate['url'],'title'=>$candidate['title'],...$candidate['read_failure']];
        $state['research_access_blocks'][$product->id]=$blocks;
        app(CatalogKnowledge::class)->validateState($product,$state);
        $accepted=$state['research_sources']??[];
        $usable=array_filter($accepted,fn($s)=>!($s['identity_only']??false));
        $official=array_filter($accepted,fn($s)=>($s['official']??false)&&!($s['identity_only']??false));
        $narrative=array_filter($official,fn($s)=>$s['narrative_present']??false);
        $result['manufacturer']=['status'=>$narrative?'description_read':($official?'specifications_only':'unavailable'),
            'sources'=>array_values(array_map(fn($s)=>['url'=>$s['url'],'title'=>$s['title']],$official))];
        if($error=request()->attributes->get('catalog_manufacturer_service_error'))$result['manufacturer']['diagnostic']=$error;
        $state['manufacturer_checks'][$product->id]=$result['manufacturer'];
        $state['research_attempts'][$product->id]=['status'=>$result['status']??($usable?'matched':'candidates')];
        foreach($result['sources']??[] as $i=>$source){
            $id=substr(hash('sha256',$source['url']),0,16);
            if(isset($accepted[$id])){
                unset($result['sources'][$i]['rejection']);
                $result['sources'][$i]['match']=$accepted[$id]['scope']==='model_common'?'corroborated_model':(($accepted[$id]['official']??false)?'exact_sku':'corroborated_exact_sku');
                $result['sources'][$i]['read_status']='read';
                $result['sources'][$i]['identity_only']=$accepted[$id]['identity_only']??false;
                $result['sources'][$i]['excerpt']=$accepted[$id]['text'];
            }
            if(!isset($accepted[$id]) && in_array($source['match']??'', ['exact_sku','corroborated_exact_sku','corroborated_model'],true)){
                $result['sources'][$i]['match']='candidate';
                $result['sources'][$i]['rejection']=$state['research_validation'][$product->id]['reasons'][$id]??'outside_evidence_bundle';
            }
        }
        if(!in_array($result['status']??'', ['not_configured','needs_identity'],true))$result['status']=$usable?'matched':'candidates';
        $result['counts']=['read_pages'=>count(array_unique(array_column(array_filter([...($result['sources']??[]),...($result['rejected_sources']??[])],fn($s)=>in_array($s['read_status']??'', ['read','read_unconfirmed'],true)),'url'))),
            'confirmed_sources'=>count($accepted),'identity_only_sources'=>count(array_filter($accepted,fn($s)=>$s['identity_only']??false))];
        $result['counts']['usable_sources']=count($usable);
        $summary=app(CatalogEvidenceSummary::class)->describe($result,$accepted);
        $result['counts']['found_pages']=$summary['found_pages'];$result['counts']['identity_matched_pages']=$summary['identity_matched_pages'];
        $result['evidence_summary']=$summary['summary'];
        if(!in_array($result['status'], ['not_configured','needs_identity'],true))$result['note']=$usable?'Подтверждённые материалы доступны для подготовки описания.':($accepted?'Идентификатор найден, но характеристики выбранной модификации не подтверждены.':($result['counts']['read_pages']?'Прочитанные источники не дали подтверждённых характеристик выбранной модификации.':'Не удалось получить читаемые источники для выбранного товара.'));
        if(!empty($result['diagnostics']))$result['note'].=' Поиск завершён не полностью: '.implode(' ',array_column($result['diagnostics'],'message'));
        elseif(!$usable)$result['note']='Поиск завершён. '.$result['note'];
        $state['research_attempts'][$product->id]=['status'=>$result['status']];
        if(!$usable)$result['note'].=' '.$result['evidence_summary'];
        $state['research_results'][$product->id]=array_intersect_key($result,array_flip(['status','counts','usage','diagnostics','evidence_summary']));
        return $result;
    }
    private function performSearch(Product $product,array &$state,bool $fallback=false,bool $manufacturerOnly=false,array $seed=[]):array {
        if(!self::configured()) return ['kind'=>'sources','status'=>'not_configured','sources'=>[],'note'=>self::configurationNotice().' Можно подготовить короткий текст из данных карточки или передать дополнительные факты.'];
        if(!$fallback && !request()->attributes->get('catalog_search_preserve')){$state['research_candidates']=[];$state['research_family_candidates']=[];$state['research_model_candidates']=[];}
        if(!$fallback && !request()->attributes->get('catalog_search_preserve'))$state['research_sources']=[];
        $state['research_attempts'][$product->id]=['status'=>'started'];
        $sku=trim((string)$product->sku);$brand=trim((string)$product->brand);
        if($sku===''||$brand==='') return ['kind'=>'sources','status'=>'needs_identity','sources'=>[],'note'=>'Для точного сопоставления нужны бренд и полный артикул модификации. Уточните их.'];
        $identifiers=array_values(array_unique([$sku,...CatalogModelEvidence::modelCodes($product)]));
        if(ctype_digit($sku))$identifiers=array_values(array_unique([$sku,CatalogProductIdentity::primary($product)]));
        $manufacturer=app(CatalogManufacturer::class);
        $domains=$manufacturer->domains($product);
        $manufacturerProof=$domains&&!config('catalog-research.official_domains.'.mb_strtolower($brand),[])?$manufacturer->proof($product):[];
        $body=['query'=>CatalogProductIdentity::query($product,$fallback,$manufacturerOnly),'search_depth'=>'basic','max_results'=>$fallback?10:5,'include_answer'=>false,'include_raw_content'=>false,'auto_parameters'=>false,'include_usage'=>true];
        if(!$fallback && $domains){$body['include_domains']=$domains;$body['query']=CatalogProductIdentity::query($product,false,true);}
        // A flattened multi-variant PDF may prove only the SKU. In that case the
        // final manufacturer pass must seek a product page, not more PDF copies.
        if($manufacturerOnly && array_filter($state['research_sources']??[],fn($s)=>($s['official']??false)
            && (($s['identity_only']??false)||!app(CatalogEvidencePolicy::class)->substantive($product,$s['text']))
            && preg_match('/\.pdf$/i',parse_url($s['url'],PHP_URL_PATH)??'')))$body['query'].=' -filetype:pdf';
        if($manufacturerOnly){if($domains)$body['include_domains']=$domains;$body['search_depth']='advanced';}
        $found=$seed?['results'=>$seed,'usage'=>['credits'=>0],'cached'=>true]:$this->post('search',$body);$candidates=[];
        if($fallback && !$manufacturerOnly && !$seed && preg_match('/\s/u',$sku)
            && (float)request()->attributes->get('catalog_ai_deadline',microtime(true)+75)-microtime(true)>30){
            // The catalog title can overconstrain discovery. Keep its results and
            // interleave a concise exact-SKU query; neither query supplies facts.
            $concise=CatalogProductIdentity::query($product).' specifications характеристики';
            if($concise!==$body['query']){
                $extra=$this->post('search',[...$body,'query'=>$concise]);$combined=[];$left=$found['results']??[];$right=$extra['results']??[];
                for($i=0;$i<max(count($left),count($right));$i++)foreach([$left[$i]??null,$right[$i]??null] as $r)if($r && !isset($combined[$r['url']]))$combined[$r['url']]=$r;
                $found['results']=array_values($combined);
                $found['search_requests']=(empty($found['cached'])?1:0)+(empty($extra['cached'])?1:0);
                $found['cached']=$found['search_requests']===0;
                $found['usage']['credits']=isset($found['usage']['credits'],$extra['usage']['credits'])?$found['usage']['credits']+$extra['usage']['credits']:null;
            }
        }
        foreach(array_slice($found['results']??[],0,$fallback?20:5) as $row) {
            $url=preg_replace('/^http:/','https:',explode('#',(string)($row['url']??''),2)[0]);if(!$this->safeUrl($url))continue;
            $snippet=trim(mb_substr(strip_tags((string)($row['content']??'')),0,1500));
            $candidates[$url]=['id'=>substr(hash('sha256',$url),0,16),'url'=>$url,'title'=>mb_substr(strip_tags((string)($row['title']??'')),0,200),'match'=>'candidate','official'=>$manufacturer->official($product,$url,$manufacturerProof),...($snippet!==''?['snippet'=>$snippet]:[]),...(!empty($row['provenance'])?['provenance'=>$row['provenance']]:[])];
            // Bind the displayed provider to this discovery response, never to the reader.
            $discoveredBy=$row['search_provider']??($seed?null:($found['provider']??null));
            if(in_array($discoveredBy,['deepseek','yandex'],true))$candidates[$url]['search_provider']=$discoveredBy;
            if(CatalogManufacturer::userContentUrl($url))$candidates[$url]['rejection']='community_content';
        }
        // Candidate discovery is not evidence: hide unrelated search hits before UI/extraction.
        $discovered=$candidates;
        $candidates=array_filter($candidates,function($c)use($identifiers,$brand){
            if($c['official'])return true;
            $label=rawurldecode($c['url']).' '.$c['title'];
            $brands=[$brand,...config('catalog-research.brand_aliases.'.mb_strtolower($brand),[])];
            return (bool)array_filter($identifiers,fn($code)=>CatalogIdentity::matches($code,$label))
                && (bool)array_filter($brands,fn($b)=>CatalogProductIdentity::brandMatches($b,$label));
        });
        $identityRejected=array_map(fn($c)=>[...$c,'rejection'=>'identity_not_matched','read_status'=>'not_read'],array_diff_key($discovered,$candidates));
        foreach($candidates as &$candidate) {
            if(CatalogIdentity::hasOtherVariants($sku,$candidate['title'])&&!CatalogIdentity::matches($sku,$candidate['title']))$candidate['rejection']='different_model_in_title';
        } unset($candidate);
        // Rank identity matches before host quotas: a later exact official SKU must
        // not be crowded out by earlier regional variants or catalogue pages.
        $ranked=$candidates;
        $identityRank=function(array $candidate)use($sku,$identifiers):int {
            $label=rawurldecode($candidate['url']).' '.$candidate['title'];
            $matches=fn($code)=>preg_match('/(?<![\pL\pN])'.preg_quote($code,'/').'(?![\pL\pN])/iu',$label);
            if($matches($sku))return $candidate['official']?400:300;
            if(array_filter($identifiers,$matches))return $candidate['official']?200:100;
            return 0;
        };
        $norm=fn($v)=>CatalogModelEvidence::norm($v);
        $modelName=CatalogModelEvidence::modelName($product);
        $exactModelHosts=[];
        foreach($ranked as $url=>&$candidate){
            $slug=$norm(basename(rtrim(parse_url($url,PHP_URL_PATH)??'','/')));
            $candidate['exact_named_model']=$candidate['official'] && $modelName!=='' && $slug===$modelName;
            if($candidate['exact_named_model'])$exactModelHosts[strtolower(parse_url($url,PHP_URL_HOST))]=true;
        }unset($candidate);
        foreach($ranked as $url=>$candidate){
            $slug=$norm(basename(rtrim(parse_url($url,PHP_URL_PATH)??'','/')));
            if(isset($exactModelHosts[strtolower(parse_url($url,PHP_URL_HOST))]) && !$candidate['exact_named_model'] && $identityRank($candidate)<400
                && str_starts_with($slug,$norm($brand).' ')){$candidates[$url]['rejection']='different_named_model';unset($ranked[$url]);}
        }
        $readRank=fn($c)=>CatalogSearchPolicy::active()==='yandex'?CatalogYandexSearch::readPriority($c['url'],$identifiers):0;
        uasort($ranked,fn($a,$b)=>($identityRank($b)+$readRank($b)+(($b['exact_named_model']??false)?150:0))<=>($identityRank($a)+$readRank($a)+(($a['exact_named_model']??false)?150:0)));
        $urls=[];$readHosts=[];foreach($ranked as $url=>$c){$host=preg_replace('/^(?:www\.|global\.)/','',strtolower(parse_url($url,PHP_URL_HOST)));if(isset($c['rejection'])||(($readHosts[$host]??0)>=($c['official']?2:1))||(!$c['official']&&!array_filter($identifiers,fn($code)=>stripos($c['url'].' '.$c['title'],$code)!==false)))continue;$readHosts[$host]=($readHosts[$host]??0)+1;$urls[]=$url;if(count($urls)>=($fallback?6:4))break;}$verified=$state['research_sources']??[];$retailerSources=$state['research_candidates']??[];$extracted=null;
        foreach($candidates as $url=>&$candidate)$candidate['read_status']=in_array($url,$urls,true)?'requested':'not_read';unset($candidate);
        if($urls) {
            $extracted=$this->post('extract',['urls'=>$urls,'extract_depth'=>'basic','format'=>'markdown','timeout'=>4,'include_usage'=>true]);
            // One bounded, public official-HTML fallback when the extractor cannot read a page.
            foreach($extracted['failed_results']??[] as $index=>$failure){
                $failedUrl=$failure['url']??'';
                if(CatalogSearchPolicy::active()==='yandex'||!config('catalog-research.official_html_fallback',true)||!($candidates[$failedUrl]['official']??false))continue;
                $read=app(CatalogOfficialReader::class)->read($failedUrl);
                if($read){
                    $extracted['results'][]=$read;unset($extracted['failed_results'][$index]);
                    \Illuminate\Support\Facades\Cache::put('catalog-research:v3:markdown:url:'.hash('sha256',$failedUrl),['result'=>$read],now()->addHours(6));
                    \Illuminate\Support\Facades\Storage::disk('local')->put('catalog-research/'.(string)\Illuminate\Support\Str::uuid().'.enc',encrypt(['time'=>$read['fetched_at'],'endpoint'=>'official_html','request'=>['urls'=>[$failedUrl]],'http_status'=>200,'response'=>['results'=>[$read]]]));
                }
                break;
            }
            foreach($extracted['results']??[] as $row) {
                $url=(string)($row['url']??'');if(!in_array($url,$urls,true))continue;
                $candidates[$url]['read_status']='read';
                $candidates[$url]['fetched_at']=$row['fetched_at']??null;
                $candidates[$url]['retrieval']=$row['retrieval']??['method'=>'website'];
                // Layout whitespace must not consume the evidence/identity window.
                // Preserve line boundaries for vertical specifications and tables.
                $full=preg_replace('/[\t ]*\R[\t ]*/u',"\n",strip_tags((string)($row['raw_content']??'')));
                $full=mb_substr(preg_replace('/\n{3,}/u',"\n\n",$full),0,100000);
                // This title was read from the HTML, not a search snippet.
                // Some product pages show the brand only there or in a removed logo.
                $documentTitle=trim((string)($row['site_identity']['title']??''));
                if($documentTitle!=='' && mb_strlen($documentTitle)<=500
                    && array_filter($identifiers,fn($code)=>CatalogIdentity::matches($code,$documentTitle)))
                    $full='# '.$documentTitle."\n\n".$full;
                if(trim($full)==='' || (mb_strlen($full)<800 && preg_match('/access denied|verify (?:you are|that you are) human|just a moment|доступ запрещ[её]н|проверка браузера/iu',$full))){
                    $candidates[$url]['read_status']='unreadable';
                    $candidates[$url]['rejection']=trim($full)===''?'empty_document':'access_blocked';
                    continue;
                }
                $full=CatalogEvidenceTable::select($full,$sku);
                $full=CatalogEvidenceTable::section($full,$sku);
                if(($ranked[$url]['exact_named_model']??false) && str_contains(CatalogModelEvidence::norm(mb_substr($full,0,1500)),$modelName)){
                    $state['research_model_candidates'][$url]=['product_id'=>$product->id,'sku'=>$sku,'url'=>$url,'title'=>$candidates[$url]['title'],'text'=>$full,'retrieval'=>$row['retrieval']??['method'=>'website'],...array_intersect_key($candidates[$url],array_flip(['search_provider'])),'official'=>true,'manufacturer_proof'=>$manufacturerProof,'fetched_at'=>$row['fetched_at']??null];
                }
                $identity=null;foreach($identifiers as $code)if(($code===$sku || $candidates[$url]['official'] || (mb_stripos($candidates[$url]['title'].' '.$url,$code)!==false && (array_filter([$brand,...config('catalog-research.brand_aliases.'.mb_strtolower($brand),[])],fn($b)=>CatalogProductIdentity::brandMatches($b,$candidates[$url]['title']))))) && CatalogIdentity::matches($code,$full)){$identity=$code;break;}
                $position=false;if($identity!==null && preg_match(CatalogIdentity::pattern($identity),$full,$identityMatch,PREG_OFFSET_CAPTURE))$position=mb_strlen(substr($full,0,$identityMatch[0][1]));
                $urlIdentity=false;$identityQuote=null;
                if($identity===null && $candidates[$url]['official'] && preg_match('/(?<![\pL\pN])'.preg_quote($sku,'/').'(?![\pL\pN])/iu',rawurldecode($url))) {
                    $normal=fn($value)=>trim(preg_replace('/[^\pL\pN]+/u',' ',mb_strtolower($value)));
                    $heading=$normal(str_ireplace($sku,'',explode('|',$candidates[$url]['title'])[0]));
                    if(mb_strlen($heading)>=12 && count(explode(' ',$heading))>=3)foreach(preg_split('/\R/u',$full) as $line){
                        if(str_contains($normal($line),$heading)){$identity=$sku;$position=mb_strpos($full,$line);$urlIdentity=true;$identityQuote=trim($line);break;}
                    }
                }

                $raw=$position===false?mb_substr($full,0,3000):mb_substr($full,max(0,$position-250),6000);
                // Full SKU boundaries prevent accepting a related model or another regional suffix.
                if($identity===null||(!$urlIdentity&&!$candidates[$url]['official']&&!array_filter([$brand,...config('catalog-research.brand_aliases.'.mb_strtolower($brand),[])],fn($b)=>CatalogProductIdentity::brandMatches($b,$raw)))) {
                    $family=explode('/',$sku)[0];
                    if($candidates[$url]['official'] && $family!==$sku && strlen($family)>=5 && stripos($url,$family)!==false && mb_stripos($full,$brand)!==false){
                        $familyText=preg_split('/Resources|Reset product comparison|Related Articles|Сравнение товаров/iu',$full)[0];
                        $state['research_family_candidates'][$candidates[$url]['id']]=['product_id'=>$product->id,'sku'=>$sku,'url'=>$url,'title'=>$candidates[$url]['title'],'text'=>mb_substr($familyText,0,5000),'retrieval'=>$row['retrieval']??['method'=>'website'],...array_intersect_key($candidates[$url],array_flip(['search_provider'])),'scope'=>'model_common','official'=>true,'unambiguous_identity'=>true,'verified_identifier'=>$family];
                    }
                    $candidates[$url]['rejection']='exact_sku_or_brand_missing_in_extracted_text';continue;
                }
                if($identity!==$sku){
                    $full=CatalogEvidenceTable::section(CatalogEvidenceTable::select($full,$identity),$identity);
                    if(preg_match(CatalogIdentity::pattern($identity),$full,$match,PREG_OFFSET_CAPTURE))$position=mb_strlen(substr($full,0,$match[0][1]));
                }
                // Remove unrelated recommendation sections before exposing a product context.
                $raw=preg_split('/Often Bought Together|RELATED\s*PRODUCTS|Customers also|С этим товаром|Рекомендуем также/iu',$raw)[0];
                $clean=$this->evidenceText($full,(int)$position,$identity);
                if(mb_strlen($clean)>=40&&($urlIdentity||CatalogIdentity::matches($identity,$clean)))$raw=$clean;
                $identityOnly=false;
                if(CatalogIdentity::hasOtherVariants($identity,$raw)){
                    $isolated=CatalogIdentity::isolate($identity,$raw);
                    if($isolated!=='')$raw=$isolated;
                    else {
                        // The document proves the identifier, but its flattened variant table
                        // cannot prove which specifications belong to it.
                        $raw=$identity;$identityOnly=true;
                    }
                }
                if($identityOnly && $candidates[$url]['official'] && preg_match('/\.pdf$/i',parse_url($url,PHP_URL_PATH)??'')){
                    $pdfKey='catalog-research:pdf-column:v1:'.hash('sha256',$url.'|'.$sku);
                    $read=\Illuminate\Support\Facades\Cache::get($pdfKey);
                    if(!$read && !request()->attributes->get('catalog_pdf_column_attempted')){
                        request()->attributes->set('catalog_pdf_column_attempted',true);
                        $read=app(CatalogOfficialReader::class)->read($url,$sku);
                        if($read){
                            \Illuminate\Support\Facades\Cache::put($pdfKey,$read,now()->addHours(6));
                            \Illuminate\Support\Facades\Storage::disk('local')->put('catalog-research/'.(string)\Illuminate\Support\Str::uuid().'.enc',encrypt(['time'=>$read['fetched_at'],'endpoint'=>'official_pdf_column','response'=>['results'=>[$read]]]));
                        }
                    }
                    if($read && CatalogIdentity::matches($sku,$read['raw_content']) && !CatalogIdentity::hasOtherVariants($sku,$read['raw_content'])){
                        $raw=mb_substr($read['raw_content'],0,6000);$identityOnly=false;$row['fetched_at']=$read['fetched_at'];
                    }
                }
                $record=['product_id'=>$product->id,'sku'=>$sku,'url'=>$url,'title'=>$candidates[$url]['title'],'text'=>$raw,'unambiguous_identity'=>true,'official'=>$candidates[$url]['official'],'scope'=>$identity===$sku?'exact_product':'model_common','verified_identifier'=>$identity,'identity_basis'=>$urlIdentity?'official_sku_url_and_matching_heading':'extracted_identifier','narrative_present'=>(bool)array_filter(preg_split('/\R/u',$raw),fn($line)=>!str_starts_with(trim($line),'|')&&mb_strlen($line)>=100)];
                $record['identity_only']=$identityOnly;
                $record['manufacturer_proof']=$manufacturerProof;
                $candidates[$url]['identity_only']=$identityOnly;
                if(isset($candidates[$url]['provenance']))$record['provenance']=$candidates[$url]['provenance'];
                $record['identity_fingerprint']=app(CatalogKnowledge::class)->identity($product);
                $record['fetched_at']=$row['fetched_at']??null;
                $record['retrieval']=$row['retrieval']??['method'=>'website'];
                if(isset($candidates[$url]['search_provider']))$record['search_provider']=$candidates[$url]['search_provider'];
                $record['identity_quote']=$identityQuote;
                if($identity!==$sku){
                    $bound=app(CatalogModelEvidence::class)->bindCatalogModel($product,$record,$identity);
                    if(!$bound){$candidates[$url]['rejection']='model_link_not_verified';continue;}
                    $record=$bound;$raw=$record['text'];
                }
                if(!$candidates[$url]['official']) {$retailerSources[$candidates[$url]['id']]=$record;continue;}
                $candidates[$url]['match']=$identity===$sku?'exact_sku':'corroborated_model';$candidates[$url]['excerpt']=$raw;
                $verified[$candidates[$url]['id']]=$record;
            }
        }
        foreach($extracted['failed_results']??[] as $failure) {if(isset($candidates[$failure['url']??''])) {$candidates[$failure['url']]['rejection']='extract_failed';$candidates[$failure['url']]['read_status']='failed';
            if(($failure['reason']??'')==='antibot')$candidates[$failure['url']]['read_failure']=array_intersect_key($failure,array_flip(['reason','http_status','detected_at']));
            // Keep URL + SERP snippet for unverified draft context when the page cannot be opened.
            $failed=$candidates[$failure['url']];
            $snippet=trim((string)($failed['snippet']??''));
            $title=trim((string)($failed['title']??''));
            $excerpt=trim($title.($snippet!==''?"\n".$snippet:''));
            $label=rawurldecode($failed['url']).' '.$title;
            $sameIdentity=CatalogIdentity::matches($sku,$label)||CatalogIdentity::matches(CatalogProductIdentity::primary($product),$label);
            if($excerpt!=='' && $sameIdentity)$retailerSources[$failed['id']]=['product_id'=>$product->id,'sku'=>$sku,'url'=>$failed['url'],'title'=>$title,'text'=>mb_substr($excerpt,0,3000),'excerpt'=>mb_substr($excerpt,0,1500),'scope'=>'candidate','official'=>(bool)($failed['official']??false),'unambiguous_identity'=>false,'verification'=>'serp_snippet','match'=>'candidate'];
        }}
        foreach($retailerSources as $source)if(isset($candidates[$source['url']])){
            if(($candidates[$source['url']]['read_status']??'')==='failed')continue;
            $candidates[$source['url']]['read_status']='read_unconfirmed';$candidates[$source['url']]['excerpt']=mb_substr($source['text'],0,1500);
        }
        $state['research_candidates']=$retailerSources;
        // SERP-only snippets stay unverified; only identity-matched page reads can corroborate.
        $readable=array_filter($retailerSources,fn($source)=>($source['verification']??null)!=='serp_snippet'&&($source['unambiguous_identity']??false));
        $hosts=array_unique(array_map(fn($source)=>CatalogEvidencePolicy::publisher($source['url']),$readable));
        if(count($hosts)>=2)foreach($readable as $id=>$source){$verified[$id]=$source;if(isset($candidates[$source['url']])){$candidates[$source['url']]['match']=$source['scope']==='model_common'?'corroborated_model':'corroborated_exact_sku';$candidates[$source['url']]['excerpt']=$source['text'];}}
        if(count($hosts)>=2)foreach($state['research_family_candidates']??[] as $id=>$source){$verified[$id]=$source;if(isset($candidates[$source['url']])){unset($candidates[$source['url']]['rejection']);$candidates[$source['url']]['match']='corroborated_model';$candidates[$source['url']]['excerpt']=$source['text'];}}
        $state['research_sources']=$verified;
        CatalogResearchProgress::remember($product,$state);
        $state['research_attempts'][$product->id]=['status'=>$verified?'matched':'candidates'];
        $searchCredits=$found['usage']['credits']??null;$extractCredits=$extracted['usage']['credits']??null;
        $credits=is_numeric($searchCredits)&&(!$urls||is_numeric($extractCredits))?(float)$searchCredits+($urls?(float)$extractCredits:0):null;
        $result=['kind'=>'sources','usage'=>['search_requests'=>$found['search_requests']??(($found['cached']??false)?0:1),'extract_requests'=>($urls&&!($extracted['cached']??false))?1:0,'requested_pages'=>$extracted['requested_pages']??(($extracted['cached']??false)?0:count($urls)),'returned_pages'=>count($extracted['results']??[]),'failed_pages'=>count($extracted['failed_results']??[]),'reported_credits'=>$credits],'status'=>$verified?'matched':'candidates','sources'=>array_values($candidates),'rejected_sources'=>array_values($identityRejected),'note'=>$verified?'Полный артикул подтверждён на официальной странице либо на двух сайтах. Для каждого факта нужна дословная цитата из подтверждённого фрагмента; не переносите сведения соседних модификаций.':'Точное совпадение модификации не подтверждено. Источники показаны как кандидаты; не используйте их характеристики без уточнения.'];
        if($seed || CatalogResearchProgress::draftReady($product,$state))return $this->completeResearch($product,$state,$result,true);
        if(!$verified && !$fallback && !empty($state['research_model_candidates']) && config('catalog-research.adaptive',true) && CatalogResearchBudget::canSearch(8)){
            $alternative=(new CatalogModelEvidence)->search($product,$state,fn($path,$body)=>$this->post($path,$body));
            foreach($result['usage'] as $key=>$value)$alternative['usage'][$key]=($value===null||$alternative['usage'][$key]===null)?null:$value+$alternative['usage'][$key];
            $alternative['sources']=[...$result['sources'],...$alternative['sources']];return $this->completeResearch($product,$state,$alternative,false);
        }
        $admitted=app(CatalogEvidencePolicy::class)->admit($product,$verified)['accepted'];
        if(!array_filter($admitted,fn($s)=>!($s['identity_only']??false)) && !$fallback && config('catalog-research.adaptive',true) && CatalogResearchBudget::canSearch(8)) {
            $saved=$state['research_sources']??[];
            try {$alternative=$this->search($product,$state,true);
                foreach($result['usage'] as $key=>$value)$alternative['usage'][$key]=($value===null||$alternative['usage'][$key]===null)?null:$value+$alternative['usage'][$key];
                $alternative['sources']=[...$result['sources'],...$alternative['sources']];return $this->completeResearch($product,$state,$alternative,false);
            }catch(DescriptionProviderException $error){
                $state['research_sources']=$saved;
                $result['diagnostics'][]=['stage'=>'fallback_search','message'=>$error->getMessage()];
                $result['note'].=' Резервный поиск не завершён: '.$error->getMessage();
            }
        }
        return $this->completeResearch($product,$state,$result,$fallback);
    }
    private function completeResearch(Product $product,array &$state,array $result,bool $nested):array {
        if($nested||CatalogResearchProgress::draftReady($product,$state)||!config('catalog-research.manufacturer_check',true))return $result;
        if(CatalogResearchBudget::canSearch(12)){
            $discovery=app(CatalogManufacturer::class)->discover($product,fn($path,$body)=>$this->post($path,$body));
            foreach($discovery as $key=>$value)$result['usage'][$key]=isset($result['usage'][$key])?$result['usage'][$key]+$value:null;
        }
        $official=array_filter($state['research_sources']??[],fn($s)=>($s['official']??isset($s['identity_sources']))===true);
        $narrative=array_filter($official,fn($s)=>$s['narrative_present']??(($s['scope']??null)==='model_common'));
        if(!$narrative && CatalogResearchBudget::canSearch(8)){
            $saved=$state['research_sources']??[];
            try{$primary=$this->search($product,$state,true,true);
                $state['research_sources']=[...$saved,...($state['research_sources']??[])];
                foreach($result['usage'] as $key=>$value)$result['usage'][$key]=($value===null||$primary['usage'][$key]===null)?null:$value+$primary['usage'][$key];
                $result['sources']=[...$result['sources'],...$primary['sources']];
            }catch(DescriptionProviderException $error){$state['research_sources']=$saved;
                $result['diagnostics'][]=['stage'=>'manufacturer_read','message'=>$error->getMessage()];
                $result['note'].=' Чтение производителя не завершено: '.$error->getMessage();}
            $official=array_filter($state['research_sources']??[],fn($s)=>($s['official']??isset($s['identity_sources']))===true);
            $narrative=array_filter($official,fn($s)=>$s['narrative_present']??(($s['scope']??null)==='model_common'));
        }
        $result['manufacturer']=['status'=>$narrative?'description_read':($official?'specifications_only':'unavailable'),'sources'=>array_values(array_map(fn($s)=>['url'=>$s['url'],'title'=>$s['title']],$official))];
        $state['manufacturer_checks'][$product->id]=$result['manufacturer'];
        $result['status']=empty($state['research_sources'])?'candidates':'matched';
        if(!$narrative)$result['note'].=' Содержательное описание производителя не получено; доступны только указанные подтверждённые материалы. Это ограничение результата.';
        return $result;
    }

    public function facts(array $rows,int $productId,array $state):array {
        $facts=[];$sources=[];$contexts=[];
        foreach($rows as $row) {
            $source=$state['research_sources'][$row['source_id']]??null;
            if(!$source||($source['identity_only']??false)||$source['product_id']!==$productId||!str_contains($source['text'],$row['quote'])||!str_contains($row['quote'],$row['value'])||(!( $source['unambiguous_identity']??false)&&!preg_match('/(?<![\pL\pN-])'.preg_quote($source['sku'],'/').'(?![\pL\pN-])/iu',$row['quote']))) throw new \InvalidArgumentException('Факт не подтверждён цитатой официального источника с полным артикулом выбранного товара. Уточните модификацию, не подставляйте похожую.');
            if(in_array($source['scope']??null,['model_common','exact_product'],true)) $contexts[$row['source_id']]=['scope'=>$source['scope'],'official'=>$source['official']??true,'excerpt'=>$source['text'],'url'=>$source['url']];
            foreach($source['description_contexts']??[] as $context)$contexts[$context['url']]=$context;
            $facts[]=['name'=>$row['name'],'value'=>$row['value']];$sources[$row['source_id']]=['url'=>$source['url'],'title'=>$source['title'],'quote'=>$row['quote'],'identity_sources'=>$source['identity_sources']??[],...array_intersect_key($source,array_flip(['search_provider','search_providers']))];
        }
        return ['facts'=>$facts,'sources'=>array_values($sources),...($contexts?['contexts'=>array_values($contexts)]:[])];
    }
}
