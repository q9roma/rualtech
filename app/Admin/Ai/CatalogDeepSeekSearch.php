<?php
namespace App\Admin\Ai;

use App\Admin\Descriptions\DescriptionProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{Cache,Http,Storage};

/** Explicit Search/Fetch only: generated summaries never become read-page evidence. */
final class CatalogDeepSeekSearch
{
    public function post(string $path,array $body): array {
        if(!CatalogSearchPolicy::configured('deepseek'))throw new DescriptionProviderException('Поиск DeepSeek не настроен.');
        if($path==='extract')return $this->extract($body['urls']??[]);
        if($path!=='search'||!empty($body['include_images']))throw new DescriptionProviderException('Этот метод поиска DeepSeek не поддерживается.');
        $query=trim((string)($body['query']??''));
        // Do not cut identifiers. Long callers supply a concise identity query.
        if(mb_strlen($query)>128)$query=trim((string)request()->attributes->get('catalog_search_identity_query',''));
        if($query===''||mb_strlen($query)>128)throw new DescriptionProviderException('Запрос DeepSeek должен содержать от 1 до 128 символов без обрезки артикула.');
        $domains=fn($rows)=>array_values(array_filter($rows,fn($d)=>is_string($d)&&preg_match('/^[a-z0-9.-]+$/i',$d)));
        $included=$domains($body['include_domains']??[]);$excluded=$domains($body['exclude_domains']??[]);
        $filter=$included?' '.implode(' OR ',array_map(fn($d)=>'site:'.$d,$included)):'';
        foreach($excluded as $domain)$filter.=' -site:'.$domain;
        // Keep a whole domain constraint when possible. Domain filtering below is authoritative.
        if(mb_strlen($query.$filter)<=128)$query.=$filter;
        $payload=['query'=>$query,'count'=>max(1,min(50,(int)($body['max_results']??5))),'need_content'=>false];
        $key='catalog-deepseek:search:v1:'.hash('sha256',json_encode([$payload,$included,$excluded,hash('sha256',(string)config('catalog-research.deepseek_key'))]));
        if(!request()->attributes->get('catalog_description_refresh_sources')&&($saved=Cache::get($key)))return [...$saved,'cached'=>true,'search_requests'=>0];
        $data=$this->send('search',$payload);$rows=[];
        if(!isset($data['results'])||!is_array($data['results']))throw new DescriptionProviderException('Некорректная выдача DeepSeek.');
        foreach(array_slice($data['results'],0,50) as $row){
            if(!is_array($row)||!is_string($row['url']??null)||!CatalogSupplierContext::safeUrl($row['url']))continue;
            $host=strtolower(parse_url($row['url'],PHP_URL_HOST)??'');
            $matches=fn($d)=>$host===strtolower($d)||str_ends_with($host,'.'.strtolower($d));
            if(($included&&!array_filter($included,$matches))||array_filter($excluded,$matches))continue;
            $rows[]=['url'=>$row['url'],'title'=>mb_substr((string)($row['title']??''),0,500),
                'content'=>mb_substr((string)($row['snippet']??''),0,1500),'search_provider'=>'deepseek'];
        }
        $result=['results'=>$rows,'provider'=>'deepseek','search_requests'=>1,'cached'=>false,'usage'=>['credits'=>0]];
        Cache::put($key,$result,now()->addMinutes(10));return $result;
    }

    private function send(string $method,array $payload): array {
        CatalogExecution::checkpoint();
        $timeout=min($method==='search'?15:8,CatalogResearchBudget::deadline()-microtime(true),
            (float)request()->attributes->get('catalog_search_provider_deadline',INF)-microtime(true));
        if($timeout<1)throw new CatalogResearchLimit('time_limit');
        if($method==='search')CatalogResearchBudget::beforeSearch();
        $endpoint='https://api.deepseek.com/v1/tools/'.$method;
        if($method==='fetch')request()->attributes->set('catalog_deepseek_fetch_attempts',(int)request()->attributes->get('catalog_deepseek_fetch_attempts',0)+1);
        try{
            $response=CatalogApiUsage::send('deepseek',$method==='search'?'web.search':'web.fetch',$endpoint,
                fn()=>Http::withToken((string)config('catalog-research.deepseek_key'))->acceptJson()->asJson()
                    ->connectTimeout(min(5,$timeout))->timeout($timeout)->withOptions(['allow_redirects'=>false])->post($endpoint,$payload));
        }catch(ConnectionException $e){CatalogExecution::checkpoint();throw new DescriptionProviderException('DeepSeek: соединение поиска недоступно или истекло время ожидания.',0,$e);}
        CatalogExecution::checkpoint();
        if(!$response->successful())throw new DescriptionProviderException('DeepSeek: ошибка поиска/чтения (HTTP '.$response->status().').',$response->status());
        if(strlen($response->body())>2000000||!is_array($data=$response->json()))throw new DescriptionProviderException('Некорректный ответ поиска DeepSeek.');
        return $data;
    }

    private function extract(array $urls): array {
        $rows=[];$failed=[];$before=(int)request()->attributes->get('catalog_deepseek_fetch_attempts',0);
        foreach(array_slice(array_unique($urls),0,6) as $url){
            CatalogExecution::checkpoint();
            if(!is_string($url)||!CatalogSupplierContext::safeUrl($url))continue;
            $key='catalog-deepseek:fetch:v1:'.hash('sha256',$url);
            if(!request()->attributes->get('catalog_description_refresh_sources')&&($saved=Cache::get($key))){$rows[]=$saved;continue;}
            try{
                $data=$this->send('fetch',['url'=>$url]);
                if(!is_string($data['content']??null)||trim($data['content'])==='')throw new DescriptionProviderException('DeepSeek не вернул текст страницы.');
                $row=['url'=>$url,'raw_content'=>mb_substr($data['content'],0,100000),'fetched_at'=>now()->toIso8601String(),
                    'site_identity'=>['title'=>mb_substr((string)($data['title']??''),0,500)],
                    'retrieval'=>['method'=>'deepseek_fetch','provider'=>'deepseek','final_url'=>$url]];
                // Store a real read receipt, never the search snippet or generated summary.
                Cache::put($key,$row,now()->addHours(6));$rows[]=$row;
                Storage::disk('local')->put('catalog-research/'.(string)\Illuminate\Support\Str::uuid().'.enc',encrypt([
                    'time'=>$row['fetched_at'],'endpoint'=>'deepseek_fetch','request'=>['urls'=>[$url]],'http_status'=>200,'response'=>['results'=>[$row]]]));
            }catch(DescriptionProviderException $e){$failed[]=['url'=>$url,'reason'=>'deepseek_fetch_failed','http_status'=>$e->getCode(),'error'=>$e->getMessage()];}
        }
        $requested=(int)request()->attributes->get('catalog_deepseek_fetch_attempts',0)-$before;
        return ['results'=>$rows,'failed_results'=>$failed,'requested_pages'=>$requested,'cached'=>$requested===0&&$failed===[],'usage'=>['credits'=>0],'provider'=>'deepseek'];
    }
}
