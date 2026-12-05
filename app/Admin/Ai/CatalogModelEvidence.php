<?php
namespace App\Admin\Ai;
use App\Models\Product;
final class CatalogModelEvidence {
    public static function norm(string $s):string {return trim(preg_replace('/[^a-z0-9]+/',' ',strtolower(str_replace(['™','‑'],['','-'],$s))));}
    public static function modelName(Product $p):string {
        $name=preg_replace(CatalogIdentity::pattern((string)$p->sku),'',(string)$p->name);
        if(!preg_match('/'.preg_quote((string)$p->brand,'/').'[a-z0-9 \-]+/i',$name,$m))return '';
        return trim(preg_replace('/\s+(?:black|white|grey|gray|red|blue|silver)$/','',self::norm($m[0])));
    }
    private static function host(string $url):string {
        $host=strtolower(parse_url($url,PHP_URL_HOST)??'');$parts=explode('.',$host);
        return implode('.',array_slice($parts,preg_match('/\.(?:co|com|net|org)\.[a-z]{2}$/',$host)?-3:-2));
    }
    public static function validBridge(Product $p,array $source):bool {
        if(($source['evidence_version']??null)===4&&in_array($source['identity_basis']??'', ['catalog_identifier_in_manufacturer_document','catalog_identifier_in_read_document'],true)){
            $code=$source['model_name']??'';
            if(ctype_digit((string)$p->sku)&&preg_match_all('/(?:артикул|sku|product code)\s*[:|*\s]*\b(\d{4,})\b/iu',$source['text']??'',$identifiers)
                &&array_filter($identifiers[1],fn($value)=>$value!==$p->sku))return false;
            return (($source['official']??false)||ctype_digit((string)$p->sku)||$code===CatalogProductIdentity::unbrandedSku($p))&&in_array($code,CatalogProductIdentity::codes($p),true)
                &&(!ctype_digit((string)$p->sku)||$code===CatalogProductIdentity::primary($p))
                &&($source['verified_identifier']??'')===$p->sku&&CatalogIdentity::matches($code,$source['text']??'')
                &&!CatalogIdentity::hasOtherVariants($code,$source['text']??'');
        }
        if(($source['evidence_version']??null)===3 && ($source['identity_basis']??'')==='catalog_model_and_official_heading'){
            $code=$source['model_name']??'';
            return in_array($code,self::modelCodes($p),true) && ($source['verified_identifier']??'')===$p->sku
                && preg_match('/(?<![\pL\pN])'.preg_quote($code,'/').'(?![\pL\pN])/iu',rawurldecode($source['url']??''))
                && CatalogIdentity::matches($code,$source['title']??'')
                && CatalogIdentity::matches($code,$source['text']??'')
                && !CatalogIdentity::hasOtherVariants($code,$source['text']??'');
        }
        $model=self::modelName($p);
        if(($source['evidence_version']??null)!==2||($source['identity_basis']??'')!=='two_read_sources_sku_model'||$model===''||self::norm(basename(rtrim(parse_url($source['url']??'',PHP_URL_PATH)??'','/')))!==$model||($source['model_name']??'')!==$model
            ||($source['verified_identifier']??'')!==$p->sku||!str_contains(self::norm($source['text']??''),$model))return false;
        $hosts=[];foreach($source['identity_sources']??[] as $proof){
            if(!CatalogSupplierContext::safeUrl($proof['url']??'')||empty($proof['fetched_at'])||!CatalogIdentity::matches($p->sku,$proof['quote']??'')
                ||!str_contains(self::norm($proof['quote']),$model))return false;
            try{$date=\Illuminate\Support\Carbon::parse($proof['fetched_at']);if($date->isAfter(now()->addMinute())||$date->isBefore(now()->subDays(config('catalog-knowledge.ttl_days',90))))return false;}catch(\Throwable){return false;}
            $hosts[self::host($proof['url'])]=true;
        }return count($hosts)>=2;
    }
    public static function modelCodes(Product $p):array {
        return CatalogProductIdentity::codes($p);
    }
    public function bindCatalogModel(Product $p,array $source,string $code):?array {
        $source=[...$source,'text'=>$this->clean($source['text']),'model_name'=>$code,'verified_identifier'=>$p->sku,
            'identity_basis'=>($source['official']??false)?'catalog_identifier_in_manufacturer_document':'catalog_identifier_in_read_document','evidence_version'=>4,'scope'=>'model_common'];
        return self::validBridge($p,$source)?$source:null;
    }
    private function clean(string $text):string {
        $text=preg_split('/FAQS|Frequently Asked Questions|We.ve Got You Covered|RELATED PRODUCTS|С этим товаром/iu',$text)[0];
        $lines=[];$comparison=false;
        foreach(preg_split('/\R/u',$text) as $line){
            if(str_contains($line,'|')&&preg_match('/competitor|comparison|конкурент/i',$line))$comparison=true;
            if($comparison&&str_contains($line,'|')){
                $cells=array_map('trim',explode('|',trim($line,'| ')));
                if(count($cells)>=3 && !preg_match('/^[- ]+$/',$cells[0]))$lines[]='| '.$cells[0].' | '.$cells[1].' |';
                continue;
            }
            if(trim($line)!==''&&!str_contains($line,'|'))$comparison=false;
            if(preg_match('/warranty|guarantee|layout|AZERTY|QWERTY|ENG.US|bundle|included|комплект|гарант|расклад|Starting from|Shop now|Store Credit|country|location|Sign up|newsletter|Buy now/i',$line))continue;
            $lines[]=$line;
        }return mb_substr(trim(implode("\n",$lines)),0,6000);
    }
    public function search(Product $p,array &$state,callable $post):array {
        $model=self::modelName($p);$official=$state['research_model_candidates']??[];
        $roots=app(CatalogManufacturer::class)->domains($p);
        $found=$post('search',['query'=>'"'.$p->sku.'" '.trim($p->brand.' '.str_ireplace($p->brand,'',$model)),
            'search_depth'=>'basic','max_results'=>8,'include_answer'=>false,'include_raw_content'=>false,'include_usage'=>true,'auto_parameters'=>false,'exclude_domains'=>$roots]);
        $candidates=[];$hosts=[];
        foreach(array_slice($found['results']??[],0,8) as $r){
            $url=explode('#',(string)($r['url']??''),2)[0];if(!CatalogSupplierContext::safeUrl($url))continue;
            $host=strtolower(parse_url($url,PHP_URL_HOST));if(array_filter($roots,fn($d)=>$host===$d||str_ends_with($host,'.'.$d)))continue;
            $label=strip_tags(($r['title']??'').' '.($r['content']??''));
            if(!CatalogIdentity::matches($p->sku,rawurldecode($url).' '.$label) && ($model===''||!str_contains(self::norm($label),$model)))continue;
            $domain=self::host($url);if(isset($hosts[$domain]))continue;$hosts[$domain]=true;
            $candidates[$url]=['id'=>substr(hash('sha256',$url),0,16),'url'=>$url,'title'=>mb_substr(strip_tags($r['title']??''),0,200),'match'=>'candidate','official'=>false,'read_status'=>'requested'];
            if(count($candidates)>=4)break;
        }
        $requestedCount=count($candidates);
        $extracted=$candidates?$post('extract',['urls'=>array_keys($candidates),'extract_depth'=>'basic','format'=>'markdown','timeout'=>4,'include_usage'=>true]):[];
        $proofs=[];
        foreach($extracted['results']??[] as $row){$url=$row['url']??'';if(!isset($candidates[$url]))continue;
            $text=strip_tags($row['raw_content']??'');$candidates[$url]['read_status']='read_unconfirmed';$candidates[$url]['fetched_at']=$row['fetched_at']??null;
            if(!preg_match(CatalogIdentity::pattern($p->sku),$text,$match,PREG_OFFSET_CAPTURE)||$model===''||!str_contains(self::norm($text),$model))continue;
            // Keep whole evidence lines: a character cutoff can manufacture a rival partial SKU.
            $quote='';$lines=preg_split('/\R/u',$text);
            foreach($lines as $i=>$line){
                if(!CatalogIdentity::matches($p->sku,$line))continue;
                foreach([$line,implode("\n",array_slice($lines,max(0,$i-2),5))] as $window){
                    if(mb_strlen($window)<=1600 && str_contains(self::norm($window),$model)){$quote=$window;break 2;}
                }
            }
            if($quote===''){$candidates[$url]['rejection']='model_and_sku_not_in_same_evidence_block';continue;}
            // A nearby rival SKU is ambiguous, even if the requested code is also present.
            if(preg_match('/^([A-Za-z]+\d+)/',$p->sku,$family)){
                preg_match_all('/(?<![a-z0-9])'.preg_quote($family[1],'/').'[a-z0-9._\/-]+/i',$quote,$codes);
                if(array_filter($codes[0],fn($code)=>strcasecmp(rtrim($code,'.'),$p->sku)!==0))continue;
            }
            $proofs[]=['url'=>$url,'title'=>$candidates[$url]['title'],'quote'=>$quote,'fetched_at'=>$row['fetched_at']??null];
            $candidates[$url]['match']='sku_model_identity';$candidates[$url]['read_status']='read';
        }
        foreach($extracted['failed_results']??[] as $failure)if(isset($candidates[$failure['url']??''])){$candidates[$failure['url']]['read_status']='failed';$candidates[$failure['url']]['rejection']='extract_failed';}
        $verified=[];
        foreach($official as $source){
            $source['evidence_version']=2;$source['text']=$this->clean($source['text']);$source['model_name']=$model;$source['identity_basis']='two_read_sources_sku_model';
            $source['identity_sources']=$proofs;$source['verified_identifier']=$p->sku;$source['scope']='model_common';
            if(!self::validBridge($p,$source))continue;
            $source['identity_fingerprint']=app(CatalogKnowledge::class)->identity($p);$source['unambiguous_identity']=true;$source['narrative_present']=true;
            $id=substr(hash('sha256',$source['url']),0,16);$verified[$id]=$source;
            $candidates[$source['url']]=['id'=>$id,'url'=>$source['url'],'title'=>$source['title'],'official'=>true,'match'=>'corroborated_model','read_status'=>'read','excerpt'=>$source['text'],'identity_sources'=>$proofs,'fetched_at'=>$source['fetched_at']];
        }
        $state['research_sources']=$verified;$state['research_attempts'][$p->id]=['status'=>$verified?'matched':'candidates'];
        $a=$found['usage']['credits']??null;$b=$extracted['usage']['credits']??($candidates?null:0);
        return ['kind'=>'sources','status'=>$verified?'matched':'candidates','sources'=>array_values($candidates),'usage'=>[
            'search_requests'=>($found['cached']??false)?0:1,'extract_requests'=>($extracted&&!($extracted['cached']??false))?1:0,
            'requested_pages'=>$extracted['requested_pages']??(($extracted['cached']??false)?0:$requestedCount),'returned_pages'=>count($extracted['results']??[]),'failed_pages'=>count($extracted['failed_results']??[]),
            'reported_credits'=>is_numeric($a)&&is_numeric($b)?$a+$b:null],
            'note'=>$verified?'Полный артикул связан с точной моделью по двум независимо прочитанным сайтам. Использованы общие свойства прочитанной официальной страницы; региональная комплектация и гарантия не подтверждены.':'Не подтверждена связь полного артикула с точной официальной моделью по двум независимым прочитанным сайтам.'];
    }
}
