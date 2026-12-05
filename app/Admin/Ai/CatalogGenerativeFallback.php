<?php
namespace App\Admin\Ai;

use App\Models\Product;
use Illuminate\Support\Facades\{Cache,Http,Storage};

/** Last-resort, cited secondary material. Never promoted to a read-page receipt. */
final class CatalogGenerativeFallback {
    public const NOTICE='Резервный генеративный поиск Яндекса: прямое чтение источников заблокировано защитой. Сведения получены через поисковую выжимку, а не прямое чтение страниц; проверьте их по указанным ссылкам.';
    private function matches(Product $p,string $text):bool {
        $primary=CatalogProductIdentity::primary($p);
        $codes=ctype_digit((string)$p->sku)&&$primary!==$p->sku?[$primary]:[$p->sku,$primary,...CatalogProductIdentity::codes($p)];
        foreach(array_unique($codes) as $code)
            if($code!=='' && CatalogIdentity::matches($code,rawurldecode($text)) && !CatalogIdentity::hasOtherVariants($code,$text))return true;
        return false;
    }
    public function recover(Product $p,array &$state):?array {
        CatalogResearchProgress::restore($p,$state);
        $saved=$state['generative_summaries'][$p->id]??null;
        if(!request()->attributes->get('catalog_description_refresh_sources') && $saved
            && ($saved['identity']??null)===app(CatalogEvidencePolicy::class)->identity($p)
            && \Illuminate\Support\Carbon::parse($saved['retrieved_at'])->greaterThan(now()->subHours(6))){
            $state['generative_research'][$p->id]=['status'=>'cached','cached'=>true,'requests'=>0,'estimated_cost_rub'=>0];return $saved;
        }
        if(!config('catalog-research.generative_fallback',true)||!in_array('yandex',CatalogSearchPolicy::providers(),true)
            ||!CatalogResearch::configured()||!\App\Admin\Descriptions\RegDescriptionGenerator::configured()||app(CatalogDescriptionRecovery::class)->localOnly())return null;
        if($p->specifications || array_filter($state['research_sources']??[],fn($s)=>($s['product_id']??null)===$p->id&&!($s['identity_only']??false)))return null;
        // No fallback for empty results, timeouts, billing errors or mismatched products.
        if(!empty($state['research_results'][$p->id]['diagnostics']))return null;
        $blocks=array_values(array_filter($state['research_access_blocks'][$p->id]??[],function($b)use($p){
            if(($b['reason']??'')!=='antibot'||empty($b['detected_at'])||!CatalogSupplierContext::safeUrl($b['url']??'')||!$this->matches($p,$b['title']??''))return false;
            try{return \Illuminate\Support\Carbon::parse($b['detected_at']??'')->between(now()->subMinutes(10),now()->addMinute());}catch(\Throwable){return false;}
        }));
        if(!$blocks)return null;
        $guard='catalog_generative_attempted.'.$p->id;
        if(request()->attributes->get($guard))return null;
        request()->attributes->set($guard,true);
        $identity=app(CatalogEvidencePolicy::class)->identity($p);
        $key='catalog-generative:v3:'.$identity;
        $record=['reason'=>'antibot','blocked_urls'=>array_column($blocks,'url'),'requests'=>0,'estimated_cost_rub'=>0];
        $lock=Cache::lock($key.':lock',65);
        if(!$lock->get()){$state['generative_research'][$p->id]=[...$record,'status'=>'already_running'];return null;}
        try {
            $cached=request()->attributes->get('catalog_description_refresh_sources')?null:Cache::get($key);
            if(is_array($cached)){$state['generative_research'][$p->id]=[...$record,'status'=>'cached','cached'=>true];$state['generative_summaries'][$p->id]=$cached['summary']??null;CatalogResearchProgress::remember($p,$state);return $cached['summary']??null;}
            $remaining=CatalogResearchBudget::deadline()-microtime(true);
            if($remaining<25){$state['generative_research'][$p->id]=[...$record,'status'=>'insufficient_time'];return null;}
            CatalogExecution::checkpoint();
            $query='Товар: '.$p->name.'. Бренд: '.$p->brand.'. Полный артикул: '.$p->sku.'. Найди сведения для описания этого товара: назначение, особенности, характеристики и совместимость. '
                .'Сначала используй производителя. Не смешивай соседние модели, цвета, объёмы и аппаратные ревизии. Не делай выводов из названия или кода. '
                .'Каждый факт отдельной строкой со ссылками [1], [2] на использованные источники. Для каждого факта, включая нечисловые свойства, нужны производитель или два независимых сайта. Две страницы одного магазина не являются независимыми источниками. '
                .'Не включай цену, наличие, гарантию, комплектность, неподтверждённые преимущества. Если данные противоречат друг другу, опусти спорный факт.';
            $record['requests']=1;$record['estimated_cost_rub']=null;
            // A failed or insufficient answer is cached too: no paid retry loop.
            Cache::put($key,['summary'=>null],now()->addMinutes(10));
            $response=CatalogApiUsage::send('yandex','gen.search','https://searchapi.api.cloud.yandex.net',fn()=>Http::withHeaders(['Authorization'=>'Api-Key '.config('catalog-research.yandex_key')])->acceptJson()
                ->connectTimeout(5)->timeout(min(35,$remaining-15))->withOptions(['allow_redirects'=>false])
                ->post('https://searchapi.api.cloud.yandex.net/v2/gen/search',['folderId'=>config('catalog-research.yandex_folder'),
                    'messages'=>[['role'=>'ROLE_USER','content'=>$query]],'fixMisspell'=>false,'getPartialResults'=>false]));
            $data=strlen($response->body())<=1000000?$response->json():null;
            $summary=$response->successful()&&is_array($data)?$this->parse($p,$data):null;
            $record['http_status']=$response->status();$record['status']=$summary?'ready':'no_usable_answer';
            if($response->successful())$record['estimated_cost_rub']=config('catalog-api-pricing.yandex.generative_rub');
            if(in_array($response->status(),[401,403],true)||$response->status()>=500)$record['estimated_cost_rub']=0;
            $audit=['time'=>now()->toIso8601String(),'product_id'=>$p->id,'identity'=>$identity,'trigger'=>$record,'response'=>$data,'summary'=>$summary];
            Storage::disk('local')->put('catalog-research/'.(string)\Illuminate\Support\Str::uuid().'.enc',encrypt($audit));
            Cache::put($key,['summary'=>$summary],$summary?now()->addHours(6):now()->addMinutes(10));
            $state['generative_research'][$p->id]=$record;
            $state['generative_summaries'][$p->id]=$summary;
            CatalogResearchProgress::remember($p,$state);
            CatalogExecution::checkpoint();
            return $summary;
        }catch(\Throwable $e){CatalogExecution::checkpoint();$state['generative_research'][$p->id]=[...$record,'status'=>'failed'];return null;}
        finally{$lock->release();}
    }
    public function parse(Product $p,array $data):?array {
        // The endpoint may return one object or an array containing its final answer.
        if(array_is_list($data))$data=end($data)?:[];
        if(!empty($data['isAnswerRejected'])||!empty($data['problematicAnswer'])||!empty($data['isBulletAnswer']))return null;
        $text=$data['message']['content']??'';
        if(!is_string($text)||mb_strlen($text)>20000)return null;
        $sources=[];
        foreach($data['sources']??[] as $i=>$s){
            if(!is_array($s)||($s['used']??false)!==true||!CatalogSupplierContext::safeUrl($s['url']??'')
                ||CatalogManufacturer::userContentUrl($s['url'])||!$this->matches($p,$s['title']??''))continue;
            $sources[$i+1]=['url'=>$s['url'],'title'=>mb_substr(strip_tags($s['title']??''),0,200)];
        }
        $claims=[];$used=[];
        foreach(preg_split('/\R/u',$text) as $line){
            if(mb_strlen($line)>1200||str_contains($line,'http')||!preg_match_all('/\[(\d+)\]/',$line,$m))continue;
            $ids=array_values(array_unique(array_map('intval',$m[1])));
            if(array_diff($ids,array_keys($sources)))continue;
            $claim=trim(preg_replace('/\[\d+\]|\*\*/','',$line)," \t*-•");
            if(CatalogIdentity::hasOtherVariants(CatalogProductIdentity::primary($p),$claim))continue;
            if(mb_strlen($claim)<25||preg_match('/не удалось|ничего не нашлось|противореч|гаранти|комплект|цен[аы]|в наличии/iu',$claim))continue;
            $refs=array_intersect_key($sources,array_flip($ids));
            $domains=array_unique(array_map(fn($s)=>CatalogEvidencePolicy::publisher($s['url']),$refs));
            $official=false;
            foreach($refs as $s)if(app(CatalogManufacturer::class)->official($p,$s['url'])){$official=true;break;}
            if(!$official&&count($domains)<2)continue;
            $claims[]=['text'=>$claim,'source_urls'=>array_column($refs,'url')];$used+=$refs;
            if(count($claims)>=12)break;
        }
        if(count($claims)<2)return null;
        return ['kind'=>'yandex_generative_summary','identity'=>app(CatalogEvidencePolicy::class)->identity($p),
            'claims'=>$claims,'sources'=>array_values($used),'retrieved_at'=>now()->toIso8601String(),
            'provenance'=>'Генеративная выжимка Яндекса с указанными им источниками; страницы не прочитаны нашим сервером.'];
    }
}
