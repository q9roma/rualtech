<?php
namespace App\Admin\Ai;

use App\Admin\Descriptions\DescriptionProviderException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class CatalogYandexSearch {
    public static function readPriority(string $url,array $identifiers):int {
        $entry=Cache::get('catalog-yandex:extract:v7:'.hash('sha256',$url));
        if(!$entry)return 0;
        if(isset($entry['failure']))return -1000;
        $text=$entry['result']['raw_content']??'';
        foreach($identifiers as $code)if(CatalogIdentity::matches($code,$text))return 20;
        // Previously read consent/home pages should not crowd out fresh candidates.
        return -1000;
    }
    private function waitForSlot():void {
        if(app()->runningUnitTests())return;
        $key='catalog-yandex:rate:'.hash('sha256',(string)config('catalog-research.yandex_folder'));
        Cache::lock($key.':lock',5)->block(3,function()use($key){
            $delay=max(0,(float)Cache::get($key,0)-microtime(true));
            $remaining=(float)request()->attributes->get('catalog_ai_deadline',microtime(true)+20)-microtime(true);
            if($remaining<$delay+1)throw new DescriptionProviderException('Время поиска истекло при ожидании очереди Яндекса.');
            if($delay>0)usleep((int)min(1500000,$delay*1000000));
            CatalogExecution::checkpoint();Cache::put($key,microtime(true)+1.1,5);
        });
    }
    public function post(string $path,array $body):array {
        CatalogExecution::checkpoint();
        if($path==='extract')return $this->extract($body['urls']??[]);
        if($path!=='search')throw new DescriptionProviderException('Неизвестный метод поиска.');
        $images=!empty($body['include_images']);
        $key='catalog-yandex:search:v5:'.hash('sha256',json_encode([$body,config('catalog-research.yandex_folder')]));
        if(!request()->attributes->get('catalog_description_refresh_sources') && ($data=Cache::get($key)))return [...$data,'cached'=>true,'search_requests'=>0,'usage'=>['credits'=>0]];
        $query=(string)($body['query']??'');
        $domains=static fn(array $list):array=>array_values(array_filter($list,fn($d)=>is_string($d)&&preg_match('/^[a-z0-9.-]+$/i',$d)));
        $included=$domains($body['include_domains']??[]);
        if($included)$query.=' ('.implode(' | ',array_map(fn($d)=>'site:'.$d,$included)).')';
        foreach($domains($body['exclude_domains']??[]) as $domain)$query.=' -site:'.$domain;
        if(mb_strlen($query)>400)throw new DescriptionProviderException('Поисковый запрос превышает лимит Яндекса.');
        $timeout=min(20,(float)request()->attributes->get('catalog_ai_deadline',microtime(true)+20)-microtime(true));
        if($timeout<1)throw new DescriptionProviderException('Время поиска истекло.');
        $payload=['folderId'=>config('catalog-research.yandex_folder'),
            'query'=>['searchType'=>'SEARCH_TYPE_RU','queryText'=>$query,'fixTypoMode'=>'FIX_TYPO_MODE_OFF']];
        $count=(string)max(1,min(100,(int)($body['max_results']??5)));
        if($images){$payload['docsOnPage']=$count;$payload['imageSpec']=['size'=>'IMAGE_SIZE_LARGE'];}
        else {$payload['responseFormat']='FORMAT_XML';$payload['groupSpec']=['groupMode'=>$included?'GROUP_MODE_FLAT':'GROUP_MODE_DEEP','groupsOnPage'=>$count,'docsInGroup'=>'1'];}
        try {
            $this->waitForSlot();
            CatalogResearchBudget::beforeSearch();
            $timeout=min($timeout,CatalogResearchBudget::deadline()-microtime(true));
            $endpoint='https://searchapi.api.cloud.yandex.net/v2/'.($images?'image':'web').'/search';
            $response=CatalogApiUsage::send('yandex',$images?'image.search':'web.search',$endpoint,fn()=>Http::withHeaders(['Authorization'=>'Api-Key '.config('catalog-research.yandex_key')])->acceptJson()
                ->connectTimeout(min(5,$timeout))->timeout($timeout)->withOptions(['allow_redirects'=>false])->post($endpoint,$payload));
            // A single bounded retry for a shared provider rate limit, not a
            // second research pass or a retry of authorization/billing errors.
            if($response->status()===429 && (float)request()->attributes->get('catalog_ai_deadline',microtime(true)+20)-microtime(true)>3){
                $this->waitForSlot();
                CatalogResearchBudget::beforeSearch();
                $remaining=min($timeout,CatalogResearchBudget::deadline()-microtime(true));
                $response=CatalogApiUsage::send('yandex',$images?'image.search':'web.search',$endpoint,fn()=>Http::withHeaders(['Authorization'=>'Api-Key '.config('catalog-research.yandex_key')])->acceptJson()
                    ->connectTimeout(min(5,$remaining))->timeout($remaining)->withOptions(['allow_redirects'=>false])->post($endpoint,$payload));
            }
        }catch(DescriptionProviderException $error){throw $error;}
        catch(\Throwable){CatalogExecution::checkpoint();throw new DescriptionProviderException('Яндекс не ответил за отведённое время. Повторите запрос позже.');}
        if(!$response->successful()||strlen($response->body())>1500000)throw new DescriptionProviderException('Поиск Яндекса недоступен (HTTP '.$response->status().'): проверьте доступ, баланс и квоту.',$response->status());
        $xml=base64_decode((string)$response->json('rawData'),true);
        $parsed=self::parse($xml===false?'':$xml,$images);
        $data=['results'=>$images?[]:$parsed,'images'=>$images?$parsed:[],'usage'=>['credits'=>null],'provider'=>'yandex','search_requests'=>1];
        Cache::put($key,$data,now()->addHours(6));
        CatalogExecution::checkpoint();
        return $data;
    }

    public static function parse(string $xml,bool $images=false):array {
        if($xml===''||stripos($xml,'<!DOCTYPE')!==false||stripos($xml,'<!ENTITY')!==false)throw new DescriptionProviderException('Некорректный ответ Яндекса.');
        $previous=libxml_use_internal_errors(true);
        try{$document=new \DOMDocument();$loaded=$document->loadXML($xml,LIBXML_NONET);}finally{libxml_clear_errors();libxml_use_internal_errors($previous);}
        if(!$loaded)throw new DescriptionProviderException('Некорректный XML Яндекса.');
        foreach($document->getElementsByTagName('error') as $error){
            if($error->getAttribute('code')==='15')return [];
            throw new DescriptionProviderException('Яндекс вернул ошибку поиска.');
        }
        $rows=[];
        foreach($document->getElementsByTagName('doc') as $doc){
            if($images){
                $image=trim($doc->getElementsByTagName('image-link')->item(0)?->textContent??'');
                $source=trim($doc->getElementsByTagName('html-link')->item(0)?->textContent??'');
                if(!CatalogSupplierContext::safeUrl($image)||!CatalogSupplierContext::safeUrl($source))continue;
                // Use only evidence returned for this image, never the submitted query.
                $description=($doc->getElementsByTagName('title')->item(0)?->textContent??'').' '.rawurldecode($source).' '.rawurldecode($image);
                $rows[]=['url'=>$image,'source'=>$source,'description'=>$description];
                continue;
            }
            $url=trim($doc->getElementsByTagName('url')->item(0)?->textContent??'');
            if(!filter_var($url,FILTER_VALIDATE_URL)||!in_array(parse_url($url,PHP_URL_SCHEME),['http','https'],true))continue;
            $passages=[];foreach($doc->getElementsByTagName('passage') as $p)$passages[]=$p->textContent;
            $rows[]=['url'=>$url,'title'=>$doc->getElementsByTagName('title')->item(0)?->textContent??'','content'=>implode("\n",$passages)];
        }
        return $rows;
    }

    private function extract(array $urls):array {
        // Nested extract calls share the turn budget; never replenish it per batch.
        $budget=max(5,(float)config('catalog-research.read_budget_seconds',45));
        request()->attributes->set('catalog_read_deadline',min(CatalogResearchBudget::deadline(),
            (float)request()->attributes->get('catalog_read_deadline',microtime(true)+$budget)));
        $rows=[];$failures=[];$requested=0;$pending=[];$cached=[];
        foreach(array_unique($urls) as $url){
            CatalogExecution::checkpoint();
            $key='catalog-yandex:extract:v7:'.hash('sha256',$url);
            $entry=Cache::get($key);
            if($entry)$cached[$url]=$entry;
            else $pending[]=$url;
        }
        $reader=app(CatalogOfficialReader::class);
        $fetched=$pending===[]?[]:(method_exists($reader,'readMany')?$reader->readMany($pending):array_combine($pending,array_map(fn($url)=>$reader->read($url),$pending)));
        foreach($pending as $url){
            $requested++;
            $row=$fetched[$url]??null;
            $entry=$row?['result'=>$row]:['failure'=>['url'=>$url,'error'=>'Страница недоступна для чтения.',...(request()->attributes->get('catalog_read_failure.'.hash('sha256',$url),[]))]];
            Cache::put('catalog-yandex:extract:v7:'.hash('sha256',$url),$entry,$row?now()->addHours(6):now()->addMinute());
            $cached[$url]=$entry;
        }
        foreach(array_unique($urls) as $url){
            $entry=$cached[$url]??null;
            if(!$entry)continue;
            if(isset($entry['result']))$rows[]=$entry['result'];else $failures[]=$entry['failure'];
        }
        return ['results'=>$rows,'failed_results'=>$failures,'requested_pages'=>$requested,'cached'=>$requested===0,'usage'=>['credits'=>0],'provider'=>'yandex'];
    }
}
