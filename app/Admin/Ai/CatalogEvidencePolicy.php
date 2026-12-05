<?php
namespace App\Admin\Ai;

use App\Models\Product;
use Illuminate\Support\Carbon;

/** The sole admission policy for evidence consumed by descriptions and specifications. */
final class CatalogEvidencePolicy {
    public static function publisher(string $url):string {
        $host=strtolower(parse_url($url,PHP_URL_HOST)??'');$parts=explode('.',$host);
        return implode('.',array_slice($parts,preg_match('/\.(?:co|com|net|org)\.[a-z]{2}$/',$host)?-3:-2));
    }
    public function identity(Product $p):string {
        return hash('sha256',json_encode(array_map(fn($v)=>mb_strtolower(trim(preg_replace('/\s+/u',' ',(string)$v))),[$p->brand,$p->sku,$p->name]),JSON_UNESCAPED_UNICODE));
    }
    public function isolated(Product $p,array $s):bool {
        $text=$s['text']??'';$sku=(string)$p->sku;
        if(($s['scope']??'')==='model_common')return CatalogModelEvidence::validBridge($p,$s);
        if(!CatalogIdentity::matches($sku,$text)){
            if(($s['identity_basis']??'')!=='official_sku_url_and_matching_heading'||empty($s['identity_quote'])
                ||!preg_match('/(?<![\pL\pN])'.preg_quote($sku,'/').'(?![\pL\pN])/iu',rawurldecode($s['url']??'')))return false;
            $normal=fn($v)=>trim(preg_replace('/[^\pL\pN]+/u',' ',mb_strtolower($v)));
            $heading=$normal(str_ireplace($sku,'',explode('|',$s['title']??'')[0]));
            if(mb_strlen($heading)<12||count(explode(' ',$heading))<3||!str_contains($normal($s['identity_quote']),$heading))return false;
        }
        return !CatalogIdentity::hasOtherVariants($sku,$text);
    }
    public function substantive(Product $p,string $text):bool {
        $schema=app(CatalogSpecificationSchema::class);
        foreach(CatalogEvidenceConsensus::rows($text) as $row)if(!$schema->isCoreField($p,$row['label'],$row['value']))return true;
        $text=preg_replace('/!?\[[^\]]*\]\([^)]*\)|https?:\/\/\S+/u','',$text);
        foreach(preg_split('/\R/u',$text) as $line){
            $line=trim(str_ireplace([(string)$p->sku,(string)$p->brand,(string)$p->name],'',$line)," \t#|:-");
            if(mb_strlen($line)>=20&&!str_starts_with($line,'|')&&preg_match('/\pL/u',$line))return true;
        }
        return false;
    }
    private function payload(array $s,?string $version=null):array {
        $keys=['product_id','sku','url','title','text','scope','official','verified_identifier','identity_basis','identity_quote',
            'identity_only','identity_fingerprint','fetched_at','model_name','identity_sources','evidence_version','manufacturer_proof','corroboration'];
        $payload=['policy'=>$version??config('catalog-knowledge.verifier_version')];foreach($keys as $key)$payload[$key]=$s[$key]??null;
        // Optional on historical receipts; new retrieval provenance is sealed too.
        foreach(['retrieval','search_provider'] as $key)if(array_key_exists($key,$s))$payload[$key]=$s[$key];
        return $payload;
    }
    private function sign(array $s):string {return hash_hmac('sha256',json_encode($this->payload($s),JSON_UNESCAPED_UNICODE),(string)config('app.key'));}
    public function sealed(array $s):bool {return isset($s['evidence_seal'])&&is_string($s['evidence_seal'])&&hash_equals($this->sign($s),$s['evidence_seal']);}
    /** Authenticate an old receipt before re-running the current admission rules. */
    public function upgradeReceipt(array $source,string $version):?array {
        if($version===config('catalog-knowledge.verifier_version'))return $source;
        if($version!=='evidence-contract-v5'||config('catalog-knowledge.verifier_version')!=='evidence-contract-v6')return null;
        $seal=$source['evidence_seal']??null;
        $expected=hash_hmac('sha256',json_encode($this->payload($source,$version),JSON_UNESCAPED_UNICODE),(string)config('app.key'));
        if(!is_string($seal)||!hash_equals($expected,$seal))return null;
        unset($source['evidence_seal']);
        return $source;
    }
    public function bundle(array $sources):array {
        uasort($sources,fn($a,$b)=>(($a['identity_only']??false)?2:(($a['official']??false)?0:1))<=>(($b['identity_only']??false)?2:(($b['official']??false)?0:1)));
        $result=[];$used=0;$urls=[];
        foreach($sources as $id=>$source){
            $length=mb_strlen($source['text']);
            if(isset($urls[$source['url']])||$used+$length>config('catalog-knowledge.max_total_chars',12000))continue;
            $result[$id]=$source;$urls[$source['url']]=true;$used+=$length;
            if(count($result)>=config('catalog-knowledge.max_sources',3))break;
        }
        return $result;
    }
    private function rejectReason(Product $p,array $s):?string {
        if(($s['product_id']??null)!==$p->id||($s['sku']??null)!==$p->sku||($s['verified_identifier']??null)!==$p->sku)return 'identity_mismatch';
        if(isset($s['identity_fingerprint'])&&$s['identity_fingerprint']!==$this->identity($p))return 'product_changed';
        if(!CatalogSupplierContext::safeUrl($s['url']??''))return 'unsafe_url';
        if(CatalogManufacturer::userContentUrl($s['url']))return 'community_content';
        if(!in_array($s['scope']??'', ['exact_product','model_common'],true))return 'unsupported_scope';
        if(trim($s['text']??'')===''||mb_strlen($s['text'])>config('catalog-knowledge.max_text_chars',6000))return 'invalid_excerpt';
        try {
            if(empty($s['fetched_at']))return 'missing_read_receipt';
            $date=Carbon::parse($s['fetched_at']);$old=($s['official']??false)?now()->subDays(config('catalog-knowledge.ttl_days',90)):now()->subHours(6);
            if(!$date->between($old,now()->addMinute()))return 'expired';
        }catch(\Throwable){return 'invalid_read_receipt';}
        if(isset($s['evidence_seal'])&&!$this->sealed($s))return 'evidence_changed';
        if(!$this->isolated($p,$s))return 'ambiguous_identity';
        return null;
    }
    /** Returns canonical, sealed evidence. Repeated validation never rewrites accepted text. */
    public function admit(Product $p,array $sources):array {
        $accepted=[];$rejected=[];$retail=[];
        foreach($sources as $id=>$s){
            if($reason=$this->rejectReason($p,$s)){$rejected[$id]=$reason;continue;}
            if($this->sealed($s)){$accepted[$id]=$s;continue;}
            if($s['official']??false){
                if(!app(CatalogManufacturer::class)->official($p,$s['url'],$s['manufacturer_proof']??[])){$rejected[$id]='manufacturer_unverified';continue;}
                $s['identity_fingerprint']=$this->identity($p);$s['identity_only']=($s['identity_only']??false)||!$this->substantive($p,$s['text']);
                $s['evidence_seal']=$this->sign($s);$accepted[$id]=$s;
            }elseif($s['scope']==='exact_product'||(($s['identity_basis']??'')==='catalog_identifier_in_read_document'&&CatalogModelEvidence::validBridge($p,$s)))$retail[$id]=$s;
            else $rejected[$id]='model_requires_manufacturer';
        }
        $consensus=CatalogEvidenceConsensus::analyze(array_values(array_map(fn($s)=>['url'=>$s['url'],'excerpt'=>$s['text']],$retail)),(string)$p->sku);
        $texts=array_column($consensus['contexts'],'excerpt','url');
        foreach($retail as $id=>$s){
            if(!isset($texts[$s['url']])){$rejected[$id]=in_array($s['url'],$consensus['conflicting_sources'],true)?'conflicting_claims':'uncorroborated_claims';continue;}
            $s['text']=(($s['scope']==='model_common')?$s['model_name']:$p->sku)."\n".$texts[$s['url']];
            $s['identity_only']=!$this->substantive($p,$s['text']);$s['identity_fingerprint']=$this->identity($p);
            $s['corroboration']=array_values(array_map(fn($r)=>['url'=>$r['url'],'publisher'=>self::publisher($r['url']),
                'content_hash'=>hash('sha256',$r['text']),'fetched_at'=>$r['fetched_at']],$retail));
            $s['evidence_seal']=$this->sign($s);$accepted[$id]=$s;
        }
        return ['accepted'=>$accepted,'rejected'=>$rejected];
    }
}
