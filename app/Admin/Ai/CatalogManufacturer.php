<?php
namespace App\Admin\Ai;

use App\Models\Product;
use Illuminate\Support\Facades\{Cache,Http,Storage};

/** Discover ownership independently of the product page and the language model. */
final class CatalogManufacturer {
    private function context(Product $p):string {return hash('sha256',self::name((string)$p->brand).'|'.mb_strtolower((string)($p->category?:$p->name)));}
    private static function name(string $name):string {
        $name=mb_strtolower(trim($name));
        $name=preg_replace('/\b(?:incorporated|inc|corporation|corp|limited|ltd|company|co|technology|technologies)\b\.?/u','',$name);
        return preg_replace('/[^\pL\pN]/u','',$name);
    }
    public function proof(Product $p):array {
        $brand=self::name((string)$p->brand);if($brand==='')return [];
        $key='catalog-manufacturer:v3:'.$this->context($p);
        $cached=Cache::get($key);if(is_array($cached))return $cached;
        $proof=[];
        try {
            $search=$this->get(['action'=>'wbsearchentities','search'=>$p->brand,'language'=>'en','limit'=>5]);
            $ids=[];foreach($search['search']??[] as $row)if(preg_match('/company|manufacturer|brand|business|corporation|компани|производител/iu',$row['description']??'')
                && (self::name($row['label']??'')===$brand || self::name($row['match']['text']??'')===$brand))$ids[]=$row['id'];
            if($ids){
                $data=$this->get(['action'=>'wbgetentities','ids'=>implode('|',$ids),'props'=>'claims|labels|aliases','languages'=>'en|ru']);
                $matches=[];
                foreach($data['entities']??[] as $id=>$entity){
                    $names=array_column($entity['labels']??[],'value');
                    foreach($entity['aliases']??[] as $aliases)$names=[...$names,...array_column($aliases,'value')];
                    if(!array_filter($names,fn($n)=>self::name($n)===$brand))continue;
                    $domains=[];
                    foreach($entity['claims']['P856']??[] as $claim){
                        if(($claim['rank']??'')==='deprecated')continue;
                        $url=$claim['mainsnak']['datavalue']['value']??'';
                        if(!is_string($url))continue;
                        $url=preg_replace('/^http:/','https:',$url);
                        if(!CatalogSupplierContext::safeUrl($url))continue;
                        $domains[]=preg_replace('/^www\./','',strtolower(parse_url($url,PHP_URL_HOST)));
                    }
                    if($domains)$matches[$id]=array_values(array_unique($domains));
                }
                // Ambiguous company names require further evidence, never an arbitrary first hit.
                if(count($matches)===1){
                    $proof=['brand'=>$brand,'context'=>$this->context($p),'entity'=>array_key_first($matches),'domains'=>reset($matches),'verified_at'=>now()->toIso8601String(),'method'=>'wikidata_official_website'];
                    $proof['signature']=$this->signature($proof);
                    Storage::disk('local')->put('catalog-research/'.(string)\Illuminate\Support\Str::uuid().'.enc',encrypt(['endpoint'=>'manufacturer_identity','proof'=>$proof,'response'=>$data]));
                }
            }
        }catch(\Throwable){CatalogExecution::checkpoint();}
        Cache::put($key,$proof,$proof?now()->addDays(30):now()->addMinutes(5));
        return $proof;
    }
    private function get(array $query):array {
        CatalogExecution::checkpoint();
        $remaining=(float)request()->attributes->get('catalog_ai_deadline',microtime(true)+5)-microtime(true);
        if($remaining<1)return [];
        $response=CatalogApiUsage::send('wikidata','identity','https://www.wikidata.org',fn()=>Http::withHeaders(['User-Agent'=>'AltechCatalogResearch/1.0 (manufacturer website verification)'])->acceptJson()
            ->connectTimeout(2)->timeout(min(5,$remaining))->withOptions(['allow_redirects'=>false])
            ->get('https://www.wikidata.org/w/api.php',[...$query,'format'=>'json']));
        if(!$response->successful()||strlen($response->body())>1000000){
            request()->attributes->set('catalog_manufacturer_service_error',['code'=>'identity_service_unavailable','http_status'=>$response->status()]);
            return [];
        }
        return $response->json()??[];
    }
    private function signature(array $proof):string {unset($proof['signature']);return hash_hmac('sha256',json_encode($proof),(string)config('app.key'));}
    public function discover(Product $p,callable $post):array {
        if($this->domains($p))return [];
        $brand=self::name((string)$p->brand);if($brand==='')return [];$attempt='catalog-manufacturer:discovery:v10:'.$this->context($p);
        if(Cache::has($attempt))return [];
        $usage=['search_requests'=>0,'extract_requests'=>0,'requested_pages'=>0,'returned_pages'=>0,'failed_pages'=>0,'reported_credits'=>0];
        try {
            $query=trim($p->brand.' '.$p->category);
            $query=mb_substr($query,0,220).(preg_match('/[а-я]/iu',$query)?' производитель официальный сайт':' manufacturer official website');
            $found=$post('search',['query'=>$query,'max_results'=>6,'search_depth'=>'basic','include_raw_content'=>false,'include_answer'=>false,'include_usage'=>true]);
            $usage['search_requests']=empty($found['cached'])?1:0;$usage['reported_credits']=$found['usage']['credits']??0;
            foreach($found['results']??[] as $row){
                $url=preg_replace('/^http:/','https:',$row['url']??'');$host=preg_replace('/^www\./','',strtolower(parse_url($url,PHP_URL_HOST)??''));
                // A matching domain is only a discovery hint, never proof of ownership.
                if(!CatalogSupplierContext::safeUrl($url)||strlen($brand)<3||!str_starts_with(self::name(explode('.',$host)[0]),$brand))continue;
                if($this->verifyWebsite($p,$host,$post,$usage))return $usage;
                break;
            }
            $urls=[];
            foreach($found['results']??[] as $row){
                $url=preg_replace('/^http:/','https:',$row['url']??'');
                if(CatalogSupplierContext::safeUrl($url)&&str_contains(self::name($row['title']??''),$brand))$urls[]=$url;
            }
            if(!$urls)return $usage;
            $read=$post('extract',['urls'=>array_slice(array_values(array_unique($urls)),0,4),'extract_depth'=>'basic','format'=>'markdown','timeout'=>4,'include_usage'=>true]);
            $usage['extract_requests']=empty($read['cached'])?1:0;$usage['requested_pages']=$read['requested_pages']??0;
            $usage['returned_pages']=count($read['results']??[]);$usage['failed_pages']=count($read['failed_results']??[]);$usage['reported_credits']+=$read['usage']['credits']??0;
            $references=[];
            foreach($read['results']??[] as $row){
                if(!in_array($row['url']??'',$urls,true))continue;
                $text=$row['raw_content']??'';if(!str_contains(self::name(mb_substr($text,0,20000)),$brand))continue;
                foreach(preg_split('/\R/u',$text) as $line){
                    if(!preg_match('/(?:official\s+(?:web)?site|website|официальный\s+сайт)\s*[*\]|:\s]{0,100}(?:\[[^\]]*\]\()?\s*(https?:\/\/[^\s)<>]+)/iu',$line,$match))continue;
                    $url=rtrim(preg_replace('/^http:/','https:',$match[1]),'.');if(!CatalogSupplierContext::safeUrl($url))continue;
                    $host=preg_replace('/^www\./','',strtolower(parse_url($url,PHP_URL_HOST)));
                    $refHost=preg_replace('/^www\./','',strtolower(parse_url($row['url'],PHP_URL_HOST)));
                    if($refHost===$host||str_ends_with($refHost,'.'.$host)||str_ends_with($host,'.'.$refHost))continue;
                    // Count independent registrable domains, not two subdomains of one publisher.
                    $parts=explode('.',$refHost);$publisher=implode('.',array_slice($parts,preg_match('/\.(?:co|com|org|net)\.[a-z]{2}$/',$refHost)?-3:-2));
                    $references[$host][$publisher]=['url'=>$row['url'],'quote'=>mb_substr($line,0,1500),'fetched_at'=>$row['fetched_at']??now()->toIso8601String()];
                }
            }
            $confirmed=array_filter($references,fn($refs)=>count($refs)>=2);
            if($confirmed){
                $proof=['brand'=>$brand,'context'=>$this->context($p),'domains'=>array_keys($confirmed),'references'=>$confirmed,'verified_at'=>now()->toIso8601String(),'method'=>'two_read_website_references'];
                $proof['signature']=$this->signature($proof);
                Cache::put('catalog-manufacturer:v3:'.$this->context($p),$proof,now()->addDays(30));
                Storage::disk('local')->put('catalog-research/'.(string)\Illuminate\Support\Str::uuid().'.enc',encrypt(['endpoint'=>'manufacturer_identity','proof'=>$proof]));
            }
        }catch(\Throwable){CatalogExecution::checkpoint();}
        finally{Cache::put($attempt,true,now()->addMinutes(5));}
        return $usage;
    }
    private function verifyWebsite(Product $p,string $host,callable $post,array &$usage):bool {
        $found=$post('search',['query'=>$host,'search_depth'=>'basic','max_results'=>10,'include_raw_content'=>false,'include_answer'=>false,'include_usage'=>true]);
        $usage['search_requests']+=empty($found['cached'])?1:0;$usage['reported_credits']+=$found['usage']['credits']??0;
        // Search snippets rank reference candidates only; ownership still requires
        // the actual reference and the corporate site's identity to be read.
        $referenceHint=fn($r)=>preg_match('/сайт производителя|официальный сайт|official (?:web)?site|website/iu',$r['content']??'');
        if(!array_filter($found['results']??[],$referenceHint)){
            $extra=$post('search',['query'=>trim($p->brand).' "сайт производителя"','max_results'=>10,'search_depth'=>'basic','include_raw_content'=>false,'include_answer'=>false,'include_usage'=>true]);
            $usage['search_requests']+=empty($extra['cached'])?1:0;$usage['reported_credits']+=$extra['usage']['credits']??0;
            $found['results']=[...($found['results']??[]),...($extra['results']??[])];
        }
        usort($found['results'],fn($a,$b)=>((int)(bool)$referenceHint($b))<=>((int)(bool)$referenceHint($a)));
        $urls=[];$brand=self::name((string)$p->brand);
        foreach($found['results']??[] as $row){$url=$row['url']??'';$other=strtolower(parse_url($url,PHP_URL_HOST)??'');
            if(CatalogSupplierContext::safeUrl($url)&&$other!==$host&&!str_ends_with($other,'.'.$host)&&str_contains(self::name($row['title']??''),$brand))$urls[]=$url;
        }
        if(!$urls)return false;
        $urls=array_slice(array_values(array_unique($urls)),0,4);
        $read=$post('extract',['urls'=>$urls,'extract_depth'=>'basic','format'=>'markdown','timeout'=>4,'include_usage'=>true]);
        $usage['extract_requests']+=empty($read['cached'])?1:0;$usage['requested_pages']+=$read['requested_pages']??0;$usage['returned_pages']+=count($read['results']??[]);$usage['failed_pages']+=count($read['failed_results']??[]);$usage['reported_credits']+=$read['usage']['credits']??0;
        $rows=$read['results']??[];
        $failures=$read['failed_results']??[];usort($failures,fn($a,$b)=>array_search($a['url']??'',$urls,true)<=>array_search($b['url']??'',$urls,true));
        foreach(array_slice($failures,0,1) as $failed)if(in_array($failed['url']??'',$urls,true)){
            $page=app(CatalogOfficialReader::class)->read($failed['url']);if($page)$rows[]=$page;
        }
        $reference=null;
        foreach($rows as $row){
            if(!in_array($row['url']??'',$urls,true))continue;
            $text=$row['raw_content']??'';if(!str_contains(self::name(mb_substr($text,0,20000)),$brand))continue;
            $pattern='/(?:official\s+(?:web)?site|website|(?:официальный\s+)?сайт(?:\s+производителя)?)\s*[*\]|:\s]{0,100}(?:\[[^\]]*\]\()?\s*(?:https?:\/\/)?(?:www\.)?'.preg_quote($host,'/').'(?:\/|(?=[\s)|]|$))/iu';
            $matched=preg_match($pattern,$text,$match);
            // A published brand logo can identify its original website and author explicitly.
            if(!$matched && preg_match('/\|\s*(?:Author|Автор)\s*\|\s*([^|\r\n]+)\|/iu',$text,$author)
                && self::name($author[1])===$brand && preg_match('/logo|логотип/iu',$text)){
                $matched=preg_match('/\|\s*(?:Source|Источник)\s*\|\s*<?https?:\/\/(?:www\.)?'.preg_quote($host,'/').'\/?[>\s]*\|/iu',$text,$match);
                if($matched)$match[0].="\n".$author[0];
            }
            if($matched){$reference=['url'=>$row['url'],'quote'=>$match[0],'fetched_at'=>$row['fetched_at']??now()->toIso8601String()];break;}
        }
        if(!$reference)return false;
        $home=app(CatalogOfficialReader::class)->read('https://'.$host);
        if(!$home||!str_contains(self::name($home['site_identity']['title']??''),$brand)
            ||(!str_contains(self::name($home['site_identity']['copyright']??''),$brand)
                &&!preg_match('/ООО|АО\b|\b(?:inc|ltd|limited|company|corp|gmbh)\b/iu',$home['site_identity']['copyright']??'')))return false;
        $proof=['brand'=>$brand,'context'=>$this->context($p),'domains'=>[$host],'references'=>[$reference],
            'site_identity'=>$home['site_identity'],'verified_at'=>now()->toIso8601String(),'method'=>'read_reference_and_corporate_website'];
        $proof['signature']=$this->signature($proof);Cache::put('catalog-manufacturer:v3:'.$this->context($p),$proof,now()->addDays(30));
        Storage::disk('local')->put('catalog-research/'.(string)\Illuminate\Support\Str::uuid().'.enc',encrypt(['endpoint'=>'manufacturer_identity','proof'=>$proof,'reference_pages'=>$rows,'website'=>$home]));
        return true;
    }
    public function domains(Product $p):array {
        // Optional deployment/test overrides; production needs no brand/domain catalogue.
        $override=config('catalog-research.official_domains.'.mb_strtolower((string)$p->brand),[]);
        return $override?:($this->proof($p)['domains']??[]);
    }
    public function official(Product $p,string $url,array $proof=[]):bool {
        if(!CatalogSupplierContext::safeUrl($url)||self::userContentUrl($url))return false;
        $host=strtolower(parse_url($url,PHP_URL_HOST)??'');
        $domains=[];
        try {
            if(($proof['brand']??'')===self::name((string)$p->brand)&&($proof['context']??'')===$this->context($p)&&hash_equals($this->signature($proof),$proof['signature']??'')
                && \Illuminate\Support\Carbon::parse($proof['verified_at'])->between(now()->subDays(90),now()->addMinute()))$domains=$proof['domains'];
        }catch(\Throwable){}
        $domains=$domains?:$this->domains($p);
        return (bool)array_filter($domains,fn($domain)=>$host===$domain||str_ends_with($host,'.'.$domain));
    }
    public static function userContentUrl(string $url):bool {
        $host=strtolower(parse_url($url,PHP_URL_HOST)??'');
        $path=rawurldecode(parse_url($url,PHP_URL_PATH)??'');
        return (bool)(preg_match('/(?:^|\.)(?:community|techcommunity|forum|forums|insider|answers)\./',$host)
            ||preg_match('~/(?:community|forums?|discussions?)(?:/|$)|/answers/questions/~i',$path));
    }
}
